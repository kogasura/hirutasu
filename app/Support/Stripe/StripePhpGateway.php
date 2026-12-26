<?php

declare(strict_types=1);

namespace App\Support\Stripe;

use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Dto\CheckoutSessionState;
use App\Support\Stripe\Dto\PayerContact;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\Exceptions\AlreadyRefunded;
use App\Support\Stripe\Exceptions\CheckoutExpireRejected;
use App\Support\Stripe\Exceptions\InvalidWebhookEvent;
use App\Support\Stripe\Exceptions\StripeIdempotencyConflict;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Attributes\Config;
use JsonException;
use LogicException;
use ReflectionClass;
use SensitiveParameter;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\ExceptionInterface;
use Stripe\Exception\SignatureVerificationException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Webhook;
use Stripe\WebhookSignature;

/**
 * stripe-php で Stripe を呼ぶ StripeGateway。
 *
 * 決まり（設計書 §12-1）:
 * - 打ち切り 10 秒・再試行 1 回（最悪 20.5 秒）。再試行は SDK の CurlClient がする。
 * - API の版は持たず、入れた stripe-php の版に固定された値（Stripe\Util\ApiVersion::CURRENT）を使う（M3 の計画 A-11）。
 * - SDK の例外は外へ出さず、App\Support\Stripe\Exceptions の型にする。
 * - SDK の例外は previous に付けない（SDK の文に Stripe の返事の文が入る）。HTTP の状態・コード・request_id だけを写す。
 * - テストの鍵のとき、Stripe は返事に Stripe-Notice の見出しを付けることがあり、SDK はそれを E_USER_WARNING で出す。
 *   Laravel は warning を例外にするので、そのままだと通った要求が失敗に見える。呼んでいる間、この知らせだけを握りつぶす。
 *   ほかの warning（mbstring が無い・呼び方の誤りなど）は前のハンドラに渡す（黙って通さない）。
 * - HTTP の client は SDK の全体で 1 つ（ApiRequestor::setHttpClient）。呼ぶたびに、この gateway の物に差し替える。
 * - 冪等キーと metadata に APP_ENV を入れる（M3 の計画 A-19）。手元と公開前の本番が同じテストのアカウントを使っても、注文 ID が重なってぶつからない。
 */
final class StripePhpGateway implements StripeGateway
{
    public const int TIMEOUT_SECONDS = 10;

    public const int CONNECT_TIMEOUT_SECONDS = 5;

    public const int MAX_NETWORK_RETRIES = 1;

    private ?string $secret;

    private ?string $webhookSecret;

    private ?string $accountId;

    private ?string $environment;

    private ClientInterface $http;

    public function __construct(
        #[SensitiveParameter, Config('services.stripe.secret')] ?string $secret = null,
        #[SensitiveParameter, Config('services.stripe.webhook_secret')] ?string $webhookSecret = null,
        #[Config('services.stripe.account_id')] ?string $accountId = null,
        ?ClientInterface $http = null,
        #[Config('app.env')] ?string $environment = null,
    ) {
        $this->secret = self::filled($secret);
        $this->webhookSecret = self::filled($webhookSecret);
        $this->accountId = self::filled($accountId);
        $this->environment = self::filled($environment);
        $this->http = $http ?? self::defaultHttpClient();
    }

    /**
     * 打ち切りの時間を付けた SDK の HTTP の client。
     */
    public static function defaultHttpClient(): CurlClient
    {
        $client = new CurlClient;
        $client->setTimeout(self::TIMEOUT_SECONDS);
        $client->setConnectTimeout(self::CONNECT_TIMEOUT_SECONDS);

        return $client;
    }

    public function isConfigured(): bool
    {
        return $this->secret !== null && $this->webhookSecret !== null && $this->accountId !== null;
    }

    public function livemode(): bool
    {
        return $this->secret !== null
            && (str_starts_with($this->secret, 'rk_live_') || str_starts_with($this->secret, 'sk_live_'));
    }

    public function accountId(): string
    {
        return $this->accountId ?? throw new LogicException('STRIPE_ACCOUNT_ID が空です。');
    }

