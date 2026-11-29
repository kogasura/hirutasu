# 昼タス 引き継ぎの材料: 写せる部品の棚卸し（reuse）

調べた日: 2026-11-28。元: `C:/Users/yuuki_okubo/dev/atlas-workspace`（main・`76d31a94`）。パスはリポジトリの根からの相対。
行数は `wc -l` で数えた。テストの数は `it(` / `test(` で始まる行を grep で数えた（`each` の展開は数えない）。

## 0. 読み方

### 判断の 4 段

| 判断 | 意味 |
|---|---|
| **写す** | ファイルをそのまま持っていく。import の行先を直す程度 |
| **写して直す** | 骨は残す。Atlas の前提（テナント・RLS の GUC・Membership・entitlement）を外す |
| **作り直す** | 規律と境界値だけを写す。コードは新しい形で書く |
| **写さない** | 新しい形に要らない（会社の注文・Atlas の hub の仕組み） |

### Atlas にしかない前提（どの部品にも出てくる）

| 前提 | 出てくる所 | 新しい形での扱い |
|---|---|---|
| `tenantId`（発注元テナント）が全部の行の持ち主 | guest_* の表すべて・`OrderCycle`・`MenuItem` | 持ち主は **運営（1 つ）** と **kitchen** の 2 つになる。guest_* の `tenantId` は落とす。店の側の表は `kitchenId` を持ち主にする（`vendor-look/vendor-screens.html` の「表の設計」の案と同じ） |
| `STRIPE_TENANT_ID`（決済を受ける唯一のテナント） | `stripe-env.ts`・`stripe-wiring.ts`・`bento-guest-access.ts`・Webhook の `metadata.tenantId` 照合 | 運営が 1 つなので要らない。env から外す。Webhook の照合は「この app の注文か」の印（例 `metadata.app`）に替える |
| QR の合言葉の形 `<tenantId>.<乱数>` | `apps/bento/guest-token.ts`・`bento-menu-image.ts` の写真の URL | テナントの RLS を張るために前に付けていた（`guest-token.ts:1-4` のコメント）。新しい形では乱数だけにできる |
| RLS の GUC `app.current_tenant_id` を `setTenantLocal` で張る | `server/rls.ts:18-21`・`inGuestTenant`（`bento-guest-access.ts:53-62`）・migration の policy すべて | 公開の経路（QR・Webhook・cron）はテナントの文脈を張らない。境界はアプリ層（合言葉のハッシュで引く）と DB ロールで持つ。kitchen のログインの経路だけ `app.current_kitchen_id` 相当の GUC で RLS を掛ける案がある（未確定・下の未確認） |
| 弁当 App の有効化（`moduleEntitlement`・`BENTO_APP_KEY`） | `bento-guest-access.ts:64-70`・`bento-guest-payment.ts:228-233`・`bento-cutoff-sweep.ts`（テナントごとの絞り） | 外す。代わりに kitchen の状態（`APPROVED` で公開中）と、QR・届け先が止まっていないかを見る |
| 監査の実行者＝テナントの OWNER_ADMIN | `writeGuestOrderAudit`（`bento-guest-payment.ts:80-123`）が `membership` から引く。いなければ throw | 実行者を User に縛らない監査の表にする（`actorKind`＝GUEST / WEBHOOK / SWEEP / KITCHEN / OPERATOR・`actorId` は null 可）。「監査が書けなければ業務ごと戻す」の規律は残す |
| enforce（5 段の権限の柵）・`enforcedProcedureWithInput`・`p("bento.xxx")` | 管理系・店の procedure すべて | 新しいロール 3 つ（運営者・kitchen のオーナー・QR の注文者）で作り直す。QR の注文者は今と同じ公開の procedure |
| `appError({ messageKey: "bento:error.…" })` の i18n キー | どの router も | 新しいリポジトリの error の形に合わせて付け替える。キーの一覧は写してよい |
| `routers/bento/internals.ts`（2,022 行）への依存 | guest 系の多くが `BENTO_APP_KEY`・`NOT_FOUND_KEY`・`assertSupplierUsable` などを引く | internals ごとは写さない。要る定数と関数だけを抜き出す |

---

## 1. QR の注文（公開の procedure）

### 1-1. `backend/src/server/routers/bento-guest.ts`（534 行）

- 役割: 注文者（アカウントなし）の 5 本。`menu`（:241-299）・`create`（:302-400）・`status`（:403-428）・`cancel`（:434-517）・`legal`（:524-533）。入出力の zod は :84-178。メニューの読み `loadGuestCatalog` は :181-225
- 守っている規律:
  - 作成は「[tx1] PENDING を作ってコミット → [tx の外] 決済画面を作る → [tx2] 決済画面の ID を記録」（:314-399）。作れなければ EXPIRED にして枠を戻す（:372-393）
  - 取消のロックの順は **サイクルの行 `FOR NO KEY UPDATE` → 注文の行**（:454-485）。返金の依頼は tx の外（:503-515）
  - 受付中＝OPEN かつ「今 < 締切 − 40 分」を SQL で引く（:250-256）。表示は最大 5 日（:81）
  - 返すのは本人の注文だけ。呼び名は返さない（:9）
- Atlas に依存している所:
  - `admitGuestToken` / `inGuestTenant` / `findGuestEntry` / `findGuestOrder` / `findGuestLegal`（`bento-guest-access.ts`）経由でテナントと RLS に依存
  - `orderCycle.findMany({ where: { tenantId, status: "OPEN", … } })`（:251-256）＝サイクルが発注元テナントの持ち物
  - `canUseSupplierForDropOff({ viewerTenantId: entry.tenantId, … })`（:191）＝他テナントの店を使えるかの判定
  - `writeGuestOrderAudit`（OWNER_ADMIN を引く）
  - `legal` は `BentoSetting`（テナントの設定の行）から読む
- 新しい形での直し方:
  - `tenantId` を引数から全部落とす。`inGuestTenant(ctx, tenantId, cb)` は素の `ctx.tx(cb)` にする
  - サイクルの持ち主を決め直す（kitchen × 日 か、届け先 × 日 か・未確定）。`where` をその持ち主で書き直す
  - `canUseSupplierForDropOff` は「kitchen が APPROVED で公開中か」の判定に替える（配達の都道府県の判定は残すかを決める）
  - 特商法の表記の販売者は運営（1 つ）。`BentoSetting` ではなく運営の設定（env か 1 行の表）から読む
- 判断: **写して直す**。procedure の形・zod・tx の分け方・ロックの順はそのまま使える

### 1-2. `backend/src/server/bento-guest-access.ts`（203 行）

