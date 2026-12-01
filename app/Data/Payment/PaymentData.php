<?php

namespace App\Data\Payment;

use Spatie\LaravelData\Attributes\Validation\Rule;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class PaymentData extends Data
{
    public function __construct(
        #[Rule('required|string|max:50')]
        public string $PaymentNumber,

        #[Rule('required|date')]
        public \DateTimeImmutable $PaymentDate,

        #[Rule('required|boolean')]
        public bool $Canceled,

        #[Rule('nullable|string|max:255')]
        public ?string $Payer = null,

        #[Rule(['nullable', 'regex:/^(\d{10}|\d{12})$/'])]
        public ?string $InnPayer = null,

        #[Rule('nullable|string|max:100')]
        public ?string $ContractNumber = null,

        #[Rule('nullable|numeric|min:0')]
        public ?float $Total = null,

        #[Rule('nullable|string')]
        public ?string $Purpose = null,

        /** @var InvoiceData[]|null */
        #[Rule('required_unless:Canceled,true|array|min:1')]
        public ?DataCollection $invoices = null
    ) {}

    public static function collection(array $data): DataCollection
    {
        return new DataCollection(static::class, $data);
    }
}
