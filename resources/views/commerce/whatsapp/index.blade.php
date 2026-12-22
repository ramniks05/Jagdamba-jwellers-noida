@extends('layouts.app')

@section('title', 'Sent WhatsApp messages')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="page-title h3 mb-0">Sent WhatsApp messages</h1>
        <a class="btn btn-success" href="{{ route('whatsapp-campaigns.create') }}"><i class="bi bi-whatsapp"></i> New message</a>
    </div>
    <div class="card sales-list">
        <div class="table-responsive">
            <table class="table mb-0 sales-table">
                <thead><tr><th>When</th><th>Template</th><th>By</th><th class="text-end">Customers</th><th class="text-end">Sent</th><th class="text-end">Read</th><th class="text-end">Failed</th><th class="text-end">Waiting</th><th></th></tr></thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
                        <tr>
                            <td>
                                <div>{{ $campaign->created_at->timezone(config('app.timezone'))->format('d M Y') }}</div>
                                <div class="sales-sub">{{ $campaign->created_at->timezone(config('app.timezone'))->format('h:i A') }}</div>
                            </td>
                            <td><a class="sales-number" href="{{ route('whatsapp-campaigns.show', $campaign) }}">{{ $campaign->template }}</a> <span class="sales-sub">{{ $campaign->language }}</span></td>
                            <td>{{ $campaign->user?->name ?: '—' }}</td>
                            <td class="text-end fw-semibold">{{ $campaign->total }}</td>
                            <td class="text-end">{{ $campaign->sent_count }}</td>
                            <td class="text-end">{{ $campaign->read_count }}</td>
                            <td class="text-end">@if ($campaign->failed_count > 0)<span class="sales-balance">{{ $campaign->failed_count }}</span>@else 0 @endif</td>
                            <td class="text-end">{{ $campaign->waiting_count }}</td>
                            <td class="text-end"><a class="sales-open" href="{{ route('whatsapp-campaigns.show', $campaign) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="sales-empty">No WhatsApp messages sent to customers yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $campaigns->links() }}</div>
@endsection
