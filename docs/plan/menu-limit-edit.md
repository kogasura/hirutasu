# 1 日の上限をメニューで直す（D-66・D-65 の続き）の計画

作る順と決まり事。決まり事（§2・§3）は設計書と同じ重さで守る。

- 書いた日: 2026-12-08。main は `1e89df3`（#136 のマージ）。
- 元: ユーザーの決定（2026-12-08・画面の見本は Claude のデザインのキャンバス「昼タス 1 日の上限の画面案（メニューで直す）」の「決まり：案A」の 2 枚）。前の計画は `docs/plan/menu-daily-limit.md`（D-65・#133〜#136）。

## 0. 終わりの条件

- 店は上限を「メニュー」→ 品目 →「編集する」で直す。品名・値段・上限を 1 つの画面で直して保存する。
- 「明日」は上限を見るだけ（入力の欄を置かない）。
- 注文の数え方・断り方・作業員の画面は変えない。

## 1. ユーザーの決定（2026-12-08）

- 直すのは案A（品目ごとの画面）。「明日」は見るだけ。
- 品目の画面は、最初は見るだけ。「編集する」ボタンを押したときだけ、品名・値段・上限の入力の形になる。
- 上限は 0〜100 を縦のスクロールで選ぶ。横に「上限なし」と「売り切れ（0）」のボタン。
- 文言は「編集する」（「直す」ではない）。

## 2. 決めて進める所（ユーザーに示し、異があれば直す）

| # | 決め | 理由 |
|---|---|---|
| E-1 | URL は `GET /kitchen/menu/{id}`（見る画面・`kitchen.menu.show`）と `GET /kitchen/menu/{id}/edit`（編集する画面・今の `kitchen.menu.edit`）に分ける。「編集する」はリンク。保存（`PUT /kitchen/menu/{id}`）の後は見る画面へ戻し「保存しました」を出す（PRG）。断ったら編集する画面へ戻す（打った値を残す） | JS が無くても開ける。PRG のまま |
| E-2 | 見る画面: 写真の口（今のまま・押すと写真を選ぶ）・品名／値段／1 日の上限の表・「編集する」・出す／休みの切り替え・「ほかの操作」（写真を消す・この弁当を消す）。見出しは「弁当を直す」のまま | 写真と切り替えは開かずに使える（見本のとおり） |
| E-3 | 編集する画面: 品名・値段・1 日の上限・「保存する」・「やめる」（見る画面へのリンク）。写真・切り替え・消す口は置かない。見出しの上の道は「メニュー › 品名 › 編集」（D-117） | 見本のとおり |
| E-4 | 足す画面は、初めから入力の形（写真・品名・値段・上限）。上限の既定は「上限なし」 | 閉じた形で見せる中身がまだ無い |
| E-5 | 上限の入力は `daily_limit`。空＝上限なし（NULL）・0〜`DailyLimit::MAX` の整数。全角の数字を直す。`daily_limit` が送られないとき（前の版の画面から送った）は今の値を変えない | 前の版のタブから保存しても上限を消さない |
| E-6 | `DailyLimit::MAX` を 300 から 100 にする（スクロールが 0〜100） | ユーザーが 0〜100 の見本を良しとした（2026-12-08） |
| E-7 | 上限のスクロールは、0〜100 の radio（同じ name）を縦に並べ、CSS の scroll-snap で 1 つずつ止める。「上限なし」は値が空の radio を押せる形に見せた物。「売り切れ（0）」は 0 の radio の 2 つ目の label。Alpine（`public/js/` の `Alpine.data()`）は、止まった数の radio を選ぶ・選んだ radio をまん中へ動かす、だけをする。上限なしのときは CSS でまん中の帯を消す（数の字は薄くしない・4.5:1 を保つ）。JS が無くても数を押せば選べる。fetch は使わない | 読み上げとキーボードは radio のまま動く・JS なしでも送れる |
| E-8 | メニューの一覧の行に「上限 N 食」か「上限なし」を出す | 見本のとおり |
| E-9 | 見る画面と編集する画面の上限の横に「明日 M/D はいま N 食」（次のお弁当の日の PAID の数・`DayCounts::next()` の `byItem`）。次のお弁当の日が無ければ出さない | 「明日」の画面と同じ数 |
| E-10 | 「明日」の品目ごとの行は、品名（休みの札）・注文の数（PAID・表の頭の字は D-68）・「上限 N 食・残り M 食」／「上限 N 食・売り切れ」／「上限なし」。残りは作業員の画面と同じ数え（`DailyLimitCounts`・PAID と期限の中の PENDING）と `DailyLimit::remaining()`。見出し「品目ごと」の横に「上限を直す ›」（メニューの一覧へ） | 作業員が見る残りとそろえる |
| E-11 | 「明日」のまとめての保存（`POST /kitchen/tomorrow/limits`・`TomorrowLimitsController`・`DailyLimitsRequest`・`MenuService::saveDailyLimits`）は消す。監査 `menu_item.daily_limits_changed` はもう書かない（前の行は残る）。上限の直しは `menu_item.updated` の `changed` に `daily_limit` が入る。足したときは `menu_item.created` に `dailyLimit` を足す | 直す口を 1 つにする |

## 3. 共通の決まり

- 各 PR は main から切る。Draft で作り、`doc-keeper` に docs を直させ、独立レビュー（店の分け・route に触れるので 3 人・D-61）で新しい CRITICAL／HIGH が 0 ならマージする。
- テストは D-64 のとおり（本筋＋大事な断り 1〜2 本）。Guard（RouteCoverage・CrossKitchen・ViewRules）が見る事を繰り返さない。監査は中身を assert する。
- Blade・JS・CSS を変えたら `docker compose run --rm format`。画面は本物の URL を開いて確かめ、灰色の字を数える。

## 4. PR の一覧（3 本）

上限を直す口が無くなる間を作らないため、PR-3（「明日」の欄を消す）は PR-2 の後にマージする。

**PR-1 `feat/menu-show-edit`**（見る画面と編集する画面を分ける・E-1〜E-3）
- 変更: `routes/kitchen/menu.php`・`MenuController`（`show` を足す・`update` と `rest` の戻り先）・`MenuPhotoController`（戻り先）・`resources/views/kitchen/menu/`（`show.blade.php` を足し、`edit.blade.php` から写真・切り替え・消す口を移す）・一覧の行のリンク先。
- テスト: 見る画面が出る・「編集する」のリンク・保存の後に見る画面へ戻る。

**PR-2 `feat/menu-daily-limit-input`**（上限を入れる・E-4〜E-9・PR-1 の後）
- 変更: `MenuItemRequest`・`MenuService`（create／update）・`DailyLimit::MAX = 100`・編集する画面と足す画面の上限の欄・見る画面と一覧の上限の字・`public/js/` のスクロール・CSS。

**PR-3 `refactor/tomorrow-limits-readonly`**（「明日」を見るだけに・E-10・E-11・PR-2 の後にマージ）
- 新規: `app/Services/Kitchen/TomorrowItems.php`（品目ごとの行の組み立て・E-10）。
- 変更: `routes/kitchen/tomorrow.php`・`TomorrowController`・`DayCounts::next`（`date` と明細の `menuItemId` を足す）・`resources/views/kitchen/tomorrow.blade.php`・`MenuService`（`saveDailyLimits` を消す）・`TomorrowLimitsController` と `DailyLimitsRequest` を消す・CSS。
- テスト: `tests/Feature/Kitchen/TomorrowItemsTest.php`（`TomorrowLimitsTest.php` を消す）。
