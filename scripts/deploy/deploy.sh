#!/usr/bin/env bash
# 成果物を本番に送って当てる（設計書 §9-4 の 3〜10）。
#
# 使い方: scripts/deploy/deploy.sh [--dry-run] <成果物の tar.gz>
#   成果物は scripts/deploy/build.sh で作る。
#   --dry-run: SSH を打たず、打つコマンドを順に出すだけ。
#
# 宛先は env から取る。既定は持たない（打ち間違いで別の所に当てないため）。
#   DEPLOY_SSH_HOST  SSH の宛先のホスト
#   DEPLOY_SSH_PORT  SSH の番号
#   DEPLOY_SSH_USER  SSH のユーザー
#   DEPLOY_APP_DIR   サーバーのアプリのフォルダ（絶対パス）
#   DEPLOY_PHP       サーバーの PHP 8.5（絶対パス・SSH の素の php は 8.2 なので使わない）
#   APP_URL          本番の URL（https://・/health を見る）
# 任意（無ければ ssh の既定を使う）:
#   DEPLOY_SSH_KEY_FILE      SSH の鍵のファイル
#   DEPLOY_KNOWN_HOSTS_FILE  known_hosts のファイル
#
# 手順:
#   上書き先が昼タスかを確かめる（artisan があるとき）
#   → 成果物を一時フォルダ（サーバーの $HOME/.hirutasu-release-<版>・公開の根の外）に送り、新しい SSH で確かめる
#   → down → config:cache（今の .env を読み直す）
#   → queue:restart と待ち（最大 3 分・今の版の artisan hirutasu:deploy-idle でスケジューラのロックを見る。
#     確かめられなければ止める。今の版にそのコマンドがまだ無ければ、決まった秒数だけ待つ）
#   → 一時フォルダを見直す → 印を書く → 上書き（.env と storage/ は除く）→ bootstrap/cache を消す → config:cache
#   → migrate:status（当てる物が無いと読めたら migrate を飛ばす）→ migrate（hirutasu:migrate）→ route:cache・view:cache → up → 印を消す
#   → /health の版を確かめる
# 初めて置くとき（artisan が無いとき）は、上書き先が空か .env・storage・public だけかを確かめ、
# 上書きの後に down する。
# 一時フォルダは、送った後と上書きの直前に、新しい SSH で送り終わりの印（.uploaded）・REVISION（版）・composer.json を見る。見えない・合わなければ
# 30 秒あけて 3 回まで送り直し、それでも合わなければ止める（2026-12-07 は送りが通ったのに、後の SSH から見えなかった）。
# 上書きの rsync を流す前（送る・確かめ・待ち・queue:restart・印を書く・rsync の前の cd）で落ちたら、down のままなら up し、
# この回が書いた印を消して非 0 で抜ける（アプリのフォルダは前の版のまま）。
# rsync を流したかもしれなくなった後（SSH を切られて分からないときも）で落ちたとき・流す前からメンテナンスだったときは up しない
# （前と新しいコードが混ざった形や、新しいコードと半端な DB の組で開けない）。
# 上書きの直前に印（storage/framework/deploying）を書き、up まで済んだら消す。
# 始めに印があれば、前の回が上書きの途中で止まったと見て、どこで落ちても up しない
# （初めて置く途中で止まると down のファイルが無いので、down の有無だけでは分からない）。
# 印がある回は、上書きより前の artisan（down・config:cache・queue:restart）が落ちても警告だけにして進む
# （前の回の写しかけや当たりかけの DB では artisan が動かないことがあり、上書きしないと直らないため）。
# 待ちは印があっても確かめる。ただし印がある回で、今の版の artisan が動かない（artisan list が落ちた）か、
# hirutasu:deploy-idle が 2（ロックの表が使えない）を返したときは、決まった秒数だけ待って上書きへ進む
# （前の回が上書きの前に待ちを済ませており、壊れた木やロックの表の使えない DB では新しいタスクが始まれないため。
# 止めると CD を出し直しても上書きに届かず、直る道が無くなる）。SSH が通らないときは止める。
# down が落ちたときは、上書きの後に down し直す。
# 印がある回で artisan がまだ無いときは、上書き先に成果物の印（REVISION か composer.json の name）があれば、
# 初回の守りを通す（写しかけを知らない物と見ないため）。成果物の印もアプリのフォルダに入ってから見て、
# 入れなければ（つなぎ直しても）上書きせずに止める（見えないまま「印が無い」「上書き先が無い」と取り違えないため）。
# どこで落ちても、一時フォルダは消す（開けた後の片付けだけは、落ちても警告にして進む）。
# artisan を呼ぶとき（待ちの artisan list も）にアプリのフォルダに入れなければ（cd が落ちたら）、1 本の SSH の中で
# 10 秒あけて 3 回（30 秒）まで入り直し、それでも入れなければ、入れなかったときの様子を出して SSH をつなぎ直す。
# つなぎ直しは 5 回まで（1 回の artisan で最大 6 回り × 30 秒 = 3 分強）。それでも入れなければ落とす。
# 印（storage/framework/deploying）を見る・書く・消すときと、down のファイルを見るときも、同じくアプリのフォルダに入ってから
# 相対パスで行う（フォルダが見えない SSH では test -f は「無い」、rm -f は 0 を返し、mkdir -p は別の空のフォルダを作るため。
# 2026-12-06 は印を消す rm -f が 0 で通ったのに印が残った）。書いた後は中身を、消した後は無いことを確かめる。
# ただし artisan が見えない回（初めて置く）は、まだフォルダが無いことがあるので、印は絶対パスで見る。
# 上書き先が昼タスかの確かめ（composer.json の name）も、アプリのフォルダに入ってから読む。入れないときは artisan と同じく
# 入り直し・つなぎ直す。入れたのに読めないときも、様子を出して SSH をつなぎ直す（name が違えばすぐ止める）。
# 上書きの rsync も、一時フォルダとアプリのフォルダに入ってから流し、入れなければ同じく入り直し・つなぎ直す。
# 同じ SSH で rsync の前に一時フォルダの中身も見て、そろっていなければ入れないときと同じく流さずにつなぎ直す。
# rsync が 23・24 で落ちて一時フォルダかアプリのフォルダが見えないときも、つなぎ直して流し直す（2026-12-07）。
# メンテナンスを解く artisan up は、落ちたら 10 秒あけて 60 回（10 分）までやり直す。
# SSH を切られた（終了コード 255・2026-12-06 はロリポップの側から数秒のコマンドの最中に 6 回切られた）ときは、
# やり直しても害のない呼び出しを 10 秒あけて SSH をつなぎ直して 3 回（30 秒）まで流し直す。
# 対象は migrate のほかの全部（SSH の確かめ・印と down を見る／書く／消す・昼タスかと成果物の印の確かめ・一時フォルダへの送りとその確かめ・
# キャッシュの rm・初回の守り・rsync・artisan の down／config:cache／queue:restart／list／hirutasu:deploy-idle／migrate:status／
# route:cache／view:cache・片付けの rm）。
# migrate は、先に migrate:status で当てていない migration があるかを読み、「無い」と確かに読めたときだけ飛ばす（2026-12-08 は
# 当てる物が無いとみられる回に migrate の最中で切られ、503 のまま残った）。migrate はここでは流し直さず、run_migrate が受け持つ。
# migrate は artisan hirutasu:migrate で流す（MySQL の名前付きロック GET_LOCK を持って migrate --force を呼ぶ。取れなければ 88）。
# ロックは接続に付くので、切られた前の migrate がサーバーでまだ動いていれば持ったままで、PHP が死ねば MySQL がすぐ外す
# （Laravel の --isolated は cache_locks の行が 1 時間残り、その間は流し直せなくなるので使わない）。
# 切られた（255）ら 30 秒あけて migrate:status で当たったかを見て、残りが無ければ通ったと見て進む。残っていれば 2 回まで流し直す。
# 前の migrate がまだロックを持つ（88）ときは流し直しに数えず、30 秒ごとに確かめて最長 10 分待つ（残りが無くなれば進む）。
# migration はやり直しても落ちない形に書く決まり（設計書 §10-4・§16-3）なので、途中まで当たった後に流し直してよい。
# 確かめの migrate:status を読めないときは、流し直さずに落とす。
# 255 と 88 でない失敗（migration そのものの誤り）は流し直さずに落とす（up しない）。
# up は自分のやり直し（60 回）が 255 も受け持つ（掛け算で長くしないため、ここでは流し直さない）。
# 255 は ssh 自身の失敗（鍵・known_hosts）でも出るので、回数は少なめにする。
# 255 の流し直しと、フォルダに入れない（86）ときのつなぎ直しは別に数える（足し算で、掛け算にしない）。
# 待ちの上限（コマンドそのものの時間と送る時間は数えない。SSH の待ちは 1 本ごとに ConnectTimeout 20 秒＋切れたのに気づくまで
# ServerAlive 15 秒 × 4 = 60 秒、つまり 80 秒と見る。「寝るだけ」・「SSH の待ちも入れて」の順）:
#   remote・remote_in（retry_dropped）1 回: 10 秒 × 3 = 30 秒・30 秒 ＋ 4 本 × 80 秒 = 約 6 分
#   remote_in_app 1 回: 9 本（86 の 6 回り＋255 の 3 回）× 中の入り直し 30 秒 ＋ 10 秒 × 3 = 5 分・9 本 × 80 秒を足して 17 分
#   上書きの rsync 1 回: 一時フォルダとアプリのフォルダの 2 つで入り直すので、1 本の中が最大 60 秒。9 本 × 60 秒 ＋ 10 秒 × 3 = 9 分半・21 分半
#   送りと確かめ（upload_release）1 回: 送りと確かめの retry_dropped が 4 回ずつ ＋ 30 秒 × 3 = 5 分半・約 48 分。
#   上書きの直前の見直しは、これに確かめの retry_dropped 1 回を足して 6 分・54 分
#   migrate 1 本: 3 分・11 分。migrate の段（run_migrate）: 255 で 3 本・88 で 20 本（30 秒 × 20 = 10 分）の migrate 23 本 ＋
#   30 秒 × 23 ＋ migrate:status 24 回（remote_in_app）= 約 3 時間 21 分・約 11 時間 13 分。up: 10 分・61 本 × 80 秒を足して約 91 分
#   全部が重なった理屈の上の上限（artisan がある回・hirutasu:deploy-idle が 37 回まわる・/health の 6 回も入れる）は、
#   約 8 時間 3 分・約 29 時間 9 分。Actions では timeout-minutes（150 分）が先に切る（local.sh に全体の時間切れは無い）
# DEPLOY_MAINTENANCE_FILE（任意）には、メンテナンスに入るときに版を書き、up が通ったら消す（残っていれば、local.sh と Actions が最後に出す）。
# 抜けるときに書かないのは、up のやり直しの途中で TERM（キャンセル・時間切れ）が来ても印が残るようにするため。

