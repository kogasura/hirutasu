<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Hirutasu\PHPStan\UnscopedAccessAttributeRule;
use PHPStan\Rules\Rule;

/**
 * UnscopedAccessAttributeRule の試験。見本のファイルを解析し、エラーの文と行を固める。
 *
 * @extends LarastanRuleTestCase<UnscopedAccessAttributeRule>
 */
final class UnscopedAccessAttributeRuleTest extends LarastanRuleTestCase
{
    protected function getRule(): Rule
    {
        return new UnscopedAccessAttributeRule(self::createReflectionProvider());
    }

    public function test_属性を_services_と_support_の外に付けるとエラー(): void
    {
        $this->analyse([__DIR__.'/data/unscoped-access-misplaced.php'], [
            ['UnscopedAccess を付けてよいのは、App\Services と App\Support のクラスだけです。', 13],
            ['UnscopedAccess を付けてよいのは、App\Services と App\Support のクラスだけです。', 25],
        ]);
    }

    public function test_reason_が空でエラー(): void
    {
        $this->analyse([__DIR__.'/data/unscoped-access-empty-reason.php'], [
            ['UnscopedAccess の reason に、外してよい理由を書いてください。', 13],
            ['UnscopedAccess の reason に、外してよい理由を書いてください。', 25],
            ['UnscopedAccess の reason に、外してよい理由を書いてください。', 37],
        ]);
    }

    public function test_services_と_support_で_reason_のある属性は出ない(): void
    {
        $this->analyse([
            __DIR__.'/data/unscoped-access-allowed.php',
            __DIR__.'/data/unscoped-access-support.php',
        ], []);
    }
}
