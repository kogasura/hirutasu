<?php

declare(strict_types=1);

use App\Support\Mail\ResendClientFactory;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\Mail;

/**
 * private な中身を取り出す（打ち切りの値は外から見えないので）。
 */
function resendPrivate(object $object, string $property): mixed
{
    $reflection = new ReflectionProperty($object, $property);

    return $reflection->getValue($object);
}

it('resend の送り手は、10 秒で打ち切る Guzzle を使う', function (): void {
    config(['services.resend.key' => 're_test_not_a_real_key']);

    $transport = Mail::mailer('resend')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ResendTransport::class);

    $client = resendPrivate($transport, 'resend');
    $transporter = resendPrivate($client, 'transporter');
    $http = resendPrivate($transporter, 'client');

    expect($http)->toBeInstanceOf(GuzzleClient::class);
    assert($http instanceof GuzzleClient);
    $config = resendPrivate($http, 'config');
    assert(is_array($config));
    expect($config['timeout'])->toBe(ResendClientFactory::TIMEOUT_SECONDS)
        ->and($config['connect_timeout'])->toBe(ResendClientFactory::CONNECT_TIMEOUT_SECONDS);
});

it('Resend の鍵が空なら、黙って送り手を作らずに止める', function (): void {
    config(['services.resend.key' => '']);

    expect(fn () => Mail::mailer('resend')->getSymfonyTransport())
        ->toThrow(InvalidArgumentException::class, 'RESEND_API_KEY が空です。');
});
