# デプロイ（本番に出す）

- 設計書 §9-4。スクリプトは `scripts/deploy/local.sh`（手元から出す。下の物を順に呼ぶ）・`scripts/deploy/should-deploy.sh`（出すかを決める）・`scripts/deploy/already-tested.sh`（PR の CI で検査済みかを決める）・`scripts/deploy/build.sh`（成果物を作る）・`scripts/deploy/cutoff-times.sh`（店の締切の時刻を読む）・`scripts/deploy/deploy-window.sh`（出さない窓を待つ）・`scripts/deploy/deploy.sh`（送って当てる）。予備の Actions は `.github/workflows/deploy.yml`。
- 本番は 1 台だけ。ステージングは無い（D-24）。
- **main へのマージでは出ない。** マージの後に、手元の PC から `scripts/deploy/local.sh` で出す（D-104）。出すのに承認は使わない（D-43）。
- Actions から出さない理由: Actions からの SSH は、多い回で 2〜3 割が、ホームも `~/web` も見えない別のフォルダに入る。同じ SSH の中で 30 秒待ってからつなぎ直すので、メンテナンス（503）が 22〜39 秒（順調な 17 回）から 47〜326 秒（14 回）に延びた（成功した 31 回のログ）。手元の PC からは、読むだけの SSH 350 本あまりで 0 回（2026-12-22）。Actions からだけ出る原因は未確認。
- 成果物の一時フォルダは、サーバーのホームの `.hirutasu-release-<版>`（公開の根 `~/web` の外）。送り終わったら、同じ SSH で中に送り終わりの印（`.uploaded`・中身は版）を書く（上書きでは写さない）。送った後と上書きの直前に、新しい SSH で中身（送り終わりの印と `REVISION` が版か・`composer.json` があるか）を確かめる。上書きの `rsync` の SSH でも、`rsync` の前に同じものを見る。通っても落ちても、最後に消す（開けた後に消せなかったときは、下の「止まったとき」）。
- env の中身は `docs/ops/env.md`。

## いつ出すか

- 締切の前後 30 分は出さない（D-43）。この「出さない窓」の中なら、`deploy-window.sh` が窓の終わりまで待ってから出す。
  - 窓は店の締切から作る（D-67・C-9）。締切は店ごと（`kitchens.cutoff_days_before`・`cutoff_minute`）と、お弁当の日の行の `cutoff_at`（§6-5）。
  - 待つ前に、`cutoff-times.sh` が本番の `php artisan hirutasu:cutoff-times` を SSH で読む（鍵・known_hosts・宛先は `deploy.sh` と同じ）。出すのは JST の `HH:MM` だけ（削除していない全部の店の決まりの時刻と、今の 30 分前から 48 時間先までの OPEN の行の締切・重ねない）。
    - 読めない（SSH が通らない・`artisan` が見えない・artisan が落ちた〔今の版にコマンドが無いときも〕・`HH:MM` の形でない行がある・1 本が 90 秒で終わらない）ときは、10 秒あけて 3 回まで読み直し、それでも読めなければ止める（出さない）。`artisan` が見えないのは、SSH からだけフォルダが一時的に見えないことがあるため、読めないと見る。
    - 初めて置く回だけ、`DEPLOY_CUTOFF_FIRST=1` を渡すと、`artisan` が無いときに既定の窓だけで進む（ふだんは渡さない）。
  - 各時刻の前後 30 分を窓にする（例: 17:00 なら 16:30〜17:30）。既定の締切（前日 12:00）の窓 JST 11:30〜12:30 はいつも入れる（`deploy-window.sh` の `WINDOWS`）。時刻は `DEPLOY_CUTOFF_TIMES` で渡す。形の違う値があれば、待つ前に止める。
  - 窓の始まりの 10 分前からも待つ（余白・既定の窓なら JST 11:20 から 12:30 まで待つ）。待たずに出た後の、送る・migrate・`/health` の確かめが窓の中に入らないようにするため。余白は `deploy-window.sh` の `MARGIN_SECONDS` の 1 か所にある。
  - 窓が重なれば、続けて待つ。待ちの上限は 90 分（余白も数える）。続く窓で 90 分を越えるときは、待たずに落ちる（窓の後に手で出し直す）。例: 締切が 12:00 と 12:30 の店があると、11:20〜13:00 が続くので、11:20〜11:29 に起きた実行は落ちる。
