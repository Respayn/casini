@props([
    'count' => 0,
])

@php
    $count = max(0, (int) $count);
    $display = $count > 99 ? '99+' : (string) $count;
@endphp

<span {{ $attributes->class(['relative inline-flex overflow-visible']) }}>
    <button
        type="button"
        class="inline-flex h-8 w-8 cursor-pointer items-center justify-center rounded-md text-secondary-text transition hover:text-primary disabled:cursor-not-allowed"
        title="Настроить отчет"
        aria-label="Настроить отчет{{ $count > 0 ? ', отличаются от умолчания: '.$display : '' }}"
    >
        <x-icons.settings />
    </button>
    @if ($count > 0)
        <span class="report-settings-count-badge" aria-hidden="true">{{ $display }}</span>
    @endif
</span>

@once
    <style>
        .report-settings-count-badge {
            position: absolute;
            top: -6px;
            right: -10px;
            z-index: 1;

            display: inline-flex;
            align-items: center;
            justify-content: center;

            min-width: 18px;
            padding: 2px 5px;

            background: #ff5959;
            color: #fff;
            border-radius: 9999px;

            font-size: 11px;
            font-weight: 400;
            line-height: 1;

            box-shadow: 0 0 0 2px #fff;
        }
    </style>
@endonce
