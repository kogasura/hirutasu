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
     *   浮いた品目は SortableJS が一覧の中に置く写しなので、x-ignore を付けて Alpine に初期化させない。
     * キーボード: 取っ手で ↑↓ を押すと 1 つ動かし、今の位置を読み上げる。Enter か取っ手を離れたときに送る。
     *   入れ替えは、フォーカスのある品目でなく隣の品目を動かして行う（フォーカスのある品目を DOM から外すと、フォーカスが外れる）。
     * 送る: 順が変わっていたら、fetch で全部の id を新しい順に送る（画面は読み直さない・知らせは出さない）。
     *   送っている間にまた動かしたら、返事の後に、その時の順を送る（最後の順が勝つ）。返事は SORT_TIMEOUT_MS まで待つ。
     *   画面を移る（pagehide）ときに保存していない順があれば、送っている途中でも、その順を keepalive で 1 本送る
     *   （送っている間に動かした順と、キーボードで動かして取っ手を離れずに移った順を捨てない。click を止める見張りは置かない）。
     *   戻るで戻った（bfcache）ときは、見えている順とサーバーの順が食い違うことがあるので、読み直す。
     * 保存できなかった（ネットの断・時間切れ・419・422・5xx など 204 でない）ときは、最後に保存できた順に戻し、一覧の上に知らせを出す。
     *   知らせは 2 つ: 419（セッション切れ）と 401（ログイン切れ）は、動かし直しても通らないので「画面を開き直して」の方（expired）。
     *   ほかは「もう一度動かして」の方（failed）。知らせは一覧の上で sticky にし、下の方を見ていても見える。
     *   知らせを入れて一覧が下へずれたら、そのぶんページを送り、見ていた品目の位置を保つ（iOS の Safari は自分では保たない）。
     *   動かしている途中に返事が来たときは、離した後に戻す。戻した後は、フォーカスを元の取っ手に置き直す。
     * JS か SortableJS が無いときは取っ手は何もしない。
     */
    // 返事を待つ長さ（ms）。過ぎたら保存できなかったとみなす
    const SORT_TIMEOUT_MS = 15000;
    const timeoutSignal = () => {
        if (typeof AbortSignal.timeout === 'function') {
            return AbortSignal.timeout(SORT_TIMEOUT_MS);
        }
        const controller = new AbortController();
        window.setTimeout(() => controller.abort(), SORT_TIMEOUT_MS);
        return controller.signal;
    };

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
        // 戻している途中（並べ直しとフォーカスの置き直しで来る blur に送らせない）
        restoring: false,
        // 出している知らせ（failed: もう一度動かして／expired: 画面を開き直して）。出すのはどちらか 1 つ
        failed: false,
        expired: false,
        announce: '',
        // 知らせを入れる前の一覧の上の端（画面の上からの位置）。知らせを入れたときに keepPlace が見る
        placeBefore: 0,
        onPageHide: null,
        onPageShow: null,

        init() {
            if (typeof Sortable === 'undefined') {
                return;
            }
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
                    // 浮いた品目（写し）は、一覧に足したのと同じ流れの中でここが呼ばれる。Alpine が足した物を見る前に外す
                    Sortable.ghost?.setAttribute('x-ignore', '');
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
            this.onPageHide = () => {
                // 持っている途中は、浮いた写しが一覧に入っていて順が読めない
                if (this.dragging) {
                    return;
                }
                const order = this.orderKey();
                if (order !== this.saved) {
                    this.request(order).catch(() => {});
                }
            };
            this.onPageShow = (event) => {
                if (event.persisted) {
                    window.location.reload();
                }
            };
            window.addEventListener('pagehide', this.onPageHide);
            window.addEventListener('pageshow', this.onPageShow);
        },

        destroy() {
            this.sortable?.destroy();
            window.removeEventListener('pagehide', this.onPageHide);
            window.removeEventListener('pageshow', this.onPageShow);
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
            if (this.dragging || !this.sortable) {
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
            if (!this.sortable || this.sending || this.dragging || this.restoring) {
                return;
            }
            const order = this.orderKey();
            if (order !== this.saved) {
                this.send(order);
            }
        },

        // order（id を , でつないだ字）を送る。keepalive なので、画面を移っても送りは止まらない
        request(order) {
            return fetch(this.url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': this.token,
                },
                body: JSON.stringify({ ids: order.split(',') }),
                keepalive: true,
                signal: timeoutSignal(),
            });
        },

        async send(order) {
            this.sending = true;
            let status = 0;
            try {
                status = (await this.request(order)).status;
            } catch {
                // ネットの断と時間切れは status 0 のまま（もう一度動かして）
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
            // 知らせを入れる前の一覧の位置（入れて下へずれたぶん、ページを送って戻す）
            this.placeBefore = this.$refs.list.getBoundingClientRect().top;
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

        // 知らせを入れた直後（知らせの x-init・描く前）に呼ぶ。一覧の上の端が画面の上より上にあった（下の方を見ていた）ときだけ、
        // 知らせでずれたぶんページを送る。スクロールの位置を自分で保つブラウザ（Chrome など）では、ずれが 0 なので何もしない
        keepPlace() {
            const shift = this.$refs.list.getBoundingClientRect().top - this.placeBefore;
            if (this.placeBefore < 0 && shift !== 0) {
                window.scrollBy(0, shift);
            }
        },

        // 最後に保存できた順に戻し、フォーカスを元の所に置き直す
        restore() {
            const focused = document.activeElement;
            this.restoring = true;
            try {
                this.sortable.sort(this.saved.split(','), true);
                if (
                    focused instanceof HTMLElement &&
                    focused !== document.activeElement &&
                    // blur から来たときの $el は取っ手なので、一覧で見る
                    this.$refs.list.contains(focused)
                ) {
                    focused.focus({ preventScroll: true });
                }
            } finally {
                this.restoring = false;
            }
        },
    }));
});
