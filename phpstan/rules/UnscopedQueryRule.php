<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Type;

/**
 * scope を外すこと・DB の facade・素の SQL を、決まった所の外で使うとエラーにする（設計書 §11-2 の 2）。
 * 決まった所は、属性 UnscopedAccess を付けた App\Services と App\Support のクラス。
 * 型で見るので、別名・app('db')・注入でもすり抜けない。
 * 属性を付けた所と reason の検査は UnscopedAccessAttributeRule が受け持つ。
 *
 * @implements Rule<Expr>
 */
final class UnscopedQueryRule implements Rule
{
    private const string ATTRIBUTE = 'App\Support\Database\UnscopedAccess';

    /** 属性を付けてよい名前空間 */
    private const array ALLOWED_NAMESPACES = ['App\Services\\', 'App\Support\\'];

    private const string DB_FACADE = 'Illuminate\Support\Facades\DB';

    /** DB の facade で、どこでも呼んでよいもの（小文字） */
    private const array ALLOWED_DB_FACADE_METHODS = ['transaction', 'transactionlevel', 'aftercommit'];

    /** メソッドを呼ぶだけでエラーにする型 */
    private const array CONNECTION_CLASSES = [
        'Illuminate\Database\ConnectionInterface',
        'Illuminate\Database\DatabaseManager',
    ];

    /** scope を外すメソッド（小文字） */
    private const array UNSCOPED_METHODS = [
        'withoutglobalscope',
        'withoutglobalscopes',
        'tobase',
        'getquery',
        'newquerywithoutscopes',
        'newquerywithoutscope',
    ];

    /** scope を外すメソッドを持つ型（Eloquent の Builder・Relation・モデル） */
    private const array ELOQUENT_CLASSES = [
        'Illuminate\Contracts\Database\Eloquent\Builder',
        'Illuminate\Database\Eloquent\Model',
    ];

    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    /**
     * 呼び出しと、first-class callable（DB::table(...) など）の両方を受けるため Expr にする。
     */
    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $call = self::callOf($node);

        if ($call === null || self::isAllowedScope($scope)) {
            return [];
        }

        $method = $call->name instanceof Identifier ? $call->name->toString() : null;
        $classes = $call instanceof StaticCall
            ? self::staticCallClasses($call, $scope, $this->reflectionProvider)
            : $scope->getType($call->var)->getObjectClassReflections();

        foreach ($classes as $class) {
            $message = self::violation($call instanceof StaticCall, $class, $method);

            if ($message !== null) {
                return [
                    RuleErrorBuilder::message($message)
                        ->identifier('hirutasu.unscopedQuery')
                        ->tip('使ってよいのは、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスだけです。')
                        ->build(),
                ];
            }
        }

        return [];
    }

    /**
     * メソッドの呼び出しなら、その節を返す。first-class callable は元の呼び出しを取り出す。
     */
    public static function callOf(Node $node): MethodCall|StaticCall|null
    {
        // @phpstan-ignore phpstanApi.instanceofAssumption, phpstanApi.instanceofAssumption (Rule の受ける節の型は 1 つだけ。呼び出しと callable の節を 1 つのルールで見るため instanceof で分ける)
        if ($node instanceof MethodCallableNode || $node instanceof StaticMethodCallableNode) {
            $node = $node->getOriginalNode();
        }

        return $node instanceof MethodCall || $node instanceof StaticCall ? $node : null;
    }

    /**
     * 今のクラスが、正しく付けた UnscopedAccess を持つか。
     */
    public static function isAllowedScope(Scope $scope): bool
    {
        $class = $scope->getClassReflection();

        if ($class === null || ! self::isAllowedNamespace($class->getName())) {
            return false;
        }

        foreach ($class->getAttributes() as $attribute) {
            if ($attribute->getName() === self::ATTRIBUTE) {
                return self::hasReason($attribute->getArgumentTypes());
            }
        }

        return false;
    }

    /**
     * 属性を付けた所と reason を確かめる。
     *
     * @return list<IdentifierRuleError>
     */
    public static function checkAttribute(ClassReflection $class): array
    {
        $errors = [];

        foreach ($class->getAttributes() as $attribute) {
            if ($attribute->getName() !== self::ATTRIBUTE) {
                continue;
            }

            if (! self::isAllowedNamespace($class->getName())) {
                $errors[] = RuleErrorBuilder::message('UnscopedAccess を付けてよいのは、App\Services と App\Support のクラスだけです。')
                    ->identifier('hirutasu.unscopedAccessAttribute')
                    ->build();
            }

            if (! self::hasReason($attribute->getArgumentTypes())) {
                $errors[] = RuleErrorBuilder::message('UnscopedAccess の reason に、外してよい理由を書いてください。')
                    ->identifier('hirutasu.unscopedAccessAttribute')
                    ->build();
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, Type>  $arguments
     */
    private static function hasReason(array $arguments): bool
    {
        $reasons = isset($arguments['reason']) ? $arguments['reason']->getConstantStrings() : [];

        if ($reasons === []) {
            return false;
        }

        foreach ($reasons as $reason) {
            if (trim($reason->getValue()) === '') {
                return false;
            }
        }

        return true;
    }

    private static function isAllowedNamespace(string $className): bool
    {
        foreach (self::ALLOWED_NAMESPACES as $namespace) {
            if (str_starts_with($className, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 静的な呼び出しの相手のクラス。use の別名・self・static も解いて見る。
     *
     * @return list<ClassReflection>
     */
    public static function staticCallClasses(StaticCall $node, Scope $scope, ReflectionProvider $reflectionProvider): array
    {
        if ($node->class instanceof Name) {
            $name = $scope->resolveName($node->class);

            return $reflectionProvider->hasClass($name) ? [$reflectionProvider->getClass($name)] : [];
        }

        $type = $scope->getType($node->class);

        return [
            ...$type->getObjectClassReflections(),
            ...$type->getClassStringObjectType()->getObjectClassReflections(),
        ];
    }

    /**
     * 決まった所の外で使ってはいけない呼び出しなら、その文を返す。
     */
    private static function violation(bool $static, ClassReflection $class, ?string $method): ?string
    {
        $shown = $method ?? '（名前を式で決める呼び出し）';
        $lower = $method === null ? null : strtolower($method);

        if ($static && $class->is(self::DB_FACADE)) {
            return $lower !== null && in_array($lower, self::ALLOWED_DB_FACADE_METHODS, true)
                ? null
                : "DB の facade の {$shown} は、決まった所でしか使えません。";
        }

        if (! $static && self::isAny($class, self::CONNECTION_CLASSES)) {
            return "DB の接続（{$class->getName()}）の {$shown} は、決まった所でしか使えません。";
        }

        if ($lower !== null && in_array($lower, self::UNSCOPED_METHODS, true) && self::isAny($class, self::ELOQUENT_CLASSES)) {
            return "scope を外す {$shown} は、決まった所でしか使えません。";
        }

        return null;
    }

    /**
     * @param  list<string>  $classNames
     */
    private static function isAny(ClassReflection $class, array $classNames): bool
    {
        foreach ($classNames as $className) {
            if ($class->is($className)) {
                return true;
            }
        }

        return false;
    }
}
