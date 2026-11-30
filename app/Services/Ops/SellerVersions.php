<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Seller\AddressMode;
use App\Domain\Time\JstDate;
use App\Models\Operator;
use App\Models\Seller;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 売り手の新しい版を足す（設計書 §6-1 O-12・§10-3 の sellers・D-27・D-32）。
 * 行は書き換えない。1 つの tx で版を 1 行足し、監査を 1 行書く。
 * 監査の metadata には版の id と使い始める日だけを書く（氏名・住所・電話・メールを書かない）。
 */
final class SellerVersions
{
    /** 画面で変えず、今の版から写す列 */
    private const array COPIED_COLUMNS = ['representative_name', 'stripe_account_id'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 版を足す。使い始める日の時点で効いている版と中身が同じなら、足さずに null を返す（行も監査も書かない）。
     * stripe_account_id と representative_name は今の版から写す。今の版が無ければ null。
     *
     * @param  array{legal_name: string|null, trade_name: string, supervisor_name: string|null, address_mode: AddressMode, notice_address: string|null, notice_phone: string|null, email: string, invoice_registration_no: string|null}  $data
     * @param  string  $validFrom  使い始める日（JST の 'Y-m-d'）
     */
    public function add(array $data, string $validFrom, Operator $by): ?Seller
    {
        $startsAt = JstDate::startOfDay($validFrom);

        return DB::transaction(function () use ($data, $validFrom, $startsAt, $by): ?Seller {
            $current = Seller::current(CarbonImmutable::now('UTC'));

            $columns = $data;
            foreach (self::COPIED_COLUMNS as $column) {
                $columns[$column] = $current?->getAttribute($column);
            }

            // 使い始める日の時点で効いている版（新しい版が替わりになる版）と比べる
            $replaced = Seller::current($startsAt);

            if ($replaced !== null && self::sameContent($replaced, $columns)) {
                return null;
            }

            $seller = new Seller;
            $seller->forceFill([...$columns, 'valid_from' => $startsAt]);
            $seller->save();

            $this->audit->write(
                ActorType::Operator,
                $by->id,
                'seller.version_added',
                'seller',
                $seller->id,
                ['detail' => ['sellerId' => $seller->id, 'validFrom' => $validFrom]],
            );

            return $seller;
        });
    }

    /**
     * 版の中身（id・使い始める日・作った時刻の外の列）が同じか。
     *
     * @param  array<string, mixed>  $columns
     */
    private static function sameContent(Seller $seller, array $columns): bool
    {
        foreach ($columns as $column => $value) {
            $existing = $seller->getAttribute($column);

            if ($existing instanceof AddressMode) {
                $existing = $existing->value;
            }

            if ($value instanceof AddressMode) {
                $value = $value->value;
            }

            if ($existing !== $value) {
                return false;
            }
        }

        return true;
    }
}
