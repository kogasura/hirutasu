{{--
    店の詳細の止める操作（設計書 §6-1 O-6・O-7・admin-design K-16・K-17）。ops/kitchens/show から @include で読む（$kitchen・$owner を受ける）。
    店を止める／再開は、始めている店（APPROVED）と止めた店（SUSPENDED）にだけ出す。
    オーナーのログインを止める／戻すは、店を止めることとは別の操作。オーナーのログインがあるときだけ出す（今の状態はお店の情報の一覧に出す）。
    どれも下線の字のボタンで、2 回押す。知らせは各ボタンの下（.ops-actions の次の行）に出す。
--}}
@use('App\Domain\Kitchen\KitchenStatus')
@use('App\Http\Controllers\Ops\KitchenSuspensionController')
@use('App\Http\Controllers\Ops\OwnerLoginController')

<div class="ops-actions">
    @if ($kitchen->status === KitchenStatus::Suspended)
        <x-confirm-twice :action="route('ops.kitchens.resume', $kitchen)" label="店を再開する" confirm="もう一度押すと再開します" variant="text" :notice="KitchenSuspensionController::NOTICE" />
    @elseif ($kitchen->status === KitchenStatus::Approved)
        <x-confirm-twice :action="route('ops.kitchens.suspend', $kitchen)" label="店を止める" confirm="もう一度押すと止めます" variant="text" :notice="KitchenSuspensionController::NOTICE" />
    @endif

    @if ($owner !== null)
        @if ($owner->disabled_at !== null)
            <x-confirm-twice :action="route('ops.kitchens.owner_login.enable', $kitchen)" label="オーナーのログインを戻す" confirm="もう一度押すと戻します" variant="text" :notice="OwnerLoginController::NOTICE" />
        @else
            <x-confirm-twice :action="route('ops.kitchens.owner_login.disable', $kitchen)" label="オーナーのログインを止める" confirm="もう一度押すと止めます" variant="text" :notice="OwnerLoginController::NOTICE" />
        @endif
    @endif
</div>
