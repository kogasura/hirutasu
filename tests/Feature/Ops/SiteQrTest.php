<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\Qr\QrSvg;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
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

/**
 * 現場の詳細の「担当店舗」の表の行（店・記号・注文の字と、止める操作の送り先）と、表の下の切り替えのリンクの字。DOM から読む。
 *
 * @return array{rows: list<array{shop: string, code: string, order: string, stop: string|null}>, toggle: string|null}
 */
function siteQrDetail(TestResponse $response): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $section = $dom->querySelector('section[aria-labelledby="site-kitchens"]');
    $rows = [];

    foreach ($section?->querySelectorAll('tbody tr') ?? [] as $tr) {
        $cells = $tr->querySelectorAll('th, td');
        $rows[] = [
            'shop' => trim((string) $cells->item(0)?->textContent),
            'code' => trim((string) $cells->item(1)?->textContent),
            'order' => trim((string) $cells->item(2)?->textContent),
            'stop' => $cells->item(3)?->querySelector('form')?->getAttribute('action'),
        ];
    }

    $toggle = $dom->querySelector('section[aria-labelledby="site-kitchens"] > a');

    return ['rows' => $rows, 'toggle' => $toggle !== null ? trim((string) $toggle->textContent) : null];
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    config(['hirutasu.launched' => false, 'app.url' => 'https://hirutasu.example.test']);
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
            ->and($qr->receipt_code)->toBe('A')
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

    it('止めた QR の組にもう一度出すと、同じ行に新しいハッシュを書き、再発行と監査に残す', function (): void {
        $qr = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $this->kitchen->id, 'receipt_code' => 'K', 'token_hash' => null, 'issued_at' => CarbonImmutable::parse('2026-11-01 00:00:00')]);

        $response = siteQrIssue($this->site, $this->kitchen->id)->assertOk();
        $token = (string) siteQrTokenFrom($response);

        $qr->refresh();
        expect(SiteQr::query()->count())->toBe(1)
            // 記号は出し直しても変えない
            ->and($qr->receipt_code)->toBe('K')
            ->and($qr->token_hash)->toBe(app(Tokens::class)->hash($token))
            ->and($qr->issued_at?->greaterThan(CarbonImmutable::parse('2026-11-01 00:00:00')))->toBeTrue();

        $audits = siteQrAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['siteId' => $this->site->id, 'kitchenId' => $this->kitchen->id, 'reissued' => true]]);
    });

    it('記号は、同じ店と同じ現場の中で重ならない物を配る（止めた QR の物も使い回さない・関わりの無い組とは重なってよい）', function (): void {
        SiteQr::factory()->create(['site_id' => $this->site->id, 'receipt_code' => 'A', 'token_hash' => null]);
        SiteQr::factory()->create(['kitchen_id' => $this->kitchen->id, 'receipt_code' => 'C']);
        SiteQr::factory()->create(['receipt_code' => 'F']);

        siteQrIssue($this->site, $this->kitchen->id)->assertOk();

        expect(SiteQr::query()->where('site_id', $this->site->id)->where('kitchen_id', $this->kitchen->id)->sole()->receipt_code)->toBe('F');
    });

    it('掲載中でない店は断り、何も書かない', function (Closure $make): void {
        siteQrIssue($this->site, $make())
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => '掲載中の店を選んでください']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    })->with([
        '公開していない（APPROVED で published_at が無い）' => [fn (): int => siteQrPublishedKitchen(['published_at' => null])->id],
        '止めた（SUSPENDED）' => [fn (): int => siteQrPublishedKitchen(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->id],
    ]);

    it('数でない値は断る', function (mixed $value): void {
        siteQrIssue($this->site, $value)
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => '店を選んでください']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    })->with([
        '字' => ['abc'],
    ]);

    it('止めた現場には出さない', function (): void {
        $this->site->forceFill(['stopped_at' => now()])->save();

        siteQrIssue($this->site, $this->kitchen->id)
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHasErrors(['kitchen_id' => '止めた現場には QR を出せません']);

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
        '営業許可の期限が切れた' => [['permit_expires_on' => '2020-03-31'], '営業許可の期限が切れています'],
        '保険を確かめた日' => [['insurance_confirmed_at' => null], '保険を確かめた日'],
    ]);
});

