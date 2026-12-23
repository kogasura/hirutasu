<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Seller\AddressMode;
use App\Models\AuditLog;
use App\Models\Operator;
use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// 表記（売り手の版の一覧・版を足す・設計書 §13-2・§6-1 O-12・§10-3・D-32）。

/**
 * 正しい入力（販売を始めた後の、全部の欄がそろった形）。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function opsLegalInput(array $over = []): array
{
    return [
        'legal_name' => '山田 太郎',
        'trade_name' => 'ひるたす',
        'supervisor_name' => '山田 太郎',
        'address_mode' => 'ON_REQUEST',
        'notice_address' => '東京都千代田区丸の内 1-1-1',
        'notice_phone' => '050-1234-5678',
        'email' => 'support@example.com',
        'invoice_registration_no' => 'T1234567890123',
        'valid_from' => '2026-12-05',
        ...$over,
    ];
}

/**
 * 売り手の監査の行（書いた順）。
 *
 * @return list<AuditLog>
 */
function opsLegalAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'seller')->orderBy('id')->get()->all();
}

/**
 * 版の行を、DB の列の値のまま（書いた順）。前の行が変わらないかを比べる。
 *
 * @return list<array<string, mixed>>
 */
function opsLegalRows(): array
{
    return Seller::query()->orderBy('id')->get()->map(fn (Seller $seller): array => $seller->getRawOriginal())->all();
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    // JST の 2026-12-01 12:00
    $this->travelTo(CarbonImmutable::parse('2026-12-01 03:00:00', 'UTC'));
    config(['hirutasu.launched' => false]);
});

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('版を新しい順に出し、今の版に印を付ける', function (): void {
        $old = Seller::factory()->create(['trade_name' => '古い屋号', 'valid_from' => CarbonImmutable::parse('2026-11-01 00:00:00', 'Asia/Tokyo')]);
        $now = Seller::factory()->create(['trade_name' => '今の屋号', 'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo')]);
        $next = Seller::factory()->create(['trade_name' => '次の屋号', 'valid_from' => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

        $response = $this->get('/ops/legal')->assertOk();

        $response->assertSeeInOrder([
            'data-seller-version="'.$next->id.'"', '次の屋号', '2026-12-10',
            'data-seller-version="'.$now->id.'"', '今の屋号', '2026-11-20', '今の版',
            'data-seller-version="'.$old->id.'"', '古い屋号', '2026-11-01',
        ], false);
        // 印は今の版の 1 つだけ
        expect(substr_count((string) $response->getContent(), '今の版'))->toBe(2); // 見出し「今の版」と、表の印の 1 つ
    });
});

describe('足す画面', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('今の版の値と、使い始める日の既定（今日・JST）を入れておく', function (): void {
        Seller::factory()->create([
            'legal_name' => '山田 太郎',
            'trade_name' => 'ひるたす',
            'address_mode' => AddressMode::Shown,
            'email' => 'support@example.com',
            'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo'),
        ]);
        // まだ来ていない版の値は入れない
        Seller::factory()->create(['trade_name' => '次の屋号', 'valid_from' => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

        $html = (string) $this->get('/ops/legal/create')->assertOk()->getContent();

        expect($html)->toMatch('/<input\b[^>]*\bname="legal_name"[^>]*\bvalue="山田 太郎"/')
            ->and($html)->toMatch('/<input\b[^>]*\bname="trade_name"[^>]*\bvalue="ひるたす"/')
            ->and($html)->toMatch('/<input\b[^>]*\bname="email"[^>]*\bvalue="support@example.com"/')
            ->and($html)->toMatch('/<option value="SHOWN"\s+selected/')
            ->and($html)->toMatch('/<input\b[^>]*\bname="valid_from"[^>]*\bvalue="2026-12-01"/')
            ->and($html)->toMatch('/<input\b[^>]*\bmin="2026-12-01"/')
            ->and($html)->not->toContain('次の屋号');
    });
});

