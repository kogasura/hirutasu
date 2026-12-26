<?php

declare(strict_types=1);

return [

    /*
    | レート制限（1 分あたりの回数・設計書 §6-5。登録と再設定は 1 時間あたり・§11-4、注文の作成は 10 分あたり）。名前は route の throttle:<名前> に書く。
    | 名前の定義（キーの作り方）は AppServiceProvider の boot。値は Atlas の policies.ts から写した。
    | トークンとメールのキーは Tokens::hash の HMAC にしてから数える（生の値を cache に置かない）。
    | メールは前後の空白を落として小文字にしてから HMAC にする。入力に無ければ空のメールとして数える。
    | 全部の名前を fail-closed にする: cache（database）に数えを書けないときは 503 で断る
    | （App\Http\Middleware\FailClosedThrottleRequests）。cache が書けないときは DB が落ちていて、
    | 通しても注文も写真も出せない。数えずに通すより、決済代行と DB を守るほうを取る。
    */
    'rate_limits' => [
        // QR トークンごと（menu・create）。現場の全員が同じ QR を使う。
        // 30 人が同じ 1 分に 5 回ずつ（150 回）の 8 倍にし、第三者の連打で全員が止まらないようにする。
        'guest_qr' => 1200,

        // 注文の作成（POST /g/{token}）の IP ごと。10 分に 60 回（メニューを見る GET は数えない）。
        // 同じ回線の現場で 30 人が、押し直しも含めて注文できる数にする。
        // 払わない注文（PENDING）は 10 分のあいだ品目の 1 日の上限に数える（D-65）ので、1 つの IP から大量に送り続けるのを止める。
        // 個数の多い注文を少ない回数で続けるのは防げない（D-108）。
        'order_create_ip' => 60,

        // 完了画面のトークン（注文 1 件）ごと（status・cancel）。
        // 決済から戻った後の自動の読み直し（2 秒おきに 1 分で 30 回）を下回らない天井。
        'guest_order' => 120,

        // ログインしていない要求の IP ごと。ログインした要求には掛けない（user で数える）。
        'anon_ip' => 300,

        // ログインした要求のユーザーごと。同じ回線（NAT の後ろ）の人どうしで上限を取り合わない。
        'user' => 600,

        // もとの写真（品目を見る画面）の配信の IP ごと。一覧の小さい写真は menu_thumb_ip で数える。
        // 写真の数えは anon_ip と別なので、写真を読んでも注文の上限を食わない。
        'menu_image_ip' => 600,

        // 一覧に出す小さい写真の配信の IP ごと。1 画面 50 品目を同じ 1 分に 60 人が開く（同じ回線の現場）分の天井。
        'menu_thumb_ip' => 3000,

        // 写真 1 枚（publicKey のハッシュ）ごと。写真を上げ直した直後に現場の 30 人が開く分の 2 倍。
        'menu_image_key' => 60,

        // 写真の配信の全体で 1 つ。DB から読む量の上限はこれで決まる（1 枚 1MB まで × 300 回＝300MB/分まで）。
        'menu_image_global' => 300,

        // ログイン（オーナー・運営者）のメールの HMAC と IP の組ごと。1 分に 5 回。
        'login' => 5,

        // ログイン（オーナー・運営者で 1 つ）の POST の IP ごと。ログイン済みかを見ない。1 分に 30 回。
        'login_ip' => 30,

        // 登録の IP ごと。1 時間に 10 回。
        'signup_ip' => 10,

        // 登録のメールの HMAC ごと。1 時間に 3 回。
        'signup_email' => 3,

        // 登録の全体で 1 つ。1 時間に 200 回。
        'signup_global' => 200,

        // パスワードの再設定のメールの HMAC ごと。1 時間に 3 回。
        'password_email' => 3,

        // パスワードの再設定の IP ごと。1 時間に 10 回。
        'password_ip' => 10,

        // 新しい端末の確認コードの POST（入れる・送り直す）の、待ちのアカウントごと。1 分に 10 回。
        // 待ちが無い要求は IP ごとに数える。1 つのコードで試せる数（login_code.max_tries）とは別の天井。
        'login_code' => 10,
    ],

    /*
    | 新しい端末で入るときだけ、ログインのメールに 6 桁の確認コードを送る（D-105・App\Services\Auth\LoginCodes）。
    | 店のオーナーと運営者の両方。コードが合った端末は「信じた端末」になり、次からはパスワードだけで入る。
    | enabled は切る口（メールが止まったとき・docs/ops/login-code.md）。env を読むのはここだけ。既定は入。
    | 切ると、今までどおりパスワードだけで入る（信じた端末の行と cookie は残る）。
    */
    'login_code' => [
        'enabled' => (bool) env('LOGIN_CODE_ENABLED', true),

        // 待ち（コード）の期限。送り直しでもログインし直しでも延ばさない（30 分）
        'ttl_seconds' => 1800,

        // 1 つのコードで試せる数
        'max_tries' => 5,

        // 送り直しの間（秒）
        'resend_seconds' => 60,

        // アカウントごとに 1 時間に送れる数（最初の 1 通も数える）
        'sends_per_hour' => 5,

        // アカウントごとに 1 日にまちがえてよい数。届いたら、その日は送らず、比べない
        'fails_per_day' => 20,

        // 信じた端末の期限（最後に使ってからの日数）
        'device_days' => 365,

        // アカウントごとの信じた端末の数。超えたら最後に使ったのが古い物から消す
        'max_devices' => 10,
    ],

    /*
    | PII（オーナーの氏名と電話）の暗号と、トークンのハッシュの鍵。
    | どちらも base64 の 32 byte。APP_KEY とも、互いとも別の値にする。
    | 鍵は App\Support\Crypto\PiiKeys が確かめる。
    */
    'pii' => [
        'encryption_key' => env('PII_ENCRYPTION_KEY'),
        'index_key' => env('PII_INDEX_KEY'),
    ],

    /*
    | 同意の文の版（設計書 §6-2 K-1）。登録の画面の同意のチェックで記録する（kitchen_signups.consent_version・20 字まで）。
    | 文（/kitchen/terms）を変えたら版を替える。注文者の承諾の文の版も、ここに置く。
    */
    'consent' => [
        'kitchen_version' => '2026-12-trial',

        // 注文者のメニューの承諾の文（電子の通知への承諾・設計書 §6-3 G-2・D-29）。orders.notice_consent_version（20 字まで）。
        // 今はメニューに文を出していない（D-76）ので、「文なし」の版を記録する。文を出し直したら版を替える。
        'guest_notice_version' => '2026-12-16-none',
    ],

    /*
    | お店が自分で登録する入口（/kitchen/signup。トップには出さない・D-102）を開くか（D-101）。
    | 初めは運営がお店を招待して作るので閉じる（false）。閉じている間、登録の画面と POST と「メールを送りました」は 404。
    | 招待の流れ（/kitchen/welcome）は、どちらでも動く。開けるときは true にする。
    */
    'kitchen_self_signup' => false,

    /*
    | 公開の後なら true、公開の前なら false（設計書 §9-10）。
    | 生の値のまま持つ（未設定は null）。本番の起動で bool かを確かめる。
    */
    'launched' => env('HIRUTASU_LAUNCHED'),

    /*
    | 運用アラートの宛先（App\Support\Alert）と、店の登録の知らせの宛先（設計書 §12-2）。
    | 2 つは分ける。本番の起動でメールの形かを確かめる。
    */
    'alert_email' => env('ALERT_EMAIL'),
    'operator_notify_email' => env('OPERATOR_NOTIFY_EMAIL'),

    /*
    | 払われずに期限切れになった注文が続いたときの、運営への知らせ（App\Services\Order\OrderSweeper）。
    | 同じ現場 × 店で、直近 window_minutes 分に count 件以上になったら 1 通送る。次の 1 通まで window_minutes 分あける。
    */
    'unpaid_alert' => [
        'count' => 10,
        'window_minutes' => 60,
    ],

    /*
    | 心拍を見る定期実行の名前と、古いとみなす線（分）。/health が見る（設計書 §9-6）。
    | 後でコマンドを作ったら足す: retention 1560（26 時間）。
    | 今はコマンドが無いので入れない（入れると、心拍が無くて /health が 503 になる）。
    | 締め（cutoff）と代金の確定（capture）は毎分回るので 10 分。
    */
    'heartbeats' => [
        'queue-work' => 5,
        'order-sweep' => 5,
        'cutoff' => 10,
        'capture' => 10,
    ],

    /*
    | 動いているコードの版（コミットの短い id）。/health が返す。
    | デプロイの成果物が REVISION のファイルを持つ。無ければ null。
    */
    'revision' => (static function (): ?string {
        $path = base_path('REVISION');
        $contents = is_file($path) ? file_get_contents($path) : false;
        $revision = is_string($contents) ? trim($contents) : '';

        return $revision === '' ? null : $revision;
    })(),

];
