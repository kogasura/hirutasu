#!/usr/bin/env bash
# 成果物を本番に送って当てる（設計書 §9-4 の 3〜10）。
#
# 使い方: scripts/deploy/deploy.sh [--dry-run] <成果物の tar.gz>
#   成果物は scripts/deploy/build.sh で作る。
#   --dry-run: SSH を打たず、打つコマンドを順に出すだけ。
#
# 宛先は env から取る。既定は持たない（打ち間違いで別の所に当てないため）。
#   DEPLOY_SSH_HOST  SSH の宛先のホスト
#   DEPLOY_SSH_PORT  SSH の番号
#   DEPLOY_SSH_USER  SSH のユーザー
#   DEPLOY_APP_DIR   サーバーのアプリのフォルダ（絶対パス）
#   DEPLOY_PHP       サーバーの PHP 8.5（絶対パス・SSH の素の php は 8.2 なので使わない）
#   APP_URL          本番の URL（https://・/health を見る）
# 任意（無ければ ssh の既定を使う）:
#   DEPLOY_SSH_KEY_FILE      SSH の鍵のファイル
#   DEPLOY_KNOWN_HOSTS_FILE  known_hosts のファイル
#
# 手順:
#   成果物を一時フォルダに送る → down → config:cache（今の .env を読み直す）
#   → queue:restart と待ち（最大 3 分）
#   → 上書き（.env と storage/ は除く）→ bootstrap/cache を消す → config:cache
#   → migrate → route:cache・view:cache → up → /health の版を確かめる
# どこで落ちても、down のままなら up して非 0 で抜ける。
# ただし migrate が落ちたときと、流す前からメンテナンスだったときは up しない
# （新しいコードと半端な DB の組で開けない）。

set -euo pipefail

readonly WAIT_SECONDS=180
readonly WAIT_INTERVAL=5
readonly HEALTH_TRIES=6

usage() {
    echo "使い方: $0 [--dry-run] <成果物の tar.gz>" >&2
    exit 2
}

dry_run=0
artifact=""
while [ "$#" -gt 0 ]; do
    case "$1" in
        --dry-run) dry_run=1 ;;
        -*) usage ;;
        *)
            [ -z "$artifact" ] || usage
            artifact="$1"
            ;;
    esac
    shift
done
[ -n "$artifact" ] || usage

# ── 宛先の env を確かめる（SSH を打つ前）。値は出さず、名前だけ出す ──
missing=0
for name in DEPLOY_SSH_HOST DEPLOY_SSH_PORT DEPLOY_SSH_USER DEPLOY_APP_DIR DEPLOY_PHP APP_URL; do
    if [ -z "${!name:-}" ]; then
        echo "$name がありません。" >&2
        missing=1
    fi
done
[ "$missing" -eq 0 ] || exit 1

# check <env の名前> <正規表現> <説明>
check() {
    if ! [[ "${!1}" =~ $2 ]]; then
        echo "$1 の形が違います（$3）。" >&2
        exit 1
    fi
}
# 頭の - は ssh のオプションとして読まれるので許さない
check DEPLOY_SSH_HOST '^[A-Za-z0-9][A-Za-z0-9._-]*$' '英数字と . _ -'
check DEPLOY_SSH_PORT '^[1-9][0-9]{0,4}$' '数字'
check DEPLOY_SSH_USER '^[A-Za-z0-9][A-Za-z0-9._-]*$' '英数字と . _ -'
check DEPLOY_APP_DIR '^/[A-Za-z0-9._/-]*[A-Za-z0-9_-]/?$' '/ で始まる絶対パス'
check DEPLOY_PHP '^/[A-Za-z0-9._/-]+$' '/ で始まる絶対パス'
check APP_URL '^https://[A-Za-z0-9.-]+(:[0-9]+)?/?$' 'https:// で始まる URL'
if [[ "$DEPLOY_APP_DIR" == *..* ]]; then
    echo "DEPLOY_APP_DIR に .. を入れないでください。" >&2
    exit 1
fi
for name in DEPLOY_SSH_KEY_FILE DEPLOY_KNOWN_HOSTS_FILE; do
    if [ -n "${!name:-}" ] && [ ! -f "${!name}" ]; then
        echo "$name のファイルがありません。" >&2
        exit 1
    fi
done

# ── 成果物を確かめる ──
if [ ! -f "$artifact" ]; then
    echo "成果物がありません: $artifact" >&2
    exit 1
fi
revision="$(tar -xzOf "$artifact" ./REVISION 2>/dev/null | tr -d '[:space:]')" || revision=""
if ! [[ "$revision" =~ ^[0-9a-f]{7,40}$ ]]; then
    echo "成果物に REVISION がありません（build.sh で作った物か確かめてください）。" >&2
    exit 1
