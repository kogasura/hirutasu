#!/usr/bin/env bash
# `secret-scan-gate.sh` の試験。Docker が要る（gitleaks を Docker で叩くため）。
#
# 使い捨ての git のリポジトリを一時フォルダに作って確かめる。このリポジトリの履歴とブランチは変えない。
# 偽の鍵は、試験の中で組み立てる（このファイルに鍵の形の文字列を書くと、このファイルの commit が止まるため）。
#
# 実行: bash .claude/hooks/test-secret-scan-gate.sh

set -uo pipefail
HOOK="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/secret-scan-gate.sh"

docker info >/dev/null 2>&1 || { echo "ABORT: Docker が動いていません。Docker を起こしてから回してください。" >&2; exit 1; }

TMP=$(mktemp -d)
[ -d "$TMP" ] || { echo "ABORT: mktemp -d がフォルダを返しませんでした（$TMP）" >&2; exit 1; }
trap 'rm -rf "$TMP"' EXIT

# 偽の Stripe の鍵（sk_live_ で始まる長い文字列）。値は毎回変わる。
FAKE_KEY="sk_""live_$(python3 -c 'import secrets; print(secrets.token_hex(16))')"

g() { git -c user.email=t@example.com -c user.name=t "$@"; }
newrepo() {
    git init -q "$1" || { echo "ABORT: git init に失敗しました（$1）" >&2; exit 1; }
    printf 'hello\n' >"$1/README.md"
    g -C "$1" add README.md
    g -C "$1" commit -q -m init
}

# PATH から docker を外した場所（hook が使う道具だけを置く）
NODOCKER="$TMP/bin-nodocker"
mkdir -p "$NODOCKER"
for c in bash sh git python3 cat tr grep sed tail head mktemp rm mkdir cp dirname find tar; do
    p=$(command -v "$c") || { echo "ABORT: $c が見つかりません" >&2; exit 1; }
    ln -s "$p" "$NODOCKER/$c"
done
# 動いていない Docker の代わり（デーモンにつながらないときと同じ失敗をする）
BROKEN="$TMP/bin-broken"
mkdir -p "$BROKEN"
cat >"$BROKEN/docker" <<'EOF'
#!/usr/bin/env bash
echo "Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?" >&2
exit 1
EOF
chmod +x "$BROKEN/docker"

pass=0
fail=0

# 実際の Claude Code の入力の形（tool_name と tool_input.command）で JSON を作る
mkpayload() {
    python3 -c 'import json,sys; print(json.dumps({"tool_name":"Bash","tool_input":{"command":sys.argv[1]}}, ensure_ascii=False))' "$1"
}

# check <期待の exit> <説明> <hook を走らせる場所> <コマンド> [stderr に出るはずの文字列] [hook の環境 VAR=value …]
# 止めたとき（exit 2）は、stderr に [BLOCKED] が出ていることと、偽の鍵の値が出ていないことも見る。
check() {
    local want="$1" label="$2" cwd="$3" cmd="$4" expect="${5:-}"
    local envs=("${@:6}")
    local payload err got ok=0
    payload=$(mkpayload "$cmd")
    err=$( (cd "$cwd" && printf '%s' "$payload" | env "${envs[@]}" bash "$HOOK" 2>&1 >/dev/null) )
    got=$?
    if [ "$got" = "$want" ]; then
        ok=1
        if [ "$want" = 2 ]; then
            printf '%s' "$err" | grep -q '^\[BLOCKED\]' || ok=0
        fi
        if [ -n "$expect" ]; then
            printf '%s' "$err" | grep -qF -- "$expect" || ok=0
        fi
        printf '%s' "$err" | grep -qF -- "$FAKE_KEY" && ok=0
    fi
    if [ "$ok" = 1 ]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf 'FAIL  %s（期待 exit=%s / 実際 exit=%s）\n' "$label" "$want" "$got"
        printf '%s\n' "$err" | head -5 | sed 's/^/      /'
    fi
}

# ── commit ─────────────────────────────────────────────────────
STAGED="$TMP/staged"            # 偽の鍵をステージした
newrepo "$STAGED"
printf 'STRIPE_SECRET=%s\n' "$FAKE_KEY" >"$STAGED/config.php"
g -C "$STAGED" add config.php