set -euo pipefail

readonly WAIT_SECONDS=180
readonly WAIT_INTERVAL=5
# 今の版に hirutasu:deploy-idle がまだ無いとき（入れた後の最初の 1 回だけ）に待つ秒。
# メンテナンスの間は新しいタスクが始まらず、今あるタスクは queue:work の --max-time=50 と
# 片付けの 50 秒の打ち切りで 1 分ほどで終わるため
readonly FALLBACK_WAIT_SECONDS=120
readonly HEALTH_TRIES=6
# 入り直しの回数と間隔。アプリのフォルダに入れないときは、ロリポップの共有のファイルの一時的な不具合と見て入り直す
# （composer.json を読めないときは、待たずに SSH をつなぎ直す）。
# 入り直しの間の秒
readonly APP_DIR_RETRY_WAIT=10
# artisan の前でアプリのフォルダに入れないときに、1 本の SSH の中で入り直す回数（10 秒 × 3 回 = 30 秒）。
# 2026-12-06 は 1 本の SSH の中で 3 分入れず、つなぎ直したらすぐ入れたので、短くしてつなぎ直しを早める
readonly APP_DIR_SESSION_RETRIES=3
# メンテナンスを解く artisan up をやり直す回数（10 秒 × 60 回 = 10 分）。落とすと 503 のまま残るので、とくに長くする
readonly APP_UP_RETRIES=60
# artisan の前でアプリのフォルダに入れなかったとき（1 本の SSH の中の入り直しを使い切ったとき）に、
# SSH をつなぎ直して、もう一回り入り直す回数（1 回の artisan で最大 6 回り × 30 秒 = 3 分強）。
# 2026-12-05 は 1 つの SSH の中で 3 分入れず、5 分後の出し直しでは入れた。2026-12-06 はつなぎ直したらすぐ入れた
readonly APP_DIR_RECONNECTS=5
# アプリのフォルダに入れなかったときの終了コード（つなぎ直すかを、artisan そのものの失敗と見分けるため）
readonly CD_FAILED_RC=86
# ssh が SSH を切られた（または ssh 自身が落ちた）ときの終了コード
readonly SSH_DROPPED_RC=255
# SSH を切られたときに、つなぎ直して流し直す回数と間の秒（10 秒 × 3 回 = 30 秒）。
# 255 は鍵や known_hosts が合わないときにも出て、それはやり直しても直らないので、少なめにする。
# フォルダに入れない（86）ときのつなぎ直し（APP_DIR_RECONNECTS）とは別に数える（待ちの上限は頭のコメント）
readonly SSH_DROP_RETRIES=3
readonly SSH_DROP_WAIT=10
# artisan そのものが 255（PHP の Fatal error）で終わったときに替える終了コード（SSH を切られたのと見分け、流し直さないため）
readonly ARTISAN_255_RC=254
# migrate:status --pending=<この値> が、当てていない migration があるときに返す終了コード
# （Laravel 13 は --pending に値を付けると、残りがあればその値を返す。無ければ 0、migrations の表が無いなどは 1）
readonly MIGRATE_PENDING_RC=87
# artisan hirutasu:migrate が、前の migrate がまだロックを持っているときに返す終了コード（App\Console\Commands\DeployMigrate::LOCKED）
readonly MIGRATE_LOCKED_RC=88
# migrate の最中に SSH を切られたときに、migrate を流し直す回数と、当たったかを確かめる前に待つ秒
readonly MIGRATE_RERUNS=2
readonly MIGRATE_RECHECK_WAIT=30
# 前の migrate がまだロックを持つ（88）ときに、確かめながら待つ上限の秒（30 秒 × 20 回）。流し直しの回数には数えない
readonly MIGRATE_LOCK_WAIT=600