describe('版を足す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('新しい版を足し、前の行は変えず、監査を 1 行書いて一覧へ戻す', function (): void {
        $previous = Seller::factory()->create([
            'trade_name' => 'ひるたす',
            'representative_name' => '代表 花子',
            'stripe_account_id' => 'acct_123',
            'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo'),
        ]);
        $before = opsLegalRows();

        $this->post('/ops/legal', opsLegalInput())
            ->assertRedirect('/ops/legal')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'legal' && $notice['text'] === '版を足しました' && $notice['tone'] === 'ok');

        $rows = opsLegalRows();
        expect($rows)->toHaveCount(2)
            ->and($rows[0])->toBe($before[0]);

        $added = Seller::query()->whereKeyNot($previous->id)->sole();
        expect($added->legal_name)->toBe('山田 太郎')
            ->and($added->trade_name)->toBe('ひるたす')
            ->and($added->supervisor_name)->toBe('山田 太郎')
            ->and($added->address_mode)->toBe(AddressMode::OnRequest)
            ->and($added->notice_address)->toBe('東京都千代田区丸の内 1-1-1')
            ->and($added->notice_phone)->toBe('050-1234-5678')
            ->and($added->email)->toBe('support@example.com')
            ->and($added->invoice_registration_no)->toBe('T1234567890123')
            // 画面で変えない列は替わりになる版（ここでは今の版）から写す
            ->and($added->stripe_account_id)->toBe('acct_123')
            ->and($added->representative_name)->toBe('代表 花子')
            // JST の 2026-12-05 00:00 は UTC の 2026-12-04 15:00
            ->and($added->getRawOriginal('valid_from'))->toBe('2026-12-04 15:00:00.000000');

        // metadata は版の id と使い始める日だけ（PII を書かない・決まった形と丸ごと比べる）
        $audits = opsLegalAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('seller.version_added')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $added->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['sellerId' => $added->id, 'validFrom' => '2026-12-05']]);

        $json = (string) json_encode($audits[0]->metadata, JSON_UNESCAPED_UNICODE);
        foreach (['山田', '丸の内', '050-1234-5678', 'support@example.com'] as $pii) {
            expect($json)->not->toContain($pii);
        }
    });

    it('使い始める日が今日なら、すぐ今の版になる', function (): void {
        Seller::factory()->create(['trade_name' => '前の屋号', 'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo')]);

        $this->post('/ops/legal', opsLegalInput(['trade_name' => '新しい屋号', 'valid_from' => '2026-12-01']))
            ->assertRedirect('/ops/legal');

        expect(Seller::current(CarbonImmutable::now())?->trade_name)->toBe('新しい屋号');
        $this->get('/ops/legal')->assertSeeInOrder(['今の版', '屋号', '新しい屋号']);
    });

    it('トライアルの間は、屋号と連絡先のメールだけの版を足せる', function (): void {
        $this->post('/ops/legal', opsLegalInput([
            'legal_name' => '',
            'supervisor_name' => '',
            'notice_address' => '　',
            'notice_phone' => '',
            'invoice_registration_no' => '',
        ]))->assertRedirect('/ops/legal')->assertSessionHasNoErrors();

        $added = Seller::query()->sole();
        expect($added->legal_name)->toBeNull()
            ->and($added->supervisor_name)->toBeNull()
            ->and($added->notice_address)->toBeNull()
            ->and($added->notice_phone)->toBeNull()
            ->and($added->invoice_registration_no)->toBeNull()
            // 版が 1 つも無ければ、写す列は空
            ->and($added->stripe_account_id)->toBeNull()
            ->and($added->representative_name)->toBeNull()
            ->and(opsLegalAudits())->toHaveCount(1);
    });

    it('使い始める日の時点の版と同じ中身なら足さず、監査も書かない', function (array $over): void {
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))->assertRedirect('/ops/legal');
        $before = opsLegalRows();

        $this->post('/ops/legal', opsLegalInput($over))
            ->assertRedirect('/ops/legal')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'legal' && $notice['text'] === '前の版と同じなので、足していません' && $notice['tone'] === 'quiet');

        expect(opsLegalRows())->toBe($before)
            ->and(opsLegalAudits())->toHaveCount(1);
    })->with([
        '押し直し' => [['valid_from' => '2026-12-01']],
    ]);

    it('1 欄でも違えば足す', function (string $field, string $value): void {
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))->assertRedirect('/ops/legal');

        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01', $field => $value]))
            ->assertRedirect('/ops/legal')
            ->assertSessionHasNoErrors();

        expect(Seller::query()->count())->toBe(2)
            ->and(opsLegalAudits())->toHaveCount(2);
    })->with([
        ['address_mode', 'SHOWN'],
    ]);

    it('今の版と同じ中身でも、その前にまだ来ていない別の版があれば足す', function (): void {
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))->assertRedirect('/ops/legal');
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-10', 'trade_name' => '次の屋号']))->assertRedirect('/ops/legal');

        // 12-15 から、今の版の中身に戻す
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-15']))
            ->assertRedirect('/ops/legal')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '版を足しました');

        expect(Seller::query()->count())->toBe(3)
            ->and(opsLegalAudits())->toHaveCount(3)
            ->and(Seller::current(CarbonImmutable::parse('2026-12-15 00:00:00', 'Asia/Tokyo'))?->trade_name)->toBe('ひるたす');
    });

    it('画面で変えない列は、今の版でなく、使い始める日の時点で効いている版から写す', function (): void {
        $screen = array_diff_key(opsLegalInput(), ['valid_from' => true]);
        Seller::factory()->create([...$screen, 'trade_name' => '今の屋号', 'stripe_account_id' => 'acct_now', 'representative_name' => '今の代表', 'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo')]);
        // 12-10 から Stripe のアカウントを替える版（まだ来ていない）
        Seller::factory()->create([...$screen, 'stripe_account_id' => 'acct_next', 'representative_name' => '次の代表', 'valid_from' => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

        // 画面の欄が 12-10 の版と同じなら、足さない
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-15']))
            ->assertRedirect('/ops/legal')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '前の版と同じなので、足していません');
        expect(Seller::query()->count())->toBe(2);

        // 欄を変えて足しても、12-10 で替えたアカウントと代表者を戻さない
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-15', 'trade_name' => '新しい屋号']))
            ->assertRedirect('/ops/legal')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '版を足しました');

        $added = Seller::current(CarbonImmutable::parse('2026-12-15 00:00:00', 'Asia/Tokyo'));
        expect($added?->trade_name)->toBe('新しい屋号')
            ->and($added?->stripe_account_id)->toBe('acct_next')
            ->and($added?->representative_name)->toBe('次の代表')
            ->and(opsLegalAudits())->toHaveCount(1);
    });

    it('今日の 0 時より後に効き始めた今の版があっても、今日の分を足せばすぐ今の版になる', function (): void {
        // 今の版は JST の今日 10:00 から（時計は JST の 12:00）
        Seller::factory()->create(['trade_name' => '前の屋号', 'valid_from' => CarbonImmutable::parse('2026-12-01 01:00:00', 'UTC')]);

        $this->post('/ops/legal', opsLegalInput(['trade_name' => '新しい屋号', 'valid_from' => '2026-12-01']))
            ->assertRedirect('/ops/legal')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '版を足しました');

        $current = Seller::current(CarbonImmutable::now());
        expect($current?->trade_name)->toBe('新しい屋号')
            // 今日の分は足した時刻から（0 時にさかのぼらない）
            ->and($current?->getRawOriginal('valid_from'))->toBe('2026-12-01 03:00:00.000000');
    });

    it('同時に届いた同じ送信は、最後の版の行を握ってから比べ、後の側は足さない', function (): void {
        Seller::factory()->create(['trade_name' => '前の屋号', 'stripe_account_id' => 'acct_1', 'representative_name' => '代表 花子', 'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo')]);

        // 鍵を取った直後に、先の側が同じ中身の版を足し終えた形にする
        $done = false;
        DB::listen(static function (QueryExecuted $query) use (&$done): void {
            if (! $done && str_contains($query->sql, 'from `sellers`') && str_contains($query->sql, 'for update')) {
                $done = true;
                Seller::factory()->create([
                    ...array_diff_key(opsLegalInput(), ['valid_from' => true]),
                    'address_mode' => AddressMode::OnRequest,
                    'stripe_account_id' => 'acct_1',
                    'representative_name' => '代表 花子',
                    'valid_from' => CarbonImmutable::now('UTC'),
                ]);
            }
        });

        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))
            ->assertRedirect('/ops/legal')
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '前の版と同じなので、足していません');

        expect($done)->toBeTrue()
            ->and(Seller::query()->count())->toBe(2)
            ->and(opsLegalAudits())->toBe([]);
    });
});

