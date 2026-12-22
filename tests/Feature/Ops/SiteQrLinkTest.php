<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 店と現場を紐づける画面（現場から・店から）と、詳細の見出しの右の入口（admin-design QR-1〜QR-3・S-15・K-12・D-86）。
// 出す中身（行・記号・監査・札）は SiteQrTest で見る。ここは選べる物・行き先・断り。

/**
 * 公開の店。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 */
function siteQrLinkKitchen(string $name, array $over = []): Kitchen
{
    return Kitchen::factory()->create([
        'name' => $name,
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
        ...$over,
    ]);
}

function siteQrLinkDom(TestResponse $response): HTMLDocument
{
    return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
}

/**
 * 紐づける画面の form（送り先・radio の字と値・選んでいる値・エラーの字）。form が無ければ null。
 *
 * @return array{action: string, choices: array<string, string>, checked: string|null, error: string|null}|null
 */
function siteQrLinkForm(TestResponse $response): ?array
{
    $form = siteQrLinkDom($response)->querySelector('.ops-main form');

    if ($form === null) {
        return null;
    }

    $choices = [];
    $checked = null;
    foreach ($form->querySelectorAll('fieldset label') as $label) {
        $input = $label->querySelector('input[type="radio"]');
        $choices[trim((string) $label->textContent)] = (string) $input?->getAttribute('value');
        if ($input?->hasAttribute('checked') === true) {
            $checked = $input->getAttribute('value');
        }
    }

    $error = $form->querySelector('fieldset .error');

    return [
        'action' => (string) $form->getAttribute('action'),
        'choices' => $choices,
        'checked' => $checked,
        'error' => $error !== null ? trim((string) $error->textContent) : null,
    ];
}

/** 見出しの右の緑のボタン（無ければ null）と、画面の緑のボタンの数 */
function siteQrLinkHeadAction(TestResponse $response): array
{
    $dom = siteQrLinkDom($response);
    $action = $dom->querySelector('.ops-head__row a.btn--fill');

    return [
        'text' => $action !== null ? trim((string) $action->textContent) : null,
        'href' => $action?->getAttribute('href'),
        // 確かめのダイアログ（開くまで見えない）の中の塗りのボタンは数えない
        'fills' => $dom->querySelectorAll('.btn--fill')->length - $dom->querySelectorAll('dialog .btn--fill')->length,
    ];
}

beforeEach(function (): void {
    $this->actingAs(Operator::factory()->create(), 'operator');
    config(['app.url' => 'https://hirutasu.example.test']);
});

describe('現場から', function (): void {
    beforeEach(function (): void {
        $this->site = Site::factory()->create(['name' => '木曽福島の現場']);
        $this->path = '/ops/sites/'.$this->site->id.'/qrs/create';
    });

    it('選べるのは、公開の店で、この現場に有効な QR がまだ無いものだけ（止めた QR の店は選べる）。選んで出すと札へ', function (): void {
        $free = siteQrLinkKitchen('あおい弁当');
        $stoppedQr = siteQrLinkKitchen('いずみ弁当');
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $stoppedQr->id, 'token_hash' => null]);
        SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => siteQrLinkKitchen('もう出している弁当')->id]);
        // ほかの現場に紐づいていても選べる
        SiteQr::factory()->create(['kitchen_id' => $free->id]);
        siteQrLinkKitchen('公開していない弁当', ['published_at' => null]);
        siteQrLinkKitchen('止めた弁当', ['status' => KitchenStatus::Suspended, 'suspended_at' => now()]);
        siteQrLinkKitchen('消した弁当', ['deleted_at' => now()]);

        $response = $this->get($this->path)->assertOk();

        $dom = siteQrLinkDom($response);
        expect(trim((string) $dom->querySelector('h1')?->textContent))->toBe('木曽福島の現場に店を紐づける')
            ->and($dom->querySelector('.ops-back')?->getAttribute('href'))->toBe(route('ops.sites.show', $this->site))
            ->and(trim((string) $dom->querySelector('.ops-back')?->textContent))->toBe('木曽福島の現場へ戻る')
            ->and(siteQrLinkForm($response))->toBe([
                'action' => route('ops.sites.qrs.issue', $this->site),
                'choices' => ['あおい弁当' => (string) $free->id, 'いずみ弁当' => (string) $stoppedQr->id],
                // 初めは選ばない
                'checked' => null,
                'error' => null,
            ])
            ->and(siteQrLinkHeadAction($response)['fills'])->toBe(1)
            ->and(trim((string) $dom->querySelector('.ops-actions .btn--fill [x-text]')?->textContent))->toBe('紐づけて QR を出す')
            ->and($dom->querySelector('.ops-actions a')?->getAttribute('href'))->toBe(route('ops.sites.show', $this->site));

        $this->from($this->path)->post('/ops/sites/'.$this->site->id.'/qrs', ['kitchen_id' => (string) $free->id])
            ->assertRedirect(route('ops.sites.qrs.card', [$this->site, SiteQr::query()->where('site_id', $this->site->id)->where('kitchen_id', $free->id)->sole()]));
    });

    it('断って戻ったら、選んだ店を選んだまま理由を出す', function (): void {
        $kitchen = siteQrLinkKitchen('あおい弁当');
        // 画面を開いた後に、ほかの人が現場を止め、送った後に再開した
        $this->site->forceFill(['stopped_at' => now()])->save();
        $this->from($this->path)->post('/ops/sites/'.$this->site->id.'/qrs', ['kitchen_id' => (string) $kitchen->id])
            ->assertRedirect($this->path);
        $this->site->forceFill(['stopped_at' => null])->save();

        expect(siteQrLinkForm($this->get($this->path)->assertOk()))
            ->toMatchArray(['checked' => (string) $kitchen->id, 'error' => '＊止めた現場には QR を出せません']);
    });

    it('止めた現場・紐づけられる店が無いときは、form の代わりに理由を出す', function (): void {
        $response = $this->get($this->path)->assertOk()->assertSee('紐づけられる公開の店がありません');
        expect(siteQrLinkForm($response))->toBeNull();

        siteQrLinkKitchen('あおい弁当');
        $this->site->forceFill(['stopped_at' => now()])->save();

        $response = $this->get($this->path)->assertOk()->assertSee('止めた現場には QR を出せません');
        expect(siteQrLinkForm($response))->toBeNull();
    });
});

