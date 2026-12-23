"""`destructive-restore-gate.sh` の分類の部分（Bash のコマンドの文字列 → 種類）。

元は Atlas の `.claude/hooks/destructive-restore-classify.py`。ひるたす向けに直した。

## なぜ別のファイルか

sh の中に `python -c '...'` で埋め込むと、正規表現のバックスラッシュが sh と python の
二重のエスケープで壊れる（Atlas で実際に壊れた）。分類は正規表現の塊なので、ファイルに出す。

## 出力（stdout に 1 語）

- `forbidden` — `git stash`（全部のサブコマンド）・`git add -A`・`git add --all`・`git add .`。
  このリポジトリでは使わない（CLAUDE.md の「git と PR」）。作業ツリーの状態に関係なく止める
- `clean` — `git clean -f…`。未追跡のファイルを消すので、呼ぶ側は未追跡も含めて汚れを見る
- `other` — 追跡しているファイルを戻す・捨てるコマンド
- `` （空）— 対象外

1 つのコマンドに複数あるときは、`forbidden` → `clean` → `other` の順に強い方を返す。

## 分類の勘所

1. コマンドの位置の git だけを見る。頭・`;`・`&&`・`||`・`|`・`(`・`{`・改行の直後に限る。
   先に heredoc の本文（`<<EOF` から `EOF` だけの行まで）を除き、引用符の中身は 1 つの語として扱う。
   こうしないと、commit の説明や PR の本文（ふつう heredoc で書く）に `git stash` と書いただけで止まる。
   間違って止めると hook ごと外される。
   ただし二重引用符の中の `$(...)` は sh が実際に実行するので、中身を 1 つのコマンドとして別に見る
   （`echo "$(git stash list)"` を通さない）。
2. `git` とサブコマンドの間の `-C <path>`・`-c <k=v>`・`--no-pager`・`--git-dir=<p>`・`-P` を許す
   （`git -c a=b stash` で抜けないように）。
3. `git checkout` は `--` を要らないとする。`git checkout .`・`git checkout HEAD <path>` も捨てる書き方。
   ブランチの切り替え（`git checkout <branch>`・`-b`）とは、パスらしさ（`.`・`/`・`*`）で分ける。
   ⚠️ `/` を含むブランチ名（`feat/x`）への切り替えもパスに見えて、汚れがあると止まる。
   ブランチの切り替えには `git switch` を使う（こちらは見ない）。
4. `git restore --staged`（`-S`）は index を戻すだけで、作業ツリーを壊さないので通す。
   ただし `--worktree`（`-W`）も付いていたら作業ツリーも戻すので止める。
   この判定は `git restore` の 1 回ごとに行う（`git restore --staged a && git reset --hard` を通さない）。
5. `git clean` のフラグは分けて書ける（`git clean -d -f`）。clean のあとの全部の語から探す。
"""
import re
import sys

# heredoc の始まり（`<<EOF`・`<<-EOF`・`<<'EOF'`・`<<"EOF"`）。`<<<`（here-string）は見ない。
_HEREDOC = re.compile(r"""(?<!<)<<(?!<)(-?)\s*(['"]?)([A-Za-z_][A-Za-z0-9_]*)\2""")
# コマンドの位置の前に置ける、環境変数の前置き（`FOO=bar git …`）
_ASSIGN = re.compile(r"[A-Za-z_][A-Za-z0-9_]*=")
# `git` とサブコマンドの間の `--no-pager`・`--git-dir=<p>` など
_LONG_OPT = re.compile(r"--[A-Za-z-]+(?:=.*)?")
_SUB = re.compile(r"[a-z][a-z-]*")
# 区切り（この語の直後がコマンドの位置になる）
_SEP = object()


def _strip_heredocs(cmd: str) -> str:
    """heredoc の本文の行を除く（始まりの行は残す）。閉じていなければ、後ろを全部除く。"""
    out: list[str] = []
    pending: list[tuple[bool, str]] = []  # 本文を待っている heredoc（タブを除くか, 終わりの語）
    for line in cmd.split("\n"):
        if pending:
            strip_tabs, word = pending[0]
            body = line.lstrip("\t") if strip_tabs else line
            if body.rstrip("\r") == word:
                pending.pop(0)
            continue
        out.append(line)
        pending = [(m.group(1) == "-", m.group(3)) for m in _HEREDOC.finditer(line)]
    return "\n".join(out)


def _subst_end(cmd: str, i: int) -> int:
    """`$(` の直後の i から、対応する `)` の位置を返す（入れ子を数える）。閉じていなければ len(cmd)。

    中の引用符の中にある `(` `)` は数えない。
    """
    depth, n = 1, len(cmd)
    while i < n:
        c = cmd[i]
        if c == "\\":
            i += 2
            continue
        if c == "'":
            j = cmd.find("'", i + 1)
            i = n if j < 0 else j + 1
            continue
        if c == '"':
            i += 1
            while i < n and cmd[i] != '"':
                i += 2 if cmd[i] == "\\" else 1
            i += 1
            continue
        if c == "(":
            depth += 1
        elif c == ")":
            depth -= 1
            if depth == 0:
                return i
        i += 1
    return n


