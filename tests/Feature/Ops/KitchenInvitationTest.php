<?php

declare(strict_types=1);

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Mail\Kitchen\InvitationMail;
use App\Mail\Kitchen\SignupLinkMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 店の一覧の「お店を招待」と「招待中」: お店の招待・送り直しと、招待を受け取ってログインするまで。

const KITCHEN_INVITE_TO = 'new-shop@shop.example.test';
const KITCHEN_INVITE_PASSWORD = 'abcdefghijkl';

/** 運営者として招待を送る */
function kitchenInvite(TestCase $test, string $email = KITCHEN_INVITE_TO, ?string $name = 'テスト弁当'): TestResponse
{
    return $test->actingAs($test->operator, 'operator')
        ->from('/ops/kitchens/invite')
        ->post('/ops/kitchen-accounts/invitations', ['invite_email' => $email, 'invite_name' => $name]);
}

/**
 * 積まれた招待のメールの token（積んだ順）
 *
 * @return list<string>
 */
function kitchenInviteTokens(string $email = KITCHEN_INVITE_TO): array
{
    return Mail::queued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo($email))
        ->map(function (InvitationMail $mail): string {
            expect($mail->inviteUrl)->toStartWith(url('/kitchen/welcome').'?token=');

            return substr($mail->inviteUrl, strlen(url('/kitchen/welcome').'?token='));
        })->values()->all();
}

/**
 * 招待のリンクから、パスワードを決める POST
 *
 * @param  array<string, string>  $extra
 */
function kitchenInviteAccept(TestCase $test, string $token, array $extra = ['consent' => '1']): TestResponse
{
    return $test->post('/kitchen/welcome/password', [
        'token' => $token,
        'password' => KITCHEN_INVITE_PASSWORD,
        'password_confirmation' => KITCHEN_INVITE_PASSWORD,
        ...$extra,
    ]);
}

/**
 * 「招待中」の表の行のセルの字。表が無ければ空。
 *
 * @return list<list<string>>
 */
function kitchenInviteRows(TestResponse $response): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $rows = [];
    foreach ($dom->querySelectorAll('section[aria-labelledby="kitchen-invitations"] tbody tr') as $tr) {
        $cells = [];
        foreach ($tr->querySelectorAll('th, td:not(:last-child)') as $cell) {
            $cells[] = trim((string) $cell->textContent);
        }
        $rows[] = $cells;
    }

    return $rows;
}

beforeEach(function (): void {
    Mail::fake();
    $this->operator = Operator::factory()->create(['email' => 'me@ops.example.test']);
});