usage() {
    echo "使い方: $0 [--dry-run] <成果物の tar.gz>" >&2
    exit 2
}

dry_run=0
artifact=""
while [ "$#" -gt 0 ]; do
    case "$1" in
        --dry-run) dry_run=1 ;;
        -*) usage ;;
        *)
            [ -z "$artifact" ] || usage
            artifact="$1"
            ;;
    esac
    shift
done
[ -n "$artifact" ] || usage

# ── 宛先の env を確かめる（SSH を打つ前）。値は出さず、名前だけ出す ──
missing=0
for name in DEPLOY_SSH_HOST DEPLOY_SSH_PORT DEPLOY_SSH_USER DEPLOY_APP_DIR DEPLOY_PHP APP_URL; do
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
check APP_URL '^https://[A-Za-z0-9.-]+(:[0-9]+)?/?$' 'https:// で始まる URL'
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

# ── 成果物を確かめる ──
if [ ! -f "$artifact" ]; then
    echo "成果物がありません: $artifact" >&2
    exit 1
fi
revision="$(tar -xzOf "$artifact" ./REVISION 2>/dev/null | tr -d '[:space:]')" || revision=""
if ! [[ "$revision" =~ ^[0-9a-f]{7,40}$ ]]; then
    echo "成果物に REVISION がありません（build.sh で作った物か確かめてください）。" >&2
    exit 1
fi

app="${DEPLOY_APP_DIR%/}"
# 一時フォルダは公開の根（~/web）の外、サーバーのホームに置く。
# $HOME はサーバーで展開させる（' で囲まずに使う）。空なら ${HOME:?} で止まる
release_name=".hirutasu-release-${revision}"
release="\"\${HOME:?}\"/${release_name}"
release_show="\$HOME/${release_name}"
# 上書きの途中かの印。storage/ は上書きで消えない。
# 見る・書く・消すのは $cd_app でアプリのフォルダに入ってから、相対パスの marker_rel で行う（marker は出力と初めて置く回の確かめに使う）
marker_rel="storage/framework/deploying"
marker="$app/$marker_rel"
php="$DEPLOY_PHP"
url="${APP_URL%/}"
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

say() {
    printf '== %s\n' "$*"
}

# サーバーでコマンドを流す。--dry-run では出すだけ。
# 上で形を確かめた値だけを埋めるので、' で囲めば崩れない。
remote() {
    if [ "$dry_run" -eq 1 ]; then
        printf 'ssh> %s\n' "$1"
        return 0
    fi
    ssh -n "${ssh_opts[@]}" "$target" "$1"
}

# 成果物を stdin に送る版（成果物を送るときだけ）。流すたびに成果物のファイルを開き直す（流し直しても頭から送るため）
remote_in() {
    if [ "$dry_run" -eq 1 ]; then
        printf 'ssh> %s < %s\n' "$1" "$artifact"
        return 0
    fi
    # 送るのは、ここで組み立てたコマンドの文字列そのもの（手元で展開してよい）
    # shellcheck disable=SC2029
    ssh "${ssh_opts[@]}" "$target" "$1" <"$artifact"
}

# SSH を切られた（255）ので、SSH_DROP_WAIT 秒あけてつなぎ直すと出して待つ。引数は流し直しの何回目か
ssh_dropped() {
    echo "?? SSH を切られました（終了コード ${SSH_DROPPED_RC}）。${SSH_DROP_WAIT} 秒あけてつなぎ直します（$1 / ${SSH_DROP_RETRIES} 回目）。" >&2
    sleep "$SSH_DROP_WAIT"
}

# やり直しても害のない呼び出し（remote か remote_in とコマンド）を流し、SSH を切られた（255）ら
# SSH_DROP_WAIT 秒あけて SSH_DROP_RETRIES 回まで流し直す（最長 30 秒）。remote_in_app はこれを使わず、自分で数える
retry_dropped() {
    local rc drops=0
    while :; do
        rc=0
        "$@" || rc=$?
        if [ "$rc" -ne "$SSH_DROPPED_RC" ] || [ "$drops" -ge "$SSH_DROP_RETRIES" ]; then
            return "$rc"
        fi
        drops=$((drops + 1))
        ssh_dropped "$drops"
    done
}

# 入れなかったときの様子を出す（原因を探るため・2026-12-03 と 12-05 は SSH からだけ見えず、Web からは見えていた）。
# サーバーの名前・時刻・アプリのフォルダまでの道すじの各段・親の一覧に名前があるか（数だけ・ほかのサイトの名前は出さない）
diag_paths="'$app/composer.json'"
diag_p="$app"
while [ -n "$diag_p" ] && [ "$diag_p" != "/" ] && [ "$diag_p" != "." ]; do
    diag_paths="'$diag_p' $diag_paths"
    diag_p=$(dirname "$diag_p")
done
diag_head="echo '-- 入れなかったときの様子（原因を探るため）'; "
diag_head+="echo \"host=\$(hostname 2>&1) user=\$(id -un 2>&1) time=\$(date '+%F %T %z')\"; "
app_diag="{ $diag_head"
app_diag+="for p in $diag_paths; do ls -ld \"\$p\" 2>&1; done; "
app_diag+="echo \"$(dirname "$app") の一覧に $(basename "$app") がある数: \$(ls -a '$(dirname "$app")' 2>&1 | grep -cxF '$(basename "$app")')\"; "
app_diag+="} >&2; "
release_diag="{ $diag_head ls -ld \"\$HOME\" $release 2>&1; } >&2; "

# cd_retry <サーバーで展開するフォルダ> <出す名前> <入れなかったときの様子>:
# サーバーでフォルダに入るコマンド。cd が落ちたら APP_DIR_RETRY_WAIT 秒あけて
# APP_DIR_SESSION_RETRIES 回まで入り直し、そのたびに出す。それでも入れなければ、様子と最後の cd のエラーを出し、
# CD_FAILED_RC で落ちる（つなぎ直すかは remote_in_app が決める）。
# 上書きの rsync はフォルダを消さないのに、migrate の cd で「No such file or directory」が出て止まったことがある
# （2026-12-01・次の回は通った）。落ちたのは cd（chdir）なので、[ -d ]（stat）ではなく cd そのもので確かめる
# \$ はサーバーで展開する（引数・$APP_DIR_SESSION_RETRIES・$APP_DIR_RETRY_WAIT は手元で展開する）
cd_retry() {
    local s="tries=0; entered=0; "
    s+="while :; do if cd $1 2>/dev/null; then entered=1; break; fi; "
    s+="[ \"\$tries\" -lt $APP_DIR_SESSION_RETRIES ] || break; tries=\$((tries + 1)); "
    s+="echo \"?? $2 に入れません。${APP_DIR_RETRY_WAIT} 秒あけて入り直します（\$tries / $APP_DIR_SESSION_RETRIES 回目）。\" >&2; "
    s+="sleep $APP_DIR_RETRY_WAIT; done; "
    s+="if [ \"\$entered\" -eq 1 ] && [ \"\$tries\" -gt 0 ]; then "
    s+="echo \"?? $2 に入れました（入り直しの \$tries 回目）。\" >&2; fi; "
    s+="[ \"\$entered\" -eq 1 ] || { $3 cd $1 || exit $CD_FAILED_RC; }"
    printf '%s' "$s"
}
cd_app="$(cd_retry "'$app'" "アプリのフォルダ $app" "$app_diag")"
# 一時フォルダに入る（上書きの rsync の前だけ）。2026-12-07 は送りの後、上書きの rsync で一時フォルダが見えず 23 で落ちた
cd_release="$(cd_retry "$release" "一時フォルダ $release_show" "$release_diag")"
# 印を消すコマンド。消えたことまで確かめる（フォルダが見えない SSH では rm -f が何もせずに 0 を返すため）
unmark="$cd_app && rm -f '$marker_rel' && [ ! -e '$marker_rel' ]"
# 一時フォルダへの送りと確かめ・上書きの rsync（upload_release・ensure_release・overwrite）
# shellcheck source=scripts/deploy/release.sh
source "$(dirname "${BASH_SOURCE[0]}")/release.sh"

