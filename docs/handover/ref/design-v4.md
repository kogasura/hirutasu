# 弁当屋の管理画面を Atlas から切り離す（設計書・第 4 版）

> 置き場所の案: `docs/design-bento-kitchen-split.md`
> 状態: 設計書（2026-11-27）。第 3 版（`design-v3.md`）を、2026-11-27 にユーザーと決めた A〜I（§1-1 の「2026-11-27（第 4 版）」）に合わせて作り直した。第 3 版と食い違う所は、こちらが正しい。2026-11-27 に第 4 版の点検を反映した（末尾の「第 4 版の点検（2026-11-27）」）。
> 根拠: main `76d31a94` を読んで書いた。本番の DB・Supabase・Vercel には触っていない。見ていないことは「未確認」と書いた。§2 の事実と、§3-3 の RLS・§3-4 のログイン・§3-5 の画面・§3-6 の API の多くは第 3 版の調べを使った（同じ commit）。第 4 版で新しく確かめた事実には、その場で file:line を添えた。
> 第 3 版との違い（大きいもの）: (1) 店はどのテナントにも属さない。`ownerKind`・代理登録の店・持ち主のトリガ・子へ `tenantId` を写すトリガを消した。(2) 弁当の今のデータは消す。移し替えの段階（v3 の段階 4・7・8）を消した。(3) 改名の R1/R2（古い名前の view・写し合う列・関数の OID を保つ改名・凍結）を消し、1 回の切り替えにした。(4) トライアルをどちらの形で走らせるかを §3-12 で考え直した。変えたことの一覧は末尾の「第 4 版で変えたこと（2026-11-27）」。
> 用語: 弁当屋の店は **kitchen**（`kitchens`・`kitchen_accounts`・`/kitchen`）。1 店 = 1 kitchen。§2 は今のコードの事実なので、今の名前（supplier）で書く。§3 から先は新しい名前で書く。

---

## 1 ページの要約

**何を分けるか**

- 弁当屋の店（kitchen）は、**Atlas のどのテナントにも属さない**。`kitchens` に `tenantId` は無い。店の子の表（品目・写真・日替わり・進み具合・届けた）も、持ち主は `kitchenId` だけで、`tenantId` を持たない（§3-2）。
- **店を作れるのは弁当屋さんだけ**。`/kitchen` で登録し、「お店を始める」を押すと自動で認めて公開できる。確かめる仕組みは後から差し込める形にする。工事会社（Atlas の側）は店を作れず、メニューを直せない。カタログから選んで注文するだけ。これは DB でも守る（テナントの文脈には、店の側の表へ書き込む policy が 1 本も無い・§3-3）。
- 代理登録の店（工事会社のテナントに作るメールだけの店）と、持ち主の種別（`ownerKind`）は作らない。
- ログインは `kitchen_accounts`（オーナー 1 人）。Supabase Auth は Atlas と共用し、sub で引く。Atlas の User とは FK を張らない。画面は Atlas と完全に別（Next.js の root layout を 2 つにする）。DB は 1 つ。
- 注文の側の表（`order_cycles`・`orders`・`order_lines`・`kitchen_orders`〔今の `supplier_orders`〕・`drop_off_points`・`guest_*` など）は、発注元（工事会社）のテナントの行のまま。店の id を持つことだけが Atlas とのつながり。
- 名前は `supplier` を全部 `kitchen` にする。`SupplierMember`（`supplier_members`）は改名せず、表ごと消す。

**データ**

- 弁当の今のデータはサンプルなので消す。移し替えはしない。消すのは、弁当の表の行、ハブの表にある弁当の行（チャネルとサイクルのアンカー・室・発言）、弁当屋のためだけに作ったテナントとアカウント。工事側のデータは消さない。**消す前に対象の一覧を出し、承認を得る**（§3-11）。
- ただし、**トライアルが始まると、そのデータはサンプルでなくなる**。現場は 2027-06 末まで続き（`docs/app-bento.md:497`）、QR の注文は拓斗の Stripe で先払いになる（`docs/app-bento.md:509`）。だから「全部消してよい」はトライアルの前だけ成り立つ（§3-12）。

**トライアル（おすすめ・§3-12・§6 の 1 で決めてもらう）**

- **案 B（おすすめ）**: 12 月初めに今の形で始める。切り替えでは、トライアルの店（1 店・`docs/app-bento.md:510`）と発注元（1 社）の弁当のデータだけを残し、ほかを消す。表は名前の付け替え（`ALTER TABLE … RENAME`）で作り替えるので、行の id が残る。注文の側の参照（拠点の既定の店・QR・発注・注文の明細の品目）は書き換えない。データとして足すのは、残す店のオーナーのアカウント 1 行だけ。その代わり、案 B だけの作業（統合ブランチ・main の取り込みと改名の当て直し・残す一覧の検査・引き継ぎ）が、切り替えまで続く（§3-12）。
- **案 A**: 新しい形ができるまでトライアルを始めない。残すデータが無いので、一覧も引き継ぎも統合ブランチも要らず、もっと単純になる。代わりに、トライアルは段階 4 の登録（§5 の 41〜44）と #1086 が本番に入るまで始められない（B: 店は弁当屋さんが自分で作る）。遅れの長さは、どちらの案の作業も見積もっていないので出せない（§3-12）。

**本番への出し方（案 B・§4）**

- 作り直しは統合ブランチ `feat/kitchen-switch` に、Issue ごとの PR で積む（PR ごとに独立レビュー）。トライアルの間、main には弁当のコードを変える PR を出さない（不具合の直しを除く）。
- 切り替えは **main への 1 回のマージ**（夜・締めの前後を避ける。年末年始の休みが第 1 候補）。Vercel のデプロイと migration は並走し、順は決まっていない（`.github/workflows/db-migrate.yml:22-23`）。どちらが先でも、落ちるのは弁当の画面・API・cron・決済の通知だけで、工事側の画面・cron・ws-server には及ばないことをコードで確かめた（§2-11）。例外は鍵で、`order_cycles` の policy を作り直す間、工事の案件の参加の読み取りが待たされうる。だから切り替えの migration は頭で `lock_timeout` を掛け、待ち続けずに落ちる形にする（§3-10）。止まる時間は十数分の見込み。
- Atlas の画面を `(atlas)` へ移す組み替え（§5 の 25・26）は、切り替えの束に入れず、先に main へふつうの PR で出す（工事側だけの変更として出し、戻せる形にする・§3-5）。
- 切り替えの migration が本番で落ちると、以後の migration は `P3009` で当たらない。だから切り替えのマージから `db-migrate` が緑になるまで、main へのマージをすべて止める。落ちたら `migrate resolve --rolled-back` をしてから、落ちた migration のファイルを直して当て直す（§4）。
- 第 3 版の R1/R2（古い名前の view・写し合う列・関数の OID を保つ改名・凍結の期間）は要らなくなった。古い表の名前を新旧のコードで同時に引く時間を作らず、弁当が止まる短い時間を受け入れる。
- 登録（`signUp`・`onboarding.createAccount`・「お店を始める」）を開くのは切り替えの後で、main にふつうの PR で出す。#1086（招待コードの穴）と、運営が店を止める道具が先。

**守りを置く所**（バグ 1 つで漏れないようにする）

- 工事会社は店を書けない: 店の側の 6 表に、テナントの文脈の書き込みの policy を置かない（DB）。読めるのはカタログ（掲載中の店）と、取引のある店だけ。
- 状態の列（`status` ほか）と写真の枠は、アプリのロールから変えられない（invoker のトリガ）。`publishedAt` を立てられるのは `APPROVED` の店だけ（トリガ）。
- カタログに出すかは DB の関数 `bento_kitchen_is_listed` 1 本で判定する。
- 参照の列は、書くときに DB で確かめる（掲載中の店しか指せない。`kitchen_orders` だけは「そのサイクルの注文から導かれる店か」で見る。止めた店の日の締めを落とさないため）。店の「届けた」は、そのサイクルでその店が届ける届け先にしか書けない。
- `order_lines` の店の側の読み取りは、明細の単位にする（同じ注文に入った別の店の明細を読ませない）。
- `kitchen_accounts` は `atlas_app` に全開にしない。文脈を立てる前の引き当ては、定義者権限の関数 1 本。
- トークンの取り違え: Atlas の API は `users` でしか sub を引かず、弁当屋の API は `kitchen_accounts` でしか引かない。入口・router・context を分け、互いの import を `lint:arch` で止める。
- 登録でメールの有無を漏らさない（backend の経路では返事を 1 つにして先に返す・§3-4）。
- Supabase の Data API: 今は `public` が公開されていない。それでも新しい表は `anon`・`authenticated` から権限を外し、新しい定義者権限の関数は `PUBLIC` から EXECUTE を外す。

**段階**

| 段階 | 中身 | 本番 |
|---|---|---|
| 0 | 今〜トライアルの立ち上げ。docs に決定を書く | 出さない（docs と #1086 を除く） |
| 1 | 切り替えの束を統合ブランチで作る（古い経路を消す・改名・表の形と RLS・弁当屋の API と画面・引き継ぎのスクリプト）。Atlas の画面の組み替え（§5 の 25・26）だけは先に main へ | 出さない（25・26 は main・戻せる） |
| 2 | 切り替えの準備。今の形で動く「消すスクリプト」を main に出す → 本番で一覧を作り承認を得る → 消す | 消すのは承認の後 |
| 3 | 切り替え（1 回のマージ・夜・承認）→ 残す店にオーナーのアカウントを作る | 弁当が十数分止まる |
| 4 | 運営の道具（止める・見る）→ 登録を開く（main・ふつうの PR） | — |

Issue は 48 本（§5）。**ユーザーに決めてほしいこと: 2 件**（トライアルの形・切り替えの日・§6）。**ユーザーの決定から外す点: 1 件**（案 B なら、トライアルの分だけ一覧づくりと引き継ぎが入る・§6）。**リポジトリの決まりから外す点: 2 件**（切り替えの migration は Expand-Contract にしない・統合ブランチを使う・§6）。

---

## 1. 目的と範囲

### 1-1. 合意したこと

**2026-11-26**

- 弁当アプリ（bento）は「会社に売る業務アプリ」ではない。人を集める場のビジネス（手数料・広告・Uber Eats 型）である
- 注文する側（利用会社・個人・QR のゲスト）は Atlas の上に置く。アカウントなしの QR 注文も残す
- 弁当屋の側は別のアプリに切り出す。**画面は分ける。データベースは共有する。弁当屋のテーブルは分ける（Atlas のテナントにつなげない）**
- 弁当屋は自分で登録できる。営業が確かめてから公開する（→ 11-27 の 6 で「当面は確かめず自動で認める」に改めた）
- お金は後で Stripe Connect（店ごとの口座と手数料）にする見込み。この設計では作らないが、入る余地は残す
- 12 月はじめのトライアルは今の形で走らせる。作り直しはトライアルの後に行う（→ 第 4 版の H で考え直した・§3-12）

**2026-11-27**

1. 弁当屋のアカウントは、工事会社のログインとアカウントの仕組みの上に載せない
   - Atlas の User・Membership・Tenant・Company・ModuleEntitlement を、弁当屋のアカウントには使わない
   - 弁当屋のアカウントは専用の表に持つ。PII は `platform/crypto` で暗号化する。soft delete と監査も守る（CLAUDE.md の Critical Rules 1〜3）
   - ロールも弁当屋専用にする
2. 弁当屋のアカウントは、一旦オーナーのアカウントだけにする。スタッフ・招待・店ごとのメンバーは作らない
3. DB は 1 つのまま。店の側の表に持ち主の列を持たせて、表は共有する（→ 第 4 版の A で、持ち主の列は `kitchenId` だけになった）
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

**2026-11-27（第 3 版）**

7. 弁当屋の事業者とログインの名前は **kitchen**（「お弁当屋さん・ご飯屋さん」の感じ）
8. **1 店 = 1 kitchen** にまとめる。事業者の表と店の表を分けない。`kitchen_accounts`（オーナーのログイン・1 店に 1 人）は店の行を直接指す。1 社で 2 店以上を持つ弁当屋が出たら、そのとき「会社」の表を足す（→ 第 3 版にあった「代理登録の店も同じ表に入る」と「`migrationKey` を店の表に移す」は、第 4 版の C・D で無くなった）
9. 名前は **全部書き換える（B）**。DB の表・列・制約・RLS の policy・トリガ・関数、Prisma のモデル、tRPC の手続き、messageKey、マニフェストの招待ロール `"SUPPLIER"`、画面のコードまで、supplier を kitchen にする

**2026-11-27（第 4 版）**（ユーザーが決めたこと。第 3 版と食い違えば、こちらが正しい）

- A. 弁当屋の店（kitchen）は、Atlas のどのテナントにも属さない（「どこにもぶら下がらない」）。`kitchens` に `tenantId` は無い。店の子の表（メニュー・写真・日替わり・進み具合・届けた）も、持ち主は `kitchenId` だけで、`tenantId` を持たない
- B. 店を作れるのは弁当屋さん自身だけ（`/kitchen` で登録 → 「お店を始める」で自動で認めて公開。確かめる仕組みは後から差し込める形）。工事会社（Atlas の側）は店を作れない・店のメニューを直せない。カタログから選んで注文するだけ
- C. 代理登録の店（工事会社のテナントに作るメールだけの店）は作らない。`ownerKind`（`TENANT` / `SELF`）の区別も無い
- D. 弁当の今のデータは全部サンプル。消してよい。今ある店・メニュー・注文・店のテナント（`provision-tenant --apps bento` で作った弁当屋の会社）を新しい形へ移す必要は無い。移し替えの段階・移す途中の名残の列・一覧づくりは要らない。ただし本番のデータを消す操作は、実行のたびにユーザーの承認が要る（消す対象の一覧を出して承認を得てから消す）。工事側（Atlas の本体: `users`・`tenants` の工事会社・案件など）のデータは消さない。消してよいのは弁当のデータと、弁当屋のためだけに作ったテナント・アカウントだけ
- E. 名前は supplier を全部 kitchen にする（第 3 版の 9 と同じ）
- F. 1 店 = 1 kitchen。ログインは `kitchen_accounts`（オーナー 1 人）。Supabase Auth は Atlas と共用・sub で引く・FK は張らない。画面は Atlas と完全に別。DB は 1 つ
- G. 注文の側の表は発注元（工事会社）の行なので、発注元のテナントの行のまま。店の id を持つだけが Atlas とのつながり
- H. 12 月初め（日は未確認）に木曽福島でトライアル。今の形で走らせるか新しい形で走らせるかは、データを消せる前提で考え直し、おすすめを出す
- I. 本番の操作（マージ＝Vercel のデプロイ・main へのマージで `db-migrate.yml` が当てる migration・データの削除・env）は毎回ユーザーの承認。Vercel のデプロイと migration の順は決まっていない。工事側の本番は止めない。弁当がどこまで止まってよいかは、データがサンプルであることを踏まえて設計書で判断する

### 1-2. 合意の読み方

- A の「どこにもぶら下がらない」は、**表の形で守る** と読んだ。`kitchens` と子の 5 表から `tenantId` の列を落とす。列が無ければ、テナントの文脈の policy は店の行に当たりようがない
- B の「工事会社は店を作れない・メニューを直せない」は、アプリの判定だけでなく **RLS で守る** と読んだ。店の側の 6 表には、テナントの文脈の書き込みの policy を置かない（§3-3）。運営（`ops.*`）も店を作らない。運営ができるのは、止める・再開する・写真の枠を変える・読む、だけ（§3-6）
- C の「代理登録の店は作らない」は、今ある代理登録の店も D で消すデータに入る、と読んだ。代理登録の店で受けていた「ログインしない町の弁当屋にメールで発注する」使い方は無くなる。発注メールの仕組み（`notifyEmail`）は残るので、ログインする店は今までどおりメールでも発注を受ける
- D の「今のデータ」は、**2026-11-27 の時点の本番のデータ** と読んだ。トライアルで入るデータ（店 1 店・発注元 1 社の、実際の注文と決済）は、ここに入らない。トライアルのデータをどう扱うかは §3-12 で考え、§6 の 1 で決めてもらう
- D の「工事側のデータは消さない」は、ハブの表のうち、**弁当のチャネルとサイクルに付いた行**（`anchor_participants`・`anchor_participant_members`・`anchor_invitations` の `anchorType` が `OrderChannel` / `OrderCycle` の行、その `anchorId` の室と発言）は弁当のデータ、と読んだ。監査ログ（`audit_logs`）は、残すテナントの分は消さない（監査の証跡・CLAUDE.md の Critical Rules 3）
- G の「`tenantId` を持ち続ける」は、「**発注元のテナントの行のまま**」と読んだ。`kitchen_orders`（今の `supplier_orders`）と `order_lines`・`drop_off_points` は今も `tenantId` の列を持たず、サイクルやチャネルを経てテナントに付く（`schema.prisma:978-1013,1056-1094`）。列を足すことはしない
- E の「全部 kitchen」に対し、`SupplierMember` は表ごと消すので改名しない。これは決定から外れない（消えるので、supplier の語も残らない）
- I の「弁当がどこまで止まってよいか」の判断は §4 の「切り替えの窓で止まるもの・止まらないもの」に書いた
- 第 3 版の読み方のうち、`ownerKind`・代理登録の店・移し替え・`migrationKey`・R1/R2 に関するものは無くなった

### 1-3. やること

- 弁当屋の店を、どのテナントにも属さない表にする。表と RLS とアプリ層の判定をこれに合わせる
- 弁当屋のアカウントを、Atlas の User とは別の表に持つ。オーナー 1 人だけ
- 弁当屋の API を、Atlas の API とは別の入口・別の router・別の context にする
- 弁当屋の画面を、Atlas とは別の root layout・別のデザインの token・別の部品で作る
- 店の登録 → 自動で認める → 公開、という段階を作る。状態の列は最初から持ち、確かめる段階を後から差し込める形にする
- 工事会社の側から、店とメニューを書く経路（`bento.supplier.*`・`bento.menuItem.*`・`bento.dailyMenu.*`・店モード）と、Atlas の User を店のログインにする経路（`bento.shop.*`・`SupplierMember`）を消す
- `supplier` を `kitchen` に書き換える
- 弁当の今のデータ（サンプル）を、一覧と承認を経て消す。弁当屋のためだけのテナントとアカウントも消す
- 工事側の本番を止めずに切り替える。弁当が止まる時間は、短く、夜に限る

### 1-4. やらないこと

- お金。Stripe Connect の接続、手数料の計算、店への支払いは作らない。口座の情報を店の単位で後から足せる形にだけしておく（§3-9）
- 注文する側の作り直し。`OrderChannel`、`OrderCycle`、`KitchenOrder`、ゲスト注文の流れはそのままにする。名前の改名と、店を選ぶ所をカタログだけにする直しだけを行う
- 今のデータの移し替え（D）。例外は §3-12 の案 B のトライアルの分だけ
- 代理登録の店（C）
- 広告と集客の機能
- 弁当屋のスタッフ・招待（§3-1 で、後から足せる余地だけ残す）
- 1 社で 2 店以上を持つ弁当屋のための「会社」の表（§3-1 で、足し方だけ書く）
- 見た目そのもの（色・字・余白）の設計。Issue に挙げるだけにする（§5 の 2）
- SMS で電話番号を確かめる仕組み
- 注文の側の参照の列（`guest_qrs.kitchenId` など）に FK を足すこと。今は「別テナントの店がありうる」ので FK にしていない（`schema.prisma:1234,1252,1286`）。店がテナントに属さなくなっても、張るかは別の話なので触らない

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

### 2-11. 弁当の表が使えない時間に、弁当の外まで落ちるか（2026-11-27 に確かめた・第 4 版で足した）

切り替えでは、新旧のコードと新旧の DB がすれ違う時間ができる（§4）。そのときに落ちる所が弁当の中に閉じるかを、コードで確かめた。

| 所 | 弁当の表を読むか | 根拠 | 切り替えの窓で |
|---|---|---|---|
| Atlas の外側のナビ（`HubNav`） | 読まない。tRPC を呼ばない | `frontend/src/core/apps/HubNav.tsx`（`trpc.` の呼び出しが 0 件） | 落ちない |
| ホーム（`/apps`）のアプリの一覧 | 読まない。`app.listCatalog`・`app.setDisplayed` だけ | `frontend/src/core/apps/hooks.ts:50,78` | 落ちない |
| 弁当のホーム（`/bento` の `BentoDashboard`）・弁当のナビ（`BentoNav`）・`useBentoRole` | 読む（`bento.shop.myShops` ほか・`BentoDashboard.tsx:88`） | `frontend/src/core/bento/BentoNav.tsx:16,42`。`BentoNav` は `app/bento/layout.tsx` が持つ `AppLayout` の中だけ（`frontend/src/core/AppLayout.tsx:9,88`） | `/bento` の画面だけ落ちる |
| `trpc.bento.*` を呼ぶ画面 | 読む | `core/bento/` と `app/bento/` の外に呼び出しは 0 件（`rg "trpc\.bento" frontend/src`・テストを除く） | `/bento` の画面だけ落ちる |
| QR の注文（`/g/*`）と写真の配信（`/api/bento/menu-image/[token]`） | 読む | `frontend/src/app/g/`、`frontend/src/app/api/bento/menu-image/[token]/route.ts` | 落ちる |
| Stripe の Webhook | 読む（ゲスト注文） | `frontend/src/app/api/stripe/webhook/route.ts:21,46`。失敗は 500 で返し、Stripe の再送を待つ（`:80`） | 500 を返す。Stripe が後で送り直す（Stripe の既定の動き。この口の再送の設定は **未確認**） |
| cron `bento-cutoff`・`bento-guest-sweep`・`bento-guest-nickname-purge` | 読む | `frontend/vercel.json` の `crons`（15 分ごと・15 分ごと・日に 1 回） | その回は失敗して通知が飛ぶ。次の回で回る |
| cron `alerts`（締めのリマインド） | 弁当の規則だけを持つ。読むのは `order_cycles`・`order_channels`・`anchor_participants`・`users`・`companies` | 規則を宣言するのは弁当のマニフェストだけ（`backend/src/apps/bento/manifest.ts:23`・集め方 `platform/manifest/registry.ts:130-136`）。読む所は `core/alert/bento-cutoff.ts:66,140,146,164,212` | 落ちない（読む表の列を切り替えで変えない） |
| cron `stale-participation` | 読まない（参加と室のハブの表） | `frontend/src/app/api/cron/stale-participation/route.ts:1-24`、`backend/src/server/stale-participation-sweep*.ts` | 落ちない |
| Atlas の context・認証・`auth.me` | 読まない | `server/context.ts`・`routers/auth.ts`・`routers/app.ts` に弁当の表の参照が 0 件（`rg -i "supplier\|menuItem" `） | 落ちない |
| チャット（`/chat`・`room.*`） | 読まない（室と発言はハブの表） | `frontend/src/core/chat/RoomListView.tsx:33,59`。弁当のチャネルの室は `/bento/channels/<id>/chat` へ送る | `/chat` は落ちない。弁当のチャネルの会話の画面は `/bento` の下なので落ちる |
| アンカーの RLS の関数 | `order_channels`・`order_cycles`・`projects` を読む。`app_anchor_participant_visible` は `LANGUAGE sql`・`STABLE`・invoker で、`anchor_participants` と `anchor_participant_members` の policy から呼ばれる | `20260726031702_rls_anchor_participation/migration.sql:18-30,35`（第 4 版の点検で直した） | 落ちない（この 2 表は名前も列も変えない）。**ただし鍵で待たされうる**。切り替えの migration が `order_cycles` の policy を落として作り直すと、`order_cycles` に ACCESS EXCLUSIVE の鍵を取る。工事の案件のアンカーの行を読む問い合わせも、この関数を通して `order_cycles` を触るので、その鍵が外れるまで待つ。古いアプリの弁当の tx が `order_cycles` を掴んでいると、migration の鍵の要求がそれを待ち、その後ろに工事側の読み取りが並ぶ。手当ては §3-10 の `lock_timeout` |
| ws-server | 本番に出ていない | `docs/status.md:77` | 関係しない。出したら Prisma の client を持つ 3 つ目の出し先になる |

- 弁当の表は、工事側の表へ FK を張っていない。弁当の migration に `REFERENCES "tenants"`・`"users"`・`"companies"`・`"memberships"`・`"rooms"` は 0 件（`rg` で確かめた）。方針は `schema.prisma:789-791` に書いてある。逆に、弁当の表を指す FK は弁当の migration の中にしか無い。だから、弁当の表の改名と列の削除の migration は、工事側の表に鍵を掛けない
- Prisma の client は、モデルごとに自分の表の列しか読まない。工事側のモデルは切り替えで変わらないので、新しい client が古い DB に当たっても、古い client が新しい DB に当たっても、工事側の読み書きは同じ SQL になる

### 2-12. トライアルの実態（第 4 版で足した）

- 現場は 2027-06 末まで続く。うまくいけば他の現場へ広げる（`docs/app-bento.md:497`）。トライアルは「数日の催し」ではなく、日々の昼食の注文である
- 弁当屋は 1 店（`docs/app-bento.md:510`）
- QR の注文は先払いで、拓斗の Stripe のアカウントで直接受ける（`docs/app-bento.md:502,509`）。返金・チャージバックも拓斗のアカウントに入る
- 月の集計で後から払う会社の注文もある（F-57・`docs/app-bento.md:62`）。月の集計は注文の行から作る
- 現場が替わるときは、拠点と QR を作って刷り直す方向（`docs/app-bento.md:516`）
- 弁当屋の画面（進み具合のボタン・#1058）はトライアルのために作った。弁当屋はスマホでログインして使う
- 本番に、トライアルの店と発注元がもう作られているかは **未確認**（デモはローカルで `seed:bento-trial` で流す運用）

### 2-13. 本番への出し方の事実（第 4 版で足した）

- migration は main への push で、`backend/prisma/migrations/**` が変わったときだけ `db-migrate.yml` が当てる（`.github/workflows/db-migrate.yml:26-30`）。Vercel のデプロイとは順序を揃えていない。並走する（同 `:22-23`）。ジョブの上限は 10 分
- Vercel は main の push ごとにビルドする。ビルドは backend の install と `prisma generate` を含む（`frontend/vercel.json` の `installCommand`）
- **main へのマージを誰がしたかで、本番のデプロイが通るかが変わる**（作業の記録・2026-11-17 の実測）。Vercel のチームのメンバーでない人のマージでは、デプロイが止まり、migration だけが本番に当たる。その場合、古いアプリが新しい DB で動き続ける。だから migration を含む PR、とくに切り替えのマージは、Vercel のチームのメンバー（千葉さん）がマージする
- PR の CI は、どのブランチへの PR でも回る（`.github/workflows/ci.yml:36-39` の `pull_request` に絞りが無い）。統合ブランチへの PR でも回る。ただし実 DB のテストは `push: main` と nightly だけで、PR では回らない（`ci.yml:9-11`）
- PR の CI は knip（使っていないファイル・export）を回す（`ci.yml:106-108`）。だから、まだ使われない弁当屋の部品や関数を、使う所より先に main へ出すと赤になる

---

## 3. 目指す形

