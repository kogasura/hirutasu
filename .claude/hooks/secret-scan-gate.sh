#!/usr/bin/env bash
# PreToolUse(Bash) hook — `git commit` と `git push` の前に gitleaks で秘密を探し、当たれば止める。
#
# 新しく作った（設計書 §16-2・ユーザーの決定 D-34）。
#
# ## なぜ要るか
#
# 秘密（Stripe の鍵など）は、一度 commit して push すると戻せない。履歴から消しても、鍵は作り直すしかない。
# だから commit と push の前に調べる。
#
# ## 何を調べるか
#
#   - `git commit` のとき: この commit に入りうる変更を全部。
#       - ステージした変更（index の中身）
#       - ステージしていない、追跡しているファイルの変更（`git commit -a` や `git add x && git commit` で入る）
#       - 未追跡で、.gitignore に当たらないファイル（`git add new && git commit` で入る）
#     ファイルを丸ごと調べる（足した行だけではない）。
#   - `git push` のとき: どのリモートのブランチにも無い commit（`HEAD` とローカルのブランチから）。
#     リモートが無いときは、全部の履歴になる。
#   - 対象のリポジトリは `main-branch-block.sh` と同じ順で決める
#     （最後の `cd` / `pushd` → `git -C <path>` → `git --git-dir=<p>` → hook が走っている場所）。
#   - リポジトリに `.gitleaks.toml` があれば、それを使う。無ければ gitleaks の既定のルール。
#
# gitleaks は手元に入れず、Docker の版を固定した image で叩く。出す結果に秘密の値は出さない
# （`--redact` を付け、ルールの名前・ファイル・行だけを出す）。
#
# ## 止めるとき
#
#   - 秘密が見つかったとき（exit 2）。
#   - 調べられないとき（Docker が無い・動いていない・image を取れないなど）も止める（exit 2）。
#     秘密は戻せないので、調べられないときは通さない。
#   - 対象のリポジトリを決められないとき（`cd` や `git -C` の先がフォルダとして見つからない）も止める（exit 2）。
#     前の `cd` から見た相対のパス（`cd /a && cd b`）や、`~`・`$HOME` 以外の変数は決められない。
#     cd が 2 つ以上あって最後が相対なら、hook の場所に同じ名前のフォルダがあっても止める。
#
# ## 止めないもの
#
#   - `git commit`・`git push` を含まないコマンド。
#   - 調べるものが無いとき（変更が無い・push する commit が無い）。
#   - リポジトリの外のとき・git が無いとき（守るものが無い）。
#   - python が無いとき（stdin の JSON を読めない）。
#
# ## 逃げ道
#
#   - 環境変数 `HIRUTASU_SECRET_SCAN=0` を付けて Claude Code を起動すると、hook ごと切れる。
#     コマンドの前に書く（`HIRUTASU_SECRET_SCAN=0 git commit`）のでは効かない（hook はコマンドの外で走る）。
#   - gitleaks の誤検知は、hook を切るのではなく `.gitleaks.toml` の allowlist で外す。
#
# ## 作りの決まり
#
#   - jq に頼らない。stdin の JSON は python で読む。
#   - commit のときは、調べるファイルを tar にして標準入力で入れ物に渡す（bind mount が空に見えて、
#     黙って通すのを防ぐ）。push のときは git のフォルダを読み取りだけで mount する
#     （見えなければ gitleaks が失敗するので、止まる側に倒れる）。
#   - commit のときは、ステージした物と作業ツリーの物を別々に `cd <そこ> && gitleaks dir .` で調べる。
#     見つかったもののパスが、push のときと同じくリポジトリの根からの形（`tests/fixtures/x.txt`）になり、
#     `.gitleaks.toml` の allowlist の `^tests/fixtures/` が commit と push の両方で効く。

set -uo pipefail

payload=$(cat)

# stdin を読み切ってから抜ける（先に抜けると、書く側が SIGPIPE で落ちることがある）
[ "${HIRUTASU_SECRET_SCAN:-1}" = "0" ] && exit 0

GITLEAKS_IMAGE='zricethezav/gitleaks:v8.30.1@sha256:c00b6bd0aeb3071cbcb79009cb16a60dd9e0a7c60e2be9ab65d25e6bc8abbb7f'
# 秘密が見つかったときの gitleaks の exit（ほかの失敗の exit と分けるため）
LEAK_EXIT=99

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
# `git` とサブコマンドの間のオプションを何個でも許す（main-branch-block.sh と同じ形）
VAL="(\"[^\"]*\"|'[^']*'|[^[:space:]]+)"
OPTS="([[:space:]]+(-c[[:space:]]+${VAL}|--[a-z-]+(=${VAL})?|-p))*"
want_commit=0
want_push=0
printf '%s' "$lc" | grep -qE "(^|[^a-z-])git${OPTS}[[:space:]]+commit([^a-z-]|$)" && want_commit=1
printf '%s' "$lc" | grep -qE "(^|[^a-z-])git${OPTS}[[:space:]]+push([^a-z-]|$)" && want_push=1
[ "$want_commit" = 0 ] && [ "$want_push" = 0 ] && exit 0

