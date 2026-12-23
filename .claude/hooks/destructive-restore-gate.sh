#!/usr/bin/env bash
# PreToolUse(Bash) hook — 未コミットの変更を消す操作と、このリポジトリで使わない git の操作を止める。
#
# 元は Atlas の `.claude/hooks/destructive-restore-gate.sh`。ひるたす向けに直した（設計書 §16-2）。
# 分類は `destructive-restore-classify.py` にある。
#
# ## なぜ要るか
#
# Atlas で、未コミットの作業を `git checkout --` で 2 回消した。2 回目は「自分の変更を戻すだけ」の
# つもりで、同じファイルにあった別の人の未コミットの作業まで消した。
# 同じ作業ツリーを複数の人（やエージェント）が触ることがあるので、実行のときに止める。
#
# ## 何を止めるか
#
# 1. いつでも止める（作業ツリーの状態に関係なく・CLAUDE.md の「git と PR」）
#      - `git stash`（`push`・`pop`・`apply`・`list` など全部のサブコマンド）
#      - `git add -A`・`git add --all`・`git add .`
# 2. 作業ツリーに未コミットの変更があるときだけ止める
#      - `git checkout -- <path>`・`git checkout HEAD -- <path>`・`git checkout .`・`git checkout HEAD <path>`
#      - `git restore <path>`・`git restore .`
#      - `git reset --hard`
#      - `git clean -f…`（未追跡のファイルを消すので、未追跡だけの汚れでも止める）
#
# ## 止めないもの
#
#   - ブランチの切り替え（`git checkout <branch>`・`git checkout -b`・`git switch`）。
#     ⚠️ `/` を含むブランチ名への `git checkout feat/x` は、汚れがあるとパスに見えて止まる。`git switch` を使う。
#   - `git restore --staged <path>`（index を戻すだけ。`--worktree` も付いていたら止める）。
#   - `git add <ファイル名>`（ファイルを名指しで足す）。
#   - 文字列の中に書いただけのもの（`echo "git stash"`・`grep "git restore"`・`git commit -m "a; git stash"`）。
#     ただし二重引用符の中の `$(...)` は実行されるので見る（`echo "$(git stash list)"` は止める）。
#   - heredoc の本文に書いただけのもの（commit の説明や PR の本文）。
#   - 2 の操作で、消すものが無いとき・リポジトリの外のとき・git が無いとき。
#   - python が無いとき（stdin の JSON を読めない）。
#
# ## 逃げ道
#
#   - 環境変数 `SKIP_RESTORE_GATE=1` で hook ごと切る（1 と 2 の両方）。
#   - 2 の操作だけは、コマンドの中に `RESTORE_GATE_BYPASS=APPROVED` を書くと通す
#     （本当に全部捨てるつもりのときだけ）。1 の操作はこれでは通さない（代わりの書き方があるため）。
#
# ## 作りの決まり
#
#   - jq に頼らない。stdin の JSON は python で読む。

set -uo pipefail

payload=$(cat)

# stdin を読み切ってから抜ける（先に抜けると、書く側が SIGPIPE で落ちることがある）
[ "${SKIP_RESTORE_GATE:-}" = "1" ] && exit 0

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

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# kind: "forbidden"（いつでも止める）/ "clean"（未追跡も消す）/ "other"（追跡しているファイルを戻す）/ ""（対象外）
kind=$(printf '%s' "$cmd" | "$PY" "$HERE/destructive-restore-classify.py" 2>/dev/null)

[ -z "$kind" ] && exit 0

if [ "$kind" = "forbidden" ]; then
    {
        echo "[BLOCKED] git stash と git add -A・--all・. は、このリポジトリでは使いません（CLAUDE.md の「git と PR」）。"
        echo ""
        echo "  実行しようとしたもの: ${cmd:0:160}"
        echo ""
        echo "  同じ作業ツリーで、ほかの人（やエージェント）が並行して作業していることがあります。"
        echo "  まとめて足す・まとめて退かすと、その人の変更を巻き込みます。"
        echo ""
        echo "  代わりの手:"
        echo "    - 足すとき → git add <ファイル名> で、自分が変えたファイルだけを名指しで足す"
        echo "    - 退かしたいとき → 今のブランチに途中のコミットを作る・別の worktree で作業する"
    } >&2
    exit 2
fi

# 2 の操作の逃げ道
case "$cmd" in *RESTORE_GATE_BYPASS=APPROVED*) exit 0 ;; esac

command -v git >/dev/null 2>&1 || exit 0
git rev-parse --is-inside-work-tree >/dev/null 2>&1 || exit 0

# 消すものが無ければ通す。`git clean` は未追跡のファイルを消すので、未追跡も見る。
if [ "$kind" = "clean" ]; then
    dirty=$(git status --porcelain --untracked-files=all 2>/dev/null | head -40)
else
    dirty=$(git status --porcelain --untracked-files=no 2>/dev/null | head -40)
fi
[ -z "$dirty" ] && exit 0

{
    echo "[BLOCKED] 未コミットの変更があるので、変更を消すコマンドを止めました（destructive-restore-gate.sh）。"
    echo ""
    echo "  実行しようとしたもの: ${cmd:0:160}"
    echo ""
    echo "  消えるかもしれない変更:"
    printf '%s\n' "$dirty" | sed 's/^/    /'
    echo ""
    echo "  ⚠️ その変更が全部あなたのものとは限りません（同じ作業ツリーで、ほかの人が作業していることがあります）。"
    echo ""
    echo "  取る手:"
    echo "    - 一時的な書き換えを戻すなら → 先に cp <file> <backup> で写しを取り、cp で戻す"
    echo "    - 自分の編集だけ捨てるなら → 逆向きの編集を当てる（ファイルごと HEAD に戻さない）"
    echo "    - 本当に全部捨てるなら → ユーザーに確かめてから、コマンドに RESTORE_GATE_BYPASS=APPROVED を付ける"
} >&2
exit 2
