# 本番の env の台帳（設計書 §9-12）

- 置き場: サーバーの `~/web/hirutasu/.env`。書くのはユーザーだけ（SSH）。権限 600。リポジトリに入れない。
- ここには値そのものを書かない。書くのは「値の形」だけ。
- ★ は起動の確かめ（`app/Support/ProductionEnvCheck.php`）で止まるキー。欠けたり違ったりすると、画面も artisan も止まる（`up`・`down`・`config:cache` などの立て直しのコマンドは動く）。
- ここに無いキーは決めていない。書かなければ `config/*.php` の既定で動く。`DB_URL` は使わない（`db:show` が URL を出すため）。
- お店が自分で登録する入口の開け閉め（`hirutasu.kitchen_self_signup`）は env でなく `config/hirutasu.php` の値。開けるのはコードの PR（設計書 §11-4・D-101）。

## 確かめ方の決まり

```sh
cd ~/web/hirutasu
PHP=/usr/local/php/8.5/bin/php

# .env を直したら、必ずやり直す（キャッシュが古い値を持ち続ける）
$PHP artisan config:cache

# 起動の確かめをまとめて見る。止まれば、足りないキーの名前と理由が出る（値は出ない）
$PHP artisan migrate:status
```

- 秘密のキーは「書いてあるか」だけを見る: `grep -cE '^キー=.+' .env`（`1` なら書いてある）。
- 秘密でないキーは値を見てよい: `$PHP artisan config:show session` など。
- **出さない**: `cat .env`・`env`・`php -i`・`config:show app`・`config:show hirutasu`・`config:show database`・`config:show services`・`config:show mail`。秘密が丸ごと出る。

## アプリ

| キー | 意味 | 本番の値の形 | 無い・違うと | 確かめ方 |
|---|---|---|---|---|
| `APP_ENV` | 本番かどうか | `production` | 違うと起動の確かめそのものが動かない。DB を消すコマンドも止まらない | `$PHP artisan about --only=environment` |
| `APP_DEBUG` ★ | エラーの詳しい画面 | `false` | `true` だと止まる | 同上 |
| `APP_KEY` ★（秘密） | セッションと cookie の暗号・QR のトークンの暗号文（`site_qrs.token_encrypted`・D-86） | `base64:` ＋ 32 byte の base64 | 空だと止まる。替えると全員のログインが切れ、前に出した QR の札が開けなくなる（QR は読める。出し直すと開ける） | `grep -cE '^APP_KEY=base64:.+' .env` |
| `APP_URL` ★ | 正のドメイン。決済の戻り先・メールのリンク・QR の URL・受ける Host | `https://` で始まる本番のドメイン（末尾の `/` なし） | `https://` でないと止まる。違うドメインだと画面が開かない（Host が合わない要求を断る） | `$PHP artisan config:show app.url` |
| `APP_NAME` | メールの差出人の名前・キャッシュの前置き | `hirutasu` | 既定の `Laravel` になる | `$PHP artisan config:show app.name` |
| `APP_MAINTENANCE_DRIVER` | `artisan down` の印の置き場 | 書かない（既定の `file`） | — | `$PHP artisan config:show app.maintenance.driver` |
| `HIRUTASU_LAUNCHED` ★ | 公開の前か後か（§9-10） | 公開の前は `false`・公開の後は `true`（引用符なし） | 無い・`true`/`false` 以外だと止まる | `$PHP artisan config:show hirutasu.launched` |
| `LOGIN_CODE_ENABLED` | 新しい端末の確認コード（D-105）の切る口 | 書かない（既定は入）。メールが止まった時だけ `false`（`docs/ops/login-code.md`） | `false` だと、新しい端末でもパスワードだけで入る | `$PHP artisan config:show hirutasu.login_code.enabled` |

## PII の鍵

