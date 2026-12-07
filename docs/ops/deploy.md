# デプロイ（本番に出す）

- 設計書 §9-4。スクリプトは `scripts/deploy/should-deploy.sh`（出すかを決める）・`scripts/deploy/build.sh`（成果物を作る）・`scripts/deploy/deploy-window.sh`（出さない窓を待つ）・`scripts/deploy/deploy.sh`（送って当てる）。Actions は `.github/workflows/deploy.yml`。
- 本番は 1 台だけ。ステージングは無い（D-24）。
- **main へのマージで出る（CD）。** 出すのに承認は使わない（ユーザーの決定 2026-11-30・D-43）。手でも起こせる（最初の 1 回と出し直し）。
- 成果物の一時フォルダは、サーバーのホームの `.hirutasu-release-<版>`（公開の根 `~/web` の外）。送り終わったら、同じ SSH で中に送り終わりの印（`.uploaded`・中身は版）を書く（上書きでは写さない）。送った後と上書きの直前に、新しい SSH で中身（送り終わりの印と `REVISION` が版か・`composer.json` があるか）を確かめる。上書きの `rsync` の SSH でも、`rsync` の前に同じものを見る。通っても落ちても、最後に消す（開けた後に消せなかったときは、下の「止まったとき」）。
- env の中身は `docs/ops/env.md`。

## いつ出すか

- 締切の前後 30 分は出さない（D-43）。この「出さない窓」の中なら、`deploy-window.sh` が窓の終わりまで待ってから出す。
  - 締切はお弁当の日ごとの値（既定は前日 12:00 JST・§6-5）。今はお弁当の日の表が無いので、窓は既定の締切の前後の JST 11:30〜12:30 の 1 つだけ。
  - 窓の一覧は `deploy-window.sh` の `WINDOWS` の 1 か所にある。足すときはそこに足す。
  - 窓の始まりの 10 分前からも待つ（余白・今は JST 11:20 から 12:30 まで待つ）。待たずに出た後の、送る・migrate・`/health` の確かめが窓の中に入らないようにするため。余白は `deploy-window.sh` の `MARGIN_SECONDS` の 1 か所にある。
  - 待ちの上限は 90 分（余白も数える）。続く窓で 90 分を越えるときは、待たずに落ちる（窓の後に手で出し直す）。
- 止まるのは数分（`down` から `up` まで）。その間は画面も Webhook も cron も止まる。
- 待ちの上限（`deploy.sh` の頭のコメント）。コマンドそのものの時間と送る時間は数えない。SSH の待ちは、1 本ごとに ConnectTimeout 20 秒＋切れたのに気づくまで（ServerAlive 15 秒 × 4）60 秒の 80 秒と見る。かっこの中は SSH の待ちも入れた数。
  - SSH を切られた（255）ときの流し直し: 1 回の呼び出しで寝るのは 30 秒（約 6 分）。
  - アプリのフォルダに入ってから流す呼び出し（`artisan` など）1 回: 寝るのは 5 分（86 の 6 回り＋255 の 3 回の 9 本 × 中の入り直し 30 秒＋10 秒 × 3）（17 分）。
  - 上書きの `rsync` 1 回: 一時フォルダとアプリのフォルダの 2 つで入り直すので、1 本の中が最大 60 秒。寝るのは 9 分半（21 分半）。
  - 一時フォルダへの送りと確かめ 1 回: 送りと確かめが 4 回ずつ（それぞれ 255 の流し直しつき）＋送り直しの間の 30 秒 × 3。寝るのは 5 分半（約 48 分）。上書きの直前の見直しは、これに確かめ 1 回を足して 6 分（54 分）。
  - `migrate` は 3 分（11 分）。`up` は 10 分（約 91 分）。
  - 全部が重なった理屈の上の上限（`hirutasu:deploy-idle` が 37 回まわる・`/health` の 6 回も入れる）は、寝るだけで約 4 時間 45 分（約 18 時間 7 分）。どちらも Actions の `timeout-minutes`（150 分）が先に切る（切られたら下の「止まったとき」と同じに見る。メンテナンスのままならジョブの最後に出る）。
