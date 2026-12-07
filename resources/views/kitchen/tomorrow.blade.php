{{--
    弁当屋の「明日」（設計書 §13-2・K-10・D-52・見本 g-today.html の「明日の数」）。下のナビの 2 番目。
    次のお弁当の日（今日より後の最初のお弁当の日。締切の後も出す）と、その日の受付終了・締切・支払い済みの数（合計と品目ごと）を読むだけで出す。
    締切の前は「受付中」と「いまの数」、締切の後は「確定」と「合計」（見本の 2 つの形）。
    掲載中でない店は、払い済みの注文がある最初の日を $day['notice'] の字を添えて出し、無ければ $unlisted の字だけを出す。
    お弁当の日が無ければ「次のお弁当の日はまだありません」。「この数で作ります」などの操作は M4 で足す。
    その下に、品目ごとの「いまの数」と 1 日の上限の欄を並べ、まとめて保存する（K-10・D-65・PRG）。品目は消していない物を全部（休みも）、メニューの並び順で。
    上限は受付中の全部の日に効くので、次のお弁当の日が無くても・掲載中でない店でも、品目があれば出す。いまの数は次のお弁当の日があるときだけ。
    欄は空で上限なし・0 で売り切れ。断ったら欄の下に文を出し、打った値を戻し、最初の誤りの欄に autofocus を付ける。
--}}
@extends('layouts.kitchen')

@section('title', '明日')
@section('heading', '明日')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    @if ($unlisted !== null)
        <p class="lead" data-unlisted>{{ $unlisted }}</p>
    @elseif ($day === null)
        <p class="lead" data-next-none>次のお弁当の日はまだありません</p>
    @else
        @if ($day['notice'] !== null)
            <div class="notice notice--quiet" data-paid-notice>
                <span class="grow">{{ $day['notice'] }}</span>
            </div>
        @endif
        <section aria-label="次のお弁当の日" data-next>
            <div class="kakegami"><span class="day">{{ $day['label'] }}</span>
                @if ($day['when'] !== null)
                    <span class="when">{{ $day['when'] }}</span>
                @endif
            </div>
            <div class="staterow">
                <span @class([
                    'state',
                    'state--fixed' => $day['confirmed'],
                    'state--open' => !$day['confirmed'],
                ]) data-next-state>{{ $day['confirmed'] ? '確定' : '受付中' }}</span>
            </div>
            <ul class="list">
                <li><span class="grow">受付終了</span><span class="num" data-next-ordering-ends>{{ $day['orderingEnds'] }}</span></li>
                <li><span class="grow">締切</span><span class="num" data-next-cutoff>{{ $day['cutoff'] }}</span></li>
            </ul>
        </section>

        <section aria-labelledby="next-paid">
            <h2 class="section-label" id="next-paid">{{ $day['confirmed'] ? '合計' : 'いまの数' }}</h2>
            <div class="hero-num" data-next-total><b>{{ $day['total'] }}</b><span>食</span></div>
            @if ($day['lines'] !== [])
                <ul class="list" data-next-lines>
                    @foreach ($day['lines'] as $line)
                        <li><span class="grow"><span class="name">{{ $line['name'] }}</span></span><span class="count">{{ $line['quantity'] }}<span class="unit">食</span></span></li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    @if ($limits !== [])
        {{-- 断ったら最初の誤りの欄に autofocus を付けて目を運ぶ（JS なし）。行の無い id（別のタブで消した品目など）の誤りは、品名を出さずに form の下に出す --}}
        {{-- blade-formatter-disable --}}
        @php
            $rowKeys = array_map(fn (array $row): string => 'limits.' . $row['id'], $limits);
            $firstInvalid = collect($rowKeys)->first(fn (string $key): bool => $errors->has($key));
            $strayError = collect($errors->keys())->contains(fn (string $key): bool => str_starts_with($key, 'limits.') && !in_array($key, $rowKeys, true));
            $limitsError = $errors->first('limits') ?: ($strayError ? '上限を入れ直してください' : '');
        @endphp
        {{-- blade-formatter-enable --}}
        <x-action-form :action="route('kitchen.tomorrow.limits')" submit="保存する" notice="limits" class="k-limits" aria-labelledby="limits-label" data-limits>
            <div class="k-limits__head">
                <h2 class="section-label" id="limits-label">1 日の上限</h2>
                <x-tip label="上限のこと">空にすると上限なし。0 で売り切れ。受付中の全部の日に効きます</x-tip>
            </div>
            <ul class="list">
                @foreach ($limits as $row)
                    @php($key = 'limits.' . $row['id'])
                    @php($typed = old($key, $row['limit']))
                    @php($rowError = $errors->first($key))
                    <li class="k-limit" data-limit-row="{{ $row['id'] }}">
                        <span class="grow">
                            <label class="name" for="f-limits-{{ $row['id'] }}">{{ $row['name'] }}<span class="sr">の上限</span></label>
                            @if ($row['resting'])
                                <span class="menu-tag">休み中</span>
                            @endif
                            @if ($row['count'] !== null)
                                <span class="meta" data-limit-count>いまの数 <span class="num">{{ $row['count'] }}</span>食</span>
                            @endif
                        </span>
                        <input class="input k-limit__in" id="f-limits-{{ $row['id'] }}" name="limits[{{ $row['id'] }}]" type="text" inputmode="numeric" autocomplete="off" @if (is_scalar($typed)) value="{{ $typed }}" @endif @if ($rowError !== '') aria-invalid="true" aria-describedby="f-limits-{{ $row['id'] }}-err" @endif @if ($key === $firstInvalid) autofocus @endif>
                        @if ($rowError !== '')
                            <p class="error" id="f-limits-{{ $row['id'] }}-err">＊{{ $rowError }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($limitsError !== '')
                <p class="error" role="alert">＊{{ $limitsError }}</p>
            @endif
        </x-action-form>
    @endif
@endsection