# サーバーで、$cd_app でアプリのフォルダに入ってから流すコマンドを流す。
# フォルダに入れなかった（終了コード CD_FAILED_RC）ときだけ、SSH をつなぎ直して APP_DIR_RECONNECTS 回まで流し直す。
# 入れなかった回は cd の後を流していないので、やり直しても二重には流れない。
# cd の後のコマンドは、CD_FAILED_RC で終わらない形にする（入れなかったときと見分けるため。
# ただし composer.json を読めないときは、つなぎ直させるためにわざと CD_FAILED_RC で返す。
# 上書きの rsync はこれを使わず、release.sh の overwrite が流す（rsync の後で見えないときは RSYNC_LOST_RC）
# SSH を切られた（255）ときは、SSH_DROP_WAIT 秒あけて 2 つ目の引数の回数（既定は SSH_DROP_RETRIES）まで流し直す。
# 回数は 86 のつなぎ直しとは別に、この呼び出しの中で通して数える（86 の回りごとに数え直さない・掛け算で長くしないため）
remote_in_app() {
    local rc round=0 drops=0 max_drops="${2:-$SSH_DROP_RETRIES}"
    while :; do
        rc=0
        remote "$1" || rc=$?
        if [ "$rc" -eq "$SSH_DROPPED_RC" ] && [ "$drops" -lt "$max_drops" ]; then
            drops=$((drops + 1))
            ssh_dropped "$drops"
            continue
        fi
        if [ "$rc" -ne "$CD_FAILED_RC" ] || [ "$round" -ge "$APP_DIR_RECONNECTS" ]; then
            return "$rc"
        fi
        round=$((round + 1))
        echo "?? フォルダに入れないので、SSH をつなぎ直して入り直します（$round / $APP_DIR_RECONNECTS 回目）。" >&2
    done
}

# artisan は必ずアプリのフォルダで、PHP 8.5 の絶対パスで呼ぶ。
# オプションはコマンド名の後ろに書く（起動の確かめを飛ばすかを argv[1] で決めるため）
# artisan そのものが CD_FAILED_RC で終わったら 1 に替えて返す（入れなかったときと見分け、二重に流さないため）。
# 255（PHP の Fatal error）で終わったら ARTISAN_255_RC に替えて返す（SSH を切られたときと見分け、流し直さないため）。
# 付け替えは前に置く関数で行い、行の終わりは「artisan <コマンド>」のままにする
artisan_line() {
    printf '%s' "no_cd_rc() { \"\$@\"; rc=\$?; [ \"\$rc\" -ne $CD_FAILED_RC ] || rc=1; [ \"\$rc\" -ne $SSH_DROPPED_RC ] || rc=$ARTISAN_255_RC; return \"\$rc\"; }; $cd_app && no_cd_rc '$php' artisan $*"
}

# やり直しても害のない artisan（down・config:cache・queue:restart・list・hirutasu:deploy-idle・route:cache・view:cache）。
# SSH を切られたら（255）流し直す
artisan() {
    remote_in_app "$(artisan_line "$@")"
}

# 255 で流し直さない artisan（hirutasu:migrate だけ）。SSH を切られても（255）ここでは流し直さずに返す
# （当たったかを確かめてから流し直すかは run_migrate が決める）。
# フォルダに入れなかった（86）ときのつなぎ直しはする（cd の後を流していないので二重にならない）
artisan_once() {
    remote_in_app "$(artisan_line "$@")" 0
}

# 当てていない migration があるかを読む（読むだけなので、ほかの artisan と同じく 255 で流し直す）。
# 0: 無いと確かに読めた（0 で終わり、出力に「No pending migrations」がある）。MIGRATE_PENDING_RC: ある。そのほか: 読めない。
# --dry-run では「ある」として進める
read_pending() {
    local rc=0 pending_out
    pending_out="$(artisan migrate:status --pending=$MIGRATE_PENDING_RC --no-ansi)" || rc=$?
    [ -z "$pending_out" ] || printf '%s\n' "$pending_out"
    if [ "$dry_run" -eq 1 ]; then
        return "$MIGRATE_PENDING_RC"
    fi
    if [ "$rc" -eq 0 ] && ! grep -qF 'No pending migrations' <<<"$pending_out"; then
        rc=1
    fi
    return "$rc"
}

# migrate を当てる（artisan hirutasu:migrate）。SSH を切られた（255）ときは、MIGRATE_RECHECK_WAIT 秒あけて当たったかを確かめ、
# 残っていれば MIGRATE_RERUNS 回まで流し直す。前の migrate がまだロックを持つ（MIGRATE_LOCKED_RC）ときは、流し直しに数えず、
# 同じく確かめながら MIGRATE_LOCK_WAIT 秒まで待つ（残っていれば、また hirutasu:migrate を打つ。まだ持っていれば 88 ですぐ返る）。
# 理由は頭のコメント。255 と 88 でない失敗は、確かめずにそのまま返す
run_migrate() {
    local rc st reruns=0 waited=0
    while :; do
        rc=0
        artisan_once hirutasu:migrate || rc=$?
        if [ "$rc" -eq 0 ]; then
            return 0
        elif [ "$rc" -eq "$SSH_DROPPED_RC" ]; then
            echo "?? migrate の最中に SSH を切られました（終了コード ${SSH_DROPPED_RC}）。" >&2
        elif [ "$rc" -eq "$MIGRATE_LOCKED_RC" ]; then
            echo "?? 前の migrate がまだ動いています（ロックを持っている）。" >&2
        else
            return "$rc"
        fi
        echo "   ${MIGRATE_RECHECK_WAIT} 秒あけて、当たったかを migrate:status で確かめます。" >&2
        sleep "$MIGRATE_RECHECK_WAIT"
        [ "$rc" -ne "$MIGRATE_LOCKED_RC" ] || waited=$((waited + MIGRATE_RECHECK_WAIT))
        st=0
        read_pending || st=$?
        if [ "$st" -eq 0 ]; then
            echo "?? 当てていない migration はありません。当たったと見て先へ進みます。" >&2
            return 0
        fi
        if [ "$st" -ne "$MIGRATE_PENDING_RC" ]; then
            echo "!! 当たったかを確かめられませんでした（migrate:status・終了コード $st）。流し直さずに止めます。" >&2
            return "$rc"
        fi
        if [ "$rc" -eq "$MIGRATE_LOCKED_RC" ]; then
            if [ "$waited" -ge "$MIGRATE_LOCK_WAIT" ]; then
                echo "!! 前の migrate が ${MIGRATE_LOCK_WAIT} 秒待っても終わらず、まだ当てていない migration があります（ロックを持ったまま）。" >&2
                echo "   前の migrate がまだ動いています。終わってから Deploy を流し直してください。" >&2
                return "$rc"
            fi
            echo "?? まだ当てていない migration があります。前の migrate が終わるのを待ちます（${waited} / ${MIGRATE_LOCK_WAIT} 秒）。" >&2
            continue
        fi
        if [ "$reruns" -ge "$MIGRATE_RERUNS" ]; then
            echo "!! migrate を ${MIGRATE_RERUNS} 回流し直しても、まだ当てていない migration があります。" >&2
            return "$rc"
        fi
        reruns=$((reruns + 1))
        echo "?? まだ当てていない migration があります。migrate を流し直します（${reruns} / ${MIGRATE_RERUNS} 回目）。" >&2
    done
}

