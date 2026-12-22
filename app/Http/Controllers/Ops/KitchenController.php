<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\KitchenRequest;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Services\Ops\KitchenAdmin;
use App\Services\Ops\KitchenDirectory;
use App\Services\Ops\KitchenInvitation;
use App\Services\Ops\ListSearch;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 運営者の店の一覧・詳細・オーナーの連絡先・店の情報を直す（設計書 §13-2・§6-1 O-16・O-23・admin-design K-1〜K-24）。
 * 直す（update）は KitchenAdmin が書き、店の詳細へ戻す（PRG）。
 */
final class KitchenController extends Controller
{
    /** 店の情報を直した後の知らせを出す所の名前（ops/kitchens/show の「お店の情報」） */
    public const string NOTICE = 'kitchen-info';

    public function __construct(private readonly KitchenDirectory $directory) {}

    /**
     * 店の一覧。GET の条件（?name=&address=&status=&site=）で絞る。決まりは KitchenDirectory::paginate と ListSearch。
     * 知らない値（無い現場・知らない状態・配列・長すぎる字）は無いのと同じに扱う。
     * 「招待中」の表は、絞り込みとページに関わらず全部出す。
     */
    public function index(Request $request, KitchenInvitation $invitation): View
    {
        $siteOptions = $this->directory->assignedSiteOptions();
        $filters = [
            'name' => ListSearch::text($request->query('name')),
            'address' => ListSearch::text($request->query('address')),
            'status' => ListSearch::choice($request->query('status'), ['public', 'private', 'suspended']),
            'site' => ListSearch::choice($request->query('site'), ['none', ...array_map(strval(...), array_keys($siteOptions))]),
        ];
        $kitchens = $this->directory->paginate($filters, $request->query('page'));

        return view('ops.kitchens.index', [
            'kitchens' => $kitchens,
            'hasKitchens' => $kitchens->total() > 0 || $this->directory->hasAny(),
            'filters' => $filters,
            'filtered' => implode('', $filters) !== '',
            'siteCounts' => $this->directory->activeSiteCounts($kitchens->items()),
            'siteOptions' => $siteOptions,
            'invitations' => $invitation->pendingInvitations(),
        ]);
    }

    public function show(Kitchen $kitchen): View
    {
        return $this->showView($kitchen, null);
    }

    /**
     * 連絡先は、この POST の返事の詳細の画面にだけ出す（PRG にしない。session に PII を置かない）。
     */
    public function ownerContact(#[CurrentUser('operator')] Operator $operator, Kitchen $kitchen): View
    {
        return $this->showView($kitchen, $this->directory->revealOwnerContact($operator, $kitchen));
    }

    public function edit(Kitchen $kitchen): View
    {
        return view('ops.kitchens.edit', ['kitchen' => $kitchen]);
    }

    public function update(#[CurrentUser('operator')] Operator $operator, KitchenRequest $request, KitchenAdmin $admin, Kitchen $kitchen): RedirectResponse
    {
        try {
            $admin->update($kitchen, $request->profile(), $request->imageQuota(), $operator);
        } catch (ValidationException $e) {
            // 写真の上限が今の写真の数より少ないときも、直す画面へ入力を残して戻す
            throw $e->redirectTo(route('ops.kitchens.edit', $kitchen));
        }

        return redirect()->route('ops.kitchens.show', $kitchen)->with('notice', [
            'for' => self::NOTICE,
            'text' => '保存しました',
            'tone' => 'ok',
        ]);
    }

    /**
     * 店の詳細。$contact はオーナーの氏名と電話（見る操作の返事のときだけ・それ以外は null）。
     *
     * @param  array{name: string|null, phone: string|null}|null  $contact
     */
    private function showView(Kitchen $kitchen, ?array $contact): View
    {
        return view('ops.kitchens.show', [
            'kitchen' => $kitchen,
            'qrs' => $this->directory->activeQrsOf($kitchen),
            'imageCount' => KitchenAdmin::imageCount($kitchen),
            'contact' => $contact,
        ]);
    }
}
