#!/usr/bin/env bash
# scripts/deploy/build.sh と deploy.sh の試験。
#
# 本番にも SSH にも触らない。ssh・curl・sleep・docker・ps は、一時フォルダに置いた偽物を PATH の頭に置いて差し替える。
# 偽物の ssh は、受けたコマンドを記録して 0 を返す（FAKE_SSH_FAIL に当たるコマンドだけ FAKE_SSH_RC で落ちる。
# FAKE_SSH_FAIL_NTH を渡すと、当たる N 回目から落ちる）。
# storage/framework/down があるかの問いには、FAKE_SSH_DOWN=1 のときだけ 0（もう down）を返す。
# storage/framework/deploying（上書きの途中の印）があるかの問いには、FAKE_SSH_DEPLOYING=1 のときだけ 0 を返す。
# FAKE_SSH_EXEC に当たるコマンドは、手元の bash で本当に流す（待ちと初回の守りの中身を確かめるため）。
# 偽物の ps は FAKE_PS_OUT を出す。FAKE_PS_FAIL_FROM を渡すと、その回から非 0 で落ちる。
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
export FAIL_COUNT="$TMP/fail-count" PS_COUNT="$TMP/ps-count"

cat >"$FAKE/ssh" <<'EOF'
#!/usr/bin/env bash
cmd="${*: -1}"
printf '%s\n' "$cmd" >>"$SSH_LOG"
printf '%s\n' "$*" >>"$SSH_ARGS_LOG"
case "$cmd" in *"tar -xzf -"*) cat >/dev/null ;; esac
if [ -n "${FAKE_SSH_FAIL:-}" ] && [[ "$cmd" == *"$FAKE_SSH_FAIL"* ]]; then
    n=$(($(cat "$FAIL_COUNT" 2>/dev/null || echo 0) + 1))
    echo "$n" >"$FAIL_COUNT"
    if [ "$n" -ge "${FAKE_SSH_FAIL_NTH:-1}" ]; then
        exit "${FAKE_SSH_RC:-1}"
    fi
fi
if [ -n "${FAKE_SSH_EXEC:-}" ] && [[ "$cmd" == *"$FAKE_SSH_EXEC"* ]]; then
    bash -c "$cmd"
    exit
fi
if [[ "$cmd" == "test -f "*"/storage/framework/down'" ]] && [ "${FAKE_SSH_DOWN:-0}" != 1 ]; then
    exit 1
fi
if [[ "$cmd" == "test -f "*"/storage/framework/deploying'" ]] && [ "${FAKE_SSH_DEPLOYING:-0}" != 1 ]; then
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

printf '#!/usr/bin/env bash\nexit 0\n' >"$FAKE/sleep"

cat >"$FAKE/ps" <<'EOF'
#!/usr/bin/env bash
n=$(($(cat "$PS_COUNT" 2>/dev/null || echo 0) + 1))
echo "$n" >"$PS_COUNT"
if [ -n "${FAKE_PS_FAIL_FROM:-}" ] && [ "$n" -ge "$FAKE_PS_FAIL_FROM" ]; then
    exit 1
fi
printf '%s\n' "${FAKE_PS_OUT-bash}"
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
ART="$TMP/art.tar.gz"
mkdir -p "$TMP/art"
printf '%s\n' "$REV" >"$TMP/art/REVISION"
tar -C "$TMP/art" -czf "$ART" .

set_env() {
    export DEPLOY_SSH_HOST=ssh.example.test
    export DEPLOY_SSH_PORT=2222
    export DEPLOY_SSH_USER=deploy-user
    export DEPLOY_APP_DIR=/home/u/web/hirutasu
    export DEPLOY_PHP=/usr/local/php/8.5/bin/php
    export APP_URL=https://hirutasu.example.test
    unset DEPLOY_SSH_KEY_FILE DEPLOY_KNOWN_HOSTS_FILE FAKE_SSH_FAIL FAKE_SSH_RC FAKE_SSH_FAIL_NTH FAKE_SSH_DOWN FAKE_SSH_DEPLOYING FAKE_SSH_EXEC FAKE_PS_OUT FAKE_PS_FAIL_FROM FAKE_CURL_BODY FAKE_CURL_CODE
}

