<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\MenuPhotoRequest;
use App\Models\MenuItem;
use App\Services\Kitchen\MenuPhotos;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Http\RedirectResponse;

/**
 * 品目の写真を上げる／替える・消す（設計書 §6-2 K-7・§13-2）。口は品目を見る画面のいちばん上の写真の枠と「ほかの操作」。
 * {menuItem} は route のモデルの解決で、店の文脈で絞って引く（ほかの店の品目と消した品目は 404・§11-1）。
 * 操作の後は品目を見る画面へ戻し、写真の枠の下に知らせを出す（PRG）。断るときは送った画面（品目を見る画面）へ戻り、枠の下に出す。
 */
final class MenuPhotoController extends Controller
{
    /** 知らせの名前（品目を見る画面の写真の <x-action-form> の notice と同じ） */
    private const string NOTICE = 'menu-photo';

    /**
     * 前の写真の画面（ユーザーの決定 2026-12-07 で弁当を直す画面にまとめた）。古いブックマークのために、品目を見る画面へ移す。
     * 品目は店の文脈で引くので、ほかの店の品目と消した品目は 404 のまま。
     */
    public function show(MenuItem $menuItem): RedirectResponse
    {
        return self::itemPage($menuItem, 301);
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
        return self::itemPage($item)->with('notice', [
            'for' => self::NOTICE,
            'text' => $text,
            'undo' => null,
            'tone' => $tone,
        ]);
    }

    /** 品目を見る画面（写真の口のある画面）へ移す */
    private static function itemPage(MenuItem $item, int $status = 302): RedirectResponse
    {
        return redirect()->route('kitchen.menu.show', ['menuItem' => $item->id], $status);
    }
}
