<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * 日時の列を UTC で書く（設計書 §8 の「時刻は UTC」）。
 * 本体は渡した時刻の時間帯のまま書くので、JST の時刻を渡すと 9 時間ずれる。ここで UTC に直す。
 * 直すのは日時の列（datetime・immutable_datetime の cast と created_at・updated_at・deleted_at）だけ。
 * DATE の列（date・immutable_date の cast）は渡した日のまま書く。UTC に直すと日がずれるため。
 * 列は属性に入れるとき（setAttribute）に見る。本体の fromDateTime は列の名前を知らないので使わない。
 * 本体が作る今の時刻（created_at・updated_at など）は、アプリの時間帯（UTC）で作られるので直さなくてよい。
 * 直すのはモデルの属性に入れる値だけ。where や一括の書き換えに渡す時刻は、呼ぶ側で UTC に直す。
 *
 * @phpstan-require-extends Model
 */
trait StoresDatesInUtc
{
    /**
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    public function setAttribute($key, $value)
    {
        if ($value !== null && $value !== '' && $this->isUtcDateTimeColumn($key)) {
            $value = $this->asDateTime($value)->utc();
        }

        return parent::setAttribute($key, $value);
    }

    private function isUtcDateTimeColumn(string $key): bool
    {
        return $this->isDateAttribute($key) && ! $this->hasCast($key, ['date', 'immutable_date']);
    }
}