CLEAN="$TMP/clean"              # 秘密の無い変更をステージした
newrepo "$CLEAN"
printf 'hello world\n' >"$CLEAN/README.md"
printf '<?php\n\ndeclare(strict_types=1);\n' >"$CLEAN/app.php"
g -C "$CLEAN" add README.md app.php
mkdir -p "$CLEAN/app"           # 下の OTHER と同じ名前のフォルダ（Laravel の app/ のように）

OTHER="$TMP/other"              # app/ の下に偽の鍵をステージした（cd "$OTHER" && cd app の先）
newrepo "$OTHER"
mkdir -p "$OTHER/app"
printf 'STRIPE_SECRET=%s\n' "$FAKE_KEY" >"$OTHER/app/config.php"
g -C "$OTHER" add app/config.php

UNTRACKED="$TMP/untracked"      # 偽の鍵が未追跡のファイルにある（git add x && git commit で入る）
newrepo "$UNTRACKED"
printf 'KEY=%s\n' "$FAKE_KEY" >"$UNTRACKED/new.txt"

MODIFIED="$TMP/modified"        # 偽の鍵が、追跡しているファイルのステージしていない変更にある
newrepo "$MODIFIED"
printf 'KEY=%s\n' "$FAKE_KEY" >>"$MODIFIED/README.md"

IGNORED="$TMP/ignored"          # 偽の鍵が .gitignore に当たるファイルにある（commit に入らない）
newrepo "$IGNORED"
printf '.env\n' >"$IGNORED/.gitignore"
g -C "$IGNORED" add .gitignore
g -C "$IGNORED" commit -q -m ignore
printf 'STRIPE_SECRET=%s\n' "$FAKE_KEY" >"$IGNORED/.env"

ALLOWED="$TMP/allowed"          # リポジトリの .gitleaks.toml の allowlist で外したファイル
newrepo "$ALLOWED"
cat >"$ALLOWED/.gitleaks.toml" <<'EOF'
[extend]
useDefault = true

[allowlist]
paths = ['''(^|/)fixture\.txt$''']
EOF
printf 'KEY=%s\n' "$FAKE_KEY" >"$ALLOWED/fixture.txt"
g -C "$ALLOWED" add .gitleaks.toml fixture.txt

# allowlist を `^` で頭を決めたパスで書く（次の PR で置く .gitleaks.toml と同じ書き方）
ANCHORED_TOML="[extend]
useDefault = true

[allowlist]
paths = ['''^tests/fixtures/''']"
ANCHORED="$TMP/anchored"        # 外すフォルダ（tests/fixtures/）の鍵だけがある
newrepo "$ANCHORED"
printf '%s\n' "$ANCHORED_TOML" >"$ANCHORED/.gitleaks.toml"
mkdir -p "$ANCHORED/tests/fixtures"
printf 'KEY=%s\n' "$FAKE_KEY" >"$ANCHORED/tests/fixtures/staged.txt"
printf 'KEY=%s\n' "$FAKE_KEY" >"$ANCHORED/tests/fixtures/untracked.txt"
g -C "$ANCHORED" add .gitleaks.toml tests/fixtures/staged.txt

ANCHORED_MISS="$TMP/anchored-miss"  # 同じ allowlist で、根ではない所（src/tests/fixtures/）の鍵
newrepo "$ANCHORED_MISS"
printf '%s\n' "$ANCHORED_TOML" >"$ANCHORED_MISS/.gitleaks.toml"
mkdir -p "$ANCHORED_MISS/src/tests/fixtures"
printf 'KEY=%s\n' "$FAKE_KEY" >"$ANCHORED_MISS/src/tests/fixtures/f.txt"
g -C "$ANCHORED_MISS" add .gitleaks.toml src/tests/fixtures/f.txt

OUTSIDE="$TMP/not-a-repo"
mkdir -p "$OUTSIDE"