describe('招待', function (): void {
    it('店の一覧の「お店を招待」から招待の画面へ行き、送ると一覧へ戻って知らせと「招待中」の行が出る。切り替えは出さない', function (): void {
        $this->travelTo('2026-12-22 03:00:00');
        $index = $this->actingAs($this->operator, 'operator')->get('/ops/kitchens')->assertOk()->assertDontSee('アカウントと招待');
        $button = HTMLDocument::createFromString((string) $index->getContent(), LIBXML_NOERROR)->querySelector('.ops-toolbar a');
        expect(trim((string) $button?->textContent))->toBe('お店を招待')
            ->and($button?->getAttribute('href'))->toBe(route('ops.kitchens.invite'));

        $this->get('/ops/kitchens/invite')->assertOk()
            ->assertSee('action="'.route('ops.kitchen_accounts.invitations.store').'"', false)
            ->assertSee('店の一覧へ戻る');

        $this->followingRedirects();
        $response = kitchenInvite($this)->assertOk()->assertSee('招待を送りました');
        expect(kitchenInviteRows($response))->toBe([[KITCHEN_INVITE_TO, 'テスト弁当', '招待中', '2026-12-25']]);
    });

    it('同意なしの行（期限 72 時間）を作り、招待のメールを積み、監査を 1 行書いて店の一覧へ戻す', function (): void {
        $this->travelTo('2026-12-22 03:00:00');

        kitchenInvite($this, ' New-Shop@Shop.Example.Test　', ' テスト弁当 ')
            ->assertRedirect('/ops/kitchens')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-invitations' && $notice['text'] === '招待を送りました');

        $signup = KitchenSignup::query()->sole();
        expect($signup->email)->toBe(KITCHEN_INVITE_TO)
            ->and($signup->kitchen_name)->toBe('テスト弁当')
            ->and($signup->invited_by_operator_id)->toBe($this->operator->id)
            ->and($signup->consent_version)->toBeNull()
            ->and($signup->consent_at)->toBeNull()
            ->and($signup->expires_at->format('Y-m-d H:i:s'))->toBe('2026-12-25 03:00:00');

        Mail::assertQueuedCount(1);
        expect(kitchenInviteTokens())->toHaveCount(1);

        // メール・店名・token を書かない
        $log = AuditLog::query()->sole();
        expect($log->action)->toBe('kitchen.invited')
            ->and($log->actor_type)->toBe(ActorType::Operator)
            ->and($log->actor_id)->toBe($this->operator->id)
            ->and($log->target_type)->toBe('kitchen_signup')
            ->and($log->target_id)->toBe((string) $signup->id)
            ->and($log->metadata)->toBeNull();
    });

    it('同じメールの、自分で登録した前のリンクは使えなくなる', function (): void {
        config(['hirutasu.kitchen_self_signup' => true]);
        $this->post('/kitchen/signup', ['email' => KITCHEN_INVITE_TO, 'consent' => '1']);
        $url = Mail::queued(SignupLinkMail::class)->sole()->signupUrl;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->post('/kitchen/welcome', $query)->assertSee('name="password"', false);

        $this->travel(1)->seconds();
        kitchenInvite($this)->assertSessionHasNoErrors();

        $this->post('/kitchen/welcome', $query)->assertSee('このリンクは使えません');
    });

    it('オーナーか運営者にあるメールは断り、行も監査もメールも作らない', function (string $role): void {
        $role === 'owner'
            ? KitchenAccount::factory()->create(['email' => KITCHEN_INVITE_TO])
            : Operator::factory()->create(['email' => KITCHEN_INVITE_TO]);

        kitchenInvite($this, strtoupper(KITCHEN_INVITE_TO))
            ->assertRedirect('/ops/kitchens/invite')
            ->assertSessionHasErrors(['invite_email' => 'このメールは、もう登録されています。']);

        expect(KitchenSignup::query()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);
        Mail::assertNothingQueued();
    })->with(['owner', 'operator']);

    it('同じメールに 60 秒の内に続けて送ると断り、メールは 1 通のまま。招待の画面へ戻す', function (): void {
        $this->travelTo('2026-12-22 03:00:00');
        kitchenInvite($this)->assertSessionHasNoErrors();

        $this->travel(59)->seconds();
        kitchenInvite($this)
            ->assertRedirect('/ops/kitchens/invite')
            ->assertSessionHasErrors(['invite_email' => '少し時間をおいてから送り直してください。'])
            ->assertSessionHasInput(['invite_email' => KITCHEN_INVITE_TO, 'invite_name' => 'テスト弁当']);

        expect(KitchenSignup::query()->count())->toBe(1);
        Mail::assertQueuedCount(1);
    });

    it('入力が違えば断り、メールを送らない', function (string $email, ?string $name, string $field): void {
        kitchenInvite($this, $email, $name)
            ->assertRedirect('/ops/kitchens/invite')
            ->assertSessionHasErrors($field);

        expect(KitchenSignup::query()->count())->toBe(0);
        Mail::assertNothingQueued();
    })->with([
        'メールの形が違う' => ['not-an-email', null, 'invite_email'],
        '店名が 51 字' => [KITCHEN_INVITE_TO, str_repeat('あ', 51), 'invite_name'],
        '店名に改行' => [KITCHEN_INVITE_TO, "弁当\n屋", 'invite_name'],
    ]);

    it('ログインしていない人とオーナーのログインでは、招待も送り直しもできない', function (): void {
        kitchenInvite($this);
        $signup = KitchenSignup::query()->sole();
        $this->travel(2)->minutes();
        Auth::forgetGuards();
        $this->app['session']->flush();

        $input = ['invite_email' => 'other@shop.example.test'];
        $resend = route('ops.kitchen_accounts.invitations.resend', $signup);
        $this->post('/ops/kitchen-accounts/invitations', $input)->assertRedirect('/ops/login');
        $this->post($resend)->assertRedirect('/ops/login');

        $this->actingAs(KitchenAccount::factory()->create(), 'kitchen');
        $this->post('/ops/kitchen-accounts/invitations', $input)->assertRedirect('/ops/login');
        $this->post($resend)->assertRedirect('/ops/login');

        expect(KitchenSignup::query()->count())->toBe(1);
        Mail::assertQueuedCount(1);
    });
});