- 止まるのは数分（`down` から `up` まで）。その間は画面も Webhook も cron も止まる。締め（`hirutasu:cutoff`）は `up` の後の回が拾う（送れる時を過ぎた日は送らず、アラートを 1 回出す。決まりは設計書 §6-4 の柵 2・3、手当ては `docs/ops/cutoff.md`）。心拍 `cutoff` を足した初回のデプロイは、最初の締めが成功するまでの 1〜2 分、`/health` が 503 になりうる。
- 待ちの上限（`deploy.sh` の頭のコメント）。コマンドそのものの時間と送る時間は数えない。SSH の待ちは、1 本ごとに ConnectTimeout 20 秒＋切れたのに気づくまで（ServerAlive 15 秒 × 4）60 秒の 80 秒と見る。かっこの中は SSH の待ちも入れた数。
  - SSH を切られた（255）ときの流し直し: 1 回の呼び出しで寝るのは 30 秒（約 6 分）。
  - アプリのフォルダに入ってから流す呼び出し（`artisan` など）1 回: 寝るのは 5 分（86 の 6 回り＋255 の 3 回の 9 本 × 中の入り直し 30 秒＋10 秒 × 3）（17 分）。
  - 上書きの `rsync` 1 回: 一時フォルダとアプリのフォルダの 2 つで入り直すので、1 本の中が最大 60 秒。寝るのは 9 分半（21 分半）。
  - 一時フォルダへの送りと確かめ 1 回: 送りと確かめが 4 回ずつ（それぞれ 255 の流し直しつき）＋送り直しの間の 30 秒 × 3。寝るのは 5 分半（約 48 分）。上書きの直前の見直しは、これに確かめ 1 回を足して 6 分（54 分）。
  - `migrate` 1 本は 3 分（11 分）。`migrate` の段（255 で 3 本・88 で 20 本の `migrate` 23 本＋30 秒 × 23＋`migrate:status` 24 回）は約 3 時間 21 分（約 11 時間 13 分）。`up` は 10 分（約 91 分）。
  - 全部が重なった理屈の上の上限（`hirutasu:deploy-idle` が 37 回まわる・`/health` の 6 回も入れる）は、寝るだけで約 8 時間 3 分（約 29 時間 9 分）。Actions では `timeout-minutes`（150 分）が先に切る（切られたら下の「止まったとき」と同じに見る）。`local.sh` に全体の時間切れは無い。メンテナンスのまま抜けたら、どちらも最後に出る。
- 上書きの前に、動いているタスクが止まるのを待つ（最大 3 分）。SSH には `ps` が無いので、今の版の `artisan hirutasu:deploy-idle` でスケジューラのロック（`cache_locks`）を見る（0 で進む・1 で待つ・2 は確かめられないので上書きせずに止める）。今の版にこのコマンドがまだ無い（入れた後の最初の 1 回）ときは、理由を出して 120 秒だけ待つ。
  - 前の回が上書きの途中で止まっている（印がある）回だけ、今の版の `artisan` が動かない（`artisan list` が落ちた）ときと、`hirutasu:deploy-idle` が 2 を返したときも、理由を出して 120 秒だけ待って上書きへ進む。前の回が上書きの前に待ちを済ませており、`artisan` が動かない木やロックの表が使えない DB では新しいタスクも始まれないため。止めると出し直しても上書きに届かず、直らない。SSH が通らないとき・`hirutasu:deploy-idle` が落ちたときは、印があっても止める。

## 手元から出す（local.sh）

Claude が出すときはスキル `/deploy`（`.claude/skills/deploy/SKILL.md`）を使う。中身は同じ。

```sh
scripts/deploy/local.sh --dry-run   # 成果物まで作り、打つコマンドを見る（本番は変えない。読むだけの SSH は打つ）
scripts/deploy/local.sh             # 出す
scripts/deploy/local.sh --force     # 版が同じ・docs だけの変更でも出す（出し直すとき）
```

