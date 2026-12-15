{{--
    お弁当の日の進み具合（設計書 K-11・DayProgress）。注文のある日の、締切の後だけ出す（$progress が null なら出さない）。
    「承知しました」→「作成完了」→「配達完了」の 3 段を上に並べ、済んだ段に印を付ける。下に、進めるボタンを 1 つだけと、最後の段の取り消しを出す。
    「承知しました」は今日と明日の画面、「作り終えました」は今日の画面だけ。「届けました」は配達先ごとの面（day-sites）に出す。
    「取り消す」は最後に押した段だけ・2 回押し。作り終えた後は、届けた現場が無いときだけ。
    渡す物: $progress・$sites・$date・$isToday
--}}
@if ($progress !== null)
    @php
        $deliveredCount = count(array_filter($sites, static fn(array $site): bool => in_array($site['siteId'], $progress['delivered'], true)));
        $allDelivered = $deliveredCount === count($sites);
        $steps = [['承知しました', $progress['accepted']], ['作成完了', $progress['cooked']], ['配達完了 ' . $deliveredCount . '/' . count($sites), $allDelivered]];
    @endphp
    <section class="k-block" aria-labelledby="progress-label" data-progress>
        <h2 class="section-label k-block__title" id="progress-label">進み具合</h2>
        <div class="k-panel k-progress">
            <ol class="k-progress__steps">
                @foreach ($steps as [$label, $done])
                    <li @class(['state', 'state--done' => $done, 'state--open' => !$done])>{{ $label }}<span class="sr">{{ $done ? '（済み）' : '（まだ）' }}</span></li>
                @endforeach
            </ol>
            @include('kitchen.partials.flash-notice', ['for' => 'progress'])
            @if (!$progress['accepted'])
                <x-action-form :action="route('kitchen.day.accept', ['date' => $date])" submit="承知しました" data-accept />
            @elseif (!$progress['cooked'])
                @if ($isToday)
                    <x-action-form :action="route('kitchen.day.cook', ['date' => $date])" submit="作り終えました" data-cook />
                @endif
                <x-confirm-twice :action="route('kitchen.day.accept', ['date' => $date])" label="「承知しました」を取り消す" confirm="もう一度押すと取り消します" variant="text"><input type="hidden" name="undo" value="1"></x-confirm-twice>
            @elseif ($isToday && $progress['delivered'] === [])
                <x-confirm-twice :action="route('kitchen.day.cook', ['date' => $date])" label="「作り終えました」を取り消す" confirm="もう一度押すと取り消します" variant="text"><input type="hidden" name="undo" value="1"></x-confirm-twice>
            @endif
        </div>
    </section>
@else
    @include('kitchen.partials.flash-notice', ['for' => 'progress'])
@endif
