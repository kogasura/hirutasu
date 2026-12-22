<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Mail\Ops\InviteMail;
use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

// ユーザー管理（運営者のアカウント）: 一覧・詳細・招待・名前の変更・招待の送り直し・停止／再開（設計書 §13-2・§11-5・§4-2・Q-10）。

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

beforeEach(function (): void {
    Mail::fake();
    $this->me = Operator::factory()->create(['email' => 'me@hirutasu.example.jp']);
});

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('メール（詳細へのリンク）・ユーザー名・状態（利用中／招待中／停止中）を id の順に出す。操作は置かない', function (): void {
        $invited = operatorsInvited('b@hirutasu.example.jp');
        $invited->forceFill(['display_name' => '運営 <次郎>'])->save();
        $disabled = Operator::factory()->create(['email' => 'c@hirutasu.example.jp']);
        operatorsDisable($disabled);

        $this->get('/ops/operators')->assertOk()
            ->assertSeeInOrder([
                'href="'.route('ops.operators.show', $this->me).'">me@hirutasu.example.jp</a>', '<td>なし</td>', '<td class="ops-nowrap">利用中</td>',
                'href="'.route('ops.operators.show', $invited).'">b@hirutasu.example.jp</a>', '<td>運営 &lt;次郎&gt;</td>', '<td class="ops-nowrap">招待中</td>',
                'href="'.route('ops.operators.show', $disabled).'">c@hirutasu.example.jp</a>', '<td>なし</td>', '<td class="ops-nowrap">停止中</td>',
            ], false)
            ->assertDontSee('名前を変更')
            ->assertDontSee('再開する')
            ->assertDontSee('招待を送り直す');
    });

    it('20 件ずつ送る', function (): void {
        Operator::factory()->count(20)->create();
        $last = Operator::query()->orderByDesc('id')->firstOrFail();

        $this->get('/ops/operators')->assertOk()->assertSee('全 21 件中 1〜20 件')->assertDontSee($last->email);
        $this->get('/ops/operators?page=2')->assertOk()->assertSee('全 21 件中 21〜21 件')->assertSee($last->email);
    });
});

describe('詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('メール・ユーザー名・状態と、状態に合う操作だけを出す', function (string $state, string $label, string $action): void {
        $target = Operator::factory()->create([
            'email' => 'target@hirutasu.example.jp',
            'display_name' => '運営 三郎',
            'password_set_at' => $state === 'invited' ? null : now(),
        ]);
        if ($state === 'disabled') {
            operatorsDisable($target);
        }

        $response = $this->get('/ops/operators/'.$target->id)->assertOk()
            ->assertSeeInOrder(['<dd>target@hirutasu.example.jp</dd>', '<dd>運営 三郎</dd>', '<dd>'.$label.'</dd>'], false);

        foreach (['disable', 'enable', 'resend'] as $name) {
            $form = 'action="'.route('ops.operators.'.$name, $target).'"';
            $name === $action ? $response->assertSee($form, false) : $response->assertDontSee($form, false);
        }
    })->with([
        '利用中' => ['active', '利用中', 'disable'],
        '招待中' => ['invited', '招待中', 'resend'],
        '停止中' => ['disabled', '停止中', 'enable'],
    ]);

    it('自分の詳細には「停止する」を出さない', function (): void {
        $this->get('/ops/operators/'.$this->me->id)->assertOk()
            ->assertSee('me@hirutasu.example.jp')
            ->assertDontSee('停止する');
    });
});

describe('招待', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('行を作り、招待のメールを積み、監査を 1 行書いて一覧へ戻す。ユーザー名は前後の空白を落として入れる', function (): void {
        $response = $this->post('/ops/operators', operatorsInput(['email' => ' New-Ops@Hirutasu.Example.JP　', 'display_name' => ' 運営 次郎　']));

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

        // 名前とメールを書かない（決まった形と丸ごと比べる）
        $audits = operatorsAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('operator.invited')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->me->id)
            ->and($audits[0]->target_id)->toBe((string) $invited->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['via' => 'screen']]);
    });

    it('オーナーと同じメールは断り、行も監査もメールも作らない', function (): void {
        KitchenAccount::factory()->create(['email' => 'new-ops@hirutasu.example.jp']);
        $operators = Operator::query()->count();

        $this->from('/ops/operators')
            ->post('/ops/operators', operatorsInput(['email' => 'NEW-OPS@hirutasu.example.jp']))
            ->assertRedirect('/ops/operators')
            ->assertSessionHasErrors(['email' => 'このメールは使えません。']);

        expect(Operator::query()->count())->toBe($operators)
            ->and(operatorsAudits())->toBe([])
            ->and(DB::table('operator_invites')->count())->toBe(0);
        Mail::assertNothingQueued();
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
        'メールの形が違う' => ['email', 'not-an-email'],
        'ユーザー名が空白だけ' => ['display_name', ' 　'],
        'ユーザー名が 51 字' => ['display_name', str_repeat('あ', 51)],
    ]);
});

