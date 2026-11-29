# 引き継ぎ材料: 技術構成・インフラ構成（担当 tech-infra・2026-11-28）

> 対象: 昼タス（弁当の QR 注文）を新しいリポジトリで作り直す。Atlas（`C:/Users/yuuki_okubo/dev/atlas-workspace`）は読むだけ。
> 出典は `file:line`。リポジトリ内のパスは atlas-workspace からの相対。メモリは `memory/<名前>.md`
> （`C:/Users/yuuki_okubo/.claude/projects/C--Users-yuuki-okubo-dev-atlas-workspace/memory/`）。
> 確かめていないことは「未確認」と書く。数は数えた値か、出典の記載かを分けて書く。
> ユーザーの決定（2026-11-26〜28）と古い docs が食い違うところは、ユーザーの決定を正にする。

---

## 0. 結論の先出し（新しいリポジトリの案）

| 層 | 案 | 今の Atlas との差 |
|---|---|---|
| 言語 | TypeScript（フルスタック） | 同じ |
| 画面・API | Next.js（App Router）1 パッケージ。API は tRPC を route handler で in-process に組む | Atlas は `frontend/` と `backend/` の 2 パッケージを `file:` でつなぐ。これをやめて 1 つにする |
| DB | PostgreSQL（Supabase・東京・**新しいプロジェクト**）＋ Prisma 7（driver adapter `@prisma/adapter-pg`） | Supabase は今 5 サービスと共用。新しく分ける |
| 認証 | Supabase Auth（email＋password）。使うのは運営者と弁当屋のオーナーだけ。QR の注文者は認証なし | 同じ部品。ただし弁当屋は自分で登録する（Atlas は招待コードだけ・公開の signUp なし） |
| 認可 | アプリ層の判定（ロール 3 つ＋「自分の kitchen」）＋ RLS は kitchen 単位の網（採否は未決） | Atlas の「アンカー×組織×ロール」ACL・テナント・Membership は持ち込まない |
| 決済 | Stripe Checkout（ホスト型）。運営の Stripe アカウント 1 つで受ける。Connect は使わない | `STRIPE_TENANT_ID` は不要（テナントが無い） |
| メール | Resend（東京の送信リージョン）。発注メール・登録の知らせ・運用アラート・Supabase Auth の SMTP | 新しい Resend アカウントと送信ドメイン |
| レート制限 | Upstash Redis（東京）＋ `@upstash/ratelimit` | 同じ |
| 定期実行 | Vercel Cron（締め・期限切れの片付け・呼び名の消去） | 5 本 → 3 本（Atlas 専用の 2 本を落とす） |
| 写真 | 当面は DB（bytes・1 枚 1MB）か Supabase Storage（東京）。未決 | Atlas は DB |
| リアルタイム | 持たない（ポーリング） | ws-server・ioredis・`ws` は持ち込まない |
| ホスティング | Vercel（関数は `hnd1`＝東京）。**新オーナーのチーム（Pro）** に新しいプロジェクト | Atlas は元の開発者のチーム |

---

## 1. 今の構成の一覧（版・役割・出典）

### 1-1. 実行環境・言語

| 項目 | 値 | 役割 | 出典 |
|---|---|---|---|
| Node.js | `22`（`.nvmrc`） | CI・ws-server イメージの版 | `.nvmrc:1`、`.github/workflows/ci.yml:85`（`node-version-file: .nvmrc`）、`backend/Dockerfile:15,29`（`node:22-slim`）、`infra/ws-server/Dockerfile:5` |
| `engines` | 書いていない | — | `frontend/package.json`・`backend/package.json` に `engines` の行なし（grep 0 件） |
| 手元の Node | `v24.5.0`（この PC の `node -v`） | `.nvmrc` の 22 と食い違う | 実測 2026-11-28 |
| Vercel の Node の版 | 未確認（`frontend/vercel.json` に書いていない・プロジェクト設定側） | — | `frontend/vercel.json:1-30` |
| TypeScript | `^5.7.0`（入っている版 5.9.3） | 全コード | `frontend/package.json:45`・`backend/package.json:113`、`node_modules` 実測 |
| モジュール形式 | ESM（`"type": "module"`）。backend は NodeNext で `.js` 拡張子の相対 import | — | `frontend/package.json:5`・`backend/package.json:54`・`frontend/next.config.mjs:10-15` |
| Python | 3.12（E2E だけ） | Playwright（Python 版）で E2E | `.github/workflows/ci.yml:420,426` |

### 1-2. 主要な依存（宣言の範囲と、入っている版）

入っている版は `node_modules/<pkg>/package.json` を 2026-11-28 に読んだ値。

**frontend（`@koji/frontend`）**

| パッケージ | 宣言 | 入っている版 | 役割 | 出典 |
|---|---|---|---|---|
| next | `^15.1.0` | 15.5.20 | 画面・route handler・cron の入口 | `frontend/package.json:25` |
| react / react-dom | `^19.0.0` | 19.2.7 | 画面 | `frontend/package.json:27-28` |
| @trpc/client | `^11.0.0` | 11.18.0 | API 呼び出し（`httpBatchLink`＋`wsLink` を `splitLink` で振り分け） | `frontend/package.json:23`、`frontend/src/core/trpc/client.ts:4,39-45` |
| @supabase/supabase-js | `^2.110.8` | 2.110.8 | ログイン（`signInWithPassword`・`onAuthStateChange`・`signOut` の 3 つだけ使う） | `frontend/package.json:22`、`frontend/src/core/auth/LoginForm.tsx:124`、`AuthBootstrap.tsx:29`、`AppLayout.tsx:80` |
| qrcode-generator | `^2.0.4` | 2.0.4 | QR の印刷 | `frontend/package.json:26` |
| fflate | `^0.8.3` | 未確認 | 圧縮（用途は未確認） | `frontend/package.json:24` |
| read-excel-file | `^9.3.10` | 未確認 | Excel の取り込み（Atlas の工程・名簿向けと推定。未確認） | `frontend/package.json:29` |
| @koji/backend | `file:../backend` | — | backend を TS ソースのまま取り込む（`transpilePackages`） | `frontend/package.json:21`、`frontend/next.config.mjs:6` |
| UI ライブラリ | なし（MUI・Tailwind なし）。自前の `src/ui` と `globals.css`（1,793 行） | — | — | `frontend/package.json:20-30`、`frontend/src/ui/`、`wc -l frontend/src/app/globals.css` |

**backend（`@koji/backend`）**

