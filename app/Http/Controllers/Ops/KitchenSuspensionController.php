<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Domain\Kitchen\InvalidKitchenTransition;
use App\Http\Controllers\Controller;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Services\Ops\KitchenSuspension;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * 運営者が店を止める・再開する（設計書 §6-1 O-6）。どちらも確かめのダイアログを挟む。POST の後に店の詳細へ戻す（PRG）。
 */
final class KitchenSuspensionController extends Controller
{
    /** 知らせを出す所の名前（ops/kitchens/show のいちばん上） */
    public const string NOTICE = 'kitchen-suspension';

    public function __construct(private readonly KitchenSuspension $suspension) {}

    public function suspend(#[CurrentUser('operator')] Operator $operator, Kitchen $kitchen): RedirectResponse
    {
        try {
            $changed = $this->suspension->suspend($kitchen, $operator);
        } catch (InvalidKitchenTransition) {
            return self::backToShow($kitchen, 'この店は止められません', 'alert');
        }

        return self::backToShow($kitchen, $changed ? '店を停止しました' : 'もう停止しています', 'quiet');
    }

    public function resume(#[CurrentUser('operator')] Operator $operator, Kitchen $kitchen): RedirectResponse
    {
        try {
            $changed = $this->suspension->resume($kitchen, $operator);
        } catch (InvalidKitchenTransition) {
            return self::backToShow($kitchen, 'この店は再開できません', 'alert');
        }

        return self::backToShow($kitchen, $changed ? '店を再開しました' : 'もう再開してあります');
    }

    private static function backToShow(Kitchen $kitchen, string $text, string $tone = 'ok'): RedirectResponse
    {
        return redirect()->route('ops.kitchens.show', $kitchen)->with('notice', [
            'for' => self::NOTICE,
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