この章は改名の後の名前で書く。今の名前との対応は §3-10。

### 3-1. 主体：店（kitchen）とオーナーのアカウント

- **店（`Kitchen`）**: 弁当屋の店。事業者と店を分けない（1 店 = 1 kitchen）。表は今の `suppliers` を改名した `kitchens`（§3-2・§3-10）。**どのテナントにも属さない**（`tenantId` が無い）。状態（§3-7）・写真の枠・将来のお金の接続先を持つ
  - 店を作るのは、弁当屋さんが自分で作る経路（`onboarding.createAccount`・段階 4）だけ。Atlas の側（工事会社の管理者・運営）に、店を作る手続きは無い
  - 例外は §3-12 の案 B で残すトライアルの店だけ。この店は今の形（店のテナント）で作られ、切り替えで表の形が変わって、どこにも属さない店になる
- **オーナーのアカウント（`KitchenAccount`）**: 店の画面に入れる人。いまはロール `OWNER` だけ。1 店にオーナーは 1 人。店の行を `kitchenId` で直接指す
  - ログインの記録（Supabase の auth ユーザー）の sub を `authSub` に持つ。**`authSub` は、消していない行の中で一意**（部分一意・第 3 版の点検 L1 をここで決めた）。消したアカウントの sub でも、もう一度店を作れる
  - 氏名・電話は `platform/crypto` で暗号化して持つ（`nameEnc`・`phoneEnc`）。blind index は作らない。この表では名寄せも、電話での検索もしないからである
  - **メールは持たない**（第 3 版の点検 L2 をここで決めた）。ログインのメールは Supabase が持つ。こちらに写すと、Atlas の側でメールを変えたときにずれる。弁当屋の側は sub しか読まない（§3-4）。店の連絡は、店の発注メールの宛先（`kitchens.notifyEmail`）と電話でする。ログインのメールが要るときは、運営が Supabase の管理の画面で sub から引く（runbook に書く）
  - 消すときは `deletedAt`（soft delete）。運営がログインを止めるときは `disabledAt`。どちらも、アプリのロールからは書けない。書くのは運営の定義者権限の関数だけ（§3-3・§3-6 の `ops.kitchen.disableAccount` / `enableAccount`）
- **Atlas の User とは何もつながない**。FK も張らない。同じ人が両方を使っていても、つながりは「Supabase の sub が同じ」ことだけ

#### 弁当屋の電話番号は、Atlas の名寄せに入らない

- 弁当屋の電話番号は `kitchen_accounts.phoneEnc` にだけ入る。`users.phoneIdx` には入らない
- Atlas の名寄せ（`member.ts:36-40`・`ops.ts:110-125`・`invitation.ts:133-148`）は `users` しか見ない。だから、自分で登録した人が他人の番号を入れても、Atlas の招待に当たる経路が無い
- 弁当屋の側から `users` に行を作る経路が無い。招待も無いので pending User も作らない
- 店の表の `phone`（`schema.prisma:841`・法人の連絡先・平文）は、今までどおり店の連絡先で、オーナーの電話とは別である
- 弁当屋の側に `users` への書き込みが入ると、この前提は崩れる。§3-4 の柵（弁当屋の側のコードは `users` を引かない）でこれを止める

#### 後でスタッフを足せる余地（残す。理由も書く）

| 置くもの | 理由 |
|---|---|
| `kitchens`（店）と `kitchen_accounts`（ログイン）を別の表にする | 店の行にログインの列を足すと、スタッフを足すときに表を割ることになる。2 つにしておけば、スタッフは `kitchen_accounts` に行を足すだけ |
| `kitchen_accounts.role`（enum `KitchenRole`・いまは `OWNER` だけ） | 後で `STAFF` を足すのは `ALTER TYPE ... ADD VALUE IF NOT EXISTS` だけで済む。いまから procedure の宣言に `kitchenRole: ["OWNER"]` を書かせる。**値を足す migration と、その値を使う migration は分ける**。Prisma は 1 本の migration を 1 つの tx で流し（`20260915120000_rooms_find_or_create_unique/migration.sql:14`）、PostgreSQL は足した enum の値を同じ tx の中で使えない。`role` はアプリのロールから書けない列にする（§3-3）ので、STAFF が自分やオーナーの `role`・`disabledAt`・`deletedAt` を変えることも無い |
| 「1 店にオーナー 1 人」は部分索引で守る（`WHERE role='OWNER' AND "deletedAt" IS NULL`） | `@@unique([kitchenId])` にすると、スタッフを足すときに索引を外すことになる |

作らないもの: スタッフに店を割り当てる表、招待コード（足すときは `claimCodeHash` と同じ形の列を足す）。

#### 2 店以上を持つ弁当屋（今は作らない。足し方だけ決める）

- 1 つのログインは 1 つの店にしかつながらない（`authSub` が部分一意で、`kitchenId` を行に持つため）
- 1 社で 2 店以上を持つ弁当屋が出たら、そのとき「会社」の表（例: `kitchen_companies`）を Expand で足す。`kitchens.companyId`（null 可）を足して埋め、`kitchen_accounts.companyId` を足してログインの指す先を会社に移し、RLS の文脈を「会社の店の集合」に替え、古い `kitchen_accounts.kitchenId` を別の migration で落とす
- お金の口座（§3-9）を会社の単位に移すかも、そのときに決める

### 3-2. テーブル

#### 店の表（`kitchens`・今の `suppliers` を改名する）

今の列（`schema.prisma:815-850`）から `tenantId` を落とし、状態の列を足す。

| 列 | 型 | 中身 |
|---|---|---|
| `id`・`name`・`notifyEmail`・`notifyEmailsTo`・`notifyEmailsCc`・`publishedAt`・`deliveryPrefectures`・`prefecture`・`address`・`phone`・`businessHours`・`regularHoliday`・`description`・`deletedAt`・`createdAt`・`updatedAt` | 今のまま | 今の `suppliers` の列（`schema.prisma:816-850`）。`notifyEmail` は NOT NULL のまま（`:819`）なので、自分で登録する店も最初に宛先を入れる（§3-7） |
| ~~`tenantId`~~ | — | **落とす**（A）。索引 `suppliers_tenantId_idx`（`@@index([tenantId])`・`:859`）も落とす |
| `status` | enum `KitchenStatus`（§3-7 の 5 つ）・NOT NULL・既定 `DRAFT` | 状態。持ち主の種別が無くなったので、どの店も状態を持つ（第 3 版の「`SELF` だけが持つ」の CHECK は要らない） |
| `submittedAt`・`approvedAt`・`suspendedAt` | 日時・null 可 | 状態の記録（§3-7） |
| `approvedVia` | enum `KitchenApprovedVia`（`AUTO` / `OPERATOR`）・null 可 | 認めた経路。`AUTO` は「お店を始める」で自動で認めた店。`OPERATOR` は運営が認めた店（案 B で残すトライアルの店と、後で確かめる仕組みを入れたときの店）。第 3 版の `MIGRATED` は、移し替えが無いので作らない |
| `suspendReason` | 文字・null 可 | 止めた理由 |
| `photoQuota` | 整数・null 可 | 写真の枠。null なら既定（§3-7） |

- **切り替えの migration は、そのときに残っている店をすべて `APPROVED`・`approvedVia='OPERATOR'`・`approvedAt=now()` にする**（列を足すときの既定の埋め方）。本番では、段階 2 で消した後に残るのは、案 B で残すと決めたトライアルの店だけである。手元と CI の DB では seed の店がそうなる。これは移し替えではなく、足した列の値の決め方である
- お金の列はまだ作らない（§3-9）
- 部分索引 `kitchens_published_idx`（今の `suppliers_published_idx`・`20260809170000_bento_supplier_catalog/migration.sql:14`）は名前だけ替えて残す

#### 店の子の表（持ち主は `kitchenId` だけ）

| 表（今の名前） | 落とす列 | 持ち主 | 根拠 |
|---|---|---|---|
| `menu_items` | `tenantId`（と `@@index([tenantId])`） | `kitchenId`（今の `supplierId`・FK → `kitchens`） | `schema.prisma:881-906` |
| `menu_item_images` | `tenantId`（と索引） | 品目を経て `kitchenId` | `:914-929` |
| `daily_menus` | `tenantId`（と索引） | 品目を経て `kitchenId` | `:939-954` |
| `kitchen_day_progress`（今の `supplier_day_progress`） | `tenantId` | `kitchenId` | `:1144-1162` |
| `kitchen_deliveries`（今の `supplier_deliveries`） | `tenantId` | `kitchenId` | `:1166-1183` |

- 持ち主の列（`kitchenId`）と店の参照が同じ列なので、「持ち主は自分、店は他人」という行は書けない。第 3 版の「子へ `tenantId` を写すトリガ」「持ち主のトリガ」「CHECK の 3 段」は、`tenantId` が無いので要らない
- 写真と日替わりは `kitchenId` を持たず、品目を経て辿る。RLS は `EXISTS` の副問い合わせで見る（§3-3）。複合 FK で縛る案は、Prisma の schema に同じ表への relation が 2 本になるので採らない（第 3 版と同じ）
- 進み具合と届けたの「押した人」の列（`checkedById`・`madeById`・`deliveredById`・`schema.prisma:1150,1152,1173`）は、切り替えの後は `kitchen_accounts.id` を入れる。案 B で残す行には、前の `users.id` が入ったまま残る。どちらも FK を張らない列で、表示には使っていない見込み（**未確認**。§5 の 21 で確かめる）

#### 新しく作る表

| 表 | 主な列 | RLS | 段階 |
|---|---|---|---|
| `kitchen_accounts` | `id`, `kitchenId`（FK → `kitchens`）, `authSub`（部分一意）, `role`（`KitchenRole`）, `nameEnc`, `phoneEnc`, `disabledAt`, `deletedAt`, `createdAt`, `updatedAt` | 有効。kitchen の文脈（自分の店の行）と、運営の GUC（段階 4 で足す）だけ。文脈の無い引き当ては定義者権限の関数 1 本（§3-3） | 1（§5 の 15） |
| `kitchen_audit_logs` | `id`, `kitchenId`, `actorId`, `actorKind`（`ACCOUNT` / `OPERATOR`）, `action`, `targetType`, `targetId`, `metadata`, `createdAt` | kitchen の文脈で INSERT と SELECT だけ。運営の分は、状態を変える定義者権限の関数の中で書く | 1（§5 の 15） |
| `kitchen_signups` | `id`, `authSub`（@unique）, `createdAt`, `cleanedAt` | 有効。何も通さない policy 1 本。読み書きは定義者権限の関数だけ（§3-3） | 4（§5 の 42） |

- `kitchen_audit_logs` は、店の操作と、運営の状態の変更（止める・再開・写真の枠）の監査（S-5・閲覧を含む）。運営の閲覧は `PlatformAuditLog` に書く。`AuditLog` は `tenantId` が NOT NULL で、`actorId` が User への FK なので使えない（`schema.prisma:641-660`）。`actorId` は `ACCOUNT` なら `kitchen_accounts.id`、`OPERATOR` なら `users.id`。FK は張らない
- 3 表とも `anon`・`authenticated` から `REVOKE ALL` する（ロールがある環境だけ。存在のガードは `20260804120000_rls_app_role` と同じ作法）。手元（`docker-compose.yml`）と CI（`.github/workflows/ci.yml`）の DB にはこの 2 つのロールが無い（grep で 0 件）ので、この枝は本番で初めて動く。だから実 DB のテストと切り替えの前の検査の DB には、migration を当てる前に `CREATE ROLE anon NOLOGIN; CREATE ROLE authenticated NOLOGIN;` を作る（§3-3「テスト」・§5 の 13・36）
- 部分索引（`authSub` の部分一意・オーナー 1 人）は raw SQL になる。`schema.prisma` に書けない。`npm run db:drift-check` には出ない。Prisma 7.8 の部分索引はプレビュー機能（`partialIndexes`）で、有効にしない限り、宣言していない部分索引は drift に出ない。今の `suppliers_published_idx` も SQL だけで持つ（`20260915120000_rooms_find_or_create_unique/migration.sql:11-12`・第 4 版の点検で未確認から外した）

#### 注文の側の表（発注元のテナントの行のまま）

- `OrderChannel`・`OrderCycle`・`Order`・`OrderLine`・`KitchenOrder`・`KitchenOrderLine`・`KitchenOrderCorrection`・`KitchenOrderCorrectionLine`・`DropOffPoint`・`GuestQr`・`GuestCapacity`・`GuestItemLimit`・`GuestOrder`・`GuestOrderLine`・`BentoMonthlySheetDispatch`・`BentoSetting`・`BentoNonBusinessDay` は、**発注元のテナントの行のまま** にする（G）
- 変えるのは名前だけ: 表 `supplier_orders`・`supplier_order_lines`・`supplier_order_corrections`・`supplier_order_correction_lines` を `kitchen_*` に、列 `supplierId`・`defaultSupplierId`・`supplierOrderId` を `kitchenId`・`defaultKitchenId`・`kitchenOrderId` に（§3-10）
- `drop_off_points.defaultKitchenId` と `kitchen_orders.kitchenId` の FK は、改名の後も `kitchens` を指す（FK は表を OID で持つので、表の改名に付いてくる）。`guest_qrs`・`guest_capacities`・`guest_orders`・`bento_monthly_sheet_dispatches` の `kitchenId` は、今と同じく FK にしない（§1-4）
- 店の側の記録である `KitchenDayProgress` と `KitchenDelivery` は店の行（上の表）。発注元は今までどおり `*_orderer_read` で読む（`20261124120000_bento_supplier_progress/migration.sql:132-142`）

#### 消す表

- `supplier_members`（`SupplierMember`・`schema.prisma:865-877`）。Atlas の User を店のログインにする今の形そのもので、`kitchen_accounts` に替わる。改名せずに表ごと落とす（E の読み方・§1-2）

### 3-3. 見える範囲の決め方（RLS とアプリ層）

#### 文脈の立て方（kitchen の ID の GUC）

- 弁当屋の context は、オーナーのアカウントの行から `kitchenId` を取る。**ヘッダでは受けない**。1 つのログインは 1 つの店にしかつながらないので、選ぶものが無い
- tx の中で `set_config('app.current_kitchen_id', …, true)` を張る。プールへ漏れない規律（`rls.ts:5-7`）はテナントと同じに守る
- 新しい関数を `rls.ts` に足す: `setKitchenLocal`・`runInKitchenTransaction`・`withKitchenContext`。テナントの 3 つ（`rls.ts:18,28,50`）と同じ形にする

#### テナントの文脈と kitchen の文脈は同時に立てない

- **入口が別なので、構造の上で同時に立たない**。Atlas の context は `app.current_tenant_id` しか張らない。弁当屋の context は `app.current_kitchen_id` しか張らない（§3-4）
- それでも、`setTenantLocal` と `setKitchenLocal` は **相手の GUC を空にしてから自分を張る**（1 つの SQL で 2 つの `set_config` を呼ぶ）。所有者で流すスクリプトと、運営の経路のための保険である
- 第 3 版では、受注の読み取りの関数がテナントの店と kitchen の店の両方を答えたので、2 つの GUC が同時に立つと両方の店の受注が開いた。第 4 版では、店はテナントに属さないので、**受注の読み取りの関数は kitchen の GUC しか見ない**（下の「ポリシー」）。危険は「テナントの自分の行」と「kitchen の自分の行」が同時に見える所まで小さくなった。保険は残す
- 静的なガードで、弁当屋の側のコード（`src/server/kitchen/**`）から `setTenantLocal(`・`withTenantContext(`・`runInTenantTransaction(` を呼ばないことを固定する

#### 文脈を立てる前に読み書きする経路

| 経路 | 読む・書く表 | 文脈 | どう通すか |
|---|---|---|---|
| 弁当屋の認証の解決（`authSub` → アカウント） | `kitchen_accounts` | なし | 定義者権限の関数 `kitchen_account_for_sub(sub)`。返すのは `id`・`kitchenId`・`role`・`disabledAt`（消していない行だけ・PII は返さない） |
| 弁当屋の `me` | `kitchen_accounts`、`kitchens`（名前・状態） | アカウントの `kitchenId` で kitchen の文脈を張ってから読む | `kitchens` は全開にしない |
| アカウントを作る（`onboarding.createAccount`・段階 4） | `kitchens`・`kitchen_accounts`・`kitchen_audit_logs` を INSERT | 店の id を先に作り、その id で `setKitchenLocal` を張ってから INSERT | kitchen の文脈の WITH CHECK（`"id" = 今の kitchen`）で通る。1 つの tx |
| 登録の記録と片付けの cron（段階 4） | `kitchen_signups`（`kitchen_accounts`・`users` の sub も照らす） | なし | 定義者権限の関数 3 本（`kitchen_signup_record`・`kitchen_signup_cleanup_candidates`・`kitchen_signup_mark_cleaned`） |
| 運営の一覧・中身（`ops.kitchen.list` / `get`・段階 4） | `kitchens`・`kitchen_accounts`、閲覧の監査 | 運営の GUC | `kitchens_operator_read`（SELECT だけ）。閲覧の記録は `PlatformAuditLog` |
| 状態と写真の枠を変える（お店を始める・止める・再開・枠・段階 4） | `kitchens` の状態の列と `photoQuota`、`kitchen_audit_logs` | お店を始めるは kitchen の GUC、運営の操作は運営の GUC | 定義者権限の関数 3 本（§3-7） |
| 写真の配信（認証なし） | `menu_item_images` | **張らない** | 定義者権限の関数（下の「写真の配信」） |
| 引き継ぎのスクリプト（案 B・段階 3） | `kitchen_accounts`・`kitchens` の状態・`kitchen_audit_logs` | 所有者のロール | RLS とトリガを通らない（`current_user` が `atlas_app` でない）。だから入力を一覧に限り、dry-run を既定にする（§3-12） |

- `kitchen_accounts` は `atlas_app` に**全開にしない**（第 3 版の点検 H3・第 4 版でも当てはまる）。全開だと、sub と店を結ぶ唯一の行（`authSub`・`kitchenId`）が、アプリのバグ 1 つで書き換えられる。Atlas の context はテナントが立たないと素の db を渡す（`context.ts:243-245`）ので、テナントの無い Atlas の経路からも全行が読める
  - RLS: SELECT・UPDATE は「`"kitchenId" = current_setting('app.current_kitchen_id', true)`」。INSERT の WITH CHECK は同じ式。段階 4 で、運営の読み取りを **SELECT だけ** 別の policy で足す（§3-3「運営が店を読む」）。運営に UPDATE の policy は置かない（第 4 版の点検で、SELECT・UPDATE と書いていた食い違いを直した）
  - BEFORE UPDATE の invoker のトリガで、`current_user = 'atlas_app'` から `authSub`・`kitchenId`・`role`・`disabledAt`・`deletedAt` を変えるのを止める。守る列の一覧は、`kitchens` の状態の列と同じく静的なテストで固める。`disabledAt` と `deletedAt` を書くのは、運営の GUC を確かめる定義者権限の関数 `kitchen_operator_set_account_disabled(accountId, disabled, reason)` だけ（`kitchen_operator_set_status` と同じ形・段階 4・§3-6）
  - `kitchen_signups` には、何も通さない policy `kitchen_signups_functions_only`（`FOR ALL USING (false) WITH CHECK (false)`）を 1 本だけ置く。`rls-coverage.db.test.ts` は「RLS が有効な表に policy が 1 本以上」を本数で見る（`:215-224`）ので、0 本にはしない
  - どの定義者権限の関数も `PUBLIC` から EXECUTE を外し、`atlas_app` にだけ与える。呼んでよいファイルを静的なガードで固定する
- `kitchens` も全開にしない。`me` は kitchen の文脈を張ってから読み、運営は専用の policy で読む

#### Supabase の Data API から触らせない

- **今は触れない（2026-11-27 に本番で確かめた）**。Data API が公開するスキーマは `tapp`・`elearning`・`roleplay`・`ozman`・`compas` の 5 つで、`public` は入っていない。Atlas の 55 表をすべて anon key で叩くと、どれも `PGRST205`、`Accept-Profile: public` は `PGRST106` だった
- ただし、このプロジェクトはほかのサービスと共用で、公開するスキーマの設定は誰でも変えうる。`public` が公開スキーマに入ると、anon key は公開の値なので、GRANT があって RLS が無効な表は誰でも読み書きできる（`20260820120000_cron_heartbeat_rls/migration.sql:20-24` の注記）。だから下の守りは「設定を誰かが変えても漏れない」ために残す
- 新しい表は、RLS を有効にし、`atlas_app` にだけ policy を置き、`anon`・`authenticated` から `REVOKE ALL` する（ロールの存在のガードを付ける）
- 新しい定義者権限の関数は、`REVOKE EXECUTE ... FROM PUBLIC` してから `atlas_app` にだけ `GRANT EXECUTE` する。PostgreSQL では関数の EXECUTE は既定で `PUBLIC` に与えられる。定義者権限の関数は RLS を越えるので、Data API の RPC から呼べると穴になる
- **今の `bento_*` の 8 本のうち 7 本は、切り替えで消して作り直す**（下の「ポリシー」）。今の 8 本は `GRANT EXECUTE ... TO PUBLIC` を明示している（`20260810120000_rls_bento_shop_read/migration.sql:87-90`、`20261030120000:70`、`20261124120000:104-105`、`20261125120000:33`）。作り直す関数は `PUBLIC` に与えない。残す 1 本（`bento_cycle_owned_by_current_tenant`・`order_cycles` だけを読む・`20261124120000:74`）は触らない（範囲外・§7）
- `atlas_app` には全関数の EXECUTE と既定の権限が与えてある（`20260804120000_rls_app_role/migration.sql:62,72`）ので、`PUBLIC` から外しても policy の判定は動く
- 切り替えの前と、段階 4 の登録を開く前に、`public` が Data API の公開スキーマに入っていないことを、読むだけで確かめる（§4）
- 今ある RLS 無効の 16 表と、今ある定義者権限の関数（アンカーの `app_*` など）は、`public` が公開されたときに同じ形で開く。この設計の範囲外である（§7 に 1 行）

#### ポリシー

**店の側の 6 表**（`kitchens`・`menu_items`・`menu_item_images`・`daily_menus`・`kitchen_day_progress`・`kitchen_deliveries`）

| 名前 | 対象 | 中身 |
|---|---|---|
| `*_kitchen_isolation`（FOR ALL） | 6 表 | `kitchens`: `"id" = current_setting('app.current_kitchen_id', true)`。`menu_items`・`kitchen_day_progress`・`kitchen_deliveries`: `"kitchenId" = …`。`menu_item_images`・`daily_menus`: `EXISTS (SELECT 1 FROM "menu_items" m WHERE m."id" = "menuItemId" AND m."kitchenId" = …)`。USING と WITH CHECK に同じ式 |
| 進み具合・届けたの WITH CHECK の足し（第 4 版で足す） | `kitchen_day_progress`・`kitchen_deliveries` | 上に加えて「そのサイクルにこの店の発注がある」（`bento_cycle_has_kitchen_order("cycleId")`）。今の WITH CHECK（`20261124120000_bento_supplier_progress/migration.sql:114-130`）は「`tenantId` が今のテナント」と「店が今のテナントの店」だけで、サイクルは見ない。足さないと、店が任意のサイクルの id で行を作れ、そのサイクルの発注元が `*_orderer_read` で偽の進み具合を読む。**`kitchen_deliveries` は届け先も見る**（第 4 版の点検で決めた）: 定義者権限の関数 `bento_dropoff_is_delivered_by_kitchen("cycleId", "dropOffPointId")` で「そのサイクルで、この店が届ける届け先か」を判定する。規律は今のアプリ層の `loadShopDropOffIds`（`routers/bento/shop-progress.ts:161-170`）と同じ: 自店ぶんの明細（`bento_order_line_is_for_kitchen` の規律）がある注文の拠点と、自店の PAID のゲスト注文の拠点。今の WITH CHECK も届け先を見ず（`20261124120000:122-130`）、`dropOffPointId` は FK で存在しか見ない（`schema.prisma:1166-1182`）。入力の `dropOffPointId` をそのまま書く（`shop-progress.ts:285-286`）ので、アプリ層の確かめが抜けると、別の拠点（別のテナントの拠点も）に「届けた」が付き、発注元に見える（`:418-420,490,501`） |
| `*_catalog_read`（SELECT） | `kitchens`・`menu_items`・`daily_menus`・`menu_item_images` | テナントの GUC が空でない、かつ店が掲載中（`bento_kitchen_is_listed`・下）。今の「テナントの文脈が空なら何も見せない」（`20260809170000:19-23` の coalesce）は残す。だから kitchen の文脈からも、文脈の無い接続からも、ほかの店のカタログは見えない |
| `kitchens_orderer_read`・`menu_items_orderer_read`（SELECT） | `kitchens`・`menu_items` | 取引のある店と品目（下の「発注元が取引のある店を読む」） |
| `*_orderer_read`（SELECT・今のまま・改名） | `kitchen_day_progress`・`kitchen_deliveries` | サイクルが今のテナントのもの（`bento_cycle_owned_by_current_tenant`・今の `20261124120000:132-142`） |

- **テナントの文脈の書き込みの policy は、6 表のどれにも置かない**（B）。今の `suppliers_tenant_isolation`・`menu_items_tenant_isolation`・`daily_menus_tenant_isolation`・`menu_item_images_tenant_isolation`・`supplier_day_progress_tenant_isolation`・`supplier_deliveries_tenant_isolation` は、切り替えで落とす（`tenantId` の列と一緒に）
- 今の `menu_items` の WITH CHECK は `tenantId` しか見ないので、テナント T が自分の tenantId を付けて他社の公開店に品目を差し込めた（`20260809170000:45-49`・第 3 版で見つけた穴）。テナントの書き込みの policy が無くなるので、この穴は形で消える

**注文の側の 9 表を、店が読む**

- 今は、店が受注を読む policy 11 本（読み取り 9 本と、進み具合・届けたの WITH CHECK 2 本）が、関数 `bento_current_tenant_shop_ids()`（「`suppliers.tenantId` が今のテナント」・`20260810120000:16-27`）を通している（§2-4）。`tenantId` を落とすとこの関数は動かない
- 切り替えの migration で、**この 11 本の policy と 7 本の関数を落とし、kitchen の GUC で答える関数と policy を作り直す**。順番は「policy を落とす → 関数を落とす → 関数を作る → policy を作る」。policy は関数を OID で持つ（第 3 版の点検 C1・H2）ので、関数だけを作り直すと policy が古い関数を指したままになる。作り直す側を全部 1 つの migration で作れば、この罠に当たらない

