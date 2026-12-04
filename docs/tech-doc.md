# Техническая документация

## Цель
Хранить информацию о внутреннем устройстве системы, API, алгоритмах

## Правила заполнения
- Документ должен обновляться с каждым изменением, влияющим на систему.
- Фиксируем важные технические решения, даже если они кажутся очевидными сейчас.
- Если код сильно меняется, старый вариант нужно сохранять в разделе "История изменений".
- Если появились новые API, схемы БД, алгоритмы, их нужно документировать сразу.
- Используем графики, диаграммы, примеры кода для наглядности.

## Когда заполнять?
- Заполняется, когда изменяется архитектура, API или алгоритмы.
- При добавлении новых модулей, API, БД.
- При изменении логики работы существующего кода.
- Перед релизом крупного обновления.
- Если принято важное техническое решение (даже если оно еще не реализовано).

## Пример рабочего процесса
- Разработчик добавил новый API
- Перед коммитом обновил tech-doc.md (описание эндпоинтов) 
- В PR указал, что документация обновлена.

## Организация классов и потоков данных в коде

Проект следует архитектуре Clean Architecture с применением паттерна CQRS (Command Query Responsibility Segregation):

1. **Domain Layer** - содержит бизнес-логику и сущности предметной области
2. **Application Layer** - содержит Use Case'ы, реализующие конкретные сценарии использования системы
3. **Infrastructure Layer** - содержит реализации интерфейсов и интеграции с внешними системами

### Поток данных для команд (изменение данных):

```
Controller -> CommandHandler -> Domain -> Repository -> Data Source
```

### Поток данных для запросов (чтение данных):

```
Controller -> QueryHandler -> Repository -> Data Source
```

## Архитектурные принципы

### CQRS (Command Query Responsibility Segregation)

- **Команды (Commands)** - операции изменения данных (Create, Update, Delete)
- **Запросы (Queries)** - операции чтения данных (Read)
- Каждая команда/запрос имеет свой обработчик (Handler)
- Обработчики содержат логику координации между слоями

### Clean Architecture

- Четкое разделение на слои: Domain, Application, Infrastructure
- Зависимости направлены внутрь (Dependency Rule)
- Domain слой не зависит от фреймворка
- Использование интерфейсов для инверсии зависимостей

## Пример реализации Use Case

Для реализации нового функционала следуйте шаблону:

1. **Domain Layer**:
   - Создать сущность в `src/Domain/{Entity}/{EntityName}.php`
   - Создать интерфейс репозитория в `src/Domain/{Entity}/{EntityName}RepositoryInterface.php`

2. **Application Layer**:
   - Создать команду/запрос в `src/Application/{Feature}/{Operation}/{Operation}{Entity}Command.php`
   - Создать обработчик в `src/Application/{Feature}/{Operation}/{Operation}{Entity}CommandHandler.php`
   - Создать DTO для передачи данных в `src/Application/{Feature}/Data/{Entity}Data.php`

3. **Infrastructure Layer**:
   - Создать реализацию репозитория в `src/Infrastructure/Persistence/{Entity}Repository.php`

## Права разделов настроек системы

Продукт «Настройки» разделён на независимые группы Spatie Permission:

| Группа (value) | Раздел UI / URL |
|----------------|-----------------|
| `system settings` | Настройки агентства `/system-settings/agency` |
| `system settings dictionaries` | Справочники |
| `system settings users` | Пользователи и роли |
| `system settings roles and permissions` | Продукты и права |

Уровни: `read` / `edit` / `full` + имя группы.

**Миграция ролей со старого единого права:** после `PermissionSeeder` на стенде с уже выданными `* system settings` выполнить:

```bash
php artisan db:seed --class=PermissionSeeder --force
php artisan db:seed --class=MigrateSystemSettingsPermissionsSeeder --force
```

Seeder копирует read/edit/full с `system settings` на три новых группы; право на агентство не снимает. Admin получает новые permissions через `PermissionSeeder`. Seeder **не** в `DatabaseSeeder` — одноразовый перенос.

**Свой профиль:** маршрут `system-settings.users.edit` для `user.id === auth()->id()` доступен любому авторизованному (middleware `EnsureCanAccessUserEdit`). Список пользователей — с `read|edit|full system settings users`; создание (`/users/create`) — только с `edit|full system settings users` (кнопка «+ Добавить пользователя» disabled без edit). Поля логин / статус / роль / ставка / ID Битрикс24 редактируются только при `edit|full system settings users`; без этого права — disabled в UI и отсекаются в `UserProfileAccess::mergeSavePayload`.

**Удаление пользователя:** галочка «Полный доступ» у продукта «Пользователи и роли» доступна ролям (не locked). С правом `full system settings users` в чужой карточке справа от заголовка кнопка «Удалить пользователя» (как «Удалить интеграцию»). Себя удалить нельзя. Если пользователь менеджер клиента (`clients.manager_id`) или специалист клиенто-проекта (`projects.specialist_id`) — удаление не выполняется, на экране `x-feedback.notice` error: «Нельзя удалить пользователя: на нем есть клиенты или клиенто-проекты.» При чужих FK (например отчёты) — «Нельзя удалить пользователя: на него ссылаются отчеты.» Успех: запись удаляется (`UserRepository::deleteById`), редирект в список.

**Удаление клиента:** галочка «Полный доступ» у продукта «Клиенты и клиенто-проекты» доступна ролям (не locked; дочерние «свои» / «все» по-прежнему locked). С правом `full clients and projects` в модалке редактирования клиента в `titleActions` кнопка «Удалить клиента». При создании кнопки нет. Если у клиента есть клиенто-проекты (`projects.client_id`) — удаление не выполняется, в модалке `x-feedback.notice` error: «Нельзя удалить клиента: у него есть клиенто-проекты.» Если есть платежи (`payments.client_id`, в т.ч. soft-deleted) — «Нельзя удалить клиента: у него есть платежи.» Если на клиента ссылаются отчёты — «Нельзя удалить клиента: на него ссылаются отчеты.» Успех: `ClientRepository::deleteById`, модалка закрывается, событие `client-saved` обновляет список.

**ID Битрикс24:** `users.bitrix24_id` (unsigned bigint, nullable, unique). Валидация в `UserForm`: `nullable|integer|min:1|unique`; пустая строка сохраняется как `NULL` (`UserRepository::normalizeBitrix24Id`). По этому номеру съём часов из задач Битрикс24 сопоставляет исполнителя с пользователем Касини. `megaplan_id` форма больше не передаёт, поэтому `updateWithRate` не трогает сохранённые значения.

**Продукты и права:** `read` открывает страницу; `edit|full` — изменение. Без edit UI в режиме read-only: кнопки, ссылки, чекбоксы и переключатели disabled, при наведении — `permissions.denied` (`field-guard` / Alpine-тултип). `save()` без edit бросает `UnauthorizedException`.

**Роль по умолчанию** (`default`): системная роль для регистрации / приглашений. Seed: `read channels`, `read statistics`, `read reports`, `read planning`, `read clients and projects self`. Удаление запрещено (UI + `RoleRepository`). На «Продукты и права» у этой роли и у **Администратора** скрыты блоки «Собрать портфель…» и «Подчинённые»; у default все чекбоксы locked (пять read всегда включены и disabled, остальные выкл.) с `permissions.default_role_locked`. При save права всегда восстанавливаются в `DefaultRole::grantedPermissionNames()`. Переименование **Администратора** тоже запрещено (`permissions.admin_role_name_locked`).

**Шестерёнка в header:** показывается, если есть чтение хотя бы одного из пяти продуктов (Продукты и права, Пользователи и роли, Клиенты и клиенто-проекты, Справочники, Настройки агентства). Ссылка — первый доступный раздел в том же порядке (`SystemSettingsSectionPermissions::firstAccessibleSettingsRouteName`).

## Клиенты и клиенто-проекты (доступ)

Маршруты списка и формы проекта: middleware `ClientsAndProjectsPermissions` — любое из read|edit|full для родителя `clients and projects`, `… self`, `… all`.

- Список фильтруется `ClientListVisibilityFilter` (self: менеджер клиента / specialist проекта; all: всё).
- Создание и сохранение клиента/проекта — `ensureUserCanEdit` (edit|full self|all).
- Открытие существующего проекта — `ClientProjectAccessPolicy` (all или self с привязкой).
- **Форма клиенто-проекта (read-only):** при `read` без `edit|full` форма открывается на просмотр — все поля, toggles, кнопки и интеграции disabled + тултип `permissions.denied` (`x-permissions.field-guard`). Кнопка «Сохранить» disabled. Серверная защита: `ensureCanEdit()` на всех публичных мутациях (`save`, `addRegion`, `removeRegion`, `addTopic`, `removeTopic`, `addInterval`, `removeInterval`, `addMapping`, `removeMapping`, `selectIntegration`, `setIntegrationSettings`, `removeIntegration`, `setIntegrationEnabled`, OAuth-методы, `loadCallibriProjects`, `testCallibriIntegration`, `loadYandexMetrikaGoals`, `loadYandexMetrikaSearchEngines`, `testYandexMetrikaGoalsSearchEnginesIntegration`, `parsePhrasesFromDocx`). Модалки интеграций (Callibri, Яндекс.Директ, Search API) также заблокированы через Alpine `canEdit` + серверный guard. Восстановление OAuth state из cache при mount пропускается для read-only.

## Сайдбар (виджет портфеля)

Левая панель: «Поиск по клиентам и клиенто-проектам», «Сбросить фильтр», «Собрать портфель клиенто-проектов по», дерево сотрудник → клиент → клиенто-проект.

| Часть | Роль |
|-------|------|
| UI | `resources/views/livewire/sidebar.blade.php`, Livewire `App\Livewire\Sidebar` |
| Данные | `App\Services\SidebarService` |
| Опции сортировки | роли с `use_in_project_filter` (`RoleRepository::getRolesForFilter`) |

Логика портфеля по выбранной роли:
- `use_in_managers_list` → подпись «По менеджерам»; клиенты с `manager_id = user.id` и их **активные** проекты;
- иначе → «По роли {display_name}»; проекты с `specialist_id = user.id`, сгруппированные по клиенту.

Права просматривающего: `clients and projects all` — все пользователи роли; только `self` — только свой узел; без прав — пусто.

Каналы, Статистика и Планирование берут тот же круг клиенто-проектов (`App\Support\ClientProjectVisibility`). Право `read` или `full clients and projects all` показывает всех. Роль из списка менеджеров без этого права видит только клиентов, где она менеджер. Роль из списка специалистов видит только проекты, где она специалист. Право на продукт (`read statistics`, `read planning`) открывает экран, но не чужие клиенто-проекты. Если строк нет, вместо пустой таблицы с нулями показывается заглушка.

После задания пароля по приглашению человек попадает в Каналы. Адрес страницы, открытой до входа, не подставляется. То же после подтверждения email при самостоятельной регистрации.

### Фильтрация продуктов по клиенто-проекту

Выбор клиенто-проекта в сайдбаре фильтрует продуктовые страницы: **Каналы**, **Статистика**, **Планирование**, **Отчёты**, **Клиенты и клиенто-проекты**.

| Часть | Роль |
|-------|------|
| Session | `#[Session(key: 'sidebar_selected_project_id')]` на свойствах сайдбара и trait страниц; проверка доступа — `App\Support\SidebarProjectAccess` |
| События | `sidebar-project-selected` / `sidebar-project-cleared` |
| Trait страниц | `App\Livewire\Concerns\WithSidebarProjectFilter` |
| UI-подсказка | `x-layout.sidebar-filter-hint` (стиль info-блока Callibri) |

Поведение:
- клик по проекту → сохранение в session + событие; страницы показывают только этот клиенто-проект (в т.ч. неактивный);
- повторный клик по тому же проекту, «Сбросить фильтр» в сайдбаре (активна при выбранном проекте или непустом поиске) или «Сбросить фильтр» в подсказке → сброс; поиск тоже очищается через «Сбросить фильтр»;
- выбор сохраняется при переходе между продуктами до явного сброса;
- в Каналах и Статистике при выбранном клиенто-проекте видна его обычная строка: шапка группы и строки «Итого» скрыты (расчёт через копию запроса с `NONE`); сохранённая группировка пользователя не затирается и снова действует после сброса фильтра;
- в Планировании и Отчётах при выбранном клиенто-проекте строки групп тоже плоские, видны сразу; выбранная группировка в сессии не сбрасывается и снова действует после сброса фильтра.

Галочки «Неактивные клиенто-проекты» и «НДС» общие для Каналов, Статистики и Планирования (`App\Support\SharedProductFilters`, сессия). Отметили на одном экране - на остальных уже стоят. На Отчётах общей остаётся только «Неактивные клиенто-проекты»: списка «НДС» там нет. Пока в этой сессии галочку не переключали, экран оставляет своё сохранённое значение и запоминает его для остальных.

«Округлять копейки?» - только Каналы и Статистика, шестерёнка «Настроить отчет». По умолчанию «Да»: суммы на экране в целых рублях через `App\Helpers\MoneyDisplay::currency()`. «Нет» - две цифры после запятой. Считаем и храним как раньше; меняется только показ. Проценты, штуки и часы переключатель не трогает. После «Применить изменения для всех» значение пишется в `agency_report_view_settings` (поле `round_kopecks`) и в сессию `shared_product_filters.round_kopecks`; видят все сотрудники агентства. Пока в таблице нет записи - по умолчанию «Да».

Группировка (`none` / `clients` / `project_type`) общая для Каналов, Статистики, Планирования и Отчётов. Кнопка в шестерёнке «Применить изменения для всех» пишет группировку в `agency_report_view_settings` и в сессию `shared_product_filters.grouping`. При открытии экрана запись агентства кладётся в сессию (`AgencyReportViewSettingsService::syncSessionFromAgency`). Пока записи нет - как раньше: сессия и значение экрана. На Каналах и Статистике группировка по-прежнему уходит и в настройки пользователя; при загрузке общая запись агентства важнее. Отдельные ключи `planning_report_grouping` и `reports_list_grouping` не используются.

При активной группировке отдельной белой строки-шапки группы нет: стрелка и название группы стоят в первой ячейке строки «Итого» (`x-report.group-toggle-cell`). Колонка группировки («Клиент» или «Тип клиенто-проекта» / в Отчётах `channel`) всегда первая и видимая; в «Настроить столбцы» сверху, без ручки и с заблокированной галочкой. Сохранённый порядок остальных колонок не затирается: после «Без группировки» таблица возвращается к настройке пользователя. Строки группы скрываются классом `report-group-data-row-collapsed` (`visibility: collapse`), а не `x-show`/`display: none`: ширина колонок не прыгает при раскрытии.

Если в дереве **ровно один** сотрудник (менеджер/специалист) — его узел и все клиенты сразу раскрыты (`open = true`), чтобы сразу были видны клиенто-проекты. При нескольких сотрудниках ветки по умолчанию свёрнуты (поиск по-прежнему раскрывает совпадения).

При поиске и смене роли фильтра — loading state: оверлей + скелетон (`wire:loading.delay.long` без `.block`), дерево всегда в DOM; поля поиска/селекта приглушаются (`opacity-60`).

Сворачивание: кнопка-«пилюля» на правом краю панели; состояние в `Alpine.store('sidebar')` + `localStorage` (`casini.sidebarOpen`). Класс `html.sidebar-collapsed` выставляется до отрисовки (`sidebar-boot`) и восстанавливается после `livewire:navigated`. В свёрнутом виде остаётся полоска ~18px панели; анимация (`sidebar-animating`) только при клике по кнопке.


## Планирование (таблица планов)

Страница `resources/views/pages/planning/` — годовая таблица планов по клиенто-проектам.

| Часть | Роль |
|-------|------|
| Livewire | `planning.php` + `WithSidebarProjectFilter` (фильтр сайдбара) |
| Сервис | `Src\Planning\Application\ProjectPlanService` |
| Согласование | `project_plan_approvals`: `approved`, `approved_at`, `approved_by`; в UI — дата `дд.мм.гг` и тултип «Согласовал Имя Фамилия» |
| Черновик | `hasChanges` / `modifiedProjectIds`; модалка `planning-leave-guard` при navigate и смене года |

