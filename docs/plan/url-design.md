# ひるたすの URL の設計（推奨のまとめ）

- 確かめた物: origin/main b320b57（routes/・config/session.php・.env.example・app/Http/Middleware/SecurityHeaders.php・layouts/app.blade.php・GuestAccess・GuestOrderView・SiteQrIssuer・QrSvg・card.blade.php・CrossKitchenTest・設計書 §9-11・§13-2）。
- 3 つの立場: security（守り）・users（使う人）・evolution（先の変化）。各 2 回ずつ案を出し、互いに批判した。

## 1. 結論

- URL の骨組み（`/g/{token}`・`/kitchen/...`・`/ops/...`・3 つの組と route 名の頭）は今のままでよい。3 つの立場とも同じ意見。
- 今すぐ直すのは、URL の形ではなく URL の扱いの 2 つ。セッションの暗号（`SESSION_ENCRYPT`）と、全部の返事に `X-Robots-Tag: noindex`。今は QR のトークンが sessions の表に生で残り、公開（M6）の日に noindex が消える。
- QR の札は「永久の約束」として固める。M5 の前に、トークンを打てる 16 字（小文字と数字）にし、誤り訂正を Q に上げ、札の URL を route 名から組む。
- M4 の店の当日の画面は `/kitchen/day/{date}` と `/kitchen/day/{date}/sites/{site}`（`?at=` にしない）。現場は店で絞れないので、「その店がその日にそこへ届けるか」を確かめて 404 にする。
- 長く使うドメインを M5 の前（できれば Stripe の Webhook を登録してもらう前）に決めるのがおすすめ。決めるのはユーザー。

## 2. 今のままでよい物

| URL・決まり | 理由 |
|---|---|
| `/g/{token}`（GET・POST） | 札に刷る唯一の URL。短く、役目が 1 つ。`/g/` の頭は短く、QR のマスを細かくしない。 |
| `/g/order/{token}`・`/status`・POST `/cancel` | Stripe の戻り先（OrderPlacement が `route('public.guest.order')` で組む）。200 日生きる（D-29）。中身に名前が無い（D-42）。PayPay の戻りで別のブラウザになりうるので、cookie で縛らない。 |
| JSON は画面の下の `/status` だけ。`/api` を作らない | 同じ throttle と一律 404 の検査がそのまま効く。設計書 §13-3 も 1 本と決めている。 |
| route の `where` は緩いまま（`[A-Za-z0-9_-]+`）、形は中で確かめて 404 | 締めると router の 404 になり、throttle が掛からない道ができる。今の方が一様。 |
| 一律 404（形の違い・止めた QR・止めた現場・掲載中でない店） | 何が無いかを外に教えない。RouteCoverageTest が見ている。 |
| `/p/{token}.jpg`・`/p/s/{token}.jpg`（一覧の小さい写真） | img の src だけ。鍵は乱数で、替えるたびに作り直す。セッションを作らない。 |
| `/health` | デプロイの確かめ（D-43）に要る。秘密は出さない。 |
| POST `/stripe/webhook` | 守りは署名。TACT 経由で登録する（D-48）ので、名前を揃えるためだけに変えない。throttle を付けない（429 が続くと Stripe が口を止めうる）。 |
| 3 つの組（public・kitchen・ops）を URL の頭・フォルダ・route 名の頭で揃える | `routes/web.php` が組のフォルダを glob で読む。M4 はファイルを足すだけで入る。 |
| ログイン前の入口（`/kitchen/login`・`/ops/login` など）を役割の URL の下、組は public | URL で誰の画面か分かる。`redirectGuestsTo` も `ops/*` で分けられる。 |
| 店の id を URL に置かない（`/kitchen/shop`・`/kitchen/shop/edit`・`/kitchen/menu`） | 店はログインの文脈で決まる。RouteCoverageTest が見ている。 |
| 営業日と締切の画面は `/kitchen/shop` の下（`/kitchen/shop/days/{date}`・`/kitchen/shop/weekdays`・POST `/kitchen/shop/holidays`・D-63。GET・PUT `/kitchen/shop/cutoff`・D-67） | `/kitchen/day/{date}` は M4 の当日の画面（F）に取ってある。お店のタブが光る。`{date}` は `where` で `\d{4}-\d{2}-\d{2}`、範囲の外は中で 404。前の `/kitchen/closures` は廃止し、GET は 301 で同じ月の `/kitchen/shop` へ移す（POST は消した）。 |
| 運営の形（複数形の一覧・数の id・状態を変える POST は動詞の下位パス） | M4 の `/ops/orders` が今の `/ops/orders/{order}/receipt` とつながる。 |
| `/kitchen/start` | 「お店を始める」と POST store に合う。設計書 §13-2 の `/kitchen/ready` の方を直す。 |
| 今の route の名前 | `route()` の呼び出しが多く、変えても得が無い。決まりは新しい route にだけ当てる。 |
| `__Host-hirutasu_session`（Path=/・Secure・HttpOnly・Lax） | `__Host-` は Path=/ が必須で、kitchen と ops で分けられない。ログインで id を作り直し、ログアウトでセッションを捨てるので穴にならない。 |
| `Referrer-Policy: same-origin` | 外へトークン入りの URL が出ない。strict-origin に替えると、数の誤りで戻る先がトップになる（security が確かめた）。 |
| CSP・HSTS（includeSubDomains なし）・`robots.txt`（Disallow なし） | HSTS に includeSubDomains を付けると親の web7.tokyo のほかのサイトを巻き込む。robots.txt にパスを書くと宣伝になり、noindex も読まれなくなる。 |

