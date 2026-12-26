<?php

declare(strict_types=1);

namespace App\Services\Guest;

use App\Domain\Menu\TaxCategory;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;
use App\Domain\Order\TaxRates;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\ServiceDay;
use App\Services\Order\OrderCancellation;
use App\Support\Crypto\Tokens;
use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * 完了画面のトークンから、注文者の完了画面（G-02）の注文を引く（設計書 §6-3 G-4・§11-2 の 3・M3 の計画 PR-10a）。
 * トークンは DB に置かず、Tokens::hash の値で orders.access_token_hash を引く。以後はその行の id と kitchen_id で絞る。
 * 次のどれでも null（呼ぶ側は理由を出し分けず、同じ 404 にする・D-42）:
 * - トークンの形が違う・知らないトークン
 * - お弁当の日から 200 日を過ぎてトークンを消した注文（access_token_hash が NULL なので引けない・§10-5）
 * 現場・QR・店を止めても、完了画面は開ける（直近の注文は完了画面のリンクから開ける・D-42 の 1）。
 * 消した店（SoftDeletes）の注文も開ける（承諾の通知と領収書を 200 日見せる・D-29）。
 *
 * 承諾の通知（resources/views/g/partials/notice.blade.php）と領収書（receipt.blade.php）の部品は、下の形の配列を受ける。
 *
 * @phpstan-type Notice array{
 *     legalName: string|null,
 *     tradeName: string,
 *     address: string|null,
 *     phone: string|null,
 *     amount: int,
 *     paidAt: string,
 *     items: list<array{name: string, quantity: int}>,
 *     serviceDate: string,
 *     siteName: string,
 *     receiptNumber: string,
 *     cancelUntil: string,
 *     refundsOnCancel: bool,
 * }
 * @phpstan-type Receipt array{
 *     orderId: int,
 *     lines: list<array{name: string, quantity: int, salePrice: int, amount: int, reduced: bool}>,
 *     total: int,
 *     grossByRate: array<int, int>,
 *     reducedRates: list<int>,
 *     paidDate: string,
 *     serviceDate: string,
 *     kitchenName: string,
 *     issuerName: string,
 *     issuerEmail: string,
 * }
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
     * 承諾の通知（notice）と領収書（receipt）は、出さない注文では null（M3 の計画 PR-10b・A-7・設計書 §6-3 G-4）:
     * - 試験の注文（livemode=false）には、どちらも出さない（代わりに「試験の注文です」・§9-10）。
     * - 承諾の通知は、受取番号を振った注文（PAID と、受けた後に取り消した CANCELED）に出す。取り消しても書き換えない。
     * - 領収書は PAID で代金を確定した注文だけ（D-116）。取り消した注文では消す（D-42 の 5）。
     * 取り消したときに返金になる注文か（refundsOnCancel）で、取消の文を「返金します」と「代金はいただきません」に分ける。
     * 売り手は注文の seller_id の版（注文を作ったときの版）から出す。版は書き換えないので、後で版を足しても変わらない。
     * 取消（G-03・M3 の計画 PR-12）: 取消の期限（お弁当の日の行の締切）と、今取り消せるか（OrderCancellation::allows と同じ判定）。
     * 受けた後に取り消した注文の返金が FAILED なら、知らせてもらう先（注文の売り手の版の連絡先のメール）を出す（見本 c5）。
     *
     * @return array{
     *     order: Order,
     *     siteName: string,
     *     kitchenName: string,
     *     serviceDate: string,
     *     paidAt: string|null,
     *     lines: list<array{name: string, quantity: int, amount: int}>,
     *     notice: Notice|null,
     *     receipt: Receipt|null,
     *     cancelUntil: string,
     *     cancelable: bool,
     *     refundsOnCancel: bool,
     *     refundContact: string|null,
     * }
     */
    public function present(Order $order): array
    {
        $day = self::dayOf($order);

        $kitchen = self::kitchenOf($order);

        /** @var Collection<int, OrderLine> $orderLines */
        $orderLines = $order->lines()->orderBy('id')->get();

        $lines = array_values($orderLines
            ->map(fn (OrderLine $line): array => [
                'name' => $line->name,
                'quantity' => $line->quantity,
                'amount' => $line->sale_price * $line->quantity,
            ])
            ->all());

        $serviceDate = JstDate::dateOf($day->service_date);
        $paidAt = $order->paid_at;
        $notice = null;
        $receipt = null;
        $seller = null;

        $receiptNumber = $order->receiptNumber();

        // 受取番号は PAID にしたときに振る（PAID なら必ずある・表の CHECK）
        if ($order->livemode && $paidAt !== null && $receiptNumber !== null) {
            $seller = Seller::query()->whereKey($order->seller_id)->firstOrFail();
            $notice = self::notice($order, $receiptNumber, $paidAt, $seller, $serviceDate, $day->cutoff_at, $lines);

            if (self::hasReceipt($order)) {
                $receipt = self::receipt($order, $paidAt, $seller, $kitchen, $serviceDate, $orderLines);
            }
        }

        $refundContact = null;

        if ($order->status === OrderStatus::Canceled && $receiptNumber !== null && $order->refund_status === RefundStatus::Failed) {
            // 承諾の通知の枝で売り手の版を引いていれば、それを使う（同じ行を 2 回引かない）
            $refundContact = $seller->email ?? Seller::query()->whereKey($order->seller_id)->value('email');
        }

        return [
            'order' => $order,
            'siteName' => $order->site_name_snapshot,
            'kitchenName' => $kitchen->name,
            'serviceDate' => self::shortDate($serviceDate),
            'paidAt' => $paidAt !== null ? self::shortDateTime(JstDate::dateTimeOf($paidAt)) : null,
            'lines' => $lines,
            'notice' => $notice,
            'receipt' => $receipt,
            'cancelUntil' => self::shortDateTime(JstDate::dateTimeOf($day->cutoff_at)),
            'cancelable' => OrderCancellation::allows($order->status, $day->status, $day->cutoff_at, CarbonImmutable::now('UTC')),
            'refundsOnCancel' => self::refundsOnCancel($order),
            'refundContact' => is_string($refundContact) ? $refundContact : null,
        ];
    }

    /**
     * 運営者の領収書（O-22・M3 の計画 A-7）に出す値。中身は完了画面の領収書と同じで、PAID で代金を確定した注文だけに組む（取り消した注文では消す・D-42 の 5）。
     * 完了画面（present）と違い、試験の注文（livemode=false）でも組む。「試験の注文です」の印は呼ぶ側が出す。
     *
     * @return Receipt|null
     */
    public function receiptOf(Order $order): ?array
    {
        if (! self::hasReceipt($order)) {
            return null;
        }

        $day = self::dayOf($order);
        $kitchen = self::kitchenOf($order);
        $seller = Seller::query()->whereKey($order->seller_id)->firstOrFail();

        /** @var Collection<int, OrderLine> $lines */
        $lines = $order->lines()->orderBy('id')->get();

        return self::receipt($order, $order->paid_at, $seller, $kitchen, JstDate::dateOf($day->service_date), $lines);
    }

    /**
     * 領収書のある注文か。PAID で代金を確定した（CAPTURED・D-116）ものだけ（取り消した注文では消す・D-42 の 5）。
     * 完了画面（present）と運営者の領収書（receiptOf）の両方がこれで決める。
     *
     * @phpstan-assert-if-true CarbonImmutable $order->paid_at
     */
    private static function hasReceipt(Order $order): bool
    {
        return $order->status === OrderStatus::Paid && $order->capture_status === CaptureStatus::Captured && $order->paid_at !== null;
    }

    /**
     * 取り消したら返金になる注文か（仮押さえに切り替える前の即時決済・D-116）。仮押さえで受けた注文は、解除なので false。
     * 即時決済は、受けた時刻に確定している。仮押さえの後で確定した注文は false のままなので、承諾の通知の文は後から変わらない。
     */
    private static function refundsOnCancel(Order $order): bool
    {
        return match ($order->capture_status) {
            null => true,
            CaptureStatus::Captured => $order->captured_at === null || $order->paid_at === null || $order->captured_at <= $order->paid_at,
            default => false,
        };
    }

    /**
     * 注文の店の行。消した店（SoftDeletes）の注文も引く（D-29）。
     */
    private static function kitchenOf(Order $order): Kitchen
    {
        return Kitchen::withTrashed()->whereKey($order->kitchen_id)->firstOrFail();
    }

    /**
     * 注文のお弁当の日の行。注文の行の service_day_id・kitchen_id で引く（複合 FK があるので必ずある）。
     */
    private static function dayOf(Order $order): ServiceDay
    {
        return ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->whereKey($order->service_day_id)
            ->where('kitchen_id', $order->kitchen_id)
            ->firstOrFail();
    }

    /**
     * 承諾の通知（特商法 13 条・施行規則 37 条・設計書 §6-3 G-4 の (1)）に出す値。PAID にした時点の値だけから作る。
     *
     * @param  list<array{name: string, quantity: int, amount: int}>  $lines
     * @return Notice
     */
    private static function notice(Order $order, string $receiptNumber, CarbonImmutable $paidAt, Seller $seller, string $serviceDate, CarbonImmutable $cutoffAt, array $lines): array
    {
        return [
            'legalName' => $seller->legal_name,
            'tradeName' => $seller->trade_name,
            // 承諾の通知には、表記の出し方（address_mode）によらず通知用の住所と電話を出す（D-29）
            'address' => $seller->notice_address,
            'phone' => $seller->notice_phone,
            'amount' => $order->amount,
            'paidAt' => self::longDateTime(JstDate::dateTimeOf($paidAt)),
            'items' => array_map(fn (array $line): array => ['name' => $line['name'], 'quantity' => $line['quantity']], $lines),
            'serviceDate' => self::longDate($serviceDate),
            'siteName' => $order->site_name_snapshot,
            'receiptNumber' => $receiptNumber,
            // 取消の期限は締切（お弁当の日の行に焼き込んだ値・CutoffPolicy）
            'cancelUntil' => self::longDateTime(JstDate::dateTimeOf($cutoffAt)),
            'refundsOnCancel' => self::refundsOnCancel($order),
        ];
    }

    /**
     * 領収書（設計書 §6-3 G-4 の (2)・D-28）に出す値。発行者は売り手の屋号と連絡先のメール。宛名は置かない（D-42 の 6）。
     * お支払いの日は、代金を確定した日（captured_at・無ければ paid_at・D-116）。
     * 税は率ごとの税込みの合計（「8% 対象 ○円」）だけを出す。登録番号と消費税額は、登録してから足す（Q-16）。
     *
     * @param  Collection<int, OrderLine>  $lines
     * @return Receipt
     */
    private static function receipt(Order $order, CarbonImmutable $paidAt, Seller $seller, Kitchen $kitchen, string $serviceDate, Collection $lines): array
    {
        // 軽減の率は小さい順にそろえる（下の「○% 対象」の行の並び＝grossByRate と同じ順）
        $reducedRates = array_values(array_unique($lines
            ->filter(fn (OrderLine $line): bool => $line->tax_category === TaxCategory::Reduced)
            ->map(fn (OrderLine $line): int => $line->tax_rate)
            ->all()));
        sort($reducedRates);

        return [
            'orderId' => $order->id,
            'lines' => array_values($lines
                ->map(fn (OrderLine $line): array => [
                    'name' => $line->name,
                    'quantity' => $line->quantity,
                    'salePrice' => $line->sale_price,
                    'amount' => $line->sale_price * $line->quantity,
                    'reduced' => $line->tax_category === TaxCategory::Reduced,
                ])
                ->all()),
            'total' => $order->amount,
            'grossByRate' => TaxRates::grossByRate(array_values($lines
                ->map(fn (OrderLine $line): array => [
                    'taxRate' => $line->tax_rate,
                    'salePrice' => $line->sale_price,
                    'quantity' => $line->quantity,
                ])
                ->all())),
            'reducedRates' => $reducedRates,
            'paidDate' => self::longDate(JstDate::dateOf($order->captured_at ?? $paidAt)),
            'serviceDate' => self::longDate($serviceDate),
            'kitchenName' => $kitchen->name,
            'issuerName' => $seller->trade_name,
            'issuerEmail' => $seller->email,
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

    /**
     * JST の日付（'Y-m-d'）を年つきの「2026/12/3（木）」の字にする（承諾の通知と領収書は 200 日残す控えなので年を入れる）。
     */
    private static function longDate(string $date): string
    {
        return explode('-', $date)[0].'/'.self::shortDate($date);
    }

    /**
     * JST の日時（'Y-m-d H:i'）を年つきの「2026/12/2（水）10:31」の字にする。
     */
    private static function longDateTime(string $dateTime): string
    {
        return explode('-', $dateTime)[0].'/'.self::shortDateTime($dateTime);
    }
}
