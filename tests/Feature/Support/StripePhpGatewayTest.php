<?php

declare(strict_types=1);

// 助けの関数と定数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Support\StripePhpGatewayTest;

use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Dto\CheckoutSessionState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\Exceptions\AlreadyRefunded;
use App\Support\Stripe\Exceptions\CheckoutExpireRejected;
use App\Support\Stripe\Exceptions\InvalidWebhookEvent;
use App\Support\Stripe\Exceptions\StripeIdempotencyConflict;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use App\Support\Stripe\StripeGateway;
use App\Support\Stripe\StripePhpGateway;
use Carbon\CarbonImmutable;
use Closure;
use ErrorException;
use LogicException;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\ApiVersion;
use Stripe\Util\CaseInsensitiveArray;
use Stripe\WebhookSignature;
use Throwable;

// 本物の StripePhpGateway を、stripe-php の HTTP の client（ApiRequestor::setHttpClient）を記録用に替えて確かめる。
// Stripe には出ない。署名の検証は本物の WebhookSignature をテストの秘密で通す。

const STRIPE_TEST_SECRET = 'rk_test_gateway_test_key';
const STRIPE_TEST_WEBHOOK_SECRET = 'whsec_gateway_test_secret';
const STRIPE_TEST_ACCOUNT = 'acct_gatewaytest';
const STRIPE_TEST_ENV = 'staging';

/**
 * 要求を記録し、積んだ返事を順に返す HTTP の client。
 */
function stripeRecorder(): object
{
    return new class implements ClientInterface
    {
        /** @var list<array{method: string, url: string, headers: list<string>, params: array<mixed>, retries: mixed}> */
        public array $requests = [];

        /** 要求を受けている間に走らせる物（SDK の呼び出しの中で起きることを真似る）。 */
        public ?Closure $during = null;

        /** @var list<array{string, int, array<string, string>}|Throwable> */
        private array $responses = [];

        /**
         * @param  array<mixed>  $body
         * @param  array<string, string>  $headers
         */
        public function respond(int $code, array $body, array $headers = []): self
        {
            return $this->respondRaw($code, json_encode($body, JSON_THROW_ON_ERROR), $headers);
        }

        /**
         * @param  array<string, string>  $headers
         */
        public function respondRaw(int $code, string $body, array $headers = []): self
        {
            $this->responses[] = [$body, $code, $headers];

            return $this;
        }

        public function fail(Throwable $e): self
        {
            $this->responses[] = $e;

            return $this;
        }

        public function header(int $index, string $name): ?string
        {
            foreach ($this->requests[$index]['headers'] as $line) {
                [$key, $value] = explode(': ', $line, 2);
                if (strcasecmp($key, $name) === 0) {
                    return $value;
                }
            }

            return null;
        }

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->requests[] = [
                'method' => $method,
                'url' => $absUrl,
                'headers' => $headers,
                'params' => $params,
                'retries' => $maxNetworkRetries,
            ];

            if ($this->during !== null) {
                ($this->during)();
            }

            $next = array_shift($this->responses) ?? throw new LogicException('返事を積んでいません。');
            if ($next instanceof Throwable) {
                throw $next;
            }

            return [$next[0], $next[1], new CaseInsensitiveArray($next[2])];
        }
    };
}