describe('止める', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        $this->site = Site::factory()->create();
        $this->kitchen = siteQrPublishedKitchen();
        $this->qr = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $this->kitchen->id]);
    });

    it('ハッシュを消して止め、監査を 1 行書いて詳細へ戻す。押し直しても監査を重ねない', function (): void {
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

        // 押し直しは「もう止めてあります」と出し、監査を重ねない
        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/stop')
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === 'もう止めてあります');

        expect(siteQrAudits())->toHaveCount(1);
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

    it('担当店舗の表は有効な QR の店だけ（店名・記号・注文・止める）。止めたものは「止めたものも見る」で出し、注文は「不可（QR が停止）」', function (): void {
        $kitchen = siteQrPublishedKitchen(['name' => '出している弁当']);
        $active = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $kitchen->id, 'receipt_code' => 'H']);
        SiteQr::factory()->create([
            'site_id' => $this->site->id,
            'kitchen_id' => siteQrPublishedKitchen(['name' => '止めた弁当'])->id,
            'receipt_code' => 'K',
            'token_hash' => null,
        ]);
        $stopUrl = url('/ops/sites/'.$this->site->id.'/qrs/'.$active->id.'/stop');

        $response = $this->get('/ops/sites/'.$this->site->id)->assertOk();

        expect(siteQrDetail($response))->toBe([
            'rows' => [['shop' => '出している弁当', 'code' => 'H', 'order' => '可', 'stop' => $stopUrl]],
            'toggle' => '止めたものも見る',
        ]);
        // 出した日は出さない（S-18）。店名は店の詳細へ
        $response->assertSee('href="'.route('ops.kitchens.show', $kitchen).'"', false)
            ->assertSee('href="'.url('/ops/sites/'.$this->site->id.'?stopped=1').'"', false)
            ->assertDontSee('出した日');

        expect(siteQrDetail($this->get('/ops/sites/'.$this->site->id.'?stopped=1')->assertOk()))->toBe([
            'rows' => [
                ['shop' => '出している弁当', 'code' => 'H', 'order' => '可', 'stop' => $stopUrl],
                ['shop' => '止めた弁当', 'code' => 'K', 'order' => '不可（QR が停止）', 'stop' => null],
            ],
            'toggle' => '有効なものだけ見る',
        ]);
    });

    it('stopped は 1 だけを受け、ほかの値では止めたものを出さない', function (): void {
        SiteQr::factory()->create(['site_id' => $this->site->id, 'token_hash' => null]);

        $response = $this->get('/ops/sites/'.$this->site->id.'?stopped=true')->assertOk();

        expect(siteQrDetail($response))->toBe(['rows' => [], 'toggle' => '止めたものも見る']);
        $response->assertSee('担当店舗はまだありません');
    });

    it('止めたものが無ければ、切り替えのリンクを出さない', function (): void {
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen()->id]);

        expect(siteQrDetail($this->get('/ops/sites/'.$this->site->id)->assertOk())['toggle'])->toBeNull();
    });

    it('注文の列は、現場が止まっていれば「不可（現場が停止）」、店が掲載中でなければ「不可（店が停止）」（現場が先）', function (): void {
        $listed = siteQrPublishedKitchen(['name' => '掲載中の弁当']);
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $listed->id]);
        foreach ([
            '公開していない弁当' => ['published_at' => null],
            '止めた弁当' => ['status' => KitchenStatus::Suspended, 'suspended_at' => now()],
            '消した弁当' => ['deleted_at' => now()],
        ] as $name => $over) {
            SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen(['name' => $name, ...$over])->id]);
        }

        $orders = fn (): array => array_column(siteQrDetail($this->get('/ops/sites/'.$this->site->id)->assertOk())['rows'], 'order', 'shop');

        expect($orders())->toBe([
            '掲載中の弁当' => '可',
            '公開していない弁当' => '不可（店が停止）',
            '止めた弁当' => '不可（店が停止）',
            '消した弁当' => '不可（店が停止）',
        ]);

        $this->site->forceFill(['stopped_at' => now()])->save();

        expect(array_unique($orders()))->toBe(['掲載中の弁当' => '不可（現場が停止）']);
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