- 役割: 公開の入口の柵。`requireGuestStripe`（:30-33）・`admitGuestToken`（:39-50・形の確認 → ハッシュ → レート制限を DB の前に掛ける）・`inGuestTenant`（:53-62）・`bentoEnabled`（:64-70）・`findGuestEntry`（:87-116・QR → 届け先 × 店 → 加算額）・`findGuestOrder`（:134-176）・`findGuestLegal`（:190-203）
- Atlas に依存している所: ほぼ全部。`parsed.tenantId !== stripe.tenantId`（:46）・`setTenantLocal`（:59）・`moduleEntitlement`（:65）・`dropOff.channel.tenantId`（:103-106・届け先がチャネル経由でしかテナントを持たない）
- 直し方:
  - 残す: 「理由を出し分けず一律 404」（:22-27）・「レート制限はハッシュをキーに DB の前で掛ける」（:47-48）・「アプリ層でも持ち主を確かめる」の考え
  - 外す: テナントの照合・`setTenantLocal`・`bentoEnabled`・チャネルの判定
  - 足す: kitchen の状態（APPROVED・公開中・止められていない）と届け先（運営が作る・止めていない）の確認
- 判断: **作り直す**（100 行に満たない形になる見込み）

### 1-3. `backend/src/apps/bento/guest-token.ts`（65 行・純関数）

- 役割: 合言葉の形・分解・生成（:14-47）と公開画面のパス（:52-64・`/g/<QR>`・`/g/order/<完了画面用>`・決済画面の戻り先）
- Atlas 依存: 形が `<tenantId>.<乱数>`（:1-4・:14-19）
- 直し方: 乱数だけの形にする（24 バイト・base64url 32 文字の強さは残す）。`formatGuestToken` / `parseGuestToken` は「乱数の形か」だけを見る関数に縮める。パスの関数はそのまま
- ⚠️ 発行（QR を作る）と照合が同じ形・同じハッシュ関数を使う（:9-10）。片方だけ変えると全部の QR が効かなくなる
- テスト: `guest-token.test.ts`（70 行・3 本）
- 判断: **写して直す**

### 1-4. `backend/src/apps/bento/guest-capacity.ts`（158 行・純関数）

- 役割: 上限・押さえ枠・受取番号の判定。定数（:13-40: 既定の 1 日の上限 30・押さえ枠 10・1 回の上限 null＝無制限・呼び名 20 文字・呼び名の保持 90 日・加算額の天井 10,000 円・食数の天井 1,000・仮押さえ 35 分・受付終了は締切の 40 分前）。`remainingCapacity`（:57-59）・`admitGuestOrder`（:68-77）・`admitPaidTransition`（:86-97）・品目ごとの上限（:103-134）・`checkGuestOrderingOpen`（:142-148）・`holdExpiresAtFrom`（:151-153）・`nextReceiptNo`（:156-158）
- Atlas 依存: なし（`cycle.ts` の `checkCycleMutable` と `types.ts` の `CycleStatus` だけを引く）
- テスト: `guest-capacity.test.ts`（226 行・22 本）
- 判断: **写す**。定数の値は user 決定（2026-10-02・2026-11-03）なので値も写す

### 1-5. `backend/src/apps/bento/guest-menu.ts`（101 行・純関数）

- 役割: 売値＝店の価格＋加算額（`buildGuestMenu` :36-56）・日替わりの未登録の日は出さない・明細の解決（`resolveGuestLines` :77-101・出した品目だけ・重複と 0 以下を拒む・品名と価格はスナップショット）
- Atlas 依存: なし（`daily-menu.ts` の `menuDisplay` を引く）
- 直し方: 加算額の持ち主が「届け先（現場）」で、運営の取り分（user 決定 2026-11-28）。意味は今と同じなのでコードは変わらない
- テスト: `guest-menu.test.ts`（99 行・3 本）
- 判断: **写す**

### 1-6. `backend/src/apps/bento/guest-checkout-text.ts`（45 行・純関数）

- 役割: 決済画面の支払ボタンの上の文（特商法 12 条の 6・お届けと取消の条件）。1,200 文字に収める（:32-45）。JST の書式（:11-26）
- Atlas 依存: なし。文言は G-01 の画面と揃える約束（:6）
- テスト: 42 行・2 本
- 判断: **写す**（文言は新しい画面に合わせて見直す）

### 1-7. `backend/src/server/bento-guest-capacity.ts`（325 行・DB）

- 役割: 上限を DB で守る。`lockGuestCapacity`（:39-42・`pg_advisory_xact_lock(hashtextextended(cycleId:supplierId))`）・`loadGuestCapacityLimits`（:48-57・行が無ければ既定値）・`countGuestCapacity`（:64-85）・`loadGuestItemCounts`（:92-140）・`createPendingGuestOrder`（:164-229・tx1）・`markGuestOrderPaid`（:245-325・PAID と受取番号）
- 守っている規律（:4-16 の表）:
  - 作成は advisory lock だけを取り、サイクルの行はロックしない（逆順のデッドロックを作らない）
  - PAID への遷移は **サイクルの行（`FOR NO KEY UPDATE`）→ advisory lock → 注文の行**
  - PAID にするときは仮押さえの有無に関係なく上限を判定し直す（自分の仮押さえは除いて数える）
  - 既に PAID なら同じ受取番号を返す（冪等）。CANCELED は PAID に戻さない
  - 受取番号は `max(receiptNo)+1` をサイクルの行のロックの下で振る（:313-314）
- Atlas 依存:
  - `tenantId` を `where` と `GuestCapacity` の一意キー（`tenantId_supplierId` :53）に使う
  - 呼び出し側がテナント文脈を張った tx で呼ぶ前提（:15）
  - サイクルの表 `order_cycles`（生の SQL :256-258）
- 直し方: `tenantId` を落とし、上限の行の持ち主を kitchen にする（運営が 1 つなので「発注元 × 店」の組は「店」だけになる）。advisory lock のキーは `(サイクル, kitchen)` のまま。生の SQL の表名を新しい名前に替える
- ⚠️ advisory lock は作成と PAID の **両方** が取る（:37）。片方だけにすると上限を越える
- テスト: `bento-guest-capacity.db.test.ts`（606 行・11 本・GC-D1〜D11）。35 件を同時に PAID にしても 30 件で止まる、などを実 DB で見る
- 判断: **写して直す**（いちばん価値の高い部品。ロックの順を変えない）

### 1-8. `backend/src/server/routers/bento-guest-admin.ts`（702 行）

- 役割: 管理者の QR の操作。決済の準備状況（:215-233）・届け先と QR（:235-376・`create` / `issueQr` :320-343 / `revokeQr` :345-360 / `setMarkup`）・上限（:378-456）・品目の上限（:458-521）・特商法の表記（:523-559）・注文の一覧と一括返金（:561-）
- 新しい形との対応:
  - 届け先（現場）と QR を作るのは **運営者**（user 決定 2026-11-28）。`issueQr` / `revokeQr` / `setMarkup` / 一括返金は運営者の画面に移す
  - 1 日の上限・押さえ枠・品目の上限を誰が決めるかは未確定（kitchen が自分の店の値を持つのが素直・未確認）
