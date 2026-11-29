# 弁当屋の管理画面を Atlas から切り離す（設計書・第 3 版）

> 置き場所の案: `docs/design-bento-kitchen-split.md`
> 状態: 設計書（2026-11-27）。第 2 版（`design-v2.md`）を、2026-11-27 にユーザーと決めた 3 つ（§1-1 の「2026-11-27（第 3 版）」）に合わせて作り直した。
> 根拠: main `76d31a94` を読んで書いた。本番の DB と Supabase の設定は見ていない。見ていないことは「未確認」と書いた。件数は `git grep`（追跡しているファイルだけ。生成物 `backend/src/generated/` は数えない）で数えた。
> 第 1 版との違い: 弁当屋のアカウントを Atlas の User から切り離した。アカウントはオーナー 1 人だけにした。画面は Atlas と別の root layout にした。外した節は末尾の「前の版から外したもの」に書いた。
> 第 2 版の点検（HIGH 3・MEDIUM 9・LOW 3）を反映した（2026-11-27）。扱いは末尾の「点検の指摘の扱い」の「第 2 版の点検」に書いた。
> 第 3 版の点検（CRITICAL 1・HIGH 5・MEDIUM 10・LOW 9）を反映した（2026-11-27）。扱いは末尾の「点検の指摘の扱い」の「第 3 版の点検」に書いた。
> 第 3 版との違い（第 2 版から変えたこと）: (1) 弁当屋の事業者とログインの名前を kitchen にした。(2) 事業者の表と店の表を分けず、1 店 = 1 kitchen にした。v2 の `kitchens`（事業者）の列は店の表に移した。(3) `supplier` という語を、DB・Prisma・tRPC・messageKey・マニフェスト・画面のコードまで全部 kitchen に書き換える（B）。改名の手順は §3-10、段階は §4、Issue は §5。消した・足した記述は末尾の「第 3 版の変更点」。
> 用語（2026-11-27 にユーザーと決めた）: 弁当屋の店は **kitchen**（`kitchens`・`kitchen_accounts`・`/kitchen`）。「お弁当屋さん・ご飯屋さん」の感じを出すため。**店と事業者は同じもの**（1 店 = 1 kitchen）。工事会社が代わりに登録した店も kitchen で、ログインの付いていない kitchen になる。**`supplier` という語は、改名（§3-10）が終わるとコードと DB から消える**。残るのは、段階 8 で消す `SupplierMember`（`supplier_members`）と、書き換えない過去の記録（migration のディレクトリ名・監査ログの過去の行・`.claude/fact-check/`）だけ。§2 は今のコードの事実なので、今の名前（supplier）で書く。§3 から先は新しい名前で書く。

---

## 1 ページの要約

**何を分けるか**

- 弁当屋の持ち主を、Atlas のテナントから **店そのもの（kitchen）** に替える。1 店 = 1 kitchen。事業者の表は作らない。
- 店の表は、今の `suppliers` を `kitchens` に改名して使う。持ち主の種別の列 `ownerKind` を足す。工事会社が代わりに登録した店は `TENANT`（ログインの無い kitchen）、自分で登録した店は `SELF`。
- 弁当屋のアカウントは、Atlas の User・Membership・Tenant・Company・ModuleEntitlement を使わない。専用の表 `kitchen_accounts` に持つ。いまは **オーナー 1 人だけ**。アカウントは店の行を直接指す。
- メールとパスワードは Supabase Auth に預ける。これは Atlas と共用する。sub を引く表は分ける（Atlas は `users`、弁当屋は `kitchen_accounts`）。
- DB は 1 つのまま。品目・写真・日替わり・進み具合・届けたの子の表は、今の店の参照（`supplierId`・改名で `kitchenId`）が、そのまま持ち主の列になる。v2 の「6 表に `kitchenId` を足す」は要らなくなった。注文の側の表は触らない（名前だけ改名する）。
- API は入口から分ける。Atlas は `/api/trpc`、弁当屋は `/api/kitchen/trpc`。router も context も別にする。
- 画面は Atlas と全く別にする。Next.js の route group で root layout を 2 つにする。弁当屋の側は、Atlas の殻と部品を 1 つも import しない。これを `lint:arch` で止める。サービス名は「昼タス」。ライトモードだけ。
- 店が自分で登録し、「お店を始める」を押したら自動で認めて、そのまま公開できる（当面・user の判断）。確かめる仕組みは後から差し込める形にしておく。代わりに、運営が止められること、登録したら運営に知らせが届くことを守りに置く。
- 名前は `supplier` を全部 `kitchen` に書き換える。**コードを先に**（Prisma の `@@map`・`@map` で DB の名前は据え置く）、**DB は後で**（古い名前の view と写し合う列で、古いコードを支える）。どの時点でも、古いコードと新しいコードの両方が動く（§3-10）。

**守りを置く所**（バグ 1 つで漏れないようにする）

- 持ち主の整合: 店の持ち主（`tenantId`・`ownerKind`）と状態の列は、アプリのロールから変えられない（DB のトリガ）。子の表の `tenantId` は、トリガで親から写す。kitchen の側から見た持ち主は、店を指す FK（`kitchenId`）そのものなので、ずれようがない（DB）。
- カタログに出す判定: `SELF` の店は `APPROVED` のときだけ出す。DB の関数で判定する（DB）。
- トークンの取り違え: Atlas の API は `users` でしか sub を引かない。弁当屋の API は `kitchen_accounts` でしか引かない。入口・router・context が別で、互いを import しないことを `lint:arch` で止める（コード）。
- 登録でメールの有無を漏らさない: 登録は backend が受け、返事を 1 つにして先に返す。約束は「backend の経路では漏らさない」。Supabase の公開サインアップは今も開いていて、ほかのサービスと共用なので Atlas の都合だけでは閉じられない（§3-4）。
- 誰でも sub を持てる（今すでにそう）: 漏れた招待コードで Atlas のアカウントを取れる穴は、Issue #1086 で手当てする（前提）。#1086 が本番に入るまで、弁当屋の登録（段階 6）を開かない（§3-4・§4）。
- Supabase の Data API から触られない: 今は `public` が公開されていないので触れない（本番で確かめた）。それでも、設定を誰かが変えたときのために、新しい表は RLS を有効にして `atlas_app` にだけ開き、`anon`・`authenticated` から権限を外す。定義者権限の関数は `PUBLIC` から EXECUTE を外す（§3-3）。
- 改名の途中で RLS を素通りしない: 古い名前の view は `security_invoker` で作る。view を通しても、表の RLS が呼んだ人（`atlas_app`）で効く。これは PostgreSQL 15 からの機能で、本番の版は **未確認**。DB の改名（R2）の前に確かめる（§3-10）。

**段階**（どの段階でも、今の画面と API は動き続ける）

| 段階 | 中身 |
|---|---|
| R1 | 名前をコードで書き換える（DB は据え置き・migration 無し。例外は保存済みの招待ロールのデータの migration・§3-10）。トライアルの前に出す |
| 0 | トライアルの間は何もしない |
| R2 | DB の名前を書き換える（migration 2 本と、コードだけの PR 1 本）。トライアルの前に間に合わなければ後 |
| 1 | 店の表に持ち主の種別と状態の列を足す。新しい 3 表。NOT NULL を外す。持ち主のトリガ |
| 2 | kitchen の文脈と RLS を足す |
| 3 | 弁当屋の API を、別の入口として作る |
| 4 | 今の店を、運営が確かめた一覧どおりに移す（何度流してもよい） |
| 5 | 画面の root layout を 2 つに分け、`/kitchen` の画面を作る |
| 6 | 登録と公開（自動で認める）と、運営が止める仕組みを作る。本番で動いたら古い開設の手順を止める |
| 7 | 切り替える |
| 8 | 片付ける |

Issue は 66 本に分けた（§5）。招待コードの穴は別の Issue #1086（前提）。段階は R1・0・R2・1〜8 の 11。

**ユーザーに決めてほしいこと: 0 件**（§6）。決めたことは §6 の「既定」に書いた。**ユーザーの決定から外した点が 2 つある**（`migrationKey` を移さない・`SupplierMember` を改名しない）。§6 の「決定から外した点」で確かめてもらう。

---

## 1. 目的と範囲

### 1-1. 合意したこと

**2026-11-26**

- 弁当アプリ（bento）は「会社に売る業務アプリ」ではない。人を集める場のビジネス（手数料・広告・Uber Eats 型）である
- 注文する側（利用会社・個人・QR のゲスト）は Atlas の上に置く。アカウントなしの QR 注文も残す
- 弁当屋の側は別のアプリに切り出す。**画面は分ける。データベースは共有する。弁当屋のテーブルは分ける（Atlas のテナントにつなげない）**
- 弁当屋は自分で登録できる。営業が確かめてから公開する
- お金は後で Stripe Connect（店ごとの口座と手数料）にする見込み。この設計では作らないが、入る余地は残す
- 12 月はじめのトライアルは今の形で走らせる。作り直しはトライアルの後に行う

**2026-11-27**（第 1 版から変わる点）

1. 弁当屋のアカウントは、工事会社のログインとアカウントの仕組みの上に載せない
   - Atlas の User・Membership・Tenant・Company・ModuleEntitlement を、弁当屋のアカウントには使わない
   - 弁当屋のアカウントは専用の表に持つ。PII は `platform/crypto` で暗号化する。soft delete と監査も守る（CLAUDE.md の Critical Rules 1〜3）
   - ロールも弁当屋専用にする
2. 弁当屋のアカウントは、一旦オーナーのアカウントだけにする。スタッフ・招待・店ごとのメンバーは作らない
3. DB は 1 つのまま。店の側の表に持ち主の列を持たせて、表は共有する
4. メールとパスワードを預かるところ（Supabase Auth）は、Atlas と共用する。同じメールで両方に登録した人は、パスワードが 1 つになる。これは承知の上とする
5. 画面とデザインは、Atlas と全く別物にする
   - 専用の root layout・専用のデザインの token・専用の部品で作る。Atlas の殻を import しない。`lint:arch` で止める
   - ログインの画面も別にする（`/kitchen/login`）
   - ライトモードだけにする
   - サービス名は「昼タス」（ひるたす）
   - 見た目そのもの（色・字）の設計は、この設計書の範囲外。別の Issue に挙げるだけにする
6. **当面、確かめる人は置かない。弁当屋は登録したら、そのまま公開できる**（自動で認める・user の判断）
   - 確かめる仕組みは、後から入れられる形にしておく
   - 営業の担当と運営の担当は同じ人たちである。後で確かめる仕組みを入れるときも、確かめるのはこの人たち

**2026-11-27（第 3 版）**（第 2 版から変わる点。この 3 つは動かさない）

7. 弁当屋の事業者とログインの名前は **kitchen**（「お弁当屋さん・ご飯屋さん」の感じ）
8. **1 店 = 1 kitchen** にまとめる。事業者の表と店の表を分けない
   - v2 の `kitchens`（事業者）の列（status・approvedVia・写真の枠・migrationKey など）は、店の表に移す。ただし `migrationKey` は移さないと判断した（§3-2・§6 の「決定から外した点」）
   - `kitchen_accounts`（オーナーのログイン・1 店に 1 人）は、店の行を直接指す
   - 工事会社が代わりに登録した店（メールで発注を受けるだけの店）も同じ表に入り、ログインの付いていない kitchen になる
   - 1 社で 2 店以上を持つ弁当屋が出たら、そのとき「会社」の表を Expand で足す。今は作らない
9. 名前は **全部書き換える（B）**。DB の表・列・制約・RLS の policy・トリガ・関数、Prisma のモデル、tRPC の手続き、messageKey、マニフェストの招待ロール `"SUPPLIER"`、画面のコードまで、supplier を kitchen にする。**トライアル（2026-12 初め・木曽福島）の前にやってよい**（user）

### 1-2. 合意の読み方

- 11-26 の「弁当屋のテーブルを分ける」は、**「弁当屋のアカウントと持ち主を、テナントとは別の表で持つ」** と読んだ。店や品目の表そのものは分けない（§3-2）。11-27 の 3 で、この読み方は裏付けられた（§6 の既定）
- 11-27 の 1 は、**ログインの記録（Supabase の auth ユーザー）は共有し、アプリのアカウントは分ける** と読んだ。だから、同じ人が両方を使うと、Supabase の sub は 1 つで、Atlas の `users` と弁当屋の `kitchen_accounts` に 1 行ずつできる
- 11-26 の「営業が確かめてから公開する」は、2026-11-27 の user の判断で「当面は確かめず、自動で認める」に改めた（§1-1 の 2026-11-27 の 6）。後で確かめる仕組みを入れるときに確かめるのは、営業＝運営の同じ人たちで、Atlas の User のまま運営のレルムで扱う（§3-6）
- 第 3 版の 8 は、**店の行を持ち主の単位にする** と読んだ。だから「1 つのログインで持てる店は 1 店」は、表の形で決まる（`authSub` が一意で、アカウントが店を 1 つ指す）
- 第 3 版の 9 は、**生きているコード・DB・docs の名前は書き換え、過去の記録は書き換えない** と読んだ。migration のディレクトリ名は `_prisma_migrations` に記録されているので、変えると適用済みでない扱いになる。監査ログの過去の行は、監査の証跡なので書き換えない（§3-10）
- 第 3 版の 9 の例外として、**`SupplierMember`（`supplier_members`）は改名しない** と判断した。段階 8 で表ごと消す。名前を `KitchenMember` にすると、オーナーのアカウント（`kitchen_accounts`）と取り違えやすい（§3-10）。ユーザーの決定と違うので、§6 の「決定から外した点」で確かめてもらう
- 第 3 版の 9 の「トライアルの前にやってよい」は、**コードの改名（R1）はトライアルの前、DB の改名（R2）は前でも後でもよい** と読んだ。R1 の後は DB の名前がコードから見えないので、R2 を遅らせても失うものが無い（§3-10）。11-26 の「作り直しはトライアルの後」の例外は、R1（と、間に合えば R2）だけである

### 1-3. やること

- 弁当屋の持ち主を、Atlas のテナントではなく **店（kitchen）** にする。表と RLS とアプリ層の判定をこれに合わせる
- 弁当屋のアカウントを、Atlas の User とは別の表に持つ。オーナー 1 人だけ
- 弁当屋の API を、Atlas の API とは別の入口・別の router・別の context にする
- 弁当屋の画面を、Atlas とは別の root layout・別のデザインの token・別の部品で作る
- 店の登録 → 自動で認める → 公開、という段階を作る。状態の列は最初から持ち、確かめる段階を後から差し込める形にする
- 今ある店（トライアルの店を含む）を、本番を止めずに新しい形へ移す
- `supplier` を `kitchen` に書き換える。本番を止めず、改名の途中で古いコードが落ちない順で出す（§3-10）

### 1-4. やらないこと

- お金。Stripe Connect の接続、手数料の計算、店への支払いは作らない。入る余地として、口座の情報を店の単位で後から足せる形にだけしておく（§3-9）
- 注文する側の作り直し。`OrderChannel`、`OrderCycle`、`KitchenOrder`（今の `SupplierOrder`）、ゲスト注文の流れはそのままにする。名前の改名だけを行う
- トライアル中の変更。トライアルの間は §4 の段階 0（何もしない）のままにする。トライアルの前に出してよいのは、改名の R1（と、条件を満たせば R2）だけ
- 広告と集客の機能
- 弁当屋のスタッフ・招待（§3-1 で、後から足せる余地だけ残す）
- 1 社で 2 店以上を持つ弁当屋のための「会社」の表（§3-1 で、足し方だけ書く）
- 見た目そのもの（色・字・余白）の設計。Issue に挙げるだけにする（§5 の 2）
- SMS で電話番号を確かめる仕組み（§6 の既定を変えて「作る」となったら、別の設計にする）
- 段階 7・8 で消す古い店の画面とコード（`Shop…` の部品・`bento.shop.*`）の部品名とファイル名の改名（§3-10）

---

## 2. 今の形

### 2-1. 画面

| 系統 | 画面 | 根拠 |
|---|---|---|
| (A) ログイン担当（`SupplierMember`） | `/bento` の受注カード、`/bento/shop`（メニュー・日替わり）、`/bento/shop/orders/[cycleId]`（その日・届け先） | `frontend/src/core/bento/BentoDashboard.tsx:221-400`、`ShopConsole.tsx:42-524`、`ShopOrderDetail.tsx:37-206` |
| (B) 店を持つテナントの OWNER_ADMIN | `/bento/manage/masters` の「店モード」。発注元の画面と同じ route で、見出しだけ「お店の設定」に変える | `frontend/src/app/bento/manage/masters/page.tsx:26-41`、`manage-routes.ts:21-24` |

- 発注元か店かを決めるのは frontend だけで、データの有無から決めている（`console-mode.ts:55-70`）。`Tenant` には種別の列が無い（`console-mode.ts:8-12`）
- `console-mode.ts:63` は画面の**既定のモード**を決めているだけで、テナントの分類ではない。店とチャネルの両方を持つテナントは、両方のモードを選べる（`:67`）
- ホームとナビは `bento.shop.myShops` の先頭 1 件だけを見ている（`useBentoRole.ts:59`）
- 型は `trpc.bento.shop.*` の出力から導いている（`frontend/src/core/bento/types.ts:7`）。`BentoSupplier`（`:7`）は発注元の側（`console-mode.ts:18`）も使う

### 2-2. API と権限

- **系統 A**: `bento.shop.*`（16 本）。宣言は `role:["*"]`、`acl:null`、`scope:"tenant"`、`appKey:"bento"`。本体で `assertShopMember` を呼ぶ（`backend/src/server/routers/bento.ts:2099-2473`、`bento/shop-progress.ts:102-108`、`bento/menu-image.ts:153-159`）
- `assertShopMember` は 2 段で確かめる（`routers/bento/internals.ts:539-556`）
  1. SupplierMember であること
  2. `supplier.tenantId` がログイン中のテナントと一致すること
- **系統 B**: `bento.supplier.*` と `bento.menuItem.*`。宣言は `p(...)`、つまりログイン中のテナントの OWNER_ADMIN（`internals.ts:1512-1518`）。発注元の管理者が呼ぶものと同じ procedure である
- どちらの系統も、次の関門をすべて前提にしている
  - テナント文脈は Membership からしか立たない。合わないときは黙って null を返す（`server/context.ts:72-77`）
  - entitlement の関門は `ctx.tenant` が無いと FORBIDDEN になる（`server/trpc.ts:93-100`）
  - 監査の tenantId はログイン中のテナントから取る（`context.ts:251`、`trpc.ts:133`）
- レルムの検査は、`ops.*` と公開の許可リスト以外を、すべてテナントのレルム（enforce 必須）とみなす（`server/enforce-coverage.test.ts:99-105`）。公開の許可リストは 8 件で固定（`:227-228`）

### 2-3. テーブル

- 店を表す表は `suppliers` の 1 種類だけ。`tenantId` は「この行の持ち主のテナント」を指し、NOT NULL（`prisma/schema.prisma:813-817`）
- 公開は `publishedAt` の 1 列だけで決まる。確認待ちを表す列は無い（`schema.prisma:826-829`）
- `SupplierMember` は tenantId を持たない。User への FK も張っていない。可視性は「自店のみ」と書かれている（`schema.prisma:863-878`）
- 店の側が書く行はどれも、店のテナントの tenantId を持つ

  | 表 | 根拠（`schema.prisma`） |
  |---|---|
  | `MenuItem` | `:881-884` |
  | `MenuItemImage` | `:914-916` |
  | `DailyMenu` | `:939-941` |
  | `SupplierDayProgress` | `:1144-1146` |
  | `SupplierDelivery` | `:1166-1168` |

- `AuditLog` は `tenantId` が NOT NULL で、`actorId` は User への FK である（`schema.prisma:641-660`）。だから、User でない人の操作は今の監査の表に書けない

### 2-4. RLS

- 店の側が「自分の店」を決める判定は、関数 `bento_current_tenant_shop_ids()` 1 本に集まっている。中身は「`suppliers.tenantId = app.current_tenant_id`」である（`prisma/migrations/20260810120000_rls_bento_shop_read/migration.sql:16-27`）
- 受注・発注・訂正・ゲスト注文を店が読むポリシーは、どれもこの関数を通している（同 `:92-111`、`20261124120000_bento_supplier_progress/migration.sql:89-101,147-155`、`20261030120000`、`20261125120000`）
- `supplier_members` の `_tenant_isolation` も、親の `suppliers.tenantId` で判定している（`20260822120000_rls_remaining_tenant_tables/migration.sql:120-124`）
- 書き込みの WITH CHECK は表によって違う
  - `menu_items` は `tenantId` だけを見る。`supplierId` がその店かは見ない（`20260809170000_bento_supplier_catalog/migration.sql:45-49`）
  - `menu_item_images` は品目が今のテナントの品目かも見る（`20261126150000_bento_menu_item_image/migration.sql:57-67`）
  - `supplier_day_progress` と `supplier_deliveries` は店が今のテナントの店かも見る（`20261124120000:114-130`）
- カタログの読み取り（`*_catalog_read`）は「`publishedAt IS NOT NULL`」だけで全テナントに店を開く。テナントの文脈が空でないことも前提にしている（`20260809170000:35-63`）
- 発注元が他社の店の行を読む手段は、このカタログの読み取りしかない
- 本番はアプリ専用のロール `atlas_app`（RLS を素通りできない）で接続している（`docs/status.md:126`）。表の所有者は RLS を素通りする（`20260804120000_rls_app_role/migration.sql:5-8`）。そのため、所有者で接続するローカルとテストでは、RLS の穴が見えない
- RLS の対象外の表は `DOCUMENTED_EXCLUSIONS` に理由つきで並んでいる。`users`・`memberships`・`tenants`・`platform_operators` などである（`server/rls-coverage.db.test.ts:43-62`）

### 2-5. 開設の手順

1. `provision-tenant --apps bento` で店のテナントを作る。作った人は OWNER_ADMIN になる
2. 運営が Supabase の画面でアカウントを作る（Invite user か Add user）。サインアップの画面は意図して作っていない（`docs/runbook-tenant-onboarding.md:52-57`）
3. 本人が `/claim` で招待コードを入れる（同 `:59-63`）
4. 店が自分で `supplier.create` を呼び、メニューを登録して公開する
5. 自分をログイン担当に足して、ようやく「メニュー」の画面が出る

- セルフサインアップは作らない、と決めてある（`docs/requirements.md:108`）。弁当屋に限っては 11-26 の合意で改めた（§5 の 1 で docs を直す）

### 2-6. 電話番号の名寄せ（1 人 1 ID）

- `User.phoneIdx` は電話番号の HMAC で `@unique`。名寄せのキーになる（`schema.prisma:150`）。`phoneEnc` は NOT NULL（`:142-145`）
- 招待と開設は、同じ番号の有効な User があると、確かめずにその User へ Membership をつなぐ（`LINK`）
  - `resolveInviteTarget`（`routers/member.ts:36-40`）、招待（`member.ts:333-349`）、開設（`ops.ts:110-125`）
- 電話番号の再認証（OTP）は作っていない（`docs/requirements.md:107`）
- 第 1 版は、ここに自分で登録した人の番号が入ると乗っ取りの経路になる、として手当てを書いた。第 2 版では、弁当屋の番号はこの表に入らない（§3-1）

### 2-7. 運営のレルム

- `operatorProcedure` は「`PlatformOperator` の行が有効か」だけで通し、db と tx をテナントの文脈の無いものに替える（`trpc.ts:257-281`）。全テナントの開設・entitlement などを扱える
- `PlatformAuditLog` は `operatorId`（PlatformOperator への FK）が必須（`schema.prisma:769-771`）

### 2-8. ログインと画面の殻

- ログインは `frontend/src/core/auth/LoginForm.tsx` の `signInWithPassword`（`:124-127`）。済んだら `auth.me` で紐付きを見て、`/apps` か `/claim` へ送る（`:142-147`）
- Supabase のブラウザのクライアントは 1 つで、`storageKey` を指定していない（`core/auth/supabaseClient.ts:27-35`）。`detectSessionInUrl` は false（`:33`）
- frontend のセッションは sessionStorage の `atlas.session` に持つ。形は `{mode, userId, tenantId, token?}`（`core/auth/session.ts:13-29`）
- tRPC のクライアントは `/api/trpc` だけに当てる。型は backend の `AppRouter` から導く（`core/trpc/client.ts:5,10-16`）。ヘッダは `x-tenant-id` と bearer（`core/trpc/headers.ts:19-31`）
- backend は JWT を確かめて sub だけを取り出す（`server/auth/jwt.ts:41,68-71`）。sub を `User.cognitoSub` で引き、User が無いか `isActive=false` なら null（`server/auth/resolve-user.ts:24-32,49-57`）
- 招待コードの claim は、User を引かずに sub だけを取る `createJwtResolveIdentity`（`resolve-user.ts:64-70`）を使う。検証器は `resolveUser` と共有している（`auth/from-env.ts:70-81`）
- `createContext` は、まず `resolveUser`、次に `resolveIdentity` を呼ぶ（`server/context.ts:224,237`）。User が無い人は、IP の単位でレート制限を数える（`:229-235`）
- root layout は 1 つだけ。`AuthBootstrap`・`GlobalErrorReporting`・`globals.css` をすべての画面に載せる（`frontend/src/app/layout.tsx:3-5,18-20`）
- frontend の境界の検査（`npm run lint:arch`・CI で回る `.github/workflows/ci.yml:180-182`）は、`core/bento` と `core/staffing` を App のゾーン、それ以外の `core/` を hub と見ている。`src/app/**`（ページ）は検査の外（`frontend/.dependency-cruiser.mjs:22-25,47-49`）。`@koji/backend` は node_modules として外している（`:178`）

### 2-9. こんがらがりの原因

1. **持ち主の列が 1 つで、意味が 2 つある**: `suppliers.tenantId` は、次の 2 つを区別せずに入れている（`bento/supplier-profile.ts:5-6`、`docs/app-bento.md:1092`）
   - 店のテナントが持つ自分の店
   - 発注元のテナントが代理登録した取引先の店
2. **「頼む側か売る側か」を backend が知らない**: 文脈は `x-tenant-id` の 1 つだけである。店のテナントの OWNER_ADMIN でも、ロールの上では `channel.create` などの発注元の procedure を呼べる（`internals.ts:1512-1518`）
3. **同じ操作に入口が 2 つある**: 品目は `menuItem.*`（OWNER_ADMIN）と `shop.menu*`（SupplierMember）の 2 つの経路から同じ `MenuItem` を書く（`bento.ts:482-626` と `bento.ts:2253-2381`）
4. **店がテナントの器を丸ごと借りている**: 店になるために、Tenant・SELF Company・OWNER_ADMIN の Membership・entitlement をまとめて作る必要がある（`ops.ts:93-161`）。店の操作の監査は店のテナントに付く（`context.ts:251`）
5. **ログインした人が、工事の人か弁当屋かを区別しない**: どちらも同じ User で、同じ画面の殻に入る

### 2-10. supplier という名前の今の使われ方（2026-11-27 に数えた）

- `suppliers` に入るのは弁当屋だけである。`model Supplier`（`schema.prisma:815`）の関係は、届け先・発注・品目・ログイン担当・進み具合・届けた（`:852-857`）で、どれも弁当の表である
- 工事の側の協力会社は `CompanyKind.PARTNER`（`schema.prisma:42-47`）で、supplier とは別の物である
- 弁当の名前を持たないファイルで supplier が出るのは 7 つ（`prisma/scripts/check-db-role.ts`・`delete-tenant.ts`・`mail-smoke.ts`・`seed-demo.ts`、`server/routers/invitation.ts`、`frontend/src/core/help/content.ts`・`platform/messages.ts`）。どれも弁当の表か、弁当の文言か、招待のロールの例（`invitation.ts:34,164` の注記）である
- 名前が supplier で始まる表は 8 つ（`schema.prisma:860,876,1092,1105,1123,1136,1161,1182` の `@@map`）。supplier の名前の列は 12（`:867,884,965,992,1079,1098,1112,1147,1169,1234,1252,1286`）
- 招待のロール `"SUPPLIER"` は、弁当の招待の宣言（`apps/bento/manifest.ts:42`）にしか無い。注記には「R1b の弁当屋は参加せずメール送信先なので、運用ではこの招待を使わない」とある（`:37-39`）。値は `anchor_participants.role` と `anchor_invitations.role` に文字で入る（`schema.prisma:680` ほか）
- 監査の `targetType` は、auditAction の verb の前の語から作る（`core/audit/map.ts:183,217`）。だから `p("bento.supplier.create")`（`routers/bento.ts:149`）の監査の行は、`targetType` が `Supplier`、`metadata.auditAction` が `bento.supplier.create` になる。監査ログを `targetType` で引くコードは無い（`rg targetType` で確かめた。`delete-tenant.ts:144,210` は `tenantId` で引く）
- SQL の関数 8 本（`bento_*`）はどれも `LANGUAGE sql` で、本文は文字で持つ（例 `20260810120000_rls_bento_shop_read/migration.sql:16-27`）。表を改名しても本文は付いてこない。policy の本文は PostgreSQL が式の木で持つので、表と列の改名に付いてくる
- 件数の一覧は §3-10 に書いた

---

## 3. 目指す形

この章は改名の後の名前で書く。今の名前との対応は §3-10。

### 3-1. 主体：店（kitchen）とオーナーのアカウント

- **店（`Kitchen`）**: 弁当屋の店。事業者と店を分けない（1 店 = 1 kitchen・§1-1 の 8）。表は今の `suppliers` を改名した `kitchens`（§3-2・§3-10）。状態（§3-7）・写真の枠・将来のお金の接続先を持つ
  - 持ち主の種別 `ownerKind` を持つ
    - `TENANT`: 工事会社（発注元）のテナントが持つ店。代理登録の店（ログインの無い kitchen・§3-8）と、移す前の店のテナントの店
    - `SELF`: 店が自分で持つ。自分で登録した店と、段階 4 で移した店
  - 段階 7 の後、`TENANT` の店は代理登録の店だけになる（未移行 0 件の検査・§4）
- **オーナーのアカウント（`KitchenAccount`）**: 店の画面に入れる人。いまはロール `OWNER` だけ。1 店にオーナーは 1 人。店の行を `kitchenId` で直接指す
  - ログインの記録（Supabase の auth ユーザー）の sub を `authSub` に持つ。`authSub` は一意。だから 1 つのログインは 1 つの店にしかつながらない
  - 氏名・メール・電話は `platform/crypto` で暗号化して持つ（`nameEnc`・`emailEnc`・`phoneEnc`）。blind index は作らない。この表では名寄せも、メールや電話での検索もしないからである
  - 消すときは `deletedAt`（soft delete）。運営がログインを止めるときは `disabledAt`
  - 指してよいのは `SELF` の店だけ（§3-2 の INSERT のトリガ）
- **Atlas の User とは何もつながない**。FK も張らない。同じ人が両方を使っていても、つながりは「Supabase の sub が同じ」ことだけ

#### 弁当屋の電話番号は、Atlas の名寄せに入らない

- 弁当屋の電話番号は `kitchen_accounts.phoneEnc` にだけ入る。`users.phoneIdx` には入らない
- Atlas の名寄せ（`member.ts:36-40`・`ops.ts:110-125`・`invitation.ts:133-148`）は `users` しか見ない。だから、自分で登録した人が他人の番号を入れても、Atlas の招待に当たる経路が無い
- 第 1 版の手当て（自分で登録した User の `phoneIdx` に仮の値を入れる・`isUnverifiedPhoneIdx`）は要らなくなった。確かめた
  - 弁当屋の側から `users` に行を作る経路が無い。招待も無いので pending User も作らない
  - 招待が無いので、第 1 版の「出店者の招待から乗っ取る」筋書き（第 1 版 §3-6）も無い
  - 登録で名寄せをしないので、「その番号が Atlas にあるか」を返事で漏らす経路も無い
- 店の表の `phone`（`schema.prisma:841`・法人の連絡先・平文）は、今までどおり店の連絡先で、オーナーの電話とは別である
- ただし、弁当屋の側に `users` への書き込みが入ると、この前提は崩れる。§3-4 の柵（弁当屋の側のコードは `users` を引かない）でこれを止める

#### 後でスタッフを足せる余地（残す。理由も書く）

スタッフ・招待は作らない。ただし、後で足すときにスキーマを壊さない形にしておく。

| 置くもの | 理由 |
|---|---|
| `kitchens`（店）と `kitchen_accounts`（ログイン）を別の表にする | 店の行にログインの列を足すと、スタッフを足すときに表を割ることになる。表を割るのは破壊的な変更で、Expand-Contract が長くなる。2 つにしておけば、スタッフは `kitchen_accounts` に行を足すだけ |
| `kitchen_accounts.role`（enum `KitchenRole`・いまは `OWNER` だけ） | 後で `STAFF` を足すのは `ALTER TYPE ... ADD VALUE IF NOT EXISTS` だけで済む。いまから procedure の宣言に `kitchenRole: ["OWNER"]` を書かせるので、スタッフを足すときに「どの操作をスタッフに許すか」を 1 本ずつ決めればよい |
| 「1 店にオーナー 1 人」は部分索引で守る（`WHERE role='OWNER' AND "deletedAt" IS NULL`） | `@@unique([kitchenId])` にすると、スタッフを足すときに索引を外すことになる。部分索引なら、そのまま残せる |

作らないもの:

- スタッフに店を割り当てる表（第 1 版の `kitchen_member_shops`）。1 店 = 1 kitchen なので、スタッフを足すときにも要らない。スタッフは `kitchen_accounts` の行がその店を指すだけで済む
- 招待コード。足すときは、Atlas の `claimCodeHash` と同じ形の列を `kitchen_accounts` に足す（追加だけで済む）

#### 2 店以上を持つ弁当屋（今は作らない。足し方だけ決める）

- この形では、1 つのログインは 1 つの店にしかつながらない（`authSub` が一意で、`kitchenId` を行に持つため）
- 1 社で 2 店以上を持つ弁当屋が出たら、そのとき「会社」の表（例: `kitchen_companies`）を Expand で足す（§1-1 の 8）
  1. 表を足す。`kitchens.companyId`（null 可）を足す
  2. 今の店を 1 店 1 社で埋める（データの migration・何度流してもよい形）
  3. `kitchen_accounts.companyId` を足して埋め、ログインの指す先を会社に移す。RLS の文脈を「会社の店の集合」に替える
  4. 古い `kitchen_accounts.kitchenId` を、別の migration で落とす
- どれも追加と移しだけで、壊さずに進められる。お金の口座（§3-9）を会社の単位に移すかも、そのときに決める
- 段階 4 の移し替えで、1 人を 2 店以上のオーナーにする行が一覧にあれば、スクリプトは止める（`authSub` が一意なので作れない・§4）。そのときに、会社の表を先に足すか、オーナーを店ごとに分けるかを決める（§6 の「移すときに決めること」）

### 3-2. テーブル

#### 店の表（`kitchens`・今の `suppliers` を改名する）

今の列（`schema.prisma:815-860`）はそのまま使う。足す列は次のとおり。

