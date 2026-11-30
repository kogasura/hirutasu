<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Menu\TaxCategory;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * 品目を作る・直す・消す・休みにする（設計書 §6-2 K-5・Q-43）。
 * 店の文脈の中で呼ぶ。品目は文脈の店の物だけを引き直す（BelongsToKitchen の scope）。
 * どの操作も 1 つのトランザクションで、監査を 1 行書く。品名は監査の metadata に書かない。
 * 変わらない直しと、もうその形の切り替えは、書かずに監査も残さない（押し直しで行を増やさない）。
 */
final class MenuService
{
    private const string TARGET = 'menu_item';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, unit_price: int, tax_category: TaxCategory, sort_order: int}  $input
     */
    public function create(KitchenAccount $actor, array $input): MenuItem
    {
        return DB::transaction(function () use ($actor, $input): MenuItem {
            $item = new MenuItem;
            // kitchen_id は BelongsToKitchen が文脈の店で入れる
            $item->forceFill($input);
            $item->save();

            $this->write($actor, 'menu_item.created', $item, [
                'unitPrice' => $item->unit_price,
                'taxCategory' => $item->tax_category->value,
                'sortOrder' => $item->sort_order,
            ]);

            return $item;
        });
    }

    /**
     * @param  array{name: string, unit_price: int, tax_category: TaxCategory, sort_order: int}  $input
     */
    public function update(KitchenAccount $actor, MenuItem $item, array $input): MenuItem
    {
        return DB::transaction(function () use ($actor, $item, $input): MenuItem {
            $locked = self::lock($item);
            $locked->forceFill($input);
            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return $locked;
            }

            $locked->save();
            $this->write($actor, 'menu_item.updated', $locked, ['changed' => $changed]);

            return $locked;
        });
    }

    /**
     * soft delete。日替わりの行は残す。
     * 写真は同じトランザクションで行を片付け、確定の後にファイルを消す（枠から外れた写真で置き場を埋めさせない・P-13）。
     */
    public function delete(KitchenAccount $actor, MenuItem $item): void
    {
        $photoKey = DB::transaction(function () use ($actor, $item): ?string {
            $locked = self::lock($item);
            $photoKey = MenuPhotos::detachFromDeletedItem($locked);
            $locked->delete();

            $this->write($actor, 'menu_item.deleted', $locked);

            return $photoKey;
        });

        if ($photoKey !== null) {
            MenuPhotos::deleteFile($photoKey);
        }
    }

    /**
     * 休みにする（true）か、出す（false）。変えたら true、もうその形なら何も書かずに false。
     */
    public function setResting(KitchenAccount $actor, MenuItem $item, bool $resting): bool
    {
        return DB::transaction(function () use ($actor, $item, $resting): bool {
            $locked = self::lock($item);

            if ($locked->is_resting === $resting) {
                return false;
            }

            $locked->forceFill(['is_resting' => $resting]);
            $locked->save();

            $this->write($actor, $resting ? 'menu_item.rested' : 'menu_item.resumed', $locked);

            return true;
        });
    }

    /**
     * 文脈の店の品目を、行の鍵を取って引き直す。消されていれば ModelNotFoundException（404）。
     */
    private static function lock(MenuItem $item): MenuItem
    {
        return MenuItem::query()->lockForUpdate()->findOrFail($item->id);
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function write(KitchenAccount $actor, string $action, MenuItem $item, array $detail = []): void
    {
        $this->audit->write(
            ActorType::KitchenOwner,
            $actor->id,
            $action,
            self::TARGET,
            $item->id,
            $detail === [] ? [] : ['detail' => $detail],
        );
    }
}
