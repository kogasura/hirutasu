<?php

declare(strict_types=1);

namespace App\Http\Controllers\Guest;

use App\Domain\Time\JstDate;
use App\Domain\Time\JstLabel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Guest\OrderRequest;
use App\Services\Guest\GuestAccess;
use App\Services\Order\OrderPlacement;
use App\Services\Order\OrderRefused;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\RedirectResponse;

/**
 * 注文者の注文の作成（G-2・POST /g/{token}・設計書 §6-3・§12-1・M3 の計画 PR-8）。ログインを見ない。
 * レート制限（IP → QR のトークン）は route の middleware が、表を引く前に掛ける。
 * 開けない QR は、入力にかかわらず、理由を出し分けず一律 404（D-42・GuestAccess）。店と現場は QR から決める。
 * 作れたら 303 で Stripe の決済画面へ移す。作らなかったら、メニューへ戻して理由を出す（見本 m4）。
 * 戻り先はその日を選んだメニュー（受付が終わった日なら、メニューが近い日を選ぶ）。数の誤りは OrderRequest がメニューへ戻す（見本 m5）。
 * 選び直さずに押し直せる断りと、数だけ直せばよい断り（品目の残りより多い・D-65）（KEEPS_INPUT）だけ、打った数を残して戻す。
 */
final class OrderController extends Controller
{
    /** 曜日の字（ISO の番号 → 字） */
    private const array WEEKDAYS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

    /** 打った数を残して戻す断り（品目も日も変わっていない） */
    private const array KEEPS_INPUT = [OrderRefused::CHECKOUT_FAILED, OrderRefused::UNAVAILABLE, OrderRefused::BUSY, OrderRefused::OVER_DAILY_LIMIT];

    public function store(#[\SensitiveParameter] string $token, GuestAccess $access, OrderPlacement $placement, Container $container): RedirectResponse
    {
        $entry = $access->find($token, CarbonImmutable::now('UTC'));

        if ($entry === null) {
            abort(404);
        }

        // 入力の検査は、QR を開けると決まった後に走らせる（引数で受けると先に走り、開けない QR でも誤りの 302 になる・D-42）
        $request = $container->make(OrderRequest::class);

        $serviceDate = $request->serviceDate();
        $menu = route('public.guest.menu', ['token' => $token, 'date' => $serviceDate]);

        try {
            $checkoutUrl = $placement->place($entry['qr'], $entry['kitchen'], $entry['site'], $serviceDate, $request->quantities(), $request->consentVersion(), $menu);
        } catch (OrderRefused $refused) {
            if ($refused->reason === OrderRefused::GONE) {
                abort(404);
            }

            $back = redirect()->to($menu)->with('orderRefused', self::message($refused));

            return in_array($refused->reason, self::KEEPS_INPUT, true) ? $back->withInput($request->only('qty')) : $back;
        }

        return redirect()->away($checkoutUrl, 303);
    }

    /**
     * 断った理由の文（どれもお金は動いていない）。
     */
    private static function message(OrderRefused $refused): string
    {
        $day = self::dateLabel($refused->serviceDate);

        // 受付終了の時刻を持つのは ENDED だけ（OrderRefused::ended）
        if ($refused->orderingEndsAt !== null) {
            // 2 日前の締切だと時刻だけでは別の日と読めるので、終わった日を付ける（D-67・C-12）
            return $day.'の受付は '.JstLabel::shortDateTime($refused->orderingEndsAt).' で終わりました。お金は動いていません';
        }

        // 品名と残りを持つのは OVER_DAILY_LIMIT だけ（OrderRefused::overDailyLimit・D-65）
        if ($refused->reason === OrderRefused::OVER_DAILY_LIMIT) {
            return $refused->remaining === 0
                ? $refused->itemName.'は売り切れです。お金は動いていません'
                : $refused->itemName.'は残り '.$refused->remaining.' 個です。お金は動いていません';
        }

        return match ($refused->reason) {
            OrderRefused::UNAVAILABLE => 'ただいま受け付けていません',
            OrderRefused::MENU_CHANGED => '選んだお弁当に、いま頼めない物があります。選び直してください。お金は動いていません',
            OrderRefused::AMOUNT_OUT_OF_RANGE => '合計の金額が受け付けられる範囲を外れています。お金は動いていません',
            // ロックの取り合い（BUSY）も、決済の画面を開けなかった点は同じなので同じ文
            OrderRefused::CHECKOUT_FAILED, OrderRefused::BUSY => '決済の画面を開けませんでした。もう一度お試しください。お金は動いていません',
            default => $day.'の注文は受け付けていません。お金は動いていません',
        };
    }

    /**
     * JST の日付（'Y-m-d'）を「12/3（木）」の形にする。
     */
    private static function dateLabel(string $date): string
    {
        [, $month, $day] = explode('-', $date);

        return (int) $month.'/'.(int) $day.'（'.self::WEEKDAYS[JstDate::isoWeekdayOf($date)].'）';
    }
}
