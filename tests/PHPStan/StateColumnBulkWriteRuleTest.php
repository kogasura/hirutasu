<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Hirutasu\PHPStan\StateColumnBulkWriteRule;
use PHPStan\Rules\Rule;

/**
 * StateColumnBulkWriteRule の試験。見本のファイルを解析し、エラーの文と行を固める。
 *
 * @extends LarastanRuleTestCase<StateColumnBulkWriteRule>
 */
final class StateColumnBulkWriteRuleTest extends LarastanRuleTestCase
{
    private const string TIP = 'モデルを 1 行ずつ save するか、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスで書いてください。';

    private const string MODEL = 'App\Models\RuleData\StatefulKitchen';

    protected function getRule(): Rule
    {
        return new StateColumnBulkWriteRule(self::createReflectionProvider());
    }

    public function test_禁止した書き換えごとにエラーが出る(): void
    {
        $expected = [];
        $methods = [
            17 => 'update',
            18 => 'upsert',
            19 => 'insert',
            20 => 'insertOrIgnore',
            21 => 'insertGetId',
            22 => 'increment',
            23 => 'incrementEach',
            24 => 'decrement',
            25 => 'decrementEach',
            26 => 'touch',
            27 => 'updateOrInsert',
            // モデルの静的な呼び出し
            28 => 'insert',
            // モデルから作った Builder
            29 => 'update',
            // Relation
            30 => 'update',
            // first-class callable
            42 => 'update',
            // nullsafe の鎖の後ろ
            44 => 'update',
            49 => 'rawUpdate',
            // 定数の文字列で決める名前
            63 => 'update',
        ];

        foreach ($methods as $line => $method) {
            $expected[] = ['状態の列を持つ '.self::MODEL." は、Builder の {$method} で一括に書き換えられません。", $line, self::TIP];
        }

        // モデルの実体の increment・decrement と、Builder へ流れる insert
        $instanceMethods = [
            51 => 'increment',
            52 => 'incrementQuietly',
            53 => 'incrementEach',
            54 => 'incrementEachQuietly',
            55 => 'decrement',
            56 => 'decrementQuietly',
            57 => 'decrementEach',
            58 => 'decrementEachQuietly',
            60 => 'insert',
            // nullsafe の鎖の 2 つめより後ろ
            75 => 'increment',
            76 => 'increment',
        ];

        foreach ($instanceMethods as $line => $method) {
            $expected[] = ['状態の列を持つ '.self::MODEL." は、モデルの {$method} で書き換えられません（saving を通りません）。", $line, self::TIP];
        }

        usort($expected, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

        $this->analyse([
            __DIR__.'/data/state-column-bulk-write-forbidden.php',
        ], $expected);
    }

    public function test_属性の付いた_services_と_support_のクラスでは出ない(): void
    {
        $this->analyse([
            __DIR__.'/data/state-column-bulk-write-allowed.php',
            __DIR__.'/data/state-column-bulk-write-support.php',
        ], []);
    }
}
