<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Domain\Geo\Prefecture;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\SiteRequest;
use App\Models\Operator;
use App\Models\Site;
use App\Services\Ops\SiteAdmin;
use App\Services\Ops\SiteQrIssuer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 現場の一覧・作る・直す・止める／再開（設計書 §13-2・§6-1 O-1・O-1b・O-5）。
 * 書くのは SiteAdmin。状態を変える操作は POST の後に詳細の画面へ戻す（PRG）。
 */
final class SiteController extends Controller
{
    public function __construct(private readonly SiteAdmin $admin) {}

    public function index(SiteQrIssuer $qrs): View
    {
        return view('ops.sites.index', [
            'sites' => Site::query()->orderBy('id')->get(),
            'kitchenNames' => $qrs->activeKitchenNamesBySite(),
        ]);
    }

    public function create(): View
    {
        return view('ops.sites.form', [
            'site' => null,
            'prefectures' => self::prefectures(),
        ]);
    }

    public function store(SiteRequest $request): RedirectResponse
    {
        $site = $this->admin->create($request->siteData(), self::operator($request));

        return self::backToShow($site, '現場を作りました');
    }

    /**
     * 止めた紐づけ（QR）は、?stopped=1 のときだけ表に出す（admin-design S-19）。ほかの値は無いのと同じに扱う。
     */
    public function show(Request $request, Site $site): View
    {
        return view('ops.sites.show', [
            'site' => $site,
            'showStopped' => $request->query('stopped') === '1',
        ]);
    }

    public function edit(Site $site): View
    {
        return view('ops.sites.form', [
            'site' => $site,
            'prefectures' => self::prefectures(),
        ]);
    }

    public function update(SiteRequest $request, Site $site): RedirectResponse
    {
        $this->admin->update($site, $request->siteData(), self::operator($request));

        return self::backToShow($site, '保存しました');
    }

    public function stop(Request $request, Site $site): RedirectResponse
    {
        $changed = $this->admin->stop($site, self::operator($request));

        return self::backToShow($site, $changed ? '現場を止めました' : 'もう止めてあります', 'quiet');
    }

    public function resume(Request $request, Site $site): RedirectResponse
    {
        $changed = $this->admin->resume($site, self::operator($request));

        return self::backToShow($site, $changed ? '現場を再開しました' : 'もう再開してあります');
    }

    /**
     * 都道府県の選択肢（コード → 名前・1〜47 の順）。
     *
     * @return array<int, string>
     */
    private static function prefectures(): array
    {
        return array_combine(Prefecture::codes(), array_map(Prefecture::name(...), Prefecture::codes()));
    }

    /** ログインしている運営者。auth:operator の組の route なので、居なければ 403 */
    private static function operator(Request $request): Operator
    {
        $operator = $request->user('operator');

        abort_unless($operator instanceof Operator, 403);

        return $operator;
    }

    private static function backToShow(Site $site, string $text, string $tone = 'ok'): RedirectResponse
    {
        return redirect()->route('ops.sites.show', $site)->with('notice', [
            'for' => 'site',
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
