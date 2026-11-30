<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Mail\Ops\InviteMail;
use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

// 運営者の一覧・招待・招待の送り直し・止める／戻す（設計書 §13-2・§11-5・§4-2・Q-10）。

/**
 * 正しい招待の入力。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function operatorsInput(array $over = []): array
{
    return [
        'email' => 'new-ops@hirutasu.example.jp',
        'display_name' => '運営 次郎',
        ...$over,
    ];
}

/**
 * 運営者の監査の行（書いた順）。
 *
 * @return list<AuditLog>
 */
function operatorsAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'operator')->orderBy('id')->get()->all();
}

/** 招待だけの運営者（パスワードをまだ決めていない） */
function operatorsInvited(string $email = 'invited@hirutasu.example.jp'): Operator
{
    return Operator::factory()->create(['email' => $email, 'password_set_at' => null]);
}

/** 運営者を止める（disabled_at を書く） */
function operatorsDisable(Operator $operator): void
{
    StateWrites::run(fn () => $operator->forceFill(['disabled_at' => now()])->save());
}

/**
 * 断る道の試験の相手。招待中の人を作り、戻すの道なら止めておく（断られた後も止めたままか見る）。
 * path の {id} をその人の id に置き換えて返す。
 *
 * @return array{Operator, bool, string}
 */
function operatorsTargetFor(string $path): array
{
    $disabled = str_ends_with($path, '/enable');
    $target = operatorsInvited();
    if ($disabled) {
        operatorsDisable($target);
    }

    return [$target, $disabled, str_replace('{id}', (string) $target->id, $path)];
}

/** 何も変わっていない（運営者は 2 人・止めた状態のまま・監査も招待もメールも無い） */
function operatorsAssertUntouched(Operator $target, bool $disabled): void
{
    expect(Operator::query()->count())->toBe(2)
        ->and($target->refresh()->disabled_at !== null)->toBe($disabled)
        ->and(operatorsAudits())->toBe([])
        ->and(DB::table('operator_invites')->count())->toBe(0);
    Mail::assertNothingQueued();
}

beforeEach(function (): void {
    Mail::fake();
    $this->me = Operator::factory()->create(['email' => 'me@hirutasu.example.jp']);
});

describe('ログイン', function (): void {
    it('運営者でなければ運営者のログインへ戻し、何も変えない', function (?string $who, string $method, string $path): void {
        [$target, $disabled, $path] = operatorsTargetFor($path);

        if ($who === 'kitchen') {
            $this->actingAs(KitchenAccount::factory()->create(), 'kitchen');
        }

        $this->call($method, $path, operatorsInput())->assertRedirect('/ops/login');

        operatorsAssertUntouched($target, $disabled);
    })->with([
        'ログインしていない' => [null],
        '店のオーナー（kitchen の guard）' => ['kitchen'],
    ])->with([
        ['GET', '/ops/operators'],
        ['POST', '/ops/operators'],
        ['POST', '/ops/operators/{id}/resend'],
        ['POST', '/ops/operators/{id}/disable'],
        ['POST', '/ops/operators/{id}/enable'],
    ]);
});

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('メール・状態・最後の招待の日（JST）を id の順に出す', function (): void {
        // 2026-12-01 15:30 UTC は JST で 12-02
        $this->travelTo('2026-12-01 15:30:00');
        $this->post('/ops/operators', operatorsInput(['email' => 'b@hirutasu.example.jp']))->assertRedirect();
        $this->travelTo('2026-12-03 01:00:00');
        $disabled = Operator::factory()->create(['email' => 'c@hirutasu.example.jp']);
        operatorsDisable($disabled);

        $response = $this->get('/ops/operators')->assertOk();

        $response->assertSeeInOrder([
            'me@hirutasu.example.jp', '有効',
            'b@hirutasu.example.jp', '招待中', '最後の招待 <span class="num">2026-12-02</span>',
            'c@hirutasu.example.jp', '止めています',
        ], false);
        // 招待の記録の無い人には、招待の日を出さない
        expect(substr_count((string) $response->getContent(), '最後の招待'))->toBe(1);
    });

    it('招待中の人には送り直しと止める、止めた人には戻す、ほかの有効な人には止めるを出す。自分には出さない', function (): void {
        $invited = operatorsInvited();
        $active = Operator::factory()->create();
        $disabled = Operator::factory()->create();
        operatorsDisable($disabled);

        $html = (string) $this->get('/ops/operators')->assertOk()->getContent();

        expect($html)->toContain('action="'.url('/ops/operators/'.$invited->id.'/resend').'"')
            ->and($html)->toContain('action="'.url('/ops/operators/'.$invited->id.'/disable').'"')
            ->and($html)->toContain('action="'.url('/ops/operators/'.$active->id.'/disable').'"')
            ->and($html)->toContain('action="'.url('/ops/operators/'.$disabled->id.'/enable').'"')
            ->and($html)->not->toContain('/ops/operators/'.$this->me->id.'/')
            ->and(substr_count($html, '/resend"'))->toBe(1)
            ->and(substr_count($html, '/disable"'))->toBe(2)
            ->and(substr_count($html, '/enable"'))->toBe(1)
            ->and($html)->toContain('action="'.url('/ops/operators').'"');
    });
});

