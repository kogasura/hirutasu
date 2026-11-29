#!/usr/bin/env bash
# `main-branch-block.sh` の試験。
#
# hook は壊れても黙って通すだけで、誰も気づかない。間違って止めるのも同じくらい困る。
# だから両方の向きを固める。使い捨ての git のリポジトリを一時フォルダに 2 つ（main と feature）作って確かめる。
# このリポジトリの履歴とブランチは変えない。
#
# 実行: bash .claude/hooks/test-main-branch-block.sh

set -uo pipefail
HOOK="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/main-branch-block.sh"

TMP=$(mktemp -d)
[ -d "$TMP" ] || { echo "ABORT: mktemp -d がフォルダを返しませんでした（$TMP）" >&2; exit 1; }
trap 'rm -rf "$TMP"' EXIT
ON_MAIN="$TMP/on-main"
ON_FEAT="$TMP/on-feature"
OUTSIDE="$TMP/not-a-repo"
mkdir -p "$ON_MAIN" "$ON_FEAT" "$OUTSIDE"
for d in "$ON_MAIN" "$ON_FEAT"; do
    git -C "$d" init -q || { echo "ABORT: git init に失敗しました（$d）" >&2; exit 1; }
    git -C "$d" -c user.email=t@example.com -c user.name=t commit -q --allow-empty -m init
    git -C "$d" branch -M main
done
git -C "$ON_FEAT" checkout -q -b feat/issue-1-x

pass=0
fail=0

# 実際の Claude Code の入力の形（tool_name と tool_input.command）で JSON を作る
mkpayload() {
    python3 -c 'import json,sys; print(json.dumps({"tool_name":"Bash","tool_input":{"command":sys.argv[1]}}, ensure_ascii=False))' "$1"
}

# check <期待の exit> <説明> <hook を走らせる場所> <コマンド>
# 止めたとき（exit 2）は、stderr に理由（[BLOCKED]）が出ていることも見る。
check() {
    local want="$1" label="$2" cwd="$3" cmd="$4"
    local payload err got
    payload=$(mkpayload "$cmd")
    err=$( (cd "$cwd" && printf '%s' "$payload" | bash "$HOOK" 2>&1 >/dev/null) )
    got=$?
    if [ "$got" = "$want" ] && { [ "$want" != 2 ] || printf '%s' "$err" | grep -q '^\[BLOCKED\]'; }; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf 'FAIL  %s（期待 exit=%s / 実際 exit=%s）\n' "$label" "$want" "$got"
        printf '%s\n' "$err" | head -3 | sed 's/^/      /'
    fi
}

# ── 止めるもの ─────────────────────────────────────────────────
check 2 "main で commit" "$ON_MAIN" 'git commit -m x'
check 2 "main で push" "$ON_MAIN" 'git push origin main'
check 2 "大文字でも効く" "$ON_MAIN" 'GIT COMMIT -m x'
check 2 "cd で main のリポジトリへ移って commit" "$ON_FEAT" "cd \"$ON_MAIN\" && git commit -m x"
check 2 "cd で main のリポジトリへ移って push" "$ON_FEAT" "cd \"$ON_MAIN\" && git push"
check 2 "git -C で main のリポジトリを指して commit" "$ON_FEAT" "git -C \"$ON_MAIN\" commit -m x"
check 2 "git -C で main のリポジトリを指して push" "$ON_FEAT" "git -C \"$ON_MAIN\" push"
check 2 "絵文字が入っても効く" "$ON_MAIN" 'git commit -m "✅ 完了"'
check 2 "add のあとに && で commit" "$ON_MAIN" 'git add a.txt && git commit -m x'
check 2 "-c を 2 つ並べて commit" "$ON_MAIN" 'git -c user.name=a -c user.email=b commit -m x'
check 2 "--no-pager commit" "$ON_MAIN" 'git --no-pager commit -m x'
check 2 "-C と -c を並べて commit" "$ON_FEAT" "git -C \"$ON_MAIN\" -c a=b commit -m x"
check 2 "-c のあとに -C で push" "$ON_FEAT" "git -c a=b -C \"$ON_MAIN\" push"
check 2 "サブシェルで cd して commit" "$ON_FEAT" "(cd \"$ON_MAIN\" && git commit -m x)"
check 2 "pushd して commit" "$ON_FEAT" "pushd \"$ON_MAIN\" && git commit -m x"
check 2 "--git-dir= で main を指して commit" "$ON_FEAT" "git --git-dir=\"$ON_MAIN/.git\" commit -m x"
check 2 "改行で区切って cd と commit" "$ON_FEAT" "cd \"$ON_MAIN\"
git commit -m x"

# ── 通すもの（間違って止めない）─────────────────────────────────
check 0 "feature で commit" "$ON_FEAT" 'git commit -m x'
check 0 "feature で push" "$ON_FEAT" 'git push -u origin feat/issue-1-x'
check 0 "main から feature のリポジトリへ cd して commit" "$ON_MAIN" "cd \"$ON_FEAT\" && git commit -m x"
check 0 "main からサブシェルで feature へ cd して commit" "$ON_MAIN" "(cd \"$ON_FEAT\" && git commit -m x)"
check 0 "main から -c と -C で feature を指して commit" "$ON_MAIN" "git -c a=b -C \"$ON_FEAT\" commit -m x"
check 0 "feature で -c を並べて commit" "$ON_FEAT" 'git -c a=b -c c=d commit -m x'
check 0 "main で commit 以外の git" "$ON_MAIN" 'git status && git log --oneline -3'
check 0 "main で checkout -b（ブランチを切る操作）" "$ON_MAIN" 'git checkout -b feat/issue-2-y'
check 0 "commit を含む別の語" "$ON_MAIN" 'echo committed'
check 0 "gh pr merge は見ない" "$ON_MAIN" 'gh pr merge 1 --squash'
check 0 "リポジトリの外" "$OUTSIDE" 'git commit -m x'
check 0 "空のコマンド" "$ON_MAIN" ''

# ── 設定 ─────────────────────────────────────────────────────────
payload=$(mkpayload 'git commit -m x')
if (cd "$ON_MAIN" && printf '%s' "$payload" | PROTECTED_BRANCH_BLOCK=0 bash "$HOOK" >/dev/null 2>&1); then pass=$((pass + 1)); else fail=$((fail + 1)); echo 'FAIL  PROTECTED_BRANCH_BLOCK=0 で切れる'; fi
(cd "$ON_FEAT" && printf '%s' "$payload" | PROTECTED_BRANCHES="feat/issue-1-x" bash "$HOOK" >/dev/null 2>&1)
rc=$?
if [ "$rc" = 2 ]; then pass=$((pass + 1)); else fail=$((fail + 1)); echo 'FAIL  PROTECTED_BRANCHES で守るブランチを変える'; fi

# ── 壊れた入力で落ちない ─────────────────────────────────────────
if (cd "$ON_MAIN" && printf 'not json' | bash "$HOOK" >/dev/null 2>&1); then pass=$((pass + 1)); else fail=$((fail + 1)); echo 'FAIL  壊れた JSON は通す'; fi

total=$((pass + fail))
if [ "$fail" -gt 0 ]; then
    printf 'NG  test-main-branch-block: %d/%d passed\n' "$pass" "$total"
    exit 1
fi
printf 'OK  test-main-branch-block: %d/%d passed\n' "$pass" "$total"
