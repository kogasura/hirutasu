#!/usr/bin/env bash
# 本番の版から main の先頭までの差で、出すかを決める（docs だけの変更は飛ばす・設計書 §9-4）。
#
# 使い方: scripts/deploy/should-deploy.sh <前のコミット> <今のコミット>
#   今のフォルダの git リポジトリで、前のコミットから今のコミットまでに変わったファイルを見る。
#   標準出力に deploy=true（出す）か deploy=false（出さない）を 1 行だけ出す（$GITHUB_OUTPUT にそのまま足せる形）。
#   理由は標準エラーに出す。決めたら 0、使い方が違えば 2 で抜ける。
#
# 飛ばすのは docs/**・*.md（どのフォルダでも）・.claude/** だけの変更。迷ったら出す側に倒す。
# 次のときは出す: 前のコミットが取れない（0 の並び・空・40 桁の 16 進でない・リポジトリに無い）・
# 変わったファイルが取れない・変わったファイルが無い。
# --no-renames: 名前を変えたとき、前の名前も並べる（app/ から docs/ へ動かした物を見落とさない）。

set -uo pipefail

if [ "$#" -ne 2 ]; then
    echo "使い方: $0 <前のコミット> <今のコミット>" >&2
    exit 2
fi
before="$1"
sha="$2"

decide() {
    echo "$2" >&2
    echo "deploy=$1"
    exit 0
}

if ! [[ "$before" =~ ^[0-9a-f]{40}$ ]] || [[ "$before" =~ ^0+$ ]] \
    || ! git cat-file -e "${before}^{commit}" 2>/dev/null; then
    decide true "前のコミットが取れないので出します。"
fi
if ! files="$(git diff --no-renames --name-only "$before" "$sha" --)"; then
    decide true "変わったファイルが取れないので出します。"
fi
if [ -z "$files" ]; then
    decide true "変わったファイルが無いので、念のため出します。"
fi
if grep -qEv '^(docs/|\.claude/)|\.md$' <<<"$files"; then
    decide true "docs のほかの変更があるので出します。"
fi
decide false "変わったのは docs だけなので出しません。"