check 2 "偽の鍵をステージして commit（ルールとファイル:行を出す）" "$STAGED" 'git commit -m x' 'stripe-access-token  config.php:1'
check 2 "add のあとに && で commit（未追跡のファイル）" "$UNTRACKED" 'git add new.txt && git commit -m x' 'new.txt:1'
check 2 "commit -a（ステージしていない変更）" "$MODIFIED" 'git commit -am x' 'README.md:'
check 2 "cd で鍵のあるリポジトリへ移って commit" "$CLEAN" "cd \"$STAGED\" && git commit -m x"
check 2 "git -C で鍵のあるリポジトリを指して commit" "$CLEAN" "git -C \"$STAGED\" commit -m x"
check 2 "--git-dir= でリポジトリの外から commit" "$OUTSIDE" "git --git-dir=\"$STAGED/.git\" commit -m x" 'config.php:1'
check 2 "相対のパスの cd が続くときは、決められないので止める" "$CLEAN" "cd \"$TMP\" && cd staged && git commit -m x" '対象のリポジトリ（staged）を決められませんでした'
check 2 "相対の cd が続くときは、hook の場所に同じ名前のフォルダがあっても止める" "$CLEAN" "cd \"$OTHER\" && cd app && git commit -m x" '対象のリポジトリ（app）を決められませんでした'
check 0 "cd が 1 つなら、相対のパスを hook の場所から決める" "$CLEAN" 'cd app && git commit -m x'
check 2 "cd ~/… の ~ を展開する" "$CLEAN" 'cd ~/staged && git commit -m x' 'config.php:1' "HOME=$TMP" "DOCKER_CONFIG=$HOME/.docker"
check 2 "cd \$HOME/… の \$HOME を展開する" "$CLEAN" 'cd $HOME/staged && git commit -m x' 'config.php:1' "HOME=$TMP" "DOCKER_CONFIG=$HOME/.docker"
check 2 "-c を並べて commit" "$STAGED" 'git -c user.name=a -c user.email=b commit -m x'
check 2 "絵文字が入っても効く" "$STAGED" 'git commit -m "✅ 完了"'
check 0 "秘密の無い変更の commit は通す" "$CLEAN" 'git commit -m x'
check 0 ".gitignore に当たるファイルの鍵は見ない" "$IGNORED" 'git commit --allow-empty -m x'
check 0 ".gitleaks.toml の allowlist を使う" "$ALLOWED" 'git commit -m x'
check 0 "^ で頭を決めた allowlist が commit で効く" "$ANCHORED" 'git commit -m x'
check 2 "^ で頭を決めた allowlist は、根でない同じ名前のフォルダを外さない" "$ANCHORED_MISS" 'git commit -m x' 'src/tests/fixtures/f.txt:1'
check 0 "commit と push 以外の git" "$STAGED" 'git status && git diff --cached --stat'
check 0 "リポジトリの外" "$OUTSIDE" 'git commit -m x'
check 0 "git の無いコマンド" "$STAGED" 'ls -la'

# ── Docker が使えないとき ───────────────────────────────────────
check 2 "docker が PATH に無いとき、秘密の無い変更でも止める" "$CLEAN" 'git commit -m x' 'docker が見つかりません' "PATH=$NODOCKER"
check 2 "Docker が動いていないときは止める" "$CLEAN" 'git commit -m x' 'Cannot connect to the Docker daemon' "PATH=$BROKEN:$PATH"

# ── 逃げ道 ─────────────────────────────────────────────────────
check 0 "HIRUTASU_SECRET_SCAN=0 で調べずに通す" "$STAGED" 'git commit -m x' '' "HIRUTASU_SECRET_SCAN=0"
check 0 "HIRUTASU_SECRET_SCAN=0 なら docker が無くても通す" "$STAGED" 'git commit -m x' '' "HIRUTASU_SECRET_SCAN=0" "PATH=$NODOCKER"
check 2 "コマンドの前に書いた HIRUTASU_SECRET_SCAN=0 では外れない" "$STAGED" 'HIRUTASU_SECRET_SCAN=0 git commit -m x'

# ── push ───────────────────────────────────────────────────────
REMOTE="$TMP/remote.git"
git init -q --bare "$REMOTE"

PUSH_LEAK="$TMP/push-leak"      # 鍵を入れた commit が、まだリモートに無い
newrepo "$PUSH_LEAK"
g -C "$PUSH_LEAK" remote add origin "$REMOTE"
g -C "$PUSH_LEAK" push -q origin HEAD:refs/heads/base
printf 'KEY=%s\n' "$FAKE_KEY" >"$PUSH_LEAK/leak.txt"
g -C "$PUSH_LEAK" add leak.txt
g -C "$PUSH_LEAK" commit -q -m leak

