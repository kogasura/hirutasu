<?php

declare(strict_types=1);

namespace App\Support\Mail;

use GuzzleHttp\Client as GuzzleClient;
use InvalidArgumentException;
use Resend\Client;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;

/**
 * 打ち切りの時間を付けた Resend の client を作る（設計書 §9-7「1 通 10 秒で打ち切る」）。
 * Resend::client() は打ち切りの無い Guzzle を作るので、Resend が返事をしないと worker が止まったままになる。
 * ジョブの $timeout は pcntl が無いと効かない（ロリポップの CLI にあるかは未確認）ので、HTTP の側で切る。
 * 中の作りは resend-php の Resend::client() を写した物。resend-php を上げたら、ここも見直す。
 * 向き先は api.resend.com に決め打ちし、RESEND_BASE_URL はわざと読まない（本番の送り先を env で変えさせない）。
 */
final class ResendClientFactory
{
    public const int TIMEOUT_SECONDS = 10;

    public const int CONNECT_TIMEOUT_SECONDS = 5;

    public static function make(#[\SensitiveParameter] string $apiKey): Client
    {
        if ($apiKey === '') {
            throw new InvalidArgumentException('RESEND_API_KEY が空です。');
        }

        $http = new GuzzleClient([
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
        ]);

        return new Client(new HttpTransporter(
            $http,
            BaseUri::from('api.resend.com'),
            Headers::withAuthorization(ApiKey::from($apiKey)),
        ));
    }
}