function stripeGateway(ClientInterface $http, ?string $secret = STRIPE_TEST_SECRET, ?string $environment = STRIPE_TEST_ENV): StripePhpGateway
{
    return new StripePhpGateway($secret, STRIPE_TEST_WEBHOOK_SECRET, STRIPE_TEST_ACCOUNT, $http, $environment);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function stripeSessionBody(array $overrides = []): array
{
    return [
        'id' => 'cs_test_1',
        'object' => 'checkout.session',
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_1',
        'status' => 'open',
        'payment_status' => 'unpaid',
        'payment_intent' => null,
        'amount_total' => 1950,
        'currency' => 'jpy',
        'customer_details' => ['email' => 'worker@example.jp', 'name' => '現場 太郎'],
        ...$overrides,
    ];
}

/**
 * Stripe の失敗の返事の本文。
 *
 * @return array{error: array<string, string>}
 */
function stripeError(string $type, ?string $stripeCode = null): array
{
    return ['error' => array_filter(['type' => $type, 'code' => $stripeCode, 'message' => 'テストの失敗です。'])];
}

/**
 * @param  array<string, mixed>  $object
 */
function stripeEventPayload(string $type, array $object, bool $livemode = false): string
{
    return json_encode([
        'id' => 'evt_test_1',
        'object' => 'event',
        'type' => $type,
        'livemode' => $livemode,
        'data' => ['object' => $object],
    ], JSON_THROW_ON_ERROR);
}

/**
 * テストの秘密で Stripe-Signature の見出しを作る。
 */
function stripeSign(string $payload, ?int $timestamp = null): string
{
    return WebhookSignature::generateSignatureHeader($payload, STRIPE_TEST_WEBHOOK_SECRET, $timestamp);
}

/**
 * イベントを作り、テストの秘密で署名して、本物の gateway で確かめる。
 *
 * @param  array<string, mixed>  $object
 */
function stripeVerify(string $type, array $object, bool $livemode = false): WebhookEvent
{
    $payload = stripeEventPayload($type, $object, $livemode);

    return stripeGateway(stripeRecorder())->constructWebhookEvent($payload, stripeSign($payload));
}

/**
 * @param  array<string, string>  $metadata
 */
function stripeCreateSession(StripeGateway $gateway, array $metadata = ['kitchen_id' => '7', 'site_id' => '9', 'service_date' => '2026-12-08']): CheckoutSessionCreated
{
    return $gateway->createCheckoutSession(
        orderId: 42,
        lineItems: [
            ['name' => 'からあげ弁当', 'unit_amount' => 650, 'quantity' => 2],
            ['name' => '日替わり', 'unit_amount' => 650, 'quantity' => 1],
        ],
        metadata: $metadata,
        expiresAt: CarbonImmutable::parse('2026-12-07 01:31:00', 'UTC'),
        successUrl: 'https://hirutasu.example.jp/g/order/tok',
        cancelUrl: 'https://hirutasu.example.jp/g/qr',
    );
}

afterEach(function (): void {
    // SDK の全体の client を既定に戻す（次に使うとき CurlClient が作られる）。
    ApiRequestor::setHttpClient(null);
});

describe('設定', function (): void {
    beforeEach(function (): void {
        config([
            'services.stripe.secret' => STRIPE_TEST_SECRET,
            'services.stripe.webhook_secret' => STRIPE_TEST_WEBHOOK_SECRET,
            'services.stripe.account_id' => STRIPE_TEST_ACCOUNT,
        ]);
    });

    it('コンテナから引くと、config の 3 つを持った StripePhpGateway になる', function (): void {
        $gateway = app(StripeGateway::class);

        expect($gateway)->toBeInstanceOf(StripePhpGateway::class)
            ->and($gateway->isConfigured())->toBeTrue()
            ->and($gateway->livemode())->toBeFalse()
            ->and($gateway->accountId())->toBe(STRIPE_TEST_ACCOUNT);
    });

    it(':dataset が空なら、isConfigured は false', function (string $key): void {
        config([$key => '']);

        expect(app(StripeGateway::class)->isConfigured())->toBeFalse();
        config([$key => null]);
        expect(app(StripeGateway::class)->isConfigured())->toBeFalse();
    })->with(['services.stripe.secret', 'services.stripe.webhook_secret', 'services.stripe.account_id']);

    it('livemode は鍵の頭で決まる（:dataset）', function (?string $secret, bool $live): void {
        expect((new StripePhpGateway($secret))->livemode())->toBe($live);
    })->with([
        'rk_test_' => ['rk_test_abc', false],
        'rk_live_' => ['rk_live_abc', true],
        'sk_live_' => ['sk_live_abc', true],
        '空' => ['', false],
        '無い' => [null, false],
    ]);

    it('STRIPE_ACCOUNT_ID が空なら、accountId は黙って空を返さずに止める', function (): void {
        expect(fn () => (new StripePhpGateway(STRIPE_TEST_SECRET, STRIPE_TEST_WEBHOOK_SECRET, ''))->accountId())
            ->toThrow(LogicException::class, 'STRIPE_ACCOUNT_ID が空です。');
    });

    it('鍵が空なら、Stripe を呼ばずに止める', function (): void {
        $http = stripeRecorder();

        expect(fn () => stripeCreateSession(stripeGateway($http, null)))
            ->toThrow(LogicException::class, 'STRIPE_SECRET が空です。');
        expect($http->requests)->toBe([]);
    });

    it('コンテナから引くと、冪等キーと metadata の env は config の app.env になる', function (): void {
        config(['app.env' => 'production']);
        $http = stripeRecorder()
            ->respond(200, stripeSessionBody())
            ->respond(200, ['id' => 're_test_1', 'object' => 'refund', 'status' => 'pending']);
        $gateway = app()->make(StripePhpGateway::class, ['http' => $http]);

        stripeCreateSession($gateway);
        $gateway->createRefund(42, 'pi_test_1');

        expect($http->header(0, 'Idempotency-Key'))->toBe('hirutasu:production:checkout:42')
            ->and($http->requests[0]['params']['metadata']['env'])->toBe('production')
            ->and($http->header(1, 'Idempotency-Key'))->toBe('hirutasu:production:refund:42')
            ->and($http->requests[1]['params']['metadata']['env'])->toBe('production');
    });

    it('APP_ENV が空なら、冪等キーを作れないので Stripe を呼ばずに止める（:dataset）', function (?string $environment): void {
        $http = stripeRecorder();
        $gateway = stripeGateway($http, environment: $environment);

        expect(fn () => stripeCreateSession($gateway))->toThrow(LogicException::class, 'APP_ENV が空です。');
        expect(fn () => $gateway->createRefund(42, 'pi_test_1'))->toThrow(LogicException::class, 'APP_ENV が空です。');
        expect($http->requests)->toBe([]);
    })->with(['空' => [''], '無い' => [null]]);

    it('既定の HTTP の client は、10 秒で打ち切る（つなぐのは 5 秒）', function (): void {
        $client = StripePhpGateway::defaultHttpClient();

        expect($client->getTimeout())->toBe(10)
            ->and($client->getConnectTimeout())->toBe(5);
    });
});

describe('決済画面', function (): void {
    it('作るとき、URL・冪等キー・SDK の API の版・引数を送り、id と url を返す', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody());

        $created = stripeCreateSession(stripeGateway($http));

        expect($created)->toEqual(new CheckoutSessionCreated('cs_test_1', 'https://checkout.stripe.com/c/pay/cs_test_1'));
        expect($http->requests)->toHaveCount(1);
        expect($http->requests[0]['method'])->toBe('post')
            ->and($http->requests[0]['url'])->toBe('https://api.stripe.com/v1/checkout/sessions')
            ->and($http->requests[0]['retries'])->toBe(1);
        expect($http->header(0, 'Idempotency-Key'))->toBe('hirutasu:staging:checkout:42')
            ->and($http->header(0, 'Stripe-Version'))->toBe(ApiVersion::CURRENT)
            ->and($http->header(0, 'Authorization'))->toBe('Bearer '.STRIPE_TEST_SECRET);
        expect($http->requests[0]['params'])->toBe([
            'mode' => 'payment',
            'client_reference_id' => '42',
            'line_items' => [
                ['quantity' => 2, 'price_data' => ['currency' => 'jpy', 'unit_amount' => 650, 'product_data' => ['name' => 'からあげ弁当']]],
                ['quantity' => 1, 'price_data' => ['currency' => 'jpy', 'unit_amount' => 650, 'product_data' => ['name' => '日替わり']]],
            ],
            'allowed_payment_method_types' => ['card'],
            'expires_at' => CarbonImmutable::parse('2026-12-07 01:31:00', 'UTC')->getTimestamp(),
            'success_url' => 'https://hirutasu.example.jp/g/order/tok',
            'cancel_url' => 'https://hirutasu.example.jp/g/qr',
            'metadata' => [
                'kitchen_id' => '7',
                'site_id' => '9',
                'service_date' => '2026-12-08',
                'app' => 'hirutasu',
                'env' => 'staging',
                'order_id' => '42',
            ],
        ]);
    });

    it('metadata の app・env・order_id は、呼ぶ側が同じキーを渡しても上書きされない', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody());

        stripeCreateSession(stripeGateway($http), ['app' => 'other', 'env' => 'local', 'order_id' => '1', 'kitchen_id' => '7']);

        expect($http->requests[0]['params']['metadata'])
            ->toEqual(['app' => 'hirutasu', 'env' => 'staging', 'order_id' => '42', 'kitchen_id' => '7']);
    });

    it('冪等キーは環境ごとに違う（手元と公開前の本番が同じテストのアカウントで、同じ注文 ID でもぶつからない）', function (): void {
        $local = stripeRecorder()->respond(200, stripeSessionBody());
        $production = stripeRecorder()->respond(200, stripeSessionBody());

        stripeCreateSession(stripeGateway($local, environment: 'local'));
        stripeCreateSession(stripeGateway($production, environment: 'production'));

        expect($local->header(0, 'Idempotency-Key'))->toBe('hirutasu:local:checkout:42')
            ->and($production->header(0, 'Idempotency-Key'))->toBe('hirutasu:production:checkout:42');
    });

    it(':dataset は、子の型でない StripeRequestFailed になり、文に HTTP の状態とコードだけが入る', function (int $code, string $type, ?string $stripeCode): void {
        $http = stripeRecorder()->respond($code, stripeError($type, $stripeCode), ['Request-Id' => 'req_test_1']);

        try {
            stripeCreateSession(stripeGateway($http));
            $this->fail('StripeRequestFailed が投げられませんでした');
        } catch (StripeRequestFailed $e) {
            expect($e::class)->toBe(StripeRequestFailed::class)
                ->and($e->getMessage())->toContain("HTTP {$code}")
                ->and($e->getMessage())->not->toContain(STRIPE_TEST_SECRET)
                ->and($e->getMessage())->not->toContain('テストの失敗です')
                ->and($e->getPrevious())->toBeNull()
                ->and($e->httpStatus)->toBe($code)
                ->and($e->stripeCode)->toBe($stripeCode)
                ->and($e->requestId)->toBe('req_test_1');
        }
    })->with([
        '400 の引数の誤り' => [400, 'invalid_request_error', 'parameter_invalid_integer'],
        '400 の冪等キーの使い回し（引数が違う）' => [400, 'idempotency_error', null],
        '401 の鍵の誤り' => [401, 'invalid_request_error', null],
        '500' => [500, 'api_error', null],
    ]);

    it('テストの鍵の Stripe-Notice の見出しが付いても、通った要求を失敗にしない', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody(), ['Stripe-Notice' => 'テストの知らせです。']);

        expect(stripeCreateSession(stripeGateway($http))->id)->toBe('cs_test_1');
        // 握りつぶすのは呼んでいる間だけ。終われば Laravel の扱い（warning は例外）に戻る。
        expect(fn () => trigger_error('後の warning', E_USER_WARNING))->toThrow(ErrorException::class);
    });

    it('呼んでいる間も、Stripe-Notice でない warning（mbstring が無いなど）は握りつぶさない', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody());
        $http->during = static fn () => trigger_error('It looks like the mbstring extension is not enabled.', E_USER_WARNING);

        expect(fn () => stripeCreateSession(stripeGateway($http)))->toThrow(ErrorException::class, 'mbstring');
    });

    it('呼んでいる間の deprecation も、外と同じく Laravel だけが扱う（PHP の標準の扱いへ流さない）', function (): void {
        error_clear_last();
        trigger_error('外の deprecation', E_USER_DEPRECATED);
        $outside = error_get_last();

        $http = stripeRecorder()->respond(200, stripeSessionBody());
        $http->during = static fn () => trigger_error('SDK の中の deprecation', E_USER_DEPRECATED);
        error_clear_last();
        stripeCreateSession(stripeGateway($http));

        expect($outside)->toBeNull()
            ->and(error_get_last())->toBeNull();
    });

    it('作った返事に url が無ければ、StripeRequestFailed になる', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody(['url' => null]));

        expect(fn () => stripeCreateSession(stripeGateway($http)))
            ->toThrow(StripeRequestFailed::class, 'url がありません');
    });

    it('返事の本文が JSON でなければ（SDK の ApiErrorException でない例外）、StripeRequestFailed になる', function (): void {
        $http = stripeRecorder()->respondRaw(200, '<html>not json</html>');

        try {
            stripeCreateSession(stripeGateway($http));
            $this->fail('StripeRequestFailed が投げられませんでした');
        } catch (StripeRequestFailed $e) {
            // SDK の文（返事の本文が入る）は写さず、型の名前だけを載せる。
            expect($e::class)->toBe(StripeRequestFailed::class)
                ->and($e->getPrevious())->toBeNull()
                ->and($e->getMessage())->toContain('UnexpectedValueException')
                ->and($e->getMessage())->not->toContain('not json');
        }
    });

    it('引くと、状態・支払い・PaymentIntent・合計・通貨を返し、customer_details は持たない', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody([
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_test_1',
        ]));

        $state = stripeGateway($http)->retrieveCheckoutSession('cs_test_1');

        expect($state)->toEqual(new CheckoutSessionState('cs_test_1', 'complete', 'paid', 'pi_test_1', 1950, 'jpy'));
        expect($http->requests[0]['method'])->toBe('get')
            ->and($http->requests[0]['url'])->toBe('https://api.stripe.com/v1/checkout/sessions/cs_test_1');
        expect(serialize($state))->not->toContain('worker@example.jp')->not->toContain('現場 太郎');
    });

    it('広げた PaymentIntent からも id を取る', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody(['payment_intent' => ['id' => 'pi_test_2', 'object' => 'payment_intent']]));

        expect(stripeGateway($http)->retrieveCheckoutSession('cs_test_1')->paymentIntentId)->toBe('pi_test_2');
    });

    it('閉じると、expire を送って状態を返す', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody(['status' => 'expired']));

        $state = stripeGateway($http)->expireCheckoutSession('cs_test_1');

        expect($state->status)->toBe('expired');
        expect($http->requests[0]['method'])->toBe('post')
            ->and($http->requests[0]['url'])->toBe('https://api.stripe.com/v1/checkout/sessions/cs_test_1/expire')
            ->and($http->requests[0]['retries'])->toBe(1);
    });

    it('閉じるのを断られたら（400）、CheckoutExpireRejected になる', function (): void {
        $http = stripeRecorder()->respond(400, stripeError('invalid_request_error'));

        expect(fn () => stripeGateway($http)->expireCheckoutSession('cs_test_1'))->toThrow(CheckoutExpireRejected::class);
    });

    it('閉じる決済画面が無いとき（404）は、CheckoutExpireRejected にしない', function (): void {
        $http = stripeRecorder()->respond(404, stripeError('invalid_request_error', 'resource_missing'));

        try {
            stripeGateway($http)->expireCheckoutSession('cs_test_1');
            $this->fail('StripeRequestFailed が投げられませんでした');
        } catch (StripeRequestFailed $e) {
            expect($e)->not->toBeInstanceOf(CheckoutExpireRejected::class);
        }
    });

    it('閉じるときの同じ冪等キーの 409 は、StripeIdempotencyConflict になる', function (): void {
        $http = stripeRecorder()->respond(409, stripeError('idempotency_error'));

        expect(fn () => stripeGateway($http)->expireCheckoutSession('cs_test_1'))->toThrow(StripeIdempotencyConflict::class);
    });

    it('返事に id が無ければ、StripeRequestFailed になる', function (): void {
        $http = stripeRecorder()->respond(200, stripeSessionBody(['id' => null]));

        expect(fn () => stripeGateway($http)->retrieveCheckoutSession('cs_test_1'))
            ->toThrow(StripeRequestFailed::class, 'id がありません');
    });
});

