<?php

namespace App\Livewire\Channels;

use App\Enums\ChannelReportGrouping;
use App\Support\SharedProductFilters;
use Livewire\Attributes\On;
use Livewire\Component;

class GroupSettingsModal extends Component
{
    public ChannelReportGrouping $initialGrouping;

    public ChannelReportGrouping $grouping;

    public string $initialRoundKopecks = 'Y';

    public string $roundKopecks = 'Y';

    public bool $canEditReportSettings = true;

    public function mount($initialGrouping, bool $canEditReportSettings = true)
    {
        $this->initialGrouping = $initialGrouping;
        $this->grouping = $initialGrouping;
        $this->canEditReportSettings = $canEditReportSettings;

        $round = SharedProductFilters::resolveRoundKopecks(true) ? 'Y' : 'N';
        $this->initialRoundKopecks = $round;
        $this->roundKopecks = $round;
    }

    #[On('channels-group-settings-synced')]
    public function syncFromParent(string $grouping, string $roundKopecks): void
    {
        $resolved = ChannelReportGrouping::from(SharedProductFilters::normalizeGrouping($grouping));
        $round = $roundKopecks === 'N' ? 'N' : 'Y';

        $this->initialGrouping = $resolved;
        $this->grouping = $resolved;
        $this->initialRoundKopecks = $round;
        $this->roundKopecks = $round;
    }

    public function cancel(): void
    {
        $this->grouping = $this->initialGrouping;
        $this->roundKopecks = $this->initialRoundKopecks;
        $this->dispatch('modal-hide', name: 'group-settings-modal');
    }

    public function render()
    {
        return view('livewire.channels.group-settings-modal');
    }
}
