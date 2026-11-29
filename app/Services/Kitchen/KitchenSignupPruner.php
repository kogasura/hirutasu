<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 期限の切れた登録の行（kitchen_signups）を消す（設計書 §10-3・§9-6）。
 * 期限から 1 日を過ぎた行を、使った行も使っていない行も消す。同意の写しはアカウントの行にある。
 * 登録の行は店の持ち物ではなく、店の文脈の外で消す。
 */
#[UnscopedAccess(reason: '期限の切れた登録の行を、店の文脈の外で消す')]
final class KitchenSignupPruner
{
    /**
     * @param  DateTimeInterface  $now  今の時刻。PHP で決めて渡す（SQL の NOW() を使わない）
     * @param  float  $deadline  打ち切りの時刻（microtime(true) の値）。過ぎたら次の回を始めない
     * @param  int  $batch  1 回に消す行の数
     * @return int 消した行の数
     *
     * @throws InvalidArgumentException $batch が 1 より小さいとき
     */
    public function prune(DateTimeInterface $now, float $deadline, int $batch = 500): int
    {
        if ($batch < 1) {
            throw new InvalidArgumentException('1 回に消す行の数は 1 以上にしてください。');
        }

        // 列は UTC で持つので、UTC の文字列にして比べる
        $cutoff = CarbonImmutable::instance($now)->utc()->subDay()->format('Y-m-d H:i:s.u');
        $deleted = 0;

        do {
            $count = DB::table('kitchen_signups')
                ->where('expires_at', '<=', $cutoff)
                ->orderBy('expires_at')
                ->orderBy('id')
                ->limit($batch)
                ->delete();
            $deleted += $count;
        } while ($count === $batch && microtime(true) < $deadline);

        return $deleted;
    }
}