要る物: `git`・`gh`・`docker`・`ssh`・`curl`・`flock`。宛先は `~/.ssh/config` の `lolipop-yuuki` から読む。鍵は ssh-agent に入れておく。

1. ロックを取る。ほかの `local.sh` が動いていれば止まる（別の worktree とも重ならない。これが動いている間に Actions の Deploy を起こすと重なるので、起こさない）。
2. main の先頭を取る。`scripts/deploy`・`compose.yaml`・`docker` が origin/main の先頭と違うフォルダなら止まる（未コミットの変更・足したファイルも見る。送って当てる直前にももう一度見る）。Actions の Deploy が動いている間も止まる（始めと、送って当てる直前）。
3. `/health` の `revision`（本番の版）と main の先頭を比べて、出すかを決める（下の「飛ばすとき」）。
4. main の先頭が検査済みかを見る（下の「検査済みと見るとき」）。検査済みでなければ止まる。
5. 成果物を作る → 店の締切の時刻を読み、出さない窓を待つ → 送って当てる。出力の行の頭に時刻が付く。落ちた回を出し直すときは、本番の版がもう新しいと何もせずに終わるので `--force` を付ける。
6. 最後に `deploy.sh` が `/health` の `revision` が出したコミットと同じかを見る。
   `/health` は `{"status":"ok|stale|down","revision":"<コミットの短い id>","launched":true|false}` を返す。`revision` は成果物の `REVISION` のファイル（`build.sh` が書く）。`status` が `ok` でないと 503（心拍が古い・DB に繋げない）。版が合えば、503 でも警告だけで通す。
7. 変えた画面を本番で 1 回見る（§9-10）。

落ちてもメールは来ない。出力を読み、下の「止まったとき」を見る。
止めてよい（Ctrl-C）のは「送って当てる」より前だけ。上書きの途中で切ると、半端な形で残る。

### 飛ばすとき

- 本番の版が main の先頭と同じ。
- 本番の版から main の先頭までに変わったファイルが `docs/**`・`*.md`（どのフォルダでも）・`.claude/**` だけ（`should-deploy.sh`）。
- 名前を変えたファイルは、前の名前も数える（`app/` から `docs/` へ動かしたら出す）。
- 次のときは飛ばさずに出す（出す側に倒す）: 本番の版が読めない・そのコミットが手元に無い・変わったファイルが取れない・変わったファイルが無い。
- `--force` なら、いつも出す。

### 検査済みと見るとき

次のどちらか。

- PR で通った検査と同じ中身（`already-tested.sh`・ユーザーの決定 2026-12-07）。次の全部がそろうとき。
  - 出すコミットで main へマージされた PR が 1 つに決まる。
  - 出すコミットの中身（ツリー）が、PR の先頭のコミットと同じ。
  - PR の先頭が、マージの直前の main（出すコミットの 1 つ目の親）を含む（compare の `behind_by` が 0）。中身が同じでも、含まなければ先頭の形そのものは検査していない。
  - その先頭のコミットの CI（`ci.yml`）の実行が全部、`pull_request` で、`head_sha` が先頭で、終わって success。取り消された実行が 1 つでもあれば、そろわないと見る。
- main の先頭で、`ci.yml`（main への push で走る）が success。

どちらでもなければ、CI が終わるのを待って流し直す。PR を main に追いつかせて（`gh pr update-branch`）からマージすれば、1 つ目がそろう。

### 前のコミットを出す

`local.sh` は main の先頭しか出さない。前のコミットは、下の形で出す。ロック・検査の確かめ・出さない窓は通らないので、締切の前後 30 分を自分で避ける。