- Atlas 依存: enforce（`p("bento.…")`）・`requireTenantId`・`requireGuestPaymentTenant`（`STRIPE_TENANT_ID` の柵）・`dropOffPoint.channel.tenantId`（:328-331）・`assertSupplierUsable`（internals）
- 判断: **作り直す**。`issueQr` の「合言葉はこの応答でだけ返し、DB はハッシュだけ」「再発行は上書き＝古い QR は無効」「停止は柵の外（止めるのは常に安全側）」（:315-319・:345）と、一括返金の「DISPATCHED の後に限る・ロックの順は取消と同じ・返金の依頼は tx の外で注文ごとに捕まえて続ける」（:10-15）を写す

---

## 2. Stripe（決済画面・Webhook・返金・拾い直し）

### 2-1. `backend/src/apps/bento/payment-gateway.ts`（62 行）

- 役割: Stripe を知らない口（`PaymentGateway` :44-55）と返金の状態の写像（`toRefundStatus` :58-62）
- Atlas 依存: `CheckoutSessionInput.tenantId`（:10-11）だけ
- 直し方: `tenantId` を落とす（代わりに app の印を入れるなら足す）
- 判断: **写す**

### 2-2. `backend/src/apps/bento/stripe-gateway.ts`（141 行）

- 役割: Stripe の実装（`createStripeGateway` :66-141）。`allowed_payment_method_types`（カードと PayPay）・`expires_at` を必ず明示・冪等キー（作成 `guest-checkout:<注文 ID>`・返金は注文 ID）・打ち切り 10 秒・再試行 1 回・最悪 20.5 秒（:21-34）
- Atlas 依存: `metadata: { guestOrderId, tenantId }`（:95 付近）
- 直し方: `metadata.tenantId` を落とし、別の決済と見分ける印（例 `app: "hirutasu"`）を入れる
- ⚠️ `allowed_payment_method_types` は API 2026-09-30 の書き方（:86-87 付近のコメント）。SDK の版（`stripe` `^23.0.1`）と合わせて写す
- テスト: `stripe-gateway.test.ts`（235 行・7 本・手元の HTTP サーバーへ向ける）
- 判断: **写して直す**

### 2-3. `backend/src/apps/bento/stripe-webhook.ts`（121 行・純関数）

- 役割: 署名の検証（:11-13）と、Stripe の event を出来事に写す（`toGuestPaymentEvent` :72-121）。対象は `checkout.session.completed` / `async_payment_succeeded` / `expired` / `refund.created|updated|failed` / `charge.refunded`。`customer_details`（メール等）は写さない
- Atlas 依存: `metadataOf` が `tenantId` を読む（:65-69 付近）
- 直し方: `tenantId` の代わりに app の印を読む
- テスト: 176 行・11 本
- 判断: **写して直す**

### 2-4. `backend/src/server/bento-guest-payment.ts`（417 行）

- 役割: 出来事を DB の状態に写す。`writeGuestOrderAudit`（:80-123）・`requestGuestOrderRefund`（:143-170・失敗は null で `refundStatus=PENDING` のまま）・`decideCheckout`（:176-288）・`handleRefundUpdated`（:290-348・部分返金は状態を変えない・SUCCEEDED を戻さない）・`handleGuestPaymentEvent`（:354-402）・`attachCheckoutSession`（:405-411）・`markCheckoutCreationFailed`（:414-417）
- 守っている規律: 状態を変えずに 2xx（関係ない通知・livemode 違い）／4xx は署名不正だけ／冪等は状態遷移で（イベント ID の表を作らない）／既に PAID なら entitlement の判定より前に返す（:219-224・受取番号を渡した注文を取消さない）／返金の依頼は tx の外
- Atlas 依存:
  - `deps.tenantId`（`STRIPE_TENANT_ID`）と `event.tenantId` の照合（:371-380）
  - `runInTenantTransaction`（:52）
  - `moduleEntitlement`（:228-233）→ APP_DISABLED なら返金して取消
  - `writeGuestOrderAudit` が `membership` の OWNER_ADMIN を引く（:93-106）
- 直し方:
  - `tenantId` の照合を「app の印があるか」に替える。印の無い通知は今の `unrelated` と同じく黙って 2xx
  - `runInTenantTransaction` は素の `db.$transaction` に
  - APP_DISABLED は「kitchen が止められている」に替えるかを決める（止めた店に払った人を返金に倒すか・未確認）
  - 監査は新しい監査の表に書く（実行者を User に縛らない）
- テスト: `bento-guest-payment.db.test.ts`（652 行・16 本）
- 判断: **写して直す**

### 2-5. `backend/src/server/bento-guest-sweep.ts`（298 行）

- 役割: 15 分ごとの拾い直し。期限切れ（PENDING ∧ 期限から 10 分）と返金待ち（CANCELED ∧ PENDING ∧ refundId なし ∧ 5 分経過）を 50 件ずつ（:51-58）。**先に決済画面を閉じ、閉じた後の状態を見てから決める**（:160-199）。支払い済みなら Webhook と同じ `handleGuestPaymentEvent` に流す。片付かない注文は `updatedAt` を進めて列の後ろへ（:112-131）。打ち切りの時刻で次を始めない
- Atlas 依存: `runInTenantTransaction(deps.db, deps.tenantId, …)`（:203）・`where` の `tenantId`（:122・:143・:226・:232）
- 直し方: `tenantId` を落とすだけでほぼ動く
- テスト: `bento-guest-sweep.db.test.ts`（758 行・15 本）
- 判断: **写して直す**

### 2-6. 配線と env

| パス | 行数 | 役割 | 判断 |
|---|---|---|---|
| `backend/src/platform/config/stripe-env.ts` | 198 | 3 つの env が揃って有る／無いの判定・鍵の種類と環境の突き合わせ（`stripeKeyKind` :59-63）・`APP_BASE_URL` の正規化（:74-95）・PayPay（`STRIPE_PAYPAY=on`）・本番でテスト鍵を許す `STRIPE_TEST_KEY_IN_PRODUCTION`（`resolveStripeEnv` :103-198） | **写して直す**。`STRIPE_TENANT_ID` を外して 2 つ（鍵・Webhook の秘密）にする。`VERCEL_ENV` を本番の判定に使っている（:112） |
| `backend/src/server/stripe-wiring.ts` | 53 | env から配線を組む。不備でも throw しない（現場向けの経路だけ止まる） | **写して直す**（`tenantId` を落とす） |
| `backend/src/server/guest-payment-setup.ts` | 58 | 管理画面の「決済の準備状況」。他テナントの管理者に見せない（:102-111） | **作り直す**（運営者の画面だけに出す。テナントの柵は要らない） |
| `frontend/src/app/api/stripe/webhook/route.ts` | 82 | 503（env 不足）／400（署名）／200／500（処理の失敗・返金の依頼の失敗は 5xx で再送させる :175-180）。生の body で検証。backend の import はハンドラの中 | **写す**（import の行先と通知の口を直す） |

---

