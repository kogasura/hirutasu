<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;

/**
 * 属性 UnscopedAccess を付けた所と reason を確かめる（設計書 §11-2 の 2）。
 * 付けてよいのは App\Services と App\Support のクラスだけ。reason は空にできない。
 *
 * @implements Rule<InClassNode>
 */
final class UnscopedAccessAttributeRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return UnscopedQueryRule::checkAttribute($node->getClassReflection());
    }
}
