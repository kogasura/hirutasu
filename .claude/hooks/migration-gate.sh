#!/usr/bin/env bash
# PreToolUse(Edit|Write|MultiEdit) hook — `database/migrations/` の下のファイルの編集を止め、確かめる点を出す。
#
# 元は Atlas の `.claude/hooks/schema-prisma-gate.sh` の考え。Laravel の migration に当てて作り直した
# （設計書 §16-3・§10-4）。
#
# ## なぜ要るか
#
# migration はデプロイの中で本番の DB に当たる（設計書 §9-4）。サーバーは本番の 1 台だけで、
# ステージングは無い。だから migration を書く前に、ユーザーの承認と下の確認点を挟む。
#
# ## 何を止めるか
#
# Edit・Write・MultiEdit の `tool_input.file_path` が `database/migrations/` の下に当たったら止める（exit 2）。
# 区切りが `\` のパス（Windows）・相対のパスでも見る。
#
# Atlas と同じく、知らせるだけにせず止める。PreToolUse で exit 0 のときの stderr は Claude に届かない
# （Claude Code の hooks の文書）。確認点を確実に読ませるには、止めて stderr に出すしかない。
#
# ## 止めないもの
#
#   - `database/migrations/` の外のファイル（`database/seeders/`・`database/factories/`・`app/` など）。
#   - Bash で書くこと（`php artisan make:migration` など）。この hook は Edit・Write・MultiEdit しか見ない。
#   - 壊れた JSON・パスの無い入力。
#   - python が無いとき（stdin の JSON を読めない）。
#
# ## 逃げ道
#
#   - ユーザーの承認を得たら、Bash（python など）で書く（Atlas と同じ運用）。
#   - セッションごと外すなら、環境変数 `SKIP_MIGRATION_GATE=1` を付けて Claude Code を起動する。
#
# ## 作りの決まり
#
#   - jq に頼らない。stdin の JSON は python で読む。

set -uo pipefail

payload=$(cat)

# stdin を読み切ってから抜ける（先に抜けると、書く側が SIGPIPE で落ちることがある）
[ "${SKIP_MIGRATION_GATE:-0}" = "1" ] && exit 0

PY=""
# 実際に動くかまで見る（Windows の `python3` は、何もしないスタブのことがある）。
for c in python3 python; do
    command -v "$c" >/dev/null 2>&1 || continue
    "$c" -c "pass" >/dev/null 2>&1 && { PY="$c"; break; }
done
[ -z "$PY" ] && exit 0

file=$(printf '%s' "$payload" | "$PY" -c '
import json, sys
# stdin と stdout を UTF-8 に固定する（絵文字 1 つで落ちて、黙って通すのを防ぐ）
sys.stdin.reconfigure(encoding="utf-8")
sys.stdout.reconfigure(encoding="utf-8")
try:
    d = json.load(sys.stdin)
except Exception:
    sys.exit(0)
t = d.get("tool_input") or {}
sys.stdout.write(t.get("file_path") or "")
' 2>/dev/null)
[ -z "$file" ] && exit 0

norm=$(printf '%s' "$file" | tr '\\' '/')
printf '%s' "$norm" | grep -qE '(^|/)database/migrations/[^/]' || exit 0

cat >&2 <<'EOF'
[BLOCKED] database/migrations/ の下の編集は止めています（migration-gate.sh）。migration はデプロイの中で本番の DB に当たります。

  書く前に確かめること（設計書 §16-3・§10-4）:
    1. 本番で表を消すコマンド（migrate:fresh・migrate:reset・db:wipe）を使わない。
    2. MySQL の DDL はトランザクションに入らない。1 本は 1 つの変更にし、やり直しても落ちない形にする
       （Schema::hasColumn や information_schema で前の状態を確かめる）。
    3. 破壊的な変更は Expand-Contract。追加と削除を 1 本に混ぜない。
    4. 前の版のコードでも動く形にする（デプロイは migration を当ててからコードを切り替える）。
    5. schema の PR は 1 度に 1 本。並行している PR に migration が無いか確かめる。
    6. MySQL の ENUM を使わない（VARCHAR と CHECK にする）。CHECK を足す・消す DDL は大きな表では試してから当てる。
    7. 大きな表に手を入れるときは、先頭で SET SESSION lock_wait_timeout = 5 を置く。
       ALGORITHM=INPLACE, LOCK=NONE を使える所では使う。

  ユーザーに「どの表を何のためにどう変えるか」を伝えて、承認を得てから書いてください。
  承認を得たら Bash（python など）で書く（Edit・Write・MultiEdit はこの hook が止め続ける）。
  セッションごと外すなら、Claude Code を SKIP_MIGRATION_GATE=1 で起動する。
EOF
exit 2
