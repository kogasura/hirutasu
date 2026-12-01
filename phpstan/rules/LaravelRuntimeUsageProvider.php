<?php

declare(strict_types=1);

namespace Hirutasu\PHPStan;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ShipMonk\PHPStan\DeadCode\Provider\ReflectionBasedMemberUsageProvider;
use ShipMonk\PHPStan\DeadCode\Provider\VirtualUsageData;

/**
 * 使っていない物の検出（shipmonk/dead-code-detector）に、Laravel が裏で呼ぶ物を「使っている」と教える。
 * 拡張の Laravel の受け持ち（vendor の README の「Laravel」）が見ない物だけを足す:
 *
 * - route の action のメソッド。
 *   拡張は Route::get(…, [X::class, 'm']) の形しか読まず、Route::controller(X::class)->group(…) の中の 'm' を読まない。
 *   ここでは Larastan が起こした Laravel の route の表（Route::getRoutes()）を見る。名前の書き方に依らない。
 * - コンテナが作る constructor（引数が全部、クラスの型か既定の値を持つ）。Services や Controller は new ではなく注入で作る。
 * - cast の constructor（'X::class.':引数' の形で Laravel が作る）。
 * - キューが読むプロパティ（tries・backoff など）。
 * - モデルの trait の boot<trait の名前>・initialize<trait の名前>（Model が名前で呼ぶ）。
 *
 * Blade から呼ぶ物は BladeReferenceUsageProvider が受け持つ。
 */
final class LaravelRuntimeUsageProvider extends ReflectionBasedMemberUsageProvider
{
    /** キューのジョブ（と積むメール）から Laravel が読むプロパティ */
    private const array QUEUE_PROPERTIES = ['tries', 'backoff', 'timeout', 'maxExceptions', 'failOnTimeout', 'deleteWhenMissingModels'];

    /** @var array<string, true>|null 'クラス@メソッド' の集まり（初めて要るときに作る） */
    private ?array $routeActions = null;

    public function shouldMarkMethodAsUsed(ReflectionMethod $method): ?VirtualUsageData
    {
        $class = $method->getDeclaringClass();
        $actions = $this->routeActions();

        if (isset($actions[$class->getName().'@'.$method->getName()])) {
            return VirtualUsageData::withNote('route の action');
        }

        if ($method->isConstructor()) {
            return $this->constructorUsage($method);
        }

        return $this->modelTraitHookUsage($method);
    }

    public function shouldMarkPropertyAsRead(ReflectionProperty $property): ?VirtualUsageData
    {
        $class = $property->getDeclaringClass();

        if ($property->isPublic()
            && in_array($property->getName(), self::QUEUE_PROPERTIES, true)
            && $class->implementsInterface(ShouldQueue::class)) {
            return VirtualUsageData::withNote('キューが読む設定');
        }

        return null;
    }

    private function constructorUsage(ReflectionMethod $constructor): ?VirtualUsageData
    {
        $class = $constructor->getDeclaringClass();

        if ($class->implementsInterface(CastsAttributes::class)) {
            return VirtualUsageData::withNote('cast は Laravel が作る');
        }

        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($parameter->isDefaultValueAvailable()) {
                continue;
            }

            if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                return null;
            }
        }

        return VirtualUsageData::withNote('コンテナが注入で作る（引数が全部クラスの型か既定の値）');
    }

    /**
     * PHP の reflection では、trait のメソッドは使うクラスのメソッドとして見える。モデルのクラスの側で見る。
     */
    private function modelTraitHookUsage(ReflectionMethod $method): ?VirtualUsageData
    {
        $class = $method->getDeclaringClass();

        if (! $class->isSubclassOf(Model::class)) {
            return null;
        }

        $traits = $class->getTraits();

        while ($traits !== []) {
            $trait = array_shift($traits);
            $short = $trait->getShortName();

            if (in_array($method->getName(), ['boot'.$short, 'initialize'.$short], true)) {
                return VirtualUsageData::withNote('Model が trait の boot・initialize を名前で呼ぶ');
            }

            array_push($traits, ...array_values($trait->getTraits()));
        }

        return null;
    }

    /**
     * @return array<string, true> 'クラス@メソッド' => true
     */
    private function routeActions(): array
    {
        if ($this->routeActions !== null) {
            return $this->routeActions;
        }

        $actions = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $controller = $route->getAction('controller');

            if (is_string($controller)) {
                $actions[ltrim($controller, '\\')] = true;
            }
        }

        return $this->routeActions = $actions;
    }
}
