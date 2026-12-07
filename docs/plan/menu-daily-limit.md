# 品目ごとの 1 日の上限（D-65）の計画

作る順と決まり事。決まり事（§2・§3）は設計書と同じ重さで守る。

- 書いた日: 2026-12-07。main は `e215299`（#131 のマージ）。
- 元: 設計書 §2 の D-65・§5-2 の 4・§6-2 K-10・§6-3 G-1・G-2・§6-5 の「品目ごとの 1 日の上限」・§10-3 の `menu_items`・§12-1・§13-2 の「明日」。

## 0. 終わりの条件

店が「明日」の画面で品目ごとの上限を入れると、受付中の全部の日で、上限を超える注文が作られない。作業員のメニューに「残り N 個」「売り切れ」が出る。同時の注文でも上限を超えない（Concurrency のテスト）。

## 1. 今の土台（実物で確かめた・main `e215299`）

- `menu_items` に上限の列は無い。列は snake_case（`is_resting`・`sort_order`）。`MenuItem` は `$fillable = []`・`BelongsToKitchen`。
- 注文の作成は `app/Services/Order/OrderPlacement.php`（440 行）の `createPending`（tx1）。最初の文がお弁当の日の行の `lockForUpdate`。品目は `orderableItems` で引く（休みを除く）。「今」は `CarbonImmutable::now('UTC')` を tx1 で 1 回決める。断りは `OrderRefused`（理由の定数 8 つ）。打った数を残して戻すのは `OrderController::KEEPS_INPUT`（`CHECKOUT_FAILED`・`UNAVAILABLE`・`BUSY`）だけ。
- 作業員のメニューは `app/Services/Guest/GuestMenu.php`（`items()`・選んだ日は `?date=`）・`resources/views/g/menu.blade.php`（数の欄は `max="99"`）・`public/js/order.js`。
- 「明日」は `TomorrowController`（GET だけ）・`DayCounts::next`（次のお弁当の日の PAID の明細を、品目と品名で足す）・`resources/views/kitchen/tomorrow.blade.php`・`routes/kitchen/tomorrow.php`。
- 品目の書き換えは `app/Services/Kitchen/MenuService.php`（241 行）。まとめての変更（`reorder`）は `lockAll()` で行の鍵を取り、変わったときだけ監査を店に 1 行（`targetType` は `kitchen`・`detail` に id だけ・品名は書かない）。

## 2. 決めて進める所

