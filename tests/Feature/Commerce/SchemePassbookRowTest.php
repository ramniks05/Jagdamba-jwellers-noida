<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\GoldScheme;
use App\Models\Payment;
use App\Models\SchemeEnrollment;
use App\Models\SchemeInstallment;
use App\Models\User;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemePassbookRowTest extends TestCase
{
    use RefreshDatabase;

    public function test_months_are_paid_in_order_and_each_opens_the_next(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('fixed', '5000', 3);
        $row = fn ($month) => route('enrollments.installments.row', [$enrollment, $month]);

        // Month 1 is unpaid, so month 3 (or month 2) cannot be recorded yet.
        foreach ([2, 1] as $index) {
            $this->actingAs($owner)->put($row($months[$index]), [
                'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-09-15',
            ])->assertSessionHasErrors('amount');
        }
        $this->seeShop($owner);
        $this->assertSame(0, $enrollment->installments()->whereNotNull('paid_at')->count());
        $this->assertSame(0, Payment::query()->count());

        // A fixed amount is shown as text, so the row form carries it in a hidden field.
        $this->actingAs($owner)->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('Collect month 1 of 3', false)
            ->assertSee('Pay month 1 first', false)
            ->assertSee('name="amount" form="row-'.$months[0]->id.'" value="5000.00"', false)
            ->assertDontSee('name="amount" form="row-'.$months[1]->id.'"', false);

        // Month 1, with its own date, paid by and reference. Month 2 opens.
        $this->actingAs($owner)->put($row($months[0]), [
            'amount' => '5000', 'method' => 'upi', 'reference' => 'UPI-1', 'paid_on' => '2026-08-15',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->seeShop($owner);
        $first = $months[0]->refresh();
        $payment = Payment::query()->findOrFail($first->payment_id);
        $this->assertSame('upi', $payment->method->value);
        $this->assertSame('UPI-1', $payment->reference);
        $this->assertSame('2026-08-15', $payment->received_at->timezone(config('app.timezone'))->toDateString());

        $this->actingAs($owner)->get(route('enrollments.show', $enrollment))
            ->assertSee('Collect month 2 of 3', false)
            ->assertSee('Pay month 2 first', false);

        // Month 3 is still locked until month 2 is paid.
        $this->actingAs($owner)->put($row($months[2]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-09-15',
        ])->assertSessionHasErrors('amount');
        $this->actingAs($owner)->put($row($months[1]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-09-15',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->put($row($months[2]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-10-01',
        ])->assertSessionHasNoErrors();

        $this->seeShop($owner);
        $this->assertSame(3, $enrollment->installments()->whereNotNull('paid_at')->count());
    }

    public function test_a_paid_month_can_have_its_date_paid_by_and_reference_corrected(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('fixed', '5000', 3);
        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '5000',
            'method' => 'upi',
            'reference' => 'UPI-1',
            'paid_on' => '2026-08-10',
        ])->assertSessionHasNoErrors();
        $paymentId = $months[0]->refresh()->payment_id;

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '5000',
            'method' => 'cash',
            'reference' => '',
            'paid_on' => '2026-08-12',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->seeShop($owner);
        $months[0]->refresh();
        $this->assertSame('2026-08-12', $months[0]->paid_at->timezone(config('app.timezone'))->toDateString());
        $this->assertSame($paymentId, $months[0]->payment_id, 'The receipt is corrected, not replaced.');

        $payment = Payment::query()->findOrFail($paymentId);
        $this->assertSame('cash', $payment->method->value);
        $this->assertNull($payment->reference);
        $this->assertSame('2026-08-12', $payment->received_at->timezone(config('app.timezone'))->toDateString());
        $this->assertSame(1, Payment::query()->where('narration', 'Scheme '.$enrollment->number)->count());
    }

    public function test_a_row_is_refused_for_a_wrong_date_or_amount_and_nothing_is_saved(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('fixed', '5000', 3);

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => now()->addDay()->toDateString(),
        ])->assertSessionHasErrors('paid_on');

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-07-01',
        ])->assertSessionHasErrors('paid_on');

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '4000', 'method' => 'cash', 'paid_on' => '2026-08-10',
        ])->assertSessionHasErrors('amount');

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '',
        ])->assertSessionHasErrors('paid_on');

        $this->seeShop($owner);
        $this->assertSame(0, $enrollment->installments()->whereNotNull('paid_at')->count());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_a_month_from_another_passbook_cannot_be_saved_here(): void
    {
        [$owner, $enrollment] = $this->passbook('fixed', '5000', 3);
        $foreign = SchemeInstallment::query()->create([
            'company_id' => $enrollment->company_id,
            'scheme_enrollment_id' => SchemeEnrollment::query()->create([
                'company_id' => $enrollment->company_id,
                'gold_scheme_id' => $enrollment->gold_scheme_id,
                'customer_id' => $enrollment->customer_id,
                'number' => 'OTHER-1',
                'started_on' => '2026-08-01',
                'status' => 'active',
            ])->id,
            'due_on' => '2026-08-01',
            'amount' => '5000',
        ]);

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $foreign]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-08-10',
        ])->assertNotFound();

        $this->seeShop($owner);
        $this->assertNull($foreign->refresh()->paid_at);
    }

    public function test_a_paid_amount_of_a_variable_scheme_is_locked_once_the_scheme_matures(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('variable', null, 2);
        foreach ($months as $month) {
            $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $month]), [
                'amount' => '4000', 'method' => 'cash', 'paid_on' => '2026-08-10',
            ])->assertSessionHasNoErrors();
        }
        $this->actingAs($owner)->post(route('enrollments.mature', $enrollment))->assertSessionHasNoErrors();

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '4500', 'method' => 'cash', 'paid_on' => '2026-08-10',
        ])->assertSessionHasErrors('amount');

        // The date, paid by and reference can still be corrected after maturity.
        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '4000', 'method' => 'upi', 'reference' => 'UPI-OK', 'paid_on' => '2026-08-11',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->seeShop($owner);
        $this->assertSame('upi', Payment::query()->findOrFail($months[0]->refresh()->payment_id)->method->value);
    }

    public function test_a_month_paid_by_mistake_can_be_reversed_and_paid_again(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('fixed', '5000', 3);
        $row = fn ($month) => route('enrollments.installments.row', [$enrollment, $month]);
        $reverse = fn ($month) => route('enrollments.installments.reverse', [$enrollment, $month]);
        foreach ([0, 1] as $index) {
            $this->actingAs($owner)->put($row($months[$index]), [
                'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-09-1'.$index,
            ])->assertSessionHasNoErrors();
        }

        $this->actingAs($owner)->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('form="reverse-'.$months[1]->id.'"', false)
            ->assertDontSee('form="reverse-'.$months[2]->id.'"', false);

        // Month 3 was never paid, so there is nothing to reverse.
        $this->actingAs($owner)->delete($reverse($months[2]))->assertSessionHasErrors('amount');

        $this->seeShop($owner);
        $receipt = $months[1]->refresh()->payment_id;
        $this->actingAs($owner)->delete($reverse($months[1]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('enrollments.show', $enrollment).'#month-'.$months[1]->id);

        $this->seeShop($owner);
        $months[1]->refresh();
        $this->assertNull($months[1]->paid_at);
        $this->assertNull($months[1]->payment_id);
        $this->assertSame('5000.00', (string) $months[1]->amount);
        $this->assertNull(Payment::query()->find($receipt), 'The mistaken receipt is removed.');
        $this->assertNotNull($months[0]->refresh()->paid_at, 'Other months stay paid.');
        $this->assertSame(1, Payment::query()->count());

        $this->actingAs($owner)->get(route('enrollments.show', $enrollment))
            ->assertSee('Collect month 2 of 3', false);

        // The month can be paid again the right way.
        $this->actingAs($owner)->put($row($months[1]), [
            'amount' => '5000', 'method' => 'upi', 'paid_on' => '2026-09-20',
        ])->assertSessionHasNoErrors();
        $this->seeShop($owner);
        $this->assertSame('2026-09-20', $months[1]->refresh()->paid_at->timezone(config('app.timezone'))->toDateString());
    }

    public function test_a_variable_month_goes_back_to_no_amount_and_a_matured_scheme_cannot_be_reversed(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('variable', null, 2);
        foreach ($months as $month) {
            $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $month]), [
                'amount' => '4000', 'method' => 'cash', 'paid_on' => '2026-08-10',
            ])->assertSessionHasNoErrors();
        }

        $this->actingAs($owner)->delete(route('enrollments.installments.reverse', [$enrollment, $months[1]]))->assertSessionHasNoErrors();
        $this->seeShop($owner);
        $this->assertSame('0.00', (string) $months[1]->refresh()->amount);
        $this->assertNull($months[1]->paid_at);

        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[1]]), [
            'amount' => '4000', 'method' => 'cash', 'paid_on' => '2026-09-10',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('enrollments.mature', $enrollment))->assertSessionHasNoErrors();

        $this->actingAs($owner)->delete(route('enrollments.installments.reverse', [$enrollment, $months[0]]))->assertSessionHasErrors('amount');
        $this->seeShop($owner);
        $this->assertNotNull($months[0]->refresh()->paid_at);
        $this->assertSame(2, Payment::query()->count());
        $this->actingAs($owner)->get(route('enrollments.show', $enrollment))
            ->assertDontSee('form="reverse-', false);
    }

    public function test_a_member_added_by_mistake_can_be_removed_while_no_month_is_paid(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('fixed', '5000', 3);
        $scheme = $enrollment->scheme;

        $this->actingAs($owner)->get(route('schemes.show', $scheme))
            ->assertOk()
            ->assertSee('action="'.route('enrollments.destroy', $enrollment).'"', false);

        // A paid month keeps the member; it has to be reversed first.
        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-08-10',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get(route('enrollments.show', $enrollment))
            ->assertDontSee('Remove member');
        $this->actingAs($owner)->delete(route('enrollments.destroy', $enrollment))
            ->assertSessionHasErrors(['scheme' => 'This passbook has 1 paid month. Reverse it first, then remove the member.']);
        $this->seeShop($owner);
        $this->assertTrue(SchemeEnrollment::query()->whereKey($enrollment->id)->exists());

        $this->actingAs($owner)->delete(route('enrollments.installments.reverse', [$enrollment, $months[0]]))->assertSessionHasNoErrors();
        $this->actingAs($owner)->get(route('enrollments.show', $enrollment))
            ->assertSee('Remove member');

        $this->actingAs($owner)->delete(route('enrollments.destroy', $enrollment))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('schemes.show', $scheme));

        $this->seeShop($owner);
        $this->assertFalse(SchemeEnrollment::query()->whereKey($enrollment->id)->exists());
        $this->assertSame(0, SchemeInstallment::query()->where('scheme_enrollment_id', $enrollment->id)->count());
        $this->assertSame(0, Payment::query()->count());
        $this->actingAs($owner)->get(route('schemes.show', $scheme))
            ->assertOk()
            ->assertSee('No members yet.');
    }

    public function test_a_matured_member_cannot_be_removed(): void
    {
        [$owner, $enrollment, $months] = $this->passbook('fixed', '5000', 1);
        $this->actingAs($owner)->put(route('enrollments.installments.row', [$enrollment, $months[0]]), [
            'amount' => '5000', 'method' => 'cash', 'paid_on' => '2026-08-10',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('enrollments.mature', $enrollment))->assertSessionHasNoErrors();

        $this->actingAs($owner)->delete(route('enrollments.destroy', $enrollment))->assertSessionHasErrors('scheme');
        $this->seeShop($owner);
        $this->assertTrue(SchemeEnrollment::query()->whereKey($enrollment->id)->exists());
    }

    public function test_the_owner_can_delete_a_scheme_nobody_has_joined(): void
    {
        [$owner, $enrollment] = $this->passbook('fixed', '5000', 3);
        $scheme = $enrollment->scheme;
        $manager = User::factory()->create(['company_id' => $owner->company_id, 'email' => 'manager@jagdamba.test']);
        app(\App\Services\Access\AccessProvisioner::class)->grant($manager, 'manager');

        // A scheme with a member stays; the member has to be removed first.
        $this->actingAs($owner)->get(route('schemes.show', $scheme))->assertDontSee('Delete scheme');
        $this->actingAs($owner)->delete(route('schemes.destroy', $scheme))
            ->assertSessionHasErrors(['scheme' => 'This scheme has 1 member. Remove the member first, or close the scheme to new members instead.']);
        $this->seeShop($owner);
        $this->assertTrue(GoldScheme::query()->whereKey($scheme->id)->exists());

        $this->actingAs($owner)->delete(route('enrollments.destroy', $enrollment))->assertSessionHasNoErrors();

        $this->actingAs($manager)->get(route('schemes.show', $scheme))->assertOk()->assertDontSee('Delete scheme');
        $this->actingAs($manager)->delete(route('schemes.destroy', $scheme))->assertForbidden();

        $this->actingAs($owner)->get(route('schemes.index'))
            ->assertOk()
            ->assertSee('action="'.route('schemes.destroy', $scheme).'"', false);
        $this->actingAs($owner)->get(route('schemes.show', $scheme))->assertSee('Delete scheme');
        $this->actingAs($owner)->delete(route('schemes.destroy', $scheme))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('schemes.index'));

        $this->seeShop($owner);
        $this->assertFalse(GoldScheme::withTrashed()->whereKey($scheme->id)->exists());

        // The code is free again, so the scheme can be made again the right way.
        $this->actingAs($owner)->post(route('schemes.store'), [
            'code' => $scheme->code,
            'name' => 'Row test scheme again',
            'installment_mode' => 'fixed',
            'monthly_amount' => '5000',
            'duration_months' => '11',
            'bonus_type' => 'fixed',
            'bonus_value' => '0',
            'is_active' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /**
     * A fixed or variable scheme with one member who has joined on 1 Aug 2026 (tests run on 6 Oct 2026).
     *
     * @return array{0: User, 1: SchemeEnrollment, 2: array<int, SchemeInstallment>}
     */
    private function passbook(string $mode, ?string $monthly, int $duration): array
    {
        $owner = $this->shopUser();
        $this->seeShop($owner);

        $this->actingAs($owner)->post(route('schemes.store'), [
            'code' => 'ROW'.$duration.strtoupper($mode[0]),
            'name' => 'Row test scheme',
            'installment_mode' => $mode,
            'monthly_amount' => $monthly,
            'duration_months' => (string) $duration,
            'bonus_type' => 'fixed',
            'bonus_value' => '0',
            'is_active' => '1',
        ])->assertRedirect();
        $this->seeShop($owner);
        $scheme = GoldScheme::query()->where('code', 'ROW'.$duration.strtoupper($mode[0]))->firstOrFail();

        $this->actingAs($owner)->post(route('customers.store'), [
            'name' => 'Meera Shah',
            'customer_type' => 'retail',
            'kyc_status' => 'pending',
            'is_active' => '1',
        ])->assertRedirect();
        $this->seeShop($owner);
        $customer = Customer::query()->where('name', 'Meera Shah')->firstOrFail();

        $this->actingAs($owner)->post(route('schemes.enroll', $scheme), [
            'customer_uuid' => $customer->uuid,
            'started_on' => '2026-08-01',
        ])->assertRedirect();
        $this->seeShop($owner);

        $enrollment = SchemeEnrollment::query()->where('gold_scheme_id', $scheme->id)->firstOrFail();
        $months = $enrollment->installments()->orderBy('due_on')->orderBy('id')->get()->all();

        return [$owner, $enrollment, $months];
    }

    private function seeShop(User $user): void
    {
        app(CompanyContext::class)->set($user->company);
    }
}
