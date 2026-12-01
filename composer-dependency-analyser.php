<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/*
| composer の依存の過不足を見る（shipmonk/composer-dependency-analyser・composer deps）。
| 使っていない依存・composer.json に無いのに使っている依存（shadow）・dev と本番の置き違えを落とす。
| 見る所は composer.json の autoload と autoload-dev（app・database・tests・phpstan/rules）に、起動・設定・route を足す。
| 外す物は、1 つずつ理由を書く。
| Pest のファイルの中で見本のクラスを作ると「Unknown class」で落ちる。そのときは下の ignoreUnknownClasses の一覧にその名前を足す
| （頭の名前の規則でまとめて外すと、同じ頭の本当の誤りも見逃すので、名前を 1 つずつ並べる）。
*/
return (new Configuration)
    ->addPathToScan(__DIR__.'/bootstrap/app.php', isDev: false)
    ->addPathToScan(__DIR__.'/config', isDev: false)
    ->addPathToScan(__DIR__.'/routes', isDev: false)
    // laravel/framework が入れて版を決める物。composer.json に直に足すと、版の決めが framework と 2 か所になる
    ->ignoreErrorsOnPackages(
        ['guzzlehttp/guzzle', 'monolog/monolog', 'nesbot/carbon', 'symfony/http-foundation', 'symfony/http-kernel', 'symfony/mime'],
        [ErrorType::SHADOW_DEPENDENCY],
    )
    // PHPStan の独自ルール（phpstan/rules）とその試験だけが使う、PHPStan のルールの API。phpstan/phpstan は larastan が入れ、PhpParser はその中にある
    ->ignoreErrorsOnPackages(['phpstan/phpstan', 'nikic/php-parser'], [ErrorType::SHADOW_DEPENDENCY])
    // artisan tinker（対話の道具）。コードからは呼ばない
    ->ignoreErrorsOnPackage('laravel/tinker', [ErrorType::UNUSED_DEPENDENCY])
    // テストの土台（tests/PHPStan/LarastanRuleTestCase.php）が張る別名と、試験のファイルの中で作るクラス。autoload では読めない
    ->ignoreUnknownClasses(['DB', 'KitchenContextTestItem', 'KitchenContextTestRawItem', 'KitchenContextTestJob']);
