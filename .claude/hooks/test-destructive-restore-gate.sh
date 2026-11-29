#!/usr/bin/env bash
# `destructive-restore-gate.sh` の試験。
#
# hook は壊れても黙って通すだけで、誰も気づけない。だから「止めるものを止める」だけでなく
# 「止めてはいけないものを止めない」も固める。間違って止めると、hook ごと外される。
#
# 試験は一時フォルダに作った使い捨ての git のリポジトリの中で行う。このリポジトリの履歴とブランチは変えない。
#
# 実行: bash .claude/hooks/test-destructive-restore-gate.sh

set -uo pipefail
HOOK="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/destructive-restore-gate.sh"
SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"

# 呼び出し元の作業ツリーを覚えておく。
# 下の `cd` が失敗すると、本物の作業ツリーで git config・commit・ファイルの復元が走ってしまう
# （Atlas で共有の `.git/config` の user.* が書き換わった前例がある）。
ORIG_ROOT=$(git rev-parse --show-toplevel 2>/dev/null || echo "")

TMP=$(mktemp -d)
# `set -e` は足さない（`check()` が `rc=$?` と `grep -q` の非 0 を使うため）。
# `-n` ではなく `-d` で見る（`mktemp` が無いパスを返すと、`git init` がそこを作ってしまう）。
[ -d "$TMP" ] || { echo "ABORT: mktemp -d がフォルダを返しませんでした（$TMP）" >&2; exit 1; }
trap 'rm -rf "$TMP"' EXIT

git init -q "$TMP/repo" || { echo "ABORT: git init に失敗しました（$TMP/repo）" >&2; exit 1; }
cd "$TMP/repo" || { echo "ABORT: cd に失敗しました（$TMP/repo）— 本物の作業ツリーでは続けません" >&2; exit 1; }

# cd が通ったのに、呼び出し元と同じ場所にいる場合を止める。
HERE_ROOT=$(git rev-parse --show-toplevel 2>/dev/null || echo "")
if [ -z "$HERE_ROOT" ] || { [ -n "$ORIG_ROOT" ] && [ "$HERE_ROOT" = "$ORIG_ROOT" ]; }; then
    echo "ABORT: 使い捨てのリポジトリに入れていません（here=$HERE_ROOT orig=$ORIG_ROOT）" >&2
    exit 1
fi

# 着いた先が、まだ何もコミットしていないリポジトリであることを確かめる。
# 第三の本物のリポジトリ（同じリポジトリの別の worktree など）に着いた場合を止める。
if git rev-parse --verify HEAD >/dev/null 2>&1; then
    echo "ABORT: 着いた先にもうコミットがあります（使い捨てのリポジトリではありません・here=$HERE_ROOT）" >&2
    exit 1
fi

git config user.email t@e.st; git config user.name t
echo base > a.txt; git add a.txt; git commit -qm init

pass=0; fail=0

# 実際の Claude Code の入力の形（tool_name と tool_input.command）で JSON を作る。
# 生の UTF-8 で書く（\uXXXX にしない）。
mkpayload() {
    python3 -c 'import json,sys; print(json.dumps({"tool_name":"Bash","tool_input":{"command":sys.argv[1]}}, ensure_ascii=False))' "$1"
}

# $1=説明 $2=コマンド $3=期待（block|allow）
# 止めたとき（exit 2）は、stderr に理由（[BLOCKED]）が出ていることも見る。
check() {
    local label="$1" cmd="$2" want="$3"
    local payload out rc
    payload=$(mkpayload "$cmd")
    out=$(printf '%s' "$payload" | bash "$HOOK" 2>&1); rc=$?
    local got="allow"
    [ "$rc" -eq 2 ] && got="block"
    [ "$rc" -ne 0 ] && [ "$rc" -ne 2 ] && got="error"
    if [ "$got" = "block" ] && ! printf '%s' "$out" | grep -q '^\[BLOCKED\]'; then got="block-no-reason"; fi
    if [ "$got" = "$want" ]; then
        pass=$((pass+1)); printf 'PASS  %s\n' "$label"
    else
        fail=$((fail+1)); printf 'FAIL  %s（期待=%s 実際=%s rc=%s）\n' "$label" "$want" "$got" "$rc"
        printf '%s\n' "$out" | head -3 | sed 's/^/      /'
    fi
}

