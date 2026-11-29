<?php

declare(strict_types=1);

use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiDecryptFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * kitchen_accounts の 1 行を、cast を通さずに DB から読む。
 *
 * @return array<string, mixed>
 */
function rawKitchenAccount(int $id): array
{
    return (array) DB::table('kitchen_accounts')->where('id', $id)->first();
}

describe('オーナーの氏名と電話', function (): void {
    it('DB の生の列に、氏名と電話の平文が無い', function (): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => '山田 太郎', 'owner_phone' => '090-1234-5678']);

        $row = rawKitchenAccount($owner->id);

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

    it('書き換えると、新しい暗号文に変わる', function (): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => '山田 太郎']);
        $before = rawKitchenAccount($owner->id)['owner_name_enc'];

        $owner->owner_name = '佐藤 花子';
        $owner->save();

        $after = rawKitchenAccount($owner->id)['owner_name_enc'];
        expect($after)->not->toBe($before)->not->toContain('佐藤');
        expect(KitchenAccount::query()->findOrFail($owner->id)->owner_name)->toBe('佐藤 花子');
    });

    it('null は null のまま置き、null で読める', function (): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => null, 'owner_phone' => null]);

        $row = rawKitchenAccount($owner->id);
        expect($row['owner_name_enc'])->toBeNull();
        expect($row['owner_phone_enc'])->toBeNull();

        $fresh = KitchenAccount::query()->findOrFail($owner->id);
        expect($fresh->owner_name)->toBeNull();
        expect($fresh->owner_phone)->toBeNull();
    });

    it('暗号文の列に平文を入れても、暗号にして置く', function (): void {
        $owner = KitchenAccount::factory()->create();

        $owner->forceFill(['owner_name_enc' => '鈴木 一郎'])->save();

        $stored = rawKitchenAccount($owner->id)['owner_name_enc'];
        expect($stored)->not->toContain('鈴木');
        expect(app(PiiCrypto::class)->decrypt($stored))->toBe('鈴木 一郎');
    });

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

    it('文字列でも null でもない値は断る', function (): void {
        $owner = KitchenAccount::factory()->make();

        expect(fn () => $owner->owner_phone = 9012345678)->toThrow(InvalidArgumentException::class);
    });
});

describe('kitchen_accounts のほかの列', function (): void {
    it('生成列は DB が決め、モデルで書いても保存の前に外す', function (): void {
        $owner = KitchenAccount::factory()->create(['email' => 'owner@example.jp']);
        $owner->refresh();

        expect($owner->active_kitchen_key)->toBe($owner->kitchen_id);
        expect($owner->active_email_key)->toBe('owner@example.jp');

        $owner->forceFill(['active_email_key' => 'other@example.jp', 'active_kitchen_key' => 999])->save();

        $row = rawKitchenAccount($owner->id);
        expect($row['active_email_key'])->toBe('owner@example.jp');
        expect($row['active_kitchen_key'])->toBe($owner->kitchen_id);
    });

    it('オーナーから店を引け、店の状態は KitchenStatus で読める', function (): void {
        $owner = KitchenAccount::factory()->create();

        expect($owner->kitchen)->toBeInstanceOf(Kitchen::class);
        expect($owner->kitchen->status)->toBe(KitchenStatus::Draft);
        expect(Kitchen::query()->findOrFail($owner->kitchen_id)->status)->toBe(KitchenStatus::Draft);
    });

    it('日時の列はマイクロ秒まで置く', function (): void {
        $this->travelTo('2026-12-01 01:02:03.456789');

        $owner = KitchenAccount::factory()->create();

        expect(rawKitchenAccount($owner->id)['created_at'])->toBe('2026-12-01 01:02:03.456789');
        expect(DB::table('kitchens')->where('id', $owner->kitchen_id)->value('created_at'))->toBe('2026-12-01 01:02:03.456789');
    });
});
