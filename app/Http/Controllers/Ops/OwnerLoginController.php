<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Services\Ops\OwnerLoginControl;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * 運営者が店のオーナーのログインを止める・戻す（設計書 §6-1 O-7）。どちらも確かめのダイアログを挟む。POST の後に店の詳細へ戻す（PRG）。
 */
final class OwnerLoginController extends Controller
{
    /** 知らせを出す所の名前（ops/kitchens/show のいちばん上） */
    public const string NOTICE = 'owner-login';

    public function __construct(private readonly OwnerLoginControl $control) {}

    public function disable(#[CurrentUser('operator')] Operator $operator, Kitchen $kitchen): RedirectResponse
    {
        $changed = $this->control->disable($kitchen, $operator);

        return self::backToShow($kitchen, $changed ? 'ログインを停止しました' : 'もう停止しています', 'quiet');
    }

    public function enable(#[CurrentUser('operator')] Operator $operator, Kitchen $kitchen): RedirectResponse
    {
        $changed = $this->control->enable($kitchen, $operator);

        return self::backToShow($kitchen, $changed ? 'ログインを再開しました' : 'もう再開してあります');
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