# run_deploy <引数…>: 出力を $OUT、終了コードを $RC に入れる。ssh の記録は毎回空にする
run_deploy() {
    : >"$SSH_LOG"
    : >"$SSH_ARGS_LOG"
    rm -f "$FAIL_COUNT" "$PS_COUNT"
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
    "tar -xzf - -C '/home/u/web/hirutasu-release-$REV'"
    "artisan down"
    "rm -f '/home/u/web/hirutasu'/bootstrap/cache/config.php"
    "artisan config:cache"
    "artisan queue:restart"
    "ps -u"
    ">'/home/u/web/hirutasu/storage/framework/deploying'"
    "rsync -a --delete"
    "rm -f '/home/u/web/hirutasu'/bootstrap/cache/*.php"
    "artisan config:cache"
    "artisan migrate --force"
    "artisan route:cache"
    "artisan view:cache"
    "artisan up"
    "rm -f '/home/u/web/hirutasu/storage/framework/deploying'"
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
bad_artisan="$(printf '%s\n' "$OUT" | grep -F 'artisan ' | grep '^ssh>' | grep -vF "cd '/home/u/web/hirutasu' && '/usr/local/php/8.5/bin/php' artisan ")"
if [ -z "$bad_artisan" ]; then ok; else ng "artisan を 8.5 の絶対パスで呼んでいない行がある" "$bad_artisan"; fi

# down に --render を付けない。オプションはコマンド名の後ろ（artisan の直後は - で始めない）
if ! grep -qF -- '--render' <<<"$OUT"; then ok; else ng "down に --render が付いている"; fi
if ! grep -qE "artisan +-" <<<"$OUT"; then ok; else ng "artisan の直後にオプションがある"; fi
if grep -qE "artisan down$" <<<"$OUT"; then ok; else ng "down の行の形が違う" "$OUT"; fi

# 上書きの rsync は .env と storage/ を除き、--delete でも消さない
rsync_line="$(printf '%s\n' "$OUT" | grep -F 'rsync ')"
for want in "--delete" "--exclude=/.env" "--filter='protect /.env'" "--exclude=/storage/" "--filter='protect /storage/'" "'/home/u/web/hirutasu-release-$REV/' '/home/u/web/hirutasu/'"; do
    if grep -qF -- "$want" <<<"$rsync_line"; then ok; else ng "rsync に $want が無い" "$rsync_line"; fi
done

# 待ちは最大 180 秒
if grep -F 'ps -u' <<<"$OUT" | grep -qF -- '-gt 180'; then ok; else ng "待ちの上限が 180 秒でない" "$OUT"; fi
# 待ちの正規表現は、ps の中の自分の行（コマンドの文字列そのもの）に当たらない
pattern="$(printf '%s\n' "$OUT" | grep -F 'ps -u' | sed -nE "s/.*grep -Eq '([^']*)'.*/\1/p")"
if [ -n "$pattern" ] && ! grep -qE -- "$pattern" <<<"$OUT"; then ok; else ng "待ちの正規表現が自分の行に当たる（$pattern）"; fi
for proc in "/usr/local/php/8.5/bin/php artisan hirutasu:close-orders" "/usr/local/php/8.5/bin/php artisan queue:work --stop-when-empty" "sh -c '/usr/local/php/8.5/bin/php' 'artisan' hirutasu:x"; do
    if grep -qE -- "$pattern" <<<"$proc"; then ok; else ng "待ちの正規表現が「$proc」に当たらない"; fi
done
if ! grep -qE -- "$pattern" <<<"/usr/local/php/8.5/bin/php artisan schedule:list"; then ok; else ng "待ちの正規表現が別のコマンドに当たる"; fi

# ── 偽物の ssh で本当に流す: うまくいくとき ─────────────────────────
set_env
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":false}"
run_deploy "$ART"
if [ "$RC" -eq 0 ]; then ok; else ng "うまくいくはずが落ちた（rc=$RC）" "$OUT"; fi
if [ "$(tail -n 1 "$SSH_LOG")" = "rm -rf '/home/u/web/hirutasu-release-$REV'" ]; then ok; else ng "最後に一時フォルダを消していない" "$(cat "$SSH_LOG")"; fi
args="$(head -n 1 "$SSH_ARGS_LOG")"
for want in "-p 2222" "BatchMode=yes" "StrictHostKeyChecking=yes" "deploy-user@ssh.example.test"; do
    if grep -qF -- "$want" <<<"$args"; then ok; else ng "ssh の引数に $want が無い" "$args"; fi
done