- 上書きの前に、動いているタスクが止まるのを待つ（最大 3 分）。SSH には `ps` が無いので、今の版の `artisan hirutasu:deploy-idle` でスケジューラのロック（`cache_locks`）を見る（0 で進む・1 で待つ・2 は確かめられないので上書きせずに止める）。今の版にこのコマンドがまだ無い（入れた後の最初の 1 回）ときは、理由を出して 120 秒だけ待つ。
  - 前の回が上書きの途中で止まっている（印がある）回だけ、今の版の `artisan` が動かない（`artisan list` が落ちた）ときと、`hirutasu:deploy-idle` が 2 を返したときも、理由を出して 120 秒だけ待って上書きへ進む。前の回が上書きの前に待ちを済ませており、`artisan` が動かない木やロックの表が使えない DB では新しいタスクも始まれないため。止めると CD を出し直しても上書きに届かず、直らない。SSH が通らないとき・`hirutasu:deploy-idle` が落ちたときは、印があっても止める。

## CD の流れ（main へのマージ）

1. PR を main にマージする（push が起こる）。
2. 1 つ目の job（`changes`）で、出すかを決める（`should-deploy.sh`）。前のコミット（`github.event.before`）から今のコミットまでに変わったファイルを見る。判定が落ちたら、その job が落ちて出さない。
3. 2 つ目の job（`check`）で CI と同じ検査を回す（`ci.yml` を呼ぶ）。
4. 3 つ目の job（`deploy`）で成果物を作る → 出さない窓を待つ → 送って当てる。
5. 最後に `deploy.sh` が `/health` の `revision` が出したコミットと同じかを見る。緑なら終わり。
   `/health` は `{"status":"ok|stale|down","revision":"<コミットの短い id>","launched":true|false}` を返す。`revision` は成果物の `REVISION` のファイル（`build.sh` が書く）。`status` が `ok` でないと 503（心拍が古い・DB に繋げない）。版が合えば、503 でも警告だけで緑にする。
6. 変えた画面を本番で 1 回見る（§9-10）。

### 飛ばすとき

- 変わったファイルが `docs/**`・`*.md`（どのフォルダでも）・`.claude/**` だけなら、検査も出すのも飛ばす（job は「skipped」になる）。
- 名前を変えたファイルは、前の名前も数える（`app/` から `docs/` へ動かしたら出す）。
- 次のときは飛ばさずに出す（出す側に倒す）: 前のコミットが取れない（0 の並び・空・履歴の書き換えで見つからない）・変わったファイルが取れない・変わったファイルが無い。
- 手で起こしたときは、いつも出す。

### 1 本ずつ

デプロイは 1 本ずつ（`concurrency` の `deploy`）。走っている途中では止めない。
走っている間に次のマージがあると、次の実行は待つ。待っている実行は 1 本だけで、さらにマージがあると、待っていた古い方は取り消されて新しい方が残る。
新しい方が出すコミットは前の変更も含む。ただし、出すかは自分の push の差（`github.event.before` から）だけで決める。次のときは、前のコードの変更が本番に出ないまま、実行は緑か取り消しで終わる（落ちたのではないので、メールは来ない見込み・未確認）。

- 待っていた実行（コードの変更）が取り消され、残った実行の差が docs だけだった（窓の待ちの間に docs だけの PR をマージしたときなど）。
- 前の実行が落ちた（窓が 90 分を越えた・検査が落ちた）後に、docs だけの PR をマージした。

このときは、下の「手で出す・出し直す」で出し直す。

## 手で出す・出し直す（workflow_dispatch）

最初の 1 回（下の「最初の 1 回」）と、落ちた後の出し直しに使う。

1. GitHub の Actions → 「Deploy」→「Run workflow」。
2. 「Use workflow from」は `main` のまま（既定）。`main` の先頭を検査して、同じコミットを出す。ほかのブランチやタグを選ぶと、理由を出して止まる（何も出さない）。
3. あとは CD と同じ（出さない窓も待つ）。docs だけの変更でも飛ばさない。

## 落ちたときの知らせ

