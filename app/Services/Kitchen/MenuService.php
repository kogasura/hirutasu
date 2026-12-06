<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Menu\TaxCategory;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * 品目を作る・直す・消す・休みにする・並べ替える・1 つ動かす（設計書 §6-2 K-5・Q-43）。
 * 店の文脈の中で呼ぶ。品目は文脈の店の物だけを引き直す（BelongsToKitchen の scope）。
 * どの操作も 1 つのトランザクションで、監査を 1 行書く。品名は監査の metadata に書かない。
 * 変わらない直しと、もうその形の切り替えは、書かずに監査も残さない（押し直しで行を増やさない）。
 */
final class MenuService
{
    private const string TARGET = 'menu_item';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * いちばん下に足す（並び順は、いま並んでいる品目のいちばん大きい値＋1・無ければ 1）。
     * いちばん大きい値は行の鍵を取って読む（並べ替えの途中の値を読まない）。同じ値になっても、一覧は id の順で並ぶ。
     * 税の区分は飲食料品に固定する（店の画面に欄を置かない・D-56）。
     *
     * @param  array{name: string, unit_price: int}  $input
     */
    public function create(KitchenAccount $actor, array $input): MenuItem
    {
        return DB::transaction(function () use ($actor, $input): MenuItem {
            $last = MenuItem::query()->lockForUpdate()->max('sort_order');

            $item = new MenuItem;
            // kitchen_id は BelongsToKitchen が文脈の店で入れる
            // 入れる列は名指しにする（区分の固定を呼び手の入力に頼らない）
            $item->forceFill([
                'name' => $input['name'],
                'unit_price' => $input['unit_price'],
                'tax_category' => TaxCategory::Reduced,
                'sort_order' => (is_numeric($last) ? (int) $last : 0) + 1,
            ]);
            $item->save();

            // 区分は固定でも、監査の形は変えずに書いた値を残す（区分の欄を戻したときも同じ形で読める・D-56）
            $this->write($actor, 'menu_item.created', $item, [
                'unitPrice' => $item->unit_price,
                'taxCategory' => $item->tax_category->value,
                'sortOrder' => $item->sort_order,
            ]);

            return $item;
        });
    }

    /**
     * 並び順は変えない（並び順は reorder で変える）。
     * 税の区分も変えない（今の区分を保つ。前に飲食料品でないものにした品目を、黙って飲食料品にしない・D-56）。
     *
     * @param  array{name: string, unit_price: int}  $input
     */
    public function update(KitchenAccount $actor, MenuItem $item, array $input): MenuItem
    {
        return DB::transaction(function () use ($actor, $item, $input): MenuItem {
            $locked = self::lock($item);
            // 名指しで入れる（区分や並び順を入力から変えない）
            $locked->forceFill(['name' => $input['name'], 'unit_price' => $input['unit_price']]);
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
     * 並び順を、送られた id の順に 1, 2, 3… と振り直す。変えたら true、どの行も変わらなければ何も書かずに false。
     * 引けない id（ほかの店の物・消した物・無い物）は無視する。
     * 送られなかった品目（別のタブで足した物など）は、送られた物の後ろに、いまの順のまま並べる。
     *
     * @param  list<int>  $ids
     */
    public function reorder(KitchenAccount $actor, array $ids): bool
    {
        return DB::transaction(function () use ($actor, $ids): bool {
            $items = self::lockAll();

            $sent = array_values(array_filter($ids, fn (int $id): bool => $items->has($id)));
            $order = [...$sent, ...$items->keys()->diff($sent)->values()->all()];

            return $this->renumber($actor, $items, $order);
        });
    }

    /**
     * 品目を、いまの順（並び順 → id）で 1 つ上（$up）か下の品目と入れ替え、1, 2, 3… と振り直す（↑↓ のボタン）。
     * 変えたら true。もう端なら何も書かずに false。消されていれば ModelNotFoundException（404）。
     */
    public function move(KitchenAccount $actor, MenuItem $item, bool $up): bool
    {
        return DB::transaction(function () use ($actor, $item, $up): bool {
            $items = self::lockAll();
            $order = array_values($items->keys()->all());

            $index = array_search($item->id, $order, true);
            if ($index === false) {
                throw (new ModelNotFoundException)->setModel(MenuItem::class, [$item->id]);
            }

            $neighbor = $up ? $index - 1 : $index + 1;
            if (! isset($order[$neighbor])) {
                return false;
            }
            [$order[$index], $order[$neighbor]] = [$order[$neighbor], $order[$index]];

            // 入れ替えで鍵の並びは変わらないが、型の上で list に戻す
            return $this->renumber($actor, $items, array_values($order));
        });
    }

    /**
     * 店の品目（文脈の店の物で、消していない物）を全部、行の鍵を取って、いまの順（並び順 → id）で引く。id が鍵。
     *
     * @return Collection<int, MenuItem>
     */
    private static function lockAll(): Collection
    {
        return MenuItem::query()->lockForUpdate()->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
    }

    /**
     * $order（店の品目の id 全部・新しい順）に 1, 2, 3… を振る。変わった行だけ書き、1 つでも変われば監査を店に 1 行書く
     * （新しい順の id を書く。品名は書かない）。どの行も変わらなければ false。
     *
     * @param  Collection<int, MenuItem>  $items
     * @param  list<int>  $order
     */
    private function renumber(KitchenAccount $actor, Collection $items, array $order): bool
    {
        $changed = false;
        foreach ($order as $index => $id) {
            $item = $items->get($id);
            if ($item === null || $item->sort_order === $index + 1) {
                continue;
            }
            $item->forceFill(['sort_order' => $index + 1]);
            $item->save();
            $changed = true;
        }

        if (! $changed) {
            return false;
        }

        $this->audit->write(
            ActorType::KitchenOwner,
            $actor->id,
            'menu_item.reordered',
            'kitchen',
            $actor->kitchen_id,
            ['detail' => ['order' => $order]],
        );

        return true;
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
