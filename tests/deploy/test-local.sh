#!/usr/bin/env bash
# scripts/deploy/local.sh の試験。本番に出す前の守り（止まる所）だけを見る。
# 偽の gh・curl・ssh・docker と一時の git リポジトリを使う。どの場合も ssh と docker を 1 回も呼ばずに止まること。
#
# 使い方: bash tests/deploy/test-local.sh

set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
fail=0

# 一時のリポジトリ（origin つき）に、今の scripts/deploy を置く
repo="$tmp/repo"
git init -q --bare "$tmp/origin.git"
git init -q -b main "$repo"
mkdir -p "$repo/scripts" "$repo/docker"
cp -r "$root/scripts/deploy" "$repo/scripts/deploy"
echo "services: {}" >"$repo/compose.yaml"
echo "x" >"$repo/docker/x"
in_repo() {
    git -C "$repo" -c user.name=t -c user.email=t@example.test "$@"
}
in_repo add compose.yaml docker scripts >/dev/null
in_repo commit -q -m first
in_repo remote add origin "$tmp/origin.git"
in_repo push -q origin main

# 偽の道具。ssh・docker は呼ばれたら calls に名前を書く。gh の答えは FAKE_DEPLOY_BUSY・FAKE_CI_OK で決める
mkdir -p "$tmp/bin"
for tool in ssh docker; do
    printf '#!/usr/bin/env bash\necho %s >>"%s/calls"\nexit 1\n' "$tool" "$tmp" >"$tmp/bin/$tool"
done
cat >"$tmp/bin/curl" <<'FAKE'
#!/usr/bin/env bash
echo '{"status":"ok","revision":"000000000000"}'
FAKE
cat >"$tmp/bin/gh" <<'FAKE'
#!/usr/bin/env bash
case "$*" in
    *deploy.yml*) echo "${FAKE_DEPLOY_BUSY:-0}" ;;
    *ci.yml*) echo "${FAKE_CI_OK:-0}" ;;
    *) exit 1 ;;
esac
FAKE
chmod +x "$tmp/bin/"*

# run <名前> <出力に入るはずの字>: local.sh が非 0 で止まり、字が出て、ssh・docker を呼んでいないこと
run() {
    local out rc=0
    rm -f "$tmp/calls"
    out="$(cd "$repo" && PATH="$tmp/bin:$PATH" SSH_AUTH_SOCK="" scripts/deploy/local.sh 2>&1)" || rc=$?
    if [ "$rc" -ne 0 ] && grep -qF "$2" <<<"$out" && [ ! -e "$tmp/calls" ]; then
        echo "ok   $1"
    else
        echo "FAIL $1（終了コード $rc・呼んだ道具: $(tr '\n' ' ' <"$tmp/calls" 2>/dev/null)）"
        printf '%s\n' "$out" | sed 's/^/     /'
        fail=1
    fi
}

FAKE_CI_OK=0 run "CI が通っていなければ止まる" "CI がまだ通っていません"

FAKE_CI_OK=1 FAKE_DEPLOY_BUSY=1 run "Actions の Deploy が動いていれば止まる" "Actions の Deploy が動いています"

echo "# 書きかけ" >>"$repo/scripts/deploy/deploy.sh"
FAKE_CI_OK=1 run "スクリプトに未コミットの変更があれば止まる" "origin/main と違います"
cp "$root/scripts/deploy/deploy.sh" "$repo/scripts/deploy/deploy.sh"

echo "x" >"$repo/scripts/deploy/extra.sh"
FAKE_CI_OK=1 run "スクリプトのフォルダに足したファイルがあれば止まる" "origin/main と違います"

[ "$fail" -eq 0 ] && echo "全部通りました。"
exit "$fail"
