<?php

namespace Tests\Feature\Commerce;

use App\Models\MetalRate;
use App\Models\Purity;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_owner_types_todays_rates_and_only_changed_ones_are_saved(): void
    {
        Http::fake();
        $owner = $this->shopUser();
        app(CompanyContext::class)->set($owner->company);
        $purity22 = Purity::query()->where('code', '22K')->firstOrFail();
        $purity24 = Purity::query()->where('code', '24K')->firstOrFail();
        $purity18 = Purity::query()->where('code', '18K')->firstOrFail();

        $this->actingAs($owner)->post(route('rates.today'), [
            'rates' => [$purity24->uuid => '13000', $purity22->uuid => '11900'],
        ])->assertRedirect(route('rates.index'))->assertSessionHas('status', '2 rates saved. New bills use them from now.');

        $this->actingAs($owner)->get(route('rates.index'))
            ->assertOk()
            ->assertSee("Today's rates", false)
            ->assertSee('name="rates['.$purity22->uuid.']" value=""', false)
            ->assertDontSee('Last saved')
            ->assertDontSee('Refresh board')
            ->assertDontSee('type="checkbox"', false);

        $this->actingAs($owner)->post(route('rates.today'), [
            'rates' => [$purity24->uuid => '13000.00', $purity22->uuid => '12,050', $purity18->uuid => ''],
        ])->assertSessionHas('status', '1 rate saved. New bills use them from now.');

        $this->actingAs($owner)->post(route('rates.today'), [
            'rates' => [$purity24->uuid => '13000', $purity22->uuid => '12050'],
        ])->assertSessionHas('status', 'No rate was changed.');

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame(3, MetalRate::query()->count());
        $this->assertSame('12050.00', (string) MetalRate::query()->where('purity_id', $purity22->id)->latest('id')->first()->rate_per_gram);
        $this->assertFalse(MetalRate::query()->where('purity_id', $purity18->id)->exists());
        Http::assertNothingSent();
    }

    public function test_a_wrong_rate_is_shown_next_to_its_box_and_nothing_is_saved(): void
    {
        $owner = $this->shopUser();
        app(CompanyContext::class)->set($owner->company);
        $purity22 = Purity::query()->where('code', '22K')->firstOrFail();

        $this->actingAs($owner)->from(route('rates.index'))->post(route('rates.today'), [
            'rates' => [$purity22->uuid => 'abc'],
        ])->assertSessionHasErrors('rates.'.$purity22->uuid);

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame(0, MetalRate::query()->count());
    }

    public function test_the_page_shows_only_the_last_rate_and_history_can_be_filtered(): void
    {
        $owner = $this->shopUser();
        app(CompanyContext::class)->set($owner->company);
        $purity22 = Purity::query()->where('code', '22K')->firstOrFail();
        $purity24 = Purity::query()->where('code', '24K')->firstOrFail();
        $save = fn (Purity $purity, string $rate, string $at) => $this->actingAs($owner)->post(route('rates.store'), [
            'metal_uuid' => $purity->metalType->uuid,
            'purity_uuid' => $purity->uuid,
            'rate_per_gram' => $rate,
            'effective_at' => $at,
            'source' => 'manual',
        ])->assertSessionHasNoErrors();

        $save($purity22, '6100', '2026-10-04T10:00');
        $save($purity22, '6200', '2026-10-05T10:00');
        $save($purity22, '6300', '2026-10-06T09:00');
        $save($purity24, '7400', '2026-10-05T11:00');

        $current = $this->actingAs($owner)->get(route('rates.index'))->assertOk()->viewData('current');
        $this->assertSame(['6300.00', '7400.00'], $current->map(fn (MetalRate $rate) => (string) $rate->rate_per_gram)->sort()->values()->all());
        $this->actingAs($owner)->get(route('rates.index'))->assertSee('6,300.00')->assertDontSee('6,100.00')->assertDontSee('6,200.00');

        $this->actingAs($owner)->get(route('rates.index', ['view' => 'history']))->assertOk()->assertSee('6,100.00')->assertSee('6,200.00')->assertSee('7,400.00');
        $this->actingAs($owner)->get(route('rates.index', ['view' => 'history', 'purity' => $purity24->uuid]))
            ->assertOk()->assertSee('7,400.00')->assertDontSee('6,100.00');
        $dayOnly = $this->actingAs($owner)->get(route('rates.index', ['view' => 'history', 'from' => '2026-10-05', 'to' => '2026-10-05']))->assertOk()->viewData('rates');
        $this->assertSame(['6200.00', '7400.00'], collect($dayOnly->items())->map(fn (MetalRate $rate) => (string) $rate->rate_per_gram)->sort()->values()->all());
    }
}
