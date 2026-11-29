<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * 2 つの guard で、誰がログインしているかを返す仮の route。
 */
function guardsTestRoute(): void
{
    Route::middleware('web')->get('/__test/who', fn () => response()->json([
        'kitchen' => Auth::guard('kitchen')->id(),
        'operator' => Auth::guard('operator')->id(),
    ]));
}

describe('guard', function (): void {
    it('既定の guard は kitchen', function (): void {
        expect(config('auth.defaults.guard'))->toBe('kitchen');
        expect(Auth::guard())->toBe(Auth::guard('kitchen'));
        expect(config('auth.guards.kitchen'))->toBe(['driver' => 'session', 'provider' => 'kitchen_accounts']);
        expect(config('auth.guards.operator'))->toBe(['driver' => 'session', 'provider' => 'operators']);
        expect(config('auth.providers.kitchen_accounts'))->toBe(['driver' => 'eloquent', 'model' => KitchenAccount::class]);
        expect(config('auth.providers.operators'))->toBe(['driver' => 'eloquent', 'model' => Operator::class]);
    });

    it('オーナーで入っても、operator の guard はログインしていない', function (): void {
        guardsTestRoute();
        $owner = KitchenAccount::factory()->create();

        $this->actingAs($owner, 'kitchen')
            ->get('/__test/who')
            ->assertOk()
            ->assertExactJson(['kitchen' => $owner->id, 'operator' => null]);
    });

    it('運営者で入っても、kitchen の guard はログインしていない', function (): void {
        guardsTestRoute();
        $operator = Operator::factory()->create();

        $this->actingAs($operator, 'operator')
            ->get('/__test/who')
            ->assertOk()
            ->assertExactJson(['kitchen' => null, 'operator' => $operator->id]);
    });

    it('2 つの guard のセッションの鍵は違い、片方のログインはもう片方の鍵に入らない', function (): void {
        $owner = KitchenAccount::factory()->create();
        $kitchenKey = Auth::guard('kitchen')->getName();
        $operatorKey = Auth::guard('operator')->getName();

        expect($kitchenKey)->not->toBe($operatorKey);

        Auth::guard('kitchen')->login($owner);

        expect(session()->get($kitchenKey))->toBe($owner->id);
        expect(session()->has($operatorKey))->toBeFalse();

        // 覚えている利用者を捨て、セッションだけから読み直す
        Auth::forgetGuards();

        expect(Auth::guard('kitchen')->id())->toBe($owner->id);
        expect(Auth::guard('operator')->check())->toBeFalse();
    });

    it('同じ id の運営者がいても、オーナーのセッションでは運営者に入れない', function (): void {
        $owner = KitchenAccount::factory()->create();
        Operator::factory()->create(['id' => $owner->id]);

        Auth::guard('kitchen')->login($owner);
        Auth::forgetGuards();

        expect(Auth::guard('operator')->user())->toBeNull();
    });
});

describe('パスワード', function (): void {
    it('オーナーのパスワードはハッシュで置き、そのパスワードで確かめられる', function (): void {
        $owner = KitchenAccount::factory()->create(['email' => 'owner@example.jp', 'password' => 'correct-horse-1']);

        $stored = DB::table('kitchen_accounts')->where('id', $owner->id)->value('password');

        expect($stored)->not->toBe('correct-horse-1');
        expect(Hash::check('correct-horse-1', $stored))->toBeTrue();
        expect(Auth::guard('kitchen')->validate(['email' => 'owner@example.jp', 'password' => 'correct-horse-1']))->toBeTrue();
        expect(Auth::guard('kitchen')->validate(['email' => 'owner@example.jp', 'password' => 'wrong-horse-1']))->toBeFalse();
    });

    it('運営者のパスワードはハッシュで置き、そのパスワードで確かめられる', function (): void {
        $operator = Operator::factory()->create(['email' => 'ops@example.jp', 'password' => 'correct-horse-2']);

        $stored = DB::table('operators')->where('id', $operator->id)->value('password');

        expect($stored)->not->toBe('correct-horse-2');
        expect(Hash::check('correct-horse-2', $stored))->toBeTrue();
        expect(Auth::guard('operator')->validate(['email' => 'ops@example.jp', 'password' => 'correct-horse-2']))->toBeTrue();
    });

    it('オーナーの guard は運営者の表を見ない（逆も同じ）', function (): void {
        Operator::factory()->create(['email' => 'ops@example.jp', 'password' => 'correct-horse-2']);
        KitchenAccount::factory()->create(['email' => 'owner@example.jp', 'password' => 'correct-horse-1']);

        expect(Auth::guard('kitchen')->validate(['email' => 'ops@example.jp', 'password' => 'correct-horse-2']))->toBeFalse();
        expect(Auth::guard('operator')->validate(['email' => 'owner@example.jp', 'password' => 'correct-horse-1']))->toBeFalse();
    });
});

