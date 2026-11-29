<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use LogicException;

/**
 * 監査の行を書く口（設計書 §7・§14-2）。
 * 業務のトランザクションの中でしか書けない。書けなければ例外を投げ、業務ごと戻す。
 * 例外を握りつぶして業務を確定させない（監査の無い業務が残る）。
 */
final class AuditLogger
{
    /** metadata の一番上に置けるキー */
    private const array TOP_LEVEL_KEYS = ['event', 'eventId', 'detail'];

    /**
     * metadata に置けないキー（PII と IP）。小文字にして区切りを外した形で比べる。
     */
    private const array FORBIDDEN_KEYS = [
        'ip',
        'ipaddress',
        'email',
        'mail',
        'phone',
        'tel',
        'nickname',
        'name',
        'address',
        'useragent',
    ];

    /**
     * この語で終わるキーも置けない（clientIp・remote_addr・owner_name など）。
     * name・ip・tel で終わる語は業務のキー（kitchenName・zip・hotel）とぶつかるので、ここには入れない。
     */
    private const array FORBIDDEN_SUFFIXES = [
        'ipaddress',
        'ipaddr',
        'clientip',
        'remoteip',
        'remoteaddr',
        'forwardedfor',
        'useragent',
        'ownername',
        'fullname',
        'username',
    ];

    /**
     * この語を含むキーも置けない（emailAddress・phone_no・mailTo など）。業務のキーとぶつかりにくい語だけ。
     */
    private const array FORBIDDEN_PARTS = [
        'email',
        'phone',
        'nickname',
    ];

    /**
     * @param  array<string, mixed>  $metadata  一番上のキーは event・eventId・detail だけ。PII と IP を入れない。
     *
     * @throws LogicException トランザクションの外で呼んだとき
     * @throws InvalidArgumentException metadata の形が違うとき
     */
    public function write(
        ActorType $actor,
        ?int $actorId,
        string $action,
        ?string $targetType = null,
        int|string|null $targetId = null,
        array $metadata = [],
    ): AuditLog {
        if (DB::transactionLevel() <= 0) {
            throw new LogicException('監査の行は、業務のトランザクションの中で書いてください。');
        }

        // 検査は、実際に書く形に掛ける
        $normalized = self::normalizeMetadata($metadata);
        self::assertMetadata($normalized);

        $log = new AuditLog;
        $log->actor_type = $actor;
        $log->actor_id = $actorId;
        $log->action = $action;
        $log->target_type = $targetType;
        $log->target_id = $targetId === null ? null : (string) $targetId;
        $log->metadata = $normalized === [] ? null : $normalized;
        $log->created_at = CarbonImmutable::now('UTC');
        $log->save();

        return $log;
    }

    /**
     * 実際に DB に書く形（JSON）にそろえる。物・Collection・モデルの中のキーも検査で見られるようにする。
     *
     * @param  array<mixed>  $metadata
     * @return array<mixed>
     *
     * @throws InvalidArgumentException JSON にできないとき
     */
    private static function normalizeMetadata(array $metadata): array
    {
        try {
            $normalized = json_decode(json_encode($metadata, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('監査の metadata を JSON にできません。', 0, $e);
        }

        return is_array($normalized) ? $normalized : [];
    }

    /**
     * @param  array<mixed>  $metadata
     */
    private static function assertMetadata(array $metadata): void
    {
        foreach (array_keys($metadata) as $key) {
            if (! in_array($key, self::TOP_LEVEL_KEYS, true)) {
                throw new InvalidArgumentException('監査の metadata の一番上のキーは event・eventId・detail だけです。');
            }
        }

        self::assertNoForbiddenKeys($metadata);
    }

    /**
     * どの深さにも PII と IP のキーが無いことを確かめる。
     *
     * @param  array<mixed>  $values
     */
    private static function assertNoForbiddenKeys(array $values): void
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && self::isForbiddenKey(self::normalizeKey($key))) {
                // 入力から来たキーかもしれないので、キーの名前は文に入れない
                throw new InvalidArgumentException('監査の metadata に PII や IP のキーは入れられません。');
            }

            if (is_array($value)) {
                self::assertNoForbiddenKeys($value);
            }
        }
    }

    /**
     * 大小と区切り（_ - . 空白）の違いを消す。ipAddress・IP_ADDRESS・ip-address は同じ ipaddress になる。
     */
    private static function normalizeKey(string $key): string
    {
        return strtolower((string) preg_replace('/[\s_\-.]+/u', '', $key));
    }

    private static function isForbiddenKey(string $normalized): bool
    {
        if (in_array($normalized, self::FORBIDDEN_KEYS, true)) {
            return true;
        }

        foreach (self::FORBIDDEN_SUFFIXES as $suffix) {
            if (str_ends_with($normalized, $suffix)) {
                return true;
            }
        }

        foreach (self::FORBIDDEN_PARTS as $part) {
            if (str_contains($normalized, $part)) {
                return true;
            }
        }

        return false;
    }
}
