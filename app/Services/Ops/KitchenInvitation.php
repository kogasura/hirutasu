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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * お店の招待と、まだ受け取っていない招待の一覧（店の一覧の「お店を招待」と「招待中」）。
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

    /** デッドロックに当たったときにやり直す回数（tx の中で全部読み直す） */
    private const int TX_ATTEMPTS = 3;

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
            $this->issue($email, $kitchenName, self::lockAndFindLatest($email), $invitedBy, $token, 'kitchen.invited');
        }, self::TX_ATTEMPTS);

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
            // 押した行だけを先に握らない（握る順がずれる）。行のメールは変わらないので、メールで全部握る
            $latest = self::lockAndFindLatest($signup->email) ?? $signup;

            $this->issue($signup->email, $latest->kitchen_name, $latest, $resentBy, $token, 'kitchen.invite_resent');
        }, self::TX_ATTEMPTS);

        self::send($signup->email, $token);
    }

    /**
     * まだ受け取っていない招待（新しい順）。期限の切れた物も、片付け（KitchenSignupPruner）で消えるまで出す。
     * 送り直しなどで止めた前の行は出さない（同じメールの、いちばん新しい招待だけ）。
     * 自分で登録し直してアカウントができたメールと、運営者にあるメールも出さない。
     *
     * @return Collection<int, KitchenSignup>
     */
    public function pendingInvitations(): Collection
    {
        $latest = KitchenSignup::query()->selectRaw('MAX(id)')->whereNotNull('invited_by_operator_id')->groupBy('email');

        return KitchenSignup::query()
            ->whereIn('id', $latest)
            ->whereNull('used_at')
            ->whereNotIn('email', KitchenAccount::query()->select('email'))
            ->whereNotIn('email', Operator::query()->select('email'))
            ->orderByDesc('id')
            ->get();
    }

    /**
     * そのメールの行を id の小さい順に全部握ってから、いちばん新しい招待の行を読む。tx の頭で呼ぶ。
     * 同じメールへの招待と送り直しは、ここで順番になる。行が 1 つも無い初めての招待が同時に来たときは、どちらも通す。
     */
    private static function lockAndFindLatest(string $email): ?KitchenSignup
    {
        KitchenSignup::query()->where('email', $email)->orderBy('id')->lockForUpdate()->get();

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