## 3. 締め（自動の締めと発注メール）

### 3-1. `backend/src/server/bento-cutoff-sweep.ts`（704 行）

- 役割: 締切を過ぎたサイクルを自動で締め、店ごとに焼き込み、発注メールを送る。15 分ごと
- 送らない側の柵（:7-22。新しい形でも全部要る）:
  1. 過去のお弁当の日は対象にしない（`serviceDateFloorJst` :276-279）
  2. 締切から 12 時間を過ぎたら自動では送らない（`MAX_LATE_HOURS` :255）
  3. お弁当の日の正午（JST）以降も送らない（`pastServiceDayNoonJst` :268-270）
  4. 監査が書けなければ確定しない
  5. 確定できない（保存則違反）サイクルは飛ばす
  6. メールは tx の外。送る **前** に「試した」印（UNKNOWN）を書き、読んだときの状態を条件に楽観ロック（`internals.ts:1401-1476`）
  7. 確定だけ済んで送れていない発注を 15 分待ってから拾い直す（`RECOVERY_GRACE_MINUTES` :101）
- Atlas 依存（重い）:
  - テナントを全部回す（`db.tenant.findMany`・`moduleEntitlement` で絞る）
  - 会社の注文（`Order`）と現場の注文を合わせて焼き込む `bakeSupplierOrders`（`internals.ts:1973-2011`）と `loadDispatchOrders`（`internals.ts:1909-1959`）。合わせた全量で保存則を見る
  - 監査の実行者を OWNER_ADMIN から選ぶ・`createTxAuditRecorder`（`core/audit/tx-write.ts`）
  - `withTenantContext`（per-op で GUC を張る拡張クライアント・`rls.ts:50-75`）
- 直し方: QR の注文だけになるので、焼き込みは「その日・その kitchen の PAID の注文の明細を品名で足す」だけになる（会社の注文の振り分け・既定の店・保存則の多くは要らない）。テナントのループは kitchen のループに替える
- テスト: `bento-cutoff-sweep.test.ts`（1,490 行）・`bento-cutoff-sweep.db.test.ts`（986 行）。会社の注文の場面が大半で、そのままは使えない
- 判断: **作り直す**。上の柵 7 つと、境界の関数 `serviceDateFloorJst` / `pastServiceDayNoonJst` / `isSweepConcurrentLoss`（:298-301・P2025 だけを「負け」とする）は **写す**

### 3-2. 時刻の打ち切り

| パス | 行数 | 判断 |
|---|---|---|
| `backend/src/platform/cron/deadline.ts`（`pastCronDeadline`） | 21 | **写す** |
| `frontend/src/server/cron-lifetime.ts` / `cron-timing.ts` | 136 / 109 | **写す**（中身は読んでいない・未確認。cron の route が使う） |
| `frontend/src/app/api/cron/bento-guest-sweep/route.ts` | 223 | **写して直す**。`CRON_SECRET` が無ければ拒む（fail-closed）・tx の上限（5 秒・待ち 3 秒・`statement_timeout` 5 秒）を予算に足す・`maxDuration` 120 |
| `frontend/src/app/api/cron/bento-cutoff/route.ts` | 417 | **作り直す**（3-1 に合わせる） |
| `frontend/vercel.json` の `crons` | — | 締め・拾い直しは `*/15 * * * *`。呼び名の消去は `45 18 * * *`（UTC＝JST 3:45）。`regions: ["hnd1"]`（東京） |

### 3-3. 呼び名の消去 `backend/src/server/bento-guest-nickname-purge.ts`（127 行）

- 役割: お弁当の日から 90 日で `nicknameEnc` を消す（日に 1 回）。消したら監査を 1 行
- Atlas 依存: テナントを全部回す・監査の実行者を OWNER_ADMIN から引く・`runInTenant`
- 直し方: テナントのループを外し、1 本の更新にする
- 判断: **写して直す**（呼び名は任意のまま・user 決定 2026-11-28）

---

## 4. 受取番号

- 採番は `markGuestOrderPaid` の中（`bento-guest-capacity.ts:313-314`）。純関数は `nextReceiptNo`（`guest-capacity.ts:156-158`）
- 一意は `@@unique([cycleId, receiptNo])`（`schema.prisma:1281-1310` の中）。番号は **サイクルの中で店をまたいで連番**（GC-D9）
- DB の CHECK: PAID は番号を必ず持つ・番号は PAID か CANCELED のときだけ（4 章の表）
- 新しい形での注意: サイクルの持ち主を kitchen にすると、番号は kitchen × 日の中の連番になる。届け先 × 日 にすると届け先ごとの連番になる（どちらにするか未確定）
- 判断: **写す**（持ち主の列だけ直す）

---

## 5. 店の進み具合と届けた

| パス | 行数 | 役割 | Atlas 依存 | 判断 |
|---|---|---|---|---|
| `backend/src/apps/bento/shop-progress.ts` | 105 | 3 段（作る数を確かめた → 作り終えた → 届けた）。取り消しは最後に押したものだけ。2 度押しは `noop`。`decideProgress`（:65-95）・`isCheckStale`（:101-105） | なし（`CycleStatus` だけ） | **写す** |
| `backend/src/server/routers/bento/shop-progress.ts` | 511 | `bento.shop.progress.*`（店が押す）と `bento.dispatch.progress`（発注元が読む）。訂正の版（`correctionVersion`）を送り返させる | `assertShopMember`（`internals.ts:540-556`・`SupplierMember` と `supplier.tenantId`）・enforce・`requireTenantId`・行の持ち主は店のテナント | **作り直す**。kitchen のアカウント（オーナー 1 人）で引く。訂正発注は QR の注文だけなら起きにくい（要るかは未確認） |
| `schema.prisma` の `SupplierDayProgress`（:1144-1162）・`SupplierDelivery`（:1166-1183）と migration `20261124120000_bento_supplier_progress`（165 行） | — | 行の形と RLS | `tenantId`＝店のテナント・policy は `app.current_tenant_id` | **写して直す**。`kitchenId` を持ち主に |

- テスト: `shop-progress.test.ts`（110 行・4 本）・`bento-shop-progress.db.test.ts`（行数は数えていない・未確認）

---

## 6. メニュー・日替わり・写真

### 6-1. メニューと日替わり

| パス | 行数 | 役割 | 判断 |
|---|---|---|---|
| `backend/src/apps/bento/daily-menu.ts` | 104 | 日替わりの枠（`MenuItem.isDaily`）とその日の品名（`DailyMenu`）。未登録の日は `pending`（枠の名前を品名に流用しない） | **写す** |
| `backend/src/apps/bento/pricing.ts` | 50 | 金額の計算（`lineAmount` 等・中身は読んでいない） | **写す**（未確認の部分あり） |
| `backend/src/server/routers/bento.ts` の `shop` router（:2094-2511 付近）: `myShops`・`orders`・`history`・`menuCreate`（:2253）・`menuUpdate`（:2295）・`menuSoftDelete`（:2341）・`dailyMenuList`（:2388）・`dailyMenuBulkUpsert`（:2413）・`dailyMenuReplaceMonth`（:2440） | — | 店のメニューの操作 | **作り直す**（`assertShopMember` と enforce に依存。`internals.ts` の `upsertDailyMenus`（:1760-1817）・`replaceDailyMenusForMonth`（:1818-1908）の規律を写す） |
| `frontend/src/core/bento/menu-file.ts` / `menu-file-zip.ts` / `menu-paste.ts` | 未数 | メニューの取り込み（ファイル・貼り付け） | 要るかは未確認 |

