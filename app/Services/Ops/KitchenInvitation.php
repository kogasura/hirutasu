<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Mail\Kitchen\InvitationMail;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Services\Kitchen\KitchenSignupService;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * お店の招待（ユーザー管理の「お店」）。
 * 登録の行（kitchen_signups）を同意なしで作り、/kitchen/welcome のリンクをメールで送る。
 * 受け取り（同意・パスワード・店とログインを作る）は KitchenOnboarding。
 * token・メール・店名は、ログ・監査・戻り値に出さない。
 */
final class KitchenInvitation
{
    /** 登録を続ける入口の route */
    private const string WELCOME_ROUTE = 'public.kitchen.welcome';

    /** リンクの期限（時間）。運営者の招待（config/auth.php の operator_invites）と同じ。InvitationMail の文とそろえる */
    private const int LINK_HOURS = 72;

    /** 同じメールに続けて送らない間（秒）。運営者の招待と同じ */
    private const int RESEND_WAIT_SECONDS = 60;

    public function __construct(
        private readonly Tokens $tokens,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 招待の行を作り、メールをキューに積む。同じメールの、使っていない前の行は止める。
     *
     * @param  string  $email  小文字にそろえたメール（KitchenInviteRequest で確かめた物）
     * @param  string|null  $kitchenName  店名。入れなければ null
     *
     * @throws InvitationRefused メールがオーナーか運営者で使われているとき・前に送ってから間もないとき
     */
    public function invite(string $email, ?string $kitchenName, Operator $invitedBy): void
    {
        $token = Tokens::generate();

        DB::transaction(function () use ($email, $kitchenName, $invitedBy, $token): void {
            $this->issue($email, $kitchenName, self::latest($email), $invitedBy, $token, 'kitchen.invited');
        });

        self::send($email, $token);
    }

    /**
     * 招待を送り直す。新しい行を作り、前のリンクは使えなくなる。
     * 古い画面から前の行を押しても、同じメールのいちばん新しい招待の店名で送る。
     *
     * @throws InvitationRefused もう登録されているとき・前に送ってから間もないとき
     */
    public function resend(KitchenSignup $signup, Operator $resentBy): void
    {
        $token = Tokens::generate();

        DB::transaction(function () use ($signup, $resentBy, $token): void {
            // 同じ招待の送り直しが同時に走っても、行の鍵で順に確かめる
            $target = KitchenSignup::query()->lockForUpdate()->findOrFail($signup->id);
            $latest = self::latest($target->email) ?? $target;

            $this->issue($target->email, $latest->kitchen_name, $latest, $resentBy, $token, 'kitchen.invite_resent');
        });

        self::send($signup->email, $token);
    }

    /** そのメールの、いちばん新しい招待の行 */
    private static function latest(string $email): ?KitchenSignup
    {
        return KitchenSignup::query()
            ->where('email', $email)
            ->whereNotNull('invited_by_operator_id')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * 送ってよいかを確かめ、前の行を止めて、新しい行と監査を書く。tx の中で呼ぶ。
     *
     * @throws InvitationRefused
     */
    private function issue(string $email, ?string $kitchenName, ?KitchenSignup $latest, Operator $operator, #[\SensitiveParameter] string $token, string $action): void
    {
        // 同じメールで 2 つのロールを作らない（設計書 §4-2）
        if (KitchenAccount::emailTaken($email) || Operator::emailTaken($email)) {
            throw new InvitationRefused('このメールは、もう登録されています。');
        }

        $now = CarbonImmutable::now('UTC');

        if ($latest !== null && $latest->created_at->greaterThan($now->subSeconds(self::RESEND_WAIT_SECONDS))) {
            throw new InvitationRefused('少し時間をおいてから送り直してください。');
        }

        KitchenSignupService::stopUnused($email, $now);

        $signup = new KitchenSignup;
        $signup->forceFill([
            'email' => $email,
            'token_hash' => $this->tokens->hash($token),
            'expires_at' => $now->addHours(self::LINK_HOURS),
            'invited_by_operator_id' => $operator->id,
            'kitchen_name' => $kitchenName,
        ]);
        $signup->save();

        // メールと店名は metadata に書かない
        $this->audit->write(ActorType::Operator, $operator->id, $action, 'kitchen_signup', $signup->id);
    }

    private static function send(string $email, #[\SensitiveParameter] string $token): void
    {
        Mail::to($email)->queue(new InvitationMail(route(self::WELCOME_ROUTE, ['token' => $token])));
    }
}
