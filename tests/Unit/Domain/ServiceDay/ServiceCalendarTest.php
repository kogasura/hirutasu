<?php

declare(strict_types=1);

use App\Domain\ServiceDay\AcceptingServiceDay;
use App\Domain\ServiceDay\CreatedServiceDay;
use App\Domain\ServiceDay\ServiceCalendar;

// 受付中のお弁当の日の計算を、値だけで確かめる。アプリも DB も起こさない。
// 2026-11-30 は月曜。締切は前の日の 12:00（JST）＝ UTC の 03:00、受付終了はその 15 分前（UTC の 02:45）。

/** JST の時刻を作る。 */
function serviceCalendarJst(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('Asia/Tokyo'));
}

/** UTC の時刻を作る。 */
function serviceCalendarUtc(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

/**
 * 受付中の日を計算し、日付だけを返す。既定は月〜金（31）・日ごとの例外なし・作り済みの日なし。
 *
 * @param  array<string, bool>  $exceptions  日付 => 営業するか（false＝臨時休業・true＝臨時営業）
 * @param  list<CreatedServiceDay>  $createdDays
 * @return list<string>
 */
function serviceCalendarDates(string $nowJst, int $bits = 31, array $exceptions = [], array $createdDays = []): array
{
    return array_map(
        static fn (AcceptingServiceDay $day): string => $day->serviceDate,
        ServiceCalendar::acceptingDays(serviceCalendarJst($nowJst), $bits, $exceptions, $createdDays),
    );
}

/**
 * 臨時休業の日の一覧を、日ごとの例外の形にする。
 *
 * @param  list<string>  $dates
 * @return array<string, bool>
 */
function serviceCalendarClosed(array $dates): array
{
    return array_fill_keys($dates, false);
}

/** JST の日付から $offset 日後の日付。 */
function serviceCalendarAddDays(string $date, int $offset): string
{
    return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify("+{$offset} days")->format('Y-m-d');
}

it('月曜の朝は、今日を除いて土日を挟んだ近い順の 5 件を出す', function (): void {
    expect(serviceCalendarDates('2026-11-30 10:00:00'))
        ->toBe(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07']);
});

it('それぞれの日に締切・受付終了（15 分前）・取消の期限（締切まで）を UTC で付ける', function (): void {
    $days = ServiceCalendar::acceptingDays(serviceCalendarJst('2026-11-30 10:00:00'), 31, [], []);
    $first = $days[0];
    $monday = $days[4];

    expect($first->serviceDate)->toBe('2026-12-01')
        ->and($first->cutoffAt->format('Y-m-d H:i:s.u e'))->toBe('2026-11-30 03:00:00.000000 UTC')
        ->and($first->orderingEndsAt->format('Y-m-d H:i:s.u e'))->toBe('2026-11-30 02:45:00.000000 UTC')
        ->and($first->cancelableUntil->format('Y-m-d H:i:s.u e'))->toBe('2026-11-30 03:00:00.000000 UTC')
        ->and($monday->serviceDate)->toBe('2026-12-07')
        ->and($monday->cutoffAt->format('Y-m-d H:i:s e'))->toBe('2026-12-06 03:00:00 UTC');
});

it('金曜は土日を飛ばし、月曜の日は日曜の 12:00 まで受け付ける', function (): void {
    expect(serviceCalendarDates('2026-12-04 12:00:00'))
        ->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'])
        ->and(serviceCalendarDates('2026-12-06 11:44:59'))->toContain('2026-12-07')
        ->and(serviceCalendarDates('2026-12-06 11:45:00'))->not->toContain('2026-12-07');
});

it('受付終了の前は明日を出し、受付終了ちょうどと締切ちょうどは締め側にする（:dataset）', function (string $now, bool $tomorrowShown): void {
    $dates = serviceCalendarDates($now);

    expect(in_array('2026-12-01', $dates, true))->toBe($tomorrowShown)
        ->and($dates)->toHaveCount(5);
})->with([
    '受付終了の 1 マイクロ秒前' => ['2026-11-30 11:44:59.999999', true],
    '受付終了ちょうど' => ['2026-11-30 11:45:00.000000', false],
    '受付終了と締切の間' => ['2026-11-30 11:59:59.999999', false],
    '締切ちょうど' => ['2026-11-30 12:00:00.000000', false],
]);

it('UTC の時刻を渡しても JST の今日から数える', function (): void {
    // UTC の 2026-11-30 15:30 は JST の 2026-12-01 00:30。12-01 は今日なので出さない。
    // 11-30 は UTC では今日だが JST では昨日なので、締切が先の行があっても出さない。
    $created = [new CreatedServiceDay('2026-11-30', serviceCalendarUtc('2026-12-31 03:00:00'), 'OPEN', true)];
    $days = ServiceCalendar::acceptingDays(serviceCalendarUtc('2026-11-30 15:30:00'), 31, [], $created);

    expect($days[0]->serviceDate)->toBe('2026-12-02');
});

it('今日より前の日は、作り済みの行の締切がまだ先で注文があっても出さない（毎日営業する店も 5 件で止まる）', function (): void {
    $created = [
        new CreatedServiceDay('2026-11-29', serviceCalendarUtc('2026-12-31 03:00:00'), 'OPEN', true),
        new CreatedServiceDay('2026-11-27', serviceCalendarUtc('2026-12-31 03:00:00'), 'OPEN', true),
    ];

    expect(serviceCalendarDates('2026-11-30 10:00:00', 127, [], $created))
        ->toBe(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05']);
});

it('臨時休業の日を除く。祝日は休業日に登録しない限り除かない', function (): void {
    expect(serviceCalendarDates('2026-11-30 10:00:00', 31, serviceCalendarClosed(['2026-12-02', '2026-12-04'])))
        ->toBe(['2026-12-01', '2026-12-03', '2026-12-07', '2026-12-08', '2026-12-09'])
        // 2027-01-11 は成人の日（月曜）
        ->and(serviceCalendarDates('2027-01-08 10:00:00'))
        ->toBe(['2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14', '2027-01-15']);
});

it('営業する曜日だけを出す（水曜だけの店）', function (): void {
    expect(serviceCalendarDates('2026-11-30 10:00:00', 4))
        ->toBe(['2026-12-02', '2026-12-09', '2026-12-16', '2026-12-23', '2026-12-30']);
});

it('営業する曜日が 0 の店は空を返す', function (): void {
    expect(serviceCalendarDates('2026-11-30 10:00:00', 0))->toBe([]);
});

it('臨時営業の日は、営業しない曜日でも出す（D-63）', function (): void {
    // 12-05 は土曜・12-06 は日曜。月〜金（31）の店が 12-05 だけ営業する
    expect(serviceCalendarDates('2026-11-30 10:00:00', 31, ['2026-12-05' => true]))
        ->toBe(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'])
        // 営業する曜日が 0 の店も、臨時営業の日だけは出す
        ->and(serviceCalendarDates('2026-11-30 10:00:00', 0, ['2026-12-03' => true, '2026-12-09' => true]))->toBe(['2026-12-03', '2026-12-09']);
});

it('毎週の決まりと同じ向きの例外の行（決まりを後から変えて残った行）は、結果を変えない', function (): void {
    // 12-01 は火曜（営業する曜日）に「営業」の行、12-05 は土曜（営業しない曜日）に「休み」の行
    expect(serviceCalendarDates('2026-11-30 10:00:00', 31, ['2026-12-01' => true, '2026-12-05' => false]))
        ->toBe(serviceCalendarDates('2026-11-30 10:00:00'));
});

it('臨時営業の日でも、受付終了を過ぎた日と status が OPEN でない行の日は出さない', function (): void {
    // 12-05（土）を臨時営業にしたが、行は CLOSED。12-06（日）は臨時営業で、計算の締切（12-05 12:00）を過ぎている
    $created = [new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'CLOSED', true)];

    expect(serviceCalendarDates('2026-12-05 12:00:00', 0, ['2026-12-05' => true, '2026-12-06' => true, '2026-12-07' => true], $created))
        ->toBe(['2026-12-07']);
});

it('探すのは今日から 60 日（今日＋59 日）まで', function (): void {
    $today = '2026-11-30';

    // 明日〜今日＋58 日を休みにすると、今日＋59 日だけが残る。
    $closedTo58 = array_map(static fn (int $i): string => serviceCalendarAddDays($today, $i), range(1, 58));
    // 今日＋59 日も休みにすると、今日＋60 日は探さないので空。
    $closedTo59 = [...$closedTo58, serviceCalendarAddDays($today, 59)];

    expect(serviceCalendarDates('2026-11-30 10:00:00', 127, serviceCalendarClosed($closedTo58)))->toBe([serviceCalendarAddDays($today, 59)])
        ->and(serviceCalendarDates('2026-11-30 10:00:00', 127, serviceCalendarClosed($closedTo59)))->toBe([]);
});

it('作り済みの日は行の締切を使う（計算の締切より前でも後でも）', function (): void {
    $created = [
        // 計算では 11-30 12:00 まで受けるが、行は 11-30 09:00（JST）に締める → 受付終了 08:45 を過ぎている
        new CreatedServiceDay('2026-12-01', serviceCalendarJst('2026-11-30 09:00:00'), 'OPEN', false),
        // 計算では 12-01 12:00 だが、行は 12-02 08:00（JST）に締める
        new CreatedServiceDay('2026-12-02', serviceCalendarJst('2026-12-02 08:00:00'), 'OPEN', false),
    ];

    $days = ServiceCalendar::acceptingDays(serviceCalendarJst('2026-12-01 11:50:00'), 31, [], $created);

    expect(array_map(static fn (AcceptingServiceDay $day): string => $day->serviceDate, $days))
        ->toBe(['2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07', '2026-12-08'])
        ->and($days[0]->cutoffAt->format('Y-m-d H:i:s e'))->toBe('2026-12-01 23:00:00 UTC')
        ->and($days[0]->orderingEndsAt->format('Y-m-d H:i:s e'))->toBe('2026-12-01 22:45:00 UTC')
        ->and($days[0]->cancelableUntil->format('Y-m-d H:i:s e'))->toBe('2026-12-01 23:00:00 UTC')
        ->and(serviceCalendarDates('2026-11-30 08:44:59', 31, [], $created))->toContain('2026-12-01')
        ->and(serviceCalendarDates('2026-11-30 08:45:00', 31, [], $created))->not->toContain('2026-12-01');
});

it('作り済みの日は status が :dataset なら、注文があっても出さない', function (string $status): void {
    $created = [new CreatedServiceDay('2026-12-01', serviceCalendarUtc('2026-11-30 03:00:00'), $status, true)];

    expect(serviceCalendarDates('2026-11-30 10:00:00', 31, [], $created))
        ->toBe(['2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07', '2026-12-08']);
})->with([
    'CLOSED' => ['CLOSED'],
    'DISPATCHED' => ['DISPATCHED'],
    '小文字の open' => ['open'],
]);

it('PAID か PENDING の注文がある日は営業しない曜日でも出し（注文のある日を続ける）、休業日なら出さない', function (): void {
    $created = [
        new CreatedServiceDay('2026-12-01', serviceCalendarUtc('2026-11-30 03:00:00'), 'OPEN', true),
        // 12-05 は土曜（営業しない曜日）
        new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'OPEN', true),
        // 12-06 は日曜（営業しない曜日）。PAID か PENDING の注文が無いので出さない
        new CreatedServiceDay('2026-12-06', serviceCalendarUtc('2026-12-05 03:00:00'), 'OPEN', false),
    ];

    expect(serviceCalendarDates('2026-11-30 10:00:00', 31, ['2026-12-01' => false], $created))
        ->toBe(['2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-07']);
});

it('営業しない曜日で PAID か PENDING の注文がある日も、休業日なら出さない', function (): void {
    // 12-05 は土曜（営業しない曜日）。注文はあるが休業日に登録した
    $created = [new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'OPEN', true)];

    expect(serviceCalendarDates('2026-11-30 10:00:00', 31, ['2026-12-05' => false], $created))
        ->toBe(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07']);
});

it('営業する曜日を全部外しても、PAID か PENDING の注文がある OPEN の日だけは出す', function (): void {
    $created = [
        new CreatedServiceDay('2026-12-02', serviceCalendarUtc('2026-12-01 03:00:00'), 'OPEN', true),
        new CreatedServiceDay('2026-12-03', serviceCalendarUtc('2026-12-02 03:00:00'), 'CLOSED', true),
        new CreatedServiceDay('2026-12-04', serviceCalendarUtc('2026-12-03 03:00:00'), 'OPEN', false),
    ];

    expect(serviceCalendarDates('2026-11-30 10:00:00', 0, [], $created))->toBe(['2026-12-02']);
});

it('営業する曜日のビットが 0〜127 の外なら断る', function (): void {
    ServiceCalendar::acceptingDays(serviceCalendarJst('2026-11-30 10:00:00'), 128, [], []);
})->throws(InvalidArgumentException::class);

it('作り済みの日の日付が :dataset なら断る', function (string $serviceDate): void {
    new CreatedServiceDay($serviceDate, serviceCalendarUtc('2026-11-30 03:00:00'), 'CLOSED', false);
})->throws(InvalidArgumentException::class)->with([
    '時刻つき' => ['2026-12-01 00:00:00'],
    '無い日' => ['2026-02-30'],
    '空' => [''],
]);

it('日ごとの例外の日付が :dataset なら断る（黙って受付中にしない）', function (string $closedDate): void {
    ServiceCalendar::acceptingDays(serviceCalendarJst('2026-11-30 10:00:00'), 31, ['2026-12-03' => false, $closedDate => true], []);
})->throws(InvalidArgumentException::class)->with([
    '時刻つき' => ['2026-12-02 00:00:00'],
    '無い日' => ['2026-02-30'],
    '空' => [''],
]);

describe('その日がお弁当の日か（isServiceDate・弁当屋の「今日」・D-52）', function (): void {
    it('営業する曜日なら :dataset でもお弁当の日（受付中かは見ない）', function (?CreatedServiceDay $row): void {
        // 2026-12-03 は木曜。月〜金（31）
        expect(ServiceCalendar::isServiceDate('2026-12-03', 31, null, $row))->toBeTrue();
    })->with([
        '行が無い' => [null],
        '締切を過ぎて CLOSED の行' => [new CreatedServiceDay('2026-12-03', serviceCalendarUtc('2026-12-02 03:00:00'), 'CLOSED', false)],
        'DISPATCHED の行' => [new CreatedServiceDay('2026-12-03', serviceCalendarUtc('2026-12-02 03:00:00'), 'DISPATCHED', true)],
    ]);

    it('営業しない曜日は、行が無いか注文が残っていなければお弁当の日でない', function (): void {
        $noLiveOrders = new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'CLOSED', false);

        // 2026-12-05 は土曜
        expect(ServiceCalendar::isServiceDate('2026-12-05', 31, null, null))->toBeFalse()
            ->and(ServiceCalendar::isServiceDate('2026-12-05', 31, null, $noLiveOrders))->toBeFalse();
    });

    it('営業しない曜日でも、PAID か PENDING の注文がある日はお弁当の日（D-45）', function (): void {
        $row = new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'CLOSED', true);

        expect(ServiceCalendar::isServiceDate('2026-12-05', 0, null, $row))->toBeTrue();
    });

    it('臨時休業の日は、営業する曜日でも注文があってもお弁当の日でない', function (): void {
        $row = new CreatedServiceDay('2026-12-03', serviceCalendarUtc('2026-12-02 03:00:00'), 'OPEN', true);

        expect(ServiceCalendar::isServiceDate('2026-12-03', 31, false, null))->toBeFalse()
            ->and(ServiceCalendar::isServiceDate('2026-12-03', 31, false, $row))->toBeFalse();
    });

    it('臨時営業の日は、営業しない曜日でも注文が無くてもお弁当の日', function (): void {
        // 2026-12-05 は土曜
        expect(ServiceCalendar::isServiceDate('2026-12-05', 31, true, null))->toBeTrue();
    });

    it('acceptingDays と同じ決まりで日を選ぶ（受付中の日は全部お弁当の日）', function (): void {
        $created = [new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'OPEN', true)];
        $exceptions = ['2026-12-02' => false, '2026-12-06' => true];

        $days = ServiceCalendar::acceptingDays(serviceCalendarJst('2026-11-30 10:00:00'), 31, $exceptions, $created);

        // 日が無いと何も確かめずに通るので、先に数を見る
        expect($days)->toHaveCount(5);

        foreach ($days as $day) {
            $row = $day->serviceDate === '2026-12-05' ? $created[0] : null;
            expect(ServiceCalendar::isServiceDate($day->serviceDate, 31, $exceptions[$day->serviceDate] ?? null, $row))->toBeTrue();
        }
    });

    it(':dataset なら断る', function (string $date, ?CreatedServiceDay $row): void {
        ServiceCalendar::isServiceDate($date, 31, null, $row);
    })->throws(InvalidArgumentException::class)->with([
        '時刻つきの日付' => ['2026-12-03 00:00:00', null],
        '無い日' => ['2026-02-30', null],
        '作り済みの日が別の日' => ['2026-12-03', new CreatedServiceDay('2026-12-04', serviceCalendarUtc('2026-12-03 03:00:00'), 'OPEN', true)],
    ]);

    it('営業する曜日のビットが 0〜127 の外なら断る', function (): void {
        ServiceCalendar::isServiceDate('2026-12-03', 128, null, null);
    })->throws(InvalidArgumentException::class);
});

