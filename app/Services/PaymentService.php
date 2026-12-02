<?php

namespace App\Services;

use App\Data\Payment\DrsOperationData;
use App\Data\Payment\DrsOperationFormData;
use App\Data\Payment\InvoiceData;
use App\Data\Payment\PaymentData;
use App\Dictionaries\TimeZoneDictionary;
use App\Enums\AdvertisingSystem;
use App\Enums\FeeType;
use App\Enums\PaymentSource;
use App\Enums\PermissionGroup;
use App\Events\Notifications\FundsIncomeUnprocessed;
use App\Events\Notifications\FundsReceived;
use App\Models\Client;
use App\Models\Payment;
use App\Models\PaymentOperation;
use App\Models\Project;
use App\Models\User;
use App\Repositories\AgencyRepository;
use App\Repositories\ClientRepository;
use App\Repositories\Interfaces\PaymentRepositoryInterface;
use App\Support\ClientsAndProjectsPermissions;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Log;
use Spatie\LaravelData\DataCollection;

class PaymentService
{
    public const AD_BUDGET_FLOW_INTEGRATION = '1c_ad_budget_flow';

    public const UNPROCESSED_WORKING_DAYS = 3;

    private ?string $agencyTimezone = null;

    public function __construct(
        private PaymentRepositoryInterface $paymentRepo,
        private ClientRepository $clientRepo,
        private ConnectionInterface $db,
        private AgencyRepository $agencyRepository
    ) {}

    public function processPayments(iterable $payments): void
    {
        foreach ($payments as $paymentData) {
            try {
                $this->processPayment($paymentData);
            } catch (\Exception $e) {
                Log::error('Payment processing failed', [
                    'error' => $e->getMessage(),
                    'data' => $paymentData->toArray(),
                ]);
            }
        }
    }

    /**
     * @return Collection<int, DrsOperationData>
     */
    public function getMonthOperations(User $user, CarbonInterface $month, ?int $projectId, bool $onlyNew): Collection
    {
        return $this->paymentRepo
            ->getOperationsForPeriod(
                $month->copy()->startOfMonth(),
                $month->copy()->endOfMonth(),
                $this->visibleForUserId($user),
                $projectId,
                $onlyNew
            )
            ->map(fn (PaymentOperation $operation) => $this->toRowData($operation));
    }

    /**
     * Открывает операцию в окне: снимает метку «новая» и подставляет пополнение по умолчанию.
     */
    public function openOperation(User $user, int $operationId): ?DrsOperationFormData
    {
        $operation = $this->paymentRepo->findOperation($operationId, $this->visibleForUserId($user));

        if ($operation === null) {
            return null;
        }

        $isUntouched = $operation->opened_at === null;

        if ($isUntouched) {
            $this->paymentRepo->updateOperation($operation, ['opened_at' => now()]);
        }

        $client = $operation->payment->client;

        return DrsOperationFormData::from([
            'id' => $operation->id,
            'isManual' => $operation->payment->source === PaymentSource::MANUAL,
            'number' => $operation->payment->number,
            'operationDate' => $operation->payment->received_date->toDateString(),
            'sentDate' => $operation->ad_cabinet_sent_date?->toDateString(),
            'bankAmount' => $operation->bank_received_amount,
            'creditAmount' => $operation->credit_amount,
            'clientId' => $client->id,
            'projectId' => $operation->project_id,
            'managerId' => $operation->manager_id ?? $client->manager_id,
            'advertisingSystem' => $operation->advertising_system?->value,
            'feeIncluded' => ($operation->advertising_system?->chargesAdFee() ?? true)
                && $this->clientFeeType($client, $operation->payment->received_date) === FeeType::THREE_PERCENT,
            'topUpAmount' => $this->topUpAmount($operation->bank_received_amount, $operation->credit_amount),
            'includeFeeDebt' => $operation->included_fee_debt > 0,
            'includedFeeDebt' => $operation->included_fee_debt,
            'isSentToCabinet' => $operation->is_sent_to_cabinet,
            'isFeeInPiggyBank' => $operation->is_fee_in_piggy_bank,
            'feeSettledLabel' => $this->feeSettledLabel($operation),
            'isInvoiceIssued' => $operation->is_invoice_issued,
            'comment' => $operation->comment,
            'paymentDetails' => $operation->payment_details,
        ]);
    }

