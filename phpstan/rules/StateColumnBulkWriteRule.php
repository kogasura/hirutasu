<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeCombinator;

/**
 * 状態の列を持つモデル（HasStateColumns）の一括の書き換えを止める（設計書 §11-2 の 7）。
 * 一括の書き換えは saving の event を通らず、状態の列の守りを素通りするため。
 * モデルの実体の increment・decrement（*Quietly を含む）と、Builder へ流れる insert なども saving を通らないので止める。
 * 名前を式で決める呼び出しは、型が定数の文字列ならその値で見る。決められないものは UnscopedQueryRule が止める。
 * 使ってよいのは、UnscopedAccess を付けた App\Services と App\Support のクラスだけ。
 *
 * @implements Rule<Expr>
 */
final class StateColumnBulkWriteRule implements Rule
{
    private const string STATE_INTERFACE = 'App\Models\Contracts\HasStateColumns';

    private const string MODEL = 'Illuminate\Database\Eloquent\Model';

    /** 名前がこれと同じなら一括の書き換え（小文字） */
    private const array BULK_METHODS = ['update', 'upsert', 'touch', 'updateorinsert', 'rawupdate'];

    /** モデルの実体では save を通るので、一括の書き換えにならないもの（小文字） */
    private const array MODEL_SAVING_METHODS = ['update', 'touch'];

    /** 名前がこれで始まれば一括の書き換え（小文字） */
    private const array BULK_PREFIXES = ['insert', 'increment', 'decrement'];

    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    /**
     * 呼び出しと、first-class callable（Kitchen::query()->update(...) など）の両方を受けるため Expr にする。
     */
    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $call = UnscopedQueryRule::callOf($node);
        $names = $call === null ? null : UnscopedQueryRule::methodNames($call, $scope);

        if ($call === null || $names === null || UnscopedQueryRule::isAllowedScope($scope)) {
            return [];
        }

        foreach ($names as $name) {
            $message = $this->violation($call, $scope, $name);

            if ($message !== null) {
                return [
                    RuleErrorBuilder::message($message)
                        ->identifier('hirutasu.stateColumnBulkWrite')
                        ->tip('モデルを 1 行ずつ save するか、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスで書いてください。')
                        ->build(),
                ];
            }
        }

        return [];
    }

    private function violation(MethodCall|StaticCall $call, Scope $scope, string $name): ?string
    {
        $lower = strtolower($name);

        if (! self::isBulkWrite($lower)) {
            return null;
        }

        if ($call instanceof StaticCall) {
            $model = $this->staticCallModel($call, $scope);

            return $model === null ? null : "状態の列を持つ {$model} は、Builder の {$name} で一括に書き換えられません。";
        }

        $model = self::builderModel($scope, $call);

        if ($model !== null) {
            return "状態の列を持つ {$model} は、Builder の {$name} で一括に書き換えられません。";
        }

        $model = in_array($lower, self::MODEL_SAVING_METHODS, true) ? null : self::instanceModel($scope, $call);

        return $model === null ? null : "状態の列を持つ {$model} は、モデルの {$name} で書き換えられません（saving を通りません）。";
    }

    private static function isBulkWrite(string $method): bool
    {
        if (in_array($method, self::BULK_METHODS, true)) {
            return true;
        }

        foreach (self::BULK_PREFIXES as $prefix) {
            if (str_starts_with($method, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builder・Relation の型引数のモデルのうち、状態の列を持つものの名前。
     * nullsafe の鎖の後ろでは受け手に null が混ざるので、外してから型引数を引く。
     */
    private static function builderModel(Scope $scope, MethodCall $node): ?string
    {
        $type = TypeCombinator::removeNull($scope->getType($node->var));
        $models = [
            ...$type->getTemplateType('Illuminate\Database\Eloquent\Builder', 'TModel')->getObjectClassReflections(),
            ...$type->getTemplateType('Illuminate\Database\Eloquent\Relations\Relation', 'TRelatedModel')->getObjectClassReflections(),
        ];

        foreach ($models as $class) {
            if ($class->is(self::STATE_INTERFACE)) {
                return $class->getName();
            }
        }

        return null;
    }

    /**
     * モデルの実体（$kitchen->increment(...) など）のうち、状態の列を持つものの名前。
     * nullsafe の鎖の後ろでは受け手に null が混ざるので、外してからクラスを引く。
     */
    private static function instanceModel(Scope $scope, MethodCall $node): ?string
    {
        foreach (TypeCombinator::removeNull($scope->getType($node->var))->getObjectClassReflections() as $class) {
            if ($class->is(self::MODEL) && $class->is(self::STATE_INTERFACE)) {
                return $class->getName();
            }
        }

        return null;
    }

    /**
     * Kitchen::insert(...) のように、モデルの静的な呼び出しで Builder へ流れるもの。
     */
    private function staticCallModel(StaticCall $node, Scope $scope): ?string
    {
        $classes = UnscopedQueryRule::staticCallClasses($node, $scope, $this->reflectionProvider);

        foreach ($classes as $class) {
            if ($class->is(self::MODEL) && $class->is(self::STATE_INTERFACE)) {
                return $class->getName();
            }
        }

        return null;
    }
}
