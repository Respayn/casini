@props([
    'canEdit' => false,
    'showAddClient' => true,
    'clientLabel' => 'Добавить клиента',
    'projectLabel' => 'Добавить клиенто-проект',
    'projectVariant' => 'primary',
])

@php
    $canEdit = (bool) $canEdit;
@endphp

<div {{ $attributes->class(['flex items-center gap-2.5']) }}>
    @if ($showAddClient)
        <x-permissions.field-guard :enabled="$canEdit" :fill="false">
            @if ($canEdit)
                <x-button.button
                    href="{{ route('system-settings.clients-and-projects', ['createClient' => 1]) }}"
                    icon="icons.plus"
                    :label="$clientLabel"
                />
            @else
                <x-button.button
                    icon="icons.plus"
                    :label="$clientLabel"
                    disabled
                />
            @endif
        </x-permissions.field-guard>
    @endif

    <x-permissions.field-guard :enabled="$canEdit" :fill="false">
        @if ($canEdit)
            <x-button.button
                href="{{ route('system-settings.clients-and-projects.projects.manage') }}"
                icon="icons.plus"
                :label="$projectLabel"
                :variant="$projectVariant"
            />
        @else
            <x-button.button
                icon="icons.plus"
                :label="$projectLabel"
                :variant="$projectVariant"
                disabled
            />
        @endif
    </x-permissions.field-guard>
</div>