describe('今日より後の最初のお弁当の日（nextServiceDate・弁当屋の「明日」・D-52）', function (): void {
    it('今日は選ばず、明日から探す（締切や行の status は見ない）', function (): void {
        // 2026-12-03 は木曜。月〜金（31）。12/4 の締切を過ぎて CLOSED の行でも選ぶ
        $row = new CreatedServiceDay('2026-12-04', serviceCalendarUtc('2026-12-03 03:00:00'), 'CLOSED', false);

        expect(ServiceCalendar::nextServiceDate('2026-12-03', 31, [], []))->toBe('2026-12-04')
            ->and(ServiceCalendar::nextServiceDate('2026-12-03', 31, [], [$row]))->toBe('2026-12-04');
    });

    it('臨時休業の日と営業しない曜日をはさんで次の日を選ぶ。臨時営業の日は営業しない曜日でも選ぶ', function (): void {
        // 12/4（金）は臨時休業、12/5・12/6 は土日
        expect(ServiceCalendar::nextServiceDate('2026-12-03', 31, ['2026-12-04' => false], []))->toBe('2026-12-07')
            ->and(ServiceCalendar::nextServiceDate('2026-12-03', 31, ['2026-12-04' => false, '2026-12-06' => true], []))->toBe('2026-12-06');
    });

    it('営業しない曜日でも PAID か PENDING の注文がある日を選ぶ（D-45）。休業日なら選ばない', function (): void {
        $row = new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'OPEN', true);

        expect(ServiceCalendar::nextServiceDate('2026-12-04', 31, [], [$row]))->toBe('2026-12-05')
            ->and(ServiceCalendar::nextServiceDate('2026-12-04', 31, ['2026-12-05' => false], [$row]))->toBe('2026-12-07');
    });

    it('探す範囲にお弁当の日が無ければ null', function (): void {
        expect(ServiceCalendar::nextServiceDate('2026-12-03', 0, [], []))->toBeNull();
    });

    it('日ごとの例外の日付が時刻つきなら断る', function (): void {
        ServiceCalendar::nextServiceDate('2026-12-03', 31, ['2026-12-04 00:00:00' => true], []);
    })->throws(InvalidArgumentException::class);

    it('候補の日を渡すと、その中の日だけから選ぶ（営業しない曜日でも注文のある日は選び、休業日は選ばない）', function (): void {
        // 2026-12-03 は木曜。月〜金（31）。12/5（土）は PAID の注文がある
        $row = new CreatedServiceDay('2026-12-05', serviceCalendarUtc('2026-12-04 03:00:00'), 'OPEN', true);

        expect(ServiceCalendar::nextServiceDate('2026-12-03', 31, [], [$row], ['2026-12-05']))->toBe('2026-12-05')
            ->and(ServiceCalendar::nextServiceDate('2026-12-03', 31, [], [], ['2026-12-08']))->toBe('2026-12-08')
            ->and(ServiceCalendar::nextServiceDate('2026-12-03', 31, ['2026-12-08' => false], [], ['2026-12-08', '2026-12-09']))->toBe('2026-12-09')
            // 今日は候補でも選ばない
            ->and(ServiceCalendar::nextServiceDate('2026-12-03', 31, [], [], ['2026-12-03']))->toBeNull()
            ->and(ServiceCalendar::nextServiceDate('2026-12-03', 31, [], [], []))->toBeNull();
    });

    it('候補の日の日付が時刻つきなら断る', function (): void {
        ServiceCalendar::nextServiceDate('2026-12-03', 31, [], [], ['2026-12-04 00:00:00']);
    })->throws(InvalidArgumentException::class);
});