| # | 決め | 理由 |
|---|---|---|
| L-1 | 列は `menu_items.daily_limit`（`unsignedSmallInteger`・NULL 可・既定 NULL・CHECK `daily_limit IS NULL OR daily_limit >= 0`）。足すだけ（Expand）。`$fillable` に入れず、`MenuService` だけが書く | 前の版のコードは列を読まないので NULL のままで食い違わない |
| L-2 | 数える問い合わせは 1 か所（`App\Services\Order\DailyLimitCounts::of(店の id, お弁当の日の id, 品目の id の組, 今)`・`#[UnscopedAccess]`）。店の id は QR から決めた物を渡し、注文をそれで絞る（入力で受けない）。品目ごとに `SUM(order_lines.quantity)` を返す。数えるのは `status = 'PAID'` と、`status = 'PENDING' AND hold_expires_at > :now`。`:now` は PHP で決めた時刻（SQL の `NOW()` を使わない）。作業員のメニューと tx1 が同じ物を使う | 2 か所で数え方がずれない |
| L-3 | 残りの計算と、出し方（5 個以下で「残り N 個」・0 以下で「売り切れ」）は `App\Domain` の純粋なクラス `App\Domain\Menu\DailyLimit`（PR-1 は残りの計算 `remaining()` だけ）。上限を下げて数が上限を超えた日は、残り 0 として扱う | 純粋な関数は Unit で安く確かめられる |
| L-4 | tx1 では、日の行を握り、`orderableItems` の後に数える（`createPending` の中・明細を作る前）。tx の前の見積りでは数えない。上限のある品目が無ければ数えない。残りより多い品目が 1 つでもあれば、`OrderRefused::OVER_DAILY_LIMIT`（品名と残りを持つ・最初の品目は品目の並び順）で全部断る。Stripe は呼ばない。`OrderPlacement` が 500 行に近づくので、数えは L-2 のクラスに出す | 作成は日の行で一列に並ぶので、数えた後に他の注文が割り込まない（§12-1） |
| L-5 | PAID にするとき・`EXPIRED → PAID` では上限を見ない（§5-3・§12-1 のまま）。`PaymentRecorder` は変えない | ユーザーの決定（D-65） |
| L-6 | （D-66 で消した・`docs/plan/menu-limit-edit.md` の E-11）店の保存は `POST /kitchen/tomorrow/limits`（名前 `kitchen.tomorrow.limits`・`TomorrowLimitsController`）。入力は `limits[<品目の id>]`（空＝上限なし・整数・前後の空白を落とし全角を半角に）。一度に 200 品目まで（並び順の口 `MenuOrderRequest` と同じ）。店の id を受けない。品目は店の文脈（`BelongsToKitchen`）の `lockAll()` で引き、引けない id（ほかの店・消した物）は無視する（`reorder` と同じ）。保存の後は `/kitchen/tomorrow` へ戻す（PRG） | §8 の店の分け・PRG |
| L-7 | （D-66 で消した・`docs/plan/menu-limit-edit.md` の E-11）監査は 1 回の保存で店に 1 行（`reorder` と同じ形）。action は `menu_item.daily_limits_changed`・`detail` は変わった品目の `{id: 新しい値（null 可）}` だけ。どれも変わらなければ書かない | 監査の書き方をそろえる。品名と PII を書かない |
| L-8 | 店が入れられる上限は 0〜300 の整数。定数 `DailyLimit::MAX = 300` は PR-3 で足す（D-66 で 100 にした・`docs/plan/menu-limit-edit.md` の E-6） | ユーザーの決定（2026-12-07・「300 くらいまでで一旦いい」） |
| L-9 | 注文の断りの文は「{品名}は残り N 個です。お金は動いていません」、残り 0 は「{品名}は売り切れです。お金は動いていません」。打った数を残してメニューへ戻す（`OrderController::KEEPS_INPUT` に入れる） | 主担当が決めた（PR-1）。数だけ直せば押し直せるため |

## 3. 共通の決まり

- 各 PR は main から切る。Draft で作り、`doc-keeper` に docs を直させ、独立レビューで新しい CRITICAL／HIGH が 0 ならマージする（CLAUDE.md）。
- お金と注文・migration・店の分けに触れるので、どの PR もレビューは 3 人（正確性・堅牢性・範囲・D-61）。
- テストは D-64 のとおり。1 つの振る舞いに本筋＋大事な断り 1〜2 本。`RouteCoverageTest`・`CrossKitchenTest`・`ViewRulesTest` が見る事は繰り返さない。副作用（Stripe の呼び出し・監査）は呼び出しと中身を assert する。
- migration は Bash で書く（`migration-gate.sh` の確認点を守る）。やり直しで落ちない形（`Schema::hasColumn`）。DDL を流すテストは書かない（D-64）。
- Blade・JS・CSS を変えたら `docker compose run --rm format`。画面は本物の URL を開いて確かめ、灰色の字を数える。

## 4. PR の一覧（3 本）

フォームを最後に置く。先にフォームを出すと、CD で出た後に、店が入れた上限が効かない間ができるため。

**PR-1 `feat/menu-daily-limit-order`**（列・数え・注文の断り）
- 新規: `database/migrations/2026_12_07_000003_add_daily_limit_to_menu_items.php`（番号は書くときの最後の続き）・`app/Domain/Menu/DailyLimit.php`（L-3）・`app/Services/Order/DailyLimitCounts.php`（L-2）。
- 変更: `app/Models/MenuItem.php`（`@property int|null $daily_limit`・cast）・`app/Services/Order/OrderPlacement.php`（L-4）・`app/Services/Order/OrderRefused.php`（理由を 1 つ・品名と残り）・`app/Http/Controllers/Guest/OrderController.php`（断る文）。
- テスト: `tests/Unit/Domain/Menu/DailyLimitTest.php`（null・0・残りちょうど・超えた日）・`tests/Feature/Guest/OrderDailyLimitTest.php`（残りちょうどは通る／残りより多いと全部断り Stripe を呼ばない・文・打った数を残す／期限の切れた PENDING は数えない／別のお弁当の日は数えない）・`tests/Concurrency/OrderDailyLimitLockTest.php`（2 本の接続で同時に頼み、上限を超えない）。
- docs: 設計書 §2 の D-65（入力の範囲）・§6-5・`docs/progress.md`。

