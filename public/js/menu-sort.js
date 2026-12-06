/*
 * メニューの一覧（K-5）の並べ替え（menuSort）。Alpine.data() の登録だけを置く（設計書 §13-3）。
 * 全部の画面で、Alpine の本体より先に読む（alpine:init の登録が先に要る・resources/views/layouts/app.blade.php）。
 * 動かすのは SortableJS（public/js/vendor/・メニューの一覧でだけ読む・D-59）。
 */
document.addEventListener('alpine:init', () => {
    /*
     * メニューの一覧（K-5）の並べ替え（ユーザーの決定 2026-12-06・D-59）。
     * x-data="menuSort" は一覧（x-ref="list"）を囲み、data-url（送り先）と data-token（CSRF の token）を持つ。
     * 指とマウス: 取っ手（.menu-grip）を持って上下に動かすと、品目が浮いて、ほかの品目がよける（SortableJS）。
     *   取っ手だけ touch-action: none（ほかの所ではページがふつうに縦に動く）。画面の端でのページ送りも SortableJS に任せる。
     * キーボード: 取っ手で ↑↓ を押すと 1 つ動かし、今の位置を読み上げる。Enter か取っ手を離れたときに送る。
     *   入れ替えは、フォーカスのある品目でなく隣の品目を動かして行う（フォーカスのある品目を DOM から外すと、フォーカスが外れる）。
     * 送る: 順が変わっていたら、fetch で全部の id を新しい順に送る（画面は読み直さない・知らせは出さない）。
     *   送っている間にまた動かしたら、返事の後に、その時の順を送る（最後の順が勝つ）。
     *   keepalive で送るので、送った直後にリンクで画面を移っても送りは止まらない（保存していない順のときに click を止める見張りは要らない）。
     * 保存できなかった（ネットの断・419・422・5xx など 204 でない）ときは、最後に保存できた順に戻し、一覧の上に知らせを出す。
     *   知らせは 2 つ: 419（セッション切れ）と 401（ログイン切れ）は、動かし直しても通らないので「画面を開き直して」の方（expired）。
     *   ほかは「もう一度動かして」の方（failed）。
     *   動かしている途中に返事が来たときは、離した後に戻す。
     * JS が無いときは取っ手は何もしない。
     */
    Alpine.data('menuSort', () => ({
        sortable: null,
        url: '',
        token: '',
        // 最後に保存できた順（id を , でつないだ字）
        saved: '',
        sending: false,
        dragging: false,
        // 動かしている途中に保存できなかった（離した後に戻す）
        stale: false,
        // 戻している途中（並べ直しで来る blur に送らせない）
        restoring: false,
        // 出している知らせ（failed: もう一度動かして／expired: 画面を開き直して）。出すのはどちらか 1 つ
        failed: false,
        expired: false,
        announce: '',

        init() {
            this.url = this.$el.dataset.url;
            this.token = this.$el.dataset.token;
            this.saved = this.orderKey();
            this.sortable = Sortable.create(this.$refs.list, {
                handle: '.menu-grip',
                animation: 150,
                // マウスでも指と同じく、浮いた品目（dragClass）を JS で動かす（ブラウザの半透明の絵にしない）
                forceFallback: true,
                ghostClass: 'menu-item--ghost',
                chosenClass: 'menu-item--chosen',
                dragClass: 'menu-item--drag',
                onStart: () => {
                    this.dragging = true;
                },
                onEnd: () => {
                    this.dragging = false;
                    if (this.stale) {
                        this.stale = false;
                        this.restore();
                        return;
                    }
                    this.save();
                },
            });
        },

        destroy() {
            this.sortable?.destroy();
        },

        rows() {
            return Array.from(this.$refs.list.children);
        },

        orderKey() {
            return this.rows()
                .map((row) => row.dataset.id)
                .join(',');
        },

        nudge(event) {
            if (this.dragging) {
                return;
            }
            if (event.key === 'Enter') {
                event.preventDefault();
                this.save();
                return;
            }
            if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') {
                return;
            }
            // 矢印でページを動かさない
            event.preventDefault();
            const row = event.currentTarget.closest('li');
            const neighbor = event.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling;
            if (!neighbor) {
                return;
            }
            if (event.key === 'ArrowUp') {
                row.after(neighbor);
            } else {
                row.before(neighbor);
            }
            const name = row.querySelector('.name')?.textContent.trim() ?? '';
            this.announce = `${name}、${this.rows().indexOf(row) + 1} 番目`;
        },

        // 今の順が保存した順と違えば送る。送っている間は、返事の後にもう一度ここへ来る
        save() {
            if (this.sending || this.dragging || this.restoring) {
                return;
            }
            const order = this.orderKey();
            if (order !== this.saved) {
                this.send(order);
            }
        },

        async send(order) {
            this.sending = true;
            let status = 0;
            try {
                const response = await fetch(this.url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': this.token,
                    },
                    body: JSON.stringify({ ids: order.split(',') }),
                    keepalive: true,
                });
                status = response.status;
            } catch {
                // ネットの断は status 0 のまま（もう一度動かして）
            }
            this.sending = false;
            if (status === 204) {
                this.saved = order;
                this.failed = false;
                this.expired = false;
                this.save();
                return;
            }
            this.fail(status === 419 || status === 401);
        },

        fail(expired) {
            // 続けて保存できなかったときも、知らせを入れ直して読み上げさせる
            this.failed = false;
            this.expired = false;
            this.$nextTick(() => {
                this.failed = !expired;
                this.expired = expired;
            });
            if (this.dragging) {
                this.stale = true;
                return;
            }
            this.restore();
        },

        // 最後に保存できた順に戻す
        restore() {
            this.restoring = true;
            this.sortable.sort(this.saved.split(','), true);
            this.restoring = false;
        },
    }));
});
