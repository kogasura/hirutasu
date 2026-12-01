<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Casts\PiiEncrypted;
use App\Http\Controllers\Guest\MenuController as GuestMenuController;
use App\Http\Controllers\Kitchen\MenuController;
use App\Jobs\RequestRefund;
use App\Mail\QueuedMailable;
use App\Models\Order;
use Hirutasu\PHPStan\BladeReferenceUsageProvider;
use Hirutasu\PHPStan\LaravelRuntimeUsageProvider;
use ReflectionClassConstant;
use ReflectionEnumUnitCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Tests\PHPStan\Data\DeadCode\AutowiredService;
use Tests\PHPStan\Data\DeadCode\BladeEnum;
use Tests\PHPStan\Data\DeadCode\BladeService;
use Tests\PHPStan\Data\DeadCode\BladeTarget;
use Tests\PHPStan\Data\DeadCode\FixtureMail;
use Tests\PHPStan\Data\DeadCode\ModelWithHook;
use Tests\PHPStan\Data\DeadCode\NotMail;
use Tests\PHPStan\Data\DeadCode\NotQueued;
use Tests\PHPStan\Data\DeadCode\PlainWithHook;
use Tests\PHPStan\Data\DeadCode\ScalarService;
use Tests\PHPStan\Data\DeadCode\UnroutedController;
use Tests\TestCase;

/**
 * 使っていない物の検出（shipmonk/dead-code-detector）に足した 2 つの受け持ちが、「使っている」と教える物と教えない物。
 * route の表を読むので、Laravel のアプリを起こす（DB には触らない）。見本は data/dead-code-usage.php と data/views。
 */
final class DeadCodeUsageProvidersTest extends TestCase
{
    public function test_route_の_action_のメソッドだけを使っているとする(): void
    {
        $provider = new LaravelRuntimeUsageProvider;

        // Route::controller(…)->group(…) の中の 'index'（拡張そのものは読まない形）と、[X::class, 'show'] の形
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(MenuController::class, 'index')));
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(GuestMenuController::class, 'show')));
        // 同じ名前でも、route に載っていないクラスは使っていない
        self::assertNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(UnroutedController::class, 'index')));
    }

    public function test_コンテナと_laravel_が作る_constructor_を使っているとする(): void
    {
        $provider = new LaravelRuntimeUsageProvider;

        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(AutowiredService::class, '__construct')));
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(PiiEncrypted::class, '__construct')));
        self::assertNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(ScalarService::class, '__construct')));
    }

    public function test_キューが読むプロパティを読んだとする(): void
    {
        $provider = new LaravelRuntimeUsageProvider;

        self::assertNotNull($provider->shouldMarkPropertyAsRead(new ReflectionProperty(RequestRefund::class, 'tries')));
        self::assertNotNull($provider->shouldMarkPropertyAsRead(new ReflectionProperty(QueuedMailable::class, 'timeout')));
        self::assertNull($provider->shouldMarkPropertyAsRead(new ReflectionProperty(RequestRefund::class, 'orderId')));
        self::assertNull($provider->shouldMarkPropertyAsRead(new ReflectionProperty(NotQueued::class, 'tries')));
    }

    public function test_モデルの_trait_の_boot_と_initialize_を使っているとする(): void
    {
        $provider = new LaravelRuntimeUsageProvider;

        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(Order::class, 'bootBelongsToKitchen')));
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(ModelWithHook::class, 'bootHasHook')));
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(ModelWithHook::class, 'initializeHasHook')));
        self::assertNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(ModelWithHook::class, 'helperHasHook')));
        self::assertNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(PlainWithHook::class, 'bootHasHook')));
    }

    public function test_blade_から呼ぶメンバーを使っているとする(): void
    {
        $provider = new BladeReferenceUsageProvider(__DIR__.'/data/views');

        // @use で入れたクラス・頭から書いたクラス・@inject で入れた物
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(BladeTarget::class, 'shown')));
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(BladeTarget::class, 'full')));
        self::assertNotNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(BladeService::class, 'listed')));
        self::assertNotNull($provider->shouldMarkConstantAsUsed(new ReflectionClassConstant(BladeTarget::class, 'LABEL')));
        self::assertNotNull($provider->shouldMarkEnumCaseAsUsed(new ReflectionEnumUnitCase(BladeEnum::class, 'Shown')));

        // Blade に無い物と、注釈の中だけにある物
        self::assertNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(BladeTarget::class, 'hidden')));
        self::assertNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(BladeTarget::class, 'commented')));
        self::assertNull($provider->shouldMarkMethodAsUsed(new ReflectionMethod(BladeService::class, 'unlisted')));
        self::assertNull($provider->shouldMarkConstantAsUsed(new ReflectionClassConstant(BladeTarget::class, 'HIDDEN')));
        self::assertNull($provider->shouldMarkEnumCaseAsUsed(new ReflectionEnumUnitCase(BladeEnum::class, 'Hidden')));
    }

    public function test_mailable_の_public_のプロパティは_blade_の変数にあれば読んだとする(): void
    {
        $provider = new BladeReferenceUsageProvider(__DIR__.'/data/views');

        self::assertNotNull($provider->shouldMarkPropertyAsRead(new ReflectionProperty(FixtureMail::class, 'mailVar')));
        self::assertNull($provider->shouldMarkPropertyAsRead(new ReflectionProperty(FixtureMail::class, 'unusedVar')));
        self::assertNull($provider->shouldMarkPropertyAsRead(new ReflectionProperty(NotMail::class, 'mailVar')));
    }

    public function test_blade_のフォルダが無ければ止める(): void
    {
        $provider = new BladeReferenceUsageProvider(__DIR__.'/data/no-such-views');

        $this->expectException(RuntimeException::class);

        $provider->shouldMarkMethodAsUsed(new ReflectionMethod(BladeTarget::class, 'shown'));
    }
}