## 3. 変える物

### 今（M4 の前・トライアルの前）

| # | 何を | なぜ | 手間 | PR の目安 |
|---|---|---|---|---|
| A | セッションの暗号。`config/session.php:52` の既定を true、`.env.example:41` を true、ProductionEnvCheck で false を止める、`docs/ops/env.md` に行を足す。 | StartSession が GET のたびに URL を丸ごと `_previous.url` に書く（`storeCurrentUrl`）。driver は database で暗号なし。QR・完了画面・招待と再設定の token とメールが生で DB に残り、「トークンはハッシュだけ」の守りが抜ける。 | 小。切り替えでログインし直しになる（今なら誰も困らない）。本番の `.env` に `SESSION_ENCRYPT=false` の行があると、ProductionEnvCheck で止まる。先に本番を確かめる（6 の問い 2）。 | fix・3〜4 ファイル＋テスト |
| B | 全部の返事に `X-Robots-Tag: noindex`（SecurityHeaders で 1 か所）。`<meta>` は残す。 | 今のヘッダは MenuController と OrderStatusController だけ。`layouts/app.blade.php:8` の meta は launched が true でない間だけ。M6 の日にトップ・`/ops/login`・`/kitchen/*`・表記・エラー画面が索引に入りうる。トップは「検索に載せない」と決まった（D-102 で、公開の後は載せると替えた）。 | 小。「公開の後は noindex が無い」と見ている今のテスト（LayoutTest など）を直す。 | fix・トップの PR の直前か同じ PR |
| C | トップの画面（5 節）と、404 の画面からトップへのリンク。 | ユーザーの決定（2026-12-01）。404 は全員に出るのに、戻る先が無い。止めた理由は出さない（一律 404 はそのまま）。 | 小。 | feat・`feat/top-page`（今はコミット 0 件） |
| D | 設計書を直す（doc-keeper）。§13-2 の `/kitchen/ready`→`/kitchen/start`、`?at=`→パス、M4 の URL（下の F）、トップの役目。§9-11 の転送の範囲を広げる（下の 7 節）。URL の約束の段を書く（段 1 札に刷る物＝永久・段 2 長く生きるリンク＝200 日・段 3 外に登録する物＝Webhook など・段 4 ブックマーク・段 5 それ以外）。 | 設計書は実物より上の扱い。古いと次の作業が違う URL を作る。 | docs だけ。 | トップの PR に入れる |

### M4 の前

