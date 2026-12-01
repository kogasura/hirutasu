#!/bin/sh
# Blade・JS・CSS の書き方をそろえる（ユーザーの決定 2026-12-01）。
# Blade は blade-formatter、JS と CSS は Prettier。版は tools/format/package.json と package-lock.json で固定する。
# 手元の Docker の入れ物（compose.yaml の format・profiles: tools）の中だけで動かす。
# 本番とデプロイの成果物には入らない（scripts/deploy/build.sh が tools/ を外す）。CI でも回さない（手元だけ）。
#
# 使い方（リポジトリの根で）:
#   docker compose run --rm format           全部を整える（ファイルを書き換える）
#   docker compose run --rm format --check   そろっているかだけを見る（そろっていなければ 1 で終わる）
#
# 対象と外す物:
#   - resources/views の *.blade.php。次は外す:
#     - resources/views/mail/（text のメールで、HTML でない。字下げや改行がそのままメールの本文になる）
#     - resources/views/g/order.blade.php・g/partials/notice.blade.php・g/partials/receipt.blade.php
#       （注文者の完了画面・承諾の通知・領収書。Feature テスト〔Guest/OrderStatusTest・OrderReceiptTest・
#       OrderCancelTest・Ops/OrderReceiptTest〕が HTML の字そのまま〔<dt>…</dt><dd>…</dd> など〕で比べる。
#       整形の道具は dt・dd・tr・td を 1 つずつの行に分け、間に空白を入れるので当たらなくなる）
#     ほかのファイルで同じ形の所は、その所を {{-- blade-formatter-disable --}}〜{{-- blade-formatter-enable --}} で囲む。
#   - public/js の *.js。public/js/vendor/（Alpine の本体・外の物）は外す。
#   - public/css の *.css。fonts.css（@fontsource から作った物・1 行に 1 つの @font-face）は外す。
#   - docs/handover/ref/ の見本は見ない（上の 3 つのフォルダの外）。

set -eu

usage() {
    echo "使い方: docker compose run --rm format [--check]" >&2
    exit 2
}

mode='write'
case "${1:-}" in
    '') ;;
    --check) mode='check' ;;
    *) usage ;;
esac
[ "$#" -le 1 ] || usage

root="$(cd "$(dirname "$0")/../.." && pwd)"
tools="$root/tools/format"

# 道具を入れる（node_modules は .gitignore で外す）。lock が変わったときだけ入れ直す。
# --ignore-scripts: 入れるときに包みのスクリプトを走らせない（整形の道具には要らない）
if ! cmp -s "$tools/package-lock.json" "$tools/node_modules/.hirutasu-lock" 2>/dev/null; then
    (cd "$tools" && npm ci --no-audit --no-fund --ignore-scripts --loglevel=error)
    cp "$tools/package-lock.json" "$tools/node_modules/.hirutasu-lock"
fi

cd "$root"
blade_files="$(find resources/views -type f -name '*.blade.php' -not -path 'resources/views/mail/*' \
    -not -path 'resources/views/g/order.blade.php' -not -path 'resources/views/g/partials/notice.blade.php' \
    -not -path 'resources/views/g/partials/receipt.blade.php' | sort)"
asset_files="$(find public/js public/css -type f \( -name '*.js' -o -name '*.css' \) \
    -not -path 'public/js/vendor/*' -not -path 'public/css/fonts.css' | sort)"

# blade-formatter の設定（既定から変える物と、変えない物の理由）:
#   --extra-liners ""             head・body の前に空の行を足さない（今の書き方）
#   --wrap-line-length 1000       長い行を折らない（今の書き方は 1 つの要素を 1 行に書く）。折ると、タグの中や
#                                 字の間に改行が入り、Feature テストの assertSee（HTML の字そのまま）が当たらなくなる。
#                                 この幅は @php の中の PHP にも効き、何行かに分けた配列や三項を 1 行に詰める。
#                                 読みにくくなる @php は、その塊を blade-formatter-disable〜enable で囲む
#   --wrap-attributes preserve    属性の並べ方（1 行か、1 つずつの行か）は書いたままにする（同じ理由）
#   --php-version 8.4             @php の中を読む版。この版の blade-formatter が知る一番新しい版（PHP 8.5 の新しい書き方は Blade に書かない）
#   字下げ 4・属性の並べ替えなし・Tailwind の並べ替えなしは既定のまま（.editorconfig と同じ）。
#   Alpine の属性（x-data・x-on:・x-bind:・:attr・@click）は値を書き換えない（x- で始まる部品の属性も component-prefix の既定で守る）。
#   @php の中の PHP は blade-formatter（prettier の PHP）の形になる（. の前後の空白・! の後の空白など、Pint の laravel の形と少し違う）。
# 字の間の空白が見た目を変える所（インラインの要素の並び）は、その行に
# {{-- blade-formatter-disable-next-line --}} を付けて外す（Blade の注釈なので HTML には出ない）。
set -- --extra-liners "" --wrap-line-length 1000 --wrap-attributes preserve --php-version 8.4
status=0
if [ "$mode" = check ]; then
    # shellcheck disable=SC2086 # ファイルの名前に空白は無い（上の find の結果を分けて渡す）
    "$tools/node_modules/.bin/blade-formatter" --check-formatted "$@" $blade_files || status=1
    # shellcheck disable=SC2086
    "$tools/node_modules/.bin/prettier" --config "$tools/prettier.config.mjs" --check $asset_files || status=1
else
    # shellcheck disable=SC2086
    "$tools/node_modules/.bin/blade-formatter" --write "$@" $blade_files || status=1
    # shellcheck disable=SC2086
    "$tools/node_modules/.bin/prettier" --config "$tools/prettier.config.mjs" --write --log-level warn $asset_files || status=1
fi
exit "$status"
