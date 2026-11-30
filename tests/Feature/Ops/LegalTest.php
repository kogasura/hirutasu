<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Seller\AddressMode;
use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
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
        'trade_name' => '昼タス',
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

describe('ログイン', function (): void {
    it('運営者でなければ運営者のログインへ戻し、何も変えない', function (?string $who, string $method, string $path): void {
        Seller::factory()->create();

        if ($who === 'kitchen') {
            $this->actingAs(KitchenAccount::factory()->create(), 'kitchen');
        }

        $this->call($method, $path, opsLegalInput())->assertRedirect('/ops/login');

        expect(Seller::query()->count())->toBe(1)
            ->and(opsLegalAudits())->toBe([]);
    })->with([
        'ログインしていない' => [null],
        '店のオーナー（kitchen の guard）' => ['kitchen'],
    ])->with([
        ['GET', '/ops/legal'],
        ['GET', '/ops/legal/create'],
        ['POST', '/ops/legal'],
    ]);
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
        expect(substr_count((string) $response->getContent(), 'state--done'))->toBe(1);
    });

    it('今の版の中身を地の字で出す（ⓘ に入れない）', function (): void {
        Seller::factory()->create([
            'legal_name' => '山田 太郎',
            'trade_name' => '昼タス',
            'supervisor_name' => '山田 一郎',
            'address_mode' => AddressMode::Shown,
            'notice_address' => '東京都千代田区丸の内 1-1-1',
            'notice_phone' => '050-1234-5678',
            'email' => 'support@example.com',
            'invoice_registration_no' => 'T1234567890123',
            'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo'),
        ]);

        $response = $this->get('/ops/legal')->assertOk();

        $response->assertSeeInOrder([
            '氏名（戸籍上）', '山田 太郎',
            '屋号', '昼タス',
            '運営統括責任者', '山田 一郎',
            '住所と電話の出し方', '表記に出す',
            '通知用の住所', '東京都千代田区丸の内 1-1-1',
            '通知用の電話', '050-1234-5678',
            '連絡先のメール', 'support@example.com',
            '登録番号', 'T1234567890123',
            '使い始めた日', '2026-11-20',
        ]);
        expect((string) $response->getContent())->not->toContain('<details');
    });

    it('トライアルの版（屋号とメールだけ）は、無い欄を「なし」と出す', function (): void {
        Seller::factory()->create(['trade_name' => '昼タス', 'email' => 'trial@example.com', 'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo')]);

        $this->get('/ops/legal')
            ->assertOk()
            ->assertSeeInOrder(['氏名（戸籍上）', 'なし', '屋号', '昼タス', '運営統括責任者', 'なし', '請求があったら開示する', '通知用の住所', 'なし', '通知用の電話', 'なし', 'trial@example.com', '登録番号', 'なし']);
    });

    it('使い始める日がまだ来ていない版しか無ければ、今の版は無いと出す', function (): void {
        Seller::factory()->create(['trade_name' => '次の屋号', 'valid_from' => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

        $response = $this->get('/ops/legal')->assertOk()
            ->assertSee('今の版はまだありません')
            ->assertSee('次の屋号');
        expect((string) $response->getContent())->not->toContain('state--done');
    });

    it('版が無ければ、無いと出す', function (): void {
        $this->get('/ops/legal')
            ->assertOk()
            ->assertSee('今の版はまだありません')
            ->assertSee('版はまだありません')
            ->assertSee('/ops/legal/create', false);
    });
});

