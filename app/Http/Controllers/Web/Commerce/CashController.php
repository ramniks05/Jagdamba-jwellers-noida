<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commerce\CashDepositRequest;
use App\Models\CashDeposit;
use App\Services\Commerce\CashBook;
use App\Services\Foundation\NumberFormatService;
use App\Support\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CashController extends Controller
{
    public function index(Request $request, CashBook $cash, NumberFormatService $format, CompanyContext $context): View
    {
        $this->authorize('cash.view');
        $company = $context->company();
        $today = now()->toDateString();

        return view('commerce.cash.index', [
            'total' => $cash->balance(),
            'today' => $cash->between($today, $today),
            'deposits' => CashDeposit::query()->with('user:id,name')->latest('deposited_on')->latest('id')->paginate(20),
            'banks' => CashDeposit::query()->latest('id')->limit(50)->pluck('bank')->unique()->values(),
            'todayDate' => $today,
            'canDeposit' => $request->user()?->can('cash.deposit') ?? false,
            'money' => fn (string $amount) => $format->money($amount, $company),
        ]);
    }

    public function store(CashDepositRequest $request, NumberFormatService $format, CompanyContext $context): RedirectResponse
    {
        $deposit = CashDeposit::query()->create($request->validated() + ['user_id' => $request->user()?->id]);

        return redirect()->route('cash.index')->with('status', 'Bank deposit of '.$format->money((string) $deposit->amount, $context->company()).' saved. Cash in shop is reduced.');
    }

    public function destroy(Request $request, CashDeposit $deposit): RedirectResponse
    {
        $this->authorize('cash.deposit');
        $deposit->delete();

        return redirect()->route('cash.index')->with('status', 'Bank deposit removed. The amount is back in cash in shop.');
    }
}