| 列 | 型 | 中身 |
|---|---|---|
| `ownerKind` | enum `KitchenOwnerKind`（`TENANT` / `SELF`）・NOT NULL・既定 `TENANT` | 持ち主の種別（§3-1）。足す migration で、今の行はすべて `TENANT` になる。古いコードはこの列を書かないので、古いコードで作る店も `TENANT` になる |
| `status` | enum `KitchenStatus`（§3-7 の 5 つ）・null 可 | `SELF` の店だけが持つ |
| `submittedAt`・`approvedAt`・`suspendedAt` | 日時・null 可 | 状態の記録（§3-7） |
| `approvedVia` | enum `KitchenApprovedVia`（`AUTO` / `MIGRATED` / `REVIEW`）・null 可 | 認めた経路（§3-7） |
| `suspendReason` | 文字・null 可 | 止めた理由 |
| `photoQuota` | 整数・null 可 | 写真の枠。null なら既定（§3-7） |

- `tenantId` の NOT NULL を、段階 1 で外す（下の「持ち主の決め方」）
- v2 の `kitchens`（事業者）の列のうち、`name`・`createdAt`・`updatedAt`・`deletedAt` は今の店の表に既にある。そのまま使う
- **`migrationKey` は移さない**。v2 では、一覧の 1 行から新しい事業者の行を作るので、行を引く鍵が要った。第 3 版では店の行そのものを移す（`ownerKind` を替える）ので、店の id がそのまま鍵になる（§4）。ユーザーの決定 2 は移す列に `migrationKey` を挙げているので、§6 の「決定から外した点」で確かめてもらう
- 店を作るときの必須の列は今のまま。`notifyEmail`（発注メールの宛先）は NOT NULL（`schema.prisma:819`）。だから、自分で登録する店も最初に宛先を入れる（§3-7）
- お金の列はまだ作らない（§3-9）

#### 持ち主の決め方（どの形を採るか）

決める前に読んだ事実:

- 店の側の表の RLS は、どれも `tenantId` を前提にしている。`suppliers_tenant_isolation`（`20260809170000_bento_supplier_catalog/migration.sql:29-33`）、`menu_items_tenant_isolation`（同 `:45-49`）、`daily_menus_tenant_isolation`（`20260810140000_bento_daily_menu/migration.sql:37`）、`menu_item_images_tenant_isolation`（`20261126150000_bento_menu_item_image/migration.sql:56-67`）、`supplier_day_progress`・`supplier_deliveries` の `_tenant_isolation`（`20261124120000_bento_supplier_progress/migration.sql:113-130`）
- 子の 5 表（`menu_items`・`menu_item_images`・`daily_menus`・`supplier_day_progress`・`supplier_deliveries`）は、どれも `tenantId` を NOT NULL で持つ（`schema.prisma:883,916,941,1146,1168`）
- 子の表から店への参照は、品目・進み具合・届けたは `supplierId`（FK・`schema.prisma:884,1147,1169`）、写真と日替わりは `menuItemId` を経る（`:917,942`）
- 今の行はどれも、店のテナントか、代理登録した発注元のテナントの `tenantId` を持つ（§2-9 の 1）
- 移す途中（段階 4〜8）の店は、`tenantId`（店のテナント）を残したまま、オーナーのアカウントを持つ。古い経路（`/bento/shop`・`bento.shop.*`）を動かし続けるためである（§4）

| 案 | 中身 | 判断 |
|---|---|---|
| O1: `tenantId` を null 可にするだけ | `tenantId` が null なら自分で持つ店 | 採らない。移す途中の店は `tenantId` を持ったまま店のものになる。`tenantId` の有無では、代理登録の店と移した店を見分けられない。カタログの判定（§3-3）と自テナントの注文の判定（`canUseKitchenForDropOff`）が、段階 7 でこの区別を要る |
| **O2: 持ち主の種別の列 `ownerKind` と CHECK** | 上の表の列。`tenantId` は null 可にする | **採る**。列 1 つと CHECK 3 つで、移す途中の店も含めて区別できる。判定が店の行だけで済み、RLS とカタログの関数が別の表を引かない |
| O3: オーナーのアカウントがあるかで決める | `kitchen_accounts` に行があれば店のもの | 採らない。アカウントを消すか止めると、持ち主が変わってしまう。RLS とカタログの関数が、毎回 `kitchen_accounts` を引くことになる |

O2 の守り:

| 守り | 中身 | 段階 |
|---|---|---|
| `TENANT` は `tenantId` を持つ | `CHECK ("ownerKind" <> 'TENANT' OR "tenantId" IS NOT NULL)` | 1 |
| 状態は `SELF` だけが持つ | `CHECK (("ownerKind" = 'SELF') = ("status" IS NOT NULL))` | 1 |
| `SELF` は `tenantId` を持たない | `CHECK ("ownerKind" <> 'SELF' OR "tenantId" IS NULL)` | 8（移した店の `tenantId` を null にした後の、別の migration） |
| 持ち主と状態の列は、アプリのロールから変えられない | `kitchens` の BEFORE UPDATE のトリガ（**invoker**・search_path 固定）。`current_user = 'atlas_app'` で、`tenantId`・`ownerKind`・状態の列（`status`・`submittedAt`・`approvedAt`・`approvedVia`・`suspendedAt`・`suspendReason`・`photoQuota`）のどれかが変わるなら止める | 1 |
| 店を作るときの形 | `kitchens` の BEFORE INSERT のトリガ（invoker）。`current_user = 'atlas_app'` なら、`TENANT` は状態の列がすべて空、`SELF` は `tenantId` が NULL・`status = 'DRAFT'`・ほかの状態の列が空、でなければ止める | 1 |
| アカウントは `SELF` の店だけを指す | `kitchen_accounts` の BEFORE INSERT OR UPDATE のトリガ（定義者権限・search_path 固定）。指す店が `SELF` でなければ止める | 1 |

- 状態を変える定義者権限の関数（§3-7）の中では `current_user` が所有者になるので、上の UPDATE のトリガを通る。移し替え（段階 4）と片付け（段階 8）は所有者のロールで流すので、これも通る
- v2 は「持ち主の付け替え」を定義者権限のトリガと `session_user` で止め、状態の列は列ごとの UPDATE の権限で守っていた。第 3 版は invoker のトリガ 1 本にまとめた。理由は 2 つ
  - 店の表は工事会社の側のコード（`bento.kitchen.update` ほか）も書く。列ごとの権限にすると、守らない列を全部並べることになり、列を足すたびに権限を書き足す（忘れると UPDATE が落ちる）
  - `session_user` で見ると、状態を変える定義者権限の関数からの書き込みまで止まる。invoker の `current_user` なら、アプリのロールの直の書き込みだけを止められる
- テナントの文脈からは `SELF` の店を作れない。今のテナントのポリシーの WITH CHECK（`"tenantId" = 今のテナント`）と、`SELF` は `tenantId` が NULL という形が両立しないからである
- kitchen の文脈からは `TENANT` の店を作れない。kitchen の文脈のポリシーの WITH CHECK に `"ownerKind" = 'SELF'` を入れる（§3-3）

#### 子の表の持ち主（v2 から何が残り、何が消えるか）

> **店の側の行の持ち主は、親の店と常に同じ。アプリのロールからは付け替えられない。**

| v2 の守り | 第 3 版 | 理由 |
|---|---|---|
| 6 表に `kitchenId` を足す | **消える** | 子の表の `kitchenId`（今の `supplierId` を改名）が、そのまま店＝持ち主を指す。写真と日替わりは品目を経て辿る |
| 子は親から `tenantId` と `kitchenId` を写すトリガ | **`tenantId` を写す分だけ残る** | 5 表の `tenantId` を親から写す（`menu_items`・`kitchen_day_progress`・`kitchen_deliveries` は店から、`menu_item_images`・`daily_menus` は品目から）。BEFORE INSERT OR UPDATE・定義者権限・search_path 固定。今の `menu_items` の WITH CHECK は `tenantId` しか見ないので、テナント T が自分の tenantId を付けて他社の公開店に品目を差し込める（`20260809170000:45-49`）。トリガが店の `tenantId` を写すと、T の WITH CHECK で落ちる。この役目は残る |
| 店の持ち主は付け替えられない | 残る（上の表の UPDATE のトリガ） | — |
| 店を作るときの持ち主 | 残る（上の表の INSERT のトリガ） | — |
| kitchen の側の WITH CHECK は店の集合で見る | **消える** | kitchen の文脈の WITH CHECK は `"kitchenId" = 今の kitchen` だけで足りる。持ち主の列と店の参照が同じ列なので、「持ち主は自分で、店は他人」という行は書けない |
| 6 表に「少なくとも片方」の CHECK | **消える** | 子の表は店の参照（NOT NULL）を必ず持つ。店の表は上の CHECK で守る |
| 6 表に「どちらか一方だけ」の CHECK | 店の表の「`SELF` は `tenantId` を持たない」だけ残る（段階 8） | 子の表の `tenantId` はトリガで親と同じになる |
| 6 表の `tenantId` の NOT NULL を外す | **残る**（段階 1） | `SELF` の店と、その子の行は、段階 8 の後に `tenantId` を持たない |

- トリガを付ける前に、今の子の行の `tenantId` が親と一致しない行が 0 件であることを確かめる（Issue の受け入れ条件）
- BEFORE トリガは RLS の WITH CHECK より先に動く、という PostgreSQL の順序に頼る。これは実 DB のテストで固定する
- 子の表を複合 FK で縛る案は採らない。Prisma の schema に同じ表への relation が 2 本になり、raw SQL だけで足すと drift になるため
- `tenantId` の NOT NULL を外すと、Prisma の型が `string | null` に変わる。`tenantId` を string として読む所が型エラーになる（例: `apps/bento/supplier-access.ts:42`〔改名で `kitchen-access.ts`〕、写真の URL の組み立て `bento-menu-image.ts`）。外す migration と型の波及は 1 つの Issue にまとめる（§5 の 20）。直す量は着手の前に測る

#### 新しく作る表（3 つ）

| 表 | 主な列 | RLS | 備考 |
|---|---|---|---|
| `kitchen_accounts` | `id`, `kitchenId`（FK → `kitchens`）, `authSub`（@unique）, `role`（`KitchenRole`）, `nameEnc`, `emailEnc`, `phoneEnc`, `disabledAt`, `deletedAt`, `createdAt`, `updatedAt` | 有効。kitchen の文脈（自分の店の行）と運営の GUC だけ。文脈の無い引き当ては定義者権限の関数 1 本（§3-3） | オーナーのアカウント。PII は暗号化（§3-1）。部分索引で「1 店にオーナー 1 人」。指す店が `SELF` かをトリガで見る。`atlas_app` から `authSub` と `kitchenId` を変えるのはトリガで止める |
| `kitchen_audit_logs` | `id`, `kitchenId`, `actorId`, `actorKind`（`ACCOUNT` / `OPERATOR`）, `action`, `targetType`, `targetId`, `metadata`, `createdAt` | kitchen の文脈で張る。運営の分は状態を変える関数の中で書く | 店の操作と、運営の状態の変更（止める・再開・写真の枠）の監査（S-5・閲覧を含む）。運営の閲覧は `PlatformAuditLog` に書く（§3-3・§3-6）。`AuditLog` は tenantId が NOT NULL で、actorId が User への FK なので使えない（§2-3）。`actorId` は `ACCOUNT` なら `kitchen_accounts.id`、`OPERATOR` なら `users.id`。FK は張らない |
| `kitchen_signups` | `id`, `authSub`（@unique）, `createdAt`, `cleanedAt` | 有効。何も通さないポリシー 1 本。読み書きは定義者権限の関数だけ（§3-3） | 弁当屋の登録の処理が、管理の API で作った auth ユーザーの sub の記録。片付けの cron は、ここにある sub しか消さない（§3-4）。PII は持たない |

- v2 の `kitchens`（事業者の表）は作らない。店の表がその役を持つ
- 3 表とも、`anon`・`authenticated` から `REVOKE ALL` する（ロールがある環境だけ。存在のガードは `20260804120000_rls_app_role` と同じ作法）。理由は §3-3「Supabase の Data API から触らせない」
- 部分索引は raw SQL になる。`suppliers_published_idx`（改名で `kitchens_published_idx`）と同じく `schema.prisma` に書けない（`20260809170000:14`）。`npm run db:drift-check` が通るかを Issue で確かめる

#### 表の分け方

- 店の表は 1 つ（`kitchens`）のままにし、持ち主の種別の列で分ける（v2 の T1 と同じ）。注文の側から店への参照を張り替えなくてよい（`drop_off_points.defaultKitchenId`・`kitchen_orders.kitchenId`・`kitchen_day_progress` / `kitchen_deliveries`、FK にしていない `GuestQr`・`GuestOrder`・`OrderLine` などの参照。参照の位置は v2 と同じ `20260721000000:138,156`、`20261124120000:50,56`）
- 代理登録の店も同じ表の kitchen（`TENANT`）になる。持ち主は今のまま発注元のテナントで、v2 の K1（発注元だけの取引先・カタログに出さない）の扱いを変えない（§3-8）
- v2 の T2（店を別の表群に移す）は、v2 と同じ理由で採らない。v2 の T3（代理登録の店も事業者に寄せる）は、表の形としては第 3 版で入った。持ち主を店に替えるか（v2 の K2）は §3-8

#### 両側をつなぐ表の持ち方（変えない）

- `OrderCycle`・`Order`・`OrderLine`・`KitchenOrder`・`KitchenOrderCorrection*`・`DropOffPoint`・`GuestQr`・`GuestOrder`・`GuestCapacity`・`GuestItemLimit` は、**発注元のテナントの行のまま** にする
- 店の側の記録である `KitchenDayProgress` と `KitchenDelivery` は、店の行にする（`kitchenId` が持ち主）。発注元はこれまでどおり `*_orderer_read` で読む（`20261124120000:132-142`）。このポリシーは店の表を見ないので、改名のほかは変えなくてよい

### 3-3. 見える範囲の決め方（RLS とアプリ層）

#### 文脈の立て方（kitchen の ID の GUC）

- 弁当屋の context は、オーナーのアカウントの行から `kitchenId` を取る。**ヘッダでは受けない**。1 つのログインは 1 つの店にしかつながらないので、選ぶものが無い
- tx の中で `set_config('app.current_kitchen_id', …, true)` を張る。プールへ漏れない規律（`rls.ts:5-7`）はテナントと同じに守る
- 新しい関数を `rls.ts` に足す: `setKitchenLocal`・`runInKitchenTransaction`・`withKitchenContext`。テナントの 3 つ（`rls.ts:18,28,50`）と同じ形にする

#### テナントの文脈と kitchen の文脈は同時に立てない

- **入口が別なので、構造の上で同時に立たない**。Atlas の context は `app.current_tenant_id` しか張らない。弁当屋の context は `app.current_kitchen_id` しか張らない（§3-4）
- それでも、`setTenantLocal` と `setKitchenLocal` は **相手の GUC を空にしてから自分を張る**（1 つの SQL で 2 つの `set_config` を呼ぶ）。運営の経路（Atlas の入口で店の状態を変える・§3-6）と、所有者で流すスクリプトのための保険である。運営の GUC（`app.current_operator_id`）は、状態を変える関数と、運営が店を読むポリシーの判定（下）だけが読む
- 第 3 版では、この保険の重みが増す。受注の 9 表の読み取りは、テナントの店と kitchen の店を 1 本の関数で答える（下の「ポリシー」）。2 つの GUC が同時に立つと、両方の店の受注が開く
- 静的なガードで、弁当屋の側のコード（`src/server/kitchen/**`）から `setTenantLocal(`・`withTenantContext(`・`runInTenantTransaction(` を呼ばないことを固定する

#### 文脈を立てる前に読み書きする経路

| 経路 | 読む・書く表 | 文脈 | どう通すか |
|---|---|---|---|
| 弁当屋の認証の解決（`authSub` → アカウント） | `kitchen_accounts` | なし | 定義者権限の関数 `kitchen_account_for_sub(sub)`（下） |
| 登録の記録と片付けの cron | `kitchen_signups`（`kitchen_accounts`・`users` の sub も照らす） | なし | 定義者権限の関数（下） |
| 弁当屋の `me`（自分の状態） | `kitchen_accounts`、`kitchens`（名前・状態） | アカウントの `kitchenId` で kitchen の文脈を張ってから `kitchens` を読む | `kitchens` は全開にしない（下） |
| アカウントを作る（`onboarding.createAccount`） | `kitchens` と `kitchen_accounts` を INSERT、`kitchen_audit_logs` を INSERT | 店の id を先に作り、その id で `setKitchenLocal` を張ってから INSERT | kitchen の文脈のポリシーの WITH CHECK（`"id" = 今の kitchen`・`SELF`）で通る。開設（`ops.ts:93-100`）と同じく 1 つの tx |
| 運営の一覧・中身（`ops.kitchen.list` / `get`） | `kitchens`（`SELF` だけ）・`kitchen_accounts`、閲覧の監査 | 運営の GUC | `kitchens_operator_read`（SELECT だけ・下）。閲覧の記録は `PlatformAuditLog` に書く（運営の操作なので） |
| 状態と写真の枠を変える（お店を始める・止める・再開・枠） | `kitchens` の状態の列と `photoQuota`、`kitchen_audit_logs` | お店を始めるは kitchen の GUC、運営の操作は運営の GUC | 定義者権限の関数 3 本（§3-7） |
| 写真の配信（認証なし） | `menu_item_images` | **張らない** | 定義者権限の関数（下の「写真の配信」） |

- 文脈なしで触る 2 表（`kitchen_accounts`・`kitchen_signups`）は、**全開にしない**（第 3 版の点検 H3）。全開だと、sub と店を結ぶ唯一の行（`authSub`・`kitchenId`）が、アプリのバグ 1 つで書き換えられる。Atlas の context はテナントが立たないと素の db を渡す（`context.ts:243-245`）ので、テナントの無い Atlas の経路からも全行が読める。カタログの「文脈の無い接続には何も見せない」（`20260809170000_bento_supplier_catalog/migration.sql:19-23`）の方針からも外れる
  - `kitchen_accounts` の RLS: SELECT・UPDATE は「`"kitchenId" = current_setting('app.current_kitchen_id', true)`」か「`bento_current_operator_is_active()`」。INSERT の WITH CHECK は「`"kitchenId" = current_setting('app.current_kitchen_id', true)`」。`onboarding.createAccount` は先に kitchen の GUC を張るので通る（上の表）
  - 文脈を立てる前の引き当ては、定義者権限の関数 `kitchen_account_for_sub(sub)` 1 本にする。返すのは `id`・`kitchenId`・`role`・`disabledAt`・`deletedAt` だけ（PII は返さない）
  - `kitchen_accounts` の BEFORE UPDATE の invoker のトリガで、`current_user = 'atlas_app'` から `authSub` と `kitchenId` を変えるのを止める（`kitchens` の持ち主のトリガと同じ形・§3-2）
  - `kitchen_signups` には、何も通さないポリシー `kitchen_signups_functions_only`（`FOR ALL USING (false) WITH CHECK (false)`）を 1 本だけ置く。`atlas_app` からは 0 行で、書けない。読み書きは定義者権限の関数だけにする: 登録が sub を記録する `kitchen_signup_record(sub)`（`ON CONFLICT DO NOTHING`）、片付けの cron が候補を引く `kitchen_signup_cleanup_candidates(older_than)`（`users.cognitoSub` にも `kitchen_accounts.authSub` にも無い sub だけを返す）、片付けた印を付ける `kitchen_signup_mark_cleaned(sub)`
  - どの関数も `PUBLIC` から EXECUTE を外し、`atlas_app` にだけ与える（下の「Supabase の Data API から触らせない」）。呼んでよいファイルを静的なガードで固定する（`kitchen_account_for_sub` は弁当屋の context、登録の 1 本は `signUp`、片付けの 2 本は cron の route）
- **v2 では `kitchens` もこの全開の並びにいた。第 3 版では入れない**。店の表は、工事会社のテナントの行（代理登録の店）と受注の判定の材料を持つので、全開にするとテナントの分離が崩れる。`me` は kitchen の文脈を張ってから読み、運営は専用のポリシーで `SELF` の店だけを読む
- `rls-coverage.db.test.ts` は「RLS が有効な表にポリシーが 1 本以上」を本数だけで見る（`:215-224`）。ポリシーが 0 本だと赤になるので、`kitchen_signups` には上の何も通さないポリシーを置く。意図した形であることを、同じ注記の並び（`cron_heartbeats` の全開の注記・`:217-219`）に書き足す
- `setKitchenLocal` を呼んでよいファイルを、最初から許可リストに列挙する: 定義のファイル（`rls.ts`）、弁当屋の context、`onboarding` の router。`app.current_operator_id` を張ってよいのは運営の `ops.kitchen` の router だけ。写真の配信はどちらも呼ばない

#### Supabase の Data API から触らせない

- **今は触れない（2026-11-27 に本番で確かめた）**。Data API が公開するスキーマは `tapp`・`elearning`・`roleplay`・`ozman`・`compas` の 5 つで、`public` は入っていない。Atlas の 55 表をすべて anon key で叩くと、どれも `PGRST205`、`Accept-Profile: public` は `PGRST106` だった
- ただし、このプロジェクトはほかのサービスと共用で、公開するスキーマの設定は誰でも変えうる。`public` が公開スキーマに入ると、anon key は公開の値なので、GRANT があって RLS が無効な表は誰でも読み書きできる（`20260820120000_cron_heartbeat_rls/migration.sql:20-24` の注記）。だから下の守りは「設定を誰かが変えても漏れない」ために残す。どれも migration に数行で済む
- 新しい 3 表は、RLS を有効にし、`atlas_app` にだけポリシーを置き、`anon`・`authenticated` から `REVOKE ALL` する（ロールの存在のガードを付ける）
- 改名の途中に置く古い名前の view（§3-10）も、`anon`・`authenticated` から `REVOKE ALL` し、`atlas_app` にだけ GRANT する。view は `security_invoker` で作る（そうしないと view の所有者の権限で読まれ、RLS を素通りする）
- 新しい定義者権限の関数（カタログの判定・取引のある店と品目の判定・写真の配信・状態と写真の枠を変える 3 本・運営の判定・参照の列のトリガの関数・子の `tenantId` を写すトリガの関数・アカウントの指す店を確かめるトリガの関数・`kitchen_account_for_sub`・`kitchen_signups` を読み書きする 3 本）は、`REVOKE EXECUTE ... FROM PUBLIC` してから `atlas_app` にだけ `GRANT EXECUTE` する。PostgreSQL では関数の EXECUTE は既定で `PUBLIC` に与えられる。定義者権限の関数は RLS を越えるので、Data API の RPC から呼べると穴になる
- 今の migration に `REVOKE EXECUTE` は 1 つも無い。逆に、今の `bento_*` の 8 本は `GRANT EXECUTE ... TO PUBLIC` を明示している（`20260810120000:87-90`、`20261030120000:70`、`20261124120000:104-105`、`20261125120000:33`）。`atlas_app` には全関数の EXECUTE と既定の権限が与えてある（`20260804120000:62,72`）ので、`PUBLIC` から外しても policy の判定は動く
- **EXECUTE の扱いはここで 1 か所に決める**（第 3 版の点検 H5）
  - 今の 8 本のうち改名する 7 本は、R2 の M1 で `ALTER FUNCTION … RENAME TO` で名前だけ替える（§3-10）。改名は権限を変えないので、`PUBLIC` の EXECUTE はそのまま残る。M1 では権限を触らない（改名だけの migration にする）
  - `bento_current_kitchen_ids`（下）は、kitchen の文脈で答えるように本文を替える §5 の 24 で、`PUBLIC` から外して `atlas_app` に与える
  - 残りの今の 7 本（改名した 6 本と `bento_cycle_owned_by_current_tenant`）は、この設計の範囲外（§7 に 1 行）
  - §5 の冒頭の「新しい定義者権限の関数」は、この設計で新しく作る関数（上の括弧の中）だけを指す。改名した関数は入らない
- `public` が Data API の公開スキーマに入っていないことを確かめることを、段階 1 と R2 に入る条件にする（§4。2026-11-27 には入っていなかった。直前にもう一度見る）
- 今ある RLS 無効の 16 表と、今ある定義者権限の関数は、`public` が公開されたときに同じ形で開く。この設計の範囲外である（§7 に 1 行だけ書いた）

#### ポリシー

- `kitchen_audit_logs`: `"kitchenId" = current_setting('app.current_kitchen_id', true)`
- 店の側の 6 表: `*_kitchen_isolation`（FOR ALL）を足す。既存の `*_tenant_isolation` とは OR になる
  - `kitchens`: `"id" = current_setting('app.current_kitchen_id', true) AND "ownerKind" = 'SELF'`（USING と WITH CHECK）
  - `menu_items`・`kitchen_day_progress`・`kitchen_deliveries`: `"kitchenId" = current_setting('app.current_kitchen_id', true)`（USING と WITH CHECK）
  - `menu_item_images`・`daily_menus`: `EXISTS (SELECT 1 FROM "menu_items" m WHERE m."id" = "menuItemId" AND m."kitchenId" = current_setting('app.current_kitchen_id', true))`。副問い合わせは `menu_items` の RLS の下で動くが、`menu_items` のポリシーはこの 2 表を見ないので再帰しない
  - v2 の WITH CHECK の「`supplierId IN (SELECT bento_current_kitchen_shop_ids())`」は要らなくなった（§3-2 の「子の表の持ち主」）
- **受注の 9 表には、新しいポリシーを足さない**。今の店が受注を読むポリシー（`orders_supplier_read` ほか・改名で `*_kitchen_read`）は、どれも関数 `bento_current_tenant_shop_ids()`（改名で `bento_current_kitchen_ids()`）を通して「自分の店」を決めている（§2-4）。この関数を、kitchen の文脈でも答えるように 1 本作り直す
  - **作り直すのは `CREATE OR REPLACE` で本文だけ**（同じ名前・同じ引数の型・同じ戻りの型）。policy は関数を名前でなく OID で持つので、`DROP FUNCTION` と `CREATE FUNCTION` にすると OID が変わり、policy が古い関数を指したままになるか、DROP が依存で落ちる（§3-10）。`CREATE OR REPLACE` なら OID が残り、11 本の policy がそのまま新しい本文を呼ぶ

  ```sql
  SELECT k."id" FROM "kitchens" k
  WHERE k."deletedAt" IS NULL
    AND (
      k."tenantId" = current_setting('app.current_tenant_id', true)
      OR (k."id" = current_setting('app.current_kitchen_id', true) AND k."ownerKind" = 'SELF')
    )
  ```

  - これで、受注・明細・サイクル・届け先・ゲスト注文・その明細・発注・訂正・訂正の明細の 9 表の読み取りと、進み具合・届けたのテナントの側の WITH CHECK（`20261124120000:117-120,127-130`）が、kitchen の文脈でも効く
  - テナントの文脈での答えは今と同じ（kitchen の GUC は空なので、後ろの条件は何も足さない）
  - v2 の `bento_current_kitchen_shop_ids()` と、9 表に足す `*_kitchen_shop_read`（v2 の §5 の 10・11）は要らなくなった
  - 危険は、2 つの GUC が同時に立つと両方の店が開くこと。setter が相手を空にする保険と、静的なガードで止める（上）
- **`order_lines` の店の側の読み取りだけは、明細の単位にする**（第 3 版の点検 M3）。今の `order_lines_supplier_read` は `bento_order_is_for_shop("orderId")` で注文の単位に開く（`20260810120000_rls_bento_shop_read/migration.sql:98-101`）。同じ注文に店 K と店 K2 の品目が入ると、K から K2 の明細（品名・単価・数量・備考）まで読める。今はアプリ層の `linesForShop`（`routers/bento/internals.ts:480-487`）だけで絞っている。自分で登録する店どうしは別の事業者なので、絞り 1 か所の抜けで競合の受注が漏れる
  - 定義者権限の関数 `bento_order_line_is_for_kitchen(line_id)` を足す。判定は `linesForShop` と同じ規律にする: 「`menuItemId` の品目の `kitchenId` が自分の店（`bento_current_kitchen_ids()`）」か「`menuItemId` が null で、注文の拠点の既定（`defaultKitchenId`）が自分の店」
  - `order_lines_kitchen_read`（改名の後の名前）の USING を、この関数に替える（`ALTER POLICY … USING (…)`。policy の名前は変えない）。`PUBLIC` から EXECUTE を外す
  - 発注元のテナントの文脈の読み取りは、`order_lines_tenant_isolation`（自分の注文の明細は全部）のままで変わらない。変わるのは、店の側から読める明細が自店の分だけになること。今の店のテナントの経路（`/bento/shop`）も `linesForShop` で同じ分しか使っていないので、返す結果は変わらない見込み。ほかに店の側で明細を数える所が無いかは、Issue で `rg` して caller 経由のテストで確かめる（**未確認**）
- `supplier_members` には kitchen のポリシーを足さない（段階 8 で消す）
- RLS が絞るのは店の単位まで。1 店 = 1 kitchen なので、店ごとの絞り込みはこれで終わる。ただし、1 つの注文に 2 つの店の明細が入る `order_lines` だけは、上のとおり明細の単位で絞る

#### カタログに出すかは DB で判定する

今は「`publishedAt IS NOT NULL`」だけでカタログに出る（`20260809170000:35-63`）。一方、kitchen の文脈からは `publishedAt` も書ける。アプリの判定 1 か所が抜けると、確認前の店がカタログと QR に出る。そこで DB で判定する（v2 と同じ）。

- 定義者権限の関数 `bento_kitchen_is_listed(kitchen_id)` を作る。中身は次のとおり
  - 店が削除されておらず、`publishedAt IS NOT NULL`
  - かつ、`ownerKind = 'TENANT'`（今の店）か、`status = 'APPROVED'`
  - 段階 7 で、`TENANT` の店（代理登録の店・§3-8 の K1）をカタログから外す。関数の中身を差し替える
  - 外す前に、**ほかのテナントがその店を使っていないか** を確かめる（第 3 版の点検 M2）。今は `publishedAt` だけでカタログに出る（`20260809170000_bento_supplier_catalog/migration.sql:35-42`）ので、発注元 T が代理登録して公開した店 P を、別の会社 U が拠点の既定や QR に選んでいることがありうる。そのまま外すと、U の新しい注文が `NOT_VISIBLE` になる（今の `apps/bento/supplier-access.ts:37-50`）。また `bento_current_kitchen_ids()` のテナントの側が P を「T の店」と答えるので、T は U の注文とゲスト注文（届け先・呼び名）を受注の読み取りの policy で読み続ける。K1 の「発注元だけの取引先」の約束が、既にある参照の分だけ守られない
  - だから段階 7 に入る検査（§4・§5 の 62）に「`TENANT` の店を、その店の `tenantId` と違うテナントの `drop_off_points`（チャネル経由）・`guest_qrs`・直近の `orders`/`guest_orders` が参照している件数 0」を足す。0 でなければ、その店を `SELF` に移す（段階 4 の一覧に足す）か、U の拠点の既定と QR を替えてから進む
- カタログの読み取りの 4 本（`kitchens`・`menu_items`・`daily_menus`・`menu_item_images` の `*_catalog_read`）を、この関数で書き直す。テナントの文脈が空なら何も見せない条件（coalesce）は残す。だから kitchen の文脈からは、ほかの店のカタログは見えない
- あわせて、`kitchens` の BEFORE INSERT OR UPDATE のトリガで、`SELF` で `APPROVED` でない店の `publishedAt` を null から日時に変えるのを止める
- `status` を `APPROVED` にできるのは、状態を変える定義者権限の関数だけにする（§3-2 のトリガ・§3-7）

#### 発注元が「取引のある店」を読む

店を止めたり、カタログから外したりすると、発注元はその店の行を読めなくなる。発注元が他社の店を読む手段がカタログしか無いためである。そうなると、次の処理が黙って落ちる（v2 と同じ）。

- 締めの後の発注メール（`KitchenOrder.kitchen` を join する・今の `routers/bento/internals.ts:896-903`、自動の締めは発注元の文脈で動く・`bento-cutoff-sweep.ts:348,392`）
- 月の注文書（`internals.ts:1234-1238`）
- 発注の確定。`bakeSupplierOrders`（`internals.ts:1973`・改名で `bakeKitchenOrders`）→ `loadDispatchOrders`（`:1909,1984`）→ `resolveLineSuppliers`（`:420-433`・改名で `resolveLineKitchens`）と進み、注文の明細の品目から店を引く。店を止めると品目が読めず `UNRESOLVED_SUPPLIER_KEY`（改名で `UNRESOLVED_KITCHEN_KEY`）で確定が止まる（`:431`）

そこで、カタログとは別に、読み取りだけのポリシーを 2 本足す。

- `kitchens_orderer_read`: 今のテナントの `kitchen_orders`（サイクル経由）、`drop_off_points.defaultKitchenId`（チャネル経由）、`guest_qrs.kitchenId` が参照する店
- `menu_items_orderer_read`: 今のテナントの `order_lines`・`guest_order_lines` が参照する品目
- 判定は定義者権限の関数に閉じ込める（相手の表の RLS が絡まないように・`20261124120000:65-71` と同じ理由）
- その分、非公開の店でも、取引のある発注元からは店の名前と宛先が見える。広がるのは「自分が発注した相手」に限られる

**参照の列は、書くときに DB で確かめる。** 上の 2 本は「今のテナントの行が参照している店・品目」を開く。参照の列は発注元が自分で書く行にある。だから、発注元が非公開の店の id を書けば、その店が読めてしまう。今のテナントの WITH CHECK は `tenantId` しか見ない。アプリの判定（`canUseKitchenForDropOff`）は書く経路ごとにあるが、1 か所抜ければ開く。

- 次の列に BEFORE INSERT OR UPDATE のトリガを付ける（定義者権限・search_path 固定・列が変わったときだけ判定する）
  - `drop_off_points.defaultKitchenId`、`guest_qrs.kitchenId` → 参照する店が「掲載中」（`bento_kitchen_is_listed`）か、その行のテナントが持つ店（`kitchens.tenantId` が「行のテナント」）でなければ止める
  - `order_lines.menuItemId`、`guest_order_lines.menuItemId` → 参照する品目の店に、同じ判定をする
  - `kitchen_orders.kitchenId` → **掲載中かを見ない**（第 3 版の点検 H1）。代わりに「その店が、そのサイクルの注文から導かれる店か」を見る。導かれるのは、締めの振り分け（`bakeKitchenOrders` → `loadDispatchOrders` → `routeOrdersToKitchens`）が読む材料と同じ: そのサイクルの `order_lines` の品目の店、品目の無い明細の注文の拠点の既定の店、そのサイクルの PAID の `guest_orders` とその明細の品目の店。どれでもなければ止める
    - 掲載中かで見ると、締めの前に店を止めた日の締めがまるごと落ちる。締めの cron は 1 サイクルを 1 tx で CLOSED にして焼き込み（`bento-cutoff-sweep.ts:634-650`）、焼き込みは店ごとに `kitchen_orders` を INSERT する（今の `routers/bento/internals.ts:1999-2000`）。止めた店の 1 行で落ちると tx ごと巻き戻り、同じ日のほかの店への発注も出ない。cron は 15 分ごとに同じ失敗を繰り返す。§6 の既定「締め切った注文は店に送る」にも反する
    - 振り分けの関数には管理者の手動の上書き（`overrides`・`apps/bento/allocation.ts:59,71`）の口があるが、今は本番のコードから渡す所が 0 件（`rg -n overrides backend/src`・テストを除く）。上書きを使い始めるときは、このトリガの判定に上書きの先を足す
    - `kitchen_orders` は締めの処理だけが作る行で、材料の `order_lines`・拠点・QR は上のトリガを通っている。それでも「導かれる店か」を見るのは、アプリのバグで材料と違う店の行を書かれると、`kitchens_orderer_read` がその店を開くからである