| 今の関数 | 新しい関数（kitchen の GUC を読む） | 使う policy（新しい名前） |
|---|---|---|
| `bento_current_tenant_shop_ids()` | 作らない。判定は下の各関数が `current_setting('app.current_kitchen_id', true)` を直に読み、店が消えていないことを見る | — |
| `bento_order_is_for_shop(order_id)` | `bento_order_is_for_kitchen(order_id)` | `orders_kitchen_read` |
| — | `bento_order_line_is_for_kitchen(line_id)`（**明細の単位**・下） | `order_lines_kitchen_read` |
| `bento_cycle_has_shop_order(cycle_id)` | `bento_cycle_has_kitchen_order(cycle_id)` | `order_cycles_kitchen_read`、進み具合・届けたの WITH CHECK |
| `bento_dropoff_is_for_shop(dropoff_id)` | `bento_dropoff_is_for_kitchen(dropoff_id)` | `drop_off_points_kitchen_read` |
| `bento_guest_order_is_for_shop(guest_order_id)` | `bento_guest_order_is_for_kitchen(guest_order_id)` | `guest_orders_kitchen_read`・`guest_order_lines_kitchen_read` |
| `bento_supplier_order_is_for_shop(id)` | `bento_kitchen_order_is_for_kitchen(id)` | `kitchen_orders_kitchen_read`・`kitchen_order_corrections_kitchen_read` |
| `bento_correction_is_for_shop(id)` | `bento_correction_is_for_kitchen(id)` | `kitchen_order_correction_lines_kitchen_read` |

- どの関数も定義者権限・`LANGUAGE sql`・search_path 固定・`PUBLIC` から EXECUTE を外す
- テナントの文脈では、どの関数も false を返す（kitchen の GUC が空）。だから発注元の読み取りは、今の `*_tenant_isolation` だけで今と同じになる
- **注文・サイクル・拠点の単位の関数（`bento_order_is_for_kitchen`・`bento_cycle_has_kitchen_order`・`bento_dropoff_is_for_kitchen`）は、今の「拠点の既定の店なら開く」の OR を引き継がない**（第 4 版の点検で直した）。今の関数は既定の店なら注文と拠点を開く（`20260810120000:39-51,76-83`）ので、品目がすべて別の店の注文でも、既定の店にその注文の存在と日が見える（下の「どの店も別の事業者になる」に反する）。新しい判定は、注文なら「明細の単位の規律（`bento_order_line_is_for_kitchen`）に当たる明細がある」、サイクルと拠点なら「そういう注文がある、または自店の PAID のゲスト注文がある」にそろえる。品目の無い古い明細は、明細の規律の中で既定の店に当たるので落ちない。アプリ層も、自店の明細が 0 件の注文を落としている（`routers/bento/internals.ts:505-513`）
- **`order_lines` の店の側の読み取りは、明細の単位にする**（第 3 版の点検 M3・第 4 版でも当てはまる。どの店も別の事業者になるので、なおさら要る）。今の `order_lines_supplier_read` は注文の単位に開く（`20260810120000:98-101`）ので、同じ注文に店 K と店 K2 の品目が入ると、K から K2 の明細（品名・単価・数量・備考）まで読める。今はアプリ層の `linesForShop`（`routers/bento/internals.ts:480-487`）だけで絞っている。新しい関数の判定は `linesForShop` と同じ規律にする: 「`menuItemId` の品目の `kitchenId` が今の kitchen」か「`menuItemId` が null で、注文の拠点の既定（`defaultKitchenId`）が今の kitchen」。ほかに店の側で明細を数える所が無いかは、§5 の 20 で `rg` して caller 経由のテストで確かめる（**未確認**）
- `guest_order_lines` は、ゲスト注文が 1 店に決まる（`guest_orders.kitchenId`・`schema.prisma:1286`）ので、注文の単位のままでよい

#### カタログに出すかは DB で判定する

今は「`publishedAt IS NOT NULL`」だけでカタログに出る（`20260809170000:35-63`）。一方、kitchen の文脈からは `publishedAt` も書ける。アプリの判定 1 か所が抜けると、「お店を始める」の前の店や止めた店がカタログと QR に出る。そこで DB で判定する。

- 定義者権限の関数 `bento_kitchen_is_listed(kitchen_id)`: 店が削除されておらず、`publishedAt IS NOT NULL`、かつ `status = 'APPROVED'`
- 第 3 版の「`TENANT` の店は今のまま出す」「段階 7 で `TENANT` を外す」「ほかのテナントが代理登録の店を使っていないかの検査（第 3 版の点検 M2）」は、持ち主の種別が無いので要らない
- `kitchens` の BEFORE INSERT OR UPDATE のトリガで、`APPROVED` でない店の `publishedAt` を null から日時に変えるのを止める
- `status` を変えられるのは、状態を変える定義者権限の関数だけ（下の「状態の列を守る」・§3-7）

#### 状態の列を守る

- `kitchens` の BEFORE INSERT OR UPDATE のトリガ（**invoker**・search_path 固定）。`current_user = 'atlas_app'` のときだけ働く
  - INSERT: `status = 'DRAFT'` で、ほかの状態の列（`submittedAt`・`approvedAt`・`approvedVia`・`suspendedAt`・`suspendReason`・`photoQuota`）がすべて空でなければ止める
  - UPDATE: 状態の列と `photoQuota` のどれかが変わるなら止める
- 状態を変える定義者権限の関数の中では `current_user` が所有者になるので、このトリガを通る。切り替えの migration と引き継ぎのスクリプトは所有者のロールで流すので、これも通る
- 第 3 版の「持ち主の付け替えを止める」部分（`tenantId`・`ownerKind`）は、列が無いので無くなった。残るのは状態の列だけ
- 列ごとの UPDATE の権限で守る案もある。第 3 版は「工事会社の側のコードも店の表を書く」ので採らなかった。第 4 版では店の表を書くのは弁当屋の側だけになるので、どちらでもよい。トリガは「列を足したときに守る列を書き足し忘れると開く」、列の権限は「書いてよい列を足し忘れると UPDATE が落ちる（閉じる）」。**列の権限のほうが閉じる向きに倒れる** が、`atlas_app` には既定の権限で全表の DML を与えている（`20260804120000:58,72`）ので、`kitchens` だけ表の UPDATE を外して列ごとに与え直すことになる。今回はトリガにし、守る列の一覧を静的なテストで固める（状態の列を足したら一覧も足させる）

#### 発注元が「取引のある店」を読む

店を止めたり、店が非公開にしたりすると、カタログからは読めなくなる。発注元が店を読む手段がカタログしか無いと、次の処理が黙って落ちる。

- 締めの後の発注メール（`KitchenOrder.kitchen` を join する・今の `routers/bento/internals.ts:896-903`、自動の締めは発注元の文脈で動く・`bento-cutoff-sweep.ts:348,392`）
- 月の注文書（`internals.ts:1234-1238`）。店の id は、その月の注文の明細の品目の店・品目の無い明細の拠点の既定の店・PAID のゲスト注文の店（`guest_orders.kitchenId`）から集める（`suppliersWithOrdersInMonth`・`internals.ts:1014-1029`、`bento-guest-monthly.ts:33-40`）。店を読めないと、ループ（`:1246`）が黙ってその店を飛ばし、注文書が届かない
- 振り分けの下見と月の集計の店の名前（`routers/bento.ts:1687-1690,2007-2010`）。読めないと名前の代わりに id が出る
- 発注の確定。`bakeKitchenOrders`（今の `bakeSupplierOrders`・`internals.ts:1973`）→ `loadDispatchOrders`（`:1909,1984`）→ `resolveLineKitchens`（今の `resolveLineSuppliers`・`:420-433`）と進み、注文の明細の品目から店を引く。店を止めると品目が読めず `UNRESOLVED_KITCHEN_KEY` で確定が止まる（`:431`）

そこで、読み取りだけの policy を 2 本足す。

- `kitchens_orderer_read`: 今のテナントの `kitchen_orders`（サイクル経由）、`drop_off_points.defaultKitchenId`（チャネル経由）、`guest_qrs.kitchenId`、**`order_lines`・`guest_order_lines` が参照する品目の店、`guest_orders.kitchenId`** が参照する店（太字は第 4 版の点検で足した。`menu_items_orderer_read` と同じ材料を使う）。足さないと、拠点の既定でも QR でもなく、明細の品目だけで参照される店を、締めの前（`kitchen_orders` がまだ無い）に止めるか非公開にしたとき、その月の注文書が黙って落ち、下見と集計に id が出る
- `menu_items_orderer_read`: 今のテナントの `order_lines`・`guest_order_lines` が参照する品目
- 判定は定義者権限の関数に閉じ込める（相手の表の RLS が絡まないように・`20261124120000:65-71` と同じ理由）
- 広がるのは「自分が発注した相手」に限られる。月の注文書が `bento_monthly_sheet_dispatches.kitchenId` だけで店を引く所は無い。台帳は、上の材料で集めた店の id で絞って読むだけである（`internals.ts:1229-1242`・第 4 版の点検で未確認から外した）

**参照の列は、書くときに DB で確かめる。** 上の 2 本は「今のテナントの行が参照している店・品目」を開く。参照の列は発注元が自分で書く行にある。だから、発注元が非公開の店の id を書けば、その店が読めてしまう。

- 次の列に BEFORE INSERT OR UPDATE のトリガを付ける（定義者権限・search_path 固定・列が変わったときだけ判定する）
  - `drop_off_points.defaultKitchenId`、`guest_qrs.kitchenId` → 参照する店が掲載中（`bento_kitchen_is_listed`）でなければ止める
  - `order_lines.menuItemId`、`guest_order_lines.menuItemId` → 参照する品目が消えておらず、その店が掲載中でなければ止める
  - `kitchen_orders.kitchenId` → **掲載中かを見ない**（第 3 版の点検 H1・第 4 版でも当てはまる）。代わりに「その店が、そのサイクルの注文から導かれる店か」を見る。導かれるのは、締めの振り分け（`bakeKitchenOrders` → `loadDispatchOrders` → `routeOrdersToKitchens`）が読む材料と同じ: そのサイクルの `order_lines` の品目の店、品目の無い明細の注文の拠点の既定の店、そのサイクルの PAID の `guest_orders` とその明細の品目の店。どれでもなければ止める
    - 掲載中かで見ると、締めの前に店を止めた日の締めがまるごと落ちる。締めの cron は 1 サイクルを 1 tx で CLOSED にして焼き込み（`bento-cutoff-sweep.ts:634-650`）、焼き込みは店ごとに `kitchen_orders` を INSERT する（今の `routers/bento/internals.ts:1999-2000`）。止めた店の 1 行で落ちると tx ごと巻き戻り、同じ日のほかの店への発注も出ない。§6 の既定「締め切った注文は店に送る」にも反する
    - 振り分けの関数には管理者の手動の上書き（`overrides`・`apps/bento/allocation.ts:59,71`）の口があるが、今は本番のコードから渡す所が 0 件。上書きを使い始めるときは、このトリガの判定に上書きの先を足す
- 第 3 版の「行のテナントが持つ店なら通す」（と、その「行のテナント」を表ごとに出す表・第 3 版の点検 M1）は、店がテナントに属さないので要らない。判定は掲載中かだけになる
- トリガが通った後で店を止めても、すでに書いた行は残る。だから止めた後も取引のある発注元は読める。これはねらいどおりである
- 切り替えの migration で付けるとき、案 B で残す行がこの判定に外れないかを先に数える（残す店は `APPROVED` にし、公開していることを段階 2 で確かめる・§3-12）

#### 「新しい注文を止める」と「見えなくする」を分ける

| 操作 | 何が起きるか | どう作るか |
|---|---|---|
| 店を止める（`SUSPENDED`・運営） | カタログと QR から消える。新しい注文を受けない。発注元はすでに取引のある店を読める | `kitchens.status` を変えるだけ。`publishedAt` は触らない |
| 店が自分で非公開にする | 同上 | `publishedAt` を null にする |
| 締め切った注文 | 店に送る（§6 の既定） | 上の `kitchen_orders` のトリガ |

- 新しい注文を受けるかの判定 `canUseKitchenForDropOff`（今の `apps/bento/supplier-access.ts:37-50` の `canUseSupplierForDropOff`）は、**「掲載中か」だけ** にする。今の「自分のテナントの店なら `publishedAt` を見ない」（`:42-44`）は、店がテナントに属さないので消える。配達エリアの判定（`:46-48`）は残す
  - 第 3 版の「段階 2〜7 の自テナントの条件」「段階 7 で `TENANT` か `APPROVED`」（第 3 版の点検 M8）は、持ち主の種別が無いので要らない
  - その代わり、**店がカタログに出ていなければ、どの発注元も新しい注文ができない**。今は「自分のテナントの店なら非公開でも注文できる」ので、非公開のまま身内で使っている店がありうる。案 B で残すトライアルの店が非公開なら、段階 2 で公開してもらう（§3-12）
- `publishedAt` で「見えるか」を決めている所を、全部「掲載中か」に替える。`rg -n publishedAt backend/src`（テストと生成物を除く）で、次の所が `publishedAt` を見て「見える」としている（行は今のコード・第 3 版で確かめた）

| 所 | 今の判定 |
|---|---|
| `routers/bento.ts:2064`（カタログの一覧） | `where: { publishedAt: { not: null } }` |
| `routers/bento.ts:541-543`（品目を見せるか） | `tenantId === 今のテナント \|\| publishedAt !== null`（`bento.menuItem.*` と一緒に消える見込み・§5 の 8） |
| `routers/bento/internals.ts:1740-1742` | 同上 |
| `routers/bento/internals.ts:624`、`bento.ts:2545`、`bento-guest.ts:188` | `publishedAt` を読んで `canUseSupplierForDropOff` に渡す |

- 判定は DB の関数 `bento_kitchen_is_listed` を 1 つの正にする。アプリ層は、店の id の束を渡して掲載中の id を返す手助けの関数（`$queryRaw` で関数を呼ぶ）を 1 本だけ持ち、上の所はそれを使う。漏れが無いことを、`publishedAt` を「見えるか」に使う所を数える静的なテストで固定する（§5 の 16）

#### 写真の配信（認証なし）

- 今の配信は `/api/bento/menu-image/<tenantId>.<publicKey>` で、写真の行のテナントの文脈を `setTenantLocal` で張って引く（`bento-menu-image.ts:6-13`）。写真の表から `tenantId` が消えるので、この形は使えなくなる
- **認証なしの経路で kitchen の文脈を張らない**。kitchen の文脈は、店の側の 6 表の書き込みと受注の 9 表の読み取りを一度に開くためである
- 代わりに、`publicKey` だけを受けて写真の行を返す定義者権限の関数を 1 本置く。返すのは、品目が削除されていない写真だけ
  - 「店が掲載中か」は条件に入れない。入れると、「お店を始める」の前（`DRAFT`）の店が自分のメニューの写真を見られない。今の配信も掲載を見ていない（`bento-menu-image.ts:86-88`）。秘密は 24 バイトの乱数の `publicKey`（`:7-8,39`）
- 新しい URL は `/api/bento/menu-image/<publicKey>`。**古い形の URL（`<tenantId>.<publicKey>`）も受け、点の後ろの `publicKey` だけで引く**（テナントの部分は見ない）。案 B で残す店の写真の URL が、送ったメールや開いたままの画面に残っていても切れない。秘密は `publicKey` なので、テナントの部分を見なくても弱くならない
- レート制限は今の 3 方針（IP・鍵・全体・`bento-menu-image.ts:18-22`）をそのまま使う

#### アプリ層の判定

- `assertShopMember`（`internals.ts:539-556`）の後継は **作らない**
  - 弁当屋の procedure は、店の id を入力で受けない。店は `ctx.kitchenId`（アカウントの行から引いたもの）だけである
  - 品目・サイクルなど行の id を受ける procedure は、RLS に加えて `where` に `kitchenId: ctx.kitchenId` を入れる（二重にする）。どの procedure が入れるかは網羅のテストで数える（§3-6）
- `p()`（`internals.ts:1512-1518`）と `shopPerm` は、注文する側（発注元）だけのものに戻す。店とメニューを書く `p("bento.supplier.*")`・`p("bento.menuItem.*")` は手続きと一緒に消える

#### 静的なガード（`rls-activation.test.ts`）を GUC ごとに書き直す

今のガードは、`rls.ts` の `set_config` がちょうど 2 か所で、どちらも `'app.current_tenant_id'` であることを固定している（`rls-activation.test.ts:120-140`）。kitchen の GUC を足すと赤になり、緩めると「値を固定値にする変異」を見逃す。

- GUC ごとに、`set_config` の場所の数・設定名・プレースホルダ・`is_local=true` を固定する
- 「相手の GUC を空にする」呼び出しも形で固定する
- `setKitchenLocal(` の呼び出し元を許可リストで固定する（定義のファイル、弁当屋の context、段階 4 の `onboarding` の router）。`app.current_operator_id` を張ってよいのは、段階 4 の `ops.kitchen` の router だけ。写真の配信はどちらも呼ばない
- `baseDb` / `baseTx` の許可リストは増やさない

#### 運営が店を読む（`kitchens_operator_read`・段階 4）

- `ops.kitchen.list` / `get` は文脈の無い db で動く（`trpc.ts:257-281`）。`kitchens` は全開にしないので、このままでは 0 行になる
- そこで、SELECT だけの policy `kitchens_operator_read` を足す: `bento_current_operator_is_active()`。`kitchen_accounts` にも同じ条件の SELECT を足す。運営の UPDATE の policy はどちらにも置かない。運営が書くのは、状態・写真の枠・アカウントの停止を変える定義者権限の関数だけ（§3-6）
  - `bento_current_operator_is_active()` は定義者権限の関数。`app.current_operator_id` の GUC を読み、`platform_operators` に有効な行があるときだけ true を返す。kitchen の GUC とテナントの GUC が空でなければ false
  - 第 3 版の「`SELF` の店だけ」は、どの店も同じ種類になったので外した。運営はすべての店を読める

#### テスト

- RLS を確かめる実 DB のテストは、**`atlas_app` のロールで** 接続して走らせる。所有者で接続すると RLS を素通りして、緑のまま本番で壊れる（`20260804120000_rls_app_role/migration.sql:5-8`）。前例は `rls-anchor-invitation.db.test.ts` と `test-support/app-role-login.ts`
- 確かめること
  - テナントの文脈から、店の側の 6 表に書けない（INSERT・UPDATE・DELETE のどれも 0 行か落ちる）。工事会社は店もメニューも作れない（B）
  - 別の店の受注・品目・進み具合が読めない、書けない（kitchen の文脈）
  - 品目の `kitchenId` に他の店を入れると落ちる（kitchen の文脈）
  - 状態の列を `atlas_app` から書き換えると落ちる。INSERT で `APPROVED` の店を作れない。状態を変える関数と所有者からは書ける
  - `APPROVED` でない店はカタログに出ない。`publishedAt` を立てられない
  - 止めた店を、取引のある発注元は読める。新しい注文は入らない。締めの前に止めた店の注文も、締めの焼き込み（`kitchen_orders` の INSERT）が通る
  - 拠点の既定でも QR でもなく、明細の品目だけで参照される店を、締めの前に止めた（または非公開にした）後も、月の注文書の宛先・振り分けの下見・月の集計で、店の名前が引ける
  - kitchen の文脈で、その店が届けない届け先（そのサイクルの自店ぶんの明細がある注文の拠点でも、自店の PAID のゲスト注文の拠点でもない所・別のテナントの拠点）に `kitchen_deliveries` を書くと落ちる
  - kitchen の文脈で、品目がすべてほかの店のものの注文は、拠点の既定がその店でも、`orders`・`order_cycles`・`drop_off_points` に見えない
  - `kitchen_orders` に、そのサイクルの注文から導かれない店の行を書くと落ちる
  - 発注元が、掲載中でない店の id を `drop_off_points`・`guest_qrs`・`order_lines`・`guest_order_lines` に書くと落ちる
  - kitchen の文脈で、同じ注文に入ったほかの店の `order_lines` が 0 行（明細の単位の読み取り）
  - テナントの文脈での受注の読み取りが、切り替えの前と同じ行を返す（9 表・発注元の側）
  - `setTenantLocal` の後に `setKitchenLocal` を呼ぶと、テナントの GUC が空になる（逆も）
  - 文脈の無い `atlas_app` の接続から、`kitchen_accounts`・`kitchens`・`kitchen_signups` が 0 行。kitchen の文脈から、ほかの店のアカウントが読めず、自分の行の `authSub`・`kitchenId`・`role`・`disabledAt`・`deletedAt` を書き換えられない
  - `anon`・`authenticated` のロールがある環境で、新しい表が読めず、新しい定義者権限の関数を呼べない。この環境は、migration を当てる前に `CREATE ROLE anon NOLOGIN; CREATE ROLE authenticated NOLOGIN;` を作った DB とする（手元と CI の DB にはロールが無い・§3-2）。`ci-local.sh --db` でも同じにする
  - 切り替えの migration を当てた DB で、`pg_proc.prosrc` に `supplier` を含む `public` の関数が 0 本、`pg_policies` の `qual` と `with_check` に古い関数の名前と古い表・列の名前が 0 件（第 3 版の「M3 に入る条件」を切り替えの検査にした）
  - 運営の GUC で店が読める。`platform_operators` に無い id では読めない（段階 4）
  - 運営の関数でアカウントを止めると、そのオーナーは弁当屋の API に入れない。kitchen の文脈からは止められず、解けない（段階 4）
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
- **段階 4 で登録を開く（`signUp`・`onboarding.createAccount`・「お店を始める」）前に、#1086 が本番に入っていること** を、登録を開く条件にする（§4）。弁当屋の登録は管理の API で auth ユーザーを作るので、sub を作る口が 1 つ増える。今ある穴をふさいでから口を増やす
  - **登録の口は `signUp` だけではない**（第 4 版で足した）。公開サインアップが開いているので、sub を持つ人は誰でも `onboarding.createAccount` を呼べ、「お店を始める」で自動で認められてカタログに出られる。だから `onboarding.createAccount` と `account.submit` も、`signUp` と同じく #1086 と運営が店を止める道具（§5 の 41）の後に出す。切り替え（段階 3）の時点では、どれも載せない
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
  - 手元の GoTrue では、invite の型のトークンで verify すると、誰もパスワードを決めていないのに `encrypted_password` に bcrypt の値が入る。だから `verifyOtp` の直後に、同じ画面で `updateUser({ password })` まで済ませる。パスワードを決めずに離れた人は、知らないパスワードのまま確認済みになる。その人は `/kitchen/forgot` から決め直す（§5 の 46）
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

- **この移動（§5 の 25）と frontend の `lint:arch` の柵（§5 の 26）は、統合ブランチに入れず、切り替えより前に main へふつうの PR で出す**（第 4 版の点検で直した。前は「統合ブランチの中で行う」としていた）
  - 理由: 移動は工事側の画面全体の組み替え（root layout を 2 つにする・404 の受け方を変える）で、DB に依らない。切り替えの束に入れると、漏れ（`[...rest]` の置き場所の誤りで既存の URL が 404 になる、`AuthBootstrap` や `globals.css` が一部の画面に載らない）が、弁当と一緒に「前へ直す」ことになり、直しの CI とデプロイが終わるまで工事側が壊れたままになる。統合ブランチの PR では E2E が回らない（`ci.yml:39`）
  - 単独で出せば、工事側だけの変更として、壊れたら Vercel の instant rollback で戻せる
  - トライアルの間に main の `app/bento/` の場所が動く。中身は変えないので弁当の動きは変わらない。トライアルの直しの PR は新しい場所で書く。統合ブランチは main の取り込みで移動を受け取る
  - 出す前に、工事側の画面（案件・工程・手配・チャット・メンバー）と弁当の画面（発注元・QR）を目で見る。出した後に nightly の E2E が緑であることを見る

#### 弁当屋の画面の中身（`src/kitchen/`）

| 置くもの | 中身 |
|---|---|
| `src/kitchen/tokens.css` | デザインの token（色・字・余白を CSS の変数で）。`:root` に `color-scheme: light` を置く。ダークは作らない。値はひとまず仮に置く。見た目の設計は §5 の 2 |
| `src/kitchen/ui/` | 弁当屋専用の部品（ボタン・入力・表・ダイアログ・枠）。Atlas の `src/ui/` は使わない |
| `src/kitchen/auth/` | 弁当屋の Supabase のクライアントとセッション。`createClient` の `auth.storageKey` に別の名前（例: `hirutasu.auth`）を渡す（`storageKey` は手元の `@supabase/auth-js` 2.110.8 の型 `frontend/node_modules/@supabase/auth-js/dist/module/lib/types.d.ts:37` にある）。だから、同じ origin でも Atlas のログインと混ざらない。`/kitchen/welcome` は URL からセッションを読まない（`detectSessionInUrl` は false のまま）。ボタンを押したときに `verifyOtp` でセッションを作る（§3-4） |
| `src/kitchen/trpc/` | `/api/kitchen/trpc` に当てる tRPC のクライアント。型は backend の `KitchenRouter` から導く。`x-tenant-id` は付けない |
| `src/kitchen/<画面>/` | 受注・その日・メニュー・お店の情報などの部品 |

- 今の `core/bento` の店の部品（`ShopConsole`・`ShopDayView`・`ShopDropOffView`・`ShopDailyMenu`・`MenuImportDialog` など）は **持っていかない**。統合ブランチの最初のほうで消し（§5 の 5）、弁当屋の部品として作り直す。新しい部品は最初から新しい名前で作る（`src/kitchen/` の中なので、`Kitchen…` の接頭辞も付けなくてよい）
  - 古い部品と新しい部品が同じ時に動く期間は無い。切り替えの前の本番は古い部品だけ、後は新しい部品だけである。第 3 版の「段階 5〜7 は並べて動かす」は無くなった
  - 進み具合のボタン（#1058）は、トライアルのために作った見た目（伝票と朱の判子の案・すっきり版）を新しい部品で作り直す。弁当屋が切り替えの後に戸惑わないよう、手順の並びは変えない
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

| 画面 | 中身 | 段階 |
|---|---|---|
| 受注（ホーム） | その日の受注・次のお弁当の日 | 1 |
| その日の画面と届け先 | 今の `/bento/shop/orders/[cycleId]` にあたる。作る数を確かめた・作り終えた・届けた | 1 |
| メニュー | 品目・写真・日替わりの月表 | 1 |
| お店の情報と配達エリア | 今の店モードの `ShopProfileSection` と `PublishingPanel` にあたる | 1 |
| お店の状態 | 準備中（`DRAFT`）・公開中・止めている。止められたときは、運営に連絡する先を出す | 4 |

- 店の選択は無い。1 つのアカウントは 1 店を指す（§3-1）
- 段階 1 の画面は、案 B で残すトライアルの店が切り替えの翌日から使うのに要る分である。登録の画面（`/kitchen/register`・`/welcome`・`/start`・`/forgot`）と状態の画面は段階 4

#### ログインした後の行き先

- `/kitchen/login` でログインしたら、弁当屋の `me` を呼んで、次のように送る
  - 弁当屋のアカウントがある → `/kitchen`（状態に合わせた画面）
  - アカウントが無い → 段階 1〜3 は「準備中です。お店を始めるには運営に連絡してください」の画面。段階 4 からは `/kitchen/start`（店の名前・発注メールの宛先・氏名・電話を入れて、店とアカウントを作る・§3-7）
- Atlas の `LoginForm.tsx`・`app/page.tsx`・`ClaimForm.tsx` は **変えない**。Atlas は弁当屋を知らないままにする
  - 弁当屋だけの人が Atlas の `/login` に入ると、`/claim` へ送られる（`LoginForm.tsx:142-147`）。コードが無いので先へは進めない。今の「招かれていない人」と同じ動きで、漏れは無い