| # | 何を | なぜ | 手間 | PR の目安 |
|---|---|---|---|---|
| E | パスを字で書いた所を route 名から組む。`SiteQrIssuer.php:214` の `'/g/'`（APP_URL＋`route('public.guest.menu', …, absolute: false)` にし、「札の URL が public.guest.menu に当たる」テストを足す）・`SetKitchenContext` の `redirect('/kitchen/login')` 2 か所・`WelcomeController::SETUP_PATH`・`KitchenSignupService` の `LOGIN_PATH`/`WELCOME_PATH`・`OperatorInvitation::WELCOME_PATH`・`kitchen/signup.blade.php` の back_url など。 | パスを替えたときの直し漏れの元。とくに札の URL が route と二重になっている。 | 小（10〜15 行＋テスト）。 | refactor・1 本 |
| F | M4 の URL を決める。弁当屋: `GET /kitchen/day/{date}`（`{date}` は JST の Y-m-d・`where` で `\d{4}-\d{2}-\d{2}`）、届け先 `GET /kitchen/day/{date}/sites/{site}`、操作は その下の POST。`/kitchen/today` などの別名は作らない（`/kitchen/tomorrow` は次のお弁当の日の数と品目の上限の画面・D-52・D-65。当日の画面への入口は M4 で置く）。運営: `GET /ops/orders`（絞りは `?date=&kitchen=&site=`）、店の日の進み `GET /ops/kitchens/{kitchen}/days/{date}`、手で締める・発注の送り直し・一括返金はその下の POST（一括返金は 2 回押しと監査）。 | パスの引数なら RouteCoverageTest と CrossKitchenTest が自動で見る。`?at=` は網をすり抜ける。`Site` は BelongsToKitchen を持たない（`app/Models/Site.php` で確かめた）ので、`{site}` を route のモデル解決だけで引くと、ほかの店の届け先の住所と数が見える。Service で「その店がその日にその現場へ届けるか」を注文から確かめ、違えば一律 404。CrossKitchenTest の入れ子の登録を広げる（テストの注記 31〜32 行のとおり）。 | 進み具合の操作だけ作った（D-74）: `POST /kitchen/day/{date}/accept`・`/cook`・`/sites/{site}/deliver`（取り消しは `undo=1`）。`{site}` は CrossKitchenTest に登録した。GET の画面と運営の URL は M4 の各 PR。 | M4 の各 PR |
| G | （D-53 で外した）`/kitchen/daily` を移す | 日替わりの画面ごと外した。 | — | — |

### M5 の前（トライアルの札を刷る前）

| # | 何を | なぜ | 手間 | PR の目安 |
|---|---|---|---|---|
| H | QR のトークンを 16 字にする。字は小文字と数字から `0 o 1 l` を除いた 32 種（ちょうど 5 bit・80 bit）。誤り訂正を M→Q（`QrSvg.php:39`）。札の字から `https://` を外す（QR の中身は https のまま）。条件 4 つ: (1) 1 字ずつ `random_int` で選ぶ。(2) DB はハッシュだけ。(3) QR のトークンだけ、照合の前に小文字にそろえる（スマホが頭を大文字にする）。(4) 形の検査を QR（16 字）と完了画面（32 字のまま）で分ける。route の `where` は緩いまま。 | 札は URL の字も刷っている（`card.blade.php:27`）。32 字の大小まじり（`GuestAccess.php:30`）は手で打てない。users が bacon 3.1 で数えた: 今の 62 字は M で 4 型・Q だと 6 型（70mm 角で 1 マス約 1.43mm）。16 字（46 字）なら Q でも 4 型のまま。80 bit は、レート制限（anon_ip 300 回/分/IP）の下で、1 万の IP で 1 年回しても当たる見込みは約 4×10^-9（security の計算）。トライアルで本物と同じ札を試せる。 | 小（3〜5 ファイル・100 行ほど）。本番に試験の QR があれば出し直す（未確認）。ドメインを替えたら型を数え直す。 | feat・1 本（`feat/qr-token-16`）・E の後。16 字にする前に出した 32 字の QR も、そのまま照合する（刷り直さずに使える） |
| I | 表記とプライバシーを `/g/legal`・`/g/privacy` から `/legal`・`/privacy` へ。古い 2 つは 301。 | サービス全体の物で、トップ・404・店の登録から指す。`/g/{token}` に吸われないかが glob の名前の順に頼らなくなる。`/g/` を作業員のトークンの画面だけにできる。画面のリンクは `route('public.guest.legal')` なので変わらない。 | 小〜中（route・転送 2 本・字で書いたテスト 25 行ほど・docs）。Stripe には出していない（ユーザーの決定 2026-12-01・6 の問い 4）。 | refactor・1 本（`refactor/legal-paths`）・M5 の前（ユーザーの決定 2026-12-01）。route 名は前のまま。前の URL の 301 は `public.guest.legal.moved`・`public.guest.privacy.moved` |

### M6 の前

| # | 何を | なぜ | 手間 | PR の目安 |
|---|---|---|---|---|
| J | 再設定と招待のリンクから email を抜き、token だけにする（`/kitchen/reset`・`/ops/reset`・`/ops/welcome`）。店の登録のリンクと同じく、PII_INDEX_KEY の HMAC で token を持つ形に替える。 | メールがアクセスログ・履歴に残る（`OperatorInvitation.php:146` が `email` を URL に入れている）。A で DB の側は先に塞がるので、急がない。 | 中。Password broker の替え・schema の PR が 1 本。 | schema 1 本＋feat 1 本 |

