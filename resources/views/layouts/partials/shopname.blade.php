{{--
    appbar の右上の添え字（@section('shopname')）。layouts.guest の 2 つの appbar から読む。
    弁当屋がログインしている画面（auth('kitchen') と route の kitchen.*）では、店の名前を押すと小さな面が開き、中に「ログアウト」（POST・CSRF）を出す。
    開き方は details と summary（JS が無くても開ける）。外を押したら閉じる・Esc で閉じて summary へフォーカスを戻すのは app.js の accountMenu。
    ほか（ログインの前・現場の注文者・エラー・運営）は今までどおり字だけ。
    添え字が店の名前でない画面（品目の写真は品目の名前）は @section('shopname_plain') を置き、字だけにする。
--}}
@if (auth('kitchen')->check() && request()->routeIs('kitchen.*') && !\Illuminate\Support\Facades\View::hasSection('shopname_plain'))
    <details class="account" x-data="accountMenu" x-on:click.outside="close" x-on:keydown.escape="escape">
        <summary class="account__name"><span class="shopname">@yield('shopname')</span><span class="sr">（メニュー）</span><svg class="ico ico--sm" aria-hidden="true">
                <use href="#i-chevron" />
            </svg></summary>
        <div class="account__box">
            <x-action-form :action="route('kitchen.logout')" submit="ログアウト" variant="outline" />
        </div>
    </details>
@else
    <span class="shopname">@yield('shopname')</span>
@endif
