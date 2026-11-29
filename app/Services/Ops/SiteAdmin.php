<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\Operator;
use App\Models\Site;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が現場を作る・直す・止める・再開する（設計書 §6-1 O-1・O-1b・O-5・§10-3）。
 * どれも 1 つの tx で行を書き、監査を 1 行書く。監査の metadata に現場名と住所と申し送りを書かない。
 * 止めた現場の QR がメニューと新しい注文を受けないのは、公開の入口の側で stopped_at を見る（Q-20）。
 */
final class SiteAdmin
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 現場を作る。止めていない形で作る。
     *
     * @param  array{name: string, prefecture: int, address: string, delivery_note: string|null, markup: int}  $data
     */
    public function create(array $data, Operator $by): Site
    {
        return DB::transaction(function () use ($data, $by): Site {
            $site = new Site;
            $site->forceFill($data);
            $site->save();

            $this->audit->write(
                ActorType::Operator,
                $by->id,
                'site.created',
                'site',
                $site->id,
                ['detail' => ['prefecture' => $site->prefecture, 'markup' => $site->markup]],
            );

            return $site;
        });
    }

    /**
     * 現場を直す。変わった列が無ければ書かず、監査も書かない。
     * 監査には変わった列の名前だけを書く（値は書かない）。加算額は前と後の額を書く。
     *
     * @param  array{name: string, prefecture: int, address: string, delivery_note: string|null, markup: int}  $data
     */
    public function update(Site $site, array $data, Operator $by): Site
    {
        return DB::transaction(function () use ($site, $data, $by): Site {
            $target = Site::query()->lockForUpdate()->findOrFail($site->id);
            $markupBefore = $target->markup;

            $target->forceFill($data);
            $changed = array_keys($target->getDirty());

            if ($changed === []) {
                return $target;
            }

            $target->save();

            $detail = ['changed' => $changed];

            if (in_array('markup', $changed, true)) {
                $detail['markupFrom'] = $markupBefore;
                $detail['markupTo'] = $target->markup;
            }

            $this->audit->write(ActorType::Operator, $by->id, 'site.updated', 'site', $target->id, ['detail' => $detail]);

            return $target;
        });
    }

    /**
     * 現場を止める。もう止めてあれば何もしない（押し直しで監査を重ねない）。
     *
     * @return bool 止めたら true・もう止めてあったら false
     */
    public function stop(Site $site, Operator $by): bool
    {
        return DB::transaction(function () use ($site, $by): bool {
            $target = Site::query()->lockForUpdate()->findOrFail($site->id);

            if ($target->stopped_at !== null) {
                return false;
            }

            $target->forceFill(['stopped_at' => CarbonImmutable::now('UTC')]);
            $target->save();

            $this->audit->write(ActorType::Operator, $by->id, 'site.stopped', 'site', $target->id);

            return true;
        });
    }

    /**
     * 止めた現場を再開する。止めていなければ何もしない（押し直しで監査を重ねない）。
     *
     * @return bool 再開したら true・止めていなかったら false
     */
    public function resume(Site $site, Operator $by): bool
    {
        return DB::transaction(function () use ($site, $by): bool {
            $target = Site::query()->lockForUpdate()->findOrFail($site->id);

            if ($target->stopped_at === null) {
                return false;
            }

            $target->forceFill(['stopped_at' => null]);
            $target->save();

            $this->audit->write(ActorType::Operator, $by->id, 'site.resumed', 'site', $target->id);

            return true;
        });
    }
}
