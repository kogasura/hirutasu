#!/usr/bin/env bash
# scripts/deploy/deploy-window.sh の試験。
#
# 今の時刻は DEPLOY_WINDOW_NOW（UNIX 時刻の秒）で渡す。
# sleep と date は、一時フォルダに置いた偽物を PATH の頭に置いて差し替える。
# 偽物の sleep は、待つ秒を記録してすぐ抜ける。偽物の date は FAKE_DATE_NOW を出す。
# 窓を変えた形（0 時をまたぐ窓・続く窓・形の違う窓）は、スクリプトの写しの窓の一覧を書き換えて試す。
#
# 実行: bash tests/deploy/test-deploy-window.sh

set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WINDOW="$ROOT/scripts/deploy/deploy-window.sh"

TMP=$(mktemp -d)
[ -d "$TMP" ] || { echo "ABORT: mktemp -d がフォルダを返しませんでした（$TMP）" >&2; exit 1; }
trap 'rm -rf "$TMP"' EXIT

# 時刻を作るのに本物の date を使う（PATH を差し替える前に取る）
REAL_DATE="$(command -v date)"
FAKE="$TMP/bin"
mkdir -p "$FAKE"
export SLEEP_LOG="$TMP/sleep.log"

cat >"$FAKE/sleep" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$SLEEP_LOG"
EOF
cat >"$FAKE/date" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "${FAKE_DATE_NOW:?}"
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

# JST の "YYYY-MM-DD HH:MM:SS" を UNIX 時刻の秒にする
jst() {
    "$REAL_DATE" -u -d "$1 +0900" +%s
}

# UTC の "YYYY-MM-DD HH:MM:SS" を UNIX 時刻の秒にする
utc() {
    "$REAL_DATE" -u -d "$1 +0000" +%s
}

# run <スクリプト> <今（UNIX 時刻の秒・空なら渡さない）> [引数...]
# OUT・RC・SLEPT（sleep に渡した秒・呼ばれなければ空）を置く
run() {
    local script="$1" now="$2"
    shift 2
    : >"$SLEEP_LOG"
    if [ -n "$now" ]; then
        OUT="$(DEPLOY_WINDOW_NOW="$now" bash "$script" "$@" 2>&1)"
    else
        OUT="$(env -u DEPLOY_WINDOW_NOW bash "$script" "$@" 2>&1)"
    fi
    RC=$?
    SLEPT="$(cat "$SLEEP_LOG")"
}

# expect_go <説明> <スクリプト> <今>: 待たずに 0 で抜ける
expect_go() {
    run "$2" "$3"
    if [ "$RC" -eq 0 ] && [ -z "$SLEPT" ]; then ok; else ng "$1: 待たずに出すはず（rc=$RC・sleep=$SLEPT）" "$OUT"; fi
}

# expect_wait <説明> <スクリプト> <今> <待つ秒>: その秒だけ待ってから 0 で抜ける
expect_wait() {
    run "$2" "$3"
    if [ "$RC" -eq 0 ] && [ "$SLEPT" = "$4" ]; then ok; else ng "$1: $4 秒待って出すはず（rc=$RC・sleep=$SLEPT）" "$OUT"; fi
}

# expect_stop <説明> <スクリプト> <今> [引数...]: 待たずに非 0 で止まる
expect_stop() {
    local desc="$1" script="$2" now="$3"
    shift 3
    run "$script" "$now" "$@"
    if [ "$RC" -ne 0 ] && [ -z "$SLEPT" ]; then ok; else ng "$desc: 待たずに止まるはず（rc=$RC・sleep=$SLEPT）" "$OUT"; fi
}

# with_windows <名前> <窓の一覧（bash の並びの中身）>: 窓の一覧だけを書き換えた写しを作り、そのパスを出す
with_windows() {
    local copy="$TMP/$1.sh"
    sed "s/^readonly WINDOWS=(.*)\$/readonly WINDOWS=($2)/" "$WINDOW" >"$copy"
    if ! grep -qxF "readonly WINDOWS=($2)" "$copy"; then
        echo "ABORT: 窓の一覧を書き換えられませんでした（$1）" >&2
        exit 1
    fi
    echo "$copy"
}

# ── 既定の窓（JST 11:30〜12:30） ──
if grep -qxF 'readonly WINDOWS=("11:30-12:30")' "$WINDOW"; then ok; else ng "既定の窓が 11:30〜12:30 でない"; fi

expect_go "窓の前（11:00）" "$WINDOW" "$(jst '2026-12-01 11:00:00')"
expect_go "窓の前の境目（11:29:59）" "$WINDOW" "$(jst '2026-12-01 11:29:59')"
expect_wait "窓の始め（11:30）" "$WINDOW" "$(jst '2026-12-01 11:30:00')" 3600
expect_wait "窓の中（12:00）" "$WINDOW" "$(jst '2026-12-01 12:00:00')" 1800
expect_wait "窓の終わりの直前（12:29:59）" "$WINDOW" "$(jst '2026-12-01 12:29:59')" 1
expect_go "窓の後の境目（12:30）" "$WINDOW" "$(jst '2026-12-01 12:30:00')"
expect_go "窓の後（15:00）" "$WINDOW" "$(jst '2026-12-01 15:00:00')"