describe('販売を始めた後', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
        config(['hirutasu.launched' => true]);
    });

    it('氏名が無ければ断り、行も監査も作らない', function (string $field, string $message): void {
        $this->from('/ops/legal/create')
            ->post('/ops/legal', opsLegalInput([$field => '　']))
            ->assertRedirect('/ops/legal/create')
            ->assertSessionHasErrors([$field => $message]);

        expect(Seller::query()->count())->toBe(0)
            ->and(opsLegalAudits())->toBe([]);
    })->with([
        ['legal_name', '氏名（戸籍上）を入れてください'],
    ]);
});

describe('入力の断り', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('入力が違えば断り、行も監査も作らない', function (string $field, mixed $value): void {
        $this->from('/ops/legal/create')
            ->post('/ops/legal', opsLegalInput([$field => $value]))
            ->assertRedirect('/ops/legal/create')
            ->assertSessionHasErrors($field);

        expect(Seller::query()->count())->toBe(0)
            ->and(opsLegalAudits())->toBe([]);
    })->with([
        '屋号に向きを変える字（U+202E）' => ['trade_name', "ひる\u{202E}たす"],
        '登録番号が 12 桁' => ['invoice_registration_no', 'T123456789012'],
    ]);

    it('列の長さちょうどの字は通し、そのまま残す', function (string $field, string $value): void {
        $this->post('/ops/legal', opsLegalInput([$field => $value]))
            ->assertRedirect('/ops/legal')
            ->assertSessionHasNoErrors();

        expect(Seller::query()->sole()->getAttribute($field))->toBe($value)
            ->and(opsLegalAudits())->toHaveCount(1);
    })->with([
        '屋号が 100 字' => ['trade_name', str_repeat('あ', 100)],
    ]);

    it('JST の 0 時を過ぎたら、UTC で同じ日でも前の日は断る', function (): void {
        // UTC の 2026-12-01 15:30 は JST の 2026-12-02 00:30
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));

        $this->from('/ops/legal/create')
            ->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))
            ->assertSessionHasErrors(['valid_from' => '使い始める日は今日より前にできません']);

        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-02']))
            ->assertSessionHasNoErrors();

        expect(Seller::query()->count())->toBe(1);
    });
});
