<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiDecryptFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// kitchen_accounts の 1 行を、cast を通さずに DB から読む
$raw = fn (int $id): array => (array) DB::table('kitchen_accounts')->where('id', $id)->first();

describe('オーナーの氏名と電話', function () use ($raw): void {
    it('DB の生の列に、氏名と電話の平文が無い', function () use ($raw): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => '山田 太郎', 'owner_phone' => '090-1234-5678']);

        $row = $raw($owner->id);

        expect($row)->not->toHaveKeys(['owner_name', 'owner_phone']);
        foreach ($row as $value) {
            expect((string) $value)->not->toContain('山田')->not->toContain('090-1234-5678');
        }

        // 暗号文は PII の鍵で戻せる
        $crypto = app(PiiCrypto::class);
        expect($crypto->decrypt($row['owner_name_enc']))->toBe('山田 太郎');
        expect($crypto->decrypt($row['owner_phone_enc']))->toBe('090-1234-5678');
    });

    it('読み直すと元に戻る', function (): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => '山田 太郎', 'owner_phone' => '090-1234-5678']);

        $fresh = KitchenAccount::query()->findOrFail($owner->id);

        expect($fresh->owner_name)->toBe('山田 太郎');
        expect($fresh->owner_phone)->toBe('090-1234-5678');
    });

    it('暗号文の列に暗号文でない値（:dataset）を入れると、保存で断り、DB は変わらない', function (string $column, string $value) use ($raw): void {
        $owner = KitchenAccount::factory()->create();
        $before = $raw($owner->id);

        expect(fn () => $owner->forceFill([$column => $value])->save())
            ->toThrow(LogicException::class, "{$column} に暗号文でない値は置けません。");

        expect($raw($owner->id))->toBe($before);
    })->with([
        '氏名の平文' => ['owner_name_enc', '鈴木 一郎'],
        'base64 の JSON だが tag が無い' => ['owner_name_enc', base64_encode('{"iv":"a","value":"b","mac":"c"}')],
    ]);

    it('配列にしても、氏名・電話・暗号文を出さない', function (): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => '山田 太郎', 'owner_phone' => '090-1234-5678']);

        $array = KitchenAccount::query()->findOrFail($owner->id)->toArray();

        expect($array)->not->toHaveKeys(['owner_name', 'owner_phone', 'owner_name_enc', 'owner_phone_enc', 'password', 'remember_token']);
        expect(json_encode($array, JSON_UNESCAPED_UNICODE))->not->toContain('山田');
    });

    it('暗号文を戻せないときは PiiDecryptFailed を出す', function (): void {
        $owner = KitchenAccount::factory()->create();
        DB::table('kitchen_accounts')->where('id', $owner->id)->update(['owner_name_enc' => 'こわれた暗号文']);

        $fresh = KitchenAccount::query()->findOrFail($owner->id);

        expect(fn () => $fresh->owner_name)->toThrow(PiiDecryptFailed::class);
    });
});
