<?php

use App\Enums\AdvertisingSystem;
use App\Enums\FeeType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Заполняет сбор и «Поступит в кабинет» у нетронутых старых операций.
 * Ноль по умолчанию из миграции схемы не должен выглядеть как рассчитанная сумма.
 * Открытые, отправленные и уже посчитанные строки не меняются.
 * Если пополнения нет (0), строку не трогаем: считать не из чего.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('payment_operations as o')
            ->join('payments as p', 'p.id', '=', 'o.payment_id')
            ->join('clients as c', 'c.id', '=', 'p.client_id')
            ->whereNull('o.deleted_at')
            ->whereNull('o.opened_at')
            ->where('o.is_sent_to_cabinet', false)
            ->where('o.fee_amount', 0)
            ->where('o.ad_cabinet_amount', 0)
            ->where('o.cabinet_top_up_amount', '>', 0)
            ->select([
                'o.id',
                'o.cabinet_top_up_amount',
                'o.advertising_system',
                'p.received_date',
                'c.ad_fee_type',
                'c.ad_fee_changed_at',
            ])
            ->get();

        foreach ($rows as $row) {
            $channel = AdvertisingSystem::tryFrom((string) $row->advertising_system);
            $chargesByChannel = $channel?->chargesAdFee() ?? true;
            $feeType = $this->clientFeeType(
                (string) ($row->ad_fee_type ?? FeeType::THREE_PERCENT->value),
                $row->ad_fee_changed_at,
                (string) $row->received_date
            );
            $feeIncluded = $chargesByChannel && $feeType === FeeType::THREE_PERCENT;
            $topUp = (float) $row->cabinet_top_up_amount;
            $fee = ($feeIncluded ? FeeType::THREE_PERCENT : FeeType::NONE)->feeFrom($topUp);

            DB::table('payment_operations')->where('id', $row->id)->update([
                'fee_included' => $feeIncluded,
                'fee_amount' => $fee,
                'ad_cabinet_amount' => round($topUp - $fee, 2),
            ]);
        }
    }

    public function down(): void
    {
        // Обратный пересчёт не восстанавливает исходные нули выборочно.
    }

    private function clientFeeType(string $adFeeType, mixed $changedAt, string $operationDate): FeeType
    {
        if ($adFeeType !== FeeType::NONE->value) {
            return FeeType::THREE_PERCENT;
        }

        if ($changedAt === null || $changedAt === '') {
            return FeeType::NONE;
        }

        return $operationDate < (string) $changedAt
            ? FeeType::THREE_PERCENT
            : FeeType::NONE;
    }
};
