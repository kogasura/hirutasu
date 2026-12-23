# ひるたす（hirutasu）

工事の現場に貼った QR から、作業員が弁当を前払い（Stripe）で注文するサービス。
PHP 8.5・Laravel 13・MySQL 8.4・Blade＋Alpine.js。置き場はロリポップ！のハイスピードプラン（本番 1 台だけ）。

## 資料

- 設計書: `docs/handover/design.md`。まず §0・§1・§2（決まったこと）・§17（作る順番）を読む。ほかの節は作業に要るときに読む。
- 優先の順: ユーザーの決定（§2）＞ 設計書の本文 ＞ Atlas の今のコード ＞ Atlas の古い docs。
- 段ごとの作る順と決まり事: `docs/plan/`（今は `m3.md`）。決まり事は設計書と同じ重さで守る。
- URL の設計（推奨のまとめ）: `docs/plan/url-design.md`。
- 運営者の画面（`/ops`・PC）の要件: `docs/admin-design.md`（D-81〜D-86）。
- 画面の見本: `docs/handover/ref/kitchen-mockup/`（見た目と部品の正）・`docs/handover/ref/vendor-screens.html`。
- 議論の記録: `docs/handover/ref/*-decision-*.md`。
- 設計書の `ref/` は、このリポジトリでは `docs/handover/ref/` にある（設計書 §0-2 の「`docs/ref/`」とは違う）。
- 元の実装（Atlas）: `/mnt/c/Users/yuuki_okubo/dev/atlas-workspace`。**読むだけ。書き換えない。** 出典の略号（AB:nnn など）は設計書 §0-2。

## 手元の環境（Sail は使わない・ユーザーの決定 2026-11-29）

- 入れ物は 2 つだけ: `app`（`php:8.5-cli-alpine`＋`pdo_mysql`・`intl`・`gd`・Composer）と `db`（`mysql:8.4.13`・本番と同じ版・タイムゾーンも本番と同じ JST）。設定は `compose.yaml`・`docker/`。
- 画面は `php artisan serve`（http://127.0.0.1:8000）。Web サーバーの入れ物は持たない。
- DB は `hirutasu`（手元）と `hirutasu_test`（テスト）。手元のパスワードは `compose.yaml` に書いた手元だけの値。
- コマンドは入れ物の中で叩く: `docker compose run --rm app composer check` など。
- 手元で Node・npm は使わない（今は Node の組み立てを持たない・設計書 §8）。
  - 例外: Blade・JS・CSS の整形だけは、手元の Docker の入れ物（`format`・`profiles: tools`）の中で Node の道具（blade-formatter・Prettier）を使う。本番とデプロイの成果物には入らない（ユーザーの決定 2026-12-01・D-50）。

## 本番のサーバー

- SSH は `ssh lolipop-yuuki`（`~/.ssh/config` に登録済み）。サーバーを変えるコマンドは、上の「先に承認を得る操作」に従う。

## 返事の書き方

- 日本語。平易に、短い文で。
- 確かめていないことは「未確認」と書く。数・パス・版は実物で確かめてから書く。
- 報告は実測で書く。テストが落ちたら、落ちたと出力つきで書く。

## 先に承認を得る操作（毎回・その 1 回限り）

**本番に影響する操作**。サーバーは本番だけで、ステージングは無い（D-24）。デプロイは main へのマージの後に、手元の PC からスキル `/deploy`（`scripts/deploy/local.sh`）で出す（ユーザーの決定 2026-12-22・D-104）。承認は使わない（D-43・migration もその中で当たる）。

- 本番 DB への書き込み・データの削除
- サーバーでの artisan のコマンド（最初の運営者を作るなど）
- サーバーの `.env`・cron・ドキュメントルート・サブドメイン・SSL の変更
- `sellers` の版を足す・Stripe のアカウントの切り替え・旧ドメインの転送

**外に何かを作る操作**。作る前に聞く。

- GitHub のリポジトリ・Secrets・Actions の設定
- Stripe・AWS・Resend・外形監視のアカウント・鍵・Webhook・ドメイン

## 鍵とパスワード

- チャットで受け取らない。メールやファイルでも受け取らない。
- Stripe・Resend・PII・S3 の鍵と `APP_KEY` は、ユーザーが SSH でサーバーの `~/web/hirutasu/.env` に直接書く（権限 600）。
- 鍵を DB とリポジトリに置かない。`.env` をコミットしない。
- ユーザーにコマンドの出力を貼ってもらうときは、秘密が出ない形のコマンドにする（`env`・`php -i` を丸ごと出さない）。

## git と PR（設計書 §16-2）

