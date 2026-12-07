<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Menu\TaxCategory;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * 品目を作る・直す・消す・休みにする・並べ替える・1 日の上限を決める（設計書 §6-2 K-5・K-10・Q-43・D-65）。
 * 店の文脈の中で呼ぶ。品目は文脈の店の物だけを引き直す（BelongsToKitchen の scope）。
 * どの操作も 1 つのトランザクションで、監査を 1 行書く。品名は監査の metadata に書かない。
 * 変わらない直しと、もうその形の切り替えは、書かずに監査も残さない（押し直しで行を増やさない）。
 */
final class MenuService
{
    private const string TARGET = 'menu_item';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly MenuPhotos $photos,
    ) {}

    /**
     * いちばん下に足す（並び順は、いま並んでいる品目のいちばん大きい値＋1・無ければ 1）。
     * いちばん大きい値は行の鍵を取って読む（並べ替えの途中の値を読まない）。同じ値になっても、一覧は id の順で並ぶ。
     * 税の区分は飲食料品に固定する（店の画面に欄を置かない・D-56）。1 日の上限は送られなければ上限なし（null・E-5）。
     *
     * 写真（$photo・作り直す前の中身）があれば、品目と写真を 1 つのトランザクションで書く（どちらかだけが残らない）。
     * 写真の作り直しとファイルを書くのは、トランザクションの前（遅い仕事の間に行の鍵を持たない）。
     * 枠を越えるなどでトランザクションが戻ったら、書いたファイルを消す。握る順は写真を上げる側と同じく店が先（P-13）。
     *
     * @param  array{name: string, unit_price: int, daily_limit?: int|null}  $input
     *
     * @throws ValidationException 写真を読めないとき・枠を越えるとき（品目も写真も書かない）
     */
    public function create(KitchenAccount $actor, array $input, ?string $photo = null): MenuItem
    {
        $file = $photo === null ? null : $this->photos->write($photo);

        try {
            return DB::transaction(function () use ($actor, $input, $file): MenuItem {
                $kitchen = $file === null ? null : MenuPhotos::lockKitchen($actor);
                $last = MenuItem::query()->lockForUpdate()->max('sort_order');

                $item = new MenuItem;
                // kitchen_id は BelongsToKitchen が文脈の店で入れる
                // 入れる列は名指しにする（区分の固定を呼び手の入力に頼らない）
                $item->forceFill([
                    'name' => $input['name'],
                    'unit_price' => $input['unit_price'],
                    'tax_category' => TaxCategory::Reduced,
                    'sort_order' => (is_numeric($last) ? (int) $last : 0) + 1,
                    'daily_limit' => $input['daily_limit'] ?? null,
                ]);
                $item->save();

                // 区分は固定でも、監査の形は変えずに書いた値を残す（区分の欄を戻したときも同じ形で読める・D-56）
                $this->write($actor, 'menu_item.created', $item, [
                    'unitPrice' => $item->unit_price,
                    'taxCategory' => $item->tax_category->value,
                    'sortOrder' => $item->sort_order,
                    'dailyLimit' => $item->daily_limit,
                ]);

                if ($kitchen !== null) {
                    $this->photos->attach($actor, $kitchen, $item, $file);
                }

                return $item;
            });
        } catch (Throwable $e) {
            if ($file !== null) {
                MenuPhotos::deleteFile($file['key']);
            }

            throw $e;
        }
    }

    /**
     * 並び順は変えない（並び順は reorder で変える）。
     * 税の区分も変えない（今の区分を保つ。前に飲食料品でないものにした品目を、黙って飲食料品にしない・D-56）。
     * 1 日の上限は daily_limit のキーがあるときだけ書く（無ければ今の上限を保つ・前の版の画面から送ったとき・E-5）。
     *
     * @param  array{name: string, unit_price: int, daily_limit?: int|null}  $input
     */
    public function update(KitchenAccount $actor, MenuItem $item, array $input): MenuItem
    {
        return DB::transaction(function () use ($actor, $item, $input): MenuItem {
            $locked = self::lock($item);
            // 名指しで入れる（区分や並び順を入力から変えない）
            $locked->forceFill(['name' => $input['name'], 'unit_price' => $input['unit_price']]);
            if (array_key_exists('daily_limit', $input)) {
                $locked->forceFill(['daily_limit' => $input['daily_limit']]);
            }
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
     * 品目ごとの 1 日の上限をまとめて書く（D-65・計画の L-6・L-7。null は上限なし）。
     * 引けない id（ほかの店の物・消した物・無い物）は無視する。変わった品目だけ書き、1 つでも変われば監査を店に 1 行書く
     * （変わった品目の id → 新しい上限を、いまの順で書く。品名は書かない）。どれも変わらなければ何も書かない。
     *
     * @param  array<int, int|null>  $limits  品目の id → 上限
     */
    public function saveDailyLimits(KitchenAccount $actor, array $limits): void
    {
        DB::transaction(function () use ($actor, $limits): void {
            $changed = [];

            foreach (self::lockAll() as $id => $item) {
                if (! array_key_exists($id, $limits) || $item->daily_limit === $limits[$id]) {
                    continue;
                }
                $item->forceFill(['daily_limit' => $limits[$id]]);
                $item->save();
                $changed[$id] = $limits[$id];
            }

            if ($changed === []) {
                return;
            }

            $this->audit->write(
                ActorType::KitchenOwner,
                $actor->id,
                'menu_item.daily_limits_changed',
                'kitchen',
                $actor->kitchen_id,
                ['detail' => $changed],
            );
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