- **「行のテナント」の出し方は表ごとに決める**（第 3 版の点検 M1）。`guest_qrs` のほかは `tenantId` の列を持たない（`schema.prisma:978-1013`・`:1056-1074`・`:1313-1327`）。GUC（`app.current_tenant_id`）は使わない。所有者のロールで流す seed・移し替え・テストの DB でも同じ答えにするためである

  | 表 | 行のテナント |
  |---|---|
  | `drop_off_points` | `order_channels.tenantId`（`channelId` 経由） |
  | `guest_qrs` | 自分の `tenantId` |
  | `order_lines` | `orders` → `order_cycles.tenantId` |
  | `guest_order_lines` | `guest_orders.tenantId` |

  - `order_lines` は INSERT のたびに `orders` と `order_cycles` を引く。主キーの 2 回の引き当てで、注文の明細の数は 1 注文に数行なので、重さは許せる見込み（実測は Issue で）
- 段階 4〜7 の間は、移した店の行も店のテナントの `tenantId` を持つ。だから「その行のテナントが持つ店」には移した店も入る
- トリガが通った後で店を止めても、すでに書いた行は残る。だから止めた後も取引のある発注元は読める。これは上のねらいどおりである
- もう 1 つの案「読める条件を、確定の処理が作る行（`kitchen_orders`）だけに絞る」は、v2 と同じ理由で採らない（品目は確定の前に注文の明細から引く）
- 止めた店の、締め切る前の注文を確定するか止めるかは §6 の既定（締め切った注文は送る）に従う。止めるならアプリ層で明示して止め、発注元に知らせる（RLS で読めなくして黙って止めない）

#### 「新しい注文を止める」と「見えなくする」を分ける

| 操作 | 何が起きるか | どう作るか |
|---|---|---|
| 店を止める（`SUSPENDED`） | カタログと QR から消える。新しい注文を受けない。発注元はすでに取引のある店を読める | `kitchens.status` を変えるだけ。`publishedAt` は触らない |
| 店が自分で非公開にする | 同上 | `publishedAt` を null にする |
| 確定済みの注文 | §6 の既定で決める | — |

- 新しい注文を受けるかの判定 `canUseKitchenForDropOff`（今の `apps/bento/supplier-access.ts:37-50` の `canUseSupplierForDropOff`）のうち、**`publishedAt` の側だけ** を「掲載中か（`bento_kitchen_is_listed` の結果）」に替える。呼び出し元は注文の作成（`bento.ts:2543-2551`）と QR の注文（`bento-guest.ts:186-191`）ほか
  - 自テナントの側は残す。全部を「掲載中か」に替えると、段階 7 で代理登録の店がカタログから外れた時点で、発注元が自分の取引先に注文できなくなる
  - **段階 2〜7 の自テナントの条件は「`tenantId` が今のテナント」だけ** にする。段階 4 で移した店も、店のテナント自身からは今までどおり注文できる
  - **段階 7 で**、条件を「`tenantId` が今のテナント、かつ（`ownerKind = 'TENANT'` か `status = 'APPROVED'`）」にする（§5 の 63）。止めた（`SUSPENDED`）店と `DRAFT` の店には、店のテナント自身からも注文できなくなる。だから段階 4 で、使われている店を `APPROVED` で移しておく（§4）
    - 「`ownerKind = 'TENANT'` だけ」にしない（第 3 版の点検 M8）。それだと、`APPROVED` で移したが非公開（`publishedAt` が null）の店は「掲載中か」で判定され、店のテナント自身の注文と QR が `NOT_VISIBLE` で止まる。今は自テナントなら `publishedAt` を見ない（`apps/bento/supplier-access.ts:41-44`）ので、非公開のまま自分で注文している店がありうる
    - 段階 8 で移した店の `tenantId` を null にすると、この条件は効かなくなり、店のテナントからの注文はカタログ（掲載中か）でしか通らない。段階 4 の一覧に「自テナントの注文か QR があり、`publishedAt` が null」の店を別に出し、段階 8 の前に、公開してもらうか、店のテナントの注文を止めるかを店と決める（§4）
  - その代わり、段階 6（止める機能ができる）から段階 7 までの間は、止めた（`SUSPENDED`）店でも、**店のテナント自身の注文とその QR は止まらない**。止まるのは他のテナントからの注文だけである。この間に店を止めるときは、店のテナントの QR も運営が手で止める（runbook に書く）
- `kitchens_orderer_read` が入ると、止めた店の行も発注元から読める。判定を変えないと、止めた店に新しい注文が入る。だから、この 2 つは同じ段階で出す

**`publishedAt` で「見えるか」を決めている所を、全部「掲載中か」に替える。** `canUseKitchenForDropOff` だけでは足りない。`rg -n publishedAt backend/src`（テストと生成物を除く）で探すと、次の所が `publishedAt` を見て「見える」としている（行は今のコード）。

| 所 | 今の判定 |
|---|---|
| `routers/bento.ts:2064`（カタログの一覧） | `where: { publishedAt: { not: null } }` |
| `routers/bento.ts:541-543`（品目を見せるか） | `tenantId === 今のテナント \|\| publishedAt !== null` |
| `routers/bento/internals.ts:1740-1742` | 同上 |
| `routers/bento/internals.ts:624`、`bento.ts:2545`、`bento-guest.ts:188` | `publishedAt` を読んで `canUseSupplierForDropOff` に渡す |

- 判定は DB の関数 `bento_kitchen_is_listed` を 1 つの正にする。アプリ層は、店の id の束を渡して掲載中の id を返す手助けの関数（`$queryRaw` で関数を呼ぶ）を 1 本だけ持ち、上の所はそれを使う
- この置き換えは §5 の 29 に入れる。漏れが無いことを、`publishedAt` を「見えるか」に使う所を数える静的なテストで固定する（書き込み〔`bento.ts:215-233` の公開の切り替え〕と出力の列は数えない）

#### 写真の配信（認証なし）

- 今の配信は `/api/bento/menu-image/<tenantId>.<publicKey>` で、写真の行のテナントの文脈を `setTenantLocal` で張って引く（`bento-menu-image.ts:6-13`）
- `SELF` の店の写真では、**認証なしの経路で kitchen の文脈を張らない**。kitchen の文脈は、店の側の 6 表の書き込みと受注の 9 表の読み取りを一度に開くためである
- 代わりに、`publicKey` だけを受けて写真の行を返す定義者権限の関数を 1 本置く。返すのは、品目が削除されておらず、品目の店が `SELF` の写真だけ
  - 「店が掲載中か」は条件に入れない。入れると、「お店を始める」の前（`DRAFT`）の店が自分のメニューの写真を見られない。今の配信も掲載を見ていない（`bento-menu-image.ts:86-88`）。秘密は 24 バイトの乱数の `publicKey`（`:7-8,39`）
- `SELF` の店の写真の URL は `/api/bento/menu-image/<publicKey>` の形にする。弁当屋の画面からも、注文する側の画面からも同じ URL で読む
- 古い形（`<tenantId>.<publicKey>`）は **消さない**。代理登録の店（`TENANT`）の写真は、段階 8 の後もこの形でしか配信できない
- レート制限は今の 3 方針（IP・鍵・全体・`bento-menu-image.ts:18-22`）をそのまま使う

#### アプリ層の判定

- `assertShopMember`（`internals.ts:539-556`）の後継は **作らない**。v2 の `assertKitchenShop(ctx, supplierId)` は要らなくなった
  - 弁当屋の procedure は、店の id を入力で受けない。店は `ctx.kitchenId`（アカウントの行から引いたもの）だけである
  - 品目・サイクルなど行の id を受ける procedure は、RLS に加えて `where` に `kitchenId: ctx.kitchenId` を入れる（二重にする）。どの procedure が入れるかは網羅のテストで数える（§3-6）
- v2 の「STAFF なら割り当ての店か」も、今の 2 段目（テナントのずれを止める判定・`internals.ts:547-552`）も要らない

#### 静的なガード（`rls-activation.test.ts`）を GUC ごとに書き直す

今のガードは、`rls.ts` の `set_config` がちょうど 2 か所で、どちらも `'app.current_tenant_id'` であることを固定している（`rls-activation.test.ts:120-140`）。kitchen の GUC を足すと赤になり、緩めると「値を固定値にする変異」を見逃す。

- GUC ごとに、`set_config` の場所の数・設定名・プレースホルダ・`is_local=true` を固定する
- 「相手の GUC を空にする」呼び出しも形で固定する
- `setKitchenLocal(` の呼び出し元を、上の許可リストで固定する
- `baseDb` / `baseTx` の許可リストは増やさない方針にする。`ops.kitchen` の router は `operatorProcedure` が差し替えた素の db を使う（今の `ops.*` と同じ）

#### 運営が店を読む（`kitchens_operator_read`）

- `ops.kitchen.list` / `get` は文脈の無い db で動く（`trpc.ts:257-281`）。v2 では `kitchens`（事業者）が全開だったので読めた。第 3 版の `kitchens` は全開にしないので、このままでは 0 行になる
- そこで、SELECT だけのポリシー `kitchens_operator_read` を足す: `"ownerKind" = 'SELF' AND bento_current_operator_is_active()`
  - `bento_current_operator_is_active()` は定義者権限の関数。`app.current_operator_id` の GUC を読み、`platform_operators` に有効な行があるときだけ true を返す。kitchen の GUC とテナントの GUC が空でなければ false
  - `TENANT` の店（代理登録の店）は開かない。それは発注元のテナントの持ち物である
- 運営の GUC を張ってよいのは `ops.kitchen` の router だけ（静的なガード・§3-6）

#### テスト

- RLS を確かめる実 DB のテストは、**`atlas_app` のロールで** 接続して走らせる。所有者で接続すると RLS を素通りして、緑のまま本番で壊れる。前例は `rls-anchor-invitation.db.test.ts` と `test-support/app-role-login.ts`
- 確かめること
  - 別の店の受注・品目・進み具合が読めない、書けない
  - 品目の `kitchenId` に他の店を入れると落ちる（kitchen の文脈）
  - テナントの文脈で、他社の公開店に自分の tenantId を付けて品目を差し込むと落ちる（子の `tenantId` を写すトリガ）
  - 持ち主と状態の列を `atlas_app` から書き換えると落ちる。状態を変える関数からは書ける
  - `APPROVED` でない `SELF` の店はカタログに出ない。`publishedAt` を立てられない
  - 止めた店を、取引のある発注元は読める。新しい注文は入らない。締めの前に止めた店の注文も、締めの焼き込み（`kitchen_orders` の INSERT）が通る
  - `kitchen_orders` に、そのサイクルの注文から導かれない店の行を書くと落ちる
  - 所有者の接続でも、自テナントの非公開の代理登録の店を拠点の既定にできる（「行のテナント」を GUC で出していないこと）
  - kitchen の文脈で、同じ注文に入ったほかの店の `order_lines` が 0 行（明細の単位の読み取り）
  - テナントの文脈での受注の読み取りが、関数を作り直す前と同じ行を返す（9 表）
  - `setTenantLocal` の後に `setKitchenLocal` を呼ぶと、テナントの GUC が空になる（逆も）
  - kitchen の GUC を張った経路から `kitchen_operator_set_status` を呼ぶと止まる（店が自分で再開できない）
  - 運営の GUC で、`SELF` の店だけが読める。`TENANT` の店は読めない。`platform_operators` に無い id では読めない
  - 発注元が、掲載中でない他社の店の id を `drop_off_points`・`guest_qrs`・`order_lines` などに書くと落ちる
  - `anon`・`authenticated` のロールがある環境で、新しい 3 表が読めず、新しい定義者権限の関数を呼べない
  - 文脈の無い `atlas_app` の接続から、`kitchen_accounts` と `kitchen_signups` が 0 行。kitchen の文脈から、ほかの店のアカウントが読めず、自分の行の `authSub`・`kitchenId` を書き換えられない

### 3-4. ログインとトークンの分け方

#### 何を共用し、何を分けるか

| もの | Atlas | 弁当屋 | 共用か |
|---|---|---|---|
| メールとパスワード（Supabase Auth） | 同じプロジェクト | 同じプロジェクト | **共用**（11-27 の 4） |
| JWT の検証（iss・aud・JWKS） | `createOidcJwtVerifier` | 同じ検証器を使う | 共用（同じ発行元なので） |
| sub を引く表 | `users.cognitoSub` | `kitchen_accounts.authSub` | **分ける** |
| API の入口 | `/api/trpc`（`appRouter`） | `/api/kitchen/trpc`（`kitchenRouter`） | **分ける** |
| tRPC の instance・context・procedure | `server/trpc.ts`・`server/context.ts` | `server/kitchen/` の中に別に持つ | **分ける** |
| ブラウザのセッション | `atlas.session` と Supabase の既定の保存先 | 別の名前の保存先（`storageKey`） | **分ける** |
| ログインの画面 | `/login` | `/kitchen/login` | **分ける** |

#### Atlas のトークンで弁当屋の API に入れない。逆も入れない

トークンは同じ種類である（同じ Supabase が発行し、iss と aud も同じ）。だから、トークンの中身では分けられない。**「sub をどの表で引くか」で分ける**。どこで保証するかは次のとおり。

1. **弁当屋の入口は `kitchen_accounts` でしか sub を引かない**
   - 弁当屋の context（`server/kitchen/context.ts`）は、検証済みの sub で `kitchen_accounts` を引く。行が無い・`deletedAt` か `disabledAt` が入っている、のどちらかなら null。行があれば、その `kitchenId` で kitchen の文脈を張ってから店の行を読み、店が消えていれば null（＝通さない）
   - `users` は引かない。Atlas の User があっても、弁当屋の API には入れない
2. **Atlas の入口は `users` でしか sub を引かない**（今のまま）
   - `resolveAuthUser` は `users` を引き、無ければ null（`resolve-user.ts:28-32`）。`enforcedProcedure` は UNAUTHORIZED にする
   - `kitchen_accounts` は引かない。弁当屋のアカウントがあっても、Atlas の業務の API には入れない
3. **router が別なので、片方の入口から相手の procedure に届かない**
   - `/api/trpc` に載るのは `appRouter` だけ。`/api/kitchen/trpc` に載るのは `kitchenRouter` だけ
   - ws-server も `appRouter` だけを載せる（今のまま）。弁当屋は subscription を使わない
4. **機械の柵**
   - backend の `lint:arch`（`.dependency-cruiser.cjs`）にルールを 2 本足す
     - `src/server/kitchen/**` から `src/server/routers/**`・`src/server/router.ts`・`src/server/trpc.ts`・`src/server/context.ts`・`src/server/auth/resolve-user.ts` を import しない
     - `src/server/routers/**`・`src/server/router.ts`・`src/server/trpc.ts`・`src/server/context.ts` から `src/server/kitchen/**` を import しない
   - 静的なテスト（`rls-activation.test.ts` と同じ作り方）
     - 弁当屋の context のファイルが `.user.` を引かない
     - Atlas の `resolve-user.ts` と `context.ts` が `kitchenAccount` を引かない
   - caller 経由のテスト（本番と同じ経路）
     - `users` にだけある sub で、弁当屋の procedure を呼ぶと UNAUTHORIZED
     - `kitchen_accounts` にだけある sub で、Atlas の `enforcedProcedure` を呼ぶと UNAUTHORIZED
     - 両方にある sub は、両方に入れる（同じ人。承知の上）
5. **スタブ認証**（ローカルとテストだけ）
   - Atlas は `x-stub-user-id`（`auth/stub.ts:15`）で `users.id` を引く。弁当屋は別のヘッダ（`x-stub-kitchen-account-id`）で `kitchen_accounts.id` を引く。片方のヘッダで相手に入れない
   - 本番で無効にする 3 重の柵（`stub.ts:2-5`、`from-env.ts:49-61`）を同じ形で持つ

同じメールで両方に登録した人は、sub が 1 つになる。だから同じトークンで両方に入れる。これは 11-27 の 4 で承知の上である。

#### Atlas の「sub だけで通る経路」と弁当屋の auth ユーザー

Atlas には、User を持たない人も呼べる経路が 2 つある（`routers/auth.ts`）。弁当屋の auth ユーザーがこれを呼んだときを確かめた。

| 経路 | 弁当屋だけの人が呼ぶと | ぶつかるか |
|---|---|---|
| `auth.me`（`auth.ts:126-162`） | `authenticated: true, linked: false` を返す。何も漏れない | ぶつからない |
| `auth.claimAccount`（`auth.ts:167-252`） | 有効な招待コードを持っていれば、その pending User の `cognitoSub` が自分の sub になる（`:202-214`）。コードは 192 bit の乱数（`auth/claim-code.ts:14-16`）で、失敗の理由は一律 invalid（`:192`） | 表としてはぶつからない。`users.cognitoSub` と `kitchen_accounts.authSub` は別の表で、どちらも一意。ただし **漏れたコードは、今でも誰でも使える**（下の「誰でも sub を持てる」） |

- `claimAccount` の「もう紐付いている」判定（`auth.ts:178-184`）は `users` だけを見る。弁当屋のアカウントがあっても「済み」にはならない。これも正しい
- `createJwtResolveIdentity`（`resolve-user.ts:64-70`）は sub を返すだけで、どの表も引かない。ただし同じファイルに `users` を引く `resolveAuthUser` がある。だから弁当屋の側は `resolve-user.ts` を import せず、検証器（`auth/jwt.ts` の `createOidcJwtVerifier`）だけを使う。bearer の取り出しと sub の解決は数行なので、弁当屋の context で書く

#### Supabase のプロジェクトは、ほかのサービスと共用である（2026-11-27 に本番で確かめた）

本番の Supabase を、読むだけで確かめた（2026-11-27・`/auth/v1/settings` と Data API）。設計の前提をこれに合わせた。

| 項目 | 本番の値 | 設計への意味 |
|---|---|---|
| 公開サインアップ（`disable_signup`） | **false ＝ 開いている** | 今でも、anon key で誰でも `signUp` できる。第 2 版の初めの「閉じたまま」は誤りだった |
| 匿名のサインイン（`anonymous_users`） | false | 匿名のトークンは出ない |
| メールの自動確認（`mailer_autoconfirm`）・電話の自動確認（`phone_autoconfirm`） | どちらも false ＝ 確認が要る | 既にあるメールで `signUp` すると、偽の user が返る形（`GoTrueClient.d.ts:297-299`） |
| SMS の送り手 | twilio | — |
| GoTrue の版 | v2.199.0 | 同じ版を手元の Docker で立てて、管理の API と公開の口の動きを確かめた（2026-11-27・下の「登録で、メールが登録済みかを漏らさない」）。手元では、`disable_signup=true` でも admin の `createUser`・`/invite`・`generate_link`（invite / signup / magiclink）は動き、公開の `/signup` だけが 422 `signup_disabled` だった |
| プロジェクト `ugrahnnstzbggmpfwwgk` の使い手 | **Atlas 専用ではない**。Data API が公開するスキーマは `tapp`・`elearning`・`roleplay`・`ozman`・`compas` の 5 つ | `auth.users` は、ほかの 5 つのサービスの利用者と共用。メールのテンプレート・リダイレクト URL・レート制限などの Auth の設定も共用 |
| Data API と `public` | `public` は公開されていない。Atlas の 55 表をすべて anon key で叩くと、どれも `PGRST205`。`Accept-Profile: public` は `PGRST106` | 今は、Atlas の表は Data API から触れない |

ここから次のことが言える。

- **Atlas の側の都合だけで、公開サインアップを閉じられない。** ほかのサービスが使っているかもしれないからである。だから設計は「公開サインアップは開いている」を前提にする
- **ほかのサービスの利用者も、有効な sub を持っている。** その人は、そのサービスのパスワードで `/login` にも `/kitchen/login` にも入れる（User も弁当屋のアカウントも無いので、何もできないが、`auth.me`・`claimAccount` と、弁当屋の `me`・`onboarding.createAccount` は呼べる）
- **Supabase のメールのテンプレートは使わない。** テンプレートはほかのサービスと共用なので、弁当屋や Atlas に合わせて変えられない。リンクは管理の API で作り、こちらのメール（Resend）で送る（§6 の既定）

#### 誰でも sub を持てる（Atlas の招待コードの穴は #1086 で手当てする・前提）

- 公開サインアップが開いているので、**今でも誰でも sub を持てる**。弁当屋の登録が新しく開ける穴ではない。第 2 版の点検（H1）は「弁当屋の登録で開く」としていたが、本番の設定を見ると今すでにある脅威である
- `auth.claimAccount` は identity とコードしか見ない（`auth.ts:167-214`）。開設のコードは OWNER_ADMIN の pending User に付く（`ops.ts:140,152`）。だから、漏れたコードを、自分で作った sub で使うと、そのテナントの OWNER_ADMIN になれる
- 事実として、pending の User は電話番号だけで作り、メールを持たない（招待 `member.ts:350-370`、開設 `ops.ts:125-145`。どちらも `phoneEnc`・`phoneIdx`・仮の表示名・コードのハッシュだけを書く）。JWT の検証（`auth/jwt.ts`）は sub しか返さない（`:41,68-71`）。だから今の形のままでは、claim のときにメールで照らす手が無い
- **この穴は Issue #1086 で手当てする。この設計では #1086 を前提にする**。この設計の Issue には数えない
  - #1086 のおすすめ: 招待のときにログインのメールを受け取って pending User に書き、claim のときに JWT の `email` と照らす
  - これに伴って、Atlas の検証器が sub のほかに `email` を読む。ADR-5a「トークンは identity のみ」（`jwt.ts:40-41` の注記）の範囲の直しも #1086 の中で行う
- **弁当屋の段階 6（登録を開く）に入る前に、#1086 が本番に入っていること** を、段階 6 に入る条件にする（§4）。弁当屋の登録は管理の API で auth ユーザーを作るので、sub を作る口が 1 つ増える。今ある穴をふさいでから口を増やす
- 弁当屋のオーナーが後で工事会社に招かれるときは、#1086 の形なら、招く側がそのログインのメールを招待に書けば、そのログインで claim できる

#### 登録で、メールが登録済みかを漏らさない

Supabase の `signUp` をブラウザから呼ぶ形は採らない。GoTrue v2.199.0（本番と同じ版）を手元の Docker で立て、2 つの手で別々に試した結果（2026-11-27・coordinator から受け取った。Q1〜Q8 で 2 つの手の食い違いは無かった）を、下で「手元の GoTrue」と書く。理由は 2 つある。

1. 公開の `POST /signup` は、本番と同じ設定（`disable_signup=false`）で、メールが登録済みかで返事を変える（手元の GoTrue）
   - 新しいメール: 本物の user（`identities` が 1 件）
   - 確認済みの既存: 偽の user。id は毎回ランダムで、`identities` は空。メールは送らない
   - invite だけの未確認の既存: 本物の id が毎回返る。「Confirm your email」のメールが送られ、運営の invite のリンクが無効になる
   - 応答の時間の中央値: 新しいメール 85ms、既存 43〜53ms
   - `@supabase/auth-js` 2.110.8 の注記（`frontend/node_modules/@supabase/auth-js/dist/module/GoTrueClient.d.ts:297-299`）の「偽の user が返る」は正しかった。`identities` が空になることも確かめられた
2. ブラウザから `signUp` を呼ぶと、Supabase のメールのテンプレートでメールが出る。テンプレートはほかのサービスと共用なので、文面を弁当屋に合わせられない。「既に登録がある」ことを本人に知らせるメールも出せない

そこで、次の形にする。

- **約束は「Atlas と弁当屋の backend の経路では、登録済みかを漏らさない」にする。GoTrue の公開の口からは分かる。** anon key は公開の値で、プロジェクトは共用なので、公開の口は閉じられない。手元の GoTrue では次のとおりだった。これはこちらの backend では塞げないので、§7 のリスクに残す
  - `/signup`: 上の 1 のとおり、本文と時間で分かる
  - `/otp`（`create_user=false`）: 無いメールに 422 `otp_disabled`
  - `/recover`: どちらも 200 だが、時間が 11ms と 35〜39ms で分かる
  - `/magiclink` も、どの設定でも本文か時間で分かる
- **登録は backend が受ける**（弁当屋の router の公開の procedure `signUp`）
  1. 受けるのは **メールだけ**。パスワードはここでは受けない
  2. レート制限を Supabase に触る前に 3 段で掛ける: IP・メールの HMAC・全体。写真の配信の 3 方針（`bento-menu-image.ts:18-22`）と同じ形。**この自前の制限は必ず要る**。手元の GoTrue では、admin の `/invite` に 1 分の制限が無く、Supabase の送信の枠（1 時間 30 通）も、こちらは generate_link と Resend で送るので使わない。だから Supabase の側では何も絞られない
  3. **返事を先に返す**。画面の返事は常に「メールを送りました」で、Supabase とメールの処理は返事の後に回す（Next.js の `after()` か、キュー）。枝ごとに処理の時間が違っても、返事の時間には出ない
  4. 後の処理は、まず **管理の API で auth ユーザーを作る**（`auth.admin.createUser({ email })`。`email_confirm` は付けない）
     - 手元の GoTrue: 新しいメールは 200。`email_confirm` を付けなければ未確認のままで、メールも送らない。確認済みの既存も、invite だけの未確認の既存も、大文字に変えたメールも、どれも 422 `error_code=email_exists` で、本文は同じ、DB も変わらない。だから **「先に createUser で枝を分ける」は成り立つ**
     - 作れた → 作った sub を **弁当屋の登録の表 `kitchen_signups` に記録する**（§3-2）。作ったユーザーにだけ招待のリンクを作る（`generateLink` の invite）。「登録を続ける」メールを Resend で送る
     - `email_exists` → リンクは作らない。記録もしない。「このメールはもう登録があります。`/kitchen/login` から、今のパスワードで入ってください。パスワードを忘れたときは…」のメールを送る。そのメールが、ほかのサービスの利用者のものである場合もある。だから文面は Atlas の名前を出さず、昼タスの話だけにする
  5. **`generateLink` を既存のユーザーに呼ばない**。手元の GoTrue では、invite と signup の `generateLink` を未確認の既存に呼ぶと、id は同じまま新しいトークンを出し、前のリンクは `otp_expired` になる（運営や他のサービスの招待を壊す）。確認済みの既存には 422 `email_exists`。だから `createUser` で作れたユーザーにだけ呼ぶ
  6. `generateLink` について手元の GoTrue で分かったこと
     - どの type もメールを送らない。`action_link` の token は `hashed_token` と同じ値
     - invite の `data` は既存には無視される。signup の `data` は `user_metadata` にマージされる。password は保存されない。だから、こちらは `data` も password も渡さない
     - `generateLink` も、公開の `/recover` と `/otp` の「同じメールは約 60 秒に 1 通」の待ち時間を始める（type をまたいで数える）。登録の直後の 60 秒は、その人がパスワードの再設定などを頼んでも断られうる。画面に「少し待ってから」と出す
- **パスワードは、リンクを開いた人が決める**（`/kitchen/welcome`）。だから、パスワードを決められるのはそのメールを受け取れる人だけである
  - 他人のメールで先に登録し、パスワードを知った状態でその人に確認させる筋（先回りの登録）を防ぐ
  - **リンクは 1 回きりで、開いただけで消える**（手元の GoTrue）。`GET /verify` のリンクは 1 回しか使えず、メールの安全の検査が先に GET すると、トークンが使われて本人は `otp_expired` になる。`HEAD` は 405 で使われない。`POST /verify {token_hash}` も 1 回だけ
  - だからメールには Supabase の `action_link` を載せない。`generateLink` が返す `hashed_token`（`lib/types.d.ts:789-800`）を載せた、弁当屋のページ `/kitchen/welcome?token_hash=…` のリンクにする。**このページを開いただけでは GoTrue に何も送らない**（SSR で verify しない・先読みしない・`detectSessionInUrl` は false のまま）。本人がボタンを押したときに初めて `verifyOtp({ token_hash, type: "invite" })`（POST）を呼ぶ。これが唯一の形である
  - 手元の GoTrue では、invite の型のトークンで verify すると、誰もパスワードを決めていないのに `encrypted_password` に bcrypt の値が入る。だから `verifyOtp` の直後に、同じ画面で `updateUser({ password })` まで済ませる。パスワードを決めずに離れた人は、知らないパスワードのまま確認済みになる。その人は `/kitchen/forgot` から決め直す（§5 の 58）
- **放っておかれた auth ユーザーを、推測で消す cron は作らない。** `auth.users` にはほかのサービスの利用者もいる。印や時刻から「弁当屋の登録で作ったもの」を推し量って消すと、ほかのサービスの人を消しうる
  - 消すのは、**弁当屋の登録の処理が `kitchen_signups` に記録した sub だけ** にする。それも、次をすべて満たすものに限る
    - Atlas の `users.cognitoSub` にも `kitchen_accounts.authSub` にも同じ sub が無い
    - 管理の API で引いて、メールが未確認（`email_confirmed_at` が null）で、ログインが 0 回（`last_sign_in_at` が null）
    - 記録から一定の日数（案: 7 日）が経っている
  - 消す前に dry-run する。既定は dry-run で、消すのは `--apply` を付けたときだけ。件数が多いとき（案: 1 回で 20 件を超える）は消さずにアラートを出す
  - この処理は運用の処理なので、両方の表を読んでよい。§3-4 の柵は `src/server/kitchen/**` と Atlas の router の間のもの。読むのは定義者権限の関数 `kitchen_signup_cleanup_candidates` を通す（`kitchen_signups` と `kitchen_accounts` は `atlas_app` に全開にしない・§3-3）
  - 第 2 版の初めの書き方の「`app_metadata` の印と時刻と `invited_at` で見分けて消す」はやめた
- **認可に `user_metadata` を使わない。** 手元の GoTrue の access token の claims は `sub`・`aud`・`exp`・`iat`・`email`・`phone`・`app_metadata`・`user_metadata`・`role`・`aal`・`amr`・`session_id`・`is_anonymous`。トップレベルに `email_verified` は無い。`user_metadata.email_verified` は本人が `PUT /user` で書き換えられた（false も `tenant:'evil'` もそのまま載った）。`app_metadata` は本人には書けない（403 `not_admin`）。弁当屋の側は sub しか読まず、どちらの metadata にも頼らない（「自分の表に記録した sub だけを扱う」ので、印も要らない）。#1086 で `email` を照らすときも、確認済みかを `user_metadata` から読まない
- メールは Resend から送る（§6 の既定）。Supabase の既定のメールは、プロジェクトのチームの宛先にしか送らず、1 時間に 2 通まで（Supabase の資料「Send emails with custom SMTP」）。それに加えて、テンプレートと SMTP の設定はほかのサービスと共用なので、こちらの都合で変えない
- **公開の口がこちらの登録を邪魔しうる**: 手元の GoTrue では、invite だけの未確認のユーザーに公開の `/signup` を呼ぶと、「Confirm your email」が送られ、invite のリンクが無効になった。こちらが作った未確認のユーザーに、誰かが公開の `/signup` を呼べば、こちらの登録のリンクが切れ、Supabase のテンプレートのメールが本人に届く。塞げないので §7 に残す。本人は `/kitchen/register` からもう一度登録できる（`email_exists` になるので、代わりに `/kitchen/forgot` へ案内する文面にする）

#### 同じメールで両方に登録した人

- パスワードは 1 つになる（11-27 の 4・承知の上）
- 弁当屋の画面でパスワードを変えると、Atlas のパスワードも変わる。逆も同じ
- Atlas で User を無効にしても（`isActive=false`）、弁当屋には入れる。弁当屋のアカウントを止めても（`disabledAt`）、Atlas には入れる。止める単位は別である
- Supabase の auth ユーザーそのものを消すと、両方に入れなくなる。だから、弁当屋のアカウントを消すときに auth ユーザーまでは消さない。消すのは運営が、`users` に同じ sub が無いことを確かめてからにする（runbook に書く）
- 完全に分けたいときの代わりの案は §7 に 1 行で書いた

### 3-5. 画面

#### 入口

| 案 | 中身 | 判断 |
|---|---|---|
| **S1: 同じ Next アプリで、root layout を 2 つにする** | `src/app/(atlas)/` と `src/app/(kitchen)/` の route group に、それぞれの root layout を置く | **採る**。デプロイ（Vercel）・tRPC の配線が 1 つで済む。画面の殻は完全に分かれる |
| S2: S1 に弁当屋向けのドメインを足す | middleware でホスト名を見て振り分ける | §6 の既定 で決める。S1 の後から足せる |
| S3: 別の Next アプリ | 完全に別のアプリ | 採らない。Vercel のプロジェクト・env・CI の配線が 2 組になる |

#### root layout を 2 つにする

Next.js の route group では、一番上の `app/layout.tsx` を消し、group ごとに root layout を置ける。group の名前は URL に出ない。

- `src/app/(atlas)/`: 今の `src/app/` の画面を、`api/` 以外すべてここへ移す（`apps`・`bento`・`chat`・`claim`・`dashboard`・`g`・`help`・`login`・`members`・`projects`・`staffing`・`page.tsx`・`globals.css`）。今の `layout.tsx` は `(atlas)/layout.tsx` になる。**URL は 1 つも変わらない**
- `src/app/(kitchen)/kitchen/`: 弁当屋の画面。`(kitchen)/layout.tsx` は自分の `<html>` と `<body>` を持つ。読み込むのは弁当屋の token の CSS と、弁当屋の認証の同期だけ。`metadata.title` は「昼タス」
- `src/app/api/`: どちらの group にも入れない（route handler は layout を使わない）。弁当屋の API は `src/app/api/kitchen/trpc/[trpc]/route.ts` に置く
- root layout が違う画面の間を移ると、Next.js はページを丸ごと読み直す。手元の Next 15.5.20 の実物にそう書いてある（`frontend/node_modules/next/dist/client/components/router-reducer/ppr-navigations.js`）。だから、片方の CSS や状態が相手に残らない
- 一番上の layout が無いと、どの group にも当たらない URL の 404 を描く場所が無い。Next 15.5.20 の `global-not-found` は **experimental** で、`next.config.mjs` の `experimental.globalNotFound` を true にしないと効かない（既定は false・`frontend/node_modules/next/dist/server/config-shared.js:216`）。今の `next.config.mjs` に experimental の設定は無い。だから移す Issue で、(a) `experimental.globalNotFound` を有効にする、(b) どちらかの group の root layout の下に、当たらない URL を受ける `[...rest]` の route を置いて `notFound()` を呼ぶ、のどちらかを決める。おすすめは (b)（experimental に頼らない）。どちらでも、知らない URL で 404 が出ることを E2E で確かめる
- 移すのは `git mv` が主で、中身は変えない。ただ、ファイルの場所を前提にしたものがある。`rg --hidden -n "src/app/|import\.meta\.url|__dirname"`（node_modules と md を除く）で探して、次の 5 つを見つけた。同じ Issue で直す
  - `frontend/src/app/globals.form-row.test.ts:100` — `new URL("..", import.meta.url)` で `src` 全体を歩く。`(atlas)` の下へ移ると `src/app` しか歩かなくなり、**黙って狭まる**（赤にならない）。起点を `src` に固定する。`:24` の `./globals.css` はファイルと一緒に動くので変えなくてよい
  - `frontend/src/core/bento/guest-routes.test.ts:9` — `app` のディレクトリの下の `g` を読む。`(atlas)` を足す
  - `frontend/src/app/bento/layout.test.tsx` — 自分のディレクトリを `src/app/bento` として読む（`:57`）。移した先に合わせる
  - `.claude/scripts/verify-doc-claims.py:39-40` — `frontend/src/app/globals.css` と `globals.form-row.test.ts` の古い場所を持つ
  - `.claude/scripts/verify-doc-numbers.py:83` — `frontend/src/app` を歩いて数える。下へ再帰するので動きは変わらない見込み。数が変わらないことを確かめる
