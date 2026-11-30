<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Models\Order;
use Hirutasu\PHPStan\StateColumnBulkWriteRule;
use PHPStan\Rules\Rule;

/**
 * 注文（Order）の状態の列の一括の書き換えを、StateColumnBulkWriteRule が止めるか。
 * 見本のモデルでなく本物のモデルで、HasStateColumns の印が効いているかを見る。
 *
 * @extends LarastanRuleTestCase<StateColumnBulkWriteRule>
 */
final class OrderStateColumnRuleTest extends LarastanRuleTestCase
{
    private const string TIP = 'モデルを 1 行ずつ save するか、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスで書いてください。';

    protected function getRule(): Rule
    {
        return new StateColumnBulkWriteRule(self::createReflectionProvider());
    }

    public function test_属性の無い所での一括の書き換えにエラーが出る(): void
    {
        $expected = [];

        foreach ([16 => 'update', 17 => 'update', 18 => 'upsert'] as $line => $method) {
            $expected[] = ['状態の列を持つ '.Order::class." は、Builder の {$method} で一括に書き換えられません。", $line, self::TIP];
        }

        $this->analyse([__DIR__.'/data/order-bulk-write.php'], $expected);
    }
}