# メンテナンスを解く。落ちたら（SSH・cd・artisan のどれでも）APP_DIR_RETRY_WAIT 秒あけて APP_UP_RETRIES 回までやり直す。
# 1 回ごとの cd は入り直さない（入り直しはこの手元の繰り返しが受け持つ・掛け算で長くしないため）。
# SSH を切られた（255）ときもこの繰り返しでやり直す（retry_dropped を重ねない）。
# up はもう開いていれば何もせず 0 を返すので、何度打ってもよい。落ちて抜けたら 503 のまま残る
artisan_up() {
    local rc tries=0
    while :; do
        rc=0
        remote "cd '$app' && '$php' artisan up" || rc=$?
        if [ "$rc" -eq 0 ]; then
            [ "$tries" -eq 0 ] || echo "?? メンテナンスを解けました（やり直しの ${tries} 回目）。" >&2
            return 0
        fi
        if [ "$tries" -ge "$APP_UP_RETRIES" ]; then
            return "$rc"
        fi
        tries=$((tries + 1))
        echo "?? メンテナンスを解けませんでした（artisan up・終了コード $rc）。${APP_DIR_RETRY_WAIT} 秒あけてやり直します（${tries} / ${APP_UP_RETRIES} 回目）。" >&2
        sleep "$APP_DIR_RETRY_WAIT"
    done
}

is_down=0
was_down=0

# 始めに印があったら 1。どこで落ちても up しない
interrupted=0
migrating=0
# 上書きの rsync を流したかもしれなくなったら 1（流している SSH の間も 1）。ここから先で落ちたら up しない
overwriting=0
# この回が印を書いた（書きかけた）ら 1（始めに印があった回は 0）。上書きを始める前に落ちたら on_exit が消す
marker_mine=0
# 上書き・migrate・キャッシュを済ませ、up を打ち始めたら 1（up だけが落ちたと分かるように）
upping=0
# 印がある回で、上書きの前の down が落ちたら 1。上書きの後に down し直す
down_failed=0
# 一時フォルダを作ったら 1。落ちたときも on_exit で消す
release_made=0
body_file=""

# メンテナンスに入った（入りかけた）。DEPLOY_MAINTENANCE_FILE に版を書く（途中で殺されても残る）
mark_down() {
    is_down=1
    if [ -n "${DEPLOY_MAINTENANCE_FILE:-}" ] && ! printf '%s\n' "$revision" >"$DEPLOY_MAINTENANCE_FILE"; then
        echo "!! メンテナンスに入った印を $DEPLOY_MAINTENANCE_FILE に書けませんでした。" >&2
    fi
}

# メンテナンスでなくなった（up が通った・down が落ちた）。DEPLOY_MAINTENANCE_FILE を消す
mark_not_down() {
    is_down=0
    if [ -n "${DEPLOY_MAINTENANCE_FILE:-}" ] && ! rm -f "$DEPLOY_MAINTENANCE_FILE"; then
        echo "!! メンテナンスに入った印 $DEPLOY_MAINTENANCE_FILE を消せませんでした。" >&2
    fi
}

on_exit() {
    local rc=$?
    trap - EXIT
    if [ -n "$body_file" ]; then
        rm -f "$body_file"
    fi
    if [ "$rc" -ne 0 ]; then
        local head="" why=""
        if [ "$upping" -eq 1 ]; then
            echo "!! メンテナンスを解く artisan up が、${APP_UP_RETRIES} 回やり直しても落ちました。上書き・migrate・キャッシュは済んでいます。" >&2
            echo "   サーバーに入れるようになったら、手で cd '$app' && '$php' artisan up を打ってください。" >&2
            echo "   印 $marker は残ります（次のデプロイが up まで通ると消える・手で消さない）。" >&2
        elif [ "$migrating" -eq 1 ]; then
            head="migrate が落ちました。"
            why="新しいコードと途中の DB の組で開けないためです。"
        elif [ "$overwriting" -eq 1 ]; then
            head="上書きを始めた後で落ちました。"
            why="前と新しいコードが混ざっているか、新しいコードと途中の DB の組の見込みがあり、自動では開けません。"
        elif [ "$interrupted" -eq 1 ]; then
            head="前の回が上書きの途中で止まっていました（印 $marker があります）。"
            why="コードが前と新しいもので混ざっている見込みがあり、自動では開けません。"
        elif [ "$is_down" -eq 1 ] && [ "$was_down" -eq 1 ]; then
            head="流す前からメンテナンスでした（前の回が途中で落ちた見込み）。"
            why="新しいコードと途中の DB の組で開けないためです。"
        fi
        if [ -n "$head" ]; then
            if [ "$is_down" -eq 1 ]; then
                echo "!! ${head}メンテナンスのまま（503）にしてあります。" >&2
            else
                echo "!! ${head}まだメンテナンスに入っていません。" >&2
            fi
            cat >&2 <<EOF
   $why
   1. 出力とサーバーの $app/storage/logs/ の新しいログで、落ちた所と理由を見る。
      起動の確かめで止まったときは、出力に出た env のキーを $app/.env で直し、
      cd '$app' && '$php' artisan config:cache を流す。
   2. cd '$app' && '$php' artisan migrate:status で、どこまで当たったかを見る。
   3. 直した版でこのスクリプトをもう一度流す。migrate:rollback は本番では止めてあり、使えない。
      印 $marker は、上書きから up まで通ると消える（手で消さない）。
   開けてよいと決めたときだけ、手で cd '$app' && '$php' artisan up を打つ。
EOF
        elif [ "$is_down" -eq 1 ] && [ "$upping" -eq 0 ]; then
            echo "!! 上書きの前に落ちたので、メンテナンスを解きます（artisan up）。" >&2
            if artisan_up; then
                mark_not_down
                echo "!! メンテナンスを解きました。本番は前の版のままです（上書きはしていません）。" >&2
            else
                echo "!! artisan up も ${APP_UP_RETRIES} 回やり直して落ちました。手で cd '$app' && '$php' artisan up を打ってください。" >&2
            fi
        fi
        # この回が書いた印は、上書きを始めていなければ消す（残すと次の回が「前の回が上書きの途中で止まっています」と取り違える）。
        # 初めて置く回は、上書き先がまだ無い（作れなかった）ことがあるので、入り直さずに 1 本で見る（無ければ印も無い）
        if [ "$marker_mine" -eq 1 ] && [ "$overwriting" -eq 0 ]; then
            local unmark_rc=0
            if [ "$first" -eq 1 ]; then
                retry_dropped remote "[ ! -d '$app' ] || { cd '$app' && rm -f '$marker_rel' && [ ! -e '$marker_rel' ]; }" || unmark_rc=$?
            else
                remote_in_app "$unmark" || unmark_rc=$?
            fi
            if [ "$unmark_rc" -eq 0 ]; then
                echo "!! 上書きはしていないので、この回が書いた印 $marker を消しました。" >&2
            else
                echo "!! 印 $marker を消せませんでした。上書きはしていません。次の回は「前の回が上書きの途中で止まっています」と出ますが、上書きから up まで通れば消えます。" >&2
            fi
        fi
        if [ "$is_down" -eq 1 ]; then
            echo "!! 本番がメンテナンスのまま（503）残っています。" >&2
        fi
        if [ "$release_made" -eq 1 ] && ! retry_dropped remote "rm -rf $release"; then
            echo "!! 一時フォルダ $release_show を消せませんでした。手で消してください。" >&2
        fi
        echo "!! デプロイは失敗しました（終了コード $rc）。" >&2
    fi
    exit "$rc"
}
trap on_exit EXIT
trap 'exit 130' INT
# HUP も受ける（手元の端末から流すので、端末が切れたときも後始末をする・D-104）
trap 'exit 143' TERM HUP

