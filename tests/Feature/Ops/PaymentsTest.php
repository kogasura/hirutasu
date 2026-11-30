<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 決済の準備状況（GET /ops/payments・設計書 §6-1 O-13・§13-2）。
| 運営者だけが開けること・Stripe の 3 つの env の有無の組・値（頭の文字も）が HTML に出ないこと・灰色の字が無いことを見る。
*/

/** テストの値（形は本物と同じ頭・後ろは目印の字。秘密の検出に当たらないよう下線で区切る）。HTML に出ないことを見る */
const OPS_PAYMENTS_VALUES = [
    'services.stripe.secret' => 'rk_test_OpsPayments_secret_marker',
    'services.stripe.webhook_secret' => 'whsec_OpsPayments_webhook_marker',
    'services.stripe.account_id' => 'acct_OpsPayments_account_marker',
];

/**
 * 3 つの env の行（env のキー名 => 「あり」か「なし」）。li の data-env と state の字から読む。
 *
 * @return array<string, string>
 */
function opsPaymentsRows(string $html): array
{
    preg_match_all('#<li data-env="(\w+)">.*?<span class="state state--\w+">(あり|なし)</span>\s*</li>#s', $html, $matches, PREG_SET_ORDER);

    $rows = [];
    foreach ($matches as [, $env, $state]) {
        $rows[$env] = $state;
    }

    return $rows;
}

/**
 * HTML で使う class に当たる CSS の規則の字の色（「セレクタ => 色」の一覧）。
 *
 * @return list<string>
 */
function opsPaymentsTextColors(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $classes = [];

    foreach ($dom->querySelectorAll('[class]') as $element) {
        foreach (preg_split('/\s+/', trim((string) $element->getAttribute('class'))) ?: [] as $class) {
            $classes[$class] = true;
        }
    }

    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('css/app.css')));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

    $colors = [];

    foreach ($rules as [, $selector, $body]) {
        preg_match_all('/\.([\w-]+)/', $selector, $used);

        if (array_intersect($used[1], array_keys($classes)) === []) {
            continue;
        }

        preg_match_all('/(?<![\w-])color\s*:\s*([^;]+)/', $body, $values);

        foreach ($values[1] as $value) {
            $colors[] = trim($selector).' => '.strtolower(trim($value));
        }
    }

    return $colors;
}

it('ログインしていないと /ops/login へ戻す', function (): void {
    $this->get('/ops/payments')->assertRedirect('/ops/login');
});

it('オーナーのログインでは入れない', function (): void {
    $this->actingAs(KitchenAccount::factory()->create(), 'kitchen')
        ->get('/ops/payments')
        ->assertRedirect('/ops/login');
});

it('運営者のホームの行き先に「決済の準備」へのリンクがある', function (): void {
    $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops')
        ->assertOk()
        ->assertSee('<a href="'.route('ops.payments.index').'"><span class="grow"><span class="name">決済の準備</span>', false);
});

it('3 つの env の有無を「あり」「なし」で出し、値も頭の文字も出さない', function (bool $secret, bool $webhook, bool $account): void {
    $present = [
        'services.stripe.secret' => $secret,
        'services.stripe.webhook_secret' => $webhook,
        'services.stripe.account_id' => $account,
    ];

    foreach ($present as $key => $on) {
        config([$key => $on ? OPS_PAYMENTS_VALUES[$key] : null]);
    }

    $html = (string) $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops/payments')
        ->assertOk()
        ->assertSee('<h1>決済の準備</h1>', false)
        ->getContent();

    expect(opsPaymentsRows($html))->toBe([
        'STRIPE_SECRET' => $secret ? 'あり' : 'なし',
        'STRIPE_WEBHOOK_SECRET' => $webhook ? 'あり' : 'なし',
        'STRIPE_ACCOUNT_ID' => $account ? 'あり' : 'なし',
    ]);

    // 値の全体も、頭の文字（rk_test_・whsec_・acct_）も、後ろの目印の字も出ない
    foreach (OPS_PAYMENTS_VALUES as $value) {
        [$prefix] = explode('OpsPayments', $value);
        expect($html)->not->toContain($value)
            ->and($html)->not->toContain($prefix)
            ->and($html)->not->toContain('OpsPayments');
    }
})->with([
    'どれも無い' => [false, false, false],
    '鍵だけ' => [true, false, false],
    'Webhook の秘密だけ' => [false, true, false],
    'アカウントだけ' => [false, false, true],
    '鍵と Webhook の秘密' => [true, true, false],
    '鍵とアカウント' => [true, false, true],
    'Webhook の秘密とアカウント' => [false, true, true],
    '3 つとも' => [true, true, true],
]);

it('空の文字は「なし」と出す（ProductionEnvCheck と同じ扱い）', function (): void {
    config([
        'services.stripe.secret' => '',
        'services.stripe.webhook_secret' => '',
        'services.stripe.account_id' => '',
    ]);

    $html = (string) $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops/payments')
        ->assertOk()
        ->getContent();

    expect(opsPaymentsRows($html))->toBe([
        'STRIPE_SECRET' => 'なし',
        'STRIPE_WEBHOOK_SECRET' => 'なし',
        'STRIPE_ACCOUNT_ID' => 'なし',
    ]);
});

it('灰色の字が無い（style 属性が無く、使う class の字の色は灰でない色だけ）', function (bool $present): void {
    foreach (OPS_PAYMENTS_VALUES as $key => $value) {
        config([$key => $present ? $value : null]);
    }

    $html = (string) $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops/payments')
        ->assertOk()
        ->getContent();

    $allowed = ['var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'inherit', 'currentcolor'];

    $colors = opsPaymentsTextColors($html);

    expect($html)->not->toMatch('/\sstyle\s*=/i')
        // 何も見ずに通らないように（有無の字の色は必ず当たる）
        ->and($colors)->toContain($present ? '.state--done => var(--success)' : '.state--alert => var(--error)');

    foreach ($colors as $color) {
        expect(in_array(explode(' => ', $color)[1], $allowed, true))->toBeTrue($color);
    }
})->with(['あり' => true, 'なし' => false]);
