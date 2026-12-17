{{--
    現場の詳細の「割り当てた店と QR」（設計書 §13-2・O-2・O-3・O-4）。ops/sites/show から @include で読む（$site を受ける）。
    一覧: 店名・受取番号の記号（D-80）・出した日・止めているか。有効な QR には止める（2 回押す）。止めた後の知らせは、止めたボタンが消えるので
    現場の止める／再開のボタンの下（notice の site）に出す。
    出す form: 掲載中の店のうち、この現場に有効な QR がまだ無い店を選ぶ。止めた現場では出さない。
    断って戻したときは、選んだ店を選んだままにする（どの店で断られたかを読めるように）。
    出すと、その返事で札の画面（ops/sites/card）が開く。
--}}
@inject('siteQrs', 'App\Services\Ops\SiteQrIssuer')
@use('App\Domain\Time\JstDate')
@use('App\Services\Ops\KitchenDirectory')

@php
    $qrs = $siteQrs->qrsOf($site);
    $shopNames = $qrs->mapWithKeys(fn($qr) => [$qr->id => KitchenDirectory::displayName($qr->kitchen)]);
    $assignable = $site->stopped_at === null ? $siteQrs->assignableKitchens($site) : collect();
    $kitchenError = $errors->first('kitchen_id');
@endphp

<section aria-labelledby="site-kitchens">
    <h2 class="section-label" id="site-kitchens">割り当てた店と QR</h2>
    @if ($qrs->isEmpty())
        <p class="lead">まだありません</p>
    @else
        <ul class="list">
            @foreach ($qrs as $qr)
                <li>
                    <span class="grow">
                        <span class="name">{{ $shopNames[$qr->id] }}</span>
                        <span class="meta">記号 <span class="num">{{ $qr->receipt_code ?? 'なし' }}</span></span>
                        <span class="meta">出した日 <span class="num">{{ $qr->issued_at !== null ? JstDate::dateOf($qr->issued_at) : 'なし' }}</span></span>
                    </span>
                    @if ($qr->token_hash !== null)
                        <span class="state state--done">出しています</span>
                    @else
                        <span class="state state--alert">止めています</span>
                    @endif
                </li>
            @endforeach
        </ul>
        @foreach ($qrs as $qr)
            @if ($qr->token_hash !== null)
                <x-confirm-twice :action="route('ops.sites.qrs.stop', [$site, $qr])" :label="$shopNames[$qr->id] . 'の QR を止める'" confirm="もう一度押すと止めます" variant="outline" />
            @endif
        @endforeach
    @endif
</section>

@if ($site->stopped_at !== null)
    <p class="lead">止めた現場には QR を出せません</p>
@elseif ($assignable->isEmpty() && $kitchenError === '')
    <p class="lead">割り当てられる掲載中の店がありません</p>
@else
    <x-action-form :action="route('ops.sites.qrs.issue', $site)" submit="割り当てて QR を出す">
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
