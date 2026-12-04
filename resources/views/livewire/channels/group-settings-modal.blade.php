<x-overlay.modal name="group-settings-modal" title="Настроить отчет">
    <x-slot:body>
        <div>
            <x-form.form :is-normalized="true" class="[&_.form-field]:!items-center">
                <x-form.form-field>
                    <x-form.form-label>Сгруппировать отчет</x-form.form-label>
                    <div>
                        <x-form.select
                            wire:model="grouping"
                            :disabled="! $canEditReportSettings"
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
                            :disabled="! $canEditReportSettings"
                            :options="[
                                ['label' => 'Да', 'value' => 'Y', 'isDefault' => true],
                                ['label' => 'Нет', 'value' => 'N'],
                            ]"
                        />
                    </div>
                </x-form.form-field>
            </x-form.form>

            <div class="mt-7 flex justify-between">
                <x-permissions.field-guard :enabled="$canEditReportSettings" :fill="false">
                    @if ($canEditReportSettings)
                        <x-button
                            icon="icons.check"
                            label="Применить изменения для всех"
                            variant="primary"
                            wire:click="$parent.applyGrouping($wire.grouping, $wire.roundKopecks, $wire.initialGrouping, $wire.initialRoundKopecks)"
                            x-on:click="$dispatch('modal-hide', { name: 'group-settings-modal' })"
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
                <x-button wire:click="cancel" label="Отмена" />
            </div>
        </div>
    </x-slot:body>
</x-overlay.modal>
