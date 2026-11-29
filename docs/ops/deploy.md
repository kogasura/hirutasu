# デプロイ（本番に出す）

- 設計書 §9-4。スクリプトは `scripts/deploy/build.sh`（成果物を作る）と `scripts/deploy/deploy.sh`（送って当てる）。Actions は `.github/workflows/deploy.yml`。
- 本番は 1 台だけ。ステージングは無い（D-24）。**出す前に、毎回ユーザーの承認を得る。**
- 成果物の一時フォルダは、サーバーのホームの `.hirutasu-release-<版>`（公開の根 `~/web` の外）。通っても落ちても、最後に消す。
- main へのマージでは出ない。手で起こしたときだけ出る。
- env の中身は `docs/ops/env.md`。

## いつ出すか

- 締めの直前を避け、人の少ない時間に出す（§9-4）。締切の前後 30 分は出さない（出典は未確認）。
- 止まるのは数分（`down` から `up` まで）。その間は画面も Webhook も cron も止まる。

## Actions から出す

1. GitHub の Actions → 「Deploy」→「Run workflow」。
2. 「Use workflow from」は `main` のまま（既定）。`main` の先頭を検査して、同じコミットを出す。ほかのブランチやタグを選ぶと、理由を出して止まる（何も出さない）。
3. 1 つ目の job で CI と同じ検査を回す。通れば 2 つ目の job で成果物を作って当てる。
4. 最後に `/health` の `revision` が出したコミットと同じかを見る。緑なら終わり。
   `/health` は `{"status":"ok|stale|down","revision":"<コミットの短い id>","launched":true|false}` を返す。`revision` は成果物の `REVISION` のファイル（`build.sh` が書く）。`status` が `ok` でないと 503（心拍が古い・DB に繋げない）。版が合えば、503 でも警告だけで緑にする。
5. 変えた画面を本番で 1 回見る（§9-10）。

デプロイは 1 本ずつ。2 本目は前の実行が終わるまで待つ。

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

3. 上の手順でデプロイを流す。`deploy.sh` は、まだ `artisan` が無ければ、上書き先が空か `.env`・`storage`・`public` だけかを確かめ（ほかの物があれば上書きせずに止まる）、上書きしてから `down` する。最初の migrate はその中で当たる（`.env` の ★ のキーがそろっていないと止まる）。終わったら `/usr/local/php/8.5/bin/php artisan migrate:status` で全部 `Ran` かを見る。
4. ロリポップの cron に `<ホーム>/web/hirutasu/cron/schedule.sh` を 1 分ごとで登録する（本番の変更・C-5）。登録するまで心拍が進まず、`/health` は 503（`stale`）を返す。

## 止まったとき

`deploy.sh` は、落ちた段を出して非 0 で抜ける。まず出力を読む。

| 様子 | すること |
|---|---|
| 上書きの前（送る・待ち・`queue:restart`）で落ちた | `deploy.sh` が上書きせずに `up` している。出力を見て、直してから出し直す |
| 動いている処理が 3 分で終わらなかった | `deploy.sh` が上書きせずに `up` している。少し待って出し直す |
| プロセスを確かめられない（`ps` が動かない） | `deploy.sh` が上書きせずに `up` している。サーバーで `ps -u "$(id -u)" -o args=` が動くかを見る |
| 上書きを始めた後（rsync・キャッシュ・migrate）で落ちた | `deploy.sh` は `up` しない（前と新しいコードが混ざった形や、半端な DB の組で開けない）。下を見る |
| 前の回が上書きの途中で止まった（`storage/framework/deploying` の印がある） | `deploy.sh` は今回どこで落ちても `up` しない。下を見て直し、出し直す。上書きから `up` まで通れば印は消えて `up` する。印を手で消さない |
| 前の回が上書きの途中で止まり、今回の上書きより前の `artisan`（`down`・`config:cache`・`queue:restart`）が落ちた（警告だけ） | 前の回の写しかけや当たりかけの DB で `artisan` が動かないため。`deploy.sh` は待ちを確かめてから上書きへ進む。`down` が落ちたときは上書きの後に `down` し直す |
| 初めて置くとき、上書き先に知らない物がある | `DEPLOY_APP_DIR` が合っているかを見る。上書きはしていない。印があり、上書き先に `REVISION` か `composer.json`（name が `hirutasu/hirutasu`）があれば、前の回の写しかけと見て止まらない |
| 上書き先の `composer.json` の name が `hirutasu/hirutasu` でない | `DEPLOY_APP_DIR` が合っているかを見る（別のサイトを消さないため）。`down` も上書きもしていない |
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
