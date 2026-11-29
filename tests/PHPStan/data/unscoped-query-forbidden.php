<?php

declare(strict_types=1);

namespace App\Http\RuleData;

use App\Models\RuleData\PlainSite;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\DB as Database;

/**
 * 属性の無い所で、禁止した形を 1 つずつ呼ぶ（試験の見本・走らせない）。
 */
final class ForbiddenCalls
{
    public function __construct(
        private ConnectionInterface $connection,
        private DatabaseManager $manager,
    ) {}

    public function facade(): void
    {
        DB::table('users');
        DB::select('select 1');
        DB::statement('select 1');
        DB::raw('1');
        DB::unprepared('select 1');
        Database::table('users');
        \DB::table('users');
        DB::transaction(static fn (): null => null);
        DB::transactionLevel();
        DB::afterCommit(static fn (): null => null);
    }

    public function connection(): void
    {
        $this->connection->select('select 1');
        $this->manager->connection();
        app('db')->table('users');
        DB::connection()->select('select 1');
        User::query()->getConnection()->select('select 1');
    }

    public function scopes(?User $user): void
    {
        User::withoutGlobalScope('kitchen');
        User::query()->withoutGlobalScopes();
        User::query()->toBase();
        User::query()->getQuery();
        (new User)->newQueryWithoutScopes();
        (new User)->newQueryWithoutScope('kitchen');
        $user?->newQueryWithoutScopes();
        collect([1])->toBase();
    }

    public function callables(): void
    {
        DB::table(...);
        $this->connection->select(...);
        User::query()->toBase(...);
    }

    public function moreScopes(User $user, PlainSite $site): void
    {
        User::query()->withoutGlobalScopesExcept(['kitchen']);
        $user->newModelQuery();
        $user->newQueryForRestoration([1]);
        $site->kitchens()->rawUpdate(['name' => 'x']);
        User::fromQuery('select 1');
        User::query()->fromQuery('select 1');
    }

    public function queryBuilder(Builder $query): void
    {
        $query->where('id', 1);
        // 鎖は頭の 1 つだけ出す
        $query->where('id', 1)->limit(1)->delete();
        DB::table('users')->where('id', 1)->get();
        User::query()->toBase()->update(['name' => 'x']);
        new Builder($this->connection);
        new Expression('1');
        // Eloquent の Builder の where などは Eloquent の型なので出ない
        User::query()->where('id', 1)->limit(1)->get();
    }

    public function dynamicNames(User $user, string $name): void
    {
        $method = 'toBase';
        User::query()->$method();
        $static = 'withoutGlobalScopes';
        User::$static();
        $either = $name === '' ? 'where' : 'getQuery';
        User::query()->$either('id');
        // 定数の文字列で、止めない名前なら出ない
        $where = 'where';
        User::query()->$where('id', 1);
        // 決められない名前は、Eloquent・接続の型の受け手なら出す
        User::query()->$name();
        $user->$name();
        User::$name();
        $this->connection->$name();
        DB::$name();
        // ほかの型の受け手なら出ない
        collect([1])->$name();
    }

    public function classStrings(): void
    {
        $facade = DB::class;
        $facade::table('users');
        $model = User::class;
        $model::withoutGlobalScopes();
    }
}

/**
 * モデルの中の self:: と static:: も見る（final にすると Pint が static:: を self:: に直すので、final にしない）。
 */
class SelfCallingModel extends Model
{
    public function scopes(): void
    {
        self::withoutGlobalScopes();
        static::withoutGlobalScope('kitchen');
        static::query()->toBase();
        $this->newModelQuery();
    }
}

/**
 * nullsafe の鎖の 2 つめより後ろ。受け手の型に null が混ざっても見る。
 */
final class NullsafeChains
{
    public function run(?User $user, ?PlainSite $site, string $name): void
    {
        // scope を外す
        $site?->kitchens()->withoutGlobalScopes()->get();
        $user?->newQuery()->toBase();
        $user?->newQuery()->withoutGlobalScope('kitchen')->first();
        $site?->kitchens()->getQuery()->update(['name' => 'x']);
        // 接続
        $user?->getConnection()->table('x');
        $user?->getConnection()->select('select 1');
        // 素のクエリビルダー。鎖は頭の 1 つだけ
        $user?->newQuery()->where('id', 1)->getQuery()->delete();
        $user?->newQuery()->toBase()->where('id', 1)->get();
        // 決められない名前
        $user?->newQuery()->$name();
    }
}
