{{-- 日替わりの月表（設計書 §6-2 K-6・D-41・§13-3）。行は日・列は日替わりの枠・中は品名。
     見本の「週 × 品目に印」は写さない（M-8）。その月の品名を 1 つの form で 1 回送る（PUT）。
     締切（前日 12:00）を過ぎた日は字だけで出し、変えさせない（D-51）。枠が無いときはメニューへの口だけを出す。 --}}
@extends('layouts.kitchen')

@php
    [$year, $mon] = array_map('intval', explode('-', $month));
    $monthLabel = $year . '年' . $mon . '月';
    $formError = $errors->first('names') ?: $errors->first('month');
@endphp

@section('title', '日替わり')
@section('heading', '日替わり')
@section('back_url', route('kitchen.menu'))
@section('back_label', 'メニュー')
@section('shopname', $shopName)

@section('content')
    <div class="kakegami">
        <span class="day num">{{ $monthLabel }}</span>
    </div>

    <div class="staterow">
        @if ($prev !== null)
            <x-button variant="text" :href="route('kitchen.daily', ['month' => $prev])"><svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-back" />
                </svg>前の月</x-button>
        @endif
        @if ($next !== null)
            <x-button variant="text" :href="route('kitchen.daily', ['month' => $next])">次の月<svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-chevron" />
                </svg></x-button>
        @endif
        <x-tip label="日替わりのこと">品名の無い日は、その枠を出しません。締切（前日 12:00）を過ぎた日は変えられません。</x-tip>
    </div>

    @if ($slots->isEmpty())
        <p class="lead">日替わりの枠が<br>まだありません</p>
        <x-button :href="route('kitchen.menu')">メニューで日替わりの枠を作る</x-button>
    @else
        <x-action-form :action="route('kitchen.daily.update')" submit="保存する" notice="daily" class="content">
            @method('PUT')
            <input type="hidden" name="month" value="{{ $month }}">
            @if ($formError !== '')
                <p class="error" role="alert">＊{{ $formError }}</p>
            @endif
            <table class="list">
                <caption class="sr">{{ $monthLabel }}の日替わりの品名</caption>
                <thead>
                    <tr>
                        <th scope="col"><span class="sr">日</span></th>
                        @foreach ($slots as $slot)
                            <th scope="col">{{ $slot->name }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($days as $day)
                        <tr>
                            {{-- 字の間に空白を入れない。整形の道具に折らせない --}}
                            {{-- blade-formatter-disable-next-line --}}
                            <th scope="row"><span class="num">{{ $day['day'] }}</span>（{{ $day['weekday'] }}）@if ($day['today'])<span class="meta">今日</span>@endif</th>
                            @foreach ($slots as $slot)
                                @php
                                    $saved = $names[$day['date']][$slot->id] ?? null;
                                    $key = 'names.' . $day['date'] . '.' . $slot->id;
                                    $cellId = 'f-daily-' . $day['date'] . '-' . $slot->id;
                                @endphp
                                <td>
                                    @if ($day['locked'])
                                        @if ($saved !== null)
                                            {{ $saved }}
                                        @else
                                            <span aria-hidden="true">－</span><span class="sr">なし</span>
                                        @endif
                                    @else
                                        @php
                                            $cellError = $errors->first($key);
                                            $value = old($key, $saved);
                                        @endphp
                                        <input class="input" id="{{ $cellId }}" name="names[{{ $day['date'] }}][{{ $slot->id }}]" type="text" value="{{ is_string($value) ? $value : '' }}" autocomplete="off" aria-label="{{ $day['day'] }}日 {{ $slot->name }}の品名" @if ($cellError !== '') aria-invalid="true" aria-describedby="{{ $cellId }}-err" @endif>
                                        @if ($cellError !== '')
                                            <p class="error" id="{{ $cellId }}-err">＊{{ $cellError }}</p>
                                        @endif
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-action-form>
    @endif
@endsection