### 6-2. 写真（上げる・配る・縮める）

| パス | 行数 | 役割 | Atlas 依存 | 判断 |
|---|---|---|---|---|
| `backend/src/server/bento-menu-jpeg.ts` | 203 | JPEG を区切りから作り直す（EXIF・XMP・コメント・EOI の後ろを落とす・JFIF の縮小画像も落とす）。依存を足さない | なし | **写す** |
| `backend/src/server/bento-menu-image.ts` | 237 | base64 を戻す（:50-53）・`publicKey`（24 バイト）・配信の URL・認証なしの読み出し（`serveMenuImage`・レート制限 3 段） | URL が `<tenantId>.<publicKey>`（:7-11）・`setTenantLocal`（:26） | **写して直す**。URL を `<publicKey>` だけにし、GUC を外す |
| `backend/src/server/routers/bento/menu-image.ts` | 201 | 上げる・外す。1 MB・JPEG だけ・差し替えで `publicKey` を作り直す・テナントごとに 500 枚まで | `assertShopMember`・enforce・テナントの枚数 | **作り直す**（枚数の上限は kitchen ごとに） |
| `frontend/src/app/api/bento/menu-image/[token]/route.ts` | 80 | 配信。`Cache-Control: public, max-age=31536000, s-maxage=86400, immutable`・404 は `no-store`・`nosniff`・Upstash の障害は 503（fail-closed） | なし（backend を呼ぶだけ） | **写す** |
| `frontend/src/core/bento/MenuPhotoInput.tsx` | 181 | ブラウザで長い辺 1,200px の JPEG に縮める（canvas・品質 0.85 → 0.7 → 0.55 で 1 MB に収める） | なし | **写して直す**（見た目を DADS に） |
| `frontend/src/ui/Thumbnail.tsx` | 17 | 一覧のサムネイル（画像なしの枠） | なし | **作り直す**（DADS の `.photo` に合わせる） |
| `backend/src/platform/ratelimit/policies.ts` | 81 | `MENU_IMAGE_IP_POLICY` 600/分・`MENU_IMAGE_KEY_POLICY` 60/分・`MENU_IMAGE_GLOBAL_POLICY` 300/分・`GUEST_QR_TOKEN_POLICY` 1,200/分・`GUEST_ORDER_TOKEN_POLICY` 120/分 | なし | **写す**（値の根拠のコメントごと） |

- サムネイルの生成（サーバーでの縮小版）は **無い**。縮めるのはブラウザで 1 回だけ（`MenuPhotoInput.tsx:5-6`）。配信は原寸の 1 枚
- 写真は Postgres の `bytes` に置いている（`MenuItemImage`・`schema.prisma:914-929`）。量が増えたら Storage へ移す前提（`menu-image.ts:45-50`）
- テスト: `bento-menu-jpeg.test.ts`（310 行・7 本）・`bento-menu-image.test.ts`（438 行・20 本）・`test-support/menu-jpeg.ts`（55 行・テスト用の JPEG を組む）

---

## 7. 発注メール（Resend）

| パス | 行数 | 役割 | Atlas 依存 | 判断 |
|---|---|---|---|---|
| `backend/src/platform/mail/types.ts` | 46 | `MailSender` の口・`MailResult`（失敗の `kind`: timeout / connect / http / unknown） | なし | **写す** |
| `backend/src/platform/mail/resend-sender.ts` | 151 | Resend を fetch で直に叩く。1 通 10 秒で打ち切る（`AbortSignal.timeout`） | なし | **写す** |
| `backend/src/platform/mail/from-env.ts` | 61 | `MAIL_MODE=console|resend`・`RESEND_API_KEY`・`MAIL_FROM`・`MAIL_TIMEOUT_MS` の検査（:51-61） | なし | **写す** |
| `backend/src/platform/mail/console-sender.ts` | 29 | 手元では送らずログ | なし | **写す** |
| `backend/src/apps/bento/order-email.ts` | 162 | 件名と本文（`composeOrderEmail` :110-162）。現場からの注文の節は受取番号・呼び名・品目を 1 件 1 行（:84-92）。呼び名の改行・制御文字を畳む（`oneLineNickname` :68-72） | 会社の注文の節（`dropOffs`）と訂正の形が混ざる・`tenantName` を差出人に | **写して直す**（QR の注文の節だけを残す。差出人は運営） |
| `backend/src/apps/bento/mail-format.ts` | 25 | `jpDate`・`jpDateShort`・`jpMonth`・`yen` | なし | **写す** |
| `backend/src/server/bento-guest-order-email.ts` | 68 | その日・その店の PAID を受取番号の順に読む（:13-58）。呼び名は送る直前に復号し、復号できなければ呼び名なしで載せる（:60-68） | `where` の `tenantId` | **写して直す** |
| `internals.ts` の `sendSupplierOrdersTracked`（:1401-1476） | — | 送る前に UNKNOWN の印を書く・読んだときの状態を条件にする（二重発注を防ぐ）・成功だけ `dispatchedAt` | `supplierOrder`・`tenant.name`・`mailRecipients(so.supplier)` | **作り直す**（規律を写す） |

- テスト: `order-email.test.ts`（283 行・20 本）・`mail.test.ts`（326 行・21 本）
- ⚠️ 発注メールは今は弁当屋への主な知らせ。新しい形では kitchen がログインして見るのが主で、メールは補助になる見込み（未確認）

---

## 8. PII の暗号化（platform/crypto）

| パス | 行数 | 役割 | 判断 |
|---|---|---|---|
| `backend/src/platform/crypto/pii-crypto.ts` | 109 | AES-256-GCM（ランダムな IV・`v1:<iv>:<tag>:<cipher>`・:25-56）と HMAC-SHA256 の blind index（:64-66）。`createPiiCrypto`（:100-109）の `hashToken` を QR・完了画面・写真の合言葉のハッシュに使う | **写す** |
| `backend/src/platform/crypto/keys.ts` | 61 | `PII_ENCRYPTION_KEY` / `PII_INDEX_KEY`（base64・32 バイト・2 つは別の鍵・欠けたら起動で落とす :47-56） | **写す** |
| `backend/src/platform/crypto/from-env.ts` | 19 | singleton | **写す** |
| `rekey.ts`（206）・`verify-contract.ts`（299）・`backfill.ts`（98）・`display-name.ts`（52） | — | 鍵の付け替え・契約の検査・既存の行の埋め直し・表示名 | 写さない（データを引き継がない・user 決定 2026-11-27）。`rekey.ts` は鍵を替える日に要る（中身は読んでいない・未確認） |

