/*
 * 注文者の画面の動き: 完了画面の読み直し（orderStatus）と、メニューの数量・合計・直近の注文
 * （orderForm・orderItem・orderLine・recentOrders・recentOrder）。Alpine.data() の登録だけを置く（設計書 §13-3）。
 * 全部の画面で、Alpine の本体より先に読む（alpine:init の登録が先に要る・resources/views/layouts/app.blade.php）。
 */
document.addEventListener('alpine:init', () => {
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
     * orderForm: 品目・申込みの内容・承諾の文を囲む枠。数（打った字のまま）と売値と数の最大を品目の id ごとに持つ。
     * orderItem: 品目の行（data-item-id・data-price・data-qty-max）。−／＋ と数の欄。0 のとき −、最大以上のとき ＋ を押せない形にする。
     *   最大は 99、上限のある品目（D-65）は残りの数との小さい方（売り切れは 0 で、−／＋ とも押せない）。
     *   最大を越えた数の − は最大にする。行の印（1 以上で選んだ形）は、申込みの内容（1〜最大だけを数える）とわざと分けてある。
     *   最大を越えた行の見せ方は、数の誤りの知らせ（見本 m5）と一緒に M3 の計画 PR-8 で決める。
     * orderLine: 申込みの内容の 1 行（data-item-id）。1〜最大の数の品目だけを出す。
     * 「決済へ」は form（id=g-order・x-action-form の actionForm）が送る。JS が無くても送れる（M3 の計画 PR-8）。
     */
    // 数の最大の既定（data-qty-max が無い・読めないとき）
    const ORDER_QTY_MAX = 99;
    const yen = (amount) => amount.toLocaleString('ja-JP');
    // 打った字を整数にする（数字だけでなければ 0。桁の数は問わない）
    const typedCount = (text) => (/^\d+$/.test(String(text ?? '')) ? Number(text) : 0);

    Alpine.data('orderForm', () => ({
        counts: {},
        prices: {},
        maxes: {},

        // 品目の数の最大
        maxOf(itemId) {
            return this.maxes[itemId] ?? ORDER_QTY_MAX;
        },

        // 申込みの内容に数える数（1〜最大でなければ 0）
        countOf(itemId) {
            const count = typedCount(this.counts[itemId]);
            return count <= this.maxOf(itemId) ? count : 0;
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
            const max = this.$el.dataset.qtyMax ?? '';
            this.maxes[this.itemId] = /^\d+$/.test(max) ? Math.min(Number(max), ORDER_QTY_MAX) : ORDER_QTY_MAX;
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
            return typedCount(this.counts[this.itemId]) >= this.maxOf(this.itemId);
        },

        typed(event) {
            this.counts[this.itemId] = event.target.value;
        },

        decrease() {
            if (this.minusOff) {
                return;
            }
            this.counts[this.itemId] = String(
                Math.min(typedCount(this.counts[this.itemId]) - 1, this.maxOf(this.itemId)),
            );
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
