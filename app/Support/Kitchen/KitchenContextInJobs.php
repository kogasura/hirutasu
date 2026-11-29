<?php

declare(strict_types=1);

namespace App\Support\Kitchen;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;

/**
 * ジョブは、店の文脈の無い状態から始める（設計書 §11-2 の 1）。
 * sync の接続と dispatchSync では、ジョブが要求と同じアプリで動く。前の文脈を引き継がせない。
 * ジョブが終わったら（失敗しても）、前の文脈に戻す。ジョブの中で張った文脈は外に残さない。
 */
final class KitchenContextInJobs
{
    /**
     * ジョブの前の文脈。キーはジョブの物の id（入れ子の sync のジョブにも合う）。
     *
     * @var array<int, KitchenContext>
     */
    private array $saved = [];

    public function __construct(private readonly Container $app) {}

    public static function register(Container $app, Dispatcher $events): void
    {
        $guard = new self($app);

        $events->listen(JobProcessing::class, $guard->before(...));
        $events->listen(JobAttempted::class, $guard->after(...));
    }

    public function before(JobProcessing $event): void
    {
        $this->saved[spl_object_id($event->job)] = $this->app->make(KitchenContext::class);
        $this->app->forgetInstance(KitchenContext::class);
    }

    public function after(JobAttempted $event): void
    {
        $key = spl_object_id($event->job);
        $context = $this->saved[$key] ?? null;
        unset($this->saved[$key]);

        // 前の文脈が分からなければ、文脈を捨てる（安全側）
        if ($context === null) {
            $this->app->forgetInstance(KitchenContext::class);

            return;
        }

        $this->app->instance(KitchenContext::class, $context);
    }
}
