<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Concerns\BelongsToKitchen;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\Scopes\KitchenScope;
use App\Support\Kitchen\KitchenContext;
use App\Support\Kitchen\KitchenContextMissing;
use App\Support\StateWrites;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * テストのための店の持ち物。表は一時の表（kitchen_context_test_items）。
 *
 * @property int $id
 * @property int $kitchen_id
 * @property string $name
 */
final class KitchenContextTestItem extends Model
{
    use BelongsToKitchen;

    protected $table = 'kitchen_context_test_items';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['kitchen_id' => 'integer'];
    }
}

/**
 * KitchenContextTestItem と同じ表で、kitchen_id を cast しない。渡した値がそのまま creating に届く。
 *
 * @property int $id
 * @property int|string $kitchen_id
 * @property string $name
 */
final class KitchenContextTestRawItem extends Model
{
    use BelongsToKitchen;

    protected $table = 'kitchen_context_test_items';

    protected $guarded = [];

    public $timestamps = false;
}

/**
 * キューで動かすテストのジョブ。文脈があるかを記録する。account を渡すと、先に文脈を張る。
 * fail なら、記録した後に落ちる。
 */
final class KitchenContextTestJob implements ShouldQueue
{
    use Queueable;

    /** @var list<array{label: string, has: bool}> */
    public static array $seen = [];

    public function __construct(public string $label, public ?int $accountId = null, public bool $fail = false) {}

    public function handle(KitchenContext $context): void
    {
        if ($this->accountId !== null) {
            $context->set(KitchenAccount::query()->findOrFail($this->accountId));
        }

        self::$seen[] = ['label' => $this->label, 'has' => $context->has()];

        if ($this->fail) {
            throw new RuntimeException('テストのジョブが落ちました。');
        }
    }
}

/**
 * 店とオーナーを 1 組作る。店は登録した直後（DRAFT）。suspended なら止められた店にする。
 */
function kitchenContextOwner(bool $suspended = false): KitchenAccount
{
    $kitchen = Kitchen::factory()->create();

    if ($suspended) {
        StateWrites::run(fn () => $kitchen->forceFill([
            'status' => KitchenStatus::Suspended,
            'approved_via' => ApprovedVia::Auto,
            'suspended_at' => now(),
        ])->save());
    }

    return KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);
}

/**
 * 店の持ち物の行を、scope を通さずに置く。
 */
function kitchenContextInsertItem(int $kitchenId, string $name): int
{
    return (int) DB::table('kitchen_context_test_items')->insertGetId(['kitchen_id' => $kitchenId, 'name' => $name]);
}

