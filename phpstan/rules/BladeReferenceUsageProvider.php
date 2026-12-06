<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use Illuminate\Mail\Mailable;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionEnumUnitCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use ShipMonk\PHPStan\DeadCode\Provider\ReflectionBasedMemberUsageProvider;
use ShipMonk\PHPStan\DeadCode\Provider\VirtualUsageData;
use SplFileInfo;

/**
 * 使っていない物の検出（shipmonk/dead-code-detector）に、Blade から呼ぶ物を「使っている」と教える。
 * PHPStan は Blade を読まない。拡張の Blade の受け持ちは、view() に渡した物のメンバーしか見ない。
 * ここでは resources/views の下の *.blade.php を字で読み（注釈は外す）、次の形を拾う:
 *
 * - @use('App\…\X') か @use('App\…\X', '別名') で入れたクラスの X::メンバー（メソッド・定数・enum の場合）。
 * - 頭から書いたクラスの \App\…\X::メンバー。
 * - @inject('名前', 'App\…\X') で入れた物の $名前->メンバー。
 * - Mailable の public のプロパティ（Laravel が同じ名前の変数で view に渡す）は、どこかの Blade に $名前 があれば読んだとする。
 *   限界: そのメールの view でなく、ほかの Blade の同じ名前（$order など）でも読んだとするので、使っていないプロパティを見逃すことがある。
 *
 * x-data は Alpine の名前（public/js/ の Alpine.data()）で、PHP のメンバーを呼ばない。
 */
final class BladeReferenceUsageProvider extends ReflectionBasedMemberUsageProvider
{
    /** @var array{refs: array<string, array<string, true>>, variables: array<string, true>}|null 初めて要るときに読む */
    private ?array $index = null;

    public function __construct(private readonly string $viewsPath) {}

    public function shouldMarkMethodAsUsed(ReflectionMethod $method): ?VirtualUsageData
    {
        return $this->memberUsage($method->getDeclaringClass(), $method->getName());
    }

    public function shouldMarkConstantAsUsed(ReflectionClassConstant $constant): ?VirtualUsageData
    {
        return $this->memberUsage($constant->getDeclaringClass(), $constant->getName());
    }

    public function shouldMarkEnumCaseAsUsed(ReflectionEnumUnitCase $enumCase): ?VirtualUsageData
    {
        return $this->memberUsage($enumCase->getDeclaringClass(), $enumCase->getName());
    }

    public function shouldMarkPropertyAsRead(ReflectionProperty $property): ?VirtualUsageData
    {
        $class = $property->getDeclaringClass();

        if ($property->isPublic()
            && $class->isSubclassOf(Mailable::class)
            && isset($this->index()['variables'][$property->getName()])) {
            return VirtualUsageData::withNote('Mailable の public のプロパティを Blade の変数で読む');
        }

        return $this->memberUsage($class, $property->getName());
    }

    /**
     * @param  ReflectionClass<object>  $declaring
     */
    private function memberUsage(ReflectionClass $declaring, string $member): ?VirtualUsageData
    {
        foreach ($this->index()['refs'] as $class => $members) {
            if (isset($members[$member]) && ($class === $declaring->getName() || is_subclass_of($class, $declaring->getName()))) {
                return VirtualUsageData::withNote('Blade から呼ぶ');
            }
        }

        return null;
    }

    /**
     * @return array{refs: array<string, array<string, true>>, variables: array<string, true>}
     */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }

        if (! is_dir($this->viewsPath)) {
            throw new RuntimeException("Blade のフォルダがありません: {$this->viewsPath}");
        }

        $refs = [];
        $variables = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->viewsPath, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            // Blade の注釈（{{-- --}}）の中の名前は数えない
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($file->getPathname()));

            foreach (self::references($source) as [$class, $member]) {
                $refs[$class][$member] = true;
            }

            preg_match_all('/\$(\w+)/', $source, $vars);

            foreach ($vars[1] as $name) {
                $variables[$name] = true;
            }
        }

        return $this->index = ['refs' => $refs, 'variables' => $variables];
    }

    /**
     * 1 つの Blade の中の「クラス名 => メンバー名」を拾う。
     *
     * @return list<array{string, string}>
     */
    private static function references(string $source): array
    {
        $aliases = [];
        preg_match_all("/@use\(\s*'\\\\?([\w\\\\]+)'(?:\s*,\s*'(\w+)')?\s*\)/", $source, $uses, PREG_SET_ORDER);

        foreach ($uses as $use) {
            $class = $use[1];
            $alias = ($use[2] ?? '') !== '' ? $use[2] : substr((string) strrchr('\\'.$class, '\\'), 1);
            $aliases[$alias] = $class;
        }

        $found = [];
        preg_match_all('/(?<![\w\\\\$])(\\\\?[A-Z][\w\\\\]*)::([A-Za-z_]\w*)/', $source, $statics, PREG_SET_ORDER);

        foreach ($statics as [, $name, $member]) {
            $class = str_contains($name, '\\') ? ltrim($name, '\\') : ($aliases[$name] ?? null);

            if ($class !== null && $member !== 'class') {
                $found[] = [$class, $member];
            }
        }

        preg_match_all("/@inject\(\s*'(\w+)'\s*,\s*'\\\\?([\w\\\\]+)'\s*\)/", $source, $injects, PREG_SET_ORDER);

        foreach ($injects as [, $variable, $class]) {
            preg_match_all('/\$'.$variable.'\??->([A-Za-z_]\w*)/', $source, $calls);

            foreach ($calls[1] as $member) {
                $found[] = [$class, $member];
            }
        }

        return $found;
    }
}