# 対象のリポジトリを決める: 最後の `cd` / `pushd` → `git -C` → `git --git-dir=` → cwd
# （main-branch-block.sh と同じ）
cds=$(printf '%s' "$cmd" \
    | grep -oE "(^|;|&&|\|\||\(|\{)[[:space:]]*(cd|pushd)[[:space:]]+(\"[^\"]+\"|'[^']+'|[^;&|()[:space:]]+)")
# cd / pushd の数（2 つ以上で最後が相対なら、前の cd から見たパスなので決められない）
cd_count=$(printf '%s' "$cds" | grep -c .)
target=$(printf '%s' "$cds" \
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

block() {
    cat >&2 <<EOF
[BLOCKED] $1（secret-scan-gate.sh）

$2

  秘密を commit や push しないでください。鍵は .env（コミットしない）に置きます（CLAUDE.md の「鍵とパスワード」）。
  誤検知なら .gitleaks.toml の allowlist で外す。hook ごと切るのは、Claude Code を
  HIRUTASU_SECRET_SCAN=0 で起動したときだけです（ユーザーに聞いてから）。
EOF
    exit 2
}

# `~` と `$HOME` だけは展開する（ほかの変数や、前の `cd` から見た相対のパスは決められない）
# shellcheck disable=SC2088,SC2016  # 書かれた文字のまま比べる
case "$target" in
    "~" | "~/"*) target="$HOME${target#\~}" ;;
    '$HOME' | '$HOME/'*) target="$HOME${target#\$HOME}" ;;
    '${HOME}' | '${HOME}/'*) target="$HOME${target#\$\{HOME\}}" ;;
esac