beforeEach(function (): void {
    // 一時の表は暗黙の commit を起こさないので、RefreshDatabase のトランザクションの中で作れる
    DB::statement('DROP TEMPORARY TABLE IF EXISTS kitchen_context_test_items');
    DB::statement(
        'CREATE TEMPORARY TABLE kitchen_context_test_items ('
        .'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
        .'kitchen_id BIGINT UNSIGNED NOT NULL, '
        .'name VARCHAR(50) NOT NULL)'
    );

    $this->ownerA = kitchenContextOwner();
    $this->ownerB = kitchenContextOwner();
    $this->itemA = kitchenContextInsertItem($this->ownerA->kitchen_id, '店 A の品');
    $this->itemB = kitchenContextInsertItem($this->ownerB->kitchen_id, '店 B の品');

    // オーナーの組の仮の route（本物と同じ middleware の組）
    Route::middleware(['web', 'auth:kitchen', 'kitchen.context'])->group(function (): void {
        Route::get('/kitchen/__test/items', fn () => response()->json(
            KitchenContextTestItem::query()->orderBy('id')->pluck('name')->all(),
        ));
        Route::get('/kitchen/__test/items/{item}', fn (KitchenContextTestItem $item) => response()->json([
            'name' => $item->name,
        ]));
        Route::get('/kitchen/__test/context', fn (KitchenContext $context) => response()->json([
            'has' => $context->has(),
            'id' => $context->id(),
        ]));
        // 要求の中で sync のジョブを動かし、その後の文脈を返す。account を渡すと、ジョブの中でその店の文脈を張る
        Route::get('/kitchen/__test/jobs', function (Request $request) {
            $account = $request->query('account');
            $job = new KitchenContextTestJob('要求の中のジョブ', is_string($account) ? (int) $account : null);

            if ($request->query('via') === 'dispatch') {
                dispatch($job);
            } else {
                dispatch_sync($job);
            }

            $context = app(KitchenContext::class);

            return response()->json(['has' => $context->has(), 'id' => $context->id()]);
        });
        // 流す形の返事。本体は middleware を抜けた後に動く
        Route::get('/kitchen/__test/stream', fn () => response()->stream(function (): void {
            echo json_encode(['has' => app(KitchenContext::class)->has()]);
        }));
    });

    // 書く順を逆にした route（優先の並びで auth:kitchen が先に動くかを見る）
    Route::middleware(['web', 'kitchen.context', 'auth:kitchen'])->get('/kitchen/__test/reversed/context', fn (KitchenContext $context) => response()->json([
        'has' => $context->has(),
        'id' => $context->id(),
    ]));

    // 文脈を張らない route（別の要求で文脈が残らないかを見る）
    Route::middleware('web')->get('/__test/context', fn () => response()->json([
        'has' => app(KitchenContext::class)->has(),
    ]));

    Route::middleware(['web', 'auth:operator'])->get('/ops/__test/home', fn () => 'ok');
    Route::middleware(['web', 'auth:kitchen'])->get('/opsx/__test/home', fn () => 'ok');
});

describe('KitchenContext', function (): void {
    it('張っていなければ has は false で、id・account・kitchen は KitchenContextMissing', function (): void {
        $context = app(KitchenContext::class);

        expect($context->has())->toBeFalse();
        expect(fn () => $context->id())->toThrow(KitchenContextMissing::class, '店の文脈が張られていません。');
        expect(fn () => $context->account())->toThrow(KitchenContextMissing::class);
        expect(fn () => $context->kitchen())->toThrow(KitchenContextMissing::class);
    });

    it('張るとアカウントと店と店の id を返す', function (): void {
        $context = app(KitchenContext::class);
        $context->set($this->ownerA);

        expect($context->has())->toBeTrue();
        expect($context->id())->toBe($this->ownerA->kitchen_id);
        expect($context->account()->id)->toBe($this->ownerA->id);
        expect($context->kitchen()->id)->toBe($this->ownerA->kitchen_id);
        expect(app(KitchenContext::class))->toBe($context);
    });

    it('同じ店でもう 1 回張っても変わらず、違う店では LogicException', function (): void {
        $context = app(KitchenContext::class);
        $context->set($this->ownerA);
        $context->set(KitchenAccount::query()->findOrFail($this->ownerA->id));

        expect($context->account())->toBe($this->ownerA);
        expect(fn () => $context->set($this->ownerB))
            ->toThrow(LogicException::class, '店の文脈は、もう別の店で張られています。');
        expect($context->id())->toBe($this->ownerA->kitchen_id);
    });

    it('店を消したアカウントでは張れない', function (): void {
        StateWrites::run(fn () => $this->ownerA->kitchen?->delete());
        $account = KitchenAccount::query()->findOrFail($this->ownerA->id);

        expect(fn () => app(KitchenContext::class)->set($account))
            ->toThrow(LogicException::class, '店の無いアカウントでは、店の文脈を張れません。');
        expect(app(KitchenContext::class)->has())->toBeFalse();
    });
});

