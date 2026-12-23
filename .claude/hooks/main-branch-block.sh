#!/usr/bin/env bash
# PreToolUse(Bash) hook — main（と master）の上での `git commit` と `git push` を止める。
#
# 元は Atlas の `.claude/hooks/main-branch-block.sh`。ひるたす向けに直した（設計書 §16-2）。
#
# ## なぜ要るか
#
# このリポジトリは private の個人の Free で、GitHub のブランチの保護が使えない。
# だから main を守るのは、この手元の hook だけ。
#
# ## 何を止めるか
#
# `git commit` と `git push` を、対象のリポジトリの今のブランチが `main` か `master` のときに止める。
# `git` とサブコマンドの間に `-C <path>`・`-c <k=v>`・`--no-pager`・`--git-dir=<p>` が何個あっても見る。
#
# 対象のリポジトリは、次の順で決める。
#   1. コマンドの中の最後の `cd` / `pushd`（サブシェル `( … )` と `{ …; }` の中も）
#   2. `git -C <path>`
#   3. `git --git-dir=<p>`
#   4. hook が走っている場所（cwd）
# `cd ../別のリポジトリ && git push` を cwd で決めると、間違って止めてしまうため。
#
# ## 止めないもの
#
#   - feature ブランチからの `git push origin HEAD:main`。refspec（`HEAD:main` の形）は見ない。
#     GitHub 側の保護も無いので、これは穴として残っている。この書き方で main に push しない。
#   - git が無いとき・リポジトリの外のとき（守るものが無い）。
#   - python が無いとき（stdin の JSON を読めない）。
#
# ## 逃げ道
#
#   - 環境変数 `PROTECTED_BRANCH_BLOCK=0` で hook ごと切る。
#   - 守るブランチを変えるときは `PROTECTED_BRANCHES="main release"`（空白で区切る）。
#
# ## 作りの決まり
#
#   - jq に頼らない。stdin の JSON は python で読む。

set -uo pipefail

payload=$(cat)

# stdin を読み切ってから抜ける（先に抜けると、書く側が SIGPIPE で落ちることがある）
[ "${PROTECTED_BRANCH_BLOCK:-1}" = "0" ] && exit 0

PY=""
# 実際に動くかまで見る（Windows の `python3` は、何もしないスタブのことがある）。
for c in python3 python; do
    command -v "$c" >/dev/null 2>&1 || continue
    "$c" -c "pass" >/dev/null 2>&1 && { PY="$c"; break; }
done
[ -z "$PY" ] && exit 0

cmd=$(printf '%s' "$payload" | "$PY" -c '
import json, sys
# stdin と stdout を UTF-8 に固定する（絵文字 1 つで落ちて、黙って通すのを防ぐ）
sys.stdin.reconfigure(encoding="utf-8")
sys.stdout.reconfigure(encoding="utf-8")
try:
    d = json.load(sys.stdin)
except Exception:
    sys.exit(0)
sys.stdout.write((d.get("tool_input") or {}).get("command") or "")
' 2>/dev/null)
[ -z "$cmd" ] && exit 0

lc=$(printf '%s' "$cmd" | tr '[:upper:]' '[:lower:]')
# `git` とサブコマンドの間のオプションを何個でも許す:
#   `-C <path>` と `-c <key=value>`（小文字にしたので両方 `-c`）・`--no-pager` や `--git-dir=<p>` などの `--…`・`-P`
VAL="(\"[^\"]*\"|'[^']*'|[^[:space:]]+)"
OPTS="([[:space:]]+(-c[[:space:]]+${VAL}|--[a-z-]+(=${VAL})?|-p))*"
printf '%s' "$lc" | grep -qE "(^|[^a-z-])git${OPTS}[[:space:]]+(commit|push)([^a-z-]|$)" || exit 0

# 対象のリポジトリを決める: 最後の `cd` / `pushd` → `git -C` → `git --git-dir=` → cwd
target=$(printf '%s' "$cmd" \
    | grep -oE "(^|;|&&|\|\||\(|\{)[[:space:]]*(cd|pushd)[[:space:]]+(\"[^\"]+\"|'[^']+'|[^;&|()[:space:]]+)" \
    | tail -1 \
    | sed -E "s/^([;&|({]+|[[:space:]])*(cd|pushd)[[:space:]]+//; s/^\"(.*)\"$/\1/; s/^'(.*)'$/\1/")
if [ -z "$target" ]; then
    # `-C` は大文字のまま探す（小文字の `-c` は設定の値で、パスではない）
    target=$(printf '%s' "$cmd" \
        | grep -oE "git([[:space:]]+(-c[[:space:]]+[^[:space:]]+|--[a-zA-Z-]+(=[^[:space:]]+)?|-P))*[[:space:]]+-C[[:space:]]+(\"[^\"]+\"|'[^']+'|[^[:space:]]+)" \
        | head -1 \
        | sed -E "s/^.*[[:space:]]-C[[:space:]]+//; s/^\"(.*)\"$/\1/; s/^'(.*)'$/\1/")
fi
gitdir=""
if [ -z "$target" ]; then
    gitdir=$(printf '%s' "$cmd" \
        | grep -oE -- "--git-dir=(\"[^\"]+\"|'[^']+'|[^[:space:]]+)" \
        | head -1 \
        | sed -E "s/^--git-dir=//; s/^\"(.*)\"$/\1/; s/^'(.*)'$/\1/")
fi

if [ -n "$target" ] && [ -d "$target" ]; then
    branch=$(git -C "$target" rev-parse --abbrev-ref HEAD 2>/dev/null)
elif [ -n "$gitdir" ]; then
    branch=$(git --git-dir="$gitdir" rev-parse --abbrev-ref HEAD 2>/dev/null)
else
    branch=$(git rev-parse --abbrev-ref HEAD 2>/dev/null)
fi
[ -z "$branch" ] && exit 0

# 空白で区切るため、わざと引用符を付けない
# shellcheck disable=SC2086
for protected in ${PROTECTED_BRANCHES:-main master}; do
    if [ "$branch" = "$protected" ]; then
        cat >&2 <<EOF
[BLOCKED] $branch ブランチの上での commit と push は止めています（main-branch-block.sh）。

  git checkout -b <type>/issue-<N>-<desc> でブランチを作ってから commit してください。
  type は feat / fix / refactor / docs / chore / test（CLAUDE.md の「git と PR」）。
  Issue が無いうちは <type>/<desc> でよいです。
EOF
        exit 2
    fi
done
exit 0
