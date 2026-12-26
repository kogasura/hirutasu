# Stripe の用意と通しの試験（M3 PR-15）

テストの鍵で、公開の前の本番（`HIRUTASU_LAUNCHED=false`）を端から端まで通す手順。決まり事は設計書 §9-8・§12-1、計画は `docs/plan/m3.md`。

- Stripe のダッシュボードでの作業と `.env` への書き込みは、ユーザーがする（外に作る操作・本番の `.env`）。
- 鍵・秘密の値をチャット・メール・ファイルに書かない。控えはパスワードマネージャ。
- ダッシュボードの欄の名前は、2026-12-01 に Stripe の文書で見た物。画面と違えば、画面に合わせる。

## 1. ダッシュボードですること（テストの環境）

ダッシュボードをテストの環境（テストのモードかサンドボックス）に切り替えてから作る。下の 1-1〜1-3 は同じ環境で作る。

### 1-1. 制限付きキー（`rk_test_`）

TACT から `sk_test_`（制限なしの test の鍵）を受け取った場合は、そのまま使える（公開の前だけ・設計書 D-48）。この節の制限付きキーは作らなくてよい。公開の後も、TACT から渡された live の鍵（`sk_live_`）をそのまま使える（D-48）。

「開発者 → API キー → 制限付きキーを作成」。権限は「権限なし」から始め、下の 3 つだけを「書き込み」にする。

| コードが呼ぶ API（`app/Support/Stripe/StripePhpGateway.php`） | 要る権限 |
|---|---|
| `checkout.sessions.create`・`expire`・`retrieve` | Checkout Sessions: 書き込み |
| `refunds.create` | Refunds: 書き込み |
| `paymentIntents.capture`・`cancel`・`retrieve`（仮押さえの確定・解除・引き直し・D-116） | Payment Intents: 書き込み |

- Webhook の署名の確かめは API を呼ばない（権限は要らない）。
- 今の本番の鍵が制限付きかは未確認。制限付きなら、D-116 を出す前に Payment Intents の書き込みを足す（無いと支払いの届いた注文を受けられない）。
- この 3 つで足りるかは未確認（`retrieve` は `latest_charge` も広げて引く）。足りなければ、Stripe は足りない権限の名前を返事に出す（「開発者 → ログ」で見える）。そのときは、その権限だけを足す。
- 公開の前は live の鍵（`rk_live_`・`sk_live_`）を書かない（起動の確かめで止まる・env.md）。

### 1-2. アカウントの id（`acct_…`）

「設定 → ビジネス → アカウントの詳細」か、左上のアカウント名を押すと出る（場所は未確認）。1-1 の鍵を作った所の id を書く。サンドボックスで作ったときは、サンドボックスの id にする（本番のアカウントの id と違う・未確認）。

### 1-3. Webhook の口

「開発者 → Webhook（イベントの送信先）」で口を足す。

| 項目 | 値 |
|---|---|
| URL | `https://hirutasu.web7.tokyo/stripe/webhook`（`routes/public/stripe-webhook.php`） |
| API の版 | `2026-11-18.endive`（`composer.lock` の `stripe/stripe-php` v23.1.0 に固定された値・A-11） |
| 受けるイベント | 下の 7 つ |

`checkout.session.completed`・`checkout.session.async_payment_succeeded`・`checkout.session.expired`・`refund.created`・`refund.updated`・`refund.failed`・`charge.refunded`（`app/Services/Order/StripeEventHandler.php`）。

- 作った口の「署名シークレット」（`whsec_…`）を表示して控える。
- stripe-php を上げたら、版の値も変わる。口の版も合わせて直す。
- ダッシュボードでこの版を選べるかは未確認。選べなければ、選べた版を記録する（設計書 §19 に書く）。

### 1-4. 顧客へのメール（Stripe の領収書）

「設定 → ビジネス → 顧客へのメール → 決済」の「成功した決済」を切る（§9-8・U-64）。

- テストの支払いでは、Stripe は領収書のメールを自動で送らない（Stripe の文書 https://docs.stripe.com/receipts ）。だからテストでは切ったかを確かめられない。公開の前に live の側で切る。
- コードは `receipt_email` を渡さない（渡すと、切っても live で送られる）。
- 同じ欄の「返金」をどうするかは決めていない（未決）。

### 1-5. 明細の表記