describe('BelongsToKitchen', function (): void {
    it('文脈が無いまま問い合わせると KitchenContextMissing（何も見せない）', function (Closure $query): void {
        expect(fn () => $query())->toThrow(KitchenContextMissing::class);
    })->with([
        'get' => fn () => KitchenContextTestItem::query()->get(),
        'find' => fn () => KitchenContextTestItem::query()->find(1),
        'count' => fn () => KitchenContextTestItem::query()->count(),
        'exists' => fn () => KitchenContextTestItem::query()->exists(),
    ]);

    it('文脈が無いまま問い合わせても、行は書き換わらず消えない', function (): void {
        expect(fn () => KitchenContextTestItem::query()->update(['name' => '書き換え']))->toThrow(KitchenContextMissing::class);
        expect(fn () => KitchenContextTestItem::query()->delete())->toThrow(KitchenContextMissing::class);

        expect(DB::table('kitchen_context_test_items')->orderBy('id')->pluck('name')->all())->toBe(['店 A の品', '店 B の品']);
    });

    it('文脈があると、自分の店の行だけが出る', function (): void {
        app(KitchenContext::class)->set($this->ownerA);

        expect(KitchenContextTestItem::query()->pluck('id')->all())->toBe([$this->itemA]);
        expect(KitchenContextTestItem::query()->count())->toBe(1);
        expect(KitchenContextTestItem::query()->find($this->itemB))->toBeNull();
        expect(KitchenContextTestItem::query()->whereKey($this->itemB)->exists())->toBeFalse();
    });

    it('文脈があると、一括の書き換えも自分の店の行だけに効く', function (): void {
        app(KitchenContext::class)->set($this->ownerA);

        expect(KitchenContextTestItem::query()->update(['name' => '書き換え']))->toBe(1);

        expect(DB::table('kitchen_context_test_items')->orderBy('id')->pluck('name')->all())->toBe(['書き換え', '店 B の品']);
    });

    it('文脈があると、作るときに kitchen_id が入る', function (): void {
        app(KitchenContext::class)->set($this->ownerA);

        $item = KitchenContextTestItem::query()->create(['name' => '新しい品']);

        expect($item->kitchen_id)->toBe($this->ownerA->kitchen_id);
        expect(DB::table('kitchen_context_test_items')->where('id', $item->id)->value('kitchen_id'))->toBe($this->ownerA->kitchen_id);
    });

    // cast ありのモデルは getAttribute が先に int にする。cast なしのモデルで、文字列のまま届く値も確かめる
    it('文脈と同じ店の id を渡して作れる（整数でも数字の文字列でも）', function (string $model, Closure $id): void {
        app(KitchenContext::class)->set($this->ownerA);

        $item = $model::query()->create(['name' => '新しい品', 'kitchen_id' => $id($this->ownerA->kitchen_id)]);

        expect(DB::table('kitchen_context_test_items')->where('id', $item->id)->value('kitchen_id'))->toBe($this->ownerA->kitchen_id);
    })->with([
        '整数' => [KitchenContextTestItem::class, fn (int $id): int => $id],
        '数字の文字列' => [KitchenContextTestItem::class, fn (int $id): string => (string) $id],
        '整数（cast なし）' => [KitchenContextTestRawItem::class, fn (int $id): int => $id],
        '数字の文字列（cast なし）' => [KitchenContextTestRawItem::class, fn (int $id): string => (string) $id],
    ]);

    it('文脈と違う店の id や、数字だけでない id で作ると LogicException で、行はできない', function (string $model, Closure $id): void {
        app(KitchenContext::class)->set($this->ownerA);

        expect(fn () => $model::query()->create(['name' => '紛れ込み', 'kitchen_id' => $id($this->ownerA->kitchen_id, $this->ownerB->kitchen_id)]))
            ->toThrow(LogicException::class, '文脈と違う店の行は作れません。');

        expect(DB::table('kitchen_context_test_items')->where('name', '紛れ込み')->exists())->toBeFalse();
    })->with([
        '別の店の id' => [KitchenContextTestItem::class, fn (int $own, int $other): int => $other],
        '別の店の id の文字列' => [KitchenContextTestItem::class, fn (int $own, int $other): string => (string) $other],
        '数字の後ろに字' => [KitchenContextTestItem::class, fn (int $own, int $other): string => $other.'x'],
        '別の店の id（cast なし）' => [KitchenContextTestRawItem::class, fn (int $own, int $other): int => $other],
        '別の店の id の文字列（cast なし）' => [KitchenContextTestRawItem::class, fn (int $own, int $other): string => (string) $other],
        '数字の後ろに字（cast なし）' => [KitchenContextTestRawItem::class, fn (int $own, int $other): string => $other.'x'],
        '文脈と同じ id の後ろに字' => [KitchenContextTestItem::class, fn (int $own, int $other): string => $own.'x'],
        '文脈と同じ id の後ろに字（cast なし）' => [KitchenContextTestRawItem::class, fn (int $own, int $other): string => $own.'x'],
    ]);

    it('文脈が無く kitchen_id も無いと、作るときに LogicException で、行はできない', function (): void {
        expect(fn () => KitchenContextTestItem::query()->create(['name' => '持ち主なし']))
            ->toThrow(LogicException::class, '店の文脈が無いので、kitchen_id を渡してください。');

        expect(DB::table('kitchen_context_test_items')->where('name', '持ち主なし')->exists())->toBeFalse();
    });

    it('文脈が無くても、kitchen_id を渡せば作れる', function (): void {
        $item = KitchenContextTestItem::query()->create(['name' => '運営の品', 'kitchen_id' => $this->ownerB->kitchen_id]);

        expect(DB::table('kitchen_context_test_items')->where('id', $item->id)->value('kitchen_id'))->toBe($this->ownerB->kitchen_id);
    });

    it('withoutGlobalScope を付けると、文脈が無くても有っても全部の店の行が出る', function (): void {
        $all = [$this->itemA, $this->itemB];

        expect(KitchenContextTestItem::query()->withoutGlobalScope(KitchenScope::class)->orderBy('id')->pluck('id')->all())->toBe($all);

        app(KitchenContext::class)->set($this->ownerA);

        expect(KitchenContextTestItem::query()->withoutGlobalScope(KitchenScope::class)->orderBy('id')->pluck('id')->all())->toBe($all);
        expect(KitchenContextTestItem::query()->withoutGlobalScopes()->orderBy('id')->pluck('id')->all())->toBe($all);
    });
});

