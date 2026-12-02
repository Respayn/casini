@php
    $releaseCommitPath = base_path('deploy-commit.txt');
    $storageCommitPath = storage_path('app/deploy-commit.txt');
    $deployCommitPath = is_readable($releaseCommitPath) ? $releaseCommitPath : $storageCommitPath;
    $deployCommit = is_readable($deployCommitPath)
        ? trim((string) file_get_contents($deployCommitPath))
        : '';
    $deployCommitShort = $deployCommit !== ''
        ? substr($deployCommit, 0, 7)
        : '';
@endphp

@if ($deployCommitShort !== '')
    <div
        class="pointer-events-none fixed bottom-3 right-3 z-50 select-none text-[11px] leading-none text-gray-400"
        title="{{ $deployCommit }}"
        aria-hidden="true"
    >
        {{ $deployCommitShort }}
    </div>
@endif
