<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\Qr\QrSvg;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 現場に店を割り当てて QR を出す・止める・札（設計書 §6-1 O-2・O-3・O-4・O-1b・D-38・D-39・§10-3）。

/**
 * 掲載中（APPROVED・公開・削除なし）の店。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 */
function siteQrPublishedKitchen(array $over = []): Kitchen
{
    return Kitchen::factory()->create([
        'name' => '木曽の弁当',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
        ...$over,
    ]);
}

/**
 * 取り決め・許可・保険の 5 列（O-21）がそろった値。
 *
 * @return array<string, mixed>
 */
function siteQrRecords(): array
{
    return [
        'agreement_version' => '2026-12',
        'agreement_signed_at' => '2026-11-20',
        'permit_no' => '長野 第 123 号',
        'permit_expires_on' => now()->addYear()->toDateString(),
        'insurance_confirmed_at' => '2026-11-21',
    ];
}

/**
 * QR の監査の行（書いた順）。
 *
 * @return list<AuditLog>
 */
function siteQrAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'site_qr')->orderBy('id')->get()->all();
}

/** 札の画面から URL のトークン（16 字の小文字と数字）を取り出す（無ければ null） */
function siteQrTokenFrom(TestResponse $response): ?string
{
    $pattern = '#/g/(['.Tokens::QR_ALPHABET.']{'.Tokens::QR_LENGTH.'})(?![A-Za-z0-9_-])#';

    return preg_match($pattern, (string) $response->getContent(), $m) === 1 ? $m[1] : null;
}

/** 現場の詳細から QR を出す（断られたときに詳細へ戻すので、詳細から送った形にする） */
function siteQrIssue(Site $site, mixed $kitchenId): TestResponse
{
    return test()->from('/ops/sites/'.$site->id)->post('/ops/sites/'.$site->id.'/qrs', ['kitchen_id' => $kitchenId]);
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    config(['hirutasu.launched' => false, 'app.url' => 'https://hirutasu.example.test']);
});

describe('ログイン', function (): void {
    it('運営者でなければ運営者のログインへ戻し、何も変えない', function (?string $who, string $path): void {
        $site = Site::factory()->create();
        $kitchen = siteQrPublishedKitchen();
        $qr = SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => siteQrPublishedKitchen(['name' => '別の弁当'])->id]);
        $hash = $qr->token_hash;

        if ($who === 'kitchen') {
            $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]), 'kitchen');
        }

        $path = str_replace(['{site}', '{qr}'], [(string) $site->id, (string) $qr->id], $path);

        $this->post($path, ['kitchen_id' => $kitchen->id])->assertRedirect('/ops/login');

        expect(SiteQr::query()->count())->toBe(1)
            ->and($qr->refresh()->token_hash)->toBe($hash)
            ->and(siteQrAudits())->toBe([]);
    })->with([
        'ログインしていない' => [null],
        '店のオーナー（kitchen の guard）' => ['kitchen'],
    ])->with([
        '出す' => ['/ops/sites/{site}/qrs'],
        '止める' => ['/ops/sites/{site}/qrs/{qr}/stop'],
    ]);
});

