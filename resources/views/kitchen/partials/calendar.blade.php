{{--
    営業日のカレンダー（設計書 §6-2 K-9・§13-2・D-63）。お店の画面のいちばん上に置く。「営業日」のカード（.k-card）で、下に「毎週の休み ›」の行。
    7 列（月〜日）の月の表。営業は緑の地に白の数字、休みは白の地に数字と「休」。毎週の決まりと違う日（臨時営業・臨時休業）には • を付ける。
    今日はマスの内側の太い枠（aria-current="date"）。今日から先のマスはその日の画面へのリンクで、名前は「12月23日（水） 営業」の形。
    過ぎた日は押せない。字は灰にせず、枠も地も無い形で分ける。
    月の見出しは真ん中。前の月か次の月が無い側には空きを置く。表の下にその月の祝日と、印のある月だけ印の説明。祝日をまとめて休みにする口は、この先の祝日のうち、まだ休みでなく臨時営業でもない日がある月だけに出す。
    口が無い月（入れ終えた・古いタブから送った）は、まとめて休みにした知らせを表の下に出す。祝日の表に無い年の月は、祝日がまだ入っていないことを ⓘ で出す。
    使う値: $month・$monthHeading・$weeks・$today・$holidays・$holidaysKnown・$canAddHolidays・$marked・$prevMonth・$nextMonth（ShopController::show）。
--}}
<section class="k-card k-cal" aria-labelledby="k-cal-label">
    <h2 class="k-card__title" id="k-cal-label">営業日</h2>
    <div class="k-cal__nav">
        @if ($prevMonth !== null)
            <x-button variant="text" :href="route('kitchen.shop', ['month' => $prevMonth])">‹ 前の月</x-button>
        @else
            <span></span>
        @endif
        <h3 class="k-cal__month" id="k-cal-month">{{ $monthHeading }}</h3>
        @if ($nextMonth !== null)
            <x-button variant="text" :href="route('kitchen.shop', ['month' => $nextMonth])">次の月 ›</x-button>
        @else
            <span></span>
        @endif
    </div>

    <table class="k-cal__table" aria-labelledby="k-cal-month">
        <thead>
            <tr>
                @foreach (['月', '火', '水', '木', '金', '土', '日'] as $weekday)
                    <th scope="col">{{ $weekday }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($weeks as $week)
                <tr>
                    @foreach ($week as $day)
                        <td>
                            @if ($day !== null)
                                {{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
                                {{-- blade-formatter-disable --}}
                                @php
                                    $cellClass = ['k-cal__day', $day['open'] ? 'is-open' : 'is-closed', 'is-today' => $day['date'] === $today];
                                    $name = $day['label'] . ' ' . ($day['open'] ? '営業' : '休み') . ($day['exception'] ? ' 毎週の決まりと違う日' : '');
                                @endphp
                                {{-- blade-formatter-enable --}}
                                @if ($day['past'])
                                    <span @class([...$cellClass, 'is-past']) data-date="{{ $day['date'] }}">
                                        <span class="k-cal__num">{{ (int) substr($day['date'], 8) }}</span>
                                        @unless ($day['open'])
                                            <span class="k-cal__off">休</span>
                                        @endunless
                                    </span>
                                @else
                                    <a @class($cellClass) href="{{ route('kitchen.shop.day', ['date' => $day['date']]) }}" aria-label="{{ $name }}" data-date="{{ $day['date'] }}" @if ($day['date'] === $today) aria-current="date" @endif>
                                        <span class="k-cal__num">{{ (int) substr($day['date'], 8) }}</span>
                                        @unless ($day['open'])
                                            <span class="k-cal__off">休</span>
                                        @endunless
                                        @if ($day['exception'])
                                            <span class="k-cal__mark">•</span>
                                        @endif
                                    </a>
                                @endif
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($holidays !== [])
        <ul class="k-cal__holidays">
            @foreach ($holidays as $holiday)
                <li>{{ $holiday['label'] }} {{ $holiday['name'] }}</li>
            @endforeach
        </ul>
    @endif
    @unless ($holidaysKnown)
        <x-tip label="祝日のこと">この年の祝日はまだ入っていません</x-tip>
    @endunless
    @if ($marked)
        <p class="k-cal__legend"><span class="k-cal__mark" aria-hidden="true">•</span> 毎週の決まりと違う日</p>
    @endif

    @if ($canAddHolidays)
        <x-action-form :action="route('kitchen.shop.holidays')" submit="この月の祝日を休業日にする" variant="outline" notice="holidays">
            <input type="hidden" name="month" value="{{ $month }}">
        </x-action-form>
    @else
        {{-- 口が無い月（入れ終えた・古いタブから送った）でも、まとめて休みにした知らせはここに出す --}}
        @include('kitchen.partials.flash-notice', ['for' => 'holidays'])
    @endif

    <a class="k-card__row" href="{{ route('kitchen.shop.weekdays') }}"><span class="grow">毎週の休み</span><svg class="ico ico--sm" aria-hidden="true">
            <use href="#i-chevron" />
        </svg></a>
</section>
