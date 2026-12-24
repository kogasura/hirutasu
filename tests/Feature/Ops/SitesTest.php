<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 現場の一覧・作る・直す・止める／再開（設計書 §13-2・§6-1 O-1・O-1b・O-5）。

/**
 * 正しい入力。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function sitesInput(array $over = []): array
{
    return [
        'name' => '丸の内の現場',
        'prefecture' => '13',
        'address' => '千代田区丸の内 2-2-2',
        'delivery_note' => '南の門の前に置く',
        'markup' => '150',
        ...$over,
    ];
}

/**
 * 現場の監査の行（書いた順）。
 *
 * @return list<AuditLog>
 */
function sitesAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'site')->orderBy('id')->get()->all();
}

/**
 * 現場の一覧の表の行（現場名・状態・担当店舗・住所の字）。DOM から読む。
 *
 * @return list<list<string>>
 */
function sitesRows(TestResponse $response): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $rows = [];

    foreach ($dom->querySelectorAll('.ops-table tbody tr') as $tr) {
        $cells = [];
        foreach ($tr->querySelectorAll('th, td') as $cell) {
            $cells[] = trim((string) $cell->textContent);
        }
        $rows[] = $cells;
    }

    return $rows;
}

/**
 * 現場の詳細の「現場の情報」の項目（項目名 => 字）。DOM から読む。
 *
 * @return array<string, string>
 */
