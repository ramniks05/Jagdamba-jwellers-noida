@if (! empty($kpis))
    <div class="dash-kpis is-compact">
        @foreach ($kpis as $kpi)
            @php($tag = empty($kpi['url']) ? 'div' : 'a')
            <{{ $tag }} class="dash-kpi {{ empty($kpi['tone']) ? '' : 'is-'.$kpi['tone'] }}" @if ($tag === 'a') href="{{ $kpi['url'] }}" @endif>
                <span class="dash-kpi-icon"><i class="bi bi-{{ $kpi['icon'] }}"></i></span>
                <span class="dash-kpi-label">{{ $kpi['label'] }}</span>
                <strong>{{ $kpi['value'] }}</strong>
                @if (! empty($kpi['foot']))
                    <span class="dash-kpi-foot">{{ $kpi['foot'] }}@if ($tag === 'a') <i class="bi bi-arrow-right"></i>@endif</span>
                @endif
            </{{ $tag }}>
        @endforeach
    </div>
@endif