- Atlas 依存: なし（node:crypto だけ）
- 新しい形で暗号化する列: 呼び名（`nicknameEnc`）・kitchen のオーナーの氏名と電話（`vendor-screens.html` の案）。店の連絡先（電話・住所）は法人の情報として平文（今の `Supplier` と同じ扱い・`schema.prisma:815-861` のコメント）
- テスト: `pii-crypto.test.ts`（128 行・22 本）・`keys.test.ts`（46 行）

---

## 9. 監査

| パス | 行数 | 役割 | Atlas 依存 | 判断 |
|---|---|---|---|---|
| `backend/src/core/audit/write.ts` | 179 | enforce の step5 の書き込み（決して throw しない）・`notifyBestEffort`・失敗のマーカー | `AuditEntry`（enforce の型）・`mapAuditEntry` | **作り直す** |
| `backend/src/core/audit/tx-write.ts` | 217 | 業務の tx の中で書き、失敗すれば throw して業務ごと戻す。素の client を型で弾く `TxOnlyClient`（:50-51） | enforce・`tenantId` | **作り直す**（`TxOnlyClient` の型の技は写す） |
| `backend/src/core/audit/map.ts` | 236 | 操作名から監査の行に写す | Atlas の権限の語彙 | 写さない |
| `backend/src/server/platform-audit.ts` | 41 | テナントに属さない操作の監査（`PlatformAuditLog`） | `operatorId`・`actorId`（User） | **写して直す**（運営者の監査の形の手本になる） |
| `bento-guest-payment.ts:80-123`（`writeGuestOrderAudit`） | — | 注文の出来事の監査（`actorKind`・`event`・`eventId`・`detail`） | OWNER_ADMIN を実行者に | **写して直す**（`metadata` の形はそのまま使える） |

- 新しい形の監査の表は 2 つの案がある: 店と運営の操作（`kitchen_audit_logs`・`vendor-screens.html` の案）と、注文の出来事。1 つにまとめるかは未確定

---

## 10. 営業日・JST の日付

| パス | 行数 | 役割 | 判断 |
|---|---|---|---|
| `backend/src/apps/bento/cycle.ts` | 121 | `isBusinessDay`（:16-23・土日・祝日・臨時休業）・`businessDaysOfMonth`（:39-50）・`checkCycleMutable`（:59-64・**ロールを引数に取らない**＝管理者の例外を型で作らない・境界は締め側）・`canAdvanceCycle`（:70-72・OPEN → CLOSED → DISPATCHED だけ）・`deriveCutoffAt`（:90-107・締切の時刻は JST）・`monthRangeUtc`（:116-121） | **写す** |
| `backend/src/apps/bento/types.ts` | 28 | `CycleStatus`・`BentoCalendar`（holidays・closures） | **写す** |
| `bento-cutoff-sweep.ts` の `serviceDateFloorJst`（:276-279）・`pastServiceDayNoonJst`（:268-270） | — | JST の今日・お弁当の日の正午 | **写す**（cycle.ts の隣へ移す） |
| `frontend/src/core/bento/jp-holidays.ts` | 67 | 内閣府の CSV からの祝日の表（2026〜2027-11-23）。年に 1 回の更新が要る。表に無い月は null | **写す** |

- 日付の約束: `serviceDate` は `@db.Date` で **JST の日付を UTC 0 時** として持つ（`cycle.ts:112`）。JST は UTC+9 の固定（DST なし）
- 祝日は計算で除かず、休業日として登録する（`jp-holidays.ts:3-5`・user 判断 2026-09-16）。新しい形で誰が休業日を持つか（kitchen ごと）は未確定
- テスト: `cycle.test.ts`（190 行・33 本）・`jp-holidays.test.ts`（未数）

---

## 11. DB の CHECK 制約と migration の書き方

### 11-1. 写す CHECK（migration `20261028120000_bento_guest_order`（173 行）:94-136 ほか）

| 表 | 制約 |
|---|---|
| `drop_off_points` | `guestMarkup >= 0` |
| `guest_capacities` | `dailyLimit >= 0`・`holdLimit >= 0`・`maxPerOrder IS NULL OR >= 1`（`20261103120000`） |
| `guest_item_limits` | `dailyLimit >= 0`（`20261103130000`） |
| `guest_orders` | `status IN ('PENDING','PAID','CANCELED','EXPIRED')`・`refundStatus IS NULL OR IN ('PENDING','SUCCEEDED','FAILED')`・`amount >= 0`・`receiptNo IS NULL OR >= 1`・**`status <> 'PAID' OR receiptNo IS NOT NULL`**・**`receiptNo IS NULL OR status IN ('PAID','CANCELED')`** |
| `guest_order_lines` | `quantity >= 1`・`unitPrice >= 0`・**`salePrice >= unitPrice`**・`taxRate IN (8,10)` |
| `menu_item_images` | `contentType IN ('image/jpeg','image/png','image/webp')`・`byteSize > 0 AND <= 1048576 AND octet_length(bytes) = byteSize`（`20261126150000`・95 行） |
| `menu_items` | `unitPrice >= 0`・`taxRate IN (8,10)`（schema のコメント・migration の場所は確かめていない＝未確認） |

### 11-2. 書き方の規律（写す）

- CHECK は Prisma の schema に書けないので migration の生の SQL で足す。`DO $$ … EXCEPTION WHEN duplicate_object` で包み、再実行で落ちない形にする（`20261103130000` の :2・`20261124120000` の :8）
- 追加と削除を 1 本に混ぜない（Expand-Contract）。今のデータは引き継がないので、新しいリポジトリの最初の migration は 1 本で作ってよい（未確認・決め事）
- RLS の policy（`tenant_isolation`・`supplier_read`・`catalog_read`）は `app.current_tenant_id` に縛られている。**写さない**。新しい GUC と policy は作り直す

### 11-3. 写す表の形（`schema.prisma`）

