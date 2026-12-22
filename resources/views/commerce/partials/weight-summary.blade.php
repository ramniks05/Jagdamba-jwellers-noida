@if ($weights['rows'] !== [])
    <div class="weight-strip">
        <div class="weight-chip is-total">
            <span class="weight-chip-icon"><i class="bi bi-speedometer2"></i></span>
            <div>
                <div class="weight-chip-label">Net weight</div>
                <div class="weight-chip-value">{{ $weight($weights['net']) }}</div>
                <div class="weight-chip-sub">Gross {{ $weight($weights['gross']) }}</div>
            </div>
        </div>
        @foreach ($weights['rows'] as $row)
            <div class="weight-chip">
                <span class="weight-chip-icon"><i class="bi bi-gem"></i></span>
                <div>
                    <div class="weight-chip-label">{{ $row['label'] }}</div>
                    <div class="weight-chip-value">{{ $weight($row['net']) }}</div>
                    <div class="weight-chip-sub">Gross {{ $weight($row['gross']) }}</div>
                </div>
            </div>
        @endforeach
    </div>
@endif
