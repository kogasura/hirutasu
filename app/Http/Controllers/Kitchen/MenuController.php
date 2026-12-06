<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\MenuItemRequest;
use App\Http\Requests\Kitchen\MenuItemRestRequest;
use App\Http\Requests\Kitchen\MenuMoveRequest;
use App\Http\Requests\Kitchen\MenuOrderRequest;
use App\Models\MenuItem;
use App\Services\Kitchen\MenuPhotoServer;
use App\Services\Kitchen\MenuService;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * メニューの品目の一覧・追加・直す・消す・出す／休み・並べ替え・1 つ動かす（設計書 §6-2 K-5・Q-43・§13-2）。
 * {menuItem} は route のモデルの解決で、店の文脈で絞って引く（ほかの店の品目は 404・§11-1）。
 * 店の文脈は要求ごとに作り直すので、constructor では受けず、メソッドで受ける。
 */
final class MenuController extends Controller
{
    /** 並べ替えの知らせの名前（一覧の上の flash-notice の for） */
    public const string ORDER_NOTICE = 'menu-order';

    /** ↑↓ で動かした知らせの名前の頭（後ろに品目の id。flash 'notice' の for。一覧はその品目の ↑↓ の下に出す） */
    public const string MOVE_NOTICE = 'menu-move-';

    /**
     * 一覧は品目ごとに写真も出す（写真と字の両方で分かるように・ユーザーの決定 2026-12-05）。
     * 写真を出すのは、止めていない写真があり、店が写真を配る状態のときだけ（写真の画面・MenuPhotoServer と同じ見方）。
     * ↑↓ で動かした後は、動かした品目・向き・知らせ（moved）を渡す（押したボタンを戻り先にし、その品目の下に知らせを出す）。
     */
    public function index(KitchenContext $context): View
    {
        $items = MenuItem::query()->with('image')->orderBy('sort_order')->orderBy('id')->get();
        $served = MenuPhotoServer::serves($context->kitchen()->status);

        return view('kitchen.menu.index', [
            'items' => $items,
            'photoUrls' => $items->mapWithKeys(fn (MenuItem $item): array => [$item->id => self::photoUrl($item, $served)])->all(),
            'shopName' => $context->kitchen()->name,
            'moved' => self::moved(),
        ]);
    }

    public function create(): View
    {
        return view('kitchen.menu.edit', ['item' => null, 'photoUrl' => null]);
    }

    public function store(MenuItemRequest $request, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->create($context->account(), $request->item());

        return redirect()->route('kitchen.menu');
    }

    /**
     * 直す画面は、いちばん上に写真を出す（保存の前に写真が見えるように・ユーザーの決定 2026-12-05）。
     */
    public function edit(MenuItem $menuItem, KitchenContext $context): View
    {
        return view('kitchen.menu.edit', [
            'item' => $menuItem,
            'photoUrl' => self::photoUrl($menuItem, MenuPhotoServer::serves($context->kitchen()->status)),
        ]);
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

    /**
     * 一覧で動かした並び順を保存し、一覧の上に知らせを出す。
     * 何も変わらなかった（押し直し・古いタブ）ときも、見えている順はもう保存されているので同じ知らせを出す。
     */
    public function order(MenuOrderRequest $request, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->reorder($context->account(), $request->ids());

        return redirect()->route('kitchen.menu')->with('notice', [
            'for' => self::ORDER_NOTICE,
            'text' => '並び順を保存しました',
            'tone' => 'ok',
        ]);
    }

    /**
     * 品目を 1 つ上か下へ動かし、一覧のその品目の ↑↓ へ戻して、その下に知らせを出す（「取り消す」は出さない）。
     * もう端だった（古いタブ）ときは、何も変えずにそう知らせる。
     */
    public function move(MenuMoveRequest $request, MenuItem $menuItem, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $up = $request->up();
        $changed = $menu->move($context->account(), $menuItem, $up);

        // # の行き先は、一覧で押した向きのボタン（ブラウザがそこまで動かし、フォーカスも置く）
        return redirect()->to(route('kitchen.menu').'#menu-move-'.$menuItem->id)->with('notice', [
            'for' => self::MOVE_NOTICE.$menuItem->id,
            'text' => $menuItem->name.match (true) {
                ! $changed => $up ? 'はもういちばん上です' : 'はもういちばん下です',
                $up => 'を上へ動かしました',
                default => 'を下へ動かしました',
            },
            'tone' => $changed ? 'ok' : 'quiet',
            'focus' => $up ? 'up' : 'down',
        ]);
    }

    /**
     * ↑↓ で動かした直後なら、動かした品目の id・押した向き（上へなら true）・知らせの字と tone（'ok'|'quiet'）。
     * 知らせは session の flash 'notice'（for が MOVE_NOTICE＋品目の id）。
     *
     * @return array{id: int, up: bool, text: string, tone: string}|null
     */
    private static function moved(): ?array
    {
        $notice = session('notice');
        $for = is_array($notice) ? ($notice['for'] ?? null) : null;
        $text = is_array($notice) ? ($notice['text'] ?? null) : null;

        if (! is_string($for) || ! is_string($text) || preg_match('/\A'.preg_quote(self::MOVE_NOTICE, '/').'([1-9][0-9]{0,17})\z/', $for, $match) !== 1) {
            return null;
        }

        return [
            'id' => (int) $match[1],
            'up' => ($notice['focus'] ?? null) === 'up',
            'text' => $text,
            'tone' => ($notice['tone'] ?? null) === 'quiet' ? 'quiet' : 'ok',
        ];
    }

    /**
     * 画面に出す写真の URL。止めていない写真があり、店が写真を配る状態のときだけ（写真の画面と同じ見方）。
     */
    private static function photoUrl(MenuItem $item, bool $served): ?string
    {
        $image = $item->image;

        return $served && $image !== null && $image->disabled_at === null
            ? route('public.photo', ['token' => $image->public_key])
            : null;
    }
}