#### 発注元の画面から外すもの（段階 1・統合ブランチ）

- `deriveConsoleModes` の店のモード（`console-mode.ts:55-70`）と、店かどうかをデータの有無から決める判定（`:63`）
- `BentoConsole` の `ModeSwitch`（`BentoConsole.tsx:179,199-221`）
- 「この画面は発注元用です」の出し分け（`app/bento/manage/page.tsx:15` ほか）
- ナビの「店として」のグループ（`BentoNav.tsx:107-110`）
- `useBentoRole` の店（今の `supplierShop`・`useBentoRole.ts:59`）と、`BentoDashboard` の受注のカード（`BentoDashboard.tsx:221-400`）
- `/bento/manage/masters` の店モード（`app/bento/manage/masters/page.tsx:26-41`・`manage-routes.ts:21-24`）と、発注元が取引先の店を登録・編集する部品（`BentoSupplierSection` ほか）
- `/bento/shop*` は `/kitchen` へ転送する（ブックマークと開いたままのタブのため）
- **発注元が店を選ぶ所は、カタログ（`bento.catalog.list`・掲載中の店だけ）からだけにする**（§5 の 6）。拠点の既定の店、QR を出す店、ゲストの上限を決める店のどれも同じ。型（今の `BentoSupplier`・`core/bento/types.ts:7`）は、`shop.*` でなく `catalog.list` の出力から導く

### 3-6. API

#### 弁当屋の router（`/api/kitchen/trpc`）

| 名前空間 | 中身 | procedure の種類 | 今の procedure | 段階 |
|---|---|---|---|---|
| `me` | ログインしているか・アカウントがあるか・店の状態 | sub だけ | — | 1 |
| `order.*` | 受注・履歴（閲覧の監査） | オーナー | 今の `shop.orders` / `shop.history` | 1 |
| `progress.*` | 進み具合（確かめた・作り終えた・届けた・取り消す） | オーナー | 今の `shop.progress.*` | 1 |
| `menu.*` | 品目・写真・日替わり | オーナー | 今の `shop.menu*` / `shop.dailyMenu*` | 1 |
| `profile.*` | お店の情報・配達エリア・発注メールの宛先・公開の切り替え | オーナー | 今の `bento.supplier.{update,updateProfile,setDeliveryAreas,setPublished}` | 1 |
| `signUp` | メールを受けて、登録のメールを送る（§3-4） | 公開 | — | 4 |
| `onboarding.createAccount` | 店（`DRAFT`）とオーナーのアカウントを作る | sub だけ | — | 4 |
| `account.*` | オーナーの情報の更新・「お店を始める」 | オーナー | — | 4 |

- router が別なので、名前に `kitchen.` を付けなくてよい。docs では「弁当屋の `profile.*`」のように書く
- その日の日付は、テナントで絞る `cycle.list` に頼らず、`order.history` から引く。今もそうしている（`ShopOrderDetail.tsx:58`）
- どの procedure も、店の id を入力で受けない（§3-3「アプリ層の判定」）
- `onboarding.createAccount` と `account.submit` は、`signUp` と同じく登録の口である。公開サインアップが開いているので、sub は誰でも持てる（§3-4）。だから段階 4 で、#1086 と運営の道具の後に出す

#### 弁当屋の procedure（3 種類）

弁当屋の側は、tRPC の instance を別に作る（`server/kitchen/trpc.ts`）。Atlas の `enforcedProcedure` に scope を足す案も、Atlas の `t` を共有する案も採らない。entitlement（`trpc.ts:93-100`）と監査の tenantId（`trpc.ts:133`）がテナント前提で、core の中心を分岐させることになるうえ、§3-4 の柵が書けなくなるからである。

| 種類 | 通す条件 | 使う所 | 段階 |
|---|---|---|---|
| `kitchenIdentityProcedure` | 検証済みの sub がある | `me`、`onboarding.createAccount` | 1 |
| `kitchenProcedure({ kitchenRole, auditAction })` | 下の 5 つ | ほかのすべて | 1 |
| `kitchenPublicProcedure` | 何も確かめない。レート制限だけ | `signUp` だけ | 4 |

`kitchenProcedure` のミドルウェアが順に行うこと:

1. 認証（アカウントが無い・`disabledAt` が入っている、なら UNAUTHORIZED）
2. kitchen の文脈を張る（`withKitchenContext`・`runInKitchenTransaction`）。張った後で店の行を読み、消えていれば UNAUTHORIZED
3. ロール（いまは `OWNER` だけ）
4. 監査を `kitchen_audit_logs` に書く。業務の tx の中で書く経路（今の `auditInTx` の考え方・`trpc.ts:105-111,133-139`）も、同じ形で持つ。受注やゲストの届け先を読む操作は、閲覧として書く（S-5）
5. 監査の書き込みに失敗したら、テナントと同じマーカーとアラートの口（`audit-alerting.ts`）へ流す

- 止めた（`SUSPENDED`）店のオーナーも入れる。受注の確認と届けたは続けられる（締め切った注文は届けるため）。止めた店でできないのは、公開と「お店を始める」だけ（§3-7）
- レート制限は、アカウントがあればアカウントの単位、無ければ IP の単位で数える（Atlas の `context.ts:229-235` と同じ考え）
- `ModuleEntitlement` は弁当屋の側では使わない
- 共有してよいもの: `server/errors.ts`（`appError`）、`server/rls.ts` の kitchen の関数、`server/audit-alerting.ts`、`platform/*`、`apps/bento/*`（純関数）。router の中の手助けの関数（`routers/bento/internals.ts` など）は共有しない。要るものは `apps/bento/` か `server/bento-*.ts` へ降ろしてから使う

#### 弁当屋の router の網羅の検査

Atlas の `enforce-coverage.test.ts` は `appRouter` だけを走査する。弁当屋の router は載らないので、Atlas の検査は変わらない。代わりに、弁当屋の router に同じ検査を作る。

- すべての procedure が、上の 3 種類のどれかを使う
- 公開の procedure は段階 4 で `signUp` の 1 件だけ（件数を固定する）。条件は Atlas の公開の許可リストの条件（`enforce-coverage.test.ts:23-37`）に合わせる
- `kitchenProcedure` の宣言の `auditAction` と、記録の照合（Atlas の `audit-in-tx-coverage.test.ts` と同じ考え）
- 入力に `kitchenId`（と、`supplierId`・`shopId` のような店を指す名前）を持つ procedure が 0 件であること

#### Atlas の側（発注元）に残すものと消すもの

| 今の手続き | 第 4 版 | 理由 |
|---|---|---|
| `bento.shop.*`（16 本） | **消す**。弁当屋の router の `order.*`・`progress.*`・`menu.*` に替わる | Atlas の User を店のログインにする経路 |
| `bento.supplier.{addMember,members,removeMember}` | **消す** | `SupplierMember` と一緒に消える |
| `bento.supplier.{create,update,softDelete,list,setPublished,setDeliveryAreas,updateProfile}` | **消す**。店の側の分は弁当屋の `profile.*` に替わる | B（工事会社は店を作れない・直せない） |
| `bento.menuItem.*`（6 本）・`bento.dailyMenu.*`（2 本） | **消す**。弁当屋の `menu.*` に替わる | B（メニューを直せない） |
| `bento.catalog.list` | **残す**。発注元が店を選ぶ唯一の一覧にする | B（カタログから選ぶ） |
| `bentoGuestAdmin.capacity.set` の権限と監査の鍵 `bento.supplier.setGuestCapacity` | 鍵を `bento.kitchen.setGuestCapacity` にする。入力の `supplierId` も同じ PR で `kitchenId` にする | 監査の targetId は入力の `<target>Id` から引く（`core/audit/map.ts:133-137,205-210`）ので、片方だけ替えると番兵の値になる（第 3 版の点検 M4・M9） |
| `bento.channel.*`・`dropOffPoint.*`・`cycle.*`・`order.*`・`dispatch.*`・`orderSheet.*`・`billing.*`・`setting.*`・`nonBusinessDay.*`・`bentoGuest*.*` | 残す（名前の中の supplier だけ改名） | 発注元の手続き |

- 本数は `.claude/scripts/appRouter-procedures.json` の数え: `bento.*` 75 本のうち、消すのは `shop` 16・`supplier` 10・`menuItem` 6・`dailyMenu` 2 の 34 本。`appRouter` の 151 本は 117 本になる見込み（`procedures-snapshot.test.ts` を直す・§5 の 7・8）
- 運営（`ops.*`）は店を作らない。運営の手続きは次の節

#### 運営が店を止める・見る（Atlas の側・運営のレルム・段階 4）

**当面、確かめる人は置かない**（user の判断・2026-11-27）。確かめない代わりに、後からの守りとして次の 2 つを置く。営業の担当と運営の担当は同じ人たちなので、どちらも運営のレルム（`ops.*`・`operatorProcedure`）で扱う。

- **止める・再開する**: `ops.kitchen.suspend` / `ops.kitchen.resume`（`operatorProcedure`）。止めたときの注文の扱いは §6 の既定のとおり（締め切った注文は店に送り、新しい注文だけ止める・§3-3）
- **見る**: `ops.kitchen.list`（登録の新しい順）/ `ops.kitchen.get`（オーナーの氏名・電話を復号して返す）。閲覧も監査する（S-5）。読むのは `kitchens_operator_read`（§3-3）
- **写真の枠を変える**: `ops.kitchen.setPhotoQuota`
- **オーナーのログインを止める・戻す**: `ops.kitchen.disableAccount` / `ops.kitchen.enableAccount`（第 4 版の点検で足した）。中身は定義者権限の関数 `kitchen_operator_set_account_disabled`（運営の GUC を確かめる・`kitchen_audit_logs` に同じ tx で書く）。止めた店（`SUSPENDED`）のオーナーも受注を読める（上の「弁当屋の procedure」の決め）ので、不正な店から受注・届け先の住所と申し送り・ゲスト注文を取り上げるには、これで `disabledAt` を入れる。店を止めるのとアカウントを止めるのは別の操作にし、両方を止めたときは、締め切った注文を店がもう届けられない。その注文は運営が発注元に連絡して片付ける（runbook に書く）
- **当面は画面を作らず、運営のスクリプトで呼ぶ**（`prisma/scripts/kitchen-ops.ts`）。今の開設（`provision-tenant.ts`）と同じく、`appRouter` の caller で `ops.*` を本番と同じ経路で呼び、オペレーターは `--operator-user` か、有効な `PlatformOperator` から決める（`provision-tenant.ts:59-60`）
- `ops.kitchen.*` は tx の中で運営の GUC（`app.current_operator_id`）を張る。状態を変える関数と `bento_current_operator_is_active()` が、それを読んで `platform_operators` に有効な行があるかを確かめる
- 監査は 2 つに書く: 運営の操作として `PlatformAuditLog`（`operatorId` がある・`schema.prisma:769-771`）と、店の監査として `kitchen_audit_logs`（`actorKind=OPERATOR`）
- `ops.*` は今のレルムの検査（`enforce-coverage.test.ts:99-105`）で「`operatorProcedure` 必須」になっている。足すのは `ops.kitchen.*` なので、検査は変えなくてよい
- **新しい弁当屋が「お店を始める」を押したら、運営に知らせる**: 業務メールを 1 通送る（Resend・`platform/mail`）。本文は店の名前・日時と、`kitchen-ops.ts get <id>` で引くための id だけ。オーナーの電話・メールは載せない（PII を業務メールに載せない・`tech-stack.md:93`）。宛先は env で持つ（今のアラートの `ALERT_EMAIL` とは分ける）。送れなくても止めない。送れなかったことはマーカーとアラートの口に流す

**後で確かめる仕組みを入れるとき**（今回は作らない）

- `ops.kitchen.*` に判定（承認・差し戻し）を足し、運営のレルムで扱う。初めの状態を `PENDING_REVIEW` に変える（§3-7 の申請の関数を差し替える migration 1 本）、`ops.kitchen.approve` / `reject`、確かめる画面、確かめる人が中身（店・メニュー）を読むための読むだけの手段。受注の 9 表は開かない
- 自動で認めた期間の店（`approvedVia='AUTO'`）を、そのまま認めておくか確かめ直すかは、そのときに決める

### 3-7. 開設（登録 → 自動で認める → 公開・段階 4）

#### 流れ

1. `/kitchen/register` でメールを入れる → `signUp`（§3-4）
2. 届いたメールのリンクから `/kitchen/welcome` でパスワードを決める
3. `/kitchen/start` で店の名前・発注メールの宛先・氏名・電話を入れる → `onboarding.createAccount`
   - 店（`DRAFT`）とオーナーのアカウント（`OWNER`）を同じ tx で作る。店の id を先に作り、`setKitchenLocal` を張ってから INSERT する。`kitchen_audit_logs` にも同じ tx で書く
   - 発注メールの宛先を入れさせるのは、`notifyEmail` が NOT NULL だからである（`schema.prisma:819`）。既定はログインのメールにしない。弁当屋の側は sub しか読まない（§3-4）
   - `authSub` が部分一意なので、1 つのログインで作れる店は 1 つだけ
   - レート制限は sub の単位
4. お店の情報とメニューを作る → 「お店を始める」を押す（`account.submit`）
   - 最低限そろっているかを純関数で見る（案: 店の名前・発注メールの宛先・電話・配達エリア・品目 1 つ以上）。足りなければ押せない
   - **ここで `APPROVED` になる**（自動で認める）。運営に知らせが届く（§3-6）
5. 店が公開を切り替える（出す・引っ込めるのは店が自分で）

- 既に Atlas のアカウントを持つ人は、1 と 2 を飛ばす。`/kitchen/login` で今のパスワードで入り、3 から始める
- 電話番号は連絡のための控えで、SMS では確かめない。営業（＝運営）が後から電話をかける（§6 の既定）。名寄せにも使わない（§3-1）

#### 状態

`kitchens.status` は次の 5 つ。**列も値も最初から持つ**（段階 1 の切り替えで足す）。後で確かめる仕組みを入れるときに、enum と列を足さずに済むようにするためである。

| 状態 | 意味 | 当面 |
|---|---|---|
| `DRAFT` | 登録したが、まだ「お店を始める」を押していない | 使う |
| `PENDING_REVIEW` | 確認待ち | **使わない**（後で確かめる仕組みを入れるときの初めの状態） |
| `APPROVED` | 認めた | 使う（自動で認める。案 B で残す店は運営が認めた扱い） |
| `REJECTED` | 差し戻し | **使わない** |
| `SUSPENDED` | 止めている | 使う（運営が止める） |

- 列: `status`・`submittedAt`・`approvedAt`・`approvedVia`（`AUTO` / `OPERATOR`）・`suspendedAt`・`suspendReason`
- 遷移は純関数で決め、テストで固定する
  - 店が行う: `DRAFT` → `APPROVED`（「お店を始める」・自動で認める）
  - 運営が行う: `APPROVED` → `SUSPENDED`、`SUSPENDED` → `APPROVED`
  - 後で確かめる仕組みを入れたら: 店 `DRAFT` / `REJECTED` → `PENDING_REVIEW`、運営 `PENDING_REVIEW` → `APPROVED` / `REJECTED`。純関数の表に足すだけ

#### どこで認めるか

- 状態の列は、アプリのロールから直接書けない（§3-3「状態の列を守る」のトリガ）
- 状態と写真の枠を変えるのは、定義者権限の関数 3 本だけにする。**誰が動かしたかを引数で受けない**（第 2 版の点検 M1）
  - `kitchen_submit(kitchenId)`: 店の「お店を始める」。`app.current_kitchen_id` が `kitchenId` と一致しなければ止める。**当面は `DRAFT` → `APPROVED`（`approvedVia='AUTO'`）にする**。後で確かめる仕組みを入れるときは、この関数を `DRAFT` / `REJECTED` → `PENDING_REVIEW` にする migration に差し替えるだけでよい。呼ぶ側（`account.submit`）は変えない
  - `kitchen_operator_set_status(kitchenId, toStatus, reason)`: 運営の止める・再開。`app.current_operator_id` の GUC を読み、`platform_operators` に有効な行があり、かつ kitchen の GUC が空でなければ止める（店が自分で再開できないように）
  - `kitchen_operator_set_photo_quota(kitchenId, quota)`: 運営が写真の枠を変える。照らし方は上と同じ。`photoQuota` は守る列なので、kitchen の文脈から自分の枠を上げられない
  - どれも、遷移が許されることを確かめ、`kitchen_audit_logs` に同じ tx で書く（`actorKind` は `ACCOUNT` / `OPERATOR`）
  - 3 本の関数を呼んでよいファイルを、静的なガードで固定する
- 認めるのを DB の関数に置く理由: 自動で認めるのをアプリ層だけにすると、後で確かめる仕組みを入れるときに、アプリ層のどこかで `APPROVED` を書く経路が残りうる。DB の関数 1 本に閉じておけば、差し替えるのはそこだけになる

#### できることと状態の関係

- メニューとお店の情報は、`DRAFT` の間も書ける（「お店を始める」の前に用意するため）
- `publishedAt` を立てられるのは `APPROVED` のときだけ。アプリ層で止め、DB のトリガでも止める（§3-3）
- カタログに出るのは、`APPROVED` かつ `publishedAt` があるときだけ。DB の関数で判定する（§3-3）
- 止めた（`SUSPENDED`）ときは、状態を変えるだけにする。`publishedAt` は触らない
- 店を足す操作は無い。1 つのアカウントは 1 店（§3-1）

#### 写真の枠

写真は共有の Postgres に bytes で持ち、上限は今テナントごとに 500 枚 × 1MB（`routers/bento/menu-image.ts:44-52`）。自分で登録できると、店を作るたびに枠が増え、DB のディスクを埋められる。

- 枠と advisory lock の鍵を、店ごとにする（今はテナントごと・`menu-image.ts:95-105`）。鍵の文字は `menu-image-quota:kitchen:<kitchenId>` にする。古いコードと同時に動く時間が無いので、第 3 版の「鍵の形を変えない」は要らない。テナントの id と店の id が同じ文字にならないよう、`kitchen:` を挟む
- `kitchens.photoQuota` が null なら既定にする。既定は、自動で認めた店（`approvedVia='AUTO'`）は小さい枠（案: 50 枚）、運営が認めた店（`OPERATOR`・案 B で残す店）は今と同じ 500 枚。運営がスクリプトで上げられる（`ops.kitchen.setPhotoQuota`）
- 全体の上限を設ける（案: 全店の写真の bytes の合計）。超えたら新しい写真を断り、運営に知らせる
- 写真を上げる操作に、店の単位のレート制限を掛ける
- 数は案で、根拠は無い。実装の Issue で決める

### 3-8. 代理登録の店は作らない

- 工事会社のテナントに作る「メールだけの店」（第 3 版の `ownerKind='TENANT'`・§3-8 の K1〜K3）は作らない（C）。持ち主の種別の列も作らない
- 今の本番にある代理登録の店（あるかは **未確認**・`docs/app-bento.md:170` と `docs/runbook-tenant-onboarding.md:153-154` が食い違う・`runbook-bento-walkthrough.md:55`）は、D でほかのサンプルと一緒に消す（§3-11）
- ログインしない町の弁当屋にメールだけで発注する使い方は、無くなる。そういう店とは、店にログインを作ってもらえば取引できる（発注メールは今までどおり `notifyEmail` に届く）
- 案 B で残すトライアルの店が代理登録の店（発注元のテナントの `tenantId` を持つ店）だった場合も、切り替えで `tenantId` を落とせば、どこにも属さない店になる。ただしオーナーのアカウントを付けられる人が要る（§3-12 の「残す店の条件」）

### 3-9. お金（Stripe Connect）の入る余地

- 作らないが、余地として次のことを守る
  - 口座の情報を持つのは **店（kitchen）** の単位にする。後で `kitchen_payout_accounts`（`kitchenId`, `stripeAccountId`, 状態）のような表を足せば済む形にしておく
  - オーナーのアカウント・発注元のテナントの列にはしない
  - 2 店以上を持つ弁当屋のために「会社」の表を足したら、口座を会社の単位に移すかをそのときに決める（§3-1）
- ⚠️ **今の決定と食い違う**: `docs/app-bento.md:502,509` は「Stripe Connect をやめ、拓斗のアカウントで直接受ける（2026-10-28）」としている。今の決済の売り手は `STRIPE_TENANT_ID` の 1 社に固定されている（`bento-guest-access.ts:46`）。どちらを正とするかは §6 の「この設計書の外」で決める。店がテナントに属さなくなっても、売り手（発注元のテナント）は変わらないので、この設計の切り替えは決済の流れを変えない

### 3-10. 改名（supplier → kitchen）

#### 何を改名し、何を消すか

第 3 版の数え（main `76d31a94` で `git grep`・追跡しているファイルだけ）を元に、第 4 版で「改名する」か「消す」かを分けた。消すコードの中の supplier は、改名せずにコードごと消える。

| 物 | 今の名前 | 第 4 版 | 根拠 |
|---|---|---|---|
| DB の表（8） | `suppliers`・`supplier_orders`・`supplier_order_lines`・`supplier_order_corrections`・`supplier_order_correction_lines`・`supplier_day_progress`・`supplier_deliveries` | **改名**（`kitchens`・`kitchen_orders`・`kitchen_order_lines`・`kitchen_order_corrections`・`kitchen_order_correction_lines`・`kitchen_day_progress`・`kitchen_deliveries`）。`ALTER TABLE … RENAME` で、行の id を残す | `schema.prisma:860,1092,1105,1123,1136,1161,1182` |
| | `supplier_members` | **消す** | `:876` |
| DB の列（12） | `supplierId`（`menu_items`・`supplier_orders`・`supplier_day_progress`・`supplier_deliveries`・`guest_qrs`・`guest_capacities`・`guest_orders`・`bento_monthly_sheet_dispatches`）、`defaultSupplierId`（`drop_off_points`）、`supplierOrderId`（`supplier_order_lines`・`supplier_order_corrections`） | **改名**（11）: `kitchenId`・`defaultKitchenId`・`kitchenOrderId` | `:867,884,965,992,1079,1098,1112,1147,1169,1234,1252,1286` |
| | `supplier_members.supplierId` | 表と一緒に消える | `:867` |
| 索引・制約（19・23） | 名前に supplier を含むもの | 残る列のものは **改名**（Prisma が作る既定の名前に揃える。例 `menu_items_supplierId_fkey` → `menu_items_kitchenId_fkey`）。`tenantId` の索引と `supplier_members` のものは消える | 第 3 版 §3-10（migrations の `CREATE INDEX`・`CONSTRAINT` を数えた） |
| RLS の policy（20） | 名前に supplier を含むもの | 店の読み取りの 11 本と、店の側のテナントの policy は **消して作り直す**（§3-3）。注文の側の `supplier_orders_tenant_isolation` ほか（本文はサイクルを見るだけ）は **改名** | §2-4・§3-3 |
| SQL の関数（8） | `bento_current_tenant_shop_ids` ほか | 7 本を **消して作り直す**（§3-3 の表）。`bento_cycle_owned_by_current_tenant` は触らない | §3-3 |
| Prisma のモデル（8） | `Supplier`・`SupplierOrder`・`SupplierOrderLine`・`SupplierOrderCorrection`・`SupplierOrderCorrectionLine`・`SupplierDayProgress`・`SupplierDelivery` | **改名**（`Kitchen…`） | `schema.prisma:815,1076,1096,1110,1127,1144,1166` |
| | `SupplierMember` | **消す** | `:865` |
| tRPC の手続き | `bento.supplier.*`（10 本） | **消す**（§3-6） | `.claude/scripts/appRouter-procedures.json` |
| auditAction | `bento.supplier.{create,update,list,delete}`・`bento.supplierMember.*` | **消す** | `routers/bento.ts:149,175,199,247,386,418` |
| | `bento.supplier.setGuestCapacity` | **改名**（`bento.kitchen.setGuestCapacity`・入力の `supplierId` と同じ PR） | `bento-guest-admin.ts:433`、`apps/bento/manifest.ts:94` |
| messageKey（5） | `bento:error.supplier.{duplicateName,inUse,invalidPrefecture,outOfDeliveryArea}`・`bento:error.dispatch.unresolvedSupplier` | **改名**（`bento:error.kitchen.*`・`…unresolvedKitchen`）。使う所が消えるもの（`inUse` など）は、改名せずに消す。文言は日本語（「弁当屋」）のまま | `routers/bento/internals.ts:43,61,63,66,69`、`frontend/src/platform/messages.ts:92-113` |
| マニフェストの招待ロール | `"SUPPLIER"` | **消す**（弁当屋は Atlas の招待で入らない）。保存済みの行は弁当のデータとして消す（下） | `apps/bento/manifest.ts:42` |
| コードの識別子（4,470 か所・152 ファイル） | supplier を含む名前 | 残るコードの分は **改名**、消すコードの分は消える。改名する数は、§5 の 9 の対応表で数え直す（**未確認**） | 第 3 版 §3-10 |
| 古い店の画面の部品（`Shop…`）と `bento.shop.*` | — | **消す**（§5 の 5・7）。改名しない | 第 3 版 §3-10 |

#### 改名しないもの

| もの | 理由 |
|---|---|
| migration のディレクトリ名と中身（`20260721140000_bento_supplier_member` ほか） | `_prisma_migrations` に名前で記録されている。変えると、適用済みでない migration として扱われ、本番の `migrate deploy` が落ちる |
| `.claude/fact-check/` | 着手前の記録で、その日の事実として残す |
| 監査ログの過去の行（`audit_logs.targetType` の `Supplier`・`SupplierMember`、`metadata.auditAction` の `bento.supplier.*`） | 監査の証跡は書き換えない（Critical Rules 3）。今、`targetType` で引くコードは 0 件（§2-10）。後で監査を読む画面を作るときは、`Supplier` と `Kitchen` を同じ物として扱う対応表を 1 か所に置く |
| advisory lock の値の形（`<cycleId>:<supplierId>` のゲストの上限・`bento-guest-capacity.ts:40`） | 値に supplier の語は無い。変数の名前だけ変える。値は店の id のままなので、切り替えの前後で同じになる |

#### 保存済みの招待ロール `"SUPPLIER"`

- `"SUPPLIER"` は `anchor_participants.role` と `anchor_invitations.role` に文字で入る（`schema.prisma:680` ほか）。読むのはマニフェストの宣言の照合（`platform/manifest/registry.ts:193`）だけ
- これらの行は弁当のチャネルのアンカーの行なので、D で消すデータに入る。案 B で残す発注元の行に `"SUPPLIER"` があれば、それも消す（切り替えの後は受けられない）。数は段階 2 の一覧で出す（**未確認**）
- 第 3 版の「両方を受ける時期を挟んで 3 手で替える」は要らない

#### 本番に出す順番（第 3 版の R1/R2 を 2 手にした）

1. **統合ブランチの中で、コードの名前を替える**（§5 の 9〜11）。Prisma のモデル名と field 名を新しい名前にし、`@@map("suppliers")`・`@map("supplierId")` で今の DB の名前を指す。差分が改名だけであることを、逆の置き換えで確かめる（下の「受け入れの条件」）
   - 置き換えは **スクリプトと対応表** で当てる。トライアルの間に main に入った直しを統合ブランチに取り込むときは、取り込んだファイルにスクリプトを当て直せば、名前の食い違いが解ける
