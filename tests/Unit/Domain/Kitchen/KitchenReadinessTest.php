<?php

declare(strict_types=1);

use App\Domain\Kitchen\KitchenReadiness;
use App\Domain\Kitchen\KitchenReadinessInput;
use App\Domain\Kitchen\ReadinessItem;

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

it('全部そろえば ready で、足りないものは無い', function (): void {
    $result = (new KitchenReadiness)->check(readinessInput());

    expect($result->ready)->toBeTrue()
        ->and($result->missing)->toBe([]);
});

it('1 つ欠けると、その項目だけを返す（:dataset）', function (KitchenReadinessInput $in, ReadinessItem $item): void {
    $result = (new KitchenReadiness)->check($in);

    expect($result->ready)->toBeFalse()
        ->and($result->missing)->toBe([$item]);
})->with([
    '店名が空' => [fn () => readinessInput(name: ''), ReadinessItem::Name],
    '宛先が空' => [fn () => readinessInput(notifyEmail: ''), ReadinessItem::NotifyEmail],
    '電話が null' => [fn () => readinessInput(phone: null), ReadinessItem::Phone],
    '電話が空' => [fn () => readinessInput(phone: ''), ReadinessItem::Phone],
    '品目が 0' => [fn () => readinessInput(menuItemCount: 0), ReadinessItem::MenuItem],
    '品目が負' => [fn () => readinessInput(menuItemCount: -1), ReadinessItem::MenuItem],
]);

it('全部欠けると、画面の「そろえるもの」の順で返す', function (): void {
    $result = (new KitchenReadiness)->check(readinessInput(name: '', notifyEmail: '', phone: null, menuItemCount: 0));

    expect($result->ready)->toBeFalse()
        ->and($result->missing)->toBe([
            ReadinessItem::Name,
            ReadinessItem::Phone,
            ReadinessItem::NotifyEmail,
            ReadinessItem::MenuItem,
        ]);
});

it('空白だけの字は空と見る（:dataset）', function (string $blank): void {
    $result = (new KitchenReadiness)->check(readinessInput(name: $blank, notifyEmail: $blank, phone: $blank));

    expect($result->missing)->toBe([
        ReadinessItem::Name,
        ReadinessItem::Phone,
        ReadinessItem::NotifyEmail,
    ]);
})->with([
    '半角の空白' => ['   '],
    '全角の空白' => ['　　'],
    'タブと改行' => ["\t\n"],
]);

it('前後に空白があっても、中身があればそろったと見る', function (): void {
    $result = (new KitchenReadiness)->check(readinessInput(
        name: '　おんたけ弁当 ',
        notifyEmail: ' order@ontake.example　',
        phone: ' 0264-00-1234 ',
    ));

    expect($result->ready)->toBeTrue();
});

it('宛先がメールの形でなければ欠けと見る（:dataset）', function (string $email): void {
    $result = (new KitchenReadiness)->check(readinessInput(notifyEmail: $email));

    expect($result->missing)->toBe([ReadinessItem::NotifyEmail]);
})->with([
    '@ が無い' => ['order.ontake.example'],
    'ドメインが無い' => ['order@'],
    'ローカル部が無い' => ['@ontake.example'],
    '途中に空白' => ['order @ontake.example'],
    '@ が 2 つ' => ['order@@ontake.example'],
]);

it('宛先がメールの形ならそろったと見る', function (): void {
    $result = (new KitchenReadiness)->check(readinessInput(notifyEmail: 'order+kitchen@mail.ontake.example'));

    expect($result->ready)->toBeTrue();
});

it('電話は数字が 10〜11 桁ならそろったと見る（:dataset）', function (string $phone): void {
    $result = (new KitchenReadiness)->check(readinessInput(phone: $phone));

    expect($result->ready)->toBeTrue();
})->with([
    '10 桁' => ['0264001234'],
    '11 桁' => ['09012345678'],
    '10 桁・ハイフンあり' => ['0264-00-1234'],
    '11 桁・ハイフンあり' => ['090-1234-5678'],
]);

it('電話の形が違えば欠けと見る（:dataset）', function (string $phone): void {
    $result = (new KitchenReadiness)->check(readinessInput(phone: $phone));

    expect($result->missing)->toBe([ReadinessItem::Phone]);
})->with([
    '9 桁' => ['026400123'],
    '9 桁・ハイフンあり' => ['0264-00-123'],
    '12 桁' => ['090123456789'],
    '12 桁・ハイフンあり' => ['090-1234-56789'],
    'ハイフンだけ' => ['----------'],
    '全角の数字' => ['０２６４００１２３４'],
    '全角のハイフン' => ['0264－00－1234'],
    '括弧' => ['(0264)00-1234'],
    '国番号の +' => ['+81264001234'],
    '途中に空白' => ['0264 00 1234'],
]);

it('品目が 2 つ以上でもそろったと見る', function (): void {
    $result = (new KitchenReadiness)->check(readinessInput(menuItemCount: 4));

    expect($result->ready)->toBeTrue();
});