describe('出す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        $this->site = Site::factory()->create(['name' => '木曽福島の現場']);
        $this->kitchen = siteQrPublishedKitchen();
    });

    // launched=false（外の beforeEach）・5 列は空でも出せる
    it('行を作り、ハッシュだけを持ち、監査を 1 行書いて、札の画面に URL を出す', function (): void {
        $response = $this->post('/ops/sites/'.$this->site->id.'/qrs', ['kitchen_id' => (string) $this->kitchen->id]);

        $response->assertOk()
            ->assertViewIs('ops.sites.card')
            ->assertSeeInOrder(['昼タス', '木曽福島の現場', '木曽の弁当'])
            // URL を載せた返事は残させない
            ->assertHeader('Cache-Control', 'no-store, private');

        $token = siteQrTokenFrom($response);
        expect($token)->not->toBeNull();
        // 札の字は https:// を外す（QR の中身は https のまま・下の「札の URL は」で見る）
        $response->assertSee('<p class="qr-card__url">hirutasu.example.test/g/'.$token.'</p>', false)
            ->assertDontSee('https://hirutasu.example.test/g/', false);

        $qr = SiteQr::query()->sole();
        $hash = app(Tokens::class)->hash((string) $token);
        expect($qr->site_id)->toBe($this->site->id)
            ->and($qr->kitchen_id)->toBe($this->kitchen->id)
            // DB にはハッシュだけ（トークンそのものは無い）
            ->and($qr->token_hash)->toBe($hash)
            ->and($qr->issued_at)->not->toBeNull();

        $audits = siteQrAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site_qr.issued')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $qr->id)
            // metadata は決まった形と丸ごと比べる（トークンもハッシュも書かない）
            ->and($audits[0]->metadata)->toEqual(['detail' => ['siteId' => $this->site->id, 'kitchenId' => $this->kitchen->id, 'reissued' => false]]);

        // URL を session に置かない
        expect(json_encode(session()->all()))->not->toContain((string) $token);
    });

    it('札の URL は APP_URL の下で、注文者のメニューの route（public.guest.menu）に当たる', function (): void {
        // 末尾の / は 1 つにそろえる
        config(['app.url' => 'https://hirutasu.example.test/']);

        $response = siteQrIssue($this->site, $this->kitchen->id)->assertOk();
        $token = (string) siteQrTokenFrom($response);
        $url = 'https://hirutasu.example.test/g/'.$token;

        expect($token)->not->toBe('')
            ->and((string) $response->getContent())->toContain(QrSvg::render($url));

        $route = Route::getRoutes()->match(Request::create($url, 'GET'));
        expect($route->getName())->toBe('public.guest.menu')
            ->and($route->parameter('token'))->toBe($token);
    });

    it('札に QR の svg をインラインで埋め、URL は監査にもログにも出さない', function (): void {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $response = siteQrIssue($this->site, $this->kitchen->id)
            ->assertOk()
            // QR を載せた返事も残させない
            ->assertHeader('Cache-Control', 'no-store, private');

        $html = (string) $response->getContent();
        $token = (string) siteQrTokenFrom($response);
        $url = 'https://hirutasu.example.test/g/'.$token;

        // 札の中に、その URL から作った svg がそのまま入る（img や外のファイルにしない）
        expect($token)->not->toBe('')
            ->and($html)->toMatch('#<article class="qr-card"[^>]*>.*<div class="qr-card__qr" role="img" aria-label="注文の QR"><svg .*</svg></div>.*</article>#s')
            ->and($html)->toContain(QrSvg::render($url))
            // 線のアイコンの svg（layouts）とは別に、QR の svg は 1 つだけ
            ->and(substr_count($html, '<svg xmlns="http://www.w3.org/2000/svg"'))->toBe(1)
            ->and($html)->not->toMatch('#<img[^>]+qr#i');

        expect(json_encode(AuditLog::query()->get()->toArray()))->not->toContain($token)
            ->and(implode("\n", $logged))->not->toContain($token);
    });

    it('同じ現場 × 店の 2 枚目は断り、行も監査も増やさない', function (): void {
        siteQrIssue($this->site, $this->kitchen->id)->assertOk();
        $hash = SiteQr::query()->sole()->token_hash;

        siteQrIssue($this->site, $this->kitchen->id)
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => 'この店の QR はもう出してあります']);

        expect(SiteQr::query()->count())->toBe(1)
            ->and(SiteQr::query()->sole()->token_hash)->toBe($hash)
            ->and(siteQrAudits())->toHaveCount(1);
    });

    it('同じ店を別の現場に、同じ現場に別の店を割り当てられる', function (): void {
        $other = Site::factory()->create();
        $otherKitchen = siteQrPublishedKitchen(['name' => '別の弁当']);

        siteQrIssue($this->site, $this->kitchen->id)->assertOk();
        siteQrIssue($other, $this->kitchen->id)->assertOk();
        siteQrIssue($this->site, $otherKitchen->id)->assertOk();

        expect(SiteQr::query()->count())->toBe(3)
            ->and(SiteQr::query()->distinct()->count('token_hash'))->toBe(3)
            ->and(siteQrAudits())->toHaveCount(3);
    });

    it('止めた QR の組にもう一度出すと、同じ行に新しいハッシュを書き、再発行と監査に残す', function (): void {
        $qr = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $this->kitchen->id, 'token_hash' => null, 'issued_at' => CarbonImmutable::parse('2026-11-01 00:00:00')]);

        $response = siteQrIssue($this->site, $this->kitchen->id)->assertOk();
        $token = (string) siteQrTokenFrom($response);

        $qr->refresh();
        expect(SiteQr::query()->count())->toBe(1)
            ->and($qr->token_hash)->toBe(app(Tokens::class)->hash($token))
            ->and($qr->issued_at?->greaterThan(CarbonImmutable::parse('2026-11-01 00:00:00')))->toBeTrue();

        $audits = siteQrAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['siteId' => $this->site->id, 'kitchenId' => $this->kitchen->id, 'reissued' => true]]);
    });

    it('掲載中でない店・無い店は断り、何も書かない', function (Closure $make): void {
        siteQrIssue($this->site, $make())
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => '掲載中の店を選んでください']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    })->with([
        '準備中（DRAFT）' => [fn (): int => Kitchen::factory()->create(['name' => '準備の弁当'])->id],
        '公開していない（APPROVED で published_at が無い）' => [fn (): int => siteQrPublishedKitchen(['published_at' => null])->id],
        '止めた（SUSPENDED）' => [fn (): int => siteQrPublishedKitchen(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->id],
        '消した' => [fn (): int => siteQrPublishedKitchen(['deleted_at' => now()])->id],
        '無い店' => [fn (): int => (int) Kitchen::withTrashed()->max('id') + 100],
    ]);

    it('店を選んでいない・数でない値は断る', function (mixed $value): void {
        siteQrIssue($this->site, $value)
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => '店を選んでください']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    })->with([
        '空' => [''],
        '字' => ['abc'],
        '0' => ['0'],
        '小数' => ['1.5'],
        'true' => [true],
        '配列' => [['1']],
        '大きすぎる' => ['99999999999999999999'],
    ]);

    it('止めた現場には出さない', function (): void {
        $this->site->forceFill(['stopped_at' => now()])->save();

        siteQrIssue($this->site, $this->kitchen->id)
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => '止めた現場には QR を出せません']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    });

    it('app.url が字でない設定の誤りなら、URL の壊れた札を出さず、行も監査も書かない', function (): void {
        config(['app.url' => null]);

        siteQrIssue($this->site, $this->kitchen->id)->assertInternalServerError();

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    });

    it('QR の SVG を作れないなら、行も監査も書かずに落ち、直した後に同じ組へ出し直せる', function (): void {
        // Latin-1 の外の字を含む URL は、QR を作るところで落ちる（URL は組める）
        config(['app.url' => 'https://弁当.example.test']);

        siteQrIssue($this->site, $this->kitchen->id)->assertInternalServerError();

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);

        // 使えない QR の行を残さないので、「もう出してあります」で断られない
        config(['app.url' => 'https://hirutasu.example.test']);

        siteQrIssue($this->site, $this->kitchen->id)->assertOk();

        expect(SiteQr::query()->count())->toBe(1)
            ->and(siteQrAudits())->toHaveCount(1);
    });

    it('無い現場は 404', function (): void {
        $this->post('/ops/sites/'.($this->site->id + 1).'/qrs', ['kitchen_id' => $this->kitchen->id])->assertNotFound();

        expect(SiteQr::query()->count())->toBe(0);
    });
});