- 動かしたことで黙って狭まる検査が、ほかにも無いかを確かめる。上の検索で見つからない形（文字列を組み立てる走査など）は **未確認**
- 移す PR は他の作業と当たりやすい（`src/app/` のほぼ全部が動く）。開いている PR が少ない時に、単独で出す

#### 弁当屋の画面の中身（`src/kitchen/`）

| 置くもの | 中身 |
|---|---|
| `src/kitchen/tokens.css` | デザインの token（色・字・余白を CSS の変数で）。`:root` に `color-scheme: light` を置く。ダークは作らない。値はひとまず仮に置く。見た目の設計は §5 の 2 |
| `src/kitchen/ui/` | 弁当屋専用の部品（ボタン・入力・表・ダイアログ・枠）。Atlas の `src/ui/` は使わない |
| `src/kitchen/auth/` | 弁当屋の Supabase のクライアントとセッション。`createClient` の `auth.storageKey` に別の名前（例: `hirutasu.auth`）を渡す（`storageKey` は手元の `@supabase/auth-js` 2.110.8 の型 `frontend/node_modules/@supabase/auth-js/dist/module/lib/types.d.ts:37` にある）。だから、同じ origin でも Atlas のログインと混ざらない。`/kitchen/welcome` は URL からセッションを読まない（`detectSessionInUrl` は false のまま）。ボタンを押したときに `verifyOtp` でセッションを作る（§3-4） |
| `src/kitchen/trpc/` | `/api/kitchen/trpc` に当てる tRPC のクライアント。型は backend の `KitchenRouter` から導く。`x-tenant-id` は付けない |
| `src/kitchen/<画面>/` | 受注・その日・メニュー・お店の情報などの部品 |

- 今の `core/bento` の店の部品（`ShopConsole`・`ShopDayView`・`ShopDropOffView`・`ShopDailyMenu`・`MenuImportDialog` など）は **持っていかない**。弁当屋の部品として作り直す。新しい部品は最初から新しい名前で作り、`Shop…` の名前を使わない（`src/kitchen/` の中なので、`Kitchen…` の接頭辞も付けなくてよい）。古い部品の名前は段階 7・8 で消えるまで変えない（§3-10）
  - 移行の間（段階 5〜7）は、古い `/bento/shop` が今の部品で、新しい `/kitchen` が新しい部品で動く。だから、第 1 版の「共有のゾーン（`core/bento-common/`）へ部品を降ろす」作業は要らなくなった
- 日付やお金の書き方のような、画面でない小さな処理は、弁当屋の側で書く。どうしても同じものが要るときは `src/platform/`（UI でない最下層）へ降ろす

#### `lint:arch` で止める（frontend の `.dependency-cruiser.mjs`）

ゾーンを 2 つ決める。

- **弁当屋のゾーン**: `src/kitchen/**` と `src/app/(kitchen)/**`
- **Atlas のゾーン**: `src/core/**`・`src/ui/**`・`src/apps/**`・`src/app/(atlas)/**`

ルールを 2 本足す。

| ルール | from | to | 理由 |
|---|---|---|---|
| `no-kitchen-to-atlas` | 弁当屋のゾーン | Atlas のゾーン | Atlas の殻（ナビ・ヘッダー・テーマ・`AppLayout`・`globals.css`）と部品を使わない（11-27 の 5） |
| `no-atlas-to-kitchen` | Atlas のゾーン | 弁当屋のゾーン | 片方向だけだと、import の向きを変えるだけで抜けられる（今の `no-cross-app-*` と同じ考え・`.dependency-cruiser.mjs:116-131`） |

- 弁当屋のゾーンから使ってよいのは、自分のゾーンと `src/platform/**` と外のパッケージだけになる
- 今の検査は `src/app/**` を対象の外にしている（`.dependency-cruiser.mjs:22-25`）。新しいルールは `src/app/(kitchen)/**` と `src/app/(atlas)/**` を from に入れる。ページを検査に入れるのは、これが初めてである
- dependency-cruiser の `path` は正規表現である。括弧はそのまま書くとグループになり、`(kitchen)` は「kitchen」に当たる。だから `src/app/\(kitchen\)/` のように逃がして書く（`.mjs` の文字列の中では `"src/app/\\(kitchen\\)/"`）。`test/arch/fixtures/` にも括弧の付いたディレクトリ（`src/app/(kitchen)/…`）を置き、逃がし忘れで柵が死なないことをテストで固める
- CSS の import（`globals.css`）も依存として拾えるかは **未確認**。`test/arch/fixtures/` に例を置いて、`src/arch/import-rules.test.ts` で確かめる（今のルールのテストと同じ作り方）
- backend の型の import（`@koji/backend/...`）は、dependency-cruiser の外である（`:178`）。弁当屋の側が `AppRouter` を import しないこと、Atlas の側が `KitchenRouter` を import しないことは、小さな静的なテストで止める

#### 弁当屋の画面のナビ（案）

| 画面 | 中身 |
|---|---|
| 受注（ホーム） | その日の受注 |
| その日の画面と届け先 | 今の `/bento/shop/orders/[cycleId]` にあたる |
| メニュー | 品目・写真・日替わりの月表 |
| お店の情報と配達エリア | 今の店モードの `ShopProfileSection` と `PublishingPanel` にあたる |
| お店の状態 | 準備中（`DRAFT`）・公開中・止めている。止められたときは、運営に連絡する先を出す |

- 第 1 版の「メンバー」の画面は無くした
- 店の選択は無い。1 つのアカウントは 1 店を指す（§3-1）。v2 の「店が 2 つ以上あるときだけ、店の選択を出す」は要らなくなった

#### ログインした後の行き先

- `/kitchen/login` でログインしたら、弁当屋の `me` を呼んで、次のように送る
  - 弁当屋のアカウントが無い → `/kitchen/start`（店の名前・発注メールの宛先・氏名・電話を入れて、店とアカウントを作る・§3-7）
  - アカウントがある → `/kitchen`（状態に合わせた画面）
- Atlas の `LoginForm.tsx`・`app/page.tsx`・`ClaimForm.tsx` は **変えない**。第 1 版の「Atlas のログインの後に `/kitchen` へ振り分ける」はやめた。Atlas は弁当屋を知らないままにする
  - 弁当屋だけの人が Atlas の `/login` に入ると、`/claim` へ送られる（`LoginForm.tsx:142-147`）。コードが無いので先へは進めない。これは今の「招かれていない人」と同じ動きで、漏れは無い

#### 発注元の画面から外すもの（段階 7）

- `deriveConsoleModes` の店のモード（今の `supplier`。R1 で `kitchen` に改名・`console-mode.ts:55-70`）
- `BentoConsole` の `ModeSwitch`（`BentoConsole.tsx:179,199-221`）
- 「この画面は発注元用です」の出し分け（`app/bento/manage/page.tsx:15` ほか）
- ナビの「店として」のグループ（`BentoNav.tsx:107-110`）
- `useBentoRole` の店（今の `supplierShop`。R1 で改名）
- `/bento/shop*` は `/kitchen` へ転送する
- 型の付け替え: 発注元の側が `shop.*` から導いている型（今の `BentoSupplier`・`types.ts:7`。R1 で `BentoKitchen`）は、`bento.kitchen.*` の出力から導くように直す（§5 の 48）。これをしないと、段階 8 で `shop.*` を消したときに発注元の型が壊れる

### 3-6. API

#### 弁当屋の router（`/api/kitchen/trpc`）

| 名前空間 | 中身 | procedure の種類 | 今の procedure |
|---|---|---|---|
| `signUp` | メールを受けて、登録のメールを送る（§3-4） | 公開 | — |
| `me` | ログインしているか・アカウントがあるか・店の状態 | sub だけ | — |
| `onboarding.createAccount` | 店（`SELF`・`DRAFT`）とオーナーのアカウントを作る | sub だけ | — |
| `account.*` | オーナーの情報の更新・「お店を始める」 | オーナー | — |
| `profile.*` | お店の情報・配達エリア・発注メールの宛先・公開の切り替え | オーナー | 今の `supplier.*`（改名で `bento.kitchen.*`）の店の側の分と `updateProfile` |
| `menu.*` | 品目・写真・日替わり | オーナー | 今の `shop.menu*` / `shop.dailyMenu*` |
| `order.*` | 受注・履歴 | オーナー | 今の `shop.orders` / `shop.history` |
| `progress.*` | 進み具合 | オーナー | 今の `shop.progress.*` |

- v2 の `shop.*`（店の作成・更新）は `profile.*` にした。1 店 = 1 kitchen なので、店を作るのは `onboarding.createAccount` だけで、店を足す操作が無い。名前に shop を残すと、Atlas の側の消す予定の `bento.shop.*` と紛れる
- router が別なので、名前に `kitchen.` を付けなくてよい。docs では「弁当屋の `profile.*`」のように書く。Atlas の側の `bento.kitchen.*`（発注元が代理登録の店を扱う）と運営の `ops.kitchen.*` とは、入口が違う
- その日の日付は、テナントで絞る `cycle.list` に頼らず、`order.history` から引く。今もそうしている（`ShopOrderDetail.tsx:58`）
- どの procedure も、店の id を入力で受けない（§3-3「アプリ層の判定」）

#### 弁当屋の procedure（3 種類）

弁当屋の側は、tRPC の instance を別に作る（`server/kitchen/trpc.ts`）。Atlas の `enforcedProcedure` に scope を足す案（第 1 版の P2）も、Atlas の `t` を共有する案も採らない。entitlement（`trpc.ts:93-100`）と監査の tenantId（`trpc.ts:133`）がテナント前提で、core の中心を分岐させることになるうえ、§3-4 の柵が書けなくなるからである。

| 種類 | 通す条件 | 使う所 |
|---|---|---|
| `kitchenPublicProcedure` | 何も確かめない。レート制限だけ | `signUp` だけ |
| `kitchenIdentityProcedure` | 検証済みの sub がある | `me`、`onboarding.createAccount` |
| `kitchenProcedure({ kitchenRole, auditAction })` | 下の 5 つ | ほかのすべて |

`kitchenProcedure` のミドルウェアが順に行うこと:

1. 認証（アカウントが無ければ UNAUTHORIZED）
2. kitchen の文脈を張る（`withKitchenContext`・`runInKitchenTransaction`）。張った後で店の行を読み、消えていれば UNAUTHORIZED
3. ロール（いまは `OWNER` だけ）
4. 監査を `kitchen_audit_logs` に書く。業務の tx の中で書く経路（今の `auditInTx` の考え方・`trpc.ts:105-111,133-139`）も、同じ形で持つ。受注やゲストの届け先を読む操作は、閲覧として書く（S-5）
5. 監査の書き込みに失敗したら、テナントと同じマーカーとアラートの口（`audit-alerting.ts`）へ流す

- レート制限は、アカウントがあればアカウントの単位、無ければ IP の単位で数える（Atlas の `context.ts:229-235` と同じ考え）
- `ModuleEntitlement` は弁当屋の側では使わない。入れるかは、店の状態（§3-7）とアカウントの有無で決める
- 共有してよいもの: `server/errors.ts`（`appError`）、`server/rls.ts` の kitchen の関数、`server/audit-alerting.ts`、`platform/*`、`apps/bento/*`（純関数）。router の中の手助けの関数（`routers/bento/internals.ts` など）は共有しない。要るものは `apps/bento/` か `server/bento-*.ts` へ降ろしてから使う（各 API の Issue の中で行う）
- `p()`（`internals.ts:1512-1518`）と `shopPerm` は、注文する側（発注元）だけのものに戻す

#### 弁当屋の router の網羅の検査

Atlas の `enforce-coverage.test.ts` は `appRouter` だけを走査する。弁当屋の router は載らないので、Atlas の検査は変わらない。代わりに、弁当屋の router に同じ検査を作る。

- すべての procedure が、上の 3 種類のどれかを使う
- 公開の procedure は `signUp` の 1 件だけ（件数を固定する）。条件は Atlas の公開の許可リストの条件（`enforce-coverage.test.ts:23-37`）に合わせて書く: 他人の業務データ・PII を返さない／失敗の理由を出し分けない／監査を書けない理由をコメントに残す
- `kitchenProcedure` の宣言の `auditAction` と、記録の照合（Atlas の `audit-in-tx-coverage.test.ts` と同じ考え）
- 入力に `kitchenId`（と、`supplierId`・`shopId` のような店を指す名前）を持つ procedure が 0 件であること

#### 運営が店を止める・見る（Atlas の側・運営のレルム）

**当面、確かめる人は置かない**（user の判断・2026-11-27）。弁当屋は登録したら、そのまま公開できる（自動で認める・§3-7）。確かめない代わりに、後からの守りとして次の 2 つを置く。営業の担当と運営の担当は同じ人たちなので、どちらも運営のレルム（`ops.*`・`operatorProcedure`）で扱う。

- **止める・再開する**: `ops.kitchen.suspend` / `ops.kitchen.resume`（`operatorProcedure`）。止めたときの注文の扱いは §6 の既定のとおり（締め切った注文は店に送り、新しい注文だけ止める・§3-3）
- **見る**: `ops.kitchen.list`（登録の新しい順・`SELF` の店だけ）/ `ops.kitchen.get`（オーナーの氏名・電話・メールを復号して返す）。営業が後から電話をかけるために使う。閲覧も監査する（S-5）。読むのは `kitchens_operator_read`（§3-3）
- **当面は画面を作らず、運営のスクリプトで呼ぶ**（`prisma/scripts/` に `kitchen-ops.ts`）。今の開設（`provision-tenant.ts`）と同じく、`appRouter` の caller で `ops.*` を本番と同じ経路で呼び、オペレーターは `--operator-user` か、有効な `PlatformOperator` から決める（`provision-tenant.ts:59-60`）。理由: 当面の弁当屋の数は少なく、止めるのはまれである。スクリプトでも監査・認可・レルムの検査は画面と同じ経路を通る。画面は、確かめる仕組みを入れるとき（下）にまとめて作る
- `operatorProcedure` は db と tx をテナントの文脈の無いものに替える（`trpc.ts:257-281`）。`ops.kitchen.*` は tx の中で運営の GUC（`app.current_operator_id`）を張る。状態を変える関数と `bento_current_operator_is_active()` が、それを読んで `platform_operators` に有効な行があるかを確かめる（§3-3・§3-7）。`app.current_operator_id` を張ってよいのは `ops.kitchen.*` の router だけに、静的なガードで固定する
- 監査は 2 つに書く: 運営の操作として `PlatformAuditLog`（`operatorId` がある・`schema.prisma:769-771`）と、店の監査として `kitchen_audit_logs`（`actorKind=OPERATOR`）。後者は状態を変える関数の中で書く
- `ops.*` は今のレルムの検査（`enforce-coverage.test.ts:99-105`）で「`operatorProcedure` 必須」になっている。足すのは `ops.kitchen.*` なので、検査は変えなくてよい
- **新しい弁当屋が登録したら、運営に知らせる**: 自動で認めた時点（§3-7）で、運営の宛先に業務メールを 1 通送る（Resend・`platform/mail`）。本文は店の名前・登録の日時と、`kitchen-ops.ts get <id>` で引くための id だけにする。オーナーの電話・メールは載せない（PII を業務メールに載せない・`tech-stack.md:93`）。宛先は env で持つ（例: 今のアラートの `ALERT_EMAIL` とは分ける）。送れなくても登録は止めない。送れなかったことはマーカーとアラートの口に流す

**後で確かめる仕組みを入れるとき**（今回は作らない）

- 別のレルム（第 2 版の初めの `kitchen_reviewers`・`reviewerProcedure`）は作らない。確かめるのは営業＝運営の同じ人たちなので、`ops.kitchen.*` に判定（承認・差し戻し）を足し、運営のレルムで扱う
- 足すもの: 初めの状態を `PENDING_REVIEW` に変える（§3-7 の申請の関数を差し替える migration 1 本）、`ops.kitchen.approve` / `reject`、確かめる画面、確かめる人が中身（店・メニュー）を読むための読むだけの手段。受注の 9 表は開かない（第 2 版の点検 M7）
- 自動で認めた期間の店（`approvedVia='AUTO'`）を、そのまま認めておくか確かめ直すかは、そのときに決める（後の判断）

#### Atlas の側の `bento.kitchen.*`（今の `bento.supplier.*`）

- 今の `bento.supplier.*`（10 本・`.claude/scripts/appRouter-procedures.json`）は、改名で `bento.kitchen.*` になる（§3-10）。中身は発注元のテナントの OWNER_ADMIN が店を登録・更新する手続きで、今は店のテナントも同じものを呼ぶ（§2-2 の系統 B）
- 段階 7 で、`bento.kitchen.*` と `menuItem.*` が扱う店を `TENANT` の店（代理登録の店）だけにする（§5 の 63）。`SELF` の店は弁当屋の router の `profile.*`・`menu.*` だけが書く
- `bento.kitchen.addMember` / `members` / `removeMember`（`SupplierMember` を扱う 3 本）は、段階 8 で `SupplierMember` と一緒に消す

### 3-7. 開設（登録 → 自動で認める → 公開）

#### 流れ

1. `/kitchen/register` でメールを入れる → `signUp`（§3-4）
2. 届いたメールのリンクから `/kitchen/welcome` でパスワードを決める
3. `/kitchen/start` で店の名前・発注メールの宛先・氏名・電話を入れる → `onboarding.createAccount`
   - 店（`SELF`・`DRAFT`）とオーナーのアカウント（`OWNER`）を同じ tx で作る。店の id を先に作り、`setKitchenLocal` を張ってから INSERT する。`kitchen_audit_logs` にも同じ tx で書く（開設 `ops.ts:93-100,165-179` と同じ形）
   - 発注メールの宛先を入れさせるのは、`notifyEmail` が NOT NULL だからである（`schema.prisma:819`）。既定はログインのメールにしない。弁当屋の側は sub しか読まない（§3-4）
   - `authSub` が一意なので、1 つのログインで作れる店は 1 つだけ
   - レート制限は sub の単位
4. お店の情報とメニューを作る → 「お店を始める」を押す（`account.submit`）
   - 最低限そろっているかを純関数で見る（案: 店の名前・発注メールの宛先・電話・配達エリア・品目 1 つ以上）。足りなければ押せない
   - **ここで `APPROVED` になる**（自動で認める・下の「どこで認めるか」）。運営に知らせが届く（§3-6）
5. 店が公開を切り替える（§6 の既定のとおり、出す・引っ込めるのは店が自分で）

- 既に Atlas のアカウントを持つ人は、1 と 2 を飛ばす。`/kitchen/login` で今のパスワードで入り、3 から始める
- 電話番号は連絡のための控えで、SMS では確かめない。営業（＝運営）が後から電話をかける（§6 の既定）。名寄せにも使わない（§3-1）

#### 状態

`kitchens.status` は次の 5 つ。**列も値も最初から持つ**。後で確かめる仕組みを入れるときに、enum と列を足さずに済むようにするためである。`TENANT` の店は状態を持たない（`status` は null・§3-2 の CHECK）。

| 状態 | 意味 | 当面 |
|---|---|---|
| `DRAFT` | 登録したが、まだ「お店を始める」を押していない | 使う |
| `PENDING_REVIEW` | 確認待ち | **使わない**（後で確かめる仕組みを入れるときの初めの状態） |
| `APPROVED` | 認めた | 使う（自動で認める） |
| `REJECTED` | 差し戻し | **使わない** |
| `SUSPENDED` | 止めている | 使う（運営が止める） |

- 列: `status`・`submittedAt`・`approvedAt`・`approvedVia`（`AUTO` / `MIGRATED` / `REVIEW`。当面は `AUTO` と `MIGRATED` だけ）・`suspendedAt`・`suspendReason`
  - `approvedVia` は、後で「自動で認めた期間の店をどう扱うか」（§3-6）を決めるときに、その店を見分けるための列である
  - 第 2 版の初めの `reviewedAt`・`reviewedByUserId`・`reviewNote` は、確かめる仕組みを入れるときに足す（列を足すだけで済む）
- 遷移は純関数で決め、テストで固定する
  - 店が行う: `DRAFT` → `APPROVED`（「お店を始める」・自動で認める）
  - 運営が行う: `APPROVED` → `SUSPENDED`、`SUSPENDED` → `APPROVED`
  - 後で確かめる仕組みを入れたら: 店 `DRAFT` / `REJECTED` → `PENDING_REVIEW`、運営 `PENDING_REVIEW` → `APPROVED` / `REJECTED`。純関数の表に足すだけ

#### どこで認めるか

- 状態の列は、アプリのロールから直接書けないようにする。`kitchens` の BEFORE UPDATE と BEFORE INSERT の invoker のトリガで止める（§3-2）
  - v2 は列ごとの UPDATE の権限で守っていた。第 3 版の店の表は工事会社の側のコードも書くので、トリガにした（理由は §3-2）
- 状態と写真の枠を変えるのは、定義者権限の関数 3 本だけにする。**誰が動かしたかを引数で受けない**（第 2 版の点検 M1）
  - `kitchen_submit(kitchenId)`: 店の「お店を始める」。`app.current_kitchen_id` が `kitchenId` と一致しなければ止める。**当面は `DRAFT` → `APPROVED`（`approvedVia='AUTO'`）にする**。後で確かめる仕組みを入れるときは、この関数を `DRAFT` / `REJECTED` → `PENDING_REVIEW` にする migration に差し替えるだけでよい。呼ぶ側（`account.submit`）は変えない
  - `kitchen_operator_set_status(kitchenId, toStatus, reason)`: 運営の止める・再開。`app.current_operator_id` の GUC を読み、`platform_operators` に有効な行があり、かつ kitchen の GUC が空でなければ止める（店が自分で再開できないように）
  - `kitchen_operator_set_photo_quota(kitchenId, quota)`: 運営が写真の枠を変える。照らし方は `kitchen_operator_set_status` と同じ。`photoQuota` は守る列（§3-2）なので、kitchen の文脈から自分の枠を上げられない
  - どれも、店が `SELF` であること、遷移が許されることを確かめ、`kitchen_audit_logs` に同じ tx で書く（`actorKind` は `ACCOUNT` / `OPERATOR`）
  - 3 本の関数を呼んでよいファイルを、静的なガードで固定する（`kitchen_submit` は弁当屋の `account` の router、運営の 2 本は `ops.kitchen` の router）
- 認めるのを DB の関数に置く理由: 自動で認めるのをアプリ層だけにすると、後で確かめる仕組みを入れるときに、アプリ層のどこかで `APPROVED` を書く経路が残りうる。DB の関数 1 本に閉じておけば、差し替えるのはそこだけになる

#### できることと状態の関係

- メニューとお店の情報は、`DRAFT` の間も書ける（「お店を始める」の前に用意するため）
- `publishedAt` を立てられるのは `APPROVED` のときだけ。アプリ層で止め、DB のトリガでも止める（§3-3）
- カタログに出るのは、`SELF` の店では `APPROVED` かつ `publishedAt` があるときだけ。DB の関数で判定する（§3-3）。自動で認めた店も出る
- 止めた（`SUSPENDED`）ときは、状態を変えるだけにする。`publishedAt` は触らない
- 店を足す操作は無い。1 つのアカウントは 1 店（§3-1）。v2 の「上限はアプリ層で、出店者の行を `FOR UPDATE` で取ってから数える」は要らなくなった

#### 写真の枠

写真は共有の Postgres に bytes で持ち、上限はテナントごとに 500 枚 × 1MB（`routers/bento/menu-image.ts:44-52`）。自分で登録できると、店を作るたびに 500MB の枠が増え、DB のディスクを埋められる（v2 と同じ）。

- 枠と advisory lock の鍵を、`SELF` の店では店ごとにする（今はテナントごと・`menu-image.ts:95-105`）。`TENANT` の店は今のままテナントごと。鍵の文字の形（今は `menu-image-quota:<tenantId>`・`:95`）は、改名で変えない（新旧のコードが同じ鍵で取り合うように）
- `kitchens.photoQuota` が null なら既定にする。既定は、自動で認めた店（`approvedVia='AUTO'`）は小さい枠（案: 50 枚）、移した店（`MIGRATED`）は今と同じ 500 枚。運営がスクリプトで上げられるようにする（`ops.kitchen.setPhotoQuota` が `kitchen_operator_set_photo_quota` を呼ぶ）
- 全体の上限を設ける（案: 全 `SELF` の店の写真の bytes の合計）。超えたら新しい写真を断り、運営に知らせる
- 写真を上げる操作に、店の単位のレート制限を掛ける
- 数は案で、根拠は無い。実装の Issue で決める
- 登録にメールの確認が入ったので、店を量産するにはメールの箱を量産することになる。それでも枠は要る

### 3-8. 発注元のテナントにある「代理登録の店（メールだけの店）」

今の本番にあるかは **未確認**。docs の記述も食い違っている（v2 と同じ）。

- `docs/app-bento.md:170` は「消えた」と書いている
- `docs/runbook-tenant-onboarding.md:153-154` は「併存する」と書いている
- `runbook-bento-walkthrough.md:55` には、PandaOffice の中に非公開の旧モデルの店が残っているとある（2026-08-10 時点）

第 3 版では、代理登録の店も `kitchens` の行（`ownerKind='TENANT'`・ログインの無い kitchen）である（§1-1 の 8）。そのうえで、持ち主をどうするかの案は v2 と同じに並べる。

| 案 | 中身 | 良い点 | 悪い点 |
|---|---|---|---|
| **K1: 残す（発注元だけの取引先として）** | `TENANT` の店は「発注元の私的な取引先」と決める。カタログには出さない。発注元の `bento.kitchen.*` はこの店だけを扱う | ログインしない町の弁当屋にメールで発注する使い方が、今のまま残る | 持ち主の種類が 2 つ残る。ただし `ownerKind` で区別できる |
| K2: 店に持たせる（アカウントの無い `SELF` の店を運営が作る） | すべての店を `SELF` にする | 持ち主が 1 種類になる | 発注元の管理者がメニューを直せなくなる。その発注元だけに見せる「限定公開」の仕組みが新しく要る。オーナーのいない店を認めることになる |
| K3: やめる | すべての店に登録を求める | いちばん単純 | ログインしない店とは取引できなくなる |

- §6 の既定は K1（v2 と同じ）。表の形は K1 でも K2 でも変わらない。K2 に進むときは、`TENANT` の行の `ownerKind` を `SELF` に替えるデータの移しになる

### 3-9. お金（Stripe Connect）の入る余地

- 作らないが、余地として次のことを守る
  - 口座の情報を持つのは **店（kitchen）** の単位にする。後で `kitchen_payout_accounts`（`kitchenId`, `stripeAccountId`, 状態）のような表を足せば済む形にしておく
  - オーナーのアカウント・発注元のテナントの列にはしない
  - 2 店以上を持つ弁当屋のために「会社」の表を足したら、口座を会社の単位に移すかをそのときに決める（§3-1）
- ⚠️ **今の決定と食い違う**: `docs/app-bento.md:502,509` は「Stripe Connect をやめ、拓斗のアカウントで直接受ける（2026-10-28）」としている。今の決済の売り手は `STRIPE_TENANT_ID` の 1 社に固定されている（`bento-guest-access.ts:46`）。どちらを正とするかは §6 の「この設計書の外」で決める

### 3-10. 改名（supplier → kitchen）

#### 何を書き換えるか（2026-11-27・main `76d31a94` で `git grep` して数えた）

数は、追跡しているファイルだけを数えた。生成物（`backend/src/generated/`・`.gitignore`）は `prisma generate` で作り直すので数えない。

| 物 | 件数 | 今の名前 → 新しい名前 | 根拠 |
|---|---|---|---|
| DB の表 | 8（改名は 7） | `suppliers`→`kitchens`、`supplier_orders`→`kitchen_orders`、`supplier_order_lines`→`kitchen_order_lines`、`supplier_order_corrections`→`kitchen_order_corrections`、`supplier_order_correction_lines`→`kitchen_order_correction_lines`、`supplier_day_progress`→`kitchen_day_progress`、`supplier_deliveries`→`kitchen_deliveries`。`supplier_members` は改名しない（下） | `schema.prisma:860,876,1092,1105,1123,1136,1161,1182` |
| DB の列 | 12（改名は 11） | `supplierId`→`kitchenId`（`menu_items`・`kitchen_orders`・`kitchen_day_progress`・`kitchen_deliveries`・`guest_qrs`・`guest_capacities`・`guest_orders`・`bento_monthly_sheet_dispatches` の 8）、`defaultSupplierId`→`defaultKitchenId`（`drop_off_points`）、`supplierOrderId`→`kitchenOrderId`（`kitchen_order_lines`・`kitchen_order_corrections`）。`supplier_members.supplierId` は残す | `schema.prisma:867,884,965,992,1079,1098,1112,1147,1169,1234,1252,1286` |
| 索引（一意を含む） | 19（改名は 17） | 名前の supplier を kitchen に（例: `suppliers_published_idx`→`kitchens_published_idx`、`guest_qrs_dropOffPointId_supplierId_key`→`…_kitchenId_key`） | migrations の `CREATE INDEX` を数えた |
| 制約（主キー・FK・CHECK） | 23（改名は 21） | 同上（例: `menu_items_supplierId_fkey`→`menu_items_kitchenId_fkey`、`supplier_order_lines_quantity_positive`→`kitchen_order_lines_quantity_positive`） | migrations の `CONSTRAINT` を数えた |
| RLS の policy | 20（改名は 19） | 名前の supplier を kitchen に（例: `suppliers_catalog_read`→`kitchens_catalog_read`、`orders_supplier_read`→`orders_kitchen_read`）。本文は、表と列の改名に PostgreSQL が付いてくる。policy が呼ぶ関数は、名前でなく OID で付いてくる（11 本が `bento_*` の関数を呼ぶ・下の行） | migrations の `CREATE POLICY` を数えた |
| 本文が古い列を読む policy | 3 | `menu_items_catalog_read`・`daily_menus_catalog_read`・`menu_item_images_catalog_read` は、改名しない表の `menu_items.supplierId` を読む。古い列を落とす前に書き直す | `20260809170000:51-63`、`20260810140000:43`、`20261126150000:73` |
| SQL の関数 | 8（作り直しは 7） | 本文は文字なので、改名に付いてこない。6 本は本文に supplier の表か列を書いている。`bento_cycle_has_shop_order` は改名する関数を名前で呼ぶ。この 7 本を作り直し、名前の shop も kitchen に寄せる（`bento_current_tenant_shop_ids`→`bento_current_kitchen_ids`、`bento_order_is_for_shop`→`bento_order_is_for_kitchen` ほか、`bento_supplier_order_is_for_shop`→`bento_kitchen_order_is_for_kitchen`、`bento_cycle_has_shop_order`→`bento_cycle_has_kitchen_order`）。`bento_cycle_owned_by_current_tenant` は触らない（`order_cycles` だけを読む）。**作り直しは `ALTER FUNCTION … RENAME TO` → `CREATE OR REPLACE`**（OID を保つ・下の M1 の (d)）。policy 11 本（受注の 9 表の読み取り 9 本と、進み具合・届けたの WITH CHECK 2 本）は関数を OID で持つので、新しい名前で `CREATE FUNCTION` すると古い関数を呼び続ける | 各関数の最後の定義（`20260810120000`・`20261030120000`・`20261124120000`・`20261125120000`）。policy は `20260810120000:93-111`・`20261030120000:72-81`・`20261124120000:113-130,146-155`・`20261125120000:35-39` |
| トリガ | 0 | 今、supplier の表にトリガは無い（anchor の 2 本だけ） | migrations の `CREATE TRIGGER` |
| Prisma のモデル | 8（改名は 7） | `Supplier`→`Kitchen`、`SupplierOrder`→`KitchenOrder`、`SupplierOrderLine`→`KitchenOrderLine`、`SupplierOrderCorrection`→`KitchenOrderCorrection`、`SupplierOrderCorrectionLine`→`KitchenOrderCorrectionLine`、`SupplierDayProgress`→`KitchenDayProgress`、`SupplierDelivery`→`KitchenDelivery`。`SupplierMember` は残す | `schema.prisma:815,865,1076,1096,1110,1127,1144,1166` |
| Prisma の supplier の名前の field | 23（改名は 21） | 列の field と relation の field（`supplier`→`kitchen`、`supplierOrders`→`kitchenOrders`、`defaultSupplier`→`defaultKitchen` ほか） | `schema.prisma` を awk で数えた |
| tRPC の手続き | `bento.supplier.*` 10 本 | `bento.kitchen.*`。frontend の呼び出しは 9 ファイル・16 か所、backend のテストは 177 か所 | `.claude/scripts/appRouter-procedures.json`、`routers/bento.ts:146-418` |
| auditAction（権限の鍵） | 5 種・9 か所（テストを除く。うち 1 か所は注記） | `bento.supplier.{create,update,list,delete,setGuestCapacity}`→`bento.kitchen.*`。監査の `targetType` は `Supplier`→`Kitchen` に変わる（§2-10）。`bento.supplierMember.*`（3 種）は残す。**auditAction の target と、入力の `<target>Id` は同じ PR で替える**（監査の targetId は `input.id` → `result.id` → `input.<target>Id` の順で引く・`core/audit/map.ts:205-210`。target は verb の前の語・`:133-137`）。`setGuestCapacity` の入力は `supplierId` だけで、出力にも id が無い（`bento-guest-admin.ts:118-126,432-441`）ので、片方だけ替えると targetId が番兵の値になる | `routers/bento.ts:149,175,199,247,386,418`、`bento-guest-admin.ts:433`、`bento/supplier-profile.ts:4,42` |
| messageKey と文言 | 5 本・6 ファイル・17 か所 | `bento:error.supplier.{duplicateName,inUse,invalidPrefecture,outOfDeliveryArea}`→`bento:error.kitchen.*`、`bento:error.dispatch.unresolvedSupplier`→`…unresolvedKitchen`。文言は日本語（「弁当屋」）のままで変えない。言語は 1 つ（`platform/messages.ts:3`） | `routers/bento/internals.ts:43,61,63,66,69`、`frontend/src/platform/messages.ts:92-113` |
| マニフェストの招待ロール | `"SUPPLIER"` 1 か所（テストは 11 ファイル・43 か所） | `"KITCHEN"`。DB に保存済みの値は下の「保存済みの値」 | `apps/bento/manifest.ts:42` |
| コードの識別子 | 4,470 か所・175 種・152 ファイル（`backend/src`・`frontend/src`・`backend/prisma/scripts`） | supplier を kitchen に。内訳は次の行 | `git grep -o -i -E "[A-Za-z0-9_]*supplier[A-Za-z0-9_]*"` |
| 　内訳（行数） | backend 本体 21 ファイル・768 行、backend のテスト 62 ファイル・1,604 行、frontend 本体 34 ファイル・452 行、frontend のテスト 26 ファイル・597 行、運用のスクリプトと seed 9 ファイル・134 行、`schema.prisma` 78 行 | — | `git grep -i -n supplier` |
| ファイル名 | 10（migrations を除く） | `apps/bento/supplier-access.ts`→`kitchen-access.ts`、`routers/bento/supplier-profile.ts`→`kitchen-profile.ts`、`frontend/src/core/bento/BentoSupplierSection.tsx`→`BentoKitchenSection.tsx`、`supplier-options.test.ts`→`kitchen-options.test.ts` と、テスト 6 本（`rls-bento-supplier-inuse.db.test.ts` ほか） | `git ls-files \| grep -i supplier` |
| docs と `.claude/scripts` | docs 9 ファイル・110 行（うち `app-bento.md` 94 行）。`.claude/scripts/` 2 ファイル・11 行（`appRouter-procedures.json` はテストが書き出す） | 生きている説明は書き換える | `git grep -c -i supplier -- docs .claude` |
| 書き換えないもの | migrations 22 ファイル・194 行（うちディレクトリ名 5 つ）、`.claude/fact-check/` 48 ファイル・151 行、監査ログの過去の行 | — | 下の「書き換えないもの」 |

