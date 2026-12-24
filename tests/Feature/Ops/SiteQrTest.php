<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Operator;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\Qr\QrSvg;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 現場に店を紐づけて QR を出す・出し直す・止める・札（設計書 §6-1 O-2・O-3・O-4・O-1b・D-38・D-84・D-86・§10-3・admin-design §5-4・S-11〜S-15）。
// 紐づける画面は SiteQrLinkTest。

/**
 * 公開（APPROVED・公開・削除なし）の店。over で一部を替える。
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

/** 紐づける画面から QR を出す（断られたときに紐づける画面へ戻すので、そこから送った形にする） */
function siteQrIssue(Site $site, mixed $kitchenId): TestResponse
{
    return test()->from('/ops/sites/'.$site->id.'/qrs/create')->post('/ops/sites/'.$site->id.'/qrs', ['kitchen_id' => $kitchenId]);
}

function siteQrCardPath(SiteQr $qr): string
{
    return '/ops/sites/'.$qr->site_id.'/qrs/'.$qr->id.'/card';
}

/** 札の画面を開き、URL のトークンを返す */
function siteQrCardToken(SiteQr $qr): string
{
    $response = test()->get(siteQrCardPath($qr))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $token = siteQrTokenFrom($response);
    expect($token)->not->toBeNull();

    return (string) $token;
}

/** 注文者の入口（/g/{token}）を開く。開ければ 200、使えないトークンは 404 */
function siteQrGuestStatus(string $token): int
{
    return test()->get('/g/'.$token)->getStatusCode();
}

/**
 * 現場の詳細の「担当店舗」の枠（店・注文できない理由の字と、QR の操作）と、表の下の切り替えのリンクの字。DOM から読む。
 *
 * @return array{rows: list<array{shop: string, state: string|null, card: string|null, forms: list<string>}>, toggle: string|null}
 */
