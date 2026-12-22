{{--
    店の切り替え（お店の一覧／アカウントと招待）。見出しの下に置くリンクのタブ（JS なし）。ops/kitchens/index と ops/kitchen-accounts/index から @include で読む（店の詳細などの下の画面には出さない）。
    今いる方に aria-current="page" を付け、太字と下の太い線で分かるようにする（色に頼らない・ops.css の .ops-tabs）。
--}}
<nav class="ops-tabs" aria-label="店の画面">
    <ul class="ops-tabs__list">
        <li><a class="ops-tabs__link" href="{{ route('ops.kitchens.index') }}" @if (request()->routeIs('ops.kitchens.*')) aria-current="page" @endif>お店の一覧</a></li>
        <li><a class="ops-tabs__link" href="{{ route('ops.kitchen_accounts.index') }}" @if (request()->routeIs('ops.kitchen_accounts.*')) aria-current="page" @endif>アカウントと招待</a></li>
    </ul>
</nav>
