<?php

declare(strict_types=1);

namespace App\Http\RuleData;

use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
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
}
