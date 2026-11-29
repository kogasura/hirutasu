<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * 状態の列を持つモデル（HasStateColumns）の一括の書き換えを止める（設計書 §11-2 の 7）。
 * 一括の書き換えは saving の event を通らず、状態の列の守りを素通りするため。
 * 使ってよいのは、UnscopedAccess を付けた App\Services と App\Support のクラスだけ。
 *
 * @implements Rule<CallLike>
 */
final class StateColumnBulkWriteRule implements Rule
{
    private const string STATE_INTERFACE = 'App\Models\Contracts\HasStateColumns';

    private const string MODEL = 'Illuminate\Database\Eloquent\Model';

    /** 名前がこれと同じなら一括の書き換え（小文字） */
    private const array BULK_METHODS = ['update', 'upsert', 'touch', 'updateorinsert'];

    /** 名前がこれで始まれば一括の書き換え（小文字） */
    private const array BULK_PREFIXES = ['insert', 'increment', 'decrement'];

    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof MethodCall && ! $node instanceof StaticCall) {
            return [];
        }

        if (! $node->name instanceof Identifier || ! self::isBulkWrite($node->name->toLowerString())) {
            return [];
        }

        if (UnscopedQueryRule::isAllowedScope($scope)) {
            return [];
        }

        $model = $node instanceof StaticCall
            ? $this->staticCallModel($node, $scope)
            : self::builderModel($scope, $node);

        if ($model === null) {
            return [];
        }

        return [
            RuleErrorBuilder::message("状態の列を持つ {$model} は、Builder の {$node->name->toString()} で一括に書き換えられません。")
                ->identifier('hirutasu.stateColumnBulkWrite')
                ->tip('モデルを 1 行ずつ save するか、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスで書いてください。')
                ->build(),
        ];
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
     */
    private static function builderModel(Scope $scope, MethodCall $node): ?string
    {
        $type = $scope->getType($node->var);
        $models = [
            ...$type->getTemplateType('Illuminate\Database\Eloquent\Builder', 'TModel')->getObjectClassReflections(),
            ...$type->getTemplateType('Illuminate\Database\Eloquent\Relations\Relation', 'TRelatedModel')->getObjectClassReflections(),
        ];

        foreach ($models as $class) {
            if (self::hasStateColumns($class)) {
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
        if ($node->class instanceof Name) {
            $name = $scope->resolveName($node->class);
            $classes = $this->reflectionProvider->hasClass($name) ? [$this->reflectionProvider->getClass($name)] : [];
        } else {
            $type = $scope->getType($node->class);
            $classes = [
                ...$type->getObjectClassReflections(),
                ...$type->getClassStringObjectType()->getObjectClassReflections(),
            ];
        }

        foreach ($classes as $class) {
            if ($class->is(self::MODEL) && self::hasStateColumns($class)) {
                return $class->getName();
            }
        }

        return null;
    }

    private static function hasStateColumns(ClassReflection $class): bool
    {
        return $class->is(self::STATE_INTERFACE);
    }
}
