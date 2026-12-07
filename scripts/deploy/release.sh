#!/usr/bin/env bash
# deploy.sh が読み込む部品: 一時フォルダへの送りと確かめ・上書きの rsync。単独では流さない。
# deploy.sh で決めた値・定数・関数（remote・remote_in・retry_dropped・ssh_dropped）を使い、overwriting を書き換える。

# deploy.sh で決める値。無ければ（名前の打ち間違いも）ここで止める
: "${release:?}" "${release_show:?}" "${release_diag:?}" "${revision:?}" "${app:?}" "${cd_app:?}" "${cd_release:?}"
: "${CD_FAILED_RC:?}" "${SSH_DROPPED_RC:?}" "${SSH_DROP_RETRIES:?}" "${APP_DIR_RECONNECTS:?}"

# 一時フォルダが新しい SSH から見えない・中身が版でないときの終了コード（送り直すかを、SSH の失敗と見分けるため）
readonly RELEASE_BAD_RC=87
# rsync が 23・24 で落ち、一時フォルダかアプリのフォルダが見えないときの終了コード（入れなかった 86 と見分け、流したと分かるため）
readonly RSYNC_LOST_RC=88
# 一時フォルダが新しい SSH から見えない・中身が版でないときに送り直す回数と間の秒（30 秒 × 3 回）。
# 2026-12-07 は送りが通ったのに、後の SSH から一時フォルダが見えなかった（送った SSH が別のホームを見ていた見込み・未確認）
readonly RELEASE_RETRIES=3
readonly RELEASE_RETRY_WAIT=30

# 送り終わりの印。tar が通った後に、同じ SSH で一時フォルダの中に版を書く（途中で切られた写しかけと見分けるため）。上書きでは写さない
release_done=".uploaded"
# 一時フォルダの中で、中身がそろっているか（送り終わりの印と REVISION が版で、composer.json がある）を見るコマンド
release_ok="[ \"\$(cat '$release_done' 2>/dev/null)\" = '$revision' ] && [ \"\$(cat REVISION 2>/dev/null)\" = '$revision' ] && test -f composer.json"
# 新しい SSH で一時フォルダに入り、中身がそろっているかを見るコマンド。見えない・そろっていなければ様子を出して RELEASE_BAD_RC
release_check="cd $release 2>/dev/null && $release_ok || { $release_diag exit $RELEASE_BAD_RC; }"

# 成果物を一時フォルダに送り、新しい SSH で確かめる。見えない・合わなければ RELEASE_RETRY_WAIT 秒あけて RELEASE_RETRIES 回まで送り直す。
# 送りが落ちた・確かめの SSH が通らない・送り直しを使い切ったときは、その終了コードを返す（呼ぶ側で止める）
upload_release() {
    local rc tries=0
    while :; do
        # 切られたら、一時フォルダを消して作り直し、成果物を頭から送り直す。送り終わりの印は tar が通ったときだけ書く
        retry_dropped remote_in "rm -rf $release && mkdir -p $release && tar -xzf - -C $release && test -f $release/REVISION && printf '%s\\n' '$revision' >$release/$release_done" || return $?
        rc=0
        retry_dropped remote "$release_check" || rc=$?
        if [ "$rc" -ne "$RELEASE_BAD_RC" ] || [ "$tries" -ge "$RELEASE_RETRIES" ]; then
            return "$rc"
        fi
        tries=$((tries + 1))
        echo "?? 一時フォルダ $release_show が新しい SSH から見えないか、中身が版 $revision ではありません。${RELEASE_RETRY_WAIT} 秒あけて送り直します（$tries / $RELEASE_RETRIES 回目）。" >&2
        sleep "$RELEASE_RETRY_WAIT"
    done
}

# 上書きの直前に、一時フォルダを新しい SSH で見直す。見えない・合わなければ送り直す（upload_release）
ensure_release() {
    local rc=0
    retry_dropped remote "$release_check" || rc=$?
    [ "$rc" -eq "$RELEASE_BAD_RC" ] || return "$rc"
    echo "?? 上書きの前に見直すと、一時フォルダ $release_show が見えないか、中身が版 $revision ではありません。送り直します。" >&2
    upload_release
}

