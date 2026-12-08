#!/usr/bin/env bash
# scripts/deploy/deploy-window.sh の試験。
#
# 今の時刻は DEPLOY_WINDOW_NOW（UNIX 時刻の秒）で渡す。
# sleep と date は、一時フォルダに置いた偽物を PATH の頭に置いて差し替える。
# 偽物の sleep は、待つ秒を記録してすぐ抜ける。偽物の date は FAKE_DATE_NOW を出す。
# 窓の始まりの前の余白は 10 分（JST 11:20 から待つ）。
# 窓を変えた形（0 時をまたぐ窓・続く窓・形の違う窓）は、スクリプトの写しの窓の一覧を書き換えて試す。
# 店の締切の時刻（DEPLOY_CUTOFF_TIMES）は、呼ぶときに env で渡す（D-67・C-9）。
# 締切の時刻を本番から読む scripts/deploy/cutoff-times.sh も、偽物の ssh で試す（最後の節）。
#
# 実行: bash tests/deploy/test-deploy-window.sh

set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WINDOW="$ROOT/scripts/deploy/deploy-window.sh"
CUTOFFS="$ROOT/scripts/deploy/cutoff-times.sh"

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
# 偽物の ssh は、FAKE_SSH_RCS（空白で区切った終了コードの並び・呼ぶたびに頭から 1 つ使う・尽きたら 0）で落ち、
# 0 のときは FAKE_SSH_OUT を出す。呼ばれた数を SSH_COUNT に数える
export SSH_COUNT="$TMP/ssh.count"
cat >"$FAKE/ssh" <<'EOF'
#!/usr/bin/env bash
n=$(($(cat "$SSH_COUNT" 2>/dev/null || echo 0) + 1))
echo "$n" >"$SSH_COUNT"
read -r -a rcs <<<"${FAKE_SSH_RCS:-}"
rc="${rcs[$((n - 1))]:-0}"
[ "$rc" -ne 0 ] || printf '%s' "${FAKE_SSH_OUT:-}"
exit "$rc"
EOF
chmod +x "$FAKE"/*
export PATH="$FAKE:$PATH"
# 外から渡された値で試験の結果を変えない
unset DEPLOY_CUTOFF_TIMES DEPLOY_CUTOFF_FIRST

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

# with_windows <名前> <窓の一覧（bash の並びの中身）>: 窓の一覧だけを書き換えた写しを作り、そのパスを COPY に置く。
# $(...) の中で呼ばない（書き換えに失敗したときの exit 1 で試験を止めるため）
with_windows() {
    COPY="$TMP/$1.sh"
    sed "s/^readonly WINDOWS=(.*)\$/readonly WINDOWS=($2)/" "$WINDOW" >"$COPY"
    if ! grep -qxF "readonly WINDOWS=($2)" "$COPY"; then
        echo "ABORT: 窓の一覧を書き換えられませんでした（$1）" >&2
        exit 1
    fi
}

# ── 既定の窓（JST 11:30〜12:30・前の余白 10 分で 11:20 から待つ） ──
if grep -qxF 'readonly WINDOWS=("11:30-12:30")' "$WINDOW"; then ok; else ng "既定の窓が 11:30〜12:30 でない"; fi
if grep -qxF "readonly MARGIN_SECONDS=\$((10 * 60))" "$WINDOW"; then ok; else ng "窓の前の余白が 10 分でない"; fi

expect_go "余白の前（11:00）" "$WINDOW" "$(jst '2026-12-01 11:00:00')"
if grep -qF '前の余白 10 分を含む）の外' <<<"$OUT"; then ok; else ng "出すときに余白を含めた窓の外と出さない" "$OUT"; fi
expect_go "余白の前の境目（11:19:59）" "$WINDOW" "$(jst '2026-12-01 11:19:59')"
expect_wait "余白の始め（11:20）" "$WINDOW" "$(jst '2026-12-01 11:20:00')" 4200
if grep -qF 'JST 12:30 まで 70 分待ちます' <<<"$OUT"; then ok; else ng "余白の中で窓の終わりまで待つと出さない" "$OUT"; fi
expect_wait "余白の終わりの直前（11:29:59）" "$WINDOW" "$(jst '2026-12-01 11:29:59')" 3601
expect_wait "窓の始め（11:30）" "$WINDOW" "$(jst '2026-12-01 11:30:00')" 3600
expect_wait "窓の中（12:00）" "$WINDOW" "$(jst '2026-12-01 12:00:00')" 1800
if grep -qF 'JST 12:00' <<<"$OUT" && grep -qF 'JST 12:30 まで 30 分待ちます' <<<"$OUT"; then ok; else ng "待つときに今と待ち終わりの時刻（JST）を出さない" "$OUT"; fi
expect_wait "窓の終わりの直前（12:29:59）" "$WINDOW" "$(jst '2026-12-01 12:29:59')" 1
expect_go "窓の後の境目（12:30）" "$WINDOW" "$(jst '2026-12-01 12:30:00')"

# ── JST に直してから比べる ──
# UTC 02:45 の日は JST でも同じ日の 11:45（窓の中）
expect_wait "UTC の 02:45（JST 11:45）" "$WINDOW" "$(utc '2026-11-30 02:45:00')" 2700
# UTC の 11:45 は JST 20:45。UTC のまま比べると窓の中に見えるが、JST では外
expect_go "UTC 11:45（JST 20:45）" "$WINDOW" "$(utc '2026-11-30 11:45:00')"

# ── 0 時をまたぐ窓（23:45〜00:15・余白で 23:35 から待つ） ──
with_windows midnight '"23:45-00:15"'
MIDNIGHT="$COPY"
expect_go "またぐ窓の余白の前（23:34:59）" "$MIDNIGHT" "$(jst '2026-12-01 23:34:59')"
expect_wait "またぐ窓の余白の始め（23:35）" "$MIDNIGHT" "$(jst '2026-12-01 23:35:00')" 2400
expect_wait "またぐ窓の始め（23:45）" "$MIDNIGHT" "$(jst '2026-12-01 23:45:00')" 1800
expect_wait "またぐ窓の 0 時の前（23:59:59）" "$MIDNIGHT" "$(jst '2026-12-01 23:59:59')" 901
expect_wait "またぐ窓の 0 時ちょうど" "$MIDNIGHT" "$(jst '2026-12-02 00:00:00')" 900
expect_wait "またぐ窓の 0 時の後（00:10）" "$MIDNIGHT" "$(jst '2026-12-02 00:10:00')" 300
expect_go "またぐ窓の後（00:15）" "$MIDNIGHT" "$(jst '2026-12-02 00:15:00')"

# ── 余白だけが 0 時をまたぐ窓（00:05〜00:30・余白で前の日の 23:55 から待つ） ──
with_windows margin-midnight '"00:05-00:30"'
MARGIN_MIDNIGHT="$COPY"
expect_go "余白がまたぐ窓の前（23:54:59）" "$MARGIN_MIDNIGHT" "$(jst '2026-12-01 23:54:59')"
expect_wait "余白がまたぐ窓の余白の始め（23:55）" "$MARGIN_MIDNIGHT" "$(jst '2026-12-01 23:55:00')" 2100
expect_wait "余白がまたぐ窓の 0 時ちょうど" "$MARGIN_MIDNIGHT" "$(jst '2026-12-02 00:00:00')" 1800
expect_go "余白がまたぐ窓の後（00:30）" "$MARGIN_MIDNIGHT" "$(jst '2026-12-02 00:30:00')"

# ── 待ちの上限（90 分） ──
# 続く窓は続けて待つ。11:44:59 から 13:15 までは 90 分と 1 秒で上限を越える
with_windows chained '"11:30-12:30" "12:30-13:15"'
CHAINED="$COPY"
expect_wait "ちょうど 90 分（11:45 から）" "$CHAINED" "$(jst '2026-12-01 11:45:00')" 5400
expect_stop "90 分を 1 秒越える（11:44:59 から）" "$CHAINED" "$(jst '2026-12-01 11:44:59')"
if grep -qF '90 分より長く' <<<"$OUT"; then ok; else ng "上限を越えたときに理由を出さない" "$OUT"; fi
expect_wait "続く窓の 2 つ目の中（12:45）" "$CHAINED" "$(jst '2026-12-01 12:45:00')" 1800
# 1 日じゅう窓のとき（並びを回り続けない）
with_windows allday '"00:00-12:00" "12:00-00:00"'
expect_stop "1 日じゅう窓" "$COPY" "$(jst '2026-12-01 09:00:00')"

# ── 店の締切の時刻から作る窓（DEPLOY_CUTOFF_TIMES・前後 30 分・前の余白 10 分） ──
# 17:00 → 16:30〜17:30 の窓。余白で 16:20 から待つ。既定の窓（11:30〜12:30）も残る
export DEPLOY_CUTOFF_TIMES="17:00"
expect_go "締切の窓の余白の前（16:19:59）" "$WINDOW" "$(jst '2026-12-01 16:19:59')"
expect_wait "締切の窓の余白の始め（16:20）" "$WINDOW" "$(jst '2026-12-01 16:20:00')" 4200
expect_wait "締切の窓の終わりの直前（17:29:59）" "$WINDOW" "$(jst '2026-12-01 17:29:59')" 1
expect_go "締切の窓の後（17:30）" "$WINDOW" "$(jst '2026-12-01 17:30:00')"
expect_wait "締切を渡しても既定の窓は残る（12:00）" "$WINDOW" "$(jst '2026-12-01 12:00:00')" 1800
# 重なる窓（17:00 と 17:30 → 16:20〜18:00 が続く）。空白と改行の区切りを混ぜる
DEPLOY_CUTOFF_TIMES="$(printf ' 17:30\n17:00 ')"
expect_wait "重なる窓は後ろの窓の終わりまで待つ（17:00）" "$WINDOW" "$(jst '2026-12-01 17:00:00')" 3600
expect_wait "重なる窓でちょうど 90 分（16:30）" "$WINDOW" "$(jst '2026-12-01 16:30:00')" 5400
expect_stop "重なる窓で 90 分を越える（16:29:59）" "$WINDOW" "$(jst '2026-12-01 16:29:59')"
# 既定の窓と重なる（12:30 → 11:50〜13:00）
DEPLOY_CUTOFF_TIMES="12:30"
expect_wait "既定の窓と重なる締切（12:00 から 13:00 まで）" "$WINDOW" "$(jst '2026-12-01 12:00:00')" 3600
# 0 時をまたぐ締切（23:50 → 23:20〜00:20・余白で 23:10 から待つ）
DEPLOY_CUTOFF_TIMES="23:50"
expect_go "またぐ締切の余白の前（23:09:59）" "$WINDOW" "$(jst '2026-12-01 23:09:59')"
expect_wait "またぐ締切の余白の始め（23:10）" "$WINDOW" "$(jst '2026-12-01 23:10:00')" 4200
expect_wait "またぐ締切の 0 時の後（00:10）" "$WINDOW" "$(jst '2026-12-02 00:10:00')" 600
expect_go "またぐ締切の窓の後（00:20）" "$WINDOW" "$(jst '2026-12-02 00:20:00')"
# 空なら既定の窓だけ
DEPLOY_CUTOFF_TIMES=""
expect_go "締切が空なら既定の窓の外は出す（17:00）" "$WINDOW" "$(jst '2026-12-01 17:00:00')"
# 形の違う値は、窓の外の時刻でも待たずに止める
for bad in "17:0" "24:00" "7:00" "17:00-18:00" "17:00 x" "*"; do
    DEPLOY_CUTOFF_TIMES="$bad"
    expect_stop "締切の時刻の形が違う（$bad）" "$WINDOW" "$(jst '2026-12-01 09:00:00')"
done
if grep -qF '締切の時刻の形が違います' <<<"$OUT"; then ok; else ng "締切の時刻の形が違うときに理由を出さない" "$OUT"; fi
unset DEPLOY_CUTOFF_TIMES

# ── 今の時刻の取り方 ──
# DEPLOY_WINDOW_NOW が無ければ date +%s を使う
FAKE_DATE_NOW="$(jst '2026-12-01 12:15:00')" run "$WINDOW" ""
if [ "$RC" -eq 0 ] && [ "$SLEPT" = 900 ]; then ok; else ng "DEPLOY_WINDOW_NOW が無いときに date の時刻を使わない（rc=$RC・sleep=$SLEPT）" "$OUT"; fi

# ── 止まる形 ──
expect_stop "時刻が数でない" "$WINDOW" "abc"
expect_stop "時刻の頭に 0（8 進と読まない）" "$WINDOW" "0$(jst '2026-12-01 11:00:00')"
expect_stop "時刻が負" "$WINDOW" "-1"
expect_stop "引数を渡した" "$WINDOW" "$(jst '2026-12-01 11:00:00')" extra
with_windows bad-hour '"25:00-01:00"'
expect_stop "窓の時刻の形が違う（25:00）" "$COPY" "$(jst '2026-12-01 11:00:00')"
with_windows bad-shape '"11:30"'
expect_stop "窓の形が違う（終わりが無い）" "$COPY" "$(jst '2026-12-01 11:00:00')"
with_windows bad-same '"11:30-11:30"'
expect_stop "窓の始めと終わりが同じ" "$COPY" "$(jst '2026-12-01 11:00:00')"
# 窓（23 時間 50 分）と余白（10 分）でちょうど 1 日。余白を引いた始めが終わりに重なる
with_windows bad-margin '"00:00-23:50"'
expect_stop "窓と余白で 1 日になる" "$COPY" "$(jst '2026-12-01 23:55:00')"
if grep -qF '1 日を越えます' <<<"$OUT"; then ok; else ng "窓と余白で 1 日を越えるときに理由を出さない" "$OUT"; fi
# 1 分短ければ通る（23:49〜23:50 の 1 分だけが外）
with_windows ok-margin '"00:00-23:49"'
expect_go "窓と余白で 1 日に 1 分足りない（23:49 は外）" "$COPY" "$(jst '2026-12-01 23:49:00')"

# ── 締切の時刻を本番から読む（cutoff-times.sh・偽物の ssh） ──
export DEPLOY_SSH_HOST=example.invalid DEPLOY_SSH_PORT=2222 DEPLOY_SSH_USER=deploy DEPLOY_APP_DIR=/home/deploy/web/hirutasu DEPLOY_PHP=/usr/local/php/8.5/bin/php

# read_cutoffs <偽物の ssh の終了コードの並び> <ssh の出力>: OUT（stdout）・ERR・RC・SLEPT・CALLS（ssh を呼んだ数）を置く
read_cutoffs() {
    : >"$SLEEP_LOG"
    rm -f "$SSH_COUNT"
    OUT="$(FAKE_SSH_RCS="$1" FAKE_SSH_OUT="$2" bash "$CUTOFFS" 2>"$TMP/err")"
    RC=$?
    ERR="$(cat "$TMP/err")"
    SLEPT="$(cat "$SLEEP_LOG")"
    CALLS="$(cat "$SSH_COUNT" 2>/dev/null || echo 0)"
}

read_cutoffs "" "$(printf '11:00\n17:30')"
if [ "$RC" -eq 0 ] && [ "$OUT" = "times=11:00 17:30" ] && [ "$CALLS" = 1 ]; then ok; else ng "読めた時刻を times= の 1 行で出さない（rc=$RC・out=$OUT）" "$ERR"; fi
read_cutoffs "" ""
if [ "$RC" -eq 0 ] && [ "$OUT" = "times=" ]; then ok; else ng "時刻が無いときに times= を出さない（rc=$RC・out=$OUT）" "$ERR"; fi
# 124 は timeout が 1 本の上限で切ったとき
read_cutoffs "255 124 0" "17:00"
if [ "$RC" -eq 0 ] && [ "$OUT" = "times=17:00" ] && [ "$SLEPT" = "$(printf '10\n10')" ]; then ok; else ng "落ちた後に 10 秒あけて読み直さない（rc=$RC・out=$OUT・sleep=$SLEPT）" "$ERR"; fi
read_cutoffs "255 255 255 255" ""
if [ "$RC" -ne 0 ] && [ -z "$OUT" ] && [ "$CALLS" = 4 ]; then ok; else ng "4 回読めないときに止まらない（rc=$RC・out=$OUT・ssh=$CALLS 回）" "$ERR"; fi
read_cutoffs "" "$(printf '17:00\nPHP Warning: x')"
if [ "$RC" -ne 0 ] && [ -z "$OUT" ] && [ "$CALLS" = 4 ] && ! grep -qF 'Warning' <<<"$ERR"; then ok; else ng "形の違う出力を渡すか、中身を出す（rc=$RC・out=$OUT・ssh=$CALLS 回）" "$ERR"; fi
# artisan が見えない（#first）のは読めないと見て、読み直してから止まる（フォルダが一時的に見えない SSH で既定の窓に落とさない）
read_cutoffs "" "#first"
if [ "$RC" -ne 0 ] && [ -z "$OUT" ] && [ "$CALLS" = 4 ]; then ok; else ng "artisan が見えないのに既定の窓で進む（rc=$RC・out=$OUT・ssh=$CALLS 回）" "$ERR"; fi
# 初めて置く回だけ、DEPLOY_CUTOFF_FIRST=1 で既定の窓だけで進む
DEPLOY_CUTOFF_FIRST=1 read_cutoffs "" "#first"
if [ "$RC" -eq 0 ] && [ "$OUT" = "times=" ] && [ "$CALLS" = 1 ]; then ok; else ng "DEPLOY_CUTOFF_FIRST=1 で artisan が無いときに既定の窓だけで進まない（rc=$RC・out=$OUT）" "$ERR"; fi
DEPLOY_CUTOFF_FIRST=yes read_cutoffs "" "#first"
if [ "$RC" -ne 0 ] && [ "$CALLS" = 0 ]; then ok; else ng "DEPLOY_CUTOFF_FIRST が 1 でも空でもないのに SSH を打つ（rc=$RC・ssh=$CALLS 回）" "$ERR"; fi
# コマンドが無い版（artisan が 1 で落ちる）も読めない扱い。既定の窓で進まず、読み直してから止める（PR-B で抜け道を外した）
read_cutoffs "1 1 1 1" ""
if [ "$RC" -ne 0 ] && [ -z "$OUT" ] && [ "$CALLS" = 4 ]; then ok; else ng "コマンドが無い版で止まらない（rc=$RC・out=$OUT・ssh=$CALLS 回）" "$ERR"; fi
DEPLOY_APP_DIR="" read_cutoffs "" "17:00"
if [ "$RC" -ne 0 ] && [ "$CALLS" = 0 ]; then ok; else ng "宛先が無いのに SSH を打つ（rc=$RC・ssh=$CALLS 回）" "$ERR"; fi

echo "PASS $pass / FAIL $fail"
[ "$fail" -eq 0 ]