2. **切り替えの migration で、DB の名前を替え、`@@map`・`@map` を外す**（§5 の 13）。同じマージで、コードと DB の名前が揃う

- 第 3 版の R1（コードの改名をトライアルの前に main へ出す）は、やめた。トライアルの間、main の弁当のコードを動かさないためである（§4）
- 第 3 版の R2（古い名前の view・写し合う列・関数の OID を保つ改名・M1〜M3 の凍結）は、やめた。どれも「新旧のコードが同じ DB を同時に引いても落ちない」ためのものだった。第 4 版は、切り替えの十数分だけ弁当が落ちることを受け入れる（§4）。その代わり、工事側に及ばないことをコードで確かめた（§2-11）

#### 切り替えの migration の形

切り替えの migration は 1 本にせず、役目ごとに分ける（同じマージで、名前の順に続けて当たる）。

| migration | 中身 | Issue |
|---|---|---|
| `…_kitchen_switch_1_drop` | 店の読み取りの policy 11 本・店の側のテナントの policy とカタログの policy・`supplier_members_tenant_isolation` を落とす → 関数 7 本を落とす → `supplier_members` を落とす → 6 表の `tenantId` と、その索引を落とす | 13 |
| `…_kitchen_switch_2_rename` | 7 表・11 列・索引・制約・残す policy の名前を替える | 13 |
| `…_kitchen_switch_3_add` | 状態の enum と列（今の店を `APPROVED`・`OPERATOR` で埋める）、新しい関数（§3-3 の表と `bento_kitchen_is_listed`・取引のある店）、新しい policy、`REVOKE`・`GRANT` | 13 |
| `…_kitchen_switch_4_triggers` | 状態の列を守る・公開の・参照の列のトリガ | 14 |
| `…_kitchen_switch_5_accounts` | `kitchen_accounts`・`kitchen_audit_logs`・`kitchen_account_for_sub`・アカウントの id を守るトリガ | 15 |

- **やり直しで落ちない形にする**（第 3 版の点検 M6・第 4 版でも当てはまる）。`RENAME COLUMN`・`RENAME CONSTRAINT`・`ALTER POLICY … RENAME` には `IF EXISTS` が無く、2 回目は落ちる。改名の文はどれも `DO` ブロックでカタログを見てから流す（表は `pg_class` の `relkind = 'r'`、列は `information_schema.columns`、policy は `pg_policies`、制約は `pg_constraint`、索引は `pg_class` の `relkind = 'i'`、関数は `pg_proc`。古い名前があって新しい名前が無いときだけ流す）。落とすのは `IF EXISTS`、作るのは `CREATE OR REPLACE` か `DROP … IF EXISTS` の後の `CREATE`、enum は `EXCEPTION WHEN duplicate_object`
- Prisma は 1 本の migration を 1 つの tx で流す（`20260915120000_rooms_find_or_create_unique/migration.sql:14`・第 4 版の点検で未確認から外した）。だから 1 本の中で落ちれば、その 1 本はまるごと巻き戻る。それでも、SQL Editor で当て切る経路（`docs/runbook-production-env.md:129,132`）と手元のやり直しのために、部分適用からのやり直しで落ちない形にする（`.claude/rules/prisma-migration.md:9`）
- **どの切り替えの migration も、先頭で `SET LOCAL lock_timeout = '5s'` を置く**（第 4 版の点検で足した）。`order_cycles` などの policy の作り直しと、表と列の改名は ACCESS EXCLUSIVE の鍵を取る。古いアプリの弁当の tx（締めの cron の 1 サイクル 1 tx など）が表を掴んでいると、鍵の要求が待ち、その後ろに工事の案件の参加の読み取りが並ぶ（§2-11）。待ち続けずに落とし、やり直す（落ちたときの戻り方は §4）。`order_cycles` の policy の落とし・作り直しは、鍵を持つ時間を短くするため、1 本の migration の中で続けて行う
- `db-migrate` のジョブの上限は 10 分（`.github/workflows/db-migrate.yml:52`）。鍵を待って上限に届く形を作らないためにも `lock_timeout` が要る
- 付ける索引と制約の名前は、切り替えの後の `schema.prisma` から Prisma が作る既定の名前に揃える。`npm run db:drift-check` の差が 0 であることを、切り替えの前の検査にする（§5 の 36）
- **リポジトリの決まり（Expand-Contract・「1 本に追加と削除を混ぜない」）から外れる**。役目ごとにファイルは分けるが、同じマージで当たるので、古いコードは新しい DB で落ちる。外れる理由は §4、確かめてもらうのは §6
- 統合ブランチの間に main へ入る弁当の migration（トライアルの直し）は、ブランチに取り込み、切り替えの migration の日付をそれより後にする。マージの直前に日付を付け直す（§4 の「切り替えに入る条件」）

#### 受け入れの条件（改名の Issue）

- 差分が改名だけであること（§5 の 10・11）。新しい木に逆の対応表を当て、Prettier を掛けて、元の木と差が 0
  - **DB の名前を指す文字は、逆の置き換えの比較から外す**（第 3 版の点検 M5）。`@@map(…)`・`@map(…)` の引数、raw SQL の中の表と列の名前。足した `@map`・`@@map` の行の数は、§5 の 9 の許可リストで固定する（第 3 版の点検 L9）
  - DB の名前は、§5 の 9 の静的なテスト（`@@map`・`@map` の値と raw SQL の中の名前が、今の DB の名前の一覧と完全に一致）と `npm run db:drift-check` の差 0 で確かめる
- ラチェット: supplier の数を数える静的なテスト（数える範囲は `backend/src`・`frontend/src`・`backend/prisma/scripts`・`backend/prisma/schema.prisma`・`docs`）。増えたら赤。切り替えの後は、許可リスト（migrations・`.claude/fact-check/`）の外で 0
- typecheck・lint・`typecheck:scripts`・test が緑（`bash .claude/scripts/ci-local.sh --db`）

### 3-11. 弁当のデータを消す（対象・見分け方・承認）

#### 消すもの

| 種類 | 表 | 根拠（消し方の前例） |
|---|---|---|
| 弁当の表の行（案 B では、残す一覧の外の行） | `supplier_deliveries`・`supplier_day_progress`・`supplier_order_correction_lines`・`supplier_order_corrections`・`supplier_order_lines`・`supplier_orders`・`order_lines`・`orders`・`guest_order_lines`・`guest_orders`・`guest_qrs`・`guest_capacities`・`guest_item_limits`・`drop_off_points`・`order_cycles`・`bento_monthly_sheet_dispatches`・`bento_non_business_days`・`bento_settings`・`daily_menus`・`menu_item_images`・`menu_items`・`supplier_members`・`suppliers`・`order_channels` | `delete-tenant.ts` の削除の順（`prisma/scripts/delete-tenant.ts:223-251`・FK の Restrict の順） |
| ハブの表の弁当の行 | `anchor_participant_members`・`anchor_participants`・`anchor_invitations`（`anchorId` が消すチャネル・サイクル）、`rooms`（`anchorType` が `OrderChannel` / `OrderCycle` で、`anchorId` が消すもの）と、その `messages`・`room_members`・`calls`・`call_participants` | 同 `:248-257`（テナントの単位で消している所を、チャネルとサイクルの単位にする） |
| 弁当屋のためだけのテナント | テナントと、その `companies`・`memberships`・`module_entitlements`・`alert_rules`（と `alert_firings`）・`audit_logs`、そのテナントにしか所属しない `users` | `delete-tenant.ts` をそのまま使う（`:92-116` で、ほかのテナントにも居る人・運営者・運営の監査の actor は残す）。ただし `delete-tenant.ts` が消すアンカーの参加と招待は、チャネルと案件のアンカーの分だけ（`:85-90,248-250`）。そのテナントのサイクルのアンカー（`anchorType='OrderCycle'`）の参加・招待は残るので、消すスクリプトが先に消す |

#### 消さないもの

- 工事側の行（案件・工程・手配・資格・班・工事の室と発言・添付）と、工事会社・発注元のテナント
- ほかのテナントにも所属する `users`、運営者（`PlatformOperator`）、運営の監査（`platform_audit_logs`）
- 残すテナントの `audit_logs`（弁当の操作の行も。過去の証跡）
- 残すテナントの `module_entitlements` の `bento`（発注元はこれからも注文する）と `alert_rules`
- `alert_firings`（発火の台帳）。消したサイクルを指していても害が無い。テナントを消すときだけ、`delete-tenant.ts` が一緒に消す
- Supabase の auth ユーザー。プロジェクトはほかのサービスと共用で、推測で消さない（§3-4）。弁当屋のためだけの人の auth ユーザーが残っても、Atlas の User が無いので何もできない。その人が後で `/kitchen` に登録するときは、今のパスワードで入れる（§3-7）
- `cron_heartbeats`

#### 弁当屋のためだけのテナントの見分け方

`provision-tenant --apps bento` で作ったテナントには、種別の列が無い（`console-mode.ts:8-12`）。`suppliers.tenantId` も、自分の店と代理登録の店を区別しない（`bento/supplier-profile.ts:5-6`）。だから「店を持ち、発注していない」だけでは、代理登録の店を作ったがまだチャネルを作っていない発注元（工事会社）と見分けられない（第 4 版の点検で直した）。次の **すべて** に当たるテナントを候補にし、人が一覧を見て決める。1 つでも外れたら、または判断できなければ、候補にしない（消さない）。

| 条件 | 見る所 |
|---|---|
| (1) 店（`suppliers`）を 1 つ以上持つ | `suppliers.tenantId` |
| (2) 発注していない（`order_channels` が 0 件） | `order_channels.tenantId` |
| (3) 有効な entitlement が `bento` だけ | `module_entitlements` |
| (4) 工事側の行が 0 件（案件・資格・班・工事の室・ほかのテナントの案件への参加） | `projects`・`skills`・`companies` の `crews`・`rooms`（`anchorType` が弁当のもの以外）、`project_parties`（そのテナントの会社が他社の案件に入っている）、`anchor_participants.participantTenantId`（`anchorType='Project'`） |
| (5) 店を自分で営んでいた印: そのテナントの店に、有効な `SupplierMember`（`removedAt IS NULL`）が 1 人以上いて、その人がそのテナントの `Membership` を持つ | `supplier_members`・`memberships`。代理登録の店には、ログインする人がいない |
| (6) そのテナントの `companies` が `SELF` だけ | `companies.kind`（`schema.prisma:41-46`。工事会社は `CARRIER`・`CLIENT`・`PARTNER` を持ちうる） |
| (7) 補助: 開設の記録が `bento` だけ | `platform_audit_logs` の `ops.tenant.provision` の `baseApps`（`routers/ops.ts:176`） |

- 一覧には、候補ごとに「店の数」「店ごとのログイン担当の数」「公開しているか」「`SELF` 以外の会社の数」「チャネルの数」「所属の人の数と、そのうちほかのテナントにも居る人の数」を並べる（PII は出さない）。人が発注元と弁当屋を見分けられるようにする
- **店を持たないが、開設の記録が `bento` だけで、`order_channels` が 0 件のテナント**（開設して `/claim` までは済ませたが、店を作っていない弁当屋）は、(1) に外れるので自動では候補にしない。発注元（工事会社）の開設直後と形が同じだからである。「要判断」として別の欄に出し、ユーザーが 1 つずつ決める。決めなければ消さない
- (1) に当たるのに (2)〜(6) のどれかに外れるテナントは、「店も持つ発注元」か「工事会社」である。テナントは消さず、その店と弁当の行だけを消す（上の「弁当の表の行」）
- 消すテナントの所属の人は、`delete-tenant.ts` の決まり（そのテナントにしか所属しない人だけを消す）で消える。一覧には、消える人と残る人の数を出す（PII は出さない）
- 案 B で残すトライアルの店のテナントは、(1)〜(7) に当たっても **消さない**。トライアルの店の操作の監査ログ（実際の記録）があるためである。切り替えの後、このテナントの `bento` の entitlement を外すのは、§3-12 の条件に当たるときだけ（残す発注元のテナントと同じなら外さない）

#### 手順（どれも本番の操作・実行のたびに承認）

1. 消すスクリプト（§5 の 37）を dry-run で流す（本番を読むだけ・承認を得てから）。出すもの: 消すテナントの名前と id、消えるテナントの行の数（表ごと）、消える人と残る人の数、残すテナントから消す弁当の行の数（表ごと）、案 B なら残す一覧とその検査の結果。加えて、次の 2 つの数を出し、0 でなければ手順 3 の後半（`delete-tenant.ts`）へ進まない
   - ほかのテナントの行が、消すテナントの店・品目を指している数（`drop_off_points.defaultSupplierId`・`supplier_orders.supplierId` とその子・`order_lines.menuItemId`・`guest_*`・`bento_monthly_sheet_dispatches.supplierId`）。前の 2 つは FK の RESTRICT（`20260721000000_bento_order_channel_additive/migration.sql:138,156`）で、`delete-tenant.ts` は自分のテナントのサイクルとチャネルの分しか消さず（`delete-tenant.ts:228,237`）、その後で店を `tenantId` で消す（`:246`）ので、1 tx ごと落ちる
   - 消える人が、ほかのテナントの室（`room_members`）や発言（`messages`）に残っている数。どちらも `users` への FK が RESTRICT（`0_init/migration.sql:571,577`）で、`user.deleteMany`（`delete-tenant.ts:291`）が落ちる
2. ユーザーに一覧を見せ、承認を得る
3. `--production` で消す。**順番は「消すスクリプトが先、`delete-tenant.ts` が後」**（第 4 版の点検で逆にした）
   1. 消すスクリプトで、残すテナントの弁当の行（残す一覧の外）と、ほかのテナントから消す店を指す行（発注・訂正・進み具合・届けた・拠点・QR・注文の明細・ゲスト注文・上限・月の注文書と、弁当のアンカー〔チャネル・サイクル〕の参加・招待・室・発言・室のメンバー・通話）を消す。消すテナントのサイクルのアンカーの参加・招待もここで消す
   2. 手順 1 の 2 つの数が 0 になったことを、dry-run でもう一度見る
   3. テナントを `delete-tenant.ts` で 1 つずつ消す（名前の確認 `--confirm` 付き・`delete-tenant.ts:7-16`）
4. もう一度 dry-run を流し、消す対象が 0 件であることを確かめる

- **どのスクリプトも、表の所有者の接続で流す**（第 4 版の点検で足した）。本番の `DATABASE_URL` は `atlas_app`（`docs/runbook-production-env.md:18`）で、テナントの文脈が無いと、弁当の表は RLS で 0 行に見える。そのまま流すと、dry-run も、消す件数も、手順 4 と §5 の 36 の「0 件」も空振りで通り、サンプルの店が残る。その後の切り替えの migration は残っている店をすべて `APPROVED` にする（§3-2）ので、`publishedAt` を持つサンプルの店がカタログと QR に出る
  - だから、消すスクリプト・引き継ぎのスクリプト（§5 の 34）・切り替えの前の検査は、最初に DB に `current_user` と `rolbypassrls`（または表の所有者か）を聞き、所有者でなければ止める。聞き方は `check-db-role.ts`（`:16-22`・繋いで聞くしかない）と同じ。数を出す出力には、繋いだロールの名前も載せる
  - `delete-tenant.ts` は `DATABASE_URL` で繋ぎ、ロールを確かめない（`delete-tenant.ts:32,42`）。消すスクリプトから呼ぶときは、同じ所有者の接続文字列を渡す
  - 所有者の接続文字列は、`db-migrate` の Secret `PROD_DIRECT_URL` と同じもの（`docs/runbook-production-env.md:120`）。手元に置く場所と、使った後に消すことを runbook に書く

- 消す前に、消す行のバックアップを JSON に書き出す（`delete-tenant.ts:161-217` と同じ）。バックアップには PII（消える人の暗号文）が入る。置き場所と、消す日を runbook に書く
- 消すスクリプトは今の形（`suppliers` に `tenantId` がある形）で動く。どのテナントが店を持つかは、切り替えで `tenantId` を落とすと分からなくなるからである。だから切り替えの前（段階 2）に流す
- 消した後、切り替えまでの間に誰かが弁当のデータを作ると、それは残る。案 B では、切り替えの前の検査（§5 の 36）で「残す一覧の外の弁当の行が 0 件」をもう一度見る

### 3-12. トライアルをどちらの形で走らせるか

#### 前提が変わる所

- 「弁当の今のデータは全部サンプル」（D）は、2026-11-27 の時点の話である。**トライアルが始まると、その注文と決済は実際の記録になる**。現場は 2027-06 末まで続き（`docs/app-bento.md:497`）、QR の注文は拓斗の Stripe で先払いで、返金も拓斗のアカウントに入る（`:502,509`）。会社の注文は月の集計で後から払い、集計は注文の行から作る（`:62`）
- だから、トライアルの後に「全部消して新しい形で始める」と、払った注文・返金の照合・月の集計の元が消える。トライアルを今の形で始めるなら、その分は残す必要がある

#### 2 つの案

| | 案 A: 新しい形ができてから始める | 案 B: 今の形で 12 月初めに始める（おすすめ） |
|---|---|---|
| トライアルの開始 | 遅れる。B（店は弁当屋さんが自分で作る）のもとでは、トライアルの店は段階 4 の登録で作るしかない。だから開始は、段階 1 の作り直しに加えて、運営の道具と登録（§5 の 41〜44）と、この設計の外の #1086 が本番に入るのを待つ（§3-4）。期間は見積もっていない | 予定どおり（12 月初め） |
| 案だけに要る作業 | 無い | 統合ブランチ（§5 の 3）、引き継ぎのスクリプト（34）、main の取り込みと切り替えの migration の日付の付け直し（36 の一部）、本番の残す一覧と検査（37 の残す一覧・38）、切り替えの夜の引き継ぎ（40 の一部）。続く作業として、週に 1 回以上の main の取り込みと改名のスクリプトの当て直し、トライアルの直しの二重の持ち方。どれも見積もっていない |
| 消すデータ | 全部 | トライアルの店 1 店と発注元 1 社の分を除いて全部 |
| 一覧づくり・引き継ぎ | 要らない（D のとおり） | 残す一覧と、残す店のオーナーのアカウント 1 行の引き継ぎが要る（D から外れる・§6） |
| 作り方 | main にふつうの PR で順に出す。作り直しの間、弁当は止めておく（データが無く、困る人がいない） | 統合ブランチで作り、1 回で切り替える。トライアルの間、main の弁当のコードは不具合の直しだけ |
| 切り替えの危険 | 使っている人がいない | 実際の注文と決済がある中で切り替える（夜・十数分・§4） |
| トライアルで出た直し | 新しい形に直接入れる | 古い形で直し、統合ブランチへ取り込む（二重に持つ） |
| 弁当屋の手間 | 最初から新しい画面 | 切り替えで画面が変わる（同じパスワードで入れる） |

**おすすめは案 B**。理由:

- トライアルの日（12 月初め・木曽福島）は、ユーザーが決めた日である（H）。TACT との打ち合わせで決めた事業の約束と聞いているが、その出典（作業の記録・2026-11-24）はリポジトリの中に無く、**未確認**
- 案 A の開始は、この設計の作業だけでなく、設計の外の #1086 と、段階 4 の登録（§5 の 41〜44）が本番に入るのを待つ。どちらの案も作業を見積もっていないので、遅れの長さは言えない。言えるのは「案 A は 12 月初めには始められない」ことだけである
- 案 B で残すデータは小さい。表は名前の付け替えで作り替えるので、残す行の id がそのまま残り、注文の側の参照（拠点の既定の店・QR・発注・注文の明細の品目・月の集計）を 1 つも書き換えない。データとして足すのは、オーナーのアカウント 1 行だけ
- 注文する側（作業員・発注元）の流れは、切り替えでほとんど変わらない。QR はそのまま使え、刷り直さなくてよい

**案 B の費用は小さくない**（第 4 版の点検で書き直した。前は「増える作業は小さい」と書いていた）。上の表の「案だけに要る作業」は、どれも案 B だけのものである。古い店の画面（#1058）は切り替えで捨てて作り直す。実際の注文と決済がある中で窓を開ける。それでも、12 月初めに始めることを優先するなら案 B になる。

**トライアルで直しがたくさん出ると見込むなら、または 12 月初めの開始が動かせるなら、案 A のほうがよい**。案 B では、古い店の画面への直しは切り替えで捨てることになり、発注元の直しはブランチへ取り込み直すことになる。決めてもらう（§6 の 1）。

#### 案 B で残すもの（段階 2 の一覧）

- **残す店**: トライアルの店 1 店。一覧に「店の id」「オーナーにする User の id」を書く
- **残す発注元**: トライアルの発注元のテナント 1 社。その弁当の行（チャネル・拠点・サイクル・注文・ゲスト注文・QR・上限・設定・休業日・月の注文書・発注）を残す
- 残す店の条件（スクリプトが確かめ、外れたら止まる）
  - 削除されておらず、**公開している**（`publishedAt` がある）。切り替えの後は、掲載中の店にしか新しい注文ができない（§3-3）。非公開なら、切り替えの前に公開してもらう
  - オーナーにする User が、その店の有効な `SupplierMember`（`removedAt IS NULL`）で、claim 済み（`cognitoSub` が `pending:` で始まらない・`routers/auth.ts:19` の規約）で、有効（`isActive=true`）
  - オーナーにできる人がいない店（代理登録の店で、ログインする人がいない）は、そのままでは残せない。切り替えの前に、今の手順で店の人をログイン担当に足すか、残さないかを決める（§6 の「データを見てから決めること」）
- 残す発注元の条件: その拠点の既定の店・QR の店・発注・注文の明細の品目・ゲスト注文の店とその明細の品目が、残す店と残す店の品目だけを指している。ほかの店を指す行があれば止まる（その行を消すか、一覧を直す）
  - FK の無い参照の列も見る（第 4 版の点検で足した）: `guest_capacities.supplierId`（`schema.prisma:1252`）、`guest_item_limits.menuItemId`（`:1270`）、`bento_monthly_sheet_dispatches.supplierId`（`:965`）。FK が無いので、店を消しても行は残り、店の名前が引けない孤児になる。残す店と残す店の品目でないものを指す行は、消すスクリプトで一緒に消す
- 残す店の `tenantId` と残す発注元の `tenantId` が同じかを、一覧に出す（下の entitlement を外すかを決める）
- 残す行に、招待ロール `"SUPPLIER"` の行があれば消す（§3-10）
- 残す店のほかの `SupplierMember` は引き継がない（オーナー 1 人だけ・11-27 の 2）。その人たちは切り替えの後、店の画面に入れなくなる。人数は一覧で出す

#### 案 B の引き継ぎ（段階 3・切り替えのマージの直後）

- 引き継ぎのスクリプト（§5 の 34）が、一覧の店ごとに `kitchen_accounts` を 1 行作る
  - `authSub` に、オーナーにする User の `cognitoSub` を入れる。同じ人は、今のパスワードのまま `/kitchen/login` に入れる
  - 氏名・電話は、User の `nameEnc`・`phoneEnc` を `platform/crypto` で復号し、新しく暗号化して入れる（Critical Rules 1・`platform/crypto/rekey.ts` と同じく出力に PII を載せない）
  - `kitchen_audit_logs` に `actorKind=OPERATOR` で書き、`PlatformAuditLog` にも運営の操作として書く
  - 何度流してもよい形にする（その店に有効なアカウントがあれば何もしない）。dry-run が既定で、本番は `--production`（前例 `provision-tenant.ts:35-38`）
  - 所有者のロールで流す（`atlas_app` では状態の列とアカウントの id のトリガが止める）
- 店の状態は、切り替えの migration が `APPROVED`・`OPERATOR` にしている（§3-2）。写真の枠は `OPERATOR` の既定（500 枚・§3-7）
- 残す店のテナント（トライアルの店のテナント）は消さない。`bento` の entitlement を外すのは、**残す店の `tenantId` が残す発注元のテナントと違い、かつ §3-11 の (2)〜(4)（`order_channels` が 0 件・有効な entitlement が `bento` だけ・工事側の行が 0 件）に当たるときだけ**（第 4 版の点検で条件を付けた）。外すのは `ops.entitlement.set`（本番の操作・承認）。同じテナントなら外さない。外すと発注元の `module_entitlements.bento` が無効になり、ゲストの入口は App が無効なら一律 404（`bento-guest-access.ts:22,66`）なので、現場の QR の注文と、`/bento` の発注元の画面と締めが止まる。外したとき、オーナーの Atlas の User と Membership は残るが、弁当の画面には入れなくなる。このテナントを後で消すかは、監査ログを残す形を決めてから考える（§6 の「この設計書の外」）
- 切り替えの前に、店と発注元に知らせる: 弁当屋の画面の URL が `/kitchen` に変わること、同じパスワードで入れること、切り替えの時間（十数分）は画面が開かないこと。作業員の QR は変わらない

---

## 4. 出し方（段階）

この章は案 B（§3-12）で書く。案 A を選んだときの違いは、章の終わりの「案 A のとき」に書いた。

### 事実（§2-11・§2-13）

- Vercel のデプロイと migration は並走し、どちらが先かは決まっていない（`db-migrate.yml:22-23`）
- 新旧のコードと新旧の DB がすれ違っても、落ちるのは弁当の画面・API・cron・決済の通知だけで、工事側の画面・cron・ws-server には及ばない（§2-11 の表）。工事側に及ぶのは鍵の待ちだけ（§2-11 の「アンカーの RLS の関数」）
- migration が途中で落ちると、`_prisma_migrations` に失敗の行が残り、以後の `migrate deploy` は `P3009` で毎回止まる。再実行では直らず、`migrate resolve` が要る（`docs/runbook-production-env.md:127-129`）。止まっている間も、アプリのコードは Vercel から本番に出ていく（`:131`）。`db-migrate` には resolve の段が無い（`db-migrate.yml:80-92`）
- migration を含むマージを Vercel のチームのメンバーでない人がすると、DB だけが新しくなり、古いアプリが動き続ける（§2-13）
- PR の CI はどのブランチへの PR でも回る。実 DB のテストと E2E は PR では回らない（§2-13）

### 切り替えの窓で止まるもの・止まらないもの（I の判断）

切り替えのマージから、デプロイと migration の両方が終わり、引き継ぎのスクリプトが済むまで（十数分の見込み）を「窓」と呼ぶ。

| 止まる（窓の間） | 止まらない |
|---|---|
| 弁当の発注元の画面（`/bento/*`）と、弁当のチャネルの会話の画面 | Atlas のログイン・ホーム・外側のナビ |
| 弁当屋の画面（古い `/bento/shop`・新しい `/kitchen`） | 案件・工程・手配・資格・班・メンバー（案件の参加の読み取りは、`order_cycles` の policy の作り直しの鍵で、最大で `lock_timeout` の 5 秒ほど待たされうる・§2-11・§3-10） |
| QR の注文（`/g/*`）と写真の配信 | チャット（`/chat`・室と発言はハブの表） |
| Stripe の Webhook（500 を返し、Stripe が後で送り直す） | 運営（`ops.*`）・開設のスクリプト |
| cron `bento-cutoff`・`bento-guest-sweep`・`bento-guest-nickname-purge`（その回だけ失敗し、通知が飛ぶ。次の回で回る） | cron `alerts`（締めのリマインド・読む表を変えない）・`stale-participation` |
| | Supabase Auth（ログインそのもの） |

