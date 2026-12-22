{{--
  運営者の一覧の絞り込み（現場・店の一覧・ListSearch）。GET のフォーム。欄（slot）を横に並べ、幅が足りないと折り返す。
  ボタンは「絞り込む」と、条件があるとき（filtered）だけ「条件を消す」（条件なしの一覧 action へのリンク）。
--}}
@props(['action', 'filtered' => false])
<form class="ops-filter" method="get" action="{{ $action }}">
    {{ $slot }}
    <div class="ops-filter__actions">
        <x-button type="submit" variant="outline">絞り込む</x-button>
        @if ($filtered)
            <x-button variant="text" :href="$action">条件を消す</x-button>
        @endif
    </div>
</form>
