"""`destructive-restore-gate.sh` の分類の部分（Bash のコマンドの文字列 → 種類）。

元は Atlas の `.claude/hooks/destructive-restore-classify.py`。昼タス向けに直した。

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

1. コマンドの位置の git だけを見る。行の頭・`;`・`&&`・`||`・`|`・`(`・`{` の直後に限る。
   こうしないと「文字列の中に `git checkout` と書いただけ」で止まる。間違って止めると hook ごと外される。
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
import shlex
import sys

# コマンドの位置（行の頭 / 区切りの直後）。`FOO=bar git …` の環境変数の前置きも許す。
_VAL = r"""(?:"[^"]*"|'[^']*'|\S+)"""
_GLOBAL_OPTS = r"(?:\s+(?:-C\s+" + _VAL + r"|-c\s+" + _VAL + r"|--[A-Za-z-]+(?:=" + _VAL + r")?|-P))*"
CMD = re.compile(
    r"(?:^|[\n;|&({])\s*(?:[A-Za-z_][A-Za-z0-9_]*=\S*\s+)*git"
    + _GLOBAL_OPTS
    + r"\s+([a-z][a-z-]*)([^\n;|&)]*)"
)


def _tokens(rest: str) -> list[str]:
    try:
        return shlex.split(rest)
    except ValueError:
        # 引用符が閉じていないときなど。空白で分けるだけにする
        return rest.split()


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
    for m in CMD.finditer(cmd):
        sub, args = m.group(1), _tokens(m.group(2))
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