function sitesInfo(TestResponse $response): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $items = [];

    foreach ($dom->querySelectorAll('section[aria-labelledby="site-info"] .ops-dl > div') as $row) {
        $items[trim((string) $row->querySelector('dt')?->textContent)] = trim((string) preg_replace('/\s+/u', ' ', (string) $row->querySelector('dd')?->textContent));
    }

    return $items;
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('表に現場名・状態・担当店舗・住所を出し、現場名から詳細へ行ける。担当店舗は QR が有効な店だけを、割り当てた順で縮める', function (): void {
        $none = Site::factory()->create(['name' => '大阪の現場', 'prefecture' => 27, 'address' => '北区梅田 1-1']);
        $one = Site::factory()->create(['name' => '札幌の現場', 'prefecture' => 1, 'address' => '中央区 2-2', 'stopped_at' => now()]);
        $many = Site::factory()->create(['name' => '木曽の現場', 'prefecture' => 20, 'address' => '木曽郡木曽町 3-3']);

        // 止めた QR の店は数えない
        SiteQr::factory()->create(['site_id' => $none->id, 'kitchen_id' => Kitchen::factory()->create(['name' => '止めた弁当'])->id, 'token_hash' => null]);
        SiteQr::factory()->create(['site_id' => $one->id, 'kitchen_id' => Kitchen::factory()->create(['name' => '三村商店'])->id]);
        foreach (['先の弁当', '次の弁当', '後の弁当'] as $name) {
            SiteQr::factory()->create(['site_id' => $many->id, 'kitchen_id' => Kitchen::factory()->create(['name' => $name])->id]);
        }

        $response = $this->get('/ops/sites')->assertOk();

        expect(sitesRows($response))->toBe([
            ['大阪の現場', '稼働', 'なし', '大阪府北区梅田 1-1'],
            ['札幌の現場', '停止', '三村商店', '北海道中央区 2-2'],
            ['木曽の現場', '稼働', '先の弁当、ほか 2 店', '長野県木曽郡木曽町 3-3'],
        ]);
        $response->assertSee('href="'.route('ops.sites.show', $many).'"', false)
            ->assertSee('href="'.route('ops.sites.create').'"', false);
    });

    it('現場が増えても、引くクエリの数は増えない', function (): void {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/ops/sites')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        SiteQr::factory()->create();
        $one = $count();

        SiteQr::factory()->count(3)->create();

        expect($count())->toBe($one);
    });

    it('絞り込みは、現場名と住所（都道府県名＋住所）の部分一致・状態・担当店舗で効き、条件は全部を満たす物。入れた値はフォームに残す', function (): void {
        $kiso = Site::factory()->create(['name' => '木曽の現場 ABC', 'prefecture' => 20, 'address' => '木曽郡木曽町 3-3']);
        Site::factory()->create(['name' => '大阪の現場', 'prefecture' => 27, 'address' => '北区梅田 1-1', 'stopped_at' => now()]);
        $sapporo = Site::factory()->create(['name' => '札幌の現場', 'prefecture' => 1, 'address' => '中央区 2-2']);
        $shop = Kitchen::factory()->create(['name' => '三村商店']);
        SiteQr::factory()->create(['site_id' => $kiso->id, 'kitchen_id' => $shop->id]);
        SiteQr::factory()->create(['site_id' => $sapporo->id, 'kitchen_id' => $shop->id]);
        // 止めた QR の店は担当店舗に入らない
        SiteQr::factory()->create(['site_id' => $sapporo->id, 'kitchen_id' => Kitchen::factory()->create()->id, 'token_hash' => null]);

        $names = fn (string $query): array => array_column(sitesRows($this->get('/ops/sites?'.$query)->assertOk()), 0);

        expect($names('name=abc'))->toBe(['木曽の現場 ABC'])
            // LIKE の % は字のまま比べる
            ->and($names('name=%25'))->toBe([])
            ->and($names('address='.urlencode('長野県木曽')))->toBe(['木曽の現場 ABC'])
            ->and($names('status=stopped'))->toBe(['大阪の現場'])
            ->and($names('kitchen=none'))->toBe(['大阪の現場'])
            ->and($names('kitchen='.$shop->id))->toBe(['木曽の現場 ABC', '札幌の現場'])
            ->and($names('kitchen='.$shop->id.'&address='.urlencode('中央')))->toBe(['札幌の現場']);

        $this->get('/ops/sites?name='.urlencode('札幌').'&kitchen='.$shop->id)->assertOk()
            ->assertSee('value="札幌"', false)
            ->assertSee('<option value="'.$shop->id.'" selected>三村商店</option>', false)
            ->assertSee('条件を消す');
    });

    it('20 件ずつ送り、ページのリンクは条件を引き継ぐ。範囲の外の page は最後のページを出す', function (): void {
        Site::factory()->count(21)->sequence(fn (Sequence $sequence): array => ['name' => sprintf('木曽の現場 %02d', $sequence->index + 1)])->create();
        Site::factory()->create(['name' => '大阪の現場']);

        $first = $this->get('/ops/sites?name='.urlencode('木曽'))->assertOk()->assertSee('全 21 件中 1〜20 件');
        $next = HTMLDocument::createFromString((string) $first->getContent(), LIBXML_NOERROR)
            ->querySelector('nav[aria-label="ページ送り"] a[rel="next"]')?->getAttribute('href');

        expect(sitesRows($first))->toHaveCount(20)
            ->and($next)->toBe(route('ops.sites.index', ['name' => '木曽', 'page' => 2]));

        foreach ([(string) $next, '/ops/sites?name='.urlencode('木曽').'&page=9'] as $url) {
            $response = $this->get($url)->assertOk()
                ->assertSee('全 21 件中 21〜21 件')
                ->assertSee('<span aria-current="page">2</span>', false);
            expect(array_column(sitesRows($response), 0))->toBe(['木曽の現場 21']);
        }

        // 1 ページに収まるときは、件数だけでページのリンクは出さない
        $this->get('/ops/sites?name='.urlencode('大阪'))->assertOk()
            ->assertSee('全 1 件中 1〜1 件')
            ->assertDontSee('aria-label="ページ送り"', false);
    });

    it('知らない値（無い店・知らない状態・配列・長すぎる字・変な page）は落とさず、条件が無いのと同じに扱う', function (string $query): void {
        Site::factory()->create(['name' => '木曽の現場', 'stopped_at' => now()]);
        Site::factory()->create(['name' => '大阪の現場']);

        $response = $this->get('/ops/sites?'.$query)->assertOk();

        expect(array_column(sitesRows($response), 0))->toBe(['木曽の現場', '大阪の現場']);
        $response->assertDontSee('条件を消す');
    })->with([
        '無い店' => ['kitchen=999999'],
        '知らない状態' => ['status=all'],
        '配列' => ['name[]=木曽&status[]=stopped'],
        '長すぎる字' => ['address='.str_repeat('a', 256)],
        '数でない page' => ['page=abc'],
        '大きすぎる page' => ['page='.PHP_INT_MAX],
    ]);

    it('条件に合う現場が無ければ、フォームを残して「条件に合う現場はありません」。現場が 1 つも無いときは「まだありません」', function (): void {
        $this->get('/ops/sites?name='.urlencode('福岡'))->assertOk()
            ->assertSee('現場はまだありません')
            ->assertDontSee('<form class="ops-filter"', false);

        Site::factory()->create(['name' => '木曽の現場']);

        $response = $this->get('/ops/sites?name='.urlencode('福岡'))->assertOk()
            ->assertSee('条件に合う現場はありません')
            ->assertSee('<form class="ops-filter"', false)
            ->assertDontSee('現場はまだありません');

        expect(sitesRows($response))->toBe([]);
    });
});

