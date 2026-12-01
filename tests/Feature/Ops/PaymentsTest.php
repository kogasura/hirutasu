<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(RefreshDatabase::class);

/*
| 決済の準備状況（GET /ops/payments・設計書 §6-1 O-13・§13-2）。
| 運営者だけが開けること・Stripe の 3 つの env の有無の組・値（頭の文字も）が HTML に出ないこと・灰色の字が無いことを見る。
*/

/** テストの値（形は本物と同じ頭・後ろは目印の字。秘密の検出に当たらないよう下線で区切る）。HTML に出ないことを見る */
const OPS_PAYMENTS_SECRET = 'rk_test_OpsPayments_secret_marker';
/** 公開の前は制限なしの test の鍵も受ける（設計書 D-48） */
const OPS_PAYMENTS_SECRET_UNRESTRICTED = 'sk_test_OpsPayments_secret_marker';
const OPS_PAYMENTS_WEBHOOK = 'whsec_OpsPayments_webhook_marker';
const OPS_PAYMENTS_ACCOUNT = 'acct_OpsPayments_account_marker';
const OPS_PAYMENTS_VALUES = [OPS_PAYMENTS_SECRET, OPS_PAYMENTS_SECRET_UNRESTRICTED, OPS_PAYMENTS_WEBHOOK, OPS_PAYMENTS_ACCOUNT];

/**
 * 3 つの env の config を当て、運営者で /ops/payments を開いた HTML を返す。
 *
 * @param  array<string, mixed>  $config
 */
function opsPaymentsHtml(TestCase $test, array $config): string
{
    config($config);

    return (string) $test->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops/payments')
        ->assertOk()
        ->getContent();
}

/**
 * 3 つの env の行（env のキー名 => 「あり」か「なし」）。li の data-env と .state の字から読む。
 *
 * @return array<string, string>
 */
function opsPaymentsRows(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $rows = [];

    foreach ($dom->querySelectorAll('li[data-env]') as $row) {
        $rows[(string) $row->getAttribute('data-env')] = trim((string) $row->querySelector('.state')?->textContent);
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

it('3 つの env の有無を「あり」「なし」で出し（空の文字は「なし」）、値も頭の文字も出さない', function (?string $secret, ?string $webhook, ?string $account): void {
    $html = opsPaymentsHtml($this, [
        'services.stripe.secret' => $secret,
        'services.stripe.webhook_secret' => $webhook,
        'services.stripe.account_id' => $account,
    ]);

    $state = fn (?string $value): string => $value === null || $value === '' ? 'なし' : 'あり';

    expect($html)->toContain('<h1>決済の準備</h1>')
        ->and(opsPaymentsRows($html))->toBe([
            'STRIPE_SECRET' => $state($secret),
            'STRIPE_WEBHOOK_SECRET' => $state($webhook),
            'STRIPE_ACCOUNT_ID' => $state($account),
        ]);

    // 頭の文字（rk_test_・sk_test_・whsec_・acct_）が出ない（値の全体はこれに含まれる）。後ろの目印の字も出ない
    foreach (OPS_PAYMENTS_VALUES as $value) {
        expect($html)->not->toContain(explode('OpsPayments', $value)[0]);
    }

    expect($html)->not->toContain('OpsPayments');
})->with([
    'どれも無い' => [null, null, null],
    '空の文字（ProductionEnvCheck と同じ扱い）' => ['', '', ''],
    '鍵だけ' => [OPS_PAYMENTS_SECRET, null, null],
    'Webhook の秘密だけ' => [null, OPS_PAYMENTS_WEBHOOK, null],
    'アカウントだけ' => [null, null, OPS_PAYMENTS_ACCOUNT],
    '鍵と Webhook の秘密' => [OPS_PAYMENTS_SECRET, OPS_PAYMENTS_WEBHOOK, null],
    '鍵とアカウント' => [OPS_PAYMENTS_SECRET, null, OPS_PAYMENTS_ACCOUNT],
    'Webhook の秘密とアカウント' => [null, OPS_PAYMENTS_WEBHOOK, OPS_PAYMENTS_ACCOUNT],
    '3 つとも' => [OPS_PAYMENTS_SECRET, OPS_PAYMENTS_WEBHOOK, OPS_PAYMENTS_ACCOUNT],
    '3 つとも（鍵は制限なしの test の鍵）' => [OPS_PAYMENTS_SECRET_UNRESTRICTED, OPS_PAYMENTS_WEBHOOK, OPS_PAYMENTS_ACCOUNT],
]);

it('文字列でない値は「なし」と出す（ProductionEnvCheck と同じく、空と同じ扱い）', function (mixed $value): void {
    $html = opsPaymentsHtml($this, [
        'services.stripe.secret' => $value,
        'services.stripe.webhook_secret' => $value,
        'services.stripe.account_id' => $value,
    ]);

    expect(opsPaymentsRows($html))->toBe([
        'STRIPE_SECRET' => 'なし',
        'STRIPE_WEBHOOK_SECRET' => 'なし',
        'STRIPE_ACCOUNT_ID' => 'なし',
    ]);
})->with([
    'false' => [false],
    'true' => [true],
    '数' => [123],
    '配列' => [['rk_test_x']],
]);

it('灰色の字が無い（style 属性が無く、有無の字の色は .state--done と .state--alert。灰の値かは ViewRulesTest の (7) が見る）', function (): void {
    $html = opsPaymentsHtml($this, [
        'services.stripe.secret' => OPS_PAYMENTS_SECRET,
        'services.stripe.webhook_secret' => null,
        'services.stripe.account_id' => null,
    ]);

    expect($html)->not->toMatch('/\sstyle\s*=/i')
        ->and(opsPaymentsTextColors($html))->toContain('.state--done => var(--success)', '.state--alert => var(--error)');
});
