#!/usr/bin/env bash
# scripts/deploy/already-tested.sh の試験。
#
# 一時フォルダに git のリポジトリを作り、出すコミット（マージの形）を置く。GitHub には触らない。
# gh は偽物を PATH の頭に置いて差し替える。偽物は受けた引数を記録し、API の道ごとに一時フォルダのファイルを返す
# （pulls.json・commit-<sha>.json・compare.json・runs.json）。
# <名前>.rc があれば、本物の gh api が HTTP のエラーでするように、答えの本文（ここでは通る形の JSON）を出してから
# その終了コードで落ちる（本文が読めても、終了コードで回す側に倒すかを確かめるため）。
# 手元の git の設定（署名・hook など）を読まない。jq と timeout が要る（runner には入っている）。
#
# 実行: bash tests/deploy/test-already-tested.sh

set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TESTED="$ROOT/scripts/deploy/already-tested.sh"

command -v jq >/dev/null || { echo "ABORT: jq がありません" >&2; exit 1; }

TMP=$(mktemp -d)
[ -d "$TMP" ] || { echo "ABORT: mktemp -d がフォルダを返しませんでした（$TMP）" >&2; exit 1; }
trap 'rm -rf "$TMP"' EXIT

export GIT_CONFIG_GLOBAL=/dev/null
export GIT_CONFIG_NOSYSTEM=1
export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.invalid
export GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.invalid

FAKE="$TMP/bin"
API="$TMP/api"
mkdir -p "$FAKE" "$API"
export FAKE_API="$API" GH_LOG="$TMP/gh.log"

