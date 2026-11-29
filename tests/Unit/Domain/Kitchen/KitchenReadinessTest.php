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
    '宛先が空' => [fn () => readinessInput(notifyEmail: ''), ReadinessItem::NotifyEmail],
    '電話が null' => [fn () => readinessInput(phone: null), ReadinessItem::Phone],
    '電話が空' => [fn () => readinessInput(phone: ''), ReadinessItem::Phone],
    '品目が 0' => [fn () => readinessInput(menuItemCount: 0), ReadinessItem::MenuItem],
    '品目が負' => [fn () => readinessInput(menuItemCount: -1), ReadinessItem::MenuItem],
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
    '半角の空白' => ['   '],
    '全角の空白' => ['　　'],
    'タブと改行' => ["\t\n"],
    'NBSP' => ["\u{00A0}\u{00A0}"],
    'ゼロ幅の字' => ["\u{200B}\u{FEFF}"],
]);

it('1 つを変えてもそろったと見る（:dataset）', function (KitchenReadinessInput $in): void {
    expect(checkReadiness($in)->ready)->toBeTrue();
})->with([
    '宛先に + とサブドメイン' => [fn () => readinessInput(notifyEmail: 'order+kitchen@mail.ontake.example')],
    '品目が 4' => [fn () => readinessInput(menuItemCount: 4)],
    '店名の前後に空白' => [fn () => readinessInput(name: '　おんたけ弁当 ')],
    '宛先の前後に空白' => [fn () => readinessInput(notifyEmail: ' order@ontake.example　')],
    '電話の前後に空白' => [fn () => readinessInput(phone: ' 0264-00-1234 ')],
    '電話が 10 桁' => [fn () => readinessInput(phone: '0264001234')],
    '電話が 11 桁' => [fn () => readinessInput(phone: '09012345678')],
    '電話が 10 桁・ハイフンあり' => [fn () => readinessInput(phone: '0264-00-1234')],
    '電話が 11 桁・ハイフンあり' => [fn () => readinessInput(phone: '090-1234-5678')],
]);

it('宛先がメールの形でなければ欠けと見る（:dataset）', function (string $email): void {
    expect(checkReadiness(readinessInput(notifyEmail: $email))->missing)->toBe([ReadinessItem::NotifyEmail]);
})->with([
    '@ が無い' => ['order.ontake.example'],
    'ドメインが無い' => ['order@'],
    'ローカル部が無い' => ['@ontake.example'],
    '途中に空白' => ['order @ontake.example'],
    '@ が 2 つ' => ['order@@ontake.example'],
]);

it('電話の形が違えば欠けと見る（:dataset）', function (string $phone): void {
    expect(checkReadiness(readinessInput(phone: $phone))->missing)->toBe([ReadinessItem::Phone]);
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
    '0 で始まらない' => ['1264001234'],
    '先頭にハイフン' => ['-0264001234'],
    '末尾にハイフン' => ['0264001234-'],
    'ハイフンが続く' => ['0264--00-1234'],
]);
