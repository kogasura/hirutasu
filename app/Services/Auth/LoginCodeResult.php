<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * 確認コードの流れ（App\Services\Auth\LoginCodes）の結果。コードが合ったときは、結果ではなく利用者を返す。
 * 字は画面に出す文（設計書 §6-4 の字の一覧）。どの画面に出すかは、待ちが生きているかで呼ぶ側が決める
 * （待ちを消した断りはログインの画面、待ちが残る断りはコードの画面）。
 */
enum LoginCodeResult
{
    /** 送った（ログインし直したときに、送り直しの間の中なので送らずに進んだときも） */
    case Sent;

    /** 送り直しが早い */
    case TooSoon;

    /** 送りの上限（1 時間）か、まちがいの上限（1 日）に届いた */
    case Limited;

    /** メールを送れない */
    case MailFailed;

    /** 待ちが無い・期限が切れた */
    case Expired;

    /** コードが違う */
    case Wrong;

    /** 試せる数を使い切った・待ちの間にパスワードが変わった・止められた */
    case Restart;

    public function message(): ?string
    {
        return match ($this) {
            self::Sent => null,
            self::TooSoon => '1 分たってから送り直してください',
            self::Limited => '時間をおいてから、もう一度ためしてください。急ぐときは「パスワードを忘れた」から決め直してください',
            self::MailFailed => 'メールを送れませんでした。時間をおいてから、もう一度ためしてください',
            self::Expired => 'コードの期限が切れました。もう一度ログインしてください',
            self::Wrong => 'コードが違います',
            self::Restart => 'もう一度ログインしてください',
        };
    }
}