def _words(cmd: str, subs: list[str]) -> list:
    """sh の語に分ける。区切り（`;` `&` `|` `(` `)` 改行）は _SEP で返す。

    引用符の中身は、中に `;` や改行があっても 1 つの語にする。`#` で始まる語から行の終わりまでは除く。
    二重引用符の中の `$(...)` の中身は、実行されるコマンドなので subs に足す（語の文字としても残す）。
    """
    words: list = []
    buf: list[str] = []
    inword = False
    i, n = 0, len(cmd)

    def flush() -> None:
        nonlocal inword
        if inword:
            words.append("".join(buf))
        buf.clear()
        inword = False

    while i < n:
        c = cmd[i]
        if c == "\\":
            if i + 1 < n and cmd[i + 1] != "\n":  # 行の続き（`\` と改行）は語を切らない
                buf.append(cmd[i + 1])
                inword = True
            i += 2
        elif c == "'":
            j = cmd.find("'", i + 1)
            j = n if j < 0 else j
            buf.append(cmd[i + 1 : j])
            inword = True
            i = j + 1
        elif c == '"':
            i += 1
            while i < n and cmd[i] != '"':
                if cmd.startswith("$(", i):
                    end = _subst_end(cmd, i + 2)
                    subs.append(cmd[i + 2 : end])
                    buf.append(cmd[i : end + 1])
                    i = end + 1
                    continue
                if cmd[i] == "\\" and i + 1 < n:
                    i += 1
                buf.append(cmd[i])
                i += 1
            inword = True
            i += 1
        elif c in " \t\r":
            flush()
            i += 1
        elif c == "#" and not inword:
            while i < n and cmd[i] != "\n":
                i += 1
        elif c in ";&|()\n":
            flush()
            words.append(_SEP)
            i += 1
        else:
            buf.append(c)
            inword = True
            i += 1
    flush()
    return words


def _git_calls(cmd: str):
    """コマンドの位置にある `git <サブコマンド> <引数…>` を (サブコマンド, 引数) で返す。

    二重引用符の中の `$(...)` の中身も、同じように見る（最後に再帰で）。
    """
    subs: list[str] = []
    words = _words(_strip_heredocs(cmd), subs)
    yield from _git_calls_in(words)
    for sub_cmd in subs:
        yield from _git_calls(sub_cmd)


def _git_calls_in(words: list):
    """語の並びから、コマンドの位置にある `git <サブコマンド> <引数…>` を返す。"""
    i, n = 0, len(words)
    at_cmd = True
    while i < n:
        w = words[i]
        if w is _SEP or w == "{":
            at_cmd = True
            i += 1
            continue
        if not at_cmd:
            i += 1
            continue
        at_cmd = False
        while i < n and isinstance(words[i], str) and _ASSIGN.match(words[i]):
            i += 1
        if i >= n or words[i] != "git":
            continue
        i += 1
        while i < n and isinstance(words[i], str):
            o = words[i]
            if o in ("-C", "-c"):
                i += 2
            elif o == "-P" or _LONG_OPT.fullmatch(o):
                i += 1
            else:
                break
        if i >= n or not isinstance(words[i], str) or not _SUB.fullmatch(words[i]):
            continue
        sub = words[i]
        i += 1
        args = []
        while i < n and words[i] is not _SEP:
            args.append(words[i])
            i += 1
        yield sub, args


def _short_has(tok: str, ch: str) -> bool:
    """`-fd` のような短いフラグの塊に ch が入っているか。"""
    return tok.startswith("-") and not tok.startswith("--") and ch in tok[1:]


def _is_add_all(args: list[str]) -> bool:
    return any(t in (".", "./", "--all") or _short_has(t, "A") for t in args)


def _is_restore_destructive(args: list[str]) -> bool:
    staged = any(t == "--staged" or _short_has(t, "S") for t in args)
    worktree = any(t == "--worktree" or _short_has(t, "W") for t in args)
    return worktree or not staged


def _is_checkout_destructive(args: list[str]) -> bool:
    if not args:
        return False
    # git checkout [<何か>] -- <path>
    if "--" in args[:2]:
        return True
    # git checkout HEAD… <何か>（HEAD のあとに引数が続けばパスとみなす）
    if args[0].startswith("HEAD") and len(args) >= 2:
        return True
    # git checkout <pathspec>  pathspec = "." か、`/` か `*` を含むもの
    # ⚠️ `-b` などのフラグで始まるものは見ない（`git checkout -b feat/x` を止めないため）
    first = args[0]
    return first == "." or (not first.startswith("-") and ("/" in first or "*" in first))


def _is_clean_force(args: list[str]) -> bool:
    return any(t == "--force" or _short_has(t, "f") for t in args)


def classify(cmd: str) -> str:
    kinds = set()
    for sub, args in _git_calls(cmd):
        if sub == "stash" or (sub == "add" and _is_add_all(args)):
            kinds.add("forbidden")
        elif sub == "clean" and _is_clean_force(args):
            kinds.add("clean")
        elif (
            (sub == "restore" and _is_restore_destructive(args))
            or (sub == "reset" and "--hard" in args)
            or (sub == "checkout" and _is_checkout_destructive(args))
        ):
            kinds.add("other")
    for k in ("forbidden", "clean", "other"):
        if k in kinds:
            return k
    return ""


if __name__ == "__main__":
    # stdin と stdout を UTF-8 に固定する（絵文字 1 つで落ちて、黙って通すのを防ぐ）
    sys.stdin.reconfigure(encoding="utf-8")
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stdout.write(classify(sys.stdin.read()))
