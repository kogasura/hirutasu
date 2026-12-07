#!/usr/bin/env bash
# 本番の店の締切の時刻（JST の "HH:MM"）を、今の版の artisan hirutasu:cutoff-times から SSH で読む（D-67・C-9）。
# deploy.yml が出力を $GITHUB_OUTPUT に足し、deploy-window.sh の DEPLOY_CUTOFF_TIMES に渡す。
#
# 使い方: [DEPLOY_CUTOFF_FIRST=1] scripts/deploy/cutoff-times.sh
#   読めたら「times=<空白で区切った HH:MM>」の 1 行を出して 0 で抜ける（無ければ「times=」）。
#   読めない（SSH が通らない・フォルダに入れない・artisan が見えない・artisan が落ちた・出力の形が違う・
#   READ_TIMEOUT 秒で終わらない）ときは、READ_WAIT 秒あけて READ_RETRIES 回まで読み直し、
#   それでも読めなければ非 0 で止める（出さない）。
#   artisan が見えないのは、本番ではもう置いてあるので「読めない」と見る（SSH からだけアプリのフォルダが
#   一時的に見えないことがある・deploy.sh の頭のコメント。見えないまま既定の窓で進むと、店の締切の近くに出しうる）。
#   初めて置く回だけ、DEPLOY_CUTOFF_FIRST=1 を渡すと、artisan が無いときに既定の窓だけで進む（deploy.yml では渡さない）。
#   今の版にこのコマンドがまだ無い（入れた後の最初の 1 回）ときは、理由を出して「times=」を出す（既定の窓だけで進む）。
#   このコマンドが入るまで、店は締切を変えられない（締切を変える画面は後の PR・計画の PR-D の後に PR-B）ので、
#   全部の店が既定の前日 12:00 のままで、既定の窓で足りる。
#
# 宛先は deploy.sh と同じ env から取る（既定は持たない）。
#   DEPLOY_SSH_HOST・DEPLOY_SSH_PORT・DEPLOY_SSH_USER・DEPLOY_APP_DIR・DEPLOY_PHP
# 任意: DEPLOY_SSH_KEY_FILE・DEPLOY_KNOWN_HOSTS_FILE・DEPLOY_CUTOFF_FIRST（1 か空）
#
# サーバーには読むだけのコマンドしか打たない（artisan list と hirutasu:cutoff-times）。
# 待ちの上限は、4 本 × 1 本の上限 90 秒（READ_TIMEOUT）＋ 10 秒 × 3 回 = 約 6 分半。

set -euo pipefail

readonly READ_RETRIES=3
readonly READ_WAIT=10
# 1 本の SSH の上限（秒）。サーバーのコマンドが固まっても待ち続けない。越えたら timeout が 124 で落とし、読み直す。
# SSH の待ち（ConnectTimeout 20 秒＋ServerAlive 60 秒）より長くする
readonly READ_TIMEOUT=90
# サーバーからの印（時刻の行と見分けられる形）
readonly FIRST_MARK="#first"
readonly MISSING_MARK="#missing"

usage() {
    echo "使い方: $0" >&2
    exit 2
}

[ "$#" -eq 0 ] || usage

first="${DEPLOY_CUTOFF_FIRST:-}"
if [ -n "$first" ] && [ "$first" != 1 ]; then
    echo "DEPLOY_CUTOFF_FIRST は 1 か空で渡してください。" >&2
    exit 1
fi

# ── 宛先の env を確かめる（SSH を打つ前・deploy.sh と同じ形）。値は出さず、名前だけ出す ──
missing=0
for name in DEPLOY_SSH_HOST DEPLOY_SSH_PORT DEPLOY_SSH_USER DEPLOY_APP_DIR DEPLOY_PHP; do
    if [ -z "${!name:-}" ]; then
        echo "$name がありません。" >&2
        missing=1
    fi
done
[ "$missing" -eq 0 ] || exit 1

# check <env の名前> <正規表現> <説明>
check() {
    if ! [[ "${!1}" =~ $2 ]]; then
        echo "$1 の形が違います（$3）。" >&2
        exit 1
    fi
}
# 頭の - は ssh のオプションとして読まれるので許さない
check DEPLOY_SSH_HOST '^[A-Za-z0-9][A-Za-z0-9._-]*$' '英数字と . _ -'
check DEPLOY_SSH_PORT '^[1-9][0-9]{0,4}$' '数字'
check DEPLOY_SSH_USER '^[A-Za-z0-9][A-Za-z0-9._-]*$' '英数字と . _ -'
check DEPLOY_APP_DIR '^/[A-Za-z0-9._/-]*[A-Za-z0-9_-]/?$' '/ で始まる絶対パス'
check DEPLOY_PHP '^/[A-Za-z0-9._/-]+$' '/ で始まる絶対パス'
if [[ "$DEPLOY_APP_DIR" == *..* ]]; then
    echo "DEPLOY_APP_DIR に .. を入れないでください。" >&2
    exit 1