| モデル | 行 | 新しい形での直し |
|---|---|---|
| `GuestQr` | 1230-1244 | `tenantId` を落とす・`supplierId` → `kitchenId`。`tokenHash`（null＝停止・`@unique`）と `@@unique([dropOffPointId, supplierId])` は残す |
| `GuestCapacity` | 1249-1261 | `tenantId` を落とし `kitchenId` を一意に |
| `GuestItemLimit` | 1266-1276 | `tenantId` を落とす |
| `GuestOrder` | 1281-1310 | `tenantId` を落とす・`supplierId` → `kitchenId`。`checkoutSessionId` / `paymentIntentId` / `accessTokenHash` の `@unique`・`@@unique([cycleId, receiptNo])`・`@@index([cycleId, supplierId, status])` は残す |
| `GuestOrderLine` | 1313-1327 | そのまま（`onDelete: Cascade`） |
| `DropOffPoint` | 978-1012 | チャネル（`OrderChannel`）と会社の注文の列を外す。運営が作る「届け先（現場）」にする。`guestMarkup` は残す。`guestOrderTokenHash` は使っていない列（落とす予定だった・`app-bento.md:564`） |
| `OrderCycle` | 1015-1033 | `tenantId` の代わりの持ち主を決める（未確定）。`status` の語彙と `cutoffAt` を生成時に焼き込む規律は残す |
| `MenuItem` / `MenuItemImage` / `DailyMenu` | 881-906 / 914-929 / 939-954 | `tenantId` を落とし、`supplierId` → `kitchenId` |
| `Supplier` | 815-861 | `kitchens` に作り直す（`tenantId` 無し・状態の列・`vendor-screens.html` の案）。連絡先の列（`notifyEmail`・`notifyEmailsTo`・`notifyEmailsCc`・お店の情報の 6 項目）は写す |
| `BentoSetting` | 1201-1224 | 締切（`cutoffDaysBefore`・`cutoffTime`）と特商法の 4 項目だけ意味がある。持ち主（運営か kitchen か）を決め直す |

---

## 12. テスト（`*.db.test.ts` の作り方）

- 実 DB のテストは `describe.skipIf(!RUN_DB_TESTS)` で包む（`bento-guest-capacity.db.test.ts:47`）。既定では走らない
- 2 つの接続を持つ: 所有者（RLS を素通り・投入と後片付け）と、本番と同じ非所有者のロール `atlas_app`（RLS が効く・検証）（同 :33-45・:48-49）
- `test-support/app-role-login.ts`（98 行）: ロールにログインできるようにする `ALTER ROLE` を advisory lock で 1 回だけ撃つ（ファイル並列で `tuple concurrently updated` が出たため）
- `test-support/cleanup-scope.ts`（58 行）: 後片付けの `where` に `undefined` が入って全件削除になるのを止める（2026-08-22 に共有 DB の memberships が全件消えた事故）
- `test-support/db-context.ts`（46 行）: DB に触らないテストの Prisma のスタブ
- テストの DB は migration で作る（`db push` を使わない）。`backend/vitest.config.ts` は実 DB のテストだけ timeout を延ばし、`isolate` を切らない（プロセスグローバルの登録が漏れるため・:30-60）
- 同時実行のテストは「越えない」結果を見るだけでは、ロックを外した変異を見逃す。「握られている間は待つ」形で決定的に見る（`bento-guest-capacity.db.test.ts:17-20`）
- 判断: `app-role-login.ts`・`cleanup-scope.ts`・`menu-jpeg.ts` は **写す**（ロール名を直す）。各テストは **写して直す**（tenant の投入を外す）

| テスト | 行数 | 本数 |
|---|---|---|
| `server/bento-guest-capacity.db.test.ts` | 606 | 11 |
| `server/bento-guest-payment.db.test.ts` | 652 | 16 |
| `server/bento-guest-sweep.db.test.ts` | 758 | 15 |
| `server/routers/bento-guest.db.test.ts` | 1,307 | 19 |
| `apps/bento/guest-order-schema.db.test.ts`（CHECK の検査） | 242 | 10 |
| `server/routers/bento-guest-admin.db.test.ts` | 1,528 | 未数 |

---

## 13. frontend の QR の注文の画面と店の画面

### 13-1. QR の注文（G-01〜G-03・スマホ）

| パス | 行数 | 役割 | 依存 | 判断 |
|---|---|---|---|---|
| `frontend/src/app/g/[token]/page.tsx` | 11 | G-01 の route | — | **写す** |
| `frontend/src/app/g/order/[accessToken]/page.tsx` | 18 | G-02 / G-03 の route | — | **写す** |
| `frontend/src/app/g/legal/page.tsx` / `privacy/page.tsx` | 6 / 6 | 特商法の表記・個人情報の扱い | — | **写す** |
| `frontend/src/core/bento/GuestMenu.tsx` | 385 | メニュー・数量・呼び名・申込みの内容を同じ画面に出す（特商法 12 条の 6）・直近の注文 | `trpc.bentoGuest.*`・`@koji/backend` の定数・`@/ui/display`・`@/platform/messages` | **写して直す**（見た目を DADS に。`var(--muted)` の灰の字が 2 か所＝新しい決まりに反する） |
| `frontend/src/core/bento/GuestOrder.tsx` | 345 | 確認中（自動の読み直し）・受取番号・取消 | 同上（`var(--muted)` 1 か所） | **写して直す** |
| `frontend/src/core/bento/GuestScreen.tsx` | 84 | 枠（幅 480px・ボタン 48px）と読み込みの部品（失敗しても直前の値を消さない） | — | **写して直す** |
| `GuestLegalNotice.tsx` / `GuestPrivacyNotice.tsx` | 112 / 108 | 表記と告知の本文 | 販売者の 4 項目・呼び名 90 日の文 | **写して直す**（販売者を運営に。文は法務の確認が要る・未確認） |
| `guest-recent-orders.ts` / `guest-routes.ts` / `guest-payment-methods.ts` | 85 / 21 / 14 | 端末に注文を残す・パス・支払い方法の表記 | なし | **写す** |
| `guest-service-name.ts` | 5 | サービス名（今は仮称「ひるたす」） | — | 「昼タス」に直して写す |

### 13-2. 店の画面（kitchen・スマホ）

| パス | 行数 | 役割 | 判断 |
|---|---|---|---|
| `frontend/src/core/bento/ShopDayView.tsx` | 414 | その日の画面。作る数を大きく・押すボタンは 1 つだけ・取り消しは 2 段階（`UndoButton` :155）・届け先の一覧・道案内。`toStops`（:41）・`deliveredIds`（:107）・`isMade`（:112）・`dayHref`（:234） | **写して直す**（データの形 `ShopOrders` / `ShopProgress` を新しい API に。見た目を DADS に） |
| `frontend/src/core/bento/ShopDropOffView.tsx` | 168 | 届け先の画面（届けました） | **写して直す** |
| `frontend/src/core/bento/maps-links.ts` | 48 | Google マップの道案内の URL | **写す** |
| `frontend/src/core/bento/ShopConsole.tsx` | 524 | メニューの一覧・編集・写真 | **作り直す**（`useSession`・`useViewer`・`BENTO_ADMIN_TENANT_ROLE` に依存。DADS の見本の「メニュー」の組に合わせる） |
| `frontend/src/core/bento/ShopDailyMenu.tsx` | 468 | 日替わりの入力 | **作り直す** |
| `frontend/src/core/bento/ShopOrderDetail.tsx` | 206 | 受注の詳細 | 要るかは未確認 |
| `frontend/src/core/bento/format.ts` | 136 | 日付・締切の書式（`fmtDateJp`・`fmtCutoffJp`・`fmtDateJpLong`） | **写す** |
| `frontend/src/core/bento/QrCode.tsx` | 44 | QR の SVG（`qrcode-generator` `^2.0.4`） | **写す**（運営者の画面で使う） |
| `frontend/src/core/bento/hooks.ts` / `types.ts` | 410 / 85 | tRPC のフックと型 | **作り直す** |