#### 改名しないもの（判断）

| もの | 理由 |
|---|---|
| `SupplierMember`（`supplier_members`・relation `members`・`bento.supplierMember.*` の鍵・`supplierMember` のアクセサ。96 か所・31 ファイル） | 段階 8 で表ごと消す。これは「Atlas の User を店のログインにする」今の形そのもので、第 3 版で無くす物である。`KitchenMember` にすると `kitchen_accounts` と取り違えやすい |
| 古い店の画面の部品名とファイル名（`ShopConsole`・`ShopDayView`・`ShopDropOffView`・`ShopDailyMenu`・`ShopOrderDetail`・`BentoShopProfileSection`。`frontend/src/core/bento/` の 6 ファイル、テストを含めると 11）と `bento.shop.*`（16 本） | 段階 7・8 で消す。新しい `/kitchen` の部品は最初から新しい名前で作る（§3-5）。ただし、これらの中に出る `supplier` の語（field・型・変数）は、機械の置き換えで一緒に変える。許可リストを短く保つためと、Prisma の名前とずらすと写しの行が増えるためである |
| shop という語そのもの（2,810 か所・95 ファイル） | 第 3 版の 9 は supplier を書き換えると決めた。shop は別の語で、大半は段階 7・8 で消すコードにある。DB の関数の名前の shop だけは、作り直すついでに kitchen に寄せる（上の表） |
| migration のディレクトリ名と中身（`20260721140000_bento_supplier_member` ほか） | `_prisma_migrations` に名前で記録されている。変えると、適用済みでない migration として扱われ、本番の `migrate deploy` が落ちる |
| `.claude/fact-check/` | 着手前の記録で、その日の事実として残す |
| 監査ログの過去の行（`audit_logs.targetType` の `Supplier`・`SupplierMember` ほか、`metadata.auditAction` の `bento.supplier.*`） | 監査の証跡は書き換えない（CLAUDE.md の Critical Rules 3）。今、`targetType` で引くコードは 0 件（§2-10）。後で監査を読む画面を作るときは、`Supplier` と `Kitchen` の両方を同じ物として扱う。対応表を `core/audit` か docs に 1 か所だけ置く。本番の件数は **未確認** |
| advisory lock の鍵の文字（`menu-image-quota:<tenantId>`・`<cycleId>:<supplierId>` の値の形） | 鍵の値に supplier の語は無い（`menu-image.ts:95`、`bento-guest-capacity.ts:40`）。変数の名前だけ変える。値の形を変えると、改名の前後のコードが別の鍵で取り合う |

#### 保存済みの値（招待ロール `"SUPPLIER"`）

- `"SUPPLIER"` は `anchor_participants.role` と `anchor_invitations.role` に文字で入る（`schema.prisma:680` ほか）。読むのはマニフェストの宣言の照合（`platform/manifest/registry.ts:193`）だけで、画面に出す所は無い（frontend に `"SUPPLIER"` は 0 か所）
- 本番の行の数は **未確認**。注記には「運用ではこの招待を使わない」とある（`manifest.ts:37-39`）
- 手順: 先に本番の行を数える（読むだけ・本番の操作として承認を得る）
  - 0 件なら、マニフェストを `["KITCHEN"]` に替える PR 1 本で済む
  - 1 件以上なら 3 手にする。(1) マニフェストを `["KITCHEN", "SUPPLIER"]` にする（受諾の途中の招待を落とさない）。(2) データの migration で `role` を `KITCHEN` に替える（`WHERE role = 'SUPPLIER'`・何度流してもよい）。(3) `"SUPPLIER"` を外す
- 同じ形が、DB の改名でも要る（下）。値も名前も、「両方を受ける時期」を挟んで替える

#### 本番に安全に出す順番

事実:

- migration は main への push で `db-migrate.yml` が当てる（`.github/workflows/db-migrate.yml:26-30`）。Vercel のデプロイとは順序を揃えていない。並走する（同 `:22-23`）
- API と画面は同じ Vercel のデプロイに載る（`frontend/src/app/api/trpc/[trpc]/route.ts`・cron の route も同じ）。だから tRPC の名前と messageKey の改名は、1 回のデプロイで backend と frontend が揃う
- ws-server は今、本番に出ていない（`docs/status.md:77`）。出ていれば、Prisma の client を持つ 3 つ目の出し先になる
- 関数の本文は文字で、policy の本文は式の木である（§2-10）。表を改名すると、policy は付いてくるが、関数は落ちる
- policy の式の木は、呼ぶ関数を OID で持つ。だから関数は `ALTER FUNCTION … RENAME TO` で名前を替えれば policy が付いてくる。新しい名前で `CREATE FUNCTION` すると、policy は古い関数を呼び続ける。古い関数を `DROP FUNCTION` しようとすると、policy への依存（`pg_depend`）で落ちる

だから、表と列の名前を 1 本の migration で替え、同じ PR で Prisma の名前も替えると、次のどちらかの時間ができる。

- migration が先に当たる → デプロイが終わるまで、古いコードが無くなった表の名前を引いて落ちる
- デプロイが先に終わる → migration が当たるまで、新しいコードがまだ無い表の名前を引いて落ちる

そこで、**名前をコードで先に替え（R1）、DB は後で、どの時点でも新旧の両方の名前が引ける形で替える（R2）**。

**R1: コードだけで改名する（DB は据え置き・migration 無し。例外は 1 つ・下）**

- Prisma のモデル名と field 名を新しい名前にし、`@@map("suppliers")`・`@map("supplierId")` で今の DB の名前を指す。Prisma が出す SQL は変わらないので、DB と migration には何も起きない。`db:drift-check` の差も 0 のまま
- tRPC の手続き・auditAction・messageKey・マニフェスト・関数と型と部品の名前・テスト・docs を替える
- どの PR も migration を含まないので、Vercel のデプロイだけで出る。順序のすれ違いが起きない
  - 例外: 招待ロール `"SUPPLIER"` の保存済みの行が 1 件以上なら、データの migration が 1 本入る（§5 の 13・下の「保存済みの値」）。この migration は main へのマージで `db-migrate.yml` が本番に当て、デプロイと並走する。だから (1)（マニフェストが両方を受ける）が本番で動いてから、別の PR でマージする。マージはユーザーの承認を得る
- raw SQL の中の表と列の名前（`routers/bento/shop-progress.ts:200`、`prisma/scripts/check-db-role.ts:48`、テスト 1 ファイル）は、R1 では今の名前のまま残す。R2 の M2 で替える

**R2: DB を改名する（3 本・この順に別々の PR）**

| 本 | 中身 | PR の種類 | 新旧のコードが動く理由 |
|---|---|---|---|
| **M1（Expand）** | (a) 7 表を改名し、その中の 5 列を改名する。索引・制約・policy の名前を改名する。(b) 古い名前の view を 7 つ置く（`security_invoker = true`・列は名前で並べ、改名した列は `"kitchenId" AS "supplierId"` で古い名前に戻す）。`atlas_app` に GRANT、`anon`・`authenticated` から REVOKE（ロールの存在のガード）。(c) 改名しない 6 表（`menu_items`・`drop_off_points`・`guest_qrs`・`guest_capacities`・`guest_orders`・`bento_monthly_sheet_dispatches`）に新しい列を足し、写し合うトリガを付けてから今の行を埋める。新しい列にも同じ索引・一意・FK を張り、NOT NULL にする。(d) 関数 7 本を、同じ OID のまま改名して本文を替える。手順は 2 つ。まず `ALTER FUNCTION "bento_current_tenant_shop_ids"() RENAME TO "bento_current_kitchen_ids"` のように 7 本の名前を替える。次に、同じ引数の型のまま `CREATE OR REPLACE` で本文を新しい表と列に替える。本文の中で互いを名前で呼ぶ所（`bento_order_is_for_shop` → `bento_current_tenant_shop_ids`、`bento_cycle_has_shop_order` と `bento_dropoff_is_for_shop` → `bento_order_is_for_shop` など）も、同じ migration で新しい名前に替える。policy 11 本は OID で付いてくるので触らない。権限も触らない（§3-3 の EXECUTE の扱い）。古い列を読む policy 3 本を新しい列で書き直す | migration だけ（コードと `schema.prisma` は変えない） | コードは変わらない。今のコード（R1 の後・`@@map` で古い名前）は、古い名前の view と古い列を引く。view は表の RLS を `atlas_app` で効かせる。古い列に書けば、トリガが新しい列に写す |
| **M2（切り替え）** | `schema.prisma` の `@@map`・`@map` を外す（新しい名前を指す）。raw SQL の 3 か所を新しい名前にする。古い列は `schema.prisma` に書かない | コードだけ（migration 無し） | DB には M1 で新しい名前が全部ある。新しいコードは新しい表と列を引く。新しい列だけに書けば、トリガが古い列に写すので、古い列の NOT NULL も満たす。デプロイの途中に残る古いコードは、まだ view と古い列で動く |
| **M3（Contract）** | 古い名前の view 7 つを落とす。6 表の古い列と、その索引・一意・FK と、写し合うトリガを落とす。関数は落とさない（M1 で改名したので、古い名前の関数は残っていない） | migration だけ | M2 のコードは view も古い列も引かない。policy と関数の本文も、M1 で新しい表と列を指している（下の「M3 に入る条件」） |

- 写し合うトリガの形（6 表で同じ・BEFORE INSERT OR UPDATE・invoker）
  - INSERT: 片方が NULL なら、もう片方から写す。両方あって違えば止める
  - UPDATE: 片方だけが変わったら、もう片方へ写す。両方が違う値に変わったら止める
  - 今の行を埋めるのは、トリガを付けた後にする（`UPDATE … SET "kitchenId" = "supplierId" WHERE "kitchenId" IS NULL`）。付ける前に埋めると、その間の書き込みが漏れる
- view を通す書き込み: 列が単純な参照だけの view は、PostgreSQL が自動で更新できる（INSERT・UPDATE・DELETE・RETURNING）。今のコードで、改名する 7 表に対する Prisma の `upsert`（`ON CONFLICT` を使いうる）は 0 か所（seed の `seed-bento-office.ts:303,321`・`seed-bento-trial-demo.ts:405`・`seed-demo.ts:652` だけ）。ただし、`createMany({ skipDuplicates: true })`（`INSERT … ON CONFLICT DO NOTHING`）は本番のコードにある。進み具合の `lockDay` と届けた（`routers/bento/shop-progress.ts:195-198,285-288`）と seed（`seed-bento-trial-demo.ts:594-606`）で、`kitchen_day_progress`・`kitchen_deliveries` に書く（第 3 版の点検 L4）。raw SQL の `FOR NO KEY UPDATE`（`shop-progress.ts:200`）も view を通る。どちらも M1 の Issue で実 DB のテストを書いて確かめる（**未確認**）
- M1 で付ける索引と制約の名前（改名するものも、新しい列に張るものも）は、M2 の後の `schema.prisma` から Prisma が作る既定の名前に揃える（例: `kitchen_orders_cycleId_kitchenId_key`・`menu_items_kitchenId_fkey`）。揃わないと M3 の後も drift が残る。M1 の Issue で、M2 の `schema.prisma` を当てた `migrate diff` の差が、view と古い列の分だけであることを確かめる
- M1 は 1 本の SQL に多くの文が入る。Prisma が 1 本の migration を 1 つの tx で流すかは **未確認**。部分適用からのリトライで落ちない形にする（`.claude/rules/prisma-migration.md:9`）
  - `IF EXISTS` と `EXCEPTION WHEN duplicate_object` では足りない（第 3 版の点検 M6）。M1 は同じ migration で古い名前の view を作るので、やり直しで `ALTER TABLE IF EXISTS "suppliers" RENAME TO "kitchens"` を流すと、`IF EXISTS` が view に当たり、`kitchens` が既にあるので 42P07 で落ちる。`RENAME COLUMN`・`RENAME CONSTRAINT`・`ALTER POLICY … RENAME`・`ALTER FUNCTION … RENAME` には `IF EXISTS` が無く、2 回目は 42703 か 42704 で落ちる。`duplicate_object`（42710）では、どれも拾えない
  - だから、改名の文はどれも `DO` ブロックでカタログを見てから流す。表は `pg_class` の `relkind = 'r'`、列は `information_schema.columns`、policy は `pg_policies`、制約は `pg_constraint`、索引は `pg_class` の `relkind = 'i'`、関数は `pg_proc` で、古い名前があって新しい名前が無いときだけ流す。view は `CREATE OR REPLACE VIEW` にする
  - 今の migrations に改名の文は 0 本（`rg -l "\bRENAME\b" backend/prisma/migrations` は 0 件）で、前例が無い。`duplicate_object` の前例は `ADD CONSTRAINT` だけ（`20260721120000_bento_menu_item_additive/migration.sql:25-27`）
- M1 から M3 までの間、`npm run db:drift-check` は差を出す（`schema.prisma` に無い view と古い列が DB にあるため）。これは意図した差で、M3 で 0 に戻る。M1 の前と M3 の後に、差が 0 であることを確かめる。この間は、手元でも `prisma migrate dev` を流さない（DB の作り直しを促されるため）。M1 から M3 は、数日の内に続けて出す
- **M1 から M3 の間は、弁当の表の migration をほかの PR から出さない（凍結）**（第 3 版の点検 H4）。弁当の表には migration が毎日のように入っている（`20261124120000`・`20261125120000`・`20261126120000` の 3 本は改名する表を触る。`20261126150000` は `menu_item_images`）。M1 より前に作った PR が M1 の後にマージされ、その migration が `ALTER TABLE "suppliers" ADD COLUMN …` や `CREATE POLICY … ON "suppliers"` を含むとする。CI（`ci.yml:286-287,401-403`）と `db:drift-check`（`backend/package.json:25` の `--from-migrations`）は空の DB に名前の順で当てるので、日付が M1 より前なら M1 より先に当たり、緑になる。本番では M1 の後に当たり、`"suppliers"` は view なので落ちる（Prisma が日付の古い未適用の migration を当てるかは **未確認**。当てなくても `migrate status` が赤になる）。`db-migrate` はデプロイと並走する（`db-migrate.yml:22-23`）ので、新しいコードは先に出る。M2 の後なら、Prisma は `select` の無い読み取りでモデルのすべての列を引くので、列が無いと店の読み取りがまとめて落ちる。失敗した migration は `_prisma_migrations` に残り、手で resolve するまで後の migration も当たらない
  - 凍結の対象は、改名する 7 表と、列を足す 6 表に触る migration
  - M1 をマージする前に、開いている PR の migration に古い名前（`supplier` の付く表と列）が無いことを確かめる
  - M3 の後は、新しい migration を M3 より後の日付にすることを runbook に書く（§5 の 17）
  - ラチェット（§5 の 3）の許可リストは「M1 より前の日付の migration」に絞る。M1 より後の日付の migration に `supplier` の付く表・列が出たら赤にする
- M3 の後に、Vercel のデプロイを M2 より前へ戻す（instant rollback）と、古いコードが落ちる。M3 を出したら、M2 より前のデプロイへは戻さない。runbook に書く
- ws-server が M3 までに本番に出ていたら、M3 の前に M2 のコードで出し直す
- **M3 に入る条件**（第 3 版の点検 C1・H2・H5）。所有者で接続するローカルとテストでは RLS を素通りするので、関数と policy の取り残しは緑のまま本番に出る。だから次を M1 の実 DB のテストで固め、M3 の前に本番でも読むだけで確かめる（承認）
  - `pg_proc.prosrc` に `supplier` を含む `public` の関数が 0 本
  - `pg_policies` の `qual` と `with_check` に、古い関数の名前と、M3 で落とす表・列の名前が 0 件
  - M3 を当てた DB で、`atlas_app` のロールで受注の 9 表を読み、進み具合・届けたを書く実 DB のテストが通る（発注元のテナントの文脈と、店のテナントの文脈の両方）
  - 6 表で、古い列と新しい列の値が違う行が 0 件（§7）
- **M1 に入る条件**: 本番の PostgreSQL が 15 以上であること（`security_invoker` が要る）。版は **未確認**（手元の Docker は 16・`docker-compose.yml:9`）。読むだけで確かめる（本番の操作として承認を得る）。15 より前なら view を使わない。そのときは M1 と M2 を 1 本にまとめ、受注の処理が動かない夜に出し、数分の失敗を受け入れる（ユーザーの承認を得る）。または DB の名前は据え置き、`@@map` を残す（第 3 版の 9 から外れるので、ユーザーに聞く）

採らなかった形:

| 形 | 採らない理由 |
|---|---|
| 1 本の migration と `@@map` を外すのを同じ PR に入れる | 上の 2 つの時間のどちらかができる（`db-migrate.yml:22-23`） |
| 先に新しい名前の view を古い表の上に置き、コードを view に向け、後で表と入れ替える | R2 が 4 本になり、M2 の間は全部の書き込みが view を通る。改名しない 6 表の列は、この形でも写し合う列が要る |
| 止める時間を取る | 今の本番に止める仕組み（メンテナンスの画面）が無い。締めの cron が 15 分ごとに動き（`docs/app-bento.md:181`）、QR の注文は先払い（Stripe）で、途中で落ちると返金の手間が出る |
| DB の名前を据え置く（`@@map` を残し続ける） | 第 3 版の 9（全部書き換える）に反する。ただし、R2 に入る条件を満たせないときの逃げ道として残す（上の「M1 に入る条件」） |

#### トライアルの前にやる場合の危険と抑え方

トライアルは 2026-12 の初め（日は **未確認**）。今日（2026-11-27）から 1 週ほどしかない。

| 危険 | 抑え方 |
|---|---|
| 大量の機械の置き換えで、注文・締め・発注メール・QR の流れが壊れる | R1 は縦の切り口ごとに PR を分ける（§5 の 3〜14）。どの PR も単独で出せて、残りは古い名前のまま動く。差分が改名だけであることを機械で確かめる（新しい木に逆の置き換えを当て、Prettier を掛けて、元の木と差が 0）。`bash .claude/scripts/ci-local.sh --db` を回す。弁当の画面を目で見る（CLAUDE.md の「UI 変更は目視確認」） |
| トライアルの直前に入った PR の不具合に、当日気づく | R1 の最後の PR は、トライアルが始まる 3 日前（案）までに本番に出す。間に合わない PR はトライアルの後に回す。途中で止めても、残りの supplier はラチェットの検査（§5 の 3）の許可リストに残るだけで、動きは壊れない |
| tRPC の名前を替えたデプロイの後、開いたままの古いタブが古い名前を呼び、NOT_FOUND になる | 名前を替える PR（§5 の 5〜10）は、受注の処理が動かない時間（夜）に出す。Vercel の Skew Protection が有効かは **未確認**。有効でなければ、画面の再読み込みで直ると runbook に書く |
| DB の改名（R2）がトライアルの最中に失敗する | R2 はトライアルの前に入れなくてよい。入れるなら、M1〜M3 をトライアルが始まる 5 日前（案）までに本番で終える。終えられなければトライアルの後、段階 1 の前に出す。R1 の後は DB の名前がコードから見えないので、遅らせても失うものが無い |
| 改名の PR がほかの作業とぶつかる | 改名の PR は `src/` の広くを触る。開いている PR が少ないときに出し、出す前にほかの PR の作者に知らせる。`schema.prisma` を触る Issue（§5 の 4・6〜10・16）は、毎回ユーザーの承認を得る（`.claude/hooks/schema-prisma-gate.sh:57-65`） |
| 改名の漏れ | ラチェットの検査（§5 の 3）で、supplier の数が増えないことを CI で止める。最後に許可リストの分だけになることを固定する（§5 の 14・17） |

---

## 4. 移し方（Expand-Contract）

どの段階でも、**古い経路（`/bento/shop`・`bento.shop.*`・店のテナント）が動き続ける** ようにする。migration は main へのマージで本番に適用される（`.github/workflows/db-migrate.yml`）。そのため、migration を含む PR のマージは毎回ユーザーの承認を得る。Vercel の env を変える操作（service_role の鍵を足す・段階 6）も、本番の操作として承認を得る。

### R1 に入る条件

- 開いている PR が少ない（改名の PR は `src/` の広くを触る）
- 受注の処理が動かない時間（夜）に出せる
- トライアルが始まる 3 日前（案）を過ぎていない。過ぎた分はトライアルの後に回す（§3-10）

### R2 に入る条件

- R1 がすべて本番で動いている（コードに残る supplier が、ラチェットの許可リストの分だけ・§5 の 14）
- 本番の PostgreSQL が 15 以上（`security_invoker`）。読むだけで確かめる（承認）。15 より前なら §3-10 の逃げ道をユーザーに聞く
- `public` が Supabase の Data API の公開スキーマに入っていない（view を足すため・§3-3）。読むだけで見る
- 受注の処理が動かない時間にマージする。自動の締めは 15 分ごとに動く（`docs/app-bento.md:181`）
- トライアルの前に出すなら、M1〜M3 をトライアルが始まる 5 日前（案）までに終えられる。無理ならトライアルの後に回す
- M1 の前に `npm run db:drift-check` の差が 0
- M1 から M3 の間、改名する 7 表と列を足す 6 表に触る migration を、ほかの PR から出さない（凍結）。M1 をマージする前に、開いている PR の migration に古い名前が無いことを確かめる（§3-10）

### 段階 1 に入る条件

- トライアルが終わっている（いつを終わりと見るかは §6 の「この設計書の外」）
- R2 が終わっている（段階 1 から先の migration は新しい名前で書く）
- migration を含む PR は、受注の処理が動かない時間にマージする。締めの時刻の前後は避ける
- 列を足すだけでも、`kitchens` と子の表に ALTER と索引の作成が走る。表は小さい見込みだが、本番の件数は **未確認**
- トライアルの店がどちらの形（店のテナントか、代理登録か）かを、段階 4 の一覧づくりで確かめる。確かめる前に段階 7 の Issue（カタログの切り替え）を出さない
- **`public` が Supabase の Data API の公開スキーマに入っていないことを確かめる**（§3-3）。2026-11-27 には入っていなかった。プロジェクトはほかのサービスと共用なので、段階 1 の直前にもう一度、読むだけで見る
- 匿名のサインインが無効なまま（`anonymous_users: false`）かも、同じときに見る（2026-11-27 には無効だった）

### 段階 6 に入る条件

- **Issue #1086（招待コードの claim の穴）が本番に入っている**（§3-4）。段階 6 は弁当屋の登録を開き、sub を作る口を 1 つ増やす。今ある穴をふさいでから口を増やす
- GoTrue v2.199.0 の動きは 2026-11-27 に手元で確かめ、§3-4 に書いた（済み）。段階 6 の直前に本番の GoTrue の版が変わっていないかを見る。変わっていれば、同じ確かめを流し直す

### 段階の表

| 段階 | 中身 | 本番が壊れない理由 | migration | データ | RLS | テスト |
|---|---|---|---|---|---|---|
| **R1. 改名（コード）** | Prisma のモデル名と field 名を `@@map`・`@map` 付きで新しい名前に。tRPC・auditAction・messageKey・マニフェスト・関数・型・部品・テスト・docs。ラチェットの検査 | DB に何も起きない。Prisma が出す SQL は同じ。PR は Vercel のデプロイだけで出る | 無し（マニフェストの保存済みの値が 1 件以上なら、データの migration 1 本・§3-10） | 無し | 無し | 差分が改名だけであることの機械の確認。DB の名前の一致の静的なテスト。`db:drift-check` の差 0。`ci-local.sh --db`。nightly の E2E。弁当の画面を目で見る |
| **0. トライアル中** | 何もしない。この設計書と §6 の決定だけを進める。見た目の設計の Issue を挙げる | 変更が無い | 無し | 無し | 無し | — |
| **R2. 改名（DB）** | M1（表・列・索引・制約・policy の改名、古い名前の view、6 表の写し合う列、関数の作り直し）→ M2（`@@map` を外す・コードだけ）→ M3（view と古い列を落とす） | どの時点でも新旧の名前が DB にある（§3-10） | M1・M3 の 2 本。冪等に書く。view とロールの権限には存在のガード | 6 表の新しい列を埋める（決定的・`WHERE "kitchenId" IS NULL`） | policy は改名に付いてくる。古い列を読む 3 本は M1 で書き直す。view は `security_invoker` | 古い名前の view を `atlas_app` で通したときに RLS が効くこと。`ON CONFLICT`（`skipDuplicates` を含む）・`FOR NO KEY UPDATE` が view を通ること。写し合うトリガ。M1 を 2 回流しても落ちないこと。関数の本文と policy の式に古い名前が残らないこと（§3-10 の「M3 に入る条件」）。public のすべての view が `security_invoker` で、`anon`・`authenticated` に権限が無いこと（`rls-coverage.db.test.ts` は `relkind IN ('r','p')` しか見ない・`:117`） |
| **1. 列と表を足す（Expand）** | `kitchens` に `ownerKind`・状態の列・写真の枠と CHECK、持ち主と状態を守るトリガ。新しい 3 表。6 表の tenantId の NOT NULL を外す。子の 5 表の `tenantId` を親から写すトリガ | 列を足すだけで、古いコードはこの列を読まない。今の行は `ownerKind='TENANT'`・状態は null で CHECK を満たす。古いコードは常に tenantId を書く。トリガは正しい書き込みの値を変えない | 追加だけ。GRANT にはロールの存在ガード。enum の値は `IF NOT EXISTS` | 無し（トリガの前に、親と子の tenantId の不一致が 0 件かを確かめる） | `kitchen_audit_logs` と `kitchen_accounts` に kitchen のポリシー（`kitchen_accounts` は運営の GUC も）。`kitchen_signups` は何も通さないポリシーと定義者権限の関数。3 表とも `anon`・`authenticated` から REVOKE | `rls-coverage.db.test.ts` が新しい表を拾う。トリガの実 DB のテスト（atlas_app） |
| **2. kitchen の文脈と RLS** | 静的なガードの書き直し、`setKitchenLocal` ほか、`bento_current_kitchen_ids()` を kitchen の文脈でも答えるように作り直す、店の側の 6 表の `*_kitchen_isolation`、カタログの判定関数、取引のある店と品目のポリシー、参照の列のトリガ、`publishedAt` で見えるかを決める所の置き換え、写真の配信の関数。新しい定義者権限の関数は `PUBLIC` から EXECUTE を外す | テナントのポリシーと OR でつなぐだけ。kitchen の文脈を張る経路はまだ無い。作り直した関数は、テナントの文脈では今と同じ答えを返す。カタログの判定は `TENANT` の今の店には今と同じ答えを返す | 関数とポリシーとトリガの追加（`CREATE OR REPLACE`・`DROP POLICY IF EXISTS`） | 無し（参照の列のトリガの前に、今の行で判定に外れる行が 0 件かを確かめる） | 足す | 実 DB（atlas_app）。§3-3 の「テスト」の各項目 |
| **3. 弁当屋の API** | 別の tRPC の instance・context・入口（`/api/kitchen/trpc`）、3 種類の procedure、backend の `lint:arch` とトークンの分離のテスト、PII の鍵の付け替えの対象に `kitchen_accounts`、`order.*` ほか（読み取りから） | 新しい入口なので、古い `/api/trpc` と `bento.shop.*` は触らない。アカウントがまだ 0 件なので、誰も入れない | 無し | 無し | — | caller 経由のテスト（本番と同じ経路）。両向きのトークンのテスト。網羅のテスト |
| **4. 今の店を移す（データ）** | `delete-tenant.ts` を直す → 運営が一覧を作り、ユーザーが確かめる → 移し替えのスクリプト → 本番で流す | 移した店の行は `tenantId` を残したまま `SELF` になるので、古い経路も新しい経路も読める。子の行は触らない。オーナーは今の User と同じ sub なので、今のパスワードのまま `/kitchen` にも入れる | 無し（スクリプト） | 下の「段階 4 の移し方」 | — | ローカルの seed で dry-run と本番の実行を比べる。2 回流して差が 0 |
| **5. 画面** | Atlas の画面を `(atlas)` へ移す（URL は変えない）→ `lint:arch` のルール → `(kitchen)` の root layout・token・部品・認証 → `/kitchen/login` → 各画面 | Atlas の側は場所が動くだけで中身は変えない。古い `/bento/shop` も残す（並べて動かす） | 無し | 無し | — | Atlas の URL が全部同じに開くこと（nightly の E2E と巡回）。UI は目で見て確かめる（CLAUDE.md） |
| **6. 登録と公開** | 状態の遷移と関数（自動で認める・運営が止める）、登録（`signUp`・パスワードを決める・アカウントを作る）、確認されない auth ユーザーの片付け、パスワードの再設定、運営の読み取りのポリシーと止める・見るスクリプトと登録の知らせ。本番で動いたら古い開設を止める | 新しい経路。移した店は一覧どおりの状態で動いている | 状態の関数・運営の読み取りのポリシー | 無し | 足す（`kitchens_operator_read`） | 状態の遷移の純関数、自動で認める関数、公開の柵、運営が止めると新しい注文が止まること、登録の返事がメールの有無で変わらないこと、レート制限 |
| **7. 切り替え** | 未移行 0 件の検査 → 発注元の画面から店モードを外し `/bento/shop*` を転送 → 発注元の `bento.kitchen.*` を `TENANT` の店だけに → カタログの判定から `TENANT` の店を外し、自テナントの条件を「`ownerKind = 'TENANT'` か `status = 'APPROVED'`」にする → seed・E2E・巡回の経路を直す | 未移行が 0 件で、ほかのテナントが参照する `TENANT` の店が 0 件だと確かめてから出す | カタログの判定関数の差し替え | — | 関数を替える | 回帰: 発注元の注文・締め・発注メール・QR 注文。nightly の E2E |
| **8. 片付け（Contract）** | `SELF` の店とその子の 5 表の `tenantId` を null にする → `tenantId` を持つ `SELF` の店 0 件を確かめる → 「`SELF` は `tenantId` を持たない」の CHECK（別の migration）→ `bento.shop.*` と古いポリシーと関数を落とす → `SupplierMember` を落とす → 店のテナントの後始末 | 段階 7 が本番で動いたのを見てから、別の PR で行う | null にするのと、CHECK を足すのと、落とすのは、それぞれ別の migration | 店のテナントの削除は本番のデータの削除なので、ユーザーの承認を得る | 落とす | `delete-tenant.ts` の監査ログの扱い（下の注意） |

- 「`SELF` は `tenantId` を持たない」の CHECK を段階 7 で付けると、段階 4 で移した行がすべて違反になり、本番の migration が止まる。だから段階 8 で、tenantId を null にした後に付ける
- `NOT VALID` で先に付ける手は使わない。`NOT VALID` は既存の行を検査しないだけで、移した行を UPDATE するたびに検査で落ちる
- 段階 8 で子の 5 表の `tenantId` も null にする。子の `tenantId` を写すトリガは子の行の書き込みでしか動かないので、親を直しただけでは子は残る。スクリプトは親から順に明示して UPDATE し、「親と子の `tenantId` が一致しない行 0 件」を確かめる

### 段階 4 の移し方

#### 移す店の見分け方

- 画面の推定（「店があってチャネルが 0 件」・`console-mode.ts:63`）には頼らない。これは既定のモードを決めるだけで、分類ではない
- **運営が確かめた一覧** を、スクリプトの入力にする。一覧はユーザーに見てもらう
  - 一覧は **店（kitchen の id）ごとに 1 行**。1 行に「オーナーにする User」「状態」を書く。1 店 = 1 kitchen なので、v2 の「どの出店者にまとめるか（出店者の鍵）」の列は要らない
  - 一覧づくりの補助として、スクリプトの dry-run が候補を出す: 店ごとの `SupplierMember` の人数と顔ぶれ、テナントのチャネルの数、OWNER_ADMIN の人、その User が claim 済みか、その User がほかの店の担当でもあるか
- 一覧に無い店は移さない。一覧に無いのに店のテナントらしい店は、dry-run が「見分けていない」として出して止まる

#### 移す先

| 今の行 | 移す先 |
|---|---|
| 一覧の店の行（`kitchens`） | **同じ行のまま** にする。`ownerKind` を `SELF` にし、状態の列を入れる。`tenantId` は段階 8 まで残す。新しい行は作らない |
| 店の状態 | 一覧に書く。**使われている店** は `APPROVED`（`approvedVia='MIGRATED'`・`approvedAt` を入れる）。それ以外は `DRAFT`（店が「お店を始める」を押せば、自動で `APPROVED` になる）。「使われている」は、今カタログに出ている、店のテナント自身が注文している、QR がある、のどれか（dry-run が件数を出す。案: 直近 60 日）。段階 4〜7 の間は自テナントの注文は `tenantId` で通る（§3-3）が、段階 7 からは `APPROVED` でなければ通らない。だから使われている店は `APPROVED` で移す。`publishedAt` は今の値のまま（非公開の店を移すだけで公開しない） |
| 写真の枠 | `photoQuota` は null のまま（`MIGRATED` の既定 500 枚・§3-7）。写真の行は触らない。今の URL（`<tenantId>.<publicKey>`）は、段階 2 の新しい配信（`<publicKey>`）と並んで読める |
| 子の 5 表 | **触らない**。店の参照（`kitchenId`）がそのまま持ち主になる。`tenantId` は段階 8 まで残す。v2 の「子の 5 表も明示して UPDATE する」は要らなくなった |
| オーナー | 一覧に書いた User 1 人。`kitchen_accounts` を作り、`authSub` にその User の `cognitoSub` を入れる。氏名・メール・電話は `platform/crypto` で復号して、新しく暗号化して入れる |
| それ以外の SupplierMember | 移さない。段階 7 で `/bento/shop` が閉じると、店の画面に入れなくなる（§6 の「移すときに決めること」） |
| 発注元のテナントにある代理登録の店 | 触らない（`TENANT` のまま・§3-8 の K1） |