describe('店から', function (): void {
    beforeEach(function (): void {
        $this->kitchen = siteQrLinkKitchen('三村商店');
        $this->path = '/ops/kitchens/'.$this->kitchen->id.'/qrs/create';
    });

    it('選べるのは、稼働している現場で、この店の有効な QR がまだ無いものだけ。選んで出すと、現場からと同じ中身で札へ', function (): void {
        $free = Site::factory()->create(['name' => 'あおばの現場']);
        $stoppedQr = Site::factory()->create(['name' => 'いちょうの現場']);
        SiteQr::factory()->create(['site_id' => $stoppedQr->id, 'kitchen_id' => $this->kitchen->id, 'token_hash' => null]);
        SiteQr::factory()->create(['site_id' => Site::factory()->create(['name' => 'もう紐づけた現場'])->id, 'kitchen_id' => $this->kitchen->id]);
        // ほかの店に紐づいていても選べる
        SiteQr::factory()->create(['site_id' => $free->id]);
        Site::factory()->create(['name' => '止めた現場', 'stopped_at' => now()]);

        $response = $this->get($this->path)->assertOk();

        $dom = siteQrLinkDom($response);
        expect(trim((string) $dom->querySelector('h1')?->textContent))->toBe('三村商店を現場に紐づける')
            ->and($dom->querySelector('.ops-back')?->getAttribute('href'))->toBe(route('ops.kitchens.show', $this->kitchen))
            ->and(trim((string) $dom->querySelector('.ops-back')?->textContent))->toBe('三村商店へ戻る')
            // 店の側の画面なので、メニューは「店」
            ->and(trim((string) $dom->querySelector('.ops-side [aria-current="page"]')?->textContent))->toBe('店')
            ->and(siteQrLinkForm($response))->toBe([
                'action' => route('ops.kitchens.qrs.store', $this->kitchen),
                'choices' => ['あおばの現場' => (string) $free->id, 'いちょうの現場' => (string) $stoppedQr->id],
                'checked' => null,
                'error' => null,
            ]);

        $this->from($this->path)->post('/ops/kitchens/'.$this->kitchen->id.'/qrs', ['site_id' => (string) $free->id])
            ->assertSessionHasNoErrors();

        $qr = SiteQr::query()->where('site_id', $free->id)->where('kitchen_id', $this->kitchen->id)->sole();
        expect($qr->hasCard())->toBeTrue()
            ->and(AuditLog::query()->where('target_type', 'site_qr')->sole()->metadata)
            ->toEqual(['detail' => ['siteId' => $free->id, 'kitchenId' => $this->kitchen->id, 'reissued' => false]]);
        $this->get(route('ops.sites.qrs.card', [$free, $qr]))->assertOk()->assertSee('あおばの現場');
    });

    it('断ったら何も書かず、この画面へ戻して理由を出す', function (Closure $siteId, string $message): void {
        $id = $siteId($this);
        $before = SiteQr::query()->pluck('token_hash', 'id')->all();

        $this->from($this->path)->post('/ops/kitchens/'.$this->kitchen->id.'/qrs', ['site_id' => (string) $id])
            ->assertRedirect($this->path)
            ->assertSessionHasErrors(['site_id' => $message]);

        expect(SiteQr::query()->pluck('token_hash', 'id')->all())->toBe($before)
            ->and(AuditLog::query()->where('target_type', 'site_qr')->count())->toBe(0);
    })->with([
        '止めた現場' => [fn (): int => Site::factory()->create(['stopped_at' => now()])->id, '止めた現場には QR を出せません'],
        'もう有効な QR がある' => [fn ($test): int => SiteQr::factory()->create(['kitchen_id' => $test->kitchen->id])->site_id, 'もう紐づけてあります'],
        '無い現場の id' => [fn (): int => Site::query()->max('id') + 1, '現場を選んでください'],
    ]);

    it('公開でない店は、画面に理由を出して選ばせず、送っても断る', function (): void {
        $hidden = siteQrLinkKitchen('準備中の弁当', ['published_at' => null]);
        $site = Site::factory()->create();

        $response = $this->get('/ops/kitchens/'.$hidden->id.'/qrs/create')->assertOk()->assertSee('公開でない店には QR を出せません');
        expect(siteQrLinkForm($response))->toBeNull();

        $this->from('/ops/kitchens/'.$hidden->id.'/qrs/create')->post('/ops/kitchens/'.$hidden->id.'/qrs', ['site_id' => (string) $site->id])
            ->assertSessionHasErrors(['site_id' => '公開でない店には QR を出せません']);

        expect(SiteQr::query()->count())->toBe(0);
    });

    it('消した店・数でない店の id は 404', function (): void {
        $gone = siteQrLinkKitchen('消した弁当', ['deleted_at' => now()]);
        $site = Site::factory()->create();

        $this->get('/ops/kitchens/'.$gone->id.'/qrs/create')->assertNotFound();
        $this->post('/ops/kitchens/'.$gone->id.'/qrs', ['site_id' => (string) $site->id])->assertNotFound();
        $this->get('/ops/kitchens/abc/qrs/create')->assertNotFound();

        expect(SiteQr::query()->count())->toBe(0);
    });
});

