<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\Support\TrustedDeviceCookie;

uses(RefreshDatabase::class);

// 店の「アカウントと招待」: 店のアカウント（オーナーのログイン）の一覧と、一覧からの停止／再開（設計書 §6-1 O-7）。
// 停止・再開そのもの（ログインの版・監査・今のセッション）は OwnerLoginControlTest。ここは一覧の口と戻り先を見る。

/**
 * 表の行のセルの字（DOM から読む）。操作の列は送るボタンの字だけ（ダイアログの中の字を外す）。
 *
 * @return list<list<string>>
 */
function kitchenAccountRows(TestResponse $response): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    foreach ($dom->querySelectorAll('.ops-table dialog') as $dialog) {
        $dialog->remove();
    }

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

/** 店とアカウントを作る */
function kitchenAccountOf(string $email, string $shop): KitchenAccount
{
    return KitchenAccount::factory()->create([
        'email' => $email,
        'kitchen_id' => Kitchen::factory()->create(['name' => $shop])->id,
    ]);
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('新しい順に、メール・店名（詳細へのリンク）・状態（利用中／停止中）・操作を出す。氏名と電話は出さない。消した店と消したアカウントは出さない', function (): void {
        $old = kitchenAccountOf('old@shop.example.test', 'おんたけ弁当');
        kitchenDisable($old);
        $nameless = kitchenAccountOf('nameless@shop.example.test', '');
        $gone = kitchenAccountOf('gone@shop.example.test', '消した弁当');
        StateWrites::run(fn () => $gone->kitchen?->delete());
        $deleted = kitchenAccountOf('deleted@shop.example.test', '消したログインの弁当');
        StateWrites::run(fn () => $deleted->delete());

        $response = $this->get('/ops/kitchen-accounts')->assertOk();

        expect(kitchenAccountRows($response))->toBe([
            ['nameless@shop.example.test', '店名なし', '利用中', '停止する'],
            ['old@shop.example.test', 'おんたけ弁当', '停止中', '再開する'],
        ]);
        $response->assertSee('href="'.route('ops.kitchens.show', $old->kitchen_id).'"', false)
            ->assertSee('action="'.route('ops.kitchen_accounts.disable', $nameless).'"', false)
            ->assertSee('action="'.route('ops.kitchen_accounts.enable', $old).'"', false)
            ->assertDontSee('山田 太郎')
            ->assertDontSee('090-1234-5678');
    });

    it('絞り込みは、メールと店名の部分一致・状態で効き、条件は全部を満たす物。入れた値はフォームに残す', function (): void {
        kitchenAccountOf('ontake@shop.example.test', 'おんたけ弁当');
        $stopped = kitchenAccountOf('kiso@shop.example.test', '木曽の弁当');
        kitchenDisable($stopped);
        kitchenAccountOf('kiso-2@other.example.test', '木曽の仕出し');

        $emails = fn (string $query): array => array_column(kitchenAccountRows($this->get('/ops/kitchen-accounts?'.$query)->assertOk()), 0);

        expect($emails('email=shop.example'))->toBe(['kiso@shop.example.test', 'ontake@shop.example.test'])
            ->and($emails('name='.urlencode('木曽')))->toBe(['kiso-2@other.example.test', 'kiso@shop.example.test'])
            ->and($emails('status=disabled'))->toBe(['kiso@shop.example.test'])
            ->and($emails('status=active&name='.urlencode('木曽')))->toBe(['kiso-2@other.example.test']);

        $this->get('/ops/kitchen-accounts?status=disabled&email=none')->assertOk()
            ->assertSee('<option value="disabled" selected>停止中</option>', false)
            ->assertSee('条件に合うアカウントはありません');
    });

    it('20 件ずつ送り、ページのリンクは条件を引き継ぐ。知らない値は無いのと同じに扱う', function (): void {
        KitchenAccount::factory()->count(21)->sequence(fn (Sequence $sequence): array => [
            'email' => sprintf('kiso-%02d@shop.example.test', $sequence->index + 1),
        ])->create();
        kitchenAccountOf('osaka@other.example.test', '大阪の弁当');

        $first = $this->get('/ops/kitchen-accounts?email=kiso')->assertOk()->assertSee('全 21 件中 1〜20 件');
        $next = HTMLDocument::createFromString((string) $first->getContent(), LIBXML_NOERROR)
            ->querySelector('nav[aria-label="ページ送り"] a[rel="next"]')?->getAttribute('href');

        expect($next)->toBe(route('ops.kitchen_accounts.index', ['email' => 'kiso', 'page' => 2]))
            ->and(array_column(kitchenAccountRows($this->get((string) $next)->assertOk()), 0))->toBe(['kiso-01@shop.example.test']);

        $this->get('/ops/kitchen-accounts?status=open&email[]=x&page=abc')->assertOk()
            ->assertSee('全 22 件中 1〜20 件')
            ->assertDontSee('条件を消す');
    });
});

