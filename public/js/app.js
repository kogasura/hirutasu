/*
 * 昼タスの画面の動き。Alpine.data() の登録だけを置く（設計書 §13-3）。
 * x-data には名前だけを書く。属性には式を書かず、ここの名前だけを書く（CSP 版の Alpine で動かす）。
 * JS が読めなくても form は普通に送れる。ここで足すのは「二重に送らせない」「2 回押させる」「その場で保存する」「知らせを読み上げさせる」「写真を縮める」
 * 「メニューを並べ替える」「注文の数と合計を数える」「直近の注文を読む」だけ。
 * このファイルは Alpine の本体より先に読む（alpine:init の登録が先に要る）。
 */
document.addEventListener('alpine:init', () => {
    const CONFIRM_MS = 4000;

    /*
     * <x-action-form>: 押した瞬間に「送っています」にする。送っている間の 2 回目は止める。
     * 送っている間は押せない（灰）の形にせず、塗りのまま aria-busy と btn--busy を付ける。
     * 送るボタンの字は form の data-submit-label、送っている間の字は data-busy-label から取る。
     */
    Alpine.data('actionForm', () => ({
        busy: false,
        // <x-toggle-form> の予備の送るボタンを、JS が動くときだけ x-show で隠すための値（常に false）
        fallback: false,
        idleLabel: '',
        busyLabel: '',

        init() {
            this.idleLabel = this.$el.dataset.submitLabel ?? '';
            this.busyLabel = this.$el.dataset.busyLabel ?? '';
            // 戻るで戻ったとき（bfcache）は押せる形に戻す。初めの読み込みの pageshow（persisted が false）では戻さない
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    this.busy = false;
                }
            });
        },

        get submitText() {
            return this.busy ? this.busyLabel : this.idleLabel;
        },

        get busyClass() {
            return this.busy ? 'btn--busy' : '';
        },

        submit(event) {
            if (this.busy) {
                event.preventDefault();
                return;
            }
            this.busy = true;
        },

        // <x-toggle-form>: 切り替えたらその場で送る（submit の事件を通すので、二重の止めも効く）
        autosave(event) {
            const form = event.target.form;
            if (!form) {
                return;
            }
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
                return;
            }
            // requestSubmit の無いブラウザ（iOS 15 など）: 隠した予備の送るボタンを押す（submit の事件も通る）
            form.querySelector('[data-submit-fallback]')?.click();
        },
    }));

    /*
     * <x-action-form> の知らせ: PRG の後のページで読み上げられるように、読み込んだときに知らせへフォーカスを移す。
     */
    Alpine.data('flashNotice', () => ({
        init() {
            this.$el.focus();
        },
    }));

    /*
     * <x-confirm-twice>: 1 回目は送らずに字を替え、枠を太くし（btn--armed）、role="status" で読み上げる。
     * 4 秒のうちにもう一度押したら送る。4 秒で元に戻る（K-11）。
     * 字は data-label と data-confirm から取る。外の <x-action-form> の busy・busyLabel・busyClass を読む。
     */
    Alpine.data('confirmTwice', () => ({
        armed: false,
        timer: null,
        label: '',
        confirmLabel: '',

        init() {
            this.label = this.$el.dataset.label ?? '';
            this.confirmLabel = this.$el.dataset.confirm ?? '';
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    this.disarm();
                }
            });
        },

        get text() {
            if (this.busy) {
                return this.busyLabel;
            }
            return this.armed ? this.confirmLabel : this.label;
        },

        get stateClass() {
            if (this.busy) {
                return this.busyClass;
            }
            return this.armed ? 'btn--armed' : '';
        },

        get announce() {
            return this.armed ? this.confirmLabel : '';
        },

        press(event) {
            if (this.armed) {
                // 2 回目: 止めずに送る
                this.disarm();
                return;
            }
            event.preventDefault();
            this.armed = true;
            this.timer = window.setTimeout(() => {
                this.disarm();
            }, CONFIRM_MS);
        },

        disarm() {
            window.clearTimeout(this.timer);
            this.timer = null;
            this.armed = false;
        },
    }));

    /*
     * 品目の写真（K-7）: 選んだ写真を、canvas で長い辺 1200px の JPEG に縮めて file の入力に入れ直し、そのまま送る。
     * canvas に描くと EXIF は落ちる。向きは createImageBitmap に EXIF の向きを読ませて直す（imageOrientation: from-image）。
     * 1MB を越えたら、質を下げて作り直す（サーバーの JpegReencoder と同じ 0.85 → 0.7 → 0.55）。
     * 縮められないブラウザ・写真は、選んだまま送る（サーバーが作り直すか断る）。
     * 送るのは外の <x-action-form> の submit を通す（二重の止めも効く）。requestSubmit の無いブラウザは予備のボタンを押す。
     */
    const PHOTO_LONG_EDGE = 1200;
    const PHOTO_QUALITIES = [0.85, 0.7, 0.55];
    const PHOTO_MAX_BYTES = 1048576;

    const shrinkPhoto = async (file) => {
        if (typeof createImageBitmap !== 'function' || typeof DataTransfer !== 'function') {
            return null;
        }
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const scale = Math.min(1, PHOTO_LONG_EDGE / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));
        const context = canvas.getContext('2d');
        if (!context) {
            bitmap.close();
            return null;
        }
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();
        let blob = null;
        for (const quality of PHOTO_QUALITIES) {
            blob = await new Promise((resolve) => {
                canvas.toBlob(resolve, 'image/jpeg', quality);
            });
            if (!blob || blob.size <= PHOTO_MAX_BYTES) {
                break;
            }
        }
        return blob ? new File([blob], 'photo.jpg', { type: 'image/jpeg' }) : null;
    };

    Alpine.data('photoPicker', () => ({
        async pick(event) {
            const input = event.target;
            const file = input.files?.[0];
            if (!file || !input.form) {
                return;
            }
            try {
                const shrunk = await shrinkPhoto(file);
                if (shrunk) {
                    const transfer = new DataTransfer();
                    transfer.items.add(shrunk);
                    input.files = transfer.files;
                }
            } catch {
                // 読めない写真（ブラウザが描けない形式など）は、選んだまま送る
            }
            const form = input.form;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
                return;
            }
            form.querySelector('[data-submit-fallback]')?.click();
        },
    }));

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

    /*
     * ==== 注文者の完了画面の読み直し（G-02・M3 の PR-10a・設計書 §13-3） ====
     * 確認中（PENDING）の画面だけが x-data="orderStatus" を持つ。状態の JSON（data-status-url）を GET で読み直す。
     * 間隔は 2 秒から 10 秒へ延ばし、10 回・計 60 秒で止める。PENDING でなくなったら画面を読み直す（PAID なら受取番号が出る）。
     * 読めなかった回（429・通信の切れ・形の違う返事）も 1 回に数えて次の回へ進む。10 回で止めたら「もう一度確かめる」を出す。
     * 1 回の読みは STATUS_FETCH_TIMEOUT_MS で打ち切る（弱い電波で返事が来ないまま止まると、次の回も 60 秒の止めも来ないため）。
     * 打ち切りは AbortController と setTimeout で書く（AbortSignal.timeout を持たない古い端末でも動くように）。
     * 字は data-waiting（確かめている間）と data-exhausted（止めた後）から取る。
     * fetch( はこのファイルのここ 1 か所だけ（設計書 §13-3・tests/Guard/ViewRulesTest.php が数える）。
     */
    const STATUS_POLL_DELAYS_MS = [2000, 2000, 3000, 3000, 5000, 5000, 10000, 10000, 10000, 10000];
    const STATUS_FETCH_TIMEOUT_MS = 8000;

    Alpine.data('orderStatus', () => ({
        exhausted: false,
        timer: null,
        url: '',
        waitingLabel: '',
        exhaustedLabel: '',

        init() {
            this.url = this.$el.dataset.statusUrl;
            this.waitingLabel = this.$el.dataset.waiting;
            this.exhaustedLabel = this.$el.dataset.exhausted;
            this.schedule(0);
        },

        destroy() {
            window.clearTimeout(this.timer);
        },

        get message() {
            return this.exhausted ? this.exhaustedLabel : this.waitingLabel;
        },

        schedule(index) {
            if (index >= STATUS_POLL_DELAYS_MS.length) {
                this.exhausted = true;
                return;
            }
            this.timer = window.setTimeout(() => {
                this.check(index);
            }, STATUS_POLL_DELAYS_MS[index]);
        },

        async check(index) {
            const controller = new AbortController();
            const abortTimer = window.setTimeout(() => controller.abort(), STATUS_FETCH_TIMEOUT_MS);
            try {
                const response = await fetch(this.url, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: controller.signal,
                });
                if (response.ok) {
                    const body = await response.json();
                    const status = body?.data?.status;
                    if (typeof status === 'string' && status !== 'PENDING') {
                        window.location.reload();
                        return;
                    }
                }
            } catch {
                // 読めなかった回（打ち切りを含む）は数えて次へ
            } finally {
                window.clearTimeout(abortTimer);
            }
            this.schedule(index + 1);
        },
    }));

    /* ==== 注文者のメニュー（G-01・M3 の PR-7b・設計書 §13-3） ==== */

    /*
     * 数量・合計・申込みの内容を端末の中で計算する（G-01）。JS が無くても数は打って送れ、送った数はサーバーが確かめる。
     * orderForm: 品目・申込みの内容・承諾の文を囲む枠。数（打った字のまま）と売値を品目の id ごとに持つ。
     * orderItem: 品目の行（data-item-id・data-price）。−／＋ と数の欄。0 のとき −、99 以上のとき ＋ を押せない形にする。
     *   99 を越えた数の − は 99 にする。行の印（1 以上で選んだ形）は、申込みの内容（1〜99 だけを数える）とわざと分けてある。
     *   99 を越えた行の見せ方は、数の誤りの知らせ（見本 m5）と一緒に M3 の計画 PR-8 で決める。
     * orderLine: 申込みの内容の 1 行（data-item-id）。1〜99 の数の品目だけを出す。
     * 「決済へ」は form（id=g-order・x-action-form の actionForm）が送る。JS が無くても送れる（M3 の計画 PR-8）。
     */
    const ORDER_QTY_MAX = 99;
    const yen = (amount) => amount.toLocaleString('ja-JP');
    // 打った字を整数にする（数字だけでなければ 0。桁の数は問わない）
    const typedCount = (text) => (/^\d+$/.test(String(text ?? '')) ? Number(text) : 0);

    Alpine.data('orderForm', () => ({
        counts: {},
        prices: {},

        // 申込みの内容に数える数（1〜99 でなければ 0）
        countOf(itemId) {
            const count = typedCount(this.counts[itemId]);
            return count <= ORDER_QTY_MAX ? count : 0;
        },

        get anyChosen() {
            return Object.keys(this.counts).some((itemId) => this.countOf(itemId) > 0);
        },

        get totalText() {
            const total = Object.keys(this.counts).reduce(
                (sum, itemId) => sum + this.countOf(itemId) * (this.prices[itemId] ?? 0),
                0,
            );
            return yen(total);
        },
    }));

    Alpine.data('orderItem', () => ({
        itemId: '',

        init() {
            this.itemId = this.$el.dataset.itemId ?? '';
            this.counts[this.itemId] = this.$el.querySelector('input')?.value ?? '0';
            this.prices[this.itemId] = Number(this.$el.dataset.price ?? 0);
        },

        get countText() {
            return this.counts[this.itemId] ?? '0';
        },

        get rowClass() {
            return typedCount(this.counts[this.itemId]) > 0 ? 'g-item--on' : '';
        },

        get minusOff() {
            return typedCount(this.counts[this.itemId]) <= 0;
        },

        get plusOff() {
            return typedCount(this.counts[this.itemId]) >= ORDER_QTY_MAX;
        },

        typed(event) {
            this.counts[this.itemId] = event.target.value;
        },

        decrease() {
            if (this.minusOff) {
                return;
            }
            this.counts[this.itemId] = String(Math.min(typedCount(this.counts[this.itemId]) - 1, ORDER_QTY_MAX));
        },

        increase() {
            if (this.plusOff) {
                return;
            }
            this.counts[this.itemId] = String(typedCount(this.counts[this.itemId]) + 1);
        },
    }));

    Alpine.data('orderLine', () => ({
        lineId: '',

        init() {
            this.lineId = this.$el.dataset.itemId ?? '';
        },

        get lineHidden() {
            return this.countOf(this.lineId) === 0;
        },

        get lineCount() {
            return String(this.countOf(this.lineId));
        },

        get lineAmount() {
            return yen(this.countOf(this.lineId) * (this.prices[this.lineId] ?? 0));
        },
    }));

    /*
     * 直近の注文（G-5）: 端末の localStorage から、完了画面のトークンを新しい順に 5 件まで読み、完了画面へのリンクにする。
     * 保存の形は キー hirutasu.guestOrders.v1 に [{ token, serviceDate: 'Y-m-d' }, …]（新しい順）。この形を正とする。
     * 書くのは完了画面（M3 の計画 PR-10a）: 開いたときに自分の { token, serviceDate } を先頭に足し、同じトークンの古い物を除き、5 件に切る。
     * 保存領域が使えない（プライベートブラウズ・設定で拒否）・中身が壊れているときは何も出さない（try/catch）。
     * 中身は端末の外から書き換えられうるので、トークンと日付の形を確かめ、合わない物は捨てる。
     * 完了画面の URL は data-order-url（/g/order）＋'/'＋トークン。
     */
    const RECENT_ORDERS_STORE = 'hirutasu.guestOrders.v1';
    const RECENT_ORDERS_MAX = 5;
    const RECENT_TOKEN = /^[A-Za-z0-9_-]{32}$/;
    const RECENT_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;
    const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];

    // 'Y-m-d' を「12/3（木）」にする。暦の日付だけを見る（時刻と時差を通さない）。正しい日付でなければ null
    const recentDateLabel = (date) => {
        const match = RECENT_DATE.exec(date);
        if (!match) {
            return null;
        }
        const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
        const value = new Date(Date.UTC(year, month - 1, day));
        if (value.getUTCFullYear() !== year || value.getUTCMonth() !== month - 1 || value.getUTCDate() !== day) {
            return null;
        }
        return `${month}/${day}（${WEEKDAYS[value.getUTCDay()]}）`;
    };

    const loadRecentOrders = () => {
        try {
            const parsed = JSON.parse(window.localStorage.getItem(RECENT_ORDERS_STORE) ?? '[]');
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    };

    Alpine.data('recentOrders', () => ({
        orders: [],

        init() {
            const base = this.$el.dataset.orderUrl ?? '';
            const orders = [];
            for (const entry of loadRecentOrders()) {
                if (orders.length >= RECENT_ORDERS_MAX) {
                    break;
                }
                const token = typeof entry?.token === 'string' ? entry.token : '';
                const label = recentDateLabel(typeof entry?.serviceDate === 'string' ? entry.serviceDate : '');
                if (RECENT_TOKEN.test(token) && label !== null) {
                    orders.push({ url: `${base}/${token}`, label: `${label}のお弁当` });
                }
            }
            this.orders = orders;
        },

        get noOrders() {
            return this.orders.length === 0;
        },
    }));

    // 直近の注文の 1 行（recentOrders の x-for の中。order はその回の 1 件）
    Alpine.data('recentOrder', () => ({
        get orderHref() {
            return this.order.url;
        },

        get orderLabel() {
            return this.order.label;
        },
    }));
});