- オーナーにする User の条件（スクリプトが確かめて、外れたら止まる）
  - claim 済みである（`cognitoSub` が `pending:` で始まらない・`auth.ts:19` の規約）。pending のままでは sub が無く、ログインできない
  - 有効である（`isActive=true`）
  - その店の有効な SupplierMember（`removedAt IS NULL`）である
  - その sub の `kitchen_accounts` がまだ無い。段階 6 の後に本人が自分で登録しているか、一覧で同じ人を 2 店のオーナーにしていると、`authSub` の一意でぶつかる。スクリプトは止めて一覧に出し、人が判断する（同じ店の再実行で作った自分の行なら、ぶつかりではない）。2 店のオーナーにしたいなら、会社の表を先に足すか（§3-1）、店ごとに別の人をオーナーにする
- 不変条件: **移した後に読める範囲は、今読める範囲を超えない**
  - 今の可視性は「店ごと」（SupplierMember・`schema.prisma:863-864`）で、OWNER_ADMIN でも SupplierMember でなければ受注を読めない（`internals.ts:539-556`）
  - オーナーはその店の受注とゲスト注文（届け先・氏名）を読める。オーナーは「その店の担当だった人」に限るので、読める範囲は今と同じである。1 店 = 1 kitchen なので、v2 の「担当が店ごとに違うなら出店者を分ける」は要らなくなった
- 移した後も、そのオーナーの Atlas の User と Membership は残る。同じパスワードで Atlas にも `/kitchen` にも入れる。店のテナントの Membership は段階 8 の後始末で消える
- 1 つのテナントが店を 2 つ以上持つか、店ごとの担当が何人か、OWNER_ADMIN に誰が入っているか、1 人が 2 店以上の担当かは **未確認**。一覧づくりで数える
- dry-run は、店ごとに「店のテナント自身の直近の注文の数」「QR の数」「カタログに出ているか」も出す。`DRAFT` で移すと段階 7 で注文が止まる店を、移す前に見つけるため
- dry-run は、「自テナントの注文か QR があり、`publishedAt` が null」の店を別に出す（第 3 版の点検 M8）。段階 7 までは `APPROVED` で動くが、段階 8 で `tenantId` を null にすると、カタログに出すしか注文の経路が無くなる。段階 8 の前に、店に公開してもらうか、店のテナントの注文を止めるかを決める（§3-3）

#### スクリプトの形

- 何度流してもよい形にする。同じ一覧で 2 回流したら、2 回目の変更は 0 件
  - 店は id で引く。`ownerKind` が既に `SELF` で、同じ sub の `kitchen_accounts` があれば何もしない。オーナーは `authSub` で引く
  - v2 の `migrationKey` は要らない（店の id が鍵になる・§3-2）
  - **店ごとに 1 つの tx** にする（店の行・オーナー・監査を一度に）。途中で落ちても、その店は全部あるか全部無いかになる。次に流せば続きから進む
- dry-run を既定にし、本番は `--production` が要る（前例 `provision-tenant.ts:35-38`）
- 所有者のロールで流す（`atlas_app` では持ち主と状態の列の書き換えをトリガが止める）。どの接続文字列を使うかは runbook に書く
- PII の鍵（`PII_ENCRYPTION_KEY` / `PII_INDEX_KEY`）が要る。出力に PII を載せない（`platform/crypto/rekey.ts` と同じ決まり）
- 本番での実行は、スクリプトの Issue とは別の、手順だけの Issue にする。実行はユーザーの承認を得る

#### 古い開設は段階 6 が本番で動いてから止める

- 段階 4 の後も `provision-tenant --apps bento` と `bento.kitchen.create` で店のテナントを作れると、段階 7 で取り残される
- ただし、段階 4 で古い開設を止めると、段階 6 ができるまで **新しい弁当屋を迎える道が無くなる**
- そこで、止めるのは **段階 6 の登録が本番で動いた後** にする。それまでは今の開設を続け、作った店を一覧に足して、スクリプトをもう一度流す
- 止めるときに、runbook（`runbook-tenant-onboarding.md:123-155`）に「弁当屋のテナントの開設はしない」と書く。`provision-tenant.ts` の `--apps bento` だけの開設にも止めを入れる
- 段階 7 の前に「一覧に無い店のテナントの店が 0 件」「店のテナントの店で `TENANT` のまま残る行が 0 件」「`TENANT` の店を、その店の `tenantId` と違うテナントの拠点・QR・直近の注文が参照している件数 0」を確かめる検査を通す（最後の 1 つは第 3 版の点検 M2・§3-3）。検査は、古い開設を止めた（§5 の 61）後に流す。止める前に流すと、検査の後に古い開設で作った店が取り残される

### 移すときの注意

- **`delete-tenant.ts` は tenantId で店の行をまとめて消す**（`prisma/scripts/delete-tenant.ts:54,242-246`）。段階 4 から 8 の間に店のテナントを消すと、`SELF` に移した店まで消える。段階 4 より前に、`ownerKind='SELF'` の行と、その子の行を消さないよう直す。`delete-tenant-coverage.test.ts` の DTC-1 とも整合させる
- **`delete-tenant.ts` は監査ログも消す**（`:283`）。段階 8 で店のテナントを後始末するときに使うと、店の操作の監査がまとめて消える。後始末の前に、監査ログを残す形を決めて直す
- **PII の鍵の付け替え**（`platform/crypto/rekey.ts`）と **暗号の検査**（`verify-contract.ts`）は、今は `users` だけを見る。`kitchen_accounts` を足さないと、鍵を替えたときに弁当屋の PII が読めなくなる。段階 3 で足す（データが入る段階 4 より前）
- **写真の公開 URL** は `<tenantId>.<publicKey>`（`server/bento-menu-image.ts:6-13`）。`SELF` の店の写真は §3-3 の形にし、古い URL も段階 8 まで読めるようにする。過去に送ったメールなどに URL が残っているかは **未確認**
- 部分索引（`kitchens_published_idx` と、新しい「1 店にオーナー 1 人」）は `schema.prisma` に書けない。migration を足す前に `npm run db:drift-check` を実際に走らせる
- テナント分離（RLS）・監査・PII を触る段階（R2・1・2・3・4・6・7・8）では、PR のマージの前に `bash .claude/scripts/ci-local.sh --db` を手元で回す。実 DB のテストは PR の CI では回らないため（CLAUDE.md）
- seed は本物の procedure で店を作るものがある。段階 7・8 で壊れるので、同じ段階で直す: `seed-bento-trial-demo.ts`・`seed-bento-office.ts`・`seed-bento-uat.ts`・`seed-e2e.ts`・`seed-demo.ts`・`open-bento-channel.ts`（`backend/prisma/scripts/`）。R1 の改名でも、Prisma の名前を使う所は同じ PR で直す（`npm run typecheck:scripts`）
- nightly の E2E の BU-4「弁当屋は自店の受注だけ」（`frontend/e2e/bento-uat.py:664`、`ci.yml:499`）と、画面の巡回の経路の一覧（`ci.yml:473`）を、段階 7 で `/kitchen` に合わせる。`/kitchen` のログインは別の画面なので、E2E のログインの手順も弁当屋の分を足す。E2E に supplier の語は無い（`git grep -i supplier -- frontend/e2e` は 0 件）ので、R1 では触らない

---

## 5. Issue の切り方（依存の順）

1 Issue＝1〜5 ファイル・100〜300 行を目安にした。行数は見込みで、実測ではない。migration を含む Issue のマージは、毎回ユーザーの承認を得る。`schema.prisma` を触る Issue は、Issue ごとにユーザーの承認を得る（`.claude/hooks/schema-prisma-gate.sh:57-65`）。**トライアルの間（段階 0）は、何も出さない。** 新しい定義者権限の関数を作る Issue は、どれも `REVOKE EXECUTE ... FROM PUBLIC` と `atlas_app` への `GRANT EXECUTE` を同じ migration に入れる（§3-3）。R2 の M1 で改名する今の 7 本は「新しい関数」に入らない。権限は §3-3 の「EXECUTE の扱い」のとおり。

**改名の Issue（3〜17）は、機械の置き換えなので目安を超える**（ファイル数は下の表に書いた。`git grep -l` の実測）。代わりに次を受け入れの条件にする。

- 差分が改名だけであること（3〜14 だけ。15〜17 は SQL の migration なので、行に書いた実 DB のテストに任せる）。新しい木に逆の対応表を当て、Prettier を掛けて、元の木と差が 0 であることを確かめる（Prettier で行の折り返しが変わるため）
  - **DB の名前を指す文字は、逆の置き換えの比較から外す**（第 3 版の点検 M5）。外すのは `@@map(…)`・`@map(…)` の引数、raw SQL の中の表と列の名前。機械の置き換えで `@@map("suppliers")` が `@@map("kitchens")` になっても、逆の置き換えで元に戻るので、比べても見つからないためである。4・6〜10 で足した `@map`・`@@map` の行も、ここで外す（その数は §5 の 3 の許可リストで固定する・第 3 版の点検 L9）
  - DB の名前は、§5 の 3 の静的なテスト（今の DB の名前の一覧と完全に一致）と `npm run db:drift-check` の差 0 で確かめる
- `npm run db:drift-check` の差が 0（PR の CI では回らない・`ci.yml:92-96` は generate と validate だけ）
- typecheck・lint・`typecheck:scripts`・test が緑（`bash .claude/scripts/ci-local.sh --db`）
- ラチェットの検査の数が減り、増えていないこと（§5 の 3）
- 弁当の画面を目で見る（受注・メニュー・お店の設定・届け先・ゲストの QR）

| # | 段階 | Issue | 主に触る所 | 依存 |
|---|---|---|---|---|
| 1 | 0 | §6 の決定を docs に反映する（`requirements.md:108` のセルフサインアップ、`app-bento.md` §11、サービス名「昼タス」〔docs は「ひるたす」・`app-bento.md:500,634`〕、runbook と `app-bento.md:170` の食い違い、`tech-stack.md:93` のメールの決まり〔§6 の既定〕、Connect、Supabase がほかのサービスと共用であることと本番の Auth の設定〔§3-4・2026-11-27〕、用語 kitchen と 1 店 = 1 kitchen〔§1-1 の 7・8〕） | docs | §6 |
| 2 | 0 | 昼タスの見た目（色・字・余白・部品の形）を決める。**この設計の外**。Issue に挙げるだけ。決まったら §5 の 46 の仮の token を差し替える | — | — |
| 3 | R1 | 改名のラチェット: `supplier` の数を数える静的なテスト（`procedures-snapshot.test.ts` と同じくリポジトリのファイルを読む）。数える範囲を `backend/src`・`frontend/src`・`backend/prisma/scripts`・`backend/prisma/schema.prisma`・`docs` と明記し、その範囲で数え直した値を上限にする（今の 4,470 か所は前の 3 つだけの数で、`schema.prisma` を足すと 4,570・第 3 版の点検 L5）。増えたら赤。許可リストは、数える範囲の中の物だけ（`SupplierMember` の分・`@@map`/`@map` の文字・raw SQL の 3 か所）。範囲の外の migrations と `.claude/fact-check/` は数えない。ただし migrations は「M1 より後の日付の migration に `supplier` の付く表・列が出たら赤」を別に見る（第 3 版の点検 H4・§3-10）。あわせて、`schema.prisma` のすべての `@@map`・`@map` の値と、raw SQL の中の表と列の名前を、今の DB の名前の一覧と完全に一致させる静的なテスト（PR の CI で回る・第 3 版の点検 M5）。一覧は R2 の M2・M3 で新しい名前に替える | backend のテスト 2 本、許可リスト、DB の名前の一覧 | — |
| 4 | R1 | Prisma のモデル名 7 つ（`@@map` で今の表）と、アクセサ（`.supplier.` → `.kitchen.` ほか）と型の名前。backend 本体・テスト・`prisma/scripts`（61 ファイル） | `schema.prisma`、`backend/src/**`、`backend/prisma/scripts/**` | 3 |
| 5 | R1 | tRPC の名前空間 `bento.supplier` → `bento.kitchen`（10 本）と auditAction の `bento.supplier.*` → `bento.kitchen.*`（`setGuestCapacity` を除く 4 種。`setGuestCapacity` は入力の `supplierId` と一緒に 9 で替える・§3-10）。frontend の呼び出し、backend のテスト、`appRouter-procedures.json`（36 ファイル） | `routers/bento.ts`、`bento-guest-admin.ts`、`bento/supplier-profile.ts`、frontend、テスト | 4 |
| 6 | R1 | 店の縦の切り口: `Kitchen`・`MenuItem` の field（`supplierId`→`kitchenId`〔`@map`〕・relation の名前）と、`bento.kitchen.*`・`menuItem.*`・`catalog.*`・`bento.shop.*` の店と品目の入出力の名前（API の 3 点: backend の select・output schema・frontend）。`BentoSupplier` ほかの型 | `schema.prisma`、`routers/bento.ts`、`internals.ts`、frontend の `core/bento/`、テスト | 5 |
| 7 | R1 | 届け先・チャネル: `DropOffPoint.defaultSupplierId` → `defaultKitchenId`（`@map`）と、`dropOffPoint.*`・`channel.*` の入出力（55 ファイル） | `schema.prisma`、router、frontend、テスト | 6 |
| 8 | R1 | 注文・発注・月の注文書: `KitchenOrder*` の field（`supplierId`・`supplierOrderId`）、`BentoMonthlySheetDispatch.supplierId`、`dispatch.*`・`orderSheet.*`・`billing.*`・締めの処理の関数名（`routeOrdersToSuppliers`・`bakeSupplierOrders`・`sendSupplierOrders` ほか・21 ファイル） | `schema.prisma`、`internals.ts`、`bento-cutoff-sweep.ts`、frontend、テスト | 6 |
| 9 | R1 | ゲスト: `GuestQr`・`GuestCapacity`・`GuestOrder` の `supplierId`（`@map`）と、`bento-guest*` の入出力（26 ファイル）。auditAction `bento.supplier.setGuestCapacity` → `bento.kitchen.setGuestCapacity` も、入力の `supplierId` → `kitchenId` と同じ PR で替える（第 3 版の点検 M4・M9）。その監査の行の targetId が店の id になることを caller 経由の実 DB のテストで固める（今は 0 件） | `schema.prisma`、`bento-guest*.ts`、frontend、テスト | 6 |
| 10 | R1 | 進み具合・届けた: `KitchenDayProgress`・`KitchenDelivery` の `supplierId`（`@map`）と `bento.shop.progress.*` の入出力（4 ファイル）。raw SQL（`shop-progress.ts:200`）は今の名前のまま | `schema.prisma`、`routers/bento/shop-progress.ts`、`apps/bento/shop-progress.ts`、テスト | 6 |
| 11 | R1 | messageKey 5 本（backend の定数・`messages.ts`・テスト）と、backend の関数・定数・ファイルの名前（`supplier-access.ts` → `kitchen-access.ts`・`canUseSupplierForDropOff` → `canUseKitchenForDropOff`・`supplier-profile.ts` → `kitchen-profile.ts` ほか、テストのファイル名 5 本） | `internals.ts`、`messages.ts`、`apps/bento/`、テスト | 7, 8, 9, 10 |
| 12 | R1 | frontend の部品・hook・定数・ファイルの名前（`BentoSupplierSection` → `BentoKitchenSection`・`useSuppliers` → `useKitchens`・`SUPPLIER_SETTINGS_LABEL`・`supplier-options` ほか）。`Shop…` の部品名とファイル名は変えない | `frontend/src/core/bento/`、`frontend/src/app/bento/` | 11 |
| 13 | R1 | マニフェストの招待ロール `"SUPPLIER"` → `"KITCHEN"`。先に本番の行を数える（読むだけ・承認）。0 件なら 1 本。1 件以上なら「両方を受ける → データの migration → 外す」に分ける（§3-10） | `apps/bento/manifest.ts`、テスト 11 ファイル、（あれば）migration | 4 |
| 14 | R1 | docs（9 ファイル・110 行）と `.claude/scripts/verify-doc-claims.py` を新しい名前に。ラチェットの上限を、残る許可リストの分まで下げる | docs、`.claude/scripts/`、§5 の 3 のテスト | 12, 13 |
| 15 | R2 | M1（Expand）: 7 表・5 列・索引・制約・policy の改名、古い名前の view 7 つ（`security_invoker`・GRANT・REVOKE）、改名しない 6 表の新しい列と写し合うトリガと埋める UPDATE と索引・一意・FK、関数 7 本の改名（`ALTER FUNCTION … RENAME TO` → `CREATE OR REPLACE`・OID を保つ）、古い列を読む policy 3 本の書き直し。改名の文はどれもカタログを見てから流す（§3-10）。view の RLS・`ON CONFLICT`（`skipDuplicates` を含む・進み具合と届けたを view を通して 2 回続けて書く）・`FOR NO KEY UPDATE`・写し合うトリガの実 DB のテスト。public の view が全部 `security_invoker` であることのテスト。受け入れの条件に「M1 を当てた DB に、もう一度 M1 の SQL を流して落ちない」「`pg_proc.prosrc` に `supplier` を含む関数が 0 本」「`pg_policies` の式に古い関数の名前が 0 件」 | migration、実 DB のテスト（atlas_app） | 14、R2 に入る条件 |
| 16 | R2 | M2（切り替え）: `schema.prisma` の `@@map`・`@map` を外す。raw SQL の 3 か所を新しい名前に。テストの DB の名前を読む所 | `schema.prisma`、`shop-progress.ts`、`check-db-role.ts`、テスト | 15 が本番に当たったあと |
| 17 | R2 | M3（Contract）: 古い名前の view と、6 表の古い列・索引・一意・FK・写し合うトリガを落とす。`db:drift-check` の差が 0。ラチェットの許可リストから `@@map` と raw SQL の分を外す。runbook に「M2 より前のデプロイへ戻さない」「新しい migration は M3 より後の日付にする」。受け入れの条件に §3-10 の「M3 に入る条件」の 4 つ（M3 を当てた DB で `atlas_app` の受注の 9 表の読み取りと進み具合・届けたの書き込みが通る、を含む） | migration、§5 の 3 のテスト、runbook | 16 が本番で動いたあと |
| 18 | 1 | `kitchens` に `ownerKind`（`KitchenOwnerKind`）・状態の列（`KitchenStatus` の 5 つ・当面使うのは 3 つ）・`approvedVia`・`photoQuota`。CHECK 2 本（`TENANT` は tenantId を持つ・状態は `SELF` だけ）。持ち主と状態を守る UPDATE と INSERT の invoker のトリガ | `schema.prisma`、migration、実 DB のテスト | 1、17、段階 1 に入る条件 |
| 19 | 1 | 新しい 3 表（`kitchen_accounts`・`kitchen_audit_logs`・`kitchen_signups`）、`KitchenRole`、オーナー 1 人の部分索引、アカウントの指す店が `SELF` かのトリガ、`atlas_app` から `authSub`・`kitchenId` を変えるのを止めるトリガ、RLS（`kitchen_accounts` は kitchen の GUC〔運営の GUC の分は 59〕・`kitchen_audit_logs` は kitchen の GUC・`kitchen_signups` は何も通さない 1 本）、定義者権限の関数 `kitchen_account_for_sub` と `kitchen_signups` の 3 本（`PUBLIC` から EXECUTE を外す）、`anon`・`authenticated` からの REVOKE、GRANT。atlas_app で、文脈の無い接続から `kitchen_accounts` が 0 行、他の店のアカウントを書き換えられない、を確かめる実 DB のテスト | `schema.prisma`、migration、`rls-coverage.db.test.ts`、実 DB のテスト | 18 |
| 20 | 1 | 6 表（`kitchens` と子の 5 表）の tenantId の NOT NULL を外す。**型の波及も同じ PR で直す**（別にすると typecheck が緑にならない。行数は着手前に測る。大きければ、読む側を先に null に備えた形へ直す PR を出してから、この PR を出す） | `schema.prisma`、migration、`kitchen-access.ts`、`bento-menu-image.ts`、tenantId を読む所 | 18 |
| 21 | 1 | 子の 5 表の `tenantId` を親から写すトリガ。不一致 0 件の確認 | migration、実 DB のテスト（atlas_app） | 20 |
| 22 | 2 | `rls-activation.test.ts` のガードを GUC ごとに書き直す（まず今のテナントの分だけで緑にする） | `rls-activation.test.ts` | — |
| 23 | 2 | kitchen の文脈: `setKitchenLocal`・`runInKitchenTransaction`・`withKitchenContext`、相手の GUC を空にする、呼び出し元の許可リスト | `rls.ts`、`rls-activation.test.ts` | 22 |
| 24 | 2 | `bento_current_kitchen_ids()` を kitchen の文脈でも答えるように、`CREATE OR REPLACE` で本文だけ替える（OID を保つ・`PUBLIC` から EXECUTE を外す）。`order_lines` の店の側の読み取りを明細の単位にする（`bento_order_line_is_for_kitchen`・`order_lines_kitchen_read` の USING を替える・§3-3）。発注元のテナントの文脈で受注の 9 表が同じ行を返すこと（店のテナントの文脈は `order_lines` だけ自店の明細に減る）と、kitchen の文脈で自分の店の受注だけが読め、同じ注文のほかの店の明細が 0 行であることの実 DB のテスト（atlas_app） | migration、実 DB のテスト | 21, 23 |
| 25 | 2 | 店の側の 6 表の `*_kitchen_isolation`、`publishedAt` のトリガ（`SELF` で `APPROVED` でない店は立てない） | migration、実 DB のテスト | 24 |
| 26 | 2 | カタログの判定関数 `bento_kitchen_is_listed`、`*_catalog_read` 4 本の書き直し | migration、実 DB のテスト | 25 |
| 27 | 2 | `kitchens_orderer_read` と `menu_items_orderer_read`。止めた店を取引のある発注元が読めることの実 DB のテスト | migration、実 DB のテスト | 18 |
| 28 | 2 | 参照の列のトリガ（`drop_off_points.defaultKitchenId`・`guest_qrs.kitchenId`・`order_lines.menuItemId`・`guest_order_lines.menuItemId` は「掲載中か、行のテナントの店か」。行のテナントは表ごとに親から出す〔§3-3 の表・GUC は使わない〕。`kitchen_orders.kitchenId` は「そのサイクルの注文から導かれる店か」）。今の行で外れる行が 0 件かを先に確かめる。締めの前に止めた店の注文の確定（締めの cron の焼き込み）が通ること、所有者の接続で自テナントの非公開の代理登録の店を拠点の既定にできることの実 DB のテスト | migration、実 DB のテスト | 26, 27 |
| 29 | 2 | `canUseKitchenForDropOff` と、`publishedAt` で見えるかを決める所（`bento.ts:2064`・`:541-543`・`internals.ts:1740-1742` ほか）を「掲載中か」に替える。自テナントの条件は `tenantId` だけ（段階 7 まで）。漏れを数える静的なテスト。27・28 と同じリリースに載せる | `apps/bento/kitchen-access.ts`、`bento.ts`、`internals.ts`、`bento-guest.ts`、テスト | 26, 27, 28 |
| 30 | 2 | 写真の公開配信を定義者権限の関数に（`SELF` の店の写真・新しい URL の形） | migration、`bento-menu-image.ts`、route | 26 |
| 31 | 3 | 弁当屋の土台: tRPC の instance、context（`authSub` → `kitchen_account_for_sub` → kitchen の文脈・スタブのヘッダ・レート制限）、`composeKitchenApp`、`/api/kitchen/trpc` の route handler | `server/kitchen/`、`frontend/src/app/api/kitchen/trpc/`、`frontend/src/server/` | 19, 23, 25 |
| 32 | 3 | 3 種類の procedure（公開・sub だけ・`kitchenProcedure`）、`kitchen_audit_logs` への監査、失敗のマーカーとアラート | `server/kitchen/trpc.ts`、`audit-alerting.ts` | 19, 25, 31 |
| 33 | 3 | トークンの分離の柵: backend の `lint:arch` の 2 ルール、静的なテスト、両向きの caller のテスト、弁当屋の router の網羅のテスト（店の id を入力に持つ procedure が 0 件を含む） | `.dependency-cruiser.cjs`、テスト | 32 |
| 34 | 3 | `kitchen_accounts` の PII: 暗号化して書く・読む手助け、`rekey.ts`・`verify-contract.ts` の対象に足す | `platform/crypto/`、`prisma/scripts/` | 19 |
| 35 | 3 | 弁当屋の `me`（ログイン・アカウント・店の状態） | router | 25, 32, 34 |
| 36 | 3 | `order.*`（受注・履歴・閲覧の監査）。router の手助けの関数を降ろす | 新しい router、`apps/bento/` | 24, 33 |
| 37 | 3 | `progress.*`（`apps/bento/shop-progress.ts` を `kitchen-progress.ts` に移して使う） | router、純関数 | 24, 33 |
| 38 | 3 | `menu.*`（品目・日替わり） | router | 25, 33 |
| 39 | 3 | `menu` の写真（店ごとの枠・`photoQuota` の既定・全体の上限・店の単位のレート制限） | `menu-image.ts`、`platform/ratelimit/policies.ts` | 30, 38 |
| 40 | 3 | `profile.*`（お店の情報・配達エリア・発注メールの宛先。公開はまだ） | router | 25, 33 |
| 41 | 4 | `delete-tenant.ts` が `ownerKind='SELF'` の店とその子の行を消さない。DTC のテストを合わせる | `delete-tenant.ts`、`delete-tenant-coverage.test.ts` | 18 |
| 42 | 4 | 移し替えのスクリプト（店ごとの一覧を入力・店の id で引く・店ごとに 1 tx・オーナーの条件〔claim 済み・有効・その店の有効な SupplierMember・`kitchen_accounts` がまだ無い〕・1 人を 2 店のオーナーにする行で止まる・使われている店は `APPROVED`・dry-run が使われ方の件数を出す・PII の写し・見分けていない店で止まる） | `prisma/scripts/` | 21, 34, 41 |
| 43 | 4 | 本番で一覧を確かめ、移し替えを流す（手順だけ・承認が要る。段階 6 までに増えた店は一覧に足して流し直す） | — | 42 |
| 44 | 5 | Atlas の画面を `src/app/(atlas)/` へ移す（URL は変えない・知らない URL の 404 の受け方を決める・場所を前提にした 5 つ〔`globals.form-row.test.ts:100`・`guest-routes.test.ts:9`・`bento/layout.test.tsx`・`verify-doc-claims.py:39-40`・`verify-doc-numbers.py:83`〕を直す） | `src/app/**`、テスト、`.claude/scripts/` | 14 |
| 45 | 5 | frontend の `lint:arch` に `no-kitchen-to-atlas`・`no-atlas-to-kitchen`（括弧は逃がして書く）。括弧の付いた fixture とテスト。backend の Router の型の取り違えを止める静的なテスト | `.dependency-cruiser.mjs`、`test/arch/fixtures/`、`src/arch/import-rules.test.ts` | 44 |
| 46 | 5 | `(kitchen)` の root layout、仮の token（ライトだけ）、基本の部品、弁当屋の Supabase のクライアント（別の `storageKey`）・セッション・tRPC のクライアント | `src/app/(kitchen)/`、`src/kitchen/` | 31, 45 |
| 47 | 5 | `/kitchen/login` と、ログインした後の行き先。アカウントの無い人には「準備中」の画面を出す（`/kitchen/start` は 56 で作るので、それまでは送らない。56 で `/kitchen/start` への振り分けに替える） | `src/kitchen/auth/`、`src/app/(kitchen)/kitchen/login/` | 35, 46 |
| 48 | 5 | Atlas の型を `bento.kitchen.*` の出力から導くように付け替える（`BentoKitchen` ほか・今は `shop.*` から導く `BentoSupplier`・`types.ts:7`） | `core/bento/types.ts` ほか | 12 |
| 49 | 5 | `/kitchen` のホーム・受注 | `src/kitchen/`、`src/app/(kitchen)/` | 36, 47 |
| 50 | 5 | `/kitchen` のその日の画面・届け先 | 同上 | 37, 49 |
| 51 | 5 | `/kitchen` のメニュー・日替わり・写真 | 同上 | 38, 39, 49 |
| 52 | 5 | `/kitchen` のお店の情報・配達エリア | 同上 | 40, 49 |
| 53 | 6 | 状態の遷移の純関数、`kitchen_submit`（当面は自動で `APPROVED`）・`kitchen_operator_set_status`（運営の GUC で照らす）、公開の柵（`profile.setPublished`） | `apps/bento/`、migration、router | 26, 40 |
| 54 | 6 | `onboarding.createAccount`（店の名前・発注メールの宛先・氏名・電話）と `account.*`（自分の情報・「お店を始める」〔最低限の純関数・`kitchen_submit`〕）。自動で認めたときに運営へ知らせるメール（PII を載せない・送れなくても止めない） | router、`platform/mail` | 32, 34, 53 |
| 55 | 6 | `signUp`（公開・メールだけ・3 段のレート制限・返事を先に返す・`createUser` で枝を分ける・作った sub を `kitchen_signups` に記録・作ったユーザーにだけリンク・メール 2 種を Resend で）。service_role の鍵の配線（Vercel の env は本番の操作・承認） | router、`platform/mail`、`policies.ts` | 19, 32、#1086 が本番に入っていること、§6 の既定 |
| 56 | 6 | `/kitchen/register`・`/kitchen/welcome`（ボタンを押して `verifyOtp`・パスワードを決める）・`/kitchen/start`（アカウントを作る）の画面。ログインした後の「準備中」（47）を `/kitchen/start` への振り分けに替える | frontend | 47, 54, 55 |
| 57 | 6 | 確認されない auth ユーザーを消す cron（`kitchen_signups` に記録した sub だけ・候補は `kitchen_signup_cleanup_candidates` で引く・Atlas の `users` にも `kitchen_accounts` にも無い・未確認でログイン 0 回・既定は dry-run・件数のアラート） | cron の route、`server/` | 55 |
| 58 | 6 | パスワードの再設定（`/kitchen/forgot`・返事を先に返す・Atlas と共用になることを画面に書く） | router、frontend | 55 |
| 59 | 6 | 運営の読み取り（`kitchens_operator_read`・`kitchen_accounts` の運営の GUC の分・`bento_current_operator_is_active()`）と、写真の枠の関数 `kitchen_operator_set_photo_quota`、`ops.kitchen.*`（一覧・中身・止める・再開・写真の枠・`operatorProcedure`・`PlatformAuditLog`）と、運営のスクリプト `kitchen-ops.ts`（caller で呼ぶ・`--production`）。runbook に止め方を書く | migration、`routers/ops.ts`（または `ops-kitchen.ts`）、`prisma/scripts/`、runbook | 19, 23, 34, 53 |
| 60 | 6 | お店の状態の画面（弁当屋の側・準備中・公開中・止めている） | `src/kitchen/` | 49, 54 |
| 61 | 6 | 古い開設を止める（runbook、`provision-tenant.ts` の `--apps bento`）。54・55・56 が本番で動いた後 | runbook、`provision-tenant.ts` | 43、54・55・56 が本番で動いたあと |
| 62 | 7 | 未移行 0 件の検査（一覧に無い店のテナントの店 0 件・`TENANT` のまま残る店のテナントの店 0 件・ほかのテナントが参照している `TENANT` の店 0 件〔件数を出す dry-run を持つ・§3-3〕）→ 発注元の画面から店モードを外し、`/bento/shop*` を転送する | `prisma/scripts/`、`console-mode.ts`、`BentoConsole.tsx`、`BentoNav.tsx`、`useBentoRole.ts`、`BentoDashboard.tsx` | 43、48〜52・53〜56・59・60・61 が本番で動いたあと |
| 63 | 7 | 発注元の `bento.kitchen.*`・`menuItem.*` を `TENANT` の店だけにし、カタログの判定から `TENANT` の店を外す。自テナントの条件を「`tenantId` が今のテナント、かつ（`ownerKind = 'TENANT'` か `status = 'APPROVED'`）」にする（§3-3）。seed を付け替える（6 本） | router、migration（関数）、`kitchen-access.ts`、`backend/prisma/scripts/` | 62 |
| 64 | 7 | nightly の E2E の BU-4 と巡回の経路を `/kitchen` に合わせる（弁当屋のログインの手順を足す） | `frontend/e2e/bento-uat.py`、`.github/workflows/ci.yml` | 62 |
| 65 | 8 | `SELF` の店とその子の 5 表の `tenantId` を null にする（データの migration・親から）→ `tenantId` を持つ `SELF` の店 0 件 → 「`SELF` は `tenantId` を持たない」の CHECK（別の migration）。null にする前に、「自テナントの注文か QR があり、`publishedAt` が null」の店を 0 件にする（公開してもらうか、店のテナントの注文を止める・§3-3・§4） | migration | 62〜64 が本番で動いたあと |
| 66 | 8 | `bento.shop.*`・`bento.kitchen.addMember` ほか・古い店の側のポリシーと関数を落とす。`procedures-snapshot` と knip を直す。続けて `SupplierMember` を落とし、店のテナントを後始末する（監査ログを残す形にしてから・本番のデータの削除・承認）。ラチェットの許可リストから `SupplierMember` の分を外す | router、migration、`procedures-snapshot.test.ts`、`delete-tenant.ts`、§5 の 3 のテスト | 65、48、§6 の「移すときに決めること」 |

- 本数は **66**（欠番は無い。番号は第 3 版で振り直した）。段階ごとに R1: 12 本・0: 2 本・R2: 3 本・1: 4 本・2: 9 本・3: 10 本・4: 3 本・5: 9 本・6: 9 本・7: 3 本・8: 2 本
- 第 2 版（52 本）からの差: 改名の 15 本を足した（3〜17・+15）。v2 の 4（6 表に `kitchenId`）を消した（−1）。v2 の 9〜11（kitchen の店の集合と、受注の 9 表のポリシー）を 24・25 の 2 本にした（−1）。運営の読み取りのポリシーは 59 に入れた（v2 の 48 を広げた）。v2 の 3（新しい 4 表）を 18（店の表の列）と 19（新しい 3 表）に分けた（+1）。合わせて 52 + 15 − 1 − 1 + 1 = 66
- 改名の Issue のうち 4〜10 は、`schema.prisma` の `@map` を足すので、1 wave に 1 件ずつ出す（`.claude/rules/prisma-migration.md` の「schema 変更 PR は 1 wave 1 件」）
- 66 は 1 本で 2 つの migration を出す（落とすのと、`SupplierMember` を落とすのは別の migration）。大きければ着手のときに 2 本に分ける
- 第 1 版の Issue から外したもの（v2 と同じ）: 認証の段で出店者の所属を引く、`auth.me` の出店者の一覧・Atlas のログインの行き先、メンバーの招待と claim の監査、仮の名寄せキー、共有のゾーン。理由は末尾の「前の版から外したもの」

---

## 6. 決めてほしいこと

**0 件**。事業の判断が要った最後の 1 件（弁当屋を確かめて公開を認めるのは誰か）は、2026-11-27 に user が決めた。第 3 版の 3 つ（kitchen・1 店 = 1 kitchen・全部書き換える）も、同じ日に user が決めた。

### ユーザーの決定から外した点（確かめてほしいこと・2 件）

第 3 版の 3 つの決定（§1-1 の 7〜9）と中身が違う判断が 2 つある。理由はあるが、ユーザーの決定と違うので、確定にせず確かめてもらう（第 3 版の点検 M10）。変えないなら、このままでよい。

