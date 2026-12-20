{{--
    店の詳細の「担当現場」（admin-design K-11）。ops/kitchens/show から @include で読む（$kitchen・$qrs を受ける）。
    表: 現場（現場の詳細へのリンク）・記号（D-80）・注文（可／不可（理由）・SiteQrIssuer::orderLabel）。
    出すのは QR が有効な行だけ（KitchenDirectory::activeQrsOf）。止めたものを見る切り替えは、店の側には作らない。
--}}
@use('App\Services\Ops\SiteQrIssuer')

<section class="ops-sec" aria-labelledby="kitchen-sites">
    <h2 class="section-label" id="kitchen-sites">担当現場</h2>
    @if ($qrs->isEmpty())
        <p class="lead">担当現場はありません</p>
    @else
        <div class="ops-table-wrap">
            <table class="ops-table">
                <thead>
                    <tr>
                        <th scope="col">現場</th>
                        <th class="ops-nowrap" scope="col">記号</th>
                        <th class="ops-nowrap" scope="col">注文</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($qrs as $qr)
                        <tr>
                            <th scope="row"><a href="{{ route('ops.sites.show', $qr->site) }}">{{ $qr->site->name }}</a></th>
                            <td class="ops-nowrap">{{ $qr->receipt_code ?? 'なし' }}</td>
                            <td class="ops-nowrap">{{ SiteQrIssuer::orderLabel($qr, $qr->site, $kitchen) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