run "$WINDOW" "$(jst '2026-12-01 12:00:00')"
if grep -qF 'JST 12:00' <<<"$OUT" && grep -qF 'JST 12:30 まで 30 分待ちます' <<<"$OUT"; then ok; else ng "待つときに今と待ち終わりの時刻（JST）を出さない" "$OUT"; fi

# ── JST と UTC で日付が違う境目 ──
# UTC 02:45 の日は JST でも同じ日の 11:45（窓の中）
expect_wait "UTC の 02:45（JST 11:45）" "$WINDOW" "$(utc '2026-11-30 02:45:00')" 2700
# UTC 15:00 は JST の次の日の 0 時
expect_go "JST の 0 時（UTC 15:00）" "$WINDOW" "$(jst '2026-12-01 00:00:00')"
expect_go "JST の 23:59:59" "$WINDOW" "$(jst '2026-12-01 23:59:59')"
# UTC の 23:30 は JST の次の日の 08:30（UTC の時刻のまま比べると窓の外・JST でも窓の外）
expect_go "UTC 23:30（JST 08:30）" "$WINDOW" "$(utc '2026-11-30 23:30:00')"
# UTC の 11:45 は JST 20:45。UTC のまま比べると窓の中に見えるが、JST では外
expect_go "UTC 11:45（JST 20:45）" "$WINDOW" "$(utc '2026-11-30 11:45:00')"

# ── 0 時をまたぐ窓（23:45〜00:15） ──
MIDNIGHT="$(with_windows midnight '"23:45-00:15"')"
expect_go "またぐ窓の前（23:44:59）" "$MIDNIGHT" "$(jst '2026-12-01 23:44:59')"
expect_wait "またぐ窓の始め（23:45）" "$MIDNIGHT" "$(jst '2026-12-01 23:45:00')" 1800
expect_wait "またぐ窓の 0 時の前（23:59:59）" "$MIDNIGHT" "$(jst '2026-12-01 23:59:59')" 901
expect_wait "またぐ窓の 0 時ちょうど" "$MIDNIGHT" "$(jst '2026-12-02 00:00:00')" 900
expect_wait "またぐ窓の 0 時の後（00:10）" "$MIDNIGHT" "$(jst '2026-12-02 00:10:00')" 300
expect_go "またぐ窓の後（00:15）" "$MIDNIGHT" "$(jst '2026-12-02 00:15:00')"

# ── 待ちの上限（90 分） ──
# 続く窓は続けて待つ。11:30 から 13:15 までは 105 分で上限を越える
CHAINED="$(with_windows chained '"11:30-12:30" "12:30-13:15"')"
expect_stop "90 分を越える（11:30 から 105 分）" "$CHAINED" "$(jst '2026-12-01 11:30:00')"
run "$CHAINED" "$(jst '2026-12-01 11:30:00')"
if grep -qF '90 分より長く' <<<"$OUT"; then ok; else ng "上限を越えたときに理由を出さない" "$OUT"; fi
expect_wait "ちょうど 90 分（11:45 から）" "$CHAINED" "$(jst '2026-12-01 11:45:00')" 5400
expect_stop "90 分を 1 秒越える（11:44:59 から）" "$CHAINED" "$(jst '2026-12-01 11:44:59')"
expect_wait "続く窓の 2 つ目の中（12:45）" "$CHAINED" "$(jst '2026-12-01 12:45:00')" 1800
# 1 日じゅう窓のとき（並びを回り続けない）
ALLDAY="$(with_windows allday '"00:00-12:00" "12:00-00:00"')"
expect_stop "1 日じゅう窓" "$ALLDAY" "$(jst '2026-12-01 09:00:00')"

# ── 今の時刻の取り方 ──
# DEPLOY_WINDOW_NOW が無ければ date +%s を使う
FAKE_DATE_NOW="$(jst '2026-12-01 12:15:00')" run "$WINDOW" ""
if [ "$RC" -eq 0 ] && [ "$SLEPT" = 900 ]; then ok; else ng "DEPLOY_WINDOW_NOW が無いときに date の時刻を使わない（rc=$RC・sleep=$SLEPT）" "$OUT"; fi
FAKE_DATE_NOW="$(jst '2026-12-01 10:00:00')" run "$WINDOW" ""
if [ "$RC" -eq 0 ] && [ -z "$SLEPT" ]; then ok; else ng "date の時刻が窓の外なのに待つ（rc=$RC・sleep=$SLEPT）" "$OUT"; fi

# ── 止まる形 ──
expect_stop "時刻が数でない" "$WINDOW" "abc"
expect_stop "時刻の頭に 0（8 進と読まない）" "$WINDOW" "0$(jst '2026-12-01 11:00:00')"
expect_stop "時刻が負" "$WINDOW" "-1"
expect_stop "引数を渡した" "$WINDOW" "$(jst '2026-12-01 11:00:00')" extra
expect_stop "窓の時刻の形が違う（25:00）" "$(with_windows bad-hour '"25:00-01:00"')" "$(jst '2026-12-01 11:00:00')"
expect_stop "窓の形が違う（終わりが無い）" "$(with_windows bad-shape '"11:30"')" "$(jst '2026-12-01 11:00:00')"
expect_stop "窓の始めと終わりが同じ" "$(with_windows bad-same '"11:30-11:30"')" "$(jst '2026-12-01 11:00:00')"

echo "PASS $pass / FAIL $fail"
[ "$fail" -eq 0 ]