describe('足す画面', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('今の版の値と、使い始める日の既定（今日・JST）を入れておく', function (): void {
        Seller::factory()->create([
            'legal_name' => '山田 太郎',
            'trade_name' => '昼タス',
            'address_mode' => AddressMode::Shown,
            'email' => 'support@example.com',
            'valid_from' => CarbonImmutable::parse('2026-11-20 00:00:00', 'Asia/Tokyo'),
        ]);
        // まだ来ていない版の値は入れない
        Seller::factory()->create(['trade_name' => '次の屋号', 'valid_from' => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

        $html = (string) $this->get('/ops/legal/create')->assertOk()->getContent();

        expect($html)->toMatch('/<input\b[^>]*\bname="legal_name"[^>]*\bvalue="山田 太郎"/')
            ->and($html)->toMatch('/<input\b[^>]*\bname="trade_name"[^>]*\bvalue="昼タス"/')
            ->and($html)->toMatch('/<input\b[^>]*\bname="email"[^>]*\bvalue="support@example.com"/')
            ->and($html)->toMatch('/<option value="SHOWN"\s+selected/')
            ->and($html)->toMatch('/<input\b[^>]*\bname="valid_from"[^>]*\bvalue="2026-12-01"/')
            ->and($html)->toMatch('/<input\b[^>]*\bmin="2026-12-01"/')
            ->and($html)->not->toContain('次の屋号');
    });

    it('JST の 0 時を過ぎたら、次の日を今日にする', function (): void {
        // UTC の 15:00 は JST の次の日の 00:00
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:00:00', 'UTC'));

        $html = (string) $this->get('/ops/legal/create')->assertOk()->getContent();

        expect($html)->toMatch('/<input\b[^>]*\bname="valid_from"[^>]*\bvalue="2026-12-02"/');
    });

    it('販売を始めた後は、氏名・通知用の住所と電話を必須にする', function (bool $launched): void {
        config(['hirutasu.launched' => $launched]);

        $html = (string) $this->get('/ops/legal/create')->assertOk()->getContent();

        foreach (['legal_name', 'notice_address', 'notice_phone'] as $name) {
            $pattern = '/<input\b[^>]*\bname="'.$name.'"[^>]*\brequired\b/';
            expect(preg_match($pattern, $html))->toBe($launched ? 1 : 0);
        }
    })->with([true, false]);
});

describe('版を足す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('新しい版を足し、前の行は変えず、監査を 1 行書いて一覧へ戻す', function (): void {
        $previous = Seller::factory()->create([
            'trade_name' => '昼タス',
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
            ->and($added->trade_name)->toBe('昼タス')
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

    it('前後の空白（全角を含む）を落とす', function (): void {
        $this->post('/ops/legal', opsLegalInput(['trade_name' => '　昼タス ', 'email' => ' support@example.com　']))
            ->assertRedirect('/ops/legal')
            ->assertSessionHasNoErrors();

        $added = Seller::query()->sole();
        expect($added->trade_name)->toBe('昼タス')
            ->and($added->email)->toBe('support@example.com');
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
        '日だけ後にした' => [['valid_from' => '2026-12-05']],
        '前後の空白だけが違う' => [['valid_from' => '2026-12-01', 'trade_name' => ' 昼タス　']],
    ]);

    it('足したときと足さなかったときの知らせを、一覧に出す', function (): void {
        $this->followingRedirects()
            ->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))
            ->assertOk()
            ->assertSee('版を足しました')
            ->assertSee('#i-check', false)
            ->assertDontSee('notice--quiet', false);

        // 同じ中身は、印の無い静かな知らせ
        $this->followingRedirects()
            ->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))
            ->assertOk()
            ->assertSee('前の版と同じなので、足していません')
            ->assertSee('notice--quiet', false)
            ->assertDontSee('#i-check', false);
    });

    it('1 欄でも違えば足す', function (string $field, string $value): void {
        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01']))->assertRedirect('/ops/legal');

        $this->post('/ops/legal', opsLegalInput(['valid_from' => '2026-12-01', $field => $value]))
            ->assertRedirect('/ops/legal')
            ->assertSessionHasNoErrors();

        expect(Seller::query()->count())->toBe(2)
            ->and(opsLegalAudits())->toHaveCount(2);
    })->with([
        ['legal_name', '山田 次郎'],
        ['trade_name', '昼タス二号'],
        ['supervisor_name', '山田 次郎'],
        ['address_mode', 'SHOWN'],
        ['notice_address', '大阪府大阪市北区 1-1'],
        ['notice_phone', '03-1234-5678'],
        ['email', 'other@example.com'],
        ['invoice_registration_no', ''],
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
            ->and(Seller::current(CarbonImmutable::parse('2026-12-15 00:00:00', 'Asia/Tokyo'))?->trade_name)->toBe('昼タス');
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

    it('氏名・通知用の住所・通知用の電話が無ければ断り、行も監査も作らない', function (string $field, string $message): void {
        $this->from('/ops/legal/create')
            ->post('/ops/legal', opsLegalInput([$field => '　']))
            ->assertRedirect('/ops/legal/create')
            ->assertSessionHasErrors([$field => $message]);

        expect(Seller::query()->count())->toBe(0)
            ->and(opsLegalAudits())->toBe([]);
    })->with([
        ['legal_name', '氏名（戸籍上）を入れてください'],
        ['notice_address', '通知用の住所を入れてください'],
        ['notice_phone', '通知用の電話を入れてください'],
    ]);

    it('3 つがそろえば足す', function (): void {
        $this->post('/ops/legal', opsLegalInput(['supervisor_name' => '', 'invoice_registration_no' => '']))
            ->assertRedirect('/ops/legal')
            ->assertSessionHasNoErrors();

        expect(Seller::query()->count())->toBe(1)
            ->and(opsLegalAudits())->toHaveCount(1);
    });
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
        '屋号が空' => ['trade_name', ''],
        '屋号が全角の空白だけ' => ['trade_name', '　'],
        '屋号が 101 字' => ['trade_name', str_repeat('あ', 101)],
        '屋号が配列' => ['trade_name', ['a']],
        '屋号に改行' => ['trade_name', "昼\nタス"],
        '屋号に NUL' => ['trade_name', "昼\0タス"],
        '屋号に行の区切り（U+2028）' => ['trade_name', "昼\u{2028}タス"],
        '屋号に向きを変える字（U+202E）' => ['trade_name', "昼\u{202E}タス"],
        '氏名が 101 字' => ['legal_name', str_repeat('あ', 101)],
        '氏名に改行' => ['legal_name', "山田\n太郎"],
        '氏名に向きを変える字（U+2066）' => ['legal_name', "山田\u{2066}太郎"],
        '運営統括責任者が 101 字' => ['supervisor_name', str_repeat('あ', 101)],
        '運営統括責任者に段の区切り（U+2029）' => ['supervisor_name', "山田\u{2029}太郎"],
        '出し方が空' => ['address_mode', ''],
        '出し方が外の値' => ['address_mode', 'HIDDEN'],
        '出し方が小文字' => ['address_mode', 'shown'],
        '通知用の住所が 256 字' => ['notice_address', str_repeat('あ', 256)],
        '通知用の住所に改行' => ['notice_address', "東京都\n千代田区"],
        '電話が 0 で始まらない' => ['notice_phone', '50-1234-5678'],
        '電話が 9 桁' => ['notice_phone', '03-123-456'],
        '電話が 12 桁' => ['notice_phone', '090-1234-56789'],
        '電話にハイフンが続く' => ['notice_phone', '03--1234-5678'],
        '電話が全角の数字' => ['notice_phone', '０５０-１２３４-５６７８'],
        'メールが空' => ['email', ''],
        'メールの形が違う' => ['email', 'support'],
        'メールに ASCII の外の字' => ['email', 'サポート@example.com'],
        'メールが 255 字' => ['email', str_repeat('a', 243).'@example.com'],
        '登録番号に T が無い' => ['invoice_registration_no', '1234567890123'],
        '登録番号が 12 桁' => ['invoice_registration_no', 'T123456789012'],
        '登録番号が 14 桁' => ['invoice_registration_no', 'T12345678901234'],
        '登録番号が小文字の t' => ['invoice_registration_no', 't1234567890123'],
        '使い始める日が空' => ['valid_from', ''],
        '使い始める日が昨日（JST）' => ['valid_from', '2026-11-30'],
        '使い始める日の形が違う' => ['valid_from', '2026/12/05'],
        '使い始める日が無い日' => ['valid_from', '2026-02-30'],
    ]);

    it('正しくない UTF-8 は空にせずに断り、行も監査も作らない', function (string $field, string $message): void {
        $this->from('/ops/legal/create')
            ->post('/ops/legal', opsLegalInput([$field => "\xFF\xFE昼タス"]))
            ->assertRedirect('/ops/legal/create')
            ->assertSessionHasErrors([$field => $message]);

        expect(Seller::query()->count())->toBe(0)
            ->and(opsLegalAudits())->toBe([]);
    })->with([
        ['legal_name', '氏名（戸籍上）に使えない字が入っています'],
        ['trade_name', '屋号に使えない字が入っています'],
        ['supervisor_name', '運営統括責任者に使えない字が入っています'],
        ['notice_address', '通知用の住所に使えない字が入っています'],
        ['notice_phone', '通知用の電話に使えない字が入っています'],
        ['email', '連絡先のメールに使えない字が入っています'],
        ['invoice_registration_no', '登録番号に使えない字が入っています'],
    ]);

    it('列の長さちょうどの字は通し、そのまま残す', function (string $field, string $value): void {
        $this->post('/ops/legal', opsLegalInput([$field => $value]))
            ->assertRedirect('/ops/legal')
            ->assertSessionHasNoErrors();

        expect(Seller::query()->sole()->getAttribute($field))->toBe($value)
            ->and(opsLegalAudits())->toHaveCount(1);
    })->with([
        '氏名が 100 字' => ['legal_name', str_repeat('あ', 100)],
        '屋号が 100 字' => ['trade_name', str_repeat('あ', 100)],
        '運営統括責任者が 100 字' => ['supervisor_name', str_repeat('あ', 100)],
        '通知用の住所が 255 字' => ['notice_address', str_repeat('あ', 255)],
        // 64 字の名前と 189 字の domain で、形の正しい 254 字
        'メールが 254 字' => ['email', str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 63).'.com'],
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

    it('断った理由を日本語で項目の下に出す', function (): void {
        $this->from('/ops/legal/create')
            ->post('/ops/legal', opsLegalInput(['trade_name' => "昼\nタス", 'address_mode' => 'HIDDEN', 'invoice_registration_no' => 'X']));

        $this->get('/ops/legal/create')
            ->assertSee('＊屋号に使えない字が入っています')
            ->assertSee('＊住所と電話の出し方を選んでください')
            ->assertSee('＊登録番号は T と 13 桁の数字で入れてください')
            ->assertSee('aria-invalid="true"', false);
    });
});

describe('CSRF', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');

        // テストの間は CSRF の検査が外れるので、外れない形に差し替える
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    });

    it('token の無い送信は 419 で断り、行も監査も作らない', function (): void {
        $this->post('/ops/legal', opsLegalInput())->assertStatus(419);

        expect(Seller::query()->count())->toBe(0)
            ->and(opsLegalAudits())->toBe([]);
    });
});
