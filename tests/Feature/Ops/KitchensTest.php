<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 運営者の店の一覧・詳細・オーナーの連絡先（設計書 §13-2・§6-1 O-16・admin-design K-1〜K-18）。店の情報を直すのは KitchenEditTest。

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

/**
 * 表の行のセルの字（section を渡すとその中の表だけ）。DOM から読む。
 *
 * @return list<list<string>>
 */
function opsKitchenRows(TestResponse $response, string $scope = ''): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $rows = [];

    foreach ($dom->querySelectorAll(trim($scope.' .ops-table tbody tr')) as $tr) {
        $cells = [];
        foreach ($tr->querySelectorAll('th, td') as $cell) {
            $cells[] = trim((string) preg_replace('/\s+/u', ' ', (string) $cell->textContent));
        }
        $rows[] = $cells;
    }

    return $rows;
}

/**
 * 店の詳細の項目の一覧（section の id で選ぶ・項目名 => 字）。DOM から読む（紹介文の改行は残す）。
 *
 * @return array<string, string>
 */
function opsKitchenInfo(TestResponse $response, string $section = 'kitchen-info'): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $items = [];

    // 読み上げない字（送るボタンの幅を取る「送っています」）は外す
    foreach ($dom->querySelectorAll('section[aria-labelledby="'.$section.'"] .ops-dl [aria-hidden="true"]') as $hidden) {
        $hidden->remove();
    }

    foreach ($dom->querySelectorAll('section[aria-labelledby="'.$section.'"] .ops-dl > div') as $row) {
        $items[trim((string) $row->querySelector('dt')?->textContent)] = trim((string) $row->querySelector('dd')?->textContent);
    }

    return $items;
}

/**
 * 店の詳細の畳んだ「その他の操作」の中の form の送り先（出た順）。
 *
 * @return list<string>
 */
function opsKitchenFolded(TestResponse $response): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $actions = [];

    foreach ($dom->querySelectorAll('details.ops-more form') as $form) {
        $actions[] = (string) $form->getAttribute('action');
    }

    return $actions;
}

