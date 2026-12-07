#!/usr/bin/env bash
# main への push で、出すコミットがもう PR の CI を通っているかを決める（通っていれば deploy.yml の check を飛ばす・
# ユーザーの決定 2026-12-07）。
#
# 使い方: scripts/deploy/already-tested.sh <イベント名> <owner/repo> <今のコミット>
#   今のフォルダの git リポジトリに今のコミットがあること（checkout した物）。gh は GH_TOKEN で GitHub の API を読む。
#   標準出力に skip=true（検査を飛ばす）か skip=false（検査を回す）を 1 行だけ出す（$GITHUB_OUTPUT にそのまま足せる形）。
#   理由は標準エラーに出す。決めたら 0、使い方が違えば 2 で抜ける。
#
# skip=true にするのは、次の全部がそろうときだけ。ほかは全部 skip=false（検査を回す側に倒す）。
#   1. イベントが push。
#   2. 今のコミットを merge_commit_sha に持つ、main へマージ済みの PR が 1 つだけある（--squash も --merge も同じ）。
#   3. 今のコミットのツリーと、その PR の先頭（head.sha）のツリーが同じ。
#      先頭のツリーは API で読む（リポジトリが private で、checkout の鍵を残さないため git fetch しない）。
#   4. PR の先頭が、マージの直前の main（今のコミットの 1 つ目の親）を含む（compare の behind_by が 0）。
#      pull_request の CI は「その時の main と先頭を合わせた形」を検査する。先頭が直前の main を含めば、
#      その形は先頭と同じ中身になる（main の変更を戻した後に、追いつかずにマージした形を飛ばさない）。
#   5. その先頭のコミットで CI（ci.yml）の実行が 1 つ以上あり、全部が pull_request・head_sha が先頭・終わって success
#      （取りこぼしが無い。同じ先頭で取り消された実行が 1 つでもあれば回す）。
# API が落ちた（30 秒で切る）・答えが読めない・形が違うときも skip=false。

set -uo pipefail

CI_WORKFLOW=ci.yml
API_TIMEOUT=30

if [ "$#" -ne 3 ]; then
    echo "使い方: $0 <イベント名> <owner/repo> <今のコミット>" >&2
    exit 2
fi
event="$1"
repo="$2"
sha="$3"

decide() {
    echo "$2" >&2
    echo "skip=$1"
    exit 0
}

# 答えが返らない API で待ち続けない
api() {
    timeout "$API_TIMEOUT" gh api "$1"
}

hex40='^[0-9a-f]{40}$'

if [ "$event" != push ]; then
    decide false "push でない（${event}）ので検査を回します。"
fi
if ! [[ "$repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]]; then
    decide false "リポジトリの名前が読めないので検査を回します。"
fi
if ! [[ "$sha" =~ $hex40 ]]; then
    decide false "今のコミットが 40 桁の 16 進でないので検査を回します。"
fi
if ! tree="$(git rev-parse --verify --quiet "${sha}^{tree}")"; then
    decide false "今のコミットのツリーが取れないので検査を回します。"
fi

# 2. このコミットで main へマージされた PR の先頭
if ! pulls="$(api "repos/$repo/commits/$sha/pulls")"; then
    decide false "コミットの PR が取れないので検査を回します。"
fi
head="$(jq -r --arg sha "$sha" '
    [.[] | select(type == "object" and .merged_at != null and .merge_commit_sha == $sha and .base.ref == "main")
        | .head.sha]
    | if length == 1 then .[0] else "" end' <<<"$pulls" 2>/dev/null)"
if ! [[ "$head" =~ $hex40 ]]; then
    decide false "このコミットで main へマージされた PR が 1 つに決まらないので検査を回します。"
fi

# 3. PR の先頭のツリー
if ! commit="$(api "repos/$repo/git/commits/$head")"; then
    decide false "PR の先頭（${head}）のコミットが取れないので検査を回します。"
fi
head_tree="$(jq -r '.tree.sha // ""' <<<"$commit" 2>/dev/null)"
if ! [[ "$head_tree" =~ $hex40 ]]; then
    decide false "PR の先頭（${head}）のツリーが読めないので検査を回します。"
fi
if [ "$head_tree" != "$tree" ]; then
    decide false "PR の先頭（${head}）と出すコミットの中身が違う（main に追いつかずにマージされた）ので検査を回します。"
fi

# 4. PR の先頭が、マージの直前の main を含むか
if ! merged="$(api "repos/$repo/git/commits/$sha")"; then
    decide false "出すコミットの親が取れないので検査を回します。"
fi
parent="$(jq -r '.parents[0].sha // ""' <<<"$merged" 2>/dev/null)"
if ! [[ "$parent" =~ $hex40 ]]; then
    decide false "出すコミットの親が読めないので検査を回します。"
fi
if ! compare="$(api "repos/$repo/compare/${parent}...${head}")"; then
    decide false "マージの直前の main（${parent}）と PR の先頭を比べられないので検査を回します。"
fi
behind="$(jq -r '.behind_by // ""' <<<"$compare" 2>/dev/null)"
if [ "$behind" != 0 ]; then
    decide false "PR の先頭（${head}）がマージの直前の main（${parent}）を含まない（behind_by=${behind}）ので検査を回します。"
fi

# 5. PR の先頭の CI の実行
if ! runs="$(api "repos/$repo/actions/workflows/$CI_WORKFLOW/runs?head_sha=$head&per_page=100")"; then
    decide false "PR の先頭（${head}）の CI の実行が取れないので検査を回します。"
fi
verdict="$(jq -r --arg head "$head" '
    if (.workflow_runs | type) != "array" then "unknown"
    elif (.workflow_runs | length) == 0 then "none"
    elif .total_count != (.workflow_runs | length) then "partial"
    elif all(.workflow_runs[]; .event == "pull_request" and .head_sha == $head
        and .status == "completed" and .conclusion == "success") then "success"
    else "not-success" end' <<<"$runs" 2>/dev/null)"
case "$verdict" in
    success) decide true "PR の先頭（${head}）と中身が同じで、その CI が通っているので検査を飛ばします。" ;;
    none) decide false "PR の先頭（${head}）の CI の実行が無いので検査を回します。" ;;
    not-success) decide false "PR の先頭（${head}）の CI に、通っていない実行（pull_request でない・先頭が違うも含む）があるので検査を回します。" ;;
    *) decide false "PR の先頭（${head}）の CI の実行が読めないので検査を回します。" ;;
esac