---

## 14. DADS の見本（scratchpad）

場所: `C:/Users/yuuki_okubo/AppData/Local/Temp/claude/7ab50c76d52aea35/b4fd7ea0-8eb6-4132-b80a-d2171c22ab39/scratchpad/`

| パス | 行数 | 中身 | 判断 |
|---|---|---|---|
| `vendor-design2/shared.css` | 167 | DADS の token（`@digital-go-jp/design-tokens` 2.1.0・MIT）から取った色・字・余白・角。キーの色は杉の緑（`--green-900 #115a36`）。地 `#f7f6f3`。**字は 3 段とも `--gray-900`**（:19-21・灰にしない）。エラーは `red-900`（:25・`red-800` は地で 4.26:1 と届かない）。しるしは「掛け紙の帯」（:26-27・:69-73）。フォーカスは黒 4px ＋ 黄 2px（:49）。ボタン 56px / 48px（:36）・入力・切り替え・知らせ・下のナビ・アイコン（lucide に倣う） | **写す**（新しいリポジトリの token と部品の正にする）。`.hk` の中に閉じた形なので、根の `:root` に移す |
| `vendor-design2/head.html` | 36 | 見本の台紙（Noto Sans JP 400/700 を Google Fonts から・`color-scheme: light`） | 字の読み込みだけ写す |
| `vendor-design2/hirutasu-vendor.html` | 1,833 | 店の画面の見本。組: 決まり・明日の数（受付中・確定・作ります）・今日の数・今日の届け・届け先（詳細・詰める数）・メニュー（一覧・直す・日替わり・空のとき）・お店（情報・お昼の配達・準備・止められている・運営の連絡先）・入口（ログイン・登録・メール確認・パスワード・はじめの情報）。写真 4 枚を data URI で埋め込み | 画面の **仕様の正** にする（コードとしては写さない） |
| `vendor-look/vendor-screens.html` | 1,341 | 見た目の方向性 3 案（厨房の伝票・**木曽の山の店**・すっきり帳場）と「表の設計」（:1243 以降） | 「表の設計」は新しい DB の下書きとして読む（下） |

「表の設計」（`vendor-screens.html:1243-`）の要点（見本に書いてあることの写し・確定かは未確認）:
- 1 店 = 1 kitchen。`suppliers` → `kitchens`・`tenantId` を落とす。ログインは `kitchen_accounts`（`authSub`＝Supabase Auth の sub・FK を張らない・オーナーは 1 店に 1 人・氏名と電話は暗号化・メールは持たない）
- 店の子の 5 表（`menu_items`・`menu_item_images`・`daily_menus`・`kitchen_day_progress`・`kitchen_deliveries`）は `kitchenId` だけを持ち主にする
- 店の状態 `kitchens.status`: `DRAFT` →（「お店を始める」で自動）→ `APPROVED` ⇄ `SUSPENDED`（運営が止める・再開）。`PENDING_REVIEW` / `REJECTED` は値だけ先に作る（確かめる仕組みを後で差し込む）。状態を変えるのは DB の定義者権限の関数だけ。カタログに出るのは APPROVED で公開中のときだけ
- ⚠️ この下書きは「Atlas の DB を 1 つのまま」の前提で書かれている（会社の注文の表を残す）。新しいリポジトリで作る決定（2026-11-28）とは前提が違う。kitchen の側の形は使えるが、注文の側の表は QR だけに絞って作り直す

---

## 15. 写さないもの（新しい形に要らない）

- 会社の注文の全部: `Order`・`OrderLine`・`OrderChannel`・`allocation.ts`（116 行・既定の店への振り分け）・`billing.ts`（103 行）・`monthly-sheet.ts`（127 行・月の注文書）・`bento-guest-monthly.ts`（81 行）・`cutoff-recalc.ts`・`order.ts`・`routers/bento.ts`（2,740 行）の大半・`channel-chat.ts`（注文会社との連絡）
- Atlas の hub: enforce・`core/authz`・`Membership`・`ModuleEntitlement`・`manifest.ts`（112 行）・`core/alert`・`supplier-access.ts`（他テナントの店を使えるか。都道府県の判定 `delivery-area.ts`（94 行）は残すかを決める）
- 移行のスクリプト（`prisma/scripts/*`）: データを引き継がない（user 決定 2026-11-27）。`stripe-smoke.ts`・`mail-smoke.ts` は手本として読む価値がある（中身は読んでいない・未確認）

---

## 16. 未確認の一覧

1. サイクル（お弁当の日）の持ち主を kitchen × 日 にするか、届け先 × 日 にするか。受取番号の連番の単位と、締切の設定の持ち主が決まる
2. 1 日の上限・押さえ枠・品目の上限・休業日を、kitchen が自分で決めるか運営が決めるか
3. kitchen のログインの経路に RLS（kitchen の GUC）を掛けるか、アプリ層の境界だけにするか。公開の経路（QR・Webhook・cron）の DB ロールの分け方
4. 止められた kitchen（SUSPENDED）の店に払った注文を、Webhook で返金に倒すか（今は App 無効のとき返金）
5. 監査の表を 1 つにするか、kitchen・運営の操作と注文の出来事で分けるか
6. 発注メールを残すか（kitchen がログインして見るのが主になるなら補助にする）。差出人の名前
7. 配達の都道府県の判定（`delivery-area.ts`）を残すか
8. 訂正発注（店が確かめた後の数の変更）が QR だけの形で要るか（`shop-progress.ts` の `checkStale`）
9. 特商法の表記と個人情報の告知の文（販売者が運営になる）。法務の確認
10. Stripe の口座は今のまま運営（拓斗）のもの。同じ口座に別の決済が混ざるかどうか（Webhook で見分ける印が要るか）
11. 新しいリポジトリの最初の migration を 1 本にしてよいか（データを引き継がないので）
12. 読んでいないファイル: `frontend/src/server/cron-lifetime.ts`・`cron-timing.ts`・`backend/src/apps/bento/pricing.ts` の中身・`rekey.ts`・`stripe-smoke.ts`・`mail-smoke.ts`・`menu-file*.ts`・`ShopOrderDetail.tsx`
13. 数えていないもの: `bento-shop-progress.db.test.ts` の行数・`bento-guest-admin.db.test.ts` の本数・`jp-holidays.test.ts`・`menu-file*.ts` の行数
14. `menu_items` の CHECK（`unitPrice >= 0`・`taxRate IN (8,10)`）を足した migration の場所
15. DADS の見本の「表の設計」が確定した案か（`vendor-screens.html` の前提は「DB は 1 つのまま」で、新しいリポジトリの決定と違う）