| パッケージ | 宣言 | 入っている版 | 役割 | 出典 |
|---|---|---|---|---|
| @prisma/client / prisma / @prisma/adapter-pg | `^7.8.0` | 7.8.0 | ORM・migration・pg の driver adapter | `backend/package.json:89-90,111` |
| pg | `^8.13.0` | 8.22.0 | Postgres 接続（pool `max: 5`・`connectionTimeoutMillis: 10_000`） | `backend/package.json:97`、`backend/src/db.ts:40` |
| @trpc/server | `^11.18.0` | 11.18.0 | API | `backend/package.json:91` |
| zod | `^4.4.3` | 4.4.3 | 入出力の検証・env の検証 | `backend/package.json:100`、`backend/src/platform/config/env.ts:6` |
| stripe | `^23.0.1` | 23.0.1 | Checkout Session・返金・Webhook の署名検証。`apiVersion` は書いていない（SDK の既定に従う） | `backend/package.json:98`、`backend/src/apps/bento/stripe-gateway.ts:74,83,133` |
| jose | `^6.2.3` | 6.2.3 | JWT の検証（JWKS・RS256／ES256 だけ許す） | `backend/package.json:96`、`backend/src/server/auth/jwt.ts:4,12` |
| @upstash/redis / @upstash/ratelimit | `^1.40.0` / `^2.2.0` | 1.40.0 / 2.2.0 | レート制限 | `backend/package.json:92-93` |
| ioredis / ws | `^5.11.1` / `^8.21.0` | 5.11.1 / 8.21.0 | チャットのリアルタイム（ws-server・Redis pub/sub）。本番は未デプロイ | `backend/package.json:95,99`、`docs/tech-stack.md:91` |
| dotenv | `^17.0.0` | 17.4.2 | 手元・スクリプトの env | `backend/package.json:94` |
| tsx | `^4.19.0` | 4.22.5 | スクリプト実行・dev-server | `backend/package.json:112` |
| 画像処理の依存 | なし（sharp 等を足さない）。JPEG の区切りを読んで作り直す自前実装 | — | — | `backend/src/server/bento-menu-jpeg.ts:1-16` |

**開発の道具（両方）**

| 道具 | 宣言 | 入っている版 | 出典 |
|---|---|---|---|
| vitest | `^3.0.0` | frontend 3.2.7 / backend 3.2.6 | `frontend/package.json:47`・`backend/package.json:115` |
| @testing-library/react / jsdom | `^16.1.0` / `^25.0.0` | 16.3.2 / 25.0.1 | `frontend/package.json:34,42` |
| eslint（flat config）＋ typescript-eslint | `^9.x` / `^8.x` | eslint 9.39.5 | `frontend/package.json:40,46`・`backend/package.json:108,114`、`frontend/eslint.config.mjs`・`backend/eslint.config.mjs` |
| prettier | `3.10.1`（固定） | 3.10.1 | `frontend/package.json:44`・`backend/package.json:110`、設定は `.prettierrc.json`（`printWidth: 120`・`endOfLine: auto`） |
| knip | `^6.45.1` | 6.45.1 | `frontend/package.json:43`・`backend/package.json:109` |
| dependency-cruiser | `^18.0.0` | 18.2.0 | `frontend/package.json:39`・`backend/package.json:107`、`frontend/.dependency-cruiser.mjs`・`backend/.dependency-cruiser.cjs` |
| Playwright（Python） | `playwright==1.55.0`（pin） | — | `.github/workflows/ci.yml:426`、`frontend/e2e/bento-uat.py`・`ui-checks.py` |
| CI の DB・Redis | `postgres:16` / `redis:7` | — | `.github/workflows/ci.yml:232,245,345` |

### 1-3. インフラ（本番）

| 部品 | 今の使い方 | 出典 |
|---|---|---|
| Vercel | Next.js・API・cron。関数のリージョン `hnd1`。backend を `npm --prefix ../backend ci && prisma:generate` してから build。チーム `tetsuya-chibas-projects`（元の開発者）・プロジェクト `atlas`・本番の env 24 個（2026-11-05 の記録） | `frontend/vercel.json:4-7`、`docs/developer-handover.md:33,60` |
| Vercel のデプロイ権限 | kogasura（大久保さん）のマージは「Deployment was blocked」。本番に出るのは千葉さんのマージ | `memory/vercel-deploy-blocked-for-kogasura.md:11-23` |
| Supabase | Postgres・Auth（東京）。プロジェクト `ugrahnnstzbggmpfwwgk` は **Atlas 専用ではなく 5 サービスと共用**。Data API が出しているのは `tapp, elearning, roleplay, ozman, compas` で `public`（Atlas）は出していない。`auth.users` と Auth の設定も共用。`disable_signup: false` | `memory/supabase-project-shared.md:11-16`、`docs/runbook-production-env.md:115` |
| DB 接続 | ランタイムは `atlas_app`（`rolbypassrls = false`）で pooler 経由。migration は所有者 `postgres` の Session pooler（5432）。直結は IPv6 のみ・Transaction pooler（6543）は DDL 不可。TLS はルート CA の PEM（`DATABASE_CA_CERT`）で検証・接続文字列に `sslmode` を書かない | `docs/detailed-design-security.md:74`、`.github/workflows/db-migrate.yml:12-15`、`docs/runbook-production-env.md:19`、`backend/src/db.ts:7-28` |
| DB の接続上限 | session mode の pool_size 15。2026-09-14 に枯渇した前例 → 1 関数 `max: 5`・決済代行の呼び出し中にトランザクションを持たない | `backend/src/db.ts:33-40`、`docs/app-bento.md:579` |
| Upstash Redis（東京） | レート制限（`RATELIMIT_MODE=upstash`）。届かないときは通す（fail-open）。ただし写真の配信だけは 503（fail-closed） | `docs/runbook-production-env.md:30-31` |
| Resend | 業務メール（発注メール・アラート）。送信リージョン東京（`ap-northeast-1`）。API 経路 `api.resend.com` の所在は未確認 → 機微を載せない方針 | `docs/tech-stack.md:93` |
| Stripe | 現場の QR 注文の決済。**今はサンドボックス（`STRIPE_TEST_KEY_IN_PRODUCTION=on`）で本番に載っている** | `docs/developer-handover.md:16`、`docs/runbook-production-env.md:34` |
| Cloudflare | `atlashub.jp` の DNS（プロキシ OFF）・Email Routing（`ops@atlashub.jp` → 元の開発者へ転送） | `docs/tech-stack.md:87`、`docs/developer-handover.md:39` |
| ドメイン | `atlashub.jp`（ムームードメイン・登録者は元の開発者の個人名義・期限 2027-07-31）。本番の正は `https://www.atlashub.jp`（apex は 308 で `www` へ） | `docs/developer-handover.md:40`、`docs/runbook-production-env.md:32` |
| ws-server | 未デプロイ。チャットは 4 秒ポーリング。`backend/Dockerfile`・`infra/ws-server/Dockerfile`・`railway.json` は用意だけ | `docs/tech-stack.md:91`、`docs/developer-handover.md:17`、`railway.json:1-11` |
| AWS（CDK） | `infra/` に資産として保持。デプロイしていない | `docs/developer-handover.md:19`、`docs/tech-stack.md:100` |