    public function newCreditForm(): DrsOperationFormData
    {
        return DrsOperationFormData::from([
            'isManual' => true,
            'operationDate' => $this->agencyToday()->toDateString(),
            'paymentDetails' => PaymentSource::MANUAL->label(),
        ]);
    }

    /**
     * Менеджер операции всегда берется из карточки клиента в «Клиенты и клиенто-проекты».
     */
    public function getClientManagerId(int $clientId): ?int
    {
        return $this->clientRepo->findModel($clientId)?->manager_id;
    }

    /**
     * Тот же список, что getClientOptions: чужой clientId не раскрывает менеджера, проекты и долги.
     */
    public function userCanAccessClient(User $user, int $clientId): bool
    {
        return $this->clientRepo->isClientVisibleFor($clientId, $this->visibleForUserId($user));
    }

    /**
     * Сбор не выбирается в окне: он следует каналу и настройке клиента на дату операции.
     */
    public function isFeeIncluded(?int $clientId, CarbonInterface|string|null $operationDate, ?string $advertisingSystem): bool
    {
        if (AdvertisingSystem::tryFrom((string) $advertisingSystem)?->chargesAdFee() === false) {
            return false;
        }

        $client = $clientId === null ? null : $this->clientRepo->findModel($clientId);

        return $client === null || $this->clientFeeType($client, $operationDate) === FeeType::THREE_PERCENT;
    }

    /**
     * «Не взимаем сбор» действует с даты изменения расчета; операции до нее остаются со сбором 3%.
     */
    private function clientFeeType(Client $client, CarbonInterface|string|null $operationDate): FeeType
    {
        if ($client->ad_fee_type !== FeeType::NONE) {
            return FeeType::THREE_PERCENT;
        }

        $date = $operationDate === null || $operationDate === '' ? $this->agencyToday() : Carbon::parse($operationDate);

        return $client->ad_fee_changed_at !== null && $date->lt($client->ad_fee_changed_at)
            ? FeeType::THREE_PERCENT
            : FeeType::NONE;
    }

    /**
     * Пополнение кабинета не вводится: поступление минус кредит (возврат кредита уменьшает пополнение).
     */
    private function topUpAmount(float $bankAmount, float $creditAmount): float
    {
        return round($bankAmount - $creditAmount, 2);
    }

    /**
     * Кредитная задолженность клиента: минус - клиент должен агентству.
     */
    public function getClientCreditDebt(int $clientId): float
    {
        return round((float) $this->paymentRepo->getClientOperations($clientId)->sum('credit_amount'), 2);
    }

    /**
     * Задолженность по сбору: уже записанный сбор платежей без галочки «Сбор в копилке» минус долг, уже вычтенный кнопкой «Да, учесть».
     * Отключение новых начислений у клиента старый долг не обнуляет.
     */
    public function getClientFeeDebt(int $clientId, ?int $exceptOperationId = null): float
    {
        $operations = $this->paymentRepo->getClientOperations($clientId, $exceptOperationId);

        $notInPiggyBank = $operations
            ->reject(fn (PaymentOperation $operation) => $operation->is_fee_in_piggy_bank)
            ->sum(fn (PaymentOperation $operation) => $this->ownFee($operation));
        $included = $operations->sum('included_fee_debt');

        return round(max(0, $notInPiggyBank - $included), 2);
    }

    /**
     * @return array{fee: float, cabinet: float, includedFeeDebt: float}
     */
    public function calculate(DrsOperationFormData $form, float $feeDebt): array
    {
        $topUp = max(0, round($form->topUpAmount, 2));
        $fee = ($form->feeIncluded ? FeeType::THREE_PERCENT : FeeType::NONE)->feeFrom($topUp);
        $includedFeeDebt = $form->includeFeeDebt ? min($feeDebt, max(0, $topUp - $fee)) : 0.0;

        return [
            'fee' => round($fee + $includedFeeDebt, 2),
            'cabinet' => round($topUp - $fee - $includedFeeDebt, 2),
            'includedFeeDebt' => round($includedFeeDebt, 2),
        ];
    }