describe('emailTaken', function (): void {
    it('オーナーのメールを、大小と前後の空白を見ずに見つける', function (string $input): void {
        KitchenAccount::factory()->create(['email' => 'Owner@Example.jp']);

        expect(KitchenAccount::emailTaken($input))->toBeTrue();
        expect(Operator::emailTaken($input))->toBeFalse();
    })->with([
        'そのまま' => 'Owner@Example.jp',
        '小文字' => 'owner@example.jp',
        '大文字' => 'OWNER@EXAMPLE.JP',
        '前後の半角の空白' => '  owner@example.jp ',
        '前後の全角の空白' => "\u{3000}owner@example.jp\u{3000}",
        'ゼロ幅の字と改行' => "\u{200B}owner@example.jp\n",
    ]);

    it('運営者のメールを、大小と前後の空白を見ずに見つける', function (string $input): void {
        Operator::factory()->create(['email' => 'Ops@Example.jp']);

        expect(Operator::emailTaken($input))->toBeTrue();
        expect(KitchenAccount::emailTaken($input))->toBeFalse();
    })->with([
        '小文字' => 'ops@example.jp',
        '大文字' => 'OPS@EXAMPLE.JP',
        '前後の空白' => "\t ops@example.jp\u{3000}",
    ]);

    it('soft delete したオーナーは数えない', function (): void {
        KitchenAccount::factory()->create(['email' => 'gone@example.jp'])->delete();

        expect(KitchenAccount::withTrashed()->where('email', 'gone@example.jp')->exists())->toBeTrue();
        expect(KitchenAccount::emailTaken('gone@example.jp'))->toBeFalse();
    });

    it('止めた運営者は数える', function (): void {
        Operator::factory()->create(['email' => 'off@example.jp'])->forceFill(['disabled_at' => now()])->save();

        expect(Operator::emailTaken('off@example.jp'))->toBeTrue();
    });

    it('違うメール・一部だけ同じメール・空は見つけない', function (string $input): void {
        KitchenAccount::factory()->create(['email' => 'owner@example.jp']);
        Operator::factory()->create(['email' => 'ops@example.jp']);

        expect(KitchenAccount::emailTaken($input))->toBeFalse();
        expect(Operator::emailTaken($input))->toBeFalse();
    })->with([
        '違う' => 'other@example.jp',
        '前だけ' => 'owner@example',
        'LIKE の字' => 'owner@example.j%',
        '空' => '',
        '空白だけ' => "\u{3000} ",
    ]);
});

describe('パスワードの broker', function (): void {
    it('3 つの broker は決めた表・期限で設定してある', function (): void {
        expect(config('auth.defaults.passwords'))->toBe('kitchen_accounts');
        // Laravel は本体の既定（users の broker）を混ぜるので、決めた 3 つだけを見る
        expect(Arr::only(config('auth.passwords'), ['kitchen_accounts', 'operators', 'operator_invites']))->toBe([
            'kitchen_accounts' => [
                'provider' => 'kitchen_accounts',
                'table' => 'password_reset_tokens',
                'expire' => 60,
                'throttle' => 60,
            ],
            'operators' => [
                'provider' => 'operators',
                'table' => 'operator_password_reset_tokens',
                'expire' => 60,
                'throttle' => 60,
            ],
            'operator_invites' => [
                'provider' => 'operators',
                'table' => 'operator_invites',
                'expire' => 4320,
                'throttle' => 60,
            ],
        ]);
    });

    it('broker はその表にトークンを置き、期限を過ぎると使えない', function (string $broker, string $model, string $table, int $minutes): void {
        /** @var KitchenAccount|Operator $user */
        $user = $model::factory()->create();
        $tokens = Password::broker($broker);

        $token = $tokens->createToken($user);

        foreach (['password_reset_tokens', 'operator_password_reset_tokens', 'operator_invites'] as $other) {
            expect(DB::table($other)->where('email', $user->email)->exists())->toBe($other === $table);
        }

        $this->travel($minutes - 1)->minutes();
        expect($tokens->tokenExists($user, $token))->toBeTrue();

        $this->travel(2)->minutes();
        expect($tokens->tokenExists($user, $token))->toBeFalse();
    })->with([
        'オーナーの再設定' => ['kitchen_accounts', KitchenAccount::class, 'password_reset_tokens', 60],
        '運営者の再設定' => ['operators', Operator::class, 'operator_password_reset_tokens', 60],
        '運営者の招待' => ['operator_invites', Operator::class, 'operator_invites', 4320],
    ]);
});
