<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Models\ServiceDay;
use Hirutasu\PHPStan\StateColumnBulkWriteRule;
use PHPStan\Rules\Rule;

/**
 * お弁当の日（ServiceDay）の状態の列（status）の一括の書き換えを、StateColumnBulkWriteRule が止めるか。
 * 見本のモデルでなく本物のモデルで、HasStateColumns の印が効いているかを見る。
 *
 * @extends LarastanRuleTestCase<StateColumnBulkWriteRule>
 */
final class ServiceDayStateColumnRuleTest extends LarastanRuleTestCase
{
    private const string TIP = 'モデルを 1 行ずつ save するか、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスで書いてください。';

    protected function getRule(): Rule
    {
        return new StateColumnBulkWriteRule(self::createReflectionProvider());
    }

    public function test_属性の無い所での一括の書き換えにエラーが出る(): void
    {
        $expected = [];

        foreach ([16 => 'update', 17 => 'upsert', 18 => 'insert', 19 => 'update'] as $line => $method) {
            $expected[] = ['状態の列を持つ '.ServiceDay::class." は、Builder の {$method} で一括に書き換えられません。", $line, self::TIP];
        }

        $this->analyse([__DIR__.'/data/service-day-bulk-write.php'], $expected);
    }
}
