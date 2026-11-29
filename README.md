# 昼タス（hirutasu）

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

# 2. 中身を入れる（初回だけ）
docker compose run --rm app composer install
cp .env.example .env
docker compose run --rm app php artisan key:generate
docker compose run --rm app php artisan migrate

# 3. 画面を起こす（http://127.0.0.1:8000）
docker compose up -d
```

`.env` はコミットしない。

## 確かめ

コミットの前に回す。整形の検査 → 静的解析 → テストの順に走る。

```sh
docker compose run --rm app composer check
```

テストは DB の `hirutasu_test` を使う（SQLite は使わない）。
