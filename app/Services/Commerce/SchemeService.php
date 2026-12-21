<?php

namespace App\Services\Commerce;

use App\Enums\DocumentType;
use App\Enums\LedgerDirection;
use App\Enums\PartyType;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\GoldScheme;
use App\Models\Payment;
use App\Models\SchemeEnrollment;
use App\Models\SchemeInstallment;
use App\Services\Foundation\DocumentNumberService;
use App\Support\CompanyContext;
use App\Support\PaymentDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SchemeService
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly SchemeBenefit $benefit,
        private readonly LedgerService $ledger,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(Company $company, array $attributes): GoldScheme
    {
        $this->context->ensureId((int) $company->id);
        $mode = $attributes['installment_mode'];
        $monthly = trim((string) ($attributes['monthly_amount'] ?? ''));

        if ($mode === 'fixed' && ($monthly === '' || BigDecimal::of($monthly)->isNegativeOrZero())) {
            throw ValidationException::withMessages([
                'monthly_amount' => 'A fixed scheme needs a monthly amount.',
            ]);
        }

        if ($attributes['bonus_type'] === 'extra_installment' && $mode !== 'fixed') {
            throw ValidationException::withMessages([
                'bonus_type' => 'An extra installment bonus needs a fixed monthly amount.',
            ]);
        }

        return GoldScheme::query()->create([
            'company_id' => $company->id,
            'code' => strtoupper((string) $attributes['code']),
            'name' => $attributes['name'],
            'installment_mode' => $mode,
            'monthly_amount' => $mode === 'fixed' ? $monthly : null,
            'duration_months' => (int) $attributes['duration_months'],
            'bonus_type' => $attributes['bonus_type'],
            'bonus_value' => $attributes['bonus_value'] ?? '0',
            'is_active' => filter_var($attributes['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ]);
    }

    /**
     * @param  array{started_on?: string|null}  $attributes
     */
    public function enroll(GoldScheme $scheme, Customer $customer, array $attributes = []): SchemeEnrollment
    {
        return DB::transaction(function () use ($scheme, $customer, $attributes) {
            $this->context->ensureId((int) $scheme->company_id);

            if (! $scheme->is_active) {
                throw ValidationException::withMessages([
                    'scheme' => 'This scheme is not open for new members.',
                ]);
            }

            if ($customer->is_system) {
                throw ValidationException::withMessages([
                    'customer_uuid' => 'Walk-in customers cannot join a scheme.',
                ]);
            }

            $startedOn = trim((string) ($attributes['started_on'] ?? ''));
            $start = $startedOn !== ''
                ? Carbon::parse($startedOn, config('app.timezone'))->startOfDay()
                : now(config('app.timezone'))->startOfDay();

            if ($start->gt(now(config('app.timezone'))->startOfDay())) {
                throw ValidationException::withMessages([
                    'started_on' => 'Start date cannot be in the future.',
                ]);
            }

            $branch = Branch::query()->where('is_head_office', true)->first()
                ?? Branch::query()->orderBy('id')->first();
            $number = $this->numbers->issue($this->numbers->for(DocumentType::Scheme, $branch));
            $enrollment = SchemeEnrollment::query()->create([
                'company_id' => $scheme->company_id,
                'gold_scheme_id' => $scheme->id,
                'customer_id' => $customer->id,
                'number' => $number->number,
                'started_on' => $start->toDateString(),
                'status' => 'active',
            ]);

            for ($month = 0; $month < $scheme->duration_months; $month++) {
                SchemeInstallment::query()->create([
                    'company_id' => $scheme->company_id,
                    'scheme_enrollment_id' => $enrollment->id,
                    'due_on' => $start->copy()->addMonths($month)->toDateString(),
                    'amount' => $scheme->monthly_amount ?? '0.00',
                ]);
            }

            return $enrollment->load('installments');
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function pay(SchemeEnrollment $enrollment, array $attributes, ?int $userId = null): SchemeInstallment
    {
        return DB::transaction(function () use ($enrollment, $attributes, $userId) {
            $this->context->ensureId((int) $enrollment->company_id);
            $enrollment->load('scheme');

            if ($enrollment->status !== 'active') {
                throw ValidationException::withMessages([
                    'amount' => 'This scheme is already closed.',
                ]);
            }

            $installment = $enrollment->installments()->whereNull('paid_at')->orderBy('due_on')->orderBy('id')->first();

            if (! $installment) {
                throw ValidationException::withMessages([
                    'amount' => 'Every installment is already paid.',
                ]);
            }

            $amount = BigDecimal::of((string) $attributes['amount'])->toScale(2, RoundingMode::HalfUp);

            if ($amount->isNegativeOrZero()) {
                throw ValidationException::withMessages([
                    'amount' => 'Enter an amount more than zero.',
                ]);
            }

            if ($enrollment->scheme->installment_mode === 'fixed' && ! $amount->isEqualTo((string) $enrollment->scheme->monthly_amount)) {
                throw ValidationException::withMessages([
                    'amount' => 'This scheme collects '.$enrollment->scheme->monthly_amount.' each month.',
                ]);
            }

            $paidAt = PaymentDate::resolve($attributes['paid_on'] ?? null, $enrollment->started_on);
            $payment = $this->receipt($enrollment, $amount, $attributes, $paidAt, $userId);
            $installment->payment_id = $payment->id;
            $installment->amount = (string) $amount;
            $installment->paid_at = $paidAt;
            $installment->save();

            return $installment;
        });
    }

    /**
     * Saves one passbook row. An unpaid month is paid. A paid month has its date, paid by, reference and receipt corrected.
     * The amount of a paid month can change only while the scheme is still open, because maturity is worked out from it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function saveRow(SchemeEnrollment $enrollment, SchemeInstallment $row, array $attributes, ?int $userId = null): SchemeInstallment
    {
        return DB::transaction(function () use ($enrollment, $row, $attributes, $userId) {
            $this->context->ensureId((int) $enrollment->company_id);
            $enrollment->load('scheme');
            $installment = SchemeInstallment::query()
                ->whereKey($row->id)
                ->where('scheme_enrollment_id', $enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();
            $wasPaid = $installment->paid_at !== null;

            if (! $wasPaid && $enrollment->status !== 'active') {
                throw ValidationException::withMessages([
                    'amount' => 'This scheme is already closed.',
                ]);
            }

            if (! $wasPaid) {
                // Months are paid in order: only the oldest unpaid month can be recorded.
                $order = $enrollment->installments()->orderBy('due_on')->orderBy('id')->get(['id', 'paid_at']);
                $next = $order->first(fn (SchemeInstallment $month) => $month->paid_at === null);

                if ($next && (int) $next->id !== (int) $installment->id) {
                    throw ValidationException::withMessages([
                        'amount' => 'Pay month '.($order->search(fn (SchemeInstallment $month) => $month->id === $next->id) + 1).' first. Months are paid in order.',
                    ]);
                }
            }

            $amount = BigDecimal::of((string) $attributes['amount'])->toScale(2, RoundingMode::HalfUp);

            if ($amount->isNegativeOrZero()) {
                throw ValidationException::withMessages([
                    'amount' => 'Enter an amount more than zero.',
                ]);
            }

            if ($enrollment->scheme->installment_mode === 'fixed' && ! $amount->isEqualTo((string) $enrollment->scheme->monthly_amount)) {
                throw ValidationException::withMessages([
                    'amount' => 'This scheme collects '.$enrollment->scheme->monthly_amount.' each month.',
                ]);
            }

            if ($wasPaid && $enrollment->status !== 'active' && ! $amount->isEqualTo((string) $installment->amount)) {
                throw ValidationException::withMessages([
                    'amount' => 'The amount of a paid month cannot change after the scheme has matured.',
                ]);
            }

            $paidAt = PaymentDate::resolve($attributes['paid_on'] ?? null, $enrollment->started_on);
            $payment = $installment->payment_id ? Payment::query()->find($installment->payment_id) : null;

            if ($payment) {
                $payment->amount = (string) $amount;
                $payment->method = PaymentMethod::from($attributes['method']);
                $payment->reference = trim((string) ($attributes['reference'] ?? '')) ?: null;
                $payment->received_at = $paidAt;
                $payment->save();
            } else {
                $payment = $this->receipt($enrollment, $amount, $attributes, $paidAt, $userId);
            }

            $installment->payment_id = $payment->id;
            $installment->amount = (string) $amount;
            $installment->paid_at = $paidAt;
            $installment->save();

            return $installment;
        });
    }

    /**
     * Undoes a month paid by mistake: its receipt is removed and the month is due again.
     * Only while the scheme is open, because maturity is worked out from the paid months.
     */
    public function reverse(SchemeEnrollment $enrollment, SchemeInstallment $row): SchemeInstallment
    {
        return DB::transaction(function () use ($enrollment, $row) {
            $this->context->ensureId((int) $enrollment->company_id);
            $enrollment->load('scheme');
            $installment = SchemeInstallment::query()
                ->whereKey($row->id)
                ->where('scheme_enrollment_id', $enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($installment->paid_at === null) {
                throw ValidationException::withMessages([
                    'amount' => 'This month is not paid, so there is nothing to reverse.',
                ]);
            }

            if ($enrollment->status !== 'active') {
                throw ValidationException::withMessages([
                    'amount' => 'A paid month cannot be reversed after the scheme has matured.',
                ]);
            }

            $paymentId = $installment->payment_id;
            $installment->payment_id = null;
            $installment->paid_at = null;
            $installment->amount = $enrollment->scheme->monthly_amount ?? '0.00';
            $installment->save();

            if ($paymentId) {
                Payment::query()->whereKey($paymentId)->delete();
            }

            return $installment;
        });
    }

    /**
     * Deletes a scheme that nobody has joined. The code is freed so the scheme can be made again.
     */
    public function delete(GoldScheme $scheme): void
    {
        DB::transaction(function () use ($scheme) {
            $this->context->ensureId((int) $scheme->company_id);
            $locked = GoldScheme::query()->whereKey($scheme->id)->lockForUpdate()->firstOrFail();
            $members = $locked->enrollments()->count();

            if ($members > 0) {
                throw ValidationException::withMessages([
                    'scheme' => 'This scheme has '.$members.' '.($members === 1 ? 'member' : 'members').'. Remove '.($members === 1 ? 'the member' : 'every member').' first, or close the scheme to new members instead.',
                ]);
            }

            $locked->forceDelete();
        });
    }

    /**
     * Removes a member added by mistake. Only a passbook with no paid month can go, so no receipt is lost.
     */
    public function remove(SchemeEnrollment $enrollment): void
    {
        DB::transaction(function () use ($enrollment) {
            $this->context->ensureId((int) $enrollment->company_id);
            $locked = SchemeEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'active') {
                throw ValidationException::withMessages([
                    'scheme' => 'A matured passbook cannot be removed.',
                ]);
            }

            $paid = $locked->installments()->whereNotNull('paid_at')->count();

            if ($paid > 0) {
                throw ValidationException::withMessages([
                    'scheme' => 'This passbook has '.$paid.' paid '.($paid === 1 ? 'month' : 'months').'. Reverse '.($paid === 1 ? 'it' : 'them').' first, then remove the member.',
                ]);
            }

            $locked->installments()->delete();
            $locked->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function receipt(SchemeEnrollment $enrollment, BigDecimal $amount, array $attributes, Carbon $paidAt, ?int $userId): Payment
    {
        $branch = Branch::query()->where('is_head_office', true)->first()
            ?? Branch::query()->orderBy('id')->first();
        $receipt = $this->numbers->issue($this->numbers->for(DocumentType::Receipt, $branch));

        return Payment::query()->create([
            'company_id' => $enrollment->company_id,
            'branch_id' => $branch?->id,
            'customer_id' => $enrollment->customer_id,
            'number' => $receipt->number,
            'direction' => 'in',
            'method' => PaymentMethod::from($attributes['method']),
            'amount' => (string) $amount,
            'reference' => trim((string) ($attributes['reference'] ?? '')) ?: null,
            'narration' => 'Scheme '.$enrollment->number,
            'received_at' => $paidAt,
            'user_id' => $userId,
        ]);
    }

    public function mature(SchemeEnrollment $enrollment, ?int $userId = null): SchemeEnrollment
    {
        return DB::transaction(function () use ($enrollment, $userId) {
            $this->context->ensureId((int) $enrollment->company_id);
            $enrollment->load(['scheme', 'installments']);

            if ($enrollment->status !== 'active') {
                throw ValidationException::withMessages([
                    'scheme' => 'This scheme is already closed.',
                ]);
            }

            $paid = $enrollment->installments->whereNotNull('paid_at');

            if ($paid->count() < $enrollment->scheme->duration_months) {
                throw ValidationException::withMessages([
                    'scheme' => 'Collect every installment before the scheme matures.',
                ]);
            }

            $paidAmount = $paid->reduce(
                fn (BigDecimal $sum, SchemeInstallment $row) => $sum->plus((string) $row->amount),
                BigDecimal::zero(),
            );
            $value = $this->benefit->maturity(
                (string) $paidAmount->toScale(2, RoundingMode::HalfUp),
                (string) ($enrollment->scheme->monthly_amount ?? '0'),
                $enrollment->scheme->bonus_type,
                (string) $enrollment->scheme->bonus_value,
            );
            $this->ledger->post(
                (int) $enrollment->company_id,
                PartyType::Customer,
                (int) $enrollment->customer_id,
                LedgerDirection::Credit,
                $value,
                'Scheme maturity '.$enrollment->number,
                $enrollment,
                $userId,
            );
            $enrollment->status = 'matured';
            $enrollment->matured_at = now();
            $enrollment->maturity_amount = $value;
            $enrollment->save();

            return $enrollment;
        });
    }
}
