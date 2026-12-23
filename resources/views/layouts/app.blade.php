<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    {{-- 検索に載せない印。付けるかは SearchIndexing が決める（X-Robots-Tag と同じ判定・設計書 §9-10）。エラー画面は例外の状態を渡す --}}
    @if (\App\Support\SearchIndexing::noindex(request(), ($exception ?? null) instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface ? $exception->getStatusCode() : null))
        <meta name="robots" content="noindex">
    @endif
    {{-- 題に空白を入れない（@hasSection を 1 行で書く）。整形の道具に折らせない --}}
    {{-- blade-formatter-disable-next-line --}}
    <title>@hasSection('title')@yield('title')｜ひるたす@elseひるたす@endif</title>
    {{-- ロゴ（simple-3・D-71）のタブとホーム画面のアイコン。元の形は docs/brand/。ico の sizes を 32x32 にして、読める端末には SVG を選ばせる --}}
    <link rel="icon" href="{{ \App\Support\Assets::url('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ \App\Support\Assets::url('favicon.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ \App\Support\Assets::url('apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ \App\Support\Assets::url('site.webmanifest') }}">
    <link rel="stylesheet" href="{{ \App\Support\Assets::url('css/fonts.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\Assets::url('css/base.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\Assets::url('css/components.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\Assets::url('css/screens.css') }}">
    {{-- 骨ごとに足す CSS（運営者の骨の ops.css）。画面の CSS の後に読む --}}
    @yield('styles')
    {{-- 部品の JS（共通の app.js と画面ごとの物）を全部の画面で先に読む（Alpine は読まれた直後に動き出すので、alpine:init の登録が先に要る） --}}
    <script src="{{ \App\Support\Assets::url('js/app.js') }}" defer></script>
    <script src="{{ \App\Support\Assets::url('js/menu-sort.js') }}" defer></script>
    <script src="{{ \App\Support\Assets::url('js/order.js') }}" defer></script>
    {{-- SortableJS はメニューの一覧でだけ読む（menuSort の init が使うので Alpine より前・ほかの画面に 45KB を足さない・D-59） --}}
    @if (request()->routeIs('kitchen.menu'))
        <script src="{{ \App\Support\Assets::url('js/vendor/sortablejs-1.15.7.min.js') }}" defer></script>
    @endif
    <script src="{{ \App\Support\Assets::url('js/vendor/alpinejs-csp-3.17.5.min.js') }}" defer></script>
</head>
<body>
    {{-- 線のアイコン（見本 icons.html・Lucide に倣う・24 の枠・線の太さは CSS の .ico で 1.75）。<svg class="ico"><use href="#i-…"/></svg> で使う --}}
    <svg class="sprite" width="0" height="0" aria-hidden="true" focusable="false">
        <defs>
            <symbol id="i-today" viewBox="0 0 24 24">
                <rect x="3" y="4" width="18" height="18" rx="2" />
                <path d="M16 2v4M8 2v4M3 10h18" />
                <path d="M8 14h3v3H8z" />
            </symbol>
            <symbol id="i-menu" viewBox="0 0 24 24">
                <path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2M7 2v20" />
                <path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3zm0 0v7" />
            </symbol>
            <symbol id="i-store" viewBox="0 0 24 24">
                <path d="M3 9l1.5-5h15L21 9" />
                <path d="M3 9h18v2a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0z" />
                <path d="M5 13v8h14v-8M10 21v-5h4v5" />
            </symbol>
            <symbol id="i-check" viewBox="0 0 24 24">
                <path d="M20 6L9 17l-5-5" />
            </symbol>
            <symbol id="i-truck" viewBox="0 0 24 24">
                <path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2" />
                <path d="M15 18H9" />
                <path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62l-3.48-4.35A1 1 0 0 0 17.52 8H14" />
                <circle cx="17" cy="18" r="2" />
                <circle cx="7" cy="18" r="2" />
            </symbol>
            <symbol id="i-camera" viewBox="0 0 24 24">
                <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z" />
                <circle cx="12" cy="13" r="3" />
            </symbol>
            <symbol id="i-info" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="10" />
                <path d="M12 16v-4M12 8h.01" />
            </symbol>
            <symbol id="i-chevron" viewBox="0 0 24 24">
                <path d="M9 18l6-6-6-6" />
            </symbol>
            <symbol id="i-back" viewBox="0 0 24 24">
                <path d="M15 18l-6-6 6-6" />
            </symbol>
            <symbol id="i-plus" viewBox="0 0 24 24">
                <path d="M12 5v14M5 12h14" />
            </symbol>
            <symbol id="i-alert" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="10" />
                <path d="M12 8v4M12 16h.01" />
            </symbol>
            <symbol id="i-phone" viewBox="0 0 24 24">
                <path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z" />
            </symbol>
            <symbol id="i-mail" viewBox="0 0 24 24">
                <rect x="2" y="4" width="20" height="16" rx="2" />
                <path d="M22 7l-10 6L2 7" />
            </symbol>
            <symbol id="i-clock" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="10" />
                <path d="M12 6v6l4 2" />
            </symbol>
            <symbol id="i-map" viewBox="0 0 24 24">
                <path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0z" />
                <circle cx="12" cy="10" r="3" />
            </symbol>
            <symbol id="i-pause" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="10" />
                <path d="M10 15V9M14 15V9" />
            </symbol>
            <symbol id="i-undo" viewBox="0 0 24 24">
                <path d="M3 7v6h6" />
                <path d="M21 17a9 9 0 0 0-15-6.7L3 13" />
            </symbol>
            <symbol id="i-minus" viewBox="0 0 24 24">
                <path d="M5 12h14" />
            </symbol>
            <symbol id="i-close" viewBox="0 0 24 24">
                <path d="M18 6L6 18M6 6l12 12" />
            </symbol>
            <symbol id="i-print" viewBox="0 0 24 24">
                <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
                <path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6" />
                <rect x="6" y="14" width="12" height="8" rx="1" />
            </symbol>
            <symbol id="i-qr" viewBox="0 0 24 24">
                <rect x="3" y="3" width="5" height="5" rx="1" />
                <rect x="16" y="3" width="5" height="5" rx="1" />
                <rect x="3" y="16" width="5" height="5" rx="1" />
                <path d="M21 16h-3a2 2 0 0 0-2 2v3M21 21v.01M12 7v3a2 2 0 0 1-2 2H7M3 12h.01M12 3h.01M12 16v.01M16 12h1M21 12v.01M12 21v-1" />
            </symbol>
            <symbol id="i-external" viewBox="0 0 24 24">
                <path d="M15 3h6v6M10 14L21 3" />
                <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6" />
            </symbol>
            <symbol id="i-logout" viewBox="0 0 24 24">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                <path d="M16 17l5-5-5-5M21 12H9" />
            </symbol>
            {{-- 並べ替えの取っ手（横線 3 本・iOS の表の並べ替えの形・D-60）。線の太さは CSS の .menu-grip__ico で 2px --}}
            <symbol id="i-grip" viewBox="0 0 24 24">
                <path d="M2 7h20M2 12h20M2 17h20" />
            </symbol>
        </defs>
    </svg>
    {{-- 画面の枠。運営者の骨（layouts.ops）は PC の枠（ops-shell）に替える --}}
    <div class="@yield('frame', 'screen')">
        @yield('body')
    </div>
</body>
</html>