```sh
# 1. 成果物を作る（コミットと出力の先を渡す）
scripts/deploy/build.sh <コミット> /tmp/hirutasu.tar.gz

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

## 予備: Actions の Deploy を手で起こす

手元から出せないときだけ使う。

1. GitHub の Actions → 「Deploy」→「Run workflow」（`gh workflow run Deploy --ref main` でもよい）。
2. 「Use workflow from」は `main` のまま（既定）。ほかのブランチやタグを選ぶと、理由を出して止まる（何も出さない）。
3. いつも検査（`ci.yml`）を回し、docs だけの変更でも出す。出さない窓は待つ。
4. 落ちると、GitHub が起こした人にメールを送る（既定の通知・個人の設定で切れる）。実行のログを読み、下の「止まったとき」を見る。

- デプロイは 1 本ずつ（`concurrency` の `deploy`）。走っている途中では止めない。
- 取り消してよい（「Cancel workflow」）のは「送って当てる」の step より前だけ。上書きの途中で切ると、半端な形で残る。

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

3. `DEPLOY_CUTOFF_FIRST=1 scripts/deploy/local.sh` でデプロイを流す（上の「手元から出す」）。`deploy.sh` は、まだ `artisan` が無ければ、上書き先が空か `.env`・`storage`・`public` だけかを確かめ（ほかの物があれば上書きせずに止まる）、上書きしてから `down` する。最初の migrate はその中で当たる（`.env` の ★ のキーがそろっていないと止まる）。終わったら `/usr/local/php/8.5/bin/php artisan migrate:status` で全部 `Ran` かを見る。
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
| `cd: <アプリのフォルダ>: No such file or directory` で落ちた（出力に「入れません。10 秒あけて入り直します（3 / 3 回目）」・「-- 入れなかったときの様子（原因を探るため）」・「SSH をつなぎ直して入り直します（5 / 5 回目）」が先に出る） | `artisan`（待ちの `artisan list` も）の前にフォルダに入れない（`cd` が落ちた）ときは、1 本の SSH の中で 10 秒あけて 3 回（30 秒）入り直し、それでも入れなければ SSH をつなぎ直して同じだけ入り直す。つなぎ直しは 5 回まで（`artisan` ごとに最長でおよそ 3 分強・2026-12-06 はつなぎ直したらすぐ入れた）。入れなかった回は `artisan` を流していないので、二重には流れない。印（`storage/framework/deploying`）を見る・書く・消すときと、`down` のファイルを見るときも、同じくフォルダに入ってから相対パスで行う（見えないまま「無い」と取り違えない・別の空のフォルダを作らない）。印を見る・書くとき・`down` を見るときに入れなければ、上書きの前なら上書きせずに止まる（印が無く、前から `down` でもない回は `up` している。初めて置く回や、印のある回で `down` が落ちた後は、上書きの後に `down` を見るので、そこで入れなければ上書きの後に止まる）。待ちの `artisan list` で入れなかったときは、印があっても上書きせずに止まる。上書き先が昼タスか（`composer.json` の name）を見るときも、フォルダに入ってから読む。入れないとき・入れたのに読めないときは、様子を出して SSH をつなぎ直す（5 回まで）。それでも読めなければ `down` も上書きもせずに止まる。印のある回に初めて置くとき（`artisan` が無い）、成果物の印（`REVISION` か `composer.json`）を見るときも、フォルダに入ってから見る。つなぎ直しても入れなければ上書きせずに止まる。SSH からだけフォルダが見えなくなる様子は `docs/ops/server-check.md` の「基本」（原因は未確認）。上書きの後なら `up` していない。サーバーで `ls -ld ~/web/hirutasu` を流してフォルダが見えるかを見てから、出し直す。`up` は 10 秒あけて 60 回（10 分）までやり直す。それでも落ちると、最後に「本番がメンテナンスのまま残っています」が出る。出力に「上書き・migrate・キャッシュは済んでいます」か「上書きの前に落ちた」が出ていれば、フォルダが見えるのを確かめてから手で `cd ~/web/hirutasu && /usr/local/php/8.5/bin/php artisan up` を打つ |
| 「-- 入れなかったときの様子（原因を探るため）」が出た | 1 本の SSH の中の入り直しを使い切ったときと、フォルダに入れたのに `composer.json` を読めなかったときに出る（どちらもつなぎ直すたび）。`host=`・`user=`・`time=`（サーバーの名前・ユーザー・時刻）、アプリのフォルダまでの道すじの各段の `ls -ld`（どの段から `No such file or directory` になるか）、親の一覧に `hirutasu` がある数（1 なら一覧には名前があるのに入れない・0 なら一覧からも消えている）を見る。ほかのサイトの名前は出さない。ロリポップに尋ねるときの材料にする |
| 上書きの `rsync` の前に「一時フォルダ … に入れません。10 秒あけて入り直します」が出た・`rsync: change_dir ".../.hirutasu-release-…" failed` で落ちた | 送りの後に一時フォルダが SSH から見えなくなった（2026-12-07 は `rsync` が 23 で落ちて 503 のまま約 11 分）。今は上書きの直前に一時フォルダを新しい SSH で見直し、見えなければ送り直してから印を書く。`rsync` は一時フォルダとアプリのフォルダに入ってから流す。一時フォルダの中身がそろっていない（「?? 一時フォルダ … の中身がそろっていません」・確かめた SSH と別のホームの写しかけを見た形）ときも、入れないときと同じに扱い、`rsync` を流さない（`--delete` で本番のファイルを消さないため）。入れなければ `artisan` と同じく 1 本の SSH の中で 3 回入り直し、SSH を 5 回までつなぎ直す。`rsync` が 23・24 で落ちて一時フォルダかアプリのフォルダが見えないときも、つなぎ直して流し直す（見えるのに落ちたときと、ほかの番号は流し直さない）。どの回も入れずに（`rsync` を流さずに）止まったときは、上の「`rsync` を流す前」と同じく `up` して印を消す。一度でも `rsync` を流した後なら `up` せずに止まる。上の「上書きを始めた後」と同じに直す |
| 前の回が上書きの途中で止まった（`storage/framework/deploying` の印がある） | `deploy.sh` は今回どこで落ちても `up` しない。下を見て直し、出し直す。上書きから `up` まで通れば印は消えて `up` する。印を手で消さない（前の回が「!! 印 … を消せませんでした」か「!! 印 … を書けませんでした」で落ちただけなら、下のその行を見る） |
| 「!! 印 … を消せませんでした」で落ちた | 開けて新しい版になっているが、印が残っている。印はフォルダに入ってから消し、消えたことまで確かめる（2026-12-06 はフォルダが見えないまま `rm -f` が 0 で通り、印が残った見込み・未確認）。入れなければ 6 回り入り直してから落ちる。残すと次の回は落ちても `up` しない。出し直して上書きから `up` まで通れば消える。手で消すときは、フォルダが見えるのを確かめてから消す（本番のサーバーの削除なので、Claude が流すときは先にユーザーの承認を得る） |
| 「!! 印 … を書けませんでした（または書いた中身が版 … になっていません）」で落ちた | 上書きはしていない（印が無く、前から `down` でもない回は `up` している）。書いた後の確かめだけが落ちたとき（中身が違う・書いた直後に SSH が切れた）も、書きかけの印を消す。消せなかったときだけ印が残り、次の回に「前の回が上書きの途中で止まっています」と出るが、出し直して上書きから `up` まで通れば消える。初めて置く回で親（`~/web`）が無いときもこれで止まる（`mkdir` の出力に理由が出る） |
| 前の回が上書きの途中で止まり、今回の上書きより前の `artisan`（`down`・`config:cache`・`queue:restart`）が落ちた（警告だけ） | 前の回の写しかけや当たりかけの DB で `artisan` が動かないため。`deploy.sh` は待ちを確かめてから上書きへ進む。`artisan list` も落ちた・`hirutasu:deploy-idle` が 2 を返したときは、確かめずに 120 秒待ってから上書きへ進む（出力に理由が出る）。`down` が落ちたときは上書きの後に `down` し直す |
| 初めて置くとき、上書き先に知らない物がある | `DEPLOY_APP_DIR` が合っているかを見る。上書きはしていない。印があり、上書き先に `REVISION` か `composer.json`（name が `hirutasu/hirutasu`）があれば、前の回の写しかけと見て止まらない |
| 上書き先の `composer.json` の name が `hirutasu/hirutasu` でない | `DEPLOY_APP_DIR` が合っているかを見る（別のサイトを消さないため）。`down` も上書きもしていない |
| 「?? SSH を切られました（終了コード 255）。10 秒あけてつなぎ直します（n / 3 回目）。」が出た | 数秒のコマンドの最中にサーバーの側から SSH を切られた（2026-12-06 は「Connection to ssh.lolipop.jp closed by remote host.」で 6 回・原因は未確認）。`deploy.sh` は、やり直しても害のない呼び出し（SSH の確かめ・印と `down` を見る／書く／消す・昼タスかと成果物の印の確かめ・一時フォルダへの送り・キャッシュの `rm`・初回の守り・`rsync`・`artisan` の `down`／`config:cache`／`queue:restart`／`list`／`hirutasu:deploy-idle`／`migrate:status`／`route:cache`／`view:cache`・片付けの `rm`）を、10 秒あけてつなぎ直して 3 回（30 秒）まで流し直す。通れば何もしなくてよい。3 回流し直しても切られたら、その段で今まで通り落ちる（上書きの前なら `up` している・後なら `up` しない）。鍵や known_hosts が合わないときも 255 なので、最初の確かめで 3 回とも落ちたら鍵と known_hosts を見る。`migrate` は下の行。`up` は自分のやり直し（10 秒 × 60 回）が受け持つ。フォルダに入れない（86）ときのつなぎ直しとは別に数える（足し算・待ちの上限は「いつ出すか」）。`rsync` を流し直したとき、切られた 1 本目がサーバーで残っても、2 本目の `--delete` が 1 本目の一時ファイルを消すので、1 本目は名前を付け替えられずに終わり、写しは 2 本目の物になる（手元の rsync 3.2.8 で確かめた・ロリポップの版と、切られた後にプロセスが残るかは未確認）。`artisan` そのものが 255（PHP の Fatal error）で落ちたときは、切られたのと見分けるため 254 と出し、流し直さない |
| 「?? migrate の最中に SSH を切られました（終了コード 255）。」・「?? 前の migrate がまだ動いています（ロックを持っている）。」が出た | `deploy.sh` は `migrate` の前に `migrate:status --pending=87` で当てていない migration があるかを読み、「無い」と確かに読めたら `migrate` を飛ばす（2026-12-08 の #135 のデプロイは `migrate` の最中に切られ、503 のまま残った）。`migrate` は `artisan hirutasu:migrate` で流す。これは MySQL の名前付きロック（`GET_LOCK`・名前は DB 名から作る）を取ってから `migrate --force` を呼び、取れなければ `migrate` を呼ばずに 88 を返す。ロックは DB の接続に付くので、前の `migrate` が動いている間は持ったままで、PHP が死ねば MySQL がすぐ外す（手で外す物は無い）。切られた（255）なら、30 秒あけて `migrate:status` で当たったかを見る。残りが無ければ「当たったと見て先へ進みます」と出て進む。残っていれば 2 回まで流し直す（初めて置く回も同じ・migration はやり直しても落ちない形に書く決まり・設計書 §10-4・§16-3）。88 なら流し直しの回数に数えず、30 秒ごとに `migrate:status` で確かめて最長 10 分待つ（残りが無くなれば進む）。10 分を過ぎても残っていれば「前の migrate がまだ動いています。終わってから Deploy を流し直してください。」と出て止まる。前の `migrate` が終わるのを待ってから、Deploy を流し直す。ほかに止まるのは、確かめの `migrate:status` を読めない回・2 回流し直しても残る回・255 と 88 でない失敗（migration そのものの誤り・`GET_LOCK` が NULL を返した）。どれも `up` しない。下の「上書きを始めた後で落ちたとき」と同じに直す |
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

例外: `kitchens` の取り決め・許可・保険の 5 列を消した後（#173）は、戻せるのは 5 列を使うコードを外した版（#171）以降まで。それより前の版に戻すと、取り決めの保存が 500 になり、`HIRUTASU_LAUNCHED=true` なら QR を出せない（注文する側は影響なし）。

- ふだんは、`main` で戻したいコミットを `git revert` して（PR を通す）、`local.sh` で出す。
- revert を待てないときは、手元から `scripts/deploy/build.sh <前のコミット> <出力>` で作って `deploy.sh` で当てる（上の「前のコミットを出す」・今の作業ツリーの `build.sh` はどのコミットでも作れる）。`deploy.yml` と `scripts/deploy/` が入る前のコミットも、この形で出す。