# /health の版が、いま当てた REVISION と同じかを確かめる（OPcache が古いコードを持っていないか・C-14）。
# /health の無い前の版（404）を出したときは警告だけにする。
check_health() {
    if [ "$dry_run" -eq 1 ]; then
        printf 'curl> %s/health\n' "$url"
        return 0
    fi
    body_file="$(mktemp)"
    local code got="" try
    for ((try = 1; try <= HEALTH_TRIES; try++)); do
        code="$(curl -sS -o "$body_file" -w '%{http_code}' --max-time 10 "$url/health")" || code="000"
        if [ "$code" = "404" ]; then
            echo "?? /health がありません（404・/health の無い前の版）。版は確かめていません。"
            return 0
        fi
        got="$(sed -nE 's/.*"revision"[[:space:]]*:[[:space:]]*"([^"]*)".*/\1/p' "$body_file" | head -n 1)"
        if [ "$got" = "$revision" ]; then
            echo "/health の版は $revision です（HTTP $code）。"
            if [ "$code" != "200" ]; then
                echo "?? /health が $code を返しました（心拍が古いかもしれません）。"
            fi
            return 0
        fi
        sleep "$WAIT_INTERVAL"
    done
    echo "!! /health の版が違います（当てた版 $revision・返った版 ${got:-なし}・HTTP $code）。" >&2
    echo "   OPcache が古いコードを持っているかもしれません（設計書 C-14）。" >&2
    return 1
}

say "宛先 ${target}:${DEPLOY_SSH_PORT} の $app に、版 $revision を当てます。"
if [ "$dry_run" -eq 1 ]; then
    say "--dry-run です。SSH は打ちません。"
    say "初めて置くときは、上書きの後に down します（下は artisan がもうあるときの手順です）。"
fi

# メンテナンスに入る。前の回からメンテナンスのまま（down のファイルがある）なら was_down を立てる。
# そのときは途中で落ちても up しない（前の回の上書きか migrate が落ちて、コードか DB が半端な見込みがあるため）。
# down のファイルはアプリのフォルダに入ってから見る（フォルダが見えない SSH で「down でない」と取り違えないため）
enter_maintenance() {
    local rc=0
    remote_in_app "$cd_app && test -f 'storage/framework/down'" || rc=$?
    # --dry-run では「down でない」として進める
    [ "$dry_run" -eq 0 ] || rc=1
    case "$rc" in
        0)
            was_down=1
            echo "?? 流す前からメンテナンスです。途中で落ちても up しません。"
            ;;
        1) ;;
        *)
            echo "!! メンテナンスかを確かめられませんでした（SSH で入れない・アプリのフォルダに入れない・終了コード $rc）。" >&2
            exit 1
            ;;
    esac
    mark_down
    soft_artisan down || {
        mark_not_down
        down_failed=1
    }
}

# 上書きより前の artisan。印がある回は、落ちても警告だけにして 1 を返す（呼ぶ側で続ける）。
# 印が無い回と、上書きを始めた後は、落ちたらその終了コードで抜ける
soft_artisan() {
    local rc=0
    artisan "$@" || rc=$?
    [ "$rc" -ne 0 ] || return 0
    if [ "$interrupted" -eq 1 ] && [ "$overwriting" -eq 0 ]; then
        echo "?? artisan $1 が落ちました（終了コード $rc）。前の回が上書きの途中で止まっている（印がある）ので、警告だけにして上書きへ進みます。" >&2
        return 1
    fi
    exit "$rc"
}

# 動いているタスクを確かめずに、FALLBACK_WAIT_SECONDS だけ待つ。引数は理由の行
fallback_wait() {
    local line
    for line in "$@"; do
        echo "$line"
    done
    if [ "$dry_run" -eq 1 ]; then
        printf 'sleep> %s\n' "$FALLBACK_WAIT_SECONDS"
    else
        sleep "$FALLBACK_WAIT_SECONDS"
    fi
}

# 印がある回に、動いているかを確かめられなかったときの理由（後ろの 2 行）
readonly MARKER_WAIT_WHY1="   前の回は上書きの前に待ちを済ませています。artisan が動かない木やロックの表が使えない DB では、"
readonly MARKER_WAIT_WHY2="   新しいタスク（withoutOverlapping のロックが要る）も始まれません。"