describe('招待', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('行を作り、招待のメールを積み、監査を 1 行書いて一覧へ戻す', function (): void {
        $response = $this->post('/ops/operators', operatorsInput(['email' => ' New-Ops@Hirutasu.Example.JP　', 'display_name' => '　運営 次郎 ']));

        $response->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator-invite' && $notice['text'] === '招待を送りました');

        $invited = Operator::query()->where('email', 'new-ops@hirutasu.example.jp')->sole();
        expect($invited->display_name)->toBe('運営 次郎')
            ->and($invited->password_set_at)->toBeNull()
            ->and($invited->disabled_at)->toBeNull();

        Mail::assertQueued(InviteMail::class, fn (InviteMail $mail): bool => $mail->hasTo('new-ops@hirutasu.example.jp')
            && str_starts_with($mail->inviteUrl, url('/ops/welcome').'?token='));
        Mail::assertQueuedCount(1);
        expect(DB::table('operator_invites')->where('email', 'new-ops@hirutasu.example.jp')->count())->toBe(1);

        // メールと表示名を書かない（決まった形と丸ごと比べる）
        $audits = operatorsAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('operator.invited')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->me->id)
            ->and($audits[0]->target_id)->toBe((string) $invited->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['via' => 'screen']]);
    });

    it('同じメールの人が居れば断り、行も監査もメールも作らない', function (string $taken): void {
        if ($taken === 'owner') {
            KitchenAccount::factory()->create(['email' => 'new-ops@hirutasu.example.jp']);
        } else {
            $other = Operator::factory()->create(['email' => 'new-ops@hirutasu.example.jp']);
            if ($taken === 'disabled') {
                operatorsDisable($other);
            }
        }
        $operators = Operator::query()->count();

        $this->from('/ops/operators')
            ->post('/ops/operators', operatorsInput(['email' => 'NEW-OPS@hirutasu.example.jp']))
            ->assertRedirect('/ops/operators')
            ->assertSessionHasErrors(['email' => 'このメールは使えません。']);

        expect(Operator::query()->count())->toBe($operators)
            ->and(operatorsAudits())->toBe([])
            ->and(DB::table('operator_invites')->count())->toBe(0);
        Mail::assertNothingQueued();
    })->with([
        'オーナーと同じ' => ['owner'],
        '有効な運営者と同じ' => ['operator'],
        '止めた運営者と同じ' => ['disabled'],
    ]);

    it('同じメールで断った文をメールの欄の下に出し、入れた値を戻す', function (): void {
        // assertSessionHasErrors を挟むと、次の要求で errors の flash が見えなくなるので、ここでは画面だけを見る
        KitchenAccount::factory()->create(['email' => 'new-ops@hirutasu.example.jp']);

        $this->from('/ops/operators')
            ->post('/ops/operators', operatorsInput(['email' => ' NEW-OPS@hirutasu.example.jp']))
            ->assertRedirect('/ops/operators');

        $this->get('/ops/operators')
            ->assertSee('＊このメールは使えません。')
            ->assertSee('value="new-ops@hirutasu.example.jp"', false)
            ->assertSee('value="運営 次郎"', false);
    });

    it('入力が違えば断り、行も監査もメールも作らない', function (string $field, mixed $value): void {
        $this->from('/ops/operators')
            ->post('/ops/operators', operatorsInput([$field => $value]))
            ->assertRedirect('/ops/operators')
            ->assertSessionHasErrors($field);

        expect(Operator::query()->count())->toBe(1)
            ->and(operatorsAudits())->toBe([]);
        Mail::assertNothingQueued();
    })->with([
        'メールが空' => ['email', ''],
        'メールが全角の空白だけ' => ['email', '　'],
        'メールの形が違う' => ['email', 'not-an-email'],
        'メールに ASCII でない字' => ['email', 'ｏｐｓ@hirutasu.example.jp'],
        'メールの @ の前が日本語' => ['email', '運営@hirutasu.example.jp'],
        'メールが 255 字' => ['email', str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 59).'.jp'],
        'メールが配列' => ['email', ['a@hirutasu.example.jp']],
        '表示名が空' => ['display_name', ''],
        '表示名が全角の空白だけ' => ['display_name', '　'],
        '表示名が 51 字' => ['display_name', str_repeat('あ', 51)],
        '表示名に NUL' => ['display_name', "運営\0次郎"],
        '表示名に改行' => ['display_name', "運営\n次郎"],
        '表示名に行の区切り（U+2028）' => ['display_name', "運営\u{2028}次郎"],
        '表示名に段の区切り（U+2029）' => ['display_name', "運営\u{2029}次郎"],
        '表示名に向きを変える字（U+202E）' => ['display_name', "運営\u{202E}次郎"],
        '表示名に向きを変える字（U+2066）' => ['display_name', "運営\u{2066}次郎"],
    ]);

    it('メールは 254 字まで、表示名は 50 字まで受ける。表示名の ZWJ は通す', function (): void {
        $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.jp';
        expect(strlen($email))->toBe(254);

        $name = str_repeat('あ', 24)."\u{200D}".str_repeat('あ', 25);
        expect(mb_strlen($name))->toBe(50);

        $this->post('/ops/operators', operatorsInput(['email' => $email, 'display_name' => $name]))
            ->assertRedirect('/ops/operators')
            ->assertSessionHasNoErrors();

        expect(Operator::query()->where('email', $email)->sole()->display_name)->toBe($name);
        Mail::assertQueuedCount(1);
    });

    it('断った理由を日本語で項目の下に出す', function (): void {
        $this->from('/ops/operators')
            ->post('/ops/operators', operatorsInput(['email' => 'x', 'display_name' => "運営\n次郎"]));

        $this->get('/ops/operators')
            ->assertSee('＊メールの形が違います')
            ->assertSee('＊表示名に使えない字が入っています')
            ->assertSee('aria-invalid="true"', false);
    });
});