describe('詳細の見出しの右', function (): void {
    it('現場の詳細に「店を紐づける」。止めた現場・紐づけられる店が無いときは出さず、担当店舗に理由を書く', function (): void {
        $site = Site::factory()->create();
        $reason = fn (TestResponse $response): string => trim((string) siteQrLinkDom($response)->querySelector('section[aria-labelledby="site-kitchens"] > p.lead:last-child')?->textContent);

        $response = $this->get('/ops/sites/'.$site->id)->assertOk();
        expect(siteQrLinkHeadAction($response))->toBe(['text' => null, 'href' => null, 'fills' => 0])
            ->and($reason($response))->toBe('紐づけられる公開の店がありません');

        siteQrLinkKitchen('あおい弁当');
        expect(siteQrLinkHeadAction($this->get('/ops/sites/'.$site->id)->assertOk()))
            ->toBe(['text' => '店を紐づける', 'href' => route('ops.sites.qrs.create', $site), 'fills' => 1]);

        $site->forceFill(['stopped_at' => now()])->save();
        $response = $this->get('/ops/sites/'.$site->id)->assertOk();
        expect(siteQrLinkHeadAction($response)['text'])->toBeNull()
            ->and($reason($response))->toBe('止めた現場には QR を出せません');
    });

    it('担当店舗が 1 つあれば、ほかに紐づけられる店があっても「店を紐づける」を出さない（理由も書かない）。QR を止めるとまた出す', function (): void {
        $site = Site::factory()->create();
        $qr = SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => siteQrLinkKitchen('あおい弁当')->id]);

        // 公開の店が担当店舗だけのとき（紐づけられる店が無い形）でも、理由は書かない
        $this->get('/ops/sites/'.$site->id)->assertOk()->assertDontSee('紐づけられる公開の店がありません');

        siteQrLinkKitchen('ほかの弁当');
        expect(siteQrLinkHeadAction($this->get('/ops/sites/'.$site->id)->assertOk())['text'])->toBeNull();

        $qr->forceFill(['token_hash' => null])->save();
        expect(siteQrLinkHeadAction($this->get('/ops/sites/'.$site->id)->assertOk())['text'])->toBe('店を紐づける');
    });

    it('店の詳細の「現場に紐づける」は、公開の店にだけ出す', function (): void {
        $published = siteQrLinkKitchen('三村商店');
        $hidden = siteQrLinkKitchen('準備中の弁当', ['published_at' => null]);

        expect(siteQrLinkHeadAction($this->get('/ops/kitchens/'.$published->id)->assertOk()))
            ->toBe(['text' => '現場に紐づける', 'href' => route('ops.kitchens.qrs.create', $published), 'fills' => 1])
            ->and(siteQrLinkHeadAction($this->get('/ops/kitchens/'.$hidden->id)->assertOk()))
            ->toBe(['text' => null, 'href' => null, 'fills' => 0]);
    });
});
