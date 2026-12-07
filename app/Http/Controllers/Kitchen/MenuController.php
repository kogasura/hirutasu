<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\MenuItemRequest;
use App\Http\Requests\Kitchen\MenuItemRestRequest;
use App\Http\Requests\Kitchen\MenuOrderRequest;
use App\Models\MenuItem;
use App\Services\Kitchen\DayCounts;
use App\Services\Kitchen\MenuPhotos;
use App\Services\Kitchen\MenuPhotoServer;
use App\Services\Kitchen\MenuService;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * メニューの品目の一覧・追加・見る・直す・消す・出す／休み・並べ替え（設計書 §6-2 K-5・Q-43・§13-2）。
 * 品目は、見る画面（写真・品名と値段と 1 日の上限・出す／休み・消す口）と、「編集する」から開く編集する画面（品名と値段と 1 日の上限）に分ける。
 * 見る画面と編集する画面の上限の横に、次のお弁当の日のいまの数（PAID・「明日」の画面と同じ DayCounts::next の byItem・E-9）を出す。
 * {menuItem} は route のモデルの解決で、店の文脈で絞って引く（ほかの店の品目は 404・§11-1）。
 * 店の文脈は要求ごとに作り直すので、constructor では受けず、メソッドで受ける。
 */
final class MenuController extends Controller
{
    /**
     * 一覧は品目ごとに写真も出す（写真と字の両方で分かるように・ユーザーの決定 2026-12-05）。
     * 写真を出すのは、止めていない写真があり、店が写真を配る状態のときだけ（品目を見る画面・MenuPhotoServer と同じ見方）。
     */
    public function index(KitchenContext $context): View
    {
        $items = MenuItem::query()->with('image')->orderBy('sort_order')->orderBy('id')->get();
        $served = MenuPhotoServer::serves($context->kitchen()->status);

        return view('kitchen.menu.index', [
            'items' => $items,
            'photoUrls' => $items->mapWithKeys(fn (MenuItem $item): array => [$item->id => self::photoUrl($item, $served)])->all(),
            'shopName' => $context->kitchen()->name,
        ]);
    }

    public function create(): View
    {
        // 足す画面には次のお弁当の日のいまの数を出さない（まだ注文が無い）
        return view('kitchen.menu.edit', ['item' => null, 'nextCount' => null]);
    }

    /**
     * 写真を選んでいれば、品目と一緒に入れる（どちらかだけを書かない・MenuService::create）。
     */
    public function store(MenuItemRequest $request, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->create($context->account(), $request->item(), $request->photo());

        return redirect()->route('kitchen.menu');
    }

    /**
     * 品目を見る画面。いちばん上に写真を出す（保存の前に写真が見えるように・ユーザーの決定 2026-12-05）。
     * 写真の枠を押すと、そのまま写真を選んで上げる・替える（K-7・ユーザーの決定 2026-12-07）。
     * 写真を配らない店（止めた店・差し戻し・P-12）では、画面にも写真を出さない（served）。
     */
    public function show(MenuItem $menuItem, KitchenContext $context, DayCounts $counts): View
    {
        $image = $menuItem->image;
        $served = MenuPhotoServer::serves($context->kitchen()->status);

        return view('kitchen.menu.show', [
            'item' => $menuItem,
            'photoUrl' => self::photoUrl($menuItem, $served),
            'image' => $image,
            'served' => $served,
            // 止めた写真を消した後は行だけが残る（消す口を出さない・MenuPhotos::remove と同じ見方）
            'removable' => $image !== null && ($image->disabled_at === null || MenuPhotos::stored($image)),
            'nextCount' => self::nextCount($menuItem, $context, $counts),
        ]);
    }

    /**
     * 編集する画面は、品名と値段と 1 日の上限だけ（写真・出す／休み・消す口は見る画面に置く）。
     */
    public function edit(MenuItem $menuItem, KitchenContext $context, DayCounts $counts): View
    {
        return view('kitchen.menu.edit', ['item' => $menuItem, 'nextCount' => self::nextCount($menuItem, $context, $counts)]);
    }

    /**
     * 保存したら見る画面へ戻し、品名と値段の表の上に「保存しました」を出す（PRG）。断ったときは編集する画面へ戻る（MenuItemRequest）。
     */
    public function update(MenuItemRequest $request, MenuItem $menuItem, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->update($context->account(), $menuItem, $request->item());

        return redirect()->route('kitchen.menu.show', ['menuItem' => $menuItem->id])->with('notice', [
            // 見る画面の <x-notice> と同じ名前
            'for' => 'menu-item',
            'text' => '保存しました',
            'undo' => null,
            'tone' => 'ok',
        ]);
    }

    public function destroy(MenuItem $menuItem, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->delete($context->account(), $menuItem);

        return redirect()->route('kitchen.menu');
    }

    /**
     * 出す／休みを切り替え、品目を見る画面に戻って、切り替えの下に知らせと「取り消す」（前の形に戻す）を出す（D-60）。
     * もうその形だった（古いタブ・押し直し）ときは、前の形が分からないので「取り消す」を出さない。
     */
    public function rest(MenuItemRestRequest $request, MenuItem $menuItem, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $resting = $request->resting();
        $changed = $menu->setResting($context->account(), $menuItem, $resting);

        return redirect()->route('kitchen.menu.show', ['menuItem' => $menuItem->id])->with('notice', [
            // 見る画面の <x-toggle-form> の notice と同じ名前
            'for' => 'menu-serve-'.$menuItem->id,
            'text' => $menuItem->name.($resting ? 'を休みにしました' : 'を出しました'),
            'undo' => $changed ? route('kitchen.menu.rest', ['menuItem' => $menuItem->id, 'serve' => $resting ? 1 : 0]) : null,
            'tone' => $resting ? 'quiet' : 'ok',
        ]);
    }

    /**
     * 一覧で動かした並び順を保存する。知らせは出さない（黙って保存する・D-59）。
     * 一覧は fetch（Accept: application/json）で送るので 204 を返す。JSON でない要求は一覧へ戻す。
     */
    public function order(MenuOrderRequest $request, KitchenContext $context, MenuService $menu): Response|RedirectResponse
    {
        $menu->reorder($context->account(), $request->ids());

        return $request->expectsJson() ? response()->noContent() : redirect()->route('kitchen.menu');
    }

    /**
     * 次のお弁当の日の呼び方（「明日 12/4（金）」・明日とあさって以外は日付だけ）と、その日のこの品目のいまの数（PAID）。
     * 次のお弁当の日が無ければ null（出さない）。
     *
     * @return array{day: string, count: int}|null
     */
    private static function nextCount(MenuItem $item, KitchenContext $context, DayCounts $counts): ?array
    {
        $day = $counts->next($context->kitchen(), CarbonImmutable::now('UTC'));

        return $day === null ? null : [
            'day' => ($day['when'] === null ? '' : $day['when'].' ').$day['label'],
            'count' => $day['byItem'][$item->id] ?? 0,
        ];
    }

    /**
     * 画面に出す写真の URL。止めていない写真があり、店が写真を配る状態のときだけ。
     */
    private static function photoUrl(MenuItem $item, bool $served): ?string
    {
        $image = $item->image;

        return $served && $image !== null && $image->disabled_at === null
            ? route('public.photo', ['token' => $image->public_key])
            : null;
    }
}
