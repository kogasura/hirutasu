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
            ['DB の facade の table は、決まった所でしか使えません。', 29, self::TIP],
            ['DB の facade の select は、決まった所でしか使えません。', 30, self::TIP],
            ['DB の facade の statement は、決まった所でしか使えません。', 31, self::TIP],
            ['DB の facade の raw は、決まった所でしか使えません。', 32, self::TIP],
            ['DB の facade の unprepared は、決まった所でしか使えません。', 33, self::TIP],
            // use の別名
            ['DB の facade の table は、決まった所でしか使えません。', 34, self::TIP],
            // Laravel の全体の別名（\DB）
            ['DB の facade の table は、決まった所でしか使えません。', 35, self::TIP],
            // 注入した接続
            ['DB の接続（Illuminate\Database\ConnectionInterface）の select は、決まった所でしか使えません。', 43, self::TIP],
            ['DB の接続（Illuminate\Database\DatabaseManager）の connection は、決まった所でしか使えません。', 44, self::TIP],
            // app('db')
            ['DB の接続（Illuminate\Database\DatabaseManager）の table は、決まった所でしか使えません。', 45, self::TIP],
            ['DB の facade の connection は、決まった所でしか使えません。', 46, self::TIP],
            ['DB の接続（Illuminate\Database\Connection）の select は、決まった所でしか使えません。', 46, self::TIP],
            // モデルから引いた接続
            ['DB の接続（Illuminate\Database\ConnectionInterface）の select は、決まった所でしか使えません。', 47, self::TIP],
            ['scope を外す withoutGlobalScope は、決まった所でしか使えません。', 52, self::TIP],
            ['scope を外す withoutGlobalScopes は、決まった所でしか使えません。', 53, self::TIP],
            ['scope を外す toBase は、決まった所でしか使えません。', 54, self::TIP],
            ['scope を外す getQuery は、決まった所でしか使えません。', 55, self::TIP],
            ['scope を外す newQueryWithoutScopes は、決まった所でしか使えません。', 56, self::TIP],
            ['scope を外す newQueryWithoutScope は、決まった所でしか使えません。', 57, self::TIP],
            // nullsafe の呼び出し
            ['scope を外す newQueryWithoutScopes は、決まった所でしか使えません。', 58, self::TIP],
            // first-class callable
            ['DB の facade の table は、決まった所でしか使えません。', 64, self::TIP],
            ['DB の接続（Illuminate\Database\ConnectionInterface）の select は、決まった所でしか使えません。', 65, self::TIP],
            ['scope を外す toBase は、決まった所でしか使えません。', 66, self::TIP],
            // 足した scope を外すメソッド
            ['scope を外す withoutGlobalScopesExcept は、決まった所でしか使えません。', 71, self::TIP],
            ['scope を外す newModelQuery は、決まった所でしか使えません。', 72, self::TIP],
            ['scope を外す newQueryForRestoration は、決まった所でしか使えません。', 73, self::TIP],
            ['scope を外す rawUpdate は、決まった所でしか使えません。', 74, self::TIP],
            ['scope を外す fromQuery は、決まった所でしか使えません。', 75, self::TIP],
            ['scope を外す fromQuery は、決まった所でしか使えません。', 76, self::TIP],
            // 素のクエリビルダー。鎖は頭の 1 つだけ
            ['素のクエリビルダー（Illuminate\Database\Query\Builder）の where は、決まった所でしか使えません。', 81, self::TIP],
            ['素のクエリビルダー（Illuminate\Database\Query\Builder）の where は、決まった所でしか使えません。', 83, self::TIP],
            ['DB の facade の table は、決まった所でしか使えません。', 84, self::TIP],
            ['scope を外す toBase は、決まった所でしか使えません。', 85, self::TIP],
            ['Illuminate\Database\Query\Builder を new で作るのは、決まった所でしか使えません。', 86, self::TIP],
            ['Illuminate\Database\Query\Expression を new で作るのは、決まった所でしか使えません。', 87, self::TIP],
            // 名前を式で決める呼び出し。定数の文字列ならその値で見る
            ['scope を外す toBase は、決まった所でしか使えません。', 95, self::TIP],
            ['scope を外す withoutGlobalScopes は、決まった所でしか使えません。', 97, self::TIP],
            ['scope を外す getQuery は、決まった所でしか使えません。', 99, self::TIP],
            // 決められない名前
            ['Eloquent（Illuminate\Database\Eloquent\Builder）の （名前を式で決める呼び出し） は、scope を外すかもしれないので、決まった所でしか使えません。', 104, self::TIP],
            ['Eloquent（App\Models\User）の （名前を式で決める呼び出し） は、scope を外すかもしれないので、決まった所でしか使えません。', 105, self::TIP],
            ['Eloquent（App\Models\User）の （名前を式で決める呼び出し） は、scope を外すかもしれないので、決まった所でしか使えません。', 106, self::TIP],
            ['DB の接続（Illuminate\Database\ConnectionInterface）の （名前を式で決める呼び出し） は、決まった所でしか使えません。', 107, self::TIP],
            ['DB の facade の （名前を式で決める呼び出し） は、決まった所でしか使えません。', 108, self::TIP],
            // クラスの名前の文字列（$c::）
            ['DB の facade の table は、決まった所でしか使えません。', 116, self::TIP],
            ['scope を外す withoutGlobalScopes は、決まった所でしか使えません。', 118, self::TIP],
            // self:: と static::
            ['scope を外す withoutGlobalScopes は、決まった所でしか使えません。', 129, self::TIP],
            ['scope を外す withoutGlobalScope は、決まった所でしか使えません。', 130, self::TIP],
            ['scope を外す toBase は、決まった所でしか使えません。', 131, self::TIP],
            ['scope を外す newModelQuery は、決まった所でしか使えません。', 132, self::TIP],
            // nullsafe の鎖の 2 つめより後ろ（受け手の型に null が混ざる）
            ['scope を外す withoutGlobalScopes は、決まった所でしか使えません。', 144, self::TIP],
            ['scope を外す toBase は、決まった所でしか使えません。', 145, self::TIP],
            ['scope を外す withoutGlobalScope は、決まった所でしか使えません。', 146, self::TIP],
            ['scope を外す getQuery は、決まった所でしか使えません。', 147, self::TIP],
            ['DB の接続（Illuminate\Database\Connection）の table は、決まった所でしか使えません。', 149, self::TIP],
            ['DB の接続（Illuminate\Database\Connection）の select は、決まった所でしか使えません。', 150, self::TIP],
            ['scope を外す getQuery は、決まった所でしか使えません。', 152, self::TIP],
            ['scope を外す toBase は、決まった所でしか使えません。', 153, self::TIP],
            ['Eloquent（Illuminate\Database\Eloquent\Builder）の （名前を式で決める呼び出し） は、scope を外すかもしれないので、決まった所でしか使えません。', 155, self::TIP],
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

    public function test_属性の付いたクラスでも_services_と_support_の外の_trait_の中は許さない(): void
    {
        $this->analyse([
            __DIR__.'/data/unscoped-access-trait.php',
            __DIR__.'/data/unscoped-access-trait-outside.php',
        ], [
            ['DB の facade の table は、決まった所でしか使えません。', 16, self::TIP],
        ]);
    }

    public function test_属性を_services_と_support_の外に付けても許さない(): void
    {
        $this->analyse([__DIR__.'/data/unscoped-access-misplaced.php'], [
            ['DB の facade の table は、決まった所でしか使えません。', 18, self::TIP],
        ]);
    }

    public function test_reason_が空の属性では許さない(): void
    {
        $this->analyse([__DIR__.'/data/unscoped-access-empty-reason.php'], [
            ['DB の facade の table は、決まった所でしか使えません。', 18, self::TIP],
            ['DB の facade の table は、決まった所でしか使えません。', 30, self::TIP],
        ]);
    }
}