describe('受け取り', function (): void {
    beforeEach(function (): void {
        kitchenInvite($this);
        Auth::guard('operator')->logout();
        [$this->token] = kitchenInviteTokens();
    });

    it('同意のチェックを入れて決めると、店名の入った店とアカウントができ、同意が残り、そのパスワードでログインできる', function (): void {
        $this->get('/kitchen/welcome?token='.$this->token)->assertOk()->assertSee('登録を続ける');
        $this->post('/kitchen/welcome', ['token' => $this->token])
            ->assertOk()
            ->assertSee('name="consent"', false)
            ->assertSee('利用の取り決めとプライバシーに同意します')
            ->assertSee('href="'.route('public.kitchen.terms').'"', false);

        $this->travelTo('2026-12-23 01:02:03');
        KitchenSignup::query()->update(['expires_at' => '2026-12-24 00:00:00', 'created_at' => '2026-12-22 00:00:00']);
        $accepted = kitchenInviteAccept($this, $this->token)->assertRedirect('/kitchen/setup');

        $kitchen = Kitchen::query()->sole();
        $account = KitchenAccount::query()->sole();
        expect($kitchen->name)->toBe('テスト弁当')
            ->and($kitchen->status)->toBe(KitchenStatus::Draft)
            ->and($kitchen->notify_email)->toBe(KITCHEN_INVITE_TO)
            ->and($account->kitchen_id)->toBe($kitchen->id)
            ->and($account->email)->toBe(KITCHEN_INVITE_TO)
            ->and($account->consent_version)->toBe(config()->string('hirutasu.consent.kitchen_version'))
            ->and($account->consent_at->format('Y-m-d H:i:s'))->toBe('2026-12-23 01:02:03')
            ->and(KitchenSignup::query()->sole()->used_at)->not->toBeNull();
        $this->assertAuthenticatedAs($account, 'kitchen');

        // リンクを開いた端末は信じた端末になる（その端末の cookie で、確認コードなしで入れる・D-105）
        Auth::guard('kitchen')->logout();
        $device = DeviceCookie::name(LoginGuard::Kitchen);
        $this->withCookie($device, (string) $accepted->getCookie($device)?->getValue())
            ->post('/kitchen/login', ['email' => KITCHEN_INVITE_TO, 'password' => KITCHEN_INVITE_PASSWORD])->assertRedirect('/kitchen');
        $this->assertAuthenticatedAs($account, 'kitchen');
    });

    it('同意のチェックが無いと進めず、店もアカウントもできない', function (): void {
        kitchenInviteAccept($this, $this->token, [])
            ->assertStatus(422)
            ->assertSee('＊同意のチェックを入れてください')
            ->assertSee('name="token" value="'.$this->token.'"', false);

        expect(Kitchen::query()->count())->toBe(0)
            ->and(KitchenAccount::query()->count())->toBe(0)
            ->and(KitchenSignup::query()->sole()->used_at)->toBeNull();
        $this->assertGuest('kitchen');
    });
});

