<?php

declare(strict_types=1);

namespace App\Http\RuleData;

use App\Models\RuleData\PlainSite;
use App\Models\RuleData\StatefulKitchen;

/**
 * 状態の列を持つモデルの一括の書き換えを、属性の無い所で呼ぶ（試験の見本・走らせない）。
 */
final class BulkWrites
{
    public function run(StatefulKitchen $kitchen, PlainSite $site): void
    {
        StatefulKitchen::query()->update(['status' => 'APPROVED']);
        StatefulKitchen::query()->where('id', 1)->upsert([], ['id']);
        StatefulKitchen::query()->insert([]);
        StatefulKitchen::query()->insertOrIgnore([]);
        StatefulKitchen::query()->insertGetId([]);
        StatefulKitchen::query()->increment('quota');
        StatefulKitchen::query()->incrementEach(['quota' => 1]);
        StatefulKitchen::query()->decrement('quota');
        StatefulKitchen::query()->decrementEach(['quota' => 1]);
        StatefulKitchen::query()->touch();
        StatefulKitchen::query()->updateOrInsert(['id' => 1], ['status' => 'APPROVED']);
        StatefulKitchen::insert([]);
        $kitchen->newQuery()->update(['status' => 'APPROVED']);
        $site->kitchens()->update(['status' => 'APPROVED']);

        // ここから下はエラーにしない
        PlainSite::query()->update(['name' => 'x']);
        $site->children()->update(['name' => 'x']);
        $kitchen->update(['status' => 'APPROVED']);
        StatefulKitchen::query()->where('id', 1)->first();
    }

    public function more(?PlainSite $site): void
    {
        // first-class callable
        StatefulKitchen::query()->update(...);
        // nullsafe の鎖の後ろ
        $site?->kitchens()->update(['status' => 'APPROVED']);
    }

    public function instances(StatefulKitchen $kitchen, PlainSite $site, string $name): void
    {
        $site->kitchens()->rawUpdate(['status' => 'APPROVED']);
        // モデルの実体の increment・decrement は saving を通らない
        $kitchen->increment('quota');
        $kitchen->incrementQuietly('quota');
        $kitchen->incrementEach(['quota' => 1]);
        $kitchen->incrementEachQuietly(['quota' => 1]);
        $kitchen->decrement('quota');
        $kitchen->decrementQuietly('quota');
        $kitchen->decrementEach(['quota' => 1]);
        $kitchen->decrementEachQuietly(['quota' => 1]);
        // モデルの実体から Builder へ流れる insert
        $kitchen->insert([]);
        // 定数の文字列で決める名前
        $method = 'update';
        StatefulKitchen::query()->$method(['status' => 'APPROVED']);

        // ここから下はエラーにしない
        $site->increment('quota');
        $kitchen->touch();
        // 決められない名前は UnscopedQueryRule が止める
        StatefulKitchen::query()->$name();
    }

    public function nullsafeChains(?PlainSite $site): void
    {
        // nullsafe の鎖の 2 つめより後ろのモデルの実体
        $site?->kitchens()->firstOrFail()->increment('quota');
        $site?->kitchens()->first()?->increment('quota');
    }
}