/** その店の写真を count 枚作る（品目ごとに 1 枚） */
function opsKitchenImages(Kitchen $kitchen, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        MenuItemImage::factory()->forItem(MenuItem::factory()->create(['kitchen_id' => $kitchen->id]))->create();
    }
}

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('新しい順に、店名・状態（公開／非公開／停止）・現場（QR が有効な現場の数）を表に出し、店名から詳細へ行ける', function (): void {
        $published = ['published_at' => CarbonImmutable::parse('2026-12-01 01:00:00')];
        $open = opsKitchen(KitchenStatus::Approved, ['name' => '公開の弁当', 'created_at' => CarbonImmutable::parse('2026-11-04 00:00:00'), ...$published]);
        // 止めた店は published_at があっても「停止」
        $stopped = opsKitchen(KitchenStatus::Suspended, ['name' => '止めた弁当', 'created_at' => CarbonImmutable::parse('2026-11-03 00:00:00'), ...$published]);
        // 始めたが公開していない店と、準備中の店は「非公開」
        opsKitchen(KitchenStatus::Approved, ['name' => '下ろした弁当', 'created_at' => CarbonImmutable::parse('2026-11-02 00:00:00')]);
        opsKitchen(KitchenStatus::Draft, ['name' => '準備中の弁当', 'created_at' => CarbonImmutable::parse('2026-11-01 00:00:00')]);

        // 有効な QR の現場だけを数える（止めた QR は数えない・止めた現場の有効な QR は数える）
        SiteQr::factory()->create(['kitchen_id' => $open->id]);
        SiteQr::factory()->create(['kitchen_id' => $open->id, 'site_id' => Site::factory()->create(['stopped_at' => now()])->id]);
        SiteQr::factory()->create(['kitchen_id' => $open->id, 'token_hash' => null]);
        SiteQr::factory()->create(['kitchen_id' => $stopped->id]);

        $response = $this->get('/ops/kitchens')->assertOk();

        expect(opsKitchenRows($response))->toBe([
            ['公開の弁当', '公開', '2'],
            ['止めた弁当', '停止', '1'],
            ['下ろした弁当', '非公開', '0'],
            ['準備中の弁当', '非公開', '0'],
        ]);
        $response->assertSee('href="'.route('ops.kitchens.show', $open).'"', false);
    });

    it('店が増えても、引くクエリの数は増えない', function (): void {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/ops/kitchens')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        SiteQr::factory()->create();
        $one = $count();

        SiteQr::factory()->count(3)->create();

        expect($count())->toBe($one);
    });

    it('絞り込みは、店名と住所（都道府県名＋住所）の部分一致・状態・担当現場で効き、条件は全部を満たす物。入れた値はフォームに残す', function (): void {
        $published = ['published_at' => CarbonImmutable::parse('2026-12-01 01:00:00')];
        $open = opsKitchen(KitchenStatus::Approved, ['name' => 'おんたけ弁当', 'prefecture' => 20, 'address' => '木曽郡木曽町福島 1-1', 'created_at' => CarbonImmutable::parse('2026-11-04 00:00:00'), ...$published]);
        $hidden = opsKitchen(KitchenStatus::Approved, ['name' => '下ろした弁当', 'prefecture' => 20, 'address' => '木曽郡上松町 2-2', 'created_at' => CarbonImmutable::parse('2026-11-03 00:00:00')]);
        // 住所の無い下書きは住所では当たらない
        opsKitchen(KitchenStatus::Draft, ['name' => '準備中の弁当', 'created_at' => CarbonImmutable::parse('2026-11-02 00:00:00')]);
        $stopped = opsKitchen(KitchenStatus::Suspended, ['name' => '止めた弁当', 'prefecture' => 27, 'address' => '北区 1-1', 'created_at' => CarbonImmutable::parse('2026-11-01 00:00:00'), ...$published]);

        $site = Site::factory()->create(['name' => '木曽町の現場']);
        SiteQr::factory()->create(['kitchen_id' => $open->id, 'site_id' => $site->id]);
        SiteQr::factory()->create(['kitchen_id' => $stopped->id, 'site_id' => $site->id]);
        // 止めた QR の現場は担当現場に入らない
        SiteQr::factory()->create(['kitchen_id' => $hidden->id, 'token_hash' => null]);

        $names = fn (string $query): array => array_column(opsKitchenRows($this->get('/ops/kitchens?'.$query)->assertOk()), 0);

        expect($names('name='.urlencode('おんたけ')))->toBe(['おんたけ弁当'])
            ->and($names('address='.urlencode('長野県木曽郡')))->toBe(['おんたけ弁当', '下ろした弁当'])
            ->and($names('status=public'))->toBe(['おんたけ弁当'])
            ->and($names('status=private'))->toBe(['下ろした弁当', '準備中の弁当'])
            ->and($names('status=suspended'))->toBe(['止めた弁当'])
            ->and($names('site=none'))->toBe(['下ろした弁当', '準備中の弁当'])
            ->and($names('site='.$site->id))->toBe(['おんたけ弁当', '止めた弁当'])
            ->and($names('site='.$site->id.'&address='.urlencode('長野')))->toBe(['おんたけ弁当']);

        $this->get('/ops/kitchens?status=private&site='.$site->id)->assertOk()
            ->assertSee('<option value="private" selected>非公開</option>', false)
            ->assertSee('<option value="'.$site->id.'" selected>木曽町の現場</option>', false)
            ->assertSee('条件に合う店はありません');
    });

    it('20 件ずつ送り、ページのリンクは条件を引き継ぐ。知らない値は無いのと同じに扱う', function (): void {
        Kitchen::factory()->count(21)->sequence(fn (Sequence $sequence): array => [
            'name' => sprintf('木曽の弁当 %02d', $sequence->index + 1),
            'created_at' => CarbonImmutable::parse('2026-11-01 00:00:00')->addMinutes($sequence->index),
        ])->create();
        Kitchen::factory()->create(['name' => '大阪の弁当', 'created_at' => CarbonImmutable::parse('2026-10-01 00:00:00')]);

        $first = $this->get('/ops/kitchens?name='.urlencode('木曽'))->assertOk()->assertSee('全 21 件中 1〜20 件');
        $next = HTMLDocument::createFromString((string) $first->getContent(), LIBXML_NOERROR)
            ->querySelector('nav[aria-label="ページ送り"] a[rel="next"]')?->getAttribute('href');

        expect($next)->toBe(route('ops.kitchens.index', ['name' => '木曽', 'page' => 2]))
            ->and(array_column(opsKitchenRows($this->get((string) $next)->assertOk()), 0))->toBe(['木曽の弁当 01']);

        // 無い現場・知らない状態・配列・変な page は条件なしと同じ（大阪の弁当まで 22 件・1 ページ目）
        $this->get('/ops/kitchens?site=999999&status=open&name[]=x&page=abc')->assertOk()
            ->assertSee('全 22 件中 1〜20 件')
            ->assertDontSee('条件を消す');
    });
});

