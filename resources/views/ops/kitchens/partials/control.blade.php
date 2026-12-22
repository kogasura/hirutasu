{{--
    店の詳細の止める操作（設計書 §6-1 O-6・O-7・admin-design K-16・K-17・D-103・D-106）。ops/kitchens/show から @include で読む（$kitchen・$shopName・$owner を受ける）。
    ふだん使わない操作なので、画面のいちばん下の <details>「その他の操作」に畳む（初めは閉じている・停止も再開も同じ所）。出す操作が 1 つも無い店では、畳みごと出さない。
    店を停止／再開は、始めている店（APPROVED）と止めた店（SUSPENDED）にだけ出す。
    ログインを停止／再開は、店を止めることとは別の操作。オーナーのログインがあるときだけ出す（今の状態は「アカウントと連絡先」に出す）。
    どれも枠のあるボタンで、確かめのダイアログ（<x-confirm-dialog>）を開く。停止のダイアログは主のボタンを赤にし、何が止まるかを書く。
    知らせは画面のいちばん上に出す（show）。
--}}
@use('App\Domain\Kitchen\KitchenStatus')

@if ($owner !== null || in_array($kitchen->status, [KitchenStatus::Approved, KitchenStatus::Suspended], true))
    <details class="ops-more">
        <summary>その他の操作</summary>
        <div class="ops-actions ops-actions--boxed">
            @if ($kitchen->status === KitchenStatus::Suspended)
                <x-confirm-dialog :action="route('ops.kitchens.resume', $kitchen)" name="kitchen-resume" label="店を再開" title="店を再開しますか" :target="$shopName" message="再開すると、この店でまた注文を受けられます。" />
            @elseif ($kitchen->status === KitchenStatus::Approved)
                <x-confirm-dialog :action="route('ops.kitchens.suspend', $kitchen)" name="kitchen-suspend" label="店を停止" title="店を停止しますか" :target="$shopName" message="店を停止すると、この店の QR からの注文も停止します。" danger />
            @endif

            @if ($owner !== null)
                @if ($owner->disabled_at !== null)
                    <x-confirm-dialog :action="route('ops.kitchens.owner_login.enable', $kitchen)" name="owner-login-enable" label="ログインを再開" title="ログインを再開しますか" :target="$owner->email" message="再開すると、このお店のアカウントでまたログインできます。" />
                @else
                    <x-confirm-dialog :action="route('ops.kitchens.owner_login.disable', $kitchen)" name="owner-login-disable" label="ログインを停止" title="ログインを停止しますか" :target="$owner->email" message="停止すると、このお店のアカウントでログインできなくなります。" danger />
                @endif
            @endif
        </div>
    </details>
@endif
