<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Hirutasu\PHPStan\UnscopedQueryRule;
use PHPStan\Rules\Rule;

/**
 * UnscopedQueryRule の試験。見本のファイルを解析し、エラーの文と行を固める。
 *
 * @extends LarastanRuleTestCase<UnscopedQueryRule>
 */
final class UnscopedQueryRuleTest extends LarastanRuleTestCase
{
    private const string TIP = '使ってよいのは、#[UnscopedAccess(reason: …)] を付けた App\Services と App\Support のクラスだけです。';

    protected function getRule(): Rule
    {
        return new UnscopedQueryRule(self::createReflectionProvider());
    }

    public function test_禁止した形ごとにエラーが出る(): void
    {
        $this->analyse([__DIR__.'/data/unscoped-query-forbidden.php'], [
            ['DB の facade の table は、決まった所でしか使えません。', 25, self::TIP],
            ['DB の facade の select は、決まった所でしか使えません。', 26, self::TIP],
            ['DB の facade の statement は、決まった所でしか使えません。', 27, self::TIP],
            ['DB の facade の raw は、決まった所でしか使えません。', 28, self::TIP],
            ['DB の facade の unprepared は、決まった所でしか使えません。', 29, self::TIP],
            // use の別名
            ['DB の facade の table は、決まった所でしか使えません。', 30, self::TIP],
            // Laravel の全体の別名（\DB）
            ['DB の facade の table は、決まった所でしか使えません。', 31, self::TIP],
            // 注入した接続
            ['DB の接続（Illuminate\Database\ConnectionInterface）の select は、決まった所でしか使えません。', 39, self::TIP],
            ['DB の接続（Illuminate\Database\DatabaseManager）の connection は、決まった所でしか使えません。', 40, self::TIP],
            // app('db')
            ['DB の接続（Illuminate\Database\DatabaseManager）の table は、決まった所でしか使えません。', 41, self::TIP],
            ['DB の facade の connection は、決まった所でしか使えません。', 42, self::TIP],
            ['DB の接続（Illuminate\Database\Connection）の select は、決まった所でしか使えません。', 42, self::TIP],
            // モデルから引いた接続
            ['DB の接続（Illuminate\Database\ConnectionInterface）の select は、決まった所でしか使えません。', 43, self::TIP],
            ['scope を外す withoutGlobalScope は、決まった所でしか使えません。', 48, self::TIP],
            ['scope を外す withoutGlobalScopes は、決まった所でしか使えません。', 49, self::TIP],
            ['scope を外す toBase は、決まった所でしか使えません。', 50, self::TIP],
            ['scope を外す getQuery は、決まった所でしか使えません。', 51, self::TIP],
            ['scope を外す newQueryWithoutScopes は、決まった所でしか使えません。', 52, self::TIP],
            ['scope を外す newQueryWithoutScope は、決まった所でしか使えません。', 53, self::TIP],
            // nullsafe の呼び出し
            ['scope を外す newQueryWithoutScopes は、決まった所でしか使えません。', 54, self::TIP],
        ]);
    }

    public function test_属性の付いた_services_と_support_のクラスでは出ない(): void
    {
        $this->analyse([
            __DIR__.'/data/unscoped-access-allowed.php',
            __DIR__.'/data/unscoped-access-support.php',
        ], [
            // 同じ名前空間でも、属性の無いクラスは許さない
            ['DB の facade の table は、決まった所でしか使えません。', 33, self::TIP],
        ]);
    }

    public function test_今のコードの心拍は属性で許される(): void
    {
        $this->analyse([__DIR__.'/../../app/Support/Heartbeat.php'], []);
    }

    public function test_属性を_services_と_support_の外に付けるとエラー(): void
    {
        $this->analyse([__DIR__.'/data/unscoped-access-misplaced.php'], [
            ['UnscopedAccess を付けてよいのは、App\Services と App\Support のクラスだけです。', 13],
            ['DB の facade の table は、決まった所でしか使えません。', 18, self::TIP],
        ]);
    }

    public function test_reason_が空でエラー(): void
    {
        $this->analyse([__DIR__.'/data/unscoped-access-empty-reason.php'], [
            ['UnscopedAccess の reason に、外してよい理由を書いてください。', 13],
            ['DB の facade の table は、決まった所でしか使えません。', 18, self::TIP],
            ['UnscopedAccess の reason に、外してよい理由を書いてください。', 25],
            ['DB の facade の table は、決まった所でしか使えません。', 30, self::TIP],
        ]);
    }
}
