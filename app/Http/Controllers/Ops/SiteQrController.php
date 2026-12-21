<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\KitchenAssignRequest;
use App\Http\Requests\Ops\SiteAssignRequest;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Ops\KitchenDirectory;
use App\Services\Ops\SiteQrIssuer;
use App\Support\Qr\QrSvg;
use DomainException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * 現場と店を紐づけて QR を出す・出し直す・止める・QR の札（設計書 §13-2・§6-1 O-2・O-4・D-86・admin-design §5-4・S-13・S-14）。
 * 書くのは SiteQrIssuer。紐づけるのは現場の側（sites/{site}/qrs）からも店の側（kitchens/{kitchen}/qrs）からも同じ道を通す。
 * 出した・出し直した後は札の画面（GET）へ送る（PRG）。札は暗号化して持つトークンから、開くたびに URL と QR を作る。
 * 断ったときは、紐づける画面（出し直しは現場の詳細）へ戻して理由を出す。止めた後は現場の詳細へ戻す。
 */
final class SiteQrController extends Controller
{
    public function __construct(private readonly SiteQrIssuer $issuer) {}

    /** 現場に店を紐づける画面（QR-1・QR-2） */
    public function create(Site $site): View
    {
        return view('ops.sites.link', [
            'site' => $site,
            'kitchens' => $site->stopped_at === null ? $this->issuer->assignableKitchens($site) : null,
        ]);
    }

    public function issue(#[CurrentUser('operator')] Operator $operator, SiteAssignRequest $request, Site $site): RedirectResponse
    {
        try {
            $qr = $this->issuer->issue($site->id, $request->kitchenId(), $operator);
        } catch (DomainException $e) {
            // 選んだ店を戻す（選んだままにし、どの店で断られたかを読めるように）
            return redirect()->route('ops.sites.qrs.create', $site)
                ->withInput($request->only('kitchen_id'))
                ->withErrors(['kitchen_id' => $e->getMessage()]);
        }

        return redirect()->route('ops.sites.qrs.card', [$site, $qr]);
    }

    /** 店を現場に紐づける画面（QR-3）。公開でない店は、選ぶ欄の代わりに理由を出す */
    public function createForKitchen(Kitchen $kitchen): View
    {
        return view('ops.kitchens.link', [
            'kitchen' => $kitchen,
            'sites' => KitchenDirectory::isPublished($kitchen) ? $this->issuer->assignableSites($kitchen) : null,
        ]);
    }

    public function issueForKitchen(#[CurrentUser('operator')] Operator $operator, KitchenAssignRequest $request, Kitchen $kitchen): RedirectResponse
    {
        try {
            $qr = $this->issuer->issue($request->siteId(), $kitchen->id, $operator);
        } catch (DomainException $e) {
            return redirect()->route('ops.kitchens.qrs.create', $kitchen)
                ->withInput($request->only('site_id'))
                ->withErrors(['site_id' => $e->getMessage()]);
        }

        return redirect()->route('ops.sites.qrs.card', [$qr->site_id, $qr]);
    }

    /**
     * QR の札（QR-4〜QR-8）。止めた QR・暗号化したトークンを持たない QR は 404。
     * URL と QR の SVG は開くたびに作る（ファイルに書かない・キャッシュしない）。返事は残させない（no-store）。
     * 監査は書かない（PII ではない・admin-design QR-6）。
     */
    public function card(Site $site, SiteQr $qr): Response
    {
        // 別の現場の QR の id は、無い物と同じに扱う
        abort_unless($qr->site_id === $site->id, 404);

        $url = $this->issuer->cardUrl($qr);
        abort_if($url === null, 404);

        return response()
            ->view('ops.sites.card', [
                'site' => $site,
                // 消した店でも、QR が有効なうちは札を開ける（止めるかは運営者が決める）
                'kitchen' => Kitchen::withTrashed()->findOrFail($qr->kitchen_id),
                'url' => $url,
                'qrSvg' => QrSvg::render($url),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function reissue(#[CurrentUser('operator')] Operator $operator, Site $site, SiteQr $qr): RedirectResponse
    {
        abort_unless($qr->site_id === $site->id, 404);

        try {
            $this->issuer->reissue($qr, $operator);
        } catch (DomainException $e) {
            return redirect()->route('ops.sites.show', $site)->with('notice', [
                'for' => 'site',
                'text' => $e->getMessage(),
                'tone' => 'alert',
            ]);
        }

        return redirect()->route('ops.sites.qrs.card', [$site, $qr]);
    }

    public function stop(#[CurrentUser('operator')] Operator $operator, Site $site, SiteQr $qr): RedirectResponse
    {
        // 別の現場の QR の id は、無い物と同じに扱う
        abort_unless($qr->site_id === $site->id, 404);

        $changed = $this->issuer->stop($qr, $operator);

        return redirect()->route('ops.sites.show', $site)->with('notice', [
            'for' => 'site',
            'text' => $changed ? 'QR を止めました' : 'もう止めてあります',
            'tone' => 'quiet',
        ]);
    }
}