describe('作る', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('現場を作り、監査を 1 行書いて詳細へ戻す', function (): void {
        $response = $this->post('/ops/sites', sitesInput());

        $site = Site::query()->sole();
        $response->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === '現場を作りました');

        expect($site->name)->toBe('丸の内の現場')
            ->and($site->prefecture)->toBe(13)
            ->and($site->address)->toBe('千代田区丸の内 2-2-2')
            ->and($site->delivery_note)->toBe('南の門の前に置く')
            ->and($site->markup)->toBe(150)
            ->and($site->stopped_at)->toBeNull();

        // metadata は MySQL の JSON の列なので、キーの並びは保たれない。並びを見ない toEqual で比べる
        // 名前・住所・申し送りを書かない（決まった形と丸ごと比べる）
        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.created')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['prefecture' => 13, 'markup' => 150]]);
    });

    it('加算額は上限の 10,000 を受ける', function (string $markup, int $expected): void {
        $this->post('/ops/sites', sitesInput(['markup' => $markup]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect(Site::query()->sole()->markup)->toBe($expected);
    })->with([
        ['10000', 10000],
    ]);

    it('「やめる」は、作る画面では一覧へ、直す画面では詳細へ戻る', function (): void {
        $site = Site::factory()->create();
        $cancel = function (string $url): ?string {
            $dom = HTMLDocument::createFromString((string) $this->get($url)->assertOk()->getContent(), LIBXML_NOERROR);

            foreach ($dom->querySelectorAll('form a') as $link) {
                if (trim((string) $link->textContent) === 'やめる') {
                    return $link->getAttribute('href');
                }
            }

            return null;
        };

        expect($cancel('/ops/sites/create'))->toBe(route('ops.sites.index'))
            ->and($cancel('/ops/sites/'.$site->id.'/edit'))->toBe(route('ops.sites.show', $site));
    });

    it('入力が違えば断り、行も監査も作らない', function (string $field, mixed $value): void {
        $this->from('/ops/sites/create')
            ->post('/ops/sites', sitesInput([$field => $value]))
            ->assertRedirect('/ops/sites/create')
            ->assertSessionHasErrors($field);

        expect(Site::query()->count())->toBe(0)
            ->and(sitesAudits())->toBe([]);
    })->with([
        '加算額が 10001' => ['markup', '10001'],
        '現場名に向きを変える字（U+202E）' => ['name', "丸の内\u{202E}の現場"],
    ]);
});

describe('詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('上から担当店舗・現場の情報・止める操作の順に出し、情報は状態・住所・備考・加算額。見出しの横に「修正」', function (): void {
        $site = Site::factory()->create(['name' => '福岡の現場', 'prefecture' => 40, 'address' => '博多区 1-1', 'markup' => 1200, 'delivery_note' => '詰所に渡す']);

        $response = $this->get('/ops/sites/'.$site->id)->assertOk();

        expect(sitesInfo($response))->toBe([
            '状態' => '稼働',
            '住所' => '福岡県博多区 1-1',
            '備考' => '詰所に渡す',
            '加算額' => '1 食 1,200 円',
            'キャンペーンの表示' => 'なし',
        ]);
        $response->assertSeeInOrder(['<h2 class="section-label" id="site-kitchens">担当店舗</h2>', '>現場の情報</h2>', 'action="'.url('/ops/sites/'.$site->id.'/stop').'"'], false)
            ->assertSee('href="'.url('/ops/sites/'.$site->id.'/edit').'"', false)
            ->assertDontSee('/resume', false);
    });

    it('止めた現場は状態を「停止」と出し、再開する操作を出す（備考が無ければ「なし」）', function (): void {
        $site = Site::factory()->create(['delivery_note' => null, 'markup' => 0, 'stopped_at' => now()]);

        $response = $this->get('/ops/sites/'.$site->id)->assertOk();

        expect(sitesInfo($response))->toMatchArray(['状態' => '停止', '備考' => 'なし', '加算額' => '1 食 0 円']);
        $response->assertSee('action="'.url('/ops/sites/'.$site->id.'/resume').'"', false)
            ->assertDontSee('action="'.url('/ops/sites/'.$site->id.'/stop').'"', false);
    });
});

