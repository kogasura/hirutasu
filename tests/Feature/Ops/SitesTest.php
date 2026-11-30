<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\Site;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;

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

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

describe('ログイン', function (): void {
    it('運営者でなければ運営者のログインへ戻し、何も変えない', function (?string $who, string $method, string $path): void {
        // 再開の道は、止めた現場で試す（断られた後も止めたままか見る）
        $stopped = str_ends_with($path, '/resume');
        $site = Site::factory()->create($stopped ? ['stopped_at' => now()] : []);
        $path = str_replace('{id}', (string) $site->id, $path);

        if ($who === 'kitchen') {
            $this->actingAs(KitchenAccount::factory()->create(), 'kitchen');
        }

        $this->call($method, $path, sitesInput())->assertRedirect('/ops/login');

        expect(Site::query()->count())->toBe(1)
            ->and(Site::query()->findOrFail($site->id)->stopped_at !== null)->toBe($stopped)
            ->and(sitesAudits())->toBe([]);
    })->with([
        'ログインしていない' => [null],
        '店のオーナー（kitchen の guard）' => ['kitchen'],
    ])->with([
        ['GET', '/ops/sites'],
        ['GET', '/ops/sites/create'],
        ['POST', '/ops/sites'],
        ['GET', '/ops/sites/{id}'],
        ['GET', '/ops/sites/{id}/edit'],
        ['PUT', '/ops/sites/{id}'],
        ['POST', '/ops/sites/{id}/stop'],
        ['POST', '/ops/sites/{id}/resume'],
    ]);
});

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('現場名・都道府県・加算額・止めているかを出す', function (): void {
        Site::factory()->create(['name' => '大阪の現場', 'prefecture' => 27, 'markup' => 1200]);
        Site::factory()->create(['name' => '札幌の現場', 'prefecture' => 1, 'markup' => 0, 'stopped_at' => now()]);

        $response = $this->get('/ops/sites')->assertOk();

        $response->assertSeeInOrder([
            '大阪の現場', '大阪府', '加算額 <span class="num">1,200</span> 円',
            '札幌の現場', '北海道', '加算額 <span class="num">0</span> 円', '止めています',
        ], false);
        expect(substr_count((string) $response->getContent(), '止めています'))->toBe(1);
    });

    it('現場が無ければ、無いと出す', function (): void {
        $this->get('/ops/sites')
            ->assertOk()
            ->assertSee('現場はまだありません');
    });
});

