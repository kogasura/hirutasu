<?php

declare(strict_types=1);

use App\Domain\Auth\LoginCode;

// 新しい端末の確認コード（D-102）の入力のそろえ方と比べ方。

it('全角の数字・間の空白とハイフンをそろえて 6 桁の半角にする（:dataset）', function (string $input): void {
    expect(LoginCode::normalize($input))->toBe('012345')
        ->and(LoginCode::matches('012345', LoginCode::normalize($input)))->toBeTrue();
})->with([
    '全角と前後の空白' => ["\u{3000}０１２３４５ "],
    '間の空白' => ['012 345'],
    '全角のハイフン' => ['012－345'],
    '長音の記号' => ['012ー345'],
]);

it('6 桁でない字や違う数字とは合わない（:dataset）', function (string $input): void {
    expect(LoginCode::matches('012345', LoginCode::normalize($input)))->toBeFalse();
})->with([
    '違う数字' => ['012346'],
    '桁が足りない' => ['01234'],
    '数字でない字' => ['01234a'],
]);

it('作るコードはいつも 6 桁の半角の数字', function (): void {
    for ($i = 0; $i < 50; $i++) {
        expect(LoginCode::generate())->toMatch(LoginCode::PATTERN);
    }
});
