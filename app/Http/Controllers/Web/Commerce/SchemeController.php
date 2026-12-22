<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\SchemeEnrollRequest;
use App\Http\Requests\Commerce\SchemeInstallmentRequest;
use App\Http\Requests\Commerce\SchemeInstallmentRowRequest;
use App\Http\Requests\Commerce\SchemeRequest;
use App\Models\Customer;
use App\Models\GoldScheme;
use App\Models\SchemeEnrollment;
use App\Models\SchemeInstallment;
use App\Services\Commerce\SchemeBenefit;
use App\Services\Commerce\SchemeService;
use App\Services\Commerce\ShopDashboard;
use App\Services\Foundation\NumberFormatService;
use App\Services\Foundation\SettingService;
use App\Support\CompanyContext;
use App\Support\CustomerShare;
use App\Support\RupeesInWords;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class SchemeController extends Controller
{
    public function index(NumberFormatService $format, CompanyContext $context, ShopDashboard $dashboard): View
    {
        $this->authorize('viewAny', GoldScheme::class);
        $company = $context->company();
        $due = $dashboard->installmentsDue(now()->timezone(config('app.timezone'))->toDateString(), 0);

        return view('commerce.schemes.index', [
            'kpis' => [
                ['label' => 'Running schemes', 'value' => GoldScheme::query()->where('is_active', true)->count(), 'icon' => 'piggy-bank', 'foot' => 'Open for new members'],
                ['label' => 'Paying members', 'value' => SchemeEnrollment::query()->where('status', 'active')->count(), 'icon' => 'people', 'tone' => 'blue', 'foot' => 'Paying every month'],
                ['label' => 'Collected', 'value' => $format->money((string) (SchemeInstallment::query()->whereNotNull('paid_at')->sum('amount') ?: '0'), $company), 'icon' => 'cash-stack', 'tone' => 'green', 'foot' => 'All months paid so far'],
                ['label' => 'Due now', 'value' => $format->money($due['amount'], $company), 'icon' => 'calendar-check', 'tone' => $due['count'] > 0 ? 'red' : 'amber', 'foot' => $due['count'].' '.($due['count'] === 1 ? 'month' : 'months').' not paid yet'],
            ],
            'schemes' => GoldScheme::query()
                ->withCount(['enrollments', 'enrollments as paying_count' => fn ($query) => $query->where('status', 'active')])
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->paginate(20),
            'bonuses' => config('schemes.bonus_types'),
            'money' => fn (string $amount) => $format->money($amount, $context->company()),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', GoldScheme::class);

        return view('commerce.schemes.create', [
            'bonuses' => config('schemes.bonus_types'),
        ]);
    }

    public function store(SchemeRequest $request, SchemeService $schemes, CompanyContext $context): RedirectResponse
    {
        $scheme = $schemes->create($context->company(), $request->validated());

        return redirect()->route('schemes.show', $scheme)->with('status', 'Scheme saved.');
    }

    public function show(GoldScheme $scheme, NumberFormatService $format, CompanyContext $context, SchemeBenefit $benefit, SettingService $settings): View
    {
        $this->authorize('view', $scheme);
        $company = $context->company();
        $scheme->load(['enrollments' => fn ($query) => $query
            ->with('customer')
            ->withCount(['installments', 'installments as paid_count' => fn ($rows) => $rows->whereNotNull('paid_at')])
            ->withSum(['installments as collected' => fn ($rows) => $rows->whereNotNull('paid_at')], 'amount')
            ->withMin(['installments as next_due' => fn ($rows) => $rows->whereNull('paid_at')], 'due_on')
            ->orderByRaw("status = 'active' desc")
            ->orderByDesc('started_on')
            ->orderByDesc('id')]);
        $money = fn (string $amount) => $format->money($amount, $company);
        $payable = $this->fixedPayable($scheme);
        $maturity = $this->fixedMaturity($scheme, $benefit);
        $share = $company->displayName()."\n"
            .'Scheme '.$scheme->name."\n"
            .$scheme->duration_months.' months'
            .($scheme->monthly_amount !== null ? ' · '.$money((string) $scheme->monthly_amount).' each month' : '')."\n"
            .'Customer pays '.($payable !== null ? $money($payable) : 'the amount chosen each month')."\n"
            .'Customer gets '.($maturity !== null ? $money($maturity) : 'the closing amount after every month is paid');

        return view('commerce.schemes.show', [
            'scheme' => $scheme,
            'company' => $company,
            'customers' => Customer::query()->where('is_active', true)->where('is_system', false)->orderBy('name')->get(),
            'bonuses' => config('schemes.bonus_types'),
            'maturity' => $maturity,
            'payable' => $payable,
            'maturityWords' => $maturity !== null ? RupeesInWords::format($maturity) : null,
            'showLogo' => (bool) $settings->get('invoice.show_logo', $company),
            'footer' => (string) ($settings->get('invoice.footer_note', $company) ?? ''),
            'shareUrl' => CustomerShare::whatsapp(null, $share),
            'money' => $money,
        ]);
    }

    public function destroy(GoldScheme $scheme, SchemeService $schemes): RedirectResponse
    {
        $this->authorize('delete', $scheme);
        $schemes->delete($scheme);

        return redirect()->route('schemes.index')->with('status', 'Scheme '.$scheme->name.' deleted.');
    }

    public function enroll(SchemeEnrollRequest $request, GoldScheme $scheme, SchemeService $schemes): RedirectResponse
    {
        $data = $request->validated();
        $customer = Customer::query()->where('uuid', $data['customer_uuid'])->firstOrFail();
        $enrollment = $schemes->enroll($scheme, $customer, [
            'started_on' => $data['started_on'] ?? null,
        ]);

        return redirect()->route('enrollments.show', $enrollment)->with('status', 'Customer enrolled.');
    }

    public function enrollment(SchemeEnrollment $enrollment, NumberFormatService $format, CompanyContext $context, SchemeBenefit $benefit, SettingService $settings): View
    {
        $this->authorize('view', $enrollment);
        $enrollment->load(['scheme', 'customer', 'installments.payment']);
        $installments = $enrollment->installments->sortBy([['due_on', 'asc'], ['id', 'asc']])->values();
        $enrollment->setRelation('installments', $installments);
        $paid = $installments->whereNotNull('paid_at');
        $collected = $paid->reduce(
            fn (BigDecimal $sum, $row) => $sum->plus((string) $row->amount),
            BigDecimal::zero(),
        )->toScale(2, RoundingMode::HalfUp);
        $closing = $installments->isNotEmpty() && $paid->count() === $installments->count()
            ? $benefit->maturity(
                (string) $collected,
                (string) ($enrollment->scheme->monthly_amount ?? '0'),
                $enrollment->scheme->bonus_type,
                (string) $enrollment->scheme->bonus_value,
            )
            : null;

        $company = $context->company();
        $money = fn (string $amount) => $format->money($amount, $company);
        $payable = $this->fixedPayable($enrollment->scheme);
        $maturity = $this->fixedMaturity($enrollment->scheme, $benefit);
        $gets = $enrollment->status === 'matured'
            ? (string) $enrollment->maturity_amount
            : ($closing ?? $maturity);
        $share = $company->displayName()."\n"
            .'Scheme '.$enrollment->scheme?->name."\n"
            .'Passbook '.$enrollment->number."\n"
            .'Customer '.($enrollment->customer?->name)."\n"
            .'Paid '.$paid->count().' of '.$installments->count()."\n"
            .'Collected '.$money((string) $collected)."\n"
            .'Customer gets '.($gets !== null ? $money($gets) : 'the closing amount after every month is paid');

        $nextInstallment = $installments->first(fn ($row) => $row->paid_at === null);

        return view('commerce.schemes.enrollment', [
            'enrollment' => $enrollment,
            'company' => $company,
            'nextInstallment' => $nextInstallment,
            // Months can be paid out of order, so the month number comes from the row, not from the count paid.
            'nextMonth' => $nextInstallment ? $installments->search(fn ($row) => $row->id === $nextInstallment->id) + 1 : null,
            'paidCount' => $paid->count(),
            'collected' => (string) $collected,
            'closing' => $closing,
            'maturity' => $maturity,
            'payable' => $payable,
            'getsWords' => $gets !== null ? RupeesInWords::format($gets) : null,
            'showLogo' => (bool) $settings->get('invoice.show_logo', $company),
            'footer' => (string) ($settings->get('invoice.footer_note', $company) ?? ''),
            'shareUrl' => CustomerShare::whatsapp($enrollment->customer?->mobile, $share),
            'methods' => PaymentMethod::cases(),
            'money' => $money,
        ]);
    }

    public function installment(SchemeInstallmentRequest $request, SchemeEnrollment $enrollment, SchemeService $schemes): RedirectResponse
    {
        $schemes->pay($enrollment, $request->validated(), $request->user()?->id);

        return redirect()->route('enrollments.show', $enrollment)->with('status', 'Installment saved.');
    }

    public function installmentRow(SchemeInstallmentRowRequest $request, SchemeEnrollment $enrollment, SchemeInstallment $installment, SchemeService $schemes): RedirectResponse
    {
        $saved = $schemes->saveRow($enrollment, $installment, $request->validated(), $request->user()?->id);

        return redirect()->route('enrollments.show', $enrollment)
            ->withFragment('month-'.$saved->id)
            ->with('status', 'Month saved.');
    }

    public function reverseInstallment(SchemeEnrollment $enrollment, SchemeInstallment $installment, SchemeService $schemes): RedirectResponse
    {
        $this->authorize('update', $enrollment);
        $reversed = $schemes->reverse($enrollment, $installment);

        return redirect()->route('enrollments.show', $enrollment)
            ->withFragment('month-'.$reversed->id)
            ->with('status', 'Payment reversed. The month is due again.');
    }

    public function destroyEnrollment(SchemeEnrollment $enrollment, SchemeService $schemes): RedirectResponse
    {
        $this->authorize('update', $enrollment);
        $enrollment->load('scheme', 'customer');
        $schemes->remove($enrollment);
        $back = $enrollment->scheme ? route('schemes.show', $enrollment->scheme) : route('schemes.index');

        return redirect($back)->with('status', ($enrollment->customer?->name ?? 'Member').' removed from the scheme. Passbook '.$enrollment->number.' is deleted.');
    }

    public function mature(SchemeEnrollment $enrollment, SchemeService $schemes): RedirectResponse
    {
        $this->authorize('update', $enrollment);
        $schemes->mature($enrollment, request()->user()?->id);

        return redirect()->route('enrollments.show', $enrollment)->with('status', 'Scheme matured.');
    }

    private function fixedPayable(?GoldScheme $scheme): ?string
    {
        if (! $scheme || $scheme->installment_mode !== 'fixed' || $scheme->monthly_amount === null) {
            return null;
        }

        return (string) BigDecimal::of((string) $scheme->monthly_amount)
            ->multipliedBy((int) $scheme->duration_months)
            ->toScale(2, RoundingMode::HalfUp);
    }

    private function fixedMaturity(?GoldScheme $scheme, SchemeBenefit $benefit): ?string
    {
        if (! $scheme || $scheme->installment_mode !== 'fixed' || $scheme->monthly_amount === null) {
            return null;
        }

        $paid = BigDecimal::of((string) $scheme->monthly_amount)
            ->multipliedBy((int) $scheme->duration_months)
            ->toScale(2, RoundingMode::HalfUp);

        return $benefit->maturity(
            (string) $paid,
            (string) $scheme->monthly_amount,
            $scheme->bonus_type,
            (string) $scheme->bonus_value,
        );
    }
}
