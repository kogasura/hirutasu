<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// [モデル, guard, ログインした id から期待する JSON を作る]
$whoIsLoggedIn = [
    'オーナー' => [KitchenAccount::class, 'kitchen', fn (int $id): array => ['kitchen' => $id, 'operator' => null]],
    '運営者' => [Operator::class, 'operator', fn (int $id): array => ['kitchen' => null, 'operator' => $id]],
];

describe('guard', function () use ($whoIsLoggedIn): void {
    beforeEach(function (): void {
        // 2 つの guard で、誰がログインしているかを返す仮の route
        Route::middleware('web')->get('/__test/who', fn () => response()->json([
            'kitchen' => Auth::guard('kitchen')->id(),
            'operator' => Auth::guard('operator')->id(),
        ]));
    });

    it('既定の guard は kitchen', function (): void {
        expect(config('auth.defaults.guard'))->toBe('kitchen');
        expect(Auth::guard())->toBe(Auth::guard('kitchen'));
        expect(config('auth.guards.kitchen'))->toBe(['driver' => 'session', 'provider' => 'kitchen_accounts', 'remember' => 43200]);
        expect(config('auth.guards.operator'))->toBe(['driver' => 'session', 'provider' => 'operators', 'remember' => 120]);
        expect(config('auth.providers.kitchen_accounts'))->toBe(['driver' => 'active_eloquent', 'model' => KitchenAccount::class]);
        expect(config('auth.providers.operators'))->toBe(['driver' => 'active_eloquent', 'model' => Operator::class]);
    });

    it('本体の既定の web の guard と users の provider・broker は使えない', function (): void {
        expect(array_keys(array_filter(config('auth.guards'))))->toBe(['kitchen', 'operator']);
        expect(array_keys(array_filter(config('auth.providers'))))->toBe(['kitchen_accounts', 'operators']);
        expect(array_keys(array_filter(config('auth.passwords'))))->toBe(['kitchen_accounts', 'operators', 'operator_invites']);

        expect(fn () => Auth::guard('web'))->toThrow(InvalidArgumentException::class, 'Auth guard [web] is not defined.');
        expect(fn () => Password::broker('users'))->toThrow(InvalidArgumentException::class);
    });

    it(':dataset の remember の cookie は、guard ごとの期限で切れる', function (string $model, string $guard, int $minutes): void {
        /** @var KitchenAccount|Operator $user */
        $user = $model::factory()->create();
        $this->freezeTime();

        // remember を付けてログインさせる仮の route
        Route::middleware('web')->get('/__test/remember', function () use ($guard, $user): string {
            Auth::guard($guard)->login($user, true);

            return 'ok';
        });

        $cookie = $this->get('/__test/remember')
            ->assertOk()
            ->getCookie(Auth::guard($guard)->getRecallerName(), false);

        expect($cookie)->not->toBeNull()
            ->and($cookie?->getExpiresTime())->toBe(now()->addMinutes($minutes)->getTimestamp());
    })->with([
        'オーナーは 30 日' => [KitchenAccount::class, 'kitchen', 43200],
        '運営者は 120 分' => [Operator::class, 'operator', 120],
    ]);

    it('片方の guard で入っても、もう片方はログインしていない', function (string $model, string $guard, Closure $expected): void {
        /** @var KitchenAccount|Operator $user */
        $user = $model::factory()->create();

        $this->actingAs($user, $guard)
            ->get('/__test/who')
            ->assertOk()
            ->assertExactJson($expected($user->id));
    })->with($whoIsLoggedIn);

    it('セッションの片方の guard の鍵だけで、その guard にだけ入る', function (string $model, string $guard, Closure $expected): void {
        /** @var KitchenAccount|Operator $user */
        $user = $model::factory()->create();

        $this->withSession([Auth::guard($guard)->getName() => $user->id])
            ->get('/__test/who')
            ->assertOk()
            ->assertExactJson($expected($user->id));
    })->with($whoIsLoggedIn);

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
    it('パスワードはハッシュで置き、そのパスワードで確かめられる', function (string $model, string $table, string $guard): void {
        /** @var KitchenAccount|Operator $user */
        $user = $model::factory()->create(['email' => 'user@example.jp', 'password' => 'correct-horse-1']);

        $stored = DB::table($table)->where('id', $user->id)->value('password');

        expect(Hash::check('correct-horse-1', $stored))->toBeTrue();
        expect(Auth::guard($guard)->validate(['email' => 'user@example.jp', 'password' => 'correct-horse-1']))->toBeTrue();
        expect(Auth::guard($guard)->validate(['email' => 'user@example.jp', 'password' => 'wrong-horse-1']))->toBeFalse();
    })->with([
        'オーナー' => [KitchenAccount::class, 'kitchen_accounts', 'kitchen'],
        '運営者' => [Operator::class, 'operators', 'operator'],
    ]);

    it('オーナーの guard は運営者の表を見ない（逆も同じ）', function (): void {
        Operator::factory()->create(['email' => 'ops@example.jp', 'password' => 'correct-horse-2']);
        KitchenAccount::factory()->create(['email' => 'owner@example.jp', 'password' => 'correct-horse-1']);

        expect(Auth::guard('kitchen')->validate(['email' => 'ops@example.jp', 'password' => 'correct-horse-2']))->toBeFalse();
        expect(Auth::guard('operator')->validate(['email' => 'owner@example.jp', 'password' => 'correct-horse-1']))->toBeFalse();
    });
});

describe('emailTaken', function (): void {
    it('メールを、大小と前後の空白を見ずに見つけ、相手のロールでは見つけない', function (string $model, string $other, string $input): void {
        /** @var class-string<KitchenAccount|Operator> $model */
        /** @var class-string<KitchenAccount|Operator> $other */
        $model::factory()->create(['email' => 'Taken@Example.jp']);

        expect($model::emailTaken($input))->toBeTrue();
        expect($other::emailTaken($input))->toBeFalse();
    })->with([
        'オーナー' => [KitchenAccount::class, Operator::class],
        '運営者' => [Operator::class, KitchenAccount::class],
    ])->with([
        'そのまま' => 'Taken@Example.jp',
        '小文字' => 'taken@example.jp',
        '大文字' => 'TAKEN@EXAMPLE.JP',
        '前後の半角の空白' => "\t taken@example.jp ",
        '前後の全角の空白' => "\u{3000}taken@example.jp\u{3000}",
        'ゼロ幅の字と改行' => "\u{200B}taken@example.jp\n",
    ]);

    it('soft delete したオーナーは数えない', function (): void {
        $owner = KitchenAccount::factory()->create(['email' => 'gone@example.jp']);
        StateWrites::run(fn () => $owner->delete());

        expect(KitchenAccount::withTrashed()->where('email', 'gone@example.jp')->exists())->toBeTrue();
        expect(KitchenAccount::emailTaken('gone@example.jp'))->toBeFalse();
    });

    it('止めた運営者は数える', function (): void {
        $operator = Operator::factory()->create(['email' => 'off@example.jp']);
        StateWrites::run(fn () => $operator->forceFill(['disabled_at' => now()])->save());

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
        expect(array_filter(config('auth.passwords')))->toBe([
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