PUSH_CLEAN="$TMP/push-clean"    # まだリモートに無い commit に、秘密が無い
newrepo "$PUSH_CLEAN"
printf 'more\n' >>"$PUSH_CLEAN/README.md"
g -C "$PUSH_CLEAN" commit -q -am more

PUSH_OLD="$TMP/push-old"        # 鍵を入れた commit は、もうリモートにある（新しい分だけ調べる）
newrepo "$PUSH_OLD"
g -C "$PUSH_OLD" remote add origin "$REMOTE"
printf 'KEY=%s\n' "$FAKE_KEY" >"$PUSH_OLD/leak.txt"
g -C "$PUSH_OLD" add leak.txt
g -C "$PUSH_OLD" commit -q -m leak
g -C "$PUSH_OLD" push -q origin HEAD:refs/heads/old
g -C "$PUSH_OLD" fetch -q origin
printf 'more\n' >>"$PUSH_OLD/README.md"
g -C "$PUSH_OLD" commit -q -am more

NO_REMOTE="$TMP/no-remote"      # リモートが無く、鍵を入れた commit が 1 つ前にある
newrepo "$NO_REMOTE"
printf 'KEY=%s\n' "$FAKE_KEY" >"$NO_REMOTE/old.txt"
g -C "$NO_REMOTE" add old.txt
g -C "$NO_REMOTE" commit -q -m leak
printf 'more\n' >>"$NO_REMOTE/README.md"
g -C "$NO_REMOTE" commit -q -am more

PUSH_WT="$TMP/push-worktree"    # worktree から（git のフォルダが別の場所にある）
g -C "$PUSH_LEAK" worktree add -q -b feat/wt "$PUSH_WT" 2>/dev/null
printf 'KEY2=%s\n' "$FAKE_KEY" >"$PUSH_WT/staged.txt"
g -C "$PUSH_WT" add staged.txt

check 2 "鍵を入れた commit の push は止める" "$PUSH_LEAK" 'git push origin HEAD' 'leak.txt:1'
check 2 "リモートの無いリポジトリは全部の履歴を見る" "$CLEAN" "git -C \"$NO_REMOTE\" push -u origin main" 'old.txt:1'
check 0 "秘密の無い commit の push は通す" "$PUSH_CLEAN" 'git push -u origin main'
check 0 "リモートにもうある commit は調べない" "$PUSH_OLD" 'git push origin HEAD'
check 2 "worktree からの push" "$PUSH_WT" 'git push -u origin feat/wt' 'leak.txt:1'
check 2 "worktree でステージした鍵の commit" "$PUSH_WT" 'git commit -m x' 'staged.txt:1'
check 2 "commit と push を && でつなぐ" "$CLEAN" "cd \"$PUSH_LEAK\" && git commit --allow-empty -m x && git push"
check 2 "push で docker が PATH に無いときは止める" "$PUSH_CLEAN" 'git push' 'docker が見つかりません' "PATH=$NODOCKER"

# commit のときに外したものが、push のときにも外れること（同じ .gitleaks.toml で結果が食い違わない）
g -C "$ANCHORED" add tests/fixtures/untracked.txt
g -C "$ANCHORED" commit -q -m fixtures
check 0 "^ で頭を決めた allowlist が push でも効く" "$ANCHORED" 'git push -u origin main'

# ── 壊れた入力 ─────────────────────────────────────────────────
printf 'not json' | bash "$HOOK" >/dev/null 2>&1
if [ $? = 0 ]; then pass=$((pass + 1)); else fail=$((fail + 1)); echo 'FAIL  壊れた JSON は通す'; fi
printf '{"tool_name":"Edit","tool_input":{"file_path":"a.txt"}}' | bash "$HOOK" >/dev/null 2>&1
if [ $? = 0 ]; then pass=$((pass + 1)); else fail=$((fail + 1)); echo 'FAIL  command の無い入力は通す'; fi

total=$((pass + fail))
if [ "$fail" -gt 0 ]; then
    printf 'NG  test-secret-scan-gate: %d/%d passed\n' "$pass" "$total"
    exit 1
fi
printf 'OK  test-secret-scan-gate: %d/%d passed\n' "$pass" "$total"