### 1-4. 定期実行（Vercel Cron・5 本）

| パス | 間隔（UTC） | 中身 | 出典 |
|---|---|---|---|
| `/api/cron/alerts` | `*/15 * * * *` | 締めリマインド（F-59・発注元の会社向け） | `frontend/vercel.json:10-11`、`frontend/src/app/api/cron/alerts/route.ts:1` |
| `/api/cron/bento-cutoff` | `*/15 * * * *` | 締切を過ぎたサイクルの自動締め → 弁当屋へ発注メール | `frontend/vercel.json:14-15`、`.../bento-cutoff/route.ts:1-4` |
| `/api/cron/bento-guest-sweep` | `*/15 * * * *` | QR 注文の期限切れの片付け・返金の拾い直し | `frontend/vercel.json:18-19`、`.../bento-guest-sweep/route.ts:1` |
| `/api/cron/stale-participation` | `15 18 * * *`（03:15 JST） | 期限切れの参加（Membership）の片付け | `frontend/vercel.json:22-23`、`.../stale-participation/route.ts:1-4` |
| `/api/cron/bento-guest-nickname-purge` | `45 18 * * *`（03:45 JST） | 呼び名を 90 日で消す | `frontend/vercel.json:26-27`、`docs/app-bento.md:630` |

- 保護: `CRON_SECRET` の Bearer。未設定なら 503 で何もしない（fail-closed）。本番で 12 日間止まった前例（2026-08-17 発覚） — `docs/runbook-production-env.md:9-11,26`
- 心拍: 最後に成功した時刻を記録し、通常リクエストの経路から古さを見る — `backend/src/server/cron-heartbeat.ts:1-20`
- 予算: 各 route に `maxDuration`（60〜120 秒）と打ち切り時刻の計算 — `frontend/src/app/api/cron/*/route.ts`（例 `bento-guest-sweep/route.ts:23,56`）
- 15 分ごとの cron は Vercel の Hobby では動かない（Pro 以上） — `docs/developer-handover.md:53`（Vercel Docs を引いた記載・ここでは未確認）

### 1-5. 公開の入口（認証なし）

| 入口 | 中身 | 出典 |
|---|---|---|
| `/g/[token]` | QR の注文画面（G-01） | `frontend/src/app/g/[token]/page.tsx` |
| `/g/order/[accessToken]` | 注文完了・取消（G-02/G-03）。トークンは端末の localStorage にも残す | `frontend/src/app/g/order/[accessToken]/page.tsx`、`frontend/src/core/bento/guest-recent-orders.ts:1,29` |
| `/g/legal`・`/g/privacy` | 特商法の表記・プライバシー | `frontend/src/app/g/legal/page.tsx`・`privacy/page.tsx`、`docs/app-bento.md`（§11-7） |
| `/api/stripe/webhook` | 署名を生の body で検証。4xx は署名不正だけ。他の決済の通知も 200 で無視。`maxDuration = 30` | `frontend/src/app/api/stripe/webhook/route.ts:1-16` |
| `/api/bento/menu-image/<tenantId>.<publicKey>` | 品目の写真。`Cache-Control: public, max-age=31536000, s-maxage=86400, immutable` | `frontend/src/app/api/bento/menu-image/[token]/route.ts:4-14,71` |

### 1-6. セキュリティの部品（`backend/src/platform`・`core`）

| 部品 | 中身 | 出典 |
|---|---|---|
| `platform/crypto` | AES-256-GCM（ランダム IV・`v1:<iv>:<tag>:<cipher>`）＋ HMAC-SHA256 の blind index。鍵は 2 本（暗号・索引）・base64 32 byte。純関数で `node:crypto` だけに依存 | `backend/src/platform/crypto/pii-crypto.ts:1-40`、`backend/src/platform/config/env.ts:10-13,32-33` |
| 鍵の扱い | Vercel の Sensitive env は読み戻せない。控えを失い（#923）、本番の関数から書き出して保管し直した前例。KMS は未配線 | `docs/detailed-design-security.md:56-68` |
| 監査 | `AuditLog`（`tenantId`・`actorId`＝`User` への FK 必須・`action`・`targetType/Id`・`metadata`）。書き込みはベストエフォート（失敗しても本処理を止めない） | `backend/prisma/schema.prisma:641-660`、`backend/src/core/audit/write.ts:1-5` |
| 監査の弱点（QR） | ゲスト・Webhook を実行者にできない → OWNER_ADMIN を実行者にし `metadata.actorKind` に `GUEST` / `WEBHOOK` | `docs/app-bento.md:605` |
| RLS | `SET LOCAL app.current_tenant_id`（トランザクション内）＋ RLS 対象ロールで接続。本番で効いている（2026-09-02 確定） | `docs/detailed-design-security.md:72-74,105-111` |
| 認証 | OIDC JWT を `jose` で検証（issuer・JWKS・aud・exp・alg は RS256/ES256）。`AUTH_MODE="cognito"` は名前だけ残り中身は Supabase | `backend/src/server/auth/jwt.ts:1-12`、`docs/tech-stack.md:21` |
| アカウントの作り方 | 運営が pending User を作り、招待コード（24 byte・HMAC で保存・14 日）で Supabase の sub に結ぶ。公開の signUp は無い | `backend/src/server/auth/claim-code.ts:1-15`、`frontend/src/core/auth/ClaimForm.tsx:5` |
| QR のトークン | `<tenantId>.<24 byte の base64url>`。ハッシュだけ保存 | `backend/src/apps/bento/guest-token.ts:9-46`、`docs/app-bento.md:602` |
| レート制限の枠 | 未ログイン IP 300/分・ログイン済み 600/分・QR 1,200/分・完了画面 120/分・写真 IP 600/分・写真ごと 60/分・写真全体 300/分 | `backend/src/platform/ratelimit/policies.ts:11,14,32,38,51,67,81` |
| env の一括検証 | Zod の `serverEnvSchema`。本番だけ `CRON_SECRET` 必須・本番で `RATELIMIT_MODE=memory` を拒む・Stripe があるなら upstash 必須 | `backend/src/platform/config/env.ts:22-79,91,173,197` |