describe('送り直し', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('招待中の人に送り直し、監査を書く。60 秒の内は断る', function (): void {
        $this->travelTo('2026-12-01 03:00:00');
        $this->post('/ops/operators', operatorsInput())->assertRedirect();
        $invited = Operator::query()->where('email', 'new-ops@hirutasu.example.jp')->sole();
        $firstToken = DB::table('operator_invites')->value('token');

        // 60 秒の内は送らない
        $this->travel(30)->seconds();
        $this->post('/ops/operators/'.$invited->id.'/resend')
            ->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator-resend-'.$invited->id
                && $notice['text'] === '少し時間をおいてから送り直してください。'
                && $notice['tone'] === 'alert');
        Mail::assertQueuedCount(1);
        expect(operatorsAudits())->toHaveCount(1);

        $this->travel(31)->seconds();
        $this->post('/ops/operators/'.$invited->id.'/resend')
            ->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator-resend-'.$invited->id
                && $notice['text'] === '招待を送り直しました'
                && $notice['tone'] === 'ok');

        Mail::assertQueuedCount(2);
        // 前のリンクは使えなくなる（token が替わる）
        expect(DB::table('operator_invites')->count())->toBe(1)
            ->and(DB::table('operator_invites')->value('token'))->not->toBe($firstToken);

        $audits = operatorsAudits();
        expect($audits)->toHaveCount(2)
            ->and($audits[1]->action)->toBe('operator.invite_resent')
            ->and($audits[1]->actor_id)->toBe($this->me->id)
            ->and($audits[1]->target_id)->toBe((string) $invited->id)
            ->and($audits[1]->metadata)->toEqual(['detail' => ['via' => 'screen']]);
    });

    it('期限の切れた招待も送り直せる。最後の招待の日は送り直した日にする', function (): void {
        $this->travelTo('2026-12-01 03:00:00');
        $this->post('/ops/operators', operatorsInput())->assertRedirect();
        $invited = Operator::query()->where('email', 'new-ops@hirutasu.example.jp')->sole();

        $this->travelTo('2026-12-05 03:00:00');
        $this->post('/ops/operators/'.$invited->id.'/resend')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '招待を送り直しました');

        Mail::assertQueuedCount(2);
        expect(operatorsAudits())->toHaveCount(2);

        $this->get('/ops/operators')
            ->assertOk()
            ->assertSee('最後の招待 <span class="num">2026-12-05</span>', false)
            ->assertDontSee('2026-12-01');
    });

    it('止めた人・パスワードを決めた人には送らない', function (bool $disabled, string $text): void {
        $target = $disabled ? operatorsInvited() : Operator::factory()->create();
        if ($disabled) {
            operatorsDisable($target);
        }

        $this->post('/ops/operators/'.$target->id.'/resend')
            ->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator-'.$target->id
                && $notice['text'] === $text
                && $notice['tone'] === 'alert');

        // 断りの字は、その行の『戻す』や『止める』の下に出る
        $this->get('/ops/operators')->assertOk()->assertSee($text);

        Mail::assertNothingQueued();
        expect(operatorsAudits())->toBe([])
            ->and(DB::table('operator_invites')->count())->toBe(0);
    })->with([
        '止めた人' => [true, 'この運営者は止めてあります。'],
        'パスワードを決めた人' => [false, 'この運営者はもうパスワードを決めています。'],
    ]);
});

