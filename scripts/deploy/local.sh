#!/usr/bin/env bash
# 手元の PC から、main の先頭を本番へ出す（Actions の Deploy の代わり・ユーザーの決定 2026-12-22）。
# Actions（国外のランナー）からの SSH は、多い回で 2〜3 割が本番のフォルダの見えない SSH に当たり、
# メンテナンス（503）が 1〜5 分に延びた。手元からの SSH では出なかった（129 本で 0 回・2026-12-22・docs/ops/deploy.md）。
#
# 使い方: scripts/deploy/local.sh [--dry-run] [--force]
#   --dry-run  成果物まで作り、deploy.sh を --dry-run で流す（本番は変えない。読むだけの SSH は打つ）。
#   --force    本番の版が main の先頭と同じ・変わったのが docs だけ、でも出す（出し直すとき）。
#
# 順番は deploy.yml と同じ:
#   main の先頭を取る → 本番の版（/health）と比べて出すかを決める（should-deploy.sh）
#   → 検査済みかを確かめる（already-tested.sh か、main の先頭での CI の成功。通っていなければ止める）
#   → 締切の時刻を読む（cutoff-times.sh）→ 出さない窓を待つ（deploy-window.sh）→ 成果物（build.sh）→ 送って当てる（deploy.sh）。
# 出せるのは origin/main の先頭だけ。スクリプト（scripts/deploy・compose.yaml・docker）が origin/main と違うフォルダからは流さない
# （Actions が「出すコミットのスクリプト」で出していたのと同じにするため）。
# 2 つを同時に流さない（リポジトリに 1 つのロック。別の作業フォルダ・別のセッションとも重ならない）。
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

for tool in git gh docker ssh curl flock; do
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
# 作業フォルダ（worktree）ごとに新しい組とネットワークを作らせない（Docker のネットワークが尽きて落ちた・2026-12-22）
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-hirutasu}"
if [ -z "${SSH_AUTH_SOCK:-}" ] && [ -S "$HOME/.ssh/lolipop-agent.sock" ]; then
    export SSH_AUTH_SOCK="$HOME/.ssh/lolipop-agent.sock"
fi

say "main の先頭を取ります。"
git fetch --quiet origin main
sha="$(git rev-parse --verify --quiet 'origin/main^{commit}')" || stop "origin/main が取れません。"
revision="$(git rev-parse --short=12 "$sha")"
if ! git diff --quiet HEAD "$sha" -- scripts/deploy compose.yaml docker; then
    stop "このフォルダの scripts/deploy・compose.yaml・docker が origin/main と違います。origin/main と同じ中身のフォルダから流してください。"
fi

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
        -q '[.[] | select(.status == "completed" and .conclusion == "success")] | length')" || runs=0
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
ssh_try=(ssh -n -p "$DEPLOY_SSH_PORT" -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=20)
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

say "締切の時刻を読みます。"
times="$(scripts/deploy/cutoff-times.sh)"
times="${times#times=}"
say "出さない窓を待ちます（締切: ${times:-なし}）。"
DEPLOY_CUTOFF_TIMES="$times" scripts/deploy/deploy-window.sh

say "成果物を作ります。"
scripts/deploy/build.sh "$sha" "$work/hirutasu.tar.gz"

if [ "$dry_run" -eq 1 ]; then
    scripts/deploy/deploy.sh --dry-run "$work/hirutasu.tar.gz"
else
    DEPLOY_MAINTENANCE_FILE="$left" scripts/deploy/deploy.sh "$work/hirutasu.tar.gz"
fi
