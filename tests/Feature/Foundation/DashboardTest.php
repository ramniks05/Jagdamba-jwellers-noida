<?php

namespace Tests\Feature\Foundation;

use App\Models\MetalType;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\User;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dashboard_sums_the_chosen_period_and_links_to_the_details(): void
    {
        $owner = $this->shopUser();
        $sale = $this->sell($owner);

        $page = $this->actingAs($owner)->get(route('overview'))
            ->assertOk()
            ->assertSee('Good ')
            ->assertSee('Sales today')
            ->assertSee('Net sell today')
            ->assertSee('Stock in shop')
            ->assertSee('Money outside')
            ->assertSee('Latest bills')
            ->assertSee($sale->number)
            ->assertSee('1 bill not sent on WhatsApp');
        $today = $page->viewData('today');
        $page->assertSee(e(route('sales.index', ['from' => $today, 'to' => $today, 'whatsapp' => 'not-sent'])), false);

        $this->assertSame('today', $page->viewData('period'));
        $this->assertSame(1, $page->viewData('sales')['bills']);
        $this->assertSame('61800.000', number_format((float) $page->viewData('sales')['amount'], 3, '.', ''));
        $this->assertSame('10.000', number_format((float) $page->viewData('metalSold')->first()['grams'], 3, '.', ''));
        $this->assertCount(14, $page->viewData('trend'));

        $month = $this->actingAs($owner)->get(route('overview', ['period' => 'month']))->assertOk()->assertSee('Sales this month');
        $this->assertSame(1, $month->viewData('sales')['bills']);

        $year = $this->actingAs($owner)->get(route('overview', ['period' => 'year']))->assertOk()->assertSee('Sales by month');
        $this->assertTrue($year->viewData('trendMonthly'));

        $this->assertSame('today', $this->actingAs($owner)->get(route('overview', ['period' => 'decade']))->assertOk()->viewData('period'));
    }

    private function sell(User $owner): Sale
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
            'payments' => [['method' => 'cash', 'amount' => '60000']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        app(CompanyContext::class)->set($owner->company);

        return Sale::query()->latest('id')->firstOrFail();
    }
}