function siteQrDetail(TestResponse $response): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $section = $dom->querySelector('section[aria-labelledby="site-kitchens"]');
    $rows = [];

    foreach ($section?->querySelectorAll('li.ops-qr') ?? [] as $item) {
        $forms = [];
        foreach ($item->querySelectorAll('form') as $form) {
            $forms[] = (string) $form->getAttribute('action');
        }
        $rows[] = [
            'shop' => trim((string) $item->querySelector('h3')?->textContent),
            'state' => $item->querySelector('.ops-qr__state') !== null ? trim((string) $item->querySelector('.ops-qr__state')->textContent) : null,
            'card' => $item->querySelector('a.ops-qr__print')?->getAttribute('href'),
            'forms' => $forms,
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

    it('行を作り、ハッシュと暗号文を持ち、監査を 1 行書いて札の画面へ送る。札は読み直しても出て、その URL で注文者の入口が開く', function (): void {
        Seller::factory()->create(['valid_from' => now()->subDay()]);

        $response = $this->post('/ops/sites/'.$this->site->id.'/qrs', ['kitchen_id' => (string) $this->kitchen->id]);

        $qr = SiteQr::query()->sole();
        $response->assertRedirect(siteQrCardPath($qr));

        $token = siteQrCardToken($qr);
        // 読み直しても同じ札
        expect(siteQrCardToken($qr))->toBe($token);

        expect($qr->site_id)->toBe($this->site->id)
            ->and($qr->kitchen_id)->toBe($this->kitchen->id)
            ->and($qr->receipt_code)->toBe('A')
            ->and($qr->token_hash)->toBe(app(Tokens::class)->hash($token))
            ->and($qr->token_encrypted)->toBe($token)
            ->and($qr->issued_at)->not->toBeNull();

        // DB の生の値は平文でない。配列と JSON にも出さない
        $raw = (string) DB::table('site_qrs')->where('id', $qr->id)->value('token_encrypted');
        expect($raw)->not->toBe('')
            ->and($raw)->not->toContain($token)
            ->and($qr->toArray())->not->toHaveKey('token_encrypted')
            ->and($qr->toJson())->not->toContain($token);

        $audits = siteQrAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site_qr.issued')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $qr->id)
            // metadata は決まった形と丸ごと比べる（トークンもハッシュも書かない）
            ->and($audits[0]->metadata)->toEqual(['detail' => ['siteId' => $this->site->id, 'kitchenId' => $this->kitchen->id, 'reissued' => false]]);

        // URL を session に置かない
        expect(json_encode(session()->all()))->not->toContain($token);

        expect(siteQrGuestStatus($token))->toBe(200);
    });

    it('同じ現場 × 店の 2 枚目は断り、行も監査も増やさない', function (): void {
        siteQrIssue($this->site, $this->kitchen->id)->assertRedirect();
        $hash = SiteQr::query()->sole()->token_hash;

        siteQrIssue($this->site, $this->kitchen->id)
            ->assertRedirect('/ops/sites/'.$this->site->id.'/qrs/create')
            ->assertSessionHasErrors(['kitchen_id' => 'もう紐づけてあります']);

        expect(SiteQr::query()->count())->toBe(1)
            ->and(SiteQr::query()->sole()->token_hash)->toBe($hash)
            ->and(siteQrAudits())->toHaveCount(1);
    });

    it('止めた QR の組にもう一度出すと、同じ行に新しいトークンを書き、再発行と監査に残す', function (): void {
        $qr = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $this->kitchen->id, 'receipt_code' => 'K', 'token_hash' => null, 'issued_at' => CarbonImmutable::parse('2026-11-01 00:00:00')]);

        siteQrIssue($this->site, $this->kitchen->id)->assertRedirect(siteQrCardPath($qr));
        $token = siteQrCardToken($qr);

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

        siteQrIssue($this->site, $this->kitchen->id)->assertRedirect();

        expect(SiteQr::query()->where('site_id', $this->site->id)->where('kitchen_id', $this->kitchen->id)->sole()->receipt_code)->toBe('F');
    });

    it('公開でない店は断り、何も書かない', function (Closure $make): void {
        siteQrIssue($this->site, $make())
            ->assertRedirect('/ops/sites/'.$this->site->id.'/qrs/create')
            ->assertSessionHasErrors(['kitchen_id' => '公開でない店には QR を出せません']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    })->with([
        '公開していない（APPROVED で published_at が無い）' => [fn (): int => siteQrPublishedKitchen(['published_at' => null])->id],
        '止めた（SUSPENDED）' => [fn (): int => siteQrPublishedKitchen(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->id],
    ]);

    it('数でない値は断る', function (): void {
        siteQrIssue($this->site, 'abc')
            ->assertRedirect('/ops/sites/'.$this->site->id.'/qrs/create')
            ->assertSessionHasErrors(['kitchen_id' => '店を選んでください']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    });

    it('止めた現場には出さない', function (): void {
        $this->site->forceFill(['stopped_at' => now()])->save();

        siteQrIssue($this->site, $this->kitchen->id)
            ->assertRedirect('/ops/sites/'.$this->site->id.'/qrs/create')
            ->assertSessionHasErrors(['kitchen_id' => '止めた現場には QR を出せません']);

        expect(SiteQr::query()->count())->toBe(0)
            ->and(siteQrAudits())->toBe([]);
    });

    it('launched=true でも、取り決め・許可・保険を見ずに QR を出す（D-84）', function (): void {
        config(['hirutasu.launched' => true]);

        siteQrIssue($this->site, $this->kitchen->id)->assertRedirect()->assertSessionHasNoErrors();

        expect(SiteQr::query()->sole()->kitchen_id)->toBe($this->kitchen->id)
            ->and(siteQrAudits())->toHaveCount(1);
    });
});

describe('札', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        $this->site = Site::factory()->create(['name' => '木曽福島の現場']);
        siteQrIssue($this->site, siteQrPublishedKitchen()->id);
        $this->qr = SiteQr::query()->sole();
    });

    it('札に現場名・店名・QR の svg・https:// を外した URL を載せる。URL は APP_URL の下で注文者のメニューの route に当たり、監査にもログにも出さない', function (): void {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        $auditsBefore = count(siteQrAudits());
        // 末尾の / は 1 つにそろえる
        config(['app.url' => 'https://hirutasu.example.test/']);

        $response = $this->get(siteQrCardPath($this->qr))->assertOk();
        $token = (string) siteQrTokenFrom($response);
        $url = 'https://hirutasu.example.test/g/'.$token;

        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $card = $dom->querySelector('article.qr-card');
        expect($card?->querySelector('img.qr-card__logo')?->getAttribute('alt'))->toBe('ひるたす')
            ->and(trim((string) $card?->querySelector('.qr-card__site')?->textContent))->toBe('木曽福島の現場')
            ->and(trim((string) $card?->querySelector('.qr-card__shop')?->textContent))->toBe('木曽の弁当')
            // 札の字は https:// を外す（QR の中身は https のまま）
            ->and(trim((string) $card?->querySelector('.qr-card__url')?->textContent))->toBe('hirutasu.example.test/g/'.$token)
            ->and($card?->querySelector('.qr-card__qr[role="img"] > svg'))->not->toBeNull()
            // 札の中に、その URL から作った svg がそのまま入る（img や外のファイルにしない）
            ->and((string) $response->getContent())->toContain(QrSvg::render($url))
            // 「印刷する」（JS が動くときだけ出す）と「現場へ戻る」
            ->and(trim((string) $dom->querySelector('.qr-card-tools [hidden] button')?->textContent))->toBe('印刷する')
            ->and($dom->querySelector('.qr-card-tools > a')?->getAttribute('href'))->toBe(route('ops.sites.show', $this->site));

        $route = Route::getRoutes()->match(Request::create($url, 'GET'));
        expect($route->getName())->toBe('public.guest.menu')
            ->and($route->parameter('token'))->toBe($token);

        // 開いても監査を書かない。URL を監査にもログにも出さない
        expect(siteQrAudits())->toHaveCount($auditsBefore)
            ->and(json_encode(AuditLog::query()->get()->toArray()))->not->toContain($token)
            ->and(implode("\n", $logged))->not->toContain($token);
    });

    it('止めると暗号文も消え、札は 404', function (): void {
        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/stop')->assertRedirect();

        expect($this->qr->refresh()->token_hash)->toBeNull()
            ->and(DB::table('site_qrs')->where('id', $this->qr->id)->value('token_encrypted'))->toBeNull();

        $this->get(siteQrCardPath($this->qr))->assertNotFound();
    });

    it('暗号文を持たない今ある QR は札を開けない（404）', function (): void {
        $legacy = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen()->id]);

        $this->get(siteQrCardPath($legacy))->assertNotFound();
    });

    it('別の現場の QR の id・無い QR は 404。ログインしていなければ入れない', function (): void {
        $other = Site::factory()->create();

        $this->get('/ops/sites/'.$other->id.'/qrs/'.$this->qr->id.'/card')->assertNotFound();
        $this->get('/ops/sites/'.$this->site->id.'/qrs/'.($this->qr->id + 1).'/card')->assertNotFound();

        auth('operator')->logout();
        $this->get(siteQrCardPath($this->qr))->assertRedirect('/ops/login');
    });
});