describe('SetKitchenContext', function (): void {
    it('ログインした店の文脈が張られ、自分の店の行だけが出る', function (): void {
        $this->actingAs($this->ownerA, 'kitchen')
            ->get('/kitchen/__test/context')
            ->assertOk()
            ->assertExactJson(['has' => true, 'id' => $this->ownerA->kitchen_id]);

        $this->actingAs($this->ownerA, 'kitchen')
            ->get('/kitchen/__test/items')
            ->assertOk()
            ->assertExactJson(['店 A の品']);
    });

    it('route のモデルの解決は文脈の後に動き、自分の店の行は出て、別の店の行の id は 404', function (): void {
        $this->actingAs($this->ownerA, 'kitchen')
            ->get("/kitchen/__test/items/{$this->itemA}")
            ->assertOk()
            ->assertExactJson(['name' => '店 A の品']);

        $this->actingAs($this->ownerA, 'kitchen')
            ->get("/kitchen/__test/items/{$this->itemB}")
            ->assertNotFound()
            ->assertDontSee('店 B の品');

        $this->actingAs($this->ownerB, 'kitchen')
            ->get("/kitchen/__test/items/{$this->itemA}")
            ->assertNotFound();
    });

    it('止められた店（SUSPENDED）のオーナーは通る', function (): void {
        $owner = kitchenContextOwner(suspended: true);
        expect($owner->kitchen?->status)->toBe(KitchenStatus::Suspended);
        $item = kitchenContextInsertItem($owner->kitchen_id, '止められた店の品');

        $this->actingAs($owner, 'kitchen')
            ->get("/kitchen/__test/items/{$item}")
            ->assertOk()
            ->assertExactJson(['name' => '止められた店の品']);
    });

    it('止めたアカウント・消したアカウント・消した店は、ログアウトして /kitchen/login へ', function (Closure $break): void {
        $account = $break($this->ownerA);

        $this->actingAs($account, 'kitchen')
            ->withSession(['kept' => 'x'])
            ->get('/kitchen/__test/items')
            ->assertRedirect('/kitchen/login')
            ->assertSessionMissing('kept');

        $this->assertGuest('kitchen');
        expect(app(KitchenContext::class)->has())->toBeFalse();
    })->with([
        '止めたアカウント' => function (KitchenAccount $account): KitchenAccount {
            StateWrites::run(fn () => $account->forceFill(['disabled_at' => now()])->save());

            return $account;
        },
        '消したアカウント' => function (KitchenAccount $account): KitchenAccount {
            StateWrites::run(fn () => $account->delete());

            return $account;
        },
        '消した店（読み直したアカウント）' => function (KitchenAccount $account): KitchenAccount {
            StateWrites::run(fn () => Kitchen::query()->findOrFail($account->kitchen_id)->delete());

            return KitchenAccount::query()->findOrFail($account->id);
        },
        '消した店（店を読み込み済みのアカウント）' => function (KitchenAccount $account): KitchenAccount {
            StateWrites::run(fn () => $account->kitchen?->delete());

            return $account;
        },
    ]);

    it('止めたアカウントはセッションから入っても、ログアウトして /kitchen/login へ', function (): void {
        StateWrites::run(fn () => $this->ownerA->forceFill(['disabled_at' => now()])->save());
        $key = auth()->guard('kitchen')->getName();

        // 止めたアカウントは、ログインの provider（ActiveEloquentUserProvider）がもう引かない。
        // そのため auth:kitchen がゲストとして /kitchen/login へ送り、この middleware までは来ない。
        // セッションに残った id は provider が断るので使えず、次のログインでセッションごと作り直される。
        $this->withSession([$key => $this->ownerA->id])
            ->get('/kitchen/__test/items')
            ->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');
    });

    it('middleware を書く順が逆でも、auth:kitchen の後に文脈が張られる', function (): void {
        $this->actingAs($this->ownerA, 'kitchen')
            ->get('/kitchen/__test/reversed/context')
            ->assertOk()
            ->assertExactJson(['has' => true, 'id' => $this->ownerA->kitchen_id]);
    });

    it('middleware を書く順が逆でも、ログインしていない人は /kitchen/login へ行き、セッションは消されない', function (): void {
        $this->withSession(['kept' => 'x'])
            ->get('/kitchen/__test/reversed/context')
            ->assertRedirect('/kitchen/login')
            ->assertSessionHas('kept', 'x');
    });

    it('ログインしていない人は、/kitchen は /kitchen/login へ、/ops は /ops/login へ', function (string $path, string $login): void {
        $this->get($path)->assertRedirect($login);
    })->with([
        '店の一覧' => ['/kitchen/__test/items', '/kitchen/login'],
        '店の行' => ['/kitchen/__test/items/1', '/kitchen/login'],
        '運営者' => ['/ops/__test/home', '/ops/login'],
        'ops で始まるだけの path' => ['/opsx/__test/home', '/kitchen/login'],
    ]);

    it('運営者でログインしても、店の route には入れない', function (): void {
        $this->actingAs(Operator::factory()->create(), 'operator')
            ->get('/kitchen/__test/items')
            ->assertRedirect('/kitchen/login');
    });
});