echo "--- 作業ツリーがきれいなとき（消すものが無い）---"
check "きれい: git checkout -- は通す"          'git checkout -- a.txt'          allow
check "きれい: git reset --hard は通す"         'git reset --hard'               allow
check "きれい: git stash でも止める"            'git stash'                      block
check "きれい: git stash pop でも止める"        'git stash pop'                  block
check "きれい: git add -A でも止める"           'git add -A'                     block
check "きれい: git add <ファイル名> は通す"     'git add a.txt'                  allow

echo ""
echo "--- 未コミットの変更があるとき ---"
echo dirty >> a.txt
check "git checkout -- <path> を止める"        'git checkout -- a.txt'          block
check "git checkout -- . を止める"             'git checkout -- .'              block
check "git checkout HEAD -- <path> を止める"   'git checkout HEAD -- a.txt'     block
check "絵文字が入っても止める"                 'git checkout -- a.txt  # ⚠️ 戻す' block
check "git restore <path> を止める"            'git restore a.txt'              block
check "git restore . を止める"                 'git restore .'                  block
check "git reset --hard を止める"              'git reset --hard'               block
check "git reset -q --hard を止める"           'git reset -q --hard'            block
check "git clean -fd を止める"                 'git clean -fd'                  block
check "git clean -d -f（フラグを分けて書く）を止める" 'git clean -d -f'          block
check "git clean --force を止める"             'git clean --force'              block
check "git checkout .（-- なし）を止める"      'git checkout .'                 block
check "git checkout HEAD .（-- なし）を止める" 'git checkout HEAD .'            block
check "git checkout HEAD <path>（-- なし）を止める" 'git checkout HEAD a.txt'   block
check "git restore --staged --worktree を止める" 'git restore --staged --worktree a.txt' block
check "restore --staged のあとの reset --hard を止める" 'git restore --staged a.txt && git reset --hard' block

echo ""
echo "--- git stash（全部のサブコマンド）---"
check "git stash を止める"                     'git stash'                      block
check "git stash push を止める"                'git stash push -m wip'          block
check "git stash pop を止める"                 'git stash pop'                  block
check "git stash apply を止める"               'git stash apply'                block
check "git stash list を止める"                'git stash list'                 block
check "git -c で前置きした stash を止める"      'git -c a=b stash'               block
check "git -C で前置きした stash を止める"      'git -C . stash'                 block
check "&& のあとの git stash を止める"          'git status && git stash'        block

echo ""
echo "--- git add -A・--all・. ---"
check "git add -A を止める"                    'git add -A'                     block
check "git add --all を止める"                 'git add --all'                  block
check "git add . を止める"                     'git add .'                      block
check "git add -- . を止める"                  'git add -- .'                   block
check "git add -vA（フラグの塊）を止める"       'git add -vA'                    block
check "commit の前の git add -A を止める"       'git add -A && git commit -m x'  block
check "git add <ファイル名> は通す"            'git add a.txt'                  allow
check "git add <複数のファイル> は通す"        'git add a.txt src/b.php'        allow
check "git add -- <ファイル名> は通す"         'git add -- a.txt'               allow
check "git add -p <ファイル名> は通す"         'git add -p a.txt'               allow

echo ""
echo "--- 止めてはいけないもの ---"
check "ブランチの切り替え（git checkout <branch>）" 'git checkout main'          allow
check "ブランチを作る（git checkout -b）"      'git checkout -b feat/x'         allow
check "git switch は見ない"                    'git switch feat/x'              allow
check "git status"                             'git status --short'             allow
check "git diff"                               'git diff main...HEAD'           allow
check "関係の無いコマンド"                      'composer test'                  allow
check "git restore --staged（index だけ）"     'git restore --staged a.txt'     allow
check "git restore -S（index だけ）"           'git restore -S a.txt'           allow
check "git reset（--hard なし）"               'git reset a.txt'                allow
check "git clean -n（試しに見るだけ）"         'git clean -n'                   allow
check "文字列の中の git checkout"              'echo "use git checkout -- x"'   allow
check "grep の式としての git restore"          'grep -n "git restore" hook.sh'  allow
check "文字列の中の git stash"                 'echo "git stash は使わない"'     allow
check "文字列の中の git add -A"                'grep -rn "git add -A" .claude'  allow
check '-m "a; git stash"（引用符の中の ;）は通す' 'git commit -m "a; git stash"' allow
check "heredoc の commit の説明の中の git stash は通す" "git commit -m \"\$(cat <<'EOF'
chore: hook を足す