GitHub は、workflow が落ちると、起こした人にメールを送る（既定の通知）。main へのマージで起きた実行は、マージした人に届く。
切っていないことを、次の手順で確かめる（GitHub の個人の設定・画面の名前は未確認）。

1. GitHub の右上のアイコン → Settings → Notifications。
2. 「System」の「Actions」で、「Email」に印がある。
3. 「Only notify for failed workflows」に印がある（緑の実行では送らない）。
4. メールの届け先（Notifications の「Default notifications email」）が、読んでいるアドレスである。

落ちたら、Actions の実行のログを読み、下の「止まったとき」を見る。

## 止め方

- CD を止める: Actions → 「Deploy」→ 右上の「…」→「Disable workflow」。マージしても出なくなる（手でも起こせなくなる）。戻すときは同じ所の「Enable workflow」。`gh workflow disable Deploy`・`gh workflow enable Deploy` でもよい。
- 待っている実行を取り消す: 実行の画面の「Cancel workflow」。取り消してよいのは「送って当てる」の step より前（検査・成果物・出さない窓の待ち）だけ。上書きの途中で切ると、半端な形で残る（下の「止まったとき」）。

## 手元から出す（Actions から SSH で入れないとき・C-3）

```sh
# 1. 成果物を作る（コミットと出力の先を渡す）
scripts/deploy/build.sh main /tmp/hirutasu.tar.gz

# 2. 宛先（既定は無い。全部書く）
export DEPLOY_SSH_HOST=ssh.lolipop.jp
export DEPLOY_SSH_PORT=2222
export DEPLOY_SSH_USER=<SSH のユーザー名>          # ~/.ssh/config の lolipop-yuuki の User
export DEPLOY_APP_DIR=<ホーム>/web/hirutasu        # ホームは docs/ops/server-check.md
export DEPLOY_PHP=/usr/local/php/8.5/bin/php
export APP_URL=https://hirutasu.web7.tokyo
# 鍵が ~/.ssh/config の lolipop-yuuki にだけ書いてあるときは、その鍵のパスも渡す
# export DEPLOY_SSH_KEY_FILE=<鍵のパス>

# 3. 打つコマンドを先に見る（サーバーには何もしない）
scripts/deploy/deploy.sh --dry-run /tmp/hirutasu.tar.gz

# 4. 当てる
scripts/deploy/deploy.sh /tmp/hirutasu.tar.gz
```

## Secrets と Variables（入れるのはユーザー）

リポジトリの Settings → Secrets and variables → Actions に入れる。

| 名前 | 置き場 | 中身 |
|---|---|---|
| `DEPLOY_SSH_KEY` | Secrets | デプロイ専用の SSH の秘密鍵（ed25519・パスフレーズなし） |
| `DEPLOY_KNOWN_HOSTS` | Secrets | サーバーの公開鍵の行（known_hosts の形） |
| `DEPLOY_SSH_HOST` | Variables | `ssh.lolipop.jp` |
| `DEPLOY_SSH_PORT` | Variables | `2222` |
| `DEPLOY_SSH_USER` | Variables | SSH のユーザー名 |
| `DEPLOY_APP_DIR` | Variables | `~/web/hirutasu` の絶対パス |
| `DEPLOY_PHP` | Variables | `/usr/local/php/8.5/bin/php` |
| `APP_URL` | Variables | `https://hirutasu.web7.tokyo`（`/health` を見る先） |

作り方（手元の PC で）:

```sh
# デプロイ専用の鍵。公開鍵（.pub）をサーバーの ~/.ssh/authorized_keys に足す（本番の変更）
ssh-keygen -t ed25519 -N '' -C hirutasu-deploy -f ./hirutasu-deploy

gh secret set DEPLOY_SSH_KEY < ./hirutasu-deploy
rm ./hirutasu-deploy    # 秘密鍵は Secrets にだけ残す

# 今つないでいる known_hosts から取る（ssh-keyscan の値をそのまま信じない）
ssh-keygen -F '[ssh.lolipop.jp]:2222' | grep -v '^#' | gh secret set DEPLOY_KNOWN_HOSTS

# Variables は 1 つずつ（例）
gh variable set DEPLOY_SSH_PORT --body 2222
```