### 1-7. 写真の置き場（今）

- 表 `menu_item_images` に bytes で持つ。1 品目 1 枚・1MB まで・形式は jpeg/png/webp（新しく保存するのは jpeg だけ）・`publicKey`（24 byte の乱数）を差し替えのたびに作り直す — `backend/prisma/schema.prisma:914-929`
- 理由: env・バケットを増やさない／東京の Postgres で P-4・C-4 を満たす／量が小さい。量が増えたら Supabase Storage へ移す — `docs/tech-stack.md:98`
- 本番で `RATELIMIT_MODE` を入れるまで写真の配信は 404 — `docs/runbook-production-env.md:30`

### 1-8. 規模の参考（数えた値）

- Prisma のモデル 55 個（`grep -c "^model " backend/prisma/schema.prisma`）・migration 55 本（`backend/prisma/migrations` の 56 項目から `migration_lock.toml` を除く。最新は `20261126150000_bento_menu_item_image`）
- テストの件数（backend 1697 passed / 811 skipped・frontend 1591 passed）は `CLAUDE.md` の記載。今回は走らせていない（未実測）

---

## 2. 環境変数の一覧

印: ●＝昼タスに要る／△＝形を変えて要る／×＝要らない（Atlas のためだけ）。出典は特記のない限り `backend/src/platform/config/env.ts` の行と `docs/runbook-production-env.md` の行。

| キー | 今の役割 | 印 | 新しいリポジトリでの扱い | 出典 |
|---|---|---|---|---|
| `DATABASE_URL` | ランタイムの DB 接続（`atlas_app`・pooler） | ● | 新しい Supabase のアプリ用ロール（RLS を bypass しない） | env.ts:25、runbook:17 |
| `DIRECT_URL` | migration 用（所有者・Session pooler 5432） | ● | 同じ考え方。CI の environment Secret に置く | env.ts:26、runbook:18 |
| `DATABASE_CA_CERT` | DB の TLS をルート CA で検証（無いと本番で throw） | ● | そのまま。改行を含むので Vercel では自動で Sensitive になる | env.ts:30、runbook:19,45 |
| `SHADOW_DATABASE_URL` | `migrate dev` の shadow DB | ● | 手元だけ | env.ts:31、`backend/.env.example:17` |
| `PII_ENCRYPTION_KEY` / `PII_INDEX_KEY` | フィールド暗号化と blind index の鍵 | △ | 呼び名・オーナーの連絡先を暗号化するなら要る。blind index を使わないなら索引鍵は不要。**控えの置き場を最初に決める** | env.ts:32-33、runbook:20 |
| `NEXT_PUBLIC_SUPABASE_URL` / `NEXT_PUBLIC_SUPABASE_ANON_KEY` | ブラウザのログイン。ビルド時に埋め込み | ● | 新しいプロジェクトの値。キーの名前は Supabase の新しい publishable key に寄せるかは未確認 | runbook:21 |
| `AUTH_MODE` | `cognito`（中身は Supabase）／`stub` | △ | 名前を `supabase` 等の正しい名前に直す。stub は手元・E2E だけ | env.ts:34、runbook:22 |
| `NEXT_PUBLIC_AUTH_MODE` | 画面側の stub 切り替え | △ | 同上 | `frontend/.env.example:26` |
| `AUTH_JWT_ISSUER` / `AUTH_JWT_AUDIENCE` / `AUTH_JWT_JWKS_URL` | JWT 検証 | ● | 新しいプロジェクトの issuer（`https://<ref>.supabase.co/auth/v1`）等 | env.ts:35-37 |
| `MAIL_MODE` | `console`（既定・送らない）／`resend` | ● | 既定が「送らない」で本番に気づかない前例 → 本番は必須にする案 | env.ts:38、runbook:23 |
| `RESEND_API_KEY` / `MAIL_FROM` | 送信 | ● | 新しい Resend アカウント・送信ドメイン。キーは送信だけの権限・ドメインを絞る | env.ts:39-40、runbook:24 |
| `MAIL_TIMEOUT_MS` | 1 通の上限（既定 10 秒） | ● | そのまま。cron の予算と対 | env.ts:65、runbook:25 |
| `CRON_SECRET` | cron の Bearer | ● | そのまま（本番で必須） | env.ts:61,91、runbook:26 |
| `ALERT_EMAIL` / `ALERT_MIN_INTERVAL_MS` | 運用アラートのメール | ● | そのまま。宛先は運営者 | env.ts:62-63、runbook:27-28 |
| `RATELIMIT_MODE` | `upstash`／`memory`／未設定＝制限なし | ● | 本番は必須にする（未設定で公開の入口が開かない今の柵を残す） | env.ts:45、runbook:30 |
| `UPSTASH_REDIS_REST_URL` / `UPSTASH_REDIS_REST_TOKEN` | Upstash | ● | 新しいデータベース（東京） | env.ts:46-47、runbook:31 |
| `STRIPE_SECRET_KEY` | Stripe の鍵（制限付き `rk_live_` を想定） | ● | 運営の Stripe アカウントの鍵 | env.ts:69、runbook:32 |
| `STRIPE_WEBHOOK_SECRET` | Webhook の署名秘密 | ● | そのまま | env.ts:70 |
| `STRIPE_TENANT_ID` | 決済を受けるテナントを 1 つに縛る柵 | × | テナントが無いので不要 | env.ts:71、`docs/app-bento.md:597` |
| `APP_BASE_URL` | 決済画面の戻り先のオリジン | ● | 新しいドメイン | env.ts:73、runbook:32 |
| `STRIPE_PAYPAY` | `on` で PayPay を許す | ● | 運営のアカウントで PayPay の審査が要る（未決） | env.ts:75、runbook:33 |
| `STRIPE_TEST_KEY_IN_PRODUCTION` | 本番でテスト鍵を許す（通し試験用） | △ | 新しいリポジトリでは要らない案（Preview とテスト鍵で試す）。持つなら同じ柵 | env.ts:77、runbook:34 |
| `NEXT_PUBLIC_WS_URL` | ws-server の宛先 | × | リアルタイムを持たない | runbook:29 |
| `REDIS_URL` | pub/sub（ws-server） | × | 同上 | env.ts:41、runbook:35 |
| `VERCEL_ENV` / `NODE_ENV` | Vercel が入れる | ● | そのまま読む | env.ts:24,60 |
| `PORT` / `WS_PORT` | dev-server・ws-server | × | 1 パッケージの Next.js なら不要 | grep `process.env` 集計 |
| `RUN_DB_TESTS` | 実 DB テストを走らせるか | ● | 考え方は残す（下 §5） | grep 集計（78 か所） |
| `UPDATE_PROC_SNAPSHOT` | procedure 一覧のスナップショット更新 | △ | 公開 API の一覧を固定するなら残す | grep 集計 |

