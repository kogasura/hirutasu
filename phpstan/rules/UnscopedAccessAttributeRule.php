<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;

/**
 * 属性 UnscopedAccess を付けた所と reason を確かめる（設計書 §11-2 の 2）。
 * 付けてよいのは App\Services と App\Support のクラスだけ。reason は空にできない。
 * trait も見るために、InClassNode ではなく ClassLike の節で見る。
 *
 * @implements Rule<ClassLike>
 */
final class UnscopedAccessAttributeRule implements Rule
{
    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    public function getNodeType(): string
    {
        return ClassLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $name = $node->namespacedName?->toString();

        return $name !== null && $this->reflectionProvider->hasClass($name)
            ? UnscopedQueryRule::checkAttribute($this->reflectionProvider->getClass($name))
            : [];
    }
}