    public function createCheckoutSession(
        int $orderId,
        array $lineItems,
        array $metadata,
        DateTimeInterface $expiresAt,
        string $successUrl,
        string $cancelUrl,
    ): CheckoutSessionCreated {
        $params = [
            'mode' => 'payment',
            'client_reference_id' => (string) $orderId,
            'line_items' => array_map(static fn (array $line): array => [
                'quantity' => $line['quantity'],
                'price_data' => [
                    'currency' => 'jpy',
                    'unit_amount' => $line['unit_amount'],
                    'product_data' => ['name' => $line['name']],
                ],
            ], $lineItems),
            // カードだけ（Q-35）。
            'allowed_payment_method_types' => ['card'],
            'expires_at' => $expiresAt->getTimestamp(),
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => [...$metadata, ...$this->appMetadata($orderId)],
            // 仮押さえだけ。代金は締めた後に確定する（D-116）。
            'payment_intent_data' => [
                'capture_method' => 'manual',
                'metadata' => $this->appMetadata($orderId),
            ],
        ];

        $session = $this->call(fn (StripeClient $client): array => $client->checkout->sessions->create(
            $params,
            ['idempotency_key' => $this->idempotencyKey('checkout', $orderId)],
        )->toArray());

        $url = self::optionalString($session, 'url')
            ?? throw new StripeRequestFailed('Stripe の決済画面に url がありません。');

        return new CheckoutSessionCreated(self::requiredString($session, 'id'), $url);
    }

    public function expireCheckoutSession(string $sessionId): CheckoutSessionState
    {
        $session = $this->call(
            fn (StripeClient $client): array => $client->checkout->sessions->expire($sessionId)->toArray(),
            static fn (ApiErrorException $e): ?StripeRequestFailed => $e->getHttpStatus() === 400
                ? new CheckoutExpireRejected('Stripe が決済画面を閉じるのを断りました（'.self::describe($e).'）。', ...self::details($e))
                : null,
        );

        return self::sessionState($session);
    }

    public function retrieveCheckoutSession(string $sessionId): CheckoutSessionState
    {
        return self::sessionState($this->call(
            fn (StripeClient $client): array => $client->checkout->sessions->retrieve($sessionId)->toArray(),
        ));
    }

    public function createRefund(int $orderId, string $paymentIntentId): RefundResult
    {
        $refund = $this->call(
            fn (StripeClient $client): array => $client->refunds->create(
                ['payment_intent' => $paymentIntentId, 'metadata' => $this->appMetadata($orderId)],
                ['idempotency_key' => $this->idempotencyKey('refund', $orderId)],
            )->toArray(),
            static fn (ApiErrorException $e): ?StripeRequestFailed => $e->getStripeCode() === 'charge_already_refunded'
                ? new AlreadyRefunded('Stripe の返事では、もう返金済みです。', ...self::details($e))
                : null,
        );

        return new RefundResult(self::requiredString($refund, 'id'), self::requiredString($refund, 'status'));
    }

