{{--
  特定商取引法に基づく表記（/legal・設計書 §6-3 G-7・§9-10・見本 ref/guest-mockup の l1・l2）。
  トライアル（launched が true でない）の間は「試験中のため、販売はしていません」だけ。氏名・住所・電話を出さない（D-32）。
  販売を始めた後は、今の売り手の版（$seller）から組む。文は仮（M6 の前に専門家の答えで直す）。
--}}
@extends('layouts.guest')

@section('title', '特定商取引法に基づく表記')
@section('heading', '特定商取引法に基づく表記')

@section('content')
    <div class="g-doc">
        @if (!$launched)
            <p>試験中のため、販売はしていません。</p>
        @else
            <table class="g-table g-table--stack">
                <tbody>
                    @if ($seller !== null)
                        <tr>
                            <th scope="row">販売業者</th>
                            <td>{{ $seller->legal_name !== null ? $seller->legal_name . '（屋号 ' . $seller->trade_name . '）' : $seller->trade_name }}</td>
                        </tr>
                        @if ($seller->supervisor_name !== null)
                            <tr>
                                <th scope="row">運営統括責任者</th>
                                <td>{{ $seller->supervisor_name }}</td>
                            </tr>
                        @endif
                        <tr>
                            <th scope="row">住所・電話</th>
                            @if ($seller->showsNoticeAddress())
                                <td>{{ $seller->notice_address }}<br><span class="num">{{ $seller->notice_phone }}</span></td>
                            @else
                                <td>請求があったら遅滞なく開示します</td>
                            @endif
                        </tr>
                        <tr>
                            <th scope="row">メール</th>
                            <td>{{ $seller->email }}</td>
                        </tr>
                    @endif
                    <tr>
                        <th scope="row">販売価格</th>
                        <td>メニューの画面に、品目ごとに税込で出します</td>
                    </tr>
                    <tr>
                        <th scope="row">送料</th>
                        <td>商品の価格に含みます（別にいただく費用はありません）</td>
                    </tr>
                    <tr>
                        <th scope="row">支払の方法と時期</th>
                        <td>カード（Apple Pay・Google Pay を含む）。ご注文のときにカードの利用枠を確保し、受付の締切の後に代金を確定します</td>
                    </tr>
                    <tr>
                        <th scope="row">お届け</th>
                        <td>お弁当の日の午前中に、QR を貼った現場へ。調理とお届けはメニューの画面に出した店がします</td>
                    </tr>
                    <tr>
                        <th scope="row">申込みの期間</th>
                        <td>お弁当の日ごとの受付終了まで（メニューの画面に出します）</td>
                    </tr>
                    <tr>
                        <th scope="row">数量の範囲</th>
                        <td>1 品目 1〜99 食・1 回 20 種類まで</td>
                    </tr>
                </tbody>
            </table>
            <h2>取消と返品</h2>
            <p>お弁当は、お届けの後の返品をお受けしていません。</p>
            <p>取消は、お弁当の日ごとの取消の期限まで、受取番号の画面からできます。代金はいただきません。期限の後は取り消せません。</p>
            <p>届かなかったとき・品目が違ったとき・数が足りなかったとき・著しく傷んでいたときは、その注文の代金の全額を返金します。お手数ですが、受取番号を添えて{{ $seller !== null ? '上のメールへ' : '' }}ご連絡をお願いします。</p>
        @endif
    </div>
    <footer class="g-foot">
        <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
        <p>ひるたす</p>
    </footer>
@endsection