| 決定 | この設計の判断 | 理由 | 変えるとき |
|---|---|---|---|
| 決定 2: v2 の事業者の列（`migrationKey` を含む）を店の表に移す | **(a) `migrationKey` は移さない** | v2 は一覧の 1 行から新しい事業者の行を作ったので、行を引く鍵が要った。第 3 版は店の行そのものを移す（`ownerKind` を替える）ので、店の id がそのまま鍵になる（§3-2・§4） | 移すなら、`kitchens.migrationKey`（null 可・@unique）を段階 1 で足す。移し替えのスクリプトは店の id で引くので、使う所は無い |
| 決定 3: supplier を全部 kitchen に書き換える | **(b) `SupplierMember`（`supplier_members`・`bento.supplierMember.*`）は改名しない** | 段階 8 で表ごと消す。`KitchenMember` にすると `kitchen_accounts` と取り違えやすい。96 か所・31 ファイルを、消す前に一度書き換えることになる（§3-10）。段階 8 はトライアルの後なので、supplier の語はそれまで残る | 改名するなら、R1 に Issue を 1 本足し（§5 の 4 の後）、R2 の M1 に表を 1 つ足す。名前は取り違えを避けて `KitchenLegacyMember` などにする |

### 既定で決めたこと（変えたいときだけ言ってもらう）

- **当面、確かめる人は置かない。弁当屋は「お店を始める」を押したら自動で認める**（user の判断・2026-11-27）。後で確かめる仕組みを入れるときに確かめるのは、営業＝運営の同じ人たち（運営のレルムで扱う・§3-6）。そのときに、自動で認めた期間の店をそのまま認めておくか確かめ直すかを決める
- 確かめない代わりに、運営が店を止められる（当面は運営のスクリプト）。新しい弁当屋が登録したら、運営に知らせが届く（§3-6）
- メールだけで注文を受ける店は残す。その店は、頼んだ会社だけの取引先にする（`ownerKind='TENANT'`・今の使い方が続く）
- 店・メニューなどの表は 1 つのまま。分けるのは、アカウントと持ち主（11-27 の決定のとおり）
- 1 店 = 1 kitchen。1 つのアカウントで持てる店は 1 店（表の形で決まる）。2 店以上を持つ弁当屋が出たら、そのとき会社の表を足す（§3-1）
- 名前は supplier を全部 kitchen に書き換える。例外は `SupplierMember`（段階 8 で消す・上の「決定から外した点」の (b)）・消す予定の `Shop…` の部品名・過去の記録（§3-10）
- 改名はコードを先に（R1・トライアルの前）、DB を後に（R2・前でも後でも）。おすすめは、R2 をトライアルの後に回すこと（§3-10）
- 弁当屋の画面は、まず `atlashub.jp/kitchen`。別のドメインは後から足せる
- カタログに出す・引っ込めるのは、店が自分で
- 店を止めたときは、締め切った注文は店に送り、新しい注文だけ止める
- オーナーの電話番号は預かる。SMS では確かめず、営業（＝運営）が後から電話をかける
- 登録のメールは Resend から送る（Supabase の文面はほかのサービスと共用のため）

### 移すときに、データを見てから決めること（ユーザーには聞かない）

- 空になった弁当屋の会社の登録: 注文もしている会社でなければ消す（操作の記録は残す）
- ログインする人が 2 人以上いる店: 段階 4 の一覧で数える。いれば、その店と話してオーナー 1 人に絞る
- 1 人が 2 店以上の担当になっている形: 段階 4 の一覧で数える。いれば、店ごとに別の人をオーナーにするか、会社の表を先に足すか（§3-1）をそのときに決める。会社の表を足すなら、その設計はユーザーに見せる
- 招待ロール `"SUPPLIER"` の保存済みの行: R1 の前に数える。0 件なら替えるだけ、あれば 3 手（§3-10）

### この設計書の外で決めること

- お金の受け方（Stripe Connect か、拓斗の口座で直接か）: お金の取り決めの話で決める。この設計は、口座の置き場所を店の単位にするだけで、どちらでも作り直しは無い
- 作り直し（段階 1 から先）を本番に入れ始める日: トライアルの後、ユーザーが「始めてよい」と言った日
- 前の版の「弁当屋が自分で登録できるようにするか」は、11-26 の合意で決まっている。`requirements.md:108` との食い違いは §5 の 1 で docs を直す

---

## 7. リスク

| リスク | 中身 | 手当て |
|---|---|---|
| 改名の途中で、古いコードと新しい名前がすれ違って落ちる | migration と Vercel のデプロイは並走する（`db-migrate.yml:22-23`）。表の名前を 1 本で替えると、古いコードが新しい名前の DB を、または新しいコードが古い名前の DB を引く時間ができる | コードを先に `@@map` で改名し（R1）、DB は M1（古い名前の view と写し合う列）→ M2（コードだけ）→ M3（片付け）の順にする。どの時点でも新旧の名前が DB にある（§3-10） |
| policy が古い関数を呼び続ける | policy は関数を OID で持つ。新しい名前で関数を作ると、11 本の policy は古い関数を呼び続け、M3 で view と古い列を落とした瞬間に、受注の 9 表の読み取りと進み具合・届けたの書き込みが全テナントで落ちる。所有者の接続のテストでは緑のまま | M1 で `ALTER FUNCTION … RENAME TO` → `CREATE OR REPLACE`（OID を保つ）。M3 に入る条件に、関数の本文と policy の式に古い名前 0 件と、atlas_app の実 DB のテスト（§3-10） |
| 改名の間に、ほかの PR の migration が古い名前を使う | M1 より前の日付の migration は CI では先に当たって緑、本番では M1 の後に当たり、view に `ADD COLUMN` して落ちる。`_prisma_migrations` に失敗が残り、後の migration も止まる | M1〜M3 の間は弁当の表の migration を凍結する。M1 の前に開いている PR を確かめる。ラチェットで M1 より後の日付の migration の古い名前を止める（§3-10・§4） |
| 監査の対象が改名の途中で消える | auditAction の target を替えて、入力の `<target>Id` を替えないと、監査の targetId が番兵の値になる（`setGuestCapacity`） | 2 つを同じ PR で替える（§3-10・§5 の 9）。targetId を caller 経由のテストで固める |
| 古い名前の view が RLS を素通りする | view は既定で所有者の権限で表を読む。所有者は RLS を素通りする（`20260804120000_rls_app_role/migration.sql:5-8`）。そのままだと、テナントの分離が改名の間だけ消える | view は `security_invoker = true` で作る。本番の PostgreSQL が 15 以上であることを M1 に入る条件にする（版は **未確認**）。public の view が全部 `security_invoker` であることを実 DB のテストで固める。`rls-coverage.db.test.ts` は view を見ない（`:117`）ので、テストを足す |
| view が Data API から触られる | 今は `public` が公開されていない。設定が変わると、`anon` の権限がある view は読める | view にも `anon`・`authenticated` から REVOKE。M1 の直前に `public` が公開されていないことを見る |
| 写し合う列の値がずれる | 改名しない 6 表で、古い列と新しい列の両方に違う値を書かれると、どちらが正か分からなくなる | トリガで写し、両方が違えば止める。埋めるのはトリガを付けた後。M3 の前に「両方の列が違う行 0 件」を確かめる |
| M1〜M3 の間の drift | `schema.prisma` に無い view と古い列が DB にある。手元で `prisma migrate dev` を流すと、DB の作り直しを促される | 意図した差として runbook と PR に書く。M1 の前と M3 の後に差が 0 を確かめる。M1〜M3 は数日の内に続けて出す |
| M3 の後に古いデプロイへ戻す | Vercel の instant rollback で M2 より前に戻すと、古いコードが消えた view と列を引いて落ちる | M3 を出したら、M2 より前へ戻さない（runbook）。戻すなら先に view を置き直す migration を出す |
| 改名の漏れと、機械の置き換えの取り違え | 4,470 か所・152 ファイルを書き換える。文字の置き換えが、意味の違う語（例: `SupplierMember` の中）まで替えうる。消す予定のコードと残すコードが混ざる | ラチェットの検査（§5 の 3）。逆の置き換えで差 0 を確かめる。`SupplierMember` と過去の記録は許可リストで守る。縦の切り口で PR を分ける |
| 改名をトライアルの直前に入れる | 1 週ほどしかない。注文・締め・発注メール・QR が壊れると、当日に気づく | R1 だけを前に出し、最後の PR はトライアルの 3 日前（案）まで。R2 は後に回してよい。`ci-local.sh --db`・nightly の E2E・目視（§3-10） |
| 開いたままの古いタブ | tRPC の名前と messageKey を替えたデプロイの後、古いタブが古い名前を呼ぶ | 夜に出す。再読み込みで直ると runbook に書く。Vercel の Skew Protection は **未確認** |
| 保存済みの招待ロール | `"SUPPLIER"` の行が残っていると、マニフェストを替えた後に受諾が BAD_REQUEST になる | 先に数える。あれば「両方を受ける → 替える → 外す」の 3 手（§3-10） |
| 監査ログの名前が新旧で混ざる | 改名の前の行は `targetType='Supplier'`・`bento.supplier.*`、後の行は `Kitchen`・`bento.kitchen.*` | 過去の行は書き換えない。今は `targetType` で引くコードが無い。後で読む画面を作るときは、対応表を 1 か所に置いて両方を同じ物として扱う |
| 1 人が 2 店以上の担当 | `authSub` が一意なので、1 人を 2 店のオーナーにできない | 段階 4 のスクリプトが止まる。店ごとに別のオーナーにするか、会社の表を先に足す（§3-1・§6） |
| 店の表を全開にできない | v2 の事業者の表は全開で読めたが、第 3 版の店の表はテナントの行を持つ。運営の一覧が 0 行になる、`me` が店を読めない | `me` は kitchen の文脈を張ってから読む。運営は `kitchens_operator_read`（`SELF` だけ・`platform_operators` を照らす）で読む（§3-3） |
| 受注の判定の関数が 2 つの文脈を答える | `bento_current_kitchen_ids()` はテナントの店と kitchen の店の両方を答える。2 つの GUC が同時に立つと、両方の店の受注が開く | setter が相手を空にする。弁当屋の側から tenant の setter を呼ばない静的なガード。同時に立てたときの動きを実 DB のテストで固める（§3-3） |
| トークンの取り違え | 弁当屋の context が `users` を引いたり、Atlas の router に弁当屋の procedure が載ったりすると、片方のトークンで相手に入れる | 入口・router・context・tRPC の instance を分ける。backend の `lint:arch` で互いの import を止める。静的なテストと両向きの caller のテスト（§3-4） |
| 漏れた招待コードで Atlas のアカウントを取られる | **今すでにある**。公開サインアップが開いているので、誰でも sub を持てる。`claimAccount` は identity とコードしか見ないので、漏れた開設のコードで OWNER_ADMIN になれる | Issue #1086 で手当てする（前提）。#1086 が本番に入るまで、弁当屋の段階 6（登録を開く）を始めない（§3-4・§4） |
| Data API から新しい表と関数に触られる | 今は `public` が公開されていないので触れない（2026-11-27 に確かめた）。ただしプロジェクトは共用で、公開スキーマの設定は変わりうる | 新しい 3 表は RLS を有効にして `atlas_app` にだけ開き、`anon`・`authenticated` から REVOKE。新しい関数は `PUBLIC` から EXECUTE を外す。段階 1 と R2 の直前に `public` が公開されていないことをもう一度見る（§3-3・§4） |
| 今ある RLS 無効の表と関数 | 今ある RLS 無効の 16 表（`users` など）と、今ある定義者権限の関数（`bento_*` の 8 本は `GRANT EXECUTE ... TO PUBLIC` を明示している）は、`public` が公開スキーマに入ると同じ形で開く | この設計の範囲外。別に扱う（`20260820120000_cron_heartbeat_rls/migration.sql:20-24` の注記）。R2 の M1 で改名する 7 本は権限を変えない。本文を替える `bento_current_kitchen_ids` だけは §5 の 24 で `PUBLIC` から外す（§3-3 の「EXECUTE の扱い」） |
| ほかのサービスとログインを共用している | `auth.users`・メールのテンプレート・リダイレクト URL・レート制限が、ほかの 5 つのサービスと共用（事実・2026-11-27）。公開サインアップを Atlas の都合で閉じられない。ほかのサービスの利用者は、そのパスワードで Atlas と弁当屋にログインできる（User もアカウントも無いので、何もできない） | テンプレートは使わず、リンクは管理の API で作って Resend で送る。レート制限はこちらで先に掛ける。片付けは自分で記録した sub だけ。共用のままにするかどうかは、この設計では扱わない（user の判断） |
| メールの有無が漏れる | 手元の GoTrue v2.199.0 では、公開の `/signup`・`/otp`・`/magiclink`・`/recover` が、本文か時間で登録済みかを出し分けた（例: `/signup` は新しいメール 85ms・既存 43〜53ms、`/recover` は 11ms と 35〜39ms）。anon key は公開で、プロジェクトは共用なので閉じられない | 約束は「Atlas と弁当屋の backend の経路では漏らさない」に限る。backend の返事は 1 つで、処理の前に返す。レート制限は IP・メール・全体の 3 段（§3-4）。GoTrue の公開の口からの漏れは、残るリスクとして受け入れる |
| 先回りの登録 | 他人のメールで先に登録しておき、その人が後で Atlas に招かれたときにぶつかる。または知っているパスワードで乗っ取る | パスワードはリンクを開いた人が決める。確認されない auth ユーザーは 7 日で消す |
| 片付けの cron がほかの人を消す | 印や時刻から推し量って消すと、運営が招いた人や、ほかのサービスの利用者を消しうる | 推測で消す cron は作らない。消すのは `kitchen_signups` に記録した sub で、Atlas にも弁当屋にも無く、未確認でログイン 0 回のものだけ。既定は dry-run、件数が多ければ止めてアラート（§3-4） |
| 招待のリンクが先に使われる | メールの安全の検査がリンクを先に開くと、1 回きりのリンクが本人の前に切れる | メールにはこちらの画面のリンクだけを載せ、ボタンを押したときに `verifyOtp` を呼ぶ（§3-4） |
| 確かめずに公開した店が、実在しないか届けない | 当面は自動で認めるので、実在しない店や届ける気の無い店もカタログに出る。注文する会社の管理者がその店を拠点や QR に選ぶと、注文が入る。**現場向けの QR の注文は先払い**で、拓斗の Stripe のアカウントで直接受ける（`docs/app-bento.md:509`・Connect を使わない・2026-10-28。決済は `STRIPE_TENANT_ID` の 1 社に固定・`bento-guest-access.ts:46`）。店が届けなければ、食べる人は払ったのに昼食が無い。返金（F-71・配達できなかった日の一括返金は発注確定の後に限る・`app-bento.md:556`）とチャージバックは、拓斗のアカウントに入り、拓斗が負う。会社の注文は月の集計で後から払う（F-57・単価は店の公開価格・`app-bento.md:66`）ので、先払いの損は出ないが、届かなければ同じく昼食が無い。個別の契約単価（#771・木田屋商店は見本 550 のまま）はこのリスクを変えない | 店を選ぶのは注文する会社の管理者で、カタログに出ただけでは注文は入らない。新しい弁当屋が登録したら運営に知らせ、営業が電話をかける（§3-6）。疑わしい店は運営がスクリプトで止める（新しい注文が止まる・§6 の既定）。届かなかった日は今の一括返金で返す。確かめる仕組みは後から差し込める（§3-7）。最初の注文の前に営業が電話で確かめる運用を runbook に書く |
| 店が自分で再開する・状態を偽る | 状態を変える関数が、誰が動かしたかを引数で信じると偽れる。運営が止めた店が自分で再開できる。INSERT で `APPROVED` の店を作れる | 関数を「お店を始める」と「運営が止める・再開」の 2 本に分け、actor は GUC で照らす（運営の分は `platform_operators` を見る）。INSERT と UPDATE は invoker のトリガで、アプリのロールからの状態の列を止める（§3-2・§3-7） |
| 止めた店がカタログに残る | `publishedAt` で見えるかを決める所が残ると、取引のある発注元には止めた店が出続ける | その所を全部「掲載中か」に替え、漏れを静的なテストで数える（§3-3・§5 の 29） |
| 参照の列で非公開の店を読む | 発注元が非公開の店の id を自分の行に書けば、取引のある店として読める | 参照の列に BEFORE のトリガを付け、書くときに掲載中かを DB で確かめる。`kitchen_orders` だけは「そのサイクルの注文から導かれる店か」で見る（止めた店の日の締めを落とさないため・§3-3・§5 の 28） |
| sub と店を結ぶ行を書き換えられる | `kitchen_accounts` を `atlas_app` に全開にすると、バグ 1 つで `authSub` か `kitchenId` を書き換えて他の店に入れる。テナントの無い Atlas の経路からも全行が読める | 全開にしない。引き当ては定義者権限の関数 1 本、RLS は kitchen の文脈と運営の GUC だけ、`authSub`・`kitchenId` の変更はトリガで止める（§3-3） |
| 同じ注文のほかの店の明細が読める | `order_lines` の店の側の読み取りが注文の単位なので、同じ注文に入った競合の店の品名・単価・数量が RLS で開く。今はアプリ層の `linesForShop` だけで絞っている | 店の側の読み取りを明細の単位にする（`bento_order_line_is_for_kitchen`・§3-3・§5 の 24） |
| 移した店の注文が止まる | `APPROVED` でない形で移した店に、店のテナント自身の注文と QR が入らなくなる（段階 7 から） | 段階 4〜7 の自テナントの条件は `tenantId` だけ。段階 7 からは「`TENANT` か `APPROVED`」（非公開の `APPROVED` の店も通る）。使われている店は `APPROVED`（`MIGRATED`）で移し、それ以外は `DRAFT` にする（店が「お店を始める」で出せる）。dry-run が使われ方の件数と、非公開で自分で注文している店を出す（§4）。段階 8 の前に、非公開で自分で注文している店を 0 件にする |
| パスワードが共有になる | 同じメールの人は、弁当屋で変えると Atlas も変わる。片方で止めても、もう片方には入れる | 承知の上（11-27 の 4）。画面に書く。auth ユーザーを消すのは運営が両方を確かめてから |
| 管理の鍵（service_role）が増える | Supabase の管理の鍵は、すべての auth ユーザーを作り・消せる。漏れると大きい | サーバーの env だけに置く（ブラウザに載せない・`supabaseClient.ts:7-8` の決まり）。使うファイルを静的なテストで固定する。Vercel の env の変更は承認を得る |
| 公開の口がこちらの登録を邪魔する | こちらが作った未確認のユーザーに、誰かが公開の `/signup` を呼ぶと、こちらの登録のリンクが切れ、Supabase のテンプレートのメールが本人に届く（手元の GoTrue で確かめた） | 塞げない。本人は `/kitchen/forgot` から決め直せるよう、`email_exists` のときのメールの文面で案内する（§3-4） |
| 誰もパスワードを決めないまま確認済みになる | invite のトークンで verify すると、`encrypted_password` に bcrypt の値が入る（手元の GoTrue）。本人がパスワードを決めずに離れると、知らないパスワードのまま確認済みになり、片付けの cron の対象からも外れる | `verifyOtp` の直後に同じ画面で `updateUser({ password })` を済ませる。離れた人は `/kitchen/forgot` から決め直す |
| 文脈を立てる前に読めない | 新しい表に RLS を張ると、認証・`me`・登録・運営の経路が本番だけ 0 行になる。所有者の接続ではテストが緑のまま | 認証の引き当てと登録の記録は定義者権限の関数で通す（`kitchen_account_for_sub`・`kitchen_signups` の 3 本）。`kitchen_accounts` は kitchen の文脈と運営の GUC だけに開く。店の表は文脈を張ってから読む。運営は専用のポリシー。実 DB のテストは atlas_app で（§3-3） |
| 子の行の tenantId のずれ | 子の行の tenantId と親の店の tenantId がずれると、テナントの側から他の店に品目を差し込める | 子は親から tenantId を写すトリガ。kitchen の側は、持ち主の列と店の参照が同じ列なので、ずれようがない（§3-2） |
| 準備中の店がカタログに出る | `publishedAt` を書く経路が 1 つでも抜けると、「お店を始める」の前（`DRAFT`）や止めた店が出る | カタログは DB の関数で `APPROVED` を見る。`publishedAt` のトリガ。状態の列はアプリから書けない |
| 止めた店への発注が落ちる | 止めると発注元から店が読めず、締めの後の発注メールや月の注文書が黙って落ちる | 取引のある店と品目を読むポリシー。止めるのは状態だけ。新しい注文は掲載中かで止める（§3-3） |
| 運営の権限が広い | 店を止めるのは `PlatformOperator`（全テナントを横断できる・`trpc.ts:257-281`）。営業＝運営の同じ人たちなので、別のレルムは作らない（user の判断）。その分、営業の担当にも工事の 50 社の開設や entitlement の鍵が渡る | 当面は画面を作らずスクリプトで呼ぶので、使う人は限られる。`PlatformAuditLog` に残す。後で営業の人が増え、運営と分ける必要が出たら、そのときに別のレルムを考える |
| 写真で DB を埋められる | 店を量産するたびに 500MB の枠が増える。自動で認めるので「認める前は小さい枠」が効かない | 店ごとの枠。自動で認めた店は小さい枠（案: 50 枚）で、運営が上げる。全体の上限、レート制限（§3-7） |
| 移すと入れなくなる人が出る | オーナー以外のログイン担当は、段階 7 で店の画面に入れなくなる | 段階 4 の一覧で数える。§6 の「移すときに決めること」で決める |
| 代理登録の店を取り違える | 画面の推定で見分けると、チャネル前の発注元を弁当屋として移し、本人が同意していない店を公開できる | 運営が確かめた一覧で移す。状態も一覧どおり（§4） |
| migration が本番で止まる | 「`SELF` は `tenantId` を持たない」の CHECK を早く付ける、NOT NULL を外す前にテナントの無い店を作る | NOT NULL は段階 1 で外す。その CHECK は段階 8 の別の migration（§4） |
| 移した後に作った店が取り残される | 古い開設で作った店が、段階 7 で扱えなくなる | 段階 6 が本番で動いたら古い開設を止める。スクリプトは何度流してもよい。段階 7 の前に未移行 0 件を検査 |
| PII が鍵の付け替えで読めなくなる | `rekey.ts` が `users` しか見ないと、鍵を替えたときに `kitchen_accounts` が復号できなくなる | 段階 3 で `rekey.ts`・`verify-contract.ts` の対象に足す（§5 の 34） |
| 監査の抜け | 店のテナントを消すと監査ログも消える（`delete-tenant.ts:283`）。弁当屋の受注の閲覧を書き忘れる | 後始末の前に監査ログを残す形にする。弁当屋の router の網羅のテストで `auditAction` の宣言を固定する |
| Atlas の画面を動かすと当たる | `(atlas)` へ移す PR は `src/app/` のほぼ全部を動かす。ほかの PR と当たる | 開いている PR が少ない時に単独で出す。中身は変えない。nightly の E2E と巡回で URL を確かめる。改名の PR（R1）とは同じ wave に出さない |
| 部品を作り直す量 | 弁当屋の画面は Atlas の部品を使わないので、受注・メニュー・その日の画面を作り直す | 段階 5 で画面ごとに Issue を分ける。古い `/bento/shop` を段階 7 まで残すので、急がなくてよい |
| seed と E2E が一斉に赤になる | 店を本物の procedure で作る seed と、BU-4 の E2E が段階 7・8 で壊れる | 段階 7 の Issue に入れる（§5 の 63・64） |
| トライアル中の店のデータ | トライアルの店がどちらの形かは **未確認** | 段階 0 は何もしない。段階 4 の一覧で確かめる |
| 写真の URL が変わる | 配信の URL がテナント ID を含んでいる | `SELF` の店の写真は新しい形。古い形は消さない（代理登録の店の写真が使う） |
| drift と GRANT | 部分索引が schema に無い。新しい表と view には GRANT が要る | migration の前に drift check。GRANT にロールの存在ガード |
| 文書どうしの食い違い | セルフサインアップ（`requirements.md:108`）、Connect（`app-bento.md:502,509`）、代理登録の店（`app-bento.md:170` と runbook `:153-154`）、サービス名（「ひるたす」と「昼タス」）、業務メールの決まり（`tech-stack.md:93`）、supplier の名前（docs 9 ファイル） | §5 の 1 と 14 で直す |
| 完全に分けたいとき | パスワードの共有や、auth ユーザーの消し方の気づかいをやめたい | 代わりの案: ログイン用の Supabase のプロジェクトを弁当屋で別にする（DB は 1 つのまま。弁当屋の context は別の発行元の検証器を使う）。§3-4 の「sub を引く表で分ける」はそのまま使える |

---

### 未確認のまま残っていること

- 本番にある店のテナントの数、代理登録の店があるか、トライアルの店がどちらの形か
- 1 つの店のテナントが店を 2 つ以上持つか。店ごとのログイン担当の人数。店のテナントの OWNER_ADMIN に誰が入っているか。その人が claim 済みか。1 人が 2 店以上の担当か
- チャネルが 0 件で代理登録の店を持つ発注元が本番にあるか
- 本番の PostgreSQL の版（`security_invoker` は 15 から）
- Prisma が 1 本の migration を 1 つの tx で流すか
- 自動で更新できる view を通した `INSERT … ON CONFLICT`（seed の `upsert`）と `SELECT … FOR NO KEY UPDATE`（`shop-progress.ts:200`）が、そのまま通るか
- 本番の `anchor_participants.role`・`anchor_invitations.role` に `"SUPPLIER"` の行があるか
- 本番の監査ログに `targetType='Supplier'` などの行がどれだけあるか
- Vercel の Skew Protection が有効か
- トライアルの始まる日（2026-12 の初めとだけ分かっている）
- M3 までに ws-server が本番に出るか（今は出ていない・`docs/status.md:77`）
- `/kitchen/welcome` の画面が、先読み（Next.js の Link の prefetch やブラウザの先読み）で GoTrue に何も送らない作りになっているかは、画面の Issue で確かめる
- `/kitchen/welcome` で `hashed_token` から `verifyOtp` を呼ぶ形が、弁当屋の Supabase のクライアントでそのまま動くか
- 知らない URL の 404 を、`[...rest]` の route で描けるか（`global-not-found` は Next 15.5.20 では experimental）
- ほかの 5 つのサービスが、公開サインアップと Auth の設定に何を頼っているか
- Supabase の送信の設定（SMTP）がどうなっているか（共用なので、こちらでは使わない前提にした）

2026-11-27 に本番で確かめて、未確認から外したもの: 公開サインアップ（開いている）、匿名のサインイン（無効）、メールと電話の自動確認（どちらも無効）、Data API の公開スキーマ（`public` は入っていない）、GoTrue の版（v2.199.0）

2026-11-27 に手元の GoTrue v2.199.0 で確かめて、未確認から外したもの: `admin.createUser` の `email_exists`（確認済み・invite だけの未確認・大文字のどれも同じ 422）、`generateLink` が未確認の既存と確認済みの既存に返すもの、`disable_signup=true` でも admin の口が動くこと、公開の `/signup`・`/otp`・`/magiclink`・`/recover` の出し分け、偽の user の `identities` が空、access token の claims、`/verify` のリンクが 1 回きりで GET で消えること

2026-11-27 に `git grep` で確かめて、未確認から外したもの: `suppliers` に入るのは弁当屋だけ（§2-10）、改名の対象の件数（§3-10）、supplier の表にトリガが無いこと、関数の本文が文字で持たれていること（`LANGUAGE sql`）、`targetType` で監査ログを引くコードが無いこと、E2E に supplier の語が無いこと

- `(atlas)` へ移したときに黙って狭まる走査が、文字列を組み立てる形などで、ほかに残っていないか
- dependency-cruiser が `globals.css` の import を依存として拾うか
- 写真の URL がメールなどに残っているか
- 移したあと、店のテナントが注文する側も兼ねているか
- 移し替えのスクリプトをどの接続（ロール）で流すか
- 部分索引を `db:drift-check` がどう扱うか

---

## 点検の指摘の扱い

S は `critique-security.md`、F は `critique-feasibility.md` の番号。点検は第 1 版の下書きに対するもの。第 2 版で扱いが変わったものは「第 2 版」の列に書いた。

| 指摘 | 中身 | 第 1 版の扱い | 第 2 版 |
|---|---|---|---|
| S1 | 自分で登録した人の未確認の番号で、後の招待を乗っ取れる | 反映（仮の名寄せキー） | **前提が消えた**。弁当屋の番号は `kitchen_accounts` にだけ入り、`users.phoneIdx` に入らない。弁当屋の側は `users` を書かない（§3-1・§3-4 の柵） |
| S2 | 出店者の表の RLS が、文脈を立てる前の経路をふさぐ | 反映（対象外の 3 表） | 文脈なしで読む表は `kitchens`・`kitchen_accounts`・`kitchen_reviewers` に替わった。第 2 版の点検 H3 を受けて、対象外にせず RLS を有効にし `atlas_app` にだけ全行を開く形にした（§3-3） |
| S3 | 持ち主の列どうしの整合を DB が守っていない | 反映（親から写すトリガ） | 変わらず（§3-2） |
| S4 | 確認前の店の公開をアプリ層だけで止めている | 反映（判定関数・トリガ・列の権限） | 変わらず（§3-3・§3-7） |
| S5 | 公開を外すと、発注元が取引中の店を読めなくなる | 反映 | 変わらず（§3-3） |
| S6 | 画面の推定で店のテナントを見分け、一律 APPROVED にする | 一部反映（運営の一覧・1 行ずつ状態） | 一覧を店ごとの行にした（オーナー 1 人で担当の違う店を分けるため・§4） |
| S7 | 移すと読める範囲が広がる | 反映（STAFF と店の割り当て・OWNER は全店の担当） | スタッフが無くなったので、オーナーの条件だけで守る。担当が違えば出店者を分ける（§4） |
| S8 | 排他の CHECK が段階 7 の migration で落ちる | 一部反映 | 変わらず（§4） |
| S9 | 確認を運営オペレーターに載せると権限が広すぎる | 一部反映（別のレルム・`kitchen_audit_logs`） | **逆にした**（2026-11-27 の user の判断）。確かめる人を置かず、止める・見るのは運営のレルム（`ops.kitchen.*`）で扱う。営業＝運営の同じ人たちなので、別のレルムを作る理由が無い。権限が広いことは §7 に残した |
| S10 | 「運営に連絡」の返事で番号の有無が漏れる | 反映 | 番号は登録で受けない。代わりに **メールの有無** を漏らさない形にした（backend の経路では返事を 1 つにして先に返す・Supabase の公開サインアップは開いているので、Supabase を直接叩く分は塞げない・§3-4） |
| S11 | 写真の配信で出店者の文脈を丸ごと張る | 一部反映 | 変わらず（§3-3） |
| S12 | 両方のヘッダが来たときの扱いが決まっていない | 反映（400） | **構造で消えた**。入口が別で、弁当屋にはヘッダが無い。setter が相手を空にする保険は残した（§3-3） |
| F1 | 排他の CHECK を段階 7 で付けると落ちる | 反映 | 変わらず |
| F2 | NOT NULL を外す前に、テナントの無い店を作る | 反映 | 変わらず。型の波及を独立した Issue にした（§5 の 5） |
| F3 | メンバーの照合が RLS に阻まれる | 反映（`resolve-user.ts` で所属を引く） | Atlas の `resolve-user.ts` は触らない。弁当屋の context が `kitchen_accounts`（対象外）を引く |
| F4 | 静的なガードとの衝突、文脈が二重に立つ経路 | 一部反映（claim の監査を同じ tx で切り替え） | ガードの書き直しは残した。claim で弁当屋の監査を書く経路は無くなった |
| F5 | テナントのレルムの検査で `kitchen.*` が全部赤になる。登録を 1(c) で正当化できない | 反映（第 3 のレルム・登録を 2 つ） | 弁当屋の router は `appRouter` に載らないので、Atlas の検査は変わらない（運営の `ops.kitchen.*` は今の「`ops.*` は `operatorProcedure` 必須」に当てはまる）。弁当屋の router に別の網羅の検査を作る（§3-6） |
| F6 | frontend の境界の検査が縛るように働かない。部品と型を共有している | 一部反映（ゾーンと共有の部品） | **作り直した**。部品は共有しない。root layout を分け、`no-kitchen-to-atlas`・`no-atlas-to-kitchen` で止める（§3-5）。型の付け替えは Atlas の側の分だけ残した（§5 の 35） |
| F7 | 移し替えが 1 回きりで、後から作った店が取り残される | 反映 | 変わらず（§4） |
| F8 | 止めた店の進行中の受注が黙って落ちる | 反映 | 変わらず（§3-3） |
| F9 | 写真で共有の DB を埋められる | 反映 | 変わらず（§3-7） |
| F10 | 担当者の読める範囲が出店者全体に広がる | 反映（店ごとの所属） | S7 と同じ。オーナーの条件と、出店者を分ける形で守る |
| F11 | Issue の抜けと大きすぎる Issue | 反映 | §5 で数え直した。足した Issue は §5 の末尾 |
| F12 | 段階 1 に入る条件が無い。RLS の棚卸しに `supplier_members` が無い。WITH CHECK が相手の持ち主の列を縛らない | 反映 | 変わらず |

### 第 2 版の点検（2026-11-27）

点検は第 2 版の初めの書き方に対するもの。H は HIGH、M は MEDIUM、L は LOW。「確かめた根拠」はこちらで開いて確かめたもの。

