<?php

namespace Tests\Feature\Commerce;

use App\Models\CashDeposit;
use App\Models\MetalType;
use App\Models\Payment;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Commerce\SaleService;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashInShopTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_in_shop_is_cash_taken_less_cash_paid_out_and_bank_deposits(): void
    {
        $owner = $this->shopUser();
        $sale = $this->sellForCash($owner, '60000');
        $this->payment('CASH-OUT-1', 'out', 'cash', '5000');
        $this->payment('UPI-IN-1', 'in', 'upi', '7000');

        $page = $this->actingAs($owner)->get(route('cash.index'))->assertOk()->assertSee('Cash in shop now');
        $this->assertSame('55000.00', $page->viewData('total')['balance']);
        $this->assertSame('60000.00', $page->viewData('total')['in']);
        $this->assertSame('5000.00', $page->viewData('total')['out']);

        $this->actingAs($owner)->post(route('cash.deposits.store'), [
            'deposited_on' => '2026-10-05',
            'amount' => '20000',
            'bank' => 'SBI current account',
            'reference' => 'SLIP-9',
            'note' => 'Deposited by Ramesh',
        ])->assertRedirect(route('cash.index'))->assertSessionHasNoErrors();

        app(CompanyContext::class)->set($owner->company);
        $deposit = CashDeposit::query()->sole();
        $this->assertSame('20000.00', (string) $deposit->amount);
        $this->assertSame($owner->id, $deposit->user_id);

        $page = $this->actingAs($owner)->get(route('cash.index'))->assertOk()->assertSee('SBI current account')->assertSee('SLIP-9');
        $this->assertSame('35000.00', $page->viewData('total')['balance']);

        $dashboard = $this->actingAs($owner)->get(route('overview'))->assertOk()->assertSee('Cash in shop now');
        $this->assertSame('35000.00', $dashboard->viewData('cash')['total']['balance']);
        $this->assertSame('60000.00', $dashboard->viewData('cash')['period']['in']);

        $this->actingAs($owner)->delete(route('cash.deposits.destroy', $deposit))->assertRedirect(route('cash.index'));
        $this->assertSame('55000.00', $this->actingAs($owner)->get(route('cash.index'))->viewData('total')['balance']);

        app(CompanyContext::class)->set($owner->company);
        app(SaleService::class)->cancel($sale, 'Customer returned everything', $owner->id);

        $this->assertSame('-5000.00', $this->actingAs($owner)->get(route('cash.index'))->viewData('total')['balance']);
    }

    public function test_a_deposit_needs_an_amount_a_bank_and_a_date_that_is_not_in_the_future(): void
    {
        $owner = $this->shopUser();

        $this->actingAs($owner)->post(route('cash.deposits.store'), [
            'deposited_on' => '2026-10-07',
            'amount' => '0',
            'bank' => '',
        ])->assertSessionHasErrors(['deposited_on', 'amount', 'bank']);

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame(0, CashDeposit::query()->count());
    }

    public function test_a_cashier_cannot_see_cash_in_shop_or_record_a_deposit(): void
    {
        $cashier = $this->shopUser(role: 'cashier');

        $this->actingAs($cashier)->get(route('cash.index'))->assertForbidden();
        $this->actingAs($cashier)->post(route('cash.deposits.store'), [
            'deposited_on' => '2026-10-05',
            'amount' => '100',
            'bank' => 'SBI',
        ])->assertForbidden();
        $this->actingAs($cashier)->get(route('overview'))->assertOk()->assertDontSee('Cash in shop now');
    }

    private function payment(string $number, string $direction, string $method, string $amount): void
    {
        Payment::query()->create([
            'number' => $number,
            'direction' => $direction,
            'method' => $method,
            'amount' => $amount,
            'received_at' => now(),
        ]);
    }

    private function sellForCash(User $owner, string $cash): Sale
    {
        app(CompanyContext::class)->set($owner->company);
        $gold = MetalType::query()->where('code', 'GOLD')->firstOrFail();
        $purity = Purity::query()->where('code', '22K')->firstOrFail();
        $location = StockLocation::query()->where('code', 'MAIN')->firstOrFail();
        $this->actingAs($owner)->post(route('rates.store'), [
            'metal_uuid' => $gold->uuid,
            'purity_uuid' => $purity->uuid,
            'rate_per_gram' => '6000',
            'source' => 'manual',
        ])->assertRedirect();

        $customer = $this->actingAs($owner)->postJson(route('customers.store'), [
            'name' => 'Meera Shah',
            'mobile' => '9876500000',
            'customer_type' => 'retail',
            'kyc_status' => 'pending',
            'is_active' => true,
        ])->json();

        $this->actingAs($owner)->post(route('sales.store'), [
            'customer_uuid' => $customer['uuid'],
            'discount' => '0',
            'making_mode' => 'inside',
            'new_pieces' => [[
                'name' => 'Ring',
                'metal_uuid' => $gold->uuid,
                'purity_uuid' => $purity->uuid,
                'location_uuid' => $location->uuid,
                'gross_weight' => '10',
                'other_weight' => '0',
                'making_value' => '0',
                'wastage_value' => '0',
            ]],
            'payments' => [['method' => 'cash', 'amount' => $cash]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        app(CompanyContext::class)->set($owner->company);

        return Sale::query()->latest('id')->firstOrFail();
    }
}
