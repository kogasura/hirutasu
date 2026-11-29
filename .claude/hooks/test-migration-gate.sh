#!/usr/bin/env bash
# `migration-gate.sh` の試験。止めるべき `database/migrations/` の下と、止めてはいけない周りを固める。
#
# 実行: bash .claude/hooks/test-migration-gate.sh

set -uo pipefail
HOOK="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/migration-gate.sh"

pass=0
fail=0

# 実際の Claude Code の入力の形（tool_name と tool_input）で JSON を作る
mkpayload() {
    python3 -c 'import json,sys; print(json.dumps({"tool_name":sys.argv[1],"tool_input":json.loads(sys.argv[2])}, ensure_ascii=False))' "$1" "$2"
}

# check <期待の exit> <説明> <tool_name> <tool_input の JSON>
# 止めたとき（exit 2）は、stderr に理由（[BLOCKED] と確認点）が出ていることも見る。
# 通したとき（exit 0）は、何も出ていないことも見る。
check() {
    local want="$1" label="$2" tool="$3" input="$4"
    local err got ok=0
    err=$(mkpayload "$tool" "$input" | bash "$HOOK" 2>&1 >/dev/null)
    got=$?
    if [ "$got" = "$want" ]; then
        if [ "$want" = 2 ]; then
            printf '%s' "$err" | grep -q '^\[BLOCKED\]' \
                && printf '%s' "$err" | grep -q 'Expand-Contract' \
                && printf '%s' "$err" | grep -q 'lock_wait_timeout' \
                && ok=1
        else
            [ -z "$err" ] && ok=1
        fi
    fi
    if [ "$ok" = 1 ]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf 'FAIL  %s（期待 exit=%s / 実際 exit=%s）\n' "$label" "$want" "$got"
        printf '%s\n' "$err" | head -3 | sed 's/^/      /'
    fi
}

M='database/migrations/2026_11_29_000000_create_kitchens_table.php'

# ── 止めるもの ─────────────────────────────────────────────────
check 2 "Edit（絶対パス）" Edit "{\"file_path\":\"/home/u/dev/hirutasu/$M\",\"old_string\":\"a\",\"new_string\":\"b\"}"
check 2 "Write（絶対パス）" Write "{\"file_path\":\"/home/u/dev/hirutasu/$M\",\"content\":\"<?php\"}"
check 2 "MultiEdit" MultiEdit "{\"file_path\":\"/home/u/dev/hirutasu/$M\",\"edits\":[]}"
check 2 "相対パス" Edit "{\"file_path\":\"$M\"}"
check 2 "Windows の区切り" Edit '{"file_path":"C:\\dev\\hirutasu\\database\\migrations\\2026_11_29_000000_x.php"}'
check 2 "下のフォルダ" Write '{"file_path":"/r/database/migrations/sub/x.php"}'
check 2 "日本語の入ったパス" Write '{"file_path":"/home/u/作業/database/migrations/x.php"}'

# ── 通すもの（間違って止めない）─────────────────────────────────
check 0 "seeder" Edit '{"file_path":"/home/u/dev/hirutasu/database/seeders/DatabaseSeeder.php"}'
check 0 "factory" Edit '{"file_path":"/home/u/dev/hirutasu/database/factories/UserFactory.php"}'
check 0 "app の下" Write '{"file_path":"/home/u/dev/hirutasu/app/Models/User.php"}'
check 0 "似た名前（database/migrations-old/）" Edit '{"file_path":"/r/database/migrations-old/x.php"}'
check 0 "似た名前（my-database/migrations/）" Edit '{"file_path":"/r/my-database/migrations/x.php"}'
check 0 "フォルダそのもの" Edit '{"file_path":"/r/database/migrations/"}'
check 0 "docs" Edit '{"file_path":"/home/u/dev/hirutasu/docs/handover/design.md"}'
check 0 "path なし" Bash '{"command":"git status"}'

# ── 設定・壊れた入力 ─────────────────────────────────────────────
out=$(mkpayload Edit "{\"file_path\":\"$M\"}" | SKIP_MIGRATION_GATE=1 bash "$HOOK" 2>&1)
if [ $? = 0 ] && [ -z "$out" ]; then pass=$((pass + 1)); else fail=$((fail + 1)); echo 'FAIL  SKIP_MIGRATION_GATE=1 で外れる'; fi
printf 'not json' | bash "$HOOK" >/dev/null 2>&1
if [ $? = 0 ]; then pass=$((pass + 1)); else fail=$((fail + 1)); echo 'FAIL  壊れた JSON は通す'; fi

total=$((pass + fail))
if [ "$fail" -gt 0 ]; then
    printf 'NG  test-migration-gate: %d/%d passed\n' "$pass" "$total"
    exit 1
fi
printf 'OK  test-migration-gate: %d/%d passed\n' "$pass" "$total"