- 新しく要りそうなもの（Atlas に無い・案）: Supabase の service role key（サーバー専用。弁当屋の登録・運営者の作成を管理 API でするなら要る・未決）、運営者への登録の知らせの宛先（`ALERT_EMAIL` と分けるかは未決）、写真を Storage に置くならバケット名。
- Sensitive の区分は今の規約を持っていく: 鍵・トークン・接続文字列は Sensitive／モード・宛先・フラグは Sensitive にしない（読み戻せなくなる） — `docs/runbook-production-env.md:37-49`

---

## 3. そのまま使う／変える／要らない

### 3-1. そのまま使う

| もの | 理由 | 出典 |
|---|---|---|
| TypeScript・Next.js（App Router）・tRPC・Prisma・PostgreSQL | 今の規約（tRPC の 3 点整合・migration の冪等）がこの組み合わせ前提で、実績がある | `docs/tech-stack.md:62-63` |
| Prisma 7 の driver adapter＋ pg の pool 上限（`max: 5`・接続待ち 10 秒） | pooler の 15 接続を枯らした前例への答え | `backend/src/db.ts:33-40` |
| DB の TLS（ルート CA の PEM・`sslmode` を書かない） | Supabase の CA は Node の既定に無い。`sslmode` は CA を上書きする | `backend/src/db.ts:7-28` |
| Zod の env 一括検証と「本番だけ必須」の柵 | 設定漏れで 12 日止まった前例 | `backend/src/platform/config/env.ts:1-5,91` |
| `platform/crypto` の AES-256-GCM（呼び名・オーナーの連絡先） | 純関数で依存なし。持っていきやすい | `backend/src/platform/crypto/pii-crypto.ts:1-40` |
| QR・完了画面のトークン（192 bit の乱数・ハッシュだけ保存） | 推測できない・再発行で無効化できる | `docs/app-bento.md:602` |
| Stripe Checkout のホスト型・`expires_at` を明示・`idempotencyKey`・注文 ID で Webhook を引く・状態遷移で冪等・呼び出し中にトランザクションを持たない・advisory lock で上限を再判定 | 独立レビューを 3 巡して成立した形 | `docs/app-bento.md:495-579`、`backend/src/apps/bento/stripe-gateway.ts:6,74-136` |
| Webhook の返し方（4xx は署名不正だけ・他の決済は 200 で無視） | 4xx が続くと Stripe がエンドポイントを止める | `frontend/src/app/api/stripe/webhook/route.ts:1-10` |
| Upstash のレート制限と枠の考え方（公開の入口は数えずに開けない） | QR は現場に貼る＝URL は実質公開 | `docs/app-bento.md:600`、`backend/src/platform/ratelimit/policies.ts` |
| Vercel Cron＋`CRON_SECRET`（fail-closed）＋心拍＋`maxDuration` の予算 | 静かに止まる前例への答え | `backend/src/server/cron-heartbeat.ts:1-20`、`docs/runbook-production-env.md:60-74` |
| Resend（送信リージョン東京）・`after()` で送信完了を待つ | Vercel はレスポンス後に凍結しうる | `docs/tech-stack.md:93-94` |
| 写真の JPEG の作り直し（EXIF の撮影位置を落とす・依存なし） | 店の写真に位置が残らない | `backend/src/server/bento-menu-jpeg.ts:1-16` |
| 写真の配信の Cache-Control（URL の秘密を差し替えで作り直す＋immutable） | CDN に任せて DB を叩かない | `frontend/src/app/api/bento/menu-image/[token]/route.ts:4-14,71` |
| vitest・eslint（flat）・prettier（固定版・120 桁）・knip・dependency-cruiser | 今の CI の検査そのもの | `.github/workflows/ci.yml:89-120` |
| Playwright の E2E（版を pin・OS を pin） | `ubuntu-latest` が 26.04 になり毎晩赤だった前例 | `.github/workflows/ci.yml:330-334,424-426` |
| migration を main へのマージで当てる形（environment Secret・main に絞る・直列・既定は確認だけの手動実行） | 手で SQL を貼っていた前例への答え | `.github/workflows/db-migrate.yml:1-60` |

### 3-2. 変える