# 印を上書きの直前に書き、up の後に消す
log="$(cat "$SSH_LOG")"
OUT="$log"
n_mark="$(line_of ">'/home/u/web/hirutasu/storage/framework/deploying'")"
n_rsync="$(line_of "rsync -a")"
n_up="$(line_of "artisan up")"
n_unmark="$(line_of "rm -f '/home/u/web/hirutasu/storage/framework/deploying'")"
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
if [ "$(tail -n 1 "$SSH_LOG")" = "rm -rf '/home/u/web/hirutasu-release-$REV'" ]; then ok; else ng "/health が違うとき、up の後に余計な ssh を打った" "$(cat "$SSH_LOG")"; fi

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
release_rm="rm -rf '/home/u/web/hirutasu-release-$REV'"
# 落ちたときも、一時フォルダを最後に消す
release_removed() { [ "$(tail -n 1 "$SSH_LOG")" = "$release_rm" ]; }

# migrate が落ちたら up しない
fail_at "artisan migrate --force"
if [ "$RC" -ne 0 ] && ! did_up && grep -qF "migrate:status" <<<"$OUT" && grep -qF "migrate:rollback" <<<"$OUT"; then ok; else ng "migrate が落ちたのに up した・手順を出していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
if release_removed; then ok; else ng "migrate が落ちたとき、一時フォルダを消していない" "$(cat "$SSH_LOG")"; fi

# 待ちきれなければ、上書きせずに up して非 0
fail_at "ps -u"
if [ "$RC" -ne 0 ] && did_up && ! grep -qF "rsync" "$SSH_LOG"; then ok; else ng "待ちきれないとき、上書きせずに up していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi

# 上書きの前の段で落ちたら up して非 0。一時フォルダも消す
for step in "bootstrap/cache/config.php" "artisan config:cache" "artisan queue:restart" "storage/framework' && printf"; do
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

# ── 待ちの中身を本当に流す（偽物の ps）──────────────────────────────
# wait_with <説明> <期待: ok / busy / noproc> : 待ちの ssh だけ手元の bash で流す
wait_with() {
    local what="$1" want="$2"
    FAKE_SSH_EXEC="ps -u" run_deploy "$ART"
    case "$want" in
        ok)
            if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG"; then ok; else ng "$what: 止まっているのに先へ進まない（rc=$RC）" "$OUT"; fi
            ;;
        busy)
            if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && did_up && grep -qF "180 秒待っても" <<<"$OUT"; then ok; else ng "$what: 待ちきれないのに上書きした・up していない（rc=$RC）" "$OUT"; fi
            ;;
        noproc)
            if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && did_up && grep -qF "プロセスを確かめられない" <<<"$OUT"; then ok; else ng "$what: ps が動かないのに上書きした・up していない（rc=$RC）" "$OUT"; fi
            ;;
    esac
}
set_env
export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
wait_with "ps に artisan が無い" ok
FAKE_PS_OUT="/usr/local/php/8.5/bin/php artisan queue:work --stop-when-empty" wait_with "queue:work が動き続ける" busy
FAKE_PS_FAIL_FROM=1 wait_with "待つ前に ps が落ちる" noproc
FAKE_PS_OUT="" wait_with "ps が何も返さない" noproc
# 1 回目は動いているのが見え、ループの中の 2 回目で ps が落ちる
FAKE_PS_OUT="/usr/local/php/8.5/bin/php artisan hirutasu:close-orders" FAKE_PS_FAIL_FROM=2 wait_with "ループの中で ps が落ちる" noproc
if [ "$(cat "$PS_COUNT" 2>/dev/null)" = "2" ]; then ok; else ng "ループの中の ps を呼んでいない（ps の回数 $(cat "$PS_COUNT" 2>/dev/null)）"; fi

# 流す前からメンテナンス（前の回の migrate が落ちた）なら、migrate の前の段で落ちても up しない
for step in "artisan config:cache" "artisan queue:restart" "ps -u" "rsync -a"; do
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
mark_rm="rm -f '/home/u/web/hirutasu/storage/framework/deploying'"
mark_write=">'/home/u/web/hirutasu/storage/framework/deploying'"
# 印が無い回で上書きの前に落ちたら、印を書かずに up する
fail_at "artisan queue:restart"
if [ "$RC" -ne 0 ] && did_up && ! grep -qF "$mark_write" "$SSH_LOG"; then ok; else ng "印が無い回で上書きの前に落ちたのに、印を書いた・up していない（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# 印がある回は、上書きの前（送る・down・設定・待ち・印を書く）で落ちても up しない。手順を出す。
# 印があって down のファイルが無い形（初めて置く途中で止まった次の回）もこれで見る
for step in "tar -xzf -" "artisan down" "artisan config:cache" "artisan queue:restart" "ps -u" "$mark_write"; do
    set_env
    export FAKE_SSH_DEPLOYING=1 FAKE_SSH_FAIL="$step"
    run_deploy "$ART"
    if [ "$RC" -ne 0 ] && ! did_up && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "$mark_rm" "$SSH_LOG" \
        && grep -qF "上書きの途中で止まっていました" <<<"$OUT" && grep -qF "migrate:status" <<<"$OUT" && release_removed; then ok; else ng "印があるのに「$step」で落ちて up した・印を消した・手順を出していない（rc=$RC）" "$OUT"; fi
