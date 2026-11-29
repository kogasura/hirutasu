<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Domain\Geo\Prefecture;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\SiteRequest;
use App\Models\Operator;
use App\Models\Site;
use App\Services\Ops\SiteAdmin;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 現場の一覧・作る・直す・止める／再開（設計書 §13-2・§6-1 O-1・O-1b・O-5）。
 * 書くのは SiteAdmin。状態を変える操作は POST の後に詳細の画面へ戻す（PRG）。
 */
final class SiteController extends Controller
{
    /** 知らせの名前（詳細の画面の <x-action-form> と <x-confirm-twice> の notice） */
    private const string NOTICE = 'site';

    public function __construct(private readonly SiteAdmin $admin) {}

    public function index(): View
    {
        return view('ops.sites.index', [
            'sites' => Site::query()->orderBy('id')->get(),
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

    public function show(Site $site): View
    {
        return view('ops.sites.show', [
            'site' => $site,
            'prefectureName' => Prefecture::name($site->prefecture),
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
        $site = $this->admin->update($site, $request->siteData(), self::operator($request));

        return self::backToShow($site, '保存しました');
    }

    public function stop(Request $request, Site $site): RedirectResponse
    {
        $this->admin->stop($site, self::operator($request));

        return self::backToShow($site, '現場を止めました', 'quiet');
    }

    public function resume(Request $request, Site $site): RedirectResponse
    {
        $this->admin->resume($site, self::operator($request));

        return self::backToShow($site, '現場を再開しました');
    }

    /**
     * 都道府県の選択肢（コード → 名前・1〜47 の順）。
     *
     * @return array<int, string>
     */
    private static function prefectures(): array
    {
        $names = [];

        foreach (Prefecture::codes() as $code) {
            $names[$code] = Prefecture::name($code);
        }

        return $names;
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
            'for' => self::NOTICE,
            'text' => $text,
            'undo' => null,
            'tone' => $tone,
        ]);
    }
}