    public function capturePayment(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
    {
        return self::paymentIntentState($this->call(
            fn (StripeClient $client): array => $client->paymentIntents->capture(
                $paymentIntentId,
                [],
                ['idempotency_key' => $this->idempotencyKey('capture', $orderId, $attempt)],
            )->toArray(),
        ));
    }

    public function releaseAuthorization(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
    {
        return self::paymentIntentState($this->call(
            fn (StripeClient $client): array => $client->paymentIntents->cancel(
                $paymentIntentId,
                [],
                ['idempotency_key' => $this->idempotencyKey('release', $orderId, $attempt)],
            )->toArray(),
        ));
    }

    public function retrievePaymentIntent(string $paymentIntentId): PaymentIntentState
    {
        $retrieve = fn (array $params): array => $this->call(
            static fn (StripeClient $client): array => $client->paymentIntents->retrieve($paymentIntentId, $params)->toArray(),
        );

        try {
            $intent = $retrieve(['expand' => ['latest_charge']]);
        } catch (StripeTimedOut|StripeIdempotencyConflict $e) {
            throw $e;
        } catch (StripeRequestFailed) {
            // 鍵の権限で広げるのを断られても、支払いの受けを止めない（期限は控えの値なので null にする）
            $intent = $retrieve([]);
        }

        return self::paymentIntentState($intent);
    }

    public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent
    {
        $secret = $this->webhookSecret ?? throw new LogicException('STRIPE_WEBHOOK_SECRET が空です。');

        return self::parseWebhookEvent($payload, $signatureHeader, $secret);
    }

    /**
     * 署名を確かめて、生の本文をイベントにする。秘密を外から渡せるのは、テストの FakeStripeGateway が同じ検証を通すため。
     *
     * @throws InvalidWebhookEvent
     */
    public static function parseWebhookEvent(
        string $payload,
        string $signatureHeader,
        #[SensitiveParameter] string $secret,
    ): WebhookEvent {
        // SDK は「キー=値」の形でない見出しの項目で warning を出す（Laravel では例外になる）。先に断る。
        if (array_any(explode(',', $signatureHeader), static fn (string $item): bool => ! str_contains($item, '='))) {
            throw new InvalidWebhookEvent;
        }

        try {
            WebhookSignature::verifyHeader($payload, $signatureHeader, $secret, Webhook::DEFAULT_TOLERANCE);
            $data = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (SignatureVerificationException|JsonException) {
            // SDK の文は秘密の末尾を含みうるので、元の例外を付けない。
            throw new InvalidWebhookEvent;
        }

        if (! is_array($data) || ($data['object'] ?? null) !== 'event' || ! is_bool($data['livemode'] ?? null)) {
            throw new InvalidWebhookEvent;
        }

        $id = self::optionalString($data, 'id');
        $type = self::optionalString($data, 'type');
        $object = is_array($data['data'] ?? null) ? ($data['data']['object'] ?? null) : null;

        if ($id === null || $type === null || ! is_array($object)) {
            throw new InvalidWebhookEvent;
        }

        $livemode = $data['livemode'];
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];

        if (str_starts_with($type, 'checkout.session.')) {
            return new WebhookEvent(
                id: $id,
                type: $type,
                livemode: $livemode,
                sessionId: self::optionalString($object, 'id'),
                orderId: self::orderId(self::optionalString($metadata, 'order_id') ?? self::optionalString($object, 'client_reference_id')),
                app: self::optionalString($metadata, 'app'),
                env: self::optionalString($metadata, 'env'),
                paymentStatus: self::optionalString($object, 'payment_status'),
                paymentIntentId: self::idOf($object['payment_intent'] ?? null),
                amountTotal: self::optionalInt($object, 'amount_total'),
                currency: self::optionalString($object, 'currency'),
                payer: self::payerOf($object),
            );
        }

        if (str_starts_with($type, 'refund.')) {
            return new WebhookEvent(
                id: $id,
                type: $type,
                livemode: $livemode,
                orderId: self::orderId(self::optionalString($metadata, 'order_id')),
                app: self::optionalString($metadata, 'app'),
                env: self::optionalString($metadata, 'env'),
                paymentIntentId: self::idOf($object['payment_intent'] ?? null),
                refundId: self::optionalString($object, 'id'),
                refundStatus: self::optionalString($object, 'status'),
                amount: self::optionalInt($object, 'amount'),
            );
        }

        if ($type === 'charge.refunded') {
            // 返金の ID は charge に入らないことがある（refunds を広げていないとき）。
            $refunds = is_array($object['refunds'] ?? null) ? ($object['refunds']['data'] ?? null) : null;

            return new WebhookEvent(
                id: $id,
                type: $type,
                livemode: $livemode,
                paymentIntentId: self::idOf($object['payment_intent'] ?? null),
                refundId: is_array($refunds) ? self::idOf($refunds[0] ?? null) : null,
                amount: self::optionalInt($object, 'amount_refunded'),
            );
        }

        return new WebhookEvent(id: $id, type: $type, livemode: $livemode);
    }

    /**
     * SDK を呼び、SDK の例外を自前の型にする。
     *
     * @template T
     *
     * @param  Closure(StripeClient): T  $request
     * @param  (Closure(ApiErrorException): ?StripeRequestFailed)|null  $mapError  呼ぶ物ごとの例外の当てはめ（null なら共通の物）
     * @return T
     */
    private function call(Closure $request, ?Closure $mapError = null): mixed
    {
        $secret = $this->secret ?? throw new LogicException('STRIPE_SECRET が空です。');

        ApiRequestor::setHttpClient($this->http);
        $client = new StripeClient([
            'api_key' => $secret,
            'max_network_retries' => self::MAX_NETWORK_RETRIES,
        ]);

        $previous = null;
        $previous = set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            if (self::isStripeNotice($level, $message, $file)) {
                return true; // テストの鍵のときの知らせ。要求は通っている
            }

            if (! is_callable($previous)) {
                return false;
            }

            // Laravel のハンドラは、処理したとき（deprecation を記録したときなど）に null を返す。null を処理済みと見る。
            return $previous($level, $message, $file, $line) !== false;
        });

        try {
            return $request($client);
        } catch (ApiConnectionException $e) {
            throw new StripeTimedOut('Stripe から返事がありません（打ち切り・つながらない）。', ...self::details($e));
        } catch (ApiErrorException $e) {
            $mapped = $mapError !== null ? $mapError($e) : null;

            throw $mapped ?? ($e->getHttpStatus() === 409
                ? new StripeIdempotencyConflict('同じ冪等キーの要求が Stripe でまだ処理中です（409）。', ...self::details($e))
                : new StripeRequestFailed('Stripe が要求を断りました（'.self::describe($e).'）。', ...self::details($e)));
        } catch (ExceptionInterface $e) {
            // 文は SDK の例外の型の名前だけ（SDK の文には返事の本文が入りうる）。
            throw new StripeRequestFailed('Stripe の呼び出しに失敗しました（'.(new ReflectionClass($e))->getShortName().'）。');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * SDK が Stripe-Notice の見出しを出した warning か。同じファイルの「Options found in $params」（呼び方の誤り）は除く。
     */
    private static function isStripeNotice(int $level, string $message, string $file): bool
    {
        return $level === E_USER_WARNING
            && $file === (new ReflectionClass(ApiRequestor::class))->getFileName()
            && ! str_starts_with($message, 'Options found in $params');
    }

    /**
     * 自前の例外に写す、SDK の例外の手がかり（文は写さない）。
     *
     * @return array{httpStatus: ?int, stripeCode: ?string, requestId: ?string}
     */
    private static function details(ApiErrorException $e): array
    {
        return [
            'httpStatus' => $e->getHttpStatus(),
            'stripeCode' => $e->getStripeCode(),
            'requestId' => $e->getRequestId(),
        ];
    }

    /**
     * @return array{app: string, env: string, order_id: string}
     */
    private function appMetadata(int $orderId): array
    {
        return ['app' => self::APP, 'env' => $this->environment(), 'order_id' => (string) $orderId];
    }

    /**
     * hirutasu:<APP_ENV>:<checkout|refund|capture|release>:<注文 ID>。確定と解除は、後ろに試行の印（:<$attempt>）が付く。
     *
     * @param  'checkout'|'refund'|'capture'|'release'  $operation
     */
    private function idempotencyKey(string $operation, int $orderId, ?string $attempt = null): string
    {
        return self::APP.':'.$this->environment().':'.$operation.':'.$orderId.($attempt === null ? '' : ':'.$attempt);
    }

    private function environment(): string
    {
        return $this->environment ?? throw new LogicException('APP_ENV が空です。');
    }

    /**
     * @param  array<mixed>  $session
     */
    private static function sessionState(array $session): CheckoutSessionState
    {
        return new CheckoutSessionState(
            id: self::requiredString($session, 'id'),
            status: self::requiredString($session, 'status'),
            paymentStatus: self::requiredString($session, 'payment_status'),
            paymentIntentId: self::idOf($session['payment_intent'] ?? null),
            amountTotal: self::optionalInt($session, 'amount_total'),
            currency: self::optionalString($session, 'currency'),
            payer: self::payerOf($session),
        );
    }

    /**
     * 仮押さえの期限は、広げた latest_charge の payment_method_details.card.capture_before（秒）から取る。
     *
     * @param  array<mixed>  $intent
     */
    private static function paymentIntentState(array $intent): PaymentIntentState
    {
        $captureBefore = data_get($intent, 'latest_charge.payment_method_details.card.capture_before');

        return new PaymentIntentState(
            id: self::requiredString($intent, 'id'),
            status: self::requiredString($intent, 'status'),
            captureBefore: is_int($captureBefore) ? CarbonImmutable::createFromTimestampUTC($captureBefore) : null,
        );
    }

    /**
     * 注文完了のメールの宛先と、完了画面の URL。メールが無ければ null。名前など、ほかの customer_details は写さない。
     *
     * @param  array<mixed>  $session
     */
    private static function payerOf(array $session): ?PayerContact
    {
        $details = is_array($session['customer_details'] ?? null) ? $session['customer_details'] : [];
        $email = self::optionalString($details, 'email');

        return $email === null ? null : new PayerContact($email, self::optionalString($session, 'success_url'));
    }

    /**
     * 例外の文に載せる HTTP の状態と Stripe のコード（値や本文は載せない）。
     */
    private static function describe(ApiErrorException $e): string
    {
        return 'HTTP '.($e->getHttpStatus() ?? '-').'・コード '.($e->getStripeCode() ?? '-');
    }

    private static function filled(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }

    /**
     * 注文 ID の文字（1 以上の整数の形）を数にする。形が違えば null。
     */
    private static function orderId(?string $value): ?int
    {
        return $value !== null && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1 ? (int) $value : null;
    }

    /**
     * ID の文字か、広げた物（id を持つ配列）から ID を取る。
     */
    private static function idOf(mixed $value): ?string
    {
        if (is_array($value)) {
            return self::optionalString($value, 'id');
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function requiredString(array $data, string $key): string
    {
        return self::optionalString($data, $key)
            ?? throw new StripeRequestFailed("Stripe の返事の形が違います（{$key} がありません）。");
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function optionalInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }
}