describe('止める・戻す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('止めると disabled_at を立て、監査を 1 行書く。押し直しても重ねない。ほかの人は変えない', function (): void {
        $target = Operator::factory()->create();
        $other = Operator::factory()->create();
        $this->travelTo('2026-12-10 03:04:05');

        $this->post('/ops/operators/'.$target->id.'/disable')
            ->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator-'.$target->id && $notice['text'] === '止めました');

        expect($target->refresh()->disabled_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05');

        $this->travelTo('2026-12-10 05:00:00');
        $this->post('/ops/operators/'.$target->id.'/disable')->assertRedirect('/ops/operators');

        expect($target->refresh()->disabled_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05');

        $audits = operatorsAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('operator.disabled')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->me->id)
            ->and($audits[0]->target_id)->toBe((string) $target->id)
            ->and($audits[0]->metadata)->toBeNull()
            ->and($other->refresh()->disabled_at)->toBeNull()
            ->and($this->me->refresh()->disabled_at)->toBeNull();
    });

    it('招待中の人も止められる', function (): void {
        $target = operatorsInvited();

        $this->post('/ops/operators/'.$target->id.'/disable')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '止めました');

        expect($target->refresh()->disabled_at)->not->toBeNull()
            ->and(operatorsAudits())->toHaveCount(1);
    });

    it('招待中の人を止めると招待のリンクを消し、戻しても前のリンクは使えない。ほかの人の招待は残す', function (): void {
        $this->post('/ops/operators', operatorsInput())->assertRedirect('/ops/operators');
        $this->post('/ops/operators', operatorsInput(['email' => 'other-ops@hirutasu.example.jp']))->assertRedirect('/ops/operators');
        $target = Operator::query()->where('email', 'new-ops@hirutasu.example.jp')->sole();

        $mails = Mail::queued(InviteMail::class, fn (InviteMail $mail): bool => $mail->hasTo('new-ops@hirutasu.example.jp'))->values();
        expect($mails)->toHaveCount(1);
        /** @var InviteMail $mail */
        $mail = $mails[0];
        $link = opsLinkFromUrl($mail->inviteUrl);

        $this->post('/ops/operators/'.$target->id.'/disable')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '止めました');

        expect(DB::table('operator_invites')->where('email', 'new-ops@hirutasu.example.jp')->count())->toBe(0)
            ->and(DB::table('operator_invites')->where('email', 'other-ops@hirutasu.example.jp')->count())->toBe(1);

        $this->post('/ops/operators/'.$target->id.'/enable')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '戻しました');
        Auth::forgetGuards();

        // 戻した後も、前のリンクではパスワードを決められない
        opsLinkPost('/ops/welcome/check', $link)
            ->assertOk()
            ->assertSee('このリンクは使えません')
            ->assertDontSee('name="password"', false);
        opsLinkPost('/ops/welcome', $link, ['password' => 'first-password']);

        expect($target->refresh()->password_set_at)->toBeNull()
            ->and($target->disabled_at)->toBeNull();
    });

    it('戻すと disabled_at を外し、監査を 1 行書く。押し直しても重ねない。ほかの人は変えない', function (): void {
        $target = Operator::factory()->create();
        $other = Operator::factory()->create();
        operatorsDisable($target);
        operatorsDisable($other);

        $this->post('/ops/operators/'.$target->id.'/enable')
            ->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator-'.$target->id && $notice['text'] === '戻しました');

        expect($target->refresh()->disabled_at)->toBeNull();

        $this->post('/ops/operators/'.$target->id.'/enable')->assertRedirect('/ops/operators');

        $audits = operatorsAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('operator.enabled')
            ->and($audits[0]->actor_id)->toBe($this->me->id)
            ->and($audits[0]->target_id)->toBe((string) $target->id)
            ->and($audits[0]->metadata)->toBeNull()
            ->and($other->refresh()->disabled_at)->not->toBeNull();
    });

    it('自分は止められない', function (): void {
        Operator::factory()->create();

        $this->post('/ops/operators/'.$this->me->id.'/disable')
            ->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '自分は止められません' && $notice['tone'] === 'alert');

        expect($this->me->refresh()->disabled_at)->toBeNull()
            ->and(operatorsAudits())->toBe([]);
    });

    it('パスワードを決めた有効な運営者が 1 人だけなら、その人を止められない。招待だけの人は数えない', function (): void {
        // 自分が別の運営者に止められた直後（同時に止め合った後の側）をまねる。guard はまだ自分を覚えている
        $last = Operator::factory()->create();
        operatorsInvited();
        operatorsDisable($this->me);

        $this->post('/ops/operators/'.$last->id.'/disable')
            ->assertRedirect('/ops/operators')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator-'.$last->id
                && $notice['text'] === '有効な運営者が 1 人だけなので止められません'
                && $notice['tone'] === 'alert');

        expect($last->refresh()->disabled_at)->toBeNull()
            ->and(operatorsAudits())->toBe([]);
    });

    it('無い運営者は 404', function (string $suffix): void {
        $missing = Operator::query()->max('id') + 1;

        $this->post('/ops/operators/'.$missing.$suffix)->assertNotFound();

        expect(operatorsAudits())->toBe([]);
        Mail::assertNothingQueued();
    })->with(['/resend', '/disable', '/enable']);
});