## 4. 変えない物で、理由が要る物

- **`/ops` を隠さない（乱数のパスにしない）。** 招待のメール・履歴・端末に残るので秘密にならない。守りはログインの数え（`throttle:login`）・新しい端末の確認コード（D-105）と、登録の口が無いこと。得るのは雑な総当たりの雑音が減ることだけ。
- **運営をサブドメインに分けない。** 得はオリジンが分かれること。だが CSP は `script-src 'self'`、Blade は既定で逃がすので XSS の見込みは低い。分けると SSL・TrustHosts・APP_URL・メールのリンク・譲渡の引っ越しが 2 倍になる。運営者が増えたら考え直す。
- **`/ops` に IP の制限を掛けない。** 運営者はスマホの回線で IP が変わる。ロリポップの国外アクセス制限はサイト全体に効き、Stripe の Webhook（国外から）を止めうる。
- **Webhook のパスを秘密にしない。** Stripe の設定に載り、アカウントを持つ TACT にも見える。守りは署名。
- **数の id（`/ops/kitchens/{id}`・`/kitchen/menu/{id}`・`/ops/orders/{id}/receipt`）を乱数にしない。** 運営の組はログインの後だけ。店の組は BelongsToKitchen で引き直して 404（CrossKitchenTest がある）。例外は F の `{site}` で、Service の確かめが要る。
- **完了画面のリンクを cookie で縛らない。** 別のブラウザで開く場面がある。漏れても、返金は払ったカードへ戻るので取る側に得は無い。
- **QR の短縮用の別ドメインを持たない。** 結局「譲れるドメインを 1 つ持つ」のと同じで、手間が増えるだけ。
- **運営者の 2 つ目の確かめは、新しい端末で入るときだけのメールの確認コード（D-105）。** 設計書 §11-5 の 8。

## 5. トップの画面

今の中身は設計書 §13-2（D-102 でサービスの紹介のページに替えた）。下は 2026-12-01 の議論の時点の案。

- 議論の時点（2026-12-01）の状態: `feat/top-page` のブランチはあるが、コミットは 0 件。`welcome.blade.php` は見出しだけ。route（`routes/public/home.php`・`throttle:anon_ip`・名前 `public.home`）の形はこのままでよい。
- 中身（決定どおり）: 短い案内「現場の QR からご注文ください」・お店の方の入口（ログイン `route('public.kitchen.login')`・登録 `route('public.kitchen.signup')`）・表記とプライバシーへのリンク（route 名で書く。I で URL が替わっても直さずに済む）。
- 足す物:
  - 検索に載せない印は、トップだけでなく B（SecurityHeaders の `X-Robots-Tag`）で付ける。B を同じ PR か直前に入れる。トップの Feature テストで、公開の後（launched=true）もヘッダが出ることを確かめる。
  - 404 の画面にトップへのリンクを 1 つ（C）。
  - 運営者への入口（`/ops/login`）は置かない。
  - 設計書 §13-2 にトップの行を足す（D）。
- 置かない物: 説明文（決まりで原則ゼロ）・問い合わせの欄（6 の問いには入れない。要るなら後で）。

## 6. ユーザーに決めてもらう事

1. **長く使うドメインを、いつ決めますか。**
   - (a) 今取る（M5 の前・TACT に Stripe の Webhook を登録してもらう前）。**おすすめ。** 事業ごと譲れる。札・Resend・Webhook・店のブックマークを 1 度で済ませられる。HSTS に includeSubDomains も付けられる。短い・数字が無い・口で言いやすい名がよい（短いほど QR に余りが出る）。
   - (b) M6 の前（本物の札を刷る前）。トライアルの店は 1 度ブックマークを替える。Webhook の登録をやり直す。
   - (c) 当面 web7.tokyo のまま。譲るときに転送（D-27）で済ませる。古いドメインを持ち続ける。
   - 取る・DNS・SSL・Resend・Stripe・本番の `.env` は、どれも先に承認を得る操作。費用は未確認。
2. **本番の `.env` の `SESSION_ENCRYPT` を、SSH で確かめてよいですか。**
   - 確かめは `grep -c '^SESSION_ENCRYPT' ~/hirutasu/.env` の形（値を出さない）。
   - (a) 確かめて、false の行があれば消すか true にする（本番の `.env` の変更。この 1 回の承認）。**おすすめ。** 無いと、A を出した時に ProductionEnvCheck で止まる。
   - (b) ユーザーが自分で確かめて直す。