describe('関門（D-39）', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        $this->site = Site::factory()->create();
    });

    it('販売を始めた後（launched=true）は、5 列がそろい許可が期限内なら出せる', function (): void {
        config(['hirutasu.launched' => true]);
        $kitchen = siteQrPublishedKitchen(siteQrRecords());

        siteQrIssue($this->site, $kitchen->id)->assertOk();

        expect(SiteQr::query()->count())->toBe(1)
            ->and(siteQrAudits())->toHaveCount(1);
    });

    it('販売を始めた後（launched=true）は、5 列がそろわない・許可が切れた店を断り、足りない物を出す', function (array $over, string $label): void {
        config(['hirutasu.launched' => true]);
        $kitchen = siteQrPublishedKitchen([...siteQrRecords(), ...$over]);

        siteQrIssue($this->site, $kitchen->id)
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => '取り決め・許可・保険がそろっていないので出せません（'.$label.'）']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    })->with([
        '取り決めの版' => [['agreement_version' => null], '取り決めの版'],
        '取り決めを結んだ日' => [['agreement_signed_at' => null], '取り決めを結んだ日'],
        '営業許可の番号' => [['permit_no' => null], '営業許可の番号'],
        '営業許可の期限' => [['permit_expires_on' => null], '営業許可の期限'],
        '営業許可の期限が切れた' => [['permit_expires_on' => '2020-03-31'], '営業許可の期限が切れています'],
        '保険を確かめた日' => [['insurance_confirmed_at' => null], '保険を確かめた日'],
    ]);

    it('全部が空なら、足りない物を全部並べる', function (): void {
        config(['hirutasu.launched' => true]);
        $kitchen = siteQrPublishedKitchen();

        siteQrIssue($this->site, $kitchen->id)
            ->assertSessionHasErrors(['kitchen_id' => '取り決め・許可・保険がそろっていないので出せません（取り決めの版・取り決めを結んだ日・営業許可の番号・営業許可の期限・保険を確かめた日）']);

        expect(SiteQr::query()->count())->toBe(0);
    });
});

