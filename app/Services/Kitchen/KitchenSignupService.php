<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Mail\Kitchen\AlreadyRegisteredMail;
use App\Mail\Kitchen\SignupLinkMail;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * 店の登録の後の処理（設計書 §11-4 の 3・§4-2・§6-2 K-1）。キュー（ProcessKitchenSignup）から呼ぶ。
 * - そのメールのオーナーがもういれば、ログインと再設定の入口を知らせるメールを送る。
 * - 運営者にそのメールがあれば、何もしない（同じメールで 2 つのロールを作らない）。
 * - どちらにも無ければ、登録の行（token のハッシュ・同意・期限 24 時間）を作り、リンクを送る。
 *   同じメールの、使っていない前の行は期限を今にして止める（前のリンクを使えなくする）。
 * どの枝でも監査は書かない。監査の行にメールを持たせないためと、PII の扱いを増やさないため。
 * token とメールはログにも戻り値にも出さない。
 */
final class KitchenSignupService
{
    /** ログインの入口の route */
    private const string LOGIN_ROUTE = 'public.kitchen.login';

    /** パスワードの再設定の入口の route */
    private const string FORGOT_ROUTE = 'public.kitchen.forgot';

    /** 登録を続ける入口の route */
    private const string WELCOME_ROUTE = 'public.kitchen.welcome';

    /** リンクの期限（時間） */
    private const int LINK_HOURS = 24;

    /** DATETIME(6) の列に渡す形 */
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private readonly Tokens $tokens) {}

    /**
     * @param  string  $email  小文字にそろえたメール
     * @param  string  $consentVersion  同意した文の版
     * @param  CarbonImmutable  $consentAt  同意のチェックを送った時刻
     * @param  CarbonImmutable  $now  今の時刻。PHP で決めて渡す（SQL の NOW() を使わない）
     */
    public function process(string $email, string $consentVersion, CarbonImmutable $consentAt, CarbonImmutable $now): void
    {
        if (KitchenAccount::emailTaken($email)) {
            Mail::to($email)->queue(new AlreadyRegisteredMail(route(self::LOGIN_ROUTE), route(self::FORGOT_ROUTE)));

            return;
        }

        if (Operator::emailTaken($email)) {
            return;
        }

        $token = Tokens::generate();
        $nowUtc = $now->utc();

        DB::transaction(function () use ($email, $consentVersion, $consentAt, $nowUtc, $token): void {
            self::stopUnused($email, $nowUtc);

            $signup = new KitchenSignup;
            $signup->forceFill([
                'email' => $email,
                'token_hash' => $this->tokens->hash($token),
                'consent_version' => $consentVersion,
                'consent_at' => $consentAt,
                'expires_at' => $nowUtc->addHours(self::LINK_HOURS),
            ]);
            $signup->save();
        });

        $url = route(self::WELCOME_ROUTE, ['token' => $token]);

        Mail::to($email)->queue(new SignupLinkMail($url));
    }

    /**
     * 同じメールの、使っていない前の行の期限を今にして、前のリンクを止める。招待（KitchenInvitation）からも、tx の中で呼ぶ。
     */
    public static function stopUnused(string $email, CarbonImmutable $nowUtc): void
    {
        // 列は UTC で持つので、UTC の字にして比べる。
        // 期限は作った時刻より後でなければならない（CHECK）ので、今より前に作った行だけを止める
        $at = $nowUtc->format(self::DATETIME_FORMAT);
        KitchenSignup::query()
            ->where('email', $email)
            ->whereNull('used_at')
            ->where('expires_at', '>', $at)
            ->where('created_at', '<', $at)
            ->update(['expires_at' => $at]);
    }
}