3. **公開（M6）の後、お店の登録の画面（`/kitchen/signup`）は検索に載せますか。** → (b) に決まった（D-49）。入口を閉じている間は 404 なので載らない（D-101）。
   - (a) 載せない。全部 noindex。**おすすめ。** 1 か所で付けられて単純。店はチラシ・声かけ・トップから来る。
   - (b) 登録の画面だけ載せる（「ひるたす」で探した店が入口に着ける）。B に例外を 1 つ足す。
   - トップは、公開の後に載せる（D-102）。
4. **Stripe（TACT のアカウント）に、表記やプライバシーの URL をもう出しましたか。**
   - 出していなければ、I（`/legal`・`/privacy` へ移す）を M5 の前にやる。**おすすめ。**
   - 出していれば、I は 301 で動くので急がない。ただし TACT に書き直しを頼む手間が残る。
   - 答え: 出していない（2026-12-01）→ I を M5 の前に行う。

## 7. 3 つの立場で割れた点と、どう決めたか

| 点 | 割れ方 | 決めた形 | 理由 |
|---|---|---|---|
| noindex の範囲 | 最初、users と evolution はトップだけ。security は全部。 | 全部（SecurityHeaders）。2 回目で 3 つとも一致。 | 今の meta は launched で消える（`layouts/app.blade.php:8`）。ページごとだと付け忘れが毎回の危険になる。 |
| QR のトークンの長さ | security: 最初は 32 字のまま、2 回目で条件付き賛成。users: 2 回目で「今は Q だけ、16 字は M5 の後に決める」。evolution: 今 16 字＋Q。 | M5 の前に 16 字＋Q＋4 つの条件。 | 札が字を刷っていて、32 字の大小まじりは打てない。今のまま Q にすると 6 型でマスが細かくなる（users の実測）。80 bit とレート制限で推測は届かない（security の計算）。トライアルで本物の形を試せるのは M5 の前に替えたときだけ。 |
| 表記とプライバシーの置き場 | security: 最初は `/g/` の下、2 回目で取り下げ。users・evolution: `/legal`・`/privacy`。 | 移す（低い優先・M5 の前）。 | `/g/` の吸い込みを名前の順に頼らなくなる。転送を全部の GET に広げれば `/g/` でまとめる利点が要らない。 |
| 届け先の受け方 | users: `?at=`（設計書 §13-2 のまま）、2 回目でパスへ。security: どちらでも、2 回目でパスへ。evolution: パス。 | `/kitchen/day/{date}/sites/{site}`＋Service の確かめ＋CrossKitchenTest。 | パスの引数は守りのテストが自動で見る。`Site` は店で絞れない。 |
| `day` か `days` | evolution: 最初 days、2 回目で day。security・users: days でよい。 | `day`。 | 設計書 §13-2 が `/kitchen/day/<日>`。設計書を上に置く決まり。`/kitchen/menu` も単数。運営は一覧の決まり（複数形）に合わせて `/ops/kitchens/{kitchen}/days/{date}`。 |
| メールを抜く時期 | security: M6 の前。evolution: 後でもよい。users: M6 の前。 | M6 の前。 | 外の店が使い始める前に替えたい。A で DB の側は先に塞がるので、今は急がない。schema の PR が要るので M4 の後に置く。 |
| ドメインをいつ取るか | evolution・security: 今。users: Webhook の登録の前にユーザーが決める。 | 6 の問い 1（おすすめは今）。 | 外の作成と費用はユーザーの承認が要る。 |
| ドメインを替えるときの転送 | 設計書 §9-11: `/g/` の GET と HEAD だけ。users・evolution: Webhook と health を除く全部の GET。security: 条件付きで全部。 | 全部の GET と HEAD を 301。ただし (1) `/kitchen/welcome`・`/kitchen/reset`・`/ops/welcome`・`/ops/reset` は 410、(2) POST は 410、(3) `/stripe/webhook`・`/health` は転送しない、(4) 期間は `/g/{token}` が札を刷り直し終えるまで、ほかは 200 日（D-29）。 | 足し忘れが起きない。期限の短いトークン入りのリンクを古い持ち主のログに残さない（security）。設計書 §9-11 を D で直す。 |
| 運営者の TOTP | security: M6 の前。evolution: URL の話の外。 | この話の外（4 節）。 | Q-10 で後回しと決めてある。 |

未確認のこと: 本番の `.env` に `SESSION_ENCRYPT` の行があるか。本番に試験の QR が今あるか。新しいドメインの費用。`https://` を外した札の字を打ったとき、各ブラウザが最初から https で開くか。
