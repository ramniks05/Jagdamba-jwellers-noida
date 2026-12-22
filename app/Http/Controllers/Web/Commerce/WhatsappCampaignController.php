<?php

namespace App\Http\Controllers\Web\Commerce;

use App\Enums\CustomerType;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Society;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappMessage;
use App\Services\Commerce\CustomerAudience;
use App\Services\Commerce\WhatsappService;
use App\Support\CompanyContext;
use App\Support\CustomerShare;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WhatsappCampaignController extends Controller
{
    private const BATCH = 5;

    public function index(): View
    {
        $this->authorize('customers.message');

        return view('commerce.whatsapp.index', [
            'campaigns' => WhatsappCampaign::query()
                ->with('user:id,name')
                ->withCount([
                    'messages as sent_count' => fn ($query) => $query->whereIn('status', ['sent', 'delivered', 'read']),
                    'messages as read_count' => fn ($query) => $query->where('status', 'read'),
                    'messages as failed_count' => fn ($query) => $query->where('status', 'failed'),
                    'messages as waiting_count' => fn ($query) => $query->where('status', 'queued'),
                ])
                ->latest('id')
                ->paginate(20),
        ]);
    }

    public function create(Request $request, CustomerAudience $audience, WhatsappService $whatsapp): View
    {
        $this->authorize('customers.message');
        $filters = $audience->filters($request);
        $customers = $audience->query($filters)->limit(3000)->get(['id', 'uuid', 'code', 'name', 'mobile', 'society_id', 'is_premium', 'city']);

        return view('commerce.whatsapp.create', [
            'filters' => $filters,
            'customers' => $customers->filter(fn (Customer $customer) => CustomerShare::number($customer->mobile) !== null)->values(),
            'skipped' => $customers->filter(fn (Customer $customer) => CustomerShare::number($customer->mobile) === null)->count(),
            'societies' => Society::query()->orderBy('sort_order')->orderBy('name')->get(['uuid', 'name']),
            'types' => CustomerType::cases(),
            'templates' => WhatsappCampaign::query()->latest('id')->limit(50)->get(['template', 'language'])->unique('template')->values(),
            'configured' => $whatsapp->configured(),
            'months' => collect(range(1, 12))->mapWithKeys(fn (int $month) => [$month => now()->setDate(2000, $month, 1)->format('F')]),
        ]);
    }

    public function test(Request $request, WhatsappService $whatsapp, CompanyContext $context): RedirectResponse
    {
        $this->authorize('customers.message');
        $data = $this->validated($request, [
            'test_number' => ['required', 'string', 'max:20'],
        ]);
        $number = CustomerShare::number($data['test_number']);

        if ($number === null) {
            return back()->withInput()->withErrors(['test_number' => 'Enter a valid 10 digit mobile number for the test.']);
        }

        $message = WhatsappMessage::query()->create([
            'recipient' => $number,
            'template' => $data['template'],
            'status' => 'queued',
            'user_id' => $request->user()?->id,
        ]);
        $campaign = new WhatsappCampaign([
            'template' => $data['template'],
            'language' => $data['language'],
            'fields' => $data['fields'],
            'button' => $data['button'],
        ]);
        $whatsapp->sendCampaignMessage($message, $campaign, new Customer(['name' => 'Test Customer', 'mobile' => $number]), $context->company());

        if ($message->status === 'failed') {
            return back()->withInput()->withErrors(['test_number' => 'Test message did not go: '.$message->error]);
        }

        return back()->withInput()->with('status', 'Test message sent to +'.$number.'. Check it on that phone before sending to everyone.');
    }

    public function store(Request $request, CustomerAudience $audience): RedirectResponse
    {
        $this->authorize('customers.message');
        $data = $this->validated($request, [
            'customers' => ['required', 'array', 'min:1', 'max:3000'],
            'customers.*' => ['string', 'uuid'],
        ], [
            'customers.required' => 'Tick at least one customer to send the message to.',
        ]);

        $picked = $audience->query([])->whereIn('uuid', $data['customers'])->get(['id', 'name', 'mobile']);
        $recipients = $picked
            ->map(fn (Customer $customer) => ['customer' => $customer, 'number' => CustomerShare::number($customer->mobile)])
            ->filter(fn (array $row) => $row['number'] !== null)
            ->unique('number')
            ->values();

        if ($recipients->isEmpty()) {
            return back()->withInput()->withErrors(['customers' => 'None of the ticked customers has a valid mobile number.']);
        }

        $campaign = WhatsappCampaign::query()->create([
            'template' => $data['template'],
            'language' => $data['language'],
            'fields' => $data['fields'],
            'button' => $data['button'],
            'filters' => $audience->filters($request),
            'total' => $recipients->count(),
            'user_id' => $request->user()?->id,
        ]);

        foreach ($recipients as $row) {
            $campaign->messages()->create([
                'customer_id' => $row['customer']->id,
                'recipient' => $row['number'],
                'template' => $campaign->template,
                'status' => 'queued',
                'user_id' => $request->user()?->id,
            ]);
        }

        return redirect()->route('whatsapp-campaigns.show', [$campaign, 'start' => 1]);
    }

    public function show(WhatsappCampaign $campaign): View
    {
        $this->authorize('customers.message');

        return view('commerce.whatsapp.show', [
            'campaign' => $campaign->load('user:id,name'),
            'counts' => $this->counts($campaign),
            'messages' => $campaign->messages()->with('customer:id,uuid,name,code')->orderBy('id')->paginate(50),
        ]);
    }

    public function send(WhatsappCampaign $campaign, WhatsappService $whatsapp, CompanyContext $context): JsonResponse
    {
        $this->authorize('customers.message');
        $company = $context->company();
        $ids = $campaign->messages()->where('status', 'queued')->orderBy('id')->limit(self::BATCH)->pluck('id');

        foreach ($ids as $id) {
            // Claim the row first so a second open tab cannot send the same message twice.
            if (WhatsappMessage::query()->whereKey($id)->where('status', 'queued')->update(['status' => 'sending']) !== 1) {
                continue;
            }

            $message = WhatsappMessage::query()->with('customer')->findOrFail($id);
            $whatsapp->sendCampaignMessage($message, $campaign, $message->customer, $company);
        }

        return response()->json($this->counts($campaign));
    }

    /**
     * @return array{total: int, sent: int, failed: int, waiting: int, done: bool}
     */
    private function counts(WhatsappCampaign $campaign): array
    {
        $byStatus = $campaign->messages()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $waiting = (int) ($byStatus['queued'] ?? 0) + (int) ($byStatus['sending'] ?? 0);

        return [
            'total' => (int) $byStatus->sum(),
            'sent' => (int) ($byStatus['sent'] ?? 0) + (int) ($byStatus['delivered'] ?? 0) + (int) ($byStatus['read'] ?? 0),
            'failed' => (int) ($byStatus['failed'] ?? 0),
            'waiting' => $waiting,
            'done' => (int) ($byStatus['queued'] ?? 0) === 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array{template: string, language: string, fields: list<string>, button: ?string}&array<string, mixed>
     */
    private function validated(Request $request, array $rules = [], array $messages = []): array
    {
        $data = $request->validate([
            'template' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
            'language' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/'],
            'fields' => ['nullable', 'array', 'max:10'],
            'fields.*' => ['nullable', 'string', 'max:500'],
            'button' => ['nullable', 'string', 'max:500'],
            ...$rules,
        ], [
            'template.regex' => 'Template name uses small letters, numbers and _ only, exactly as in the WhatsApp portal.',
            'language.regex' => 'Language looks like en, hi or en_US.',
            ...$messages,
        ]);

        $fields = array_values(array_map(fn ($value) => trim((string) $value), $data['fields'] ?? []));

        while ($fields !== [] && end($fields) === '') {
            array_pop($fields);
        }

        if (in_array('', $fields, true)) {
            throw ValidationException::withMessages(['fields' => 'Fill every variable in order, or remove the empty one. WhatsApp does not accept a blank variable.']);
        }

        $data['fields'] = $fields;
        $data['button'] = filled($data['button'] ?? null) ? trim((string) $data['button']) : null;

        return $data;
    }
}
