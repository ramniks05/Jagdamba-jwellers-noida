@extends('layouts.app')

@section('title', 'WhatsApp message')

@section('content')
    @php($tz = config('app.timezone'))
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h1 class="page-title h3 mb-0">{{ $campaign->template }}</h1>
            <div class="text-secondary small">{{ $campaign->language }} · {{ $campaign->created_at->timezone($tz)->format('d M Y, h:i A') }}@if ($campaign->user) · {{ $campaign->user->name }}@endif</div>
        </div>
        <div class="d-flex gap-2">
            <a class="btn btn-outline-secondary" href="{{ route('whatsapp-campaigns.index') }}"><i class="bi bi-clock-history"></i> Sent messages</a>
            <a class="btn btn-success" href="{{ route('whatsapp-campaigns.create') }}"><i class="bi bi-whatsapp"></i> New message</a>
        </div>
    </div>

    <div class="card wa-progress" id="wa-progress" data-url="{{ route('whatsapp-campaigns.send', $campaign) }}" data-start="{{ request()->boolean('start') && ! $counts['done'] ? '1' : '0' }}">
        <div class="card-body">
            <div class="wa-progress-row">
                <div class="wa-progress-numbers">
                    <span><strong data-count="total">{{ $counts['total'] }}</strong> customers</span>
                    <span class="text-success"><strong data-count="sent">{{ $counts['sent'] }}</strong> sent</span>
                    <span class="text-danger"><strong data-count="failed">{{ $counts['failed'] }}</strong> failed</span>
                    <span class="text-secondary"><strong data-count="waiting">{{ $counts['waiting'] }}</strong> waiting</span>
                </div>
                <div class="d-flex gap-2">
                    <button class="btn btn-success btn-sm" type="button" id="wa-go" @if ($counts['done']) hidden @endif><i class="bi bi-play-fill"></i> Send now</button>
                    <button class="btn btn-outline-secondary btn-sm" type="button" id="wa-pause" hidden><i class="bi bi-pause-fill"></i> Pause</button>
                </div>
            </div>
            @php($percent = $counts['total'] > 0 ? (int) round(($counts['total'] - $counts['waiting']) / $counts['total'] * 100) : 0)
            <div class="sales-collect mt-2"><span id="wa-bar" style="width: {{ $percent }}%"></span></div>
            <div class="small mt-2" id="wa-note">
                @if ($counts['done'])
                    All messages are done. Every message is also recorded in the WhatsApp portal.
                @endif
            </div>
        </div>
    </div>

    <div class="card sales-list mt-3">
        <div class="table-responsive">
            <table class="table mb-0 sales-table">
                <thead><tr><th>Customer</th><th>WhatsApp</th><th>Status</th><th>When</th><th>Note</th></tr></thead>
                <tbody>
                    @foreach ($messages as $message)
                        <tr>
                            <td>
                                @if ($message->customer)
                                    <a href="{{ route('customers.show', $message->customer) }}">{{ $message->customer->name }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td>+{{ $message->recipient }}</td>
                            <td>
                                @php($tone = match ($message->status) { 'sent', 'delivered', 'read' => 'is-paid', 'failed' => 'is-due', default => 'is-cancelled' })
                                <span class="bill-pill {{ $tone }}">{{ $message->statusLabel() }}</span>
                            </td>
                            <td class="text-nowrap">{{ $message->status_at?->timezone($tz)->format('d M, h:i A') ?: '—' }}</td>
                            <td class="small text-secondary">{{ $message->isUnconfirmed() ? 'Not confirmed by WhatsApp' : $message->error }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $messages->links() }}</div>

    <script>
        (() => {
            const box = document.getElementById('wa-progress');
            const go = document.getElementById('wa-go');
            const pause = document.getElementById('wa-pause');
            const note = document.getElementById('wa-note');
            const token = document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';
            let running = false;

            const show = (counts) => {
                Object.entries(counts).forEach(([key, value]) => {
                    const el = box.querySelector('[data-count="' + key + '"]');
                    if (el) el.textContent = value;
                });
                const percent = counts.total ? Math.round((counts.total - counts.waiting) / counts.total * 100) : 0;
                document.getElementById('wa-bar').style.width = percent + '%';
            };
            const stop = (text) => {
                running = false;
                go.hidden = false;
                pause.hidden = true;
                note.textContent = text;
            };
            const step = async () => {
                if (!running) return;
                try {
                    const response = await fetch(box.dataset.url, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' },
                    });
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    const counts = await response.json();
                    show(counts);
                    if (counts.done) {
                        running = false;
                        note.textContent = 'All messages are done. Refreshing the list…';
                        setTimeout(() => window.location.replace(window.location.pathname), 1200);
                        return;
                    }
                    setTimeout(step, 400);
                } catch (error) {
                    stop('Sending stopped (' + error.message + '). Press "Send now" to carry on.');
                }
            };
            const start = () => {
                running = true;
                go.hidden = true;
                pause.hidden = false;
                note.textContent = 'Sending… keep this page open until it finishes.';
                step();
            };

            go.addEventListener('click', start);
            pause.addEventListener('click', () => stop('Paused. Press "Send now" to carry on.'));
            if (box.dataset.start === '1') start();
        })();
    </script>
@endsection