「設定 → ビジネス → 公開情報」の明細書表記（場所は未確認）。頭はサービス名、カナは「ヒルタス」（§9-8・D-27）。コードは表記を渡さない（設定だけで決まる）。テストの環境と live で別の設定かは未確認。

Stripe に特商法の表記とプライバシーの URL を出すときは、`https://hirutasu.web7.tokyo/legal` と `https://hirutasu.web7.tokyo/privacy` を書く（`routes/public/guest-legal.php`・設計書 §13-2）。前の `/g/legal`・`/g/privacy` は 301 で移るだけなので書かない。Stripe にはまだ出していない（2026-12-01・ユーザーの答え）。出す欄の名前と場所は未確認。

## 2. サーバーの `.env` に 3 つを書く

ユーザーが SSH（`ssh lolipop-yuuki`）で叩く。値は `read -rs` で打つ（画面と履歴に出ない）。**枠を 1 つずつ貼り、終わってから次の枠を貼る**（まとめて貼ると、値を聞く所に次の行が入る）。

**1. 前の行を消す**

```sh
cd ~/web/hirutasu && sed -i '/^STRIPE_SECRET=/d;/^STRIPE_WEBHOOK_SECRET=/d;/^STRIPE_ACCOUNT_ID=/d' .env && { [ -z "$(tail -c1 .env)" ] || echo >> .env; } && echo ok
```

**2. 3 つの値を打つ**（1 行で、3 回聞かれる）

```sh
cd ~/web/hirutasu && umask 077 && read -rsp 'STRIPE_SECRET: ' A && echo && read -rsp 'STRIPE_WEBHOOK_SECRET: ' B && echo && read -rsp 'STRIPE_ACCOUNT_ID: ' C && echo && printf 'STRIPE_SECRET=%s\nSTRIPE_WEBHOOK_SECRET=%s\nSTRIPE_ACCOUNT_ID=%s\n' "$A" "$B" "$C" >> .env && echo ok; unset A B C
```

**3. 形を確かめ、合うときだけ設定のキャッシュを作り直す**（値は出ない。形が違えば作り直さないので、本番は前の設定のまま動く）

```sh
cd ~/web/hirutasu && PHP=/usr/local/php/8.5/bin/php && stat -c %a .env && if grep -qE '^STRIPE_SECRET=(rk_test_|sk_test_)[^[:space:]]+$' .env && grep -qE '^STRIPE_WEBHOOK_SECRET=whsec_[^[:space:]]+$' .env && grep -qE '^STRIPE_ACCOUNT_ID=acct_[^[:space:]]+$' .env; then $PHP artisan config:cache && $PHP artisan migrate:status > /dev/null && echo ok || echo '形は合うが、設定の作り直しか起動の確かめが落ちた。出た理由を見る'; else echo '形が違う。config:cache はしていない。1 からやり直す'; fi
```

- 1 行目に `600` が出て、最後に `ok` が出れば済み。
- 「形が違う」と出たら、そのまま置かずに必ず 1 からやり直す。次のデプロイは今の `.env` で `config:cache` を作り直すので、形の違う値が残っているとデプロイが止まり、メンテナンスのままになる。
- 形の違う値のまま `config:cache` を作ると、起動の確かめで画面も artisan も止まる（env.md の Stripe）。3 の確かめはそれを防ぐ。
- 運営者の画面 `/ops/payments` で、3 つが「あり」になれば済み。
- キューのジョブ（返金の依頼）は、次の 1 分の `queue:work` から新しい値で動く（`--max-time=50`・`routes/console.php`）。

## 3. 手元で試す（`stripe listen`）

- Stripe CLI が手元にあるかは未確認。
- `php artisan serve` を動かし、`stripe listen --forward-to http://127.0.0.1:8000/stripe/webhook` で受ける（ユーザーが自分の端末で叩く。出力に `whsec_…` が出るので、チャットに貼らない）。手元の `.env` に 3 つとも書く（3 つがそろわないと Webhook は 503）。出た `whsec_…` を `STRIPE_WEBHOOK_SECRET` に書く。
- 手元と本番が同じテストのアカウントを使ってよい。冪等キーと metadata の `env` で分けており、相手の環境の通知は 200 で何もしない（A-19・A-20）。
- `stripe listen` が送る通知の API の版は未確認。

## 4. 本番での通しの試験