    /**
     * @param  array{edit: bool, status: bool, invoice: bool}  $can
     */
    public function saveOperation(User $user, DrsOperationFormData $form, array $can): void
    {
        $operation = $this->paymentRepo->findOperation((int) $form->id, $this->visibleForUserId($user));

        if ($operation === null) {
            throw ValidationException::withMessages(['form' => 'Операция не найдена']);
        }

        $attributes = $this->checkboxAttributes($operation, $user, $form, $can);

        if (! $can['edit']) {
            $this->paymentRepo->updateOperation($operation, $attributes);

            return;
        }

        $isManual = $operation->payment->source === PaymentSource::MANUAL;
        $oldClientId = $operation->payment->client_id;
        $clientId = $isManual ? (int) $form->clientId : $oldClientId;
        $this->ensureClientVisible($user, $clientId);

        $form->topUpAmount = $this->topUpAmount(
            $operation->bank_received_amount,
            $isManual ? $operation->credit_amount : $form->creditAmount
        );
        $this->validateForm($form, false);
        $form->managerId = $clientId === $oldClientId && $operation->manager_id !== null
            ? $operation->manager_id
            : $this->getClientManagerId($clientId);
        $form->feeIncluded = $this->isFeeIncluded($clientId, $operation->payment->received_date, $form->advertisingSystem);
        $attributes += $this->detailAttributes($form);

        if (! $isManual) {
            $attributes['credit_amount'] = round($form->creditAmount, 2);
        }

        $this->withClientFeeDebtLocks([$oldClientId, $clientId], function () use (
            $operation,
            $attributes,
            $form,
            $isManual,
            $oldClientId,
            $clientId
        ) {
            $this->db->transaction(function () use (
                $operation,
                $attributes,
                $form,
                $isManual,
                $oldClientId,
                $clientId
            ) {
                $money = $this->moneyAttributes($form, $this->getClientFeeDebt($clientId, $operation->id));
                $attributes += $money;

                if ($isManual && $clientId !== $oldClientId) {
                    $this->settleFeeDebt($operation, $oldClientId, 0);
                    $this->paymentRepo->updateManualPayment($operation->payment, [
                        'client_id' => $clientId,
                    ]);
                    $operation->setRelation('payment', $operation->payment->fresh());
                } elseif ($isManual) {
                    $this->paymentRepo->updateManualPayment($operation->payment, [
                        'client_id' => $clientId,
                    ]);
                }

                $this->paymentRepo->updateOperation($operation, $attributes);
                $this->settleFeeDebt($operation->fresh(['payment']), $clientId, $attributes['included_fee_debt']);
            });
        });
    }

    /**
     * @param  array{edit: bool, status: bool, invoice: bool}  $can
     */
    public function createCredit(User $user, DrsOperationFormData $form, array $can): void
    {
        $form->managerId = $form->clientId === null ? null : $this->getClientManagerId($form->clientId);
        $this->validateForm($form, true);

        $clientId = (int) $form->clientId;
        $this->ensureClientVisible($user, $clientId);
        $form->feeIncluded = $this->isFeeIncluded($clientId, $form->operationDate, $form->advertisingSystem);
        $form->creditAmount = -abs($form->creditAmount);
        $form->topUpAmount = $this->topUpAmount(0, $form->creditAmount);

        $this->withClientFeeDebtLocks([$clientId], function () use ($user, $form, $can, $clientId) {
            // Номер кредита = максимум + 1: без блокировки два одновременных сохранения получат один номер.
            Cache::lock('drs:manual-payment-number', 10)->block(5, function () use ($user, $form, $can, $clientId) {
                $this->db->transaction(function () use ($user, $form, $can, $clientId) {
                    $attributes = ['credit_amount' => round($form->creditAmount, 2), 'opened_at' => now()]
                        + $this->moneyAttributes($form, $this->getClientFeeDebt($clientId))
                        + $this->detailAttributes($form);

                    $operation = $this->paymentRepo->createManualOperation(
                        $clientId,
                        Carbon::parse($form->operationDate ?: $this->agencyToday()->toDateString()),
                        $attributes
                    );
                    $this->paymentRepo->updateOperation(
                        $operation,
                        $this->checkboxAttributes($operation, $user, $form, $can)
                    );
                    $this->settleFeeDebt($operation, $clientId, $attributes['included_fee_debt']);
                });
            });
        });
    }