git stash と git add -A を止める。
EOF
)\"" allow
check "heredoc の本文の行の git add . は通す"  "cat <<'EOF' > note.txt
git add .
EOF" allow
# shellcheck disable=SC2016  # 書かれた文字のまま hook に渡す
check '二重引用符の中の $(git stash list) は止める' 'echo "$(git stash list)"' block
# shellcheck disable=SC2016  # 書かれた文字のまま hook に渡す
check '-m "$(git stash list)"（説明の中の置換）は止める' 'git commit -m "$(git stash list)"' block
# shellcheck disable=SC2016  # 書かれた文字のまま hook に渡す
check '二重引用符の中の \$(git stash)（実行されない）は通す' 'echo "\$(git stash)"' allow
check "改行のあとの git stash は止める"         "git status
git stash" block
check "heredoc が閉じたあとの git stash は止める" "cat <<'EOF' > note.txt
memo
EOF
git stash" block

echo ""
echo "--- 未追跡のファイルだけが汚れているとき（git clean がいちばん危ない）---"
git checkout -q -- a.txt 2>/dev/null || true   # 使い捨てのリポジトリの、追跡しているファイルの汚れを消す
echo untracked > new.txt                        # 未追跡だけが残る
check "未追跡だけ: git clean -fd を止める"       'git clean -fd'                  block
check "未追跡だけ: git checkout -- は通す"       'git checkout -- a.txt'          allow
rm -f new.txt

echo ""
echo "--- 逃げ道 ---"
echo dirty >> a.txt
check "RESTORE_GATE_BYPASS=APPROVED で通す"    'RESTORE_GATE_BYPASS=APPROVED git checkout -- a.txt' allow
check "RESTORE_GATE_BYPASS=APPROVED でも stash は止める" 'RESTORE_GATE_BYPASS=APPROVED git stash' block
check "RESTORE_GATE_BYPASS=APPROVED でも add -A は止める" 'RESTORE_GATE_BYPASS=APPROVED git add -A' block

_env_check() {  # $1=説明 $2=コマンド
    local rc
    printf '%s' "$(mkpayload "$2")" | SKIP_RESTORE_GATE=1 bash "$HOOK" >/dev/null 2>&1; rc=$?
    if [ "$rc" = 0 ]; then pass=$((pass+1)); echo "PASS  $1"; else fail=$((fail+1)); echo "FAIL  $1（rc=$rc）"; fi
}
_env_check "SKIP_RESTORE_GATE=1 で git reset --hard を通す" 'git reset --hard'
_env_check "SKIP_RESTORE_GATE=1 で git stash を通す"        'git stash'

echo ""
echo "--- 壊れた入力で落ちない ---"
if printf 'not json' | bash "$HOOK" >/dev/null 2>&1; then pass=$((pass+1)); echo "PASS  壊れた JSON は通す"; else fail=$((fail+1)); echo "FAIL  壊れた JSON は通す"; fi
git checkout -q -- a.txt 2>/dev/null || true

echo ""
# 入れ子の実行では、自分を守る試験を回さない（回すと自分を起動し続けて増える）。印は引数で渡す。
case "${1:-}" in --nested|--probe) _NESTED=1 ;; *) _NESTED=0 ;; esac
if [ "$_NESTED" = "1" ]; then
    echo "--- 自分を守る試験は入れ子では回さない（--nested） ---"
else
echo "--- この試験が本物の作業ツリーを壊さないこと ---"
# 使い捨てのリポジトリの中から自分を起動して測る。壊れるのは使い捨ての方だけ。
# 守りは 3 層（`git init` の失敗・`cd` の失敗・`cd` は通ったが場所が違う）。層ごとに撃つ。
#   S1: 使い捨てのリポジトリを作れない → `git init` / `cd` の層
#   S2: 使い捨てのリポジトリの実体が呼び出し元そのもの → `HERE_ROOT` の層
#   S3: 着いた先が第三の本物のリポジトリ → HEAD の検査の層
_selfcheck() {
    local label="$1" victim="$2" fakebin="$3"
    local n0 h0 a0 n1 h1 a1 out rc ok=1
    n0=$(git -C "$victim" config --get user.name); h0=$(git -C "$victim" rev-parse HEAD); a0=$(cat "$victim/a.txt")
    out=$( cd "$victim" && PATH="$fakebin:$PATH" bash "$SELF" --nested 2>&1 )
    rc=$?
    n1=$(git -C "$victim" config --get user.name); h1=$(git -C "$victim" rev-parse HEAD); a1=$(cat "$victim/a.txt")
    # 止まったことと、呼び出し元が無事なことの両方を見る
    [ "$rc" != 0 ] || { echo "FAIL  $label: 止まらなかった（rc=0）"; ok=0; }
    printf '%s' "$out" | grep -q '^ABORT:' || { echo "FAIL  $label: ABORT を出していない"; ok=0; }
    [ "$n1" = "$n0" ] || { echo "FAIL  $label: user.name が書き換わった（$n0 -> $n1）"; ok=0; }
    [ "$h1" = "$h0" ] || { echo "FAIL  $label: 別のコミットが載った"; ok=0; }
    [ "$a1" = "$a0" ] || { echo "FAIL  $label: a.txt が書き換わった（$a0 -> $a1）"; ok=0; }
    [ -e "$victim/new.txt" ] && { echo "FAIL  $label: new.txt が作られた"; ok=0; }
    if [ "$ok" = 1 ]; then pass=$((pass + 1)); echo "PASS  $label"; else fail=$((fail + 1)); printf '%s\n' "$out" | head -3 | sed 's/^/        /'; fi
}

