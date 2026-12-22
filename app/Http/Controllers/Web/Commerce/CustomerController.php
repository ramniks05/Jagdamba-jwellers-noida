<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Enums\CustomerType;
use App\Enums\KycStatus;
use App\Enums\PartyType;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\CustomerDetailsRequest;
use App\Http\Requests\Commerce\CustomerRequest;
use App\Http\Requests\Commerce\ReceiptRequest;
use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\Society;
use App\Services\Commerce\CustomerService;
use App\Services\Commerce\LedgerService;
use App\Services\Commerce\PaymentService;
use App\Services\Commerce\ShopDashboard;
use App\Services\Foundation\NumberFormatService;
use App\Support\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request, ShopDashboard $dashboard, NumberFormatService $format, CompanyContext $context): View
    {
        $this->authorize('viewAny', Customer::class);
        $search = trim((string) $request->query('search', ''));
        $societyUuid = trim((string) $request->query('society', ''));
        $premium = (string) $request->query('premium', '');
        $people = fn () => Customer::query()->where('is_system', false);
        $collect = $dashboard->toCollect(0);
        $monthStart = now()->timezone(config('app.timezone'))->startOfMonth();
        $canReports = $request->user()?->can('reports.view') ?? false;

        return view('commerce.customers.index', [
            'kpis' => [
                ['label' => 'Customers', 'value' => $people()->count(), 'icon' => 'people', 'foot' => 'On the books'],
                ['label' => 'Premium', 'value' => $people()->where('is_premium', true)->count(), 'icon' => 'star', 'tone' => 'amber', 'foot' => 'Show premium only', 'url' => route('customers.index', ['premium' => 'yes'])],
                ['label' => 'New this month', 'value' => $people()->where('created_at', '>=', $monthStart)->count(), 'icon' => 'person-plus', 'tone' => 'green', 'foot' => 'Added since '.$monthStart->format('d M')],
                ['label' => 'To collect', 'value' => $format->money($collect['total'], $context->company()), 'icon' => 'hourglass-split', 'tone' => (float) $collect['total'] > 0 ? 'red' : 'blue', 'foot' => $collect['count'].' '.($collect['count'] === 1 ? 'customer owes' : 'customers owe'), 'url' => $canReports ? route('reports.outstanding') : null],
            ],
            'search' => $search,
            'societyUuid' => $societyUuid,
            'premium' => $premium,
            'societies' => Society::query()->orderBy('sort_order')->orderBy('name')->get(['uuid', 'name']),
            'customers' => Customer::query()
                ->with('society')
                ->when($search !== '', function ($query) use ($search) {
                    $like = '%'.addcslashes($search, '%_\\').'%';
                    $query->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('mobile', 'like', $like));
                })
                ->when($societyUuid !== '', fn ($query) => $query->whereHas('society', fn ($query) => $query->where('uuid', $societyUuid)))
                ->when($premium === 'yes', fn ($query) => $query->where('is_premium', true))
                ->when($premium === 'no', fn ($query) => $query->where('is_premium', false))
                ->orderBy('name')
                ->paginate(20)
                ->withQueryString(),
        ]);
    }

    /**
     * @return Collection<int, Society>
     */
    private function societyChoices(): Collection
    {
        return Society::query()->active()->orderBy('sort_order')->orderBy('name')->get(['uuid', 'name']);
    }

    public function create(): View
    {
        $this->authorize('create', Customer::class);

        return view('commerce.customers.form', [
            'customer' => new Customer(['is_active' => true, 'is_premium' => false, 'kyc_status' => KycStatus::Pending, 'customer_type' => CustomerType::Retail, 'country' => 'India']),
            'kyc' => KycStatus::cases(),
            'types' => CustomerType::cases(),
            'societies' => $this->societyChoices(),
        ]);
    }

    public function store(CustomerRequest $request, CustomerService $customers, CompanyContext $context): RedirectResponse|JsonResponse
    {
        $customer = $customers->create($context->company(), $request->validated());

        if ($request->expectsJson()) {
            return response()->json([
                'uuid' => $customer->uuid,
                'name' => $customer->name,
                'code' => $customer->code,
                'mobile' => $customer->mobile,
                'walkin' => (bool) $customer->is_system,
            ]);
        }

        return redirect()->route('customers.show', $customer)->with('status', 'Customer saved.');
    }

    public function show(Request $request, Customer $customer, LedgerService $ledger, NumberFormatService $format, CompanyContext $context): View|JsonResponse
    {
        $this->authorize('view', $customer);

        if ($request->expectsJson()) {
            return response()->json($this->detailsPayload($request, $customer, $ledger, $format, $context));
        }

        $customer->loadMissing('society');

        return view('commerce.customers.show', [
            'customer' => $customer,
            'balance' => $ledger->balance(PartyType::Customer, (int) $customer->id),
            'entries' => LedgerEntry::query()->where('party_type', PartyType::Customer)->where('party_id', $customer->id)->orderByDesc('occurred_at')->orderByDesc('id')->limit(50)->get(),
            'sales' => $customer->sales()->orderByDesc('sold_at')->limit(20)->get(),
            'methods' => PaymentMethod::cases(),
        ]);
    }

    public function edit(Customer $customer): View
    {
        $this->authorize('update', $customer);

        $customer->loadMissing('society');

        return view('commerce.customers.form', [
            'customer' => $customer,
            'kyc' => KycStatus::cases(),
            'types' => CustomerType::cases(),
            'societies' => $this->societyChoices(),
        ]);
    }

    public function update(CustomerRequest $request, Customer $customer, CustomerService $customers): RedirectResponse
    {
        $customers->update($customer, $request->validated());

        return redirect()->route('customers.show', $customer)->with('status', 'Customer saved.');
    }

    public function updateDetails(
        CustomerDetailsRequest $request,
        Customer $customer,
        CustomerService $customers,
        LedgerService $ledger,
        NumberFormatService $format,
        CompanyContext $context,
    ): JsonResponse {
        $customers->update($customer, $request->validated());

        return response()->json([
            'ok' => true,
            'customer' => [
                'uuid' => $customer->uuid,
                'name' => $customer->name,
                'code' => $customer->code,
                'mobile' => $customer->mobile,
                'walkin' => (bool) $customer->is_system,
                'is_premium' => (bool) $customer->is_premium,
            ],
            'details' => $this->detailsPayload($request, $customer->refresh()->loadMissing('society'), $ledger, $format, $context),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function detailsPayload(
        Request $request,
        Customer $customer,
        LedgerService $ledger,
        NumberFormatService $format,
        CompanyContext $context,
    ): array {
        $company = $context->company();
        $balance = $ledger->balance(PartyType::Customer, (int) $customer->id);
        $totals = $customer->sales()->pluck('total');
        $billed = $totals->reduce(fn (BigDecimal $sum, $total): BigDecimal => $sum->plus((string) $total), BigDecimal::zero());
        $canUpdate = (bool) $request->user()?->can('update', $customer);

        return [
            'name' => $customer->name,
            'code' => $customer->code,
            'mobile' => $customer->mobile,
            'email' => $customer->email,
            'type' => $customer->customer_type?->label(),
            'kyc' => $customer->kyc_status?->label(),
            'pan' => $customer->pan,
            'gstin' => $customer->gstin,
            'dob' => $customer->dob?->format('d M Y'),
            'anniversary' => $customer->anniversary?->format('d M Y'),
            'address' => collect([
                $customer->address_line1,
                $customer->address_line2,
                collect([$customer->city, $customer->state, $customer->postal_code])->filter()->join(', '),
            ])->filter()->values(),
            'notes' => $customer->notes,
            'walkin' => (bool) $customer->is_system,
            'society' => $customer->society?->name,
            'is_premium' => (bool) $customer->is_premium,
            'balance' => $format->money((string) BigDecimal::of($balance)->abs(), $company),
            'balance_sign' => BigDecimal::of($balance)->getSign(),
            'bills_count' => $totals->count(),
            'bills_total' => $format->money((string) $billed->toScale(2), $company),
            'recent' => $customer->sales()->orderByDesc('sold_at')->limit(5)->get()->map(fn ($sale): array => [
                'number' => $sale->number,
                'when' => $sale->sold_at->timezone(config('app.timezone'))->format('d M Y'),
                'total' => $format->money((string) $sale->total, $company),
                'url' => route('sales.show', $sale),
            ]),
            'url' => route('customers.show', $customer),
            'details_url' => $canUpdate ? route('customers.details', $customer) : null,
            'fields' => [
                'name' => $customer->name,
                'mobile' => $customer->mobile,
                'email' => $customer->email,
                'customer_type' => $customer->customer_type?->value,
                'kyc_status' => $customer->kyc_status?->value,
                'society_id' => $customer->society?->uuid,
                'address_line1' => $customer->address_line1,
                'address_line2' => $customer->address_line2,
                'city' => $customer->city,
                'state' => $customer->state,
                'postal_code' => $customer->postal_code,
                'country' => $customer->country ?: 'India',
                'pan' => $customer->pan,
                'gstin' => $customer->gstin,
                'dob' => $customer->dob?->format('Y-m-d'),
                'anniversary' => $customer->anniversary?->format('Y-m-d'),
                'id_proof_type' => $customer->id_proof_type,
                'id_proof_number' => $customer->id_proof_number,
                'notes' => $customer->notes,
                'is_premium' => (bool) $customer->is_premium,
                'is_active' => (bool) $customer->is_active,
            ],
            'options' => [
                'types' => collect(CustomerType::cases())->map(fn (CustomerType $type) => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ])->values(),
                'kyc' => collect(KycStatus::cases())->map(fn (KycStatus $status) => [
                    'value' => $status->value,
                    'label' => $status->label(),
                ])->values(),
                'societies' => $this->societyChoices()->map(fn (Society $society) => [
                    'value' => $society->uuid,
                    'label' => $society->name,
                ])->values(),
            ],
        ];
    }

    public function destroy(Customer $customer, CustomerService $customers): RedirectResponse
    {
        $this->authorize('delete', $customer);
        $customers->delete($customer);

        return redirect()->route('customers.index')->with('status', 'Customer removed.');
    }

    public function payment(ReceiptRequest $request, Customer $customer, PaymentService $payments): RedirectResponse
    {
        $this->authorize('view', $customer);
        $payments->receive($customer, $request->validated(), $request->user()?->id);

        return redirect()->route('customers.show', $customer)->with('status', 'Receipt saved.');
    }
}