| もの | 今 | 変え方（案） | 理由 |
|---|---|---|---|
| パッケージの形 | `frontend` が `backend` を `file:` で取り込み、`transpilePackages`・`.js`→`.ts` の解決・Vercel の install で backend を別に入れる | Next.js 1 パッケージに API・ドメイン・Prisma を入れる | 組み立てが複雑で CI も 2 回 install する。昼タスは画面と API が 1 つで足りる（`frontend/next.config.mjs:4-17`、`frontend/vercel.json:5`、`.github/workflows/ci.yml:14-17`） |
| 認可 | テナント・Membership・「アンカー×組織×ロール」の ACL・5 段ラッパー・entitlement | ロール 3 つ（運営者・kitchen オーナー・QR の注文者）と「自分の kitchen か」の判定だけ | ユーザー決定（2026-11-28）でテナント・User・所属・ACL を使わない |
| RLS | `app.current_tenant_id` | 使うなら `app.current_kitchen_id`。QR の公開の入口はトークンから kitchen・届け先を引く | テナントが無い。網として残すかは未決（§4-8） |
| 監査 | `actorId` が `User` への FK 必須・テナント軸 | `actorType`（OPERATOR / KITCHEN_OWNER / GUEST / WEBHOOK / SYSTEM）＋ `actorId` は任意 | QR・Webhook を実行者にできず、管理者を借りていた（`docs/app-bento.md:605`） |
| 認証のアカウント作り | 運営が作って招待コード。公開の signUp なし | 弁当屋が自分で signUp（メール確認つき）→「お店を始める」で自動で公開。運営者は手で作る | ユーザー決定（2026-11-26〜27） |
| Supabase Auth のメール | 共用プロジェクトの設定（SMTP は未確認） | 新しいプロジェクトで Resend を SMTP に設定。確認メール・パスワード再設定の文面を日本語に | 自分で登録する流れにはメールが要る。Supabase 既定の送信は試験向けで上限が低い（公式 docs で要確認） |
| 決済の柵 | `STRIPE_TENANT_ID` で受けるテナントを 1 つに縛る | 不要。Webhook は `metadata.orderId` と `livemode` だけを照合 | テナントが無い。お金は運営が受ける（ユーザー決定 2026-11-28） |
| 加算額 | `DropOffPoint.guestMarkup`（拠点ごと） | 届け先（現場）ごとの加算額を運営者が持つ | 運営者が現場と QR を作る（ユーザー決定） |
| 名前 | `AUTH_MODE="cognito"`・`User.cognitoSub`・`supplier`・`@koji/*` | 中身どおりの名前（`supabase`・`authSub`・`kitchen`・`@hirutas/*` 等） | 名前と中身が食い違う（`docs/tech-stack.md:21`）。kitchen はユーザー決定 |
| CI のランナー | 大半のジョブが自宅の self-hosted runner（WSL） | GitHub-hosted を既定にし、課金が問題になってから考える | runner が止まると queued のまま PR を止める（`.github/workflows/ci.yml:58-73`）。新オーナーの環境に runner は無い（未確認） |
| `.claude/rules/coding-rules-by-version.md` | Next.js 16・MUI v7 の雛形のまま（このリポジトリは Next 15・MUI なし） | 新しいリポジトリの実際の版で書き直す | 表の鮮度がそのまま品質（`.claude/rules/coding-rules-by-version.md:7-20`） |
| `.claude/rules/security.md` | 雛形（`lib/encryption.ts`・`createAuditLog()` は実在しない） | 新しいリポジトリの実体（暗号ヘルパー・監査の書き方）に合わせて書く | 規約が実物を指していない（`.claude/rules/security.md:5-14`） |
| `.nvmrc` と手元の Node | `.nvmrc` 22・手元 24.5.0 | 版を 1 つに決め、`engines` も書く | 食い違いがある（§1-1） |

### 3-3. 要らない（Atlas のためだけ）

| もの | 理由 | 出典 |
|---|---|---|
| ws-server・`ioredis`・`ws`・`REDIS_URL`・`NEXT_PUBLIC_WS_URL`・`wsLink`・Dockerfile・`railway.json` | 本番でも未デプロイ。QR の完了画面は自動の再読込、弁当屋の画面もポーリングで足りる | `docs/tech-stack.md:91`、`frontend/src/core/trpc/client.ts:4`、`railway.json` |
| LiveKit・Google Maps・AWS CDK（`infra/`）・`infra-deploy.yml` | 工事のハブのための部品 | `docs/tech-stack.md:18-24,100` |
| テナント・Membership・アンカー・cross-tenant 参加・entitlement（F-44）・マニフェスト | ユーザー決定で使わない | `docs/tech-stack.md:133-153` |
| cron `/api/cron/stale-participation` | Membership の期限切れの片付け | `frontend/src/app/api/cron/stale-participation/route.ts:1-4` |
| cron `/api/cron/alerts`（締めリマインド） | 発注元の会社向け。会社のまとめ注文は今回の範囲の外 | `frontend/src/app/api/cron/alerts/route.ts:1`。範囲外はユーザー決定（2026-11-28） |
| 会社のまとめ注文（`Order`・締めの振り分け・月次の注文書） | 今回の範囲の外（後で考える） | ユーザー決定（2026-11-28）、`docs/app-bento.md:497` |
| `STRIPE_TENANT_ID`・決済の準備状況の画面（テナント単位） | テナントが無い | `docs/runbook-production-env.md:32` |
| `read-excel-file`・`fflate`（用途は未確認） | 昼タスの範囲に Excel の取り込みは無い（要否は未確認） | `frontend/package.json:24,29` |
| docs の数値・指紋の検査（`verify-doc-numbers.py` 等 8 本＋ hook） | Atlas の docs 台帳のための仕組み。新しいリポジトリは docs が小さい | `.github/workflows/ci.yml:590-722`、`.claude/hooks/doc-numbers-push-gate.sh:2-6` |
| OpenSwipe 連携（slug `koji-workspace` / `atlas-bento`） | 発注者への質疑の仕組み。使うかはユーザーが決める（未確認） | `CLAUDE.md`「OpenSwipe 連携」 |
| 既存のデータ | 全部サンプル。引き継がない | ユーザー決定（2026-11-27） |

---

## 4. インフラの案と未決の点

### 4-1. Vercel

- **新オーナー（大久保さん）のチームに新しいプロジェクトを作る。** Atlas のチームでは kogasura のマージがデプロイされない — `memory/vercel-deploy-blocked-for-kogasura.md:11-23`
- プラン: 15 分ごとの cron が要るので Pro 以上 — `docs/developer-handover.md:53`（Vercel Docs の記載を引いたもの。料金・制限は未確認）
- 関数のリージョンを `hnd1` に固定（`vercel.json` の `regions`） — `frontend/vercel.json:4`
- Preview のデプロイは Stripe のテスト鍵・別の Supabase（または同じプロジェクトの別ブランチ）に向ける。本番の DB に Preview を向けない（案・未決）
- 未決: Preview 用の DB をどう用意するか（Supabase のブランチ機能・2 つ目のプロジェクト・手元だけ）

### 4-2. Supabase（新しいプロジェクト・東京）

- リージョン `ap-northeast-1`（東京）。Atlas の共用プロジェクトは使わない（5 サービスと `auth.users` を共用・公開サインアップが開いている） — `memory/supabase-project-shared.md:11-19`
- Data API（PostgREST）にアプリの schema を出さない。アプリは Prisma で直接つなぐ。anon key で表を読めないことを最初に確かめる（Atlas の実測と同じ方法） — `memory/supabase-project-shared.md:13`
- ロールを 2 つ: 所有者（migration だけ）と、アプリ用（RLS を bypass しない） — `docs/detailed-design-security.md:74`、`.github/workflows/db-migrate.yml:12-15`
- 接続: ランタイムは pooler、migration は Session pooler（5432）。直結は IPv6 のみで GitHub-hosted から繋がらない — `.github/workflows/db-migrate.yml:13-14`
- Auth: email＋password。**公開の signUp を開ける**（弁当屋が自分で登録）。確認メールは Resend の SMTP。リダイレクト URL は新しいドメインだけ
- 未決: プラン（Free は一定期間使わないと止まる・バックアップの範囲が違う — 公式で要確認）／PITR の要否／Postgres の版（Atlas の本番の版は未確認・CI は 16）

