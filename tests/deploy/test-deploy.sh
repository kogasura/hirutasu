#!/usr/bin/env bash
# scripts/deploy/build.sh と deploy.sh の試験。
#
# 本番にも SSH にも触らない。ssh・curl・sleep・docker は、一時フォルダに置いた偽物を PATH の頭に置いて差し替える。
# 偽物の sleep は待たずに、受けた秒を記録する（待ちの秒を確かめるため）。
# FAKE_SLEEP_MKDIR を渡すと、寝たときにそのフォルダを作る（一時的に見えなかったアプリのフォルダが見えるようになる形）。
# FAKE_SLEEP_CHMOD を渡すと、寝たときにそのフォルダを 755 にする（[ -d ] は通るのに cd が落ちていた形が直る）。
# FAKE_SLEEP_RUN を渡すと、FAKE_SLEEP_NTH 回目（既定は 1）に寝たときだけ、その文字列を bash で流す（何回か落ちてから直る形）。
# その中では、寝た側（sleep を呼んだプロセス）の pid を $SLEEP_PARENT で読める（途中で TERM を送る形）。
# 偽物の ssh は、受けたコマンドを記録して 0 を返す（FAKE_SSH_FAIL に当たるコマンドだけ FAKE_SSH_RC で落ちる。
# FAKE_SSH_FAIL_NTH を渡すと、当たる N 回目から落ちる。FAKE_SSH_FAIL_ONCE=1 なら N 回目だけ落ちる。
# FAKE_SSH_FAIL_NTHS（空白で区切る）を渡すと、当たるうちのその回目だけ落ちる）。
# storage/framework/down があるかの問いには、FAKE_SSH_DOWN=1 のときだけ 0（もう down）を返す。
# storage/framework/deploying（上書きの途中の印）があるかの問いには、FAKE_SSH_DEPLOYING=1 のときだけ 0 を返す
# （どちらも、アプリのフォルダに入ってから相対パスで見る形と、初めて置く回の絶対パスで見る形の両方）。
# FAKE_SSH_EXEC に当たるコマンドは、手元の bash で本当に流す（待ちと初回の守りの中身を確かめるため・| で区切って複数）。
# 成果物を送るコマンド（tar -xzf -）は、落とすときも本当に流さないときも stdin を読み切る（途中で切られた形。
# 流し直すときに成果物を開き直していなければ、次の回の stdin は空になる）。
# 偽物の php（サーバーの artisan の代わり・DEPLOY_PHP に渡す）は、artisan list --raw に FAKE_ARTISAN_LIST を出し
# （FAKE_LIST_RC を渡すと、その終了コードで落ちる）、artisan hirutasu:deploy-idle に FAKE_IDLE_RCS の終了コードを
# 呼ばれた順に返す（空白で区切る・使い切ったら最後の値を返し続ける）。
# FAKE_PHP_BROKEN=1 なら、上書き（rsync）を打つ前の php は全部 255 で落ちる（前の回の写しかけで artisan が動かない形）。
# artisan migrate:status --pending=<値> には、FAKE_STATUS_SEQ（none・pending・cache・fail を空白で区切る）を呼ばれた順に返す
# （none は「No pending migrations」で 0・pending と cache は残りの名前を出して <値>・fail は 1。使い切ったら最後の値）。
# artisan migrate --force には、FAKE_MIGRATE_RCS の終了コードを呼ばれた順に返す（既定は 0）。
#
# 実行: bash tests/deploy/test-deploy.sh

set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
DEPLOY="$ROOT/scripts/deploy/deploy.sh"
BUILD="$ROOT/scripts/deploy/build.sh"

TMP=$(mktemp -d)
[ -d "$TMP" ] || { echo "ABORT: mktemp -d がフォルダを返しませんでした（$TMP）" >&2; exit 1; }
trap 'rm -rf "$TMP"' EXIT

FAKE="$TMP/bin"
mkdir -p "$FAKE"
export SSH_LOG="$TMP/ssh.log" SSH_ARGS_LOG="$TMP/ssh-args.log" DOCKER_LOG="$TMP/docker.log"
export FAIL_COUNT="$TMP/fail-count" IDLE_COUNT="$TMP/idle-count" SLEEP_LOG="$TMP/sleep.log"
export STATUS_COUNT="$TMP/status-count" MIGRATE_COUNT="$TMP/migrate-count"

cat >"$FAKE/ssh" <<'EOF'
#!/usr/bin/env bash
cmd="${*: -1}"
printf '%s\n' "$cmd" >>"$SSH_LOG"
printf '%s\n' "$*" >>"$SSH_ARGS_LOG"
drain() { case "$cmd" in *"tar -xzf -"*) cat >/dev/null ;; esac; }
if [ -n "${FAKE_SSH_FAIL:-}" ] && [[ "$cmd" == *"$FAKE_SSH_FAIL"* ]]; then
    n=$(($(cat "$FAIL_COUNT" 2>/dev/null || echo 0) + 1))
    echo "$n" >"$FAIL_COUNT"
    if [ -n "${FAKE_SSH_FAIL_NTHS:-}" ]; then
        [[ " $FAKE_SSH_FAIL_NTHS " != *" $n "* ]] || { drain; exit "${FAKE_SSH_RC:-1}"; }
    elif [ "${FAKE_SSH_FAIL_ONCE:-0}" = 1 ]; then
        [ "$n" -ne "${FAKE_SSH_FAIL_NTH:-1}" ] || { drain; exit "${FAKE_SSH_RC:-1}"; }
    elif [ "$n" -ge "${FAKE_SSH_FAIL_NTH:-1}" ]; then
        drain
        exit "${FAKE_SSH_RC:-1}"
    fi
fi
if [ -n "${FAKE_SSH_EXEC:-}" ]; then
    IFS='|' read -ra pats <<<"$FAKE_SSH_EXEC"
    for p in "${pats[@]}"; do
        if [[ "$cmd" == *"$p"* ]]; then
            bash -c "$cmd"
            exit
        fi
    done
fi
drain
if [[ "$cmd" == *"test -f "*"storage/framework/down'" ]] && [ "${FAKE_SSH_DOWN:-0}" != 1 ]; then
    exit 1
fi
if [[ "$cmd" == *"test -f "*"storage/framework/deploying'" ]] && [ "${FAKE_SSH_DEPLOYING:-0}" != 1 ]; then
    exit 1
fi
exit 0
EOF

cat >"$FAKE/curl" <<'EOF'
#!/usr/bin/env bash
out=""
while [ "$#" -gt 0 ]; do
    if [ "$1" = "-o" ]; then out="$2"; shift; fi
    shift
done
printf '%s' "${FAKE_CURL_BODY:-}" >"$out"
printf '%s' "${FAKE_CURL_CODE:-200}"
EOF

cat >"$FAKE/sleep" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$SLEEP_LOG"
[ -z "${FAKE_SLEEP_MKDIR:-}" ] || mkdir -p "$FAKE_SLEEP_MKDIR"
[ -z "${FAKE_SLEEP_CHMOD:-}" ] || chmod 755 "$FAKE_SLEEP_CHMOD"
if [ -n "${FAKE_SLEEP_RUN:-}" ] && [ "$(wc -l <"$SLEEP_LOG")" -eq "${FAKE_SLEEP_NTH:-1}" ]; then
    SLEEP_PARENT="$PPID" bash -c "$FAKE_SLEEP_RUN"
fi
EOF

cat >"$FAKE/php" <<'EOF'
#!/usr/bin/env bash
if [ "${FAKE_PHP_BROKEN:-0}" = 1 ] && ! grep -qF "rsync -a" "$SSH_LOG"; then
    echo "PHP Fatal error: 写しかけの vendor" >&2
    exit 255