- main で直接作業しない。ブランチ名は `feat/` `fix/` `refactor/` `docs/` `chore/` `test/` ＋ `issue-<N>-<desc>`（Issue が無いうちは `<desc>` だけ）。
- `git add -A` を使わない。ファイルを名指しで足す。
- `git stash` を使わない。未コミットの変更を消す復元（`git checkout -- .`・`git restore .`・`git reset --hard` など）をしない。
- コミットは Conventional Commits。`type(scope): 説明 (#N)`。説明は日本語。
- PR は Draft で作る。本文は `## Summary`・`## Changes`・`Closes #N`・`## Test plan` と、Self-Review の 6 項目（横展開の検索と件数・API の形の整合・品質チェックの数値・scope の対応表・「既存のエラー」の証明・挙動の変更）。
- push とマージはユーザーに聞かずに進めてよい（ユーザーの決定 2026-11-29）。マージは、独立したレビューで新しい CRITICAL / HIGH が 0 になってから。10 ファイル以下かつ 500 行以下は `--squash`、大きければ `--merge`。マージ後はリモートのブランチを消す。main へのマージでは本番に出ない。マージの後に `/deploy` で出す（D-104）。変わったのが `docs/**`・`*.md`・`.claude/**` だけなら出さない。
- 1 Issue = 1 つの明確なタスク（1〜5 ファイル・100〜300 行が目安）。
- 変えた行は全部、頼まれた範囲にたどれること。隣のコードを「ついでに」直さない。
- ファイルは 500 行で分けるか考える。700 行で優先して分ける。1,000 行の物は作らない。

## hook（`.claude/hooks/`・設計書 §16-2・§16-3）

止められたら、理由（stderr）を読んで直す。hook を切って通さない。切るのはユーザーが決めたときだけ（切り方は各 hook の頭のコメント）。

- `main-branch-block.sh`: main の上の commit と push を止める。→ ブランチを作ってから commit する。
- `destructive-restore-gate.sh`: `git stash`・`git add -A` / `--all` / `.`・未コミットの変更を消す復元を止める。→ ファイルを名指しで足す。消す前にユーザーに聞く。
- `migration-gate.sh`: `database/migrations/` の下の Edit・Write・MultiEdit を止め、確認点を出す。→ 確認点を読んで守り、Bash で書く（このプロジェクトの migration はユーザーの承認が要らない・ユーザーの決定 2026-11-29。本番にはデプロイで当たる・D-104）。
- `secret-scan-gate.sh`: commit と push の前に gitleaks（Docker）で秘密を探し、当たれば止める。Docker が動いていなくても止める。→ 秘密を抜く。Docker を起こす。誤検知は `.gitleaks.toml` で外す。
- 試験: `bash .claude/hooks/test-<名前>.sh`（`test-secret-scan-gate.sh` は Docker が要る）。

## コードの決まり（設計書 §8）

- 全部の PHP ファイルに `declare(strict_types=1);`。
- `env()` は `config/*.php` の中だけで読む。
- 時刻はアプリも DB の接続も UTC。日時の列は `DATETIME(6)`。お弁当の日は `DATE`（JST の日付）。JST への変換は Domain の 1 か所だけ。期限の比べに SQL の `NOW()` を使わず、PHP で決めた時刻を渡す。
- スケジューラで JST の時刻に回すものは `->timezone('Asia/Tokyo')` を付ける。
- お金は整数（円）。
- トランザクションの分離は `READ COMMITTED`。決済代行（Stripe）を呼んでいる間にトランザクションを持たない。
- 店の持ち物は店の文脈で絞って引く（`BelongsToKitchen`）。店の id を入力で受けない。別の店のデータを守るのはアプリ層だけ（RLS は無い・D-20）。
- PII（オーナーの氏名と電話）は `PII_ENCRYPTION_KEY` で暗号化する。PII を持つ行は消さずに soft delete。監査の `metadata` に PII と IP を書かない。
- `App\Domain` は純粋なクラス。DB や Facade を使わない。トランザクションとロックは `App\Services` だけ。
- **サーバーで composer も npm も動かさない**（D-23）。成果物は CI で作る。
- 持ち込まない: Next.js・React・tRPC・Prisma・Zod・Supabase・Vercel・Upstash・Node の道具一式。

## migration（設計書 §16-3・§10-4）

- 本番で `migrate:fresh`・`migrate:reset`・`db:wipe` を走らせない（`DB::prohibitDestructiveCommands()` で止める）。
- MySQL の DDL はトランザクションに入らない。やり直しても落ちない形に書く。
- 破壊的な変更は Expand-Contract。追加と削除を 1 本に混ぜない。前の版のコードでも動く形にする。
- seed はやり直せる形（`upsert`・`firstOrCreate`）。schema の PR は 1 度に 1 本。

## テスト・静的解析・整形（設計書 §16-4・§16-8）

