#!/usr/bin/env bash
# 手元の PC から、main の先頭を本番へ出す（Actions の Deploy の代わり・ユーザーの決定 2026-12-22）。
# Actions（国外のランナー）からの SSH は、多い回で 2〜3 割が本番のフォルダの見えない SSH に当たり、
# メンテナンス（503）が 1〜5 分に延びた。手元からの SSH では出なかった（2026-12-22・数は docs/ops/deploy.md）。
#
# 使い方: scripts/deploy/local.sh [--dry-run] [--force]
#   --dry-run  成果物まで作り、deploy.sh を --dry-run で流す（本番は変えない。読むだけの SSH は打つ。出さない窓は待たない）。
#   --force    本番の版が main の先頭と同じ・変わったのが docs だけ、でも出す（出し直すとき）。
#
# 順番は deploy.yml と同じ:
#   main の先頭を取る → 本番の版（/health）と比べて出すかを決める（should-deploy.sh）
#   → 検査済みかを確かめる（already-tested.sh か、main の先頭での CI の成功。通っていなければ止める）
#   → 成果物（build.sh）→ 締切の時刻を読む（cutoff-times.sh）→ 出さない窓を待つ（deploy-window.sh）→ 送って当てる（deploy.sh）。
# 出せるのは origin/main の先頭だけ。このフォルダのスクリプト（scripts/deploy・compose.yaml・docker）が origin/main と違えば流さない
# （未コミットの変更・足したファイルも見る。始めと、送って当てる直前の 2 回。Actions が「出すコミットのスクリプト」で出していたのと同じにするため）。
# 2 つを同時に流さない（リポジトリに 1 つのロック。別の作業フォルダ・別のセッションとも重ならない）。
# Actions の Deploy（予備）が動いている間も流さない（始めと、送って当てる直前に gh で見る。読めなければ止める）。
# 逆向き（これが動いている間に Actions を起こす）は止められないので、起こす前に人が確かめる（docs/ops/deploy.md）。
#
# 宛先は ~/.ssh/config の SSH の別名（既定は lolipop-yuuki）から読む（ホスト・番号・ユーザー。リポジトリに書かない）。
#   DEPLOY_SSH_ALIAS  SSH の別名（既定 lolipop-yuuki）
#   APP_URL           本番の URL（既定 https://hirutasu.web7.tokyo）
#   DEPLOY_PHP        サーバーの PHP 8.5（既定 /usr/local/php/8.5/bin/php）
#   DEPLOY_APP_DIR    アプリのフォルダ（既定はサーバーの $HOME/web/hirutasu）
# 鍵は ssh-agent に入れておく。SSH_AUTH_SOCK が無く ~/.ssh/lolipop-agent.sock があれば、それを使う。

set -euo pipefail

readonly REPO="kogasura/hirutasu"
readonly CI_WORKFLOW="ci.yml"
readonly DEPLOY_WORKFLOW="deploy.yml"

usage() {
    echo "使い方: $0 [--dry-run] [--force]" >&2
    exit 2
}

dry_run=0
force=0
while [ "$#" -gt 0 ]; do
    case "$1" in
        --dry-run) dry_run=1 ;;
        --force) force=1 ;;
        *) usage ;;
    esac
    shift
done

say() {
    printf '== %s\n' "$*"
}
stop() {
    printf '!! %s\n' "$*" >&2
    exit 1
}

# 行の頭に時刻を付ける（メンテナンスの長さを後で読むため）。子のスクリプトの出力にも付く。
# 時刻を付ける係は INT・TERM・HUP を無視し、書き手が全部閉じるまで読む（係が先に死ぬと、deploy.sh の後始末の
# 最初の echo が SIGPIPE で落ち、メンテナンスを解く artisan up に届かない）。書けなくても読み続ける（端末が消えたとき）
exec > >(
    trap '' INT TERM HUP
    while IFS= read -r line || [ -n "$line" ]; do printf '%s %s\n' "$(date '+%H:%M:%S')" "$line" || true; done
) 2>&1