describe('直す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('直して、変わった列の名前と加算額の前後を監査に書く', function (): void {
        $site = Site::factory()->create(['name' => '前の名前', 'prefecture' => 13, 'address' => '前の住所', 'markup' => 100]);

        $this->put('/ops/sites/'.$site->id, sitesInput(['name' => '後の名前', 'prefecture' => '13', 'address' => '後の住所', 'delivery_note' => '', 'markup' => '200']))
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '保存しました');

        $site->refresh();
        expect($site->name)->toBe('後の名前')
            ->and($site->address)->toBe('後の住所')
            ->and($site->delivery_note)->toBeNull()
            ->and($site->markup)->toBe(200);

        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.updated')
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['changed' => ['name', 'address', 'markup'], 'markupFrom' => 100, 'markupTo' => 200]]);
    });

    it('キャンペーンの表示と終わりの日を保存して詳細と修正の画面に出し、チェックを外すと表示をやめる（D-114）', function (): void {
        $site = Site::factory()->create(['markup' => 150]);
        $input = sitesInput(['name' => $site->name, 'address' => $site->address, 'delivery_note' => '']);

        $this->put('/ops/sites/'.$site->id, [...$input, 'campaign_on' => '1', 'campaign_ends_on' => '2027-01-31'])
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHasNoErrors();

        $site->refresh();
        expect($site->campaign_on)->toBeTrue()
            ->and($site->campaign_ends_on)->toBe('2027-01-31')
            ->and(sitesInfo($this->get('/ops/sites/'.$site->id)->assertOk())['キャンペーンの表示'])->toBe('あり（2027/01/31 まで）')
            ->and(sitesAudits()[0]->metadata)->toEqual(['detail' => ['changed' => ['campaign_on', 'campaign_ends_on']]]);

        $this->get('/ops/sites/'.$site->id.'/edit')->assertOk()
            ->assertSee('name="campaign_on" value="1" checked', false)
            ->assertSee('value="2027-01-31"', false);

        // チェックの無い送り（外した）は、表示をやめる。終わりの日が日付でなければ断る
        $this->put('/ops/sites/'.$site->id, [...$input, 'campaign_ends_on' => ''])->assertSessionHasNoErrors();
        $this->put('/ops/sites/'.$site->id, [...$input, 'campaign_on' => '1', 'campaign_ends_on' => '1/31'])
            ->assertSessionHasErrors(['campaign_ends_on' => '終わりの日を選び直してください']);

        $site->refresh();
        expect($site->campaign_on)->toBeFalse()
            ->and($site->campaign_ends_on)->toBeNull();
    });
});

describe('止める・再開', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('止めると stopped_at を立て、監査を 1 行書く。押し直しても重ねない。ほかの現場は変えない', function (): void {
        $site = Site::factory()->create();
        $other = Site::factory()->create();
        $this->travelTo('2026-12-10 03:04:05');

        $this->post('/ops/sites/'.$site->id.'/stop')
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === '現場を停止しました');

        expect($site->refresh()->stopped_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05');

        $this->travelTo('2026-12-10 05:00:00');
        $this->post('/ops/sites/'.$site->id.'/stop')->assertRedirect();

        expect($site->refresh()->stopped_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05');

        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.stopped')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($audits[0]->metadata)->toBeNull()
            ->and($other->refresh()->stopped_at)->toBeNull();
    });

    it('再開すると stopped_at を外し、監査を 1 行書く。押し直しても重ねない。ほかの現場は変えない', function (): void {
        $site = Site::factory()->create(['stopped_at' => now()]);
        $other = Site::factory()->create(['stopped_at' => now()]);

        $this->post('/ops/sites/'.$site->id.'/resume')
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '現場を再開しました');

        expect($site->refresh()->stopped_at)->toBeNull();

        $this->post('/ops/sites/'.$site->id.'/resume')->assertRedirect();

        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.resumed')
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($other->refresh()->stopped_at)->not->toBeNull();
    });
});
