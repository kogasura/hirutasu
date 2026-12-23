# サーバーの条件の確かめ（設計書 §9-2 C-1〜C-16）

- 確かめた日: 2026-11-29
- サーバー: ロリポップ！ハイスピード。`ssh lolipop-yuuki`（ssh.lolipop.jp:2222）
- 確かめ方: SSH で読むだけのコマンドを叩いた。手元から DNS と HTTP を見た。管理画面はユーザーの画面の写しで見た。

## 基本

| 項目 | 値 |
|---|---|
| OS | Linux 3.10.0（el7） x86_64 |
| ホーム | `/home/users/2/main.jp-yuuki-okubo` |
| 公開の根 | `~/web/`（管理画面の「公開フォルダ」はここからの相対） |
| ひるたすの公開フォルダ | `~/web/hirutasu/public`（2026-11-29 16:20 にできた・中は空） |
| Web サーバー | LiteSpeed（`Server:` ヘッダ） |
| SSH の既定の `php` | 8.2.36（`~/.bash_profile` で 8.2 を PATH の頭に置いている）。**8.5 は絶対パスで呼ぶ** |
| プロセスを見る道具 | SSH に `ps`・`pgrep`・`/proc` が無い（2026-11-30 に確かめた）。デプロイの待ちはスケジューラのロックで見る（設計書 §9-4 の 5） |
| SSH からアプリのフォルダが見えなくなる | 2026-12-01・12-03・12-05 のデプロイの途中で、SSH からだけ `~/web/hirutasu` に `cd` できなくなった（`No such file or directory`）。その間も Web はアプリのメンテナンス画面を出していた。12-03 は 2 日近く、12-05 は 3 分以上続き、12-05 は 5 分後の出し直しで入れた。2026-12-06 に SSH を 15 回つなぎ直すと、全部同じサーバー（`spd169`）で見えた。2026-12-07 は上書きの `rsync` で、ホームの一時フォルダ（`~/.hirutasu-release-…`）にも入れなかった（`change_dir` で 23）。SSH の中は jail（`/proc` も `df` も無い）。2026-12-22 に比べると、GitHub Actions からの SSH でだけ出て、手元の PC からは 350 本あまりで 0 回だった（`docs/ops/deploy.md`）。原因は未確認（ロリポップの中の作り）。デプロイの入り直しと、そのとき出す様子は `docs/ops/deploy.md` の「止まったとき」 |

## 条件ごとの結果

| # | 結果 | 中身 |
|---|---|---|
| C-1 | 一部済み | CLI の `/usr/local/php/8.5/bin/php` は 8.5.13。Web 側も 8.5.13（`PHP_SAPI=litespeed`）。cron 側の版は未確認 |
| C-2 | 満たす | 2026-11-29 に見た拡張は CLI と Web の両方に全部ある（`pdo_mysql`・`mbstring`・`openssl`・`curl`・`gd`（JPEG・PNG）・`intl`・`fileinfo`・`ctype`・`tokenizer`・`xml`・`dom`・`sodium`）。`proc_open` は使える。`disable_functions` は空。`xmlwriter`・`iconv`（札の QR で足した）も 2026-11-30 に CLI と Web の両方にあった（下の「札の QR の拡張」） |
| C-3 | 満たす | SSH は通る。`composer` は 8.2 の物がある（使わない）。`git`・`rsync`・`tar`・`unzip` がある。2026-11-30 に GitHub Actions（米国・Microsoft のネットワーク）から `ssh.lolipop.jp:2222` にデプロイ専用の鍵で入れた（`whoami` は `main.jp-yuuki-okubo`・PHP 8.5.13）。サーバーの `~/.ssh/authorized_keys` にデプロイの鍵を 1 行足した（写しは `~/.ssh/authorized_keys.bak-20261130`） |
| C-4 | 要注意 | 公開フォルダは `~/web/` の下にしか置けない。アプリは `~/web/hirutasu/` に置くことになる（設計書の `~/hirutasu/` とは違う）。`~/web/` そのものを公開しているドメインがあると、`.env` が外から読める。`https://web7.tokyo/hirutasu/` は 404 だった。ユーザーの話では、公開フォルダが空欄（`~/web/` 全体）のドメインは無い（2026-11-29）。2026-11-30 の実測: `/.env`・`/.git/config` は 403（ロリポップが `.` で始まるファイルを断る）。`/vendor/`・`/composer.json`・`/artisan`・`/storage/logs` は 404 |
| C-5 | 満たす | 2026-11-30・1 分ごとの cron で `/health` が ok になった。`crontab` コマンドは無い（cron は管理画面で登録） |
| C-6 | 満たす | ひるたすの本番 DB を新しく作った（2026-11-29・名前に `-` が入る形）。MySQL 8.4.13。`log_bin=0`（binlog を取っていない）・`binlog_format=ROW` なので `READ COMMITTED` で書ける。`@@time_zone=SYSTEM`・`system_time_zone=JST` → **接続のタイムゾーンを `+00:00` にするのは必須**。既定の分離は `REPEATABLE-READ` → アプリで `READ COMMITTED` にする。`max_connections=512`・`max_user_connections=200`。DB のユーザーはその DB に ALL の権限を持つ（アプリ用と migration 用を分けられるかは未確認・U-40）。ユーザーが SSH で叩いた結果 |
| C-7 | 満たす | `api.stripe.com` 404・`api.resend.com` 200・`s3.ap-northeast-1.amazonaws.com` 307。どれも外へ出る 443 が届いた |
| C-8 | 未確認 | Stripe のテストの Webhook を送って確かめる |
| C-9 | 満たす | 無料の SSL（Let's Encrypt・期限 2027-02-27）が効いた。証明書の検証も通る。HTTP → HTTPS の転送はまだ無い（`public/.htaccess` で付ける） |
| C-10 | 未確認 | — |
| C-11 | 未確認 | — |
| C-12 | 要注意 | CLI: `memory_limit=256M`・`max_execution_time=0`・`upload_max_filesize=100M`・`post_max_size=100M`・`date.timezone=Asia/Tokyo`。SSH のシェルの `ulimit`: **CPU 時間 180 秒**・仮想メモリ 1GB・プロセス 300 本・開けるファイル 1024。cron でも同じかは未確認。Web: `memory_limit=256M`・`max_execution_time=120`・`max_input_time=120`・`upload_max_filesize=100M`・`post_max_size=100M`。写真の 1MB は収まる |
| C-13 | 満たす | サブドメイン `hirutasu.web7.tokyo` を足せて、公開フォルダを選べた。SSL はサブドメインごとに付ける画面がある |
| C-14 | 満たす | Web: LiteSpeed・`PHP_SAPI=litespeed`。OPcache は有効で、`validate_timestamps=1`・`revalidate_freq=2`。上書きしたコードは 2 秒ほどで出る見込み。`realpath_cache_ttl=120`。CLI は `opcache.enable_cli=0`。`litespeed_finish_request()` がある（返事の後に送る形が効く見込み・U-43） |
| C-15 | 満たす | DNS はムームードメイン（`dns01/02.muumuu-domain.com`）。`hirutasu.web7.tokyo` は権威 DNS で 157.7.107.97 を返す。2026-11-30 に Resend（Forge・D-44）の送信ドメイン `hirutasu.web7.tokyo` が Verified になった。入れた記録は `resend._domainkey.hirutasu.web7.tokyo`（TXT・DKIM）と `send.hirutasu.web7.tokyo`（CNAME → `send.forge.rmta.net`）。`web7.tokyo` の MX（`mx01.lolipop.jp`）・SPF・`_dmarc`（`p=none`）は変えていない。`dns01.muumuu-domain.com` に `dig` して確かめた |
| C-16 | 未確認 | — |

