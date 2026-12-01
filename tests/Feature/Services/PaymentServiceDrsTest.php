<?php

namespace Tests\Feature\Services;

use App\Data\Payment\DrsOperationFormData;
use App\Data\Payment\InvoiceData;
use App\Data\Payment\PaymentData;
use App\Enums\AdvertisingSystem;
use App\Enums\FeeType;
use App\Enums\IntegrationCategory;
use App\Enums\PaymentSource;
use App\Enums\PermissionGroup;
use App\Events\Notifications\FundsIncomeUnprocessed;
use App\Models\Client;
use App\Models\Integration;
use App\Models\Payment;
use App\Models\PaymentOperation;
use App\Models\Project;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PaymentServiceDrsTest extends TestCase
{
    use DatabaseTransactions;

    private const CAN_ALL = ['edit' => true, 'status' => true, 'invoice' => true];

    public function test_1c_resend_keeps_user_fields_and_applies_fee_by_default(): void
    {
        $service = app(PaymentService::class);
        $service->processPayments([$this->paymentData('TEST-DRS-1', 77500)]);

        $operation = $this->operationByNumber('TEST-DRS-1');
        $this->assertSame(77500.0, $operation->cabinet_top_up_amount);
        $this->assertSame(2257.28, $operation->fee_amount);
        $this->assertSame(75242.72, $operation->ad_cabinet_amount);

        $operation->update(['comment' => 'проверка', 'opened_at' => now()]);
        $service->processPayments([$this->paymentData('TEST-DRS-1', 77500)]);

        $this->assertSame('проверка', $operation->fresh()->comment);
        $this->assertSame(1, PaymentOperation::query()->where('payment_id', $operation->payment_id)->count());
    }

    public function test_credit_creates_debt_and_return_reduces_it(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $service->processPayments([$this->paymentData('TEST-DRS-2', 415000)]);
        $clientId = $this->operationByNumber('TEST-DRS-2')->payment->client_id;
        Client::query()->whereKey($clientId)->update(['manager_id' => $user->id]);

        $credit = $service->newCreditForm();
        $credit->clientId = $clientId;
        $credit->creditAmount = 100000;
        $credit->topUpAmount = 100000;
        $credit->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->createCredit($user, $credit, self::CAN_ALL);

        $this->assertSame(-100000.0, $service->getClientCreditDebt($clientId));

        $operation = $this->operationByNumber('TEST-DRS-2');
        $form = $service->openOperation($user, $operation->id);
        $this->assertInstanceOf(DrsOperationFormData::class, $form);
        $form->creditAmount = 80000;
        $form->topUpAmount = 415000 - 80000;
        $form->advertisingSystem = AdvertisingSystem::Yandex->value;
        $form->isSentToCabinet = true;
        $service->saveOperation($user, $form, self::CAN_ALL);

        $operation->refresh();
        $this->assertSame(325242.72, $operation->ad_cabinet_amount);
        $this->assertTrue($operation->is_sent_to_cabinet);
        $this->assertNotNull($operation->ad_cabinet_sent_date);
        $this->assertSame($user->id, $operation->status_changed_by);
        $this->assertSame(-20000.0, $service->getClientCreditDebt($clientId));
    }

    public function test_top_up_is_bank_amount_minus_credit_return(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $service->processPayments([$this->paymentData('TEST-DRS-6', 77500)]);
        $operation = $this->operationByNumber('TEST-DRS-6');

        $form = $service->openOperation($user, $operation->id);
        $form->creditAmount = 5000;
        $form->topUpAmount = 30000;
        $form->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->saveOperation($user, $form, self::CAN_ALL);

        $this->assertSame(72500.0, $operation->fresh()->cabinet_top_up_amount);
    }

    public function test_hidden_operation_keeps_1c_payment(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $service->processPayments([$this->paymentData('TEST-DRS-3', 1000)]);
        $operation = $this->operationByNumber('TEST-DRS-3');

        $service->hideOperation($user, $operation->id);

        $this->assertSoftDeleted($operation);
        $this->assertNotNull(Payment::query()->find($operation->payment_id));
    }

    public function test_fee_follows_client_fee_type_not_form(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $service->processPayments([$this->paymentData('TEST-DRS-4', 10300)]);
        $operation = $this->operationByNumber('TEST-DRS-4');

        $form = $service->openOperation($user, $operation->id);
        $form->feeIncluded = false;
        $form->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->saveOperation($user, $form, self::CAN_ALL);

        $operation->refresh();
        $this->assertTrue($operation->fee_included);
        $this->assertSame(300.0, $operation->fee_amount);
    }

    public function test_fee_debt_follows_piggy_bank_and_settled_payments_are_locked(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create(['name' => 'Тест ДРС копилка', 'manager_id' => $user->id]);
        $credit = function (bool $includeFeeDebt) use ($service, $user, $client): PaymentOperation {
            $form = $service->newCreditForm();
            $form->clientId = $client->id;
            $form->creditAmount = 10300;
            $form->advertisingSystem = AdvertisingSystem::Yandex->value;
            $form->includeFeeDebt = $includeFeeDebt;
            $service->createCredit($user, $form, self::CAN_ALL);

            return PaymentOperation::query()->with('payment')->latest('id')->firstOrFail();
        };

        $first = $credit(false);
        $second = $credit(false);
        $this->assertSame(600.0, $service->getClientFeeDebt($client->id));

        $service->toggleFlag($user, $first->id, 'is_fee_in_piggy_bank', true);
        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));
        $service->toggleFlag($user, $first->id, 'is_fee_in_piggy_bank', false);

        $settling = $credit(true);
        $this->assertSame(600.0, $settling->included_fee_debt);
        $this->assertSame($settling->id, $first->fresh()->fee_settled_in_operation_id);
        $this->assertSame($settling->id, $second->fresh()->fee_settled_in_operation_id);
        // Учтенные 600 ₽ второй раз не просятся: в долге только сбор самой третьей операции
        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));

        $service->toggleFlag($user, $first->id, 'is_fee_in_piggy_bank', true);
        $this->assertFalse($first->fresh()->is_fee_in_piggy_bank);
        $this->assertStringContainsString(
            'учтен в операции №'.$settling->payment->number,
            $service->openOperation($user, $first->id)->feeSettledLabel
        );

        $third = $credit(false);
        $form = $service->openOperation($user, $second->id);
        $form->includeFeeDebt = true;
        $form->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->saveOperation($user, $form, self::CAN_ALL);
        $this->assertNull($settling->fresh()->fee_settled_in_operation_id, 'операции не блокируют друг друга');
        $this->assertSame($second->id, $third->fresh()->fee_settled_in_operation_id);

        $form = $service->openOperation($user, $settling->id);
        $form->includeFeeDebt = false;
        $service->saveOperation($user, $form, self::CAN_ALL);

        $this->assertNull($first->fresh()->fee_settled_in_operation_id);
        $service->toggleFlag($user, $first->id, 'is_fee_in_piggy_bank', true);
        $this->assertTrue($first->fresh()->is_fee_in_piggy_bank);
    }

    public function test_credits_and_bank_payments_have_separate_numbering(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $bankNumber = (string) (Payment::withTrashed()->where('source', PaymentSource::MANUAL)->get()
            ->max(fn (Payment $payment) => (int) $payment->number) + 1);

        $credit = $service->newCreditForm();
        $credit->clientId = Client::query()->create(['name' => 'Тест ДРС нумерация', 'manager_id' => $user->id])->id;
        $credit->creditAmount = 1000;
        $credit->topUpAmount = 1000;
        $credit->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->createCredit($user, $credit, self::CAN_ALL);

        $manual = Payment::query()->where('source', PaymentSource::MANUAL)->latest('id')->first();
        $this->assertSame($bankNumber, $manual->number);

        $service->processPayments([$this->paymentData($bankNumber, 5000)]);
        $service->processPayments([$this->paymentData($bankNumber, 5000)]);

        $this->assertSame(1, Payment::query()->where('number', $bankNumber)->where('source', PaymentSource::FROM_1C)->count());
        $this->assertSame(1000.0, $manual->operations()->first()->cabinet_top_up_amount);

        $service->createCredit($user, $credit, self::CAN_ALL);
        $this->assertSame((string) ((int) $bankNumber + 1), Payment::query()->where('source', PaymentSource::MANUAL)->latest('id')->value('number'));
    }

    public function test_full_access_sees_operations_of_other_managers(): void
    {
        $service = app(PaymentService::class);
        $service->processPayments([$this->paymentData('TEST-DRS-5', 5000)]);
        $operation = $this->operationByNumber('TEST-DRS-5');
        $operation->payment->client->update(['manager_id' => User::factory()->create()->id]);

        $user = User::factory()->create();
        $visibleIds = fn () => $service->getMonthOperations($user->fresh(), now(), null, false)->pluck('id');
        $this->assertNotContains($operation->id, $visibleIds());

        $user->givePermissionTo(Permission::findOrCreate('full '.PermissionGroup::ADVERTISING_FUNDS_MOVEMENT->value));
        $this->assertContains($operation->id, $visibleIds());
    }

    public function test_client_without_fee_keeps_fee_before_change_date(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create([
            'name' => 'Тест ДРС без сбора',
            'manager_id' => $user->id,
            'ad_fee_type' => FeeType::NONE,
            'ad_fee_changed_at' => today(),
        ]);

        foreach ([today()->subDay(), today()] as $date) {
            $credit = $service->newCreditForm();
            $credit->clientId = $client->id;
            $credit->operationDate = $date->toDateString();
            $credit->creditAmount = 10300;
            $credit->topUpAmount = 10300;
            $credit->advertisingSystem = AdvertisingSystem::Yandex->value;
            $service->createCredit($user, $credit, self::CAN_ALL);
        }

        $fees = PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('client_id', $client->id))
            ->orderBy('id')
            ->pluck('fee_amount')
            ->all();
        $this->assertSame([300.0, 0.0], $fees);
    }

    public function test_google_ads_credit_has_no_fee_and_no_fee_debt(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create([
            'name' => 'Тест ДРС Google Ads',
            'manager_id' => $user->id,
            'ad_fee_type' => FeeType::THREE_PERCENT,
        ]);

        $credit = $service->newCreditForm();
        $credit->clientId = $client->id;
        $credit->creditAmount = 10300;
        $credit->topUpAmount = 10300;
        $credit->advertisingSystem = AdvertisingSystem::Google->value;
        $service->createCredit($user, $credit, self::CAN_ALL);

        $operation = PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('client_id', $client->id))
            ->firstOrFail();
        $this->assertSame(0.0, $operation->fee_amount);
        $this->assertSame(10300.0, $operation->ad_cabinet_amount);
        $this->assertSame(0.0, $service->getClientFeeDebt($client->id));
    }

    public function test_credit_with_future_dates_is_rejected(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create(['name' => 'Тест ДРС будущая дата', 'manager_id' => $user->id]);
        $tomorrow = $service->agencyToday()->addDay()->toDateString();

        $credit = $service->newCreditForm();
        $credit->clientId = $client->id;
        $credit->operationDate = $tomorrow;
        $credit->sentDate = $tomorrow;
        $credit->creditAmount = 10300;
        $credit->advertisingSystem = AdvertisingSystem::Yandex->value;

        try {
            $service->createCredit($user, $credit, self::CAN_ALL);
            $this->fail('Кредит с будущей датой не должен создаваться');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('form.operationDate', $e->errors());
            $this->assertArrayHasKey('form.sentDate', $e->errors());
        }
    }

    public function test_1c_api_accepts_sao_payload(): void
    {
        $user = User::factory()->create();
        $number = 'TEST-DRS-API-'.uniqid();
        $inn = sprintf('%012d', crc32($number));
        $payment = [
            'PaymentNumber' => $number,
            'PaymentDate' => today()->toIso8601String(),
            'Payer' => 'ИП Тест ДРС',
            'InnPayer' => substr($inn, 0, 4).'-'.substr($inn, 4),
            'ContractNumber' => null,
            'Total' => 5000,
            'Canceled' => false,
            'Purpose' => '',
            'invoices' => [
                ['order' => 2, 'invoiceNumber' => 'СЧ-2', 'invoiceDate' => today()->toIso8601String(), 'sum' => 5000],
            ],
        ];
        $send = fn (array $data) => $this->postJson('/api/processOperations', [
            'login' => $user->login,
            'password' => 'password',
            'data' => $data,
        ]);

        $send([])->assertOk();
        $send([$payment])->assertOk();

        $operation = $this->operationByNumber($number);
        $this->assertSame($inn, $operation->payment->client->inn);
        $this->assertSame(2, $operation->order);

        $send([[
            'PaymentNumber' => $number,
            'PaymentDate' => $payment['PaymentDate'],
            'Canceled' => true,
        ]])->assertOk();

        $this->assertSoftDeleted($operation->payment);
    }

    public function test_1c_payment_number_is_unique_within_year(): void
    {
        $service = app(PaymentService::class);
        $number = 'TEST-DRS-YEAR-'.uniqid();
        $lastYear = new \DateTimeImmutable('-1 year');

        $service->processPayments([$this->paymentData($number, 1000, $lastYear)]);
        $service->processPayments([$this->paymentData($number, 2000)]);

        $payments = Payment::query()->where('number', $number)->where('source', PaymentSource::FROM_1C)->get();
        $this->assertCount(2, $payments);

        $service->processPayments([PaymentData::from([
            'PaymentNumber' => $number,
            'PaymentDate' => new \DateTimeImmutable('today'),
            'Canceled' => true,
        ])]);

        $left = Payment::query()->where('number', $number)->where('source', PaymentSource::FROM_1C)->get();
        $this->assertCount(1, $left);
        $this->assertSame($lastYear->format('Y'), $left->first()->received_date->format('Y'));
    }

    public function test_credit_rejects_inaccessible_client(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create(['name' => 'Чужой клиент ДРС', 'manager_id' => $owner->id]);

        $credit = $service->newCreditForm();
        $credit->clientId = $client->id;
        $credit->creditAmount = 10300;
        $credit->advertisingSystem = AdvertisingSystem::Yandex->value;

        try {
            $service->createCredit($stranger, $credit, self::CAN_ALL);
            $this->fail('Кредит чужому клиенту не должен создаваться');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('form.clientId', $e->errors());
        }

        $this->assertSame(0, PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('client_id', $client->id))
            ->count());
    }

    public function test_second_settlement_sees_remaining_fee_debt(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create(['name' => 'Долг по сбору конкуренция', 'manager_id' => $user->id]);

        foreach ([10300, 10300] as $amount) {
            $credit = $service->newCreditForm();
            $credit->clientId = $client->id;
            $credit->creditAmount = $amount;
            $credit->advertisingSystem = AdvertisingSystem::Yandex->value;
            $service->createCredit($user, $credit, self::CAN_ALL);
        }

        $this->assertSame(600.0, $service->getClientFeeDebt($client->id));

        $first = $service->newCreditForm();
        $first->clientId = $client->id;
        $first->creditAmount = 10300;
        $first->advertisingSystem = AdvertisingSystem::Yandex->value;
        $first->includeFeeDebt = true;
        $service->createCredit($user, $first, self::CAN_ALL);

        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));

        $second = $service->newCreditForm();
        $second->clientId = $client->id;
        $second->creditAmount = 10300;
        $second->advertisingSystem = AdvertisingSystem::Yandex->value;
        $second->includeFeeDebt = true;
        $service->createCredit($user, $second, self::CAN_ALL);

        $settlements = PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('client_id', $client->id))
            ->orderBy('id')
            ->get();
        $this->assertSame(600.0, $settlements[2]->included_fee_debt);
        $this->assertSame(300.0, $settlements[3]->included_fee_debt);
        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));
    }

    public function test_fee_debt_remains_after_fee_disabled(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create([
            'name' => 'Старый долг после отключения',
            'manager_id' => $user->id,
            'ad_fee_type' => FeeType::THREE_PERCENT,
        ]);

        $credit = $service->newCreditForm();
        $credit->clientId = $client->id;
        $credit->creditAmount = 10300;
        $credit->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->createCredit($user, $credit, self::CAN_ALL);
        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));

        $client->update([
            'ad_fee_type' => FeeType::NONE,
            'ad_fee_changed_at' => today(),
        ]);

        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));

        $newCredit = $service->newCreditForm();
        $newCredit->clientId = $client->id;
        $newCredit->creditAmount = 10300;
        $newCredit->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->createCredit($user, $newCredit, self::CAN_ALL);

        $latest = PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('client_id', $client->id))
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(0.0, $latest->fee_amount);
        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));
    }

    public function test_1c_resend_recalculates_opened_unsent_and_keeps_sent(): void
    {
        $user = User::factory()->create();
        $service = app(PaymentService::class);
        $number = 'TEST-DRS-RESYNC-'.uniqid();
        $service->processPayments([$this->paymentData($number, 10300)]);
        $operation = $this->operationByNumber($number);

        $form = $service->openOperation($user, $operation->id);
        $form->creditAmount = 300;
        $form->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->saveOperation($user, $form, self::CAN_ALL);

        $service->processPayments([$this->paymentData($number, 20600)]);
        $operation->refresh();
        $this->assertSame(20600.0, $operation->bank_received_amount);
        $this->assertSame(20300.0, $operation->cabinet_top_up_amount);
        $this->assertSame(591.26, $operation->fee_amount);
        $this->assertSame(19708.74, $operation->ad_cabinet_amount);

        $form = $service->openOperation($user, $operation->id);
        $form->isSentToCabinet = true;
        $form->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->saveOperation($user, $form, self::CAN_ALL);

        $service->processPayments([$this->paymentData($number, 50000)]);
        $operation->refresh();
        $this->assertSame(20600.0, $operation->bank_received_amount);
        $this->assertSame(20300.0, $operation->cabinet_top_up_amount);
        $this->assertSame(19708.74, $operation->ad_cabinet_amount);
    }

    public function test_swapped_client_id_hides_projects_and_debts(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $service = app(PaymentService::class);
        $client = Client::query()->create(['name' => 'Чужой клиент для чтения ДРС', 'manager_id' => $owner->id]);
        Project::factory()->create([
            'client_id' => $client->id,
            'name' => 'Секретный проект ДРС',
            'is_active' => true,
        ]);

        $credit = $service->newCreditForm();
        $credit->clientId = $client->id;
        $credit->creditAmount = 10300;
        $credit->advertisingSystem = AdvertisingSystem::Yandex->value;
        $service->createCredit($owner, $credit, self::CAN_ALL);

        $this->assertSame(-10300.0, $service->getClientCreditDebt($client->id));
        $this->assertSame(300.0, $service->getClientFeeDebt($client->id));
        $this->assertFalse($service->userCanAccessClient($stranger, $client->id));
        $this->assertTrue($service->getClientProjectOptions($stranger, $client->id)->isEmpty());
        $this->assertTrue($service->getClientProjectOptions($owner, $client->id)->isNotEmpty());
    }

    public function test_notify_unprocessed_loads_projects_in_one_query(): void
    {
        Event::fake([FundsIncomeUnprocessed::class]);
        $manager = User::factory()->create();
        $service = app(PaymentService::class);
        $integration = Integration::query()->firstOrCreate(
            ['code' => PaymentService::AD_BUDGET_FLOW_INTEGRATION],
            [
                'name' => '1С движение рекламных средств',
                'category' => IntegrationCategory::MONEY,
            ]
        );
        $receivedDate = now()->subWeekdays(PaymentService::UNPROCESSED_WORKING_DAYS + 1)->toDateString();

        for ($i = 0; $i < 3; $i++) {
            $client = Client::query()->create([
                'name' => 'Необработанный ДРС '.$i.' '.uniqid(),
                'manager_id' => $manager->id,
            ]);
            $project = Project::factory()->create([
                'client_id' => $client->id,
                'is_active' => true,
                'name' => 'Проект уведомления '.$i,
            ]);
            $project->integrations()->attach($integration->id, ['is_enabled' => true]);

            $payment = Payment::query()->create([
                'number' => 'TEST-UNPROC-'.$i.'-'.uniqid(),
                'source' => PaymentSource::FROM_1C,
                'received_date' => $receivedDate,
                'client_id' => $client->id,
            ]);
            PaymentOperation::query()->create([
                'payment_id' => $payment->id,
                'order' => 1,
                'bank_received_amount' => 1000,
                'cabinet_top_up_amount' => 1000,
                'ad_cabinet_amount' => 1000,
                'manager_id' => $manager->id,
                'payment_details' => 'Оплата',
            ]);
        }

        $projectQueries = 0;
        DB::listen(function ($query) use (&$projectQueries): void {
            if (preg_match('/\bfrom [`"]?projects[`"]?/i', $query->sql) === 1) {
                $projectQueries++;
            }
        });

        $this->assertSame(3, $service->notifyUnprocessed(now()));
        $this->assertSame(1, $projectQueries);
        Event::assertDispatchedTimes(FundsIncomeUnprocessed::class, 3);
    }

    public function test_1c_restores_missing_row_but_keeps_user_hidden(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('full '.PermissionGroup::ADVERTISING_FUNDS_MOVEMENT->value));
        $service = app(PaymentService::class);
        $number = 'TEST-DRS-RESTORE-'.uniqid();
        $date = new \DateTimeImmutable('today');
        $client = Client::query()->firstOrCreate(
            ['inn' => sprintf('%010d', crc32($number) % 10000000000)],
            ['name' => 'Тест восстановление '.$number]
        );

        $payload = fn (array $invoices, float $total) => PaymentData::from([
            'PaymentNumber' => $number,
            'PaymentDate' => $date,
            'Payer' => $client->name,
            'InnPayer' => $client->inn,
            'Total' => $total,
            'Canceled' => false,
            'Purpose' => 'Оплата',
            'invoices' => InvoiceData::collection($invoices),
        ]);
        $row = fn (string $invoice, float $sum, int $order) => [
            'invoice_number' => $invoice,
            'invoice_date' => $date,
            'sum' => $sum,
            'order' => $order,
        ];

        $service->processPayments([$payload([$row('A', 1000, 1), $row('B', 2000, 2)], 3000)]);
        $first = PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('number', $number))
            ->where('order', 1)
            ->firstOrFail();
        $second = PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('number', $number))
            ->where('order', 2)
            ->firstOrFail();

        $service->processPayments([$payload([$row('A', 1000, 1)], 1000)]);
        $this->assertTrue($second->fresh()->trashed());
        $this->assertFalse((bool) $second->fresh()->hidden_by_user);

        $service->processPayments([$payload([$row('A', 1000, 1), $row('B', 2000, 2)], 3000)]);
        $this->assertFalse($second->fresh()->trashed());
        $this->assertSame(1, PaymentOperation::withTrashed()
            ->whereHas('payment', fn ($query) => $query->where('number', $number))
            ->where('order', 2)
            ->count());

        $service->hideOperation($user, $first->id);
        $service->processPayments([$payload([$row('A', 1000, 1), $row('B', 2000, 2)], 3000)]);
        $this->assertTrue($first->fresh()->trashed());
        $this->assertTrue((bool) $first->fresh()->hidden_by_user);
    }

    private function operationByNumber(string $number): PaymentOperation
    {
        return PaymentOperation::query()
            ->whereHas('payment', fn ($query) => $query->where('number', $number))
            ->with('payment')
            ->firstOrFail();
    }

    private function paymentData(string $number, float $sum, \DateTimeImmutable $date = new \DateTimeImmutable('today')): PaymentData
    {
        $client = Client::query()->firstOrCreate(
            ['inn' => sprintf('%010d', crc32($number) % 10000000000)],
            ['name' => 'Тест ДРС '.$number]
        );

        return PaymentData::from([
            'PaymentNumber' => $number,
            'PaymentDate' => $date,
            'Payer' => $client->name,
            'InnPayer' => $client->inn,
            'ContractNumber' => null,
            'Total' => $sum,
            'Canceled' => false,
            'Purpose' => 'Оплата рекламы',
            'invoices' => InvoiceData::collection([[
                'invoice_number' => 'СЧ-'.$number,
                'invoice_date' => $date,
                'sum' => $sum,
            ]]),
        ]);
    }
}
