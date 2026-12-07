<?php

declare(strict_types=1);

use App\Domain\Kitchen\KitchenReadiness;
use App\Domain\Kitchen\KitchenReadinessInput;
use App\Domain\Kitchen\ReadinessItem;
use App\Domain\Kitchen\ReadinessResult;

// 「お店を始める」の条件（店名・電話・発注の知らせの宛先・品目 1 つ以上）を確かめる。

/**
 * そろった値を元に、一部だけ変えた入力を作る。
 */
function readinessInput(
    string $name = 'おんたけ弁当',
    string $notifyEmail = 'order@ontake.example',
    ?string $phone = '0264-00-1234',
    int $menuItemCount = 1,
): KitchenReadinessInput {
    return new KitchenReadinessInput($name, $notifyEmail, $phone, $menuItemCount);
}

function checkReadiness(KitchenReadinessInput $in): ReadinessResult
{
    return (new KitchenReadiness)->check($in);
}

it('全部そろえば ready で、足りないものは無い', function (): void {
    $result = checkReadiness(readinessInput());

    expect($result->ready)->toBeTrue()
        ->and($result->missing)->toBe([]);
});

it('1 つ欠けると、その項目だけを返す（:dataset）', function (KitchenReadinessInput $in, ReadinessItem $item): void {
    $result = checkReadiness($in);

    expect($result->ready)->toBeFalse()
        ->and($result->missing)->toBe([$item]);
})->with([
    '店名が空' => [fn () => readinessInput(name: ''), ReadinessItem::Name],
    '品目が 0' => [fn () => readinessInput(menuItemCount: 0), ReadinessItem::MenuItem],
]);

it('全部欠けると、画面の「そろえるもの」の順で返す', function (): void {
    $result = checkReadiness(readinessInput(name: '', notifyEmail: '', phone: null, menuItemCount: 0));

    expect($result->ready)->toBeFalse()
        ->and($result->missing)->toBe([
            ReadinessItem::Name,
            ReadinessItem::Phone,
            ReadinessItem::NotifyEmail,
            ReadinessItem::MenuItem,
        ]);
});

it('空白だけの字は空と見る（:dataset）', function (string $blank): void {
    $result = checkReadiness(readinessInput(name: $blank, notifyEmail: $blank, phone: $blank));

    expect($result->missing)->toBe([
        ReadinessItem::Name,
        ReadinessItem::Phone,
        ReadinessItem::NotifyEmail,
    ]);
})->with([
    '全角の空白' => ['　　'],
]);

it('1 つを変えてもそろったと見る（:dataset）', function (KitchenReadinessInput $in): void {
    expect(checkReadiness($in)->ready)->toBeTrue();
})->with([
    '店名の前後に空白' => [fn () => readinessInput(name: '　おんたけ弁当 ')],
    '電話が 11 桁・ハイフンあり' => [fn () => readinessInput(phone: '090-1234-5678')],
]);

it('宛先がメールの形でなければ欠けと見る（:dataset）', function (string $email): void {
    expect(checkReadiness(readinessInput(notifyEmail: $email))->missing)->toBe([ReadinessItem::NotifyEmail]);
})->with([
    '@ が無い' => ['order.ontake.example'],
]);

it('電話の形が違えば欠けと見る（:dataset）', function (string $phone): void {
    expect(checkReadiness(readinessInput(phone: $phone))->missing)->toBe([ReadinessItem::Phone]);
})->with([
    '9 桁' => ['026400123'],
    '全角の数字' => ['０２６４００１２３４'],
]);