describe('詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('上からお店の情報・アカウントと連絡先・担当現場・畳んだ「その他の操作」の順に出し、止める操作は畳みの中だけに置く。担当現場は有効な QR の行だけで、記号と「可」は出さず、注文できない行にだけ理由を出す。取り決めの欄・登録した日・緑のボタンは無い', function (): void {
        $kitchen = opsKitchen(KitchenStatus::Approved, [
            'name' => 'おんたけ弁当',
            'notify_email' => 'order@ontake.example.jp',
            'phone' => '0264-00-1234',
            'prefecture' => 20,
            'address' => '木曽郡木曽町福島 1-1',
            'hours' => '6:00〜14:00',
            'intro' => "木曽のお米で作ります。\n  毎朝炊きます。",
            'image_quota' => 100,
            'published_at' => CarbonImmutable::parse('2026-12-01 01:00:00'),
        ]);
        KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id, 'email' => 'owner@ontake.example.jp']);
        opsKitchenImages($kitchen, 2);
        // ほかの店の写真は数えない
        opsKitchenImages(Kitchen::factory()->create(), 3);

        $open = Site::factory()->create(['name' => '木曽町の現場', 'prefecture' => 20, 'address' => '木曽郡木曽町福島 3-3']);
        $stoppedSite = Site::factory()->create(['name' => '旧庁舎の現場', 'prefecture' => 20, 'address' => '木曽郡上松町 4-4', 'stopped_at' => now()]);
        SiteQr::factory()->create(['kitchen_id' => $kitchen->id, 'site_id' => $open->id, 'receipt_code' => 'A']);
        SiteQr::factory()->create(['kitchen_id' => $kitchen->id, 'site_id' => $stoppedSite->id, 'receipt_code' => 'B']);
        // 止めた QR とほかの店の QR は出さない
        SiteQr::factory()->create(['kitchen_id' => $kitchen->id, 'site_id' => Site::factory()->create(['name' => '止めた QR の現場'])->id, 'token_hash' => null]);
        SiteQr::factory()->create(['site_id' => Site::factory()->create(['name' => 'ほかの店の現場'])->id]);

        $response = $this->get("/ops/kitchens/{$kitchen->id}")->assertOk();

        expect(opsKitchenRows($response, 'section[aria-labelledby="kitchen-sites"]'))->toBe([
            ['木曽町の現場', '長野県木曽郡木曽町福島 3-3'],
            ['旧庁舎の現場 注文不可（現場が停止）', '長野県木曽郡上松町 4-4'],
        ])->and(opsKitchenInfo($response))->toBe([
            '状態' => '公開',
            '店の名前' => 'おんたけ弁当',
            '電話' => '0264-00-1234',
            '所在地' => '長野県木曽郡木曽町福島 1-1',
            '営業時間' => '6:00〜14:00',
            '紹介文' => "木曽のお米で作ります。\n  毎朝炊きます。",
            '写真' => '2 枚（上限 100 枚）',
        ])->and(opsKitchenInfo($response, 'kitchen-account'))->toBe([
            'ログインのメール' => 'owner@ontake.example.jp',
            'ログイン' => '利用中',
            '発注の知らせの宛先' => 'order@ontake.example.jp',
            'オーナー' => '氏名と電話を見る',
        ]);

        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        expect($dom->querySelector('section[aria-labelledby="kitchen-sites"] a')?->getAttribute('href'))->toBe(route('ops.sites.show', $open))
            ->and($dom->querySelector('section[aria-labelledby="kitchen-info"] .ops-sec__head a')?->getAttribute('href'))->toBe(route('ops.kitchens.edit', $kitchen))
            ->and($dom->querySelector('section[aria-labelledby="kitchen-account"] form')?->getAttribute('action'))->toBe(route('ops.kitchens.owner_contact', $kitchen))
            // 緑のボタンは無い。確かめのダイアログの中は数えない
            ->and($dom->querySelectorAll('.ops-main .btn--fill')->length - $dom->querySelectorAll('dialog .btn--fill')->length)->toBe(0)
            // 止める操作は、初めは閉じている畳みの中（D-106）
            ->and(opsKitchenFolded($response))->toBe([route('ops.kitchens.suspend', $kitchen), route('ops.kitchens.owner_login.disable', $kitchen)])
            ->and($dom->querySelector('.ops-main details.ops-more')?->hasAttribute('open'))->toBeFalse()
            ->and(trim((string) $dom->querySelector('.ops-main details.ops-more > summary')?->textContent))->toBe('その他の操作');

        $response->assertSeeInOrder(['id="kitchen-info"', 'id="kitchen-account"', 'id="kitchen-sites"', '<details class="ops-more">'], false)
            ->assertDontSee('取り決め')
            ->assertDontSee('営業許可')
            ->assertDontSee('保険')
            ->assertDontSee('登録した日')
            ->assertDontSee('/compliance', false);
    });

    it('準備中の店は「非公開」、空の欄は「なし」、担当現場が無ければそう出し、止めたログインは「停止中」と出す', function (): void {
        $kitchen = opsKitchen(KitchenStatus::Draft, ['name' => '', 'phone' => null, 'prefecture' => null, 'address' => null, 'hours' => null, 'intro' => null]);
        KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id, 'disabled_at' => now()]);

        $response = $this->get("/ops/kitchens/{$kitchen->id}")->assertOk();

        expect(opsKitchenInfo($response))->toMatchArray([
            '状態' => '非公開',
            '店の名前' => 'なし',
            '電話' => 'なし',
            '所在地' => 'なし',
            '営業時間' => 'なし',
            '紹介文' => 'なし',
        ])->and(opsKitchenInfo($response, 'kitchen-account'))->toMatchArray(['ログイン' => '停止中']);
        $response->assertSee('担当現場はありません')
            // 店を止める／再開は、始めている店と止めた店にだけ
            ->assertDontSee('action="'.route('ops.kitchens.suspend', $kitchen).'"', false)
            ->assertDontSee('action="'.route('ops.kitchens.resume', $kitchen).'"', false);
        expect(opsKitchenFolded($response))->toBe([route('ops.kitchens.owner_login.enable', $kitchen)]);
    });

    it('止めた店の「店を再開」も同じ畳みの中に出し、出す操作が無い店（準備中でオーナーのログインが無い）では畳みごと出さない', function (): void {
        $suspended = opsKitchen(KitchenStatus::Suspended);
        $draft = opsKitchen(KitchenStatus::Draft);

        expect(opsKitchenFolded($this->get("/ops/kitchens/{$suspended->id}")->assertOk()))->toBe([route('ops.kitchens.resume', $suspended)]);
        $this->get("/ops/kitchens/{$draft->id}")->assertOk()->assertDontSee('その他の操作')->assertDontSee('<details', false);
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
            ->assertDontSee('氏名と電話を見る')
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

    it('別の店のオーナーの連絡先は出さない', function (): void {
        $other = Kitchen::factory()->create();
        KitchenAccount::factory()->create(['kitchen_id' => $other->id, 'owner_name' => '別の 太郎', 'owner_phone' => '080-1111-2222']);

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertOk()
            ->assertSee('木曽 花子')
            ->assertDontSee('別の 太郎')
            ->assertDontSee('080-1111-2222');
    });

    it('消したログインのオーナーは氏名も電話も「なし」と出し、監査は書く', function (): void {
        $left = Kitchen::factory()->create();
        KitchenAccount::factory()->create([
            'kitchen_id' => $left->id,
            'owner_name' => '消した 三郎',
            'owner_phone' => '070-5555-6666',
            'deleted_at' => CarbonImmutable::parse('2026-11-25 00:00:00'),
        ]);

        $response = $this->post("/ops/kitchens/{$left->id}/owner-contact")
            ->assertOk()
            ->assertDontSee('消した 三郎')
            ->assertDontSee('070-5555-6666');

        expect(opsKitchenInfo($response, 'kitchen-account'))->toMatchArray(['オーナーの氏名' => 'なし', 'オーナーの電話' => 'なし']);

        expect(AuditLog::query()->where('target_id', (string) $left->id)->count())->toBe(1);
    });
});