describe('文脈が残らない', function (): void {
    it('別の要求の間で文脈が残らない', function (): void {
        $this->actingAs($this->ownerA, 'kitchen')
            ->get('/kitchen/__test/context')
            ->assertOk()
            ->assertJson(['has' => true]);

        expect(app(KitchenContext::class)->has())->toBeFalse();

        // ログインしたままでも、文脈を張らない route では文脈が無い
        $this->actingAs($this->ownerA, 'kitchen')
            ->get('/__test/context')
            ->assertOk()
            ->assertExactJson(['has' => false]);

        // 店の持ち物を引く途中で例外になっても、次の要求に残らない
        $this->actingAs($this->ownerA, 'kitchen')
            ->get("/kitchen/__test/items/{$this->itemB}")
            ->assertNotFound();

        $this->get('/__test/context')
            ->assertOk()
            ->assertExactJson(['has' => false]);

        // 別の店でログインし直すと、その店の文脈になる
        $this->actingAs($this->ownerB, 'kitchen')
            ->get('/kitchen/__test/context')
            ->assertOk()
            ->assertExactJson(['has' => true, 'id' => $this->ownerB->kitchen_id]);
    });

    it('流す形の返事の本体では、文脈が無い（店の持ち物は先に引いておく）', function (): void {
        $response = $this->actingAs($this->ownerA, 'kitchen')
            ->get('/kitchen/__test/stream')
            ->assertOk();

        expect($response->streamedContent())->toBe('{"has":false}');
    });

    it('要求の中の sync のジョブは、文脈の無い状態から始まり、終わると要求の文脈に戻る', function (string $via): void {
        config(['queue.default' => 'sync']);
        KitchenContextTestJob::$seen = [];

        $this->actingAs($this->ownerA, 'kitchen')
            ->get("/kitchen/__test/jobs?via={$via}")
            ->assertOk()
            ->assertExactJson(['has' => true, 'id' => $this->ownerA->kitchen_id]);

        expect(KitchenContextTestJob::$seen)->toBe([['label' => '要求の中のジョブ', 'has' => false]]);
        expect(app(KitchenContext::class)->has())->toBeFalse();
    })->with([
        'dispatchSync' => 'sync',
        'sync の接続に dispatch' => 'dispatch',
    ]);

    it('要求の中の sync のジョブで別の店の文脈を張っても、要求の文脈は変わらない', function (): void {
        KitchenContextTestJob::$seen = [];

        $this->actingAs($this->ownerA, 'kitchen')
            ->get("/kitchen/__test/jobs?account={$this->ownerB->id}")
            ->assertOk()
            ->assertExactJson(['has' => true, 'id' => $this->ownerA->kitchen_id]);

        expect(KitchenContextTestJob::$seen)->toBe([['label' => '要求の中のジョブ', 'has' => true]]);
        expect(DB::table('failed_jobs')->count())->toBe(0);
    });

    it('sync のジョブが落ちても、ジョブの中の文脈は残らず、前の文脈に戻る', function (): void {
        KitchenContextTestJob::$seen = [];
        app(KitchenContext::class)->set($this->ownerA);

        expect(fn () => dispatch_sync(new KitchenContextTestJob('落ちるジョブ', $this->ownerB->id, fail: true)))
            ->toThrow(RuntimeException::class, 'テストのジョブが落ちました。');

        expect(KitchenContextTestJob::$seen)->toBe([['label' => '落ちるジョブ', 'has' => true]]);
        expect(app(KitchenContext::class)->id())->toBe($this->ownerA->kitchen_id);
    });

    it('キューの worker で、前のジョブの文脈が次のジョブに残らない', function (): void {
        config(['queue.default' => 'database']);
        KitchenContextTestJob::$seen = [];

        dispatch(new KitchenContextTestJob('張るジョブ', $this->ownerA->id));
        dispatch(new KitchenContextTestJob('次のジョブ'));
        dispatch(new KitchenContextTestJob('別の店で張るジョブ', $this->ownerB->id));

        // worker は process 全体のメモリを見て止まる（既定の 128MB）。試験の全部を 1 つの process で回すと
        // 積もったメモリでその線を越え、終了コード 12 で止まる。ここで確かめたいのは文脈なので、線を上げる。
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024])->assertSuccessful();

        expect(KitchenContextTestJob::$seen)->toBe([
            ['label' => '張るジョブ', 'has' => true],
            ['label' => '次のジョブ', 'has' => false],
            ['label' => '別の店で張るジョブ', 'has' => true],
        ]);
        expect(DB::table('failed_jobs')->count())->toBe(0);
        expect(DB::table('jobs')->count())->toBe(0);
    });
});