fi
for name in DEPLOY_SSH_KEY_FILE DEPLOY_KNOWN_HOSTS_FILE; do
    if [ -n "${!name:-}" ] && [ ! -f "${!name}" ]; then
        echo "$name のファイルがありません。" >&2
        exit 1
    fi
done

app="${DEPLOY_APP_DIR%/}"
php="$DEPLOY_PHP"
target="${DEPLOY_SSH_USER}@${DEPLOY_SSH_HOST}"

ssh_opts=(
    -p "$DEPLOY_SSH_PORT"
    -o BatchMode=yes
    -o StrictHostKeyChecking=yes
    -o ConnectTimeout=20
    -o ServerAliveInterval=15
    -o ServerAliveCountMax=4
)
if [ -n "${DEPLOY_SSH_KEY_FILE:-}" ]; then
    ssh_opts+=(-i "$DEPLOY_SSH_KEY_FILE" -o IdentitiesOnly=yes)
fi
if [ -n "${DEPLOY_KNOWN_HOSTS_FILE:-}" ]; then
    ssh_opts+=(-o "UserKnownHostsFile=$DEPLOY_KNOWN_HOSTS_FILE")
fi

# サーバーで流すコマンド。上で形を確かめた値だけを埋めるので、' で囲めば崩れない。\$ はサーバーで展開する。
# artisan が無ければ初めて置く回（deploy.sh と同じ見方）。アプリのフォルダに入れない・artisan list が落ちたら 3 で落とす（読み直す）
cmd="if [ ! -f '$app/artisan' ]; then echo '$FIRST_MARK'; exit 0; fi; "
cmd+="cd '$app' || exit 3; "
cmd+="names=\$('$php' artisan list --raw) || exit 3; "
cmd+="if ! printf '%s\\n' \"\$names\" | grep -Eq '^hirutasu:cutoff-times([[:space:]]|\$)'; then echo '$MISSING_MARK'; exit 0; fi; "
cmd+="'$php' artisan hirutasu:cutoff-times"

# 読んだ出力 $1 を確かめ、times= の行を出す。形が違えば 1 を返す（中身は出さない。何が入っているか分からないため）
emit() {
    local out="$1" line bad=0 times=()
    if [ "$out" = "$FIRST_MARK" ]; then
        if [ "$first" != 1 ]; then
            echo "?? アプリのフォルダに artisan が見えません（初めて置く回なら DEPLOY_CUTOFF_FIRST=1 を渡す）。" >&2
            return 1
        fi
        echo "?? 初めて置く（artisan が無い・DEPLOY_CUTOFF_FIRST=1）ので、締切の時刻を読まずに既定の窓だけで進みます。" >&2
        echo "times="
        return 0
    fi
    # コマンドが無い版を許すのは、この PR（D-67・C-9）の最初のデプロイのため。
    # 締切を変える画面の PR（PR-B）で外して、無ければ止めるにする
    if [ "$out" = "$MISSING_MARK" ]; then
        echo "?? 今の版に hirutasu:cutoff-times がまだありません（入れた後の最初の 1 回）。既定の窓だけで進みます。" >&2
        echo "times="
        return 0
    fi
    # 空の出力（店も行も無い）は、時刻が無いだけなので通す
    if [ -n "$out" ]; then
        while IFS= read -r line; do
            if [[ "$line" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]]; then
                times+=("$line")
            else
                bad=$((bad + 1))
            fi
        done <<<"$out"
    fi
    if [ "$bad" -gt 0 ]; then
        echo "?? hirutasu:cutoff-times の出力に、HH:MM の形でない行が ${bad} 行あります。" >&2
        return 1
    fi
    echo "締切の時刻: ${times[*]:-（無し）}" >&2
    echo "times=${times[*]:-}"
}

tries=0
while :; do
    rc=0
    out="$(timeout "$READ_TIMEOUT" ssh -n "${ssh_opts[@]}" "$target" "$cmd")" || rc=$?
    if [ "$rc" -eq 0 ] && emit "$out"; then
        exit 0
    fi
    [ "$rc" -eq 0 ] || echo "?? 締切の時刻を読めませんでした（終了コード $rc）。" >&2
    if [ "$tries" -ge "$READ_RETRIES" ]; then
        echo "!! 締切の時刻を $((READ_RETRIES + 1)) 回読めなかったので、出さずに止めます。窓の外で手で出し直してください（docs/ops/deploy.md）。" >&2
        exit 1
    fi
    tries=$((tries + 1))
    echo "?? ${READ_WAIT} 秒あけて読み直します（$tries / $READ_RETRIES 回目）。" >&2
    sleep "$READ_WAIT"
done