if [ -n "$target" ]; then
    # 決められないまま hook の場所のリポジトリを調べると、黙って通してしまう。
    # 前の cd から見た相対のパス（`cd /a && cd app`）は、hook の場所に同じ名前のフォルダがあっても使わない
    case "$target" in
        /*) ;;
        *) [ "$cd_count" -ge 2 ] && block "秘密を調べられないので止めています" "  対象のリポジトリ（$target）を決められませんでした。絶対のパスで cd するか、git -C <絶対のパス> を使ってください。" ;;
    esac
    [ -d "$target" ] || block "秘密を調べられないので止めています" "  対象のリポジトリ（$target）を決められませんでした。絶対のパスで cd するか、git -C <絶対のパス> を使ってください。"
    G=(git -C "$target")
elif [ -n "$gitdir" ]; then
    G=(git --git-dir="$gitdir")
else
    G=(git)
fi
"${G[@]}" rev-parse --git-dir >/dev/null 2>&1 || exit 0

# gitleaks の JSON の結果から、ルールの名前・ファイル・行・commit だけを出す（秘密の値は出さない）。
# commit のときは JSON の配列が 2 つ続けて来る（ステージした物と作業ツリーの物）。
summarize() {
    "$PY" -c '
import json, sys
sys.stdin.reconfigure(encoding="utf-8")
sys.stdout.reconfigure(encoding="utf-8")
text = sys.stdin.read()
dec = json.JSONDecoder()
items, i = [], 0
while True:
    while i < len(text) and text[i].isspace():
        i += 1
    if i >= len(text):
        break
    try:
        obj, i = dec.raw_decode(text, i)
    except ValueError:
        break
    if isinstance(obj, list):
        items += obj
for f in items[:20]:
    where = "%s:%s" % (f.get("File") or "", f.get("StartLine"))
    commit = (f.get("Commit") or "")[:12]
    print("    - %s  %s%s" % (f.get("RuleID"), where, ("  (commit " + commit + ")") if commit else ""))
if len(items) > 20:
    print("    - ほか %d 件" % (len(items) - 20))
'
}

# 調べられなかったときの理由（docker の stderr の最後の数行）
reason_of() {
    grep -v '^[[:space:]]*$' "$TMP/err" | tail -3 | sed 's/^/    /'
}

# gitleaks の結果を見る。秘密が見つかれば止め、gitleaks が失敗すれば「調べられない」で止める。
# $1=exit $2=gitleaks の JSON $3=見出し $4=見つかったものの中身 $5=あとに足す文（無くてよい）
judge() {
    [ "$1" = 0 ] && return 0
    if [ "$1" = "$LEAK_EXIT" ]; then
        block "$3" "  見つかったもの（$4。値は出しません）:
$(printf '%s' "$2" | summarize)${5:+

$5}"
    fi
    block "秘密を調べられないので止めています" "  gitleaks（Docker）が失敗しました（exit $1）。Docker が動いているか確かめてください。
$(reason_of)"
}

if ! command -v docker >/dev/null 2>&1; then
    block "秘密を調べられないので止めています" "  docker が見つかりません。gitleaks は Docker で動かします。Docker Desktop を起こしてからやり直してください。"
fi

TMP=$(mktemp -d) || block "秘密を調べられないので止めています" "  一時フォルダを作れませんでした。"
trap 'rm -rf "$TMP"' EXIT

top=$("${G[@]}" rev-parse --show-toplevel 2>/dev/null)
config=""
[ -n "$top" ] && [ -f "$top/.gitleaks.toml" ] && config="$top/.gitleaks.toml"

# ── commit: この commit に入りうるファイルを集めて、丸ごと調べる ─────────
if [ "$want_commit" = 1 ] && [ -n "$top" ]; then
    mkdir -p "$TMP/scan/staged" "$TMP/scan/worktree" "$TMP/cfg"
    # ステージした変更（index の中身を取り出す）
    while IFS= read -r -d '' f; do
        mkdir -p "$TMP/scan/staged/$(dirname "$f")"
        "${G[@]}" cat-file blob ":$f" >"$TMP/scan/staged/$f" 2>/dev/null || rm -f "$TMP/scan/staged/$f"
    done < <("${G[@]}" diff --cached --name-only -z --no-renames --diff-filter=ACMT 2>/dev/null)
    # ステージしていない変更と、未追跡のファイル（作業ツリーの中身を写す。リンクは追わない）
    while IFS= read -r -d '' f; do
        [ -f "$top/$f" ] && [ ! -L "$top/$f" ] || continue
        mkdir -p "$TMP/scan/worktree/$(dirname "$f")"
        cp "$top/$f" "$TMP/scan/worktree/$f" 2>/dev/null || true
    done < <(
        "${G[@]}" diff --name-only -z --no-renames --diff-filter=ACMT 2>/dev/null
        # `:/` と --full-name で、cd の先がリポジトリの下のフォルダでも、全部を根からのパスで出す
        "${G[@]}" ls-files --others --exclude-standard --full-name -z -- ':/' 2>/dev/null
    )

    if [ -n "$(find "$TMP/scan" -type f -print -quit)" ]; then
        cfg_args=()
        if [ -n "$config" ]; then
            cp "$config" "$TMP/cfg/.gitleaks.toml"
            # source の下に .gitleaks.toml があると gitleaks が自分で読むので、明示して渡す
            cfg_args=(-c /work/cfg/.gitleaks.toml)
        fi
        # 入れ物の中で、staged と worktree を 1 つずつ `cd <そこ> && gitleaks dir .` で調べる。
        # どちらかで見つかれば $LEAK_EXIT、gitleaks が失敗すればその exit で抜ける。
        # shellcheck disable=SC2016  # 入れ物の中の sh で展開する
        out=$(tar -C "$TMP" -cf - scan cfg 2>/dev/null | docker run --rm -i --network none --entrypoint sh "$GITLEAKS_IMAGE" -c '
            leak=$1; shift
            mkdir -p /work && tar -xf - -C /work || exit 3
            rc=0
            for d in staged worktree; do
                cd "/work/scan/$d" || exit 3
                gitleaks dir . "$@" --redact --no-banner --no-color --exit-code "$leak" --report-format json --report-path "/work/out-$d.json"
                r=$?
                if [ "$r" = "$leak" ]; then rc=$r; elif [ "$r" != 0 ]; then exit "$r"; fi
            done
            cat /work/out-staged.json /work/out-worktree.json
            exit "$rc"' sh "$LEAK_EXIT" "${cfg_args[@]}" \
            2>"$TMP/err")
        judge "$?" "$out" "commit に入る変更に秘密らしいものがあるので止めています" "ルール・ファイル:行"
    fi
fi

# ── push: どのリモートのブランチにも無い commit を調べる ─────────────────
if [ "$want_push" = 1 ]; then
    head=$("${G[@]}" rev-parse --verify -q HEAD 2>/dev/null)
    common=$("${G[@]}" rev-parse --path-format=absolute --git-common-dir 2>/dev/null)
    count=$("${G[@]}" rev-list --count ${head:+"$head"} --branches --not --remotes 2>/dev/null)
    if [ -n "$common" ] && [ -n "$count" ] && [ "$count" != 0 ]; then
        mounts=(-v "$common:/repo.git:ro")
        cfg_args=()
        if [ -n "$config" ]; then
            mounts+=(-v "$config:/cfg/.gitleaks.toml:ro")
            cfg_args=(-c /cfg/.gitleaks.toml)
        fi
        # 入れ物は root で動き、フォルダの持ち主と違うので、safe.directory を外から渡す
        out=$(docker run --rm --network none "${mounts[@]}" \
            -e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0='*' \
            "$GITLEAKS_IMAGE" git /repo.git "${cfg_args[@]}" \
            --log-opts="${head:+$head }--branches --not --remotes" \
            --redact --no-banner --no-color --exit-code "$LEAK_EXIT" --report-format json --report-path - \
            2>"$TMP/err")
        judge "$?" "$out" "push する commit に秘密らしいものがあるので止めています" "ルール・ファイル:行・commit" \
            "  push の前に、その commit から秘密を抜いてください（履歴を書き換える操作は、ユーザーに聞いてから）。"
    fi
fi

exit 0
