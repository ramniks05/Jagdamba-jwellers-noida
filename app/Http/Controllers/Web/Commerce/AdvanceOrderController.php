<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Enums\ChargeAppliesTo;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\AdvanceOrderActionRequest;
use App\Http\Requests\Commerce\AdvanceOrderPaymentRequest;
use App\Http\Requests\Commerce\AdvanceOrderRequest;
use App\Http\Requests\Commerce\AdvanceOrderUpdateRequest;
use App\Models\AdvanceOrder;
use App\Models\Branch;
use App\Models\Category;
use App\Models\ChargeMethod;
use App\Models\Customer;
use App\Models\MetalRate;
use App\Models\MetalType;
use App\Models\Payment;
use App\Services\Commerce\AdvanceOrderService;
use App\Services\Foundation\NumberFormatService;
use App\Services\Foundation\SettingService;
use App\Support\CompanyContext;
use App\Support\CustomerShare;
use App\Support\RupeesInWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdvanceOrderController extends Controller
{
    public function index(Request $request, NumberFormatService $format, CompanyContext $context): View
    {
        $this->authorize('viewAny', AdvanceOrder::class);
        $show = in_array($request->query('show'), ['open', 'delivered', 'cancelled', 'all'], true) ? $request->query('show') : 'open';
        $today = now()->timezone(config('app.timezone'))->toDateString();
        $open = fn () => AdvanceOrder::query()->whereIn('status', AdvanceOrder::OPEN);
        $late = $open()->where('status', 'booked')->whereDate('due_on', '<', $today)->count();
        $held = (string) ($open()->selectRaw('coalesce(sum(advance_paid), 0) - coalesce(sum(advance_refunded), 0) as held')->value('held') ?: '0');

        return view('commerce.orders.index', [
            'kpis' => [
                ['label' => 'Open orders', 'value' => $open()->count(), 'icon' => 'journal-bookmark', 'foot' => 'Being made or ready'],
                ['label' => 'Ready to deliver', 'value' => $open()->where('status', 'ready')->count(), 'icon' => 'check2-circle', 'tone' => 'green', 'foot' => 'Call the customer'],
                ['label' => 'Late', 'value' => $late, 'icon' => 'alarm', 'tone' => $late > 0 ? 'red' : 'amber', 'foot' => 'Past the delivery date'],
                ['label' => 'Advance held', 'value' => $format->money($held, $context->company()), 'icon' => 'wallet2', 'tone' => 'blue', 'foot' => 'On open orders'],
            ],
            'orders' => AdvanceOrder::query()
                ->with(['customer', 'metalType', 'purity', 'lines.metalType', 'lines.purity'])
                ->when($show === 'open', fn ($query) => $query->whereIn('status', AdvanceOrder::OPEN))
                ->when(in_array($show, ['delivered', 'cancelled'], true), fn ($query) => $query->where('status', $show))
                ->orderByRaw('due_on is null')
                ->orderBy('due_on')
                ->orderByDesc('booked_at')
                ->paginate(20)
                ->withQueryString(),
            'show' => $show,
            'money' => fn (string $amount) => $format->money($amount, $context->company()),
            'weight' => fn (string $amount) => $format->weight($amount, $context->company()),
        ]);
    }

    public function create(SettingService $settings, CompanyContext $context): View
    {
        $this->authorize('create', AdvanceOrder::class);

        return view('commerce.orders.create', $this->orderFormData($settings, $context) + [
            'methods' => PaymentMethod::cases(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderFormData(SettingService $settings, CompanyContext $context): array
    {
        $company = $context->company();

        return [
            'customers' => Customer::query()->where('is_active', true)->where('is_system', false)->orderBy('name')->get(),
            'metals' => MetalType::query()->with(['purities' => fn ($purities) => $purities->active()])->active()->orderBy('name')->get(),
            'categories' => Category::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
            'making' => ChargeMethod::query()->where('applies_to', ChargeAppliesTo::Making)->where('is_active', true)->orderBy('name')->get(),
            'rates' => MetalRate::query()->inForce()->orderByDesc('effective_at')->orderByDesc('id')->get(['metal_type_id', 'purity_id', 'branch_id', 'rate_per_gram']),
            'branchId' => Branch::query()->where('is_head_office', true)->value('id'),
            'gstPercent' => (string) ($settings->get('pricing.gst_percent', $company) ?? '0'),
            'makingMode' => (string) ($settings->get('pricing.making_mode', $company) ?? 'inside'),
            'makingGstPercent' => (string) ($settings->get('pricing.making_gst_percent', $company) ?? '0'),
            'taxExclusive' => $settings->get('invoice.tax_display', $company) !== 'inclusive',
            'roundRupee' => (bool) $settings->get('pricing.round_rupee', $company),
        ];
    }

    public function store(AdvanceOrderRequest $request, AdvanceOrderService $orders, CompanyContext $context): RedirectResponse
    {
        $order = $orders->book($context->company(), $request->validated(), $request->user()?->id);

        return redirect()->route('orders.show', $order)->with('status', 'Order '.$order->number.' booked.');
    }

    public function edit(AdvanceOrder $order, SettingService $settings, CompanyContext $context, NumberFormatService $format): View|RedirectResponse
    {
        $this->authorize('update', $order);

        if (! $order->isOpen()) {
            return redirect()->route('orders.show', $order)->with('status', 'This order cannot be edited.');
        }

        $order->load(['customer', 'metalType', 'purity', 'lines.metalType', 'lines.purity', 'payments']);

        return view('commerce.orders.edit', $this->orderFormData($settings, $context) + [
            'order' => $order,
            'money' => fn (string $amount) => $format->money($amount, $context->company()),
            'weight' => fn (string $amount) => $format->weight($amount, $context->company()),
        ]);
    }

    public function update(AdvanceOrderUpdateRequest $request, AdvanceOrder $order, AdvanceOrderService $orders): RedirectResponse
    {
        $order = $orders->revise($order, $request->validated());

        return redirect()->route('orders.show', $order)->with('status', 'Order '.$order->number.' updated.');
    }

    public function updatePayment(AdvanceOrderPaymentRequest $request, AdvanceOrder $order, Payment $payment, AdvanceOrderService $orders): RedirectResponse
    {
        $orders->updateAdvancePayment($order, $payment, $request->validated(), $request->user()?->id);

        return redirect()->route('orders.show', $order)->with('status', 'Advance receipt '.$payment->number.' updated.');
    }

    public function show(AdvanceOrder $order, AdvanceOrderService $orders, NumberFormatService $format, CompanyContext $context, SettingService $settings): View
    {
        $this->authorize('view', $order);
        $company = $context->company();
        $order->load(['customer', 'metalType', 'purity', 'lines.metalType', 'lines.purity', 'payments', 'sale']);
        $money = fn (string $amount) => $format->money($amount, $company);
        $weight = fn (string $amount) => $format->weight($amount, $company);
        $estimate = $orders->estimate($order, $company);
        $metal = $order->metalSummary();
        $lineShare = $order->lines->isNotEmpty()
            ? $order->lines->map(fn ($line) => ($line->item_name ?: $order->description).': '.trim($line->metalLabel()).' about '.$weight((string) $line->expected_weight).' @ '.$money((string) $line->rate_per_gram).' / g')->implode("\n")
            : $metal.' about '.$weight((string) $order->expected_weight)."\n".'Rate locked '.$money((string) $order->rate_per_gram).' per gram';
        $share = $company->displayName()."\n"
            .'Order booking '.$order->number."\n"
            .'Date '.$order->booked_at?->timezone(config('app.timezone'))->format('d-m-Y')."\n"
            .'Customer '.($order->customer?->name)."\n\n"
            .($order->lines->isNotEmpty() ? '' : $order->description."\n")
            .$lineShare."\n"
            .($order->due_on ? 'Delivery by '.$order->due_on->format('d-m-Y')."\n" : '')
            ."\n".'Estimated bill '.$money($estimate['total'])."\n"
            .'Advance paid '.$money($order->advanceHeld())."\n"
            .'Estimated balance '.$money($estimate['balance'])."\n\n"
            .'The final bill uses the actual weight at the locked rate. Please bring this slip at delivery.';

        return view('commerce.orders.show', [
            'order' => $order,
            'company' => $company,
            'estimate' => $estimate,
            'advanceWords' => RupeesInWords::format($order->advanceHeld()),
            'showLogo' => (bool) $settings->get('invoice.show_logo', $company),
            'footer' => (string) ($settings->get('invoice.footer_note', $company) ?? ''),
            'shareUrl' => CustomerShare::whatsapp($order->customer?->mobile, $share),
            'methods' => PaymentMethod::cases(),
            'gstPercent' => (string) ($settings->get('pricing.gst_percent', $company) ?? '0'),
            'makingGstPercent' => (string) ($settings->get('pricing.making_gst_percent', $company) ?? '0'),
            'money' => $money,
            'weight' => $weight,
        ]);
    }

    public function advance(AdvanceOrderActionRequest $request, AdvanceOrder $order, AdvanceOrderService $orders): RedirectResponse
    {
        $data = $request->validated();

        if (array_key_exists('advance_held', $data)) {
            $before = (float) $order->advanceHeld();
            $orders->setAdvanceHeld($order, $data, $request->user()?->id);
            $after = (float) $order->refresh()->advanceHeld();
            $status = $after > $before
                ? 'Advance updated. Extra cash saved on the order.'
                : ($after < $before
                    ? 'Advance updated. Difference refunded to the customer.'
                    : 'Advance held is unchanged.');
        } else {
            $orders->addAdvance($order, $data, $request->user()?->id);
            $status = 'Advance saved.';
        }

        return redirect()->route('orders.show', $order)->with('status', $status);
    }

    public function ready(AdvanceOrderActionRequest $request, AdvanceOrder $order, AdvanceOrderService $orders): RedirectResponse
    {
        $orders->markReady($order);

        return redirect()->route('orders.show', $order)->with('status', 'Order marked ready. Call the customer.');
    }

    public function cancel(AdvanceOrderActionRequest $request, AdvanceOrder $order, AdvanceOrderService $orders): RedirectResponse
    {
        $order = $orders->cancel($order, $request->validated(), $request->user()?->id);
        $left = (float) $order->advanceHeld() > 0 ? ' The rest of the advance stays on the customer’s account.' : '';

        return redirect()->route('orders.show', $order)->with('status', 'Order cancelled.'.$left);
    }
}
