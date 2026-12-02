@php
    $user = auth()->user();
    $hasAgencies = $user->agencies()->exists();
    $currentAgencyId = session('current_agency_id') ?? (auth()->user()->agency_id ?? null);
    $isAgencyExist = !empty(\App\Models\Agency::query()->find(session('current_agency_id')));
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <x-layout.document-head-brand :title="$title ?? null" />

    <x-layout.favicon />

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <x-form.checkbox-styles />
    <x-layout.sidebar-boot />
</head>

<body
    class="bg-body text-primary-text flex font-sans"
    x-data
>
    <script>
        try {
            if (localStorage.getItem('casini.sidebarOpen') === 'false') {
                document.documentElement.classList.add('sidebar-collapsed');
            }
        } catch (e) {}
    </script>
    <livewire:sidebar />

    <div class="app-main flex h-screen w-full flex-col gap-[25px] pe-[20px]">
        <livewire:header />

        <x-menu.navbar :items="collect([
            ['label' => 'Каналы', 'route' => 'channels', 'permissions' => ['read channels', 'full channels']],
            ['label' => 'Статистика', 'route' => 'statistics', 'permissions' => ['read statistics', 'full statistics']],
            ['label' => 'ДРС', 'route' => 'drs', 'permissions' => ['read advertising funds movement', 'edit advertising funds movement', 'full advertising funds movement']],
            ['label' => 'Планирование', 'route' => 'planning', 'permissions' => ['read planning', 'full planning']],
            ['label' => 'Отчеты', 'route' => 'reports', 'permissions' => ['read reports', 'edit reports', 'full reports']],
        ])->map(function (array $item) {
            $item['canAccess'] = collect($item['permissions'])
                ->contains(fn (string $permission) => auth()->user()?->can($permission));

            return $item;
        })->values()->all()" />

        <div class="flex-1 rounded-2xl bg-white p-5">
            {{ $slot }}
        </div>
    </div>

    @livewireScriptConfig
    <x-layout.deploy-commit />
</body>

</html>