Группировка строк (как в Каналах): шестерёнка «Настроить отчет» → «Сгруппировать отчет» (`none` / `clients` / `project_type`). По умолчанию без группировки. Выбор общий (`SharedProductFilters::GROUPING_KEY`). «По клиентам» - по `client_name`, «По типу клиенто-проекта» - по `department` (колонка типа первая). Строка «Итого» всегда видима: в первой ячейке название группы и стрелка, счётчик строк в соседних «Клиент» / «Клиенто-проект», остальное `-`, без сумм месяцев. При фильтре сайдбара - плоский вид (`isFlatGroupingView`).

Поведение:
- смена года и уход на другой продукт при несохранённых правках → «Сохранить» / «Выйти без сохранения» / отмена;
- фильтр сайдбара при открытом черновике сбрасывает черновик и перезагружает таблицу;
- чекбокс «Неактивные клиенто-проекты» (общий с Каналами, Статистикой и Отчётами, по умолчанию выкл.): в таблице только `is_active`; выбранный в сайдбаре клиенто-проект показывается и если неактивный;
- чекбокс «НДС»: для ключей `budget` / `cpl` / `cpc` (контекстная реклама) показ и ввод с НДС 22% (`VatRate`); в `project_plan_values` всегда сумма **без** НДС; при вводе с галочкой — ÷1,22 перед записью; визиты/лиды считаются по сырым значениям и не меняются при переключении; смена галочки — `skipRender` + `planning-vat-sync` и скелетон таблицы (`wire:target` включает `includeVat`, как на Каналах); при редактировании — тултип «НДС не учитывается» / «учитывая НДС»;
- денежный план (`budget` / `cpl` / `cpc`) на экране округляется до целых рублей, как план в Статистике (`PlanValueHelper`); в базе могут оставаться копейки после ввода с НДС; клик по ячейке без смены числа базу не перезаписывает;
- смена «Неактивные…» при открытом черновике сбрасывает черновик и перезагружает таблицу (как фильтр сайдбара);
- расчётные параметры (лиды/визиты и т.п.) не редактируются; форматы `integer` / `percent` округляются до целых при расчёте, вводе и отображении;
- для SEO + KPI «Трафик» в схеме есть «Конверсии».

Производительность смены года (если набор `project_id` в таблице не изменился):
- `applyYearChange()` загружает `tableData`, шлёт клиентское событие `planning-table-sync` и вызывает `skipRender()` — HTML таблицы в ответе Livewire не отдаётся;
- ячейки `planning.plan-value` и согласования читают новые значения из `$wire.tableData` родителя и обновляют Alpine-состояние;
- `wire:key` ячеек: `plan.{dataEpoch}.{row}.{month}` (год не входит) — remount только после discard (`dataEpoch++`);
- оверлей загрузки: `wire:loading` + `x-planning.table-skeleton` поверх таблицы; на сам year-picker не вешать `wire:loading.class` — иначе Alpine-цифра года затирается.
- стопка параметров в одной ячейке (`Параметр`, месяцы) в Планировании: минимум высоты на `tr` (`h-px`), у `td` со стопкой - `h-full`, внутри сетка `h-full auto-rows-fr`. Не ставить `h-1` на `td`: в Firefox процент высоты считается от 4px, подписи сжимаются в ноль и наезжают. Подсветка согласованного квартала стоит на самом `td` (`bg-primary`): у внутреннего блока Firefox не применяет `height: 100%`, и синий прямоугольник остаётся по высоте галочки с датой.
- Статистика: `h-px` на `tr` внешней таблицы не использовать - Firefox сужает колонки (KPI, логин) по короткому заголовку. Стопки (`Параметр` / `План` / `Факт` / прогноз / итог) - вложенная таблица, у каждой строки `height: 44px` на `tr`. Высота на `div` внутри ячейки в Firefox не держится, линии между днями разъезжаются. Логин - `whitespace-nowrap`.

## Тестирование

- **Unit-тесты** для доменной логики в `tests/Unit/Domain/`
- **Feature-тесты** для прикладной логики в `tests/Feature/Application/`
- **Интеграционные тесты** в `tests/Feature/Integration/`
- Feature-тесты с БД используют `DatabaseTransactions` (откат данных, схема и seed staging не трогаются).
- `RefreshDatabase` / `migrate:fresh` блокируются в `tests/TestCase.php` через `PreventsDestructiveDatabaseRefresh`, если не задан `CASINI_ALLOW_DB_REFRESH=true` **и** имя БД не оканчивается на `_test`. БД `casini` всегда защищена.
- После деплоя на staging: `bash scripts/staging-smoke.sh`.
- После `php artisan` / `composer` от root: `bash scripts/staging-fix-permissions.sh` (права `storage/` и `bootstrap/cache/` для `www-data`).
- После wipe БД / пустых модалок интеграций: `bash scripts/staging-reseed-reference.sh` (справочники без пересоздания users).

## Справочники staging (reference data)

Список типов интеграций в UI клиенто-проекта читается из таблицы `integrations` (`IntegrationService::getIntegrations()`), не из blade-файлов. Ожидается ≥ 9 записей (`IntegrationSeeder`: 1С ×3, Битрикс24, Yandex Search API, Google Sheets, Яндекс.Директ, Яндекс.Метрика, Callibri). Мегаплан из справочника убран (отложен).

Другие обязательные справочники: `products`, `product_notifications`, `rates`, `tooltips`, `search_engines`, агентство (`AgencySettingsTableSeeder`).

### ID агентства

Номер виден в интерфейсе, поэтому он случайный, а не счётчик с 1: по порядковому номеру легко посчитать, сколько агентств пользуются продуктом, и перебирать их по порядку. Проверку прав это не заменяет.

| Правило | Значение |
|---|---|
| При создании | `AgencyIdGenerator` выдаёт случайное **4-значное** число `1000–9999` (`AgencyRepository::createAgency`) |
| Уникальность | до 50 случайных попыток при совпадении; затем первый свободный номер в диапазоне. Ошибка только если все 9000 номеров заняты |
| БД | `agencies.id` без `AUTO_INCREMENT`; `Agency::$incrementing = false` |
| Существующие | не перегенерируются (legacy `id=1` для «СайтАктив» в сидерах) |
| UI | поле «ID агентства» и переключатель `№{id}` читают `agencies.id` |

Сидер `IntegrationSeeder` / `ProductSeeder` / `TooltipSeeder` / `ProductNotificationSeeder` — идемпотентны (`updateOrInsert` по `code`). Восстановление: `scripts/staging-reseed-reference.sh`. Smoke проверяет `integrations.count > 0`.

## Livewire compiler cache и права storage

Livewire 4 компилирует multi-file components (MFC) в `storage/framework/views/livewire/` (`classes/`, `views/` и т.д.). Запись идёт через `File::replace()` → `tempnam()` в том же каталоге.

Если каталог создан от `root` (типично после `php artisan test` / `optimize` от root на staging), PHP-FPM (`www-data`) не может писать → PHP 8.3 бросает `ErrorException: tempnam(): file created in the system's temporary directory` на страницах вроде `/system-settings/dictionaries`.

Исправление: `bash scripts/staging-fix-permissions.sh --clear`. Профилактика: runtime-artisan только как `sudo -u www-data php artisan ...`.

Фото пользователей и логотипы агентства отдаются по URL `/storage/...` через симлинк `public/storage` → `storage/app/public`. Без `php artisan storage:link` браузер получает 403/битую картинку при живом файле на диске. Smoke: `scripts/staging-smoke.sh` проверяет наличие симлинка.

Загрузка фото (Livewire temporary upload): PHP-FPM `upload_max_filesize` должен быть не меньше лимита в форме (подсказка «До 2 Мб», правило `max:2048`). На staging выставлено `upload_max_filesize=8M` при `post_max_size=8M`. При заниженном лимите PHP пользователь видит «Не удалось загрузить файл…», а не сообщение о размере. Общий временный приём Livewire пускает файл до 12 Мб, поэтому форма сама отсекает фото больше 2 Мб в момент выбора (`guardPhoto`) и при сохранении. Текст ошибки: «Можно загружать фото не больше 2 Мб». В `lang/ru/validation.php` у `min` и `max` должны оставаться ключи `string` и `file`, иначе вместо фразы на экране появляется сырой ключ `validation.min.string` или `validation.max.file`.

## Уведомления пользователя

В форме пользователя один ползунок «Уведомления» (по умолчанию включен). Он пишет одно и то же значение в `users.enable_notifications` и `users.enable_important_notifications`.

Если ползунок выключен, колокольчик не копит непрочитанное: уже лежащие записи помечаются прочитанными при сохранении пользователя, а новые (`NotificationRepository::create`) сразу получают `read_at`. Получатели проектных уведомлений при этом не отсекаются.

## Авторизация

- Livewire-страница: `resources/views/pages/auth/login/`.
- Логика входа: `App\Services\Auth\LoginService` — поиск по `login` или `email` (case-insensitive), проверка пароля, проверка статуса, затем `Auth::login`.
- Статусы учётки (`App\Enums\UserAccountStatus`) на базе `is_active` + `email_verified_at` (отдельной колонки статуса в БД нет):
  - **Активен** (`is_active=true`) — вход разрешён;
  - **Неактивен** (`is_active=false`, `email_verified_at` задан) — вход запрещён, сообщение `auth.inactive`;
  - **Подтвердить email** (`is_active=false`, `email_verified_at=null`) — вход запрещён, сообщение `auth.pending_email`, на форме входа ссылка «Повторно выслать письмо» (`LoginService::resendVerificationEmail`, письмо `VerifyRegistrationMail`, throttle 3/10 мин).
- Чтение статуса: `User::accountStatus()` / `User::statusFromFlags()` (и `UserData::accountStatus()` в списке). Запись из формы: `User::persistenceForAccountStatus()`. При создании пользователя пароль не задаётся: кнопка «Создать и отправить инструкции на email» создаёт учётку в статусе «Подтвердить email» и отправляет письмо со ссылкой на 7 дней (`UserInvitationService`, страница `invitation.accept`). По ссылке человек задаёт пароль, после этого учётка становится активной и почта считается подтверждённой. Поле статуса на создании заблокировано и показывает этот служебный статус. В карточке уже существующего пользователя в списке только «Активен» и «Неактивен». «Подтвердить email» в этот список выбрать нельзя. Правило формы пускает его только для новой учётки и для пользователя, у которого он уже стоит.
- Middleware `App\Http\Middleware\EnsureUserIsActive` в группе `web`: если сессия есть, а `is_active=false` — logout, invalidate session, redirect на login с flash `inactive` или `pending_email`.
- Staging lockdown (`STAGING_LOGIN_LOCKDOWN`, по умолчанию выкл.): на test.casini.ru можно оставить вход только для `STAGING_LOGIN_ALLOWED_USER_IDS` (обычно `1`). Проверка в `LoginService` после пароля/статуса и в middleware `EnsureStagingLoginAllowed` для уже открытых сессий. На форме входа баннер `staging_lockdown` и ссылка на `STAGING_LOGIN_PRODUCTION_URL` (по умолчанию `https://casini.ru/login`). На проде флаг не включать.
- Переводы: `lang/ru/auth.php` (`failed`, `inactive`, `pending_email`, `staging_lockdown`, `staging_lockdown_link`, `verification_resent`, `verification_resend_throttle`).
- Пароли: в Eloquent передаётся plain-text; cast `password => hashed` в `User` хеширует при сохранении. Не вызывать `Hash::make` / `bcrypt` перед записью в модель.

## Форма клиенто-проекта: помощники

Несколько помощников проекта хранятся в pivot-таблице `project_assistant` (`project_id`, `user_id`, уникальная пара). Связь: `Project::assistants()` → `belongsToMany(User)`. Синхронизация при сохранении — `ProjectService::updateOrCreateProject` через `assistantIds` в `ProjectData`.

Списки «Специалист» / «Помощник» в форме показывают всех пользователей агентства (`UserService::getByAgency`), подпись `Имя Фамилия (должность)`. Проверка прав редактирования формы временно всегда разрешена; полноценный read-only UI — после merge `feature/roles-permissions`.

## Форма клиенто-проекта: схема расчёта параметров

Блок «Настройка параметров» → «Схема расчета параметра» собирается автоматически сервисом `App\Services\ClientProject\ParameterCalculationSchemeBuilder` из **включённых** интеграций проекта (`integrationSettings` с `isEnabled = true`).

| KPI / тип | Параметры | Источники |
|---|---|---|
| Контекст + Traffic | CPC, бюджет, визиты | Яндекс Директ (расходы / клики) |
| Контекст + Leads | CPL, бюджет, лиды | Директ (расходы); Callibri ЕЖЛ и/или Метрика (цели UTM; цели «Поисковые системы» - этап 3) |
| SEO + Positions | % в топ 10, конверсии | Yandex Search API; схема в коде ещё пишет «цели Поисковые системы», в UI этот отчёт Метрики доступен только для Контекста |
| SEO + Traffic | объём визитов, конверсии | Метрика (переходы «Поисковые системы»); цели в UI - только для Контекста |

**Видимость интеграций в карточке** (`hiddenIntegrationCodes` в форме клиенто-проекта):

| Тип / KPI | Не показываем |
|---|---|
| Контекст (любой KPI) | `yandex_search_api` |
| Контекст + Traffic | ещё `yandex_metrika`, `callibri` |
| SEO (любой KPI) | `yandex_direct` |

Скрытые интеграции не открываются из UI. Если уже были включены - при сохранении проекта `is_enabled = false`, настройки не стираем. Если в блоке («Аналитика» / «Инструменты») список пуст, кнопка «Добавить интеграцию» disabled с тултипом «Нет доступных интеграций для этого типа клиенто-проекта и KPI».

**Yandex Search API не влияет** на CPL, рекламный бюджет и лиды. Если для параметра нет подходящей интеграции - текст `Не настроено`. Длинные схемы обрезаются с `…`, полный текст в `title`.

Пересчёт на форме сразу после `setIntegrationSettings` / `removeIntegration` / `setIntegrationEnabled` / OAuth Директа (без сохранения всей формы).

## Интеграция Яндекс.Директ (настройки клиенто-проекта)

### Переменные окружения (OAuth)

| Переменная | Назначение |
|------------|------------|
| `YANDEX_DIRECT_CLIENT_ID` | Client ID OAuth-приложения Яндекса |
| `YANDEX_DIRECT_CLIENT_SECRET` | Client Secret |
| `YANDEX_DIRECT_REDIRECT_URI` | Callback URL, должен **буквально** совпадать с URI в консоли OAuth (напр. `https://test.casini.ru/yandex-direct/callback`) |

Если `YANDEX_DIRECT_CLIENT_ID` или `YANDEX_DIRECT_CLIENT_SECRET` пусты, при включении синхронизации Яндекс OAuth отвечает **400** («Отсутствует обязательный параметр client_id»). В UI модалка показывает предупреждение; `prepareYandexDirectOAuth()` возвращает `error` без URL.

Проверка на сервере:

```bash
php artisan config:clear
php artisan tinker --execute="echo config('services.yandex_direct.client_id') ? 'OK' : 'EMPTY';"
```

### OAuth popup

1. В модалке пользователь включает «Синхронизация» → Livewire `prepareYandexDirectOAuth($popup)` генерирует UUID `cache_data_id`, сохраняет черновик в Cache (`integration_data_{uuid}`) и возвращает `{ url, cache_data_id }`.
2. Alpine:
   - обычный браузер — открывает **один** popup (`window.open`);
   - Cursor/Electron/iframe или заблокированный popup — **redirect** (`window.location`, `popup=0`).
3. Authorize URL всегда с **`force_confirm=yes`** — Яндекс показывает выбор аккаунта и подтверждение доступа (без silent auth).
4. Pending-сессия хранится в **`localStorage`** (`casini_yandex_direct_oauth`); popup-complete дополнительно пишет `casini_yandex_direct_oauth_done` **с тем же** `cacheDataId`. Coordinator применяет DONE только если он совпадает с pending; при новом старте DONE сбрасывается.
5. Callback (`YandexDirectOAuthController`):
   - `popup=1`: Cache `yandex_direct_oauth_result_{id}` + view `oauth/yandex-direct-popup-complete` (BroadcastChannel + postMessage + localStorage);
   - `popup=0`: redirect на форму проекта со `state` + `open_integration=yandex_direct` (модалка открывается в `mount`). **`client_login` не заполняется** — выбор вручную.
