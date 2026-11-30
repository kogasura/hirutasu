{{--
    店の詳細の「止める」（設計書 §6-1 O-6・O-7）。ops/kitchens/show から @include で読む（$kitchen を受ける）。
    店を止める／再開は、始めている店（APPROVED）と止めた店（SUSPENDED）にだけ出す。
    オーナーのログインを止める／戻すは、店を止めることとは別の操作。どれも 2 回押す。
--}}
@use('App\Domain\Kitchen\KitchenStatus')
@use('App\Http\Controllers\Ops\KitchenSuspensionController')
@use('App\Http\Controllers\Ops\OwnerLoginController')
@use('App\Services\Ops\OwnerLoginControl')

@php
    $owner = OwnerLoginControl::ownerOf($kitchen);
@endphp

<section aria-labelledby="kitchen-control">
    <h2 class="section-label" id="kitchen-control">止める・再開</h2>

    @if ($kitchen->status === KitchenStatus::Suspended)
        <x-confirm-twice :action="route('ops.kitchens.resume', $kitchen)" label="店を再開する" confirm="もう一度押すと再開します" :notice="KitchenSuspensionController::NOTICE" />
    @elseif ($kitchen->status === KitchenStatus::Approved)
        <x-confirm-twice :action="route('ops.kitchens.suspend', $kitchen)" label="店を止める" confirm="もう一度押すと止めます" variant="outline" :notice="KitchenSuspensionController::NOTICE" />
    @endif

    @if ($owner !== null)
        <ul class="list">
            <li>
                <span class="grow"><span class="name">オーナーのログイン</span></span>
                @if ($owner->disabled_at !== null)
                    <span class="state state--alert">止めています</span>
                @else
                    <span class="state state--done">入れます</span>
                @endif
            </li>
        </ul>
        @if ($owner->disabled_at !== null)
            <x-confirm-twice :action="route('ops.kitchens.owner_login.enable', $kitchen)" label="オーナーのログインを戻す" confirm="もう一度押すと戻します" variant="outline" :notice="OwnerLoginController::NOTICE" />
        @else
            <x-confirm-twice :action="route('ops.kitchens.owner_login.disable', $kitchen)" label="オーナーのログインを止める" confirm="もう一度押すと止めます" variant="outline" :notice="OwnerLoginController::NOTICE" />
        @endif
    @endif
</section>