### 4-3. Stripe

- 運営の Stripe アカウント 1 つで受ける。Connect は使わない（ユーザー決定 2026-11-28「支払いは今のまま運営が受ける」）
- 鍵は制限付き（`rk_live_`・Checkout Sessions と Refunds の書き込み）を Vercel に直接入れる（メール・チャットで受け取らない） — `docs/runbook-production-env.md:32`
- Webhook: `https://www.<新ドメイン>/api/stripe/webhook`。**転送（308）を挟まない URL** にする（Stripe は Webhook の転送を追わない）。イベントは `checkout.session.completed` / `checkout.session.expired` / `refund.updated` / `refund.failed` / `charge.refunded` — `docs/runbook-production-env.md:32`
- 支払い方法: カード（Apple Pay・Google Pay を含む）。PayPay は審査と有効化の後に `STRIPE_PAYPAY=on` — `docs/runbook-production-env.md:33`
- 未決:
  - 運営の Stripe アカウントは誰のものか（今の Atlas の docs では「拓斗のアカウント」で受ける。新しい形の「運営者」が拓斗なのか別の事業者なのかは未確認） — `docs/app-bento.md:507`
  - 弁当屋への支払い（店の価格の分）をどう渡すか。Connect を使わないなら Stripe の外（振込）になる。手数料・入金の締め・明細は未決
  - 弁当屋が増えたときに Connect（弁当屋が販売者になる形）へ移るか。特商法の販売者の表記・チャージバックの負担が変わる
  - 返金の手数料の負担 — `docs/app-bento.md`（§11-8「上限超過・取消の返金手数料」）
  - 加算額の税率（弁当の価格に含めて 8% か） — `docs/app-bento.md`（§11-8「加算額の扱い」）

### 4-4. Resend（メール）

- 新しいアカウント・新しい送信ドメイン（DKIM・SPF・bounce 用 MX）。送信リージョンは東京 — `docs/tech-stack.md:93`
- API キーは送信だけ・ドメインを絞る（Atlas のキーはアカウント全体の権限で他のプロジェクトも見えた） — `docs/developer-handover.md:37`
- 送るもの: 弁当屋への発注メール（受取番号・呼び名・品目）・弁当屋の登録を運営者へ知らせるメール・運用アラート・Supabase Auth の確認／再設定
- 未決: 発注メールに呼び名を載せる（Atlas は F-72 で載せている）のと「機微を載せない」方針（API 経路の所在が未確認）の折り合い — `docs/app-bento.md:529`、`docs/tech-stack.md:93`
- 未決: 発注メールの PDF 添付（メールプリント）を作るか — `docs/app-bento.md:529`

### 4-5. 定期実行

| 案 | 中身 | Atlas の元 |
|---|---|---|
| 締め・発注メール | 締切を過ぎた日の QR 注文を弁当屋ごとにまとめて送る（15 分ごと） | `/api/cron/bento-cutoff` |
| 期限切れの片付け・返金の拾い直し | 支払わなかった仮押さえを EXPIRED に・返金の失敗を拾い直す（15 分ごと） | `/api/cron/bento-guest-sweep` |
| 呼び名の消去 | お弁当の日から 90 日で消す（日に 1 回） | `/api/cron/bento-guest-nickname-purge` |

- 心拍（最後に成功した時刻）と、古いときのアラートを最初から入れる — `backend/src/server/cron-heartbeat.ts:1-20`
- 未決: Vercel Cron で足りるか。15 分の粒度だと締切ちょうどには締まらない（締切 − 40 分の受付終了の余裕に含めている） — `docs/app-bento.md:558`
- 代わりの案（未決）: Supabase の pg_cron から route を叩く／GitHub Actions の schedule（遅延があり締めには向かない・未確認）

### 4-6. 写真の置き場

| 案 | 良い点 | 気になる点 |
|---|---|---|
| A: DB に bytes（今と同じ・1 枚 1MB） | env・バケットが増えない。東京の Postgres。実装済みの形を持っていける | 弁当屋が自分で登録して増えると DB の容量とバックアップが膨らむ。配信は関数を通る（CDN で 1 日） |
| B: Supabase Storage（東京・公開バケット＋ URL に乱数） | 量が増えても DB が膨らまない。CDN 配信 | バケットの権限（オーナーだけが書ける）を Storage のポリシーで書く。EXIF を落とす作り直しはアップロードの前（サーバー）に通す |

- 図面・書面は扱わない（C-4 は工事の制約。昼タスでも写真の経路は品目の写真だけにする） — `docs/tech-stack.md:98`、`backend/src/server/bento-menu-jpeg.ts:13-16`
- 未決: A か B か。1 店あたりの品目数・写真の枚数の見込み（未確認）

### 4-7. ドメイン

- `atlashub.jp` は Atlas のもの（登録者は元の開発者の個人名義） — `docs/developer-handover.md:40`
- 昼タス用に新しいドメインを取る。候補・空き・名義は未確認（取るのはユーザー）
- apex と `www` のどちらを正にするかを最初に決める。Atlas は apex → `www` の 308 で、Webhook の URL を間違えやすかった — `docs/runbook-production-env.md:32`
- DNS は Cloudflare（プロキシ OFF・Vercel が証明書を出す）を引き継ぐ案 — `docs/tech-stack.md:87`
- 運用の受信アドレス（`ops@` 等）の転送先を新オーナーにする — `docs/developer-handover.md:39`

### 4-8. 未決の点（まとめ）

1. 運営の Stripe アカウントの持ち主（拓斗か、別の運営事業者か）と、弁当屋への支払いの渡し方
2. RLS を網として残すか（kitchen 単位の `SET LOCAL`）、アプリ層の判定だけにするか
3. 写真の置き場（DB か Supabase Storage か）
4. Supabase・Vercel のプラン（cron の粒度・バックアップ・止まらないこと）
5. Preview と手元の DB の用意の仕方
6. 新しいドメイン名と、apex／`www` のどちらを正にするか
7. 弁当屋の登録の確かめ（あとから差し込む形）を、どこに差し込むか（「お店を始める」の前の状態を 1 つ持つ等）
8. 運営者のアカウントの作り方（Supabase の管理画面で作るか・service role で作るか）
9. 発注メールに呼び名を載せるか（Resend の API 経路の所在が未確認）
10. PII 鍵の控えの置き場（パスワードマネージャ等）と、KMS を使うか
11. 監視（Vercel のログ・アラートメールのほかに要るか）
12. Node の版（22 か 24 か）と、Next.js を 15 のままにするか上げるか