for tool in git gh docker ssh curl flock timeout; do
    command -v "$tool" >/dev/null 2>&1 || stop "$tool がありません。"
done

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

# 2 つを同時に流さない。ロックは作業フォルダで共通の .git に置く
lock="$(git rev-parse --path-format=absolute --git-common-dir)/hirutasu-deploy.lock"
exec 9>"$lock"
flock -n 9 || stop "ほかのデプロイが動いています（$lock）。終わってから流してください。"

alias_name="${DEPLOY_SSH_ALIAS:-lolipop-yuuki}"
export APP_URL="${APP_URL:-https://hirutasu.web7.tokyo}"
export DEPLOY_PHP="${DEPLOY_PHP:-/usr/local/php/8.5/bin/php}"
# build.sh の docker compose を、いつもの手元の入れ物の組（hirutasu）で流す。
# 作業フォルダ（worktree）ごとに新しい組とネットワークを作らせない（Docker のネットワークが尽きて落ちた・2026-12-22）。
# 手元の hirutasu-app の入れ物は origin/main の docker/ から作った物に替わる（動いている app・db は作り直さない）
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-hirutasu}"
if [ -z "${SSH_AUTH_SOCK:-}" ] && [ -S "$HOME/.ssh/lolipop-agent.sock" ]; then
    export SSH_AUTH_SOCK="$HOME/.ssh/lolipop-agent.sock"
fi

say "main の先頭を取ります。"
git fetch --quiet origin main
sha="$(git rev-parse --verify --quiet 'origin/main^{commit}')" || stop "origin/main が取れません。"
revision="$(git rev-parse --short=12 "$sha")"
# このフォルダのスクリプトが origin/main の先頭と同じか（作業ツリーと比べる。足しただけのファイルも見る）
same_scripts() {
    local extra
    git diff --quiet "$sha" -- scripts/deploy compose.yaml docker || return 1
    extra="$(git status --porcelain --untracked-files=all -- scripts/deploy compose.yaml docker)" || return 1
    [ -z "$extra" ]
}
# Actions の Deploy が動いていないか。読めないときも止める
no_actions_deploy() {
    local busy
    busy="$(gh run list -R "$REPO" --workflow "$DEPLOY_WORKFLOW" --limit 20 --json status \
        -q '[.[] | select(.status != "completed")] | length')" \
        || stop "Actions の Deploy が動いているかを GitHub から読めません（gh auth status を見てください）。"
    [ "$busy" = "0" ] || stop "Actions の Deploy が動いています（$busy 本）。終わってから流してください。"
}
readonly SCRIPTS_DIFFER="このフォルダの scripts/deploy・compose.yaml・docker が origin/main と違います（未コミットの変更・足したファイルも見ます）。origin/main と同じ中身のフォルダから流してください。"
same_scripts || stop "$SCRIPTS_DIFFER"
no_actions_deploy

say "本番の版を読みます（$APP_URL/health）。"
body="$(curl -sS --max-time 20 "${APP_URL%/}/health")" || body=""
live="$(sed -nE 's/.*"revision"[[:space:]]*:[[:space:]]*"([0-9a-f]{7,40})".*/\1/p' <<<"$body" | head -n 1)"
echo "本番: ${live:-読めない}・main の先頭: $revision"
if [ "$force" -eq 0 ]; then
    if [ "$live" = "$revision" ]; then
        say "本番はもう main の先頭です。出しません（出し直すなら --force）。"
        exit 0
    fi
    before="$(git rev-parse --verify --quiet "${live:-none}^{commit}" 2>/dev/null)" || before=""
    decision="$(scripts/deploy/should-deploy.sh "$before" "$sha")"
    if [ "$decision" = "deploy=false" ]; then
        say "出しません（出すなら --force）。"
        exit 0
    fi
fi

