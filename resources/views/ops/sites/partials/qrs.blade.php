{{--
    現場の詳細の「担当店舗」（設計書 §13-2・O-2・O-3・O-4・admin-design S-11〜S-13・S-18・S-19）。ops/sites/show から @include で読む（$site・$showStopped を受ける）。
    表: 店（店の詳細へのリンク）・記号（D-80）・注文（可／不可（理由）・SiteQrIssuer::orderLabel）・QR（有効な QR に止める。2 回押す）。出した日は出さない（S-18）。
    止めた紐づけ（QR）は普段は出さない。止めたものが 1 つ以上あるときだけ、表の下に「止めたものも見る」（?stopped=1）を出し、押すと止めた行も出す（S-19）。
    QR を止めた後の知らせは、止めたボタンが消えるので、現場の止める／再開するのボタンの下（notice の site）に出す。
    出す form（表の下）: 掲載中の店のうち、この現場に有効な QR がまだ無い店を選ぶ。止めた現場では出さない。
    断って戻したときは、選んだ店を選んだままにする（どの店で断られたかを読めるように）。出すと、その返事で札の画面（ops/sites/card）が開く。
    この画面の緑のボタンは、この form の「割り当てて QR を出す」だけ（admin-design §7）。
--}}
@inject('siteQrs', 'App\Services\Ops\SiteQrIssuer')
@use('App\Services\Ops\KitchenDirectory')
@use('App\Services\Ops\SiteQrIssuer')

@php
    $qrs = $siteQrs->qrsOf($site);
    $stoppedCount = $qrs->filter(fn($qr) => $qr->token_hash === null)->count();
    $rows = $showStopped ? $qrs : $qrs->filter(fn($qr) => $qr->token_hash !== null);
    $assignable = $site->stopped_at === null ? $siteQrs->assignableKitchens($site) : collect();
    $kitchenError = $errors->first('kitchen_id');
@endphp

<section class="ops-sec" aria-labelledby="site-kitchens">
    <h2 class="section-label" id="site-kitchens">担当店舗</h2>
    @if ($rows->isEmpty())
        <p class="lead">担当店舗はまだありません</p>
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
                                    <x-confirm-twice :action="route('ops.sites.qrs.stop', [$site, $qr])" label="止める" confirm="もう一度押すと止めます" variant="text" />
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

    @if ($site->stopped_at !== null)
        <p class="lead">止めた現場には QR を出せません</p>
    @elseif ($assignable->isEmpty() && $kitchenError === '')
        <p class="lead">割り当てられる掲載中の店がありません</p>
    @else
        <x-action-form :action="route('ops.sites.qrs.issue', $site)" submit="割り当てて QR を出す" class="content">
            <div class="field">
                <label class="label" for="f-kitchen_id">店<span class="req">必須</span></label>
                <select
                    class="input"
                    id="f-kitchen_id"
                    name="kitchen_id"
                    required
                    @if ($kitchenError !== '') aria-invalid="true" aria-describedby="f-kitchen_id-err" @endif>
                    <option value="">選んでください</option>
                    @foreach ($assignable as $kitchen)
                        <option value="{{ $kitchen->id }}" @selected((string) old('kitchen_id') === (string) $kitchen->id)>{{ KitchenDirectory::displayName($kitchen) }}</option>
                    @endforeach
                </select>
                @if ($kitchenError !== '')
                    <p class="error" id="f-kitchen_id-err">＊{{ $kitchenError }}</p>
                @endif
            </div>
        </x-action-form>
    @endif
</section>
