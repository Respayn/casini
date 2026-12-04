<x-report.refresh-navigation-guard>
    <x-layout.sidebar-filter-hint />

    {{-- Шапка компонента --}}
    <div class="mb-7 flex items-center justify-between gap-3">
        <div class="flex items-center gap-2">
            <h1>Статистика</h1>
            <x-overlay.modal-trigger name="report-settings-modal" wire:click="saveSettingsSnapshot">
                <x-report.settings-gear :count="$this->reportSettingsDeviationCount" />
            </x-overlay.modal-trigger>
        </div>
        <x-report.add-clients-actions :can-edit="$this->canEditClientsAndProjects" />
    </div>

    {{-- Фильтры --}}
    @php
        $reportLoadingTargets = 'queryData.showInactive, queryData.includeVat, queryData.dateFrom, queryData.dateTo, applySettingsSnapshot, applyReportSettingsForAgency, onSidebarProjectSelected, onSidebarProjectCleared, clearSidebarProjectFilter';
        $lockRefreshSlice = $isReportDataRefreshing && ! $isAutomaticDataRefresh;
        $lockRefreshSliceTitle = 'Пока идёт обновление данных, НДС и период менять нельзя';
    @endphp

    <div
        class="flex flex-wrap items-center gap-y-3"
        wire:loading.class="pointer-events-none opacity-60"
        wire:target="{{ $reportLoadingTargets }}"
        @if ($isReportDataRefreshing)
            wire:poll.3s="pollRefreshProgress"
        @else
            wire:poll.30s="pollRefreshProgress"
        @endif
    >
        <div class="mr-3.5 flex items-center gap-2">
            <label>Неактивные клиенто-проекты:</label>
            <x-form.checkbox wire:model.live="queryData.showInactive" />
        </div>

        <div
            class="mr-[26px] flex items-center gap-2"
            @if ($lockRefreshSlice) title="{{ $lockRefreshSliceTitle }}" @endif
        >
            <label>НДС</label>
            <x-form.checkbox
                wire:model.live="queryData.includeVat"
                :disabled="$lockRefreshSlice"
            />
        </div>

        <div
            class="mr-[26px] flex items-center gap-2"
            @if ($lockRefreshSlice) title="{{ $lockRefreshSliceTitle }}" @endif
        >
            <x-form.month-picker
                wire:model.live="queryData.dateFrom"
                disable-future
                :disabled="$lockRefreshSlice"
            />
            <span class="text-secondary-text">—</span>
            <x-form.month-picker
                wire:model.live="queryData.dateTo"
                disable-future
                :disabled="$lockRefreshSlice"
            />
        </div>

        <x-report.table-toolbar
            :last-refresh-label="$lastDataRefreshLabel"
            :confirm-unfiltered-refresh="$sidebarProjectId === null"
            :can-refresh="$this->canEditReportSettings"
        />
    </div>

    @if ($actionMessage)
        <x-feedback.notice
            class="mt-3 mb-0"
            :variant="$actionMessageType === 'error' ? 'error' : 'info'"
        >
            {{ $actionMessage }}
        </x-feedback.notice>
    @endif

    <x-report.table-loading :targets="$reportLoadingTargets">
        @if (! $this->reportData->hasProjectRows())
            <div class="mt-20 flex flex-col items-center gap-4">
                <span class="text-caption-text">Нет клиенто-проектов для отображения статистики</span>
                <x-report.add-clients-actions
                    :can-edit="$this->canEditClientsAndProjects"
                    :show-add-client="false"
                />
            </div>
        @else
            <div x-data="{ expandedGroups: {} }">
                <x-panel.scroll-panel style="max-height: calc(100vh - 300px); padding-bottom: 16px">
                    <x-data.table>
                    <x-data.table-columns>
                        @foreach ($this->visibleColumns as $column)
                            <x-data.table-column
                                @class([
                                    'whitespace-nowrap border',
                                    'min-w-28' => $column->field === 'service',
                                    '!p-0' => $column->component === 'fact',
                                ])
                                style="{{ $column->component === 'fact' ? 'border-color: var(--color-table-cell); min-width: 7.5rem' : 'border-color: var(--color-table-cell)' }}"
                                :stacked="$column->component === 'fact'"
                            >
                                @if ($column->component === 'fact')
                                    <div class="relative w-full">
                                        <div class="px-2.5 pt-1.5 text-center leading-tight">{{ $column->label }}</div>
                                        <div class="relative">
                                            <div
                                                aria-hidden="true"
                                                class="pointer-events-none absolute"
                                                style="top: 0; bottom: 0; left: 50%; width: 1px; margin-left: -0.5px; background-color: var(--color-table-cell);"
                                            ></div>
                                            <table
                                                class="w-full border-collapse font-normal"
                                                style="table-layout: fixed; font-size: 12px; line-height: 1.2; margin-top: 2px"
                                            >
                                                <tr>
                                                    <td
                                                        class="px-2.5 pb-1.5 text-center"
                                                        style="width: 50%; color: #94a8c1"
                                                    >План</td>
                                                    <td
                                                        class="px-2.5 pb-1.5 text-center font-normal"
                                                        style="width: 50%"
                                                    >Факт</td>
                                                </tr>
                                            </table>
                                        </div>
                                    </div>
                                @else
                                    <span>{{ $column->label }}</span>
                                    @if ($column->tooltip !== null)
                                        <x-overlay.tooltip>
                                            {{ $column->tooltip }}
                                        </x-overlay.tooltip>
                                    @endif
                                @endif
                            </x-data.table-column>
                        @endforeach
                    </x-data.table-columns>
                    <x-data.table-rows>
                        @php
                            $clientProjectStripe = 0;
                            $isFlatView = $sidebarProjectId !== null || $queryData->grouping->value === 'none';
                            $pinnedField = $this->pinnedGroupingColumnField();
                        @endphp
                        @foreach ($this->reportData->groups as $groupIndex => $group)
                            {{-- Итого по группе: стрелка в первой (закреплённой) колонке --}}
                            @unless ($isFlatView || empty($group->summary))
                                <x-data.table-row wire:key="group.{{ $groupIndex }}.summary">
                                    @if ($this->isRefreshGroupPending($group))
                                        <x-report.table-row-skeleton :columns="$this->visibleColumns" />
                                    @else
                                        @foreach ($this->visibleColumns as $column)
                                            @if ($pinnedField !== null && $column->field === $pinnedField)
                                                <x-report.group-toggle-cell
                                                    :label="$group->groupLabel"
                                                    :group-index="$groupIndex"
                                                />
                                            @elseif (in_array($column->component, ['fact', 'summary'], true))
                                                <x-dynamic-component
                                                    :component="'statistics.rows.summary.' . $column->component"
                                                    :params="$group->summary->get($column->field)"
                                                    :highlight-unmet-kpi="$queryData->highlightUnmetKpi === 'Y'"
                                                />
                                            @else
                                                <x-dynamic-component
                                                    :component="'statistics.rows.summary.' . $column->component"
                                                    :params="$group->summary->get($column->field)"
                                                />
                                            @endif
                                        @endforeach
                                    @endif
                                </x-data.table-row>
                            @endunless
                            {{-- Строки группы --}}
                            @foreach ($group->rows as $row)
                                @php
                                    $rowBgColor = $clientProjectStripe % 2 === 0 ? '#F9F9F9' : '#FFFFFF';
                                    $clientProjectStripe++;
                                    $rowPending = $this->isRefreshRowPending((int) $row->id);
                                @endphp
                                @if ($isFlatView)
                                    <x-data.table-row
                                        wire:key="row.{{ $row->id }}"
                                        :bg-color="$rowBgColor"
                                    >
                                        @if ($rowPending)
                                            <x-report.table-row-skeleton :columns="$this->visibleColumns" />
                                        @else
                                            @foreach ($this->visibleColumns as $column)
                                                @if (in_array($column->component, ['fact', 'summary'], true))
                                                    <x-dynamic-component
                                                        :component="'statistics.rows.regular.' . $column->component"
                                                        :params="$row->data->get($column->field)"
                                                        :highlight-unmet-kpi="$queryData->highlightUnmetKpi === 'Y'"
                                                        :treat-missing-plan-as-unmet="$queryData->treatMissingPlanAsUnmet === 'Y'"
                                                    />
                                                @else
                                                    <x-dynamic-component
                                                        :component="'statistics.rows.regular.' . $column->component"
                                                        :params="$row->data->get($column->field)"
                                                    />
                                                @endif
                                            @endforeach
                                        @endif
                                    </x-data.table-row>
                                @else
                                    <x-data.table-row
                                        x-bind:class="{ 'report-group-data-row-collapsed': !expandedGroups['group-{{ $groupIndex }}'] }"
                                        wire:key="row.{{ $row->id }}"
                                        :bg-color="$rowBgColor"
                                    >
                                        @if ($rowPending)
                                            <x-report.table-row-skeleton :columns="$this->visibleColumns" />
                                        @else
                                            @foreach ($this->visibleColumns as $column)
                                                @if (in_array($column->component, ['fact', 'summary'], true))
                                                    <x-dynamic-component
                                                        :component="'statistics.rows.regular.' . $column->component"
                                                        :params="$row->data->get($column->field)"
                                                        :highlight-unmet-kpi="$queryData->highlightUnmetKpi === 'Y'"
                                                        :treat-missing-plan-as-unmet="$queryData->treatMissingPlanAsUnmet === 'Y'"
                                                    />
                                                @else
                                                    <x-dynamic-component
                                                        :component="'statistics.rows.regular.' . $column->component"
                                                        :params="$row->data->get($column->field)"
                                                    />
                                                @endif
                                            @endforeach
                                        @endif
                                    </x-data.table-row>
                                @endif
                            @endforeach
                        @endforeach
                        {{-- Итого по таблице --}}
                        @unless ($sidebarProjectId !== null)
                            <x-data.table-row>
                                @if ($this->isRefreshTableSummaryPending())
                                    <x-report.table-row-skeleton :columns="$this->visibleColumns" />
                                @else
                                    @foreach ($this->visibleColumns as $column)
                                        @if ($loop->first)
                                            <x-data.table-cell class="bg-table-summary-bg whitespace-nowrap font-bold">
                                                Итого
                                            </x-data.table-cell>
                                        @elseif (in_array($column->component, ['fact', 'summary'], true))
                                            <x-dynamic-component
                                                :component="'statistics.rows.summary.' . $column->component"
                                                :params="$this->reportData->summary->get($column->field)"
                                                :highlight-unmet-kpi="$queryData->highlightUnmetKpi === 'Y'"
                                            />
                                        @else
                                            <x-dynamic-component
                                                :component="'statistics.rows.summary.' . $column->component"
                                                :params="$this->reportData->summary->get($column->field)"
                                            />
                                        @endif
                                    @endforeach
                                @endif
                            </x-data.table-row>
                        @endunless
                    </x-data.table-rows>
                </x-data.table>
            </x-panel.scroll-panel>
        </div>
        @endif
    </x-report.table-loading>

    <x-report.refresh-all-confirm-modal />

    <x-overlay.modal name="column-settings-modal" title="Настроить столбцы">
        <x-slot:body>
            <x-panel.scroll-panel style="max-height: min(25rem, calc(100vh - 14rem))">
                <div class="flex flex-col gap-2.5" x-data x-sort="$wire.sortColumn($item, $position)">
                    @php $pinnedField = $this->pinnedGroupingColumnField(); @endphp
                    @foreach ($queryData->columns->sortBy(fn ($col) => ($pinnedField !== null && $col->field === $pinnedField) ? -1 : $col->order) as $column)
                        @php
                            $isPinned = $pinnedField !== null && $column->field === $pinnedField;
                            $columnIndex = $queryData->columns->search(fn ($col) => $col->field === $column->field);
                            if ($isPinned) {
                                $queryData->columns[$columnIndex]->isVisible = true;
                            }
                        @endphp
                        @if ($isPinned)
                            <div
                                class="flex items-center gap-2.5"
                                wire:key="column.{{ $column->field }}"
                            >
                                <x-icons.burger class="text-secondary-text pointer-events-none" />
                                <x-form.checkbox
                                    wire:model="queryData.columns.{{ $columnIndex }}.isVisible"
                                    :disabled="true"
                                />
                                <label>{{ $column->label }}</label>
                            </div>
                        @else
                            <div
                                class="flex items-center gap-2.5"
                                wire:key="column.{{ $column->field }}"
                                x-sort:item="'{{ $column->field }}'"
                            >
                                <x-icons.burger class="text-secondary-text cursor-pointer" x-sort:handle />
                                <x-form.checkbox
                                    wire:model="queryData.columns.{{ $columnIndex }}.isVisible"
                                />
                                <label>{{ $column->label }}</label>
                            </div>
                        @endif
                    @endforeach
                </div>
            </x-panel.scroll-panel>

            <div class="mt-3 flex justify-between">
                <x-button
                    icon="icons.check"
                    label="Применить"
                    variant="primary"
                    wire:click="applySettingsSnapshot"
                    x-on:click="$dispatch('modal-hide', { name: 'column-settings-modal' })"
                />
                <x-button
                    x-on:click="$dispatch('modal-hide', { name: 'column-settings-modal' }); $wire.dropSettingsSnapshot()"
                    label="Отмена" />
            </div>
            </x-slot>
    </x-overlay.modal>

    <x-overlay.modal name="report-settings-modal" title="Настроить отчет">
        <x-slot:body>
            <div>
                <x-form.form :is-normalized="true" class="[&_.form-field]:!items-center">
                    <x-form.form-field>
                        <x-form.form-label
                            tooltip="При значении «Да» в колонках факта (срезы) и «Итог» ячейки окрашиваются по % выполнения плана (в том числе в строках Итого по группировке): от 90% и выше — зелёным, ниже 90% — красным."
                        >Выделять клиенто-проекты с невыполненными KPI</x-form.form-label>
                        <div>
                            <x-form.select
                                wire:model="queryData.highlightUnmetKpi"
                                :disabled="! $this->canEditReportSettings"
                                :options="[
                                    ['label' => 'Да', 'value' => 'Y'],
                                    ['label' => 'Нет', 'value' => 'N', 'isDefault' => true],
                                ]"
                            />
                        </div>
                    </x-form.form-field>

                    <x-form.form-field>
                        <x-form.form-label>План и факт накапливаются в отчете</x-form.form-label>
                        <div>
                            <x-form.select
                                wire:model="queryData.accumulateData"
                                :disabled="! $this->canEditReportSettings"
                                :options="[
                                    ['label' => 'Да', 'value' => 'Y', 'isDefault' => true],
                                    ['label' => 'Нет', 'value' => 'N'],
                                ]"
                            />
                        </div>
                    </x-form.form-field>

                    <x-form.form-field>
                        <x-form.form-label>Детализация</x-form.form-label>
                        <div>
                            <x-form.select
                                wire:model="queryData.detailLevel"
                                :disabled="! $this->canEditReportSettings"
                                :options="[
                                    ['label' => 'По дням', 'value' => 'by_day'],
                                    ['label' => 'По неделям', 'value' => 'by_week', 'isDefault' => true],
                                    ['label' => 'По месяцам', 'value' => 'by_month'],
                                ]"
                            />
                        </div>
                    </x-form.form-field>

                    <x-form.form-field>
                        <x-form.form-label>Сгруппировать отчет</x-form.form-label>
                        <div>
                            <x-form.select
                                wire:model="queryData.grouping"
                                :disabled="! $this->canEditReportSettings"
                                :options="[
                                    ['label' => 'Без группировки', 'value' => 'none', 'isDefault' => true],
                                    ['label' => 'По клиентам', 'value' => 'clients'],
                                    ['label' => 'По типу клиенто-проекта', 'value' => 'project_type'],
                                ]"
                            />
                        </div>
                    </x-form.form-field>

                    <x-form.form-field>
                        <x-form.form-label>Округлять копейки?</x-form.form-label>
                        <div>
                            <x-form.select
                                wire:model="roundKopecks"
                                :disabled="! $this->canEditReportSettings"
                                :options="[
                                    ['label' => 'Да', 'value' => 'Y', 'isDefault' => true],
                                    ['label' => 'Нет', 'value' => 'N'],
                                ]"
                            />
                        </div>
                    </x-form.form-field>

                    <x-form.form-field>
                        <x-form.form-label
                            tooltip="При значении «Да» клиенто-проект без плана основного показателя считается невыполненным: в факте и итоге показывается (0%), а в общий % входит как 0%."
                        >Клиенто-проекты, по которым нет плана считать невыполненными</x-form.form-label>
                        <div>
                            <x-form.select
                                wire:model="queryData.treatMissingPlanAsUnmet"
                                :disabled="! $this->canEditReportSettings"
                                :options="[
                                    ['label' => 'Да', 'value' => 'Y', 'isDefault' => true],
                                    ['label' => 'Нет', 'value' => 'N'],
                                ]"
                            />
                        </div>
                    </x-form.form-field>
                </x-form.form>

                <div class="mt-7 flex justify-between">
                    <x-permissions.field-guard :enabled="$this->canEditReportSettings" :fill="false">
                        @if ($this->canEditReportSettings)
                            <x-button
                                icon="icons.check"
                                label="Применить изменения для всех"
                                variant="primary"
                                wire:click="applyReportSettingsForAgency"
                                x-on:click="$dispatch('modal-hide', { name: 'report-settings-modal' })"
                            />
                        @else
                            <x-button
                                icon="icons.check"
                                label="Применить изменения для всех"
                                variant="primary"
                                disabled
                            />
                        @endif
                    </x-permissions.field-guard>
                    <x-button label="Отмена"
                        x-on:click="$dispatch('modal-hide', { name: 'report-settings-modal' }); $wire.dropSettingsSnapshot()" />
                </div>
            </div>
            </x-slot>
    </x-overlay.modal>
</x-report.refresh-navigation-guard>