it('止めた運営者は、次の要求でログインが切れる', function (): void {
    $target = Operator::factory()->create();
    $guardKey = Auth::guard('operator')->getName();

    // 止める前は、セッションのログインで入れる
    $this->withSession([$guardKey => $target->id])->get('/ops/operators')->assertOk();
    Auth::forgetGuards();

    $this->actingAs($this->me, 'operator')
        ->post('/ops/operators/'.$target->id.'/disable')
        ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '止めました');
    expect($target->refresh()->disabled_at)->not->toBeNull();
    Auth::forgetGuards();

    // 同じセッションの次の要求は、ログインしていない扱い
    $this->withSession([$guardKey => $target->id])->get('/ops/operators')->assertRedirect('/ops/login');
    expect(Auth::guard('operator')->user())->toBeNull();
});

describe('CSRF', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');

        // テストの間は CSRF の検査が外れるので、外れない形に差し替える
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    });

    it('token の無い送信は 419 で断り、何も変えない', function (string $suffix): void {
        [$target, $disabled, $path] = operatorsTargetFor('/ops/operators'.$suffix);

        $this->post($path, operatorsInput())->assertStatus(419);

        operatorsAssertUntouched($target, $disabled);
    })->with(['', '/{id}/resend', '/{id}/disable', '/{id}/enable']);

    it('token が合えば通る', function (): void {
        $this->withSession(['_token' => 'test-token'])
            ->post('/ops/operators', operatorsInput(['_token' => 'test-token']))
            ->assertRedirect('/ops/operators');

        expect(Operator::query()->count())->toBe(2);
        Mail::assertQueuedCount(1);
    });
});
