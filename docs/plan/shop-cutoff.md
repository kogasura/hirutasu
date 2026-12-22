# 締切をお店で決める・「明日」の言葉を 1 つにする（D-67）の計画

作る順と決まり事。決まり事（§2・§3）は設計書と同じ重さで守る。

- 書いた日: 2026-12-08。main は `3864959`（#137 のマージ）。
- 元: ユーザーの決定（2026-12-08・画面の見本は Claude のデザインのキャンバス「昼タス 締切の画面案」の 5 枚）。前の決まりは設計書 §6-5・D-40（受付終了は締切の 15 分前）・D-43（締切の前後 30 分はデプロイしない）。

## 0. 終わりの条件

- 店は「お店」→「注文の締切」のカード →「編集する」で締切（何日前・何時）を決めて保存する。
- 注文の受付・取消の期限・「明日」の数は、その店の締切で動く。今の店は今と同じ（前日 12:00）。
- 「明日」の画面は「締切」の 1 つだけを出す（「受付終了」の行を消す）。
- デプロイは、どの店の締切の前後 30 分にも出さない。

## 1. ユーザーの決定（2026-12-08）

- 「明日」は案1: 「締切 12/8（火）12:00」の 1 行だけ。横の ⓘ に「新しい注文は締切の 15 分前まで。締切の後は数が変わりません」。
- 締切はお店の画面で決める。「営業日」と「お店の情報」の間に「注文の締切」のカード。中身は「前日 12:00」と「あした 12/9（水）のお弁当は 12/8（火）12:00 まで」。右上の「編集する」で締切を編集する画面へ。
- 締切を編集する画面: 「当日」「前日」「2 日前」のボタン・6:00〜20:00 を 30 分ごとに並べた縦のスクロール・選んだ値の「あした M/D のお弁当は M/D HH:MM まで」・「保存する」「やめる」。
- 変えた締切は、まだ注文の無い日から効く。注文（PAID か PENDING）のある日は前の締切のまま（作業員に前の取消の期限を見せて受けたため）。
- 作業員の画面は今のまま「受付終了」と「取消の期限」を分けて出す（特商法）。受付終了は締切の 15 分前のまま（D-40）。

## 2. 決めて進める所（ユーザーに示し、異があれば直す）

| # | 決め | 理由 |
|---|---|---|
| C-1 | 列は `kitchens.cutoff_days_before`（TINYINT UNSIGNED・既定 1・0〜2）と `kitchens.cutoff_minute`（SMALLINT UNSIGNED・既定 720・JST の 0:00 からの分・360〜1200 の 30 の倍数）。足すだけの migration（前の版のコードでも動く） | 既定で今と同じ前日 12:00。Expand だけ |
| C-2 | `CutoffPolicy::cutoffAt($serviceDate, CutoffRule $rule)`。`App\Domain\ServiceDay\CutoffRule`（daysBefore・minute・範囲の外は例外・`default()` は前日 12:00）を足す。JST の変換は `JstDate` の 1 か所（`noonOfPreviousDay` を一般の形に変える） | 締切の計算を 1 か所に保つ |
| C-3 | 行の無い日の締切は、店の今の決まりで計算する（ServiceCalendar・DayCounts・OrderPlacement の行を作る所・断りの字）。行がある日は行の値を正にする（今のまま） | 焼き込みの決まり（§6-5）を保つ |
| C-4 | 締切を保存するとき、同じトランザクションで、今日（JST）以降の OPEN の行のうち PAID と PENDING の注文が無い行の `cutoff_at` を新しい決まりで直す。行は `lockForUpdate` で握る（注文の tx1 と同じ行のロック）。注文がある行は変えない | 「まだ注文の無い日から」。EXPIRED／CANCELED だけの行が古い締切のまま残らない |
| C-5 | URL は `GET /kitchen/shop/cutoff`（`kitchen.shop.cutoff`・編集する画面）と `PUT /kitchen/shop/cutoff`（`kitchen.shop.cutoff.update`）。保存したらお店の画面へ戻り、「保存しました」を出す（PRG・D-77） | 営業日の画面と同じく /kitchen/shop の下 |
| C-6 | 入力は `cutoff_days_before`（0・1・2 の radio）と `cutoff_minute`（360〜1200 の 30 刻みの radio・縦のスクロール）。時刻のスクロールは PR-2 の上限のスクロール（`limitPicker`・CSS）を使い回す（名前を一般にしてよい）。JS が無くても radio を押せば送れる | 上限のときと同じ形（ユーザーの見本） |
| C-7 | 監査 `kitchen.cutoff_changed`（before・after の daysBefore と minute・直した行の数）。変わらない保存は書かない | 締切は注文の期限に効く |
| C-8 | 「あした M/D のお弁当は M/D HH:MM まで」の「あした」は、次のお弁当の日（`ServiceCalendar::nextServiceDate`）で出す。お弁当の日が無いときは決まりだけ（「前日 12:00」）。編集する画面の字は Alpine で選んだ値に合わせて変える（JS なしなら今の値の字） | 見本のとおり |
| C-9 | デプロイの出さない窓は、店の締切の時刻から作る。`php artisan hirutasu:cutoff-times`（削除していない全部の店の決まりと、今の 30 分前から 48 時間先の OPEN の行の締切の、JST の HH:MM を重ねずに 1 行ずつ）を `scripts/deploy/local.sh`（予備は deploy.yml）が SSH で読み（`scripts/deploy/cutoff-times.sh`）、`deploy-window.sh` に渡す。前日 12:00 の窓（11:30-12:30）はいつも入れる。読めないときは 3 回まで読み直し、それでも読めなければ止める（出さない）。アプリのフォルダや artisan が見えないときも読めない扱い（止める）。初めて置く回は `DEPLOY_CUTOFF_FIRST=1` を渡したときだけ既定の窓で進む（deploy.yml は渡さない）。今の版にコマンドが無いときも読めない扱い（止める） | 店ごとの締切の近くに出さない（D-43） |
| C-10 | 「今日」の画面（当日の締切の店で、締切の前に開いた）が数を確定と見せないか確かめる。見せるなら締切の前は「いまの数」にする。PR-B で確かめた: 確定と見せていないので変えない。D-69 で、締切の前は「受付中」と「今日の注文予定の数」、後は「確定」と「今日の注文の数（確定）」と出すようにした | 当日の締切を許したため |
| C-11 | 2 日前の締切の店は、「明日」の次の日（あさって）も締切を過ぎて数が決まっている。「明日」に確定した日をいくつ出すか。まだ決めていない（既定のまま次の日だけ） | 「明日」は今日より後の最初の日だけを出すため（PR-A のレビュー） |
| C-12 | 作業員への断りの字（「12/3（木）の受付は 17:45 で終わりました」）に、終わった日を付ける（「12/1（火）17:45」） | 2 日前の締切だと、時刻だけでは別の日と読める（PR-A のレビュー） |
| C-13 | 締切の窓が続くと、デプロイの待ちが上限（90 分）を越えて落ちる時間が増える（例: 13:00 の店が 1 つで 11:20〜11:50 の実行が落ちる）。上限を伸ばすか・空くまで待つか・今のまま手で出し直すか。まだ決めていない（既定のまま 90 分） | 店ごとの締切を許したため（PR-D のレビュー） |