## 最初の 1 回

サーバーで、ユーザーが SSH で行う（本番の変更）。

1. `.env` を書く。キーは `docs/ops/env.md`。

   ```sh
   cd ~/web/hirutasu
   umask 077
   vi .env
   chmod 600 .env
   stat -c '%a' .env    # 600 と出る
   ```

2. `storage/` を作る（成果物に入れないので、デプロイでは作られない）。

   ```sh
   cd ~/web/hirutasu
   mkdir -p storage/app/private storage/app/public \
     storage/framework/cache/data storage/framework/cache/locks \
     storage/framework/sessions storage/framework/views storage/logs
   ```

3. 「手で出す・出し直す」の手順でデプロイを流す。1 と 2 が済むまでは、コードの変わる PR を main にマージしない（マージの push で出ようとして落ちる）。`deploy.sh` は、まだ `artisan` が無ければ、上書き先が空か `.env`・`storage`・`public` だけかを確かめ（ほかの物があれば上書きせずに止まる）、上書きしてから `down` する。最初の migrate はその中で当たる（`.env` の ★ のキーがそろっていないと止まる）。終わったら `/usr/local/php/8.5/bin/php artisan migrate:status` で全部 `Ran` かを見る。
4. ロリポップの cron に `<ホーム>/web/hirutasu/cron/schedule.sh` を 1 分ごとで登録する（本番の変更・C-5）。登録するまで心拍が進まず、`/health` は 503（`stale`）を返す。

## 止まったとき

`deploy.sh` は、落ちた段を出して非 0 で抜ける。まず出力を読む。