- **窓を許してよいと判断した理由**: (1) 止まるのは弁当だけで、工事側に及ぶのは鍵の数秒の待ちだけ（§2-11・`lock_timeout` で上限を置く）。(2) 夜（締めの前後を避ける）なら、発注元の注文も QR の注文もほとんど無い。締めの既定は「前日の 12:00」（`schema.prisma:1204-1205`）で、夜の窓は締めから遠い。(3) 年末年始の休みに当てられれば、現場の注文そのものが無い（現場の休みの日は **未確認**）。(4) 窓を作らない形（第 3 版の R1/R2）は、view・写し合う列・関数の OID の扱い・凍結の期間が要り、点検で CRITICAL 1・HIGH 3 が出たほど複雑だった
- **締めの時刻の前後を避ける理由**: 締めの cron が窓の中で発注を確定しかけて落ちると、「拾い直しは一度試した発注を二度と自動では送らない」（`frontend/src/app/api/cron/bento-cutoff/route.ts:339-341`）ので、人が送り直すことになる
- **弁当は戻さない（前へ直す）**。Vercel の instant rollback で古いデプロイに戻しても、DB は新しい形なので弁当は動かない。DB を戻す migration も用意しない。壊れたら前へ直す。そのために、切り替えの前に弁当の表のバックアップを取る（所有者の接続で `pg_dump`・本番の操作・承認）。Supabase の自動のバックアップの有無と戻し方は **未確認**
- **工事側の画面が壊れたときだけは、Vercel の instant rollback で切り替えの前のデプロイに戻す**（第 4 版の点検で足した・本番の操作・承認）。工事側の表は切り替えで変えないので、古いコードは新しい DB でも工事側は動く（§2-11）。弁当は止まったままになり、前へ直す。Atlas の画面の組み替え（§5 の 25・26）は切り替えより前に main へ出しておくので、切り替えの束に入る工事側の変更は小さい（§3-5）
- **migration が落ちたとき**（第 4 版の点検で足した。手順は `docs/runbook-production-env.md:127-129` に従う）
  1. 切り替えのマージから `db-migrate` が緑になるまで、main へのマージをすべて止める（migration の無い PR も止める。新しいコードが、落ちた DB の形を前提にしうるため）。工事側の PR も止める。止める期間を、切り替えの前に開発者に知らせる
  2. 落ちたら、DB の状態を確かめる。Prisma は 1 本の migration を 1 つの tx で流す（§3-10）ので、落ちた 1 本は何も当たっていないはずである。確かめてから `npx prisma migrate resolve --rolled-back <migration 名>` を打つ（所有者の接続・本番の操作・承認）
  3. 落ちた migration のファイルを直し、PR で main へ入れ、`db-migrate` を `apply` 付きで当て直す。**新しい migration を足して直さない**（`P3009` の間は、足した migration も当たらない）
  4. `lock_timeout` で落ちたときは、ファイルを直さず、resolve の後に `apply` で当て直してよい（古いアプリの tx が掴んでいた鍵が外れるのを待つ）
  - resolve と `pg_dump` に使う所有者の接続文字列は、切り替えの前に手元に用意する（下の「切り替えに入る条件」）
- 窓の間、開いたままのタブ（発注元・弁当屋）は、消えた手続きを呼んで失敗する。再読み込みで直る。Vercel の Skew Protection が有効かは **未確認**

### 段階の表

| 段階 | 中身 | 本番 | 入る条件 |
|---|---|---|---|
| **0. 今〜トライアルの立ち上げ** | docs に決定を書く（§5 の 1）。見た目の Issue を挙げる（§5 の 2）。#1086 は別に進める | docs のほか出さない | — |
| **1. 切り替えの束（統合ブランチ）** | ブランチ `feat/kitchen-switch` に、§5 の 3〜36（25・26 を除く）を Issue ごとの PR で積む。古い経路を消す → 改名 → 表の形と RLS → 弁当屋の API → 画面 → 引き継ぎのスクリプト・seed・E2E → 切り替えの前の検査。§5 の 25・26（Atlas の画面を `(atlas)` へ移す・frontend の柵）だけは main へふつうの PR で出す（§3-5） | ブランチの中だけ。25・26 は main（工事側だけの変更・戻せる） | トライアルの立ち上げが済んでいる（作業はブランチなので、その前から進めてよい） |
| **2. 切り替えの準備** | 消すスクリプト（今の形で動く）を main に出す（§5 の 37）→ 本番で一覧を作り、承認を得る（§5 の 38）→ 消す（§5 の 39） | スクリプトの PR（migration 無し）・消すのは承認の後 | §6 の 1（案 B）が決まっている |
| **3. 切り替え** | 統合ブランチを main へマージ（Vercel のデプロイと migration）→ 引き継ぎのスクリプト → 残す店のテナントの `bento` の entitlement を外す → 確かめる（§5 の 40） | 弁当が十数分止まる | 下の「切り替えに入る条件」 |
| **4. 運営の道具と登録を開く** | 運営が止める・見る（§5 の 41）→ 登録（§5 の 42〜46）→ 状態の画面（§5 の 47）→ docs（§5 の 48） | main にふつうの PR | 切り替えが本番で動いている。登録は #1086 が本番に入っていること |

### 統合ブランチの決まり（段階 1）

- 統合ブランチは main から切る。Issue ごとに、統合ブランチへの PR を作る（Draft・独立レビュー・`.claude/rules/workflow.md`）。PR の CI は回る（§2-13）。実 DB のテストは回らないので、PR ごとに `bash .claude/scripts/ci-local.sh --db` を手元で回す
- `schema.prisma` を触る PR は、ブランチの中でも 1 件ずつ、ユーザーの承認を得る（`.claude/hooks/schema-prisma-gate.sh:57-65`・「schema 変更 PR は 1 wave 1 件」）
- main の取り込み: main に弁当の直しが入るたびに（少なくとも週に 1 回）統合ブランチへ取り込む。取り込んだファイルには改名のスクリプトを当て直す（§3-10）。消した古いファイルへの直しは捨てる。発注元の直しは、新しい形で効くかを確かめる
- トライアルの間、main に出してよい弁当の PR は、トライアルの不具合の直しだけ。弁当の表に触る migration は、切り替えの 1 週間前から main に出さない
- このリポジトリで統合ブランチを使った前例があるかは **未確認**
- 最後の PR（統合ブランチ → main）は `--merge` で入れる（10 ファイル・500 行を超えるため・`.claude/rules/workflow.md`）。この PR の独立レビューは、ブランチの中で済んだ各 PR のレビューを前提に、main の取り込みの解き方と、切り替えの前の検査（§5 の 36）の結果を見る

### 切り替えに入る条件（段階 3）

- §5 の 3〜36（25・26 を除く）が統合ブランチに入っている。§5 の 25・26 が main に入り、本番で工事側の画面が動いている
- 段階 2 の削除が済み、もう一度の dry-run（所有者の接続・§3-11）で、残す一覧の外の弁当の行が 0 件
- 切り替えの前の検査（§5 の 36）が通っている
  - main を取り込んだ統合ブランチで、空の DB に migration を全部当てて、実 DB のテストが緑（`ci-local.sh --db`）。E2E を手元で回す（`ci-local.sh --e2e`）
  - どの検査の DB にも、migration を当てる前に `anon`・`authenticated` のロールを作る（`CREATE ROLE anon NOLOGIN; CREATE ROLE authenticated NOLOGIN;`）。手元と CI の DB にはロールが無く、`REVOKE … FROM anon` の枝が本番で初めて動くのを防ぐ（§3-2）
  - 本番と同じ形の DB（段階 2 の後の形を seed で作ったもの）に、切り替えの migration を 2 回流して落ちない
  - どの切り替えの migration も先頭に `SET LOCAL lock_timeout` がある（§3-10）
  - `npm run db:drift-check` の差が 0
  - `pg_proc.prosrc` に `supplier` を含む関数が 0 本、`pg_policies` の式に古い関数・表・列の名前が 0 件
  - 切り替えの migration の日付が、main の最後の migration より後
  - 弁当のすべての画面を目で見る（発注元・弁当屋・QR・CLAUDE.md の「UI 変更は目視確認」）。工事側の画面（案件・工程・手配・チャット・メンバー）も目で見る
- `public` が Supabase の Data API の公開スキーマに入っていない（直前に読むだけで見る）
- 本番の弁当の表のバックアップを取った（承認）
- resolve と `pg_dump` に使う所有者の接続文字列を、手元に用意した（`docs/runbook-production-env.md:120` の `PROD_DIRECT_URL` と同じもの）
- 切り替えのマージから `db-migrate` が緑になるまで main へのマージを止めることを、開発者に知らせた（上の「migration が落ちたとき」）
- 店と発注元に、切り替えの日時と、弁当屋の画面の URL が変わることを知らせた
- マージは Vercel のチームのメンバー（千葉さん）がする（§2-13）。マージそのものもユーザーの承認を得る
- 日時: 年末年始の休み（第 1 候補）か、受注の無い夜。締めの時刻の前後を避ける（§6 の 2）

### 切り替えの夜の手順（§5 の 40・runbook に書く）

1. ユーザーの承認を得る（マージ・引き継ぎ・entitlement のそれぞれ）
2. main へのマージを止める（`db-migrate` が緑になるまで・上の「migration が落ちたとき」）。統合ブランチを main へマージする（千葉さん）。Vercel のデプロイと `db-migrate` が走る
3. `db-migrate` の結果を見る（`migrate status` に pending が無い・`db-migrate.yml` の「適用後の状態」）。Vercel のデプロイが Ready になったことを見る。赤なら上の「migration が落ちたとき」に移る
4. 引き継ぎのスクリプトを dry-run で流し、結果を見てから `--production` で流す（所有者の接続・§3-11）
5. 残す店のテナントの `bento` の entitlement を外す（`ops.entitlement.set`）。**残す店の `tenantId` が残す発注元のテナントと違い、§3-11 の (2)〜(4) に当たるときだけ**（§3-12）。同じテナントなら飛ばす
6. 確かめる: 弁当屋が `/kitchen/login` に入れて受注が見える／発注元の `/bento` が開く／QR のメニューが出る／写真が出る／cron `bento-cutoff` の次の回が緑／Stripe の Webhook の再送が通る（Stripe の画面）／工事側の画面が開く（巡回）
7. main へのマージの止めを解く
8. 落ちていれば、弁当は前へ直す。工事側の画面が壊れていれば Vercel の instant rollback（上の「工事側の画面が壊れたときだけは」）

### 採らなかった形

| 形 | 採らない理由 |
|---|---|
| 第 3 版の R1/R2（古い名前の view・写し合う列・関数の OID を保つ改名・凍結） | 新旧のコードが同じ DB を同時に引けるようにするためのもの。弁当が十数分止まるのを受け入れれば要らない。複雑で、点検で CRITICAL 1・HIGH 3 が出た |
| main で弁当を止めたまま、ふつうの PR で作り直す | トライアルの現場は 2027-06 末まで毎日注文する（§2-12）。数週止められない。案 A を選べば、この形になる |
| 新しい表を並べて作り、注文の側だけ後で切り替える | 新しい店は新しい id になるので、受付中の注文の明細の品目・QR・拠点の既定の店を、古い id から新しい id へ写すことになる（移し替え）。過去の発注と月の集計から店の名前も引けなくなる。並べる間、店の側の表の RLS が 2 通りになる |
| 統合ブランチを使わず、1 本の PR にする | 大きすぎて、レビューで見落とす |
| 切り替えの束を、窓を挟んで何回にも分けて main へ出す | 本番が途中の形で止まる時間ができる。どこかで止まると、年末年始の休みが明けるまでに戻れない |
| 古い店の画面を、新しい DB の形に合わせて切り替えの後も動かす | 古い画面は Atlas の User と店のテナントで認可している。テナントの無い店では動かない |

### 案 A のとき

- 段階 1〜3 は、統合ブランチを使わず、main にふつうの PR で順に出す。弁当は作り直しの間止めておく（データを消した後なので、困る人がいない）
- 最初に、全部の弁当のデータと弁当屋のためだけのテナントを消す（§5 の 37〜39・残す一覧は無い）
- 消えるもの: §5 の 34（引き継ぎのスクリプト）、§5 の 38 の残す一覧の検査、§5 の 40 の引き継ぎ、統合ブランチの決まり
- 改名は、統合ブランチの代わりに main で、§5 の 9〜11 の順に出す
- トライアルは段階 4 の登録が動いてから、弁当屋が自分で登録して始める。だから開始は #1086 と §5 の 41〜44 が本番に入るのを待つ（§3-12）
- 25・26 は案 A でも先に出す（工事側だけの変更として戻せる形にする）

---

## 5. Issue の切り方（依存の順）

1 Issue＝1〜5 ファイル・100〜300 行を目安にした。行数は見込みで、実測ではない。本番の操作（migration を含むマージ・本番を読む・消す・env）は、毎回ユーザーの承認を得る。`schema.prisma` を触る Issue は、Issue ごとにユーザーの承認を得る（`.claude/hooks/schema-prisma-gate.sh:57-65`）。新しい定義者権限の関数を作る Issue は、どれも `REVOKE EXECUTE ... FROM PUBLIC` と `atlas_app` への `GRANT EXECUTE` を同じ migration に入れる（§3-3）。テナント分離（RLS）・監査・PII を触る Issue は、PR ごとに `bash .claude/scripts/ci-local.sh --db` を回す（実 DB のテストは PR の CI で回らない・CLAUDE.md）。

**目安を超える Issue**: 4・5・7・8（消すコードとテストが多い）、10（機械の置き換え）、13（表の形と RLS を一度に替えないと緑にならない）、25（`src/app/` のほぼ全部を動かす）。代わりに、行に書いた受け入れの条件を厳しくする。

| # | 段階 | Issue | 主に触る所 | 依存 |
|---|---|---|---|---|
| 1 | 0 | §6 の決定を docs に反映する: `requirements.md:108`（セルフサインアップ）、`app-bento.md` の店の持ち主の章（§4-0）と §11、代理登録の店の食い違い（`app-bento.md:170`・`runbook-tenant-onboarding.md:153-154`）を「作らない」に、サービス名（「昼タス」・`app-bento.md:500,634` は「ひるたす」）、`tech-stack.md:93` のメールの決まり、Supabase がほかのサービスと共用であること、用語 kitchen | docs | §6 |
| 2 | 0 | 昼タスの見た目（色・字・余白・部品の形）を決める。**この設計の外**。Issue に挙げるだけ。決まったら §5 の 27 の仮の token を差し替える | — | — |
| 3 | 1 | 統合ブランチ `feat/kitchen-switch` を切り、決まり（§4 の「統合ブランチの決まり」）と切り替えの手順書の骨組み（`docs/runbook-kitchen-switch.md`）を書く。手順書には、切り替えの間の main へのマージの止め、migration が落ちたときの戻り方（`P3009`・`migrate resolve --rolled-back`・ファイルを直して当て直す）、工事側が壊れたときの Vercel の instant rollback、所有者の接続文字列の用意を入れる（§4） | docs | 1 |
| 4 | 1 | テストの下ごしらえを、手続きから切り離す: 店・品目・日替わりを `bento.supplier.create`・`bento.menuItem.*`・`bento.shop.menu*` で作っているテストを、所有者の接続で行を作る手助け（`test-support/`）に替える。手助けは 1 か所にし、§5 の 13 で形が変わったときにそこだけを直せるようにする | `backend/src/test-support/`、backend のテスト | 3 |
| 5 | 1 | frontend: 店の画面とモードを消す（`ShopConsole` ほか `Shop…` の部品、店のモード〔`console-mode.ts:55-70`〕、`ModeSwitch`、`BentoNav` の店のグループ、`useBentoRole` の店、`BentoDashboard` の受注のカード、店モードの `masters`、`BentoSupplierSection`）。`/bento/shop*` は `/kitchen` へ転送。手引き `/guide/bento/shop` の入口は §5 の 33 まで残す | `frontend/src/core/bento/`、`frontend/src/app/bento/` | 3 |
| 6 | 1 | 発注元が店を選ぶ所を、カタログ（`bento.catalog.list`）だけにする（拠点の既定の店・QR の店・ゲストの上限の店）。型を `catalog.list` の出力から導く。API の 3 点（backend の select・output・frontend）を揃える | `core/bento/types.ts`、拠点・QR の部品、`routers/bento.ts` の `catalog` | 5 |
| 7 | 1 | backend: 店の古い経路を消す: `bento.shop.*`（16 本）、`assertShopMember`・`shopPerm`、`bento.supplier.{addMember,members,removeMember}`、`SupplierMember` を使う所、マニフェストの招待ロール `"SUPPLIER"`、`procedures-snapshot`。knip が緑 | `routers/bento.ts`、`routers/bento/shop-progress.ts`・`menu-image.ts`・`internals.ts`、`apps/bento/manifest.ts` | 4, 5 |
| 8 | 1 | backend: Atlas の側の店とメニューの編集を消す: `bento.supplier.{create,update,softDelete,list,setPublished,setDeliveryAreas,updateProfile}`、`bento.menuItem.*`、`bento.dailyMenu.*`、それらの `p(...)`。seed は手続きを呼ばず、所有者の接続で行を作る形に（`seed-bento-trial-demo.ts`・`seed-bento-office.ts`・`seed-bento-uat.ts`・`seed-e2e.ts`・`seed-demo.ts`・`open-bento-channel.ts`） | `routers/bento.ts`、`routers/bento/supplier-profile.ts`、`backend/prisma/scripts/` | 4, 6 |
| 9 | 1 | 改名のスクリプトと対応表（残るコードの名前だけ）、ラチェット（supplier の数を数える静的なテスト・数える範囲を明記）、DB の名前の一致の静的なテスト（`@@map`・`@map`・raw SQL の名前が今の DB の名前の一覧と完全に一致）。改名する数をここで数え直す | `.claude/scripts/` か `backend/scripts/`、backend のテスト 2 本 | 7, 8 |
| 10 | 1 | 改名を当てる（コード）: Prisma のモデル 7 つと field（`@@map`・`@map` で今の DB の名前）、アクセサ・型・関数・messageKey 5 本（使う所が消えたものは消す）・`bento.kitchen.setGuestCapacity` と入力の `kitchenId`（同じ PR・監査の targetId を caller 経由の実 DB のテストで固める）、frontend の呼び出し。受け入れ: 逆の置き換えで差 0（DB の名前の文字を外す）・`db:drift-check` の差 0・ラチェットが減る | `schema.prisma`、`backend/src/**`、`frontend/src/**`、`backend/prisma/scripts/**` | 9 |
| 11 | 1 | 改名を当てる（docs・`.claude/scripts/verify-doc-claims.py` ほか）。ラチェットの上限を、残る許可リストの分まで下げる | docs、`.claude/scripts/`、§5 の 9 のテスト | 10 |
| 12 | 1 | kitchen の文脈: `rls.ts` に `setKitchenLocal`・`runInKitchenTransaction`・`withKitchenContext`（相手の GUC を空にする）。`rls-activation.test.ts` を GUC ごとに書き直す（呼び出し元の許可リスト）。使う所が §5 の 13 の実 DB のテストまで無いので、knip が赤にならないよう 13 と同じ PR に入れてもよい | `rls.ts`、`rls-activation.test.ts` | 3 |
| 13 | 1 | **表の形と RLS を替える**（migration 3 本・§3-10 の表の 1〜3）: 店の読み取りの policy 11 本と店の側のテナントとカタログの policy を落とす → 関数 7 本を落とす → `supplier_members` を落とす → 6 表の `tenantId` を落とす → 7 表・11 列・索引・制約・policy の改名 → 状態の enum と列（今の店を `APPROVED`・`OPERATOR`）→ kitchen の GUC の関数 7 本（`order_lines` は明細の単位。注文・サイクル・拠点の単位も、既定の店の OR を持たず明細の規律にそろえる）と `bento_kitchen_is_listed` と取引のある店の関数（明細の品目の店・`guest_orders.kitchenId` を含む）と `bento_dropoff_is_delivered_by_kitchen` → `*_kitchen_isolation`（`kitchen_deliveries` の WITH CHECK は届け先も見る）・`*_kitchen_read`・`*_catalog_read`・`*_orderer_read` → `REVOKE`・`GRANT`。どの migration も先頭に `SET LOCAL lock_timeout`。`schema.prisma` の `@map` を外す。型の波及（`kitchen-access.ts`〔自テナントの枝を消す〕・`bento-menu-image.ts`・`menu-image.ts` の枠をテナントから店へ最小限で・`delete-tenant.ts` と DTC のテスト）。**`typecheck:scripts` を緑に保つため、`tenantId` を書く seed（`seed-demo.ts`・`seed-bento-office.ts`・`seed-bento-trial-demo.ts`・`seed-bento-uat.ts`・`seed-e2e.ts`・`open-bento-channel.ts`）と、店を読む `prisma/scripts`（`check-db-role.ts`・`mail-smoke.ts`）の型を最小限で直す**（PR の CI が回す・`ci.yml:101`）。この PR の後の main の取り込みでは、消すスクリプト（37）を統合ブランチから外す。実 DB のテストの DB に `anon`・`authenticated` のロールを作る（`ci-local.sh --db` も）。実 DB のテスト（atlas_app）: テナントの文脈から店の側の 6 表に書けない／発注元の 9 表の読み取りが前と同じ行／kitchen の文脈で自分の店の受注だけ・同じ注文のほかの店の明細が 0 行・品目がすべてほかの店の注文が既定の店に見えない／届けない届け先に「届けた」を書けない／明細の品目だけで参照される店を止めた後も、月の注文書の宛先が引ける／2 回流して落ちない／`pg_proc`・`pg_policies` に古い名前 0 | migration、`schema.prisma`、`apps/bento/`、`server/bento-menu-image.ts`、`routers/bento/menu-image.ts`、`prisma/scripts/`（`delete-tenant.ts`・seed・`check-db-role.ts`・`mail-smoke.ts`）、`.claude/scripts/ci-local.sh`、実 DB のテスト | 10, 12 |
| 14 | 1 | トリガ（migration・§3-10 の表の 4）: 状態の列を守る invoker のトリガ（INSERT は `DRAFT` だけ・UPDATE は状態の列と `photoQuota` を止める・守る列の一覧を静的なテストで固める）、`publishedAt` は `APPROVED` だけ、参照の列（`drop_off_points.defaultKitchenId`・`guest_qrs.kitchenId`・`order_lines.menuItemId`・`guest_order_lines.menuItemId` は掲載中か、`kitchen_orders.kitchenId` はそのサイクルの注文から導かれる店か）。締めの前に止めた店の注文の焼き込みが通る実 DB のテスト | migration、実 DB のテスト | 13 |
| 15 | 1 | `kitchen_accounts`・`kitchen_audit_logs`（migration・§3-10 の表の 5）: `KitchenRole`、`authSub` の部分一意、オーナー 1 人の部分索引、RLS（kitchen の GUC）、`kitchen_account_for_sub`、`atlas_app` から `authSub`・`kitchenId`・`role`・`disabledAt`・`deletedAt` を変えるのを止めるトリガ（守る列の一覧を静的なテストで固める）、`anon`・`authenticated` からの REVOKE。PII: `rekey.ts`・`verify-contract.ts` の対象に足す。暗号化して書く・読む手助けは、使う所（34）と同じ PR に入れる（使われない export は PR の CI の knip が赤にする・§2-13）。文脈の無い接続から 0 行の実 DB のテスト | migration、`schema.prisma`、`platform/crypto/`、`rls-coverage.db.test.ts`、実 DB のテスト | 12, 13 |
| 16 | 1 | 「掲載中か」への置き換え: `canUseKitchenForDropOff`（掲載中か＋配達エリア）と、`publishedAt` で見えるかを決める所（`bento.ts:2064`・`internals.ts:624,1740-1742`・`bento.ts:2545`・`bento-guest.ts:188`）を `bento_kitchen_is_listed` に。手助けの関数 1 本。漏れを数える静的なテスト | `apps/bento/kitchen-access.ts`、`routers/bento.ts`、`internals.ts`、`bento-guest.ts`、テスト | 14 |
| 17 | 1 | 写真: 配信を定義者権限の関数（`publicKey` だけで引く・古い形の URL も点の後ろで引く）、枠と advisory lock の鍵を店ごと（`menu-image-quota:kitchen:<id>`・既定は `AUTO` 50 枚・`OPERATOR` 500 枚・全体の上限） | migration、`server/bento-menu-image.ts`、`routers/bento/menu-image.ts`、route | 13 |
| 18 | 1 | 弁当屋の API の土台: tRPC の instance、context（`authSub` → `kitchen_account_for_sub` → kitchen の文脈・スタブのヘッダ `x-stub-kitchen-account-id`・レート制限）、`kitchenIdentityProcedure`・`kitchenProcedure`、`kitchen_audit_logs` への監査と失敗のマーカー、`/api/kitchen/trpc` の route handler | `server/kitchen/`、`frontend/src/app/api/kitchen/trpc/` | 15 |
| 19 | 1 | トークンの分離の柵: backend の `lint:arch` の 2 ルール、静的なテスト（弁当屋の context が `.user.` を引かない・Atlas が `kitchenAccount` を引かない）、両向きの caller のテスト、弁当屋の router の網羅のテスト（店の id を入力に持つ procedure が 0 件） | `.dependency-cruiser.cjs`、テスト | 18 |
| 20 | 1 | `me` と `order.*`（受注・履歴・閲覧の監査）。router の手助けの関数を `apps/bento/` へ降ろす。店の側で明細を数える所がほかに無いかを確かめる | 新しい router、`apps/bento/` | 18 |
| 21 | 1 | `progress.*`（`apps/bento/shop-progress.ts` を `kitchen-progress.ts` に移して使う・押した人の列に `kitchen_accounts.id`・その列を表示に使う所が無いかを確かめる） | router、純関数 | 18 |
| 22 | 1 | `menu.*`（品目・日替わり・月の一括） | router | 18 |
| 23 | 1 | `menu` の写真（上げる・外す・店の単位のレート制限） | router、`platform/ratelimit/policies.ts` | 17, 22 |
| 24 | 1 | `profile.*`（お店の情報・配達エリア・発注メールの宛先・公開の切り替え〔`APPROVED` だけ・止めた店は不可〕） | router | 14, 18 |
| 25 | 1 | **main へふつうの PR で出す（統合ブランチに入れない・§3-5）**。Atlas の画面を `src/app/(atlas)/` へ移す（URL は変えない・知らない URL の 404 の受け方〔`[...rest]` を推す〕・場所を前提にした 5 つ〔`globals.form-row.test.ts:100`・`guest-routes.test.ts:9`・`bento/layout.test.tsx`・`verify-doc-claims.py:39-40`・`verify-doc-numbers.py:83`〕を直す）。出す前に工事側と弁当の画面を目で見る。出した後に nightly の E2E を見る。壊れたら Vercel の instant rollback | `src/app/**`、テスト、`.claude/scripts/` | 1 |
| 26 | 1 | **main へふつうの PR で出す**。frontend の `lint:arch` に `no-kitchen-to-atlas`・`no-atlas-to-kitchen`（括弧は逃がして書く）。括弧の付いた fixture とテスト。backend の Router の型の取り違えを止める静的なテスト（`KitchenRouter` が出来るまでは、Atlas の側の分だけ） | `.dependency-cruiser.mjs`、`test/arch/fixtures/`、`src/arch/import-rules.test.ts` | 25 |
| 27 | 1 | `(kitchen)` の root layout、仮の token（ライトだけ）、基本の部品、弁当屋の Supabase のクライアント（別の `storageKey`）・セッション・tRPC のクライアント | `src/app/(kitchen)/`、`src/kitchen/` | 18, 26 |
| 28 | 1 | `/kitchen/login` と、ログインした後の行き先（アカウントの無い人には「準備中・運営に連絡」） | `src/kitchen/auth/`、`src/app/(kitchen)/kitchen/login/` | 20, 27 |
| 29 | 1 | `/kitchen` のホーム・受注（次のお弁当の日） | `src/kitchen/`、`src/app/(kitchen)/` | 28 |
| 30 | 1 | その日の画面・届け先（確かめた・作り終えた・届けたのボタン・道案内のリンク） | 同上 | 21, 29 |
| 31 | 1 | メニュー・日替わり・写真の画面 | 同上 | 22, 23, 29 |
| 32 | 1 | お店の情報・配達エリア・公開の画面 | 同上 | 24, 29 |
| 33 | 1 | 弁当屋の手引き（`/guide/bento/shop`・#1081）を `/kitchen` に合わせる。古い入口を消す | frontend の手引き | 29, 30, 31, 32 |
| 34 | 1 | 引き継ぎのスクリプト（§3-12・一覧の店にオーナーのアカウントを作る・PII を `platform/crypto` で写す〔`kitchen_accounts` の暗号化の手助けもこの PR で足す〕・監査 2 つ・何度流してもよい・dry-run 既定・`--production`・最初に `current_user` と `rolbypassrls` を聞き、所有者でなければ止める〔§3-11〕） | `prisma/scripts/kitchen-adopt.ts`、`platform/crypto/` | 15 |
| 35 | 1 | seed と E2E を新しい形に: seed 6 本（§5 の 8）を店がテナントに属さない形に、nightly の E2E の BU-4「弁当屋は自店の受注だけ」（`frontend/e2e/bento-uat.py:664`・`ci.yml:499`）と巡回の経路（`ci.yml:473`）を `/kitchen` に、E2E に弁当屋のログインの手順を足す | `backend/prisma/scripts/`、`frontend/e2e/`、`.github/workflows/ci.yml` | 13, 28, 29, 30, 31, 32, 34 |
| 36 | 1 | 切り替えの前の検査（§4 の「切り替えに入る条件」）を通す: main を取り込む、切り替えの migration の日付を付け直す、`anon`・`authenticated` のロールを作った空の DB に全部当てる、本番と同じ形の DB に 2 回流す、`db:drift-check` 0、`pg_proc`・`pg_policies` の検査、`lock_timeout` の有無、`ci-local.sh --db`・`--e2e`、目視（工事側の画面も）。消すスクリプト（§5 の 37）は、13 の後の取り込みで外したままであることを確かめる | 統合ブランチ、runbook | 3〜35（25・26 は main）、37 が main に入ったあと |
| 37 | 2 | 消すスクリプト（今の形で動く・main に出す・migration 無し）: 最初に `current_user` と `rolbypassrls` を聞き、所有者でなければ止める（出力にロールを載せる）。残す一覧を入力、弁当屋のためだけのテナントの候補を出す（§3-11 の条件 (1)〜(7)・候補ごとの判断の材料・「要判断」の欄）、ほかのテナントから消す店を指す行の数と、消える人がほかのテナントの室と発言に残る数（0 でなければ `delete-tenant.ts` に進まない）、残すテナントの弁当の行とハブの表の弁当の行（サイクルのアンカーの参加・招待を含む）を消す、残す一覧の検査（§3-12・FK の無い 3 列と、残す店と発注元の `tenantId` が同じかを含む）、バックアップ、dry-run 既定・`--production`。テナントは、自分の削除の後に `delete-tenant.ts` を呼ぶ手順にする | `prisma/scripts/bento-reset.ts`、テスト | 1 |
| 38 | 2 | 本番で一覧を作り、承認を得る（手順だけ・本番を読む・所有者の接続・承認） | — | 37 |
| 39 | 2 | 本番で消す（手順だけ・所有者の接続・承認）: 消すスクリプトで残すテナントの弁当の行とほかのテナントから消す店を指す行を消す → dry-run で手順 1 の 2 つの数が 0 → テナントを `delete-tenant.ts` で 1 つずつ → もう一度 dry-run で 0 件（§3-11） | — | 38 |
| 40 | 3 | 切り替える（手順だけ・承認・千葉さんがマージ・夜）: §4 の「切り替えの夜の手順」 | — | 36, 39 |
| 41 | 4 | 運営の道具: `bento_current_operator_is_active()`、`kitchens_operator_read`・`kitchen_accounts` の運営の読み取り（SELECT だけ）、`kitchen_operator_set_status`・`kitchen_operator_set_photo_quota`・`kitchen_operator_set_account_disabled`、`ops.kitchen.*`（一覧・中身・止める・再開・写真の枠・オーナーのログインを止める〔`disableAccount` / `enableAccount`〕・`PlatformAuditLog`）、運営のスクリプト `kitchen-ops.ts`、runbook に止め方 | migration、`routers/ops.ts`（または `ops-kitchen.ts`）、`prisma/scripts/`、runbook | 40 |
| 42 | 4 | `kitchen_signups`（何も通さない policy・関数 3 本）と `signUp`（公開・メールだけ・3 段のレート制限・返事を先に返す・`createUser` で枝を分ける・作った sub を記録・作ったユーザーにだけリンク・メール 2 種を Resend で）。service_role の鍵の配線（Vercel の env は本番の操作・承認） | migration、router、`platform/mail`、`policies.ts` | 40、#1086 が本番に入っていること |
| 43 | 4 | `onboarding.createAccount`（店の名前・発注メールの宛先・氏名・電話）と `account.*`（自分の情報・「お店を始める」〔最低限の純関数・`kitchen_submit` で自動で `APPROVED`〕）。運営へ知らせるメール（PII を載せない・送れなくても止めない） | migration、router、`platform/mail` | 41, 42 |
| 44 | 4 | `/kitchen/register`・`/kitchen/welcome`（ボタンを押して `verifyOtp`・パスワードを決める）・`/kitchen/start` の画面。ログインした後の「準備中」を `/kitchen/start` への振り分けに替える | frontend | 43 |
| 45 | 4 | 確認されない auth ユーザーを消す cron（`kitchen_signups` に記録した sub だけ・Atlas の `users` にも `kitchen_accounts` にも無い・未確認でログイン 0 回・既定は dry-run・件数のアラート） | cron の route、`server/` | 42 |
| 46 | 4 | パスワードの再設定（`/kitchen/forgot`・返事を先に返す・Atlas と共用になることを画面に書く） | router、frontend | 42 |
| 47 | 4 | お店の状態の画面（準備中・公開中・止めている・止められたときの連絡先） | `src/kitchen/` | 41, 43 |
| 48 | 4 | docs を新しい形に: `app-bento.md` の店の章、`status.md`・`design-coverage.md` の台帳、`runbook-tenant-onboarding.md` から弁当屋の開設を外す、`provision-tenant.ts` の `--apps bento` だけの開設に止めを入れる（店を作れないテナントが残るだけになるため） | docs、`provision-tenant.ts` | 40 |

