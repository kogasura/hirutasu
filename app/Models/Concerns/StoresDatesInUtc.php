<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * 日時の列を UTC で書く（設計書 §8 の「時刻は UTC」）。
 * 本体は渡した時刻の時間帯のまま書くので、JST の時刻を渡すと 9 時間ずれる。ここで UTC に直す。
 * 直すのは列に書く値だけ。where に渡す時刻は、呼ぶ側で UTC に直す。
 * date の cast（お弁当の日の DATE の列）にも効いて日がずれるので、DATE の列を持つモデルには付けない。
 */
trait StoresDatesInUtc
{
    /**
     * @param  mixed  $value
     * @return mixed
     */
    public function fromDateTime($value)
    {
        if (empty($value)) {
            return $value;
        }

        return $this->asDateTime($value)->utc()->format($this->getDateFormat());
    }
}