describe('名前の変更', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('ユーザー名を変え、監査を 1 行書いて詳細へ戻す。同じ名前なら監査を重ねない。ほかの人は変えない', function (): void {
        $target = Operator::factory()->create(['email' => 'target@hirutasu.example.jp']);

        $detail = '/ops/operators/'.$target->id;

        $this->put($detail, ['display_name' => ' 運営 三郎　'])->assertRedirect($detail);
        $this->get($detail)->assertOk()->assertSee('<dd>運営 三郎</dd>', false)->assertSee('名前を変更しました');

        $this->put($detail, ['display_name' => '運営 三郎'])->assertRedirect($detail);

        // 名前とメールを書かない
        $audits = operatorsAudits();
        expect($target->refresh()->display_name)->toBe('運営 三郎')
            ->and($this->me->refresh()->display_name)->toBeNull()
            ->and($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('operator.renamed')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->me->id)
            ->and($audits[0]->target_id)->toBe((string) $target->id)
            ->and($audits[0]->metadata)->toBeNull();
    });

    it('入力が違えば断って詳細へ戻し、名前も監査も変えない', function (string $name): void {
        $detail = '/ops/operators/'.$this->me->id;

        $this->from($detail)
            ->put($detail, ['display_name' => $name])
            ->assertRedirect($detail)
            ->assertSessionHasErrors('display_name');

        expect($this->me->refresh()->display_name)->toBeNull()
            ->and(operatorsAudits())->toBe([]);
    })->with([
        '空' => [''],
        '改行が入っている' => ["運営\n三郎"],
    ]);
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
            ->assertRedirect('/ops/operators/'.$invited->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator'
                && $notice['text'] === '少し時間をおいてから送り直してください。'
                && $notice['tone'] === 'alert');
        Mail::assertQueuedCount(1);
        expect(operatorsAudits())->toHaveCount(1);

        $this->travel(31)->seconds();
        $this->post('/ops/operators/'.$invited->id.'/resend')
            ->assertRedirect('/ops/operators/'.$invited->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator'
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

    it('止めた人には送らない', function (): void {
        $target = operatorsInvited();
        operatorsDisable($target);
        $text = 'この運営者は止めてあります。';

        $this->post('/ops/operators/'.$target->id.'/resend')
            ->assertRedirect('/ops/operators/'.$target->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator'
                && $notice['text'] === $text
                && $notice['tone'] === 'alert');

        // 断りの字は詳細に出る
        $this->get('/ops/operators/'.$target->id)->assertOk()->assertSee($text);

        Mail::assertNothingQueued();
        expect(operatorsAudits())->toBe([])
            ->and(DB::table('operator_invites')->count())->toBe(0);
    });
});

describe('停止・再開', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->me, 'operator');
    });

    it('止めると disabled_at を立て、監査を 1 行書く。押し直しても重ねない。ほかの人は変えない', function (): void {
        $target = Operator::factory()->create();
        $other = Operator::factory()->create();
        $this->travelTo('2026-12-10 03:04:05');

        $this->post('/ops/operators/'.$target->id.'/disable')
            ->assertRedirect('/ops/operators/'.$target->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator' && $notice['text'] === '停止しました');

        expect($target->refresh()->disabled_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05');

        $this->travelTo('2026-12-10 05:00:00');
        $this->post('/ops/operators/'.$target->id.'/disable')->assertRedirect('/ops/operators/'.$target->id);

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
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '停止しました');

        expect(DB::table('operator_invites')->where('email', 'new-ops@hirutasu.example.jp')->count())->toBe(0)
            ->and(DB::table('operator_invites')->where('email', 'other-ops@hirutasu.example.jp')->count())->toBe(1);

        $this->post('/ops/operators/'.$target->id.'/enable')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '再開しました');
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
            ->assertRedirect('/ops/operators/'.$target->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator' && $notice['text'] === '再開しました');

        expect($target->refresh()->disabled_at)->toBeNull();
        $this->get('/ops/operators/'.$target->id)->assertOk()->assertSee('再開しました');

        $this->post('/ops/operators/'.$target->id.'/enable')->assertRedirect('/ops/operators/'.$target->id);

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
            ->assertRedirect('/ops/operators/'.$this->me->id)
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
            ->assertRedirect('/ops/operators/'.$last->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'operator'
                && $notice['text'] === '有効な運営者が 1 人だけなので止められません'
                && $notice['tone'] === 'alert');

        expect($last->refresh()->disabled_at)->toBeNull()
            ->and(operatorsAudits())->toBe([]);
    });
});

it('止めた運営者は、次の要求でログインが切れる', function (): void {
    $target = Operator::factory()->create();
    $guardKey = Auth::guard('operator')->getName();

    // 止める前は、セッションのログインで入れる
    $this->withSession([$guardKey => $target->id])->get('/ops/operators')->assertOk();
    Auth::forgetGuards();

    $this->actingAs($this->me, 'operator')
        ->post('/ops/operators/'.$target->id.'/disable')
        ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '停止しました');
    expect($target->refresh()->disabled_at)->not->toBeNull();
    Auth::forgetGuards();

    // 同じセッションの次の要求は、ログインしていない扱い
    $this->withSession([$guardKey => $target->id])->get('/ops/operators')->assertRedirect('/ops/login');
    expect(Auth::guard('operator')->user())->toBeNull();
});