- 本数は **48**（欠番は無い）。段階ごとに 0: 2 本・1: 34 本・2: 3 本・3: 1 本・4: 8 本。段階 1 の 34 本のうち 25・26 は main へ出す（第 4 版の点検・§3-5）
- 第 3 版（66 本）からの差: 改名の R1/R2 の 15 本（第 3 版の 3〜17）を 3 本（9〜11）にした。第 3 版の段階 1 の 4 本・段階 2 の 9 本を、13〜17 の 5 本にした（持ち主の種別・子へ写すトリガ・行のテナント・代理登録の店の判定が消えたため）。第 3 版の段階 4（移し替え・3 本）と段階 7・8（切り替えと片付け・5 本）を消し、消すデータと切り替えの 4 本（37〜40）と引き継ぎの 1 本（34）にした。古い経路を消す 4 本（5〜8）とテストの下ごしらえ（4）と統合ブランチ（3）と手引き（33）と seed・E2E（35）と検査（36）を足した
- `schema.prisma` を触る Issue（10・13・15・17 と、段階 4 の 41〜43）は、1 件ずつ出す（`.claude/rules/prisma-migration.md` の「schema 変更 PR は 1 wave 1 件」）
- 段階 1 の PR は、25・26 を除いて統合ブランチへの PR。弁当の切り替えが main へ入るのは 40 のマージ 1 回。25・26（Atlas の画面の組み替えと柵）は DB に依らないので、切り替えより前に main へふつうの PR で出す（§3-5・第 4 版の点検）。段階 2 の 37 も、今の形で動くスクリプトなので main へ出す
- 段階 4 の 41 は、登録（42〜44）より先に出す。止める道具が無いまま登録を開かない

---

## 6. 決めてほしいこと

### ユーザーに決めてほしいこと（2 件）

| # | 問い | おすすめ | 決めないと止まるもの |
|---|---|---|---|
| 1 | トライアルを今の形で 12 月初めに始めるか（案 B）、新しい形ができるまで待つか（案 A） | **案 B**（§3-12）。12 月初めの開始を優先するため。費用は小さくない（統合ブランチ・取り込み・残す一覧・引き継ぎ）。トライアルで直しがたくさん出ると見込むなら、または開始の日が動かせるなら案 A（開始は #1086 と §5 の 41〜44 を待つ） | 段階 2（何を残すか）と、統合ブランチを使うか |
| 2 | 切り替えの日（案 B） | **年末年始の休み**（現場が注文しない日・日は **未確認**）。間に合わなければ、受注の無い夜（締めの前後を避ける）。店と発注元（TACT）と日を合わせる | 段階 3 |

### ユーザーの決定から外す点（確かめてほしいこと・1 件）

| 決定 | この設計の判断 | 理由 | 変えるとき |
|---|---|---|---|
| D「移し替えの段階・移す途中の名残の列・一覧づくりは要らない」 | **案 B のときだけ、トライアルの分の「残す一覧」と「オーナーのアカウント 1 行の引き継ぎ」を入れる**（§3-12・§5 の 34・37・38） | D は 2026-11-27 の時点のデータ（サンプル）の話と読んだ（§1-2）。トライアルが始まると、注文と決済は実際の記録になり、消すと返金の照合と月の集計の元が無くなる。表は名前の付け替えで作り替えるので、移す途中の名残の列は作らない | 案 A を選べば、この点は無くなる。案 B でトライアルのデータも消してよいなら、§5 の 34 を外し、37 の残す一覧を空にする。そのときは、切り替えの後にトライアルの店が自分で登録し直し、発注元が店を選び直し、QR を刷り直す |

第 3 版の「決定から外した点」2 件は、どちらも無くなった。`migrationKey` は移し替えが無いので要らない。`SupplierMember` は表ごと消すので、改名の決定から外れない。

### リポジトリの決まりから外す点（確かめてほしいこと・2 件）

| 決まり | この設計の判断 | 理由 |
|---|---|---|
| Expand-Contract。「1 本に追加と削除を混ぜない」（CLAUDE.md・`.claude/rules/prisma-migration.md:10`） | 切り替えの migration は、役目ごとにファイルを分けるが、同じマージで当てる。古いコードが新しい DB で落ちる十数分を受け入れる（§3-10・§4） | Expand-Contract は、新旧のコードを同じ DB で動かし、データを失わないためにある。弁当のデータは消すか、名前の付け替えで残すので失わない。新旧を同時に動かすには第 3 版の R1/R2 が要り、複雑だった。落ちるのは弁当だけで、工事側に及ばないことを確かめた（§2-11） |
| 1 Issue ずつ main へ PR を出す | 段階 1 は統合ブランチへの PR にし、main へは 1 回で入れる（§4） | 切り替えまで、トライアルの本番を古い形のまま動かすため。どの PR も統合ブランチへの PR として独立レビューを通す |

### 既定で決めたこと（変えたいときだけ言ってもらう）

- **当面、確かめる人は置かない。弁当屋は「お店を始める」を押したら自動で認める**（user の判断・2026-11-27）。後で確かめる仕組みを入れるときに確かめるのは、営業＝運営の同じ人たち（§3-6）
- 確かめない代わりに、運営が店を止められる（当面は運営のスクリプト）。新しい弁当屋が「お店を始める」を押したら、運営に知らせが届く（§3-6）。止める道具ができてから登録を開く（§5 の 41）
- 店がカタログに出ていなければ、どの発注元も新しい注文ができない（自分のテナントの店という例外が無くなる・§3-3）
- 止めた店のオーナーも画面に入れる。受注の確認と届けたは続けられる（§3-6）
- 店を止めたときは、締め切った注文は店に送り、新しい注文だけ止める
- カタログに出す・引っ込めるのは、店が自分で
- `authSub` は消していない行の中で一意（第 3 版の点検 L1）。`kitchen_accounts` にメールは持たない（第 3 版の点検 L2・§3-1）
- オーナーの電話番号は預かる。SMS では確かめず、営業（＝運営）が後から電話をかける
- 登録のメールは Resend から送る（Supabase の文面はほかのサービスと共用のため）
- 弁当屋の画面は、まず `atlashub.jp/kitchen`。別のドメインは後から足せる
- Supabase の auth ユーザーは、弁当屋のためだけの人の分も消さない（§3-11）
- 古い形の写真の URL も読めるようにする（点の後ろの `publicKey` で引く・§3-3）

### データを見てから決めること（段階 2 の一覧で。ユーザーには一覧を見せる）

- 弁当屋のためだけのテナントの候補（§3-11 の (1)〜(7)）。条件に外れたテナントは消さない。店を持たない「要判断」のテナントは、1 つずつ決める（決めなければ消さない）
- 案 B: 残す店の `tenantId` と残す発注元の `tenantId` が同じか（同じなら、切り替えの後に `bento` の entitlement を外さない・§3-12）
- 案 B: トライアルの店のオーナーにする人。ログイン担当が 2 人以上なら、店と話して 1 人に絞る。ログインする人がいない店（代理登録の店）なら、今の手順でログイン担当を足すか、残さないか
- 案 B: トライアルの店が非公開なら、切り替えの前に公開してもらう
- 案 B: 残す行に招待ロール `"SUPPLIER"` があるか（あれば消す）

### この設計書の外で決めること

- お金の受け方（Stripe Connect か、拓斗の口座で直接か）: この設計は、口座の置き場所を店の単位にするだけで、どちらでも作り直しは無い
- 案 B で残すトライアルの店のテナントを、いつ・どう消すか（監査ログを残す形を決めてから）
- `requirements.md:108` の「セルフサインアップは作らない」との食い違いは、§5 の 1 で docs を直す

---

## 7. リスク

| リスク | 中身 | 手当て |
|---|---|---|
| 切り替えの窓で、弁当の外まで落ちる | 新旧のコードと DB がすれ違う時間に、工事側の画面や cron が弁当の表を引いて落ちる | 引く所が無いことをコードで確かめた（§2-11）。工事側の表へ FK も張っていない。切り替えの夜に工事側の画面を巡回する（§4） |
| 切り替えのマージで、DB だけが新しくなる | Vercel のチームのメンバーでない人がマージすると、デプロイが止まり、migration だけが当たる。古いアプリが新しい DB で動き続け、弁当が止まったままになる（§2-13） | 切り替えのマージは千葉さんがする。手順書の最初に書く（§4） |
| 切り替えの窓が長引く | ビルドの失敗、migration の失敗（部分適用）、引き継ぎのスクリプトの失敗 | 夜（年末年始なら注文が無い）。migration はやり直しで落ちない形（§3-10）。切り替えの前の検査で、本番と同じ形の DB に 2 回流す（§5 の 36）。前へ直す。弁当の表のバックアップを取っておく |
| migration が落ちて、以後の migration が当たらない | 切り替えの migration が本番だけで落ちると、`P3009` で以後の migration（工事側のもの・直しのもの）が当たらない。その間も Vercel は新しいコードを出すので、工事側の migration とコードが入ると工事側の画面が落ちる（`docs/runbook-production-env.md:127-131`） | 切り替えのマージから `db-migrate` が緑になるまで、main へのマージをすべて止める。落ちたら `migrate resolve --rolled-back` の後、落ちた migration のファイルを直して当て直す。新しい migration を足して直さない。所有者の接続文字列を先に用意する。`lock_timeout` で鍵を待ち続けない（§3-10・§4） |
| 本番でだけ動く枝で落ちる | `anon`・`authenticated` への `REVOKE` の枝は、ロールのある本番でだけ動く | 検査の DB に 2 つのロールを作ってから migration を当てる（§3-2・§4） |
| 切り替えで工事側の画面が壊れる | 切り替えの束に工事側の画面の変更が入ると、弁当と一緒に「前へ直す」ことになる | Atlas の画面の組み替え（§5 の 25・26）は先に main へ出す。工事側が壊れたら Vercel の instant rollback（§4） |
| 工事の案件の参加の読み取りが待たされる | `order_cycles` の policy の作り直しの鍵を、アンカーの RLS の関数が待つ（§2-11） | `lock_timeout` を掛け、作り直しを 1 本の中で続けて行う（§3-10） |
| 消すスクリプトが空振りする | 本番の `DATABASE_URL`（`atlas_app`）で流すと、RLS で弁当の行が 0 行に見え、0 件のまま通る。サンプルの店が残って、切り替えで `APPROVED` になりカタログに出る | 所有者でなければ止める。出力にロールを載せる（§3-11） |
| 消す順で `delete-tenant.ts` が落ちる | ほかのテナントの行が消す店を RESTRICT の FK で指す。消える人がほかのテナントの室と発言に残る | 消すスクリプトが先、`delete-tenant.ts` が後。数が 0 でなければ進まない（§3-11） |
| トライアルの発注元の弁当を止める | 残す店と残す発注元が同じテナントのとき、店のテナントの `bento` を外すと、発注元の QR と画面と締めが止まる | 違うテナントで、§3-11 の (2)〜(4) に当たるときだけ外す（§3-12） |
| 戻せない | Vercel を古いデプロイに戻しても、DB が新しいので弁当は動かない | 戻さず前へ直す（§4）。戻す migration は作らない |
| 締めの途中で窓に入る | 締めの cron が確定の途中で落ちると、拾い直しが二度と自動で送らない（`bento-cutoff/route.ts:339-341`） | 締めの時刻の前後を避ける（§4） |
| Stripe の通知が窓の間に落ちる | Webhook が 500 を返す（`stripe/webhook/route.ts:80`） | Stripe が後で送り直す。この口の再送の設定は **未確認**。切り替えの夜に Stripe の画面で再送の通りを見る |
| 統合ブランチが main とずれる | トライアルの直しが main に入り、統合ブランチの改名・削除とぶつかる。古い店の画面の直しは捨てることになる | 改名はスクリプトで当て直す（§3-10）。週に 1 回以上取り込む。トライアルの間の main の弁当の PR は不具合の直しだけ。直しが多いと見込むなら案 A（§6 の 1） |
| 古い日付の migration が切り替えの後に入る | 統合ブランチより前の日付の弁当の migration が、切り替えの後に main へ入ると、CI（空の DB に名前の順）では先に当たって緑、本番では後に当たり、改名した表に触って落ちる（第 3 版の点検 H4 と同じ形） | 切り替えの 1 週間前から弁当の表の migration を main に出さない。切り替えの migration の日付をマージの直前に付け直す（§4）。切り替えの後に、切り替えより前の日付の migration ディレクトリを足すと赤になる静的なテスト（今ある migration の名前を固定した一覧）を §5 の 36 で足す |
| policy が古い関数を指したまま | policy は関数を OID で持つ。関数だけ作り直すと、policy が古い関数を呼び続ける（第 3 版の点検 C1・H2） | 関数と policy を同じ migration で落として作り直す（§3-3）。`pg_proc`・`pg_policies` に古い名前 0 の検査（§5 の 13・36） |
| 工事会社が店を書く | アプリのバグで、テナントの文脈から店やメニューを書く | テナントの文脈の書き込みの policy が無い（§3-3）。実 DB のテストで、テナントの文脈から 6 表に書けないことを固める |
| 店がカタログに出ないと誰も注文できない | 自分のテナントの店という例外が無くなった。非公開のまま身内で使う店は、新しい注文ができない | 案 B のトライアルの店は、切り替えの前に公開しているかを確かめる（§3-12） |
| トライアルの店がほかの発注元から見える | 公開すると、カタログで全部の発注元から見える | 場のビジネス（11-26）の考えに沿う。困るなら、店が非公開にすれば新しい注文が止まる（その代わりトライアルの発注元も止まる） |
| 引き継ぐ人がいない | トライアルの店が代理登録の店で、ログインする人がいない | 段階 2 の一覧で見つける。今の手順でログイン担当を足すか、残さないかを決める（§6） |
| 消すスクリプトが工事側を消す | 見分けを誤って、工事会社のテナントを消す（代理登録の店を持ち、まだチャネルを作っていない発注元は、店を持ち発注していない形になる） | 条件 (1)〜(7) のすべてに当たるもの（店を自分で営んでいた印と、`SELF` だけの会社を含む）だけを候補にし、判断の材料を並べた一覧を人が見て承認する。店を持たないテナントは自動では候補にしない。消すのは `delete-tenant.ts`（名前の確認・バックアップ・1 tx）。ほかのテナントにも居る人・運営者は消さない（§3-11） |
| 消した後に作られた弁当の行が残る | 段階 2 の後、切り替えまでの間に誰かが作る | 切り替えの前の検査で、残す一覧の外の弁当の行が 0 件をもう一度見る（§3-11） |
| バックアップの JSON に PII が入る | `delete-tenant.ts` のバックアップは、消える人の行を含む（`:168`） | 置き場所と消す日を runbook に書く |
| 登録の口が `signUp` だけでない | sub は誰でも持てるので、`onboarding.createAccount` と「お店を始める」で店を作ってカタログに出られる | 3 つとも段階 4 で、#1086 と運営の道具の後に出す。切り替えの時点では載せない（§3-4・§3-6） |
| 確かめずに公開した店が、実在しないか届けない | 当面は自動で認めるので、実在しない店や届ける気の無い店もカタログに出る。QR の注文は先払いで、届かなければ返金とチャージバックは拓斗が負う（`docs/app-bento.md:509`） | 店を選ぶのは注文する会社の管理者で、カタログに出ただけでは注文は入らない。「お店を始める」で運営に知らせ、営業が電話をかける。疑わしい店は運営が止める（§3-6）。最初の注文の前に営業が電話で確かめる運用を runbook に書く |
| 店が自分で再開する・状態を偽る | 状態を変える関数が、誰が動かしたかを引数で信じると偽れる | actor は GUC で照らす（運営の分は `platform_operators` を見る）。INSERT と UPDATE は invoker のトリガで止める（§3-3・§3-7） |
| 守る列を足し忘れる | 状態の列を足したときに、トリガの守る列に入れ忘れると、アプリのロールから書ける | 守る列の一覧を静的なテストで固める（§3-3・§5 の 14） |
| 参照の列で非公開の店を読む | 発注元が非公開の店の id を自分の行に書けば、取引のある店として読める | 参照の列のトリガ。`kitchen_orders` だけは「そのサイクルの注文から導かれる店か」（§3-3） |
| 同じ注文のほかの店の明細が読める | `order_lines` の店の側の読み取りが注文の単位だと、同じ注文に入った別の店の品名・単価・数量が開く | 明細の単位にする（§3-3・§5 の 13） |
| sub と店を結ぶ行を書き換えられる | `kitchen_accounts` を全開にすると、バグ 1 つで `authSub` か `kitchenId` を書き換えて他の店に入れる | 全開にしない。引き当ては定義者権限の関数 1 本、id の変更はトリガで止める（§3-3） |
| トークンの取り違え | 弁当屋の context が `users` を引いたり、Atlas の router に弁当屋の procedure が載ったりすると、片方のトークンで相手に入れる | 入口・router・context・tRPC の instance を分ける。`lint:arch`・静的なテスト・両向きの caller のテスト（§3-4） |
| 漏れた招待コードで Atlas のアカウントを取られる | **今すでにある**。公開サインアップが開いているので、誰でも sub を持てる | #1086 で手当てする（前提）。#1086 が本番に入るまで、登録を開かない（§3-4） |
| Data API から新しい表と関数に触られる | 今は `public` が公開されていないので触れない。ただしプロジェクトは共用 | 新しい表は REVOKE、新しい関数は `PUBLIC` から EXECUTE を外す。切り替えと登録の前に、`public` が公開されていないことを見る（§3-3） |
| 今ある RLS 無効の表と関数 | 今ある RLS 無効の 16 表と、今ある定義者権限の関数（`bento_cycle_owned_by_current_tenant`・アンカーの `app_*`）は、`public` が公開スキーマに入ると開く | この設計の範囲外（`20260820120000_cron_heartbeat_rls/migration.sql:20-24` の注記）。作り直す弁当の関数 7 本は `PUBLIC` に与えない |
| ほかのサービスとログインを共用している | `auth.users`・メールのテンプレート・リダイレクト URL・レート制限が、ほかの 5 つのサービスと共用 | テンプレートは使わず、リンクは管理の API で作って Resend で送る。レート制限はこちらで先に掛ける。片付けは自分で記録した sub だけ |
| メールの有無が漏れる | GoTrue の公開の口（`/signup`・`/otp`・`/magiclink`・`/recover`）が、本文か時間で出し分ける | 約束は「Atlas と弁当屋の backend の経路では漏らさない」に限る（§3-4）。公開の口からの漏れは受け入れる |
| 先回りの登録・公開の口がこちらの登録を邪魔する・誰もパスワードを決めないまま確認済みになる | §3-4 の手元の GoTrue の確かめのとおり | パスワードはリンクを開いた人が決める。`verifyOtp` の直後に `updateUser`。`/kitchen/forgot` で決め直せる（§3-4） |
| パスワードが共有になる | 同じメールの人は、弁当屋で変えると Atlas も変わる | 承知の上（11-27 の 4）。画面に書く |
| 管理の鍵（service_role）が増える | すべての auth ユーザーを作り・消せる | サーバーの env だけに置く。使うファイルを静的なテストで固定する。Vercel の env の変更は承認を得る |
| 運営の権限が広い | 店を止めるのは `PlatformOperator`（全テナントを横断できる） | 当面は画面を作らずスクリプトで呼ぶ。`PlatformAuditLog` に残す |
| 写真で DB を埋められる | 店を量産するたびに枠が増える | 店ごとの枠。自動で認めた店は小さい枠（案: 50 枚）。全体の上限、レート制限（§3-7） |
| PII が鍵の付け替えで読めなくなる | `rekey.ts` が `users` しか見ないと、`kitchen_accounts` が復号できなくなる | §5 の 15 で対象に足す（引き継ぎで PII が入る前） |
| 監査ログの名前が新旧で混ざる | 改名の前の行は `targetType='Supplier'`・`bento.supplier.*`、後の行は `Kitchen`・`bento.kitchen.*` | 過去の行は書き換えない。後で読む画面を作るときは、対応表を 1 か所に置く |
| 押した人の列に 2 種類の id が入る | 進み具合・届けたの「押した人」の列に、切り替えの前は `users.id`、後は `kitchen_accounts.id` が入る | 表示に使う所が無いかを §5 の 21 で確かめる。使うなら、切り替えの migration で残す行の値を空にする |
| 部品を作り直す量 | 弁当屋の画面は Atlas の部品を使わないので、受注・メニュー・その日の画面を作り直す | 画面ごとに Issue を分ける（§5 の 29〜32） |
| 文書どうしの食い違い | セルフサインアップ（`requirements.md:108`）、Connect（`app-bento.md:502,509`）、代理登録の店（`app-bento.md:170` と runbook `:153-154`）、サービス名、業務メールの決まり（`tech-stack.md:93`）、supplier の名前 | §5 の 1・11・48 で直す |
| 完全に分けたいとき | パスワードの共有や、auth ユーザーの消し方の気づかいをやめたい | 代わりの案: ログイン用の Supabase のプロジェクトを弁当屋で別にする（DB は 1 つのまま）。§3-4 の「sub を引く表で分ける」はそのまま使える |

