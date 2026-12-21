<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\OldGoldMeltRequest;
use App\Http\Requests\Commerce\OldGoldSendRequest;
use App\Models\OldGoldExchange;
use App\Models\OldGoldMovement;
use App\Models\Purity;
use App\Services\Commerce\OldGoldStockService;
use App\Services\Foundation\NumberFormatService;
use App\Support\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class OldGoldStockController extends Controller
{
    public function index(OldGoldStockService $stock, NumberFormatService $format, CompanyContext $context): View
    {
        $this->authorize('viewAny', OldGoldExchange::class);
        $balances = $stock->balances();

        return view('commerce.old-gold.stock', [
            'balances' => $balances,
            'taggedPieces' => $stock->taggedPieces(),
            'meltable' => $balances->filter(fn (array $row) => (float) $row['free'] > 0)->values(),
            'receivedPurities' => Purity::query()
                ->with('metalType')
                ->whereIn('metal_type_id', $balances->pluck('metal.id'))
                ->where('is_active', true)
                ->orderByDesc('fineness')
                ->get(),
            'movements' => OldGoldMovement::query()
                ->with(['metalType', 'purity', 'exchange.customer', 'item'])
                ->orderByDesc('moved_at')
                ->orderByDesc('id')
                ->paginate(25),
            'kinds' => OldGoldMovement::SEND_KINDS,
            'methods' => PaymentMethod::cases(),
            'money' => fn (string $amount) => $format->money($amount, $context->company()),
            'weight' => fn (string $amount) => $format->weight($amount, $context->company()),
        ]);
    }

    public function store(OldGoldSendRequest $request, OldGoldStockService $stock, CompanyContext $context): RedirectResponse
    {
        $movement = $stock->send($context->company(), $request->validated(), $request->user()?->id);
        $status = 'Sent out '.$movement->gross_weight.' g of '.$movement->metalType?->name.' '.$movement->purity?->name.'.';
        if ($movement->amount_received !== null && (float) $movement->amount_received > 0) {
            $status .= ' Cash received is on today’s overview.';
        }

        return redirect()->route('old-gold.stock')->with('status', $status);
    }

    public function melt(OldGoldMeltRequest $request, OldGoldStockService $stock, CompanyContext $context): RedirectResponse
    {
        $melted = $stock->melt($context->company(), $request->validated(), $request->user()?->id);
        $out = $melted['out'];
        $in = $melted['in'];

        return redirect()->route('old-gold.stock')->with('status', 'Melted '.$out->gross_weight.' g of '.$out->purity?->name.' old gold and got back '.$in->gross_weight.' g '.$in->purity?->name.'. Melting loss '.$melted['loss'].' g pure.');
    }
}
