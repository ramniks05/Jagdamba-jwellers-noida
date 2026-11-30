@forelse ($sale->lines as $line)
    <div>{{ $line->name }}</div>
    @if (trim(($line->metal_name ?? '').' '.($line->purity_name ?? '')) !== '')
        <div class="small text-secondary">{{ trim(($line->metal_name ?? '').' '.($line->purity_name ?? '')) }}</div>
    @endif
@empty
    <span class="text-secondary">—</span>
@endforelse