6. Координатор в layout `system-settings` (`x-scripts.yandex-direct-oauth-coordinator`): BroadcastChannel / postMessage / `storage` / polling → `Livewire.getByName(...).finalize|apply…` или `Livewire.dispatchTo('yandex-direct-oauth-received')`.
7. После apply: `$integrationModalBodyRevision++`, серверный `loadYandexDirectLogins`, browser-event `yandex-direct-oauth-applied` (Alpine обновляет token + loginOptions **без** автовыбора login), `wire:key` remount, `modal-show`.

**UI логинов:** inline Alpine-select в модалке (тот же `x-data`, без `parentOptionsKey`). Пользователь обязан выбрать Client-Login вручную.

**Morph / Alpine:** тело модалки Директа с `wire:ignore` для OAuth-start; после apply смена `wire:key` (+ revision) даёт свежий UI.

### Общая модалка интеграций (remount)

Одна модалка [`integration-settings-modal`](resources/views/components/project-form/integration-settings-modal.blade.php) для Callibri, Яндекс.Директ, Yandex Search API и Яндекс Метрики.

| Механизм | Назначение |
|----------|------------|
| `$integrationModalBodyRevision` | Счётчик remount; `++` в `selectIntegration()` и при apply OAuth Директа (аналогично — при apply других OAuth-интеграций) |
| `wire:key` на обёртке body | `integration.code` + id + hash settings + revision — **без** `wire:ignore` на обёртке |
| `wire:key` на обёртке sidebar | `integration.code` + revision |

**Правило для новых интеграций:** body = `project-form.{kebab-code}-integration-modal-body` + sidebar. Если нужен `wire:ignore` (Alpine/OAuth) — только на **внутреннем** корне body, не на обёртке с `wire:key`. Иначе при переключении интеграций тело «залипает» на предыдущей.

**Callback errors:** при `invalid_grant` popup показывает сообщение и шлёт error через BroadcastChannel / `postMessage({ type: 'yandex-direct-oauth-error' })`.

### Список логинов

**Base URL API (JSON):** `https://api.direct.yandex.com/json/v5/` (sandbox: `https://api-sandbox.direct.yandex.com/json/v5/`). Legacy `…/v5/json/` и `…/v5/` нормализуются в `YandexDirectService::normalizeDirectApiBaseUrl()`.

Для OAuth с **реальными** аккаунтами (staging/prod) нужны `YANDEX_DIRECT_USE_SANDBOX=false` и prod `YANDEX_DIRECT_API_URL=…/json/v5/` — sandbox API не отдаёт клиентов реального агентства.

`YandexDirectService::resolveClientLogins($token)` (используется из `loadYandexDirectLogins`; `listClientLogins` — обёртка только над `logins`):

1. POST `agencyclients` **без** `Client-Login`: `SelectionCriteria.Archived=NO`, `FieldNames: Login, ClientInfo`, пагинация `Page.Limit=10000` / `Offset` ← `result.LimitedBy` — дочерние логины клиентов агентства.
2. Если список непустой — отдаём его (дедуп по Login, сортировка по ClientInfo/Login).
3. Иначе POST `clients` (Type, Login):
   - `Type=AGENCY` — **без** fallback на OAuth-логин; ошибка «не удалось получить список клиентов агентства» (или «нет активных клиентов», если AgencyClients вернул пустой успех).
   - иначе — Login из Clients.get.
4. Если Clients.get вернул Type ≠ AGENCY без Login — fallback `login.yandex.ru/info` → один логин (прямой рекламодатель).
5. Если **оба** AgencyClients и Clients недоступны (HTTP/ошибка) — ошибка про `YANDEX_DIRECT_*_API_URL` / sandbox, **без** OAuth-логина.

Вызов при apply OAuth и при `init()`/`loadLogins()` модалки. `client_login` пользователь выбирает вручную.

### UI ошибок и удаление

- Баннер ошибки (`oauthError` / `loginsError`) — под заголовком модалки, стиль как info-блок Callibri, цвет `#FF7373`.
- При ошибке: ползунок «Синхронизация» и рамка select «Логин» — CSS-классы `yd-direct-error-toggle` / `yd-direct-error-login` (токены `--color-integration-error*` в `app.css`, не Tailwind arbitrary).
- После успешного `loadLogins` ошибки сбрасываются.
- «Удалить интеграцию» (`titleActions`) видна, если есть `oauth_token` **или** `client_login` **или** `is_enabled` (не только полностью настроенная интеграция).

### OAuth-профиль Яндекс ID

После OAuth в settings сохраняется профиль **Passport-аккаунта** (кто нажал «Разрешить»), отдельно от `client_login` (рекламодатель в Директе):

**OAuth scope в redirect** (`YandexDirectOAuthController::redirect`): `login:info`, `login:avatar`, `direct:api`. Право должно быть включено в консоли OAuth-приложения; в URL авторизации scope **обязательно** запрашивать явно — иначе токен не содержит нужных полей в `login.yandex.ru/info`. Почту и телефон не запрашиваем (`login:email` / `login:phone`) — иначе Яндекс отвечает `invalid_scope`. Для аватарки критичен `login:avatar` (`default_avatar_id`); для имени — `login:info` (`display_name`). После смены scope интеграции с уже выданным токеном нужен повторный OAuth.

| Ключ | Назначение |
|------|------------|
| `oauth_yandex_user_id` | ID пользователя Яндекса (`login.yandex.ru/info` → `id`) |
| `oauth_yandex_login` | Логин Яндекса |
| `oauth_yandex_display_name` | Отображаемое имя |
| `oauth_yandex_avatar_url` | URL аватарки (`default_avatar_id` → `avatars.yandex.net/get-yapic/…/islands-200`) |

Источник: `YandexDirectService::fetchOauthUserProfile()` при callback и `loadYandexDirectOAuthProfile()` для backfill старых интеграций (в т.ч. при битом avatar URL с `%2F`).

**UI карточки:** стиль info-блока Callibri (`border-primary bg-blue-50`); строка `@логин` показывается только если `display_name` задан и отличается от login; кнопка «Выбрать другую учетную запись» вызывает повторный OAuth (`force_confirm=yes`) без выключения синхронизации.

**Avatar URL:** `https://avatars.yandex.net/get-yapic/{default_avatar_id}/islands-200` — slash в `default_avatar_id` **не** кодируется (`rawurlencode` давал 404).

Legacy `account_id` (раньше ошибочно писался `client_id` OAuth-приложения) не используется для UI.

### Settings (snake_case)

| Ключ | Назначение |
|------|------------|
| `client_login` | Client-Login для API Директа |
| `oauth_token` / `refresh_token` / `token_expires_at` | OAuth |
| `oauth_yandex_*` | профиль Яндекс ID (см. выше) |
| `sync_enabled_at` | дата включения синхронизации (`Y-m-d`) |

Чтение поддерживает legacy camelCase (`clientLogin`, `encryptedOauthToken`).

## Интеграция Яндекс Метрики (настройки клиенто-проекта, этап 1)

Модалка в карточке «Аналитика». Для клиенто-проекта «Контекстная реклама» с KPI «Трафик» карточка Метрики в UI не предлагается (вместе с Callibri). На этапе 1 сохраняются настройки и OAuth. Разбор фильтров в параметр API - этап 2 (ниже). Съём отчёта «Поисковые системы / цели» - этап 3.

### Переменные окружения (OAuth)

| Переменная | Назначение |
|------------|------------|
| `YANDEX_METRIKA_CLIENT_ID` | Client ID OAuth-приложения Яндекса (отдельное от Директа) |
| `YANDEX_METRIKA_CLIENT_SECRET` | Client Secret |
| `YANDEX_METRIKA_REDIRECT_URI` | Callback, должен совпадать с URI в консоли (напр. `https://test.casini.ru/yandex-metrika/callback`) |

Токен Директа для Метрики не подходит: разные приложения и scope. Аккаунт Яндекса может быть тем же.

Если `CLIENT_ID` / `CLIENT_SECRET` пусты, `prepareYandexMetrikaOAuth()` возвращает `error` без URL; popup показывает «не настроена на сервере».

### OAuth popup

Тот же контур, что у Директа, но отдельные ключи Cache / localStorage / BroadcastChannel:

1. Ползунок «Синхронизация» → Livewire `prepareYandexMetrikaOAuth($popup)` → UUID `cache_data_id`, черновик в `integration_data_{uuid}`, URL `yandex-metrika.auth`.
2. Alpine: popup или redirect (Cursor/Electron/iframe).
3. Authorize URL: `force_confirm=yes`, scope `login:info login:avatar metrika:read`.
4. Callback (`YandexMetrikaAuthController`) **не пишет в БД**. `popup=1`: Cache `yandex_metrika_oauth_result_{id}` + view popup-complete. `popup=0`: redirect на форму со `open_integration=yandex_metrika`. **`counter_id` не заполняется** — выбор вручную.
5. Coordinator в layout `system-settings` (`x-scripts.yandex-metrika-oauth-coordinator`).
6. После apply: список счётчиков `GET management/v1/counters`, событие `yandex-metrika-oauth-applied`.

**UI счётчика:** `{id} ({домен})`. Поле disabled, пока нет OAuth-токена.

### Settings (snake_case)

| Ключ | Назначение | По умолчанию |
|------|------------|--------------|
| `oauth_token` / `refresh_token` / `token_expires_at` | OAuth | — |
| `oauth_yandex_*` | профиль Яндекс ID | — |
| `sync_enabled_at` | дата включения синхронизации | — |
| `counter_id` / `counter_domain` | выбранный счётчик | — |
| `counter_time_zone` | IANA-пояс счётчика (`time_zone_name` из Management API) | — |
| `attribution_model` | значение из справочника `AttributionModel` (в API — `trim`) | `automatic` |
| `data_mode` | `without_robots` / `with_robots` | `without_robots` |
| `filters.entry_page` | текст фильтра страницы входа (`!` = исключение) | `null` |
| `filters.last_search_phrase` | последняя значимая поисковая фраза | `null` |
| `filters.geo` | география | `null` |
| `reports.*` | какие отчёты подтягивать | все `false` |
| `goals` | ID выбранных целей счётчика | `[]` |
| `goals_metric` | При сохранении записывается `goal_reaches` (Достижения цели). Съём всегда использует достижения, в том числе при старом `target_visits`. История обновляется при повторном съёме периода. | `goal_reaches` |
| `search_engines_all` | режим «Все поисковые системы» для отчёта «Переходы» | `true` |
| `search_engines` | root-ID выбранных ПС (`yandex`, `google`…) при `search_engines_all=false` | `[]` |
| `search_queries_minus` | минус-фразы для отчёта «Поисковые запросы» (каждая с новой строки) | `''` |
| `visits_metric` | `visits` (Визиты) или `users` (Посетители) для отчётов «Переходы» | `visits` |

Ключи `reports`: `goals_search_engines`, `goals_utm`, `goals_conversions`, `goals_direct_summary`, `visits_search_engines`, `visits_search_queries`, `visits_geo`. На экране галочек нет: пакет включает Касини при сохранении по типу проекта ([`YandexMetrikaIntegrationSettingsData::reportsPackageFor`](app/Data/IntegrationSettings/YandexMetrikaIntegrationSettingsData.php)).

| Тип проекта | Пакет `reports.*` |
|-------------|-------------------|
| `context_ad` | `goals_utm`, `goals_conversions`, `goals_direct_summary` |
| `seo_promotion` | `goals_search_engines`, `visits_search_engines`, `visits_search_queries`, `visits_geo` |

Дополнительно для контекста: `goals_count_source` = `utm` (по умолчанию) или `direct_summary`. Это источник числа целей в «Общей статистике» и «Статистике по обращениям»: UTM раскладывается по `utm_campaign` = `campaign_id` Директа; «Директ, сводка» - из `yandex_metrika_goal_direct_campaigns` (стыковка сначала по номеру кампании, затем по точному названию; несовпавшее в общей статистике - строка «Без кампании»). Если разреза по кампаниям нет, а месячная сводка есть, итог общей статистики берётся из сводки без разреза. Старые проекты без ключа: если был включён только `goals_direct_summary`, источник `direct_summary`, иначе `utm`. Для любого пакета целей нужны выбранные `goals`.

### Фильтры в запросах к API (этап 2)

Текст из модалки собирает [`YandexMetrikaFiltersBuilder`](src/Domain/YandexMetrika/YandexMetrikaFiltersBuilder.php) в параметр `filters` Reporting API. Пустое поле (или фильтр не добавляли) в запрос не попадает. [`YandexMetrikaService::getVisitsReport()`](app/Services/YandexMetrikaService.php) и `getGoalAchievements()` подставляют эту строку автоматически.

Правила как в тултипе модалки: каждое условие с новой строки; `!` в начале строки — отрицание (НЕ); утверждения внутри одного поля соединяются через **ИЛИ**; отрицания — через **И**; разные поля и «Без роботов» — через **И**.

| Поле | Группировка API |
|------|-----------------|
| `filters.entry_page` | `ym:s:startURL` |
| `filters.last_search_phrase` | `ym:s:<attribution>SearchPhrase` (под выбранную модель атрибуции) |
| `filters.geo` | `ym:s:regionCityName` **или** `ym:s:regionCountryName` **или** `ym:s:regionAreaName` (чтобы сработали и город, и страна) |
| `data_mode=without_robots` | `ym:s:isRobot=='No'` |
| `data_mode=with_robots` | кусок про роботов не добавляется |

Операторы: если в тексте есть `*` (как `!*promo*` / `!*кейс*`) — шаблон `=*` / `!*`; если звёздочек нет для страницы входа (как `catalog`) и географии — «содержит» `=@` / `!@`. **Исключения с точным сравнением (`==` / `!=`):** полный URL страницы входа (`http://…` / `https://…`); поисковая фраза без `*` — как сегмент «Поисковая фраза совпадает / не совпадает» в Метрике (иначе `!ммк метиз` через «не содержит» занижает итог).

Пример страницы входа `catalog` + `store` + `!*promo*`:

`(ym:s:startURL=@'catalog' OR ym:s:startURL=@'store') AND ym:s:startURL!*'*promo*'`

### Часовой пояс в запросах к API

Callibri отдаёт каждое обращение с временем в UTC — Касини переводит его в пояс агентства и решает, в какой день оно попало. Reporting API Метрики считает сразу по календарным дням (`date1` / `date2`). Если не передать `timezone`, Метрика берёт **пояс счётчика** (часто Москва), и сутки в Касини могут разъехаться с интерфейсом Метрики.

Поэтому [`YandexMetrikaService`](app/Services/YandexMetrikaService.php) передаёт параметр `timezone` (`±hh:mm` из пояса агентства) **только если** смещение агентства отличается от пояса счётчика (`counter_time_zone`). Если пояса совпадают (например оба Екатеринбург `+05:00`) или пояс счётчика ещё не сохранён — параметр не шлём, API сам берёт пояс счётчика. Плюс в query кодируется как `%2B` (`PHP_QUERY_RFC3986`), иначе `+05:00` превратится в пробел.

Чтобы цифры совпали с интерфейсом Метрики, пояс агентства должен совпадать с поясом счётчика — об этом напоминает синий блок в модалке (как у Callibri).

## Интеграция Яндекс Метрики (этап 3.1: цели «Поисковые системы»)

Первый отчёт этапа 3.

### UI

Если выбран `goals_search_engines` (и тип проекта — SEO-продвижение):

Поля этапа 3 вставляются сразу после первого отчёта, остальные шесть отчётов идут ниже. Чекбоксы отчётов справа от названия.

1. «Выберите цели, по которым хотите получать статистику» — чекбоксы `{название} (№{номер})` в рамке, видно 4 строки, остальные за скроллом. Список грузит Livewire `loadYandexMetrikaGoals()` (`GET management/v1/counter/{id}/goals`).
2. Цели считаются по метрике «Достижения цели».
3. Ссылка «Проверить работу интеграции» (без стрелки и без кнопки «Проверить») открывает поля: дата (`ДД.ММ.ГГ`) и disabled «Количество достижений цели». Запрос уходит при выборе даты. Livewire: `testYandexMetrikaGoalsSearchEnginesIntegration()`.

Сохранить без выбранных целей нельзя (`canSave` + серверная проверка в `setIntegrationSettings`).

### API