done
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
if [ "$RC" -ne 0 ] && did_up && grep -qF "手で消してください" <<<"$OUT"; then ok; else ng "印を消せないのに 0 で抜けた（rc=$RC）" "$OUT"; fi
# 印かを確かめる SSH が通らなければ、送る前に止める
fail_at "storage/framework/deploying'" 255
if [ "$RC" -ne 0 ] && ! grep -qF "tar -xzf -" "$SSH_LOG" && ! grep -qF "' artisan " "$SSH_LOG"; then ok; else ng "印かを確かめられないのに先へ進んだ（rc=$RC）" "$(cat "$SSH_LOG")"; fi
# down の前（送る段）で落ちたら、down も up もしない
fail_at "tar -xzf -"
if [ "$RC" -ne 0 ] && ! grep -qF "' artisan " "$SSH_LOG"; then ok; else ng "送る段で落ちたのに artisan を呼んだ（rc=$RC）" "$(cat "$SSH_LOG")"; fi

# SSH が通らない（255）なら、初めて置くと取り違えずに止める
fail_at "test -f '/home/u/web/hirutasu/artisan'" 255
if [ "$RC" -ne 0 ] && [ "$(wc -l <"$SSH_LOG")" -eq 1 ]; then ok; else ng "SSH が通らないのに先へ進んだ（rc=$RC）" "$(cat "$SSH_LOG")"; fi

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
# first_guard <説明> <0 なら rsync する・1 なら止める> : $TMP/first/app を上書き先にする
first_guard() {
    local what="$1" want="$2"
    set_env
    export DEPLOY_APP_DIR="$TMP/first/app" FAKE_SSH_FAIL="/app/artisan'" FAKE_SSH_EXEC="mindepth"
    export FAKE_CURL_BODY="{\"status\":\"ok\",\"revision\":\"$REV\",\"launched\":true}"
    run_deploy "$ART"
    if [ "$want" -eq 0 ]; then
        if [ "$RC" -eq 0 ] && grep -qF "rsync -a" "$SSH_LOG"; then ok; else ng "$what: 上書きしてよいのに止まった（rc=$RC）" "$OUT"; fi
    else
        if [ "$RC" -ne 0 ] && ! grep -qF "rsync" "$SSH_LOG" && ! grep -qF "' artisan " "$SSH_LOG" && grep -qF "DEPLOY_APP_DIR" <<<"$OUT" \
            && [ "$(tail -n 1 "$SSH_LOG")" = "rm -rf '$TMP/first/app-release-$REV'" ]; then ok; else ng "$what: 知らない物があるのに上書きした・一時フォルダを消していない（rc=$RC）" "$OUT"; fi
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
for want in ./artisan ./composer.json ./app/A.php ./vendor/autoload.php ./scripts/deploy/build.sh; do
    if grep -qxF "$want" <<<"$list"; then ok; else ng "成果物に $want が無い" "$list"; fi
done
for unwanted in './tests/' './.github/' './docs/' './.claude/' './storage/' './.env' './untracked.txt'; do
    if ! grep -qF -- "$unwanted" <<<"$list"; then ok; else ng "成果物に $unwanted が入っている" "$list"; fi
done
if [ "$(tar -xzOf "$TMP/out.tar.gz" ./app/A.php)" = '<?php' ]; then ok; else ng "作業ツリーの変更が成果物に入った"; fi
if grep -F 'compose run' "$DOCKER_LOG" | grep -qF 'composer install --no-dev --optimize-autoloader --no-interaction'; then ok; else ng "composer install の引数が違う" "$(cat "$DOCKER_LOG")"; fi

if ! bash "$REPO/scripts/deploy/build.sh" no-such-ref "$TMP/x.tar.gz" >/dev/null 2>&1 && [ ! -f "$TMP/x.tar.gz" ]; then ok; else ng "無いコミットで止まらない"; fi
if ! bash "$REPO/scripts/deploy/build.sh" --help "$TMP/x.tar.gz" >/dev/null 2>&1; then ok; else ng "- で始まるコミットで止まらない"; fi
if ! bash "$REPO/scripts/deploy/build.sh" HEAD >/dev/null 2>&1; then ok; else ng "出力を渡さないのに止まらない"; fi

echo "PASS $pass / FAIL $fail"
[ "$fail" -eq 0 ]
