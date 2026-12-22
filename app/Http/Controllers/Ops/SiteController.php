<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Domain\Geo\Prefecture;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\SiteRequest;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Ops\ListSearch;
use App\Services\Ops\SiteAdmin;
use App\Services\Ops\SiteQrIssuer;
use App\Support\Qr\QrSvg;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 現場の一覧・作る・直す・止める／再開（設計書 §13-2・§6-1 O-1・O-1b・O-5）。
 * 書くのは SiteAdmin。状態を変える操作は POST の後に詳細の画面へ戻す（PRG）。
 */
final class SiteController extends Controller
{
    public function __construct(private readonly SiteAdmin $admin) {}

    /**
     * 現場の一覧（id の順・20 件ずつ）。GET の条件（?name=&address=&status=&kitchen=）を全部満たす現場だけを出す。
     * 絞り込みとページ送りの決まりは ListSearch。知らない値（無い店・知らない状態・配列・長すぎる字）は無いのと同じに扱う。
     */
    public function index(Request $request, SiteQrIssuer $qrs): View
    {
        $kitchenOptions = $qrs->assignedKitchenOptions();
        $filters = [
            'name' => ListSearch::text($request->query('name')),
            'address' => ListSearch::text($request->query('address')),
            'status' => ListSearch::choice($request->query('status'), ['active', 'stopped']),
            'kitchen' => ListSearch::choice($request->query('kitchen'), ['none', ...array_map(strval(...), array_keys($kitchenOptions))]),
        ];
        $sites = ListSearch::paginate(self::filtered($filters)->orderBy('id'), $request->query('page'), $filters);

        return view('ops.sites.index', [
            'sites' => $sites,
            // 条件に合う現場が無いとき、現場が 1 つも無いのかを分ける
            'hasSites' => $sites->total() > 0 || Site::query()->exists(),
            'filters' => $filters,
            'filtered' => implode('', $filters) !== '',
            'kitchenNames' => $qrs->activeKitchenNamesBySite($sites->items()),
            'kitchenOptions' => $kitchenOptions,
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
     * 現場の詳細。有効な QR は、暗号化して持つトークンから URL と QR の SVG を開くたびに作って載せる（D-90・札の画面と同じ作り方）。
     * 作れない QR（暗号化したトークンを持たない・解けない）は載せない（画面は「出し直すと QR を表示できます」と書く）。
     * 止めた紐づけ（QR）は、?stopped=1 のときだけ出す（admin-design S-19）。ほかの値は無いのと同じに扱う。
     * QR と注文の URL を載せるので、返事は残させない（no-store）。監査は書かない（札の画面と同じ・admin-design QR-6）。
     */
    public function show(Request $request, Site $site, SiteQrIssuer $issuer): Response
    {
        $qrs = $issuer->qrsOf($site);
        $qrCodes = [];

        foreach ($qrs as $qr) {
            $url = $issuer->cardUrl($qr);

            if ($url !== null) {
                $qrCodes[$qr->id] = ['url' => $url, 'svg' => QrSvg::render($url)];
            }
        }

        return response()
            ->view('ops.sites.show', [
                'site' => $site,
                'qrs' => $qrs,
                'qrCodes' => $qrCodes,
                'showStopped' => $request->query('stopped') === '1',
            ])
            ->header('Cache-Control', 'no-store, private');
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

        return self::backToShow($site, $changed ? '現場を停止しました' : 'もう停止しています', 'quiet');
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

    /**
     * 絞り込みの条件を全部満たす現場。現場名と住所（都道府県名＋住所）は部分一致。
     * 担当店舗の「なし」は有効な QR が無い現場、店の id はその店の有効な QR がある現場（一覧の担当店舗の列と同じ意味）。
     *
     * @param  array{name: string, address: string, status: string, kitchen: string}  $filters
     * @return Builder<Site>
     */
    private static function filtered(array $filters): Builder
    {
        $query = Site::query();
        ListSearch::whereContains($query, 'name', $filters['name']);
        ListSearch::whereAddressContains($query, $filters['address']);

        match ($filters['status']) {
            'active' => $query->whereNull('stopped_at'),
            'stopped' => $query->whereNotNull('stopped_at'),
            default => null,
        };

        $assigned = SiteQr::query()->whereNotNull('token_hash')->select('site_id');
        match ($filters['kitchen']) {
            '' => null,
            'none' => $query->whereNotIn('id', $assigned),
            default => $query->whereIn('id', $assigned->where('kitchen_id', (int) $filters['kitchen'])),
        };

        return $query;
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