[`YandexMetrikaService::fetchSearchEnginesGoalsStats()`](app/Services/YandexMetrikaService.php) запрашивает Reporting API `stat/v1/data` как отчёт [«Поисковые системы»](https://yandex.ru/support/metrica/ru/sources/search-engines.html) / preset `search_engines`:

- группировка: `ym:s:<attribution>SearchEngineRoot,ym:s:date` (по дням; длинный период режется по календарным месяцам);
- фильтр источника: `ym:s:<attribution>TrafficSource=='organic'`;
- метрики: `ym:s:goal{ID}reaches` по выбранным целям;
- фильтры этапа 2, timezone и `attribution` — как обычно.

Названия ПС нормализуются в `yandex` / `google` / `other` (enum [`YandexMetrikaSearchEngine`](app/Enums/YandexMetrikaSearchEngine.php)). Проверка за день суммирует все строки.

### Ночной съём

Ночью отчёт снимает collector `yandex_metrika` (раздел «Ночной съём интеграций»). Ручной запуск по всем проектам: команда `metrika:sync goals_search_engines`:

- проекты с включённой Метрикой, `reports.goals_search_engines`, токеном, счётчиком, целями и `sync_enabled_at`;
- период: ночью с 1-го числа месяца вчерашней даты по вчера (не раньше месяца `sync_enabled_at`); ручная команда: с начала месяца `sync_enabled_at` по сегодня;
- запись в `yandex_metrika_search_engines_stats.conversions` по дням (колонка `month` = календарный день) без затирания `visits`; перед записью конверсии в диапазоне обнуляются;
- отдельно в `yandex_metrika_search_engine_goals` каждая выбранная цель по Яндексу и Google за каждый месяц съёма (дни складываются), в том числе с нулём. Название цели берётся из `getGoals()` в момент съёма, иначе «Цель {id}».

В Word список целей: `{{ym.goals_yandex.name}}` / `{{ym.goals_yandex.value}}` и `{{ym.goals_google.name}}` / `{{ym.goals_google.value}}` в одной строке таблицы (копируется целиком). Итог ниже: `{{ym.goals_yandex.total}}` и `{{ym.goals_google.total}}`. Месяц в шапке: `{{period_month}}`. В списке только цели, отмеченные в интеграции. Живые таблицы `{{ym.table.goals_search_engines}}`, `.yandex` и `.google` остаются.

Ошибка по одному проекту не останавливает остальные.

## Интеграция Яндекс Метрики (этап 3.2: цели «UTM-метки»)

Второй отчёт этапа 3. UI, API и ночной съём — по шаблону этапа 3.1.

### Дополнительные ключи settings

| Ключ | Значения | По умолчанию |
|------|----------|--------------|
| `utm_filter_mode` | `source` / `medium` / `campaign` | `source` |
| `utm_source` | строка (значения через запятую) | `''` |
| `utm_medium` | строка | `''` |
| `utm_campaign` | строка | `''` |

`goals` и `goals_metric` общие для всех четырёх источников целей (exclusive-логика в Alpine — одновременно включён только один).

### UI

При включённом `goals_utm` блок обёрнут рамкой (`border-primary/30`) с полями:

1. «Выберите цели…» — общий список с `goals_search_engines`.
2. Цели считаются по метрике «Достижения цели».
3. «С каких UTM-меток…» — выпадающий список: `source` (default), `medium`, `campaign`.
4. Условное текстовое поле «Какие цели забираем с меткой UTM_*?» с тултипом.
5. «Проверить работу интеграции» — по шаблону Callibri. Livewire: `testYandexMetrikaGoalsUtmIntegration()`.

Сохранить без целей нельзя (`canSave` + серверная валидация).

### API

[`YandexMetrikaService::fetchUtmGoalsStats()`](app/Services/YandexMetrikaService.php):

- как отчёт [«Метки UTM»](https://yandex.ru/support/metrica/ru/reports/tags-utm.html) / preset `tags_u_t_m`;
- группировка всегда: `ym:s:<attribution>UTMSource,ym:s:<attribution>UTMCampaign,ym:s:date` — в строку БД пишутся оба поля (`utm_source` и `utm_campaign`);
- фильтр UTM (`utm_filter_mode` / значение) строит [`YandexMetrikaUtmFilterBuilder`](src/Domain/YandexMetrika/YandexMetrikaUtmFilterBuilder.php) и отсекает лишние визиты, но не затирает второе поле: пустое поле → «не пусто» на измерении фильтра, значения через запятую → OR с `=@` / `=*`;
- метрики: `ym:s:goal{ID}reaches`;
- фильтры этапа 2, timezone, attribution — как обычно.

### Ночной съём

Ночью отчёт снимает collector `yandex_metrika` (раздел «Ночной съём интеграций»). Ручной запуск по всем проектам: команда `metrika:sync goals_utm`:

- условия: `is_enabled`, `reports.goals_utm`, токен, счётчик, цели, `sync_enabled_at`;
- стратегия: удаляет старые строки за период и вставляет свежие в `yandex_metrika_goal_utms`.

## Интеграция Яндекс Метрики (этап 3.3: цели «Конверсии»)

Третий отчёт этапа 3. UI, API и ночной съём — по шаблону этапа 3.1.

### Ключи settings

Новых ключей нет. Используются общие `goals` и `goals_metric`.

`goals_conversions` **без** ограничения по типу проекта (в отличие от `goals_search_engines`).

### UI

При включённом `goals_conversions` блок обёрнут рамкой (`border-primary/30`) с полями:

1. «Выберите цели…» — общий список с `goals_search_engines` и `goals_utm`.
2. Цели считаются по метрике «Достижения цели».
3. «Проверить работу интеграции» — по шаблону Callibri. Livewire: `testYandexMetrikaGoalsConversionsIntegration()`.

Сохранить без целей нельзя (`canSave` + серверная валидация).

### API

[`YandexMetrikaService::fetchConversionsGoalsStats()`](app/Services/YandexMetrikaService.php):

- группировка: `ym:s:goal` (один месяц) или `ym:s:goal,ym:s:month` (несколько месяцев) — как preset `conversion` ([отчёт «Конверсии»](https://yandex.ru/support/metrica/ru/reports/conversion.html));
- метрики: `ym:s:goal{ID}reaches` по выбранным целям;
- атрибуция на итог цели не влияет (проверено: automatic/lastsign/last/first дают одно число);
- в ответе оставляем только строки с `dimensions[0].id` из выбранных целей;
- имя цели из `dimensions[0].name`;
- фильтры этапа 2, timezone, attribution — как обычно.

### Ночной съём

Ночью отчёт снимает collector `yandex_metrika` (раздел «Ночной съём интеграций»). Ручной запуск по всем проектам: команда `metrika:sync goals_conversions`:

- условия: `is_enabled`, `reports.goals_conversions`, токен, счётчик, цели, `sync_enabled_at`;
- стратегия: upsert по unique `(project_id, goal_name, month)` в `yandex_metrika_goal_conversions`.

## Интеграция Яндекс Метрики (этап 3.4: цели «Директ, сводка»)

Четвёртый отчёт этапа 3. UI, API и ночной съём — по шаблону этапа 3.3 (Конверсии).

### Ограничение по типу проекта

`goals_direct_summary` доступен только для типа «Контекстная реклама» (`context_ad`). Реализовано через `$contextOnlyGoalReportKeys` — зеркало `$seoOnlyGoalReportKeys` для SEO.

### Ключи settings

Новых ключей нет. Используются общие `goals` и `goals_metric`.

### UI

При включённом `goals_direct_summary` блок обёрнут рамкой (`border-primary/30`) с полями:

1. «Выберите цели…» — общий список.
2. Цели считаются по метрике «Достижения цели».
3. «Проверить работу интеграции» — по шаблону Callibri. Livewire: `testYandexMetrikaGoalsDirectSummaryIntegration()`.

Сохранить без целей нельзя (`canSave` + серверная валидация `$needsGoals`).

### API

[`YandexMetrikaService::fetchDirectSummaryGoalsStats()`](app/Services/YandexMetrikaService.php):

- группировка: `ym:s:goal,ym:s:date` (по дням; длинный период режется по календарным месяцам);
- метрики: `ym:s:goal{ID}reaches` по выбранным целям;
- сегмент как у отчёта [«Директ, сводка»](https://yandex.ru/support/metrica/ru/sources/direct-summary.html) / preset `sources_direct_summary`: фильтр `ym:s:<attribution>DirectClickOrder!n` (учтенный клик Директа / yclid), не `AdvEngine`;
- в ответе оставляем только строки с `dimensions[0].id` из выбранных целей (API в разрезе `ym:s:goal` может отдать чужие цели);
- имя цели из `dimensions[0].name`;
- фильтры этапа 2, timezone, attribution — как обычно.

### Ночной съём

Ночью отчёт снимает collector `yandex_metrika` (раздел «Ночной съём интеграций»). Ручной запуск по всем проектам: команда `metrika:sync goals_direct_summary`:

- условия: `is_enabled`, `reports.goals_direct_summary`, токен, счётчик, цели, `sync_enabled_at`;
- стратегия: сначала оба ответа API (`fetchDirectSummaryGoalsStats` и `fetchDirectSummaryGoalsByCampaignStats`); ошибка API **не** трогает БД; при успехе (в том числе пустом) одна транзакция: удалить дневные строки (`grain=day`) в диапазоне, затем upsert сводки и кампаний;
- unique сводки: `(project_id, goal_name, month, grain)`; колонка `month` = календарный день; `grain` = `day` (новые) или `month` (старые месячные итоги);
- дополнительно: разрез по кампании Директа (`ym:s:goal` + `ym:s:<attribution>DirectClickOrder`) → `yandex_metrika_goal_direct_campaigns` для таблицы «Статистика по обращениям» в Word-отчёте (по-прежнему по месяцам).

## Интеграция Яндекс Метрики (этап 3.5: переходы «Поисковые системы»)

Пятый отчёт этапа 3. Не цели, а переходы (визиты/посетители).

### Ограничение по типу проекта

`visits_search_engines` доступен только для `seo_promotion` (уже через `$seoOnlyVisitReportKeys`).

### Ключи settings

| Ключ | Значения | По умолчанию |
|------|----------|--------------|
| `search_engines_all` | `true` = все ПС (включая будущие); `false` = только `search_engines` | `true` |
| `search_engines` | массив root-ID (`yandex`, `google`, …) | `[]` |
| `visits_metric` | `visits` (Визиты) / `users` (Посетители) | `visits` |

При `search_engines_all=true` массив `search_engines` при сохранении очищается. Legacy-ключ `search_engines_display` (textarea) при чтении мигрируется в ID через [`SearchEnginesDisplayList::migrateDisplayTextToIds()`](src/Domain/YandexMetrika/SearchEnginesDisplayList.php); при новом сохранении не пишется.

### UI

При включённом `visits_search_engines` блок обёрнут рамкой с полями:

1. «Выберите поисковые системы для отчётов» — чекбоксы из API (`loadYandexMetrikaSearchEngines` → `listSearchEngineRootOptions`). Первый пункт — **«Все поисковые системы»** (по умолчанию выбран). Снятие одной ПС при активном «Все» переводит в явный список; если отмечены все видимые — снова включается «Все».
2. «По какому параметру рассчитываем переходы?» — `visits` / `users`.
3. «Проверить работу интеграции» — по шаблону Callibri. Результат: `Количество переходов из отчета Поисковые системы: N`. Livewire: `testYandexMetrikaVisitsSearchEnginesIntegration()`.

Цели для этого отчёта не требуются.

### API

[`YandexMetrikaService::fetchSearchEnginesVisitsStats()`](app/Services/YandexMetrikaService.php):

- группировка: `ym:s:<attribution>SearchEngineRoot,ym:s:date` (при «Автоматической» → `automaticSearchEngineRoot`; длинный период режется по месяцам);
- метрики: `ym:s:visits` / `ym:s:users`;
- при `search_engines_all=false` — доп. фильтр `ym:s:<attribution>SearchEngineRoot=@'…'` (через [`SearchEnginesDisplayList::buildSearchEngineRootFilter()`](src/Domain/YandexMetrika/SearchEnginesDisplayList.php));
- в БД пишется root-ID (`dimensions[0].id`), label из `name` — для отчётов; колонка `month` = календарный день;
- фильтры этапа 2, timezone, attribution — как обычно.

Список опций для UI: `listSearchEngineRootOptions()` за последние 30 дней, `dimensions=ym:s:<attribution>SearchEngineRoot`, organic + without_robots.

### БД

Колонка `yandex_metrika_search_engines_stats.search_engine` — `VARCHAR(255)`. Goals-синк по-прежнему пишет в `conversions` с ключами `yandex`/`google`/`other`. Visits-синк пишет в `visits` через `upsertSearchEnginesVisits` с root-ID (не затирает `conversions`). Unique: `(project_id, search_engine, month, grain)`.

`grain`: `day` - дневная строка (новый съём); `month` - старый месячный итог (дата обычно 1-е число). Миграция одноразово помечает: если в группе за месяц только строка на 1-е - это `month`, иначе `day`. Итог месяца и день 1-го могут лежать рядом.

Таблица `yandex_metrika_visits_period_totals`: уникальные посетители за точный `period_from`…`period_to` (неделя, месяц, снимаемый диапазон). Пишется только при `visits_metric=users`.

### Чтение факта (Статистика / Word)

Статистика загружает дневные строки Метрики одним запросом для всех видимых SEO-проектов. Точные итоги уникальных посетителей загружаются отдельно одним запросом для проектов с метрикой «Посетители». Ячейки считаются по загруженным данным.

`ProjectKpiFactsService::seoVisitsForFactWindow`:

- «Визиты» - сумма дневных строк (`grain=day`); месячный `grain=month` не складывается с днями. Если дневных строк нет, итог полного календарного месяца показывается в помесячной Статистике и Word. В дневной и недельной Статистике месячный итог не подставляется даже при накоплении до конца месяца;
- «Посетители» и окно больше одного дня - значение из `yandex_metrika_visits_period_totals` по точному from/to (если факт до сегодня, а съём до вчера - пробуем to=вчера); суммы дней **не** подставляем;
- один день - дневная строка как обычно.

### Ночной съём

Ночью отчёт снимает collector `yandex_metrika` (раздел «Ночной съём интеграций»). Ручной запуск по всем проектам: команда `metrika:sync visits_search_engines`:

- условия: `is_enabled`, `reports.visits_search_engines`, токен, счётчик, `sync_enabled_at`;
- период: ночью с 1-го числа месяца вчерашней даты по вчера (не раньше месяца `sync_enabled_at`); ручная команда: с начала месяца `sync_enabled_at` по сегодня;
- перед записью обнулить `visits` только у `grain=day` в диапазоне, затем upsert дневных строк;
- при `users`: дополнительно `fetchSearchEnginesUsersPeriodTotal` за каждый пересекающийся календарный месяц, каждую неделю (если больше одного дня) и за весь снимаемый период → `upsertVisitsPeriodTotal`.

### Порядок перед выпуском (пересъём старых данных)

1. Накатить миграцию `2026_11_29_220000_add_grain_and_metrika_visits_period_totals` (проставит `grain` у старых строк).
2. Для проектов с «Посетители» / дневным SEO: `php artisan metrika:sync visits_search_engines` (и при необходимости `goals_direct_summary`) за нужный период - появятся дневные строки и period totals.
3. До пересъёма месячный `grain=month` виден только в ячейке полного месяца.

Откат миграции останавливается до изменения схемы, если дневная строка и месячный итог имеют одинаковый ключ старого индекса. Такой откат требует предварительного решения, какие данные сохранить при возврате к старой схеме.

Теги шаблона (цифры, без похода в API): `{{ym.search_visits.yandex}}` / `{{ym.search_visits.google}}` / `{{ym.search_visits.other}}` / `{{ym.search_visits.total}}`. Сумма колонки `visits` за период отчёта (`YandexMetrikaSearchVisits`): `yandex`, `google`, остальные root-ID в `other`, нулевые строки не входят, нет данных → `0`. Блок план/факт/выполнение: `{{ym.search_visits.plan}}` (сумма планов `visits` из Планирования за месяцы периода, нет плана → `0`), `{{ym.search_visits.fact}}` (тот же итог, что `total`, уже с фильтрами съёма), `{{ym.search_visits.performance}}` (факт / план × 100, знак `%` в значении; нет плана или план 0 → пусто). Месяц в шапке таблицы: `{{period_month}}`. Живая таблица план/факт `{{ym.table.visits_search_systems}}` остаётся.

## Интеграция Яндекс Метрики (этап 3.6: переходы «Поисковые запросы»)

Шестой отчёт этапа 3. Переходы по поисковым фразам с исключением минус-слов.

### Ограничение по типу проекта

`visits_search_queries` доступен только для `seo_promotion` (через `$seoOnlyVisitReportKeys`).

Три отчёта по переходам (`visits_search_engines`, `visits_search_queries`, `visits_geo`) можно включать одновременно (условие «И» с фильтрами этапа 2).

### Ключи settings

| Ключ | Значения | По умолчанию |
|------|----------|--------------|
| `search_queries_minus` | многострочный текст (каждая минус-фраза на своей строке) | `''` |
| `visits_metric` | `visits` / `users` (общий с отчётом «Поисковые системы») | `visits` |

### UI

При включённом `visits_search_queries` блок обёрнут рамкой:

1. «Минус-фразы» — textarea + тултип про брендовые запросы; placeholder «Вакансии» / «Реквизиты».
2. «По какому параметру рассчитываем переходы?» — тот же `visits_metric`.
3. «Проверить работу интеграции» — результат: `Количество переходов из отчета Поисковые запросы: N`. Livewire: `testYandexMetrikaVisitsSearchQueriesIntegration()`.

### API

[`YandexMetrikaService::fetchSearchQueriesVisitsStats()`](app/Services/YandexMetrikaService.php):

- группировка: `ym:s:<attribution>SearchPhrase` (+ `ym:s:month` на несколько месяцев) — как официальный preset `sources_search_phrases` (при «Автоматической» → `ym:s:automaticSearchPhrase`);
- метрики: `ym:s:visits` / `ym:s:users`;
- минус-фразы → AND-фильтр `ym:s:<attribution>SearchPhrase!@'…'` ([`SearchQueriesMinusList`](src/Domain/YandexMetrika/SearchQueriesMinusList.php), исключение по вхождению);
- фильтры этапа 2, timezone, attribution — как обычно.

### БД

Таблица `yandex_metrika_visits_search_queries` (`phrase`, `visits`, `visitors`, `goal_reaches`). Upsert через `upsertSearchQueriesVisits` обновляет только выбранную метрику, не затирая вторую и `goal_reaches`.

### Ночной съём

Ночью отчёт снимает collector `yandex_metrika` (раздел «Ночной съём интеграций»). Ручной запуск по всем проектам: команда `metrika:sync visits_search_queries`:

- условия: `is_enabled`, `reports.visits_search_queries`, токен, счётчик, `sync_enabled_at`;
- период: ночью с 1-го числа месяца вчерашней даты по вчера (не раньше месяца `sync_enabled_at`); ручная команда: с начала месяца `sync_enabled_at` по сегодня;
- upsert по `(project_id, month, phrase)`.

Теги шаблона в справочнике: `{{ym.search_queries.phrase[10]}}` и `{{ym.search_queries.visits[10]}}` в одной строке Word. `[10]` в скобках: только фразы с 10 и более переходами; без скобок: все фразы. Данные из `yandex_metrika_visits_search_queries` за период (`YandexMetrikaSearchQueries`): при `visits_metric=users` берётся `visitors`, иначе `visits`; одинаковые фразы складываются, нулевые строки не выводятся, сортировка по числу переходов. При съёме фраза нормализуется (`SearchPhraseNormalizer`: нижний регистр, пробелы схлопываются, обрезка до 255 символов), визиты одинаковых фраз складываются. Порог читает `KeywordPairThreshold`. Строку копирует `YandexSearchKeywordRowHandler`, остатки тегов очищает `YandexSearchLeftoverTagHandler`. Фильтры интеграции уже внутри съёма. Живая таблица `{{ym.table.visits_search_queries}}` остаётся. Месяц в шапке: `{{period_month}}`.

## Интеграция Яндекс Метрики (этап 3.7: переходы «География»)

Седьмой отчёт этапа 3. Переходы по городам из отчёта [«География»](https://yandex.ru/support/metrica/ru/visitors/geography.html) (API preset `geo_country`).

### Ограничение по типу проекта

`visits_geo` доступен только для `seo_promotion` (через `$seoOnlyVisitReportKeys`).

Все три SEO-отчёта по переходам (`visits_search_engines`, `visits_search_queries`, `visits_geo`) можно включать одновременно (условие «И» с фильтрами этапа 2).

### Ключи settings

| Ключ | Значения | По умолчанию |
|------|----------|--------------|
| `visits_metric` | `visits` / `users` (общий с другими отчётами «Переходы») | `visits` |

### UI

При включённом `visits_geo` блок обёрнут рамкой:

1. «По какому параметру рассчитываем переходы?» - тот же `visits_metric`.
2. «Проверить работу интеграции» - результат: `Количество переходов из отчета География: N`. Livewire: `testYandexMetrikaVisitsGeoIntegration()`.

### API

[`YandexMetrikaService::fetchGeoVisitsStats()`](app/Services/YandexMetrikaService.php):

- группировка: `ym:s:regionCity` (+ `ym:s:month` на несколько месяцев) - лист дерева country, area, city;
- метрики: `ym:s:visits` / `ym:s:users`;
- `lang=ru`, чтобы названия городов были по-русски;
- атрибуция в измерениях не нужна (локация посетителя); параметр `attribution` передаётся как у соседних методов;
- фильтры этапа 2, timezone - как обычно;
- измерение города: `ym:s:regionCity` (в `YandexMetrikaService::fetchGeoVisitsStats`).

### БД

Таблица `yandex_metrika_visits_geo` (`city`, `visits`, `visitors`, `goal_reaches`). Upsert через `upsertVisitsGeo` обновляет только выбранную метрику, не затирая вторую и `goal_reaches`.

### Ночной съём

Ночью отчёт снимает collector `yandex_metrika` (раздел «Ночной съём интеграций»). Ручной запуск по всем проектам: команда `metrika:sync visits_geo`:

- условия: `is_enabled`, `reports.visits_geo`, токен, счётчик, `sync_enabled_at`;
- период: ночью с 1-го числа месяца вчерашней даты по вчера (не раньше месяца `sync_enabled_at`); ручная команда: с начала месяца `sync_enabled_at` по сегодня;
- upsert по `(project_id, month, city)`.

Теги шаблона в справочнике: `{{ym.visits_geo.city[10]}}` и `{{ym.visits_geo.visits[10]}}` в одной строке Word. `[10]` в скобках: только города с 10 и более переходами; без скобок: все города. Данные из `yandex_metrika_visits_geo` за период (`YandexMetrikaGeoVisits`): при `visits_metric=users` берётся `visitors`, иначе `visits`; одинаковые города складываются, нулевые строки не выводятся, сортировка по числу переходов. Порог читает `KeywordPairThreshold`. Строку копирует `YandexSearchKeywordRowHandler`, остатки тегов очищает `YandexSearchLeftoverTagHandler`. Фильтры интеграции уже внутри съёма. Живая таблица `{{ym.table.visits_geo}}` остаётся. Месяц в шапке: `{{period_month}}`.

## UI-шаблон: проверка работы интеграции

Эталон: блок «Проверить работу интеграции» в [`callibri-integration-modal-body`](resources/views/components/project-form/callibri-integration-modal-body.blade.php). Копировать в другие модалки интеграций, не изобретать заново.

### Где стоит блок

- **Внутри** `x-panel.scroll-panel` и формы, после основных полей. Не между скроллом и подвалом — иначе ссылка «прилипает» к «Сохранить» / «Отменить».
- При открытии модалки блок **свёрнут** (`testPanelOpen: false`). Видны только ссылка и стрелка вниз.

### Ссылка-аккордеон

- Кнопка `variant="action"` + `wrap` (как «Добавить фильтр…» в Метрике). Не `variant="link"` и не `class="underline"` на всей кнопке: иначе остаются `h-10 px-3.5 inline-flex`, подчёркивание шире текста.
- Стрелка — та же, что у «Вернуться к отчетам»: `<x-icons.arrow-left />`. Иконка смотрит влево, направление задаём поворотом обёртки:
  - свёрнуто: `rotate-270` (вниз);
  - раскрыто: `rotate-90` (вверх);
  - анимация: `transition-transform duration-300`.
- Классы поворота брать **уже используемые** в проекте (`rotate-90`, `rotate-270`). `-rotate-90` может отсутствовать в собранном CSS на staging — стрелка останется влево.
- Клик по строке «текст + стрелка» (обёртка), не по двум обработчикам сразу.
- После раскрытия прокрутить панель в видимую область: `scrollIntoView({ behavior: 'smooth', block: 'end' })` на `x-ref` блока. Скролл идёт внутри `.scrollpanel-content`, не у окна. Вызывать в `$nextTick` + `requestAnimationFrame`, чтобы `x-show` успел показать DOM.

### Дата и кнопка «Проверить»

- Колонка `w-[305px] flex-col gap-3`, как остальные поля модалки.
- Дата на всю ширину. Placeholder: «Выберите дату».
- Кнопка **под** полем, `class="w-full"`, вариант по умолчанию (второстепенная, как «Удалить» у фильтра Метрики), `icon="icons.refresh"`.
- Disabled, пока дата пустая **или** идёт запрос: `x-bind:disabled="!testDate || testLoading"`.
- Тултип «Выберите дату» только без даты. Disabled-кнопка не ловит hover — обёртка с `mouseenter`/`mouseleave` + `x-teleport` + `x-anchor` (как `x-permissions.field-guard`).

### PNG-иконка в кнопке

Файл: `public/images/icons/refresh.png`. Компонент [`icons.refresh`](resources/views/components/icons/refresh.blade.php) — не `<img>`: при hover кнопки текст белый, чёрный PNG останется чёрным. Цвет через `background-color: currentColor` и CSS `mask-image` по PNG.

У SVG-иконок в кнопке (`<x-dynamic-component :component="$icon" />`) на корне нужен `{{ $attributes }}`, иначе `iconClasses` не применяются.

### Чего не делать в blade модалок

Не ставить `@if` внутрь атрибутов `<x-form.checkbox>` / других Blade-компонентов — компилятор даёт `ParseError: unexpected token ":"`. Условия disabled/тултипа — в Alpine (`x-bind:disabled`, `x-show`).

## Каналы: остаток бюджета и расход в Директе

Колонки `direct-budget` / `direct-spendings` на странице `/channels`.

Колонка «Тип клиенто-проекта» (`project-type`) вместо «Отдел»: значение из `ProjectType::label()` настроек клиенто-проекта. Группировка в UI: без / по клиентам / по типу клиенто-проекта (варианты «по ролям» и «по инструментам» убраны; при загрузке старых настроек сбрасываются в `none`).

Один `x-form.month-picker` с `disable-future`. По умолчанию выбран текущий месяц. При загрузке сохранённого диапазона выбирается последний месяц. Сервер использует выбранный месяц для обеих границ фильтра и ручного обновления.

| Что | Как |
|-----|-----|
| Источник credentials | `integration_project.settings` проекта: `oauth_token` + `client_login` (код интеграции `yandex_direct`) |
| Остаток | `YandexDirectService::getAccountBalance()` (API v4) — только «сейчас»; кэш Laravel `channels.direct.budget.{projectId}` = `{value, updated_at}` (TTL 7 дней); в ячейке `ЧЧ:мм, дд.мм.гг / сумма ₽` (время по `agencies.time_zone`, дата — `text-secondary-text`); обновление — иконка в шапке |
| План | только если `dateFrom` и `dateTo` в одном месяце; иначе в ячейке `-` |
| Расход | сумма дней из `yandex_direct_daily_spendings` за `dateFrom`…`dateTo` (до сегодня для текущего месяца; колонка с/без НДС). Ночной съём + ручной refresh через `YandexDirectDailySpendCollector` |
| Обновление | иконка в шапке (`refreshAllData`) ставит в очередь по одной задаче на клиенто-проект (`RefreshReportIntegrationsJob`, timeout 10 мин на проект): collectors + остаток бюджета Директа. Один прогресс на агентство (`integrations.manual_refresh.{agencyId}`), общий для Каналов и Статистики: все пользователи агентства видят одну подсказку и те же серые строки. Страница не ждёт HTTP. У неготовых строк серые полоски, у готовых - цифры; шапка не закрывается. Серые строки только для того же периода и НДС, что при клике. На время ручного съёма НДС и период в Каналах/Статистике заблокированы (UI + откат на сервере), чтобы полоски не пропадали; «Неактивные», фильтр слева и колонки остаются доступны. Подсказка: имя клиенто-проекта, источник, `N из M, m:ss`. В конце notice «Данные в Каналах и Статистике обновлены» на каждом открытом экране отдельно + уведомление `report.data.refreshed` каждому пользователю агентства (ссылки на оба продукта; страница колокольчик не гасит). Время «Последнее обновление» одно на агентство. Второй клик, пока идёт съём, не запускается. Лимит API - на нажавшего. Без выбранного в сайдбаре проекта сначала модалка подтверждения. Клик по ячейке отключён |
| Сервис UI | `ChannelDirectMetricsService`; строки — `ChannelReportService::enrichWithDirectMetrics()` |
| Автообновление | `channels:dispatch-due-budget-refresh` (schedule `everyMinute`): если по `agencies.time_zone` наступило `agencies.direct_budget_refresh_time` (default 09:00) и за текущий local-date ещё не запускали — `refreshBudgetsForcedWithoutThrottle` по всем активным проектам с интеграцией `yandex_direct`. Без user-throttle. Guard — cache key `channels.direct.budget.scheduled.{localDate}` (TTL 25 ч) |
| Настройка времени | «Настройка агентства» → «Основные настройки» → поле «Время обновления "Остаток бюджета в Директе"» (`agencies.direct_budget_refresh_time`, тип `time`, default `09:00:00`). Интерпретируется в `agencies.time_zone` |
| Битрикс24 (агентство) | «Настройка агентства» → «Интеграция с Битрикс24»: `agencies.bitrix24_portal_url`, `agencies.bitrix24_webhook` (cast `encrypted`). Поля только парой; пустая пара = не подключено. Съём часов в Каналы — отдельно |
| Google Таблицы (агентство) | «Настройка агентства» → «Интеграция с Google Таблицами»: `agencies.google_sheets_spreadsheet_url` (ссылка или id). Чтение через ключ служебной учётки на сервере (`GOOGLE_SHEETS_SERVICE_ACCOUNT_JSON` → путь к JSON). OAuth пользователя нет. Таблицу нужно открыть на `client_email` из ключа с правом просмотра. Без ссылки или без ключа кнопка в клиенто-проекте disabled. После выкладки один раз: `php artisan google-sheets:enable-for-seo-projects` - включает Google Таблицы у SEO-проектов без строки `integration_project` (повторный запуск безопасен) |
| Битрикс24 (клиенто-проект) | Категория «Деньги», код `bitrix24`. Настройки в `integration_project.settings`: `root_task`, `search_query`, `parse_comment_works`, `sync_enabled_at` (+ `is_enabled`). Вебхук/URL из агентства. Кнопка disabled без пары агентства. **Часы:** коллектор `bitrix24_labor` (`Bitrix24LaborCollector`, ночной съём + «Обновить данные») берёт вебхук и часовой пояс из агентства специалиста проекта, номер корневой задачи из URL, все вложенные подзадачи (`tasks.task.list` по `PARENT_ID`, до 10 уровней / 1000 задач), фильтр названия по кускам `search_query` через запятую (пусто: все), записи `task.elapseditem.getlist` за день. Сотрудник ищется по `users.bitrix24_id` (без совпадения часы пропускаются). Колонка: ставка с «аналитик» в названии → `analyst`; иначе `projects.specialist_id` → `seo-specialist`; `clients.manager_id` → `ork-manager`; `project_assistant` (если таблица есть) → `seo-assistant`; иначе пропуск. Хранение: `bitrix24_daily_labor` (project_id, date, report_month, user_id, role, seconds; unique project+date+report_month+user), повторный съём дня перезаписывает строки проекта за период по `date`. `report_month`: месяц из названия задачи (`Bitrix24TaskSelection::reportMonth`, «октябрь 2026», «в мае»; без года: ближайший к дню записи), без месяца в названии: месяц дня записи. Каналы: `ChannelLaborSpendingsService` суммирует часы по `report_month` за месяцы отчёта, ₽ = часы × ставка на день записи (`UserRateHistory`: `rate_user` + `rate_values.start_date`), `buildProjectSpendingsData` добавляет четыре роли к данным Google Таблиц. **Работы в отчёт:** коллектор `bitrix24_works` (`Bitrix24WorksCollector`) пишет в `completed_works` закрытые пункты чек-листа (`task.checklistitem.getlist`, `IS_COMPLETE=Y`) задачи месяца (дочерняя задача корневой с месяцем в названии и фильтром `search_query`); съём дня перезаписывает весь месяц. При `parse_comment_works` добавляет куски комментариев после 💪 из той же задачи. Отчёт подставляет список в тег `{{bitrix24.worklist}}` |
| Макс. бонусы | `BonusService::resolveMaxBonusAmount`: max по интервалам настроек клиенто-проекта (фикс. ₽ или `% × чек`); `bonuses_enabled=false` / нет интервалов / `%` без чека → `-`. **Итого по группировке / таблице** для «Чек клиента» и «Макс. бонусы» — сумма по строкам (`enrichWithFinancialTotals`) |
| Акты | Колонка `acts`. Источник: `sao_performed_work_acts` за месяц начала периода. Приём: `POST /api/work-acts` → `AccountingService` (акт сохраняется даже без совпадения; `project_id` nullable). Сопоставление как в SAO (`WorkActRelationService`): номера договора из интеграции `1c_acts` (`main_contract_number`, `additional_agreement_number` через запятую), запасной вариант по `projects.inn` если у акта нет номеров. Синхронизация выключена или нет основного договора → `-`. Один акт - один проект (сначала договор, потом ИНН). Нет подходящих актов → `-`; сумма 0 → `0,00 ₽`. Итоги группы/таблицы - в `enrichWithFinancialTotals` |
| Расходы итого | `ChannelReportService::createSpendingsData`: сумма ₽ из программинга, копирайтера, SEO-ссылок, четырёх ролей labor (`seo-assistant`, `seo-specialist`, `analyst`, `ork-manager`) и динамических ставок `position_*`. Пока данных по роли нет — в ячейке `-`, но при появлении `sum` она уже входит в итог. Если все источники пустые — итог `null` (прочерк), не 0. Агрегация по группе/таблице — `enrichWithSpendingsTotals` |

Пока расхода нет в БД, в ячейке `-`.

### Лимит ручных запросов к API Директа (и образец для Статистики)

Класс: `App\Services\IntegrationSync\IntegrationApiThrottle`. Правила зафиксированы в `.cursor/rules/casini-project-workflow.mdc` (раздел «Ручные запросы к внешнему API»).

| Параметр | Значение |
|----------|----------|
| Интервал | ≥ 5 минут между запросами |
| Серия | ≤ 3 запроса подряд |
| После серии | блок 60 минут |
| Ключ кэша | `integrations.api_throttle.user.{userId}` |

Клик по иконке обновления = один `consume()`.

## Статистика: период отчёта

Страница `/statistics`. Один `x-form.month-picker` с `disable-future`. По умолчанию выбран текущий месяц. При загрузке сохранённого диапазона выбирается последний месяц. Сервер использует выбранный месяц для обеих границ фильтра и ручного обновления.

| Что | Как |
|-----|-----|
| Колонки детализации (день / неделя) | дни или недели выбранного месяца |
| Колонки детализации «месяц» | одна колонка за выбранный месяц (`month_0`) |
| План | только если `isSingleMonthPeriod()`; иначе в ячейке `-`. Денежные `budget` / `cpl` / `cpc` при галочке «НДС» показываются с налогом 22% (`VatRate::toDisplay` в `StatisticsService::resolvePlanCell`); в `project_plan_values` по-прежнему сумма без НДС. Лиды/визиты/конверсии/% в топе от галочки не зависят |
| Тип клиенто-проекта | `projects.project_type` → `ProjectType::label()` |
| Значки интеграций | тот же набор, что в Каналах: `App\Support\IntegrationLogo` (Директ, Метрика, Callibri, Search API, Google Таблицы, Битрикс24, 1С). Коды `1c_acts` / `1c_check` / `1c_ad_budget_flow` складываются в один значок `1c`. Неизвестный код - заглушка |
| Шапка таблицы | в Каналах, Статистике, Планировании и Отчётах строка заголовка липкая внутри `.scrollpanel-content` (при вертикальной прокрутке остаётся наверху). Вертикальная полоса прокрутки начинается под шапкой и её не перекрывает |
| Факт «Рекламный бюджет» (CONTEXT_AD) | общий расчёт `ProjectKpiFactsService::directBudget`: сумма `yandex_direct_daily_spendings` за бакет; колонка с/без НДС по `includeVat`; нет строк → `-`. Тот же источник в Каналах и в итоге Word (`budgetTotalOverride`) |
| Факт «Лиды» (CONTEXT_AD + KPI LEADS) | `ProjectKpiFactsService::leadsByDay`: Callibri после фильтров интеграции + цели UTM Метрики (если отчёт включён), с текущими фильтрами настроек; пустой фильтр = все сохранённые; нулевые дни пишутся как `0` |
| Факт CPL (CONTEXT_AD + LEADS) | `рекламный бюджет / лиды` за бакет; дробное до 2 знаков; нет бюджета/лидов или лиды = 0 → `-` |
| Факт CPC (CONTEXT_AD + TRAFFIC) | `рекламный бюджет / объём визитов` за бакет; дробное до 2 знаков |
| Факт «Объём визитов» (CONTEXT_AD + TRAFFIC) | сумма кликов Директа из `yandex_direct_campaign_stats` (`directClicksByDay`); нет строк → `-` |
| Факт «Объём визитов» / «Конверсии» (SEO) | визиты и конверсии из `yandex_metrika_search_engines_stats` по дням (колонка `month` = день); в сетке Статистики сумма дней бакета |
| Факт «% позиций в ТОП» (SEO + POSITIONS) | среднее дневных `%` из `yandex_search_api_daily_top_percents` за бакет (`top10Average`); тот же источник в Word (`yd.search` / top_10); нет снимка → `-` |
| Обновление данных | фон: `IntegrationMetricsRefreshService::queueReportDataRefresh` + `RefreshReportIntegrationsJob` (по проекту). Прогресс один на агентство (`IntegrationManualRefreshProgress`, ключ без user/product; поля `period_from` / `period_to` / `include_vat`, `current_project_label`, `noticed` по ключу `userId:product`). Обе страницы опрашивают `pollRefreshProgress`: раз в 3 с при крутилке, раз в 30 с в покое. Неготовые строки - скелет в той же таблице; шапка не закрывается ни при съёме, ни при смене фильтра/настроек (`table-loading` ниже `thead`). На время ручного съёма НДС и период заблокированы (как в Каналах), чтобы скелет строк не пропадал. Каналы: collectors + остаток бюджета; Статистика: collectors, в конце за один месяц - бонусы. Один `IntegrationApiThrottle::consume()` на клик (на пользователя, не на агентство). Тултип в покое: «Последнее обновление данных…» (`IntegrationManualRefreshTimestamp` на agencyId); во время ручного съёма плашка (проект / источник / счётчик) только если в отчёте пользователя есть проекты из текущего съёма (`visibleReportProjectIds`); чужой текущий проект имени и «N из M» не показывает. Сообщение «Данные обновлены» на экране - только если в съёме был хотя бы один его проект. Ночной прогон (`integration_sync_runs` status `running`, снимок `IntegrationAutomaticSyncStatus`) на той же плашке: первая строка «Автоматический съём данных», дальше свои проект / источник / счётчик; скелет строк не включается; без своих проектов плашки нет. Пока ночной `running`, ручной `refreshAllData` не стартует (сообщение «Сейчас идёт автоматический съём данных…»), в том числе при пустой таблице. В конце колокольчик всем пользователям агентства. Модалка подтверждения без фильтра сайдбара. Уход со страницы не блокируется |
| Сходимость со Word | итог параметра в отчёте = факт Статистики за тот же месяц; в «Общей статистике» совпавшие `utm_campaign` в строках кампаний, остальные отфильтрованные лиды - строка «Без кампании»; пустую строку не показывают |
| Итог | только один месяц; заполняется, если есть срез за **последний день месяца**; сумма за месяц по параметру (бюджет/лиды/визиты/конверсии), CPL/CPC = отношение сумм, `% в ТОП` = значение последнего дня; рядом `(N%)` = итог/план×100, если план задан; при настройке агентства «Клиенто-проекты, по которым нет плана считать невыполненными» = Да и числе факта без плана - `(0%)` (заливка как невыполненный, если включено выделение KPI). primary-параметр (значение и %) — **жирным**. **Итого по группировке / таблице** — один `%` = среднее процентов primary KPI по строкам (`StatisticsClosingColumnsAggregator`); план > 0: факт/план×100 (нет факта → 0%); нет плана: при «Да» вклад 0%, при «Нет» строка не входит в среднее. **Итого по срезам детализации** (день/неделя/месяц) — тот же средний `%` по primary в каждом бакете `day_*` / `week_*` / `month_*`. Классы: `StatisticsClosingColumnsCalculator`, `StatisticsClosingColumnsAggregator`. Модалка «Настроить столбцы» (`applySettingsSnapshot`) пишет только пользователю. Модалка «Настроить отчет» → «Применить изменения для всех» (`applyReportSettingsForAgency`): выделение KPI, накопление, детализация, группировка, «нет плана = невыполнен» - в `statistics_report_agency_settings`; группировка и округление копеек ещё в `agency_report_view_settings` и сессии; период/НДС/неактивные/колонки - в `statistics_report_user_settings` (`saveUserSettings` при `reportData`, без записи агентства) |
| План (Каналы, Статистика) | у **основных** параметров рядом со значением в скобках: `(лидов)` / `(визитов)` / `(позиций в топ 10)`; `PlanValueHelper::planColumnParts`, `PrimaryParameterPlanHelper` |
| Прогноз | только KPI Трафик/Лиды и только слот primary («Объем визитов» / «Лиды»); `~факт/прошедшие_дни×дней_месяца`; &lt; 3 дней с данными → курсив «мало данных»; в «Итого» таблицы не суммируется |
| Бонусы и гарантии | только когда заполнен Итог primary KPI; иначе `-`. Первый расчёт сохраняется в `statistics_project_monthly_bonuses` (снимок за проект+месяц); смена настроек бонусов в клиенто-проекте снимок не меняет. Пересчёт и перезапись — только кнопка «Обновить данные». Live: `bonuses_enabled=false` → «Не настроены»; `% от чека` без чека → курсив «Заполните Чек клиента»; иначе `BonusService::calculateBonuses` по `% выполнения = итог/план×100`. **Итого по группировке / таблице** — сумма `amount` (₽), включая отрицательные гарантии |
| Настройки отчёта на пользователя | таблица `statistics_report_user_settings` (`user_id`, JSON `settings`); load в `mount`, save при `reportData` (как Каналы) |
| Выделять невыполненные KPI | `highlightUnmetKpi` по умолчанию `N`; при `Y` в ячейках факта (срезы) и «Итог» у строк проектов и у строк Итого (группа / таблица) фон по `%`: `≥90` → `#EBFCF0`, `<90` → `#FCEBEB` |
| План и факт накапливаются | `accumulateData` по умолчанию `Y` (агентство). При `N` срез = только свой день/неделя/месяц. При `Y` окно с начала месяца (дни/недели) или с первого месяца периода (детализация по месяцам) до конца среза: суммы бюджета/лидов/визитов/конверсий, CPL/CPC от этих сумм, `% в ТОП` - среднее за окно; план счётных показателей - доля дней окна в месяце (для месяцев - сумма месячных планов колонок с начала периода). Факт рассчитывается по вчерашний день включительно (`StatisticsFactWindow::resolveForFact`: начало среза позже вчерашнего дня → `-`, конец окна ограничен вчерашним днём). «Итог»/прогноз/бонусы без изменений. Класс окна: `StatisticsFactWindow` |

## Отчёты: список и период

Страница `/reports`. Права из «Продукты и права» (`reports`): список и скачивание - `read`/`edit`/`full`; создание отчёта (`/reports/create` и кнопка «Создать отчет») - только `edit`/`full` (`full` для не-админов в UI заблокирован). Один `x-form.month-picker` с `disable-future`. По умолчанию выбран текущий месяц. Список фильтруется по дате создания отчёта с первого по последний день выбранного месяца включительно.

Группировка списка (как в Каналах): шестерёнка «Настроить отчет» → `none` / `clients` / `project_type`. По умолчанию без группировки. Выбор общий (`SharedProductFilters::GROUPING_KEY`). «По клиентам» - по клиенту; «По типу клиенто-проекта» - полное имя `ProjectType::label()` (`channelGroupLabel`). Колонка списка `channel` подписана «Тип клиенто-проекта» и показывает то же полное имя. При группировке эта колонка (или `client`) закреплена первой в таблице и в модалке столбцов. Строка «Итого» всегда видима: стрелка и название группы в первой ячейке, счётчик в «Клиент» / «Клиенто-проект», остальное `-`. При фильтре сайдбара - плоский вид.

## Отчёты: создание (`/reports/create`)

Форма `reports-create`: URL `/reports/create/{reportId?}`, имя `reports.create`. Пока клиенто-проект не выбран, на форме только его список; период, группировка, формат и шаблон скрыты. Форма использует диапазон месяцев с `disable-future` и `clampPeriodToPresent`. Нельзя выбрать месяц без колонки «Итог» в Статистике этого проекта (`ReportMonthAvailability`, тот же `StatisticsClosingColumnsCalculator`: срез за последний день месяца; для SEO + Трафик учитываются визиты/конверсии Метрики «Поисковые системы», как в сетке Статистики). Подсказка на закрытом месяце: «Нет итога в Статистике. Пересоберите статистику в клиенто-проекте.» После выбора проекта оба края периода встают на последний месяц с итогом; при правке сохранённый период не сдвигается. Если начало и конец - разные месяцы, под периодом появляются группировка колонок (`months` / `quarters` / `years`, по умолчанию по месяцам), сортировка дат (`newest_first` / `oldest_first`, по умолчанию от нового к старому) и заблокированный «Месяц отчетности» = последний месяц периода. Значения пишутся в `reports.column_grouping` и `reports.date_sort`; при одном месяце в БД те же значения по умолчанию, на форме полей нет. Месяц отчетности отдельно не хранится. Список клиенто-проектов - только доступные по `SidebarProjectAccess` (`GetReportFormDataQuery` с `userId`); при выборе проекта в сайдбаре (`WithSidebarProjectFilter`) в списке только он и он предвыбран (в режиме правки сайдбар список не сужает). Перед сборкой - повторная проверка доступа и `Rule::in` по доступным id. Поиск по названию в select (`searchable` у `x-form.select`). Формат заблокирован, если в списке один вариант (сейчас DOCX). Кнопки «Сформировать и скачать» / «Отменить» видны при `hasPendingChanges` или в режиме правки; скачивание активно при выбранных проекте и шаблоне; во время `create` в кнопке спиннер (`progress-activity`) без смены ширины. Правка (`reportId`): заголовок «Редактирование отчета», поля из существующей записи, сборка обновляет тот же ряд (`GenerateReportCommand::$reportId`), затем flash-скачивание как после создания. Полный срыв сборки (шаблон/проект) - одно `x-feedback.notice` на странице создания. Ошибка отдельного блока (нет файла картинки, сбой таблицы/списка, ошибка чтения куска данных) - блок пропускается, тег очищается, отчёт всё равно сохраняется и скачивается; сообщения (`GenerateReportResult::warnings`) уходят flash `report_generation_warnings` и показываются на `/reports` отдельными notice (по одному на ошибку).

Если период длиннее одного месяца, числовой тег в ячейке таблицы Word раскладывается в колонки дат (`ReportPeriodBuckets` + `PeriodColumnExpanderHandler`): по месяцам / календарным кварталам / годам, без колонки «Итого». Один тег может стоять в нескольких таблицах (сводка ТОП-3/5/10 и строка «Выведено в ТОП-10»): ячейка только с тегом раскладывается, ячейка с текстом вроде «запросы в ТОП» остаётся одним числом за период. Шапка колонок - первая строка той же таблицы (в SEO-шаблоне там `{{period_to}}`, его меняют подписи месяцев). Визиты, цели, план и факт в колонке месяца складываются внутри этого месяца; позиция и проценты (доля топа, выполнение плана) - значение этого месяца. Тег в абзаце остаётся одним числом за весь интервал. Готовые таблицы с датами (`ym.table.goals_search_engines` и соседние) собираются по тем же колонкам. Месяц съёма Метрики в сущности - календарный `Y-m-d` (`MetrikaMonth`: Laravel `toArray()` даёт UTC ISO и сдвигает день). `{{period_month}}`, список работ `{{bitrix24.worklist}}` и месяц в имени файла - последний месяц периода; `{{period_from}}` / `{{period_to}}` - границы всего интервала.

**Общая статистика Директа (контекст):** строка кампании в оформленной таблице Word - теги `{{yd.stats.campaign}}`, `impressions`, `clicks`, `cost`, `ctr`, `cpc`, `conversions`, `cpl` (копирует `YandexDirectGeneralStatsRowHandler`). Строка «Итого» - `{{yd.stats.total.*}}`. Показы/клики/расход с НДС/CTR/CPC - из `yandex_direct_campaign_stats` за период (съём `yandex_direct_campaign_stats`). Подпись `{{yd.stats.campaign}}`: если в клиенто-проекте заполнен блок подмены `utm_campaign` (`project_utm_mappings`) и номер совпал с `campaign_id`, берётся `replacement_value`; иначе имя из Директа. Ключевые конверсии и CPL - как «Лиды»/«CPL» в настройках клиенто-проекта: Callibri и/или цели Метрики по `goals_count_source` (`utm` - совпадение `utm_campaign` с `campaign_id`; `direct_summary` - разрез `yandex_metrika_goal_direct_campaigns`, стыковка по номеру затем по точному названию; несовпавшее - строка «Без кампании»); без этих интеграций в ячейках `-`. CTR/CPC/CPL в «Итого» считаются от сумм, не усредняются. Готовый блок `{{yd.table}}` оформление шаблона заменяет и для этой таблицы не используется.

**Статистика по обращениям (контекст):** матрица цель × кампания. В шапке `{{yd.appeals.campaign}}` (колонки кампаний из Директа; подпись по тому же блоку подмены `utm_campaign`, что и в общей статистике). Строка цели: `{{yd.appeals.goal}}` + `{{yd.appeals.value}}` (копирует строки, размножает ячейки значений). «Итого»: `{{yd.appeals.total}}`. Источник чисел совпадает с `goals_count_source`: при `utm` - цели UTM (`yandex_metrika_goal_utms`, те же фильтры, что в общей статистике), `utm_campaign` сопоставляется с `campaign_id` Директа; при `direct_summary` - `yandex_metrika_goal_direct_campaigns` (цель × `DirectClickOrder`), стыковка с колонками Директа сначала по номеру, затем по точному названию. Несовпавшие цели отдельной колонкой не показываются. Нет данных - теги очищаются.

| Что | Как |
|-----|-----|
| Фильтр по периоду | по `reports.created_at` (колонка «Дата»), не по периоду отчёта; от `periodFrom` 00:00:00 до последнего дня месяца `periodTo` 23:59:59 (`ReportsListDataProvider`) |
| Клиенто-проект в сайдбаре | `WithSidebarProjectFilter`: только отчёты выбранного проекта, флаг «Неактивные клиенто-проекты» при этом не применяется |
| Колонки | без «Отчет готов? / принят менеджером? / отправлен клиенту?»; флаги `is_ready`, `is_accepted`, `is_sent` в таблице `reports` остаются; таблица на всю ширину страницы, как в Каналах и Статистике. Колонка «Тип клиенто-проекта» (ключ `channel`): полное имя `ProjectType::label()`. Колонка «Период» показывает весь интервал (`DateTimeRange::monthYearLabel()`, «март 2026 - октябрь 2026»). Последняя колонка «Действия» (ключ `download`): скачать всегда; имя файла `Отчет {тип} {домен} {месяц отчетности}.docx` (`ReportNamingService`: тип из `ProjectType::label()`, месяц отчетности = последний месяц периода, например `Отчет SEO-продвижение mmk-metiz.ru октябрь 2026.docx`); «Редактировать» при `edit`/`full` открывает `/reports/create/{id}` с заполненной формой и пересобирает тот же отчет; «Удалить» только при `full`, с подтверждением |
| Пустой список | кнопка «Создать отчет» → `reports.create` |
| Шаблоны отчетов | URL `/templates`, имя маршрута `reports.templates`: middleware `permission:read report templates\|edit report templates\|full report templates`; загрузка - `edit` или `full`; удаление - только `full`; кнопка «Шаблоны отчетов» на `/reports` при любом праве на шаблоны. В «Продукты и права» группа `report templates` - дочерняя к `reports` (`PermissionGroup::hierarchicalValues`). `x-menu.navbar` подсвечивает вкладку «Отчеты» для маршрутов с префиксом `reports.` |
| Удаление шаблона | Шаблон можно удалить, даже если по нему уже собраны отчеты. Готовый файл отчета (`reports.path`) не трогается, скачивание из списка работает. В `reports` хранится снимок названия `template_name`; `template_id` при удалении шаблона становится NULL (`ON DELETE SET NULL`). Список отчетов читает снимок, без обязательного JOIN к `templates`. Пересборка на `/reports/create/{id}` требует выбрать другой шаблон; если исходный удалён, notice: «Шаблон этого отчета удалён. Чтобы пересобрать, выберите другой шаблон.» |
| Загрузка шаблона | URL `/templates/upload`, имя `reports.templates.upload`: middleware `edit report templates\|full report templates`. Кнопка «Загрузить шаблон» ведёт на страницу из двух шагов (оболочка как `/reports/create`): инструкция и один список тегов (колонки «Тег» с иконкой источника как в списке шаблонов (Битрикс24: официальный favicon с bitrix24.ru, тот же `icons.logo.bitrix24` в Каналах и Статистике), «Что подставляет» и «Формат отображения»), затем обязательные «Название шаблона» и выбор `.docx` кнопкой «Выбрать файл» (скрытый `input`, как загрузка фраз в интеграции Search API): имя выбранного файла и удаление, сохранение кнопкой «Сохранить шаблон» (неактивна, пока нет названия и файла). В колонке «Действия» списка шаблонов при праве `edit` или `full` есть «Редактировать»: тот же мастер сразу на шаге 2, название и текущий файл уже заполнены, можно заменить `.docx`. Справочник `ReportTagCatalog` описывает только теги, которые заполняет `ReportDataProvider`. У числовых тегов в «Что подставляет» указано: в ячейке таблицы за несколько месяцев появятся колонки по месяцам, в абзаце остаётся одно число за период. `{{period_to}}` в шапке таблицы с датами заменяет подписи месяцев. (список работ: `{{bitrix24.worklist}}`, не `{{megaplan.list}}`; границы периода цифрами `д.м.г`: `{{period_from}}` / `{{period_to}}` → «01.09.2026» / «30.09.2026»; те же границы текстом: `{{period_from_text}}` / `{{period_to_text}}` → «1 сентября 2026» / «30 сентября 2026»; отчетный месяц текстом: `{{period_month}}` → последний месяц периода, «октябрь 2026»; переходы из отчёта Метрики «Поисковые системы»: `{{ym.search_visits.yandex}}` / `google` / `other` / `total` → сумма `visits` за период, нет данных → `0`; план/факт/выполнение: `{{ym.search_visits.plan}}` / `fact` / `performance` (план из Планирования `visits`, факт = `total`, выполнение `факт/план%`, без плана ячейка пустая); переходы по фразам: `{{ym.search_queries.phrase}}` и `{{ym.search_queries.visits}}` в одной строке Word; переходы по городам: `{{ym.visits_geo.city}}` и `{{ym.visits_geo.visits}}` в одной строке Word; Search API: `{{yandex_search.region[1]}}`, `{{yandex_search.phrase[1]}}` и `{{yandex_search.position[1]}}` в одной строке таблицы Word, `{{yandex_search.top_3[1]}}` / `top_5` / `top_10` - доля тех же строк таблицы (позиция 1-10 входит, 11 и `-` нет), значение уже со знаком `%`, ячейку ставят отдельно от строки с фразой. Номер в квадратных скобках с 1 по порядку `integration_project.settings.regions`; `[1]` первый регион, `[2]` второй. Сборка (`YandexSearchIndexedTags` + `ReportDataProvider`) отдаёт только ключи с номером, позиции фильтруются по `serp_regions.geo_id`. Строку с фразой и позицией копирует `YandexSearchKeywordRowHandler` целиком, чтобы позиция не оказалась напротив чужой фразы. Старые теги без скобок, `{{yandex_search.table}}` / `{{yandex_search.table[1]}}` и номер вне списка очищаются (`YandexSearchLeftoverTagHandler`)). Синтаксис `{{имя}}`. Параметры вроде `ссылка=да` и свои теги с полем на форме отчёта не поддерживаются. |
| Формат тегов шаблона | `{{имя}}`, блоки `{{имя}}…{{/имя}}`, повтор строки таблицы по тегу списка. Скобки задает `ReportTemplateProcessor` (наследник PhpWord `TemplateProcessor`) для сборки отчета и для чтения тегов. Word часто разносит скобки по отдельным runs (`{` `{` `имя` `}` `}`) - склейку делает переопределённый `fixBrokenMacros`. Старый формат `${имя}` не поддерживается: такие шаблоны нужно перезалить. Фото `{{manager_photo}}` и логотип `{{agency_image}}` вставляет `ImageHandler` размером 3.5 см с сохранением пропорций (без размера PhpWord ставит 115x70 px). Свой размер в теге: `{{manager_photo:2cm:2cm}}` |
| Найденные теги в шаблоне | `TemplateTagReaderInterface` → `PhpWordTemplateTagReader`: `ReportTemplateProcessor::getVariables()` при каждом показе списка (в БД не хранятся), без закрывающих тегов блоков `/имя`; файл не найден или не читается → «Не удалось прочитать файл». В списке шаблонов видны первые две строки тегов, остальное за кнопкой «Показать все теги (N)», N - число всех найденных тегов; если теги умещаются в две строки, кнопка скрыта |

## Ночной съём интеграций (единый каркас)

Правила съёма (полночь по `agencies.time_zone`, вчерашний день, только активные проекты, requeue при ошибке API) — этот раздел; локально для агента также может лежать `.cursor/rules/integration-data-sync.mdc` (в git не коммитится).

| Компонент | Назначение |
|-----------|------------|
| `agencies.time_zone` | «Основной часовой пояс агентства»; окно старта **00:01** локально |
| `php artisan integrations:dispatch-due-syncs` | Schedule `everyMinute()`: с **00:01** локально, если ещё нет run за текущую local-дату → создать run + items за **вчера** (догон, если минута 00:01 была пропущена) |
| `integration_sync_runs` / `integration_sync_items` | run и очередь проектов; при ошибке API item → в хвост, max 3 attempts |
| `ProcessIntegrationSyncItem` | Job: один item → collector → upsert; исключение в `collect` не валит соседние items |
| `IntegrationSyncCollector` | контракт: `key`, `integrationCode`, `supportsProject`, `collect` / `collectRange` |
| Кандидаты | активные проекты × collectors, где `supportsProject()` = true (per-collector) |
| Ошибка одного сервиса | item `failed` (после max 3 attempts или без requeue); очередь идёт дальше; **только** запись в продукт «Уведомления» (`integrations.sync.failed`, без email) людям с доступом к клиенто-проекту; непрочитано, пока не открыта страница «Уведомления». Обычная ошибка съёма: короткий технический текст + `error_detail`. Ошибка доступа (протухший/отозванный OAuth, `invalid_grant`, код 53 и т.п.): заголовок «Доступ к {интеграция} больше не действует. Подключите его заново.»; повторно не пишем, пока у получателя уже есть такое же непрочитанное по этому клиенто-проекту и интеграции. Тот же итог пишется в `integration_project.settings` (`sync_issue_kind` = `access` \| `other`, `sync_issue_message` - человеческая фраза без сырого ответа API) через `IntegrationSyncIssueStatus`; при успехе ключи снимаются; при сохранении формы клиенто-проекта служебные ключи не затираются (`mergePreserved`). В окне настроек фраза попадает в уже существующий баннер `integrationError` (Директ / Метрика / Google Таблицы) и такой же блок у Callibri / Битрикс24 / Поиска Яндекса; ползунок краснеет классом `yd-direct-error-toggle` |

### Collectors (фаза 1)

| Ключ | Интеграция | Таблица | UI |
|------|------------|---------|-----|
| `yandex_direct_daily_spend` | `yandex_direct` | `yandex_direct_daily_spendings` | Каналы: расход; Статистика: «Рекламный бюджет» |
| `yandex_direct_campaign_stats` | `yandex_direct` | `yandex_direct_campaign_stats` | Отчёты: «Общая статистика» (`{{yd.stats.*}}`). CAMPAIGN_PERFORMANCE_REPORT по дням (показы, клики, расход с/без НДС); уникальность `project_id` + `campaign_id` + `date` |
| `callibri_daily_leads` | `callibri` | `callibri_leads` (сырые) + `callibri_daily_lead_counts` (агрегат после фильтров) | Факт «Лиды» считает `ProjectKpiFactsService` из сырых + Метрика; дневной агрегат не затирается нулём при сбое API |
| `yandex_search_api_daily_positions` | `yandex_search_api` | `serp_positions` + `yandex_search_api_daily_top_percents` | Статистика: «% позиций в ТОП» (SEO + POSITIONS) |
| `bitrix24_labor` | `bitrix24` | `bitrix24_daily_labor` | Каналы: часы ролей (SEO-специалист, помощник, аналитик, ОРК) |
| `bitrix24_works` | `bitrix24` | `completed_works` | Отчёты: список `{{bitrix24.worklist}}` (закрытые пункты чек-листа задачи месяца + комментарии 💪 при включённом разборе). Порядок как в чек-листе (`Bitrix24ChecklistTree` по `SORT_INDEX` и `PARENT_ID`), не по дате галочки; вложенные пункты с `depth` сдвигаются вправо в Word (`w:ind`). Незакрытая группа вроде «Чек-лист 1» сама в отчёт не попадает и не увеличивает отступ детей. Год в названии читается и после скобок (`сентябрь (1) 2022`), чтобы старая задача не попала в отчёт другого года. Если тег в абзаце (маркер списка), `ListHandler` копирует абзац (`ReportTemplateProcessor::cloneParagraph`); если в строке таблицы - `cloneRow`. Месяц задачи сравнивается как календарный `Y-m` (`Bitrix24TaskSelection::monthInRange`), без `lt`/`gt` по поясам приложения и агентства. `completed_works.title` - TEXT, чтобы длинные пункты чек-листа не обрезались |
| `yandex_metrika` | `yandex_metrika` | `yandex_metrika_*` (суммы за месяц) | Отчёты, переменные `ym.*`. Все включённые отчёты проекта за один item. Ночью: месяц вчерашней даты с 1-го числа по вчера (`YandexMetrikaSyncPeriod->nightly`), не раньше месяца `sync_enabled_at`, прошлые месяцы не перекачиваются. Ручное обновление из Каналов/Статистики: выбранный период как есть (`requestedRange`), без отсечки по `sync_enabled_at`. Команда `metrika:sync` / backfill: с месяца `sync_enabled_at` по сегодня (`range`) |
| `google_sheets` | `google_sheets` | `google_sheets_monthly_spendings` | Каналы: «Программинг», «Копирайтер». Ссылка на таблицу и ключ служебной учётки - на уровне агентства; в клиенто-проекте только `is_enabled` + `sync_enabled_at`. Для типа `seo_promotion` интеграция включается по умолчанию (форма и миграция для проектов без строки); уже выключенные руками не трогаем. После удаления из формы сохраняется выключенный маркер `manually_removed`, чтобы SEO-автоподстановка не вернула карточку после сохранения. Строки листов «Программинг» / «Копирайтинг» сопоставляются по URL сайта проекта. Колонка «Статус оплаты»: явные форматы даты и даты со временем (`d.m.Y`, `d.m.Y H:i`, `Y-m-d H:i:s` и др.), числовые даты Google; без `Carbon::parse`, невозможные даты вроде `31.11.2026` отбрасываются. Ночью только открытый месяц по поясу агентства (в ночь на 1-е это уже новый месяц), закрытые не трогаем; ручное обновление и backfill: месяц конца периода, в том числе закрытый. Сбой листа: старые цифры листа сохраняются, шаг съёма считается ошибкой (`recordFailure` + одно уведомление `integrations.sync_failed`); отдельные «Перестали поступать данные…» по листам не создаём. Ошибка доступа (нет шаринга / нет ключа): «Откройте таблицу на почту служебной учётки» |

**Search API (даты и ночной режим):** API отдаёт только текущий снимок. Ночной съём пишет позиции с `check_date=target_date` (вчера по `agencies.time_zone`). Режим - отложенные заказы Яндекса: `POST /v2/web/searchAsync`, затем `GET operation.api.cloud.yandex.net/operations/{id}`; в `response.rawData` - та же выдача, что у синхронного поиска. Новые заказы только с 00:00 до 06:00 по Москве (UTC+3) **для той же календарной `local_date` агентства** и только после 00:01 по поясу агентства; общий `startRun` в 00:01 Search API не ставит - задачи дописывает `dispatchSearchApiIfDue` в текущий run. Если агентство уже после 00:01, а Москва ещё накануне (например Екатеринбург 00:01 = 22:01 МСК) - ждём открытия окна, `missed` не ставим. После `local_date 06:00` МСК без задачи - явный `failed` item. Номера операций хранятся в `yandex_search_api_deferred_orders`. Минимум до опроса - `deferred_min_wait_seconds` (по умолчанию 300 с / 5 минут; в тестах допустим `0`, тогда опрос в том же проходе после POST); результат хранится до 12 часов; ожидание - `IntegrationSyncResult::defer` без траты `attempts`. Опрос уже принятых заказов отделён от права слать новые: день старше «вчера» всё ещё забирает выдачу, пока жив TTL; если снимок потерян или ночная задача (`collect`, `requireCompleteSnapshot`) впервые дошла уже после смены даты без заказов и без позиций - явная ошибка, не ложный `success`. `integrations:backfill` / `collectRange` пересчитывают ТОП по сохранённым позициям: не заходят в `processDeferredDay` (не трогают Ordered/TTL), не обрываются на `incomplete` и не требуют полноты по текущему списку фраз. Постановка Search API в run идемпотентна (`unique` run+project+collector). Ожидание только Search API не блокирует ручное обновление Каналов/Статистики (`IntegrationSyncRunRepository::hasRunning` смотрит на остальные collectors). HTTP 429 на GET operations не сбрасывает `operation_id` (отдельная пауза `operations_min_interval_ms`). `ProcessIntegrationSyncItem` - `ShouldBeUniqueUntilProcessing` + атомарный захват `Pending`→`Processing`; `resumePendingSearchApiItems` не трогает свежий defer и возвращает зависший Processing. Кнопка «Обновить данные» Search API не вызывает (`collectorsForProject` пропускает ключ); если среди проектов есть включённый Search API, в плашку добавляется «Данные по позициям обновляются только ночью.» (`searchApiNightOnlyRefreshNote`), в колокольчик фразу не кладём. Дни с незавершённым съёмом - `yandex_search_api_incomplete_days`: прежний полный `%` не затирается частичным. В одном клиенто-проекте не больше `max_phrases_per_run` непустых фраз (по умолчанию 200) по всем регионам: форма и импорт `.docx` считают сумму по всем регионам; сервер отклоняет сверх лимита при изменении фраз и при включении интеграции. Уже сохранённый включённый список длиннее лимита можно оставить, если фразы в БД те же (`PhraseDuplicateHelper::regionsMatch` через `getIntegrationSettingsForProject`). Credentials: `YANDEX_SEARCH_API_API_KEY` + `YANDEX_SEARCH_API_FOLDER_ID`. Квота заказа: 1 в секунду на ключ; пауза и `Retry-After` как раньше. HTTP 401/403 - без `requeue`. Просроченный заказ без выдачи помечается ошибкой и на следующую ночь заказывается снова.

Новый источник: реализовать collector → добавить в `IntegrationSyncDispatcher::defaultCollectors()` → таблица агрегата. Отдельные `Schedule::command` для интеграций не заводим: ночью всё идёт через `integrations:dispatch-due-syncs`. Команды `metrika:sync {report}` и `google-sheets:sync-spendings` остались только для ручного запуска.

Staging: cron `schedule:run` + Supervisor `queue:work --sleep=1 --tries=1 --timeout=600` (10 мин на одну ручную задачу проекта; ночной `ProcessIntegrationSyncItem` сам задаёт `$timeout = 600`, те же 10 минут). Расписание в `bootstrap/app.php` → `withSchedule()`.

### Диагностика пропусков

Ячейка `-` = нет строки в дневной таблице за день (нуль пишется как `0` / `0.00`).

```sql
-- Direct (расход по аккаунту)
SELECT date, cost_without_vat, cost_with_vat
FROM yandex_direct_daily_spendings
WHERE project_id = ? AND date BETWEEN 'YYYY-MM-DD' AND 'YYYY-MM-DD'
ORDER BY date;

-- Direct (кампании для отчёта)
SELECT date, campaign_id, campaign_name, impressions, clicks, cost_with_vat
FROM yandex_direct_campaign_stats
WHERE project_id = ? AND date BETWEEN 'YYYY-MM-DD' AND 'YYYY-MM-DD'
ORDER BY date, campaign_id;

-- Callibri
SELECT date, leads_count
FROM callibri_daily_lead_counts
WHERE project_id = ? AND date BETWEEN 'YYYY-MM-DD' AND 'YYYY-MM-DD'
ORDER BY date;

SELECT i.id, r.target_date, i.collector, i.status, i.attempts, i.last_error
FROM integration_sync_items i
JOIN integration_sync_runs r ON r.id = i.run_id
WHERE i.project_id = ?
ORDER BY r.target_date, i.collector;
```

### Backfill и bulk refresh

`integrations:dispatch-due-syncs --force` — не больше одного run на local_date (не для диапазона).

1. Каналы / Статистика → иконка обновления данных (`IntegrationMetricsRefreshService::refreshReportData`, один `IntegrationApiThrottle::consume()`; в Каналах дополнительно бюджет Директа без второго consume).
2. Ops:

```bash
sudo -u www-data php artisan integrations:backfill \
  --project=1 --from=2026-08-04 --to=2026-08-06
# или один collector:
sudo -u www-data php artisan integrations:backfill \
  --project=1 --from=2026-08-04 --to=2026-08-06 --collector=callibri_daily_leads
```

Alias: `integrations:backfill-direct-spend` (только Direct).

## ДРС (движение рекламных средств)

Экран `/drs` (`resources/views/pages/drs/`), пункт меню «ДРС». Данные: `payments` + `payment_operations`, логика: `PaymentService`, запросы: `PaymentRepository`.

**Приём из 1С** (`POST /api/1c-integration/payments`, тот же обработчик на `POST /api/processOperations` - адрес SAO, при переезде в 1С меняется только домен). 1С сама присылает пакеты примерно раз в час, чаще всего пустые. Контракт как в SAO:

- `login`, `password` - пользователь Касини (пароль проверяется `Hash::check`; хеш из SAO не подходит, пользователя для 1С создать в Касини).
- `data` - массив платежей, может быть пустым (ответ 200).
- `InnPayer` - лишние символы убираются, допустимо 10 (юрлицо) или 12 цифр (ИП). Для обычного поступления обязателен.
- `invoices[].order` - номер строки из 1С; если не пришел, порядковый номер в массиве.
- `Canceled = true` - обязательны только номер, дата и `Canceled: true`. ИНН, сумма, счета и назначение не нужны. Отмена ищет платеж в пределах года даты.
- Номер платежа 1С уникален в пределах года даты платежа (`PaymentRepository::findByNumber`): 1С начинает нумерацию заново каждый год.

Изменения внутри:

- `syncInvoices` обновляет строки по `(payment_id, order)` вместо удаления и пересоздания: правки пользователя (кредит, сбор, статус, комментарий) не теряются при повторной выгрузке.
- Неотправленную операцию (даже открытую) повтор 1С пересчитывает атомарно: поступление, пополнение, сбор и кабинет; возврат кредита и ответ «Да, учесть» сохраняются. Уже отправленную в кабинет пакет 1С не меняет.
- Строка, скрытая человеком (`hidden_by_user`), повторным пакетом не восстанавливается. Строка, пропавшая из пакета и пришедшая снова без скрытия человеком, восстанавливается без дубля.
- `upsertPayment` / `findByNumber` ищут только платежи с `source = 1C`: номера ручных кредитов (1, 2, 3...) не пересекаются с номерами 1С.
- Новый платеж 1С: событие `FundsReceived` менеджеру клиента, если у клиента есть клиенто-проект с интеграцией `1c_ad_budget_flow`.
- Исторические операции после миграции схемы: отдельный шаг заполняет сбор и «Поступит в кабинет» только у нетронутых строк (не открыты, не отправлены, сбор и кабинет еще 0, пополнение > 0). Если пополнения нет, ноль не трогаем: считать не из чего.

**Сбор 3%** (`FeeType::feeFrom`): в кабинет уходит `пополнение / 1,03`, сбор = остаток. 77 500 ₽ → 75 242,72 ₽ в кабинет, 2 257,28 ₽ сбор.

Сбор не выбирается в окне операции: он задается в карточке клиента («Расчет сбора 3% в ДРС»). `clients.ad_fee_type = none` действует с `clients.ad_fee_changed_at` (обязательна для `none`): операции с датой раньше этой даты считаются со сбором 3%, с этой даты и позже - без сбора (`PaymentService::clientFeeType`). Значение `fee_included` из формы сервер не принимает. Канал (`advertising_system`) обязателен при сохранении с правом правки: и в кредите, и в операции из 1С.

**Кредит:** `credit_amount` минус - выдан клиенту (ручная операция, `source = manual`), плюс - возврат из поступления 1С. Пополнение по умолчанию = `поступление − credit_amount`. Задолженность клиента = сумма `credit_amount` по нескрытым операциям. Номер кредита - своя нумерация (`max(number) + 1` среди `source = manual`, включая удаленные); создание идет под `Cache::lock('drs:manual-payment-number')`, чтобы одновременные сохранения не получили один номер. Уникальный индекс `(source, number)` не ставим: 1С может повторно прислать номер отмененного платежа. Выдача кредита и смена клиента у ручной операции проверяют доступ к клиенту теми же правилами, что список клиентов на экране.

**Задолженность по сбору:** собственный сбор (`fee_amount - included_fee_debt`) операций клиента без галочки «Сбор в копилке» (`is_fee_in_piggy_bank = false`) минус уже вычтенный `included_fee_debt`. Отключение новых начислений («Не взимаем сбор») старый долг не обнуляет. Чтение долга, запись операции и погашение идут в одной транзакции под `Cache::lock('drs:fee-debt:{clientId}')`; при переносе кредита блокируются оба клиента. В тексте уведомления одна сумма на клиента в окне любой его операции (вычет самой операции возвращается: вопрос про долг до ответа). «Да, учесть» добавляет к сбору платежа только долг других платежей (`getClientFeeDebt(клиент, id операции)`): свой сбор уже в «Сбор 3%». Если других долгов нет или в окне отмечен «Статус платежа» (платеж уже в кабинете), вопрос не показывается и «Сохранить» им не блокируется. Уведомление стоит над «Пополнение кабинета».

При сохранении с «Да, учесть» платежи, чей сбор вошел в сумму, получают `fee_settled_in_operation_id` (от старых к новым, пока не наберется вычтенная сумма; частично вошедший тоже отмечается, его остаток остается в задолженности). Операция не отмечает саму себя и операцию, где учтен ее собственный сбор: иначе две операции заблокировали бы друг друга. На таких платежах галочка «Сбор в копилке» заблокирована (UI и `toggleFlag` / `saveOperation`), подсказка: «Сбор по этому платежу был учтен в операции №N, дд.мм.гггг». «Не нужно» с сохранением или удаление операции из ДРС снимает отметки.

**Удаление из ДРС** (только `full advertising funds movement`): `PaymentOperation` с `SoftDeletes` и `hidden_by_user = true`; платеж 1С остается (нужен для Сверки).

**Видимость:** право `clients and projects all` или `full advertising funds movement` - все клиенты; иначе клиенты, где пользователь менеджер или специалист проекта, плюс клиенты без менеджера (неузнанный ИНН). Тот же фильтр проверяется при кредите и смене клиента. Виджет слева фильтрует по клиенто-проекту: операции этого проекта и операции клиента без проекта.

**Права:** `advertising funds movement` read - экран, edit/full - правка, full - все операции и удаление из ДРС; `... status` и `... invoice` - видимость (read) и изменение (edit/full) колонок «Статус» и «Счет выставлен». Изменение галочек пишет `*_changed_at/by` (подсказка «Изменено: дата (Имя)»). Статус «отправлен» без даты ставит дату отправки = сегодня.

**Уведомление о необработанных:** `drs:notify-unprocessed` ежедневно в 09:00. Поступления 1С старше 3 рабочих дней, не открытые и не отправленные в кабинет: событие `FundsIncomeUnprocessed`, один раз (`unprocessed_notified_at`).

## Стенды PR и OAuth-дверь

### Роли адресов

| Адрес | Роль |
|---|---|
| `prN.test.casini.ru` | Стенд одного PR (`/var/www/casini-pr-N`, БД `casini_pr_N`) |
| `test.casini.ru` | Сборка `master` и дверь OAuth для стендов (`/var/www/casini`) |
| `casini.ru` | Прод (релизы выпускаются текущим способом) |

DNS: одна A-запись `*.test.casini.ru` → `193.107.239.233` (в панели регистратора). Без неё `prN` не откроется.

На `/var/www/casini` **запрещён** точечный накат файлов из feature-веток. Проверка ветки — только через `scripts/pr-stand.sh`.

Версия в UI: `storage/app/deploy-commit.txt` (или `deploy-commit.txt`) → компонент `x-layout.deploy-commit` (серый короткий SHA справа внизу). Для записи на текущем окружении есть `scripts/write-deploy-commit.sh`.

Стенд `pr-stand.sh`: изолированный пользователь `casini-pr-N`, код передаётся архивом локального проверенного коммита без `git clone` на сервере и без смешивания `|` и heredoc; свой `.env` собирает `casini-pr-N`, целиком с test не копирует. Берёт адрес стенда, новый `APP_KEY`, БД `casini_pr_N`, `QUEUE_CONNECTION=sync`, ключи Директа/Метрики/капчи/Google Таблиц/Callibri и `OAUTH_BRIDGE_SECRET` из `/etc/casini/pr-stand.env`, сессию (`SESSION_DRIVER` / `SESSION_LIFETIME` и соседние без `SESSION_DOMAIN`), кэш, диск, язык. Никогда не берёт `DB_URL`, почту, `SESSION_DOMAIN` и чужой `APP_KEY`. При `up` создаётся `admin` со случайным паролем (выводится в `STAND_ADMIN_CREDENTIALS`), без `UserSeeder`; если админ не создался, скрипт останавливается. Nginx закрыт `auth_basic` (кроме `/.well-known/acme-challenge/` для Certbot); при `update` с уже выпущенным сертификатом Nginx сразу на 443, ошибка Certbot = ошибка скрипта. Сборку `public/build` готовят во worktree SHA ветки: сначала `composer install` (нужен `vendor` для Livewire в Vite), затем `npm run build`, доставляют на стенд от `casini-pr-N` и только потом проверяют `https://prN.../login` (HTTP 200, форма входа и короткий SHA).

### Дверь OAuth для стендов (Директ / Метрика)

Яндекс принимает только `YANDEX_*_REDIRECT_URI` с `test.casini.ru`. На стенде в Яндекс уходит короткий подписанный `state` (номер + хост + провайдер + срок); контекст лежит в кэше стенда 15 минут. Callback на `test` пересылает `code` (или отказ `error`) на `prN` без обмена токенов (гость может только переслать валидную подпись для соответствующего провайдера). Обмен кода на ключи делает стенд/test/prod только для вошедшего пользователя: `state` проверяется на владельца и сессию **до** атомарного погашения в кэше. На test/prod без двери `state` по-прежнему Crypt, внутрь добавлены пользователь, сессия и одноразовый номер.

Переменная: `OAUTH_BRIDGE_SECRET` (только `test` + стенды, не прод). Значение одно и то же; в git/чат не писать.

Скрипты: `scripts/pr-stand.sh`, `scripts/write-deploy-commit.sh`.
