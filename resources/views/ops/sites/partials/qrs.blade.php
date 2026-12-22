{{--
    現場の詳細の「担当店舗」（設計書 §13-2・O-2・O-3・O-4・D-86・D-90・admin-design S-11〜S-15・S-18・S-19・S-23・QR-6・QR-7）。
    ops/sites/show から @include で読む（$site・$qrs・$qrCodes・$showStopped・$linkBlocked を受ける）。
    店ごとに 1 枚の枠: 左に QR（開いたらすぐ見える・D-90）、右に店名（店の詳細へのリンク）・記号（D-80）・注文（可／不可（理由）・SiteQrIssuer::orderLabel）・URL・操作。
    QR と URL は、暗号化したトークンから開くたびに作る（SiteController::show・$qrCodes は QR の id → url と svg）。
    作れない QR（この列を足す前に出した物・解けない暗号文）は、QR の代わりに「出し直すと QR を表示できます」と書く（出し直せない形＝現場が停止・店が停止のときは「QR を表示できません」）。出した日は出さない（S-18）。
    QR は App\Support\Qr\QrSvg が作ったインラインの svg（利用者の入力は入らない）なので、{!! !!} で生のまま出す。
    操作は有効な QR にだけ: 「印刷する」（札の画面へのリンク・QR を作れるときだけ）・「出し直す」「止める」（確かめのダイアログ・<x-confirm-dialog>）。
    止めた紐づけ（QR）は普段は出さない。止めたものが 1 つ以上あるときだけ、下に「止めたものも見る」（?stopped=1）を出し、押すと止めた物も出す（S-19）。
    紐づけるのは別の画面（ops/sites/link）。紐づけられないとき（$linkBlocked）は、その理由を下に書く（S-15）。
--}}
@use('App\Services\Ops\KitchenDirectory')
@use('App\Services\Ops\SiteQrIssuer')
@use('Illuminate\Support\Str')

@php
    $stoppedCount = $qrs->filter(fn($qr) => $qr->token_hash === null)->count();
    $rows = $showStopped ? $qrs : $qrs->filter(fn($qr) => $qr->token_hash !== null);
@endphp

<section class="ops-sec" aria-labelledby="site-kitchens">
    <h2 class="section-label" id="site-kitchens">担当店舗</h2>
    @if ($rows->isEmpty())
        <p class="lead">担当店舗はありません</p>
    @else
        <ul class="ops-qrs">
            @foreach ($rows as $qr)
                @php
                    $shop = KitchenDirectory::displayName($qr->kitchen);
                    $active = $qr->token_hash !== null;
                    $code = $qrCodes[$qr->id] ?? null;
                    $order = SiteQrIssuer::orderLabel($qr, $site, $qr->kitchen);
                    // 出し直せるのは、注文できる形（現場が稼働・店が公開）のときだけ（SiteQrIssuer::reissue が断る）
                    $noCode = match (true) {
                        !$active => '止めた QR',
                        $order === '可' => '出し直すと QR を表示できます',
                        default => 'QR を表示できません',
                    };
                @endphp
                <li class="ops-qr">
                    @if ($code !== null)
                        <div class="ops-qr__code" role="img" aria-label="{{ $shop }}の注文の QR">{!! $code['svg'] !!}</div>
                    @else
                        <p class="ops-qr__code ops-qr__code--none">{{ $noCode }}</p>
                    @endif
                    <div class="ops-qr__body">
                        {{-- 消した店の詳細は開けない（404）ので、名前だけ出す --}}
                        <h3 class="ops-qr__shop">
                            @if ($qr->kitchen->trashed())
                                {{ $shop }}
                            @else
                                <a href="{{ route('ops.kitchens.show', $qr->kitchen) }}">{{ $shop }}</a>
                            @endif
                        </h3>
                        <dl class="ops-dl ops-dl--narrow">
                            <div>
                                <dt>記号</dt>
                                <dd>{{ $qr->receipt_code ?? 'なし' }}</dd>
                            </div>
                            <div>
                                <dt>注文</dt>
                                <dd>{{ $order }}</dd>
                            </div>
                            @if ($code !== null)
                                <div>
                                    <dt>URL</dt>
                                    <dd class="ops-qr__url">{{ Str::chopStart($code['url'], 'https://') }}</dd>
                                </div>
                            @endif
                        </dl>
                        @if ($active)
                            <div class="ops-actions ops-actions--boxed">
                                @if ($code !== null)
                                    <x-button class="ops-qr__print" :href="route('ops.sites.qrs.card', [$site, $qr])" variant="outline">印刷する</x-button>
                                @endif
                                <x-confirm-dialog :action="route('ops.sites.qrs.reissue', [$site, $qr])" :name="'qr-reissue-' . $qr->id" label="出し直す" title="QR を出し直しますか" :target="$shop" message="出し直すと、今の QR は使えなくなります。新しい QR を現場に貼り替えてください。" />
                                <x-confirm-dialog :action="route('ops.sites.qrs.stop', [$site, $qr])" :name="'qr-stop-' . $qr->id" label="止める" title="QR を止めますか" :target="$shop" message="止めると、この QR から注文できなくなります。" />
                            </div>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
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