say "検査済みか（CI が通っているか）を確かめます。"
tested="$(scripts/deploy/already-tested.sh push "$REPO" "$sha")" || tested="skip=false"
if [ "$tested" != "skip=true" ]; then
    # マージした形そのもので、main の CI（push）が通っているか
    runs="$(gh run list -R "$REPO" --workflow "$CI_WORKFLOW" --commit "$sha" --json status,conclusion \
        -q '[.[] | select(.status == "completed" and .conclusion == "success")] | length')" \
        || stop "CI の結果を GitHub から読めません（gh auth status を見てください）。"
    if [ "${runs:-0}" -lt 1 ]; then
        stop "main の先頭（$revision）で CI がまだ通っていません。Actions の CI が success になってから流してください。"
    fi
    echo "main の先頭で CI が通っています。"
fi

say "SSH の宛先を ~/.ssh/config の $alias_name から読みます。"
conf="$(ssh -G "$alias_name")" || stop "ssh -G $alias_name が落ちました。"
DEPLOY_SSH_HOST="$(awk '$1 == "hostname" {print $2; exit}' <<<"$conf")"
DEPLOY_SSH_PORT="$(awk '$1 == "port" {print $2; exit}' <<<"$conf")"
DEPLOY_SSH_USER="$(awk '$1 == "user" {print $2; exit}' <<<"$conf")"
export DEPLOY_SSH_HOST DEPLOY_SSH_PORT DEPLOY_SSH_USER
target="${DEPLOY_SSH_USER}@${DEPLOY_SSH_HOST}"
ssh_try=(timeout 90 ssh -n -p "$DEPLOY_SSH_PORT" -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=20
    -o ServerAliveInterval=15 -o ServerAliveCountMax=4)
if [ -z "${DEPLOY_APP_DIR:-}" ]; then
    home=""
    for _ in 1 2 3; do
        # $HOME はサーバーで展開する
        # shellcheck disable=SC2016
        home="$("${ssh_try[@]}" "$target" 'printf %s "$HOME"')" && [ -n "$home" ] && break
        home=""
        sleep 5
    done
    [[ "$home" =~ ^/[A-Za-z0-9._/-]+$ ]] || stop "SSH で入れないか、ホームを読めません。鍵が ssh-agent に入っているか（ssh-add -l）を見てください。"
    export DEPLOY_APP_DIR="$home/web/hirutasu"
fi

work="$(mktemp -d)"
left="$work/maintenance-left"
on_exit() {
    local rc=$?
    trap - EXIT
    if [ -f "$left" ]; then
        echo "!! 本番がメンテナンスのまま残っています（503）。出力の「!!」の行を読み、docs/ops/deploy.md の「止まったとき」を見てください。" >&2
        [ "$rc" -ne 0 ] || rc=1
    fi
    rm -rf "$work"
    exit "$rc"
}
trap on_exit EXIT
# TERM・INT を受ける。bash は前面の子（deploy.sh）が終わるまで trap を遅らせるので、子を残して先に片付けない
trap 'exit 130' INT
trap 'exit 143' TERM HUP

# 成果物は窓を待つ前に作る（窓の前の余白 10 分に、組み立ての時間は入っていない・deploy.yml と同じ順）
say "成果物を作ります。"
scripts/deploy/build.sh "$sha" "$work/hirutasu.tar.gz"

say "締切の時刻を読みます。"
times="$(scripts/deploy/cutoff-times.sh)"
times="${times#times=}"
if [ "$dry_run" -eq 1 ]; then
    say "--dry-run なので、出さない窓は待ちません（締切: ${times:-なし}）。"
    scripts/deploy/deploy.sh --dry-run "$work/hirutasu.tar.gz"
    exit 0
fi
say "出さない窓を待ちます（締切: ${times:-なし}）。"
# 待ちの sleep にロックを渡さない（途中で止めても、ロックが残らないように）
DEPLOY_CUTOFF_TIMES="$times" scripts/deploy/deploy-window.sh 9>&-

# 待っている間に変わっていないかを、当てる直前にもう一度見る
same_scripts || stop "$SCRIPTS_DIFFER"
no_actions_deploy
DEPLOY_MAINTENANCE_FILE="$left" scripts/deploy/deploy.sh "$work/hirutasu.tar.gz"