describe('返金', function (): void {
    it('頼むとき、冪等キー（hirutasu:<APP_ENV>:refund:<注文 ID>）・PaymentIntent と metadata（app・env・order_id）を送る', function (): void {
        $http = stripeRecorder()->respond(200, ['id' => 're_test_1', 'object' => 'refund', 'status' => 'pending']);

        $refund = stripeGateway($http)->createRefund(42, 'pi_test_1');

        expect($refund)->toEqual(new RefundResult('re_test_1', 'pending'));
        expect($http->requests[0]['method'])->toBe('post')
            ->and($http->requests[0]['url'])->toBe('https://api.stripe.com/v1/refunds')
            ->and($http->requests[0]['retries'])->toBe(1)
            ->and($http->requests[0]['params'])->toBe([
                'payment_intent' => 'pi_test_1',
                'metadata' => ['app' => 'hirutasu', 'env' => 'staging', 'order_id' => '42'],
            ]);
        expect($http->header(0, 'Idempotency-Key'))->toBe('hirutasu:staging:refund:42')
            ->and($http->header(0, 'Stripe-Version'))->toBe(ApiVersion::CURRENT);
    });

    it('もう返金済みなら（charge_already_refunded）、AlreadyRefunded になる', function (): void {
        $http = stripeRecorder()->respond(400, stripeError('invalid_request_error', 'charge_already_refunded'));

        expect(fn () => stripeGateway($http)->createRefund(42, 'pi_test_1'))->toThrow(AlreadyRefunded::class);
    });

});