describe('止める', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        $this->site = Site::factory()->create();
        $this->kitchen = siteQrPublishedKitchen();
        $this->qr = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $this->kitchen->id]);
    });

    it('ハッシュを消して止め、監査を 1 行書いて詳細へ戻す', function (): void {
        $issuedAt = $this->qr->issued_at;

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/stop')
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === 'QR を止めました');

        $this->qr->refresh();
        expect($this->qr->token_hash)->toBeNull()
            // 出した日は残す
            ->and($this->qr->issued_at?->equalTo($issuedAt))->toBeTrue();

        $audits = siteQrAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site_qr.stopped')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $this->qr->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['siteId' => $this->site->id, 'kitchenId' => $this->kitchen->id]]);
    });

    it('押し直しは「もう止めてあります」と出し、監査を重ねない', function (): void {
        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/stop')->assertRedirect();

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/stop')
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === 'もう止めてあります');

        expect(siteQrAudits())->toHaveCount(1);
    });

    it('止めた現場でも止められる', function (): void {
        $this->site->forceFill(['stopped_at' => now()])->save();

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/stop')->assertRedirect();

        expect($this->qr->refresh()->token_hash)->toBeNull();
    });

    it('別の現場の QR・無い QR は 404 で、何も変えない', function (): void {
        $other = Site::factory()->create();
        $hash = $this->qr->token_hash;

        $this->post('/ops/sites/'.$other->id.'/qrs/'.$this->qr->id.'/stop')->assertNotFound();
        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.($this->qr->id + 1).'/stop')->assertNotFound();

        expect($this->qr->refresh()->token_hash)->toBe($hash)
            ->and(siteQrAudits())->toBe([]);
    });
});