| 様子 | すること |
|---|---|
| 上書きの `rsync` を流す前（送る・送りの確かめ・待ち・`queue:restart`・印を書く・上書きの直前の見直し・`rsync` の前の `cd`）で落ちた | アプリのフォルダは前の版のまま。`up` するのは、印が無く、前から `down` でもない回だけ（出力に「!! メンテナンスを解きました。本番は前の版のままです（上書きはしていません）。」）。印は、この回が書いた（書きかけた）ものなら、前から `down` だった回でも消す（出力に「!! 上書きはしていないので、この回が書いた印 … を消しました。」）。始めから印があった回は消さない。出力を見て、直してから出し直す。印を消せなかったときは「!! 印 … を消せませんでした。上書きはしていません。」と出る。次の回は「前の回が上書きの途中で止まっています」と出て、落ちても `up` しないが、上書きから `up` まで通れば消える |
| 「?? 一時フォルダ … が新しい SSH から見えないか、中身が版 … ではありません。30 秒あけて送り直します（n / 3 回目）。」が出た | 送りは通ったのに、別の SSH から一時フォルダが見えないか、中身がそろっていない（送り終わりの印が無い・別の版・`composer.json` が無い）（2026-12-07 は送った後に見えず、`rsync` を流さないまま約 8 分 503 になった。送った SSH が別のホームを見ていた見込み・未確認）。そのたびに「-- 入れなかったときの様子」（`$HOME` と一時フォルダの `ls -ld`）を出し、30 秒あけて 3 回まで送り直す。通れば何もしなくてよい。送った後で 3 回とも通らなければ、メンテナンスに入らずに止まる（本番は開いたまま）。上書きの直前の見直しで見えないとき（「?? 上書きの前に見直すと、…送り直します。」）も同じく送り直し、通らなければ上書きせずに `up` して止まる |
| 動いている処理が 3 分で終わらなかった | `deploy.sh` が上書きせずに `up` している。少し待って出し直す（止められたタスクのロックは、期限の 2〜10 分まで残る） |
| 動いているタスクを確かめられない（`hirutasu:deploy-idle` が 2 を返した・`artisan list` が落ちた・印が無い回） | `deploy.sh` が上書きせずに `up` している。サーバーで `cd ~/web/hirutasu && /usr/local/php/8.5/bin/php artisan hirutasu:deploy-idle; echo $?` を流し、DB に繋がるか・`cache_locks` の表があるかを見る |
| 上書きを始めた後（`rsync` を流した後・キャッシュ・migrate）で落ちた | `deploy.sh` は `up` しない（前と新しいコードが混ざった形や、半端な DB の組で開けない）。`rsync` の SSH を切られて（255）流したかが分からないときと、`rsync` の SSH の最中にキャンセル・時間切れで止まったときも、流したと見て `up` しない。下を見る |
| `cd: <アプリのフォルダ>: No such file or directory` で落ちた（出力に「入れません。10 秒あけて入り直します（3 / 3 回目）」・「-- 入れなかったときの様子（原因を探るため）」・「SSH をつなぎ直して入り直します（5 / 5 回目）」が先に出る） | `artisan`（待ちの `artisan list` も）の前にフォルダに入れない（`cd` が落ちた）ときは、1 本の SSH の中で 10 秒あけて 3 回（30 秒）入り直し、それでも入れなければ SSH をつなぎ直して同じだけ入り直す。つなぎ直しは 5 回まで（`artisan` ごとに最長でおよそ 3 分強・2026-12-06 はつなぎ直したらすぐ入れた）。入れなかった回は `artisan` を流していないので、二重には流れない。印（`storage/framework/deploying`）を見る・書く・消すときと、`down` のファイルを見るときも、同じくフォルダに入ってから相対パスで行う（見えないまま「無い」と取り違えない・別の空のフォルダを作らない）。印を見る・書くとき・`down` を見るときに入れなければ、上書きの前なら上書きせずに止まる（印が無く、前から `down` でもない回は `up` している。初めて置く回や、印のある回で `down` が落ちた後は、上書きの後に `down` を見るので、そこで入れなければ上書きの後に止まる）。待ちの `artisan list` で入れなかったときは、印があっても上書きせずに止まる。上書き先が昼タスか（`composer.json` の name）を見るときも、フォルダに入ってから読む。入れないとき・入れたのに読めないときは、様子を出して SSH をつなぎ直す（5 回まで）。それでも読めなければ `down` も上書きもせずに止まる。印のある回に初めて置くとき（`artisan` が無い）、成果物の印（`REVISION` か `composer.json`）を見るときも、フォルダに入ってから見る。つなぎ直しても入れなければ上書きせずに止まる。SSH からだけフォルダが見えなくなる様子は `docs/ops/server-check.md` の「基本」（原因は未確認）。上書きの後なら `up` していない。サーバーで `ls -ld ~/web/hirutasu` を流してフォルダが見えるかを見てから、出し直す。`up` は 10 秒あけて 60 回（10 分）までやり直す。それでも落ちると、ジョブの最後に「本番がメンテナンスのまま残っています」が出る。出力に「上書き・migrate・キャッシュは済んでいます」か「上書きの前に落ちた」が出ていれば、フォルダが見えるのを確かめてから手で `cd ~/web/hirutasu && /usr/local/php/8.5/bin/php artisan up` を打つ |
| 「-- 入れなかったときの様子（原因を探るため）」が出た | 1 本の SSH の中の入り直しを使い切ったときと、フォルダに入れたのに `composer.json` を読めなかったときに出る（どちらもつなぎ直すたび）。`host=`・`user=`・`time=`（サーバーの名前・ユーザー・時刻）、アプリのフォルダまでの道すじの各段の `ls -ld`（どの段から `No such file or directory` になるか）、親の一覧に `hirutasu` がある数（1 なら一覧には名前があるのに入れない・0 なら一覧からも消えている）を見る。ほかのサイトの名前は出さない。ロリポップに尋ねるときの材料にする |
| 上書きの `rsync` の前に「一時フォルダ … に入れません。10 秒あけて入り直します」が出た・`rsync: change_dir ".../.hirutasu-release-…" failed` で落ちた | 送りの後に一時フォルダが SSH から見えなくなった（2026-12-07 は `rsync` が 23 で落ちて 503 のまま約 11 分）。今は上書きの直前に一時フォルダを新しい SSH で見直し、見えなければ送り直してから印を書く。`rsync` は一時フォルダとアプリのフォルダに入ってから流す。一時フォルダの中身がそろっていない（「?? 一時フォルダ … の中身がそろっていません」・確かめた SSH と別のホームの写しかけを見た形）ときも、入れないときと同じに扱い、`rsync` を流さない（`--delete` で本番のファイルを消さないため）。入れなければ `artisan` と同じく 1 本の SSH の中で 3 回入り直し、SSH を 5 回までつなぎ直す。`rsync` が 23・24 で落ちて一時フォルダかアプリのフォルダが見えないときも、つなぎ直して流し直す（見えるのに落ちたときと、ほかの番号は流し直さない）。どの回も入れずに（`rsync` を流さずに）止まったときは、上の「`rsync` を流す前」と同じく `up` して印を消す。一度でも `rsync` を流した後なら `up` せずに止まる。上の「上書きを始めた後」と同じに直す |
| 前の回が上書きの途中で止まった（`storage/framework/deploying` の印がある） | `deploy.sh` は今回どこで落ちても `up` しない。下を見て直し、出し直す。上書きから `up` まで通れば印は消えて `up` する。印を手で消さない（前の回が「!! 印 … を消せませんでした」か「!! 印 … を書けませんでした」で落ちただけなら、下のその行を見る） |
| 「!! 印 … を消せませんでした」で落ちた | 開けて新しい版になっているが、印が残っている。印はフォルダに入ってから消し、消えたことまで確かめる（2026-12-06 はフォルダが見えないまま `rm -f` が 0 で通り、印が残った見込み・未確認）。入れなければ 6 回り入り直してから落ちる。残すと次の回は落ちても `up` しない。出し直して上書きから `up` まで通れば消える。手で消すときは、フォルダが見えるのを確かめてから消す（本番のサーバーの削除なので、Claude が流すときは先にユーザーの承認を得る） |
| 「!! 印 … を書けませんでした（または書いた中身が版 … になっていません）」で落ちた | 上書きはしていない（印が無く、前から `down` でもない回は `up` している）。書いた後の確かめだけが落ちたとき（中身が違う・書いた直後に SSH が切れた）も、書きかけの印を消す。消せなかったときだけ印が残り、次の回に「前の回が上書きの途中で止まっています」と出るが、出し直して上書きから `up` まで通れば消える。初めて置く回で親（`~/web`）が無いときもこれで止まる（`mkdir` の出力に理由が出る） |
| 前の回が上書きの途中で止まり、今回の上書きより前の `artisan`（`down`・`config:cache`・`queue:restart`）が落ちた（警告だけ） | 前の回の写しかけや当たりかけの DB で `artisan` が動かないため。`deploy.sh` は待ちを確かめてから上書きへ進む。`artisan list` も落ちた・`hirutasu:deploy-idle` が 2 を返したときは、確かめずに 120 秒待ってから上書きへ進む（出力に理由が出る）。`down` が落ちたときは上書きの後に `down` し直す |
| 初めて置くとき、上書き先に知らない物がある | `DEPLOY_APP_DIR` が合っているかを見る。上書きはしていない。印があり、上書き先に `REVISION` か `composer.json`（name が `hirutasu/hirutasu`）があれば、前の回の写しかけと見て止まらない |
| 上書き先の `composer.json` の name が `hirutasu/hirutasu` でない | `DEPLOY_APP_DIR` が合っているかを見る（別のサイトを消さないため）。`down` も上書きもしていない |
| 「?? SSH を切られました（終了コード 255）。10 秒あけてつなぎ直します（n / 3 回目）。」が出た | 数秒のコマンドの最中にサーバーの側から SSH を切られた（2026-12-06 は「Connection to ssh.lolipop.jp closed by remote host.」で 6 回・原因は未確認）。`deploy.sh` は、やり直しても害のない呼び出し（SSH の確かめ・印と `down` を見る／書く／消す・昼タスかと成果物の印の確かめ・一時フォルダへの送り・キャッシュの `rm`・初回の守り・`rsync`・`artisan` の `down`／`config:cache`／`queue:restart`／`list`／`hirutasu:deploy-idle`／`route:cache`／`view:cache`・片付けの `rm`）を、10 秒あけてつなぎ直して 3 回（30 秒）まで流し直す。通れば何もしなくてよい。3 回流し直しても切られたら、その段で今まで通り落ちる（上書きの前なら `up` している・後なら `up` しない）。鍵や known_hosts が合わないときも 255 なので、最初の確かめで 3 回とも落ちたら鍵と known_hosts を見る。`migrate` は途中で切られた後に流し直すと半端な DDL で落ちたり二重に当たったりしうるので、流し直さずに落ちる（上の「上書きを始めた後」と同じに直す）。`up` は自分のやり直し（10 秒 × 60 回）が受け持つ。フォルダに入れない（86）ときのつなぎ直しとは別に数える（足し算・待ちの上限は「いつ出すか」）。`rsync` を流し直したとき、切られた 1 本目がサーバーで残っても、2 本目の `--delete` が 1 本目の一時ファイルを消すので、1 本目は名前を付け替えられずに終わり、写しは 2 本目の物になる（手元の rsync 3.2.8 で確かめた・ロリポップの版と、切られた後にプロセスが残るかは未確認）。`artisan` そのものが 255（PHP の Fatal error）で落ちたときは、切られたのと見分けるため 254 と出し、流し直さない |
| 「?? 一時フォルダ … を消せませんでした（終了コード N）」が出た（警告だけ） | 開けて印を消した後の片付けの `rm -rf` が落ちた（2026-12-06 は途中で SSH を切られて 255・今は 255 なら 3 回まで流し直してから）。本番は開いて新しい版で、`/health` の確かめへ進んでいる。サーバーで `ls -d ~/.hirutasu-release-*` を流し、残っていれば `rm -rf ~/.hirutasu-release-<版>` で消す（本番のサーバーの削除なので、Claude が流すときは先にユーザーの承認を得る・CLAUDE.md の「先に承認を得る操作」） |
| `/health` が 404（警告だけ） | `/health` の無い前のコミット（#8 より前）を出した。版は確かめていないので、変えた画面を見て確かめる |
| `/health` が 503 で版は合う（警告だけ） | 心拍が古い（`stale`）か DB に繋げない（`down`）。cron の登録と `storage/logs/` のログを見る |
| `/health` の `revision` が違う | OPcache が古いコードを持っている見込み（C-14）。数秒おいて `curl -sS <APP_URL>/health` を見直す。直らなければ止めて考え直す |