describe('停止・再開', function (): void {
    beforeEach(function (): void {
        $this->account = kitchenAccountOf('owner@shop.example.test', 'おんたけ弁当');
    });

    it('一覧から停止すると、そのアカウントはログインできなくなり、条件とページを保った一覧へ戻る。再開すると、またログインできる', function (): void {
        $this->actingAs($this->operator, 'operator')
            ->post(route('ops.kitchen_accounts.disable', ['kitchenAccount' => $this->account->id, 'name' => 'おんたけ', 'status' => 'active', 'page' => 2]))
            ->assertRedirect(route('ops.kitchen_accounts.index', ['name' => 'おんたけ', 'status' => 'active', 'page' => 2]))
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-account-'.$this->account->id
                && $notice['text'] === '停止しました'
                && $notice['tone'] === 'quiet');

        $this->account->refresh();
        expect($this->account->disabled_at)->not->toBeNull()
            ->and($this->account->login_version)->toBe(1)
            ->and(AuditLog::query()->where('target_type', 'kitchen_account')->pluck('action')->all())->toBe(['kitchen_account.disabled']);

        Auth::forgetGuards();
        $this->post('/kitchen/login', ['email' => 'owner@shop.example.test', 'password' => 'password'])->assertRedirect(route('public.kitchen.login'));
        $this->assertGuest('kitchen');

        $this->actingAs($this->operator, 'operator')
            ->post(route('ops.kitchen_accounts.enable', $this->account))
            ->assertRedirect(route('ops.kitchen_accounts.index'))
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '再開しました' && $notice['tone'] === 'ok');

        expect($this->account->refresh()->disabled_at)->toBeNull()
            ->and(AuditLog::query()->where('target_type', 'kitchen_account')->pluck('action')->all())->toBe(['kitchen_account.disabled', 'kitchen_account.enabled']);

        // 信じた端末からなら、確認コードなしで入れる（D-96）
        Auth::forgetGuards();
        $this->withCookies(TrustedDeviceCookie::for($this->account))
            ->post('/kitchen/login', ['email' => 'owner@shop.example.test', 'password' => 'password'])->assertRedirect('/kitchen');
    });

    it('状態で絞った一覧から停止し、その行が一覧から外れても、知らせは表の上に出る', function (): void {
        kitchenAccountOf('other@shop.example.test', '木曽弁当');

        $response = $this->actingAs($this->operator, 'operator')->followingRedirects()
            ->post(route('ops.kitchen_accounts.disable', ['kitchenAccount' => $this->account->id, 'status' => 'active']))
            ->assertOk()
            ->assertSee('停止しました');

        expect(array_column(kitchenAccountRows($response), 0))->toBe(['other@shop.example.test']);
    });

    it('戻り先は一覧だけ。外の URL・知らない値・変な page は付けない', function (): void {
        $this->actingAs($this->operator, 'operator')
            ->post(route('ops.kitchen_accounts.disable', [
                'kitchenAccount' => $this->account->id,
                'back' => 'https://evil.example.test/',
                'status' => 'open',
                'email' => ['x'],
                'page' => '-1',
            ]))
            ->assertRedirect(route('ops.kitchen_accounts.index'));

        expect($this->account->refresh()->disabled_at)->not->toBeNull();
    });

    it('消した店のアカウントは 404 で、行も監査も変えない', function (): void {
        StateWrites::run(fn () => $this->account->kitchen?->delete());

        $this->actingAs($this->operator, 'operator')
            ->post(route('ops.kitchen_accounts.disable', $this->account))
            ->assertNotFound();

        expect($this->account->refresh()->disabled_at)->toBeNull()
            ->and(AuditLog::query()->count())->toBe(0);
    });
});

it('ログインしていない人とオーナーのログインでは、一覧も停止も使えない', function (): void {
    $account = kitchenAccountOf('owner@shop.example.test', 'おんたけ弁当');

    $this->get('/ops/kitchen-accounts')->assertRedirect('/ops/login');
    $this->post(route('ops.kitchen_accounts.disable', $account))->assertRedirect('/ops/login');

    $this->actingAs($account, 'kitchen')->get('/ops/kitchen-accounts')->assertRedirect('/ops/login');
    $this->actingAs($account, 'kitchen')->post(route('ops.kitchen_accounts.disable', $account))->assertRedirect('/ops/login');

    expect($account->refresh()->disabled_at)->toBeNull();
});
