<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Illuminate\Support\Facades\DB;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * 独自ルールの試験の土台。composer analyse と同じく Larastan の拡張を読む。
 *
 * @template TRule of Rule
 *
 * @extends RuleTestCase<TRule>
 */
abstract class LarastanRuleTestCase extends RuleTestCase
{
    /**
     * PHPStan の入れ物は、作るときにエラーの受け手を張る。試験の外で先に作り、試験が受け手を残したと見なされないようにする。
     * Laravel を起こしたときと同じく、全体の別名 DB も張る（composer analyse では Larastan が Laravel を起こして張る）。
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::getContainer();

        if (! class_exists('DB', false)) {
            class_alias(DB::class, 'DB');
        }
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__, 2).'/vendor/larastan/larastan/extension.neon'];
    }
}
