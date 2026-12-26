# 締めと発注の知らせ（D-87）の計画

作る順と決まり事。決まり事は設計書と同じ重さで守る。

- 書いた日: 2026-12-21。
- 元: ユーザーの決定（D-87）。「店への通知メールは、〆てその日の注文状況が確定したタイミングで流す」「（注文者の名前は取らず）番号だけで渡す」。
- 中身の正は設計書 §6-4 S-1（締めと柵）・§12-2（メール）・§10-3（`dispatches`）・§9-6（間隔）。ここは PR の分け方と、実装で決めた事の一覧だけ。運用は `docs/ops/cutoff.md`。

## 1. PR

1 本（`feat/kitchen-cutoff-mail`・`--merge`）。migration（`dispatches` を作る・Expand だけ）・`DispatchWindow`（Domain）・`CutoffDispatcher`（Service）・`hirutasu:cutoff`（コマンドとスケジュール・心拍）・`DayOrdersMail` と text の Blade・テスト。

手で締める（O-17）・送り直す（O-18）の画面は作らない。

## 2. 実装の判断（ユーザーへの報告の前・【おすすめ（未決）】）

| # | 決め | 書いた所 |
|---|---|---|
| 1 | 確定: 締切の後で PENDING が 0 なら締める。残っても締切から 20 分で締める。締めと印は 1 つの tx、メールは tx の外で `sendNow` | §6-4 S-1・柵 6 |
| 2 | 1 分ごと・`runInBackground`・`withoutOverlapping(2)`・50 秒で打ち切る・心拍 `cutoff`（10 分）。日ごとの失敗ではコマンドは成功で終わる | §9-6 |
| 3 | 数える注文が無い日（見本だけの日も）は締めて `SKIPPED`。メールは送らない | §6-4 S-1 |
| 4 | 件名に【試験】を付けない。金額・注文者の情報・申し送りを載せない | §12-2 |
| 5 | 宛先は `notify_email` の 1 つ。CC は使わない。`OPERATOR_NOTIFY_EMAIL` へ BCC | §12-2 |
| 6 | 見本の注文（`stripe_account_id='acct_hirutasu_sample'`）は数えない。定数は `CutoffDispatcher::SAMPLE_STRIPE_ACCOUNT` に置き、`KitchenShowcaseOrdersSeeder` が使う | §6-4 S-1 |
| 7 | 送れなければ `FAILED` とアラート。`DISPATCHED` は `SENT` のときだけ | §5-3・柵 7 |
| 8 | 正午の柵は、締切＋20 分が正午より前の日にだけ当てる。正午ちょうどは過ぎた側 | 柵 3 |
| 9 | 柵 2・3 に当たった日は `TOO_LATE` を書き、OPEN のまま、アラートを 1 回だけ出す。今日より前の日は候補に入れない（アラートも出さない） | 柵 1・3 |
| 10 | 日の行を `lockForUpdate` で読み直し、握った後の状態・締切・印の有無で判定する。`TOO_LATE` の判定も握った後 | — |
| 11 | 候補の問い合わせは「OPEN・締切が今以前・お弁当の日が今日以降・印が無い」。12 時間の柵は問い合わせでなく `DispatchWindow` で見る（問い合わせで外すと、柵 2 の日にアラートが出ない） | — |
| 12 | `UNKNOWN` のまま 15 分を過ぎた行の片付けは、回の最初にする（50 秒の打ち切りで飛ばされないため） | 柵 7 |
| 13 | リンクは、お弁当の日が今日なら `/kitchen`、次のお弁当の日なら `/kitchen/tomorrow`、ほかは `/kitchen` | §12-2 |
| 14 | テストと文書に実在の人・店のメールと電話を書かない（`example.test`） | — |

## 3. テスト

- `tests/Feature/Console/CutoffDispatchTest.php`: 本筋（締切ちょうどに 1 通・中身・`DISPATCHED`）・二重に送らない・締切の 1 秒前と PENDING の 20 分・店ごとに分ける・数える注文が無い日・昨日の日・正午を過ぎた日・送れなかった日と `UNKNOWN` の 15 分。
- `tests/Unit/Domain/ServiceDay/DispatchWindowTest.php`: 時刻の境（当日 12:00 と 20:00 の締切を含む）。
- `tests/Feature/ScheduleTest.php`: 間隔・ロック・定義の順・心拍。

## 4. 未確認

- 三村商店の本番の締切の決まりと、発注の知らせの宛先（本番の DB は読んでいない）。
- 本番で動いたか（`/health` の心拍 `cutoff`）。
- 締めた後に払い終えた人の仮押さえの解除（D-116 の前は返金）を、本番で通したこと（`day_not_open` の道は StripeWebhookTest が見る）。