---

## 5. 開発の規約で持っていくもの

### 5-1. 持っていく

| 規約 | 中身 | 出典 |
|---|---|---|
| 本番に影響する操作は毎回 user に聞く | デプロイ（main へのマージ）・本番 DB への書き込み・migration・データの削除・Vercel の env の変更。承認は 1 回限り | `.claude/rules/workflow.md`（「本番に影響する操作は…」） |
| main で直接作業しない | hook `main-branch-block.sh` が main 上の commit / push を止める | `.claude/hooks/main-branch-block.sh:2`、`.claude/settings.json:52-56` |
| 未コミットの変更を消す復元を止める・`git stash` を使わない | hook `destructive-restore-gate.sh`。worktree 間で共有され別の作業を引き当てる | `.claude/hooks/destructive-restore-gate.sh:2-5`、`.claude/rules/workflow.md`（「品質」） |
| schema の編集の前に確認点を出す | hook `schema-prisma-gate.sh`（migration を含む PR のマージ＝本番適用） | `.claude/hooks/schema-prisma-gate.sh:2-5` |
| migration の規約 | `db push` 禁止・冪等・Expand-Contract・seed は冪等・drift check を実走・schema の PR は 1 度に 1 本 | `.claude/rules/prisma-migration.md:8-20` |
| tRPC の 3 点整合 | すべての procedure に `.output()`・backend の出力を変えたら画面の schema も変える | `.claude/rules/trpc.md:7-17` |
| テストは本番と同じ経路 | caller 経由・テスト DB は migration で作る・副作用は呼び出しを assert・実 DB テストは `RUN_DB_TESTS` で分ける | `CLAUDE.md`「テストが本番パスを通る」 |
| 独立レビューと重大度で切る | 自分の PR は毎回別のエージェントに見させる。CRITICAL / HIGH が 0 でマージ可。LOW は記録しない。上限 3 周 | `.claude/rules/workflow.md`（「PR」4）、`.claude/rules/code-review.md:65-73,133-161` |
| Draft で PR・Self-Review の証跡 6 項目 | 横展開の検索・API 整合・品質チェックの数値・scope 対応表・既存エラーの証明・挙動変更 | `.claude/rules/workflow.md`（「PR」）、`CLAUDE.md`「PR body 必須 Self-Review 証跡」 |
| 報告は実測で書く・横展開は `rg --hidden` | `--hidden` が無いと `.claude/`・`.github/` が外れて 0 件に見える | `.claude/rules/workflow.md`（「品質」）、`.claude/rules/code-review.md:96-98` |
| Surgical Changes | 変えた全行が Issue の範囲にたどれること | `CLAUDE.md`「Surgical Changes」 |
| ファイルの大きさ | 500 行で検討・700 行で優先・1,000 行は禁止 | `.claude/rules/file-size.md:6-10` |
| 手元の CI（`ci-local.sh`）と CI の一致 | 同じ検査を二重に持つ。ずれは機械で検知（`verify-ci-parity.py`） | `.claude/scripts/ci-local.sh:1-25`、`.github/workflows/ci.yml:19-30` |
| CI の課金の考え方 | 同じブランチの古い実行を止める（main は止めない）・timeout・重いレーン（実 DB・E2E）は PR で回さず nightly | `.github/workflows/ci.yml:6-12,45-50,308-343` |
| action は SHA で pin・Playwright と OS を pin | 勝手に上がって落ちる前例 | `.github/workflows/ci.yml:330-334,419-426` |
| 本番の env の台帳 | キーごとに「無いとどう壊れるか」「どう確かめるか」を 1 か所に書く。Sensitive の区分 | `docs/runbook-production-env.md:1-49` |
| 手作業のスクリプトの規約 | DB 接続は共通の helper・Prisma 7 は adapter 必須・PII は暗号化つきの client・production 形式の env で dry-run | `.claude/rules/adhoc-scripts.md:12-18` |
| 画面の規約（ユーザー決定） | スマホだけ・ライトモードだけ・字を灰色にしない・UI は大胆に削る・目視で確かめる | ユーザー決定（2026-11-27）、`MEMORY.md`（デザインはライトだけ・UI 簡素化） |

### 5-2. 持っていかない・作り直す

| 規約 | 理由 | 出典 |
|---|---|---|
| `factcheck-gate.sh`（Issue の着手ロックの前に `/fact-check-issue`） | Atlas の Issue の数（open 86 件）と重複に向けた仕組み。新しいリポジトリで Issue の運用を決めてから入れる | `.claude/hooks/factcheck-gate.sh:2-5`、`docs/developer-handover.md:32` |
| `doc-numbers-push-gate.sh` と docs の検査 8 本 | Atlas の docs 台帳のため | `.claude/hooks/doc-numbers-push-gate.sh:2-6` |
| `stacked-pr-*`（積んだ PR の土台を消さない） | 積んだ PR を使うなら持っていく（未決） | `.claude/hooks/stacked-pr-delete-branch-gate.sh:2-6` |
| `/team`（worktree の並列）・self-hosted runner | 新オーナーの環境での要否が未確認 | `CLAUDE.md`「Skills」、`.github/workflows/ci.yml:58-73` |
| `coding-rules-by-version.md`・`security.md` の雛形 | 中身が実物と合っていない（§3-2）。新しい版で書き直す | `.claude/rules/coding-rules-by-version.md:7-10`、`.claude/rules/security.md:5-14` |

### 5-3. 運用の注意（メモリから）

- `ci-local.sh` は `frontend/.next` を build で上書きし、同じ作業ツリーの `next dev` を壊す（`/login` が 500）。撮影を先に済ませる。止めるときは子の node まで止める — `memory/ci-local-breaks-dev-server.md:11-20`
- 新しいリポジトリでは build の出力先を dev と分ける（`distDir` を分ける等）と前例を避けられる（案・未確認）
- Supabase の `auth.users` を推測で消す処理を作らない（共用の前例） — `memory/supabase-project-shared.md:19`

---

## 6. git の状態（読むだけの確認）

- 開始時と終了時の `git -C C:/Users/yuuki_okubo/dev/atlas-workspace status --porcelain` は同じ:
  ```
   M .claude/settings.json
  ?? .agents/
  ?? .codex/
  ?? AGENTS.md
  ```
  （4 行とも作業の前からある。このファイルのほかに何も作っていない・リポジトリは変えていない）