fi

app="${DEPLOY_APP_DIR%/}"
release="${app}-release-${revision}"
php="$DEPLOY_PHP"
url="${APP_URL%/}"
target="${DEPLOY_SSH_USER}@${DEPLOY_SSH_HOST}"

ssh_opts=(
    -p "$DEPLOY_SSH_PORT"
    -o BatchMode=yes
    -o StrictHostKeyChecking=yes
    -o ConnectTimeout=20
    -o ServerAliveInterval=15
    -o ServerAliveCountMax=4
)
if [ -n "${DEPLOY_SSH_KEY_FILE:-}" ]; then
    ssh_opts+=(-i "$DEPLOY_SSH_KEY_FILE" -o IdentitiesOnly=yes)
fi
if [ -n "${DEPLOY_KNOWN_HOSTS_FILE:-}" ]; then
    ssh_opts+=(-o "UserKnownHostsFile=$DEPLOY_KNOWN_HOSTS_FILE")
fi

say() {
    printf '== %s\n' "$*"
}

# サーバーでコマンドを流す。--dry-run では出すだけ。
# 上で形を確かめた値だけを埋めるので、' で囲めば崩れない。
remote() {
    if [ "$dry_run" -eq 1 ]; then
        printf 'ssh> %s\n' "$1"
        return 0
    fi
    ssh -n "${ssh_opts[@]}" "$target" "$1"
}

# stdin を送る版（成果物を送るときだけ）
remote_in() {
    if [ "$dry_run" -eq 1 ]; then
        printf 'ssh> %s < %s\n' "$1" "$artifact"
        return 0
    fi
    # 送るのは、ここで組み立てたコマンドの文字列そのもの（手元で展開してよい）
    # shellcheck disable=SC2029
    ssh "${ssh_opts[@]}" "$target" "$1"
}

# artisan は必ずアプリのフォルダで、PHP 8.5 の絶対パスで呼ぶ。
# オプションはコマンド名の後ろに書く（起動の確かめを飛ばすかを argv[1] で決めるため）。
artisan() {
    remote "cd '$app' && '$php' artisan $*"
}

is_down=0
was_down=0
migrating=0
body_file=""

on_exit() {
    local rc=$?
    trap - EXIT
    if [ -n "$body_file" ]; then
        rm -f "$body_file"
    fi
    if [ "$rc" -ne 0 ]; then
        if [ "$migrating" -eq 1 ] || { [ "$is_down" -eq 1 ] && [ "$was_down" -eq 1 ]; }; then
            if [ "$migrating" -eq 1 ]; then
                echo "!! migrate が落ちました。メンテナンスのまま（503）にしてあります。" >&2
            else
                echo "!! 流す前からメンテナンスでした（前の回の migrate が落ちた見込み）。メンテナンスのまま（503）にしてあります。" >&2
            fi
            cat >&2 <<EOF
   新しいコードと途中の DB の組で開けないためです。
   1. 出力とサーバーの $app/storage/logs/ の新しいログで、落ちた所と理由を見る。
      起動の確かめで止まったときは、出力に出た env のキーを $app/.env で直し、
      cd '$app' && '$php' artisan config:cache を流す。
   2. cd '$app' && '$php' artisan migrate:status で、どこまで当たったかを見る。
   3. 直した版でこのスクリプトをもう一度流す。migrate:rollback は本番では止めてあり、使えない。
   開けてよいと決めたときだけ、手で cd '$app' && '$php' artisan up を打つ。
EOF
        elif [ "$is_down" -eq 1 ]; then
            echo "!! 途中で落ちたので、メンテナンスを解きます（artisan up）。" >&2
            if ! artisan up; then
                echo "!! artisan up も落ちました。手で cd '$app' && '$php' artisan up を打ってください。" >&2
            fi
        fi
        echo "!! デプロイは失敗しました（終了コード $rc）。" >&2
    fi
    exit "$rc"
}
trap on_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# /health の版が、いま当てた REVISION と同じかを確かめる（OPcache が古いコードを持っていないか・C-14）。
# まだ /health が無い（404）ときは警告だけにする。
check_health() {
    if [ "$dry_run" -eq 1 ]; then
        printf 'curl> %s/health\n' "$url"
        return 0
    fi
    body_file="$(mktemp)"
    local code got="" try
    for ((try = 1; try <= HEALTH_TRIES; try++)); do
        code="$(curl -sS -o "$body_file" -w '%{http_code}' --max-time 10 "$url/health")" || code="000"
        if [ "$code" = "404" ]; then
            echo "?? /health がまだありません（404）。版は確かめていません。"
            return 0
        fi
        got="$(sed -nE 's/.*"revision"[[:space:]]*:[[:space:]]*"([^"]*)".*/\1/p' "$body_file" | head -n 1)"
        if [ "$got" = "$revision" ]; then
            echo "/health の版は $revision です（HTTP $code）。"
            if [ "$code" != "200" ]; then
                echo "?? /health が $code を返しました（心拍が古いかもしれません）。"
            fi
            return 0
        fi
        sleep "$WAIT_INTERVAL"
    done
    echo "!! /health の版が違います（当てた版 $revision・返った版 ${got:-なし}・HTTP $code）。" >&2
    echo "   OPcache が古いコードを持っているかもしれません（設計書 C-14）。" >&2
    return 1
}

say "宛先 ${target}:${DEPLOY_SSH_PORT} の $app に、版 $revision を当てます。"
if [ "$dry_run" -eq 1 ]; then
    say "--dry-run です。SSH は打ちません。"
fi

# メンテナンスに入る。前の回からメンテナンスのまま（down のファイルがある）なら was_down を立てる。
# そのときは途中で落ちても up しない（前の回の migrate が落ちて、DB が半端な見込みがあるため）。
enter_maintenance() {
    local rc=0
    remote "test -f '$app/storage/framework/down'" || rc=$?
    # --dry-run では「down でない」として進める
    [ "$dry_run" -eq 0 ] || rc=1
    case "$rc" in
        0)
            was_down=1
            echo "?? 流す前からメンテナンスです。途中で落ちても up しません。"
            ;;
        1) ;;
        *)
            echo "!! SSH で入れませんでした（終了コード $rc）。" >&2
            exit 1
            ;;
    esac
    is_down=1
    artisan down
}

