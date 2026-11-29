#!/bin/sh
# ロリポップの cron に、このファイルのパスを 1 分ごとで登録する（登録は本番の操作で、別に行う）。
# 中身は Laravel のスケジューラ（routes/console.php）。出力は捨てる（Laravel のログに残る）。
# SSH の素の php は 8.2 なので、PHP は絶対パスで呼ぶ。
set -eu

cd "$(dirname -- "$0")/.."

exec /usr/local/php/8.5/bin/php artisan schedule:run >/dev/null 2>&1
