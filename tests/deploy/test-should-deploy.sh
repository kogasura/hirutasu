#!/usr/bin/env bash
# scripts/deploy/should-deploy.sh の試験。
#
# 一時フォルダに git のリポジトリを作り、コミットを重ねて、前と今のコミットの差で出すかを確かめる。
# 手元の git の設定（署名・hook など）を読まない。
#
# 実行: bash tests/deploy/test-should-deploy.sh

set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SHOULD="$ROOT/scripts/deploy/should-deploy.sh"

TMP=$(mktemp -d)
[ -d "$TMP" ] || { echo "ABORT: mktemp -d がフォルダを返しませんでした（$TMP）" >&2; exit 1; }
trap 'rm -rf "$TMP"' EXIT

export GIT_CONFIG_GLOBAL=/dev/null
export GIT_CONFIG_NOSYSTEM=1
export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.invalid
export GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.invalid

REPO="$TMP/repo"
git init -q -b main "$REPO" || { echo "ABORT: git init が落ちました" >&2; exit 1; }
cd "$REPO" || exit 1

pass=0
fail=0
ok() { pass=$((pass + 1)); }
ng() {
    fail=$((fail + 1))
    printf 'FAIL  %s\n' "$1"
    [ -z "${2:-}" ] || printf '%s\n' "$2" | head -20 | sed 's/^/      /'
}

# put <パス>: ファイルを書いて（中身は毎回変える）足す
put() {
    mkdir -p "$(dirname "$1")"
    printf '%s\n' "$RANDOM$RANDOM" >>"$1"
    git add -- "$1" || { echo "ABORT: 足せませんでした（$1）" >&2; exit 1; }
}

# commit: 足した物をコミットし、そのコミットの id を HEAD_SHA に置く
commit() {
    git commit -q --allow-empty -m change || { echo "ABORT: コミットできませんでした" >&2; exit 1; }
    HEAD_SHA="$(git rev-parse HEAD)"
}

# run <前> <今>: OUT（標準出力）・ERR（標準エラー）・RC を置く
run() {
    OUT="$(bash "$SHOULD" "$@" 2>"$TMP/err")"
    RC=$?
    ERR="$(cat "$TMP/err")"
}

# expect <説明> <true|false> <前> <今>
expect() {
    local desc="$1" want="$2"
    shift 2
    run "$@"
    if [ "$RC" -eq 0 ] && [ "$OUT" = "deploy=$want" ]; then ok; else ng "$desc: deploy=$want のはず（rc=$RC・out=$OUT）" "$ERR"; fi
}

# step <説明> <true|false> <パス...>: 前のコミットから、パスを変えたコミットを足して確かめる
step() {
    local desc="$1" want="$2" p
    shift 2
    local base
    base="$(git rev-parse HEAD)"
    for p in "$@"; do put "$p"; done
    commit
    expect "$desc" "$want" "$base" "$HEAD_SHA"
}

put app/a.php
put docs/a.md
put README.md
commit

# ── docs だけなら出さない ──
step "docs の下だけ" false docs/a.md docs/ops/b.txt
step "どこかの *.md だけ" false README.md app/README.md
step ".claude の下だけ" false .claude/hooks/x.sh
step "docs と *.md と .claude を混ぜた" false docs/c.png app/x.md .claude/agents/y.md

# ── docs のほかが混ざれば出す ──
step "app の変更" true app/a.php
step "docs と app を混ぜた" true docs/a.md app/a.php
step "docs に似た名前（docsx/）" true docsx/a.php
step ".claude に似た名前（.claudex/）" true .claudex/a
step "md で終わらない（.mdx）" true app/x.mdx
step "点の無い md（app/readmemd）" true app/readmemd
step "フォルダの途中の docs（app/docs/）" true app/docs/a.php
step ".github の変更" true .github/workflows/deploy.yml

# ── 名前を変えたときは前の名前も数える ──
base="$(git rev-parse HEAD)"
git mv app/a.php docs/a.php || { echo "ABORT: 動かせませんでした" >&2; exit 1; }
commit
expect "app から docs へ動かした" true "$base" "$HEAD_SHA"

base="$(git rev-parse HEAD)"
git mv docs/a.md docs/moved.md || { echo "ABORT: 動かせませんでした" >&2; exit 1; }
commit
expect "docs の中で動かした" false "$base" "$HEAD_SHA"

# 消しただけでも前の名前で数える
base="$(git rev-parse HEAD)"
put app/gone.php
commit
base="$(git rev-parse HEAD)"
git rm -q app/gone.php || { echo "ABORT: 消せませんでした" >&2; exit 1; }
commit
expect "app のファイルを消した" true "$base" "$HEAD_SHA"

# ── 差が無ければ出す ──
base="$(git rev-parse HEAD)"
commit
expect "変わったファイルが無い（空のコミット）" true "$base" "$HEAD_SHA"

# ── 前のコミットが取れなければ出す ──
expect "前が 0 の並び（新しいブランチ）" true 0000000000000000000000000000000000000000 "$HEAD_SHA"
expect "前が空" true "" "$HEAD_SHA"
expect "前が短い id" true "$(git rev-parse --short HEAD~1)" "$HEAD_SHA"
expect "前が大文字の 16 進" true "$(git rev-parse HEAD~1 | tr 'a-f' 'A-F')" "$HEAD_SHA"
expect "前がリポジトリに無い（履歴の書き換え）" true 1234567890abcdef1234567890abcdef12345678 "$HEAD_SHA"
expect "前がコミットでない（ツリー）" true "$(git rev-parse "HEAD~1^{tree}")" "$HEAD_SHA"
expect "前に引数の形の文字（--output=…）" true "--output=$TMP/x" "$HEAD_SHA"
if [ ! -e "$TMP/x" ]; then ok; else ng "前の値を git の引数として読んだ"; fi

# ── 変わったファイルが取れなければ出す ──
expect "今のコミットがリポジトリに無い" true "$(git rev-parse HEAD~1)" 1234567890abcdef1234567890abcdef12345678

# ── 理由を出す ──
put docs/z.md
commit
run "$(git rev-parse HEAD~1)" "$HEAD_SHA"
if grep -qF 'docs だけなので出しません' <<<"$ERR"; then ok; else ng "飛ばすときに理由を出さない" "$ERR"; fi

# ── 使い方の違い ──
run "$HEAD_SHA"
if [ "$RC" -eq 2 ] && [ -z "$OUT" ]; then ok; else ng "引数が 1 つなら 2 で止まるはず（rc=$RC・out=$OUT）"; fi
run "$HEAD_SHA" "$HEAD_SHA" extra
if [ "$RC" -eq 2 ] && [ -z "$OUT" ]; then ok; else ng "引数が 3 つなら 2 で止まるはず（rc=$RC・out=$OUT）"; fi

echo "PASS $pass / FAIL $fail"
[ "$fail" -eq 0 ]
