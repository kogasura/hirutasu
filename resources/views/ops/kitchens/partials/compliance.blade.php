{{--
    店の詳細の、取り決め・営業許可・保険の今の値と写真の枠（設計書 §6-1 O-21・Q-25）。
    直すのは GET /ops/kitchens/{kitchen}/compliance の画面。日付は JST の日付（DATE の列）をそのまま出す。
--}}
@php
    $complianceRows = [
        '取り決めの版' => $kitchen->agreement_version,
        '取り決めを結んだ日' => $kitchen->agreement_signed_at?->format('Y-m-d'),
        '営業許可の番号' => $kitchen->permit_no,
        '営業許可の期限' => $kitchen->permit_expires_on?->format('Y-m-d'),
        '保険を確かめた日' => $kitchen->insurance_confirmed_at?->format('Y-m-d'),
    ];
@endphp
<section aria-labelledby="kitchen-compliance">
    <h2 class="section-label" id="kitchen-compliance">記録と写真の枠</h2>
    <ul class="list">
        @foreach ($complianceRows as $label => $value)
            <li><span class="grow"><span class="name">{{ $label }}</span><span class="meta num">{{ $value ?? 'なし' }}</span></span></li>
        @endforeach
        <li><span class="grow"><span class="name">写真の枠</span><span class="meta"><span class="num">{{ $kitchen->image_quota }}</span> 枚</span></span></li>
    </ul>
    <x-button :href="route('ops.kitchens.compliance.edit', $kitchen)" variant="outline">記録と写真の枠を直す</x-button>
</section>