**PR-2 `feat/guest-menu-remaining`**（作業員の画面・PR-1 の後）
- 変更: `app/Services/Guest/GuestMenu.php`（選んだ日の残りを品目に足す・日の行が無ければ 0 と数える）・`resources/views/g/menu.blade.php`（「残り N 個」・「売り切れ」で選べない・数の欄の `max` を `min(99, 残り)`）・`public/js/order.js`（今は `ORDER_QTY_MAX = 99` の 1 つ。品目ごとの最大を行の `data-` で渡す）・`public/css/components.css` か `screens.css`（要れば札の部品）。
- テスト: `tests/Feature/Guest/GuestMenuTest.php` に足す（残り 5 個以下の字と `max`／売り切れで選べない）。
- docs: 設計書 §13-2 の G-01。

**PR-3 `feat/kitchen-tomorrow-limits`**（店の「明日」の画面・PR-1 の後・PR-2 と並べてよい）
- 新規: `app/Http/Requests/Kitchen/DailyLimitsRequest.php`（0〜`DailyLimit::MAX`・L-8）。
- 新規: `app/Http/Controllers/Kitchen/TomorrowLimitsController.php`（保存の口・L-6）。
- 変更: `app/Domain/Menu/DailyLimit.php`（`MAX = 300`・L-8）・`routes/kitchen/tomorrow.php`（POST・L-6）・`app/Http/Controllers/Kitchen/TomorrowController.php`（上限の欄の行）・`app/Services/Kitchen/DayCounts.php`（`next()` に品目の id ごとの数 `byItem`）・`app/Services/Kitchen/MenuService.php`（まとめての保存・L-6・L-7）・`resources/views/kitchen/tomorrow.blade.php`（品目ごとに「いまの数」と「上限」の欄・保存のボタン・保存の知らせ）・`public/css/screens.css`（要れば）。
- テスト: `tests/Feature/Kitchen/TomorrowLimitsTest.php`（保存して戻る・監査 1 行の中身／範囲の外を断る／ほかの店の品目の id を無視する）。
- docs: 設計書 §13-2 の「明日」・K-10。

## 5. 決めていない所（作る前に主担当が決める）

- 「いまの数」の欄の数。→ 主担当が決めた（PR-3）: 次のお弁当の日の PAID の数（`DayCounts::next` の `byItem`）。PENDING は 10 分で消えるので出さない。
- 欄に出す品目。→ 主担当が決めた（PR-3）: 消していない品目を全部（休みも・「休み中」の札）、メニューの並び順で。
- 次のお弁当の日が無いとき・掲載中でない店でも欄を出すか。→ 主担当が決めた（PR-3）: 品目があれば出す（上限は受付中の全部の日に効くため）。いまの数は出さない。
- 上限の入力が範囲（L-8）の外のときの文。→ 主担当が決めた（PR-3）: 「{品名}の上限は 0〜300 の整数で入れてください」で全部断り、打った値を戻し、画面の順で最初の誤りの欄に autofocus。行の無い id の誤りは保存のボタンの上に「上限を入れ直してください」。
- 全部の品目が売り切れの日を、日の選択肢に出すか。→ 主担当が決めた（PR-2）: 出す（品目に「売り切れ」を見せる）。
- 申込みの内容の「1 品目 1〜99 食」（`g/menu.blade.php`）と `/legal` の「数量の範囲（1〜99）」に、品目の上限を書く必要があるか。特商法の扱いは未確認。

## 6. 範囲の外

- 日ごとの上限・1 日の上限食数（店全体）・1 回の上限（D-37 のまま）。
- 毎日決めることの催促（D-65）。
- 上限を下げたときの、入っている注文の取消（D-65）。
- 数の欄に最大より多い数を打った行の見せ方（選んだ色になるが、申込みの内容と合計に出ない）。99 のときからある形で、最大が残りになって当たりやすくなった。数の誤りの知らせ（見本 m5）と合わせて画面の宿題にする。
- 店の上限の保存で、記録だけにした残り（PR-3 のレビューの LOW）: 古いタブから保存すると、別のタブで変えた値を戻す（まとめて保存の帰結）。201 品目以上の店は保存できない（L-6）。品名に `:max` などがあると、断る文の中で置き換わる。