    public function toggleFlag(User $user, int $operationId, string $flag, bool $value): void
    {
        if (! in_array($flag, ['is_sent_to_cabinet', 'is_fee_in_piggy_bank', 'is_invoice_issued'], true)) {
            return;
        }

        $operation = $this->paymentRepo->findOperation($operationId, $this->visibleForUserId($user));

        if ($operation === null || ($flag === 'is_fee_in_piggy_bank' && $operation->feeSettledIn !== null)) {
            return;
        }

        $attributes = [$flag => $value];

        if ($flag === 'is_sent_to_cabinet') {
            $attributes += $this->statusAttributes($operation, $user, $value);
        } elseif ($flag === 'is_invoice_issued') {
            $attributes += ['invoice_changed_at' => now(), 'invoice_changed_by' => $user->id];
        }

        $this->paymentRepo->updateOperation($operation, $attributes);
    }

    public function hideOperation(User $user, int $operationId): void
    {
        $operation = $this->paymentRepo->findOperation($operationId, $this->visibleForUserId($user));

        if ($operation !== null) {
            $this->paymentRepo->hideOperation($operation);
        }
    }

    /**
     * @return Collection<int, array{id: int, name: string}>
     */
    public function getClientOptions(User $user): Collection
    {
        return $this->clientRepo->getVisibleClients($this->visibleForUserId($user))
            ->map(fn (Client $client) => ['id' => $client->id, 'name' => $client->name])
            ->values();
    }

    /**
     * @return Collection<int, array{id: int, name: string}>
     */
    public function getClientProjectOptions(User $user, int $clientId): Collection
    {
        if (! $this->userCanAccessClient($user, $clientId)) {
            return collect();
        }

        return $this->clientRepo->getClientProjects($clientId)
            ->map(fn (Project $project) => ['id' => $project->id, 'name' => $project->name])
            ->values();
    }