## Web 側の確かめ方

- 2026-11-29 16:27 ごろ、ユーザーの承認を得て、版と設定の値だけを出す PHP（名前に乱数を付けた物）を `~/web/hirutasu/public/` に置き、HTTP で 1 回読んで、すぐ消した。消した後は 404。
- `expose_php=1` で、返事に `X-Powered-By` が付く。php.ini は変えられないので、アプリの側で外す。

## 札の QR の拡張（C-2）

- `bacon/bacon-qr-code`（札の QR の SVG）が `xmlwriter` と `iconv` を使う。無いと QR の発行が全部 500 になる（行も監査も書かない）。
- 札の QR をマージする前に、CLI と Web の両方で確かめる。サーバーに触るので、毎回ユーザーの承認を得る。
- CLI: `/usr/local/php/8.5/bin/php -r 'foreach (["xmlwriter", "iconv"] as $e) { echo $e, "=", extension_loaded($e) ? "yes" : "no", PHP_EOL; }'`（読むだけ・秘密は出ない）。
- Web: 上の「Web 側の確かめ方」と同じ形で、`extension_loaded()` の 2 つの結果だけを出す PHP を置き、1 回読んで、すぐ消す。
- 確かめたら、上の C-2 の行と設計書 §9-2 C-2・§8 の「QR の生成」の行を直す。
- 結果（2026-11-30・SSH で読むだけ）: CLI（`/usr/local/php/8.5/bin/php`・php.ini は `/usr/local/php/8.5/etc/php.ini`）で `extension_loaded('xmlwriter')`・`extension_loaded('iconv')` が両方 true。Web の LiteSpeed 版（`/usr/local/php/8.5/bin/lsphp`・PHP 8.5.13 (litespeed)・同じ php.ini）の `-i` で「XMLWriter => enabled」「iconv support => enabled」。`php-cgi -m` にも 2 つとも出る。

## バックアップに関わる道具（U-73）

- `gpg` は無い → 暗号は PHP の `sodium` にする（設計書 §9-14 の代わりの手）。
- `mysqldump` はある。

## 設計書との違い（直す候補）

1. アプリの置き場は `~/web/hirutasu/`（設計書 §9-3 は `~/hirutasu/`）。
2. cron とデプロイで呼ぶ PHP は `/usr/local/php/8.5/bin/php` の絶対パスにする（SSH の既定は 8.2）。
3. CLI の CPU 時間が 180 秒で切られる見込み。締め・片付け・バックアップは 1 回の処理をこの中に収める。
4. DB 名に `-` が入る。素の SQL・`mysqldump` の引数では名前を必ず囲む。
