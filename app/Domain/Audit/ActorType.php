<?php

declare(strict_types=1);

namespace App\Domain\Audit;

/**
 * 監査の行の実行者の種類（設計書 §10-3）。
 * 値は audit_logs.actor_type の CHECK と同じ。値を足すときは CHECK も作り直す。
 */
enum ActorType: string
{
    case Operator = 'OPERATOR';
    case KitchenOwner = 'KITCHEN_OWNER';
    case Guest = 'GUEST';
    case Webhook = 'WEBHOOK';
    case Cron = 'CRON';
}
