#!/usr/bin/env bash
# デプロイの成果物（tar.gz 1 つ）を作る（設計書 §9-4 の 2）。
#
# 使い方: scripts/deploy/build.sh <コミット> <出力の tar.gz>
#   例:   scripts/deploy/build.sh main /tmp/hirutasu.tar.gz
#
# - git archive でコミットの中身だけを取り出す（作業ツリーの変更やゴミを入れない）。
# - その中で composer install --no-dev を流す。手元でも Actions でも compose.yaml の app の入れ物を使う。
# - 成果物の頭に REVISION（コミットの短い id）を置く。/health がこれを返す。
# - .env・storage/・tests/・.github/・docs/・.claude/ は入れない。
# - 本番で読まない物（手元の入れ物・道具の設定・説明・このスクリプト）も入れない。

set -euo pipefail

usage() {
    echo "使い方: $0 <コミット> <出力の tar.gz>" >&2
    exit 2
}

[ "$#" -eq 2 ] || usage
ref="$1"
out="$2"
if [ -z "$ref" ] || [ -z "$out" ]; then
    usage
fi
# - で始まる値を git のオプションとして読ませない
case "$ref" in -*) usage ;; esac

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

sha="$(git -C "$root" rev-parse --verify --quiet "${ref}^{commit}")" || {
    echo "コミットが見つかりません: $ref" >&2
    exit 1
}
# 長さを固定する（git の既定は履歴の大きさで変わる）
revision="$(git -C "$root" rev-parse --short=12 "$sha")"

out_dir="$(cd "$(dirname "$out")" && pwd)" || {
    echo "出力のフォルダがありません: $(dirname "$out")" >&2
    exit 1
}
out="$out_dir/$(basename "$out")"

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
# mktemp -d は 700 で作る。tar はこの権限を成果物の ./ に記録し、
# サーバーの rsync -a がそれをアプリのフォルダに写すので、755 にしておく
chmod 755 "$stage"

echo "コミット $revision を取り出します。"
git -C "$root" archive --format=tar "$sha" | tar -x -C "$stage"

# 成果物に入れない物。storage/ はサーバーの物を使う（上書きしない）
rm -rf "$stage/.env" "$stage/storage" "$stage/tests" "$stage/.github" "$stage/docs" "$stage/.claude"
# 本番で読まない物。composer.json・composer.lock・cron/ は残す（name の確かめ・cron が読む）
rm -rf "$stage/CLAUDE.md" "$stage/README.md" "$stage/compose.yaml" "$stage/docker" "$stage/scripts" "$stage/tools" \
    "$stage/phpunit.xml" "$stage/phpstan.neon" "$stage/pint.json" "$stage/phpcs.xml" "$stage/composer-dependency-analyser.php" \
    "$stage/.env.example" "$stage/.editorconfig" "$stage/.gitattributes" "$stage/.gitignore" "$stage/.gitleaks.toml"

echo "composer install（--no-dev）を流します。"
cd "$root"
# 入れ物のユーザーを今のユーザーと同じ uid・gid にする（一時フォルダに書けるように・ci.yml と同じ）
docker compose build --build-arg UID="$(id -u)" --build-arg GID="$(id -g)" app
docker compose run --rm --no-deps -T -v "$stage:/build" -w /build app \
    composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress

[ -f "$stage/vendor/autoload.php" ] || {
    echo "vendor/autoload.php ができていません。" >&2
    exit 1
}

printf '%s\n' "$revision" >"$stage/REVISION"

tar -C "$stage" -czf "$out" .
echo "成果物を作りました: $out（REVISION $revision）"