| キー | 意味 | 本番の値の形 | 無い・違うと | 確かめ方 |
|---|---|---|---|---|
| `PII_ENCRYPTION_KEY` ★（秘密） | オーナーの氏名と電話の暗号 | 32 byte の base64（`base64:` を付けない） | 空・base64 でない・32 byte でない・下と同じ、のどれでも止まる。失うと暗号にした PII が戻せない | 起動の確かめ（`migrate:status`） |
| `PII_INDEX_KEY` ★（秘密） | トークンのハッシュ（QR・完了画面・写真・登録のリンク・信じた端末の cookie） | 32 byte の base64（上と別の値） | 上と同じ。失うと発行した QR が全部効かなくなり、信じた端末も全部効かなくなる（次のログインで確認コードを聞く） | 同上 |

## DB

| キー | 意味 | 本番の値の形 | 無い・違うと | 確かめ方 |
|---|---|---|---|---|
| `DB_CONNECTION` | DB の種類 | `mysql` | 既定の `sqlite` になり、つながらない | `$PHP artisan db:show`（パスワードは出ない） |
| `DB_HOST` / `DB_PORT` | DB の場所 | ロリポップの管理画面の DB の画面に出るホスト名・`3306` | つながらない | 同上 |
| `DB_DATABASE` | DB の名前 | 管理画面の DB の名前（`-` が入る） | つながらない | 同上 |
| `DB_USERNAME` | DB のユーザー | 管理画面の DB のユーザー名 | つながらない | 同上 |
| `DB_PASSWORD`（秘密） | DB のパスワード | 管理画面で決めた物 | つながらない | 同上 |

## セッション

| キー | 意味 | 本番の値の形 | 無い・違うと | 確かめ方 |
|---|---|---|---|---|
| `SESSION_DRIVER` ★ | セッションの置き場 | `database` | 違うと止まる | `$PHP artisan config:show session` |
| `SESSION_SECURE_COOKIE` ★ | cookie を https だけで送る | `true` | 無い・`true` 以外だと止まる | 同上 |
| `SESSION_COOKIE` ★ | cookie の名前 | `__Host-hirutasu_session` | 違うと止まる | 同上 |
| `SESSION_DOMAIN` ★ | cookie の Domain | 書かない（空） | 値があると止まる（`__Host-` は Domain を付けられない） | 同上 |
| `SESSION_PATH` ★ | cookie の Path | 書かない（既定の `/`） | `/` 以外だと止まる | 同上 |
| `SESSION_HTTP_ONLY` ★ | JS から cookie を読ませない | 書かない（既定の `true`） | `true` 以外だと止まる | 同上 |
| `SESSION_SAME_SITE` ★ | cookie の SameSite | 書かない（既定の `lax`） | `lax` 以外だと止まる | 同上 |
| `SESSION_ENCRYPT` ★ | セッションの中身を暗号にする（URL のトークンとメールを sessions の表に生で残さない） | 書かない（既定の `true`） | `true` 以外だと止まる。切り替えると今のログインは切れる | 同上 |

## キャッシュ・キュー・ログ

| キー | 意味 | 本番の値の形 | 無い・違うと | 確かめ方 |
|---|---|---|---|---|
| `CACHE_STORE` ★ | キャッシュとロックの置き場 | `database` | 違うと止まる | `$PHP artisan about --only=drivers` |
| `QUEUE_CONNECTION` ★ | キューの置き場 | `database` | 違うと止まる | 同上 |
| `LOG_CHANNEL` ★ | ログの書き方 | `daily` | 違うと止まる | 同上 |
| `LOG_DAILY_DAYS` ★ | ログを残す日数（§10-5） | 書かない（既定の `14`） | `14` 以外だと止まる | `$PHP artisan config:show logging.channels.daily.max_files` |

## メール

