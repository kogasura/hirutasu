#!/usr/bin/env bash
# 出さない窓（締切の前後 30 分・D-43）の中なら、窓が終わるまで待つ。
# 窓の始まりの前の余白（MARGIN_SECONDS）の間も待つ。
# 窓は、既定の締切の窓（WINDOWS）と、店の締切の時刻（DEPLOY_CUTOFF_TIMES）の前後 30 分から作る（D-67・C-9）。
#
# 使い方: [DEPLOY_CUTOFF_TIMES="HH:MM ..."] scripts/deploy/deploy-window.sh
#   DEPLOY_CUTOFF_TIMES  店の締切の時刻（JST の "HH:MM"・空白か改行で区切る・無くてもよい）。
#                        local.sh（予備は deploy.yml）が scripts/deploy/cutoff-times.sh で本番から読んで渡す。
#                        形の違う値が 1 つでもあれば、待つ前に止める。
#   窓の外なら、すぐ 0 で抜ける。
#   窓の中なら、窓が終わるまで待ってから 0 で抜ける。
#   待ちが上限（90 分）を越えるときは、待たずに非 0 で止める。
#
# 試験用（本番では渡さない）:
#   DEPLOY_WINDOW_NOW  今の時刻（UNIX 時刻の秒）。無ければ date +%s を使う。
#
# 時刻は JST（UTC+9）で比べる。日本に夏時間は無いので、9 時間を足すだけにする（tzdata に頼らない）。

set -euo pipefail

# いつも入れる出さない窓の一覧（JST・"始め-終わり"・始めは含み、終わりは含まない）。
# 既定の締切（前日 12:00 JST・設計書 §6-5）の前後 30 分。店の締切の時刻が読めなかった初めての回も、この窓は守る。
# 店ごとの締切の窓は DEPLOY_CUTOFF_TIMES から足す（D-67）。
# 始めが終わりより後の窓は、0 時をまたぐと見る（例 "23:45-00:15"）。
readonly WINDOWS=("11:30-12:30")
# 店の締切の時刻の前後に置く窓の幅（前と後ろのそれぞれ）
readonly CUTOFF_HALF_SECONDS=$((30 * 60))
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

# "HH:MM" を 0 時からの秒にして secs に入れる（サブシェルを使わない。exit で止めるため）。$2 は止めるときに出す名前
to_seconds() {
    if ! [[ "$1" =~ ^([01][0-9]|2[0-3]):([0-5][0-9])$ ]]; then
        echo "$2の形が違います: $1" >&2
        exit 1
    fi
    secs=$((10#${BASH_REMATCH[1]} * 3600 + 10#${BASH_REMATCH[2]} * 60))
}

# 窓の始め $1 と終わり $2（0 時からの秒）を、始め（余白を引いた秒）と終わりの秒の並びに足す。$3 は止めるときに出す窓
starts=()
ends=()
add_window() {
    if [ "$1" -eq "$2" ]; then
        echo "窓の始めと終わりが同じです: $3" >&2
        exit 1
    fi
    # 窓と余白で 1 日を越えると、余白を引いた始めが終わりを追い越して、窓が短く見えてしまう
    if [ $((($2 - $1 + DAY) % DAY + MARGIN_SECONDS)) -ge "$DAY" ]; then
        echo "窓と余白（$((MARGIN_SECONDS / 60)) 分）を足すと 1 日を越えます: $3" >&2
        exit 1
    fi
    starts+=("$((($1 - MARGIN_SECONDS + DAY) % DAY))")
    ends+=("$2")
}

# 窓の一覧を並びにする（形が違えば、待つ前に止める）
for w in "${WINDOWS[@]}"; do
    if ! [[ "$w" =~ ^[^-]+-[^-]+$ ]]; then
        echo "窓の形が違います: $w" >&2
        exit 1
    fi
    to_seconds "${w%-*}" "窓の時刻"
    s="$secs"
    to_seconds "${w#*-}" "窓の時刻"
    add_window "$s" "$secs" "$w"
done

# 店の締切の時刻を、前後 30 分の窓にして足す（形が違えば、待つ前に止める）。
# 窓が重なっても、下の数え方が窓の終わりから続けて待つので、そのまま足す。
# 区切りは空白・タブ・改行（read -a は IFS で分ける。* などをファイル名に広げない）
cutoffs=()
read -r -d '' -a cutoffs <<<"${DEPLOY_CUTOFF_TIMES:-}" || true
for t in "${cutoffs[@]}"; do
    to_seconds "$t" "締切の時刻"
    add_window "$(((secs - CUTOFF_HALF_SECONDS + DAY) % DAY))" "$(((secs + CUTOFF_HALF_SECONDS) % DAY))" "締切 $t"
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
