<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Text\JpText;
use App\Mail\Ops\InviteMail;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * 運営者の招待（設計書 §11-5 の 1・2・§12-2）。
 * 使えないパスワードで行を作り、招待の broker（operator_invites・72 時間）のリンクをメールで送る。
 * 最初の 1 人は artisan のコマンドから（招いた人は null）、2 人目からは画面から呼ぶ。
 */
final class OperatorInvitation
{
    /** 招待の broker の名前（config/auth.php） */
    private const string BROKER = 'operator_invites';

    /** パスワードを決める画面。route はまだ無いので字で組む */
    private const string WELCOME_PATH = '/ops/welcome';

    /** 表示名の長さ（operators.display_name） */
    private const int DISPLAY_NAME_MAX = 50;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 運営者の行を作り、招待のメールをキューに積む。
     *
     * @param  Operator|null  $invitedBy  招いた運営者。コマンドからなら null
     *
     * @throws InvalidArgumentException メールの形か表示名の長さが違うとき
     * @throws InvitationRefused メールが運営者かオーナーで使われているとき
     */
    public function invite(string $email, string $displayName, ?Operator $invitedBy): Operator
    {
        $email = self::normalizeEmail($email);
        $displayName = self::normalizeDisplayName($displayName);

        try {
            $operator = DB::transaction(function () use ($email, $displayName, $invitedBy): Operator {
                // 同じメールで 2 つのロールを作らない（設計書 §4-2）
                if (Operator::emailTaken($email) || KitchenAccount::emailTaken($email)) {
                    throw new InvitationRefused;
                }

                $operator = new Operator;
                // 誰にも知らせない乱数。cast がハッシュにするので、このパスワードでは入れない
                $operator->forceFill([
                    'email' => $email,
                    'password' => Str::random(64),
                    'display_name' => $displayName,
                ]);
                $operator->save();

                // メールは metadata に書かない
                $this->audit->write(
                    ActorType::Operator,
                    $invitedBy?->id,
                    'operator.invited',
                    'operator',
                    $operator->id,
                    ['detail' => ['via' => $invitedBy === null ? 'artisan' : 'screen']],
                );

                return $operator;
            });
        } catch (UniqueConstraintViolationException) {
            // 同じメールの招待が同時に走ると、後の側は一意の制約に当たる。
            // 元の例外の文には SQL の値（メール）が入るので、previous に渡さない。
            throw new InvitationRefused;
        }

        $this->sendInvite($operator, self::broker());

        return $operator;
    }

    /**
     * まだパスワードを決めていない運営者に、招待を送り直す。前のリンクは使えなくなる。
     * 監査は tx の中で書き、token とメールは tx の後に作る。
     *
     * @param  Operator|null  $resentBy  送り直した運営者。コマンドからなら null
     *
     * @throws InvitationRefused 止めてあるとき・もうパスワードを決めているとき・前に送ってから間もないとき
     */
    public function resend(Operator $operator, ?Operator $resentBy): void
    {
        $broker = self::broker();

        $target = DB::transaction(function () use ($operator, $resentBy, $broker): Operator {
            // 同じ人への送り直しが同時に走っても、行の鍵で順に確かめる
            $target = Operator::query()->lockForUpdate()->findOrFail($operator->id);

            if ($target->disabled_at !== null) {
                throw new InvitationRefused('この運営者は止めてあります。');
            }

            if ($target->password_set_at !== null) {
                throw new InvitationRefused('この運営者はもうパスワードを決めています。');
            }

            // operator_invites の created_at が throttle（60 秒）の内なら送らない
            if ($broker->getRepository()->recentlyCreatedToken($target)) {
                throw new InvitationRefused('少し時間をおいてから送り直してください。');
            }

            // メールは metadata に書かない
            $this->audit->write(
                ActorType::Operator,
                $resentBy?->id,
                'operator.invite_resent',
                'operator',
                $target->id,
                ['detail' => ['via' => $resentBy === null ? 'artisan' : 'screen']],
            );

            return $target;
        });

        $this->sendInvite($target, $broker);
    }

    /**
     * token を作り（broker が前の token を消す）、リンクを組んでメールをキューに積む。
     * token とリンクはログにも戻り値にも出さない。
     */
    private function sendInvite(Operator $operator, PasswordBroker $broker): void
    {
        $token = $broker->createToken($operator);

        $url = url(self::WELCOME_PATH).'?'.http_build_query(
            ['token' => $token, 'email' => $operator->email],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );

        Mail::to($operator->email)->queue(new InviteMail($url));
    }

    private static function broker(): PasswordBroker
    {
        $broker = Password::broker(self::BROKER);

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('招待の broker の形が違います。');
        }

        return $broker;
    }

    /**
     * 前後の空白を落として小文字にそろえ、形を確かめる。
     *
     * @throws InvalidArgumentException
     */
    private static function normalizeEmail(string $email): string
    {
        $email = strtolower(JpText::trim($email));

        // 254 字（operators.email の長さ）を超えるものは filter_var が断る
        if (
            preg_match('/\A[\x21-\x7E]+\z/', $email) !== 1
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new InvalidArgumentException('メールの形が違います。');
        }

        return $email;
    }

    /**
     * 前後の空白を落とし、1〜50 字かを確かめる。
     *
     * @throws InvalidArgumentException
     */
    private static function normalizeDisplayName(string $displayName): string
    {
        $displayName = JpText::trim($displayName);
        $length = mb_strlen($displayName, 'UTF-8');

        if ($length < 1 || $length > self::DISPLAY_NAME_MAX) {
            throw new InvalidArgumentException('表示名は 1〜50 字にしてください。');
        }

        return $displayName;
    }
}
