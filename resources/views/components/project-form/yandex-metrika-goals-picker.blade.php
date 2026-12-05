<div class="flex flex-col gap-2">
    <x-form.form-label required>
        Выберите цели, по которым хотите получать статистику
    </x-form.form-label>
    <p class="text-secondary-text text-sm" x-show="goalsLoading" x-cloak>Загрузка целей…</p>
    <p class="text-warning-red text-sm" x-show="goalsError" x-text="goalsError" x-cloak></p>
    <p
        class="text-secondary-text text-sm"
        x-show="!goalsLoading && !goalsError && goalOptions.length === 0"
        x-cloak
    >У счётчика нет целей</p>

    <div class="flex flex-col gap-2" x-show="!goalsLoading && !goalsError && goalOptions.length > 0" x-cloak>
        <x-form.input-text
            type="search"
            icon="icons.search"
            placeholder="Поиск по названию или номеру цели"
            aria-label="Поиск по названию или номеру цели"
            x-model="goalSearchQuery"
        />

        <div class="pretty-scroll border-input-border max-h-[196px] overflow-y-auto rounded-[5px] border px-3 py-2">
            <p class="text-secondary-text py-2 text-sm" x-show="filteredGoalOptions.length === 0">Цели не найдены</p>
            <template x-for="goal in filteredGoalOptions" :key="goal.id">
                <label
                    class="flex cursor-pointer items-center gap-2 py-2 text-sm"
                    x-id="['metrika-goal']"
                    x-bind:for="$id('metrika-goal', goal.id)"
                >
                    <x-form.checkbox
                        x-bind:id="$id('metrika-goal', goal.id)"
                        x-bind:checked="isGoalSelected(goal.id)"
                        x-bind:disabled="!canEdit"
                        x-on:change="setGoalSelected(goal.id, $event.target.checked)"
                    />
                    <span class="min-w-0">
                        <span x-text="goal.name"></span>
                        <span class="text-secondary-text" x-text="' (№' + goal.id + ')'"></span>
                    </span>
                </label>
            </template>
        </div>
    </div>
</div>