- `composer check` をコミットの前に回す（Pint の検査 → PHPCS → 依存の検査 → Larastan → Pest）。
  - `composer format` / `composer format:check`（Pint・preset は `laravel`）
  - `composer lint`（PHPCS・使っていない変数）
  - `composer deps`（composer の依存の過不足）
  - `composer analyse`（Larastan・段 9・baseline を作らない・0 errors・使っていないメソッドなども見る）
  - `composer test`
- Blade・JS・CSS を変えたら、整形をかけてからコミットする: `docker compose run --rm format`（そろっているかだけ見るのは `--check`）。`composer check` と CI には入らない（手元だけ）。
- `@phpstan-ignore` には理由を書く。「既存のエラー」と言うなら、自分の変更を外して同じエラーが出ることを示す。
- テストは全部 MySQL 8.4 で走らせる。SQLite を使わない。テストの DB 名が `_test` で終わらなければ止める。
- 振る舞いは HTTP の Feature テストで確かめる（middleware・FormRequest・CSRF が走る形）。Services を直に呼ぶのは Domain の単体テストだけ。
- テストは本当に要る物だけ（D-64）。1 つの振る舞いに本筋＋大事な断り 1〜2 本・dataset は代表だけ。Guard（RouteCoverage・CrossKitchen・ViewRules）が見る事を画面ごとに繰り返さない。migration・DDL を流すテスト（2 回流す・やり直し・backfill）と、列・索引・照合の形を並べるテストは書かない。お金・注文・認可・店の分け・Concurrency は削りすぎない。
- mock は最小限。副作用（決済・返金・メール・状態の遷移）は呼び出しを assert する。「行ができた」だけの assert にしない。
- 置き場: `tests/Unit/`・`tests/Feature/`・`tests/Concurrency/`・`tests/Guard/`。

## 画面（設計書 §7・§13）

- 弁当屋と注文者の画面はスマホだけ。運営者の画面（`/ops`）は PC に作り直す（`docs/admin-design.md`・D-81。作り直すまでは今のスマホの形）。どれもライトモードだけ。`:root` に `color-scheme: light`。`prefers-color-scheme: dark` を書かない。
- **字を灰色にしない**。字は全部 `--gray-900`（#1a1a1a）。差は大きさと太さで付ける。エラーの字は `red-900`。
- DADS の決まり: 字は地に対して 4.5:1 以上・線や印は 3:1 以上・フォーカスは内から白 2px＋黒 2px（`--focus-ring` の 1 つ・D-97）・ボタンの高さ 56px / 48px（作り直した運営者の画面は 48px）。字は Noto Sans JP（400 / 700）。
- Blade＋Alpine.js。Livewire は入れない（D-22）。状態を変える操作は POST → リダイレクト → GET（PRG）。例外: メニューの並び順の保存は fetch（D-59）。
- Alpine は版を固定した 1 ファイルを `public/js/vendor/` に置く（CDN から読まない）。ロジックは `public/js/` の `Alpine.data()` に集め（共通の部品は `app.js`、画面ごとの大きい部品は別のファイル。全部の画面で、Alpine より前に読む）、`x-data` には名前だけ書く。
- `fetch(` は完了画面の読み直しと、メニューの並び順の保存の 2 か所だけ（D-59）。
- 説明文は原則ゼロ。補足は ⓘ。
- 画面を変えたら、本物の URL をブラウザで開いて目で確かめる。灰色の字の数も数える。

## ドキュメント

- ドキュメント係は `doc-keeper`（`.claude/agents/doc-keeper.md`）。受け持ちは `docs/progress.md`・設計書・`docs/plan/`・`docs/ops/`・README・CLAUDE.md。
- PR を作る前に `doc-keeper` を呼び、差分に合わせてドキュメントを直させる。直しはコードと同じ PR に入れる。
- ユーザーが設計を決めたときも `doc-keeper` に設計書を直させる。

## レビュー

- 自分が実装した PR は毎回、独立したエージェントにレビューさせる。判定を自分で上書きしない。
- レビューの人数は影響の大きさで分ける（ユーザーの決定 2026-12-07・D-61）。
  - お金・注文・決済・返金・ログインと認可・店の分け（`BelongsToKitchen`）・デプロイ（`scripts/deploy/`・`.github/`）・migration・秘密の扱いに触れる PR: 今まで通り 3 人（正確性・堅牢性・範囲）。
  - それ以外（画面の見た目・字・小さい直し）: 1 人。
- 指摘の直しが LOW だけなら、確かめのレビューはやり直さない。MEDIUM 以上を直したときだけ、見つけた係に確かめさせる。
- 新しい CRITICAL / HIGH が 0 ならマージしてよい。LOW は記録だけ。
- 横展開は `rg --hidden` で探す（`--hidden` が無いと `.claude/`・`.github/` が外れる）。