| 指摘 | 中身 | 確かめた根拠 | 扱い | 反映先・理由 |
|---|---|---|---|---|
| H1 | 誰でも sub を持てるようになり、漏れた招待コードで Atlas のアカウントを取れる | `auth.ts:167-214`（identity とコードだけ）、`ops.ts:140,152`（開設のコードは OWNER_ADMIN）、pending User はメールを持たない（`member.ts:350-370`・`ops.ts:125-145`）、`jwt.ts` は sub しか返さない。本番は `disable_signup: false`（2026-11-27） | 前提を直し、手当ては #1086 へ | §3-4。誰でも sub を持てるのは**今すでにそう**で、弁当屋の登録が開ける穴ではない。手当ては user が立てた Issue #1086（招待のときにログインのメールを受け取って pending User に書き、claim で JWT の `email` と照らす）に任せ、この設計では前提として参照する。#1086 が本番に入っていることを段階 6 に入る条件にした（§4）。この設計の Issue には数えない（§5 の 43 は欠番）。点検の案「印付きの sub からの claim を止める」は採らない。公開サインアップで作った sub には印が付かず、守れないため。Anonymous sign-ins は本番で無効と確かめたので、段階 1 の条件には「無効なままか」を見るだけ残した |
| H2 | 未確認の既存の auth ユーザーのメールで登録すると、取り違え・相手の招待の失効・誤った削除が起きうる | `lib/types.d.ts:770-776`（`generateLink` の `data` は `raw_user_meta_data`）。本番の `auth.users` はほかの 5 つのサービスと共用（2026-11-27） | 一部反映 | §3-4。`createUser` で先に枝を分け、作ったユーザーにだけリンクを作る。点検の案の「印・時刻・`invited_at` で見分けて消す cron」は採らない。`auth.users` にほかのサービスの利用者もいて、推測で消すと消し違えるため。消すのは `kitchen_signups` に記録した sub で、Atlas にも弁当屋にも無く、未確認でログイン 0 回のものだけ（dry-run が既定）。点検の挙げた `GoTrueAdminApi.d.ts:139-147` は `generateLink` の説明の所で、`data` の行き先は型の側に書いてあった。2026-11-27 に手元の GoTrue v2.199.0 で、`createUser` が既存（確認済み・invite だけの未確認・大文字）にどれも 422 `email_exists` を返し、`generateLink` を未確認の既存に呼ぶと前のリンクが `otp_expired` になると確かめた。だから「先に createUser で枝を分け、作ったユーザーにだけ generateLink を呼ぶ」は成り立つ |
| H3 | RLS を張らない新しい表と定義者権限の関数が、Data API から触れるおそれ | `20260820120000_cron_heartbeat_rls/migration.sql:20-24`、今の migration に `REVOKE EXECUTE` が無いこと（`rg REVOKE backend/prisma/migrations`）。本番の Data API の公開スキーマに `public` は無く、55 表とも `PGRST205`（2026-11-27） | 反映（前提を直した） | 今は触れない。それでも、共用のプロジェクトで設定が変わっても漏れないよう、守りは残した（その後に確かめる人の表を外したので、今は 3 表は RLS を有効にして `atlas_app` にだけ全行・4 表とも `anon`・`authenticated` から REVOKE・新しい関数は `PUBLIC` から EXECUTE を外す）。段階 1 の条件は「`public` が公開スキーマに入っていないことを確かめる」に直した。今ある 16 表は §7 に 1 行 |
| M1 | `kitchen_review_transition` が actorKind・actorId を信じる。INSERT で状態を作れる | 第 2 版の §3-7 の書き方そのもの | 反映 | §3-7。申請（`kitchen_submit_for_review`）と判定（`kitchen_review_decide`）の 2 本に分け、actor は GUC で照らす。INSERT のトリガで `DRAFT` を強いる。その後、確かめる人を置かないことになり、2 本は `kitchen_submit`（当面は自動で認める）と `kitchen_operator_set_status`（運営の GUC で照らす）に替えた |
| M2 | 止めた店が、取引のある発注元のカタログ・メニューに残る | `rg -n publishedAt backend/src`: `bento.ts:2064`・`:541-543`、`internals.ts:1740-1742`・`:624`、`bento.ts:2545`、`bento-guest.ts:188` | 反映 | §3-3。見えるかを決める所を全部「掲載中か」に替え、漏れを静的なテストで数える。§5 の 15 に入れた |
| M3 | 参照の列を発注元が自分で書けば、非公開の店が読める | `schema.prisma` の `DropOffPoint.defaultSupplierId`・`OrderLine.menuItemId` ほか。今のテナントの WITH CHECK は tenantId だけ | 反映 | §3-3。参照の列に BEFORE のトリガ（§5 の 14）。「読める条件を確定の処理の行に絞る」案は採らない。品目は確定の前に注文の明細から引くので、確定が止まる |
| M4 | 登録済みかの漏れが残る（時間の差・Supabase の API を直接叩く） | 手元の GoTrue v2.199.0（2026-11-27）: 公開の `/signup`・`/otp`・`/magiclink`・`/recover` が本文か時間で出し分けた | 反映 | §3-4。返事を先に返し、処理は後へ回す。約束は「Atlas と弁当屋の backend の経路では漏らさない。GoTrue の公開の口からは分かる」に弱め、§7 のリスクに残した |
| M5 | 段階 4 で `PENDING_REVIEW` で移すと、今の注文・QR が止まる | `supplier-access.ts:41-45`、`bento-guest.ts:186-192` | 反映 | §3-3・§4。段階 2〜7 の自テナントの条件は `tenantId` だけにし、`kitchenId IS NULL` は段階 7（§5 の 53）で足す。使われている店は `APPROVED` で移す。dry-run が使われ方の件数を出す。「承認の画面を先に出す」案は採らない。段階 6 の大半が要り、段階 4 が遅れるため。その後、確かめる人を置かないので、使われていない店は `PENDING_REVIEW` ではなく `DRAFT` で移すことにした |
| M6 | 移し替えが冪等でない | 第 2 版の §4 の書き方 | 反映 | §3-2・§4。`kitchens.migrationKey` @unique、出店者ごとに 1 tx、既に `kitchen_accounts` がある sub で止める、オーナーの条件に `removedAt IS NULL` |
| M7 | `kitchenReview.get` が受注の 9 表まで開く。一覧の閲覧の監査が本番で RLS に落ちる | 第 2 版の §3-3 の書き方。`kitchen_audit_logs` のポリシーは出店者の GUC を見る | 反映 | §3-3・§3-6。確かめる人の専用の GUC と、4 表の読むだけのポリシー。監査は定義者権限の関数 `kitchen_audit_write`（§5 の 17）。その後、確かめる人を置かないので、専用の GUC・読むだけのポリシー・`kitchen_audit_write` はどれも作らないことになった（「前の版から外したもの」）。後で確かめる仕組みを入れるときも、受注の 9 表は開かない、という結論は残す |
| M8 | 依存の矛盾（`me`、NOT NULL と型の波及、切り替えの依存） | 第 2 版の §5 の表 | 反映 | §5。`me` を段階 3（§5 の 22）へ移した。NOT NULL と型の波及を 1 本（§5 の 5）にした。切り替え（§5 の 52）の依存に 40・48〜50 を足した |
| M9 | `(atlas)` へ移すと、場所を起点にした走査が黙って狭まる | `globals.form-row.test.ts:100`、`verify-doc-claims.py:39-40`。同じ形を `rg --hidden` で探し、`guest-routes.test.ts:9`・`bento/layout.test.tsx`・`verify-doc-numbers.py:83` も見つけた | 反映 | §3-5、§5 の 31 |
| L1 | `global-not-found` は Next 15.5.20 では experimental | `next/dist/server/config-shared.js:216`（`globalNotFound: false`） | 反映 | §3-5。`[...rest]` の route で受ける案をおすすめにした |
| L2 | dependency-cruiser の path は正規表現なので、括弧を逃がす | `.dependency-cruiser.mjs` の path はどれも正規表現の文字列 | 反映 | §3-5。fixture にも括弧の付いたディレクトリを置く（§5 の 32） |
| L3 | 招待のリンクは 1 回きりで、メールの安全の検査が先に開くと使えない | `lib/types.d.ts:789-800`（`generateLink` は `hashed_token` も返す） | 反映 | §3-4。こちらの画面のリンクにし、ボタンを押したときに `verifyOtp` を呼ぶ。手元の GoTrue で、`GET /verify` が 1 回きりで GET で消え、`HEAD` は 405 で消えないと確かめた。ページを開いただけでは GoTrue に何も送らない作りにする、と足した |

反映しなかった点: H1 の「印のある sub の claim を止める」（印の付かない sub で抜けられる）、H2 の「印と時刻で見分けて消す cron」（ほかのサービスの人を消しうる）、M3 の「読める条件を確定の処理の行に絞る」、M5 の「承認の画面を先に出す」（理由は上の表）。

### 2026-11-27 の user の判断（確かめる人を置かない）

点検ではなく user の判断で直したもの。

| 判断 | 反映先 |
|---|---|
| 当面、確かめる人は置かない。登録したらそのまま公開できる | §1-1 の 2026-11-27 の 6、§3-7（`kitchen_submit` が自動で `APPROVED`）、§6 の既定 |
| 確かめる仕組みは後から入れられる形にする | §3-7（状態の列と 5 つの値を最初から持つ・`approvedVia`・関数 1 本の差し替えで `PENDING_REVIEW` に）、§3-6「後で確かめる仕組みを入れるとき」 |
| 営業＝運営。後で確かめるのもこの人たち | §3-6（運営のレルム `ops.kitchen.*` を使う・別のレルムは作らない） |
| 確かめない代わりの守り | §3-6（運営が止める〔当面はスクリプト〕・登録したら運営に知らせる）、§3-7（自動で認めた出店者は写真の枠を小さく）、§7（実在しない店が先払いの注文を受けるリスク） |


2026-11-27 に本番の Supabase を読むだけで確かめた事実（coordinator から受け取った）で、H1・H2・H3 の前提を直した。§3-4「Supabase のプロジェクトは、ほかのサービスと共用である」にまとめた。

### 第 3 版で扱いが変わった指摘

上の 2 つの表は、第 1 版と第 2 版の名前（出店者・`suppliers`・§5 の古い番号）で書いた記録として残す。第 3 版で中身が変わったものだけを下に書く。

| 指摘 | 第 3 版 |
|---|---|
| S2・F3（文脈を立てる前の経路） | 文脈なしで全開に読む表は `kitchen_accounts`・`kitchen_signups` の 2 つになった。その後、第 3 版の点検 H3 で全開をやめ、定義者権限の関数で通す形にした。店の表（`kitchens`）はテナントの行を持つので全開にしない。`me` は kitchen の文脈を張ってから読み、運営は `kitchens_operator_read` で読む（§3-3） |
| S3（持ち主の列どうしの整合） | kitchen の側の持ち主は、店を指す FK（`kitchenId`）そのものになった。写すのは子の `tenantId` だけ。持ち主と状態の列は invoker のトリガで守る（§3-2） |
| S4（確認前の店の公開） | 列ごとの UPDATE の権限をやめ、invoker のトリガにした。店の表は工事会社の側のコードも書くため（§3-2・§3-7） |
| S6・S7・F10（移すと読める範囲が広がる） | 1 店 = 1 kitchen なので、オーナーはその店の担当だった人に限られ、読める範囲は今と同じになった。v2 の「担当が違えば出店者を分ける」は要らない（§4） |
| M6（移し替えの冪等） | `migrationKey` は要らなくなった。店の id がそのまま鍵になる。冪等は「`SELF` で、同じ sub のアカウントがあれば何もしない」で守る（§4） |
| M7（確かめる人が受注の 9 表を開く） | 受注の 9 表には、kitchen の文脈のための新しいポリシーも足さない。関数 1 本を作り直して両方の文脈に答えさせる（§3-3） |

### 第 3 版の点検（2026-11-27）

点検は第 3 版の初めの書き方に対するもの。C は CRITICAL、H は HIGH、M は MEDIUM、L は LOW。番号は点検の並びの順。「確かめた根拠」は、こちらで main `76d31a94` を開いて確かめたもの。同じ中身の指摘（C1・H2・H5、M4・M9）は、まとめて 1 つの直しにした。

| 指摘 | 中身 | 確かめた根拠 | 扱い | 反映先・理由 |
|---|---|---|---|---|
| C1 | M1 で関数を新しい名前で作ると、11 本の policy が古い関数を指したまま。M3 で view と古い列を落とすと、受注の 9 表の読み取りと進み具合・届けたの書き込みが全テナントで落ちる | 関数は `LANGUAGE sql`・`SECURITY DEFINER` で本文が文字（`20260810120000_rls_bento_shop_read/migration.sql:16-84`）。policy が関数を呼ぶ（同 `:93-111`、`20261030120000:72-81`、`20261124120000:113-130,146-155`、`20261125120000:35-39`）。数えて 11 本 | 直した | §3-10 の表と「本番に安全に出す順番」の事実、M1 の (d)（`ALTER FUNCTION … RENAME TO` → `CREATE OR REPLACE`・入れ子の呼び出しも替える）、M3（関数は落とさない）、「M3 に入る条件」、§4 の R2 の行、§5 の 15・17、§7 |
| H1 | 参照の列のトリガが `kitchen_orders` の INSERT に掛かり、止めた店がある日の締めがまるごと落ちる | `bakeSupplierOrders` が店ごとに `supplierOrder.create`（`routers/bento/internals.ts:1973,1999-2000`）。締めの cron は CLOSED と焼き込みを 1 tx（`bento-cutoff-sweep.ts:634-650`）。失敗は `failed` に数えて確定しない（`:658`） | 直した | §3-3。`kitchen_orders.kitchenId` は掲載中かを見ず「そのサイクルの注文から導かれる店か」で見る（外すだけにすると、バグで書いた行が `kitchens_orderer_read` を開くので、点検の代わりの案を採った）。§3-3 のテスト、§5 の 27（テストを読み取りだけに）・28（確定のテストを移し、27 に依存）、§7 |
| H2 | C1 と同じ（policy は関数を OID で持つ）。段階 2 の `bento_current_kitchen_ids` の作り直しも policy に効かない | C1 と同じ | 直した（C1 と同じ直し） | 加えて §3-3 のポリシーの節に「作り直しは `CREATE OR REPLACE` で本文だけ（OID を保つ）」、§5 の 24 |
| H3 | `kitchen_accounts` を `atlas_app` に全開にすると、`authSub`・`kitchenId` がバグ 1 つで書き換えられる。テナントの無い Atlas の経路から全行が読める | `context.ts:243-245`（テナントが無ければ素の `deps.db`）。`20260809170000:19-23`（文脈の無い接続に何も見せない方針）。`20260804120000:58`（`atlas_app` は全表に DML） | 直した | §3-2 の表、§3-3（`kitchen_account_for_sub`・`kitchen_accounts` の RLS を kitchen の文脈と運営の GUC に・`authSub`/`kitchenId` を止めるトリガ・`kitchen_signups` は何も通さないポリシーと関数 3 本）、§3-4 の片付けの cron、§3-3 のテスト、§4 の段階 1 の行、§5 の 19・31・57・59、§7。`rls-coverage.db.test.ts:215-224` が「ポリシー 0 本」を赤にするので、`kitchen_signups` には `USING (false)` の 1 本を置いた |
| H4 | M1〜M3 の間に別の PR の migration が古い名前を使うと、CI は緑で本番の db-migrate が落ちる | `db-migrate.yml:22-23`（並走）・`:26-30`。`ci.yml:286-287,401-403`（空の DB に `migrate deploy`）。`backend/package.json:25`（`--from-migrations`）。直近の 3 本（`20261124120000`・`20261125120000`・`20261126120000`）が改名する表を触る（`20261126150000` は `menu_item_images`） | 直した | §3-10（凍結とその理由・M3 の後の日付）、§4 の R2 に入る条件、§5 の 3（M1 より後の日付の migration の古い名前で赤）・17（runbook）、§7。Prisma が日付の古い未適用の migration を当てるかは **未確認** のまま |
| H5 | C1 と同じ。あわせて、作り直した関数の `PUBLIC` の EXECUTE の扱いが §3-3・§5 冒頭・§7 で食い違う | `20260810120000:87-90` ほか（`GRANT EXECUTE … TO PUBLIC`）。`20260804120000:62,72`（`atlas_app` に全関数と既定の EXECUTE） | 直した | C1 の直しに加え、§3-3 に「EXECUTE の扱い」を 1 か所で決めた（M1 の改名は権限を変えない・`bento_current_kitchen_ids` だけ 24 で外す・残りは範囲外）。§5 冒頭と §7 をそれに揃えた |
| M1 | 参照の列のトリガの「その行のテナント」は、5 表のうち 4 表に `tenantId` が無いので書けない | `schema.prisma:978-1013`（DropOffPoint）・`:1056-1074`（OrderLine）・`:1076-1094`（SupplierOrder）・`:1313-1327`（GuestOrderLine）に `tenantId` が無い。`GuestQr` は持つ（`:1230-1246`）。`OrderChannel` は持つ（`:797-810`） | 直した | §3-3 に表ごとの「行のテナント」の表を足し、GUC は使わないと書いた。`kitchen_orders` は H1 の直しで行のテナントを使わなくなった。§3-3 のテストと §5 の 28 に所有者の接続のテスト |
| M2 | 段階 7 で代理登録の店をカタログから外すとき、ほかのテナントが使っているかの検査が無い | `20260809170000:35-42`（`publishedAt` だけで出る）。`20260810120000:16-27`（自分の店は `tenantId` が今のテナント）。`apps/bento/supplier-access.ts:37-50` | 直した | §3-3 のカタログの節、§4 の「古い開設は…」の検査、段階の表の 7、§5 の 62（件数を出す dry-run） |
| M3 | `order_lines` の店の側の読み取りが注文の単位なので、同じ注文のほかの店の明細まで RLS で開く | `20260810120000:32-52,98-101`（明細は注文の単位）。`routers/bento/internals.ts:480-487`（`linesForShop` だけで絞る） | 直した | §3-3 に `bento_order_line_is_for_kitchen` と `order_lines_kitchen_read` の USING の替え方、§3-3 のテスト、§5 の 24、§7。店のテナントの経路で明細を数える所がほかに無いかは **未確認**（Issue で確かめる） |
| M4 | auditAction の改名（5）と入力の改名（9）の間、`setGuestCapacity` の監査の targetId が番兵になる | `core/audit/map.ts:133-137,205-210`。`bento-guest-admin.ts:118-126`（出力に id 無し）・`:432-441`（入力は `supplierId`）。`setGuestCapacity` を見るテストは 0 件（`rg setGuestCapacity --glob "*.test.ts"`） | 直した | §3-10 の auditAction の行に「target と入力の `<target>Id` は同じ PR で」。§5 の 5 から外し、9 に寄せて targetId のテストを足した。点検の「UPDATE では警告も出ない」は確かめていない（直しには使わない） |
| M5 | 逆の置き換えで差 0・ラチェットは、`@@map("suppliers")` が機械の置き換えで `@@map("kitchens")` になるのを見逃す | `schema.prisma:860,876,1092,1105,1123,1136,1161,1182`（`@@map` は今ある）。PR の CI は generate・validate・typecheck・mock のテストだけ（`ci.yml:92-96`。実 DB のジョブは `:215` で PR では回らない）。`ci.yml` に `drift` は 0 件 | 直した | §5 の受け入れの条件（DB の名前の文字は逆の置き換えから外す・`db:drift-check` の差 0）、§5 の 3（DB の名前の一覧と完全に一致させる静的なテスト）、段階の表の R1 |
| M6 | M1 の冪等の書き方では、改名の文が部分適用からのやり直しで落ちる | `.claude/rules/prisma-migration.md:9`。`backend/prisma/migrations` に `RENAME` の文は 0 件。`duplicate_object` の前例は `ADD CONSTRAINT` だけ（`20260721120000_bento_menu_item_additive/migration.sql:25-27`） | 直した | §3-10（カタログを見てから流す `DO` ブロック・view は `CREATE OR REPLACE VIEW`）、§4 の R2 の行、§5 の 15 の受け入れの条件 |
| M7 | §5 の依存の抜け（62 に 61、31・32 に 19・25、35 に 25、55 に 19、59 に 34、47 と 56 の行き先） | §5 の表の依存の列 | 直した | §5 の 31・32・35・47・55・56・59・62。62 は 53〜56 と 61 にも依存させた。§4 の検査に「古い開設を止めた後に流す」 |
| M8 | 段階 7 の自テナントの条件を `ownerKind='TENANT'` だけにすると、`APPROVED` で移した非公開の店に店のテナント自身が注文できなくなる | `apps/bento/supplier-access.ts:41-44`（自テナントなら `publishedAt` を見ない） | 直した | §3-3（段階 7 の条件を「`TENANT` か `APPROVED`」に・段階 8 の前に非公開で自分で注文する店を 0 件に）、§4 の移す先と dry-run、段階の表の 7、§5 の 63・65、§7 |
| M9 | M4 と同じ | M4 と同じ | 直した（M4 と同じ直し） | — |
| M10 | ユーザーの決定 2（`migrationKey` を移す）と 3（全部書き換える）から外れる判断を、確かめずに既定にしている | 決定の原文（2026-11-27）。§1-1・§3-2・§3-10 の書き方 | 直した | §6 に「ユーザーの決定から外した点（2 件）」を立て、要約と §1-1・§1-2・§3-2 から指した。§1-1 の決定の書き写しに `migrationKey` を戻した |
| L1 | `authSub` を部分でない一意にし、アカウントは soft delete。消したアカウントの sub は二度と店を作れない | 設計書の表の定義だけ（未着手） | 記録だけ | §5 の 19 で、部分索引にするか `me` で見分けるかを決める |
| L2 | `kitchen_accounts.emailEnc` の出どころが決まっていない | 設計書の中の食い違い（未着手） | 記録だけ | §5 の 54 で、(a) 画面で聞く (b) 管理の API で確認済みのメールを引く (c) 列を作らない、のどれかを決める |
| L3 | 段階 4〜7 の移した店は、写真の枠と advisory lock が古い経路と新しい経路で 2 通りになる | `routers/bento/menu-image.ts:95-105`（鍵と数はテナントの単位） | 記録だけ | §5 の 39 の受け入れの条件で、移した店の鍵を両方の経路で揃える形を決める |
| L4 | 「改名する 7 表に `ON CONFLICT` を使う所は seed だけ」は誤り | `routers/bento/shop-progress.ts:195-198,285-288`（`skipDuplicates: true`）。`seed-bento-trial-demo.ts:594-606` | 直した（事実の誤りなので） | §3-10 の view を通す書き込みの段落、§4 の R2 の行、§5 の 15 |
| L5 | ラチェットの数える範囲と許可リストが食い違う | `git grep -o -i -E "[A-Za-z0-9_]*supplier[A-Za-z0-9_]*"` は 3 つの範囲で 4,470、`schema.prisma` を足して 4,570（実測） | 直した（§5 の 3 を直すついで） | §5 の 3 に数える範囲を明記し、その範囲で数え直した値を上限にすると書いた |
| L6 | Skew Protection が有効なら、M3 を M2 の後に出しても古いタブが古いデプロイの関数に送られる | 有効かは **未確認**（§3-10） | 記録だけ | §5 の 17 に入る前に、Skew Protection の有無と保持の期間を確かめる（未確認の一覧に既にある） |
| L7 | 運営の閲覧の監査の書き先が、§3-2 の表と §3-3・§3-6 で食い違う | 設計書の §3-2 の表と §3-3 の経路の表 | 直した（食い違いなので） | §3-2 の `kitchen_audit_logs` の備考を「店の操作と運営の状態の変更。運営の閲覧は `PlatformAuditLog`」にした |
| L8 | R1 を「migration 無し」と言い切る所と、R1 に data migration を入れうる所が食い違う | `apps/bento/manifest.ts:42`。§4 の段階の表と §5 の 13 | 直した（食い違いなので） | 要約の段階の表と §3-10 の R1 に、例外（保存済みの招待ロールのデータの migration・(1) が本番で動いてから別の PR・承認）を書いた |
| L9 | 逆の置き換えで差 0 は、4・6〜10（`@map` の行を足す）と 15・17（SQL）では成り立たない | 設計書の §5 の受け入れの条件 | 直した（M5 の直しと同じ行） | 受け入れの条件の対象を 3〜14 に絞り、足した `@map`・`@@map` の行は比較から外して許可リストで数を固定する、と書いた |

直さなかった指摘: 0 件（誤りと判断した指摘は無い）。記録だけにしたのは LOW の 4 件（L1・L2・L3・L6）。§5 の Issue は足していない（直しはどれも今の Issue の中身と依存に入れた）ので、本数は 66 のまま。

---

## 前の版から外したもの

| 外したもの（第 1 版の場所） | 理由 |
|---|---|
| User を Atlas と共通にする案 U1（§3-1） | 11-27 の 1。弁当屋のアカウントは専用の表にした |
| 不変条件「自分で登録した人の電話番号は、名寄せに使わない」と仮の値の `phoneIdx`・`isUnverifiedPhoneIdx`（§3-1） | 弁当屋の番号が `users` に入らなくなったので、守る相手が無い（§3-1 で確かめた） |
| `kitchen_members`・`kitchen_member_shops` と STAFF のロール（§3-1・§3-2） | 11-27 の 2。オーナーだけにした。`kitchen_accounts` に替えた |
| メンバーの招待と、招待からの乗っ取りの筋書き（§3-6） | 11-27 の 2。招待を作らない |
| `x-kitchen-id` のヘッダと、その照合（§3-3） | 1 つのログインは 1 つの出店者にしかつながらないので、選ぶものが無い |
| 両方のヘッダが来たら 400（§3-3） | 入口が別になり、弁当屋にはヘッダが無い。構造で起きない |
| 認証の段で出店者の所属を引く（`AuthUser.kitchenMemberships`・§3-3・Issue 8） | Atlas の認証は弁当屋を知らないままにした。弁当屋は別の context で引く |
| claim で `kitchen_audit_logs` に書く（§3-3・§3-6） | 弁当屋のアカウントは claim で作らない |
| `kitchenOnboarding.createUser`（User を作る公開の手続き・§3-5・§3-6） | 弁当屋は User を作らない。登録は `signUp` と `onboarding.createAccount` に替えた |
| 1 人が作れる出店者の数に上限（案: 3）（§3-6） | `authSub` が一意なので、1 つのログインで作れる出店者は 1 つだけ |
| `enforcedProcedure` の検査に第 3 のレルム `kitchen.*` を足す（§3-5） | 弁当屋の router が `appRouter` に載らない。弁当屋の router に別の検査を作る |
| 公開の許可リストを 8 → 9 にする（§3-5） | 弁当屋の公開の手続きは、弁当屋の router の側の検査で数える。Atlas の許可リストは 8 のまま |
| `auth.me` に出店者の一覧を足す。Atlas のログインの後に `/kitchen` へ振り分ける。セッションに `kitchenId`（§3-4・Issue 29） | Atlas の画面と API は弁当屋を知らないままにした。弁当屋は `/kitchen/login` と自分の `me` を持つ |
| frontend の `core/kitchen` を App のゾーンに足す・共有のゾーン `core/bento-common` へ部品を降ろす（§3-4・Issue 27） | 11-27 の 5。部品を共有しない。弁当屋は `src/kitchen/` と別の root layout で作る |
| ナビの「メンバー」の画面（§3-4） | メンバーが無い |
| `assertKitchenShop` の「STAFF なら割り当ての店か」（§3-3） | スタッフが無い |
| 前の版の §6 の 4「弁当屋が自分で登録できるようにするか」 | 11-26 の合意と 11-27 の前提で決まっている |
| §6 の「移すときに決めること」「SMS で電話番号を確かめるか（名寄せのため）」 | 名寄せに使わなくなったので、問いを「預かるか・確かめるか（連絡のため）」に替えた（§6 の既定） |
| 移し替えの「SupplierMember → STAFF と店の割り当て」（§4） | スタッフが無い。オーナー以外は移さない（§6 の「移すときに決めること」） |

| `kitchen_reviewers`（確かめる人の台帳・第 2 版の初めの §3-2） | 当面、確かめる人を置かない（user の判断・2026-11-27）。後で入れるときは `PlatformOperator` を使う（営業＝運営のため） |
| `reviewerProcedure` と `kitchenReview.*`、Atlas の `enforce-coverage.test.ts` への「`kitchenReview.*` は `reviewerProcedure` 必須」の規則（第 2 版の初めの §3-6） | 同上。止める・見るは今の `ops.*` の規則に載る |
| 確かめる人の GUC `app.current_review_kitchen_id`・`setReviewKitchenLocal`・4 表の `*_review_read` のポリシー（第 2 版の初めの §3-3） | 確かめる人が中身を読む経路が無くなった。後で入れるときも、受注の 9 表は開かない |
| `kitchen_review_decide`（確かめる人の判定の関数・第 2 版の初めの §3-7） | 判定する人がいない。`kitchen_submit` が自動で認め、止める・再開は `kitchen_operator_set_status` が運営の GUC で照らす |
| `kitchen_audit_write`（確かめる人の監査の関数・第 2 版の初めの §3-3） | 文脈の無い確かめる人が書く経路が無くなった。運営の分は状態を変える関数の中と `PlatformAuditLog` に書く |
| 確かめる画面と、弁当屋の側の「確認待ち・差し戻し」の表示（第 2 版の初めの §3-5・§5 の 49・50） | 確かめないので、確認待ち・差し戻しが起きない。状態の画面は「準備中・公開中・止めている」だけにした |
| `kitchens` の `reviewedAt`・`reviewedByUserId`・`reviewNote`（第 2 版の初めの §3-2） | 確かめる人がいない。後で入れるときに列を足すだけで済む。代わりに `approvedAt`・`approvedVia` を置いた |
| 移し替えで、使われていない店を `PENDING_REVIEW` にする（第 2 版の初めの §4） | 確かめる人がいないと、誰も出せなくなる。`DRAFT` にした |
| §6 の 1「弁当屋を確かめて公開を認めるのは誰か」 | user が決めた（当面は自動で認める・後で入れるときは営業＝運営）。§6 の既定に移した |

第 3 版で外したもの（第 2 版の場所）:

| 外したもの | 理由 |
|---|---|
| 事業者の表 `kitchens`（v2 §3-2）と、「1 つの出店者が店を持つ」2 段の形 | §1-1 の 8。1 店 = 1 kitchen にした。店の表（今の `suppliers`）を改名して `kitchens` にした |
| 6 表に足す `kitchenId String?` と索引（v2 §3-2・§5 の 4） | 子の表の店の参照（今の `supplierId`）が、そのまま持ち主の列になる |
| 子の `kitchenId` を親から写すトリガ、「少なくとも片方」の CHECK、6 表の「どちらか一方だけ」の CHECK（v2 §3-2） | 同上。残るのは子の `tenantId` を写すトリガと、店の表の CHECK だけ |
| `bento_current_kitchen_shop_ids()` と、受注の 9 表の `*_kitchen_shop_read`（v2 §3-3・§5 の 10・11） | 今の `bento_current_tenant_shop_ids()` を `bento_current_kitchen_ids()` として作り直し、両方の文脈に答えさせる |
| `assertKitchenShop(ctx, supplierId)`（v2 §3-3） | 弁当屋の procedure は店の id を受けない。店は `ctx.kitchenId` だけ |
| WITH CHECK の「`supplierId IN (店の集合)`」（v2 §3-3） | 持ち主の列と店の参照が同じ列になった |
| `kitchens.migrationKey`（v2 §3-2・§4） | 店の行そのものを移すので、店の id が鍵になる |
| 移し替えの「出店者の鍵」の列と、子の 5 表を明示して UPDATE する手順（v2 §4） | 同上。子の行は触らない |
| `kitchens`（事業者）を `atlas_app` に全開で読ませる（v2 §3-3） | 店の表はテナントの行を持つ。`me` は文脈を張ってから、運営は専用のポリシーで読む |
| 状態の列を列ごとの UPDATE の権限で守る（v2 §3-7） | 店の表は工事会社の側のコードも書く。invoker のトリガにした |
| 店の数の上限（アプリ層で `FOR UPDATE` で数える・v2 §3-7・§5 の 40）と、店の選択の画面（v2 §3-5） | 1 つのアカウントは 1 店を指すだけで、店を足す操作が無い |
| 弁当屋の router の `shop.*`（v2 §3-6） | `profile.*` にした。店を作るのは `onboarding.createAccount` だけ |
| 用語の「店の行は今までどおり supplier」「店の画面のコードは Shop…」（v2 の冒頭） | §1-1 の 9。supplier は全部 kitchen にする。消す予定の `Shop…` の部品名だけ残す（§3-10） |
| Issue の欠番 17・42・43・49（v2 §5） | 番号を振り直した。中身は v2 のとおり外したまま（#1086 は前提・GoTrue の確かめは済み・確かめる人は置かない） |

---

## 第 3 版の変更点

**消した記述**

- 事業者と店の 2 段（`kitchens` と `suppliers`）。v2 の `kitchens` の列は店の表に移した（`migrationKey` だけは移さない）
- 6 表への `kitchenId` の追加と、それに付いていたトリガ・CHECK・WITH CHECK の店の集合
- `bento_current_kitchen_shop_ids()`・受注の 9 表の新しいポリシー・`assertKitchenShop`
- `kitchens`（事業者）の全開の読み取り、列ごとの UPDATE の権限
- 店の数の上限・店の選択・移し替えの「出店者の鍵」と子の行の UPDATE
- 「店は supplier・画面は Shop…」の用語

**足した記述**

- §1-1 に第 3 版の 3 つの決定（kitchen・1 店 = 1 kitchen・全部書き換える）と、その読み方（§1-2）
- §2-10: supplier の今の使われ方（弁当屋だけ・工事の協力会社は `CompanyKind.PARTNER`・関数の本文は文字で持つ）
- §3-1: 持ち主の種別 `ownerKind`（`TENANT` / `SELF`）、アカウントは店を直接指す、2 店以上を持つ弁当屋のための会社の表の足し方
- §3-2: 持ち主の決め方の案（O1〜O3）と、O2 を採る理由。店の表の CHECK 3 本と invoker のトリガ。子の表で v2 から何が残り何が消えるかの表
- §3-3: `bento_current_kitchen_ids()` を両方の文脈に答えさせる形。kitchen の文脈の 6 表のポリシー。運営の読み取り `kitchens_operator_read`。今の `bento_*` 関数が `PUBLIC` に EXECUTE を明示していること
- §3-6: 弁当屋の router の `profile.*`、店の id を入力に持つ procedure が 0 件の検査、Atlas の側の `bento.kitchen.*`
- §3-10（新しい節）: 改名の対象と件数、改名しないもの、保存済みの招待ロールの扱い、本番に出す順番（R1 → M1 → M2 → M3）と採らなかった形、トライアルの前にやるときの危険と抑え方
- §4: 段階 R1・R2 と、その入る条件。段階 4 は店の行をそのまま `SELF` にする形に。段階 8 は子の 5 表の `tenantId` も null にする
- §5: 改名の Issue 15 本（3〜17）と、改名の Issue の受け入れの条件（逆の置き換えで差 0・ラチェット）。番号を振り直して 66 本
- §6: 既定に 1 店 = 1 kitchen・名前の書き換え・改名の時期。「移すときに決めること」に 1 人が 2 店の担当の形と、保存済みの招待ロール
- §7: 改名のすれ違い・view の RLS・view の Data API・写し合う列・drift・古いデプロイへの巻き戻し・改名の漏れ・トライアルの直前・古いタブ・保存済みの招待ロール・監査ログの新旧・1 人が 2 店・店の表を全開にできない・関数が 2 つの文脈に答える、を足した。「移すと読める範囲が広がる」は外した（1 店 = 1 kitchen で起きない）
- 未確認: 本番の PostgreSQL の版、migration の tx、view を通す `ON CONFLICT` と `FOR NO KEY UPDATE`、保存済みの `"SUPPLIER"` の行、監査ログの過去の行の数、Skew Protection、トライアルの日、ws-server

**第 3 版の点検（2026-11-27）で直した記述**（扱いは「点検の指摘の扱い」の「第 3 版の点検」）

- §3-10・§4・§5: R2 の M1 で関数を `ALTER FUNCTION … RENAME TO` → `CREATE OR REPLACE` で改名する（policy は OID で付いてくる）。M3 に入る条件。M1〜M3 の migration の凍結。改名の文はカタログを見てから流す。auditAction と入力の `<target>Id` は同じ PR で替える。R1 の受け入れの条件から DB の名前の文字を外し、DB の名前の一致の静的なテストと `db:drift-check` を足した
- §3-3: `kitchen_orders` の参照のトリガは「そのサイクルの注文から導かれる店か」で見る。「行のテナント」の出し方の表。`kitchen_accounts`・`kitchen_signups` を全開にせず、定義者権限の関数で通す。`order_lines` の店の側の読み取りを明細の単位にする。EXECUTE の扱いを 1 か所に。段階 7 の自テナントの条件を「`TENANT` か `APPROVED`」に。段階 7 の前に、ほかのテナントが参照する代理登録の店 0 件を確かめる
- §5: 依存を足した（31・32・35・55・59・62）。47 はアカウントの無い人に「準備中」を出す。Issue の本数は 66 のまま
- §6: ユーザーの決定から外した点（`migrationKey`・`SupplierMember`）を、確かめてほしいこととして立てた
