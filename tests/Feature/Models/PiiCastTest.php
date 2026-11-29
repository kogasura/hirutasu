<?php

declare(strict_types=1);

use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiDecryptFailed;
use App\Support\StateWrites;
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

    it('書き換えると、新しい暗号文に変わる', function () use ($raw): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => '山田 太郎']);
        $before = $raw($owner->id)['owner_name_enc'];

        $owner->owner_name = '佐藤 花子';
        $owner->save();

        $after = $raw($owner->id)['owner_name_enc'];
        expect($after)->not->toBe($before)->not->toContain('佐藤');
        expect(KitchenAccount::query()->findOrFail($owner->id)->owner_name)->toBe('佐藤 花子');
    });

    it('null は null のまま置き、null で読める', function () use ($raw): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => null, 'owner_phone' => null]);

        $row = $raw($owner->id);
        expect($row['owner_name_enc'])->toBeNull();
        expect($row['owner_phone_enc'])->toBeNull();

        $fresh = KitchenAccount::query()->findOrFail($owner->id);
        expect($fresh->owner_name)->toBeNull();
        expect($fresh->owner_phone)->toBeNull();
    });

    it('暗号文の列に暗号文でない値（:dataset）を入れると、保存で断り、DB は変わらない', function (string $column, string $value) use ($raw): void {
        $owner = KitchenAccount::factory()->create();
        $before = $raw($owner->id);

        expect(fn () => $owner->forceFill([$column => $value])->save())
            ->toThrow(LogicException::class, "{$column} に暗号文でない値は置けません。");

        expect($raw($owner->id))->toBe($before);
    })->with([
        '氏名の平文' => ['owner_name_enc', '鈴木 一郎'],
        '電話の平文' => ['owner_phone_enc', '090-9999-0000'],
        '空文字' => ['owner_name_enc', ''],
        'base64 の JSON だが tag が無い' => ['owner_name_enc', base64_encode('{"iv":"a","value":"b","mac":"c"}')],
    ]);

    it('新しく作るときも、暗号文の列に平文を入れると断る', function (): void {
        $owner = KitchenAccount::factory()->make();
        $owner->forceFill(['owner_phone_enc' => '090-9999-0000']);

        // 新しい行は kitchen_id（状態の列）も書くので、印を立てて保存する
        expect(fn () => StateWrites::run(fn () => $owner->save()))->toThrow(LogicException::class, 'owner_phone_enc に暗号文でない値は置けません。');
        expect(DB::table('kitchen_accounts')->count())->toBe(0);
    });

    it('暗号文の列に、暗号文と null は置ける', function () use ($raw): void {
        $owner = KitchenAccount::factory()->create();
        $ciphertext = app(PiiCrypto::class)->encrypt('鈴木 一郎');

        $owner->forceFill(['owner_name_enc' => $ciphertext, 'owner_phone_enc' => null])->save();

        $row = $raw($owner->id);
        expect($row['owner_name_enc'])->toBe($ciphertext);
        expect($row['owner_phone_enc'])->toBeNull();
        expect(KitchenAccount::query()->findOrFail($owner->id)->owner_name)->toBe('鈴木 一郎');
    });

    it('別名で書くと暗号文の列に暗号文が入り、暗号文の列を読むと暗号文のまま', function () use ($raw): void {
        $owner = KitchenAccount::factory()->make();
        $owner->owner_name = '鈴木 一郎';

        expect(PiiCrypto::appearsEncrypted($owner->owner_name_enc))->toBeTrue();
        expect($owner->owner_name_enc)->not->toContain('鈴木');

        StateWrites::run(fn () => $owner->save());
        $fresh = KitchenAccount::query()->findOrFail($owner->id);

        expect($fresh->owner_name_enc)->toBe($raw($owner->id)['owner_name_enc']);
        expect($fresh->owner_phone_enc)->toBe($raw($owner->id)['owner_phone_enc']);
        expect(app(PiiCrypto::class)->decrypt((string) $fresh->owner_name_enc))->toBe('鈴木 一郎');
    });

    it('暗号文の列を select していないと、別名を読むと LogicException（null と取り違えない）', function (string $alias, string $column): void {
        $owner = KitchenAccount::factory()->create();

        $partial = KitchenAccount::query()->select('id', 'email')->findOrFail($owner->id);

        expect(fn () => $partial->{$alias})->toThrow(LogicException::class, "PII の暗号文の列（{$column}）を読んでいません。");
    })->with([
        '氏名' => ['owner_name', 'owner_name_enc'],
        '電話' => ['owner_phone', 'owner_phone_enc'],
    ]);

    it('暗号文の列を select すれば別名で読め、値が null なら null', function (): void {
        $owner = KitchenAccount::factory()->create(['owner_name' => '山田 太郎', 'owner_phone' => null]);

        $partial = KitchenAccount::query()->select('id', 'owner_name_enc', 'owner_phone_enc')->findOrFail($owner->id);

        expect($partial->owner_name)->toBe('山田 太郎');
        expect($partial->owner_phone)->toBeNull();
    });

    it('暗号文の列を select していなくても、配列にはできる', function (): void {
        $owner = KitchenAccount::factory()->create();

        $array = KitchenAccount::query()->select('id', 'email')->findOrFail($owner->id)->toArray();

        expect($array)->toBe(['id' => $owner->id, 'email' => $owner->email]);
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

describe('kitchen_accounts のほかの列', function () use ($raw): void {
    it('生成列は DB が決め、モデルで書いても保存の前に外す', function () use ($raw): void {
        $owner = KitchenAccount::factory()->create(['email' => 'owner@example.jp']);
        $owner->refresh();

        expect($owner->active_kitchen_key)->toBe($owner->kitchen_id);
        expect($owner->active_email_key)->toBe('owner@example.jp');

        $owner->forceFill(['active_email_key' => 'other@example.jp', 'active_kitchen_key' => 999])->save();

        $row = $raw($owner->id);
        expect($row['active_email_key'])->toBe('owner@example.jp');
        expect($row['active_kitchen_key'])->toBe($owner->kitchen_id);
    });

    it('オーナーから店を引け、店の状態は KitchenStatus で読める', function (): void {
        $owner = KitchenAccount::factory()->create();

        expect($owner->kitchen)->toBeInstanceOf(Kitchen::class);
        expect($owner->kitchen->status)->toBe(KitchenStatus::Draft);
    });

    it('日時の列はマイクロ秒まで置く', function () use ($raw): void {
        $this->travelTo('2026-12-01 01:02:03.456789');

        $owner = KitchenAccount::factory()->create();

        expect($raw($owner->id)['created_at'])->toBe('2026-12-01 01:02:03.456789');
        expect(DB::table('kitchens')->where('id', $owner->kitchen_id)->value('created_at'))->toBe('2026-12-01 01:02:03.456789');
    });
});
