<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 運営者の店の一覧・詳細・オーナーの連絡先（設計書 §13-2・§6-1 O-16）。

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

/**
 * 決まった状態の店を作る（CHECK に合う時刻と認めた道を添える）。
 *
 * @param  array<string, mixed>  $attributes
 */
function opsKitchen(KitchenStatus $status, array $attributes = []): Kitchen
{
    $extra = match ($status) {
        KitchenStatus::Approved => ['approved_via' => ApprovedVia::Auto],
        KitchenStatus::Suspended => ['approved_via' => ApprovedVia::Auto, 'suspended_at' => CarbonImmutable::parse('2026-12-02 01:00:00')],
        default => [],
    };

    return Kitchen::factory()->create(['status' => $status, ...$extra, ...$attributes]);
}

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('新しい順に並べる', function (): void {
        Kitchen::factory()->create(['name' => '古い弁当', 'created_at' => CarbonImmutable::parse('2026-11-01 00:00:00')]);
        Kitchen::factory()->create(['name' => '新しい弁当', 'created_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);
        Kitchen::factory()->create(['name' => '中ほどの弁当', 'created_at' => CarbonImmutable::parse('2026-11-10 00:00:00')]);

        $this->get('/ops/kitchens')
            ->assertOk()
            ->assertSeeInOrder(['新しい弁当', '中ほどの弁当', '古い弁当']);
    });

    it('登録した日は JST の日付で出す', function (): void {
        // UTC の 11-30 15:00 は JST の 12-01
        Kitchen::factory()->create(['name' => '日付の弁当', 'created_at' => CarbonImmutable::parse('2026-11-30 15:00:00', 'UTC')]);

        $this->get('/ops/kitchens')
            ->assertOk()
            ->assertSee('2026-12-01')
            ->assertDontSee('2026-11-30');
    });

    it('50 件で区切り、次のページに残りを出す', function (): void {
        foreach (range(1, 51) as $i) {
            Kitchen::factory()->create([
                'name' => sprintf('弁当%02d', $i),
                'created_at' => CarbonImmutable::parse('2026-11-01 00:00:00')->addMinutes($i),
            ]);
        }

        $first = $this->get('/ops/kitchens')->assertOk();
        expect(substr_count((string) $first->getContent(), 'href="'.url('/ops/kitchens').'/'))->toBe(50);
        $first->assertSee('弁当51')->assertSee('弁当02')->assertDontSee('弁当01')
            ->assertSee('次の 50 件')->assertDontSee('前の 50 件');

        $second = $this->get('/ops/kitchens?page=2')->assertOk();
        expect(substr_count((string) $second->getContent(), 'href="'.url('/ops/kitchens').'/'))->toBe(1);
        $second->assertSee('弁当01')->assertDontSee('弁当02')
            ->assertSee('前の 50 件')->assertDontSee('次の 50 件');
    });

    it('店が 1 つも無いときは「店はまだありません」と出す', function (): void {
        $this->get('/ops/kitchens')
            ->assertOk()
            ->assertSee('店はまだありません')
            ->assertDontSee('前の 50 件');
    });

    it('最後より先のページは「店はまだありません」を出さず、前のページへ戻れる', function (): void {
        Kitchen::factory()->count(51)->create();

        $this->get('/ops/kitchens?page=3')
            ->assertOk()
            ->assertDontSee('店はまだありません')
            ->assertSee('前の 50 件')
            ->assertSee('href="'.url('/ops/kitchens').'?page=2"', false)
            ->assertDontSee('次の 50 件');
    });

    it('50 件までなら次のページを出さない', function (): void {
        Kitchen::factory()->count(50)->create();

        $this->get('/ops/kitchens')
            ->assertOk()
            ->assertDontSee('次の 50 件');
    });

    it(':dataset の店は状態の字と点で出す', function (KitchenStatus $status, string $label, string $class): void {
        opsKitchen($status, ['name' => '状態の弁当']);

        $this->get('/ops/kitchens')
            ->assertOk()
            ->assertSee('<span class="state '.$class.'">'.$label.'</span>', false);
    })->with([
        'DRAFT' => [KitchenStatus::Draft, '準備中', 'state--open'],
        'PENDING_REVIEW' => [KitchenStatus::PendingReview, '確認待ち', 'state--open'],
        'APPROVED' => [KitchenStatus::Approved, '公開できる', 'state--done'],
        'REJECTED' => [KitchenStatus::Rejected, '差し戻し', 'state--alert'],
        'SUSPENDED' => [KitchenStatus::Suspended, '止めている', 'state--alert'],
    ]);

    it('published_at のある :dataset の店は公開かどうかを出す', function (KitchenStatus $status, string $shown, string $hidden): void {
        opsKitchen($status, ['name' => '公開の弁当', 'published_at' => CarbonImmutable::parse('2026-12-01 01:00:00')]);

        $this->get('/ops/kitchens')->assertOk()->assertSee($shown)->assertDontSee($hidden);
    })->with([
        // 止めている店は published_at があっても公開していない
        'APPROVED' => [KitchenStatus::Approved, '公開中', '公開していない'],
        'SUSPENDED' => [KitchenStatus::Suspended, '公開していない', '公開中'],
    ]);

    it('消した店は出さない', function (): void {
        Kitchen::factory()->create(['name' => '消した弁当', 'deleted_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);

        $this->get('/ops/kitchens')->assertOk()->assertDontSee('消した弁当');
    });
});

describe('詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('店の情報・状態・取り決めと許可と保険の有無を出す', function (): void {
        $kitchen = opsKitchen(KitchenStatus::Approved, [
            'name' => 'おんたけ弁当',
            'notify_email' => 'order@ontake.example.jp',
            'phone' => '0264-00-1234',
            'prefecture' => 20,
            'address' => '木曽郡木曽町福島 1-1',
            'agreement_version' => '2026-12',
            'permit_no' => '長野第 123 号',
        ]);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertSee('<h1>おんたけ弁当</h1>', false)
            ->assertSee('<span class="state state--done">公開できる</span>', false)
            ->assertSee('order@ontake.example.jp')
            ->assertSee('0264-00-1234')
            ->assertSee('長野県木曽郡木曽町福島 1-1')
            ->assertSeeInOrder([
                '取り決めの版', 'あり',
                '取り決めを結んだ日', 'なし',
                '営業許可の番号', 'あり',
                '営業許可の期限', 'なし',
                '保険を確かめた日', 'なし',
            ])
            ->assertSee('action="'.route('ops.kitchens.owner_contact', $kitchen).'"', false)
            ->assertSee('オーナーの連絡先を見る');
    });

    it('GET ではオーナーの連絡先を出さず、監査も書かない', function (): void {
        $kitchen = Kitchen::factory()->create();
        KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id, 'owner_name' => '木曽 花子', 'owner_phone' => '090-9999-0000']);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertDontSee('木曽 花子')
            ->assertDontSee('090-9999-0000');

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('数字でない店の id は 404', function (): void {
        $kitchen = Kitchen::factory()->create();

        // MySQL が '1abc' を 1 と読み替えて別の店に当たらないよう、route で弾く
        $this->get("/ops/kitchens/{$kitchen->id}abc")->assertNotFound();
    });

    it('無い店・消した店は 404', function (): void {
        $deleted = Kitchen::factory()->create(['deleted_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);

        $this->get('/ops/kitchens/999999')->assertNotFound();
        $this->get("/ops/kitchens/{$deleted->id}")->assertNotFound();
    });
});

describe('オーナーの連絡先', function (): void {
    beforeEach(function (): void {
        $this->kitchen = Kitchen::factory()->create(['name' => '連絡の弁当']);
        KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id, 'owner_name' => '木曽 花子', 'owner_phone' => '090-9999-0000']);
        $this->actingAs($this->operator, 'operator');
    });

    it('見ると監査を 1 行書き、氏名と電話をその場の画面に出す', function (): void {
        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertOk()
            ->assertSee('木曽 花子')
            ->assertSee('090-9999-0000')
            ->assertDontSee('オーナーの連絡先を見る')
            // PII を載せた返事は残させない
            ->assertHeader('Cache-Control', 'no-store, private');

        // PII を session に置かない
        expect(json_encode(session()->all(), JSON_UNESCAPED_UNICODE))->not->toContain('木曽 花子');

        $logs = AuditLog::query()->get();
        expect($logs)->toHaveCount(1);

        $log = $logs->firstOrFail();
        expect($log->actor_type)->toBe(ActorType::Operator)
            ->and($log->actor_id)->toBe($this->operator->id)
            ->and($log->action)->toBe('kitchen.owner_contact_viewed')
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $this->kitchen->id)
            // metadata に PII を書かない
            ->and($log->metadata)->toBeNull();
    });

    it('見るたびに監査を 1 行ずつ書く', function (): void {
        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")->assertOk();
        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")->assertOk();

        expect(AuditLog::query()->where('action', 'kitchen.owner_contact_viewed')->count())->toBe(2);
    });

    it('監査が書けないときは氏名も電話も出さない', function (): void {
        config(['app.debug' => false]);
        AuditLog::creating(static function (): never {
            throw new RuntimeException('監査を書けません。');
        });

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertStatus(500)
            ->assertDontSee('木曽 花子')
            ->assertDontSee('090-9999-0000');

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('オーナーの行が無い店は「なし」と出し、監査は書く', function (): void {
        $alone = Kitchen::factory()->create();

        $this->post("/ops/kitchens/{$alone->id}/owner-contact")
            ->assertOk()
            ->assertSeeInOrder(['氏名', 'なし', '電話', 'なし']);

        expect(AuditLog::query()->where('target_id', (string) $alone->id)->count())->toBe(1);
    });

    it('別の店のオーナーの連絡先は出さない', function (): void {
        $other = Kitchen::factory()->create();
        KitchenAccount::factory()->create(['kitchen_id' => $other->id, 'owner_name' => '別の 太郎', 'owner_phone' => '080-1111-2222']);

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertOk()
            ->assertSee('木曽 花子')
            ->assertDontSee('別の 太郎')
            ->assertDontSee('080-1111-2222');
    });

    it('GET では開けない', function (): void {
        $this->get("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertStatus(405);

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('無い店は 404 で、監査を書かない', function (): void {
        $this->post('/ops/kitchens/999999/owner-contact')
            ->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('数字でない店の id は 404 で、監査を書かない', function (): void {
        $this->post("/ops/kitchens/{$this->kitchen->id}abc/owner-contact")->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('消した店は 404 で、監査を書かない', function (): void {
        $deleted = Kitchen::factory()->create(['deleted_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);

        $this->post("/ops/kitchens/{$deleted->id}/owner-contact")->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('止めたログインのオーナーも氏名と電話を出し、監査を 1 行書く', function (): void {
        $stopped = Kitchen::factory()->create();
        KitchenAccount::factory()->create([
            'kitchen_id' => $stopped->id,
            'owner_name' => '止めた 次郎',
            'owner_phone' => '070-3333-4444',
            'disabled_at' => CarbonImmutable::parse('2026-11-25 00:00:00'),
        ]);

        $this->post("/ops/kitchens/{$stopped->id}/owner-contact")
            ->assertOk()
            ->assertSee('止めた 次郎')
            ->assertSee('070-3333-4444');

        expect(AuditLog::query()->where('target_id', (string) $stopped->id)->count())->toBe(1);
    });
    it('消したログインのオーナーは氏名も電話も「なし」と出し、監査は書く', function (): void {
        $left = Kitchen::factory()->create();
        KitchenAccount::factory()->create([
            'kitchen_id' => $left->id,
            'owner_name' => '消した 三郎',
            'owner_phone' => '070-5555-6666',
            'deleted_at' => CarbonImmutable::parse('2026-11-25 00:00:00'),
        ]);

        $this->post("/ops/kitchens/{$left->id}/owner-contact")
            ->assertOk()
            ->assertDontSee('消した 三郎')
            ->assertDontSee('070-5555-6666')
            ->assertSeeInOrder(['氏名', 'なし', '電話', 'なし']);

        expect(AuditLog::query()->where('target_id', (string) $left->id)->count())->toBe(1);
    });
});

dataset('ops kitchen routes', [
    ['GET', '/ops/kitchens'],
    ['GET', '/ops/kitchens/{id}'],
    ['POST', '/ops/kitchens/{id}/owner-contact'],
]);

describe('入れない人', function (): void {
    it('ログインしていないと /ops/login へ戻す', function (string $method, string $uri): void {
        $kitchen = Kitchen::factory()->create();

        $this->call($method, str_replace('{id}', (string) $kitchen->id, $uri))->assertRedirect('/ops/login');
        expect(AuditLog::query()->count())->toBe(0);
    })->with('ops kitchen routes');

    it('オーナーのログインでは入れない', function (string $method, string $uri): void {
        $kitchen = Kitchen::factory()->create();
        $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);

        $this->actingAs($owner, 'kitchen')
            ->call($method, str_replace('{id}', (string) $kitchen->id, $uri))
            ->assertRedirect('/ops/login');

        expect(AuditLog::query()->count())->toBe(0);
    })->with('ops kitchen routes');
});
