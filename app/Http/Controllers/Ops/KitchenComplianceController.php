<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\ImageQuotaRequest;
use App\Http\Requests\Ops\KitchenComplianceRequest;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Services\Ops\KitchenCompliance;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 店の取り決め・営業許可・保険の記録と、写真の枠（設計書 §6-1 O-21・D-39・Q-25）。
 * 書くのは KitchenCompliance。送った後は直す画面へ戻す（PRG）。
 */
final class KitchenComplianceController extends Controller
{
    public function __construct(private readonly KitchenCompliance $compliance) {}

    public function edit(Kitchen $kitchen): View
    {
        return view('ops.kitchens.compliance', [
            'kitchen' => $kitchen,
            'imageCount' => $this->compliance->imageCount($kitchen),
        ]);
    }

    public function update(#[CurrentUser('operator')] Operator $operator, KitchenComplianceRequest $request, Kitchen $kitchen): RedirectResponse
    {
        $changed = $this->compliance->save($kitchen, $request->complianceData(), $operator);

        return self::back($kitchen, 'kitchen-compliance', $changed ? '保存しました' : 'もう保存してあります', $changed);
    }

    public function updateImageQuota(#[CurrentUser('operator')] Operator $operator, ImageQuotaRequest $request, Kitchen $kitchen): RedirectResponse
    {
        $quota = $request->quota();
        $changed = $this->compliance->setImageQuota($kitchen, $quota, $operator);

        return self::back($kitchen, 'kitchen-image-quota', $changed ? '写真の枠を '.$quota.' 枚にしました' : 'もう '.$quota.' 枚にしてあります', $changed);
    }

    /** 変えたら ok の知らせ・変わらなければ控えめ（quiet）の知らせ */
    private static function back(Kitchen $kitchen, string $for, string $text, bool $changed): RedirectResponse
    {
        return redirect()->route('ops.kitchens.compliance.edit', $kitchen)->with('notice', [
            'for' => $for,
            'text' => $text,
            'tone' => $changed ? 'ok' : 'quiet',
        ]);
    }
}