    public function getLastImportAt(): ?CarbonInterface
    {
        return $this->paymentRepo->getLastImportAt()
            ?->timezone($this->agencyTimezone());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function getAdvertisingSystemOptions(): array
    {
        return array_map(
            fn (AdvertisingSystem $system) => ['value' => $system->value, 'label' => $system->label()],
            AdvertisingSystem::cases()
        );
    }

    /**
     * Поступления из 1С без обработки дольше трех рабочих дней: уведомление менеджеру один раз.
     */
    public function notifyUnprocessed(?CarbonInterface $today = null): int
    {
        $receivedBefore = ($today ?? today())->copy()->subWeekdays(self::UNPROCESSED_WORKING_DAYS);
        $operations = $this->paymentRepo->getUnprocessedOperations($receivedBefore);
        $projectsByClientId = $this->clientRepo->getActiveProjectsWithIntegrationForClients(
            $operations->map(fn (PaymentOperation $operation) => $operation->payment->client_id)->unique()->values()->all(),
            self::AD_BUDGET_FLOW_INTEGRATION
        );
        $count = 0;

        foreach ($operations as $operation) {
            $client = $operation->payment->client;
            $userId = $operation->manager_id ?? $client->manager_id;
            $project = $projectsByClientId->get($client->id);

            if ($userId !== null && $project !== null) {
                event(new FundsIncomeUnprocessed(
                    userId: $userId,
                    projectId: $project->id,
                    projectName: $project->name,
                    clientId: $client->id,
                    clientName: $client->name,
                    amount: $operation->bank_received_amount,
                    docNo: $operation->payment->number,
                    postedAt: Carbon::parse($operation->payment->received_date),
                ));
                $count++;
            }

            $this->paymentRepo->updateOperation($operation, ['unprocessed_notified_at' => now()]);
        }

        return $count;
    }

    private function processPayment(PaymentData $data): void
    {
        if ($data->Canceled) {
            $this->db->transaction(fn () => $this->cancelPayment($data));

            return;
        }

        $client = $this->resolveClient($data);

        $this->withClientFeeDebtLocks([$client->id], function () use ($data, $client) {
            $this->db->transaction(function () use ($data, $client) {
                $payment = $this->paymentRepo->upsertPayment(
                    $data->PaymentNumber,
                    Carbon::parse($data->PaymentDate),
                    $client->id
                );

                $this->paymentRepo->syncInvoices(
                    $payment,
                    $this->parseInvoices($data->invoices ?? InvoiceData::collection([])),
                    $data->Purpose ?? ''
                );

                $this->applyFeeAfterSync($payment, $client);

                if ($payment->wasRecentlyCreated) {
                    $this->notifyFundsReceived($payment, $client, (float) ($data->Total ?? 0));
                }
            });
        });
    }

    /**
     * Неотправленную операцию пересчитывает по новой сумме из 1С, сохраняя возврат кредита и ответ «Да, учесть».
     * Уже отправленную в кабинет не меняет.
     */
    private function applyFeeAfterSync(Payment $payment, Client $client): void
    {
        foreach ($this->paymentRepo->getPaymentOperations($payment) as $operation) {
            if ($operation->is_sent_to_cabinet) {
                continue;
            }

            $feeIncluded = ($operation->advertising_system?->chargesAdFee() ?? true)
                && $this->clientFeeType($client, $payment->received_date) === FeeType::THREE_PERCENT;
            $topUp = $this->topUpAmount($operation->bank_received_amount, $operation->credit_amount);
            $ownFee = ($feeIncluded ? FeeType::THREE_PERCENT : FeeType::NONE)->feeFrom($topUp);
            $includeDebt = $operation->included_fee_debt > 0;
            $feeDebt = $includeDebt ? $this->getClientFeeDebt($client->id, $operation->id) : 0.0;
            $includedFeeDebt = $includeDebt ? min($feeDebt, max(0, $topUp - $ownFee)) : 0.0;

            $this->paymentRepo->updateOperation($operation, [
                'cabinet_top_up_amount' => $topUp,
                'fee_included' => $feeIncluded,
                'fee_amount' => round($ownFee + $includedFeeDebt, 2),
                'included_fee_debt' => round($includedFeeDebt, 2),
                'ad_cabinet_amount' => round($topUp - $ownFee - $includedFeeDebt, 2),
            ]);

            if ($includeDebt) {
                $this->settleFeeDebt($operation->fresh(['payment']), $client->id, $includedFeeDebt);
            }
        }
    }

    private function notifyFundsReceived(Payment $payment, Client $client, float $amount): void
    {
        $project = $this->notificationProject($client);

        if ($client->manager_id === null || $project === null) {
            return;
        }

        event(new FundsReceived(
            userId: $client->manager_id,
            projectId: $project['id'],
            projectName: $project['name'],
            clientId: $client->id,
            clientName: $client->name,
            amount: $amount,
            docNo: $payment->number,
            postedAt: Carbon::parse($payment->received_date),
        ));
    }

    /**
     * Клиенто-проект клиента с включенной интеграцией «1С движение рекламных средств».
     *
     * @return array{id: int, name: string}|null
     */
    private function notificationProject(Client $client): ?array
    {
        $project = $this->clientRepo->findClientProjectWithIntegration($client->id, self::AD_BUDGET_FLOW_INTEGRATION);

        return $project === null ? null : ['id' => $project->id, 'name' => $project->name];
    }

    private function parseInvoices(DataCollection $invoices): DataCollection
    {
        return InvoiceData::collection(
            $invoices->toCollection()->map(function ($invoice) {
                return [
                    'invoice_number' => $invoice->invoiceNumber,
                    'invoice_date' => $invoice->invoiceDate,
                    'sum' => $invoice->sum,
                    'order' => $invoice->order,
                ];
            })->all()
        );
    }

    private function resolveClient(PaymentData $data): Client
    {
        return Client::firstOrCreate(
            ['inn' => (string) $data->InnPayer],
            ['name' => (string) ($data->Payer ?? $data->InnPayer)]
        );
    }

    private function cancelPayment(PaymentData $data): void
    {
        if ($payment = $this->paymentRepo->findByNumber($data->PaymentNumber, $data->PaymentDate)) {
            $this->paymentRepo->deleteWithOperations($payment);
        }
    }

    private function visibleForUserId(User $user): ?int
    {
        $seesAll = ClientsAndProjectsPermissions::userCanSeeAll($user)
            || $user->hasAnyPermission(['full '.PermissionGroup::ADVERTISING_FUNDS_MOVEMENT->value]);

        return $seesAll ? null : $user->id;
    }

    private function ensureClientVisible(User $user, int $clientId): void
    {
        if (! $this->userCanAccessClient($user, $clientId)) {
            throw ValidationException::withMessages(['form.clientId' => 'Клиент недоступен']);
        }
    }

    /**
     * @param  list<int>  $clientIds
     */
    private function withClientFeeDebtLocks(array $clientIds, callable $callback): mixed
    {
        $ids = array_values(array_unique(array_map('intval', $clientIds)));
        sort($ids);

        $run = $callback;

        foreach (array_reverse($ids) as $id) {
            $previous = $run;
            $run = fn () => Cache::lock('drs:fee-debt:'.$id, 10)->block(5, $previous);
        }

        return $run();
    }

    private function validateForm(DrsOperationFormData $form, bool $isCredit): void
    {
        $errors = [];

        if ($isCredit && round($form->creditAmount, 2) == 0.0) {
            $errors['form.creditAmount'] = 'Укажите сумму кредита';
        }

        if ($form->clientId === null) {
            $errors['form.clientId'] = 'Выберите клиента';
        }

        if ($isCredit && $form->clientId !== null && $form->managerId === null) {
            $errors['form.managerId'] = 'У клиента не назначен менеджер в «Клиенты и клиенто-проекты»';
        }

        if (AdvertisingSystem::tryFrom((string) $form->advertisingSystem) === null) {
            $errors['form.advertisingSystem'] = 'Выберите канал';
        }

        if ($form->topUpAmount < 0) {
            $errors['form.topUpAmount'] = 'Сумма пополнения не может быть отрицательной';
        }

        if ($form->projectId !== null && $form->clientId !== null
            && ! $this->projectBelongsToClient($form->projectId, $form->clientId)) {
            $errors['form.projectId'] = 'Клиенто-проект не относится к клиенту';
        }

        $today = $this->agencyToday()->toDateString();

        if ($isCredit && $form->operationDate && Carbon::parse($form->operationDate)->toDateString() > $today) {
            $errors['form.operationDate'] = 'Дата операции не может быть в будущем';
        }

        if ($form->sentDate && Carbon::parse($form->sentDate)->toDateString() > $today) {
            $errors['form.sentDate'] = 'Дата отправки в кабинет не может быть в будущем';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Сбор самого платежа, без долга по прошлым платежам, вычтенного в нем.
     */
    private function ownFee(PaymentOperation $operation): float
    {
        return max(0, round($operation->fee_amount - $operation->included_fee_debt, 2));
    }

    /**
     * Платежи, чей сбор вошел в «Да, учесть», от старых к новым; на них галочка «Сбор в копилке» блокируется.
     * Платеж, вошедший частично, тоже блокируется: остаток его сбора остается в задолженности.
     * Операцию, в которой учтен сбор этой, не отмечаем: иначе две операции заблокируют друг друга.
     */
    private function settleFeeDebt(PaymentOperation $settling, int $clientId, float $includedFeeDebt): void
    {
        $left = $includedFeeDebt;
        $settledIds = [];

        $candidates = $this->paymentRepo->getClientOperations($clientId, $settling->id)
            ->filter(fn (PaymentOperation $operation) => ! $operation->is_fee_in_piggy_bank
                && $operation->id !== $settling->fee_settled_in_operation_id
                && in_array($operation->fee_settled_in_operation_id, [null, $settling->id], true)
                && $this->ownFee($operation) > 0)
            ->sortBy(fn (PaymentOperation $operation) => [
                $operation->payment->received_date->toDateString(),
                $operation->id,
            ]);

        foreach ($candidates as $operation) {
            if ($left <= 0) {
                break;
            }

            $settledIds[] = $operation->id;
            $left = round($left - $this->ownFee($operation), 2);
        }

        $this->paymentRepo->settleFeeDebt($settling->id, $settledIds);
    }

    private function feeSettledLabel(PaymentOperation $operation): ?string
    {
        $settledIn = $operation->feeSettledIn;

        if ($settledIn === null) {
            return null;
        }

        return "Сбор по этому платежу был учтен в операции №{$settledIn->payment->number}, "
            .$settledIn->payment->received_date->format('d.m.Y');
    }

    private function projectBelongsToClient(int $projectId, int $clientId): bool
    {
        return $this->clientRepo->getClientProjects($clientId)->contains('id', $projectId);
    }

    private function moneyAttributes(DrsOperationFormData $form, float $feeDebt): array
    {
        $calculated = $this->calculate($form, $feeDebt);

        return [
            'cabinet_top_up_amount' => max(0, round($form->topUpAmount, 2)),
            'fee_included' => $form->feeIncluded,
            'fee_amount' => $calculated['fee'],
            'included_fee_debt' => $calculated['includedFeeDebt'],
            'ad_cabinet_amount' => $calculated['cabinet'],
        ];
    }

    private function detailAttributes(DrsOperationFormData $form): array
    {
        return [
            'project_id' => $form->projectId,
            'manager_id' => $form->managerId,
            'advertising_system' => AdvertisingSystem::tryFrom((string) $form->advertisingSystem),
            'comment' => filled($form->comment) ? $form->comment : null,
            'ad_cabinet_sent_date' => $form->sentDate ?: null,
        ];
    }

    /**
     * @param  array{edit: bool, status: bool, invoice: bool}  $can
     */
    private function checkboxAttributes(PaymentOperation $operation, User $user, DrsOperationFormData $form, array $can): array
    {
        $attributes = [];

        if ($can['edit'] && $operation->feeSettledIn === null) {
            $attributes['is_fee_in_piggy_bank'] = $form->isFeeInPiggyBank;
        }

        if ($can['status'] && $form->isSentToCabinet !== (bool) $operation->is_sent_to_cabinet) {
            $attributes['is_sent_to_cabinet'] = $form->isSentToCabinet;
            $attributes += $this->statusAttributes($operation, $user, $form->isSentToCabinet, $form->sentDate);
        }

        if ($can['invoice'] && $form->isInvoiceIssued !== (bool) $operation->is_invoice_issued) {
            $attributes['is_invoice_issued'] = $form->isInvoiceIssued;
            $attributes['invoice_changed_at'] = now();
            $attributes['invoice_changed_by'] = $user->id;
        }

        return $attributes;
    }

    private function statusAttributes(PaymentOperation $operation, User $user, bool $isSent, ?string $sentDate = null): array
    {
        $attributes = ['status_changed_at' => now(), 'status_changed_by' => $user->id];

        if ($isSent && ! filled($sentDate) && $operation->ad_cabinet_sent_date === null) {
            $attributes['ad_cabinet_sent_date'] = $this->agencyToday()->toDateString();
        }

        return $attributes;
    }

    private function toRowData(PaymentOperation $operation): DrsOperationData
    {
        $payment = $operation->payment;

        return new DrsOperationData(
            id: $operation->id,
            isManual: $payment->source === PaymentSource::MANUAL,
            number: $payment->number,
            operationDate: $payment->received_date->format('d.m.Y'),
            sentDate: $operation->ad_cabinet_sent_date?->format('d.m.Y'),
            bankAmount: $operation->bank_received_amount,
            creditAmount: $operation->credit_amount,
            paymentDetails: $operation->payment_details,
            advertisingSystem: $operation->advertising_system?->label(),
            invoiceNumber: $operation->invoice_number,
            managerName: $this->userName($operation->manager),
            clientId: $payment->client_id,
            clientName: $payment->client?->name ?? '',
            projectName: $operation->project?->name,
            adCabinetAmount: $operation->ad_cabinet_amount,
            feeAmount: $operation->fee_amount,
            isSentToCabinet: $operation->is_sent_to_cabinet,
            statusChangedLabel: $this->changedLabel($operation->status_changed_at, $operation->statusChangedBy),
            isFeeInPiggyBank: $operation->is_fee_in_piggy_bank,
            feeSettledLabel: $this->feeSettledLabel($operation),
            isInvoiceIssued: $operation->is_invoice_issued,
            invoiceChangedLabel: $this->changedLabel($operation->invoice_changed_at, $operation->invoiceChangedBy),
            isNew: $operation->opened_at === null,
            comment: $operation->comment,
        );
    }

    private function changedLabel(?CarbonInterface $at, ?User $by): ?string
    {
        if ($at === null) {
            return null;
        }

        $name = $this->userName($by);

        return 'Изменено: '.$at->copy()->timezone($this->agencyTimezone())->format('d.m.Y, H:i')
            .($name !== null ? " ({$name})" : '');
    }

    public function getAgencyTimezoneLabel(): string
    {
        $timezone = $this->agencyTimezone();

        return TimeZoneDictionary::byIdentifier($timezone)['label'] ?? $timezone;
    }

    private function agencyTimezone(): string
    {
        return $this->agencyTimezone ??= $this->agencyRepository->getPrimaryTimeZone();
    }

    public function agencyToday(): Carbon
    {
        return Carbon::today($this->agencyTimezone());
    }

    private function userName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

        return $name !== '' ? $name : $user->login;
    }
}