### 未確認のまま残っていること

- 本番に、トライアルの店と発注元がもう作られているか。トライアルの店が店のテナントの店か、代理登録の店か。ログイン担当の人数。非公開か
- 本番にある店のテナントの数と、弁当屋のためだけのテナントの数。代理登録の店があるか
- 本番の `anchor_participants.role`・`anchor_invitations.role` に `"SUPPLIER"` の行があるか
- トライアルの始まる日と、現場の年末年始の休みの日
- Stripe の Webhook の再送の設定（拓斗のアカウントの側）
- Supabase の自動のバックアップの有無と戻し方
- Vercel の Skew Protection が有効か
- 改名する識別子の数（消すコードを除いた数・§5 の 9 で数える）
- トライアルの日が「TACT との事業の約束」であることの出典（作業の記録・2026-11-24・リポジトリの中に無い）
- Vercel の instant rollback で、切り替えの前のデプロイに戻せるか（手順は §4。実際に戻したことは無い）
- 店の側で明細を数える所が `linesForShop` のほかにあるか（§5 の 20）
- 進み具合・届けたの押した人の列を表示に使う所があるか（§5 の 21）
- このリポジトリで統合ブランチを使った前例があるか
- `squash` で千葉さんがマージしたときに Vercel のデプロイが通るか（作業の記録に未確認とある。切り替えは `--merge`）
- 本番で `public` が Data API の公開スキーマに入っていないことは 2026-11-27 に確かめた。切り替えの直前にもう一度見る
- 第 3 版から引き継いだ未確認: `/kitchen/welcome` の先読み、`hashed_token` から `verifyOtp` を呼ぶ形が弁当屋のクライアントで動くか、`[...rest]` の 404、ほかの 5 つのサービスが Auth の設定に何を頼っているか、Supabase の SMTP、`(atlas)` へ移したときに黙って狭まる走査がほかに無いか、dependency-cruiser が `globals.css` の import を拾うか、写真の URL がメールに残っているか

第 4 版で確かめて、未確認から外したもの（2026-11-27・main `76d31a94`）: 弁当の表が工事側の表へ FK を張っていないこと、工事側の画面・ナビ・ホーム・context が弁当の表を引かないこと、cron `alerts` が弁当の規則しか持たず、読む表を切り替えで変えないこと、PR の CI がどのブランチへの PR でも回ること、knip が PR の CI で回ること、`delete-tenant.ts` がほかのテナントにも居る人と運営者を残すこと、PII の暗号文に追加の認証データ（AAD）が無いこと（`platform/crypto/pii-crypto.ts:22-27`。引き継ぎは復号して暗号化し直すので、これには頼らない）。第 4 版の点検で外したもの: Prisma が 1 本の migration を 1 つの tx で流すこと（`20260915120000_rooms_find_or_create_unique/migration.sql:14`）、宣言していない部分索引が drift に出ないこと（同 `:11-12`）、月の注文書が `bento_monthly_sheet_dispatches.kitchenId` だけで店を引く所が無いこと（`internals.ts:1229-1242`）

第 3 版で確かめたもの（本番の Supabase の設定・手元の GoTrue v2.199.0 の動き・`git grep` の件数）は、§3-4 と第 3 版の「未確認のまま残っていること」のとおり。第 3 版の未確認のうち、本番の PostgreSQL の版（`security_invoker` のため）と、view を通す `ON CONFLICT`・`FOR NO KEY UPDATE` は、view を使わなくなったので要らなくなった

---

## 点検の指摘の扱い

第 1 版・第 2 版の点検（`critique-security.md`・`critique-feasibility.md`・第 2 版の点検）の記録は、第 3 版（`design-v3.md` の「点検の指摘の扱い」）に残した。ここには、第 3 版の点検（2026-11-27）の指摘が第 4 版の形でまだ当てはまるかを書く。

| 指摘 | 中身（短く） | 第 4 版 | 反映先 |
|---|---|---|---|
| C1・H2・H5 | policy は関数を OID で持つ。関数を作り直すと policy が古い関数を指したまま | **当てはまる**（関数を作り直すため）。ただし policy も一緒に落として作り直すので、OID を保つ改名は要らない。`PUBLIC` の EXECUTE は、作り直す 7 本すべてで外す | §3-3「ポリシー」、§3-10、§5 の 13・36、§7 |
| H1 | `kitchen_orders` の参照のトリガで、止めた店の日の締めが落ちる | **当てはまる** | §3-3（導かれる店か）、§5 の 14 |
| H3 | `kitchen_accounts` を `atlas_app` に全開にしない | **当てはまる** | §3-3、§5 の 15 |
| H4 | 改名の間に、ほかの PR の古い日付の migration が古い名前を使う | **形を変えて当てはまる**（統合ブランチの間の main の migration） | §4、§7 |
| M1 | 参照のトリガの「行のテナント」が書けない | **当てはまらない**（自分のテナントの店の例外が無い） | — |
| M2 | 代理登録の店をカタログから外すときの、ほかのテナントの参照 | **当てはまらない**（代理登録の店が無い） | — |
| M3 | `order_lines` の店の読み取りを明細の単位に | **当てはまる** | §3-3、§5 の 13 |
| M4・M9 | auditAction と入力の `<target>Id` を同じ PR で | **当てはまる**（`setGuestCapacity`） | §3-6、§3-10、§5 の 10 |
| M5 | 逆の置き換えは `@@map` の文字の変化を見逃す | **当てはまる**（改名の 1 手目で `@map` を足すため） | §3-10、§5 の 9・10 |
| M6 | 改名の文のやり直し | **当てはまる** | §3-10 |
| M7 | 依存の抜け | §5 を切り直した | §5 |
| M8 | 自テナントの条件を `TENANT` だけにすると移した店が止まる | **当てはまらない**（持ち主の種別が無い）。代わりに「非公開の店には誰も注文できない」を §3-3・§3-12 に書いた | §3-3、§3-12 |
| M10 | ユーザーの決定から外す判断を確かめずに既定にした | 外す点を §6 に立てた（1 件・案 B のときだけ） | §6 |
| L1 | `authSub` を部分でない一意にすると、消した sub で店を作れない | **決めた**（部分一意） | §3-1、§6 |
| L2 | `emailEnc` の出どころ | **決めた**（持たない） | §3-1、§6 |
| L3 | 移した店の写真の枠と鍵が 2 通り | **当てはまらない**（並走が無い） | — |
| L4 | view を通す `ON CONFLICT` | **当てはまらない**（view を使わない） | — |
| L5 | ラチェットの範囲 | **当てはまる** | §3-10、§5 の 9 |
| L6 | Skew Protection | **当てはまる**（切り替えの後の古いタブ） | §4、未確認 |
| L7 | 運営の閲覧の監査の書き先 | 揃えた（`PlatformAuditLog`） | §3-2、§3-6 |
| L8・L9 | R1 の migration の例外・逆の置き換えの対象 | R1 が無くなった。L9 の「足した `@map` の行を比較から外し、数を固定する」は残す | §3-10 |

第 4 版の点検（2026-11-27）の扱いは、末尾の「第 4 版の点検（2026-11-27）」に書いた。

---

## 前の版から外したもの

第 1 版・第 2 版で外したものは、第 3 版の「前の版から外したもの」に残した。第 4 版で外したもの（第 3 版の場所）:

| 外したもの | 理由 |
|---|---|
| 持ち主の種別 `ownerKind`（`TENANT` / `SELF`）と、持ち主の決め方の案 O1〜O3（§3-1・§3-2） | C。店はどこにもぶら下がらない（A） |
| 店の表の CHECK 3 本（`TENANT` は tenantId を持つ・状態は `SELF` だけ・`SELF` は tenantId を持たない）（§3-2） | `tenantId` も種別も無い。状態はどの店も持つ |
| 持ち主の列を守るトリガ（`tenantId`・`ownerKind`）（§3-2） | 列が無い。状態の列を守る部分だけ残した |
| 子の 5 表へ `tenantId` を親から写すトリガ、6 表の `tenantId` の NOT NULL を外す段（§3-2・§5 の 20・21） | 子も `tenantId` を持たない（A）。列を落とす |
| アカウントは `SELF` の店だけを指すトリガ（§3-2） | 種別が無い |
| 代理登録の店（§3-8 の K1〜K3）、カタログの `TENANT` の扱い、段階 7 のカタログの切り替え、ほかのテナントの参照の検査（§3-3） | C |
| `bento_current_kitchen_ids()` がテナントの店と kitchen の店の両方を答える形（§3-3） | 店はテナントに属さないので、kitchen の GUC だけで答える |
| 参照の列のトリガの「行のテナントが持つ店」と、行のテナントの出し方の表（§3-3） | 自分のテナントの店という例外が無い |
| 自テナントの注文の条件（段階 2〜7 は tenantId・段階 7 から `TENANT` か `APPROVED`）（§3-3） | 同上。掲載中かだけ |
| 写真の古い形の URL を代理登録の店のために残す（§3-3） | 代理登録の店が無い。古い形の URL は、残す店のために `publicKey` で引くだけにした |
| 段階 4（今の店を移す）・段階 7（切り替え）・段階 8（片付け）と、その入る条件・検査・dry-run（§4・§5 の 41〜43・62〜66） | D。移し替えをしない。案 B の残す一覧と引き継ぎ（§3-12）だけが残る |
| `approvedVia` の `MIGRATED` | 移し替えが無い。運営が認めた店は `OPERATOR` |
| 改名の R1（トライアルの前に main へ）と R2（M1〜M3・古い名前の view・写し合う列・関数の OID を保つ改名・凍結・PostgreSQL 15 の条件）（§3-10・§4・§5 の 3〜17） | 弁当が十数分止まるのを受け入れ、1 回の切り替えにした（§4） |
| 招待ロール `"SUPPLIER"` を 3 手で `"KITCHEN"` に替える（§3-10・§5 の 13） | 弁当屋は Atlas の招待で入らない。ロールごと消す |
| Atlas の側の `bento.kitchen.*`（改名した `bento.supplier.*`）を代理登録の店に絞る（§3-6） | B・C。手続きごと消す |
| `SupplierMember` を改名しない・段階 8 で消す（§3-10・§6） | 統合ブランチで消し、切り替えで表を落とす |
| `migrationKey`（§3-2・§6） | 移し替えが無い |
| 2 店以上の担当がいるときの移し替えの止まり方（§3-1） | 移し替えが無い |
| `kitchen_accounts.emailEnc`（§3-2） | 持たないと決めた（§3-1） |
| 「新しい定義者権限の関数」から改名する今の 7 本を外す扱い（§3-3 の EXECUTE の扱い） | 7 本は作り直すので、新しい関数として `PUBLIC` から外す |

---

## 第 4 版で変えたこと（2026-11-27）

- §1-1 に、2026-11-27 のユーザーの決定 A〜I を足した。11-26 と第 3 版の項目のうち、第 4 版で変わったものに印を付けた
- §1-2 を、A〜I の読み方に書き直した（RLS で守る・D の「今のデータ」は 11-27 の時点・ハブの表の弁当の行・G の `tenantId`・`SupplierMember` は消す）
- 冒頭の「1 ページの要約」を新しい形で書き直した
- §2 に、2-11（切り替えの窓で弁当の外まで落ちるかの確かめ）・2-12（トライアルの実態）・2-13（本番への出し方の事実）を足した
- §3-1・§3-2: 店と子の表から `tenantId` を落とした。`ownerKind`・CHECK の 3 段・持ち主のトリガ・子へ写すトリガを消した。状態はどの店も持つ（既定 `DRAFT`）。`approvedVia` は `AUTO` / `OPERATOR`。切り替えの時点で残る店は `APPROVED`・`OPERATOR`。`supplier_members` は落とす。`authSub` は部分一意、メールは持たない（第 3 版の点検 L1・L2 を決めた）
- §3-3: 店の側の 6 表に、テナントの文脈の書き込みの policy を置かない（B を DB で守る）。店の読み取りの関数 7 本と policy 11 本を、kitchen の GUC だけで答える形に作り直す（落としてから作るので、OID の罠に当たらない）。カタログは `APPROVED` と公開だけ。参照の列のトリガから「行のテナント」を外した。`canUseKitchenForDropOff` は掲載中かだけ。写真の配信は `publicKey` だけで引き、古い形の URL も受ける。運営の読み取りから `SELF` の絞りを外した
- §3-4: 登録の口は `signUp` だけでなく、`onboarding.createAccount` と「お店を始める」もそうだ、と足した。3 つとも段階 4 で #1086 と運営の道具の後に出す
- §3-5: Atlas の画面の移動も統合ブランチの中で行う。古い店の部品と新しい部品が並んで動く期間が無くなった。発注元が店を選ぶのはカタログだけにする
- §3-6: Atlas の側の `bento.shop.*`・`bento.supplier.*`・`bento.menuItem.*`・`bento.dailyMenu.*`（34 本）を消す。権限と監査の鍵は `bento.kitchen.setGuestCapacity` だけ残す。止めた店のオーナーも入れる
- §3-7: 状態から `SELF` の前提を外した。写真の枠の鍵を店ごとにし、形を変えてよいことにした
- §3-8: 代理登録の店は作らない、に書き換えた
- §3-10: 改名と消すものを分けた。R1/R2 を、統合ブランチの中のコードの改名と、切り替えの migration の 2 手にした。切り替えの migration を役目ごとに 5 本に分けた
- §3-11（新しい節）: 消すデータ・消さないデータ・弁当屋のためだけのテナントの見分け方・手順と承認
- §3-12（新しい節）: トライアルをどちらの形で走らせるか。トライアルが始まるとデータがサンプルでなくなることを示し、案 B（おすすめ）と案 A を比べた。案 B の残す一覧と引き継ぎ
- §4: 段階を 0〜4 にした。切り替えの窓で止まるもの・止まらないもの、統合ブランチの決まり、切り替えに入る条件、切り替えの夜の手順、戻さず前へ直すこと、採らなかった形、案 A のときの違い
- §5: Issue を 66 本から 48 本に切り直した（番号を詰めた・依存を直した）
- §6: 決めてほしいこと 2 件（トライアルの形・切り替えの日）、ユーザーの決定から外す点 1 件（案 B のトライアルの分）、リポジトリの決まりから外す点 2 件（Expand-Contract・統合ブランチ）。第 3 版の「決定から外した点」2 件は無くなった
- §7: 切り替えの窓・DB だけ新しくなるマージ・戻せない・統合ブランチのずれ・消すスクリプトの見分け・カタログに出ないと注文できない・登録の口、を足した。移し替え・view・写し合う列・M1〜M3・代理登録の店・移した店の注文の止まり方のリスクを外した
- 「点検の指摘の扱い」を、第 3 版の点検が第 4 版で当てはまるかの表にした。古い版の記録は第 3 版に残した

---

## 第 4 版の点検（2026-11-27）

点検の指摘 24 件を、main `76d31a94` のコードで確かめて扱った。直した 21 件、記録だけ 1 件、誤りとして直さなかった 1 件、ほかの指摘と同じなのでまとめた 1 件（直した数に入れない）。§5 の Issue の数は変わらない（48 本・0: 2・1: 34・2: 3・3: 1・4: 8）。前提 A〜I に反する直しはしていない。

| # | 見方・重さ | 指摘（短く） | 扱い | 反映先 |
|---|---|---|---|---|
| 1 | model-rls・HIGH | `kitchens_orderer_read` が明細の品目の店とゲスト注文の店を覆わない。月の注文書・下見・集計で黙って落ちる | **直した**。`internals.ts:1014-1029,1235-1246`・`bento.ts:1687-1690,2007-2010`・`bento-guest-monthly.ts:33-40` で確かめた。対象に `order_lines`・`guest_order_lines` の品目の店と `guest_orders.kitchenId` を足し、テストと §5 の 13 の受け入れに入れた。月の注文書の「台帳だけで店を引く所」の未確認も閉じた | §3-3、§5 の 13、§7 |
| 2 | model-rls・MEDIUM | 届けたの届け先を見るかを「13 で決める」と書いたまま、どこにも入っていない | **直した**。今の WITH CHECK も届け先を見ない（`20261124120000:122-130`）、確かめはアプリ層だけ（`shop-progress.ts:161-170,285-286`）。`bento_dropoff_is_delivered_by_kitchen` を WITH CHECK に足すと決めた | §3-3、§5 の 13 |
| 3 | model-rls・MEDIUM | 運営が `disabledAt` を書く経路が無い。`:437` と `:585` の食い違い。トリガが守る列が足りない | **直した**。`ops.kitchen.disableAccount` / `enableAccount` と `kitchen_operator_set_account_disabled` を足した。運営は SELECT だけにそろえた。トリガで `role`・`disabledAt`・`deletedAt` も守る | §3-1、§3-3、§3-6、§5 の 15・41 |
| 4 | model-rls・LOW | 注文・サイクル・拠点の単位の関数が「既定の店なら開く」を引き継ぐ | **直した**（食い違い）。今の関数に既定の店の OR がある（`20260810120000:39-51,76-83`）。明細の単位にする理由（どの店も別の事業者）と、アプリ層が自店の明細 0 件の注文を落とすこと（`internals.ts:505-513`）に食い違う。明細の規律にそろえた | §3-3、§5 の 13 |
| 5 | model-rls・LOW | `menu_items` の kitchen の policy を FOR ALL にすると物理的に消せ、締めが止まる | **記録だけ**（守りを強める好み）。今の `menu_items_tenant_isolation` も FOR ALL（`20260809170000:45-49`）で、設計書の事実に誤りは無い。DELETE を置かないか、BEFORE DELETE のトリガにするかは、§5 の 13 の実装で決める | — |
| 6 | deploy-delete・HIGH | 切り替えの migration が落ちたときの戻り方が無い（`P3009`） | **直した**。`runbook-production-env.md:127-131` と `db-migrate.yml:52,80-92` で確かめた。main へのマージの止め、resolve の後にファイルを直して当て直す、所有者の接続文字列の用意、`lock_timeout` を足した | §1 の要約、§3-10、§4、§5 の 3、§7 |
| 7 | deploy-delete・HIGH | 切り替えの束に Atlas の画面の組み替えが入る | **直した**。25・26 は DB に依らないので、先に main へふつうの PR で出す。工事側が壊れたときだけ Vercel の instant rollback を使う。入る条件の目視に工事側の画面を足した | §1 の要約、§3-5、§4、§5 の 25・26、§7 |
| 8 | deploy-delete・MEDIUM | 消す順が逆で、`delete-tenant.ts` が RESTRICT の FK で落ちる | **直した**。`delete-tenant.ts:228,237,246,291`、FK（`20260721000000…:138,156`・`0_init:571,577`）で確かめた。消すスクリプトが先、`delete-tenant.ts` が後にし、ほかのテナントからの参照の数と、消える人が残る室・発言の数を 0 で止める | §3-11、§5 の 37・39、§7 |
| 9 | deploy-delete・MEDIUM | 消すスクリプトをどのロールで流すかが無い。`atlas_app` だと 0 件で空振りする | **直した**。本番の `DATABASE_URL` は `atlas_app`（`runbook-production-env.md:18`）、`delete-tenant.ts:32,42` はロールを見ない。所有者でなければ止める、出力にロールを載せる、を足した | §3-11、§4、§5 の 34・37・38・39、§7 |
| 10 | deploy-delete・MEDIUM | 見分けの (1)〜(5) に、代理登録の店を持つ発注元が当たる | **直した**。条件に「店を自分で営んでいた印（有効な `SupplierMember` がそのテナントの Membership を持つ）」と「会社が `SELF` だけ」を足し、一覧に判断の材料を出す | §3-11、§5 の 37、§7 |
| 11 | deploy-delete・MEDIUM | 13 で `tenantId` を落とすと、seed の書き直し（35）まで `typecheck:scripts` が赤 | **直した**。`ci.yml:101` が PR でも回す、`seed-demo.ts:652` ほかが `supplier.upsert` を持つことを確かめた。13 の触る所に seed と `check-db-role.ts`・`mail-smoke.ts` の型の最小の直しを足し、消すスクリプトは 13 の後の取り込みで外す | §5 の 13・36 |
| 12 | deploy-delete・MEDIUM | `anon`・`authenticated` を外す枝が本番で初めて動く | **直した**。`docker-compose.yml`・`ci.yml` に 2 つのロールの作成が無い（grep 0 件）。検査とテストの DB に先に作る | §3-2、§3-3、§4、§5 の 13・36、§7 |
| 13 | deploy-delete・LOW | 未確認の 2 点（Prisma の tx・部分索引の drift）はリポジトリに答えがある | **直した**（事実）。`20260915120000_rooms_find_or_create_unique/migration.sql:11-12,14` で確かめた。未確認から外し、STAFF の足し方に「値を足す migration と使う migration を分ける」を書いた | §3-1、§3-2、§3-10、§7 |
| 14 | deploy-delete・LOW | 案 B の残す発注元の検査が FK の無い 3 列を見ない | **直した**（食い違い: 上限と月の注文書を残すと書きながら、指す先を見ていない）。`schema.prisma:965,1252,1270` で確かめた | §3-12、§5 の 37 |
| 15 | deploy-delete・LOW | 店を作らなかった弁当屋のテナントが残る。サイクルのアンカーの参加も残る | **直した**（事実）。`delete-tenant.ts:85-90,248-250` は anchorId をチャネルと案件だけで集める。店を持たないテナントは「要判断」の欄に出し（発注元の開設直後と形が同じなので自動の候補にはしない）、サイクルのアンカーは消すスクリプトで消す | §3-11、§5 の 37 |
| 16 | consistency・HIGH | 残す店のテナントの `bento` を無条件に外すと、同じテナントの発注元の弁当が止まる | **直した**。`bento-guest-access.ts:22,66` で、App が無効ならゲストの入口が一律 404 になることを確かめた。「違うテナントで (2)〜(4) に当たるときだけ外す」とし、一覧に同じかを出す | §3-11、§3-12、§4、§6、§7 |
| 17 | consistency・MEDIUM | 消す順が逆（8 と同じ） | **8 にまとめた**（同じ根拠・同じ直し）。`schema.prisma:1003,1086` の FK も同じ向きであることを確かめた | §3-11 |
| 18 | consistency・MEDIUM | policy の作り直しの鍵で、工事の案件の参加の読み取りが待たされる | **直した**。`20260726031702_rls_anchor_participation/migration.sql:18-30,35` で、関数が invoker・`LANGUAGE sql` で `order_cycles` を読むことを確かめた。§2-11 の行を直し、`lock_timeout` と、作り直しを 1 本の中で続けることを足した。窓の表に待ちを書いた | §2-11、§3-10、§4、§7 |
| 19 | consistency・MEDIUM | `kitchens_orderer_read` の抜け（1 と同じ） | **直した**（1 と同じ直し。別の見方からの同じ指摘なので 1 件として数えた）。§7 の未確認も閉じた | §3-3、§7 |
| 20 | consistency・MEDIUM | トライアルのおすすめの根拠が揃っていない（遅れの言い方が 3 通り・費用を数えていない・案 A が #1086 待ち） | **直した**。遅れは「どちらも見積もっていないので言えない・案 A は 12 月初めに始められない」に 1 つにした。案 B だけの作業を表に足した。案 A が #1086 と §5 の 41〜44 を待つことを書いた。TACT の約束の出典は **未確認** と書いた | §1 の要約、§3-12、§4、§6、§7 |
| 21 | consistency・MEDIUM | 見分けで発注元を消しうる（10 と同じ）。(4) が他社の案件への参加を見ない | **直した**（10 と合わせた）。(4) に `project_parties` と `anchor_participants.participantTenantId` を足した（`schema.prisma:292-314,674-679`） | §3-11 |
| 22 | consistency・LOW | 消すハブの行に `attachments` が無く、`messages` の削除が FK で落ちる | **誤り。直さない**。`attachments_messageId_fkey` は `ON DELETE SET NULL`（`0_init/migration.sql:583`。`delete-tenant.ts` の注記も「メッセージへの FK は SetNull」）。発言を消しても添付の行は `messageId` が null になるだけで、削除は落ちない。C-4 で弁当の室に添付を作る経路も無い | — |
| 23 | consistency・LOW | 15 の PII の手助けが使う所より先に入り、knip が赤 | **直した**（§2-13 の自分の書き方と食い違う）。手助けは 34 と同じ PR に入れる | §5 の 15・34 |
| 24 | consistency・LOW | F-57 の出典 `app-bento.md:66` は空の行 | **直した**（事実）。`docs/app-bento.md:62` に直した | §2-12、§3-12 |

- 数え方: 直した 21 件は 1〜4・6〜16・18〜21・23・24。1 と 19、10 と 21 は同じ直しを 2 つの見方から指摘されたものだが、19 と 21 は足した中身（§7 の未確認を閉じる・(4) の参加）があるので直した数に入れた。17 は 8 と中身が同じなので、まとめた
- 前提との関係: 2・4 は店の側の読み書きを狭める直しで、A（店はテナントに属さない）と B（工事会社は店を書けない）を変えない。7 は工事側の画面の変更を切り替えから外すもので、I（工事側の本番を止めない）に沿う。8〜10・15・16 は D（消してよいのは弁当のデータと弁当屋のためだけのテナント・アカウント、工事側は消さない、承認を得てから消す）を守るための直し
- トライアルのおすすめは **案 B のまま**。12 月初めの開始を優先する限り、案 A は B（店は弁当屋さんが自分で作る）のもとで #1086 と段階 4 の登録を待つので間に合わない。ただし案 B の費用は小さくないと書き直し、直しが多いと見込むときと、開始の日が動かせるときは案 A、とした（§3-12・§6 の 1）
