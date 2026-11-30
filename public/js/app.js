/*
 * 昼タスの画面の動き。Alpine.data() の登録だけを置く（設計書 §13-3）。
 * x-data には名前だけを書く。属性には式を書かず、ここの名前だけを書く（CSP 版の Alpine で動かす）。
 * JS が読めなくても form は普通に送れる。ここで足すのは「二重に送らせない」「2 回押させる」「その場で保存する」「知らせを読み上げさせる」「写真を縮める」だけ。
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
});