describe('現場の詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        $this->site = Site::factory()->create();
    });

    it('割り当てた店と QR（店名・出した日・止めているか）を出し、有効な QR に止める操作を出す', function (): void {
        $active = SiteQr::factory()->create([
            'site_id' => $this->site->id,
            'kitchen_id' => siteQrPublishedKitchen(['name' => '出している弁当'])->id,
            // JST の日付で出す（UTC の 11-30 15:00 は JST の 12-01）
            'issued_at' => CarbonImmutable::parse('2026-11-30 15:00:00', 'UTC'),
        ]);
        $stopped = SiteQr::factory()->create([
            'site_id' => $this->site->id,
            'kitchen_id' => siteQrPublishedKitchen(['name' => '止めた弁当'])->id,
            'token_hash' => null,
            'issued_at' => CarbonImmutable::parse('2026-11-02 00:00:00', 'UTC'),
        ]);

        $response = $this->get('/ops/sites/'.$this->site->id)->assertOk();

        $response->assertSeeInOrder(['割り当てた店と QR', '出している弁当', '2026-12-01', '出しています', '止めた弁当', '2026-11-02', '止めています'])
            ->assertSee('action="'.url('/ops/sites/'.$this->site->id.'/qrs/'.$active->id.'/stop').'"', false)
            ->assertDontSee('/qrs/'.$stopped->id.'/stop', false)
            ->assertDontSee('まだありません');
    });

    it('選べる店は、掲載中で、この現場に有効な QR がまだ無い店だけ（止めた QR の店は選べる）', function (): void {
        $free = siteQrPublishedKitchen(['name' => '選べる弁当']);
        $reissue = siteQrPublishedKitchen(['name' => '出し直す弁当']);
        $taken = siteQrPublishedKitchen(['name' => '出してある弁当']);
        $draft = Kitchen::factory()->create(['name' => '準備の弁当']);
        $hidden = siteQrPublishedKitchen(['name' => '下ろした弁当', 'published_at' => null]);
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $taken->id]);
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $reissue->id, 'token_hash' => null]);
        // 別の現場に出してあっても、この現場では選べる
        SiteQr::factory()->create(['kitchen_id' => $free->id]);

        $html = (string) $this->get('/ops/sites/'.$this->site->id)->assertOk()->getContent();

        expect($html)->toContain('action="'.url('/ops/sites/'.$this->site->id.'/qrs').'"')
            ->and($html)->toMatch('#<option value="'.$free->id.'"\s*>選べる弁当</option>#')
            ->and($html)->toMatch('#<option value="'.$reissue->id.'"\s*>出し直す弁当</option>#')
            ->and($html)->not->toContain('<option value="'.$taken->id.'"')
            ->and($html)->not->toContain('<option value="'.$draft->id.'"')
            ->and($html)->not->toContain('<option value="'.$hidden->id.'"');
    });

    it('QR も選べる店も無ければ、無いと出し、出す form を出さない', function (): void {
        Kitchen::factory()->create(['name' => '準備の弁当']);

        $this->get('/ops/sites/'.$this->site->id)
            ->assertOk()
            ->assertSee('まだありません')
            ->assertSee('割り当てられる掲載中の店がありません')
            ->assertDontSee('action="'.url('/ops/sites/'.$this->site->id.'/qrs').'"', false);
    });

    it('止めた現場には出す form を出さない', function (): void {
        siteQrPublishedKitchen();
        $this->site->forceFill(['stopped_at' => now()])->save();

        $this->get('/ops/sites/'.$this->site->id)
            ->assertOk()
            ->assertSee('止めた現場には QR を出せません')
            ->assertDontSee('action="'.url('/ops/sites/'.$this->site->id.'/qrs').'"', false);
    });

    it('断ったときは、その文を選ぶ欄の下に出す', function (): void {
        $kitchen = siteQrPublishedKitchen(['name' => '二度目の弁当']);
        siteQrIssue($this->site, $kitchen->id)->assertOk();
        // 2 枚目の店とは別に、選べる店を置いておく（form が出る形）
        siteQrPublishedKitchen(['name' => '選べる弁当']);

        $this->followingRedirects()
            ->from('/ops/sites/'.$this->site->id)
            ->post('/ops/sites/'.$this->site->id.'/qrs', ['kitchen_id' => $kitchen->id])
            ->assertOk()
            ->assertSee('＊この店の QR はもう出してあります')
            ->assertSee('aria-invalid="true"', false);
    });

    it('断って戻したときは、選んだ店を選んだままにする', function (): void {
        config(['hirutasu.launched' => true]);
        $refused = siteQrPublishedKitchen(['name' => '断られる弁当']);
        $other = siteQrPublishedKitchen(['name' => '選べる弁当']);

        $html = (string) $this->followingRedirects()
            ->from('/ops/sites/'.$this->site->id)
            ->post('/ops/sites/'.$this->site->id.'/qrs', ['kitchen_id' => (string) $refused->id])
            ->assertOk()
            ->assertSee('＊取り決め・許可・保険がそろっていないので出せません')
            ->getContent();

        expect($html)->toMatch('#<option value="'.$refused->id.'"\s*selected\s*>断られる弁当</option>#')
            ->and($html)->toMatch('#<option value="'.$other->id.'"\s*>選べる弁当</option>#')
            ->and(SiteQr::query()->count())->toBe(0);
    });

    it('札の画面の URL と QR は、詳細の画面に出さない', function (): void {
        $kitchen = siteQrPublishedKitchen();
        $token = (string) siteQrTokenFrom(siteQrIssue($this->site, $kitchen->id)->assertOk());

        $this->get('/ops/sites/'.$this->site->id)
            ->assertOk()
            ->assertDontSee($token)
            ->assertDontSee('/g/', false)
            ->assertDontSee('qr-card__qr', false)
            ->assertDontSee('<svg xmlns="http://www.w3.org/2000/svg"', false);
    });
});

describe('CSRF', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');

        // テストの間は CSRF の検査が外れるので、外れない形に差し替える
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    });

    it('token の無い送信は 419 で断り、何も変えない', function (): void {
        $site = Site::factory()->create();
        $kitchen = siteQrPublishedKitchen();
        $qr = SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => siteQrPublishedKitchen(['name' => '別の弁当'])->id]);
        $hash = $qr->token_hash;

        $this->post('/ops/sites/'.$site->id.'/qrs', ['kitchen_id' => $kitchen->id])->assertStatus(419);
        $this->post('/ops/sites/'.$site->id.'/qrs/'.$qr->id.'/stop')->assertStatus(419);

        expect(SiteQr::query()->count())->toBe(1)
            ->and($qr->refresh()->token_hash)->toBe($hash)
            ->and(siteQrAudits())->toBe([]);
    });

    it('token が合えば通る', function (): void {
        $site = Site::factory()->create();
        $kitchen = siteQrPublishedKitchen();

        $this->withSession(['_token' => 'test-token'])
            ->post('/ops/sites/'.$site->id.'/qrs', ['kitchen_id' => $kitchen->id, '_token' => 'test-token'])
            ->assertOk();

        expect(SiteQr::query()->count())->toBe(1);
    });
});