cat >"$FAKE/gh" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$GH_LOG"
[ "${1:-}" = api ] || exit 9
case "${2:-}" in
    */commits/*/pulls) name=pulls ;;
    */git/commits/*) name="commit-${2##*/}" ;;
    */compare/*) name=compare ;;
    */actions/workflows/*/runs\?*) name=runs ;;
    *) exit 9 ;;
esac
[ ! -f "$FAKE_API/$name.json" ] || cat "$FAKE_API/$name.json"
if [ -f "$FAKE_API/$name.rc" ]; then
    echo "gh: HTTP 502" >&2
    exit "$(cat "$FAKE_API/$name.rc")"
fi
EOF
chmod +x "$FAKE/gh"
export PATH="$FAKE:$PATH"

REPO_NAME=kogasura/hirutasu
REPO="$TMP/repo"
git init -q -b main "$REPO" || { echo "ABORT: git init が落ちました" >&2; exit 1; }
cd "$REPO" || exit 1

# 前の main → PR の先頭 → 出すコミット（PR の先頭と同じツリーを、前の main の上に置く＝--squash の形）
printf 'a\n' >a.txt
git add a.txt || { echo "ABORT: 足せませんでした" >&2; exit 1; }
git commit -q -m base || { echo "ABORT: コミットできませんでした" >&2; exit 1; }
BASE="$(git rev-parse HEAD)"
printf 'b\n' >>a.txt
git commit -q -am head || { echo "ABORT: コミットできませんでした" >&2; exit 1; }
HEAD_SHA="$(git rev-parse HEAD)"
HEAD_TREE="$(git rev-parse "HEAD^{tree}")"
SHA="$(git commit-tree -p "$BASE" -m squash "$HEAD_TREE")" || { echo "ABORT: commit-tree が落ちました" >&2; exit 1; }
OTHER_TREE="$(git rev-parse "$BASE^{tree}")"

pass=0
fail=0
ok() { pass=$((pass + 1)); }
ng() {
    fail=$((fail + 1))
    printf 'FAIL  %s\n' "$1"
    [ -z "${2:-}" ] || printf '%s\n' "$2" | head -20 | sed 's/^/      /'
}

# pulls <merge_commit_sha> <merged_at（JSON）> <head.sha> [<base.ref>]
pulls() {
    printf '[{"number":1,"merged_at":%s,"merge_commit_sha":"%s","base":{"ref":"%s"},"head":{"sha":"%s"}}]\n' \
        "$2" "$1" "${4:-main}" "$3" >"$API/pulls.json"
}

# commit_json <sha> <tree> [<1 つ目の親>]
commit_json() {
    printf '{"sha":"%s","tree":{"sha":"%s"},"parents":[{"sha":"%s"}]}\n' "$1" "$2" "${3:-$BASE}" >"$API/commit-$1.json"
}

# ci_run [<event>] [<head_sha>] [<status>] [<conclusion（JSON）>]: CI の実行 1 つの JSON を出す
ci_run() {
    printf '{"event":"%s","head_sha":"%s","status":"%s","conclusion":%s}' \
        "${1:-pull_request}" "${2:-$HEAD_SHA}" "${3:-completed}" "${4:-\"success\"}"
}

# runs <total_count> <実行（JSON）...>
runs() {
    local total="$1"
    shift
    local IFS=,
    printf '{"total_count":%s,"workflow_runs":[%s]}\n' "$total" "$*" >"$API/runs.json"
}

# 通る形の答えに戻す
reset_api() {
    rm -f "$API"/*
    : >"$GH_LOG"
    pulls "$SHA" '"2026-12-07T00:00:00Z"' "$HEAD_SHA"
    commit_json "$HEAD_SHA" "$HEAD_TREE"
    commit_json "$SHA" "$HEAD_TREE"
    printf '{"status":"ahead","ahead_by":1,"behind_by":0}\n' >"$API/compare.json"
    runs 1 "$(ci_run)"
}

# run <引数...>: OUT（標準出力）・ERR（標準エラー）・RC を置く
run() {
    OUT="$(bash "$TESTED" "$@" 2>"$TMP/err")"
    RC=$?
    ERR="$(cat "$TMP/err")"
}

# expect <説明> <true|false> [<イベント> <repo> <sha>]
expect() {
    local desc="$1" want="$2"
    shift 2
    if [ "$#" -eq 0 ]; then set -- push "$REPO_NAME" "$SHA"; fi
    run "$@"
    if [ "$RC" -eq 0 ] && [ "$OUT" = "skip=$want" ]; then ok; else ng "$desc: skip=$want のはず（rc=$RC・out=$OUT）" "$ERR"; fi
}

# ── ツリーが同じ・直前の main を含む・CI が通っていれば飛ばす ──
reset_api
expect "ツリーが同じ・CI が通った" true
if grep -qF 'CI が通っているので検査を飛ばします' <<<"$ERR"; then ok; else ng "飛ばすときに理由を出さない" "$ERR"; fi
want_log="api repos/$REPO_NAME/commits/$SHA/pulls
api repos/$REPO_NAME/git/commits/$HEAD_SHA
api repos/$REPO_NAME/git/commits/$SHA
api repos/$REPO_NAME/compare/$BASE...$HEAD_SHA
api repos/$REPO_NAME/actions/workflows/ci.yml/runs?head_sha=$HEAD_SHA&per_page=100"
if [ "$(cat "$GH_LOG")" = "$want_log" ]; then ok; else ng "API の道が違う" "$(cat "$GH_LOG")"; fi

reset_api
runs 2 "$(ci_run)" "$(ci_run)"
expect "CI の実行が 2 つで両方通った" true

# --merge の形（マージのコミットの親が 2 つ）でも同じ
MERGE_SHA="$(git commit-tree -p "$BASE" -p "$HEAD_SHA" -m merge "$HEAD_TREE")"
reset_api
pulls "$MERGE_SHA" '"2026-12-07T00:00:00Z"' "$HEAD_SHA"
commit_json "$MERGE_SHA" "$HEAD_TREE"
expect "--merge の形" true push "$REPO_NAME" "$MERGE_SHA"

# ── ツリーが違えば回す ──
reset_api
commit_json "$HEAD_SHA" "$OTHER_TREE"
expect "ツリーが違う（main に追いつかずにマージした）" false
if grep -qF '中身が違う' <<<"$ERR"; then ok; else ng "ツリーが違う理由を出さない" "$ERR"; fi
if ! grep -qF 'actions/' "$GH_LOG"; then ok; else ng "ツリーが違うのに CI を見に行った" "$(cat "$GH_LOG")"; fi

reset_api
printf '{"sha":"%s"}\n' "$HEAD_SHA" >"$API/commit-$HEAD_SHA.json"
expect "先頭のツリーが答えに無い" false

# ── PR の先頭がマージの直前の main を含まなければ回す ──
# （main の変更を戻した後に、追いつかずにマージした形。ツリーは同じでも、CI は戻す前の main と合わせた形を検査した）
reset_api
printf '{"status":"diverged","ahead_by":1,"behind_by":2}\n' >"$API/compare.json"
expect "ツリーが同じでも、先頭が直前の main より遅れている" false
if grep -qF 'behind_by=2' <<<"$ERR"; then ok; else ng "遅れている理由を出さない" "$ERR"; fi
if ! grep -qF 'actions/' "$GH_LOG"; then ok; else ng "遅れているのに CI を見に行った" "$(cat "$GH_LOG")"; fi

reset_api
printf '{"status":"ahead"}\n' >"$API/compare.json"
expect "compare の答えに behind_by が無い" false

reset_api
printf '{"status":"ahead","behind_by":"0x"}\n' >"$API/compare.json"
expect "behind_by が数でない" false

reset_api
printf '{"sha":"%s","tree":{"sha":"%s"},"parents":[]}\n' "$SHA" "$HEAD_TREE" >"$API/commit-$SHA.json"
expect "出すコミットに親が無い" false

reset_api
commit_json "$SHA" "$HEAD_TREE" "not-a-sha"
expect "出すコミットの親が 16 進でない" false

# ── CI が通っていなければ回す ──
reset_api
runs 1 "$(ci_run pull_request "$HEAD_SHA" completed '"failure"')"
expect "CI が落ちた" false
if grep -qF '通っていない実行' <<<"$ERR"; then ok; else ng "CI が落ちた理由を出さない" "$ERR"; fi

reset_api
runs 2 "$(ci_run)" "$(ci_run pull_request "$HEAD_SHA" completed '"failure"')"
expect "CI の実行の 1 つが落ちた" false

reset_api
runs 2 "$(ci_run)" "$(ci_run pull_request "$HEAD_SHA" completed '"cancelled"')"
expect "同じ先頭の前の実行が取り消された" false

reset_api
runs 1 "$(ci_run pull_request "$HEAD_SHA" in_progress null)"
expect "CI が走っている途中" false

reset_api
runs 1 "$(ci_run pull_request "$HEAD_SHA" in_progress '"success"')"
expect "走っている途中なのに conclusion が success" false

reset_api
runs 1 "$(ci_run push)"
expect "CI の実行が pull_request でない" false

reset_api
runs 1 "$(ci_run pull_request 1234567890abcdef1234567890abcdef12345678)"
expect "CI の実行の head_sha が先頭と違う" false

reset_api
runs 0
expect "CI の実行が無い" false

reset_api
runs 101 "$(ci_run)"
expect "CI の実行を全部は取れていない（total_count が多い）" false

reset_api
printf '{"message":"Not Found"}\n' >"$API/runs.json"
expect "CI の答えに workflow_runs が無い" false

# ── PR が無い・決まらなければ回す ──
reset_api
printf '[]\n' >"$API/pulls.json"
expect "PR が無い（main に直に push した）" false
if ! grep -qF 'git/commits' "$GH_LOG"; then ok; else ng "PR が無いのに先を見に行った" "$(cat "$GH_LOG")"; fi

reset_api
pulls "$SHA" null "$HEAD_SHA"
expect "PR がマージされていない" false

reset_api
pulls 1234567890abcdef1234567890abcdef12345678 '"2026-12-07T00:00:00Z"' "$HEAD_SHA"
expect "PR のマージのコミットが別（先頭に今のコミットを含むだけ）" false

reset_api
pulls "$SHA" '"2026-12-07T00:00:00Z"' "$HEAD_SHA" release
expect "PR のマージ先が main でない" false

reset_api
printf '[{"merged_at":"x","merge_commit_sha":"%s","base":{"ref":"main"},"head":{"sha":"%s"}},{"merged_at":"x","merge_commit_sha":"%s","base":{"ref":"main"},"head":{"sha":"%s"}}]\n' \
    "$SHA" "$HEAD_SHA" "$SHA" "$HEAD_SHA" >"$API/pulls.json"
expect "PR が 2 つある" false

reset_api
pulls "$SHA" '"2026-12-07T00:00:00Z"' 'not-a-sha'
expect "PR の先頭が 16 進でない" false

# ── API が落ちたら回す（本文は通る形の JSON でも、終了コードで回す） ──
for name in pulls "commit-$HEAD_SHA" "commit-$SHA" compare runs; do
    reset_api
    echo 1 >"$API/$name.rc"
    expect "API が落ちた（$name・本文は読める）" false
done

reset_api
printf 'not json\n' >"$API/pulls.json"
expect "PR の答えが JSON でない" false

reset_api
printf '{"message":"Bad credentials"}\n' >"$API/pulls.json"
expect "PR の答えが配列でない" false

reset_api
printf 'not json\n' >"$API/compare.json"
expect "compare の答えが JSON でない" false

reset_api
printf 'not json\n' >"$API/runs.json"
expect "CI の答えが JSON でない" false

# ── push でなければ回す（API も見ない） ──
reset_api
expect "手で起こした（workflow_dispatch）" false workflow_dispatch "$REPO_NAME" "$SHA"
if [ ! -s "$GH_LOG" ]; then ok; else ng "手で起こしたのに API を見に行った" "$(cat "$GH_LOG")"; fi

# ── 引数が変なら回す ──
reset_api
expect "今のコミットがリポジトリに無い" false push "$REPO_NAME" 1234567890abcdef1234567890abcdef12345678
expect "今のコミットが短い id" false push "$REPO_NAME" "$(git rev-parse --short "$SHA")"
expect "今のコミットに引数の形の文字（--output=…）" false push "$REPO_NAME" "--output=$TMP/x"
if [ ! -e "$TMP/x" ]; then ok; else ng "今のコミットを git の引数として読んだ"; fi
expect "リポジトリの名前に / が 2 つ" false push "kogasura/hirutasu/x" "$SHA"
expect "リポジトリの名前に ? がある" false push "kogasura/hirutasu?x=1" "$SHA"

# ── 使い方の違い ──
run push "$REPO_NAME"
if [ "$RC" -eq 2 ] && [ -z "$OUT" ]; then ok; else ng "引数が 2 つなら 2 で止まるはず（rc=$RC・out=$OUT）"; fi
run push "$REPO_NAME" "$SHA" extra
if [ "$RC" -eq 2 ] && [ -z "$OUT" ]; then ok; else ng "引数が 4 つなら 2 で止まるはず（rc=$RC・out=$OUT）"; fi

echo "PASS $pass / FAIL $fail"
[ "$fail" -eq 0 ]
