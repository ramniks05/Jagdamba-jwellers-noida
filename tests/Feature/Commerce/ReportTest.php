<?php

namespace Tests\Feature\Commerce;

use App\Enums\ChargeAppliesTo;
use App\Enums\LedgerDirection;
use App\Enums\PartyType;
use App\Models\Category;
use App\Models\ChargeMethod;
use App\Models\Customer;
use App\Models\Item;
use App\Models\MetalType;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Access\AccessProvisioner;
use App\Services\Commerce\LedgerService;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_stock_report_pages_filters_and_totals_the_whole_filter(): void
    {
        $owner = $this->shopUser();
        $this->rate($owner);

        foreach (range(1, 27) as $number) {
            $this->addPiece($owner, sprintf('RING%02d', $number));
        }

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1]))
            ->assertOk()
            ->assertSee('Showing 1–25 of 27 pieces')
            ->assertSee('RING01')
            ->assertSee('RING25')
            ->assertDontSee('RING26')
            ->assertSee('Total · 27 pieces')
            ->assertSee('Grand total')
            ->assertSee('Gold')
            ->assertSee('270.000')
            ->assertSee('Print report');

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'page' => 2]))
            ->assertOk()
            ->assertSee('Showing 26–27 of 27 pieces')
            ->assertSee('RING27')
            ->assertDontSee('RING01');

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'per_page' => 50]))
            ->assertOk()
            ->assertSee('RING27')
            ->assertSee('Showing 1–27 of 27 pieces');

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'per_page' => 50, 'page' => 9]))
            ->assertOk()
            ->assertSee('Showing 1–27 of 27 pieces');

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'all' => 1, 'print' => 1]))
            ->assertOk()
            ->assertSee('RING01')
            ->assertSee('RING27')
            ->assertDontSee('Showing 1–')
            ->assertSee('window.print()', false);

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'search' => 'RING27']))
            ->assertOk()
            ->assertSee('Total · 1 piece')
            ->assertSee('RING27')
            ->assertDontSee('RING01');

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'search' => '%']))
            ->assertOk()
            ->assertSee('No pieces in stock for this filter.');

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'sort' => 'newest']))
            ->assertOk()
            ->assertSee('RING27')
            ->assertDontSee('RING01');

        $this->actingAs($owner)->get(route('reports.stock', ['report' => 1, 'status' => 'reserved']))
            ->assertOk()
            ->assertSee('No pieces in stock for this filter.');
    }

    public function test_the_sales_report_filters_by_payment_date_and_customer(): void
    {
        $owner = $this->shopUser();
        $this->rate($owner);
        $this->addPiece($owner, 'RING01');
        $this->addPiece($owner, 'RING02');
        $meera = $this->customer($owner, 'Meera Shah', '9876500000');
        $ravi = $this->customer($owner, 'Ravi Verma', '9876500001');

        $this->sell($owner, $meera, 'RING01', '10000');
        $this->sell($owner, $ravi, 'RING02', '70465');

        $this->actingAs($owner)->get(route('reports.sales'))
            ->assertOk()
            ->assertSee('Meera Shah')
            ->assertSee('Ravi Verma')
            ->assertSee('Total · 2 bills')
            ->assertSee('1,40,930.00')
            ->assertSee('60,465.00');

        $this->actingAs($owner)->get(route('reports.sales', ['payment' => 'due']))
            ->assertOk()
            ->assertSee('Meera Shah')
            ->assertDontSee('Ravi Verma')
            ->assertSee('Total · 1 bill');

        $this->actingAs($owner)->get(route('reports.sales', ['payment' => 'paid']))
            ->assertOk()
            ->assertSee('Ravi Verma')
            ->assertDontSee('Meera Shah');

        $this->actingAs($owner)->get(route('reports.sales', ['search' => '9876500001']))
            ->assertOk()
            ->assertSee('Ravi Verma')
            ->assertDontSee('Meera Shah');

        $this->actingAs($owner)->get(route('reports.sales', ['from' => '2026-09-01', 'to' => '2026-09-30']))
            ->assertOk()
            ->assertSee('No bills for this filter.');

        $this->actingAs($owner)->get(route('reports.sales', ['from' => '2026-10-31', 'to' => '2026-10-01']))
            ->assertOk()
            ->assertSee('Total · 2 bills');

        $this->actingAs($owner)->get(route('reports.sales', ['from' => 'not-a-date']))
            ->assertOk()
            ->assertSee('Total · 2 bills');
    }

    public function test_sales_report_and_sales_window_sort_by_date_then_bill_number_not_time(): void
    {
        $owner = $this->shopUser();
        $this->rate($owner);
        $this->addPiece($owner, 'RING01');
        $this->addPiece($owner, 'RING02');
        $meera = $this->customer($owner, 'Meera Shah', '9876500000');
        $ravi = $this->customer($owner, 'Ravi Verma', '9876500001');

        $this->sell($owner, $meera, 'RING01', '10000');
        $this->sell($owner, $ravi, 'RING02', '70465');

        $first = Sale::query()->orderBy('id')->firstOrFail();
        $second = Sale::query()->orderByDesc('id')->firstOrFail();
        $day = now()->startOfDay();

        // Same calendar day with reversed clock times so a time sort would flip bill order.
        $first->forceFill(['sold_at' => $day->copy()->setTime(18, 30)])->save();
        $second->forceFill(['sold_at' => $day->copy()->setTime(9, 15)])->save();

        $reportOrder = Sale::query()
            ->where('status', 'posted')
            ->orderByRaw('date(sold_at) asc')
            ->orderBy('number')
            ->pluck('number')
            ->all();
        $this->assertSame([$first->number, $second->number], $reportOrder);

        $this->actingAs($owner)->get(route('reports.sales', [
            'from' => $day->toDateString(),
            'to' => $day->toDateString(),
        ]))->assertOk()->assertSeeInOrder([$first->number, $second->number]);

        $indexOrder = Sale::query()
            ->orderByRaw('date(sold_at) desc')
            ->orderByDesc('number')
            ->pluck('number')
            ->all();
        $this->assertSame([$second->number, $first->number], $indexOrder);

        $this->actingAs($owner)->get(route('sales.index'))
            ->assertOk()
            ->assertSeeInOrder([$second->number, $first->number]);
    }

    public function test_the_outstanding_report_lists_dues_and_advances_and_stays_closed_to_a_cashier(): void
    {
        $owner = $this->shopUser();
        $this->rate($owner);
        $this->addPiece($owner, 'RING01');
        $meera = $this->customer($owner, 'Meera Shah', '9876500000');
        $ravi = $this->customer($owner, 'Ravi Verma', '9876500001');
        $this->sell($owner, $meera, 'RING01', '10000');

        $this->seeShop($owner);
        app(LedgerService::class)->post((int) $owner->company_id, PartyType::Customer, (int) $ravi->id, LedgerDirection::Credit, '5000.00', 'Order advance');

        $bill = Sale::query()->where('customer_id', $meera->id)->firstOrFail();
        $this->actingAs($owner)->get(route('reports.outstanding'))
            ->assertOk()
            ->assertSee('Meera Shah')
            ->assertDontSee('Ravi Verma')
            ->assertSee('60,465.00')
            ->assertSee('Pay '.$bill->number)
            ->assertSee(route('sales.show', $bill), false)
            ->assertSee('Total · 1 customer');

        $this->actingAs($owner)->get(route('reports.outstanding', ['show' => 'advance']))
            ->assertOk()
            ->assertSee('Ravi Verma')
            ->assertDontSee('Meera Shah')
            ->assertSee('5,000.00');

        $this->actingAs($owner)->get(route('reports.outstanding', ['search' => 'Ravi']))
            ->assertOk()
            ->assertSee('Nobody has an outstanding balance.');

        $cashier = User::factory()->create(['company_id' => $owner->company_id, 'email' => 'cashier@jagdamba.test']);
        $this->seeShop($owner);
        app(AccessProvisioner::class)->grant($cashier, 'cashier');

        foreach (['reports.stock', 'reports.sales', 'reports.outstanding'] as $route) {
            $this->actingAs($cashier)->get(route($route))->assertForbidden();
        }
    }

    public function test_pieces_are_counted_by_category_on_the_pieces_page_and_its_report(): void
    {
        $owner = $this->shopUser();
        $this->rate($owner);
        foreach (['RING01', 'RING02', 'RING03'] as $code) {
            $this->addPiece($owner, $code);
        }
        foreach (['CHAIN01', 'CHAIN02'] as $code) {
            $this->addPiece($owner, $code, 'CHAIN');
        }
        $this->sell($owner, $this->customer($owner, 'Meera Shah', '9876500011'), 'RING01', '71000');
        $this->seeShop($owner);
        $chain = Category::query()->where('code', 'CHAIN')->firstOrFail();

        $page = $this->actingAs($owner)->get(route('items.index'))
            ->assertOk()
            ->assertSee('Pieces by category · 4 left of 5 pcs · 1 sold')
            ->assertSee('left of 3 pcs')
            ->assertSee('Pieces by category report');
        $summary = $page->viewData('categorySummary')->keyBy('name');
        $this->assertSame(2, $summary['Ring']['in_stock']);
        $this->assertSame(3, $summary['Ring']['total']);
        $this->assertSame(1, $summary['Ring']['sold']);
        $this->assertSame(2, $summary['Chain']['in_stock']);
        $this->assertSame('20.000', $summary['Chain']['net']);

        $chains = $this->actingAs($owner)->get(route('items.index', ['status' => 'available', 'category' => $chain->uuid]))
            ->assertOk()
            ->assertSee('Category: Chain');
        $this->assertSame(['CHAIN01', 'CHAIN02'], $chains->viewData('items')->pluck('item_code')->sort()->values()->all());

        $report = $this->actingAs($owner)->get(route('reports.categories'))
            ->assertOk()
            ->assertSee('Pieces by category report')
            ->assertSee('4 pcs in stock');
        $rows = $report->viewData('rows')->keyBy('name');
        $this->assertSame(1, $rows['Ring']['sold']);
        $this->assertSame(2, $rows['Ring']['in_stock']);
        $this->assertSame(4, $report->viewData('totals')['in_stock']);

        $silver = MetalType::query()->where('code', 'SILVER')->firstOrFail();
        $this->assertCount(0, $this->actingAs($owner)->get(route('reports.categories', ['metal' => $silver->uuid]))->assertOk()->viewData('rows'));
    }

    private function rate(User $owner): void
    {
        $this->seeShop($owner);
        $this->actingAs($owner)->post(route('rates.store'), [
            'metal_uuid' => MetalType::query()->where('code', 'GOLD')->firstOrFail()->uuid,
            'purity_uuid' => Purity::query()->where('code', '22K')->firstOrFail()->uuid,
            'rate_per_gram' => '6000',
            'source' => 'manual',
        ])->assertRedirect(route('rates.index'));
    }

    private function addPiece(User $owner, string $code, string $category = 'RING'): void
    {
        $this->seeShop($owner);

        $this->actingAs($owner)->post(route('items.store'), [
            'name' => 'Gold ring',
            'item_code' => $code,
            'sku' => $code,
            'category_uuid' => Category::query()->where('code', $category)->firstOrFail()->uuid,
            'metal_uuid' => MetalType::query()->where('code', 'GOLD')->firstOrFail()->uuid,
            'purity_uuid' => Purity::query()->where('code', '22K')->firstOrFail()->uuid,
            'location_uuid' => StockLocation::query()->where('code', 'MAIN')->firstOrFail()->uuid,
            'gross_weight' => '10',
            'stone_weight' => '0',
            'other_weight' => '0',
            'making_method_uuid' => ChargeMethod::query()->where('applies_to', ChargeAppliesTo::Making)->where('code', 'per_gram')->firstOrFail()->uuid,
            'making_value' => '500',
            'wastage_method_uuid' => ChargeMethod::query()->where('applies_to', ChargeAppliesTo::Wastage)->where('code', 'percentage')->firstOrFail()->uuid,
            'wastage_value' => '5',
            'stone_value' => '1000',
            'cost_price' => '60000',
            'selling_price' => '70000',
            'mrp' => '75000',
        ])->assertRedirect();
    }

    private function customer(User $owner, string $name, string $mobile): Customer
    {
        $this->actingAs($owner)->post(route('customers.store'), [
            'name' => $name,
            'mobile' => $mobile,
            'kyc_status' => 'pending',
            'customer_type' => 'retail',
            'is_active' => '1',
        ])->assertRedirect();

        $this->seeShop($owner);

        return Customer::query()->where('mobile', $mobile)->firstOrFail();
    }

    private function sell(User $owner, Customer $customer, string $code, string $cash): void
    {
        $this->seeShop($owner);

        $this->actingAs($owner)->post(route('sales.store'), [
            'customer_uuid' => $customer->uuid,
            'item_ids' => [Item::query()->where('item_code', $code)->firstOrFail()->uuid],
            'discount' => '500',
            'making_mode' => 'inside',
            'payments' => [
                ['method' => 'cash', 'amount' => $cash],
            ],
        ])->assertRedirect();
    }

    private function seeShop(User $user): void
    {
        app(CompanyContext::class)->set($user->company);
    }
}
