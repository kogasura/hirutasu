<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenAction;
use App\Domain\Kitchen\KitchenReadiness;
use App\Domain\Kitchen\KitchenReadinessInput;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Kitchen\KitchenTransitions;
use App\Domain\Kitchen\ReadinessResult;
use App\Domain\Time\JstDate;
use App\Mail\Ops\KitchenStartedNoticeMail;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Services\Audit\AuditLogger;
use App\Support\Alert;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * オーナーが店の状態と公開を変える（設計書 §6-2 K-2・K-16・§6-1 O-8・§5-3・§11-2 の 9）。
 * 状態の遷移は KitchenTransitions の表で決める。状態の列は StateWrites::run の中だけで書く。
 * 止める・再開（O-6）は運営者の組の物で、ここには置かない。
 */
final class KitchenLifecycle
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly KitchenReadiness $readiness,
    ) {}

    /**
     * 「お店を始める」を押せるか（足りないもの）。品目は渡した店で絞って数える（消した品目は数えない）。
     */
    public function readiness(Kitchen $kitchen): ReadinessResult
    {
        return $this->readiness->check(new KitchenReadinessInput(
            name: $kitchen->name,
            notifyEmail: $kitchen->notify_email,
            phone: $kitchen->phone,
            menuItemCount: MenuItem::query()->where('kitchen_id', $kitchen->id)->count(),
        ));
    }

    /**
     * お店を始める（K-2）。1 つの tx で店の行をロックし、そろうかをもう一度見てから、DRAFT から次の状態へ移す。
     * 行き先が公開できる状態なら、同じ時に published_at を立てる。監査に 1 行書く。
     * 始めたときだけ、tx の後で運営者への知らせ（O-8）をキューに積む。
     * 始めた後の押し直し（DRAFT でない）と、そろわないときは、行も監査も書かない。
     * 認める処理はこの 1 つのメソッド（設計書 §11-2 の 9）。確かめる仕組みを入れるときは、ここだけを変える。
     *
     * @return 'started'|'already'|'not_ready'
     */
    public function submit(KitchenAccount $actor, Kitchen $kitchen): string
    {
        $now = CarbonImmutable::now('UTC');

        $started = DB::transaction(function () use ($actor, $kitchen, $now): Kitchen|string {
            // 店は文脈の店を引き直す。入力の店の id は使わない
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);

            if ($locked->status !== KitchenStatus::Draft) {
                return 'already';
            }

            if (! $this->readiness($locked)->ready) {
                return 'not_ready';
            }

            $from = $locked->status;
            $to = KitchenTransitions::next($from, KitchenAction::Submit);

            StateWrites::run(fn (): bool => $locked->forceFill([
                'status' => $to,
                'approved_via' => KitchenTransitions::approvedViaFor(KitchenAction::Submit),
                'published_at' => KitchenTransitions::canPublish($to) ? $now : null,
            ])->save());

            $this->audit->write(
                ActorType::KitchenOwner,
                $actor->id,
                'kitchen.started',
                'kitchen',
                $locked->id,
                ['detail' => ['from' => $from->value, 'to' => $to->value]],
            );

            return $locked;
        });

        if (is_string($started)) {
            return $started;
        }

        self::notifyOperator($started, $now);

        return 'started';
    }

    /**
     * 公開を出す（K-16）。始めた後で止められていない店（KitchenTransitions::canPublish）だけ。状態は変えない。
     *
     * @return 'changed'|'unchanged'|'not_started'|'suspended'
     */
    public function publish(KitchenAccount $actor, Kitchen $kitchen): string
    {
        return $this->setPublished($actor, $kitchen, true);
    }

    /**
     * 公開を外す（K-16・Q-44 の「取り消す」）。出せる店と同じ条件のときだけ。状態は変えない。
     *
     * @return 'changed'|'unchanged'|'not_started'|'suspended'
     */
    public function unpublish(KitchenAccount $actor, Kitchen $kitchen): string
    {
        return $this->setPublished($actor, $kitchen, false);
    }

    /**
     * もうその形なら、行も監査も書かない。出せない店は、ロックした行の状態で断る訳を返す
     * （始める前なら 'not_started'、それ以外は 'suspended'）。
     *
     * @return 'changed'|'unchanged'|'not_started'|'suspended'
     */
    private function setPublished(KitchenAccount $actor, Kitchen $kitchen, bool $published): string
    {
        return DB::transaction(function () use ($actor, $kitchen, $published): string {
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);

            if (! KitchenTransitions::canPublish($locked->status)) {
                return $locked->status === KitchenStatus::Draft ? 'not_started' : 'suspended';
            }

            if (($locked->published_at !== null) === $published) {
                return 'unchanged';
            }

            StateWrites::run(fn (): bool => $locked->forceFill([
                'published_at' => $published ? CarbonImmutable::now('UTC') : null,
            ])->save());

            $this->audit->write(
                ActorType::KitchenOwner,
                $actor->id,
                $published ? 'kitchen.published' : 'kitchen.unpublished',
                'kitchen',
                $locked->id,
            );

            return 'changed';
        });
    }

    /**
     * 運営者に知らせる（O-8）。本文は店の名前・日時（JST）・id だけ。
     * 送れなくても始めたことは戻さない。宛先が無い・積めないときはアラートへ（PII は入れない）。
     */
    private static function notifyOperator(Kitchen $kitchen, CarbonImmutable $startedAt): void
    {
        $to = config('hirutasu.operator_notify_email');

        if (! is_string($to) || $to === '') {
            Alert::send('店の登録の知らせを送れません', "OPERATOR_NOTIFY_EMAIL が空です。店の id: {$kitchen->id}");

            return;
        }

        try {
            Mail::to($to)->queue(new KitchenStartedNoticeMail($kitchen->name, JstDate::dateTimeOf($startedAt), $kitchen->id));
        } catch (Throwable $e) {
            // 例外の文には SQL や積もうとした中身が入ることがあるので、種類だけを書く
            Alert::send('店の登録の知らせを積めませんでした', '店の id: '.$kitchen->id.' / '.$e::class);
        }
    }
}
