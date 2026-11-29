/*
 * 昼タスの画面の動き。Alpine.data() の登録だけを置く（設計書 §13-3）。
 * x-data には名前だけを書く。属性には式を書かず、ここの名前だけを書く（CSP 版の Alpine で動かす）。
 * JS が読めなくても form は普通に送れる。ここで足すのは「二重に送らせない」「2 回押させる」「その場で保存する」だけ。
 * このファイルは Alpine の本体より先に読む（alpine:init の登録が先に要る）。
 */
document.addEventListener('alpine:init', () => {
    const BUSY_LABEL = '送っています';
    const CONFIRM_MS = 4000;

    /*
     * <x-action-form>: 押した瞬間にボタンを止めて「送っています」にする。送っている間の 2 回目は止める。
     * 送るボタンの字は form の data-submit-label から取る。
     */
    Alpine.data('actionForm', () => ({
        busy: false,
        // <x-toggle-form> の予備の送るボタンを、JS が動くときだけ x-show で隠すための値（常に false）
        fallback: false,
        idleLabel: '',

        init() {
            this.idleLabel = this.$el.dataset.submitLabel ?? '';
            // 戻るで戻ったとき（bfcache）は押せる形に戻す。初めの読み込みの pageshow（persisted が false）では戻さない
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    this.busy = false;
                }
            });
        },

        get submitText() {
            return this.busy ? BUSY_LABEL : this.idleLabel;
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
            event.target.form?.requestSubmit();
        },
    }));

    /*
     * <x-confirm-twice>: 1 回目は送らずに字を替え、4 秒のうちにもう一度押したら送る。4 秒で元に戻る（K-11）。
     * 字は data-label と data-confirm から取る。外の <x-action-form> の busy を読む。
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
                return BUSY_LABEL;
            }
            return this.armed ? this.confirmLabel : this.label;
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
});
