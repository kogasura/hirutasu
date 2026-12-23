{{--
  プライバシー（/privacy・設計書 §6-3 G-7・§9-10・見本 ref/guest-mockup の l3）。
  トライアル（launched が true でない）の間は、屋号と連絡先のメールだけを出し、氏名と住所は「お求めに応じて遅滞なく回答します」（D-32・U-83）。
  販売を始めた後は、今の売り手の版の氏名を足す。文は仮（外国の会社の措置と安全管理の措置の文も含め、M6 の前に専門家の答えで直す）。
  売り手の版が無いときは、屋号は定数（$tradeName）で、メールの文を出さない。
  「外国の会社」の措置の段落と「安全管理の措置」の節（個人情報保護法 32 条・28 条・M3 の計画 A-21）は、
  見本 l3 の〔 〕の段落を埋めた物（L-6・U-67）。法の文なので ⓘ に入れず地の字で出す。
--}}
@extends('layouts.guest')

@section('title', 'プライバシー')
@section('heading', 'プライバシー')

@section('content')
    <div class="g-doc">
        <h2>事業者</h2>
        @if ($launched && $seller !== null && $seller->legal_name !== null)
            <p>{{ $tradeName }}（{{ $seller->legal_name }}）。住所はお求めに応じて遅滞なく回答します。</p>
        @else
            <p>{{ $tradeName }}。事業者の氏名と住所は、お求めに応じて遅滞なく回答します。</p>
        @endif
        @if ($seller !== null)
            <p>連絡先は {{ $seller->email }} です。</p>
        @endif

        <h2>いただく情報と使い道</h2>
        <table class="g-table g-table--stack">
            <tbody>
                <tr>
                    <th scope="row">注文の中身（品目・数・お弁当の日）</th>
                    <td>作る・届ける・返金する・記録を残すため</td>
                </tr>
                <tr>
                    <th scope="row">メールアドレス（決済の画面で入れた物）</th>
                    <td>受取番号と注文の中身をお知らせするため</td>
                </tr>
                <tr>
                    <th scope="row">この端末に残す注文の手がかり</th>
                    <td>受取番号の画面を開き直すため。この端末の中だけに残します</td>
                </tr>
            </tbody>
        </table>

        <h2>お支払い</h2>
        <p>決済のとき Stripe の画面でメールとカードの情報を入れていただき、Stripe と運営の Stripe アカウントに残ります。ひるたすはカードの情報を受け取りません。メールアドレスは、注文のお知らせを送るためだけに受け取り、注文の記録には残しません。</p>

        <h2>外国の会社</h2>
        <table class="g-table">
            <thead>
                <tr>
                    <th scope="col">会社</th>
                    <th scope="col" class="nw">国</th>
                    <th scope="col">預けるもの</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Stripe</td>
                    <td class="nw">米国</td>
                    <td>お支払いの情報</td>
                </tr>
                <tr>
                    <td>Resend</td>
                    <td class="nw">米国</td>
                    <td>お店への注文の知らせと、ご注文の方へのお知らせ（メールアドレス・注文の中身・注文の画面のリンク）</td>
                </tr>
            </tbody>
        </table>
        <p>Stripe と Resend とは、個人情報の扱いの取り決めを結び、日本の法と同じ水準の扱いを続けるよう求めています。取り決めが守られているかと、米国の制度で妨げが無いかを、年に 1 回確かめます。米国には、国の全体にかかる個人情報の法律はありません（州ごとの法律があります）。取り決めの中身は、お求めに応じてお知らせします。</p>

        <h2>残す期間</h2>
        <table class="g-table">
            <tbody>
                <tr>
                    <td>受取番号の画面</td>
                    <td class="r">お弁当の日から 200 日</td>
                </tr>
                <tr>
                    <td>メールアドレス</td>
                    <td>ひるたすでは、お知らせを送り終えるまで（送れなかったときは 31 日まで）</td>
                </tr>
                <tr>
                    <td>注文の記録</td>
                    <td class="r">8 年目の 4/1 まで</td>
                </tr>
            </tbody>
        </table>

        <h2>安全管理の措置</h2>
        <ul>
            <li>個人情報を扱う人を決め、漏れたときの報告と対応の手順を決めています。</li>
            <li>扱う人に、知った個人情報の秘密を守らせています。</li>
            <li>個人情報を扱う端末は、盗まれたり、ほかの人に見られたりしないようにしています。</li>
            <li>通信は暗号にし、管理の画面はログインした人だけが開けます。お店の方の氏名と電話番号は暗号にして残します。</li>
            <li>米国の会社に預けるので、米国の個人情報の制度を確かめたうえで、上の措置をとっています。</li>
        </ul>

        <h2>そのほか</h2>
        <ul>
            <li>外部の解析や広告のタグは置いていません。</li>
            <li>振込で返金したときに伺った口座は、返し終えたら消します。</li>
            <li>事業を引き継ぐときは、この方針の範囲で個人情報を引き継ぎます。</li>
            @if ($seller !== null)
                <li>開示・訂正・利用の停止のお求めと苦情は、上のメールへ。</li>
            @endif
        </ul>
    </div>
    <footer class="g-foot">
        <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
        <p>ひるたす</p>
    </footer>
@endsection
