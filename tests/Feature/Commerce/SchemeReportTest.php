<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\GoldScheme;
use App\Models\SchemeEnrollment;
use App\Models\User;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemeReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_report_totals_every_passbook_and_flags_late_members(): void
    {
        [$owner, $gold, $flexi] = $this->members();

        $this->actingAs($owner)->get(route('reports.schemes'))
            ->assertOk()
            ->assertSee('Scheme report')
            ->assertSee('Meera Shah')
            ->assertSee('Ravi Kumar')
            ->assertSee('Asha Jain')
            ->assertSee('2 months late')
            ->assertViewHas('filters', fn (array $filters) => $filters['from'] === '2026-10-01' && $filters['to'] === '2026-10-06')
            ->assertViewHas('memberCount', 3)
            ->assertViewHas('activeCount', 2)
            ->assertViewHas('maturedCount', 1)
            ->assertViewHas('inRange', '5000.00')
            ->assertViewHas('inRangeMonths', 1)
            ->assertViewHas('collected', '17000.00')
            ->assertViewHas('lateMembers', 1)
            ->assertViewHas('lateMonths', 2)
            ->assertViewHas('lateAmount', '10000.00')
            ->assertViewHas('readyMembers', 0)
            ->assertViewHas('closedCount', 1)
            ->assertViewHas('closedValue', '7000.00')
            ->assertViewHas('byScheme', function ($rows) use ($gold, $flexi): bool {
                $byId = $rows->keyBy(fn (array $row) => $row['scheme']->id);

                return $byId[$gold->id]['members'] === 2
                    && $byId[$gold->id]['collected'] === '10000.00'
                    && $byId[$gold->id]['in_range'] === '5000.00'
                    && $byId[$gold->id]['late_months'] === 2
                    && $byId[$flexi->id]['members'] === 1
                    && $byId[$flexi->id]['active'] === 0
                    && $byId[$flexi->id]['collected'] === '7000.00';
            });

        $this->actingAs($owner)->get(route('reports.schemes', ['from' => '2026-08-01', 'to' => '2026-10-06']))
            ->assertViewHas('inRange', '17000.00')
            ->assertViewHas('inRangeMonths', 4);
    }

    public function test_the_report_filters_by_status_scheme_and_search(): void
    {
        [$owner, , $flexi] = $this->members();
        $names = fn (array $query) => $this->actingAs($owner)->get(route('reports.schemes', $query))
            ->assertOk()
            ->viewData('rows')
            ->getCollection()
            ->map(fn (SchemeEnrollment $row) => $row->customer->name)
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['Meera Shah'], $names(['status' => 'late']));
        $this->assertSame(['Meera Shah', 'Ravi Kumar'], $names(['status' => 'active']));
        $this->assertSame(['Asha Jain'], $names(['status' => 'matured']));
        $this->assertSame(['Ravi Kumar'], $names(['status' => 'paid']));
        $this->assertSame(['Meera Shah'], $names(['status' => 'unpaid']));
        $this->assertSame(['Asha Jain', 'Meera Shah'], $names(['status' => 'paid', 'from' => '2026-08-01', 'to' => '2026-08-31']));
        $this->assertSame(['Asha Jain'], $names(['scheme' => $flexi->uuid]));
        $this->assertSame(['Ravi Kumar'], $names(['search' => 'Ravi']));
        $this->assertSame(['Meera Shah', 'Ravi Kumar'], $names(['search' => 'SCH', 'status' => 'active']));
    }

    public function test_a_member_with_every_month_paid_shows_as_ready_to_mature(): void
    {
        [$owner, $gold] = $this->members();
        $meera = SchemeEnrollment::query()->whereHas('customer', fn ($rows) => $rows->where('name', 'Meera Shah'))->firstOrFail();
        foreach ($meera->installments()->whereNull('paid_at')->orderBy('due_on')->get() as $month) {
            $this->actingAs($owner)->put(route('enrollments.installments.row', [$meera, $month]), [
                'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-10-03',
            ])->assertSessionHasNoErrors();
        }

        $this->actingAs($owner)->get(route('reports.schemes', ['scheme' => $gold->uuid]))
            ->assertSee('Ready to mature')
            ->assertViewHas('readyMembers', 1)
            ->assertViewHas('lateMembers', 0)
            ->assertViewHas('inRange', '15000.00')
            ->assertViewHas('byScheme', fn ($rows) => $rows->isEmpty());
    }

    public function test_the_scheme_list_links_to_the_report(): void
    {
        $owner = $this->shopUser();

        $this->actingAs($owner)->get(route('schemes.index'))
            ->assertOk()
            ->assertSee(route('reports.schemes'), false);
    }

    /**
     * Tests run on 6 Oct 2026.
     * Meera: Gold Plus (₹5,000 × 3) from 1 Aug, paid only August, so September and October are late.
     * Ravi: Gold Plus from 1 Oct, paid October on 5 Oct.
     * Asha: Flexi (2 months, any amount) from 1 Aug, paid ₹4,000 and ₹3,000, matured today.
     *
     * @return array{0: User, 1: GoldScheme, 2: GoldScheme}
     */
    private function members(): array
    {
        $owner = $this->shopUser();
        $gold = $this->scheme($owner, 'GOLD3', 'Gold Plus', 'fixed', '5000', 3);
        $flexi = $this->scheme($owner, 'FLEX2', 'Flexi', 'variable', null, 2);

        $meera = $this->join($owner, $gold, 'Meera Shah', '2026-08-01');
        $this->pay($owner, $meera, [['5000', '2026-08-10']]);

        $ravi = $this->join($owner, $gold, 'Ravi Kumar', '2026-10-01');
        $this->pay($owner, $ravi, [['5000', '2026-10-05']]);

        $asha = $this->join($owner, $flexi, 'Asha Jain', '2026-08-01');
        $this->pay($owner, $asha, [['4000', '2026-08-10'], ['3000', '2026-09-10']]);
        $this->actingAs($owner)->post(route('enrollments.mature', $asha))->assertSessionHasNoErrors();
        $this->seeShop($owner);

        return [$owner, $gold, $flexi];
    }

    private function scheme(User $owner, string $code, string $name, string $mode, ?string $monthly, int $duration): GoldScheme
    {
        $this->seeShop($owner);
        $this->actingAs($owner)->post(route('schemes.store'), [
            'code' => $code,
            'name' => $name,
            'installment_mode' => $mode,
            'monthly_amount' => $monthly,
            'duration_months' => (string) $duration,
            'bonus_type' => 'fixed',
            'bonus_value' => '0',
            'is_active' => '1',
        ])->assertRedirect();
        $this->seeShop($owner);

        return GoldScheme::query()->where('code', $code)->firstOrFail();
    }

    private function join(User $owner, GoldScheme $scheme, string $name, string $startedOn): SchemeEnrollment
    {
        $this->actingAs($owner)->post(route('customers.store'), [
            'name' => $name,
            'customer_type' => 'retail',
            'kyc_status' => 'pending',
            'is_active' => '1',
        ])->assertRedirect();
        $this->seeShop($owner);
        $customer = Customer::query()->where('name', $name)->firstOrFail();

        $this->actingAs($owner)->post(route('schemes.enroll', $scheme), [
            'customer_uuid' => $customer->uuid,
            'started_on' => $startedOn,
        ])->assertRedirect();
        $this->seeShop($owner);

        return SchemeEnrollment::query()->where('customer_id', $customer->id)->firstOrFail();
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $payments  [amount, paid on], oldest month first
     */
    private function pay(User $owner, SchemeEnrollment $enrollment, array $payments): void
    {
        $months = $enrollment->installments()->orderBy('due_on')->orderBy('id')->get()->values();

        foreach ($payments as $index => [$amount, $paidOn]) {
            $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[$index]]), [
                'amount' => $amount,
                'method' => 'cash',
                'paid_on' => $paidOn,
            ])->assertSessionHasNoErrors();
            $this->seeShop($owner);
        }
    }

    private function seeShop(User $user): void
    {
        app(CompanyContext::class)->set($user->company);
    }
}