どれも `HIRUTASU_LAUNCHED=false` のまま。始める前に、ユーザーの承認を得る。結果は数と出力で書く（U-84 は設計書 §19、C-8 は `docs/ops/server-check.md`）。

テストのカード（Stripe の文書 https://docs.stripe.com/testing ）:
- 通る: `4242 4242 4242 4242`。期限は先の日付、セキュリティコードは任意の 3 桁。
- 3D セキュアが要る: `4000 0027 6000 3184`（いつも認証が要る）・`4000 0000 0000 3220`（3DS が必須）。

| # | すること | 見る所 |
|---|---|---|
| 0 | 前提 | `/ops/payments` で 3 つが「あり」。今の `sellers` の版がある（無いと `/g/{token}` は一律 404・A-3。版を足すのは承認の後） |
| 1 | 試験の店（登録のメールは運営のアドレス）を作って「お店を始める」。運営者の画面で現場を作り、店を割り当てて QR を出す | `/g/{token}` にメニューが出る |
| 2 | 注文 → `4242…` で払う → 完了画面 | 受取番号が出る。承諾の通知と領収書の代わりに「試験の注文です（お金は動いていません）」（A-7）。Webhook の口の配信の欄で応答が 200（C-8。403 などは WAF を疑う） |
| 3 | 運営者の領収書 `/ops/orders/<注文の id>/receipt` を開く | 代金の確定の前は 404、後は「試験の注文」の印つきで開く（O-22・D-116）。注文の id は Stripe の決済画面（Checkout Session）の `client_reference_id`・metadata の `order_id`（見え方は未確認） |
| 4 | 締切（前日 12:00 JST）の前の日の注文を、完了画面から取り消す | 「取り消しました。代金はいただきません。」。Stripe の支払いがキャンセルになる（解除の依頼は最大 1 分遅れる・A-14）。返金は作られない |
| 5 | 注文して決済画面を開き、払わずに 11 分待つ | 注文が期限切れ（S-2）。Stripe の決済画面が閉じている |
| 6 | 注文して決済画面を開き、運営者が店を止めてから `4242…` で払う | 注文が取消になり、仮押さえが自動で解ける（Q-20）。済んだら店を再開する |
| 7 | 注文して `4000 0027 6000 3184` で払い、3D セキュアの画面のまま 11 分待つ。その後に認証を済ませる | 「開発者 → ログ」の `checkout/sessions/…/expire` の返事（U-84）・支払いが通ったか・注文の状態（後で払われたら PAID か自動の解除・§6-5） |
| 8 | 同じ回線（1 つの Wi-Fi）から `/g/{token}` を続けて何度も開く | 429 にならない（A-12・`anon_ip` は 1 つの IP で 300/分）。サーバーが見る IP が人ごとか（前段で 1 つにまとまらないか）は未確認 |

仮押さえ → 確定 → 解除の通し（D-116）は `docs/plan/auth-capture.md` §4。

## 5. ダッシュボードで手で扱うとき

先に、支払いが仮押さえ中か確定済みかを見る（D-116）。

### 5-1. 仮押さえ中（未確定）

- 代金をいただかないなら、返金でなく **キャンセル** する（手数料はかからない）。
- キャンセルしても、ひるたすの注文は PAID のまま残る。締切の前なら完了画面からも取り消す（ひるたすは「解除済み」にする）。取り消さずに締めると、「代金を確定できませんでした」のアラートが出て、店はお弁当を作る。
- ダッシュボードで確定したら、締めた日の注文は次の 1 分の `hirutasu:capture` が確定済みにする（今と違うアカウントの注文は変わらない）。

### 5-2. 確定済み（返金）

ダッシュボードで手で返金したら、ひるたすでもその注文を取り消す（M3 の計画 §10）。

- 取り消さないと、注文は PAID のまま残る。ひるたすは状態を変えず、「頼んでいない返金」のアラートだけを出す（`charge.refunded`）。
- 取り消すと、返金の依頼に Stripe が「返金済み」と返し、注文は「返金済み」になる（頼み直さない）。
- 今、取り消せるのは作業員の完了画面だけ（締切の前まで）。代金の確定は締めの後なので、確定した注文をひるたすで取り消す口はまだ無い（D-116 の 2 本目）。
- 返金が失敗した（FAILED）注文を手で返し直したときは、取り消す手は要らない。新しい返金の成功の通知で「返金済み」になる（§5-3・§12-1）。
