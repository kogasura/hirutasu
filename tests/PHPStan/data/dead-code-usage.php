<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data\DeadCode;

use App\Support\Crypto\Tokens;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;

/*
| 使っていない物の検出の受け持ち（phpstan/rules の LaravelRuntimeUsageProvider・BladeReferenceUsageProvider）の試験の見本。
| 走らせない。Blade の見本は data/views の下。
*/

/** route に載っていない controller（同じ名前の index が route にあっても、クラスが違えば使っていない） */
final class UnroutedController
{
    public function index(): void {}
}

/** コンテナが作れる constructor（クラスの型と、既定の値のある字） */
final class AutowiredService
{
    public function __construct(Tokens $tokens, int $limit = 3) {}
}

/** コンテナが作れない constructor（既定の値の無い字） */
final class ScalarService
{
    public function __construct(string $name) {}
}

/** キューに積まないクラスの tries は、キューが読まない */
final class NotQueued
{
    /** @var int */
    public $tries = 3;
}

trait HasHook
{
    public static function bootHasHook(): void {}

    public function initializeHasHook(): void {}

    public static function helperHasHook(): void {}
}

final class ModelWithHook extends Model
{
    use HasHook;
}

/** モデルでないクラスの boot は、Laravel が呼ばない */
final class PlainWithHook
{
    use HasHook;
}

final class BladeTarget
{
    public const string LABEL = 'shown';

    public const string HIDDEN = 'hidden';

    public static function shown(): string
    {
        return 'shown';
    }

    public static function full(): string
    {
        return 'full';
    }

    public static function commented(): string
    {
        return 'commented';
    }

    public static function hidden(): string
    {
        return 'hidden';
    }
}

enum BladeEnum: string
{
    case Shown = 'SHOWN';
    case Hidden = 'HIDDEN';
}

final class BladeService
{
    public function listed(): string
    {
        return 'listed';
    }

    public function unlisted(): string
    {
        return 'unlisted';
    }
}

final class FixtureMail extends Mailable
{
    public string $mailVar = '';

    public string $unusedVar = '';
}

/** Mailable でないクラスの public のプロパティは、Blade の変数の名前が同じでも読んだとしない */
final class NotMail
{
    public string $mailVar = '';
}
