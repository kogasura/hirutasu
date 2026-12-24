/*
 * ひるたすの画面の動き（共通の部品）。Alpine.data() の登録だけを置く（設計書 §13-3）。
 * x-data には名前だけを書く。属性には式を書かず、ここの名前だけを書く（CSP 版の Alpine で動かす）。
 * JS が読めなくても form は普通に送れる。ここで足すのは「二重に送らせない」「2 回押させる」「確かめのダイアログを開く」「その場で保存する」「知らせを読み上げさせる」「右上のメニューを閉じる」「写真を縮める」
 * 「1 日の上限と締切のスクロールで止まった値を選ぶ」「QR の札の印刷を開く」だけ。
 * 画面ごとの大きい部品は別のファイル（menu-sort.js・order.js）。どれも全部の画面で読む。
 * このファイルは Alpine の本体より先に読む（alpine:init の登録が先に要る）。
 */
document.addEventListener('alpine:init', () => {
    const CONFIRM_MS = 4000;
    const TOAST_MS = 4000;

    /*
     * 弁当屋の画面で押した場所を覚え、PRG で同じ画面に戻ったら、そこへ戻す（D-77）。戻すのは知らせ（toast）が出た画面だけ。
     * 下のナビのある画面でだけ覚える（お客さんの画面の URL にはトークンが載るので、覚えない）。保存領域が使えなければ何もしない。
     */
    const SCROLL_STORE = 'hirutasu.scroll.v1';
    const SCROLL_MAX_AGE_MS = 60000;

    const rememberScroll = () => {
        if (!document.querySelector('.tabbar')) {
            return;
        }
        try {
            const place = { path: window.location.pathname, y: window.scrollY, at: Date.now() };
            window.sessionStorage.setItem(SCROLL_STORE, JSON.stringify(place));
        } catch {
            // 覚えられなければ、上から出す
        }
    };

    const restoreScroll = () => {
        try {
            const place = JSON.parse(window.sessionStorage.getItem(SCROLL_STORE) ?? 'null');
            window.sessionStorage.removeItem(SCROLL_STORE);
            if (place?.path === window.location.pathname && Date.now() - place.at < SCROLL_MAX_AGE_MS) {
                window.scrollTo(0, place.y);
            }
        } catch {
            // 戻せなければ、上から出す
        }
    };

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
            rememberScroll();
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
     * <x-toast>: 弁当屋の画面の知らせ（D-77）。出した 4 秒後に消す。data-keep（うまくいかなかった知らせ）は閉じるまで残す。
     * 触れている間（フォーカス・マウス）は消さず、離れてから 4 秒で消す。字は、読み込んだ後に role="status" へ入れて読み上げさせる。
     */
    Alpine.data('toast', () => ({
        root: null,
        timer: null,
        announce: '',
        // 「閉じる」は JS が動くときだけ出す
        closeHidden: false,

        init() {
            this.root = this.$el;
            restoreScroll();
            window.setTimeout(() => {
                this.announce = this.root.dataset.text ?? '';
            }, 100);
            this.release();
        },

        hold() {
            window.clearTimeout(this.timer);
        },

        release() {
            window.clearTimeout(this.timer);
            if (this.root.dataset.keep === undefined) {
                this.timer = window.setTimeout(() => this.close(), TOAST_MS);
            }
        },

        close() {
            window.clearTimeout(this.timer);
            this.root.classList.add('toast--leaving');
            window.setTimeout(() => this.root.remove(), 200);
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
     * <x-confirm-dialog>: 行のボタンを押したら送らずに確かめのダイアログ（<dialog>）を開く。主のボタンで外の form を送る
     * （外の <x-action-form> の submit を通すので、二重の止めも効く）。開いたらフォーカスは「やめる」へ。
     * Esc（dialog の cancel）と「やめる」で閉じ、閉じたらフォーカスを行のボタンへ戻す。
     * 主のボタンの字は data-label、送っている間の字は外の <x-action-form> の busyLabel を読む。
     * showModal の無いブラウザでは開かずに、行のボタンでそのまま送る。
     */
    Alpine.data('confirmDialog', () => ({
        label: '',

        init() {
            this.label = this.$el.dataset.label ?? '';
            // 戻るで戻ったとき（bfcache）は閉じた形に戻す
            window.addEventListener('pageshow', (event) => {
                if (event.persisted && this.$refs.dialog.open) {
                    this.$refs.dialog.close();
                }
            });
        },

        get confirmText() {
            return this.busy ? this.busyLabel : this.label;
        },

        open(event) {
            const dialog = this.$refs.dialog;
            if (typeof dialog.showModal !== 'function') {
                return;
            }
            event.preventDefault();
            dialog.showModal();
            this.$refs.cancel.focus();
        },

        cancel() {
            this.$refs.dialog.close();
        },

        restoreFocus() {
            this.$refs.opener.focus();
        },
    }));

    /*
     * QR の札の「印刷する」（ops/sites/card・admin-design QR-4）と、チラシの「印刷・PDF 保存」（ops/sites/flyer・QR-9）。押すとブラウザの印刷を開く。
     * ボタンは hidden で置き、JS が動くときだけ出す（JS が無ければ、ブラウザの印刷で刷る）。
     */
    Alpine.data('printCard', () => ({
        printHidden: false,

        print() {
            window.print();
        },
    }));

    /*
     * 右上の店の名前のメニュー（layouts/partials/shopname.blade.php の <details class="account">）。
     * 開く・閉じるは details に任せる（JS が無くても開ける）。ここで足すのは、外を押したら閉じる・Esc で閉じて summary へフォーカスを戻すことだけ。
     */
    Alpine.data('accountMenu', () => ({
        close() {
            this.$root.open = false;
        },

        escape() {
            if (!this.$root.open) {
                return;
            }
            this.close();
            this.$root.querySelector('summary')?.focus();
        },
    }));

    /*
     * 品目の写真（K-7）: 選んだ写真を、canvas で長い辺 1200px の JPEG に縮めて file の入力に入れ直す。
     * canvas に描くと EXIF は落ちる。向きは createImageBitmap に EXIF の向きを読ませて直す（imageOrientation: from-image）。
     * 1MB を越えたら、質を下げて作り直す（サーバーの JpegReencoder と同じ 0.85 → 0.7 → 0.55）。
     * 縮められないブラウザ・写真は、選んだまま送る（サーバーが作り直すか断る）。
     * photoPicker（弁当を直す画面）: 縮めたら、そのまま送る。送るのは外の <x-action-form> の submit を通す（二重の止めも効く）。
     *   requestSubmit の無いブラウザは予備のボタンを押す。
     * photoPreview（弁当を足す画面）: 縮めたら送らずに枠に見せる（品名と値段と一緒に「保存する」で送る）。
     *   見せるのは data: の URL（CSP の img-src は 'self' と data: だけ・blob: を足さない）。縮められなかったら見せずに「写真を選びました」と出す。
     *   縮めている間に「保存する」を押されたら、その送りを止め、縮め終わってから送り直す（縮める前の大きい写真を送らない）。
     * どちらも、縮めている間に選び直したら、いちばん新しく選んだ写真だけを使う（turn）。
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
        try {
            const context = canvas.getContext('2d');
            if (!context) {
                return null;
            }
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        } finally {
            bitmap.close();
        }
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

    // 入力の写真を縮めて入れ直す。入れ直したら縮めた File を返す。縮められない・その間に選び直したら null
    const shrinkInput = async (input) => {
        const file = input.files?.[0];
        if (!file) {
            return null;
        }
        try {
            const shrunk = await shrinkPhoto(file);
            if (!shrunk || input.files?.[0] !== file) {
                return null;
            }
            const transfer = new DataTransfer();
            transfer.items.add(shrunk);
            input.files = transfer.files;
            return shrunk;
        } catch {
            // 読めない写真（ブラウザが描けない形式など）は、選んだまま送る
            return null;
        }
    };

    const readDataUrl = (blob) =>
        new Promise((resolve) => {
            const reader = new FileReader();
            reader.onload = () => resolve(typeof reader.result === 'string' ? reader.result : '');
            reader.onerror = () => resolve('');
            reader.readAsDataURL(blob);
        });

    Alpine.data('photoPicker', () => ({
        turn: 0,

        async pick(event) {
            const input = event.target;
            const turn = ++this.turn;
            if (!input.files?.[0] || !input.form) {
                return;
            }
            await shrinkInput(input);
            if (turn !== this.turn) {
                return;
            }
            const form = input.form;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
                return;
            }
            form.querySelector('[data-submit-fallback]')?.click();
        },
    }));

    Alpine.data('photoPreview', () => ({
        preview: '',
        picked: false,
        // 続けて選び直したとき、前の写真の読み込みが後から終わっても見せない
        turn: 0,
        // 縮めている間の仕事（終われば null）と、送るのを待たせているか
        pending: null,
        waiting: false,

        init() {
            // 外の <x-action-form> の submit（busy にする）より先に受けるため、document の capture で受ける
            const form = this.$root.closest('form');
            document.addEventListener(
                'submit',
                (event) => {
                    if (event.target === form) {
                        this.hold(event);
                    }
                },
                true,
            );
        },

        get chosen() {
            return this.preview !== '';
        },

        get empty() {
            return this.preview === '';
        },

        get emptyLabel() {
            return this.picked ? '写真を選びました' : '写真を入れる';
        },

        async pick(event) {
            const input = event.target;
            const turn = ++this.turn;
            this.preview = '';
            this.picked = Boolean(input.files?.[0]);
            const job = shrinkInput(input);
            this.pending = job;
            const shrunk = await job;
            if (this.pending === job) {
                this.pending = null;
            }
            const url = shrunk ? await readDataUrl(shrunk) : '';
            if (turn === this.turn) {
                this.preview = url;
            }
        },

        // 縮めている間の送りは止め、縮め終わってから送り直す（<x-action-form> の busy はまだ付けない）
        async hold(event) {
            if (!this.pending) {
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            if (this.waiting) {
                return;
            }
            this.waiting = true;
            const form = event.target;
            const submitter = event.submitter;
            while (this.pending) {
                await this.pending;
            }
            this.waiting = false;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter ?? undefined);
                return;
            }
            (submitter ?? form.querySelector('button[type="submit"]'))?.click();
        },
    }));

    /*
     * 縦のスクロールで radio を選ぶ部品の共通の動き（limitPicker・cutoffPicker が混ぜて使う）。
     * x-ref="wheel" の中に、同じ name の radio を行の高さをそろえて上から並べる（wheel の外にも同じ name の radio を置いてよい）。
     * 開いたときと radio が変わったとき（押した・ほかの label・矢印のキー）は、選んだ行をまん中（緑の帯）へ動かす。wheel の外の radio なら動かさない。
     * 指やホイールで動かして止まったら、まん中の行を選ぶ。止まったかは scrollend で見る（無いブラウザは、動きが 150ms 止まったら）。
     * 人が動かす前（開いたとき・ページの戻りでブラウザが動かしたとき）と、押して選んだ後は選び直さない（上限なしを黙って数にしない）。
     * value は選んでいる radio の値（どれも選ばれていなければ null）。
     */
    const wheelPicker = (name) => ({
        value: null,
        touched: false,

        initWheel() {
            const wheel = this.$refs.wheel;
            const checked = this.$root.querySelector(`input[name="${name}"]:checked`);
            this.value = checked?.value ?? null;
            const index = this.wheelIndexOf(checked);
            if (index >= 0) {
                wheel.scrollTop = this.offsetOf(index);
            }
            const touch = () => {
                this.touched = true;
            };
            for (const type of ['pointerdown', 'touchstart', 'wheel']) {
                wheel.addEventListener(type, touch, { passive: true });
            }
            if ('onscrollend' in window) {
                wheel.addEventListener('scrollend', () => this.settle());
                return;
            }
            let timer = 0;
            wheel.addEventListener(
                'scroll',
                () => {
                    clearTimeout(timer);
                    timer = setTimeout(() => this.settle(), 150);
                },
                { passive: true },
            );
        },

        // radio が変わったとき。押して選んだ値を、前のスクロール（慣性の残り）や下の scrollTo の「止まった」で上書きしない。次に指で触れば、また止まった行を選ぶ
        pick(input) {
            this.touched = false;
            this.value = input.value;
            const index = this.wheelIndexOf(input);
            if (index >= 0) {
                const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                this.$refs.wheel.scrollTo({
                    top: this.offsetOf(index),
                    behavior: reduce ? 'auto' : 'smooth',
                });
            }
        },

        // 止まったとき、まん中の行の radio を選ぶ
        settle() {
            if (!this.touched) {
                return;
            }
            const radios = this.wheelRadios();
            const index = Math.round(this.$refs.wheel.scrollTop / this.offsetOf(1));
            const input = radios[Math.min(radios.length - 1, Math.max(0, index))];
            if (!input || input.checked) {
                return;
            }
            input.checked = true;
            this.value = input.value;
        },

        wheelRadios() {
            return [...this.$refs.wheel.querySelectorAll(`input[name="${name}"]`)];
        },

        // wheel の中の何行目か（wheel の外の radio と null は -1）
        wheelIndexOf(input) {
            return input ? this.wheelRadios().indexOf(input) : -1;
        },

        // n 行目をまん中に置くときの scrollTop（行の高さ × n）
        offsetOf(n) {
            return (this.$refs.wheel.querySelector('.limit__opt')?.offsetHeight || 48) * n;
        },
    });

    /*
     * 弁当を足す・編集するの「1 日の上限」（D-65・E-7）: 0〜MAX の radio（name="daily_limit"）を縦に並べたスクロール（wheelPicker）。
     * 「上限なし」（値が空）の radio は wheel の外。「売り切れ（0）」は wheel の 0 の radio の 2 つ目の label。
     * 上の大きな字（選んでいる値）は fieldset の data-none・data-zero・data-unit から作る。
     * どの radio も選ばれていない（前の上限 101〜300 が残る品目）ときは、サーバーが書いた字のまま（value は null）。
     */
    Alpine.data('limitPicker', () => ({
        ...wheelPicker('daily_limit'),
        serverText: '',

        init() {
            this.serverText = this.$root.querySelector('.limit__value')?.textContent ?? '';
            this.initWheel();
        },

        get text() {
            const { none, zero, unit } = this.$root.dataset;
            if (this.value === null) {
                return this.serverText;
            }
            if (this.value === '') {
                return none;
            }
            return this.value === '0' ? zero : `${this.value}${unit}`;
        },

        changed(event) {
            if (event.target.name === 'daily_limit') {
                this.pick(event.target);
            }
        },
    }));

    /*
     * 締切を編集する（D-67・C-6・C-8）: 「当日」「前日」「2 日前」の radio（cutoff_days_before）と、
     * 6:00〜20:00 の 30 分ごとの radio（cutoff_minute）を縦に並べたスクロール（wheelPicker）。
     * 上の大きな字（「前日 12:00」）と下の「あした 12/9（水）のお弁当は 12/8（火）12:00 まで」を、選んだ値に合わせて作る。
     * 日の字と締切の日付は日の radio の data-label・data-date、頭の字は fieldset の data-lead から取る（日付はサーバーが決める）。
     */
    Alpine.data('cutoffPicker', () => ({
        ...wheelPicker('cutoff_minute'),
        days: null,

        init() {
            this.days = this.$root.querySelector('input[name="cutoff_days_before"]:checked')?.value ?? null;
            this.initWheel();
        },

        // 選んでいる日の radio（値から引き直す。days が変われば作り直す）
        get dayInput() {
            return this.days === null
                ? null
                : this.$root.querySelector(`input[name="cutoff_days_before"][value="${this.days}"]`);
        },

        // 分（JST の 0:00 から）を「9:00」の形にする
        get time() {
            const minute = Number(this.value);
            return `${Math.floor(minute / 60)}:${String(minute % 60).padStart(2, '0')}`;
        },

        get readout() {
            return `${this.dayInput?.dataset.label ?? ''} ${this.time}`;
        },

        get until() {
            return `${this.$root.dataset.lead ?? ''}${this.dayInput?.dataset.date ?? ''}${this.time} まで`;
        },

        changed(event) {
            if (event.target.name === 'cutoff_days_before') {
                this.days = event.target.value;
                return;
            }
            if (event.target.name === 'cutoff_minute') {
                this.pick(event.target);
            }
        },
    }));
});
