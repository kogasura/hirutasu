<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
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
use PHPStan\Type\TypeCombinator;

/**
 * scope を外すこと・DB の facade・素の SQL を、決まった所の外で使うとエラーにする（設計書 §11-2 の 2）。
 * 決まった所は、属性 UnscopedAccess を付けた App\Services と App\Support のクラス。
 * 型で見るので、別名・app('db')・注入でもすり抜けない。
 * 属性を付けた所と reason の検査は UnscopedAccessAttributeRule が受け持つ。
 *
 * whereRaw などの *Raw は Eloquent の Builder でも普通に使うので止めない。
 * 素の SQL に店の条件があるかは、grep のテストで補う（設計書 §11-2 の 2・P-10）。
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

    /**
     * 素のクエリビルダー。メソッドを呼ぶだけでエラーにする。
     * Eloquent の Builder も同じ Contracts の Builder を持つので、その Contracts ではなく、この実体の型で見る。
     * Eloquent の Builder の where などは Eloquent の型の呼び出しなので、ここには掛からない。
     */
    private const string QUERY_BUILDER = 'Illuminate\Database\Query\Builder';

    /** new で作るとエラーにする型 */
    private const array NEW_CLASSES = [
        self::QUERY_BUILDER,
        'Illuminate\Database\Query\Expression',
    ];

    /** scope を外すメソッド（小文字） */
    private const array UNSCOPED_METHODS = [
        'withoutglobalscope',
        'withoutglobalscopes',
        'withoutglobalscopesexcept',
        'tobase',
        'getquery',
        'newquerywithoutscopes',
        'newquerywithoutscope',
        'newmodelquery',
        'newqueryforrestoration',
        'rawupdate',
        'fromquery',
    ];

    /** scope を外すメソッドを持つ型（Eloquent の Builder・Relation・モデル） */
    private const array ELOQUENT_CLASSES = [
        'Illuminate\Contracts\Database\Eloquent\Builder',
        'Illuminate\Database\Eloquent\Model',
    ];

    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    /**
     * 呼び出し・first-class callable（DB::table(...) など）・new を受けるため Expr にする。
     */
    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $message = $this->message($node, $scope);

        if ($message === null || self::isAllowedScope($scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message($message)
                ->identifier('hirutasu.unscopedQuery')
                ->tip('使ってよいのは、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスだけです。')
                ->build(),
        ];
    }

    /**
     * 決まった所の外で使ってはいけない節なら、その文を返す。
     */
    private function message(Node $node, Scope $scope): ?string
    {
        if ($node instanceof New_) {
            return $this->newViolation($node, $scope);
        }

        $call = self::callOf($node);

        if ($call === null || $this->isInReportedChain($call, $scope)) {
            return null;
        }

        return $this->callViolation($call, $scope);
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
     * 呼ぶメソッドの名前。式で決める名前（->$m()）は、型が定数の文字列ならその値を返す。決められなければ null。
     *
     * @return list<string>|null
     */
    public static function methodNames(MethodCall|NullsafeMethodCall|StaticCall $call, Scope $scope): ?array
    {
        if ($call->name instanceof Identifier) {
            return [$call->name->toString()];
        }

        $names = [];

        foreach ($scope->getType($call->name)->getConstantStrings() as $string) {
            $names[] = $string->getValue();
        }

        return $names === [] ? null : $names;
    }

    /**
     * 今のクラスが、正しく付けた UnscopedAccess を持つか。
     * trait の中では、trait も App\Services か App\Support に無ければ許さない（よその trait を混ぜて抜けさせない）。
     */
    public static function isAllowedScope(Scope $scope): bool
    {
        $class = $scope->getClassReflection();

        if ($class === null || ! self::isAllowedNamespace($class->getName())) {
            return false;
        }

        $trait = $scope->isInTrait() ? $scope->getTraitReflection() : null;

        if ($trait !== null && ! self::isAllowedNamespace($trait->getName())) {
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
     * 静的な呼び出しの相手のクラス。use の別名・self・static・$c::（クラスの名前の文字列）も解いて見る。
     *
     * @return list<ClassReflection>
     */
    public static function staticCallClasses(StaticCall $node, Scope $scope, ReflectionProvider $reflectionProvider): array
    {
        return self::classesOf($node->class, $scope, $reflectionProvider);
    }

    /**
     * クラスの名前か式から、そのクラスを引く。
     *
     * @return list<ClassReflection>
     */
    private static function classesOf(Name|Expr $class, Scope $scope, ReflectionProvider $reflectionProvider): array
    {
        if ($class instanceof Name) {
            $name = $scope->resolveName($class);

            return $reflectionProvider->hasClass($name) ? [$reflectionProvider->getClass($name)] : [];
        }

        $type = $scope->getType($class);

        return [
            ...$type->getObjectClassReflections(),
            ...$type->getClassStringObjectType()->getObjectClassReflections(),
        ];
    }

    /**
     * 決まった所の外で使ってはいけない呼び出しなら、その文を返す。
     * nullsafe の鎖の後ろでは受け手に null が混ざるので、外してからクラスを引く。
     */
    private function callViolation(MethodCall|NullsafeMethodCall|StaticCall $call, Scope $scope): ?string
    {
        $static = $call instanceof StaticCall;
        $classes = $static
            ? self::staticCallClasses($call, $scope, $this->reflectionProvider)
            : TypeCombinator::removeNull($scope->getType($call->var))->getObjectClassReflections();
        $names = self::methodNames($call, $scope) ?? [null];

        foreach ($classes as $class) {
            foreach ($names as $name) {
                $message = self::violation($static, $class, $name);

                if ($message !== null) {
                    return $message;
                }
            }
        }

        return null;
    }

    /**
     * new Query\Builder・new Query\Expression は、素の SQL を組むので止める。
     */
    private function newViolation(New_ $node, Scope $scope): ?string
    {
        // 無名のクラス（new class extends …）は中の $this の呼び出しで見る
        if ($node->class instanceof Node\Stmt\Class_) {
            return null;
        }

        foreach (self::classesOf($node->class, $scope, $this->reflectionProvider) as $class) {
            if (self::isAny($class, self::NEW_CLASSES)) {
                return "{$class->getName()} を new で作るのは、決まった所でしか使えません。";
            }
        }

        return null;
    }

    /**
     * 素のクエリビルダーの鎖（DB::table()->where()->get() など）は、鎖の頭の 1 つだけを出す。
     * 受け手がエラーになる呼び出しなら、そちらで出ているので重ねない。
     * 受け手の null は、callViolation と同じく外して見る。
     */
    private function isInReportedChain(MethodCall|StaticCall $call, Scope $scope): bool
    {
        if ($call instanceof StaticCall) {
            return false;
        }

        $receiver = $call->var;

        if (! $receiver instanceof MethodCall && ! $receiver instanceof NullsafeMethodCall && ! $receiver instanceof StaticCall) {
            return false;
        }

        foreach (TypeCombinator::removeNull($scope->getType($receiver))->getObjectClassReflections() as $class) {
            if ($class->is(self::QUERY_BUILDER)) {
                return $this->callViolation($receiver, $scope) !== null;
            }
        }

        return false;
    }

    /**
     * 決まった所の外で使ってはいけない呼び出しなら、その文を返す。$method が null なら、名前を式で決めて決められない呼び出し。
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

        if (! $static && $class->is(self::QUERY_BUILDER)) {
            return "素のクエリビルダー（{$class->getName()}）の {$shown} は、決まった所でしか使えません。";
        }

        if (! self::isAny($class, self::ELOQUENT_CLASSES)) {
            return null;
        }

        if ($lower === null) {
            return "Eloquent（{$class->getName()}）の {$shown} は、scope を外すかもしれないので、決まった所でしか使えません。";
        }

        return in_array($lower, self::UNSCOPED_METHODS, true)
            ? "scope を外す {$shown} は、決まった所でしか使えません。"
            : null;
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
