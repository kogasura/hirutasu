<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\SiteAssignRequest;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Ops\SiteQrIssuer;
use App\Support\Qr\QrSvg;
use DomainException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * 現場に店を割り当てて QR を出す・QR を止める（設計書 §13-2・§6-1 O-2・O-4）。書くのは SiteQrIssuer。
 * 出したときは、その返事で札（A5）を描く。URL はこの返事でだけ出す（PRG にしない・残させない）。
 * QR の画像（SVG）も、この返事でだけ URL から作って札に埋める（ファイルに書かない・キャッシュしない）。
 * 断ったときと止めたときは、現場の詳細へ戻す（PRG）。
 */
final class SiteQrController extends Controller
{
    public function __construct(private readonly SiteQrIssuer $issuer) {}

    public function issue(#[CurrentUser('operator')] Operator $operator, SiteAssignRequest $request, Site $site): Response|RedirectResponse
    {
        try {
            // QR の SVG は、書く前に Issuer の中で作る（作れなければ何も書かずに落ちる）
            $issued = $this->issuer->issue($site, $request->kitchenId(), $operator, QrSvg::render(...));
        } catch (DomainException $e) {
            // 選んだ店を戻す（詳細の select で選んだままにし、どの店で断られたかを読めるように）
            return redirect()->route('ops.sites.show', $site)
                ->withInput($request->only('kitchen_id'))
                ->withErrors(['kitchen_id' => $e->getMessage()]);
        }

        return response()
            ->view('ops.sites.card', [
                'site' => $site,
                'kitchen' => $issued['kitchen'],
                'url' => $issued['url'],
                'qrSvg' => $issued['svg'],
            ])
            ->header('Cache-Control', 'no-store, private');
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
