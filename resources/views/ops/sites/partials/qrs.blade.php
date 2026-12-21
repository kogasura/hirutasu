{{--
    現場の詳細の「担当店舗」（設計書 §13-2・O-2・O-3・O-4・D-86・admin-design S-11〜S-15・S-18・S-19・QR-6・QR-7）。
    ops/sites/show から @include で読む（$site・$showStopped・$linkBlocked を受ける）。
    表: 店（店の詳細へのリンク）・記号（D-80）・注文（可／不可（理由）・SiteQrIssuer::orderLabel）・QR の操作。出した日は出さない（S-18）。
    QR の操作は有効な QR にだけ: 「札を刷る」（札の画面へのリンク・暗号化したトークンを持つ QR だけ・SiteQr::hasCard）・「出し直す」「止める」（2 回押す）。
    止めた紐づけ（QR）は普段は出さない。止めたものが 1 つ以上あるときだけ、表の下に「止めたものも見る」（?stopped=1）を出し、押すと止めた行も出す（S-19）。
    QR を止めた後と、出し直せなかったときの知らせは、現場の止める／再開するのボタンの下（notice の site）に出す。
    紐づけるのは別の画面（ops/sites/link）。紐づけられないとき（$linkBlocked）は、その理由を表の下に書く（S-15）。
--}}
@inject('siteQrs', 'App\Services\Ops\SiteQrIssuer')
@use('App\Services\Ops\KitchenDirectory')
@use('App\Services\Ops\SiteQrIssuer')

@php
    $qrs = $siteQrs->qrsOf($site);
    $stoppedCount = $qrs->filter(fn($qr) => $qr->token_hash === null)->count();
    $rows = $showStopped ? $qrs : $qrs->filter(fn($qr) => $qr->token_hash !== null);
@endphp

<section class="ops-sec" aria-labelledby="site-kitchens">
    <h2 class="section-label" id="site-kitchens">担当店舗</h2>
    @if ($rows->isEmpty())
        <p class="lead">担当店舗はありません</p>
    @else
        <div class="ops-table-wrap">
            <table class="ops-table">
                <thead>
                    <tr>
                        <th scope="col">店</th>
                        <th class="ops-nowrap" scope="col">記号</th>
                        <th class="ops-nowrap" scope="col">注文</th>
                        <th scope="col">QR</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $qr)
                        <tr>
                            {{-- 消した店の詳細は開けない（404）ので、名前だけ出す --}}
                            <th scope="row">
                                @if ($qr->kitchen->trashed())
                                    {{ KitchenDirectory::displayName($qr->kitchen) }}
                                @else
                                    <a href="{{ route('ops.kitchens.show', $qr->kitchen) }}">{{ KitchenDirectory::displayName($qr->kitchen) }}</a>
                                @endif
                            </th>
                            <td class="ops-nowrap">{{ $qr->receipt_code ?? 'なし' }}</td>
                            <td class="ops-nowrap">{{ SiteQrIssuer::orderLabel($qr, $site, $qr->kitchen) }}</td>
                            <td>
                                @if ($qr->token_hash !== null)
                                    <div class="ops-actions">
                                        @if ($qr->hasCard())
                                            <x-button :href="route('ops.sites.qrs.card', [$site, $qr])" variant="text">札を刷る</x-button>
                                        @endif
                                        <x-confirm-twice :action="route('ops.sites.qrs.reissue', [$site, $qr])" label="出し直す" confirm="もう一度押すと出し直します" variant="text" />
                                        <x-confirm-twice :action="route('ops.sites.qrs.stop', [$site, $qr])" label="止める" confirm="もう一度押すと止めます" variant="text" />
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($stoppedCount > 0)
        @if ($showStopped)
            <x-button :href="route('ops.sites.show', $site)" variant="text">有効なものだけ見る</x-button>
        @else
            <x-button :href="route('ops.sites.show', ['site' => $site, 'stopped' => 1])" variant="text">止めたものも見る</x-button>
        @endif
    @endif

    @if ($linkBlocked !== null)
        <p class="lead">{{ $linkBlocked }}</p>
    @endif
</section>