上書きを始めた後で落ちたとき（migrate が落ちたときも）:

- 見る物: 出力のエラー・`/usr/local/php/8.5/bin/php artisan migrate:status`（どこまで当たったか）・`storage/logs/laravel-<日付>.log`。
- 起動の確かめで止まったときは、`.env` を直したら `cd ~/web/hirutasu && /usr/local/php/8.5/bin/php artisan config:cache` を流してから出し直す。
- 出し直すときも、`deploy.sh` は流す前からメンテナンスだったと見て、途中で落ちても `up` しない。
- MySQL の DDL はトランザクションに入らない。途中まで当たっていることがある。
- `migrate:rollback`・`migrate:fresh`・`migrate:reset` は本番では止めてある（使えない）。DB の写しも取っていない（D-36）。
- 直す migration を足して（やり直しても落ちない形）、もう一度出す。開けるのは、新しいコードがその DB で動くと分かってから。

前の版に戻すときは、前のコードで同じ手順を流す。migration は戻さない（Expand-Contract で、前の版のコードも新しい DB で動く形にしてある・§16-3）。

- Actions から戻すときは、`main` で戻したいコミットを `git revert` して（PR を通す）、`main` から出す。Actions は `main` のほかからは出さない。
- revert を待てないときは、手元から `scripts/deploy/build.sh <前のコミット> <出力>` で作って `deploy.sh` で当てる（上の「手元から出す」・今の作業ツリーの `build.sh` はどのコミットでも作れる）。`deploy.yml` と `scripts/deploy/` が入る前のコミットも、この形で出す。