describe('チラシ', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        $this->site = Site::factory()->create(['name' => '木曽福島の現場']);
        siteQrIssue($this->site, siteQrPublishedKitchen()->id);
        $this->qr = SiteQr::query()->sole();
        $this->flyer = '/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/flyer';
    });

    it('チラシに札と同じ QR・現場名と店名を載せ、メニュー例は休んでいない弁当を並び順の上から 3 つ（値段は載せない）', function (): void {
        // 札に出る QR の svg（同じ URL から作った物）
        preg_match('#<svg.*?</svg>#s', (string) strstr((string) $this->get(siteQrCardPath($this->qr))->getContent(), 'qr-card__qr'), $cardQr);

        $items = [];
        foreach ([['四番目', 40, false], ['休みの弁当', 5, true], ['二番目', 20, false], ['一番目', 10, false], ['三番目', 30, false]] as [$name, $order, $resting]) {
            $items[$name] = MenuItem::factory()->create(['kitchen_id' => $this->qr->kitchen_id, 'name' => $name, 'sort_order' => $order, 'is_resting' => $resting, 'unit_price' => 987]);
        }
        MenuItem::factory()->create(['kitchen_id' => siteQrPublishedKitchen()->id, 'name' => '別の店の弁当', 'sort_order' => 1]);
        // 写真は、止めていない物だけ載せる（一番目は有効・二番目は止めた写真）
        $shown = MenuItemImage::factory()->create(['menu_item_id' => $items['一番目']->id, 'kitchen_id' => $this->qr->kitchen_id]);
        MenuItemImage::factory()->create(['menu_item_id' => $items['二番目']->id, 'kitchen_id' => $this->qr->kitchen_id, 'disabled_at' => now()]);

        $response = $this->get($this->flyer)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);

        $names = array_map(fn ($node): string => trim((string) $node->textContent), iterator_to_array($dom->querySelectorAll('.flyer-menu__name')));

        expect($dom->querySelectorAll('article.flyer-page'))->toHaveCount(2)
            ->and((string) $response->getContent())->toContain($cardQr[0])
            ->and(trim((string) $dom->querySelector('.flyer-scan__site')?->textContent))->toBe('木曽福島の現場・木曽の弁当')
            ->and($names)->toBe(['一番目', '二番目', '三番目'])
            ->and(array_map(fn ($node): ?string => $node->getAttribute('src'), iterator_to_array($dom->querySelectorAll('.flyer-menu__photo'))))->toBe([route('public.photo', ['token' => $shown->public_key])])
            ->and((string) $dom->querySelector('.flyer')?->textContent)->not->toContain('987');

        // 現場の詳細と QR の画面から、チラシへ行ける
        $site = HTMLDocument::createFromString((string) $this->get('/ops/sites/'.$this->site->id)->getContent(), LIBXML_NOERROR);
        expect($site->querySelector('a.ops-qr__flyer')?->getAttribute('href'))->toBe(url($this->flyer))
            ->and(trim((string) $site->querySelector('a.ops-qr__flyer')?->textContent))->toBe('チラシ発行')
            ->and(trim((string) $site->querySelector('a.ops-qr__print')?->textContent))->toBe('QR 発行');
    });

    it('弁当が無い店のチラシは、メニュー例の段を出さない', function (): void {
        $dom = HTMLDocument::createFromString((string) $this->get($this->flyer)->assertOk()->getContent(), LIBXML_NOERROR);

        expect($dom->querySelector('.flyer-menu'))->toBeNull();
    });

    it('止めた QR・別の現場の QR の id は 404。ログインしていなければ入れない', function (): void {
        $other = Site::factory()->create();
        $this->get('/ops/sites/'.$other->id.'/qrs/'.$this->qr->id.'/flyer')->assertNotFound();

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/stop')->assertRedirect();
        $this->get($this->flyer)->assertNotFound();

        auth('operator')->logout();
        $this->get($this->flyer)->assertRedirect('/ops/login');
    });
});