## 3. 共通の決まり

- 各 PR は main から切る。Draft で作り、`doc-keeper` に docs を直させ、独立レビューで新しい CRITICAL／HIGH が 0 ならマージする。人数: PR-A・PR-B・PR-D は注文・店の分け・デプロイに触れるので 3 人、PR-C は 1 人（D-61）。
- テストは D-64 のとおり。Concurrency（C-4 の行の直しと注文の tx1）は削りすぎない。
- Blade・JS・CSS を変えたら `docker compose run --rm format`。画面は本物の URL を開いて確かめ、灰色の字を数える。

## 4. PR の一覧（4 本）

店が締切を変えられる（PR-B）より前に、デプロイの窓（PR-D）を出す。

**PR-A `feat/kitchen-cutoff-rule`**（列と計算・C-1〜C-3・見た目は変わらない）
- 変更: migration（`kitchens` に 2 列）・`Kitchen` のモデル・`CutoffRule`・`CutoffPolicy`・`JstDate`・`ServiceCalendar`・`AcceptingDays`・`OrderPlacement`・`DayCounts`・設計書 §6-5 と Q-03。
- テスト: 前日 12:00 の既定で今と同じ・当日 9:00 と 2 日前 18:00 の店で受付終了と取消の期限が変わる・行がある日は行の値。

**PR-D `feat/deploy-window-from-shops`**（C-9・PR-A の後）
- 変更: `hirutasu:cutoff-times`（`App\Support\Deploy\CutoffTimes`）・`.github/workflows/deploy.yml`・`scripts/deploy/cutoff-times.sh`・`scripts/deploy/deploy-window.sh`・`tests/deploy/test-deploy-window.sh`・`docs/ops/deploy.md`。

**PR-B `feat/kitchen-cutoff-edit`**（お店の締切のカードと編集する画面・C-4〜C-8・C-10・C-12・PR-D の後にマージ）
- 変更: `routes/kitchen/shop.php`・`CutoffController`・`CutoffRequest`・`KitchenCutoff`（保存と行の直し）・`CutoffLabel`（カードと画面の字）・`OrderPlacement`（行を作る文を小さな tx に入れ、店の行を `FOR SHARE` で読み直した決まりで焼き込む）・`Guest\OrderController`（C-12）・`shop.blade.php` のカード・`shop-cutoff.blade.php`・JS（`limitPicker` の中身を `wheelPicker` に切り出し、`cutoffPicker` も使う）と CSS。
- テスト: Concurrency で「締切の保存（C-4）と、同じ日の最初の注文（行を作る）」が重なる順を 1 本（`tests/Concurrency/KitchenCutoffLockTest.php`）。
- `scripts/deploy/cutoff-times.sh` の「コマンドがまだ無い版（`#missing`）は既定の窓で進む」を外し、無ければ止めるにした（C-9）。
- 記録だけにした残り（PR-B のレビューの LOW）: 店の行のロックを外しても落ちるテストが無い。保存は 1205 でもやり直すので、待ちが最悪で 2 倍になる。注文の側の小さな tx の BUSY の断りにテストが無い。EXPIRED だけになった日は、編集する画面の下の字が行の締切と食い違いうる。2 日前の店では、過ぎた日付に「まで」が付く。

**PR-C `fix/tomorrow-cutoff-label`**（「明日」の言葉・案1・メニューの PR-3 の後）
- 変更: `tomorrow.blade.php`（「受付終了」の行を消し「締切」に ⓘ）・`DayCounts::next()` の `orderingEnds` を消す（使う所が無くなれば）・テスト。