# 一時フォルダとアプリのフォルダに入ってから rsync する。入れなければ artisan と同じく入り直し・つなぎ直す
# （2026-12-07 は送りの後に一時フォルダが見えなくなり、rsync が change_dir で 23 を返して 503 のまま止まった）。
# 一時フォルダに入ったら、rsync の前に同じ SSH で中身がそろっているか（release_ok）を見る。SSH ごとに見えるホームが違うことがあり、
# 確かめた SSH と別の SSH が写しかけを見て --delete で本番のファイルを消さないため。そろっていなければ CD_FAILED_RC
# （入れなかったときと同じく、rsync を流していないのでつなぎ直す）。
# rsync が 23（一部を写せなかった）か 24（写す途中で元が消えた）で落ちたら、一時フォルダ（REVISION があるか）と
# アプリのフォルダに入れるかを見直し、見えなければ RSYNC_LOST_RC で返してつなぎ直す。見えるのに落ちた 23・24 と、
# ほかの番号（書けない・壊れたなど）は、流し直しても直らない見込みが高いので流し直さずに落とす。
# rsync の終了コードは 35 以下（man rsync）で、CD_FAILED_RC（86）・RSYNC_LOST_RC（88）と重ならない。
# 流し直せば同じ形にそろう（印は書いたまま・一度流したら overwriting も立てたままなので、流し直しても通らなければ up しない）。
# 切られた（255）1 本目がサーバーで残っても、2 本目の --delete が 1 本目の一時ファイルを消すので、1 本目は名前を付け替えられずに終わり、
# 写しは 2 本目の物になる（手元の rsync 3.2.8 で確かめた。ロリポップは 3.1.2（2026-12-07 のログの sender=3.1.2）で、
# 3.1.2 での形と、切られた後にプロセスが残るかは未確認）。
# 入れずにつなぎ直す（86）ときは、1 本目の rsync は走っていないか、終わってから返っているので、重ならない
rsync_line="rsync -a --delete --exclude=/$release_done --exclude=/.env --filter='protect /.env' --exclude=/storage/ --filter='protect /storage/' $release/ '$app/'"
# 23・24 の後の見直し: 一時フォルダに入れて REVISION があり、アプリのフォルダにも入れるか。どれかが落ちたら RSYNC_LOST_RC
rsync_recheck="cd $release && test -f REVISION && cd '$app' || { echo \"?? rsync が終了コード \$rc で落ち、一時フォルダかアプリのフォルダが見えません。\" >&2; exit $RSYNC_LOST_RC; }"
release_incomplete="echo \"?? 一時フォルダ $release_show の中身がそろっていません（送り終わりの印・REVISION・composer.json）。\" >&2; exit $CD_FAILED_RC"
overwrite_line="$cd_release && { $release_ok || { $release_incomplete; }; } && $cd_app && { $rsync_line || { rc=\$?; if [ \"\$rc\" -eq 23 ] || [ \"\$rc\" -eq 24 ]; then $rsync_recheck; fi; exit \"\$rc\"; }; }"

# 上書きの rsync を流す。remote_in_app と同じく、入れない・一時フォルダの中身がそろっていなければ（86）APP_DIR_RECONNECTS 回まで
# つなぎ直し、切られたら（255）SSH_DROP_RETRIES 回まで流し直す。RSYNC_LOST_RC も 86 と同じ回数でつなぎ直す。
# overwriting は、SSH を流している間と、1 本でも 86 のほかで返った後は 1（255 は流したかが分からないので、流したと見る）。
# どの回も 86（rsync の前で落ちて流していない）なら 0 に戻す（落ちたら on_exit が up して印を消す）
overwrite() {
    local rc round=0 drops=0 ran=0
    while :; do
        rc=0
        # shellcheck disable=SC2034 # overwriting は deploy.sh の on_exit が読む
        overwriting=1
        remote "$overwrite_line" || rc=$?
        [ "$rc" -eq "$CD_FAILED_RC" ] || ran=1
        # shellcheck disable=SC2034 # 同上
        overwriting="$ran"
        if [ "$rc" -eq "$SSH_DROPPED_RC" ] && [ "$drops" -lt "$SSH_DROP_RETRIES" ]; then
            drops=$((drops + 1))
            ssh_dropped "$drops"
            continue
        fi
        if { [ "$rc" -ne "$CD_FAILED_RC" ] && [ "$rc" -ne "$RSYNC_LOST_RC" ]; } || [ "$round" -ge "$APP_DIR_RECONNECTS" ]; then
            return "$rc"
        fi
        round=$((round + 1))
        echo "?? フォルダに入れないので、SSH をつなぎ直して入り直します（$round / $APP_DIR_RECONNECTS 回目）。" >&2
    done
}
