<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\MenuPhotoRequest;
use App\Models\MenuItem;
use App\Services\Kitchen\MenuPhotos;
use App\Services\Kitchen\MenuPhotoServer;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 品目の写真の画面・上げる／替える・消す（設計書 §6-2 K-7・§13-2）。
 * {menuItem} は route のモデルの解決で、店の文脈で絞って引く（ほかの店の品目と消した品目は 404・§11-1）。
 * 操作の後は写真の画面へ戻し、知らせを出す（PRG）。
 * 写真を配らない店（止めた店・差し戻し・P-12）では、画面にも写真を出さない（served）。
 */
final class MenuPhotoController extends Controller
{
    /** 知らせの名前（画面の <x-action-form> の notice と同じ） */
    private const string NOTICE = 'menu-photo';

    public function show(MenuItem $menuItem, KitchenContext $context): View
    {
        $image = $menuItem->image;

        return view('kitchen.menu.photo', [
            'item' => $menuItem,
            'image' => $image,
            'served' => MenuPhotoServer::serves($context->kitchen()->status),
            // 止めた写真を消した後は行だけが残る（消す口を出さない・MenuPhotos::remove と同じ見方）
            'removable' => $image !== null && ($image->disabled_at === null || MenuPhotos::stored($image)),
        ]);
    }

    public function store(MenuPhotoRequest $request, MenuItem $menuItem, KitchenContext $context, MenuPhotos $photos): RedirectResponse
    {
        $replaced = $photos->set($context->account(), $menuItem, $request->photoBytes());

        return self::back($menuItem, $replaced ? '写真を替えました' : '写真を入れました', 'ok');
    }

    public function destroy(MenuItem $menuItem, KitchenContext $context, MenuPhotos $photos): RedirectResponse
    {
        $removed = $photos->remove($context->account(), $menuItem);

        return self::back($menuItem, $removed ? '写真を消しました' : 'もう消してあります', 'quiet');
    }

    private static function back(MenuItem $item, string $text, string $tone): RedirectResponse
    {
        return redirect()->route('kitchen.menu.photo', ['menuItem' => $item->id])->with('notice', [
            'for' => self::NOTICE,
            'text' => $text,
            'undo' => null,
            'tone' => $tone,
        ]);
    }
}
