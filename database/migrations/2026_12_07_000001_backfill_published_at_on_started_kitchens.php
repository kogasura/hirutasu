<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 店が自分で公開を外した店を、掲載の形に戻す（設計書 D-62）。data だけで、表の形は変えない。
| D-62 で店の側の公開を出す・外す口を消したので、始めた店（APPROVED・SUSPENDED）は published_at をいつも持つ形にそろえる。
| 止められた店（SUSPENDED）も立てる。注文の判定は status が APPROVED のときだけ published_at を見るので、止めている間は受け付けない。
| CHECK の kitchens_published_status_check（published_at IS NULL OR status IN ('APPROVED','SUSPENDED')）に反しない。
| soft delete した行（deleted_at がある）も含める。消した店は読む所で外れるので受け付けは変わらず、形だけをそろえる。
| 時刻は PHP で決めた UTC の今（SQL の NOW() を使わない）。null の行だけを書くので、やり直しても同じ。
*/
return new class extends Migration
{
    public function up(): void
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

        DB::table('kitchens')
            ->whereIn('status', ['APPROVED', 'SUSPENDED'])
            ->whereNull('published_at')
            ->update(['published_at' => $now, 'updated_at' => $now]);
    }

    /**
     * 戻さない。どの行が前に null だったかを持っていないので、戻せない。
     */
    public function down(): void {}
};
