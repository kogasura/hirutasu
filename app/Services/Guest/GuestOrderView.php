<?php

declare(strict_types=1);

namespace App\Services\Guest;

use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Models\ServiceDay;
use App\Support\Crypto\Tokens;
use App\Support\Database\UnscopedAccess;

/**
 * 完了画面のトークンから、注文者の完了画面（G-02）の注文を引く（設計書 §6-3 G-4・§11-2 の 3・M3 の計画 PR-10a）。
 * トークンは DB に置かず、Tokens::hash の値で orders.access_token_hash を引く。以後はその行の id と kitchen_id で絞る。
 * 次のどれでも null（呼ぶ側は理由を出し分けず、同じ 404 にする・D-42）:
 * - トークンの形が違う・知らないトークン
 * - お弁当の日から 200 日を過ぎてトークンを消した注文（access_token_hash が NULL なので引けない・§10-5）
 * 現場・QR・店を止めても、完了画面は開ける（直近の注文は完了画面のリンクから開ける・D-42 の 1）。
 * 消した店（SoftDeletes）の注文も開ける（承諾の通知と領収書を 200 日見せる・D-29）。
 */
#[UnscopedAccess(reason: '公開の経路は店の文脈を張らず、完了画面のトークンのハッシュで引く（§11-2 の 3）')]
final class GuestOrderView
{
    /** トークンの形（Tokens::generate の base64url の 32 字） */
    private const string TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{32}\z/';

    /** ISO の曜日の番号（月＝1〜日＝7）の字 */
    private const array WEEKDAYS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

    public function __construct(private readonly Tokens $tokens) {}

    /**
     * 完了画面のトークンの注文。開けなければ null。読み直しの JSON はこれだけを引く。
     */
    public function find(#[\SensitiveParameter] string $token): ?Order
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        return Order::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('access_token_hash', $this->tokens->hash($token))
            ->first();
    }

    /**
     * 完了画面に出す値。日時は JST の字にする（「12/3（木）」「12/2（水）10:31」）。
     * お弁当の日と店は、注文の行の service_day_id・kitchen_id で引く（複合 FK があるので必ずある）。
     * 明細は注文を作ったときの写し（品名・売値・数）。金額は売値 × 数。
     *
     * @return array{
     *     order: Order,
     *     siteName: string,
     *     kitchenName: string,
     *     serviceDate: string,
     *     paidAt: string|null,
     *     lines: list<array{name: string, quantity: int, amount: int}>,
     * }
     */
    public function present(Order $order): array
    {
        $day = ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->whereKey($order->service_day_id)
            ->where('kitchen_id', $order->kitchen_id)
            ->firstOrFail();

        $kitchen = Kitchen::withTrashed()->whereKey($order->kitchen_id)->firstOrFail();

        $lines = array_values(OrderLine::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get()
            ->map(fn (OrderLine $line): array => [
                'name' => $line->name,
                'quantity' => $line->quantity,
                'amount' => $line->sale_price * $line->quantity,
            ])
            ->all());

        return [
            'order' => $order,
            'siteName' => $order->site_name_snapshot,
            'kitchenName' => $kitchen->name,
            'serviceDate' => self::shortDate(JstDate::dateOf($day->service_date)),
            'paidAt' => $order->paid_at !== null ? self::shortDateTime(JstDate::dateTimeOf($order->paid_at)) : null,
            'lines' => $lines,
        ];
    }

    /**
     * JST の日付（'Y-m-d'）を「12/3（木）」の字にする。
     */
    private static function shortDate(string $date): string
    {
        [, $month, $day] = explode('-', $date);

        return (int) $month.'/'.(int) $day.'（'.self::WEEKDAYS[JstDate::isoWeekdayOf($date)].'）';
    }

    /**
     * JST の日時（'Y-m-d H:i'）を「12/2（水）10:31」の字にする。
     */
    private static function shortDateTime(string $dateTime): string
    {
        [$date, $time] = explode(' ', $dateTime);

        return self::shortDate($date).$time;
    }
}