| キー | 意味 | 本番の値の形 | 無い・違うと | 確かめ方 |
|---|---|---|---|---|
| `MAIL_MAILER` ★ | メールの送り方 | `resend` | 違うと止まる | `$PHP artisan config:show mail.default` |
| `RESEND_API_KEY` ★（秘密） | Resend の送信のキー | `re_` で始まる | 空だと止まる。違う値だとメールが送れない | `grep -cE '^RESEND_API_KEY=re_.+' .env` |
| `MAIL_FROM_ADDRESS` ★ | 差出人 | Resend で確かめたドメインのアドレス | メールの形でない・例の住所（`example.com` など）だと止まる | `$PHP artisan config:show mail.from.address` |
| `ALERT_EMAIL` ★ | 運用アラートの宛先 | 運営のアドレス | 同上 | `grep -cE '^ALERT_EMAIL=.+@.+' .env` |
| `OPERATOR_NOTIFY_EMAIL` ★ | 店の登録の知らせの宛先と、発注の知らせの BCC（アラートと別） | 運営のアドレス | 同上 | `grep -cE '^OPERATOR_NOTIFY_EMAIL=.+@.+' .env` |

## Stripe

- 公開の前（`HIRUTASU_LAUNCHED=false`）は、3 つとも空でも起動する（鍵を書く前のデプロイも通る）。1 つでも空の間は注文を受けず、Webhook は 503 を返す。作り方と書き方は `docs/ops/stripe.md`。値を書いたら、その値の形を起動の確かめで見る。
- 公開の後（`true`）は 3 つとも必須（★）。
- 公開の後の鍵は live の鍵（制限付きの `rk_live_` か、TACT から渡された制限なしの `sk_live_`・D-48）。公開の前は test の鍵（`rk_test_` か `sk_test_`）だけを受ける（test の鍵は本物のお金を動かせない・設計書 D-48）。公開の前の本番で live の鍵、公開の後で test の鍵も止まる（設計書 §9-8）。
- Stripe の API の版は env に持たない。入れた stripe-php の版に決まった値を使う。
- `/ops/payments`（決済の準備状況）は `config:cache` の後の値を出す。`.env` を直したら `config:cache` をやり直す。

| キー | 意味 | 本番の値の形 | 無い・違うと | 確かめ方 |
|---|---|---|---|---|
| `STRIPE_SECRET` ★（秘密） | 運営の Stripe の鍵（制限付きなら Checkout Sessions・Refunds・Payment Intents の書き込み・D-48・D-116） | 公開の前は `rk_test_` か `sk_test_`・公開の後は `rk_live_` か `sk_live_` で始まる | 公開の前: 空なら注文を受けない（メニューに「ただいま受け付けていません」）。形が違うと止まる。公開の後: 空・形が違うと止まる | `grep -oE '^STRIPE_SECRET=[rs]k_[a-z]+_' .env`（頭だけ出る） |
| `STRIPE_WEBHOOK_SECRET` ★（秘密） | Webhook の署名の秘密 | `whsec_` で始まる | 公開の前: 空なら注文を受けない（メニューに「ただいま受け付けていません」）。Webhook が 503 になり、支払いが注文に届かない。形が違うと止まる。公開の後: 空・形が違うと止まる | `grep -cE '^STRIPE_WEBHOOK_SECRET=whsec_.+' .env` |
| `STRIPE_ACCOUNT_ID` ★ | 運営の Stripe のアカウント。注文に写し、返金の前に今のアカウントと比べる | `acct_` で始まる | 公開の前: 空なら注文を受けない（メニューに「ただいま受け付けていません」）。形が違うと止まる。公開の後: 空・形が違うと止まる | `grep -oE '^STRIPE_ACCOUNT_ID=acct_' .env`（頭だけ出る） |

## 鍵の作り方と控え

- PII の鍵は、サーバーで次を **2 回** 叩き、出た別々の値を `PII_ENCRYPTION_KEY` と `PII_INDEX_KEY` に 1 つずつ入れる。

  ```sh
  /usr/local/php/8.5/bin/php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
  ```

- `APP_KEY` は次の値を入れる（`base64:` が付く。PII の鍵とは別の値）。

  ```sh
  /usr/local/php/8.5/bin/php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
  ```

- 鍵は作った日にパスワードマネージャへ控える（Q-34）。チャット・メール・ファイルに書かない。
- 事業譲渡のときは、PII の 2 つの鍵と `APP_KEY` をパスワードマネージャの共有で譲り先へ渡し、Stripe は譲り先の新しいアカウントに替える（§9-8・D-27）。