# 動いているタスクが止まるのを待つ（設計書 §9-4 の 5）。SSH には ps も /proc も無いので、
# 今の（古い）版の artisan hirutasu:deploy-idle で、スケジューラの重なり止めのロック（DB の cache_locks）を見る。
# 0 で進む・1 は待つ（WAIT_SECONDS を越えたら中止）・2 とそのほかは確かめられないので中止（上書きしない）。
# 今の版にコマンドがまだ無いとき（入れた後の最初の 1 回だけ）は、FALLBACK_WAIT_SECONDS だけ待って進む。
# コマンドがあるかを確かめられないとき（artisan list が落ちた）は中止する。
# artisan list の前にアプリのフォルダに入れなければ、artisan と同じく SSH をつなぎ直して入り直す。
# 印がある回は、artisan list が落ちた（サーバーの中で 3 に変える）ときと、hirutasu:deploy-idle が 2 のときだけ、
# 中止せずに FALLBACK_WAIT_SECONDS だけ待って進む（前の回の写しかけや当たりかけの DB では、上書きしないと直らないため）。
# SSH が通らない（255 など・255 はつなぎ直して流し直してから）・つなぎ直してもフォルダに入れない（CD_FAILED_RC）・
# hirutasu:deploy-idle が落ちたときは、印があっても中止する。
wait_idle() {
    local rc=0 waited=0
    # cd は $( ) の外で行う（中で行うと、入れなかったときの CD_FAILED_RC が 3 に化けてつなぎ直さない）
    remote_in_app "$cd_app && { names=\$('$php' artisan list --raw) || exit 3; printf '%s\\n' \"\$names\" | grep -Eq '^hirutasu:deploy-idle([[:space:]]|\$)'; }" || rc=$?
    case "$rc" in
        0) ;;
        1)
            fallback_wait \
                "?? 今の版に hirutasu:deploy-idle がまだありません（入れた後の最初の 1 回）。動いているかを確かめずに ${FALLBACK_WAIT_SECONDS} 秒待ってから進みます。" \
                "   メンテナンスの間は新しいタスクが始まらず、今あるタスクは queue:work の --max-time=50 と 50 秒の打ち切りで 1 分ほどで終わるためです。"
            return 0
            ;;
        3)
            if [ "$interrupted" -eq 1 ]; then
                fallback_wait \
                    "?? 今の版の artisan が動きません（artisan list が落ちた）。前の回が上書きの途中で止まっている（印がある）ので、動いているかを確かめずに ${FALLBACK_WAIT_SECONDS} 秒待ってから上書きへ進みます。" \
                    "$MARKER_WAIT_WHY1" "$MARKER_WAIT_WHY2"
                return 0
            fi
            echo "!! 今の版の artisan が動かず（artisan list が落ちた）、hirutasu:deploy-idle があるかを確かめられませんでした。上書きせずに中止します。" >&2
            exit 1
            ;;
        *)
            echo "!! 今の版に hirutasu:deploy-idle があるかを確かめられませんでした（終了コード $rc）。上書きせずに中止します。" >&2
            exit 1
            ;;
    esac
    while :; do
        rc=0
        artisan hirutasu:deploy-idle || rc=$?
        case "$rc" in
            0) return 0 ;;
            1) ;;
            2)
                if [ "$interrupted" -eq 1 ]; then
                    fallback_wait \
                        "?? 動いているタスクを確かめられません（hirutasu:deploy-idle が 2 を返した）。前の回が上書きの途中で止まっている（印がある）ので、${FALLBACK_WAIT_SECONDS} 秒待ってから上書きへ進みます。" \
                        "$MARKER_WAIT_WHY1" "$MARKER_WAIT_WHY2"
                    return 0
                fi
                echo "!! 動いているタスクを確かめられない（hirutasu:deploy-idle が 2 を返した）ので、上書きせずに中止します。" >&2
                exit 1
                ;;
            *)
                echo "!! 待ちの確かめが落ちました（終了コード $rc）。上書きせずに中止します。" >&2
                exit 1
                ;;
        esac
        if [ "$waited" -ge "$WAIT_SECONDS" ]; then
            echo "!! ${WAIT_SECONDS} 秒待っても止まりませんでした。上書きせずに中止します。" >&2
            exit 1
        fi
        sleep "$WAIT_INTERVAL"
        waited=$((waited + WAIT_INTERVAL))
    done
}

# 初めて置くときは、まだ artisan が無い（down も待ちもできない）。
# test の 1 は「無い」、それ以外の非 0 は SSH が通らなかった（255 はつなぎ直して流し直してから）。
first=0
rc=0
retry_dropped remote "test -f '$app/artisan'" || rc=$?
case "$rc" in
    0) ;;
    1) first=1 ;;
    *)
        echo "!! SSH で入れませんでした（終了コード $rc）。" >&2
        exit 1
        ;;
esac

# 前の回が上書きの途中で止まっていないか（印があるか）。--dry-run では「無い」として進める。
# artisan が見えた回は、アプリのフォルダに入ってから見る（フォルダが見えない SSH で「印は無い」と取り違えないため）。
# artisan が見えない回（初めて置く）は、まだフォルダが無いことがあるので、今まで通り絶対パスで見る
rc=0
if [ "$first" -eq 0 ]; then
    remote_in_app "$cd_app && test -f '$marker_rel'" || rc=$?
else
    retry_dropped remote "test -f '$marker'" || rc=$?
fi
[ "$dry_run" -eq 0 ] || rc=1
case "$rc" in
    0)
        interrupted=1
        echo "?? 前の回が上書きの途中で止まっています（印 $marker）。上書きからやり直し、途中で落ちても up しません。"
        ;;
    1) ;;
    *)
        echo "!! 印 $marker があるかを確かめられませんでした（SSH で入れない・アプリのフォルダに入れない・終了コード $rc）。" >&2
        exit 1
        ;;
esac

# 上書き先が昼タスの成果物かを見るコマンド（composer.json の name）。$cd_app でアプリのフォルダに入ってから流す（相対パス）。
# 印がある回は、写しかけで composer.json がまだ無いことがあるので、REVISION があってもよい
is_hirutasu="grep -Eq '^[[:space:]]*\"name\"[[:space:]]*:[[:space:]]*\"hirutasu/hirutasu\"' 'composer.json'"
if [ "$interrupted" -eq 1 ]; then
    is_hirutasu="test -f 'REVISION' || $is_hirutasu"
fi

# artisan があるのに昼タスでなければ（別の Laravel のサイトなら）、down も上書きもせずに止める
if [ "$first" -eq 0 ]; then
    say "上書き先が昼タスか（composer.json の name が hirutasu/hirutasu か）を確かめます。"
    # アプリのフォルダに入ってから読む（入れないときの入り直しは $cd_app、つなぎ直しは remote_in_app が受け持つ）。
    # 入れたのに読めない（grep が 2 以上）ときも、一時的な不具合と見て様子を出し、CD_FAILED_RC で返してつなぎ直す
    # （2026-12-03 の出し直しは終了コード 2 で止まった。2026-12-06 は 1 本の SSH の中で 3 分読めず止まった）。
    # name が違う（1）ときは、つなぎ直さずにすぐ止める。\$ はサーバーで展開する
    rc=0
    remote_in_app "$cd_app && { { $is_hirutasu; } || { rc=\$?; [ \"\$rc\" -le 1 ] || { echo \"?? 上書き先 $app の composer.json を読めません（終了コード \$rc）。\" >&2; $app_diag exit $CD_FAILED_RC; }; exit \"\$rc\"; }; }" || rc=$?
    if [ "$rc" -ne 0 ]; then
        echo "!! 上書き先 $app の composer.json の name が hirutasu/hirutasu ではありません（または確かめられませんでした・終了コード $rc）。" >&2
        echo "   DEPLOY_APP_DIR が合っているかを見てください。down も上書きもせずに止めます。" >&2
        exit 1
    fi
fi

say "3. 成果物を一時フォルダ $release_show に送ります。"
release_made=1
rc=0
upload_release || rc=$?
if [ "$rc" -ne 0 ]; then
    echo "!! 一時フォルダ $release_show に送れないか、新しい SSH から確かめられませんでした（終了コード $rc）。メンテナンスに入らずに止めます。" >&2
    exit "$rc"
fi

if [ "$first" -eq 0 ]; then
    say "4. メンテナンスに入ります。"
    enter_maintenance

    # 前の回で壊れた .env から作った設定のキャッシュが残っていると、queue:restart が起動の確かめで落ちる。
    # 消して、今の .env で作り直す
    say "設定のキャッシュを今の .env で作り直します。"
    retry_dropped remote "rm -f '$app'/bootstrap/cache/config.php"
    soft_artisan config:cache || true

    say "5. 動いているタスク（スケジュールの hirutasu:*・queue:work）が止まるのを待ちます（最大 ${WAIT_SECONDS} 秒）。"
    soft_artisan queue:restart || true
    wait_idle