describe('作る', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('作る画面は都道府県の 47 の選択肢と、加算額の既定 0 を出す', function (): void {
        $response = $this->get('/ops/sites/create')->assertOk();

        $html = (string) $response->getContent();
        expect(preg_match_all('/<option value="\d+"/', $html))->toBe(47);
        $response->assertSee('北海道')->assertSee('沖縄県');
        expect($html)->toMatch('/<input\b[^>]*\bname="markup"[^>]*\bvalue="0"[^>]*>/');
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

    it('前後の空白（全角を含む）を落とし、空の申し送りは null にする', function (): void {
        $this->post('/ops/sites', sitesInput([
            'name' => '　丸の内の現場 ',
            'address' => ' 千代田区丸の内 2-2-2　',
            'delivery_note' => '　',
            'markup' => ' 0 ',
        ]))->assertRedirect();

        $site = Site::query()->sole();
        expect($site->name)->toBe('丸の内の現場')
            ->and($site->address)->toBe('千代田区丸の内 2-2-2')
            ->and($site->delivery_note)->toBeNull()
            ->and($site->markup)->toBe(0);
    });

    it('加算額は 0 と 10,000 を受ける', function (string $markup, int $expected): void {
        $this->post('/ops/sites', sitesInput(['markup' => $markup]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect(Site::query()->sole()->markup)->toBe($expected);
    })->with([
        ['0', 0],
        ['10000', 10000],
        '全角の数字' => ['１５０', 150],
        '全角の数字と全角の空白' => ['　１００００　', 10000],
    ]);

    it('入力が違えば断り、行も監査も作らない', function (string $field, mixed $value): void {
        $this->from('/ops/sites/create')
            ->post('/ops/sites', sitesInput([$field => $value]))
            ->assertRedirect('/ops/sites/create')
            ->assertSessionHasErrors($field);

        expect(Site::query()->count())->toBe(0)
            ->and(sitesAudits())->toBe([]);
    })->with([
        '都道府県が 0' => ['prefecture', '0'],
        '都道府県が 48' => ['prefecture', '48'],
        '都道府県が字' => ['prefecture', 'tokyo'],
        '都道府県が空' => ['prefecture', ''],
        '加算額が 10001' => ['markup', '10001'],
        '加算額が -1' => ['markup', '-1'],
        '加算額が小数' => ['markup', '1.5'],
        '加算額が空' => ['markup', ''],
        '住所が空' => ['address', ''],
        '住所が全角の空白だけ' => ['address', '　'],
        '住所が 256 字' => ['address', str_repeat('あ', 256)],
        '現場名が空' => ['name', ''],
        '現場名が 101 字' => ['name', str_repeat('あ', 101)],
        '申し送りが 1001 字' => ['delivery_note', str_repeat('あ', 1001)],
        '現場名が配列' => ['name', ['a']],
        '現場名に NUL' => ['name', "丸の内\0の現場"],
        '現場名に改行' => ['name', "丸の内\nの現場"],
        '現場名に行の区切り（U+2028）' => ['name', "丸の内\u{2028}の現場"],
        '現場名に段の区切り（U+2029）' => ['name', "丸の内\u{2029}の現場"],
        '現場名に向きを変える字（U+202E）' => ['name', "丸の内\u{202E}の現場"],
        '現場名に向きを変える字（U+2066）' => ['name', "丸の内\u{2066}の現場"],
        '加算額が全角の字' => ['markup', '１五０'],
    ]);

    it('申し送りの正しくない UTF-8 は空にせずに断り、行も監査も作らない', function (): void {
        $this->from('/ops/sites/create')
            ->post('/ops/sites', sitesInput(['delivery_note' => "\xFF\xFE南の門"]))
            ->assertRedirect('/ops/sites/create')
            ->assertSessionHasErrors('delivery_note');

        // 画面に出るのは欄の頭の字
        expect(session('errors')->first('delivery_note'))->toBe('配達の申し送りに使えない字が入っています')
            ->and(Site::query()->count())->toBe(0)
            ->and(sitesAudits())->toBe([]);
    });

    it('現場名の ZWJ（U+200D）は通す', function (): void {
        $this->post('/ops/sites', sitesInput(['name' => "現場\u{1F468}\u{200D}\u{1F527}"]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect(Site::query()->sole()->name)->toBe("現場\u{1F468}\u{200D}\u{1F527}");
    });

    it('真偽値を JSON で送っても断り、行も監査も作らない', function (string $field): void {
        $this->postJson('/ops/sites', sitesInput([$field => true]))
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        expect(Site::query()->count())->toBe(0)
            ->and(sitesAudits())->toBe([]);
    })->with(['prefecture', 'markup']);

    it('断った理由を日本語で項目の下に出す', function (): void {
        $this->from('/ops/sites/create')
            ->post('/ops/sites', sitesInput(['markup' => '10001', 'prefecture' => '99']));

        $this->get('/ops/sites/create')
            ->assertSee('＊加算額は 0〜10,000 円の整数で入れてください')
            ->assertSee('＊都道府県を選んでください')
            ->assertSee('aria-invalid="true"', false);
    });
});

describe('詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('中身と、止める操作と、店と QR の場所を出す', function (): void {
        $site = Site::factory()->create(['name' => '福岡の現場', 'prefecture' => 40, 'address' => '博多区 1-1', 'markup' => 300, 'delivery_note' => '詰所に渡す']);

        $this->get('/ops/sites/'.$site->id)
            ->assertOk()
            ->assertSeeInOrder(['福岡の現場', '福岡県', '博多区 1-1', '詰所に渡す', '300', '動いています'])
            ->assertSee('/ops/sites/'.$site->id.'/edit', false)
            ->assertSee('action="'.url('/ops/sites/'.$site->id.'/stop').'"', false)
            ->assertDontSee('/resume', false)
            ->assertSee('割り当てた店と QR');
    });

    it('止めた現場は再開の操作を出す', function (): void {
        $site = Site::factory()->create(['stopped_at' => now()]);

        $this->get('/ops/sites/'.$site->id)
            ->assertOk()
            ->assertSee('止めています')
            ->assertSee('action="'.url('/ops/sites/'.$site->id.'/resume').'"', false)
            ->assertDontSee('/stop"', false);
    });

    it('無い現場は 404', function (string $method, string $suffix): void {
        $missing = Site::factory()->create()->id + 1;

        $this->call($method, '/ops/sites/'.$missing.$suffix, sitesInput())
            ->assertNotFound();

        expect(sitesAudits())->toBe([]);
    })->with([
        ['GET', ''],
        ['GET', '/edit'],
        ['PUT', ''],
        ['POST', '/stop'],
        ['POST', '/resume'],
    ]);
});

describe('直す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('直す画面は今の値を入れて出す', function (): void {
        $site = Site::factory()->create(['name' => '名古屋の現場', 'prefecture' => 23, 'markup' => 500]);

        $response = $this->get('/ops/sites/'.$site->id.'/edit')->assertOk();

        $response->assertSee('value="名古屋の現場"', false)
            ->assertSee('<option value="23" selected', false)
            ->assertSee('value="500"', false)
            ->assertSee('name="_method" value="PUT"', false);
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

    it('何も変わらなければ監査を書かない', function (): void {
        $site = Site::factory()->create(['name' => '同じ現場', 'prefecture' => 13, 'address' => '同じ住所', 'delivery_note' => null, 'markup' => 0]);

        $this->put('/ops/sites/'.$site->id, sitesInput(['name' => '同じ現場', 'address' => '同じ住所', 'delivery_note' => '', 'markup' => '0']))
            ->assertRedirect('/ops/sites/'.$site->id);

        expect(sitesAudits())->toBe([]);
    });

    it('入力が違えば断り、行を変えない', function (): void {
        $site = Site::factory()->create(['markup' => 100]);

        $this->put('/ops/sites/'.$site->id, sitesInput(['markup' => '10001']))
            ->assertSessionHasErrors('markup');

        expect($site->refresh()->markup)->toBe(100)
            ->and(sitesAudits())->toBe([]);
    });

    it('申し送りの正しくない UTF-8 は空にせずに断り、今の申し送りを残す', function (): void {
        $site = Site::factory()->create(['delivery_note' => '詰所に渡す']);

        $this->from('/ops/sites/'.$site->id.'/edit')
            ->put('/ops/sites/'.$site->id, sitesInput(['delivery_note' => "\xFF\xFE詰所"]))
            ->assertRedirect('/ops/sites/'.$site->id.'/edit')
            ->assertSessionHasErrors(['delivery_note' => '配達の申し送りに使えない字が入っています']);

        expect($site->refresh()->delivery_note)->toBe('詰所に渡す')
            ->and(sitesAudits())->toBe([]);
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
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === '現場を止めました');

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

    it('止めてある現場をもう一度止めると「もう止めてあります」と出し、行も監査も書かない', function (): void {
        $site = Site::factory()->create(['stopped_at' => '2026-12-10 03:04:05']);
        $this->travelTo('2026-12-10 05:00:00');

        $this->post('/ops/sites/'.$site->id.'/stop')
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === 'もう止めてあります');

        expect($site->refresh()->stopped_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05')
            ->and(sitesAudits())->toBe([]);
    });

    it('止めていない現場を再開すると「もう再開してあります」と出し、行も監査も書かない', function (): void {
        $site = Site::factory()->create(['stopped_at' => null]);

        $this->post('/ops/sites/'.$site->id.'/resume')
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === 'もう再開してあります');

        expect($site->refresh()->stopped_at)->toBeNull()
            ->and(sitesAudits())->toBe([]);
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

    it('token の無い送信は 419 で断り、何も変えない', function (string $method, string $suffix): void {
        // 再開の道は、止めた現場で試す（断られた後も止めたままか見る）
        $stopped = str_ends_with($suffix, '/resume');
        $site = Site::factory()->create(['markup' => 100, 'stopped_at' => $stopped ? now() : null]);

        $this->call($method, '/ops/sites'.str_replace('{id}', (string) $site->id, $suffix), sitesInput())
            ->assertStatus(419);

        expect(Site::query()->count())->toBe(1)
            ->and($site->refresh()->markup)->toBe(100)
            ->and($site->stopped_at !== null)->toBe($stopped)
            ->and(sitesAudits())->toBe([]);
    })->with([
        ['POST', ''],
        ['PUT', '/{id}'],
        ['POST', '/{id}/stop'],
        ['POST', '/{id}/resume'],
    ]);

    it('token が合えば通る', function (): void {
        $this->withSession(['_token' => 'test-token'])
            ->post('/ops/sites', sitesInput(['_token' => 'test-token']))
            ->assertRedirect();

        expect(Site::query()->count())->toBe(1);
    });
});