describe('出し直す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        Seller::factory()->create(['valid_from' => now()->subDay()]);
        $this->site = Site::factory()->create();
        $this->kitchen = siteQrPublishedKitchen();
        siteQrIssue($this->site, $this->kitchen->id);
        $this->qr = SiteQr::query()->sole();
        $this->token = siteQrCardToken($this->qr);
    });

    it('前の URL は使えなくなり、新しい URL で入れる。記号は変えず、監査は止める・出すの 2 行', function (): void {
        $code = $this->qr->receipt_code;
        $before = count(siteQrAudits());

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/reissue')
            ->assertRedirect(siteQrCardPath($this->qr));

        $token = siteQrCardToken($this->qr);
        $this->qr->refresh();
        expect($token)->not->toBe($this->token)
            ->and(SiteQr::query()->count())->toBe(1)
            ->and($this->qr->receipt_code)->toBe($code)
            ->and($this->qr->token_hash)->toBe(app(Tokens::class)->hash($token))
            ->and(siteQrGuestStatus($this->token))->toBe(404)
            ->and(siteQrGuestStatus($token))->toBe(200);

        $audits = array_slice(siteQrAudits(), $before);
        $detail = ['siteId' => $this->site->id, 'kitchenId' => $this->kitchen->id];
        expect(array_map(fn (AuditLog $log): array => [$log->action, $log->actor_id, $log->target_id, $log->metadata], $audits))->toEqual([
            ['site_qr.stopped', $this->operator->id, (string) $this->qr->id, ['detail' => $detail]],
            ['site_qr.issued', $this->operator->id, (string) $this->qr->id, ['detail' => [...$detail, 'reissued' => true]]],
        ]);
    });

    it('暗号文を持たない今ある QR も、出し直すと札を開ける', function (): void {
        $legacy = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen()->id]);
        $this->get(siteQrCardPath($legacy))->assertNotFound();

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$legacy->id.'/reissue')->assertRedirect(siteQrCardPath($legacy));

        expect(siteQrGuestStatus(siteQrCardToken($legacy)))->toBe(200);
    });

    it('解けない暗号文・今のハッシュと合わない暗号文の QR は、札を出さず（404）、出し直すと札を開ける', function (string $broken): void {
        $other = Tokens::generateQr();
        DB::table('site_qrs')->where('id', $this->qr->id)->update([
            'token_encrypted' => $broken === 'undecryptable' ? 'broken' : Crypt::encryptString($other),
        ]);

        $this->get(siteQrCardPath($this->qr))->assertNotFound();

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/reissue')->assertRedirect(siteQrCardPath($this->qr));

        expect(siteQrGuestStatus(siteQrCardToken($this->qr)))->toBe(200);
    })->with(['undecryptable', 'mismatch']);

    it('断ったら何も変えず（前の QR は使えるまま）、現場の詳細へ戻して理由を出す', function (string $case, string $message): void {
        // 断る形にする（broken=true）・戻す（false）
        $set = fn (bool $broken): bool => match ($case) {
            'site' => $this->site->forceFill(['stopped_at' => $broken ? now() : null])->save(),
            'kitchen' => StateWrites::run(fn (): bool => $this->kitchen->forceFill(['published_at' => $broken ? null : now()])->save()),
            'qr' => $this->qr->forceFill(['token_hash' => null, 'token_encrypted' => null])->save(),
        };
        $set(true);
        $hash = $this->qr->token_hash;
        $before = count(siteQrAudits());

        $this->post('/ops/sites/'.$this->site->id.'/qrs/'.$this->qr->id.'/reissue')
            ->assertRedirect('/ops/sites/'.$this->site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === $message && $notice['tone'] === 'alert');

        expect($this->qr->refresh()->token_hash)->toBe($hash)
            ->and(siteQrAudits())->toHaveCount($before);

        if ($case !== 'qr') {
            // 現場か店を戻せば、前の URL のまま入れる
            $set(false);
            expect(siteQrGuestStatus($this->token))->toBe(200);
        }
    })->with([
        '止めた現場' => ['site', '止めた現場には QR を出せません'],
        '公開でない店' => ['kitchen', '公開でない店には QR を出せません'],
        '止めた QR' => ['qr', '止めた QR は出し直せません'],
    ]);

    it('別の現場の QR の id は 404 で、何も変えない', function (): void {
        $other = Site::factory()->create();
        $hash = $this->qr->token_hash;

        $this->post('/ops/sites/'.$other->id.'/qrs/'.$this->qr->id.'/reissue')->assertNotFound();

        expect($this->qr->refresh()->token_hash)->toBe($hash);
    });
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

    it('担当店舗は有効な QR の店だけ（店名・記号・注文・QR 発行。出し直すは QR を出せない物にだけ・止めるは無い）。止めたものは「止めたものも見る」で出し、注文は「不可（QR が停止）」', function (): void {
        $kitchen = siteQrPublishedKitchen(['name' => '出している弁当']);
        siteQrIssue($this->site, $kitchen->id);
        $active = SiteQr::query()->sole();
        $active->forceFill(['receipt_code' => 'H'])->save();
        // 暗号文を持たない今ある QR には「QR 発行」を出さない（QR-7）
        $legacy = SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen(['name' => '前からの弁当'])->id, 'receipt_code' => 'M']);
        SiteQr::factory()->create([
            'site_id' => $this->site->id,
            'kitchen_id' => siteQrPublishedKitchen(['name' => '止めた弁当'])->id,
            'receipt_code' => 'K',
            'token_hash' => null,
        ]);
        // 「止める」は置かない。「出し直す」は、QR を画面に出せない QR にだけ出す（D-93）
        $activeRows = [
            ['shop' => '出している弁当', 'state' => null, 'card' => url(siteQrCardPath($active)), 'forms' => []],
            ['shop' => '前からの弁当', 'state' => null, 'card' => null, 'forms' => [url('/ops/sites/'.$this->site->id.'/qrs/'.$legacy->id.'/reissue')]],
        ];

        $response = $this->get('/ops/sites/'.$this->site->id)->assertOk();

        expect(siteQrDetail($response))->toBe(['rows' => $activeRows, 'toggle' => '止めたものも見る']);
        // 出した日は出さない（S-18）。店名は店の詳細へ
        $response->assertSee('href="'.route('ops.kitchens.show', $kitchen).'"', false)
            ->assertSee('href="'.url('/ops/sites/'.$this->site->id.'?stopped=1').'"', false)
            ->assertDontSee('出した日');

        expect(siteQrDetail($this->get('/ops/sites/'.$this->site->id.'?stopped=1')->assertOk()))->toBe([
            'rows' => [
                ...$activeRows,
                ['shop' => '止めた弁当', 'state' => '注文不可（QR が停止）', 'card' => null, 'forms' => []],
            ],
            'toggle' => '有効なものだけ見る',
        ]);
    });

    it('開くと有効な QR をそのまま載せる（QR と注文の URL・返事は残させない）。作れない QR と止めた QR には載せない', function (): void {
        siteQrIssue($this->site, siteQrPublishedKitchen(['name' => '出している弁当'])->id);
        $token = siteQrCardToken(SiteQr::query()->sole());
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen(['name' => '前からの弁当'])->id]);
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen(['name' => '止めた弁当'])->id, 'token_hash' => null]);

        $response = $this->get('/ops/sites/'.$this->site->id.'?stopped=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $shown = [];
        foreach ($dom->querySelectorAll('li.ops-qr') as $item) {
            $shown[trim((string) $item->querySelector('h3')?->textContent)] = [
                'qr' => $item->querySelector('.ops-qr__code svg') !== null,
                'url' => $item->querySelector('.ops-qr__url') !== null ? trim((string) $item->querySelector('.ops-qr__url')->textContent) : null,
            ];
        }

        expect($shown)->toBe([
            '出している弁当' => ['qr' => true, 'url' => 'hirutasu.example.test/g/'.$token],
            '前からの弁当' => ['qr' => false, 'url' => null],
            '止めた弁当' => ['qr' => false, 'url' => null],
        ]);
    });

    it('stopped は 1 だけを受け、ほかの値では止めたものを出さない', function (): void {
        SiteQr::factory()->create(['site_id' => $this->site->id, 'token_hash' => null]);

        $response = $this->get('/ops/sites/'.$this->site->id.'?stopped=true')->assertOk();

        expect(siteQrDetail($response))->toBe(['rows' => [], 'toggle' => '止めたものも見る']);
        $response->assertSee('担当店舗はありません');
    });

    it('止めたものが無ければ、切り替えのリンクを出さない', function (): void {
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen()->id]);

        expect(siteQrDetail($this->get('/ops/sites/'.$this->site->id)->assertOk())['toggle'])->toBeNull();
    });

    it('注文できない QR には理由を書く。現場が止まっていれば「注文不可（現場が停止）」、店が公開でなければ「注文不可（店が停止）」（現場が先）。注文できる QR には書かない', function (): void {
        $listed = siteQrPublishedKitchen(['name' => '公開の弁当']);
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $listed->id]);
        foreach ([
            '公開していない弁当' => ['published_at' => null],
            '止めた弁当' => ['status' => KitchenStatus::Suspended, 'suspended_at' => now()],
            '消した弁当' => ['deleted_at' => now()],
        ] as $name => $over) {
            SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrPublishedKitchen(['name' => $name, ...$over])->id]);
        }

        $orders = fn (): array => array_column(siteQrDetail($this->get('/ops/sites/'.$this->site->id)->assertOk())['rows'], 'state', 'shop');

        expect($orders())->toBe([
            '公開の弁当' => null,
            '公開していない弁当' => '注文不可（店が停止）',
            '止めた弁当' => '注文不可（店が停止）',
            '消した弁当' => '注文不可（店が停止）',
        ]);

        // 「出し直す」は、出し直せる形（注文が「可」）の QR にだけ出す（D-93）
        $forms = fn (): array => array_column(siteQrDetail($this->get('/ops/sites/'.$this->site->id)->assertOk())['rows'], 'forms', 'shop');
        $reissue = url('/ops/sites/'.$this->site->id.'/qrs/'.SiteQr::query()->where('kitchen_id', $listed->id)->sole()->id.'/reissue');
        expect($forms())->toBe(['公開の弁当' => [$reissue], '公開していない弁当' => [], '止めた弁当' => [], '消した弁当' => []]);

        $this->site->forceFill(['stopped_at' => now()])->save();

        expect(array_unique($orders()))->toBe(['公開の弁当' => '注文不可（現場が停止）'])
            ->and(array_filter($forms()))->toBe([]);
    });
});
