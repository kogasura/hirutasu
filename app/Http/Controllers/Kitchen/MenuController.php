<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\MenuItemRequest;
use App\Http\Requests\Kitchen\MenuItemRestRequest;
use App\Models\MenuItem;
use App\Services\Kitchen\MenuService;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * メニューの品目の一覧・追加・直す・消す・出す／休み（設計書 §6-2 K-5・Q-43・§13-2）。
 * {menuItem} は route のモデルの解決で、店の文脈で絞って引く（ほかの店の品目は 404・§11-1）。
 * 店の文脈は要求ごとに作り直すので、constructor では受けず、メソッドで受ける。
 */
final class MenuController extends Controller
{
    public function index(KitchenContext $context): View
    {
        $items = MenuItem::query()->orderBy('sort_order')->orderBy('id')->get();

        return view('kitchen.menu.index', [
            'items' => $items,
            'shopName' => $context->kitchen()->name,
        ]);
    }

    public function create(): View
    {
        return view('kitchen.menu.edit', ['item' => null]);
    }

    public function store(MenuItemRequest $request, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->create($context->account(), $request->item());

        return redirect()->route('kitchen.menu');
    }

    public function edit(MenuItem $menuItem): View
    {
        return view('kitchen.menu.edit', ['item' => $menuItem]);
    }

    public function update(MenuItemRequest $request, MenuItem $menuItem, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->update($context->account(), $menuItem, $request->item());

        return redirect()->route('kitchen.menu');
    }

    public function destroy(MenuItem $menuItem, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->delete($context->account(), $menuItem);

        return redirect()->route('kitchen.menu');
    }

    /**
     * 出す／休みを切り替え、一覧の品目の下に知らせと「取り消す」（前の形に戻す）を出す。
     * もうその形だった（古いタブ・押し直し）ときは、前の形が分からないので「取り消す」を出さない。
     */
    public function rest(MenuItemRestRequest $request, MenuItem $menuItem, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $resting = $request->resting();
        $changed = $menu->setResting($context->account(), $menuItem, $resting);

        return redirect()->route('kitchen.menu')->with('notice', [
            // 一覧の <x-toggle-form> の notice と同じ名前
            'for' => 'menu-item-'.$menuItem->id,
            'text' => $menuItem->name.($resting ? 'を休みにしました' : 'を出しました'),
            'undo' => $changed ? route('kitchen.menu.rest', ['menuItem' => $menuItem->id, 'serve' => $resting ? 1 : 0]) : null,
            'tone' => $resting ? 'quiet' : 'ok',
        ]);
    }
}
