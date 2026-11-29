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
    private const string MEMORY_LIMIT = '1G';

    /**
     * PHPStan の入れ物は、作るときにエラーと例外の受け手を張り、外さない。試験の外で先に作り、張られた受け手を作る前に戻す。
     * 残すと、あとに走る Laravel の試験が受け手を全部外し、PHPUnit が試験を risky と見なす。
     * 入れ物はとっておかれ、2 つめのクラスでは何も張られないので、数ではなく前の値と比べて外す。
     * Laravel を起こしたときと同じく、全体の別名 DB も張る（composer analyse では Larastan が Laravel を起こして張る）。
     * PHPStan を中で動かすので、既定のメモリでは足りない。phpunit.xml で全部の試験の既定にせず、この試験が走るときに上げる。
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        ini_set('memory_limit', self::MEMORY_LIMIT);

        $errorHandler = get_error_handler();
        $exceptionHandler = get_exception_handler();

        self::getContainer();

        while (! in_array(get_error_handler(), [$errorHandler, null], true)) {
            restore_error_handler();
        }

        while (! in_array(get_exception_handler(), [$exceptionHandler, null], true)) {
            restore_exception_handler();
        }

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
