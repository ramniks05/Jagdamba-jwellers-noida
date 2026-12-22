<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\User;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappMessage;
use App\Services\Commerce\CustomerService;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappCampaignTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.provider' => 'crm',
            'services.whatsapp.crm_url' => 'https://crm.test/api/vendor/contact/send-template-message',
            'services.whatsapp.crm_token' => 'crm-token',
        ]);
    }

    public function test_filters_pick_the_right_customers_and_leave_out_unusable_numbers(): void
    {
        $owner = $this->shopUser();
        $this->customer($owner, 'Asha Premium', '9876500001', ['is_premium' => true]);
        $this->customer($owner, 'Birthday Bina', '9876500002', ['dob' => '1990-10-15']);
        $this->customer($owner, 'No Mobile', '', []);

        $this->actingAs($owner)->get(route('whatsapp-campaigns.create'))
            ->assertOk()
            ->assertSee('Asha Premium')
            ->assertSee('Birthday Bina')
            ->assertDontSee('No Mobile')
            ->assertDontSee('Walk-in');

        $this->actingAs($owner)->get(route('whatsapp-campaigns.create', ['premium' => 'yes']))
            ->assertOk()
            ->assertSee('Asha Premium')
            ->assertDontSee('Birthday Bina');

        $this->actingAs($owner)->get(route('whatsapp-campaigns.create', ['birthday' => 'this']))
            ->assertOk()
            ->assertSee('Birthday Bina')
            ->assertDontSee('Asha Premium');
    }

    public function test_a_campaign_sends_the_template_to_every_ticked_customer_once(): void
    {
        Http::fake(['crm.test/*' => Http::response(['result' => 'success'])]);
        $owner = $this->shopUser();
        $asha = $this->customer($owner, 'Asha Mehta', '9876500001');
        $same = $this->customer($owner, 'Asha Again', '09876500001');
        $ravi = $this->customer($owner, 'Ravi Kumar', '9876500003');

        $response = $this->actingAs($owner)->post(route('whatsapp-campaigns.store'), [
            'template' => 'diwali_offer',
            'language' => 'en',
            'fields' => ['{name}', '{shop}', ''],
            'button' => '',
            'customers' => [$asha->uuid, $same->uuid, $ravi->uuid],
            'premium' => 'no',
        ]);

        app(CompanyContext::class)->set($owner->company);
        $campaign = WhatsappCampaign::query()->sole();
        $response->assertRedirect(route('whatsapp-campaigns.show', [$campaign, 'start' => 1]));
        $this->assertSame(2, $campaign->total);
        $this->assertSame(['{name}', '{shop}'], $campaign->fields);
        $this->assertSame(['premium' => 'no'], $campaign->filters);
        Http::assertNothingSent();

        $this->actingAs($owner)->postJson(route('whatsapp-campaigns.send', $campaign))
            ->assertOk()
            ->assertJson(['total' => 2, 'sent' => 2, 'failed' => 0, 'waiting' => 0, 'done' => true]);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['phone_number'] === '919876500003'
            && $request['template_name'] === 'diwali_offer'
            && $request['template_language'] === 'en'
            && $request['field_1'] === 'Ravi Kumar'
            && $request['contact'] === ['first_name' => 'Ravi Kumar']
            && $request['field_2'] === $owner->company->displayName()
            && ! isset($request['field_3'])
            && ! isset($request['button_0'])
            && str_contains($request->url(), 'token=crm-token'));

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame(2, WhatsappMessage::query()->where('whatsapp_campaign_id', $campaign->id)->where('status', 'sent')->count());

        $this->actingAs($owner)->postJson(route('whatsapp-campaigns.send', $campaign))->assertJson(['done' => true]);
        Http::assertSentCount(2);

        $this->actingAs($owner)->get(route('whatsapp-campaigns.show', $campaign))->assertOk()->assertSee('Ravi Kumar');
        $this->actingAs($owner)->get(route('whatsapp-campaigns.index'))->assertOk()->assertSee('diwali_offer');
    }

    public function test_a_failed_send_is_recorded_with_the_reason(): void
    {
        Http::fake(['crm.test/*' => Http::response(['result' => 'failed', 'message' => 'Template not found'], 200)]);
        $owner = $this->shopUser();
        $asha = $this->customer($owner, 'Asha Mehta', '9876500001');

        $this->actingAs($owner)->post(route('whatsapp-campaigns.store'), [
            'template' => 'missing_one',
            'language' => 'en',
            'customers' => [$asha->uuid],
        ]);
        app(CompanyContext::class)->set($owner->company);
        $campaign = WhatsappCampaign::query()->sole();

        $this->actingAs($owner)->postJson(route('whatsapp-campaigns.send', $campaign))
            ->assertJson(['sent' => 0, 'failed' => 1, 'done' => true]);

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame('Template not found', WhatsappMessage::query()->sole()->error);
    }

    public function test_a_test_message_goes_only_to_the_test_number(): void
    {
        Http::fake(['crm.test/*' => Http::response(['result' => 'success'])]);
        $owner = $this->shopUser();
        $asha = $this->customer($owner, 'Asha Mehta', '9876500001');

        $this->actingAs($owner)->from(route('whatsapp-campaigns.create'))->post(route('whatsapp-campaigns.test'), [
            'template' => 'diwali_offer',
            'language' => 'hi',
            'fields' => ['{name}'],
            'test_number' => '98765 11111',
            'customers' => [$asha->uuid],
        ])->assertRedirect(route('whatsapp-campaigns.create'))->assertSessionHas('status');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['phone_number'] === '919876511111' && $request['field_1'] === 'Test Customer' && $request['template_language'] === 'hi');
        app(CompanyContext::class)->set($owner->company);
        $this->assertSame(0, WhatsappCampaign::query()->count());
    }

    public function test_bad_template_details_and_blank_variables_are_refused(): void
    {
        $owner = $this->shopUser();
        $asha = $this->customer($owner, 'Asha Mehta', '9876500001');

        $this->actingAs($owner)->post(route('whatsapp-campaigns.store'), [
            'template' => 'Diwali Offer',
            'language' => 'english',
            'customers' => [$asha->uuid],
        ])->assertSessionHasErrors(['template', 'language']);

        $this->actingAs($owner)->post(route('whatsapp-campaigns.store'), [
            'template' => 'diwali_offer',
            'language' => 'en',
            'fields' => ['', '{shop}'],
            'customers' => [$asha->uuid],
        ])->assertSessionHasErrors('fields');

        $this->actingAs($owner)->post(route('whatsapp-campaigns.store'), [
            'template' => 'diwali_offer',
            'language' => 'en',
        ])->assertSessionHasErrors('customers');
    }

    public function test_staff_without_the_permission_cannot_send(): void
    {
        $cashier = $this->shopUser([], [], 'cashier');

        $this->actingAs($cashier)->get(route('whatsapp-campaigns.create'))->assertForbidden();
        $this->actingAs($cashier)->post(route('whatsapp-campaigns.store'), ['template' => 'x', 'language' => 'en'])->assertForbidden();
        $this->actingAs($cashier)->get(route('customers.index'))->assertOk()->assertDontSee('WhatsApp message');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function customer(User $owner, string $name, string $mobile, array $extra = []): Customer
    {
        app(CompanyContext::class)->set($owner->company);

        return app(CustomerService::class)->create($owner->company, array_merge(['name' => $name, 'mobile' => $mobile], $extra));
    }
}
