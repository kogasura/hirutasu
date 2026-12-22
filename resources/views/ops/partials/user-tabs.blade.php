{{--
    ユーザー管理の切り替え（運営者／お店）。見出しの下に置くリンクのタブ（JS なし）。ops/operators/index と ops/kitchen-accounts/index から @include で読む。
    今いる方に aria-current="page" を付け、太字と下の太い線で分かるようにする（色に頼らない・ops.css の .ops-tabs）。
--}}
<nav class="ops-tabs" aria-label="ユーザーの種類">
    <ul class="ops-tabs__list">
        <li><a class="ops-tabs__link" href="{{ route('ops.operators.index') }}" @if (request()->routeIs('ops.operators.*')) aria-current="page" @endif>運営者</a></li>
        <li><a class="ops-tabs__link" href="{{ route('ops.kitchen_accounts.index') }}" @if (request()->routeIs('ops.kitchen_accounts.*')) aria-current="page" @endif>お店</a></li>
    </ul>
</nav>
