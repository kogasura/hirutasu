{{--
  運営者の一覧のページ送り（現場・店の一覧・ListSearch::paginate の LengthAwarePaginator）。表の下に置く。
  「全 n 件中 a〜b 件」と、前へ・ページの番号・次へのリンク。1 ページに収まるときはリンクを出さない。今のページは太字と aria-current。
  番号の並び（離れたページは「…」）は Laravel の linkCollection（前へ・次への項は外して自分で出す）。
--}}
@props(['paginator'])
<div class="ops-pager">
    <p class="ops-pager__count">全 {{ $paginator->total() }} 件中 {{ $paginator->firstItem() }}〜{{ $paginator->lastItem() }} 件</p>
    @if ($paginator->hasPages())
        <nav aria-label="ページ送り">
            <ul class="ops-pager__list">
                @if (!$paginator->onFirstPage())
                    <li><a href="{{ $paginator->previousPageUrl() }}" rel="prev">前へ</a></li>
                @endif
                @foreach ($paginator->linkCollection()->slice(1, -1) as $link)
                    @if ($link['active'])
                        <li><span aria-current="page">{{ $link['label'] }}</span></li>
                    @elseif ($link['url'] === null)
                        <li><span>…</span></li>
                    @else
                        <li><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
                    @endif
                @endforeach
                @if ($paginator->hasMorePages())
                    <li><a href="{{ $paginator->nextPageUrl() }}" rel="next">次へ</a></li>
                @endif
            </ul>
        </nav>
    @endif
</div>