else
    say "4・5. 初めて置くので、メンテナンスと待ちは上書きの後にします。"
    # DEPLOY_APP_DIR の打ち間違いで、ホームや ~/web を --delete で消さないため。
    # 上書き先は「無い」か「中身が .env・storage・public だけ」でなければ止める（public の中は問わない）。
    # 知らない物があれば 1 で抜け、その名前を出す
    # 印がある回は、前の回の写しかけ（成果物の印がある）なら守りを通す
    rc=1
    if [ "$interrupted" -eq 1 ]; then
        say "印があるので、上書き先に成果物の印（REVISION か composer.json の name）があるかを確かめます。"
        # アプリのフォルダに入ってから見る（見えないまま「印が無い」と取り違えて、初回の守りの「上書き先が無い」へ回らないため）。
        # 入れなければ、つなぎ直しても入れないときは上書きせずに止める
        rc=0
        remote_in_app "$cd_app && { $is_hirutasu; }" || rc=$?
        if [ "$rc" -eq "$CD_FAILED_RC" ]; then
            echo "!! 上書き先 $app に入れず、成果物の印があるかを確かめられませんでした（終了コード $rc）。上書きせずに止めます。" >&2
            exit 1
        fi
    fi
    if [ "$rc" -eq 0 ]; then
        echo "?? 上書き先は前の回の写しかけです。初回の守りを通して上書きします。"
    else
        say "上書き先が空か（.env・storage・public だけか）を確かめます。"
        guard_rc=0
        retry_dropped remote "if [ ! -e '$app' ] && [ ! -L '$app' ]; then exit 0; fi; [ -d '$app' ] || exit 1; extra=\$(cd '$app' && find . -mindepth 1 -maxdepth 1 ! -name .env ! -name storage ! -name public) || exit 1; [ -z \"\$extra\" ] && exit 0; printf '%s\\n' \"\$extra\" | head -n 20 >&2; exit 1" || guard_rc=$?
        if [ "$guard_rc" -ne 0 ]; then
            echo "!! 上書き先 $app に .env・storage・public のほかの物があります（または確かめられませんでした・終了コード $guard_rc）。" >&2
            echo "   DEPLOY_APP_DIR が合っているかを見てください。上書きせずに止めます。" >&2
            exit 1
        fi
    fi
fi

say "6. 上書きします（.env と storage/ は除く・消さない）。"
# 一時フォルダを新しい SSH で見直す。見えない・合わなければ送り直す（メンテナンスの中でも、アプリのフォルダはまだ前の版のまま）
rc=0
ensure_release || rc=$?
if [ "$rc" -ne 0 ]; then
    echo "!! 上書きの前に、一時フォルダ $release_show を送り直せないか、確かめられませんでした（終了コード $rc）。上書きせずに止めます。" >&2
    exit "$rc"
fi
# 上書きの途中で落ちても、次の回が分かるように先に印を書く。
# アプリのフォルダに入ってから相対パスで書き、中身が版になったかを確かめる（フォルダが見えない SSH で別の空のフォルダを作らないため）。
# 初めて置く回は、上書き先がまだ無いことがあるので先に作る（-p を付けず、親の ~/web が見えないときは作らずに落ちる）
make_app=""
if [ "$first" -eq 1 ]; then
    make_app="[ -d '$app' ] || mkdir '$app' || exit 1; "
fi
# 書く前に立てる（書きかけで落ちても消すため）。始めに印があった回は前の回の物なので立てない
[ "$interrupted" -eq 1 ] || marker_mine=1
if ! remote_in_app "$make_app$cd_app && mkdir -p storage/framework && printf '%s\\n' '$revision' >'$marker_rel' && [ \"\$(cat '$marker_rel')\" = '$revision' ]"; then
    echo "!! 印 $marker を書けませんでした（または書いた中身が版 $revision になっていません）。上書きせずに止めます。" >&2
    exit 1
fi
# 上書きの rsync（release.sh の overwrite）。流す前に落ちた（overwriting が 0）なら、on_exit が up して印を消す
rc=0
overwrite || rc=$?
if [ "$rc" -ne 0 ]; then
    [ "$overwriting" -eq 1 ] || echo "!! 一時フォルダかアプリのフォルダに入れず、上書きを始められませんでした（終了コード $rc）。" >&2
    exit "$rc"
fi
marker_mine=0

# 初めて置くときと、上書きの前の down が落ちたとき（印がある回）は、ここで down する
if [ "$first" -eq 1 ] || [ "$down_failed" -eq 1 ]; then
    say "4. メンテナンスに入ります。"
    enter_maintenance
fi

say "古い設定のキャッシュを消して、作り直します。"
retry_dropped remote "rm -f '$app'/bootstrap/cache/*.php"
artisan config:cache

say "7. 当てる migration があるかを確かめます。"
rc=0
read_pending || rc=$?
if [ "$rc" -eq 0 ]; then
    say "当てる migration はありません。migrate を飛ばします。"
else
    if [ "$rc" -ne "$MIGRATE_PENDING_RC" ]; then
        echo "?? 当てる migration があるかを読めませんでした（終了コード $rc）。migrate を流します。" >&2
    fi
    say "7. migrate を当てます。"
    migrating=1
    run_migrate
    migrating=0
fi

say "8. ルートと画面のキャッシュを作ります。"
artisan route:cache
artisan view:cache

say "9. メンテナンスを解きます。"
upping=1
artisan_up
upping=0
mark_not_down
overwriting=0
interrupted=0

say "上書きの印を消します。"
# アプリのフォルダに入ってから消し、消えたことまで確かめる（フォルダが見えない SSH では rm -f が何もせずに 0 を返すため）
if ! remote_in_app "$unmark"; then
    echo "!! 印 $marker を消せませんでした。開けてはいます。出し直して上書きから up まで通れば消えます（残すと次の回は落ちても up しません）。手で消すなら、フォルダが見えるのを確かめてから（docs/ops/deploy.md の「止まったとき」）。" >&2
    exit 1
fi

# 一時フォルダの片付けが落ちても（2026-12-06 は rm の途中でロリポップに SSH を切られて 255）、
# 本番はもう開いて新しい版になっているので、デプロイを失敗にしない。警告を出して /health の確かめへ進む
# （255 はつなぎ直して流し直してから）
cleanup_rc=0
retry_dropped remote "rm -rf $release" || cleanup_rc=$?
release_made=0
if [ "$cleanup_rc" -ne 0 ]; then
    echo "?? 一時フォルダ $release_show を消せませんでした（終了コード $cleanup_rc）。本番は開いて新しい版です。残っていれば手で消してください。" >&2
    # ジョブは緑になるので、Actions の画面にも出す（ログを開かなくても気づけるように）
    if [ "${GITHUB_ACTIONS:-}" = true ]; then
        echo "::warning title=一時フォルダが残っているかもしれません::$release_show を消せませんでした（終了コード $cleanup_rc）。本番は開いて新しい版です。docs/ops/deploy.md の「止まったとき」を見てください。"
    fi
fi

say "10. /health の版を確かめます。"
check_health

say "デプロイが終わりました（版 $revision）。"
