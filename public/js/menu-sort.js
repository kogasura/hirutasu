/*
 * メニューの一覧（K-5）の並べ替え（menuSort）。Alpine.data() の登録だけを置く（設計書 §13-3）。
 * 全部の画面で、Alpine の本体より先に読む（alpine:init の登録が先に要る・resources/views/layouts/app.blade.php）。
 */
document.addEventListener('alpine:init', () => {
    /*
     * メニューの一覧（K-5）の並べ替え（ユーザーの決定 2026-12-06）。x-data="menuSort" は一覧（x-ref="list"）と隠した form（x-ref="orderForm"）を囲む。
     * 指: 取っ手（.menu-grip）を押して上下に動かすと、指が隣の品目の真ん中を越えたところで入れ替わる。
     *   取っ手だけ touch-action: none（ほかの所ではページがふつうに縦に動く）。
     *   入れ替えと、画面の上下の端でのページ送りは、押した所から SORT_START_PX 以上動いた後だけ始める
     *   （端の近くの取っ手に指を置いただけで、ページが送られて順が変わらないように）。
     *   入れ替えは、持ち上げた品目でなく隣の品目を動かして行う（持ち上げた品目を DOM から外すと、指の捕まえ（pointer capture）が外れる）。
     *   離したときに順が変わっていたら送る。動かした後に来る click は止める（ページ送りの後に、指の下のリンクを押させない）。
     *   止めるのは同じ押しの click だけ（指では後から click が来ないので、次の押し始め（pointerdown）で止めるのをやめる）。
     *   ブラウザが指を取り上げた（pointercancel）ときは持ち上げる前の順に戻す。それがまだ保存していない順（キーボードで動かした順）なら、
     *   取っ手を離れたときと同じく黙って捨てずに送る。
     * キーボード: 取っ手で ↑↓ を押すと 1 つ動かし、Enter で送る。↑↓ のたびには送らない
     *   （送ると画面を読み直してフォーカスが上の知らせへ移り、続けて動かせないため）。動かすたびに今の位置を読み上げる。
     * 保存していない順があるまま取っ手を離れた（blur）とき・取っ手の外を押したときは、その操作を止めて並び順だけを送る
     *   （見えている順を黙って捨てない。フォーカスを移さないブラウザでも、押した所で気づけるように click も見る）。
     * 送っている間は、ページの submit と、form の中の click（↑↓・出す／休みなど）を止める（ほかの操作の送りに、並び順の送りを上書きさせない）。
     *   ただのリンク（下のナビ・直す・弁当を足す）は、送り始めて SORT_LINK_HOLD_MS 経った後だけ通す（並び順の POST はもう出ているので、離れても順は保存される）。
     *   すぐ後のリンクは止める（取っ手の blur で送り始めた同じ押しの click が、まだ出ていない並び順の送りを取り消すため）。
     *   送りが画面の移動に至らない（読み込みを止めた・返事が来ない）ときのために、SORT_SEND_RESET_MS で送っている形を戻す
     *   （順は保存していないままなので、次の操作でまた送られる）。
     * ↑↓ のボタン（品目ごとの小さな form・JS が無くても動く）の送りはここでは扱わない。保存していない順があるときに押されたら、上の決まりで並び順を送る。
     * 送るときは、form の ids[] を一覧の順に並べ直してから送る（POST → 一覧へ戻す・fetch は使わない）。
     * JS が無いときは取っ手は何もしない（form も送らない）。
     */
    // 入れ替えを始める、押した所からの動き（px）
    const SORT_START_PX = 8;
    // 指がこの幅（px）の画面の上下の端にある間、1 フレームあたり SORT_SCROLL_PX（px）ページを送る
    const SORT_EDGE_PX = 64;
    const SORT_SCROLL_PX = 12;
    // 動かした後の click を止める間（ms）。指を離した後の click は、この間に来る
    const SORT_CLICK_GUARD_MS = 500;
    // 送っても画面が移らないとき、送っている形を戻すまでの間（ms）
    const SORT_SEND_RESET_MS = 10000;
    // 送り始めてから、ただのリンクを通すまでの間（ms）。同じ押しで blur と click が続けて来ても、並び順の送りを取り消させない
    const SORT_LINK_HOLD_MS = 1000;
    const middleOf = (element) => {
        const rect = element.getBoundingClientRect();
        return rect.top + rect.height / 2;
    };

    Alpine.data('menuSort', () => ({
        // 持ち上げている品目（li）と、その指。moving は押した所から動き始めた後
        lifted: null,
        pointerId: null,
        startY: 0,
        lastY: 0,
        moving: false,
        // 持ち上げる前の順（指を取り上げられたときに戻す）と、保存してある順（id を , でつないだ字）
        grabbed: '',
        saved: '',
        frame: null,
        sending: false,
        sentAt: 0,
        sendTimer: null,
        // この時刻（performance.now()）までの click を 1 つ止める（動かした後の click）
        swallowUntil: 0,
        announce: '',
        onPageShow: null,
        onGuard: null,
        onPress: null,

        init() {
            this.saved = this.orderKey();
            // 戻るで戻ったとき（bfcache）は、見えている順を保存した物とみなし、また動かせる形に戻す
            this.onPageShow = (event) => {
                if (event.persisted) {
                    window.clearTimeout(this.sendTimer);
                    this.sending = false;
                    this.saved = this.orderKey();
                }
            };
            this.onGuard = (event) => this.guard(event);
            // 新しい押し始めでは、前のドラッグの後の click を止めるのをやめる
            this.onPress = () => {
                this.swallowUntil = 0;
            };
            window.addEventListener('pageshow', this.onPageShow);
            document.addEventListener('click', this.onGuard, true);
            document.addEventListener('submit', this.onGuard, true);
            document.addEventListener('pointerdown', this.onPress, true);
        },

        destroy() {
            window.cancelAnimationFrame(this.frame);
            window.clearTimeout(this.sendTimer);
            window.removeEventListener('pageshow', this.onPageShow);
            document.removeEventListener('click', this.onGuard, true);
            document.removeEventListener('submit', this.onGuard, true);
            document.removeEventListener('pointerdown', this.onPress, true);
        },

        rows() {
            return Array.from(this.$refs.list.children);
        },

        orderKey() {
            return this.rows()
                .map((row) => row.dataset.id)
                .join(',');
        },

        get unsaved() {
            return this.orderKey() !== this.saved;
        },

        // ページの click と submit を捕まえる（document の capture）。止めるのは 3 つの場合だけ
        guard(event) {
            const stop = () => {
                event.preventDefault();
                event.stopPropagation();
            };
            if (this.sending) {
                // 送っている間: submit と form の中の click は止める。ただのリンクは、送り始めてすぐなら止める
                if (
                    event.type === 'submit' ||
                    event.target.closest?.('form') ||
                    performance.now() < this.sentAt + SORT_LINK_HOLD_MS
                ) {
                    stop();
                }
                return;
            }
            if (event.type !== 'click') {
                return;
            }
            if (performance.now() < this.swallowUntil) {
                this.swallowUntil = 0;
                stop();
                return;
            }
            if (!this.lifted && this.unsaved && !event.target.closest?.('.menu-grip')) {
                stop();
                this.send();
            }
        },

        grab(event) {
            if (this.lifted || this.sending || !event.isPrimary || event.button !== 0) {
                return;
            }
            const row = event.currentTarget.closest('li');
            if (!row) {
                return;
            }
            event.currentTarget.setPointerCapture(event.pointerId);
            this.lifted = row;
            this.pointerId = event.pointerId;
            this.startY = event.clientY;
            this.lastY = event.clientY;
            this.moving = false;
            this.grabbed = this.orderKey();
            row.classList.add('menu-item--lifted');
            this.$refs.list.classList.add('menu-sorting');
        },

        drag(event) {
            if (!this.lifted || event.pointerId !== this.pointerId) {
                return;
            }
            this.lastY = event.clientY;
            if (!this.moving) {
                if (Math.abs(this.lastY - this.startY) < SORT_START_PX) {
                    return;
                }
                this.moving = true;
                this.scrollAtEdge();
            }
            this.follow();
        },

        drop(event) {
            if (!this.lifted || event.pointerId !== this.pointerId) {
                return;
            }
            if (this.moving) {
                this.swallowUntil = performance.now() + SORT_CLICK_GUARD_MS;
            }
            this.release();
            if (this.unsaved) {
                this.send();
            }
        },

        cancel(event) {
            if (!this.lifted || event.pointerId !== this.pointerId) {
                return;
            }
            // 並べ直してから離す（並べ直しでフォーカスのある品目を動かすと blur が来る。持ち上げている間は leave が送らないので、途中の順を送らせない）
            this.arrange(this.grabbed);
            this.release();
            if (this.unsaved) {
                this.send();
            }
        },

        // 指の高さに合わせて、越えた隣の品目を持ち上げた品目の反対側へ移す
        follow() {
            const row = this.lifted;
            let previous = row.previousElementSibling;
            while (previous && this.lastY < middleOf(previous)) {
                row.after(previous);
                previous = row.previousElementSibling;
            }
            let next = row.nextElementSibling;
            while (next && this.lastY > middleOf(next)) {
                row.before(next);
                next = row.nextElementSibling;
            }
        },

        // 指が画面の上下の端にある間、ページを少しずつ動かす（取っ手の上ではページを指で動かせないため）
        scrollAtEdge() {
            if (!this.lifted || !this.moving) {
                return;
            }
            let step = 0;
            if (this.lastY < SORT_EDGE_PX) {
                step = -SORT_SCROLL_PX;
            } else if (this.lastY > window.innerHeight - SORT_EDGE_PX) {
                step = SORT_SCROLL_PX;
            }
            if (step !== 0) {
                window.scrollBy(0, step);
                this.follow();
            }
            this.frame = window.requestAnimationFrame(() => this.scrollAtEdge());
        },

        release() {
            window.cancelAnimationFrame(this.frame);
            this.frame = null;
            this.lifted.classList.remove('menu-item--lifted');
            this.$refs.list.classList.remove('menu-sorting');
            this.lifted = null;
            this.pointerId = null;
            this.moving = false;
        },

        // 一覧を key（id を , でつないだ字）の順に並べ直す
        arrange(key) {
            const rows = new Map(this.rows().map((row) => [row.dataset.id, row]));
            for (const id of key.split(',')) {
                const row = rows.get(id);
                if (row) {
                    this.$refs.list.append(row);
                }
            }
        },

        nudge(event) {
            if (this.lifted || this.sending) {
                return;
            }
            const row = event.currentTarget.closest('li');
            if (!row) {
                return;
            }
            if (event.key === 'Enter') {
                if (this.unsaved) {
                    event.preventDefault();
                    this.send();
                }
                return;
            }
            if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') {
                return;
            }
            // 矢印でページを動かさない
            event.preventDefault();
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

        leave() {
            if (!this.lifted && !this.sending && this.unsaved) {
                this.send();
            }
        },

        send() {
            if (this.sending) {
                return;
            }
            this.sending = true;
            this.sentAt = performance.now();
            this.sendTimer = window.setTimeout(() => {
                this.sending = false;
            }, SORT_SEND_RESET_MS);
            const form = this.$refs.orderForm;
            for (const row of this.rows()) {
                const input = form.querySelector(`input[name="ids[]"][value="${row.dataset.id}"]`);
                if (input) {
                    form.append(input);
                }
            }
            form.submit();
        },
    }));
});
