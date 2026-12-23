# ひるたす（hirutasu）

工事の現場に貼った QR から、作業員が弁当を前払いで注文するサービス。
PHP 8.5・Laravel 13・MySQL 8.4。

## 資料

- 設計書: `docs/handover/design.md`
- 作業の決まり: `CLAUDE.md`

## 手元の始め方

要るのは Docker だけ。PHP・Composer・Node を手元の PC に入れなくてよい。
PHP・composer・artisan のコマンドは、必ず入れ物の中で叩く。

```sh
# 1. 入れ物を組み立てて、DB を起こす
docker compose build
docker compose up -d --wait db

# 2. 中身を入れる（初回だけ。composer install・.env の用意・key:generate・migrate）
docker compose run --rm app composer setup

# 3. 画面を起こす（http://127.0.0.1:8000）
docker compose up -d
```

`.env` はコミットしない。

手元のエラーの画面（`APP_DEBUG=true`）は CSP で崩れて出るので、エラーの中身は `storage/logs/laravel.log` で読む。

PII の鍵（`.env` の `PII_ENCRYPTION_KEY` と `PII_INDEX_KEY`）は、次のコマンドを 2 回叩いて、別の値を 1 つずつ入れる: `docker compose run --rm app php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`

`hirutasu_test` が無いと言われたら、`docker compose down -v` で DB の volume を消してから、もう一度起こす（手元の DB の中身は消える）。
テストの DB は、DB の volume を最初に作るときにしか作られないため。

### 見本の注文

弁当屋の「今日」（/kitchen）と「明日」（/kitchen/tomorrow）に数を出す見本を入れる。手元の `SampleOrdersSeeder` は `APP_ENV=local` でなければ止まる。

```sh
docker compose run --rm app php artisan db:seed --class=SampleOrdersSeeder
```

見本専用の店（`sample-shop@example.test`／`password`）に、今日と明日のうち、まだ見本の注文が無い日の分を足す。ログインは http://127.0.0.1:8000/kitchen/login。何度流しても、同じ日の分は増えない。
新しい端末（ブラウザ）で入ると、パスワードの後に 6 桁の確認コードを聞く（D-105）。手元はメールを送らず、`storage/logs/laravel.log` に本文が出る。
次の日に流すと、今日の数は前の日に「明日」として入れた分のまま。明日の生姜焼き弁当の「残り 3 食」は、流してから 10 分の間だけ（決済中の 1 件の期限が切れると 5 食に戻る）。

本番の見せる店（三村商店・id 2）にも、見本の PAID の注文を入れる seeder がある（設計書 D-70）。サーバーでの artisan なので、流す前にユーザーの承認を得る。

```sh
cd ~/web/hirutasu && /usr/local/php/8.5/bin/php artisan db:seed --class=KitchenShowcaseOrdersSeeder --force
```

今日（お弁当の日なら）・次のお弁当の日・その次のお弁当の日のうち、注文（本物も含む）がまだ 1 件も無い日にだけ足す。同じ日に流し直しても増えず、後の日に流すと新しい日の分だけ増える。上限のある品目は上限の半分までしか使わない。見本の印は `stripe_account_id='acct_hirutasu_sample'`。入れた見本は消さない。
発注の知らせ（`hirutasu:cutoff`）は見本の注文を数えない。見本は店の画面の数にだけ入るので、まだ締めていない日に流すと、画面とメールの数がずれる。見本だけの日はメールを送らない。

## 確かめ

コミットの前に回す。整形の検査 → 使っていない変数 → 依存の過不足 → 静的解析（使っていないメソッドなども） → テストの順に走る。

```sh
docker compose run --rm app composer check
```

テストは DB の `hirutasu_test` を使う（SQLite は使わない）。

Blade・JS・CSS の整形は別の入れ物で回す（`composer check` と CI には入らない）。対象と外す物は `tools/format/format.sh` の頭。

```sh
# 整える（ファイルを書き換える）
docker compose run --rm format

# そろっているかだけを見る
docker compose run --rm format --check
```

## CI

GitHub Actions（`.github/workflows/ci.yml`）が、PR ごとと main への push で回る。
手元と同じ入れ物（`compose.yaml` の `app` と `db`）を使い、次の順に走る。

1. 秘密の検出（gitleaks）。全部の履歴を調べる。設定は `.gitleaks.toml`
2. 整形の検査・使っていない物の検査・静的解析・テスト（`composer check`）

手元で同じことを叩くには、次のとおり。

```sh
# 整形の検査・使っていない物の検査・静的解析・テスト
docker compose run --rm app composer check

# 秘密の検出（全部の履歴。--redact でログに秘密の値を出さない）
docker run --rm -v "$PWD:/repo" \
  zricethezav/gitleaks:v8.30.1@sha256:c00b6bd0aeb3071cbcb79009cb16a60dd9e0a7c60e2be9ab65d25e6bc8abbb7f \
  git --config /repo/.gitleaks.toml --redact --no-banner --no-color --verbose /repo
```

gitleaks は、リポジトリの元の作業ツリーで叩く（git の worktree の中では、入れ物から履歴が見えない）。
出力が `0 commits scanned.` なら、何も調べられていない。