_mkvictim() {  # $1=作る場所
    git init -q "$1" 2>/dev/null
    git -C "$1" config user.email victim@example.test
    git -C "$1" config user.name victim
    echo original > "$1/a.txt"
    git -C "$1" add a.txt >/dev/null 2>&1
    git -C "$1" commit -qm victim-init >/dev/null 2>&1
}

_mkfakebin() {  # $1=作る場所 $2=偽の mktemp -d が返す文字列
    mkdir -p "$1"
    printf '#!/usr/bin/env bash\necho "%s"\n' "$2" > "$1/mktemp"
    chmod +x "$1/mktemp"
}

_expect_abort() {  # $1=説明 $2=起動する場所 $3=偽の bin $4=印
    local out rc
    out=$( cd "$2" && PATH="$3:$PATH" bash "$SELF" "$4" 2>&1 )
    rc=$?
    if [ "$rc" != 0 ] && printf '%s' "$out" | grep -q '^ABORT:'; then
        pass=$((pass + 1)); echo "PASS  $1"
    else
        fail=$((fail + 1)); echo "FAIL  $1: 止まらなかった（rc=$rc）"
        printf '%s\n' "$out" | head -3 | sed 's/^/        /'
    fi
}

# S1: 使い捨てのリポジトリを作れない
_mkvictim "$TMP/v1"
_mkfakebin "$TMP/fb1" "/nonexistent-hirutasu-test"
_selfcheck "作れないとき: 呼び出し元を触らない" "$TMP/v1" "$TMP/fb1"

# S2: `cd` は通るが、着いた先が呼び出し元そのもの。
# 偽の `mktemp -d` が呼び出し元の親を返すので、`$TMP/repo` が呼び出し元になる。
# ここは「止まったか」だけで測る（内側の trap が呼び出し元の親を消すので、無事かでは測れない）。
mkdir -p "$TMP/s2"
_mkvictim "$TMP/s2/repo"
_mkfakebin "$TMP/fb2" "$TMP/s2"
_expect_abort "場所が違うとき: config と commit の前に止まる" "$TMP/s2/repo" "$TMP/fb2" --nested

# S3: 着いた先が第三の本物のリポジトリ（呼び出し元でも使い捨てでもない）。HEAD の検査だけが止められる。
mkdir -p "$TMP/s3"
_mkvictim "$TMP/s3/repo"
_mkvictim "$TMP/s3caller"
_mkfakebin "$TMP/fb3" "$TMP/s3"
_expect_abort "第三のリポジトリに着いたとき: config と commit の前に止まる" "$TMP/s3caller" "$TMP/fb3" --probe

fi

# 件数を固める。飛ばされた検査があれば落とす。ケースを増やしたり減らしたりしたら、この数も直す。
EXPECTED_CASES=73
if [ "$_NESTED" != "1" ] && [ "$((pass + fail))" != "$EXPECTED_CASES" ]; then
    echo ""
    echo "!!! ケースの数が $EXPECTED_CASES ではなく $((pass + fail)) 件だった（飛ばされた検査がある）"
    fail=$((fail + 1))
fi

if [ "$fail" -gt 0 ]; then
    echo "!!! $fail / $((pass+fail)) ケース失敗"
    exit 1
fi
echo "OK  destructive-restore-gate $pass ケースすべて期待どおり"
