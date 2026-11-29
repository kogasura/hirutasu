<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Kitchen;
use App\Models\Seller;
use Illuminate\Database\Eloquent\Model;

/*
| 日時の列を UTC で書く（設計書 §8）。app/Models の Eloquent のモデルは全部 StoresDatesInUtc を使う。
| ファイルの読みと Reflection で確かめる。アプリも DB も起こさない。
*/

/**
 * app/Models の下の Eloquent のモデル（抽象でないもの）のクラス名。
 *
 * @return list<class-string<Model>>
 */
function utcGuardModels(): array
{
    $root = dirname(__DIR__, 2);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Models', FilesystemIterator::SKIP_DOTS));
    $models = [];

    foreach ($iterator as $file) {
        $path = (string) $file;

        if (! str_ends_with($path, '.php')) {
            continue;
        }

        $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], substr($path, strlen($root.'/app/Models/')));

        if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $models[] = $class;
        }
    }

    sort($models);

    return $models;
}

it('app/Models の Eloquent のモデルを見つける', function (): void {
    // 見つける仕組みが壊れて 0 件になり、下の試験が素通りしないように
    expect(utcGuardModels())->toContain(Kitchen::class, AuditLog::class, Seller::class);
});

it('app/Models の Eloquent のモデルは全部 StoresDatesInUtc を使う', function (): void {
    $missing = array_values(array_filter(
        utcGuardModels(),
        fn (string $class): bool => ! in_array(StoresDatesInUtc::class, class_uses_recursive($class), true),
    ));

    expect($missing)->toBe([]);
});
