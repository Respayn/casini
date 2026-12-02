@php
    $canEditUserAdminFields = $canEditUserAdminFields ?? true;
    $isOwnProfile = $isOwnProfile ?? false;
    $canDeleteUser = $canDeleteUser ?? false;
@endphp

<x-form.form :is-normalized="true" wire:submit.prevent="save" class="mt-4">
    <div class="flex flex-col gap-4">
        <div class="flex items-center justify-between gap-4">
            <h1 class="text-xl font-semibold">
                @if (! isset($form->id))
                    Добавить пользователя
                @elseif ($isOwnProfile)
                    Настройки профиля
                @else
                    Редактировать пользователя
                @endif
            </h1>

            @if ($canDeleteUser)
                <x-button.button
                    type="button"
                    label="Удалить пользователя"
                    wire:click="deleteUser"
                    loading="deleteUser"
                />
            @endif
        </div>

        @if ($showInlineActions ?? true)
            @if (session('password_updated'))
                <x-feedback.notice>{{ session('password_updated') }}</x-feedback.notice>
            @endif

            @if (session('success'))
                <x-feedback.notice>{{ session('success') }}</x-feedback.notice>
            @endif
        @endif

        {{-- Основная информация --}}
        <h2 class="font-semibold mt-2 mb-1">Основная информация</h2>
        <div class="flex flex-col gap-4">
            @if($form->id)
                <x-form.form-field>
                    <x-form.form-label>ID</x-form.form-label>
                    <x-form.input-text :value="$form->id" disabled class="bg-gray-100" />
                </x-form.form-field>
            @endif

            <x-form.form-field>
                <x-form.form-label required tooltip="Уникальный логин для входа в систему">Логин</x-form.form-label>
                <x-permissions.field-guard :enabled="$canEditUserAdminFields">
                    <x-form.input-text
                        wire:model="form.login"
                        placeholder="Логин"
                        :disabled="! $canEditUserAdminFields"
                    />
                </x-permissions.field-guard>
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label required tooltip="Пользователь сможет войти только если активен">Статус</x-form.form-label>
                <x-permissions.field-guard :enabled="$canEditUserAdminFields">
                    <x-form.select
                        wire:model="form.account_status"
                        :options="\App\Enums\UserAccountStatus::selectOptions($form->account_status)"
                        placeholder="Выберите значение"
                        :disabled="! isset($form->id) || ! $canEditUserAdminFields"
                    />
                </x-permissions.field-guard>
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label required tooltip="Определяет уровень доступа">Роль</x-form.form-label>
                @php
                    $canEditRoleSelect = $canChangeUserRole ?? ($canEditUserAdminFields && ! ($isOwnProfile ?? false));
                @endphp
                <x-permissions.field-guard :enabled="$canEditRoleSelect">
                    <x-form.select
                        wire:model="form.role_id"
                        :options="$roles"
                        placeholder="Выберите роль"
                        :disabled="! $canEditRoleSelect"
                    />
                </x-permissions.field-guard>
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label tooltip="По умолчанию базовая ставка">Ставка</x-form.form-label>
                <x-permissions.field-guard :enabled="$canEditUserAdminFields">
                    <x-form.select
                        wire:model="form.rate_id"
                        :options="collect($rates)->map(fn($r) => ['label' => $r->name, 'value' => $r->id])->values()->all()"
                        placeholder="Выберите ставку"
                        :disabled="! $canEditUserAdminFields"
                    />
                </x-permissions.field-guard>
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label tooltip="Номер сотрудника в Битрикс24. По нему Касини поймёт, чьи часы из задач записать в Каналы. Где взять: откройте профиль сотрудника в Битрикс24, номер стоит в адресе страницы после /user/.">ID пользователя в Битрикс24</x-form.form-label>
                <x-permissions.field-guard :enabled="$canEditUserAdminFields">
                    <x-form.input-text
                        wire:model="form.bitrix24_id"
                        inputmode="numeric"
                        placeholder="например, 42"
                        :disabled="! $canEditUserAdminFields"
                    />
                </x-permissions.field-guard>
            </x-form.form-field>
        </div>

        @if($form->id)
            {{-- Пароль --}}
            <h2 class="font-semibold mt-6 mb-1">Пароль</h2>
            <div class="flex flex-col gap-4">
                <x-form.form-field>
                    <x-form.form-label>Текущий пароль</x-form.form-label>
                    <x-form.input-text
                        type="password"
                        icon="icons.lock"
                        wire:model.blur="form.current_password"
                        wire:blur="validatePasswordField('current_password')"
                        autocomplete="current-password"
                    />
                </x-form.form-field>

                <x-form.form-field>
                    <x-form.form-label
                        tooltip="пароль должен состоять не менее чем из 6 символов и содержит латинские буквы и цифры"
                    >
                        Новый пароль
                    </x-form.form-label>
                    <x-form.input-text
                        type="password"
                        icon="icons.lock"
                        wire:model.blur="form.password"
                        wire:blur="validatePasswordField('password')"
                        autocomplete="new-password"
                    />
                </x-form.form-field>

                <x-form.form-field>
                    <x-form.form-label>Повторите новый пароль</x-form.form-label>
                    <x-form.input-text
                        type="password"
                        icon="icons.lock"
                        wire:model.blur="form.password_confirmation"
                        wire:blur="validatePasswordField('password_confirmation')"
                        autocomplete="new-password"
                    />
                </x-form.form-field>
            </div>
        @endif

        {{-- Контактная информация --}}
        <h2 class="font-semibold mt-6 mb-1">Контактная информация</h2>
        <div class="flex flex-col gap-4">

            <x-form.form-field>
                <x-form.form-label required>Имя</x-form.form-label>
                <x-form.input-text
                    wire:model.blur="form.first_name"
                    wire:blur="validateFormField('first_name')"
                    placeholder="Имя"
                />
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label>Фамилия</x-form.form-label>
                <x-form.input-text wire:model="form.last_name" placeholder="Фамилия" />
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label required tooltip="Email для авторизации и уведомлений">Email</x-form.form-label>
                <x-form.input-text
                    wire:model.live="form.email"
                    wire:blur="validateFormField('email')"
                    type="email"
                    placeholder="email@example.ru"
                />
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label>Телефон</x-form.form-label>
                <x-form.input-text wire:model="form.phone" placeholder="+7 (999) 123-45-67" />
            </x-form.form-field>

            <x-form.form-field>
                <x-form.form-label tooltip="Можно загружать только jpg, jpeg, png. До 2 Мб">Фото пользователя</x-form.form-label>
                <div
                    class="flex w-[305px] max-w-[305px] flex-col items-stretch gap-1"
                    x-data="{ photoError: '' }"
                    x-on:photo-too-big="photoError = 'Можно загружать фото не больше 2 Мб'"
                    x-on:photo-ok="photoError = ''"
                >
                    @if($form->photo)
                        {{-- Превью до сохранения: клик по фото — выбрать другое --}}
                        <div
                            data-photo-wrap
                            class="relative w-full cursor-pointer"
                            x-data
                            @click="$refs.photoInput.click()"
                        >
                            <img src="{{ $form->photo->temporaryUrl() }}" alt="Фото профиля"
                                 class="w-full min-h-[200px] object-contain rounded border border-secondary-text" />
                            <input
                                x-ref="photoInput"
                                type="file"
                                accept=".jpg,.jpeg,.png"
                                class="sr-only"
                                wire:model="form.photo"
                                x-on:change.capture="
                                    const file = $event.target.files && $event.target.files[0];
                                    if (file && file.size > 2 * 1024 * 1024) {
                                        $dispatch('photo-too-big');
                                        $event.target.value = '';
                                        $event.stopImmediatePropagation();
                                    } else {
                                        $dispatch('photo-ok');
                                    }
                                "
                                @click.stop
                            />
                        </div>
                        <x-button.button
                            type="button"
                            wire:click="deletePhoto"
                            x-on:click="typeof markDirty === 'function' && markDirty()"
                            icon="icons.delete"
                            class="w-full"
                            label="Удалить фото пользователя"
                        />
                    @elseif(!$form->delete_photo && $form->image_path)
                        {{-- Уже сохранённое фото: клик по фото — выбрать другое --}}
                        <div
                            data-photo-wrap
                            class="relative w-full cursor-pointer"
                            x-data
                            @click="$refs.photoInput.click()"
                        >
                            <img src="{{ Storage::url($form->image_path) }}" alt="Фото профиля"
                                 class="w-full min-h-[200px] object-contain rounded border border-secondary-text" />
                            <input
                                x-ref="photoInput"
                                type="file"
                                accept=".jpg,.jpeg,.png"
                                class="sr-only"
                                wire:model="form.photo"
                                x-on:change.capture="
                                    const file = $event.target.files && $event.target.files[0];
                                    if (file && file.size > 2 * 1024 * 1024) {
                                        $dispatch('photo-too-big');
                                        $event.target.value = '';
                                        $event.stopImmediatePropagation();
                                    } else {
                                        $dispatch('photo-ok');
                                    }
                                "
                                @click.stop
                            />
                        </div>
                        <x-button.button
                            type="button"
                            wire:click="$set('form.delete_photo', true)"
                            x-on:click="typeof markDirty === 'function' && markDirty()"
                            icon="icons.delete"
                            class="w-full"
                            label="Удалить фото пользователя"
                        />
                    @else
                        <div
                            data-photo-wrap
                            class="relative flex w-full min-h-[305px] cursor-pointer flex-col items-center justify-center rounded border border-secondary-text object-contain transition hover:bg-gray-50"
                            x-data
                            @click="$refs.photoInput.click()"
                        >
                            <x-icons.camera class="mb-2 h-10 w-10 text-secondary-text"/>
                            <input
                                x-ref="photoInput"
                                type="file"
                                accept=".jpg,.jpeg,.png"
                                class="sr-only"
                                wire:model="form.photo"
                                x-on:change.capture="
                                    const file = $event.target.files && $event.target.files[0];
                                    if (file && file.size > 2 * 1024 * 1024) {
                                        $dispatch('photo-too-big');
                                        $event.target.value = '';
                                        $event.stopImmediatePropagation();
                                    } else {
                                        $dispatch('photo-ok');
                                    }
                                "
                                @click.stop
                            />
                            <span class="mt-2 block w-full text-center text-sm text-secondary-text">Загрузить фото</span>
                        </div>
                    @endif

                    <span
                        x-show="photoError"
                        x-cloak
                        x-text="photoError"
                        class="text-warning-red text-[12px]"
                    ></span>
                    @error('form.photo')
                    <span x-show="!photoError" class="text-warning-red text-[12px]">{{ $message }}</span>
                    @enderror
                </div>
            </x-form.form-field>
        </div>

        {{-- Прочее --}}
        <h2 class="font-semibold mt-6 mb-1">Прочее</h2>

        <x-form.form-field>
            <x-form.form-label class="self-baseline">Уведомления</x-form.form-label>
            <div
                class="flex items-center justify-end gap-3"
                x-data="{ on: @entangle('form.enable_notifications').live }"
            >
                <label
                    class="inline-block w-[10ch] shrink-0 whitespace-nowrap text-right"
                    x-text="on ? 'Включены' : 'Выключены'"
                >
                    {{ $form->enable_notifications ? 'Включены' : 'Выключены' }}
                </label>
                <x-form.toggle-switch
                    x-model="on"
                    :checked="$form->enable_notifications"
                />
            </div>
        </x-form.form-field>

        @if ($showInlineActions ?? true)
            {{-- Кнопки --}}
            <div class="mt-8 flex gap-3">
                <x-button.button
                    type="submit"
                    variant="primary"
                    :disabled="$saveDisabled ?? false"
                >
                    <x-slot:label>
                        {{ isset($form->id) ? 'Сохранить изменения' : 'Создать пользователя' }}
                    </x-slot:label>
                </x-button.button>
                <x-button.button type="button" variant="secondary" onclick="window.history.back()">
                    <x-slot:label>Отменить</x-slot:label>
                </x-button.button>
            </div>
        @endif

    </div>
</x-form.form>