describe('送り直し', function (): void {
    it('新しいリンクを送り、前のリンクは使えなくなる。店名は引き継ぐ。60 秒の内は断る', function (): void {
        $this->travelTo('2026-12-22 03:00:00');
        kitchenInvite($this);
        $first = KitchenSignup::query()->sole();
        $url = route('ops.kitchen_accounts.invitations.resend', $first);

        $this->travel(30)->seconds();
        $this->followingRedirects()->post($url)->assertOk()->assertSee('少し時間をおいてから送り直してください。');
        Mail::assertQueuedCount(1);

        $this->travel(31)->seconds();
        $this->followingRedirects()->post($url)->assertOk()->assertSee('招待を送り直しました');

        [$old, $new] = kitchenInviteTokens();
        $this->post('/kitchen/welcome', ['token' => $old])->assertSee('このリンクは使えません');
        $this->post('/kitchen/welcome', ['token' => $new])->assertSee('name="consent"', false);

        $latest = KitchenSignup::query()->orderByDesc('id')->firstOrFail();
        expect($latest->id)->not->toBe($first->id)
            ->and($latest->kitchen_name)->toBe('テスト弁当')
            ->and(AuditLog::query()->orderBy('id')->pluck('action')->all())->toBe(['kitchen.invited', 'kitchen.invite_resent']);

        // 止めた前の行は「招待中」の表に出さない
        expect(kitchenInviteRows($this->get('/ops/kitchens')))->toHaveCount(1);
    });

    it('もう登録されたメールには送らない。自分で登録した行は 404', function (): void {
        kitchenInvite($this);
        $signup = KitchenSignup::query()->sole();
        KitchenAccount::factory()->create(['email' => KITCHEN_INVITE_TO]);
        $this->travel(2)->minutes();

        $this->post(route('ops.kitchen_accounts.invitations.resend', $signup))
            ->assertRedirect('/ops/kitchens')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === 'このメールは、もう登録されています。' && $notice['tone'] === 'alert');

        $signup->forceFill(['invited_by_operator_id' => null])->save();
        $this->post(route('ops.kitchen_accounts.invitations.resend', $signup))->assertNotFound();

        Mail::assertQueuedCount(1);
    });
});

it('「招待中」の表に、受け取っていない招待を新しい順に出す（期限切れも）。受け取った物・自分で登録した行・アカウントか運営者にあるメールは出さず、1 つも無ければ表を出さない', function (): void {
    $this->travelTo('2026-12-18 16:00:00');
    kitchenInvite($this, 'expired@shop.example.test', null);
    kitchenInvite($this, 'accepted@shop.example.test');
    $this->travelTo('2026-12-22 03:00:00');
    KitchenSignup::query()->where('email', 'accepted@shop.example.test')->update(['used_at' => '2026-12-19 00:00:00']);
    kitchenInvite($this);
    config(['hirutasu.kitchen_self_signup' => true]);
    $this->post('/kitchen/signup', ['email' => 'self@shop.example.test', 'consent' => '1']);

    // 店が 1 つも無くても、招待のボタンと表は出る
    $response = $this->get('/ops/kitchens')->assertOk()
        ->assertSee('店はまだありません')
        ->assertSee('お店を招待')
        ->assertSee('招待を送り直す');
    expect(kitchenInviteRows($response))->toBe([
        [KITCHEN_INVITE_TO, 'テスト弁当', '招待中', '2026-12-25'],
        ['expired@shop.example.test', 'なし', '期限切れ', '2026-12-22'],
    ]);

    KitchenAccount::factory()->create(['email' => KITCHEN_INVITE_TO]);
    Operator::factory()->create(['email' => 'expired@shop.example.test']);
    $this->get('/ops/kitchens')->assertOk()->assertDontSee('招待中')->assertSee('お店を招待');
});