describe('打ち切りと 409', function (): void {
    // 返金は mapError が null を返したあとの共通の当てはめを通るので、作る側と両方を見る。
    it(':dataset になる', function (Closure $operation, Closure $stack, string $expected): void {
        $http = $stack(stripeRecorder());

        expect(fn () => $operation(stripeGateway($http)))->toThrow($expected);
    })->with([
        '決済画面を作る × 返事が来ない（打ち切り・つながらない）→ StripeTimedOut' => [
            fn (StripeGateway $gateway) => stripeCreateSession($gateway),
            fn ($http) => $http->fail(new ApiConnectionException('Request timed out')),
            StripeTimedOut::class,
        ],
        '決済画面を作る × 同じ冪等キーの 409 → StripeIdempotencyConflict' => [
            fn (StripeGateway $gateway) => stripeCreateSession($gateway),
            fn ($http) => $http->respond(409, stripeError('idempotency_error')),
            StripeIdempotencyConflict::class,
        ],
        '返金を頼む × 返事が来ない → StripeTimedOut' => [
            fn (StripeGateway $gateway) => $gateway->createRefund(42, 'pi_test_1'),
            fn ($http) => $http->fail(new ApiConnectionException('Could not connect to Stripe')),
            StripeTimedOut::class,
        ],
        '返金を頼む × 同じ冪等キーの 409 → StripeIdempotencyConflict（失敗にしない）' => [
            fn (StripeGateway $gateway) => $gateway->createRefund(42, 'pi_test_1'),
            fn ($http) => $http->respond(409, stripeError('idempotency_error')),
            StripeIdempotencyConflict::class,
        ],
    ]);
});