# 初めて置くときは、まだ artisan が無い（down も待ちもできない）。
# test の 1 は「無い」、それ以外の非 0 は SSH が通らなかった。
first=0
rc=0
remote "test -f '$app/artisan'" || rc=$?
case "$rc" in
    0) ;;
    1) first=1 ;;
    *)
        echo "!! SSH で入れませんでした（終了コード $rc）。" >&2
        exit 1
        ;;
esac

say "3. 成果物を一時フォルダ $release に送ります。"
remote_in "rm -rf '$release' && mkdir -p '$release' && tar -xzf - -C '$release' && test -f '$release/REVISION'" <"$artifact"

if [ "$first" -eq 0 ]; then
    say "4. メンテナンスに入ります。"
    enter_maintenance

    # 前の回で壊れた .env から作った設定のキャッシュが残っていると、queue:restart が起動の確かめで落ちる。
    # 消して、今の .env で作り直す
    say "設定のキャッシュを今の .env で作り直します。"
    remote "rm -f '$app'/bootstrap/cache/config.php"
    artisan config:cache

    say "5. 動いている artisan（hirutasu:*・queue:work）が止まるのを待ちます（最大 ${WAIT_SECONDS} 秒）。"
    artisan queue:restart
    # 自分の ps と grep の行に当たらない形の正規表現にしてある（.? の後ろが空白でないため）
    if ! remote "n=0; while ps -u \"\$(id -u)\" -o args= | grep -Eq 'artisan.?[[:space:]]+(hirutasu:|queue:work)'; do n=\$((n + ${WAIT_INTERVAL})); if [ \"\$n\" -gt ${WAIT_SECONDS} ]; then exit 1; fi; sleep ${WAIT_INTERVAL}; done"; then
        echo "!! ${WAIT_SECONDS} 秒待っても止まりませんでした。上書きせずに中止します。" >&2
        exit 1
    fi
else
    say "4・5. 初めて置くので、メンテナンスと待ちは上書きの後にします。"
fi

say "6. 上書きします（.env と storage/ は除く・消さない）。"
remote "rsync -a --delete --exclude=/.env --filter='protect /.env' --exclude=/storage/ --filter='protect /storage/' '$release/' '$app/'"

if [ "$first" -eq 1 ]; then
    say "4. メンテナンスに入ります。"
    enter_maintenance
fi

say "古い設定のキャッシュを消して、作り直します。"
remote "rm -f '$app'/bootstrap/cache/*.php"
artisan config:cache

say "7. migrate を当てます。"
migrating=1
artisan migrate --force
migrating=0

say "8. ルートと画面のキャッシュを作ります。"
artisan route:cache
artisan view:cache

say "9. メンテナンスを解きます。"
artisan up
is_down=0

remote "rm -rf '$release'"

say "10. /health の版を確かめます。"
check_health

say "デプロイが終わりました（版 $revision）。"
