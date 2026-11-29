<?php

declare(strict_types=1);

namespace App\Support\Kitchen;

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Illuminate\Container\Attributes\Scoped;
use LogicException;

/**
 * いまの要求（またはジョブ）が、どの店のために動いているか（設計書 §11-1・§11-2 の 1）。
 * 張るのはオーナーの組の middleware（SetKitchenContext）だけ。店の id を入力から取らない。
 *
 * #[Scoped] で登録する。キューの worker はジョブの前ごとに作り直す。
 * sync の接続でも、ジョブは文脈の無い状態から始まる（KitchenContextInJobs）。
 * 要求の終わりには SetKitchenContext が捨てる（同じアプリで次の要求を受けても残さない）。
 */
#[Scoped]
final class KitchenContext
{
    private ?KitchenAccount $account = null;

    private ?Kitchen $kitchen = null;

    /**
     * 文脈を張る。1 回だけ。同じ店でもう 1 回呼んでも変えない。違う店なら LogicException。
     */
    public function set(KitchenAccount $account): void
    {
        if ($this->account !== null) {
            if ($this->account->kitchen_id !== $account->kitchen_id) {
                throw new LogicException('店の文脈は、もう別の店で張られています。');
            }

            return;
        }

        $kitchen = $account->kitchen;

        if ($kitchen === null) {
            throw new LogicException('店の無いアカウントでは、店の文脈を張れません。');
        }

        $this->account = $account;
        $this->kitchen = $kitchen;
    }

    public function has(): bool
    {
        return $this->account !== null;
    }

    /**
     * 文脈の店の id。張っていなければ KitchenContextMissing。
     */
    public function id(): int
    {
        return $this->kitchen()->id;
    }

    public function account(): KitchenAccount
    {
        return $this->account ?? throw new KitchenContextMissing;
    }

    public function kitchen(): Kitchen
    {
        return $this->kitchen ?? throw new KitchenContextMissing;
    }
}
