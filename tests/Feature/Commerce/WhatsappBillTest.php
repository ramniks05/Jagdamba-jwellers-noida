<?php

namespace Tests\Feature\Commerce;

use App\Models\MetalType;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Support\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsappBillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.provider' => 'meta',
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => '1234567890',
            'services.whatsapp.app_secret' => 'app-secret',
            'services.whatsapp.verify_token' => 'verify-me',
            'services.whatsapp.bill_template' => 'bill_ready',
            'services.whatsapp.bill_template_language' => 'en',
            'services.whatsapp.bill_template_button' => true,
        ]);
    }

    public function test_the_bill_is_sent_through_the_cloud_api_with_the_approved_template(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST1']]])]);
        [$owner, $sale] = $this->sale('9876500000');
        $shop = $owner->company->displayName();

        $this->actingAs($owner)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Send on WhatsApp')
            ->assertSee('Check number on WhatsApp')
            ->assertSee('I checked — this number is on WhatsApp');
        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])
            ->assertRedirect(route('sales.show', $sale))
            ->assertSessionHas('status', 'Invoice sent successfully on the customer\'s WhatsApp number +919876500000.');

        Http::assertSent(function (Request $request) use ($sale, $shop): bool {
            $body = $request->data();
            $button = $body['template']['components'][1]['parameters'][0]['text'];

            return $request->url() === 'https://graph.facebook.com/v26.0/1234567890/messages'
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $body['to'] === '919876500000'
                && $body['template']['name'] === 'bill_ready'
                && $body['template']['components'][0]['parameters'][0]['text'] === 'Meera Shah'
                && $body['template']['components'][0]['parameters'][1]['text'] === $sale->number
                && $body['template']['components'][0]['parameters'][2]['text'] === $shop
                && str_starts_with($button, $sale->uuid.'?signature=');
        });

        app(CompanyContext::class)->set($owner->company);
        $message = WhatsappMessage::query()->sole();
        $this->assertSame('sent', $message->status);
        $this->assertSame('wamid.TEST1', $message->provider_id);
        $this->assertSame($sale->id, $message->sale_id);

        $this->actingAs($owner)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Send on WhatsApp')
            ->assertDontSee('class="card mb-3 no-print wa-log"', false);
    }

    public function test_without_a_button_the_link_goes_in_the_message_body(): void
    {
        config(['services.whatsapp.bill_template_button' => false]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST2']]])]);
        [$owner, $sale] = $this->sale('9876500000');

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])->assertSessionHasNoErrors();

        Http::assertSent(function (Request $request) use ($sale, $owner): bool {
            $components = $request->data()['template']['components'];
            $params = $components[0]['parameters'];

            return count($components) === 1
                && $params[2]['text'] === $owner->company->displayName()
                && str_contains($params[3]['text'], '/bill/'.$sale->uuid.'?signature=');
        });
    }

    public function test_the_bill_is_sent_through_the_crm_api_with_the_invoice_qr_link(): void
    {
        config([
            'services.whatsapp.provider' => 'crm',
            'services.whatsapp.crm_url' => 'https://whatsapp.digitalcreatorss.com/api/vendor/contact/send-template-message',
            'services.whatsapp.crm_token' => 'crm-token',
            'services.whatsapp.bill_template' => 'jagdamba_bill_ready_v2',
            'services.whatsapp.bill_template_button' => true,
        ]);
        Http::fake(['whatsapp.digitalcreatorss.com/*' => Http::response(['result' => 'success', 'message_id' => 'crm.MSG1'])]);
        [$owner, $sale] = $this->sale('9876500000');

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])
            ->assertRedirect(route('sales.show', $sale))
            ->assertSessionHas('status', 'Invoice sent successfully on the customer\'s WhatsApp number +919876500000.');

        Http::assertSent(function (Request $request) use ($sale, $owner): bool {
            $body = $request->data();

            return str_starts_with($request->url(), 'https://whatsapp.digitalcreatorss.com/api/vendor/contact/send-template-message')
                && str_contains($request->url(), 'token=crm-token')
                && $body['phone_number'] === '919876500000'
                && $body['template_name'] === 'jagdamba_bill_ready_v2'
                && $body['template_language'] === 'en'
                && $body['field_1'] === 'Meera Shah'
                && $body['field_2'] === $sale->number
                && $body['field_3'] === $owner->company->displayName()
                && str_starts_with($body['button_0'], $sale->uuid.'?signature=');
        });

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame('crm.MSG1', WhatsappMessage::query()->sole()->provider_id);
    }

    public function test_a_crm_server_error_after_sending_is_shown_as_sent_but_unconfirmed(): void
    {
        config([
            'services.whatsapp.provider' => 'crm',
            'services.whatsapp.crm_url' => 'https://whatsapp.digitalcreatorss.com/api/vendor/contact/send-template-message',
            'services.whatsapp.crm_token' => 'crm-token',
        ]);
        Http::fake(['whatsapp.digitalcreatorss.com/*' => Http::sequence()
            ->push(['message' => 'Server Error'], 500)
            ->push(['result' => 'failed', 'message' => 'Invalid Token'], 200)]);
        [$owner, $sale] = $this->sale('9876500000');

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])
            ->assertRedirect(route('sales.show', $sale))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Invoice sent to the customer\'s WhatsApp number +919876500000. The WhatsApp service did not confirm it, so ask the customer before sending again.');

        app(CompanyContext::class)->set($owner->company);
        $message = WhatsappMessage::query()->sole();
        $this->assertSame('sent', $message->status);
        $this->assertTrue($message->isUnconfirmed());

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])
            ->assertSessionHasErrors(['whatsapp' => 'WhatsApp did not send the bill: Invalid Token']);
    }

    public function test_the_sales_list_and_invoice_show_whether_the_bill_went_on_whatsapp(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST4']]])]);
        [$owner, $sale] = $this->sale('9876500000');

        $this->actingAs($owner)->get(route('sales.index'))->assertOk()->assertSee('wa-status wa-none', false);
        $this->actingAs($owner)->get(route('sales.show', $sale))->assertOk()->assertSee('Bill not sent on WhatsApp yet.');
        $this->actingAs($owner)->get(route('sales.index', ['whatsapp' => 'sent']))->assertOk()->assertDontSee($sale->number);

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1']);

        $this->actingAs($owner)->get(route('sales.index'))->assertOk()->assertSee('wa-status wa-sent', false)->assertDontSee('wa-status wa-none', false);
        $this->actingAs($owner)->get(route('sales.index', ['whatsapp' => 'sent']))->assertOk()->assertSee($sale->number);
        $this->actingAs($owner)->get(route('sales.index', ['whatsapp' => 'not-sent']))->assertOk()->assertDontSee($sale->number);
        $this->actingAs($owner)->get(route('sales.show', $sale))->assertOk()
            ->assertSee('sent on WhatsApp')
            ->assertSee('to +919876500000')
            ->assertSee('by '.$owner->name);
    }

    public function test_send_requires_confirming_the_number_is_on_whatsapp(): void
    {
        Http::fake();
        [$owner, $sale] = $this->sale('9876500000');

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale))
            ->assertSessionHasErrors('whatsapp_checked');

        Http::assertNothingSent();
    }

    public function test_a_rejected_send_is_logged_and_shown_to_staff(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response([
            'error' => ['message' => 'Invalid parameter', 'code' => 131030, 'error_data' => ['details' => 'Recipient phone number not in allowed list']],
        ], 400)]);
        [$owner, $sale] = $this->sale('9876500000');

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])
            ->assertSessionHasErrors(['whatsapp' => 'WhatsApp did not send the bill: (131030) Recipient phone number not in allowed list']);

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame('failed', WhatsappMessage::query()->sole()->status);
    }

    public function test_it_refuses_when_not_set_up_or_the_mobile_is_unusable(): void
    {
        Http::fake();
        [$owner, $sale] = $this->sale('9876500000');
        $sale->customer->forceFill(['mobile' => '12345'])->saveQuietly();

        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])
            ->assertSessionHasErrors(['whatsapp' => 'This customer has no valid mobile number for WhatsApp.']);

        config(['services.whatsapp.token' => null]);
        $this->actingAs($owner)->get(route('sales.show', $sale))->assertOk()->assertSee('https://wa.me/', false);
        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1'])
            ->assertSessionHasErrors(['whatsapp' => 'WhatsApp is not set up yet. Add the WhatsApp details to the .env file.']);

        Http::assertNothingSent();
    }

    public function test_the_webhook_verifies_and_moves_delivery_status_forward(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST3']]])]);
        [$owner, $sale] = $this->sale('9876500000');
        $this->actingAs($owner)->post(route('sales.whatsapp.store', $sale), ['whatsapp_checked' => '1']);

        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=42')
            ->assertOk()
            ->assertSeeText('42');
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=42')->assertForbidden();

        $this->webhook('read', 'app-secret')->assertOk();
        $this->webhook('delivered', 'app-secret')->assertOk();
        $this->webhook('failed', 'wrong-secret')->assertForbidden();

        app(CompanyContext::class)->set($owner->company);
        $this->assertSame('read', WhatsappMessage::query()->sole()->status);
    }

    private function webhook(string $status, string $secret): TestResponse
    {
        $payload = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'statuses' => [['id' => 'wamid.TEST3', 'status' => $status, 'timestamp' => (string) now()->timestamp, 'recipient_id' => '919876500000']],
        ]]]]]], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secret),
        ], $payload);
    }

    /**
     * @return array{0: User, 1: Sale}
     */
    private function sale(string $mobile): array
    {
        $owner = $this->shopUser();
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
            'mobile' => $mobile,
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
            'payments' => [['method' => 'cash', 'amount' => '50000']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        app(CompanyContext::class)->set($owner->company);

        return [$owner, Sale::query()->latest('id')->firstOrFail()];
    }
}