fi
case "$*" in
    "artisan list --raw")
        [ "${FAKE_LIST_RC:-0}" -eq 0 ] || exit "$FAKE_LIST_RC"
        printf '%b\n' "${FAKE_ARTISAN_LIST-hirutasu:cache-prune             期限の切れた cache の行を消す\nhirutasu:deploy-idle             動いているタスクが無いかを返す\nqueue:work                       Start processing jobs}"
        ;;
    "artisan hirutasu:deploy-idle")
        n=$(($(cat "$IDLE_COUNT" 2>/dev/null || echo 0) + 1))
        echo "$n" >"$IDLE_COUNT"
        read -ra rcs <<<"${FAKE_IDLE_RCS:-0}"
        i=$((n <= ${#rcs[@]} ? n - 1 : ${#rcs[@]} - 1))
        exit "${rcs[$i]}"
        ;;
    "artisan migrate:status --pending="*)
        n=$(($(cat "$STATUS_COUNT" 2>/dev/null || echo 0) + 1))
        echo "$n" >"$STATUS_COUNT"
        read -ra sts <<<"${FAKE_STATUS_SEQ:-fail}"
        i=$((n <= ${#sts[@]} ? n - 1 : ${#sts[@]} - 1))
        all="$*"
        code="${all#*--pending=}"
        case "${sts[$i]}" in
            none) echo "   INFO  No pending migrations." ;;
            pending) echo "  2026_12_08_000001_add_x_to_y_table .......... Pending" && exit "${code%% *}" ;;
            cache) echo "  0001_01_01_000001_create_cache_table .......... Pending" && exit "${code%% *}" ;;
            *) echo "   ERROR  Migration table not found." && exit 1 ;;
        esac
        ;;
    "artisan migrate --force"*)
        n=$(($(cat "$MIGRATE_COUNT" 2>/dev/null || echo 0) + 1))
        echo "$n" >"$MIGRATE_COUNT"
        read -ra rcs <<<"${FAKE_MIGRATE_RCS:-0}"
        i=$((n <= ${#rcs[@]} ? n - 1 : ${#rcs[@]} - 1))
        exit "${rcs[$i]}"
        ;;
esac
exit 0
EOF

# docker compose run の -v <一時フォルダ>:/build に、composer install の代わりに vendor/autoload.php を置く
cat >"$FAKE/docker" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$DOCKER_LOG"
[ "$2" = "run" ] || exit 0
while [ "$#" -gt 0 ]; do
    if [ "$1" = "-v" ]; then src="${2%:/build}"; fi
    shift
done
mkdir -p "$src/vendor"
echo '<?php' >"$src/vendor/autoload.php"
EOF
chmod +x "$FAKE"/*
export PATH="$FAKE:$PATH"

pass=0
fail=0
ok() { pass=$((pass + 1)); }
ng() {
    fail=$((fail + 1))
    printf 'FAIL  %s\n' "$1"
    [ -z "${2:-}" ] || printf '%s\n' "$2" | head -20 | sed 's/^/      /'
}

REV="0123456789ab"
# 一時フォルダ（サーバーのホームの下・$HOME はサーバーで展開する）
REL="\"\${HOME:?}\"/.hirutasu-release-$REV"
ART="$TMP/art.tar.gz"
mkdir -p "$TMP/art"
printf '%s\n' "$REV" >"$TMP/art/REVISION"
printf '{\n    "name": "hirutasu/hirutasu"\n}\n' >"$TMP/art/composer.json"
# 送った一時フォルダの確かめ（新しい SSH で、一時フォルダに入って REVISION と composer.json を見る）の型
REL_CHECK="cd $REL 2>/dev/null &&"
tar -C "$TMP/art" -czf "$ART" .

set_env() {
    export DEPLOY_SSH_HOST=ssh.example.test
    export DEPLOY_SSH_PORT=2222
    export DEPLOY_SSH_USER=deploy-user
    export DEPLOY_APP_DIR=/home/u/web/hirutasu
    export DEPLOY_PHP=/usr/local/php/8.5/bin/php
    export APP_URL=https://hirutasu.example.test
    unset DEPLOY_SSH_KEY_FILE DEPLOY_KNOWN_HOSTS_FILE FAKE_SSH_FAIL FAKE_SSH_RC FAKE_SSH_FAIL_NTH FAKE_SSH_FAIL_ONCE FAKE_SSH_FAIL_NTHS FAKE_SSH_DOWN FAKE_SSH_DEPLOYING FAKE_SSH_EXEC FAKE_ARTISAN_LIST FAKE_LIST_RC FAKE_IDLE_RCS FAKE_STATUS_SEQ FAKE_MIGRATE_RCS FAKE_PHP_BROKEN FAKE_CURL_BODY FAKE_CURL_CODE FAKE_SLEEP_MKDIR FAKE_SLEEP_CHMOD FAKE_SLEEP_RUN FAKE_SLEEP_NTH DEPLOY_MAINTENANCE_FILE
}

# run_deploy <引数…>: 出力を $OUT、終了コードを $RC に入れる。ssh の記録は毎回空にする
run_deploy() {
    : >"$SSH_LOG"
    : >"$SSH_ARGS_LOG"
    : >"$SLEEP_LOG"
    rm -f "$FAIL_COUNT" "$IDLE_COUNT" "$STATUS_COUNT" "$MIGRATE_COUNT"
    OUT="$(bash "$DEPLOY" "$@" 2>&1)"
    RC=$?
}

# line_of <固定の文字列>: 出力の中で最初に出る行の番号（無ければ 0）
line_of() {
    local n
    n="$(printf '%s\n' "$OUT" | grep -nF -- "$1" | head -n 1 | cut -d: -f1)"
    echo "${n:-0}"
}

# line_after <行> <固定の文字列>: <行> より後で最初に出る行の番号（無ければ 0）
line_after() {
    local n
    n="$(printf '%s\n' "$OUT" | tail -n +"$(($1 + 1))" | grep -nF -- "$2" | head -n 1 | cut -d: -f1)"
    if [ -n "$n" ]; then echo $(($1 + n)); else echo 0; fi
}

# ── 宛先の env が 1 つでも無ければ、SSH を打つ前に非 0 ─────────────────
for name in DEPLOY_SSH_HOST DEPLOY_SSH_PORT DEPLOY_SSH_USER DEPLOY_APP_DIR DEPLOY_PHP APP_URL; do
    set_env
    unset "$name"
    run_deploy "$ART"
    if [ "$RC" -ne 0 ] && [ ! -s "$SSH_LOG" ] && grep -qF "$name" <<<"$OUT"; then ok; else ng "$name が無いのに止まらない・SSH を打った（rc=$RC）" "$OUT"; fi
    set_env
    export "$name="
    run_deploy "$ART"
    if [ "$RC" -ne 0 ] && [ ! -s "$SSH_LOG" ]; then ok; else ng "$name が空なのに止まらない（rc=$RC）"; fi
done

# ── 形の違う値も SSH を打つ前に止める ───────────────────────────────
bad() {
    set_env
    export "$1=$2"
    run_deploy "$ART"
    if [ "$RC" -ne 0 ] && [ ! -s "$SSH_LOG" ]; then ok; else ng "$1=$2 で止まらない（rc=$RC）" "$OUT"; fi
}
bad DEPLOY_SSH_HOST '-oProxyCommand=x'
bad DEPLOY_SSH_HOST "a'b"
bad DEPLOY_SSH_PORT 'abc'
bad DEPLOY_SSH_USER '-l'
bad DEPLOY_APP_DIR '/'
# ~ はサーバーで展開されない（' で囲むため）
# shellcheck disable=SC2088
bad DEPLOY_APP_DIR '~/web/hirutasu'
bad DEPLOY_APP_DIR '/home/u/web/../x'
bad DEPLOY_APP_DIR "/home/u/web/hiru'tasu"
bad DEPLOY_PHP 'php'
bad APP_URL 'http://hirutasu.example.test'

# ── 成果物が無い・REVISION が無い ───────────────────────────────────
set_env
run_deploy "$TMP/nothing.tar.gz"
if [ "$RC" -ne 0 ] && [ ! -s "$SSH_LOG" ]; then ok; else ng "成果物が無いのに止まらない"; fi
mkdir -p "$TMP/norev" && echo x >"$TMP/norev/artisan" && tar -C "$TMP/norev" -czf "$TMP/norev.tar.gz" .
run_deploy "$TMP/norev.tar.gz"
if [ "$RC" -ne 0 ] && [ ! -s "$SSH_LOG" ]; then ok; else ng "REVISION の無い成果物で止まらない"; fi
run_deploy
if [ "$RC" -ne 0 ]; then ok; else ng "成果物を渡さないのに止まらない"; fi

# ── --dry-run: SSH を打たず、手順の順に出す ─────────────────────────
set_env
run_deploy --dry-run "$ART"
if [ "$RC" -eq 0 ]; then ok; else ng "--dry-run が落ちた（rc=$RC）" "$OUT"; fi
if [ ! -s "$SSH_LOG" ]; then ok; else ng "--dry-run なのに ssh を呼んだ"; fi
if grep -qF "初めて置くときは、上書きの後に down します" <<<"$OUT"; then ok; else ng "--dry-run に初めて置くときの注記が無い" "$OUT"; fi

steps=(
    "\"hirutasu/hirutasu\"' 'composer.json'"
    "tar -xzf - -C $REL"
    "$REL_CHECK"
    "artisan down"
    "rm -f '/home/u/web/hirutasu'/bootstrap/cache/config.php"
    "artisan config:cache"
    "artisan queue:restart"
    "artisan list --raw"
    "artisan hirutasu:deploy-idle"
    "$REL_CHECK"
    ">'storage/framework/deploying'"
    "rsync -a --delete"
    "rm -f '/home/u/web/hirutasu'/bootstrap/cache/*.php"
    "artisan config:cache"
    "artisan migrate:status --pending=87 --no-ansi"
    "artisan migrate --force --isolated=88"
    "artisan route:cache"
    "artisan view:cache"
    "artisan up"
    "rm -f 'storage/framework/deploying'"
    "curl> https://hirutasu.example.test/health"
)
prev=0
prev_step="(初め)"
for s in "${steps[@]}"; do
    n="$(line_after "$prev" "$s")"
    if [ "$n" -gt "$prev" ]; then ok; else ng "順が違う: 「$s」（行 $n）が「$prev_step」（行 $prev）の後に無い" "$OUT"; fi
    prev="$n"
    prev_step="$s"
done

# artisan は PHP 8.5 の絶対パスで、アプリのフォルダで呼ぶ
# 入れなかったときの枝（|| exit 86）が間に入るので、フォルダへの cd と、8.5 の php で呼ぶことを別々に見る
bad_artisan="$(printf '%s\n' "$OUT" | grep -F 'artisan ' | grep '^ssh>' | grep -vF "'/usr/local/php/8.5/bin/php' artisan " || true)"
bad_artisan+="$(printf '%s\n' "$OUT" | grep -F 'artisan ' | grep '^ssh>' | grep -vF "cd '/home/u/web/hirutasu' " || true)"
if [ -z "$bad_artisan" ]; then ok; else ng "artisan を 8.5 の絶対パスで呼んでいない行がある" "$bad_artisan"; fi

# down に --render を付けない。オプションはコマンド名の後ろ（artisan の直後は - で始めない）
if ! grep -qF -- '--render' <<<"$OUT"; then ok; else ng "down に --render が付いている"; fi
if ! grep -qE "artisan +-" <<<"$OUT"; then ok; else ng "artisan の直後にオプションがある"; fi
if grep -qE "artisan down$" <<<"$OUT"; then ok; else ng "down の行の形が違う" "$OUT"; fi

# 上書きの rsync は .env と storage/ を除き、--delete でも消さない
rsync_line="$(printf '%s\n' "$OUT" | grep -F 'rsync ')"
for want in "--delete" "--exclude=/.uploaded" "--exclude=/.env" "--filter='protect /.env'" "--exclude=/storage/" "--filter='protect /storage/'" "$REL/ '/home/u/web/hirutasu/'"; do
    if grep -qF -- "$want" <<<"$rsync_line"; then ok; else ng "rsync に $want が無い" "$rsync_line"; fi
done

# artisan（待ちの artisan list も）は、アプリのフォルダに入れなければ（cd が落ちたら）1 本の SSH の中で 10 秒あけて 3 回まで入り直す。
# up だけは、手元の繰り返しでやり直す（1 回ごとの cd は入り直さない）
no_retry="$(printf '%s\n' "$OUT" | grep -F "' artisan " | grep '^ssh>' | grep -vF "artisan up" | grep -vF "while :; do if cd '/home/u/web/hirutasu' 2>/dev/null; then entered=1; break; fi; [ \"\$tries\" -lt 3 ] || break;")"
if [ -z "$no_retry" ] && grep -qF "sleep 10; done;" <<<"$OUT"; then ok; else ng "artisan の前にアプリのフォルダに入り直していない行がある" "$no_retry"; fi
if [ "$(printf '%s\n' "$OUT" | grep -F "artisan up")" = "ssh> cd '/home/u/web/hirutasu' && '/usr/local/php/8.5/bin/php' artisan up" ]; then ok; else ng "up の行の形が違う" "$OUT"; fi

# 待ちは ps を使わない（ロリポップの SSH には ps も pgrep も /proc も無い）
if ! grep -qE '(^|[^a-z])(ps|pgrep)( |$)|/proc' <<<"$OUT"; then ok; else ng "待ちに ps・pgrep・/proc を使っている" "$OUT"; fi

# ── 偽物の ssh で本当に流す: うまくいくとき ─────────────────────────
set_env
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":false}"
run_deploy "$ART"
if [ "$RC" -eq 0 ]; then ok; else ng "うまくいくはずが落ちた（rc=$RC）" "$OUT"; fi
if [ "$(tail -n 1 "$SSH_LOG")" = "rm -rf $REL" ]; then ok; else ng "最後に一時フォルダを消していない" "$(cat "$SSH_LOG")"; fi
args="$(head -n 1 "$SSH_ARGS_LOG")"
for want in "-p 2222" "BatchMode=yes" "StrictHostKeyChecking=yes" "deploy-user@ssh.example.test"; do
    if grep -qF -- "$want" <<<"$args"; then ok; else ng "ssh の引数に $want が無い" "$args"; fi
done

# 一時フォルダはサーバーのホームの下（公開の根 ~/web の下でもアプリの横でもない）
rel_lines="$(grep -F "hirutasu-release" "$SSH_LOG")"
if [ -n "$rel_lines" ] && ! grep -F "hirutasu-release" "$SSH_LOG" | grep -vqF "$REL" && ! grep -qF "web/hirutasu-release" "$SSH_LOG"; then ok; else ng "一時フォルダがホームの下でない" "$rel_lines"; fi
if [ "$(HOME=/home/u bash -c "printf '%s' $REL")" = "/home/u/.hirutasu-release-$REV" ] && ! HOME="" bash -c "printf '%s' $REL" >/dev/null 2>&1; then ok; else ng "一時フォルダの形がホームの下に開かない・HOME が空でも止まらない"; fi

# 印を上書きの直前に書き、up の後に消す
log="$(cat "$SSH_LOG")"
OUT="$log"
n_mark="$(line_of ">'storage/framework/deploying'")"
n_rsync="$(line_of "rsync -a")"
n_up="$(line_of "artisan up")"
n_unmark="$(line_of "rm -f 'storage/framework/deploying'")"
if [ "$n_mark" -gt 0 ] && [ "$n_rsync" -eq $((n_mark + 1)) ] && [ "$n_unmark" -gt "$n_up" ] && [ "$n_up" -gt "$n_rsync" ]; then ok; else ng "印を上書きの直前に書いていない・up の後に消していない" "$log"; fi

# 鍵と known_hosts のファイルを渡したとき（鍵の中身は出力に出さない・パスだけを渡す）
echo SECRET-KEY-BODY >"$TMP/key"
touch "$TMP/known"
export DEPLOY_SSH_KEY_FILE="$TMP/key" DEPLOY_KNOWN_HOSTS_FILE="$TMP/known"
run_deploy "$ART"
args="$(head -n 1 "$SSH_ARGS_LOG")"
if [ "$RC" -eq 0 ] && grep -qF -- "-i $TMP/key" <<<"$args" && grep -qF -- "UserKnownHostsFile=$TMP/known" <<<"$args" && ! grep -qF SECRET-KEY-BODY <<<"$OUT"; then ok; else ng "鍵と known_hosts のファイルを使っていない・鍵の中身が出力に出た" "$args"; fi
export DEPLOY_SSH_KEY_FILE="$TMP/no-such-key"
run_deploy "$ART"
if [ "$RC" -ne 0 ] && [ ! -s "$SSH_LOG" ]; then ok; else ng "無い鍵のファイルで止まらない"; fi

# ── /health ─────────────────────────────────────────────────────────
set_env
export FAKE_CURL_BODY='{"status":"ok","revision":"ffffffffffff","launched":true}'
run_deploy "$ART"
if [ "$RC" -ne 0 ] && grep -qF "ffffffffffff" <<<"$OUT"; then ok; else ng "/health の版が違うのに 0 で抜けた（rc=$RC）" "$OUT"; fi
if [ "$(tail -n 1 "$SSH_LOG")" = "rm -rf $REL" ]; then ok; else ng "/health が違うとき、up の後に余計な ssh を打った" "$(cat "$SSH_LOG")"; fi

set_env
export FAKE_CURL_CODE=503 FAKE_CURL_BODY="{\"status\":\"stale\",\"revision\":\"$REV\",\"launched\":true}"
run_deploy "$ART"
if [ "$RC" -eq 0 ]; then ok; else ng "503 でも版が合えば 0 のはず（rc=$RC）" "$OUT"; fi

set_env
export FAKE_CURL_CODE=404 FAKE_CURL_BODY='Not Found'
run_deploy "$ART"
if [ "$RC" -eq 0 ] && grep -qF "404" <<<"$OUT"; then ok; else ng "/health が 404 なら警告だけのはず（rc=$RC）" "$OUT"; fi

# ── 落ちたとき ──────────────────────────────────────────────────────
# fail_at <落とすコマンド> [終了コード] [1 なら前から down] [N 回目から落とす] : 落として、記録を $SSH_LOG に残す
fail_at() {
    set_env
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    export FAKE_SSH_FAIL="$1" FAKE_SSH_RC="${2:-1}" FAKE_SSH_DOWN="${3:-0}" FAKE_SSH_FAIL_NTH="${4:-1}"
    run_deploy "$ART"
}
did_up() { grep -qE "artisan up$" "$SSH_LOG"; }
release_rm="rm -rf $REL"
# 落ちたときも、一時フォルダを最後に消す
release_removed() { [ "$(tail -n 1 "$SSH_LOG")" = "$release_rm" ]; }

# 開けた後の一時フォルダの片付けだけが落ちた（SSH を切られて 255）: 10 秒あけて 3 回つなぎ直して流し直し、
# それでも落ちたら警告を出し、/health を確かめて 0 で終える
# （成果物を送るときの rm -rf が 1 回目に当たるので、2 回目から落とす）
# Actions の中の形（::warning::）も見る。CI では元から true なので、終わったら元の値に戻す
saved_gha="${GITHUB_ACTIONS-unset}"
export GITHUB_ACTIONS=true
fail_at "$release_rm" 255 0 2
if [ "$saved_gha" = unset ]; then unset GITHUB_ACTIONS; else export GITHUB_ACTIONS="$saved_gha"; fi
if [ "$RC" -eq 0 ] && did_up && grep -qF "一時フォルダ" <<<"$OUT" && grep -qF "を消せませんでした（終了コード 255）。本番は開いて新しい版です" <<<"$OUT" \
    && grep -qF "デプロイが終わりました" <<<"$OUT" && ! grep -qF "デプロイは失敗しました" <<<"$OUT" \
    && grep -qF "::warning title=一時フォルダが残っているかもしれません::" <<<"$OUT" && grep -qF "/health" <<<"$OUT" \
    && [ "$(grep -cxF "$release_rm" "$SSH_LOG")" -eq 4 ] && [ "$(grep -cF "SSH を切られました（終了コード 255）。10 秒あけてつなぎ直します" <<<"$OUT")" -eq 3 ] \
    && grep -qF "（3 / 3 回目）" <<<"$OUT" && [ "$(grep -cxF 10 "$SLEEP_LOG")" -eq 3 ]; then ok; else ng "開けた後の片付けだけが落ちたのに、デプロイを失敗にした・3 回流し直していない・それより多く消そうとした（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi

# migrate が落ちたら up しない
fail_at "artisan migrate --force"
if [ "$RC" -ne 0 ] && ! did_up && grep -qF "migrate:status" <<<"$OUT" && grep -qF "migrate:rollback" <<<"$OUT"; then ok; else ng "migrate が落ちたのに up した・手順を出していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# フォルダに入れなかった（86）のではない失敗では、つなぎ直さない（migrate は 1 回だけ打つ）
if ! grep -qF "SSH をつなぎ直して" <<<"$OUT" && [ "$(grep -cF "artisan migrate --force" "$SSH_LOG")" -eq 1 ]; then ok; else ng "migrate そのものが落ちたのに、つなぎ直して打ち直した" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
if release_removed; then ok; else ng "migrate が落ちたとき、一時フォルダを消していない" "$(cat "$SSH_LOG")"; fi

# 待ちきれなければ、上書きせずに up して非 0
fail_at "artisan hirutasu:deploy-idle"
if [ "$RC" -ne 0 ] && did_up && ! grep -qF "rsync" "$SSH_LOG" && grep -qF "180 秒待っても" <<<"$OUT"; then ok; else ng "待ちきれないとき、上書きせずに up していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# コマンドがあるかを確かめる SSH が通らなければ、上書きせずに up して非 0
fail_at "artisan list --raw" 255
if [ "$RC" -ne 0 ] && did_up && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "artisan hirutasu:deploy-idle" "$SSH_LOG" && ! grep -qxF 120 "$SLEEP_LOG"; then ok; else ng "コマンドがあるかを確かめられないのに先へ進んだ（rc=$RC）" "$OUT"; fi

# 上書きの前の段で落ちたら up して非 0。一時フォルダも消す
for step in "bootstrap/cache/config.php" "artisan config:cache" "artisan queue:restart" ">'storage/framework/deploying'"; do
    fail_at "$step"
    if [ "$RC" -ne 0 ] && did_up && ! grep -qF "rsync" "$SSH_LOG"; then ok; else ng "上書きの前の「$step」で落ちたのに up していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
    if release_removed; then ok; else ng "「$step」で落ちたとき、一時フォルダを消していない" "$(cat "$SSH_LOG")"; fi
done

# 上書きを始めた後の段で落ちたら up しない。見る物と、直してから up することを出す。一時フォルダは消す
# config:cache は上書きの前にも 1 回あるので、2 回目（上書きの後）で落とす
for spec in "rsync -a:1" "bootstrap/cache/*.php:1" "artisan config:cache:2" "artisan route:cache:1" "artisan view:cache:1"; do
    step="${spec%:*}"
    fail_at "$step" 1 0 "${spec##*:}"
    if [ "$RC" -ne 0 ] && grep -qF "rsync -a" "$SSH_LOG" && ! did_up && grep -qF "上書きを始めた後で落ちました" <<<"$OUT" && grep -qF "storage/logs/" <<<"$OUT" && grep -qF "migrate:status" <<<"$OUT" && grep -qF "artisan up を打つ" <<<"$OUT"; then ok; else ng "上書きの後の「$step」で落ちて up した・手順を出していない（rc=$RC）" "$OUT"; fi
    if release_removed; then ok; else ng "「$step」で落ちたとき、一時フォルダを消していない" "$(cat "$SSH_LOG")"; fi
done

# 送る段で落ちても、一時フォルダを消す
fail_at "tar -xzf -"
if release_removed; then ok; else ng "送る段で落ちたとき、一時フォルダを消していない" "$(cat "$SSH_LOG")"; fi

# ── 待ちの中身を本当に流す（偽物の php）──────────────────────────────
# idle_runs: 偽物の php が hirutasu:deploy-idle を呼ばれた回数
idle_runs() { cat "$IDLE_COUNT" 2>/dev/null || echo 0; }
# interval_sleeps: 待ちの間隔（5 秒）で寝た回数
interval_sleeps() { grep -cxF 5 "$SLEEP_LOG"; }
# wait_with <説明> <期待: ok / busy / unknown / broken / fallback / nolist> : 待ちの ssh だけ、偽物の php で手元の bash で流す
wait_with() {
    local what="$1" want="$2"
    mkdir -p "$TMP/srv/app"
    DEPLOY_APP_DIR="$TMP/srv/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="artisan list --raw|artisan hirutasu:deploy-idle" run_deploy "$ART"
    local stopped=0
    if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && did_up && ! grep -qxF 120 "$SLEEP_LOG"; then stopped=1; fi
    case "$want" in
        ok)
            if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG" && ! grep -qxF 120 "$SLEEP_LOG"; then ok; else ng "$what: 止まっているのに先へ進まない（rc=$RC）" "$OUT"; fi
            ;;
        busy)
            if [ "$stopped" -eq 1 ] && grep -qF "180 秒待っても" <<<"$OUT"; then ok; else ng "$what: 待ちきれないのに上書きした・up していない（rc=$RC）" "$OUT"; fi
            ;;
        unknown)
            if [ "$stopped" -eq 1 ] && grep -qF "動いているタスクを確かめられない" <<<"$OUT"; then ok; else ng "$what: 2 なのに上書きした・up していない（rc=$RC）" "$OUT"; fi
            ;;
        broken)
            if [ "$stopped" -eq 1 ] && grep -qF "待ちの確かめが落ちました" <<<"$OUT"; then ok; else ng "$what: 確かめが落ちたのに上書きした・up していない（rc=$RC）" "$OUT"; fi
            ;;
        fallback)
            if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG" && grep -qxF 120 "$SLEEP_LOG" && [ "$(idle_runs)" -eq 0 ] \
                && grep -qF "hirutasu:deploy-idle がまだありません" <<<"$OUT" && grep -qF -- "--max-time=50" <<<"$OUT"; then ok; else ng "$what: 120 秒待って理由を出してから進んでいない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
            ;;
        nolist)
            if [ "$stopped" -eq 1 ] && [ "$(idle_runs)" -eq 0 ] && grep -qF "あるかを確かめられませんでした" <<<"$OUT"; then ok; else ng "$what: コマンドがあるかを確かめられないのに先へ進んだ（rc=$RC）" "$OUT"; fi
            ;;
    esac
}
set_env
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
wait_with "動いているタスクが無い" ok
if [ "$(idle_runs)" -eq 1 ] && [ "$(interval_sleeps)" -eq 0 ]; then ok; else ng "止まっているのに待った（呼んだ回数 $(idle_runs)・寝た回数 $(interval_sleeps)）"; fi
# 1 の間は待ち、0 になったら進む
FAKE_IDLE_RCS="1 1 0" wait_with "2 回動いていて、3 回目に止まる" ok
if [ "$(idle_runs)" -eq 3 ] && [ "$(interval_sleeps)" -eq 2 ]; then ok; else ng "1 の間に 5 秒ずつ待っていない（呼んだ回数 $(idle_runs)・寝た回数 $(interval_sleeps)）"; fi
# 1 が続けば 180 秒で中止（0・5・…・180 秒の 37 回見る）
FAKE_IDLE_RCS="1" wait_with "動き続ける" busy
if [ "$(idle_runs)" -eq 37 ] && [ "$(interval_sleeps)" -eq 36 ]; then ok; else ng "待ちの上限が 180 秒でない（呼んだ回数 $(idle_runs)・寝た回数 $(interval_sleeps)）"; fi
FAKE_IDLE_RCS="2" wait_with "確かめられない（2）" unknown
FAKE_IDLE_RCS="1 1 2" wait_with "待ちの途中で確かめられなくなる（2）" unknown
if [ "$(idle_runs)" -eq 3 ]; then ok; else ng "待ちの途中の 2 で止まっていない（呼んだ回数 $(idle_runs)）"; fi
FAKE_IDLE_RCS="255" wait_with "artisan が落ちる（255）" broken
# artisan そのものの 255（PHP の Fatal error）は、SSH を切られたのと取り違えて流し直さない（254 に替えて返す）
if [ "$(idle_runs)" -eq 1 ] && ! grep -qF "SSH を切られました" <<<"$OUT" && grep -qF "待ちの確かめが落ちました（終了コード 254）" <<<"$OUT"; then ok; else ng "artisan そのものの 255 を、SSH を切られたとして流し直した" "$OUT"; fi
# 今の版にコマンドがまだ無い（この直しの後の最初の 1 回）: 120 秒待って進む
FAKE_ARTISAN_LIST='hirutasu:cache-prune             x\nhirutasu:create-operator         y\nqueue:work                       z' wait_with "コマンドがまだ無い" fallback
FAKE_ARTISAN_LIST='hirutasu:deploy-idler            x\n hirutasu:deploy-idle            y' wait_with "似た名前だけがある" fallback
FAKE_ARTISAN_LIST='hirutasu:deploy-idle' FAKE_IDLE_RCS="0" wait_with "説明の無い行" ok
# artisan list が落ちたら、あるかを確かめられないので中止（120 秒の待ちに倒さない）
FAKE_LIST_RC=1 wait_with "artisan list が落ちる" nolist
FAKE_LIST_RC=255 wait_with "artisan list が 255 で落ちる" nolist
# artisan list そのものが 86 で落ちても、入れなかったのと取り違えてつなぎ直さない（3 にして 1 本で中止）
FAKE_LIST_RC=86 wait_with "artisan list が 86 で落ちる" nolist
if [ "$(grep -cF "artisan list --raw" "$SSH_LOG")" -eq 1 ] && ! grep -qF "SSH をつなぎ直して" <<<"$OUT"; then ok; else ng "artisan list そのものの 86 で、つなぎ直した" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# --dry-run では待たない（sleep を呼ばない）
run_deploy --dry-run "$ART"
if [ "$RC" -eq 0 ] && [ ! -s "$SLEEP_LOG" ]; then ok; else ng "--dry-run で寝た" "$(cat "$SLEEP_LOG")"; fi

# 流す前からメンテナンス（前の回の migrate が落ちた）なら、migrate の前の段で落ちても up しない
for step in "artisan config:cache" "artisan queue:restart" "artisan hirutasu:deploy-idle" "rsync -a"; do
    fail_at "$step" 1 1
    if [ "$RC" -ne 0 ] && ! grep -qF "artisan up" "$SSH_LOG" && grep -qF "migrate:status" <<<"$OUT"; then ok; else ng "前から down なのに「$step」で落ちて up した・手順を出していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
done
# 前から down でも、最後まで行けば up する
set_env
export FAKE_SSH_DOWN=1 FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
run_deploy "$ART"
if [ "$RC" -eq 0 ] && grep -qF "artisan up" "$SSH_LOG"; then ok; else ng "前から down のとき、うまくいっても up していない（rc=$RC）" "$OUT"; fi
# down かを確かめる SSH が通らなければ、down せずに止める
fail_at "storage/framework/down" 255
if [ "$RC" -ne 0 ] && ! grep -qF "artisan down" "$SSH_LOG"; then ok; else ng "down かを確かめられないのに先へ進んだ（rc=$RC）" "$(cat "$SSH_LOG")"; fi

# ── 上書きの途中の印 ───────────────────────────────────────────────
# 印はアプリのフォルダに入ってから相対パスで書き・消す
mark_rm="rm -f 'storage/framework/deploying'"
mark_write=">'storage/framework/deploying'"
# 印が無い回で上書きの前に落ちたら、印を書かずに up する
fail_at "artisan queue:restart"
if [ "$RC" -ne 0 ] && did_up && ! grep -qF "$mark_write" "$SSH_LOG"; then ok; else ng "印が無い回で上書きの前に落ちたのに、印を書いた・up していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# 印がある回は、上書きの前（送る・待ち・印を書く）で落ちても up しない。手順を出す。
# 印があって down のファイルが無い形（初めて置く途中で止まった次の回）もこれで見る
for step in "tar -xzf -" "artisan hirutasu:deploy-idle" "$mark_write"; do
    set_env
    export FAKE_SSH_DEPLOYING=1 FAKE_SSH_FAIL="$step"
    run_deploy "$ART"
    if [ "$RC" -ne 0 ] && ! did_up && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "$mark_rm" "$SSH_LOG" \
        && grep -qF "上書きの途中で止まっていました" <<<"$OUT" && grep -qF "migrate:status" <<<"$OUT" && release_removed; then ok; else ng "印があるのに「$step」で落ちて up した・印を消した・手順を出していない（rc=$RC）" "$OUT"; fi
done
# 印がある回は、上書きより前の artisan（down・config:cache・queue:restart）が落ちても警告だけにして、
# 待ちを確かめてから上書きへ進み、最後まで通す（初回の migrate が落ちた次の回は queue:restart が
# cache の表が無くて落ちる・写しかけで vendor が無いと down も落ちる）。上書きの後の同じコマンドは落とさない
for step in "artisan down" "artisan config:cache" "artisan queue:restart"; do
    set_env
    export FAKE_SSH_DEPLOYING=1 FAKE_SSH_FAIL="$step" FAKE_SSH_FAIL_ONCE=1
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
    log="$(cat "$SSH_LOG")"
    n_fail="$(grep -nF "$step" <<<"$log" | head -n 1 | cut -d: -f1)"
    n_wait="$(grep -nF "artisan hirutasu:deploy-idle" <<<"$log" | head -n 1 | cut -d: -f1)"
    n_rsync="$(grep -nF "rsync -a" <<<"$log" | head -n 1 | cut -d: -f1)"
    if [ "$RC" -eq 0 ] && [ -n "$n_fail" ] && [ -n "$n_wait" ] && [ -n "$n_rsync" ] && [ "$n_fail" -lt "$n_wait" ] && [ "$n_wait" -lt "$n_rsync" ] \
        && did_up && grep -qF "$mark_rm" <<<"$log" && grep -qF "警告だけにして上書きへ進みます" <<<"$OUT"; then ok; else ng "印があるのに「$step」で落ちて上書きまで届かない・最後まで通らない（rc=$RC）" "$OUT"; fi
done
# 上書きの前の down が落ちたら、上書きの後に down し直してから migrate する
set_env
export FAKE_SSH_DEPLOYING=1 FAKE_SSH_FAIL="artisan down" FAKE_SSH_FAIL_ONCE=1
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
run_deploy "$ART"
log="$(cat "$SSH_LOG")"
n_rsync="$(grep -nF "rsync -a" <<<"$log" | head -n 1 | cut -d: -f1)"
n_down2="$(grep -nE "artisan down$" <<<"$log" | sed -n 2p | cut -d: -f1)"
n_migrate="$(grep -nF "artisan migrate --force" <<<"$log" | head -n 1 | cut -d: -f1)"
if [ "$RC" -eq 0 ] && [ -n "$n_down2" ] && [ "$n_down2" -gt "$n_rsync" ] && [ "$n_migrate" -gt "$n_down2" ]; then ok; else ng "印がある回で down が落ちたとき、上書きの後に down し直していない（rc=$RC）" "$log"; fi
# 上書きの後の down し直しが落ちたら、up しない
set_env
export FAKE_SSH_DEPLOYING=1 FAKE_SSH_FAIL="artisan down"
run_deploy "$ART"
if [ "$RC" -ne 0 ] && grep -qF "rsync -a" "$SSH_LOG" && ! did_up && ! grep -qF "artisan migrate" "$SSH_LOG"; then ok; else ng "上書きの後の down が落ちたのに先へ進んだ・up した（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# 印がある回の待ち。待ちの ssh だけ、偽物の php で手元の bash で流す
# marker_wait <説明> <期待: fallback / busy / stop> [理由の文]
marker_wait() {
    local what="$1" want="$2" why="${3:-}"
    mkdir -p "$TMP/srv/app"
    export DEPLOY_APP_DIR="$TMP/srv/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_DEPLOYING=1
    export FAKE_SSH_EXEC="${FAKE_SSH_EXEC:-artisan list --raw|artisan hirutasu:deploy-idle}"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
    local log
    log="$(cat "$SSH_LOG")"
    case "$want" in
        fallback)
            # 120 秒待ってから上書きへ進み、最後まで通して up し、印を消す
            local n_list n_rsync
            n_list="$(grep -nF "artisan list --raw" <<<"$log" | head -n 1 | cut -d: -f1)"
            n_rsync="$(grep -nF "rsync -a" <<<"$log" | head -n 1 | cut -d: -f1)"
            if [ "$RC" -eq 0 ] && [ -n "$n_list" ] && [ -n "$n_rsync" ] && [ "$n_list" -lt "$n_rsync" ] && grep -qxF 120 "$SLEEP_LOG" \
                && did_up && grep -qF "$mark_rm" <<<"$log" && grep -qF "$why" <<<"$OUT" && grep -qF "前の回は上書きの前に待ちを済ませています" <<<"$OUT"; then ok; else ng "$what: 120 秒待って上書きまで届いていない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
            ;;
        busy)
            if [ "$RC" -ne 0 ] && ! grep -qF "rsync" <<<"$log" && ! did_up && grep -qF "180 秒待っても" <<<"$OUT" && ! grep -qxF 120 "$SLEEP_LOG"; then ok; else ng "$what: 動いているのに上書きした（rc=$RC）" "$OUT"; fi
            ;;
        stop)
            if [ "$RC" -ne 0 ] && ! grep -qF "rsync" <<<"$log" && ! did_up && ! grep -qxF 120 "$SLEEP_LOG" && grep -qF "$why" <<<"$OUT"; then ok; else ng "$what: 確かめられないのに上書きした（rc=$RC）" "$OUT"; fi
            ;;
    esac
}
# 印があって queue:restart が落ちても、待ちは確かめる（動いている間は上書きしない）
set_env
export FAKE_SSH_FAIL="artisan queue:restart" FAKE_IDLE_RCS=1
marker_wait "印あり・queue:restart が落ちて、タスクが動き続ける" busy
# 印があって artisan list が落ちた（artisan が動かない）ときは、中止せずに 120 秒待って上書きへ進む
set_env
export FAKE_LIST_RC=1
marker_wait "印あり・artisan list が落ちる" fallback "今の版の artisan が動きません"
if [ "$(idle_runs)" -eq 0 ]; then ok; else ng "印あり・artisan list が落ちたのに hirutasu:deploy-idle を呼んだ（$(idle_runs) 回）"; fi
# 印があって、上書きの前の artisan が全部落ちる（前の回の rsync が途中で止まり、vendor が混ざった形）。
# down・config:cache・queue:restart は警告だけ、待ちは 120 秒、上書きの後に down し直して最後まで通す
set_env
export FAKE_PHP_BROKEN=1 FAKE_SSH_EXEC="' artisan "
marker_wait "印あり・上書きの前の artisan が全部落ちる" fallback "今の版の artisan が動きません"
log="$(cat "$SSH_LOG")"
n_rsync="$(grep -nF "rsync -a" <<<"$log" | head -n 1 | cut -d: -f1)"
n_down2="$(grep -nE "artisan down$" <<<"$log" | sed -n 2p | cut -d: -f1)"
if [ -n "$n_down2" ] && [ -n "$n_rsync" ] && [ "$n_down2" -gt "$n_rsync" ] && [ "$(grep -cF "警告だけにして上書きへ進みます" <<<"$OUT")" -eq 3 ]; then ok; else ng "印あり・artisan が全部落ちるとき、警告だけにして上書きの後に down し直していない" "$OUT"; fi
# 印があって hirutasu:deploy-idle が 2（ロックの表が無い・DB に繋がらない）なら、120 秒待って上書きへ進む
set_env
export FAKE_SSH_FAIL="artisan queue:restart" FAKE_IDLE_RCS=2
marker_wait "印あり・hirutasu:deploy-idle が 2" fallback "hirutasu:deploy-idle が 2 を返した"
# 待ちの途中で 2 になっても同じ
set_env
export FAKE_IDLE_RCS="1 1 2"
marker_wait "印あり・待ちの途中で hirutasu:deploy-idle が 2" fallback "hirutasu:deploy-idle が 2 を返した"
if [ "$(idle_runs)" -eq 3 ] && [ "$(interval_sleeps)" -eq 2 ]; then ok; else ng "印あり・待ちの途中の 2 の前に 5 秒ずつ待っていない（呼んだ回数 $(idle_runs)・寝た回数 $(interval_sleeps)）"; fi
# 印があっても、SSH が通らない（255）・hirutasu:deploy-idle が落ちたときは中止する
set_env
export FAKE_SSH_FAIL="artisan list --raw" FAKE_SSH_RC=255
marker_wait "印あり・artisan list の SSH が通らない" stop "あるかを確かめられませんでした（終了コード 255）"
set_env
export FAKE_IDLE_RCS=255
marker_wait "印あり・hirutasu:deploy-idle が落ちる" stop "待ちの確かめが落ちました"
# 印が無い回は、down が落ちたら今まで通り上書きせずに止める
fail_at "artisan down"
if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "queue:restart" "$SSH_LOG"; then ok; else ng "印が無いのに down が落ちて先へ進んだ（rc=$RC）" "$(cat "$SSH_LOG")"; fi

# 印がある回で上書きの後に落ちても、up せず印を残す
set_env
export FAKE_SSH_DEPLOYING=1 FAKE_SSH_FAIL="artisan migrate --force"
run_deploy "$ART"
if [ "$RC" -ne 0 ] && ! did_up && ! grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "印がある回で migrate が落ちて up した・印を消した（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# 印があっても、上書きから最後まで通れば up して印を消す
set_env
export FAKE_SSH_DEPLOYING=1 FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
run_deploy "$ART"
log="$(cat "$SSH_LOG")"
if [ "$RC" -eq 0 ] && did_up && grep -qF "rsync -a" <<<"$log" && [ "$(grep -nF "$mark_rm" <<<"$log" | cut -d: -f1)" -gt "$(grep -nE "artisan up$" <<<"$log" | cut -d: -f1)" ]; then ok; else ng "印があるとき、最後まで通っても up しない・印を消さない（rc=$RC）" "$OUT"; fi
# 上書きの後で落ちたら、印は消さない
fail_at "rsync -a"
if [ "$RC" -ne 0 ] && grep -qF "$mark_write" "$SSH_LOG" && ! grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "上書きで落ちたのに印を消した・書いていない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# 印を消せなければ非 0（開けてはいる）
fail_at "$mark_rm"
if [ "$RC" -ne 0 ] && did_up && grep -qF "出し直して上書きから up まで通れば消えます" <<<"$OUT"; then ok; else ng "印を消せないのに 0 で抜けた（rc=$RC）" "$OUT"; fi
# 印かを確かめる SSH が通らなければ、送る前に止める
fail_at "storage/framework/deploying'" 255
if [ "$RC" -ne 0 ] && ! grep -qF "tar -xzf -" "$SSH_LOG" && ! grep -qF "' artisan " "$SSH_LOG"; then ok; else ng "印かを確かめられないのに先へ進んだ（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# down の前（送る段）で落ちたら、down も up もしない
fail_at "tar -xzf -"
if [ "$RC" -ne 0 ] && ! grep -qF "' artisan " "$SSH_LOG"; then ok; else ng "送る段で落ちたのに artisan を呼んだ（rc=$RC）" "$(cat "$SSH_LOG")"; fi

# SSH が通らない（255）なら、10 秒あけて 3 回つなぎ直して流し直し、それでも通らなければ初めて置くと取り違えずに止める
# （鍵や known_hosts が合わないときも 255 なので、長くは回さない）
fail_at "test -f '/home/u/web/hirutasu/artisan'" 255
if [ "$RC" -ne 0 ] && [ "$(wc -l <"$SSH_LOG")" -eq 4 ] && [ "$(grep -cxF 10 "$SLEEP_LOG")" -eq 3 ] && [ "$(wc -l <"$SLEEP_LOG")" -eq 3 ] \
    && grep -qF "SSH を切られました（終了コード 255）。10 秒あけてつなぎ直します（3 / 3 回目）" <<<"$OUT" \
    && grep -qF "!! SSH で入れませんでした（終了コード 255）" <<<"$OUT"; then ok; else ng "SSH が通らないのに先へ進んだ・3 回で止めていない（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# 1 回だけ切られたなら、つなぎ直して最後まで通す
fail_at "test -f '/home/u/web/hirutasu/artisan'" 255
export FAKE_SSH_FAIL_ONCE=1
run_deploy "$ART"
if [ "$RC" -eq 0 ] && [ "$(grep -cF "test -f '/home/u/web/hirutasu/artisan'" "$SSH_LOG")" -eq 2 ] && grep -qF "（1 / 3 回目）" <<<"$OUT" \
    && ! grep -qF "初めて置く" <<<"$OUT" && did_up; then ok; else ng "最初の SSH の確かめで 1 回切られたのに、最後まで通らない・初めて置くと取り違えた（rc=$RC）" "$OUT"; fi

# ── SSH を切られた（255）ときのつなぎ直し（2026-12-06 は数秒のコマンドの最中にロリポップの側から 6 回切られた）────
# drop_at <落とすコマンド> <once / always> [当たる N 回目] : そのコマンドの SSH を 255 で落とす（once は N 回目だけ）
drop_at() {
    set_env
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    export FAKE_SSH_FAIL="$1" FAKE_SSH_RC=255 FAKE_SSH_FAIL_NTH="${3:-1}"
    [ "$2" = always ] || export FAKE_SSH_FAIL_ONCE=1
    run_deploy "$ART"
}
dropped_lines() { grep -cF "SSH を切られました（終了コード 255）。10 秒あけてつなぎ直します" <<<"$OUT"; }
runs_of() { grep -cF -- "$1" "$SSH_LOG"; }
# 1 回だけ切られた: 10 秒あけてつなぎ直して流し直し、最後まで通す。印は上書きの直前に書き、up の後に消す
# <落とすコマンド>|<当たる N 回目>|<そのコマンドを打つ本数>|<10 秒で寝る回数>
# （config:cache は上書きの前と後の 2 回あるので 3 本）
for spec in "$mark_write|1|2|1" "artisan down|1|2|1" "artisan route:cache|1|2|1" "rsync -a|1|2|1" "$mark_rm|1|2|1" \
    "test -f 'storage/framework/down'|1|2|1" "test -f 'storage/framework/deploying'|1|2|1" "hirutasu/hirutasu|1|2|1" \
    "artisan config:cache|1|3|1" "artisan config:cache|2|3|1" "artisan queue:restart|1|2|1" "artisan list --raw|1|2|1" \
    "artisan hirutasu:deploy-idle|1|2|1" "artisan view:cache|1|2|1" "bootstrap/cache/config.php|1|2|1" "bootstrap/cache/*.php|1|2|1"; do
    IFS='|' read -r step nth runs tens <<<"$spec"
    drop_at "$step" once "$nth"
    log="$(cat "$SSH_LOG")"
    n_write="$(grep -nF "$mark_write" <<<"$log" | tail -n 1 | cut -d: -f1)"
    n_rsync="$(grep -nF "rsync -a" <<<"$log" | head -n 1 | cut -d: -f1)"
    n_up="$(grep -nE "artisan up$" <<<"$log" | tail -n 1 | cut -d: -f1)"
    n_unmark="$(grep -nF "$mark_rm" <<<"$log" | tail -n 1 | cut -d: -f1)"
    if [ "$RC" -eq 0 ] && [ "$(runs_of "$step")" -eq "$runs" ] && [ "$(dropped_lines)" -eq 1 ] && grep -qF "（1 / 3 回目）" <<<"$OUT" \
        && [ "$(grep -cxF 10 "$SLEEP_LOG")" -eq "$tens" ] && [ -n "$n_write" ] && [ -n "$n_rsync" ] && [ -n "$n_up" ] && [ -n "$n_unmark" ] \
        && [ "$n_write" -lt "$n_rsync" ] && [ "$n_rsync" -lt "$n_up" ] && [ "$n_up" -lt "$n_unmark" ] && [ "$(grep -cE "artisan up$" <<<"$log")" -eq 1 ] \
        && ! grep -qF "上書きを始めた後で落ちました" <<<"$OUT" && grep -qF "デプロイが終わりました" <<<"$OUT"; then ok; else ng "「$step」（$nth 回目）で 1 回切られたのに、つなぎ直して最後まで通らない・印や up の順が違う（rc=$RC）" "$OUT"$'\n'"$log"; fi
done
# 上書きの途中で 1 回切られた: 印は書き直さず（1 回だけ）、rsync を流し直して最後まで通す
drop_at "rsync -a" once
if [ "$(runs_of "$mark_write")" -eq 1 ] && [ "$(runs_of "rsync -a")" -eq 2 ]; then ok; else ng "rsync を流し直すときに印を書き直した" "$(cat "$SSH_LOG")"; fi
# 送りで 1 回切られた: 一時フォルダを作り直し、成果物を頭から送り直す（偽物の ssh が 1 回目に stdin を読み切るので、開き直さないと空になる）
set_env
rm -rf "$TMP/remote-home" && mkdir -p "$TMP/remote-home"
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
export FAKE_SSH_FAIL="tar -xzf -" FAKE_SSH_RC=255 FAKE_SSH_FAIL_ONCE=1 FAKE_SSH_EXEC="tar -xzf -"
HOME="$TMP/remote-home" run_deploy "$ART"
if [ "$RC" -eq 0 ] && [ "$(runs_of "tar -xzf -")" -eq 2 ] && [ "$(dropped_lines)" -eq 1 ] && did_up \
    && [ "$(cat "$TMP/remote-home/.hirutasu-release-$REV/REVISION" 2>/dev/null)" = "$REV" ]; then ok; else ng "送りで 1 回切られたのに、成果物を送り直して最後まで通らない（rc=$RC）" "$OUT"; fi
rm -rf "$TMP/remote-home"
# ずっと切られる: 3 回（30 秒）流し直してから、今まで通り落ちる。上書きの前なら up し、後なら up しない
# 印を書く（上書きの前）: up して、上書きしない
drop_at "$mark_write" always
if [ "$RC" -ne 0 ] && [ "$(runs_of "$mark_write")" -eq 4 ] && [ "$(dropped_lines)" -eq 3 ] && grep -qF "（3 / 3 回目）" <<<"$OUT" \
    && did_up && ! grep -qF "rsync" "$SSH_LOG" && grep -qF "を書けませんでした" <<<"$OUT" && release_removed; then ok; else ng "印を書く SSH がずっと切られるのに、3 回で止めていない・上書きした・up していない（rc=$RC）" "$OUT"; fi
# down（上書きの前・印が無い）: up して、上書きしない
drop_at "artisan down" always
if [ "$RC" -ne 0 ] && [ "$(runs_of "artisan down")" -eq 4 ] && [ "$(dropped_lines)" -eq 3 ] && did_up && ! grep -qF "rsync" "$SSH_LOG" \
    && grep -qF "上書きの前に落ちたので、メンテナンスを解きます" <<<"$OUT"; then ok; else ng "down の SSH がずっと切られるのに、3 回で止めていない・up していない（rc=$RC）" "$OUT"; fi
# 送り: artisan を呼ばず、一時フォルダを消して止まる
drop_at "tar -xzf -" always
if [ "$RC" -ne 0 ] && [ "$(runs_of "tar -xzf -")" -eq 4 ] && [ "$(dropped_lines)" -eq 3 ] && ! grep -qF "' artisan " "$SSH_LOG" && release_removed; then ok; else ng "送りの SSH がずっと切られるのに、3 回で止めていない・先へ進んだ（rc=$RC）" "$OUT"; fi
# rsync・route:cache（上書きの後）: up せず、印を残す
for step in "rsync -a" "artisan route:cache"; do
    drop_at "$step" always
    if [ "$RC" -ne 0 ] && [ "$(runs_of "$step")" -eq 4 ] && [ "$(dropped_lines)" -eq 3 ] && ! did_up && [ "$(runs_of "$mark_write")" -eq 1 ] \
        && ! grep -qF "$mark_rm" "$SSH_LOG" && grep -qF "上書きを始めた後で落ちました" <<<"$OUT" && release_removed; then ok; else ng "上書きの後の「$step」の SSH がずっと切られるのに、3 回で止めていない・up した・印を消した（rc=$RC）" "$OUT"; fi
done
# 印を消す（up の後）: 開けてはいるが、印を消せなかったとして 1 で抜ける
drop_at "$mark_rm" always
if [ "$RC" -eq 1 ] && [ "$(runs_of "$mark_rm")" -eq 4 ] && [ "$(dropped_lines)" -eq 3 ] && did_up && grep -qF "を消せませんでした" <<<"$OUT"; then ok; else ng "印を消す SSH がずっと切られるのに、3 回で止めていない・0 で抜けた（rc=$RC）" "$OUT"; fi
# 当てる物があるかを読めない回の migrate は、ロックを付けず、切られても流し直さない。1 回だけ打ち、up せずに落ちる
drop_at "artisan migrate --force" once
if [ "$RC" -ne 0 ] && [ "$(runs_of "artisan migrate --force")" -eq 1 ] && ! grep -qF -- "--isolated" "$SSH_LOG" && [ "$(dropped_lines)" -eq 0 ] && ! did_up \
    && grep -qF "流し直さずに止めます" <<<"$OUT" && grep -qF "migrate が落ちました" <<<"$OUT" && ! grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "読めない回の migrate の SSH が切られたのに、流し直した・up した（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi

# ── migrate の前に当てる物があるかを読み、最中に切られたら当たったかを確かめる（2026-12-08 は migrate の最中に切られて 503 のまま残った）──
# migrate_case <migrate:status の答え> [migrate の終了コード] [SSH を切る migrate の回目] : migrate の ssh を手元の bash で流す
migrate_case() {
    set_env
    mkdir -p "$TMP/srv/app"
    export DEPLOY_APP_DIR="$TMP/srv/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="artisan migrate"
    export FAKE_STATUS_SEQ="$1" FAKE_MIGRATE_RCS="${2:-0}"
    [ -z "${3:-}" ] || export FAKE_SSH_FAIL="artisan migrate --force" FAKE_SSH_RC=255 FAKE_SSH_FAIL_NTHS="$3"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
}
migrate_runs() { grep -cF "artisan migrate --force --isolated=88" "$SSH_LOG"; }
rechecks() { grep -cxF 30 "$SLEEP_LOG"; }
# 当てる物が無いと読めたら、migrate を打たずに最後まで通す
migrate_case none
if [ "$RC" -eq 0 ] && ! grep -qF "artisan migrate --force" "$SSH_LOG" && grep -qF "migrate を飛ばします" <<<"$OUT" && did_up; then ok; else ng "当てる migration が無いのに migrate を打った・最後まで通らない（rc=$RC）" "$OUT"; fi
# 最中に切られた → 当たっていた: 流し直さずに進み、up する
migrate_case "pending none" 0 1
if [ "$RC" -eq 0 ] && [ "$(migrate_runs)" -eq 1 ] && [ "$(rechecks)" -eq 1 ] && grep -qF "当たったと見て先へ進みます" <<<"$OUT" && did_up \
    && grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "migrate の最中に切られて当たっていたのに、先へ進まない・流し直した（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# 最中に切られた → まだ残る: --isolated のまま流し直して通る
migrate_case "pending pending" 0 1
if [ "$RC" -eq 0 ] && [ "$(migrate_runs)" -eq 2 ] && [ "$(rechecks)" -eq 1 ] && grep -qF "migrate を流し直します（1 / 2 回目）" <<<"$OUT" && did_up; then ok; else ng "migrate の最中に切られて残っていたのに、流し直して通らない（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# 流し直した migrate が、前の migrate のロックで待たされた → 確かめて当たっていれば進む
migrate_case "pending pending none" 88 1
if [ "$RC" -eq 0 ] && [ "$(migrate_runs)" -eq 2 ] && [ "$(rechecks)" -eq 2 ] && grep -qF "前の migrate がまだ動いています" <<<"$OUT" && did_up; then ok; else ng "前の migrate のロックで待たされた後、当たっていたのに進まない（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# 流し直しても切られ続ける: 2 回流し直してから落ち、up しない
migrate_case pending 0 "1 2 3"
if [ "$RC" -ne 0 ] && [ "$(migrate_runs)" -eq 3 ] && [ "$(rechecks)" -eq 3 ] && ! grep -qF "（3 / 2 回目）" <<<"$OUT" && ! did_up \
    && grep -qF "migrate が落ちました" <<<"$OUT" && ! grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "migrate が切られ続けたのに、2 回で止めていない・up した（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# 255 でない失敗（migration そのものの誤り）: 確かめも流し直しもせず、up しない
migrate_case pending 1
if [ "$RC" -ne 0 ] && [ "$(migrate_runs)" -eq 1 ] && [ "$(rechecks)" -eq 0 ] && ! did_up && grep -qF "migrate が落ちました" <<<"$OUT"; then ok; else ng "migrate そのものが落ちたのに、流し直した・up した（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# cache_locks を作る migration が残る回（初めて置く）: --isolated を付けず、切られて残っていれば流し直さない
migrate_case cache 0 1
if [ "$RC" -ne 0 ] && [ "$(runs_of "artisan migrate --force")" -eq 1 ] && ! grep -qF -- "--isolated" "$SSH_LOG" && [ "$(rechecks)" -eq 1 ] && ! did_up \
    && grep -qF "流し直さずに止めます" <<<"$OUT"; then ok; else ng "cache_locks がまだ無い回に、--isolated を付けた・流し直した・up した（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# フォルダに入れない（86）ときのつなぎ直しと、切られた（255）ときの流し直しは別に数える（足し算で、掛け算にしない）:
# 印を消すとき、フォルダがずっと見えず（86）、偶数本目の SSH が切られる（255）→ 1:86・2:255・3:86・4:255・5:86・6:255・7:86・8:255。
# 255 は 3 回まで流し直すので、4 回目の 255（8 本目）で返る（86 の回りごとに 255 を数え直すなら、8 本目でも流し直して止まらない）
set_env
rm -rf "$TMP/vanish" && mkdir -p "$TMP/vanish"
export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="$mark_rm"
export FAKE_SSH_FAIL="$mark_rm" FAKE_SSH_RC=255 FAKE_SSH_FAIL_NTHS="2 4 6 8 10 12 14 16"
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
run_deploy "$ART"
if [ "$RC" -eq 1 ] && [ "$(runs_of "$mark_rm")" -eq 8 ] && [ "$(dropped_lines)" -eq 3 ] && ! grep -qF "（4 / 3 回目）" <<<"$OUT" \
    && [ "$(grep -cF "フォルダに入れないので、SSH をつなぎ直して入り直します（" <<<"$OUT")" -eq 4 ] && [ "$(grep -cxF 10 "$SLEEP_LOG")" -eq 15 ] \
    && grep -qF "を消せませんでした" <<<"$OUT"; then ok; else ng "86 のつなぎ直しと 255 の流し直しを別に数えていない・4 回目の 255 で返らない（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# 初めて置く回の守りで 1 回切られた: 流し直して上書きまで通す（上書き先は無い）
set_env
rm -rf "$TMP/first" && mkdir -p "$TMP/first"
export DEPLOY_APP_DIR="$TMP/first/app" FAKE_SSH_EXEC="/app/artisan'|mindepth" FAKE_SSH_FAIL="mindepth" FAKE_SSH_RC=255 FAKE_SSH_FAIL_ONCE=1
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
run_deploy "$ART"
if [ "$RC" -eq 0 ] && [ "$(runs_of "mindepth")" -eq 2 ] && [ "$(dropped_lines)" -eq 1 ] && grep -qF "rsync -a" "$SSH_LOG" \
    && grep -qF "初めて置くので" <<<"$OUT"; then ok; else ng "初めて置く回の守りで 1 回切られたのに、流し直して上書きしない（rc=$RC）" "$OUT"; fi
rm -rf "$TMP/first"
# 上書きの前に落ちた後の片付け（on_exit）で 1 回切られた: 流し直して消し、警告は出さない
# （送るときの rm -rf が 1 回目に当たるので、2 回目を落とす。待ちの確かめが 2 を返して止まる形）
set_env
mkdir -p "$TMP/srv/app"
export DEPLOY_APP_DIR="$TMP/srv/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="artisan list --raw|artisan hirutasu:deploy-idle" FAKE_IDLE_RCS=2
export FAKE_SSH_FAIL="$release_rm" FAKE_SSH_RC=255 FAKE_SSH_FAIL_ONCE=1 FAKE_SSH_FAIL_NTH=2
run_deploy "$ART"
if [ "$RC" -ne 0 ] && did_up && ! grep -qF "rsync" "$SSH_LOG" && [ "$(grep -cxF "$release_rm" "$SSH_LOG")" -eq 2 ] && [ "$(dropped_lines)" -eq 1 ] \
    && release_removed && ! grep -qF "を消せませんでした" <<<"$OUT"; then ok; else ng "落ちた後の片付けで 1 回切られたのに、流し直して消していない（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi

# ── 上書き（rsync）を流し直す ────
# 本物の rsync で: 送りと上書きを手元で流し、1 本目が切られても、流し直した 2 本目で写しが版になる（.env と storage/ は除いたまま）
set_env
rm -rf "$TMP/rs" && mkdir -p "$TMP/rs/remote-home" "$TMP/rs/app/storage/logs"
echo 'APP_KEY=keep' >"$TMP/rs/app/.env"
export DEPLOY_APP_DIR="$TMP/rs/app" FAKE_SSH_EXEC="tar -xzf -|rsync -a" FAKE_SSH_FAIL="rsync -a" FAKE_SSH_RC=255 FAKE_SSH_FAIL_ONCE=1
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
HOME="$TMP/rs/remote-home" run_deploy "$ART"
if [ "$RC" -eq 0 ] && [ "$(runs_of "rsync -a")" -eq 2 ] && [ "$(dropped_lines)" -eq 1 ] \
    && [ "$(cat "$TMP/rs/app/REVISION" 2>/dev/null)" = "$REV" ] && [ "$(cat "$TMP/rs/app/.env")" = "APP_KEY=keep" ] && [ -d "$TMP/rs/app/storage/logs" ]; then ok; else ng "本物の rsync で、流し直した後に写しが版になっていない・.env か storage/ を消した（rc=$RC）" "$OUT"; fi
rm -rf "$TMP/rs"

rm -rf "$TMP/vanish"

# ── アプリのフォルダが一時的に見えない（2026-12-01 の migrate の cd）────────────
# vanish_with [1 なら寝たときにフォルダが見えるようになる] : migrate の ssh だけ手元の bash で流す。
# 上書き先は始めは無い（ほかの ssh は偽物で通る）
vanish_with() {
    set_env
    [ "${1:-0}" != 1 ] || export FAKE_SLEEP_MKDIR="$TMP/vanish/app"
    rm -rf "$TMP/vanish"
    mkdir -p "$TMP/vanish"
    export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="artisan migrate --force"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
}
# retry_sleeps: 入り直しの間隔（10 秒）で寝た回数。
# この試験の流れでは待ちの寝が無い前提（FAKE_IDLE_RCS は既定の 0 で、wait_idle は寝ない）。
# FAKE_SLEEP_MKDIR も、どの寝でもフォルダを作るので、同じ前提に立つ
retry_sleeps() { grep -cxF 10 "$SLEEP_LOG"; }
retry_lines() { grep -cF "に入れません。10 秒あけて入り直します" <<<"$OUT"; }
# 1 回目は無い・2 回目はある: 1 回 10 秒あけて確かめ直し、migrate を流して最後まで通す
vanish_with 1
if [ "$RC" -eq 0 ] && did_up && [ "$(retry_sleeps)" -eq 1 ] && [ "$(retry_lines)" -eq 1 ] \
    && grep -qF "（1 / 3 回目）" <<<"$OUT" && grep -qF "に入れました（入り直しの 1 回目）" <<<"$OUT" \
    && grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "フォルダが 2 回目に見えたのに最後まで通らない・確かめ直しを出していない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 6 回り（18 回）とも無い: 1 本の SSH の中で 10 秒ずつ 3 回（30 秒）確かめ直し、SSH を 5 回つなぎ直して同じだけ確かめてから、
# 今まで通り migrate で落とし、up せずメンテナンスのまま。入れなかったたびに様子（道すじの各段・一覧に名前がある数）を出す
reconnect_lines() { grep -cF "フォルダに入れないので、SSH をつなぎ直して入り直します（" <<<"$OUT"; }
diag_lines() { grep -cF -- "-- 入れなかったときの様子（原因を探るため）" <<<"$OUT"; }
vanish_with
if [ "$RC" -ne 0 ] && ! did_up && [ "$(retry_sleeps)" -eq 18 ] && [ "$(retry_lines)" -eq 18 ] \
    && [ "$(reconnect_lines)" -eq 5 ] && grep -qF "フォルダに入れないので、SSH をつなぎ直して入り直します（5 / 5 回目）" <<<"$OUT" && [ "$(diag_lines)" -eq 6 ] \
    && [ "$(grep -cF "artisan migrate --force" "$SSH_LOG")" -eq 6 ] \
    && grep -qF "$TMP/vanish の一覧に app がある数: 0" <<<"$OUT" && grep -qF "host=" <<<"$OUT" \
    && grep -qF "（3 / 3 回目）" <<<"$OUT" && ! grep -qF "（4 / 3 回目）" <<<"$OUT" && ! grep -qF "に入れました" <<<"$OUT" \
    && grep -qF "cd: $TMP/vanish/app: No such file or directory" <<<"$OUT" && grep -qF "migrate が落ちました" <<<"$OUT" && grep -qF "メンテナンスのまま" <<<"$OUT" \
    && ! grep -qF "$mark_rm" "$SSH_LOG" && release_removed; then ok; else ng "フォルダが 6 回り（18 回）とも無いのに落ちない・up した・印を消した（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# つなぎ直した後の回りの途中で見える: 最後まで通し、様子は入れなかった回りの数だけ出す。migrate は入れた回だけ流す
# reconnect_spec: <見える寝の回目>:<つなぎ直した回数>:<その回りの入り直しの回目>
# （4 回目は 1 回目のつなぎ直しの 1 回目の寝・10 回目は 3 回目のつなぎ直しの 1 回目・17 回目は 5 回目のつなぎ直しの 2 回目）
for reconnect_spec in 4:1:1 10:3:1 17:5:2; do
    IFS=: read -r nth rounds nth_in_round <<<"$reconnect_spec"
    set_env
    rm -rf "$TMP/vanish"
    mkdir -p "$TMP/vanish"
    export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="artisan migrate --force"
    export FAKE_SLEEP_RUN="mkdir -p '$TMP/vanish/app'" FAKE_SLEEP_NTH="$nth"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
    if [ "$RC" -eq 0 ] && did_up && [ "$(retry_sleeps)" -eq "$nth" ] && [ "$(reconnect_lines)" -eq "$rounds" ] && [ "$(diag_lines)" -eq "$rounds" ] \
        && grep -qF "フォルダに入れないので、SSH をつなぎ直して入り直します（$rounds / 5 回目）" <<<"$OUT" && [ "$(grep -cF "artisan migrate --force" "$SSH_LOG")" -eq $((rounds + 1)) ] \
        && grep -qF "に入れました（入り直しの $nth_in_round 回目）" <<<"$OUT"; then ok; else ng "つなぎ直しの $rounds 回目の後に見えたのに最後まで通らない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
done
# [ -d ]（stat）は通るのに cd（chdir）が落ちる: cd そのもので確かめるので入り直す（root は権限で cd が落ちないので飛ばす）
if [ "$(id -u)" -ne 0 ]; then
    set_env
    rm -rf "$TMP/vanish"
    mkdir -p "$TMP/vanish/app"
    chmod 000 "$TMP/vanish/app"
    export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="artisan migrate --force"
    export FAKE_SLEEP_CHMOD="$TMP/vanish/app"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
    chmod 755 "$TMP/vanish/app"
    if [ "$RC" -eq 0 ] && did_up && [ "$(retry_sleeps)" -eq 1 ] && grep -qF "（1 / 3 回目）" <<<"$OUT" \
        && grep -qF "に入れました（入り直しの 1 回目）" <<<"$OUT"; then ok; else ng "フォルダはあるのに cd が落ちたとき、入り直していない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
fi
# 待ちの artisan list の前にフォルダに入れない: artisan と同じく、つなぎ直して入り直す（入れなかったのを artisan list の失敗の 3 と取り違えない）
# list_vanish [見える寝の回目（空なら見えないまま）] [1 なら印あり] : 待ちの ssh だけ手元の bash で流す。上書き先は始めは無い
list_vanish() {
    set_env
    rm -rf "$TMP/vanish"
    mkdir -p "$TMP/vanish"
    export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="artisan list --raw|artisan hirutasu:deploy-idle" FAKE_SSH_DEPLOYING="${2:-0}"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    [ -z "${1:-}" ] || export FAKE_SLEEP_RUN="mkdir -p '$TMP/vanish/app'" FAKE_SLEEP_NTH="$1"
    run_deploy "$ART"
}
list_runs() { grep -cF "artisan list --raw" "$SSH_LOG"; }
# 2 回目のつなぎ直しの 1 回目の寝（7 回目）の後に見える: 待ちを確かめてから上書きへ進み、最後まで通す
list_vanish 7
if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG" && did_up && [ "$(retry_sleeps)" -eq 7 ] && [ "$(reconnect_lines)" -eq 2 ] && [ "$(diag_lines)" -eq 2 ] \
    && [ "$(list_runs)" -eq 3 ] && [ "$(idle_runs)" -eq 1 ] && ! grep -qxF 120 "$SLEEP_LOG" \
    && grep -qF "に入れました（入り直しの 1 回目）" <<<"$OUT"; then ok; else ng "待ちの artisan list で、つなぎ直した後に見えたのに先へ進まない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 6 回りとも入れない（印が無い回）: 上書きせずに up して中止する。120 秒の待ちに倒さない
list_vanish
if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && did_up && [ "$(retry_sleeps)" -eq 18 ] && [ "$(reconnect_lines)" -eq 5 ] && [ "$(diag_lines)" -eq 6 ] \
    && [ "$(list_runs)" -eq 6 ] && [ "$(idle_runs)" -eq 0 ] && ! grep -qxF 120 "$SLEEP_LOG" \
    && grep -qF "あるかを確かめられませんでした（終了コード 86）" <<<"$OUT"; then ok; else ng "待ちの artisan list でずっと入れないのに、つなぎ直さない・中止しない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 印がある回でも、入れなければ上書きへ進まない（artisan list の失敗の 3 とは違い、120 秒待って上書きへ倒さない）
list_vanish "" 1
if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && ! did_up && [ "$(retry_sleeps)" -eq 18 ] && [ "$(reconnect_lines)" -eq 5 ] \
    && [ "$(list_runs)" -eq 6 ] && ! grep -qxF 120 "$SLEEP_LOG" && grep -qF "あるかを確かめられませんでした（終了コード 86）" <<<"$OUT" \
    && grep -qF "上書きの途中で止まっていました" <<<"$OUT"; then ok; else ng "印あり・待ちの artisan list でずっと入れないのに上書きへ進んだ・up した（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi

# ── 印を見る・書く・消すとき・down を見るときに、アプリのフォルダが一時的に見えない ────
# （2026-12-06 は印を消す rm -f が、フォルダが見えないまま 0 で通り、印が残った）
# mark_vanish <手元の bash で流す ssh の型> [見える寝の回目（空なら見えないまま）] [見えるときに作るファイル（app の下の相対パス）]
# 上書き先は始めは無い（ほかの ssh は偽物で通る）。見えないまま相対パスで書いていないかを見るため、$TMP/vanish の中で流す
mark_vanish() {
    set_env
    rm -rf "$TMP/vanish"
    mkdir -p "$TMP/vanish"
    export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="$1"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    if [ -n "${2:-}" ]; then
        local run="mkdir -p '$TMP/vanish/app/storage/framework'"
        [ -z "${3:-}" ] || run+=" && touch '$TMP/vanish/app/$3'"
        export FAKE_SLEEP_RUN="$run" FAKE_SLEEP_NTH="$2"
    fi
    pushd "$TMP/vanish" >/dev/null || return
    run_deploy "$ART"
    popd >/dev/null || return
}
# vanish_empty: $TMP/vanish の中に何も作っていない（見えないまま、別のフォルダや相対パスの印を作っていない）
vanish_empty() { [ -z "$(ls -A "$TMP/vanish")" ]; }
mark_runs() { grep -cF "$1" "$SSH_LOG"; }
mark_check="test -f 'storage/framework/deploying'"
mark_file="$TMP/vanish/app/storage/framework/deploying"
# 印を消すとき、1 回目のつなぎ直しの 1 回目の寝（4 回目）の後に見える: 入ってから消し、消えたのを確かめて 0 で終える
mark_vanish "$mark_rm" 4 storage/framework/deploying
if [ "$RC" -eq 0 ] && did_up && [ ! -e "$mark_file" ] && [ "$(retry_sleeps)" -eq 4 ] && [ "$(reconnect_lines)" -eq 1 ] && [ "$(diag_lines)" -eq 1 ] \
    && [ "$(mark_runs "$mark_rm")" -eq 2 ] && grep -qF "に入れました（入り直しの 1 回目）" <<<"$OUT" && grep -qF "デプロイが終わりました" <<<"$OUT"; then ok; else ng "印を消すときにフォルダが見えず、つなぎ直して見えたのに消していない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 6 回りとも見えない: 印を消せなかったとして 1 で抜ける（開けてはいる）
mark_vanish "$mark_rm"
if [ "$RC" -eq 1 ] && did_up && vanish_empty && [ "$(retry_sleeps)" -eq 18 ] && [ "$(reconnect_lines)" -eq 5 ] && [ "$(mark_runs "$mark_rm")" -eq 6 ] \
    && grep -qF "!! 印 $mark_file を消せませんでした" <<<"$OUT" && grep -qF "デプロイは失敗しました（終了コード 1）" <<<"$OUT"; then ok; else ng "印を消すときにずっとフォルダが見えないのに 0 で抜けた・つなぎ直していない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# rm は 0 で通るのに印が残る（偽物の rm が印だけ消さない）: 消えたのを確かめて 1 で抜ける。入れてはいるので、つなぎ直さない
# mark_fake <コマンド名> <印に当たったときに流す文>: 印（storage/framework/deploying）を引数に取ったときだけ文を流し、
# ほかは本物に渡す偽物を $TMP/mark-fake に置く（PATH の頭に足すのは、その回の run_deploy だけ）
mark_fake() {
    rm -rf "$TMP/mark-fake"
    mkdir -p "$TMP/mark-fake"
    printf '#!/usr/bin/env bash\ncase "$*" in *storage/framework/deploying*) %s ;; esac\nexec %q "$@"\n' "$2" "$(command -v "$1")" >"$TMP/mark-fake/$1"
    chmod +x "$TMP/mark-fake/$1"
}
mark_fake rm "exit 0"
set_env
rm -rf "$TMP/vanish"
mkdir -p "$TMP/vanish/app/storage/framework"
touch "$mark_file"
export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="$mark_rm"
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
PATH="$TMP/mark-fake:$PATH" run_deploy "$ART"
if [ "$RC" -eq 1 ] && did_up && [ -e "$mark_file" ] && [ "$(mark_runs "$mark_rm")" -eq 1 ] && [ ! -s "$SLEEP_LOG" ] \
    && grep -qF "!! 印 $mark_file を消せませんでした" <<<"$OUT"; then ok; else ng "rm が通っても印が残っているのに 0 で抜けた（rc=$RC）" "$OUT"; fi
# 印を書くとき、4 回目の寝の後に見える: 入ってから書き、版が書けたのを確かめて上書きへ進む
mark_vanish "$mark_write" 4
n_write="$(grep -nF "$mark_write" "$SSH_LOG" | tail -n 1 | cut -d: -f1)"
n_rsync="$(grep -nF "rsync -a" "$SSH_LOG" | head -n 1 | cut -d: -f1)"
if [ "$RC" -eq 0 ] && did_up && [ "$(cat "$mark_file" 2>/dev/null)" = "$REV" ] && [ "$(retry_sleeps)" -eq 4 ] && [ "$(reconnect_lines)" -eq 1 ] \
    && [ "$(mark_runs "$mark_write")" -eq 2 ] && [ -n "$n_write" ] && [ -n "$n_rsync" ] && [ "$n_rsync" -eq $((n_write + 1)) ]; then ok; else ng "印を書くときにフォルダが見えず、つなぎ直して見えたのに書いて上書きへ進まない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 6 回りとも見えない: 何も作らず（別の空のフォルダも、相対パスの印も）、上書きせずに up して 1 で抜ける
mark_vanish "$mark_write"
if [ "$RC" -eq 1 ] && did_up && ! grep -qF "rsync" "$SSH_LOG" && vanish_empty && [ "$(retry_sleeps)" -eq 18 ] && [ "$(reconnect_lines)" -eq 5 ] \
    && [ "$(mark_runs "$mark_write")" -eq 6 ] && grep -qF "!! 印 $mark_file を書けませんでした" <<<"$OUT" && release_removed; then ok; else ng "印を書くときにずっとフォルダが見えないのに、何かを作った・上書きした・up していない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 書いたのに読み直した中身が版でない（偽物の cat が別の版を返す）: 上書きせずに up して 1 で抜ける
mark_fake cat "echo ffffffffffff; exit 0"
set_env
rm -rf "$TMP/vanish"
mkdir -p "$TMP/vanish/app/storage/framework"
export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="$mark_write|$mark_rm"
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
PATH="$TMP/mark-fake:$PATH" run_deploy "$ART"
# 上書きはしていないので、書いた印は up の後に消す（次の回が「前の回が上書きの途中で止まっています」と取り違えないため）
n_up="$(grep -nE "artisan up$" "$SSH_LOG" | head -n 1 | cut -d: -f1)"
n_unmark="$(grep -nF "$mark_rm" "$SSH_LOG" | head -n 1 | cut -d: -f1)"
if [ "$RC" -eq 1 ] && did_up && ! grep -qF "rsync" "$SSH_LOG" && [ ! -e "$mark_file" ] && [ "$(mark_runs "$mark_write")" -eq 1 ] \
    && [ -n "$n_up" ] && [ -n "$n_unmark" ] && [ "$n_unmark" -gt "$n_up" ] \
    && grep -qF "!! 印 $mark_file を書けませんでした（または書いた中身が版 $REV になっていません）" <<<"$OUT"; then ok; else ng "書いた印の中身が版でないのに上書きへ進んだ・up の後に印を消していない（rc=$RC）" "$OUT"; fi
rm -rf "$TMP/mark-fake"
# 初めて置く回は、上書き先がまだ無ければ作ってから書く。親が見えなければ作らずに止める（-p で親ごと作らない）
first_mark() {
    set_env
    rm -rf "$TMP/vanish"
    mkdir -p "$TMP/vanish"
    export DEPLOY_APP_DIR="$1" FAKE_SSH_FAIL="/app/artisan'" FAKE_SSH_EXEC="$mark_write${2:+|$2}"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
}
first_mark "$TMP/vanish/app"
if [ "$RC" -eq 0 ] && [ "$(cat "$mark_file" 2>/dev/null)" = "$REV" ] && grep -qF "rsync -a" "$SSH_LOG"; then ok; else ng "初めて置く回で、上書き先を作って印を書いていない（rc=$RC）" "$OUT"; fi
# 落ちた後に印を消すときも、上書き先が無ければ入り直さない（1 本で見て、無ければ印も無い）
first_mark "$TMP/vanish/web/app" "$mark_rm"
if [ "$RC" -eq 1 ] && vanish_empty && ! grep -qF "rsync" "$SSH_LOG" && ! did_up && grep -qF "を書けませんでした" <<<"$OUT" && [ ! -s "$SLEEP_LOG" ] \
    && [ "$(grep -cF "$mark_rm" "$SSH_LOG")" -eq 1 ] && ! grep -qF "を消せませんでした" <<<"$OUT"; then ok; else ng "初めて置く回で親が無いのに、入り直した・親ごと作った・上書きした・印を消せないと出した（rc=$RC）" "$OUT"; fi
# 印があるかを見るとき、4 回目の寝の後に見える（印がある）: 入ってから見て、印があると分かる
mark_vanish "$mark_check" 4 storage/framework/deploying
if [ "$RC" -eq 0 ] && [ "$(retry_sleeps)" -eq 4 ] && [ "$(reconnect_lines)" -eq 1 ] && [ "$(mark_runs "$mark_check")" -eq 2 ] \
    && grep -qF "前の回が上書きの途中で止まっています（印 $mark_file）" <<<"$OUT" && grep -qF "rsync -a" "$SSH_LOG"; then ok; else ng "印を見るときにフォルダが見えず、つなぎ直して見えたのに印に気づかない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 見えたが印は無い: 印が無いとして進む
mark_vanish "$mark_check" 4
if [ "$RC" -eq 0 ] && [ "$(retry_sleeps)" -eq 4 ] && ! grep -qF "上書きの途中で止まっています" <<<"$OUT"; then ok; else ng "印を見るときに、見えた後に印が無いのに印があるとした（rc=$RC）" "$OUT"; fi
# 6 回りとも見えない: 「印は無い」と取り違えず、送る前に止める（down も artisan もしない）
mark_vanish "$mark_check"
if [ "$RC" -eq 1 ] && vanish_empty && ! grep -qF "tar -xzf -" "$SSH_LOG" && ! grep -qF "' artisan " "$SSH_LOG" && [ "$(retry_sleeps)" -eq 18 ] && [ "$(reconnect_lines)" -eq 5 ] \
    && grep -qF "!! 印 $mark_file があるかを確かめられませんでした（SSH で入れない・アプリのフォルダに入れない・終了コード 86）" <<<"$OUT"; then ok; else ng "印を見るときにずっとフォルダが見えないのに、印は無いとして進んだ（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# down を見るとき、4 回目の寝の後に見える（down のファイルがある）: 入ってから見て、流す前からメンテナンスと分かる
mark_vanish "test -f 'storage/framework/down'" 4 storage/framework/down
if [ "$RC" -eq 0 ] && [ "$(retry_sleeps)" -eq 4 ] && [ "$(reconnect_lines)" -eq 1 ] && grep -qF "流す前からメンテナンスです" <<<"$OUT"; then ok; else ng "down を見るときにフォルダが見えず、つなぎ直して見えたのに down に気づかない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 6 回りとも見えない: 「down でない」と取り違えず、down せずに止める
mark_vanish "test -f 'storage/framework/down'"
if [ "$RC" -eq 1 ] && ! grep -qF "artisan down" "$SSH_LOG" && ! grep -qF "rsync" "$SSH_LOG" && [ "$(retry_sleeps)" -eq 18 ] \
    && grep -qF "!! メンテナンスかを確かめられませんでした" <<<"$OUT"; then ok; else ng "down を見るときにずっとフォルダが見えないのに、down でないとして進んだ（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
rm -rf "$TMP/vanish"

# ── 上書きの rsync の前・途中に一時フォルダが見えない（2026-12-07 は送りの後に見えなくなり、rsync が change_dir で 23 を返した）────
# rs_run <FAKE_SSH_EXEC> [FAKE_SLEEP_NTH] [FAKE_SLEEP_RUN] [PATH の頭に足すフォルダ] : 上書き先は $TMP/rs/app（.env と storage/ がある）、
# サーバーのホームは $TMP/rs/remote-home。上書きは本物の rsync で流す
rs_rel="$TMP/rs/remote-home/.hirutasu-release-$REV"
rs_open="mkdir -p '$rs_rel' && tar -xzf '$ART' -C '$rs_rel' && printf '%s\\n' '$REV' >'$rs_rel/.uploaded'"
rs_run() {
    set_env
    rm -rf "$TMP/rs" && mkdir -p "$TMP/rs/remote-home" "$TMP/rs/app/storage/logs"
    echo 'APP_KEY=keep' >"$TMP/rs/app/.env"
    export DEPLOY_APP_DIR="$TMP/rs/app" FAKE_SSH_EXEC="$1"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    [ -z "${2:-}" ] || export FAKE_SLEEP_NTH="$2" FAKE_SLEEP_RUN="$3"
    HOME="$TMP/rs/remote-home" PATH="${4:+$4:}$PATH" run_deploy "$ART"
}
rs_copied() { [ "$(cat "$TMP/rs/app/REVISION" 2>/dev/null)" = "$REV" ] && [ "$(cat "$TMP/rs/app/.env")" = "APP_KEY=keep" ] && [ -d "$TMP/rs/app/storage/logs" ]; }
rel_retry_lines() { grep -cF "一時フォルダ $rs_rel に入れません。10 秒あけて入り直します" <<<"$OUT"; }
# 送りは流さない（一時フォルダは始めは無い）。1 回目の寝で見える: 1 本の SSH の中で入り直して上書きし、最後まで通す
rs_run "rsync -a" 1 "$rs_open"
if [ "$RC" -eq 0 ] && did_up && rs_copied && [ "$(runs_of "rsync -a")" -eq 1 ] && [ "$(retry_sleeps)" -eq 1 ] && [ "$(rel_retry_lines)" -eq 1 ] \
    && [ "$(reconnect_lines)" -eq 0 ] && grep -qF "一時フォルダ $rs_rel に入れました（入り直しの 1 回目）" <<<"$OUT"; then ok; else ng "上書きの前に一時フォルダが一時的に見えないのに、入り直して上書きしない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 1 回目のつなぎ直しの 1 回目の寝（4 回目）で見える: つなぎ直して上書きし、最後まで通す
rs_run "rsync -a" 4 "$rs_open"
if [ "$RC" -eq 0 ] && did_up && rs_copied && [ "$(runs_of "rsync -a")" -eq 2 ] && [ "$(retry_sleeps)" -eq 4 ] && [ "$(reconnect_lines)" -eq 1 ] \
    && [ "$(diag_lines)" -eq 1 ] && grep -qF "cd: $rs_rel: No such file or directory" <<<"$OUT"; then ok; else ng "上書きの前に一時フォルダが見えず、つなぎ直して見えたのに上書きしない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 6 回りとも見えない（2026-12-07 の形）: 18 回の入り直しと 5 回のつなぎ直しで止まる。rsync は流していない（cd で落ちた）ので、
# 上書きを始める前に落ちたと見て up し、書いた印を消して非 0 で抜ける（アプリのフォルダは前の版のまま）
rs_run "rsync -a|$mark_write|$mark_rm"
n_up="$(grep -nE "artisan up$" "$SSH_LOG" | head -n 1 | cut -d: -f1)"
n_unmark="$(grep -nF "$mark_rm" "$SSH_LOG" | head -n 1 | cut -d: -f1)"
if [ "$RC" -eq 86 ] && did_up && [ ! -e "$TMP/rs/app/REVISION" ] && [ "$(runs_of "rsync -a")" -eq 6 ] && [ "$(retry_sleeps)" -eq 18 ] && [ "$(rel_retry_lines)" -eq 18 ] \
    && [ "$(reconnect_lines)" -eq 5 ] && [ "$(diag_lines)" -eq 6 ] && ! grep -qF "（6 / 5 回目）" <<<"$OUT" \
    && grep -qF "!! 一時フォルダかアプリのフォルダに入れず、上書きを始められませんでした（終了コード 86）。" <<<"$OUT" \
    && grep -qF "!! メンテナンスを解きました。本番は前の版のままです（上書きはしていません）。" <<<"$OUT" \
    && ! grep -qF "上書きを始めた後で落ちました" <<<"$OUT" && ! grep -qF "メンテナンスのまま（503）" <<<"$OUT" \
    && [ -n "$n_unmark" ] && [ "$n_unmark" -gt "$n_up" ] && [ ! -e "$TMP/rs/app/storage/framework/deploying" ] \
    && grep -qF "デプロイは失敗しました（終了コード 86）" <<<"$OUT" && release_removed; then ok; else ng "一時フォルダがずっと見えず rsync を流していないのに、上限で止まらない・up しない・印を残した（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 一時フォルダは見えるが、アプリのフォルダが 1 回目の寝まで見えない: 入り直してから上書きする
# （rs_run は上書き先を作るので、ここは手で組む）
set_env
rm -rf "$TMP/rs" && mkdir -p "$TMP/rs/remote-home" "$TMP/rs/app.hidden/storage/logs"
echo 'APP_KEY=keep' >"$TMP/rs/app.hidden/.env"
export DEPLOY_APP_DIR="$TMP/rs/app" FAKE_SSH_EXEC="tar -xzf -|rsync -a" FAKE_SLEEP_NTH=1 FAKE_SLEEP_RUN="mv '$TMP/rs/app.hidden' '$TMP/rs/app'"
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
HOME="$TMP/rs/remote-home" run_deploy "$ART"
if [ "$RC" -eq 0 ] && did_up && rs_copied && [ "$(runs_of "rsync -a")" -eq 1 ] && [ "$(retry_sleeps)" -eq 1 ] \
    && grep -qF "アプリのフォルダ $TMP/rs/app に入れました（入り直しの 1 回目）" <<<"$OUT"; then ok; else ng "上書きの前にアプリのフォルダが見えないのに、入り直してから上書きしない（rc=$RC）" "$OUT"; fi
# rs_fake <終了コード（exec なら本物の rsync を流す）> [隠す物] : 1 回目だけ、隠す物を「.hidden」に付け替えてから
# その番号で落ちる（exec なら本物の rsync を流して本物の失敗を返す）偽物の rsync を $TMP/rs-fake に置く。
# 2 回目からは、まだ隠れていれば戻してから本物を流す（フォルダは、入り直しの寝で FAKE_SLEEP_RUN が戻す）
rs_fake() {
    rm -rf "$TMP/rs-fake" && mkdir -p "$TMP/rs-fake"
    {
        printf '#!/usr/bin/env bash\nonce=%q target=%q code=%q real=%q\n' "$TMP/rs-fake/once" "${2:-}" "$1" "$(command -v rsync)"
        cat <<'FAKE'
if [ ! -e "$once" ]; then
    touch "$once"
    [ -z "$target" ] || mv "$target" "$target.hidden"
    [ "$code" = exec ] || exit "$code"
elif [ -n "$target" ] && [ -e "$target.hidden" ]; then
    mv "$target.hidden" "$target"
fi
exec "$real" "$@"
FAKE
    } >"$TMP/rs-fake/rsync"
    chmod +x "$TMP/rs-fake/rsync"
}
# rsync が 23・24 で落ち、見直しで一時フォルダ・その REVISION・アプリのフォルダのどれかが見えない: つなぎ直して流し直し、最後まで通す
# <終了コード>|<隠す物>|<入り直しで寝る回数>|<出る終了コード>（exec は一時フォルダを隠して本物の rsync の change_dir を落とす）
for spec in "exec|$rs_rel|1|23" "24|$rs_rel|1|24" "23|$TMP/rs/app|1|23"; do
    IFS='|' read -r code hidden sleeps shown <<<"$spec"
    rs_fake "$code" "$hidden"
    rs_run "tar -xzf -|rsync -a" 1 "[ ! -e '$hidden.hidden' ] || mv '$hidden.hidden' '$hidden'" "$TMP/rs-fake"
    if [ "$RC" -eq 0 ] && did_up && rs_copied && [ "$(runs_of "rsync -a")" -eq 2 ] && [ "$(reconnect_lines)" -eq 1 ] && [ "$(retry_sleeps)" -eq "$sleeps" ] \
        && grep -qF "?? rsync が終了コード $shown で落ち、一時フォルダかアプリのフォルダが見えません。" <<<"$OUT" \
        && { [ "$code" != exec ] || grep -qF "change_dir" <<<"$OUT"; }; then ok; else ng "rsync が $shown で落ちて $hidden が見えないのに、つなぎ直して流し直さない（rc=$RC）" "$OUT"; fi
done
# rsync が 23 で落ち、見直すと一時フォルダの REVISION が無い: つなぎ直すが、同じ SSH の中身の確かめで rsync を流さずに 86 で返る。
# 1 本目で rsync を流したので、回りを使い切っても up せず 503 のまま
rs_fake 23 "$rs_rel/REVISION"
rs_run "tar -xzf -|rsync -a" "" "" "$TMP/rs-fake"
if [ "$RC" -eq 86 ] && ! did_up && [ "$(runs_of "rsync -a")" -eq 6 ] && [ "$(reconnect_lines)" -eq 5 ] \
    && [ "$(grep -cF "の中身がそろっていません（送り終わりの印・REVISION・composer.json）。" <<<"$OUT")" -eq 5 ] \
    && grep -qF "上書きを始めた後で落ちました" <<<"$OUT"; then ok; else ng "rsync を流した後に一時フォルダの中身が欠けたのに、rsync を流し直した・up した（rc=$RC）" "$OUT"; fi
# 一時フォルダもアプリのフォルダも見えるのに 23 で落ちた・ほかの番号（11）で落ちた: 流し直さずに落とし、up しない
for code in 23 11; do
    rs_fake "$code"
    rs_run "tar -xzf -|rsync -a" "" "" "$TMP/rs-fake"
    if [ "$RC" -eq "$code" ] && ! did_up && [ "$(runs_of "rsync -a")" -eq 1 ] && [ "$(reconnect_lines)" -eq 0 ] && [ ! -s "$SLEEP_LOG" ] \
        && grep -qF "上書きを始めた後で落ちました" <<<"$OUT"; then ok; else ng "rsync が $code で落ちてフォルダは見えるのに、流し直した・up した（rc=$RC）" "$OUT"; fi
done

# ── 送った一時フォルダを新しい SSH で確かめる・上書きを始める前に落ちたら up する（2026-12-07 の 2 回目）────
# 送りは通ったのに、後の SSH から一時フォルダが見えず、rsync を流さないまま 503 で止まった（次の回は印を見て取り違えた）。
# rel_env <FAKE_SSH_EXEC> : 上書き先は $TMP/rs/app（.env と storage/ がある）、サーバーのホームは $TMP/rs/remote-home、
# メンテナンスのままの印は $TMP/maint。ほかの env は rel_env の後に export する。rel_go で流す
rel_env() {
    set_env
    rm -rf "$TMP/rs" "$TMP/maint" && mkdir -p "$TMP/rs/remote-home" "$TMP/rs/app/storage/logs"
    echo 'APP_KEY=keep' >"$TMP/rs/app/.env"
    export DEPLOY_APP_DIR="$TMP/rs/app" FAKE_SSH_EXEC="$1" DEPLOY_MAINTENANCE_FILE="$TMP/maint"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
}
rel_go() { HOME="$TMP/rs/remote-home" PATH="${1:+$1:}$PATH" run_deploy "$ART"; }
rel_mark="$TMP/rs/app/storage/framework/deploying"
release_waits() { grep -cxF 30 "$SLEEP_LOG"; }
resend_lines() { grep -cF "が新しい SSH から見えないか、中身が版 $REV ではありません。30 秒あけて送り直します（" <<<"$OUT"; }
# 送りは「別のホーム」に落ちて見えない（送りは流さない）。確かめが見えずに 30 秒寝た所で一時フォルダができる（送り直しが届いた形）:
# 1 回送り直して確かめが通り、メンテナンスに入って最後まで通す
rel_env "$REL_CHECK|rsync -a"
export FAKE_SLEEP_NTH=1 FAKE_SLEEP_RUN="$rs_open"
rel_go
n_tar2="$(grep -nF "tar -xzf -" "$SSH_LOG" | sed -n 2p | cut -d: -f1)"
n_down="$(grep -nE "artisan down$" "$SSH_LOG" | head -n 1 | cut -d: -f1)"
if [ "$RC" -eq 0 ] && did_up && rs_copied && [ "$(runs_of "tar -xzf -")" -eq 2 ] && [ "$(release_waits)" -eq 1 ] && [ "$(resend_lines)" -eq 1 ] \
    && grep -qF "送り直します（1 / 3 回目）" <<<"$OUT" && [ "$(diag_lines)" -eq 1 ] && [ -n "$n_tar2" ] && [ -n "$n_down" ] && [ "$n_tar2" -lt "$n_down" ] \
    && [ ! -e "$TMP/maint" ]; then ok; else ng "送った一時フォルダが新しい SSH から見えないのに、送り直してからメンテナンスに入っていない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 確かめがずっと通らない: 3 回（30 秒ずつ）送り直してから、メンテナンスに入らずに止める（503 にしない）
rel_env "$REL_CHECK"
rel_go
if [ "$RC" -eq 87 ] && ! did_up && ! grep -qF "artisan down" "$SSH_LOG" && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "' artisan " "$SSH_LOG" \
    && [ "$(runs_of "tar -xzf -")" -eq 4 ] && [ "$(runs_of "$REL_CHECK")" -eq 4 ] && [ "$(release_waits)" -eq 3 ] && [ "$(resend_lines)" -eq 3 ] \
    && ! grep -qF "（4 / 3 回目）" <<<"$OUT" && grep -qF "メンテナンスに入らずに止めます" <<<"$OUT" && ! grep -qF "（503）" <<<"$OUT" \
    && [ ! -e "$TMP/maint" ] && release_removed; then ok; else ng "送った一時フォルダがずっと確かめられないのに、メンテナンスに入った・3 回で止めていない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 中身が違う（REVISION が別の版）ときも、見えないときと同じく送り直す
rel_env "$REL_CHECK|rsync -a"
mkdir -p "$rs_rel" && echo ffffffffffff >"$rs_rel/REVISION" && touch "$rs_rel/composer.json"
export FAKE_SLEEP_NTH=1 FAKE_SLEEP_RUN="rm -rf '$rs_rel' && $rs_open"
rel_go
if [ "$RC" -eq 0 ] && rs_copied && [ "$(runs_of "tar -xzf -")" -eq 2 ] && [ "$(resend_lines)" -eq 1 ]; then ok; else ng "一時フォルダの REVISION が別の版なのに、送り直していない（rc=$RC）" "$OUT"; fi
# 待ちの間に一時フォルダが消えた: 上書きの直前の見直しで気づき、送り直してから印を書いて上書きする（本物の送り・確かめ・rsync）
rel_env "tar -xzf -|$REL_CHECK|rsync -a|artisan list --raw|artisan hirutasu:deploy-idle"
export DEPLOY_PHP="$FAKE/php" FAKE_IDLE_RCS="1 0" FAKE_SLEEP_NTH=1 FAKE_SLEEP_RUN="rm -rf '$rs_rel'"
rel_go
n_idle="$(grep -nF "artisan hirutasu:deploy-idle" "$SSH_LOG" | tail -n 1 | cut -d: -f1)"
n_tar2="$(grep -nF "tar -xzf -" "$SSH_LOG" | sed -n 2p | cut -d: -f1)"
n_write="$(grep -nF "$mark_write" "$SSH_LOG" | head -n 1 | cut -d: -f1)"
if [ "$RC" -eq 0 ] && did_up && rs_copied && [ "$(runs_of "tar -xzf -")" -eq 2 ] && [ "$(release_waits)" -eq 0 ] \
    && grep -qF "?? 上書きの前に見直すと、一時フォルダ \$HOME/.hirutasu-release-$REV が見えないか、中身が版 $REV ではありません。送り直します。" <<<"$OUT" \
    && [ -n "$n_idle" ] && [ -n "$n_tar2" ] && [ -n "$n_write" ] && [ "$n_idle" -lt "$n_tar2" ] && [ "$n_tar2" -lt "$n_write" ] \
    && [ "$(cat "$rs_rel/.uploaded" 2>/dev/null)" = "$REV" ] && [ ! -e "$TMP/rs/app/.uploaded" ] \
    && [ ! -e "$TMP/maint" ]; then ok; else ng "上書きの前に一時フォルダが消えたのに、見直して送り直してから上書きしていない（rc=$RC）" "$OUT"$'\n'"$(cat "$SSH_LOG")"; fi
# 上書きの直前の見直しで、送り直しても確かめが通らない: 印を書かず・上書きせずに up し、非 0 で抜ける（前の版のまま）
rel_env ""
export FAKE_SSH_FAIL="$REL_CHECK" FAKE_SSH_RC=87 FAKE_SSH_FAIL_NTH=2
rel_go
if [ "$RC" -eq 87 ] && did_up && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "$mark_write" "$SSH_LOG" && [ "$(runs_of "tar -xzf -")" -eq 5 ] \
    && [ "$(release_waits)" -eq 3 ] && grep -qF "上書きの前に、一時フォルダ \$HOME/.hirutasu-release-$REV を送り直せないか、確かめられませんでした（終了コード 87）" <<<"$OUT" \
    && grep -qF "!! メンテナンスを解きました。本番は前の版のままです（上書きはしていません）。" <<<"$OUT" && ! grep -qF "（503）" <<<"$OUT" \
    && [ ! -e "$TMP/maint" ] && release_removed; then ok; else ng "上書きの前の見直しが通らないのに、上書きした・up していない（rc=$RC）" "$OUT"; fi
# 上書きの rsync の SSH から一時フォルダがずっと見えない（cd で落ち、rsync は流していない）: up して印を消し、非 0 で抜ける。
# 出し直した回は印を見ても「前の回が上書きの途中で止まっています」と出さない（2026-12-07 の出し直しの取り違え）
rel_env "rsync -a|$mark_write|$mark_rm|$mark_check"
rel_go
if [ "$RC" -eq 86 ] && did_up && [ ! -e "$rel_mark" ] && [ ! -e "$TMP/rs/app/REVISION" ] && [ ! -e "$TMP/maint" ] \
    && grep -qF "上書きを始められませんでした（終了コード 86）" <<<"$OUT" && grep -qF "本番は前の版のままです" <<<"$OUT" \
    && ! grep -qF "（503）" <<<"$OUT" && release_removed; then ok; else ng "rsync を流す前に落ちたのに、up していない・印を残した（rc=$RC）" "$OUT"; fi
export FAKE_SSH_EXEC="tar -xzf -|rsync -a|$mark_write|$mark_rm|$mark_check"
unset FAKE_SLEEP_RUN FAKE_SLEEP_NTH
rel_go
if [ "$RC" -eq 0 ] && rs_copied && [ ! -e "$rel_mark" ] && ! grep -qF "上書きの途中で止まっています" <<<"$OUT"; then ok; else ng "rsync を流さずに落ちた次の回が、前の回が上書きの途中で止まったと取り違えた（rc=$RC）" "$OUT"; fi
# rsync を流した後（23 で落ち、見直すと一時フォルダが見えない）で、つなぎ直した後はずっと入れない: rsync を流したので、
# 最後が 86 でも up せず 503 のまま。印も残す
rs_fake 23 "$rs_rel"
rel_env "tar -xzf -|rsync -a|$mark_write|$mark_rm"
rel_go "$TMP/rs-fake"
if [ "$RC" -eq 86 ] && ! did_up && [ "$(cat "$rel_mark" 2>/dev/null)" = "$REV" ] && [ "$(cat "$TMP/maint" 2>/dev/null)" = "$REV" ] \
    && grep -qF "?? rsync が終了コード 23 で落ち、一時フォルダかアプリのフォルダが見えません。" <<<"$OUT" && [ "$(reconnect_lines)" -eq 5 ] \
    && grep -qF "!! 上書きを始めた後で落ちました。メンテナンスのまま（503）にしてあります。" <<<"$OUT" && ! grep -qF "上書きを始められませんでした" <<<"$OUT" \
    && ! grep -qF "$mark_rm" "$SSH_LOG" && release_removed; then ok; else ng "rsync を流した後に落ちたのに、up した・印を消した（rc=$RC）" "$OUT"; fi
# 一時フォルダはあるが、中身がそろっていない（送り終わりの印が無い・別の版・composer.json が無い）: 送り直す
# rel_partial <説明> <一時フォルダを作った後に流す文>
rel_partial() {
    rel_env "$REL_CHECK|rsync -a"
    mkdir -p "$rs_rel" && tar -xzf "$ART" -C "$rs_rel" && printf '%s\n' "$REV" >"$rs_rel/.uploaded" && bash -c "$2"
    export FAKE_SLEEP_NTH=1 FAKE_SLEEP_RUN="rm -rf '$rs_rel' && $rs_open"
    rel_go
    if [ "$RC" -eq 0 ] && rs_copied && [ "$(runs_of "tar -xzf -")" -eq 2 ] && [ "$(resend_lines)" -eq 1 ]; then ok; else ng "$1 なのに、送り直していない（rc=$RC）" "$OUT"; fi
}
rel_partial "送り終わりの印が無い（tar が途中で切られた写しかけ）" "rm -f '$rs_rel/.uploaded'"
rel_partial "送り終わりの印が別の版" "echo ffffffffffff >'$rs_rel/.uploaded'"
rel_partial "REVISION は版だが composer.json が無い" "rm -f '$rs_rel/composer.json'"
# 上書きの SSH から見た一時フォルダの中身がそろっていない（確かめた SSH とは別のホームの写しかけ）: rsync を流さずに 86 で返り、
# 上書きを始める前に落ちたと見て up し、印を消す。本番のファイルを --delete で消さない
rel_env "rsync -a|$mark_write|$mark_rm"
mkdir -p "$rs_rel" && tar -xzf "$ART" -C "$rs_rel" && touch "$TMP/rs/app/keep.txt"
rel_go
if [ "$RC" -eq 86 ] && did_up && [ -e "$TMP/rs/app/keep.txt" ] && [ ! -e "$TMP/rs/app/REVISION" ] && [ ! -e "$rel_mark" ] && [ ! -e "$TMP/maint" ] \
    && [ "$(grep -cF "の中身がそろっていません（送り終わりの印・REVISION・composer.json）。" <<<"$OUT")" -eq 6 ] && [ "$(reconnect_lines)" -eq 5 ] && [ ! -s "$SLEEP_LOG" ] \
    && grep -qF "本番は前の版のままです" <<<"$OUT" && grep -qF "この回が書いた印 $rel_mark を消しました" <<<"$OUT" \
    && ! grep -qF "上書きを始めた後で落ちました" <<<"$OUT"; then ok; else ng "上書きの SSH から一時フォルダの中身がそろっていないのに、rsync を流した・up していない（rc=$RC）" "$OUT"; fi
# 確かめの SSH が 1 回切られた（255）: 送り直さずに、つなぎ直して確かめ直す（送った後・上書きの直前の 2 か所）
for nth in 1 2; do
    drop_at "$REL_CHECK" once "$nth"
    if [ "$RC" -eq 0 ] && did_up && [ "$(runs_of "tar -xzf -")" -eq 1 ] && [ "$(runs_of "$REL_CHECK")" -eq 3 ] && [ "$(dropped_lines)" -eq 1 ] \
        && [ "$(release_waits)" -eq 0 ] && [ "$(resend_lines)" -eq 0 ]; then ok; else ng "確かめの SSH が $nth 本目で 1 回切られたのに、つなぎ直して確かめ直していない・送り直した（rc=$RC）" "$OUT"; fi
done
# 流す前からメンテナンスの回で、印を書けずに落ちた: up はしないが、この回が書いた印は消し、消したと出す
fail_at "$mark_write" 1 1
if [ "$RC" -ne 0 ] && ! did_up && grep -qF "$mark_rm" "$SSH_LOG" && grep -qF "この回が書いた印 /home/u/web/hirutasu/storage/framework/deploying を消しました" <<<"$OUT" \
    && grep -qF "流す前からメンテナンスでした" <<<"$OUT"; then ok; else ng "前からメンテナンスの回で印を書けずに落ちたのに、印を消さない・消したと出さない・up した（rc=$RC）" "$OUT"; fi
# 上書きの rsync の SSH の最中に TERM（Actions のキャンセル・時間切れ）が来た: rsync を流したかが分からないので up しない
# （一時フォルダが見えず、SSH の中で入り直しの 1 回目に寝た所で、deploy.sh（偽物の ssh の親）に TERM を送る）
rel_env "rsync -a"
# $SLEEP_PARENT は偽物の sleep の中で展開する
# shellcheck disable=SC2016
export FAKE_SLEEP_NTH=1 FAKE_SLEEP_RUN='kill -TERM "$(ps -o ppid= -p "$(ps -o ppid= -p "$SLEEP_PARENT" | tr -d " ")" | tr -d " ")"'
rel_go
if [ "$RC" -eq 143 ] && ! did_up && [ "$(cat "$TMP/maint" 2>/dev/null)" = "$REV" ] && ! grep -qF "$mark_rm" "$SSH_LOG" \
    && grep -qF "!! 上書きを始めた後で落ちました。メンテナンスのまま（503）にしてあります。" <<<"$OUT"; then ok; else ng "上書きの rsync の SSH の最中に TERM が来たのに up した・印を消した（rc=$RC）" "$OUT"; fi
rm -rf "$TMP/rs" "$TMP/rs-fake" "$TMP/maint"

# ── メンテナンスを解く artisan up のやり直し（2026-12-03 に up まで落ちて 503 のまま残った）────
# up_with <cmd の型> [N 回目の寝でフォルダが見えるようになる（空なら見えないまま）]:
# 型に当たる ssh だけ手元の bash で流す。上書き先は始めは無い。メンテナンスのままの印は $TMP/maint に書かせる
# up_env <cmd の型>: up_with の流す前の支度だけ
up_env() {
    set_env
    rm -rf "$TMP/vanish" "$TMP/maint"
    mkdir -p "$TMP/vanish"
    export DEPLOY_APP_DIR="$TMP/vanish/app" DEPLOY_PHP="$FAKE/php" FAKE_SSH_EXEC="$1" DEPLOY_MAINTENANCE_FILE="$TMP/maint"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
}
up_with() {
    up_env "$1"
    if [ -n "${2:-}" ]; then
        export FAKE_SLEEP_RUN="mkdir -p '$TMP/vanish/app'" FAKE_SLEEP_NTH="$2"
    fi
    run_deploy "$ART"
}
up_lines() { grep -cF "メンテナンスを解けませんでした（artisan up・終了コード 1）。10 秒あけてやり直します" <<<"$OUT"; }
# 3 回落ちてから通る: 10 秒ずつ 3 回やり直して開け、印を消して 0 で抜ける。メンテナンスのままの印は書かない
up_with "artisan up" 3
if [ "$RC" -eq 0 ] && [ "$(retry_sleeps)" -eq 3 ] && [ "$(up_lines)" -eq 3 ] && grep -qF "（3 / 60 回目）" <<<"$OUT" \
    && grep -qF "メンテナンスを解けました（やり直しの 3 回目）" <<<"$OUT" && [ ! -e "$TMP/maint" ] \
    && grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "up が 3 回落ちてから通るのに開けない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# ずっと落ちる: 10 秒ずつ 60 回（10 分）やり直してから落とし、手で up する手順とメンテナンスのままを出す。印は消さない
up_with "artisan up"
if [ "$RC" -ne 0 ] && [ "$(retry_sleeps)" -eq 60 ] && [ "$(up_lines)" -eq 60 ] && grep -qF "（60 / 60 回目）" <<<"$OUT" \
    && grep -qF "60 回やり直しても落ちました。上書き・migrate・キャッシュは済んでいます" <<<"$OUT" \
    && grep -qF "手で cd '$TMP/vanish/app' && '$FAKE/php' artisan up" <<<"$OUT" \
    && grep -qF "本番がメンテナンスのまま（503）残っています" <<<"$OUT" && [ "$(cat "$TMP/maint" 2>/dev/null)" = "$REV" ] \
    && [ "$(grep -cF "artisan up" "$SSH_LOG")" -eq 61 ] \
    && ! grep -qF "$mark_rm" "$SSH_LOG" && release_removed; then ok; else ng "up がずっと落ちるのに、60 回やり直していない・メンテナンスのままを出していない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 上書きの前（down）でフォルダに入れず落ちた: down は 3 回 × 6 回り（つなぎ直し）入り直し、その後の up は 60 回やり直す。
# 入り直しの途中（18 + 5 回目の寝）で見えるようになれば開け、メンテナンスのままの印は書かない
up_with "' artisan " 23
if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && [ "$(retry_sleeps)" -eq 23 ] && [ "$(retry_lines)" -eq 18 ] && [ "$(up_lines)" -eq 5 ] \
    && grep -qF "メンテナンスを解けました（やり直しの 5 回目）" <<<"$OUT" && [ ! -e "$TMP/maint" ] \
    && ! grep -qF "メンテナンスのまま" <<<"$OUT"; then ok; else ng "上書きの前に落ちた後、up をやり直して開けない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 見えないまま: up も 60 回やり直して落ち、手で up する手順とメンテナンスのままを出す
up_with "' artisan "
if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && [ "$(retry_sleeps)" -eq 78 ] && [ "$(up_lines)" -eq 60 ] \
    && grep -qF "artisan up も 60 回やり直して落ちました" <<<"$OUT" \
    && grep -qF "本番がメンテナンスのまま（503）残っています" <<<"$OUT" && [ "$(cat "$TMP/maint" 2>/dev/null)" = "$REV" ] \
    && release_removed; then ok; else ng "上書きの前に落ちた後、up がずっと落ちるのにメンテナンスのままを出していない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# up のやり直しの途中で TERM（Actions のキャンセル・時間切れ）が来ても、メンテナンスのままの印は残る
# （印はメンテナンスに入るときに書く）。上書きの前に落ちた後の up（on_exit の中）と、上書きの後の up の 2 か所で見る
# term_in_up <cmd の型> <TERM を送る寝の回目>
term_in_up() {
    up_env "$1"
    # $SLEEP_PARENT は偽物の sleep の中で展開する
    # shellcheck disable=SC2016
    export FAKE_SLEEP_RUN='kill -TERM "$SLEEP_PARENT"' FAKE_SLEEP_NTH="$2"
    run_deploy "$ART"
}
# 上書きの前（down）で落ち、on_exit の up のやり直しの 3 回目（18 + 3 回目の寝）で TERM
term_in_up "' artisan " 21
if [ "$RC" -eq 143 ] && ! grep -qF "rsync" "$SSH_LOG" && [ "$(retry_sleeps)" -eq 21 ] && [ "$(up_lines)" -eq 3 ] \
    && [ "$(cat "$TMP/maint" 2>/dev/null)" = "$REV" ] && ! grep -qF "メンテナンスを解けました" <<<"$OUT"; then ok; else ng "on_exit の up のやり直しの途中で TERM が来て、メンテナンスのままの印が残らない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 上書きの後の up のやり直しの 3 回目で TERM: on_exit が手で up する手順を出し、印は残る
term_in_up "artisan up" 3
if [ "$RC" -eq 143 ] && [ "$(retry_sleeps)" -eq 3 ] && [ "$(up_lines)" -eq 3 ] && [ "$(cat "$TMP/maint" 2>/dev/null)" = "$REV" ] \
    && grep -qF "本番がメンテナンスのまま（503）残っています" <<<"$OUT" \
    && ! grep -qF "$mark_rm" "$SSH_LOG"; then ok; else ng "上書きの後の up のやり直しの途中で TERM が来て、メンテナンスのままの印が残らない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 上書きの後に落ちてわざと開けないとき（migrate）も、メンテナンスのままの印を書く
fail_at "artisan migrate --force"
export DEPLOY_MAINTENANCE_FILE="$TMP/maint"
rm -f "$TMP/maint"
run_deploy "$ART"
if [ "$RC" -ne 0 ] && ! did_up && [ "$(cat "$TMP/maint" 2>/dev/null)" = "$REV" ]; then ok; else ng "migrate で落ちてメンテナンスのままなのに印を書いていない（rc=$RC）" "$OUT"; fi
# うまくいけば印を書かない
set_env
export DEPLOY_MAINTENANCE_FILE="$TMP/maint" FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
rm -f "$TMP/maint"
run_deploy "$ART"
if [ "$RC" -eq 0 ] && [ ! -e "$TMP/maint" ] && ! grep -qF "メンテナンスのまま" <<<"$OUT"; then ok; else ng "うまくいったのにメンテナンスのままの印を書いた（rc=$RC）" "$OUT"; fi
rm -rf "$TMP/vanish" "$TMP/maint"

# ── 2 回目以降も、上書き先が昼タスか（composer.json の name）を確かめる ─────
# same_app <説明> <composer.json の中身（空ならファイルを置かない）> <0 なら進む・1 なら止める> [1 なら印あり]
same_app() {
    local what="$1" json="$2" want="$3"
    set_env
    rm -rf "$TMP/same" && mkdir -p "$TMP/same/app"
    [ -z "$json" ] || printf '%s\n' "$json" >"$TMP/same/app/composer.json"
    export DEPLOY_APP_DIR="$TMP/same/app" FAKE_SSH_EXEC="hirutasu/hirutasu" FAKE_SSH_DEPLOYING="${4:-0}"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
    if [ "$want" -eq 0 ]; then
        if [ "$RC" -eq 0 ] && grep -qF "artisan down" "$SSH_LOG"; then ok; else ng "$what: 昼タスなのに止まった（rc=$RC）" "$OUT"; fi
    else
        if [ "$RC" -ne 0 ] && ! grep -qF "artisan down" "$SSH_LOG" && ! grep -qF "tar -xzf -" "$SSH_LOG" && ! grep -qF "rsync" "$SSH_LOG" \
            && grep -qF "hirutasu/hirutasu ではありません" <<<"$OUT"; then ok; else ng "$what: 昼タスでないのに down の前に止まらない（rc=$RC）" "$OUT"; fi
    fi
}
same_app "name が hirutasu/hirutasu" '{
    "name": "hirutasu/hirutasu",
    "type": "project"
}' 0
same_app "name が別の Laravel" '{
    "name": "laravel/laravel",
    "type": "project"
}' 1
# name が違うときは、つなぎ直さずにすぐ止める
if [ ! -s "$SLEEP_LOG" ] && [ "$(grep -cF "hirutasu/hirutasu" "$SSH_LOG")" -eq 1 ] && [ "$(reconnect_lines)" -eq 0 ] && [ "$(diag_lines)" -eq 0 ] \
    && grep -qF "終了コード 1）" <<<"$OUT"; then ok; else ng "name が違うのに、つなぎ直した・すぐ止まらない" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
same_app "name が似た別の物" '{
    "name": "hirutasu/hirutasu-old"
}' 1
same_app "composer.json が無い" "" 1
# フォルダに入れたのに読めないときは、そのたびに様子を出して SSH をつなぎ直す（6 回りとも読めなければ止める・1 本の SSH の中では読み直さない）
if [ ! -s "$SLEEP_LOG" ] && [ "$(grep -cF "の composer.json を読めません（終了コード 2）" <<<"$OUT")" -eq 6 ] \
    && [ "$(reconnect_lines)" -eq 5 ] && [ "$(diag_lines)" -eq 6 ] && [ "$(grep -cF "hirutasu/hirutasu" "$SSH_LOG")" -eq 6 ] \
    && grep -qF "終了コード 86）" <<<"$OUT"; then ok; else ng "composer.json を読めないのに、つなぎ直していない・様子を出していない" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# same_vanish [見える寝の回目（空なら見えないまま）] : 上書き先のフォルダが SSH から見えない（2026-12-06 08:39 は 1 本の SSH の中で 3 分読めず止まった）。
# 見える寝で、name が hirutasu/hirutasu の composer.json の入ったフォルダが見えるようになる
same_vanish() {
    set_env
    rm -rf "$TMP/same" && mkdir -p "$TMP/same"
    printf '{\n    "name": "hirutasu/hirutasu"\n}\n' >"$TMP/same/ok.json"
    export DEPLOY_APP_DIR="$TMP/same/app" FAKE_SSH_EXEC="hirutasu/hirutasu"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    [ -z "${1:-}" ] || export FAKE_SLEEP_RUN="mkdir -p '$TMP/same/app' && cp '$TMP/same/ok.json' '$TMP/same/app/composer.json'" FAKE_SLEEP_NTH="$1"
    run_deploy "$ART"
}
# 2 回目のつなぎ直しの 1 回目の寝（7 回目）の後に見える: 先へ進み、最後まで通す
same_vanish 7
if [ "$RC" -eq 0 ] && grep -qF "artisan down" "$SSH_LOG" && grep -qF "rsync -a" "$SSH_LOG" && [ "$(retry_sleeps)" -eq 7 ] \
    && [ "$(reconnect_lines)" -eq 2 ] && [ "$(diag_lines)" -eq 2 ] && [ "$(grep -cF "hirutasu/hirutasu" "$SSH_LOG")" -eq 3 ] \
    && grep -qF "に入れました（入り直しの 1 回目）" <<<"$OUT"; then ok; else ng "composer.json がつなぎ直しの 2 回目の後に読めたのに止まった（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 6 回りとも見えない: 入り直し 18 回・つなぎ直し 5 回・様子 6 回の後に、down も送りも上書きもせずに止まる
same_vanish
if [ "$RC" -ne 0 ] && ! grep -qF "artisan down" "$SSH_LOG" && ! grep -qF "tar -xzf -" "$SSH_LOG" && ! grep -qF "rsync" "$SSH_LOG" \
    && [ "$(retry_sleeps)" -eq 18 ] && [ "$(reconnect_lines)" -eq 5 ] && [ "$(diag_lines)" -eq 6 ] && [ "$(grep -cF "hirutasu/hirutasu" "$SSH_LOG")" -eq 6 ] \
    && grep -qF "終了コード 86）" <<<"$OUT" && [ ! -e "$TMP/same/app" ]; then ok; else ng "composer.json が 6 回りとも見えないのに、止まらない・down した・上書きした（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 印がある回は、写しかけで composer.json がまだ無くても REVISION があれば進む
same_app "印あり・composer.json が無い・REVISION が無い" "" 1 1
set_env
export DEPLOY_APP_DIR="$TMP/same/app" FAKE_SSH_EXEC="hirutasu/hirutasu" FAKE_SSH_DEPLOYING=1
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
touch "$TMP/same/app/REVISION"
run_deploy "$ART"
if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG"; then ok; else ng "印あり・REVISION ありで止まった（rc=$RC）" "$OUT"; fi
# 印が無い回は、REVISION だけでは進まない
set_env
export DEPLOY_APP_DIR="$TMP/same/app" FAKE_SSH_EXEC="hirutasu/hirutasu"
run_deploy "$ART"
if [ "$RC" -ne 0 ] && ! grep -qF "artisan down" "$SSH_LOG"; then ok; else ng "印が無いのに REVISION だけで進んだ（rc=$RC）" "$OUT"; fi
rm -rf "$TMP/same"
# 確かめる SSH が通らなくても止める
fail_at "hirutasu/hirutasu" 255
if [ "$RC" -ne 0 ] && ! grep -qF "artisan down" "$SSH_LOG"; then ok; else ng "昼タスかを確かめられないのに down した（rc=$RC）" "$(cat "$SSH_LOG")"; fi

# 初めて置く（artisan が無い）: down と待ちをせず上書きし、その後に down する
fail_at "test -f '/home/u/web/hirutasu/artisan'" 1
unset FAKE_SSH_FAIL
log="$(cat "$SSH_LOG")"
OUT="$log"
n_guard="$(line_of "mindepth")"
n_rsync="$(line_of "rsync -a")"
n_down="$(line_of "artisan down")"
n_migrate="$(line_of "artisan migrate --force")"
if [ "$RC" -eq 0 ] && ! grep -qF "queue:restart" <<<"$log" && [ "$n_guard" -gt 0 ] && [ "$n_rsync" -gt "$n_guard" ] && [ "$n_down" -gt "$n_rsync" ] && [ "$n_migrate" -gt "$n_down" ]; then ok; else ng "初めて置くときの順が違う（rc=$RC）" "$log"; fi

# 初めて置くとき、上書きの rsync が落ちても up しない（まだ down もしていない）。一時フォルダは消す
fail_at "test -f '/home/u/web/hirutasu/artisan'" 1
export FAKE_SSH_FAIL="rsync -a"
run_deploy "$ART"
if [ "$RC" -ne 0 ] && ! did_up && grep -qF "上書きを始めた後で落ちました" <<<"$OUT" && release_removed; then ok; else ng "初めて置くとき、rsync で落ちて up した・一時フォルダを消していない（rc=$RC）" "$OUT"; fi

# 初めて置くときの守りを、手元のフォルダで本当に流す
# first_guard <説明> <0 なら rsync する・1 なら止める> [1 なら印あり] : $TMP/first/app を上書き先にする
first_guard() {
    local what="$1" want="$2"
    set_env
    export DEPLOY_APP_DIR="$TMP/first/app" FAKE_SSH_FAIL="/app/artisan'" FAKE_SSH_EXEC="mindepth|hirutasu/hirutasu" FAKE_SSH_DEPLOYING="${3:-0}"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
    if [ "$want" -eq 0 ]; then
        if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG"; then ok; else ng "$what: 上書きしてよいのに止まった（rc=$RC）" "$OUT"; fi
    else
        if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "' artisan " "$SSH_LOG" && grep -qF "DEPLOY_APP_DIR" <<<"$OUT" \
            && release_removed; then ok; else ng "$what: 知らない物があるのに上書きした・一時フォルダを消していない（rc=$RC）" "$OUT"; fi
    fi
}
rm -rf "$TMP/first" && mkdir -p "$TMP/first"
first_guard "上書き先が無い" 0
mkdir -p "$TMP/first/app"
first_guard "上書き先が空" 0
mkdir -p "$TMP/first/app/storage/logs" "$TMP/first/app/public/css" && touch "$TMP/first/app/.env" "$TMP/first/app/public/index.php" "$TMP/first/app/public/css/a.css"
first_guard "上書き先が .env・storage・public だけ" 0
touch "$TMP/first/app/.bash_history"
first_guard "上書き先に隠しファイルがある" 1
if grep -qF "./.bash_history" <<<"$OUT"; then ok; else ng "知らない物の名前を出していない" "$OUT"; fi
rm "$TMP/first/app/.bash_history" && mkdir "$TMP/first/app/web"
first_guard "上書き先に知らないフォルダがある" 1
rm -rf "$TMP/first/app" && touch "$TMP/first/app"
first_guard "上書き先がファイル" 1
rm -f "$TMP/first/app" && ln -s "$TMP/first/nowhere" "$TMP/first/app"
first_guard "上書き先が壊れたリンク" 1
rm -f "$TMP/first/app"
# 前の回の写しかけ（artisan はまだ無い）: 印があり、成果物の印があれば守りを通す
mkdir -p "$TMP/first/app/app" "$TMP/first/app/bootstrap" "$TMP/first/app/storage/framework"
touch "$TMP/first/app/.env" "$TMP/first/app/storage/framework/deploying"
first_guard "写しかけ・印あり・成果物の印なし" 1 1
first_guard "写しかけ・印なし" 1 0
touch "$TMP/first/app/REVISION"
first_guard "写しかけ・印なし・REVISION あり" 1 0
first_guard "写しかけ・印あり・REVISION あり" 0 1
if grep -qF "写しかけです" <<<"$OUT" && ! grep -qF "mindepth" "$SSH_LOG"; then ok; else ng "写しかけのとき、守りを通したと出していない・守りを流した" "$OUT"; fi
rm -f "$TMP/first/app/REVISION"
printf '{\n    "name": "hirutasu/hirutasu"\n}\n' >"$TMP/first/app/composer.json"
first_guard "写しかけ・印あり・composer.json の name が hirutasu/hirutasu" 0 1
first_guard "写しかけ・印なし・composer.json の name が hirutasu/hirutasu" 1 0
printf '{\n    "name": "laravel/laravel"\n}\n' >"$TMP/first/app/composer.json"
first_guard "写しかけ・印あり・composer.json の name が別" 1 1
rm -rf "$TMP/first/app"
# 印はあるのに、成果物の印を見る SSH からだけ上書き先が見えない: 「上書き先が無い」と取り違えて守りを通さず、
# 入り直し・つなぎ直してから見る。6 回りとも入れなければ上書きせずに止める
first_vanish() {
    set_env
    rm -rf "$TMP/first" && mkdir -p "$TMP/first"
    export DEPLOY_APP_DIR="$TMP/first/app" FAKE_SSH_FAIL="/app/artisan'" FAKE_SSH_EXEC="mindepth|hirutasu/hirutasu" FAKE_SSH_DEPLOYING=1
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    [ -z "${1:-}" ] || export FAKE_SLEEP_RUN="mkdir -p '$TMP/first/app' && touch '$TMP/first/app/REVISION'" FAKE_SLEEP_NTH="$1"
    run_deploy "$ART"
}
first_vanish
if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "mindepth" "$SSH_LOG" && ! grep -qF "' artisan " "$SSH_LOG" \
    && [ "$(retry_sleeps)" -eq 18 ] && [ "$(reconnect_lines)" -eq 5 ] && [ "$(diag_lines)" -eq 6 ] \
    && grep -qF "成果物の印があるかを確かめられませんでした（終了コード 86）" <<<"$OUT" && release_removed; then ok; else ng "印あり・上書き先が見えないのに、守りへ回った・上書きした（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
# 1 回目のつなぎ直しの 1 回目の寝（4 回目）の後に見える: 写しかけと見て守りを通し、上書きする
first_vanish 4
if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG" && ! grep -qF "mindepth" "$SSH_LOG" && grep -qF "写しかけです" <<<"$OUT" \
    && [ "$(reconnect_lines)" -eq 1 ]; then ok; else ng "印あり・上書き先がつなぎ直した後に見えたのに、上書きしない（rc=$RC）" "$OUT"$'\n'"sleep: $(cat "$SLEEP_LOG")"; fi
rm -rf "$TMP/first"

# ── build.sh ────────────────────────────────────────────────────────
# 使い捨てのリポジトリに build.sh を置いて流す（このリポジトリの履歴は使わない）
REPO="$TMP/repo"
mkdir -p "$REPO/scripts/deploy" "$REPO/tests/Unit" "$REPO/.github/workflows" "$REPO/docs" "$REPO/.claude" "$REPO/storage/app" "$REPO/app"
cp "$BUILD" "$REPO/scripts/deploy/build.sh"
echo '<?php' >"$REPO/artisan"
echo '{}' >"$REPO/composer.json"
echo '<?php' >"$REPO/app/A.php"
echo x >"$REPO/tests/Unit/XTest.php"
echo x >"$REPO/.github/workflows/ci.yml"
echo x >"$REPO/docs/a.md"
echo x >"$REPO/.claude/settings.json"
echo x >"$REPO/storage/app/photo.jpg"
echo 'APP_KEY=committed-by-mistake' >"$REPO/.env"
# 本番で読まない物（入れない）と、本番で読む物（残す）
mkdir -p "$REPO/docker/app" "$REPO/cron" "$REPO/tools/format"
for f in CLAUDE.md README.md compose.yaml docker/app/Dockerfile tools/format/package.json tools/format/format.sh phpunit.xml phpstan.neon pint.json phpcs.xml composer-dependency-analyser.php .env.example .editorconfig .gitleaks.toml; do
    echo x >"$REPO/$f"
done
echo '* text=auto' >"$REPO/.gitattributes"
echo '/vendor' >"$REPO/.gitignore"
echo '{}' >"$REPO/composer.lock"
echo '#!/bin/sh' >"$REPO/cron/schedule.sh"
git -C "$REPO" init -q
git -C "$REPO" add -f .
git -C "$REPO" -c user.email=t@example.com -c user.name=t commit -q -m init
echo 'dirty' >"$REPO/untracked.txt"
echo '<?php // dirty' >"$REPO/app/A.php"
want_rev="$(git -C "$REPO" rev-parse --short=12 HEAD)"

: >"$DOCKER_LOG"
OUT="$(bash "$REPO/scripts/deploy/build.sh" HEAD "$TMP/out.tar.gz" 2>&1)"
RC=$?
if [ "$RC" -eq 0 ] && [ -f "$TMP/out.tar.gz" ]; then ok; else ng "build.sh が落ちた（rc=$RC）" "$OUT"; fi
list="$(tar -tzf "$TMP/out.tar.gz" 2>/dev/null)"
# 成果物の ./ は 755（rsync -a がアプリのフォルダに写すため）
top="$(tar -tvzf "$TMP/out.tar.gz" 2>/dev/null | head -n 1)"
if [[ "$top" == drwxr-xr-x*" ./" ]]; then ok; else ng "成果物の ./ が 755 でない" "$top"; fi
got_rev="$(tar -xzOf "$TMP/out.tar.gz" ./REVISION 2>/dev/null)"
if [ "$got_rev" = "$want_rev" ]; then ok; else ng "REVISION が違う（期待 $want_rev・実際 $got_rev）"; fi
for want in ./artisan ./composer.json ./composer.lock ./cron/schedule.sh ./app/A.php ./vendor/autoload.php; do
    if grep -qxF "$want" <<<"$list"; then ok; else ng "成果物に $want が無い" "$list"; fi
done
for unwanted in './tests/' './.github/' './docs/' './.claude/' './storage/' './.env' './untracked.txt'; do
    if ! grep -qF -- "$unwanted" <<<"$list"; then ok; else ng "成果物に $unwanted が入っている" "$list"; fi
done
for unwanted in ./CLAUDE.md ./README.md ./compose.yaml ./docker/ ./scripts/ ./tools/ ./phpunit.xml ./phpstan.neon ./pint.json ./phpcs.xml ./composer-dependency-analyser.php ./.env.example ./.editorconfig ./.gitattributes ./.gitignore ./.gitleaks.toml; do
    if ! grep -qxF -- "$unwanted" <<<"$list"; then ok; else ng "成果物に本番で読まない $unwanted が入っている" "$list"; fi
done
if [ "$(tar -xzOf "$TMP/out.tar.gz" ./app/A.php)" = '<?php' ]; then ok; else ng "作業ツリーの変更が成果物に入った"; fi
if grep -F 'compose run' "$DOCKER_LOG" | grep -qF 'composer install --no-dev --optimize-autoloader --no-interaction'; then ok; else ng "composer install の引数が違う" "$(cat "$DOCKER_LOG")"; fi

if ! bash "$REPO/scripts/deploy/build.sh" no-such-ref "$TMP/x.tar.gz" >/dev/null 2>&1 && [ ! -f "$TMP/x.tar.gz" ]; then ok; else ng "無いコミットで止まらない"; fi
if ! bash "$REPO/scripts/deploy/build.sh" --help "$TMP/x.tar.gz" >/dev/null 2>&1; then ok; else ng "- で始まるコミットで止まらない"; fi
if ! bash "$REPO/scripts/deploy/build.sh" HEAD >/dev/null 2>&1; then ok; else ng "出力を渡さないのに止まらない"; fi

echo "PASS $pass / FAIL $fail"
[ "$fail" -eq 0 ]