describe('Webhook の署名', function (): void {
    it('正しい署名なら、決済画面のイベントの要る項目だけを返す（customer_details を持たない）', function (): void {
        $event = stripeVerify('checkout.session.completed', stripeSessionBody([
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_test_1',
            'client_reference_id' => '41',
            'metadata' => ['app' => 'hirutasu', 'order_id' => '42'],
        ]));

        expect($event)->toEqual(new WebhookEvent(
            id: 'evt_test_1',
            type: 'checkout.session.completed',
            livemode: false,
            sessionId: 'cs_test_1',
            orderId: 42,
            app: 'hirutasu',
            paymentStatus: 'paid',
            paymentIntentId: 'pi_test_1',
            amountTotal: 1950,
            currency: 'jpy',
        ));
        expect(serialize($event))->not->toContain('worker@example.jp')->not->toContain('現場 太郎');
    });

    it('metadata に order_id が無ければ、client_reference_id から注文 ID を取る', function (): void {
        $event = stripeVerify('checkout.session.expired', stripeSessionBody(['client_reference_id' => '41', 'metadata' => []]), livemode: true);

        expect($event->orderId)->toBe(41)
            ->and($event->livemode)->toBeTrue()
            ->and($event->app)->toBeNull();
    });

    it('注文 ID が数の形でなければ null（:dataset）', function (string $value): void {
        expect(stripeVerify('checkout.session.completed', stripeSessionBody(['metadata' => ['order_id' => $value]]))->orderId)->toBeNull();
    })->with(['0', '-1', '1.5', '42abc', '0042', '1234567890123456789']);

    it('返金のイベントは、返金の ID・状態・PaymentIntent・額・metadata を返す', function (): void {
        $event = stripeVerify('refund.updated', [
            'id' => 're_test_1',
            'object' => 'refund',
            'status' => 'succeeded',
            'payment_intent' => 'pi_test_1',
            'amount' => 1950,
            'metadata' => ['app' => 'hirutasu', 'order_id' => '42'],
        ]);

        expect($event)->toEqual(new WebhookEvent(
            id: 'evt_test_1',
            type: 'refund.updated',
            livemode: false,
            orderId: 42,
            app: 'hirutasu',
            paymentIntentId: 'pi_test_1',
            refundId: 're_test_1',
            refundStatus: 'succeeded',
            amount: 1950,
        ));
    });

    it('charge.refunded は、PaymentIntent・返金の ID（あれば）・返金の累計を返す', function (): void {
        $event = stripeVerify('charge.refunded', [
            'id' => 'ch_test_1',
            'object' => 'charge',
            'payment_intent' => 'pi_test_1',
            'amount_refunded' => 1950,
            'refunds' => ['data' => [['id' => 're_test_1']]],
            'billing_details' => ['email' => 'worker@example.jp'],
        ]);

        expect($event)->toEqual(new WebhookEvent(
            id: 'evt_test_1',
            type: 'charge.refunded',
            livemode: false,
            paymentIntentId: 'pi_test_1',
            refundId: 're_test_1',
            amount: 1950,
        ));
        expect(serialize($event))->not->toContain('worker@example.jp');
    });

    it('扱わない種類は、id・type・livemode だけを返す', function (): void {
        expect(stripeVerify('payment_intent.created', ['id' => 'pi_test_1', 'object' => 'payment_intent']))
            ->toEqual(new WebhookEvent(id: 'evt_test_1', type: 'payment_intent.created', livemode: false));
    });

    it(':dataset なら InvalidWebhookEvent になり、文に秘密も本文も入らない', function (Closure $make): void {
        [$payload, $header] = $make();

        try {
            stripeGateway(stripeRecorder())->constructWebhookEvent($payload, $header);
            $this->fail('InvalidWebhookEvent が投げられませんでした');
        } catch (InvalidWebhookEvent $e) {
            expect($e->getPrevious())->toBeNull()
                ->and($e->getMessage())->not->toContain(substr(STRIPE_TEST_WEBHOOK_SECRET, -4))
                ->and($e->getMessage())->not->toContain('evt_test_1');
        }
    })->with([
        '署名の見出しが空' => [fn () => [stripeEventPayload('checkout.session.completed', stripeSessionBody()), '']],
        '見出しが「キー=値」の形でない' => [fn () => [stripeEventPayload('checkout.session.completed', stripeSessionBody()), 't']],
        '署名が無い（t だけ）' => [fn () => [stripeEventPayload('checkout.session.completed', stripeSessionBody()), 't='.time()]],
        '違う秘密の署名' => [function (): array {
            $payload = stripeEventPayload('checkout.session.completed', stripeSessionBody());

            return [$payload, WebhookSignature::generateSignatureHeader($payload, 'whsec_other_secret')];
        }],
        '署名の後に本文を書き換えた' => [function (): array {
            $payload = stripeEventPayload('checkout.session.completed', stripeSessionBody());

            return [str_replace('1950', '1', $payload), stripeSign($payload)];
        }],
        '古い署名（6 分前）' => [function (): array {
            $payload = stripeEventPayload('checkout.session.completed', stripeSessionBody());

            return [$payload, stripeSign($payload, time() - 360)];
        }],
        '署名は正しいが JSON でない' => [fn () => ['not json', stripeSign('not json')]],
        '署名は正しいがイベントでない' => [function (): array {
            $payload = json_encode(['object' => 'checkout.session', 'id' => 'cs_test_1'], JSON_THROW_ON_ERROR);

            return [$payload, stripeSign($payload)];
        }],
        '署名は正しいが data.object が無い' => [function (): array {
            $payload = json_encode(['object' => 'event', 'id' => 'evt_test_1', 'type' => 'x', 'livemode' => false], JSON_THROW_ON_ERROR);

            return [$payload, stripeSign($payload)];
        }],
    ]);

    it('5 分のずれまでは通る', function (): void {
        $payload = stripeEventPayload('checkout.session.completed', stripeSessionBody());

        expect(stripeGateway(stripeRecorder())->constructWebhookEvent($payload, stripeSign($payload, time() - 290))->id)->toBe('evt_test_1');
    });

    it('STRIPE_WEBHOOK_SECRET が空なら、検証せずに止める', function (): void {
        $payload = stripeEventPayload('checkout.session.completed', stripeSessionBody());

        expect(fn () => (new StripePhpGateway(STRIPE_TEST_SECRET, ''))->constructWebhookEvent($payload, 't=1,v1=x'))
            ->toThrow(LogicException::class, 'STRIPE_WEBHOOK_SECRET が空です。');
    });
});

describe('ログ', function (): void {
    it('Stripe が断った例外を記録しても、SDK の文（伏せた鍵の末尾）は出ず、状態・コード・request_id が出る', function (): void {
        $path = sys_get_temp_dir().'/stripe-gateway-test-'.bin2hex(random_bytes(6)).'.log';
        config([
            'logging.channels.stripe_gateway_test' => ['driver' => 'single', 'path' => $path],
            'logging.default' => 'stripe_gateway_test',
        ]);
        $http = stripeRecorder()->respond(401, ['error' => [
            'type' => 'invalid_request_error',
            'code' => 'api_key_expired',
            'message' => 'Invalid API Key provided: rk_test_****_key',
        ]], ['Request-Id' => 'req_test_log']);

        try {
            stripeCreateSession(stripeGateway($http));
            $this->fail('StripeRequestFailed が投げられませんでした');
        } catch (StripeRequestFailed $e) {
            report($e);
        }

        try {
            $log = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        expect($log)->toContain('HTTP 401')
            ->toContain('req_test_log')
            ->toContain('api_key_expired')
            ->not->toContain('Invalid API Key')
            ->not->toContain('****')
            ->not->toContain('AuthenticationException')
            ->not->toContain('[previous exception]');
    });
});
