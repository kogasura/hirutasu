{{--
    店の詳細の「担当現場」（admin-design K-11・D-103・D-106）。セクションとしていちばん下に置く。ops/kitchens/show から @include で読む（$kitchen・$qrs を受ける）。
    表: 現場（現場の詳細へのリンク）・住所（都道府県から）。記号と「注文 可」は出さない。
    注文できない行にだけ、現場の名前の下に「注文不可（理由）」を書く（SiteQrIssuer::orderLabel）。
    出すのは QR が有効な行だけ（KitchenDirectory::activeQrsOf）。止めたものを見る切り替えは、店の側には作らない。
--}}
@use('App\Domain\Geo\Prefecture')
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
                        <th scope="col">住所</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($qrs as $qr)
                        @php($order = SiteQrIssuer::orderLabel($qr, $qr->site, $kitchen))
                        <tr>
                            <th scope="row">
                                <a class="ops-row-link" href="{{ route('ops.sites.show', $qr->site) }}">{{ $qr->site->name }}</a>
                                @if ($order !== '可')
                                    <p class="ops-qr__state">注文{{ $order }}</p>
                                @endif
                            </th>
                            <td>{{ Prefecture::name($qr->site->prefecture) . $qr->site->address }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
