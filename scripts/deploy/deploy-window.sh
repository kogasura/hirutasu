#!/usr/bin/env bash
# 出さない窓（締切の前後 30 分・D-43）の中なら、窓が終わるまで待つ。
# 窓の始まりの前の余白（MARGIN_SECONDS）の間も待つ。
#
# 使い方: scripts/deploy/deploy-window.sh
#   窓の外なら、すぐ 0 で抜ける。
#   窓の中なら、窓が終わるまで待ってから 0 で抜ける。
#   待ちが上限（90 分）を越えるときは、待たずに非 0 で止める。
#
# 試験用（本番では渡さない）:
#   DEPLOY_WINDOW_NOW  今の時刻（UNIX 時刻の秒）。無ければ date +%s を使う。
#
# 時刻は JST（UTC+9）で比べる。日本に夏時間は無いので、9 時間を足すだけにする（tzdata に頼らない）。

set -euo pipefail

# 出さない窓の一覧（JST・"始め-終わり"・始めは含み、終わりは含まない）。窓を足すときはここに足す。
# 締切はお弁当の日ごとの値（既定は前日 12:00 JST・設計書 §6-5）。
# 今はお弁当の日の表が無いので、既定の締切の前後 30 分を 1 つの窓にする。
# 始めが終わりより後の窓は、0 時をまたぐと見る（例 "23:45-00:15"）。
readonly WINDOWS=("11:30-12:30")
# 窓の始まりの前に置く余白。待ち終わってから、送る・migrate を当てる・/health を確かめるまでに数分かかる。
# 窓の直前に待たずに出すと、その途中で窓に入る。だから窓の始まりの余白の分だけ前からも待つ。
readonly MARGIN_SECONDS=$((10 * 60))
readonly MAX_WAIT_SECONDS=$((90 * 60))
readonly DAY=86400
readonly JST_OFFSET=$((9 * 3600))

usage() {
    echo "使い方: $0" >&2
    exit 2
}

[ "$#" -eq 0 ] || usage

if [ -n "${DEPLOY_WINDOW_NOW:-}" ]; then
    now="$DEPLOY_WINDOW_NOW"
else
    now="$(date +%s)"
fi
if ! [[ "$now" =~ ^(0|[1-9][0-9]*)$ ]]; then
    echo "今の時刻が読めません（UNIX 時刻の秒で渡す）。" >&2
    exit 1
fi

# "HH:MM" を 0 時からの秒にして secs に入れる（サブシェルを使わない。exit で止めるため）
to_seconds() {
    if ! [[ "$1" =~ ^([01][0-9]|2[0-3]):([0-5][0-9])$ ]]; then
        echo "窓の時刻の形が違います: $1" >&2
        exit 1
    fi
    secs=$((10#${BASH_REMATCH[1]} * 3600 + 10#${BASH_REMATCH[2]} * 60))
}

# 窓の一覧を、始め（余白を引いた秒）と終わりの秒の並びにする（形が違えば、待つ前に止める）
starts=()
ends=()
for w in "${WINDOWS[@]}"; do
    if ! [[ "$w" =~ ^[^-]+-[^-]+$ ]]; then
        echo "窓の形が違います: $w" >&2
        exit 1
    fi
    to_seconds "${w%-*}"
    s="$secs"
    to_seconds "${w#*-}"
    if [ "$s" -eq "$secs" ]; then
        echo "窓の始めと終わりが同じです: $w" >&2
        exit 1
    fi
    # 窓と余白で 1 日を越えると、余白を引いた始めが終わりを追い越して、窓が短く見えてしまう
    if [ $(((secs - s + DAY) % DAY + MARGIN_SECONDS)) -ge "$DAY" ]; then
        echo "窓と余白（$((MARGIN_SECONDS / 60)) 分）を足すと 1 日を越えます: $w" >&2
        exit 1
    fi
    starts+=("$(((s - MARGIN_SECONDS + DAY) % DAY))")
    ends+=("$secs")
done

# JST の 0 時からの秒を "HH:MM" にする
to_clock() {
    printf '%02d:%02d' $(($1 / 3600)) $(($1 % 3600 / 60))
}

# JST の秒 $1 が窓（前の余白を含む）の中なら、窓が終わるまでの秒を step に入れる。外なら 0
wait_for() {
    local t="$1" i start end
    step=0
    for i in "${!starts[@]}"; do
        start="${starts[$i]}"
        end="${ends[$i]}"
        if [ "$start" -lt "$end" ]; then
            if [ "$t" -ge "$start" ] && [ "$t" -lt "$end" ]; then
                step=$((end - t))
                return
            fi
        elif [ "$t" -ge "$start" ]; then
            # 0 時をまたぐ窓の、0 時より前
            step=$((DAY - t + end))
            return
        elif [ "$t" -lt "$end" ]; then
            # 0 時をまたぐ窓の、0 時より後
            step=$((end - t))
            return
        fi
    done
}

jst=$(((now + JST_OFFSET) % DAY))

# 窓の終わりが次の窓の中なら、続けて待つ。上限を越えたら、そこで数えるのをやめる
total=0
while [ "$total" -le "$MAX_WAIT_SECONDS" ]; do
    wait_for $(((jst + total) % DAY))
    [ "$step" -gt 0 ] || break
    total=$((total + step))
done

if [ "$total" -eq 0 ]; then
    echo "今は JST $(to_clock "$jst")。出さない窓（前の余白 $((MARGIN_SECONDS / 60)) 分を含む）の外なので、このまま出します。"
    exit 0
fi

if [ "$total" -gt "$MAX_WAIT_SECONDS" ]; then
    echo "今は JST $(to_clock "$jst")。出さない窓が $((MAX_WAIT_SECONDS / 60)) 分より長く続くので、出さずに止めます。窓の後に手で出し直してください（docs/ops/deploy.md）。" >&2
    exit 1
fi

echo "今は JST $(to_clock "$jst")。出さない窓（前の余白 $((MARGIN_SECONDS / 60)) 分を含む）の中なので、JST $(to_clock $(((jst + total) % DAY))) まで $(((total + 59) / 60)) 分待ちます。"
sleep "$total"
echo "待ち終わりました。出します。"
