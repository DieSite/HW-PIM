<x-admin::layouts>
    <x-slot:title>
        Externe koppelingen
    </x-slot>

    @php
        $number = fn (int|float $value): string => number_format($value, 0, ',', '.');
        $ms = fn (?int $value): string => $value === null ? '–' : ($value >= 1000 ? number_format($value / 1000, 1, ',', '.').' s' : $value.' ms');
        $when = fn (?\Carbon\CarbonInterface $at): string => $at === null ? '–' : $at->format('d-m H:i').' ('.$at->diffForHumans().')';
        $statusLabels = [
            \App\Services\ExternalSystems\ExternalSystemsOverview::OK    => 'Werkt',
            \App\Services\ExternalSystems\ExternalSystemsOverview::WARN  => 'Let op',
            \App\Services\ExternalSystems\ExternalSystemsOverview::ERROR => 'Storing',
            \App\Services\ExternalSystems\ExternalSystemsOverview::IDLE  => 'Geen gegevens',
        ];
        $runLabels = [
            \App\Models\IntegrationRun::RUNNING => 'Bezig',
            \App\Models\IntegrationRun::SUCCESS => 'Gelukt',
            \App\Models\IntegrationRun::FAILED  => 'Mislukt',
        ];
        $counts = collect($systems)->countBy('status');
    @endphp

    @push('styles')
        {{-- Eigen CSS: Tailwind compileert alleen klassen die bij de laatste build in de bron stonden. --}}
        <style>
            .es { --es-line: #e5e7eb; --es-muted: #6b7280; --es-soft: #f9fafb; --es-card: #fff; --es-text: #1f2937; --es-ok: #16a34a; --es-warn: #d97706; --es-error: #dc2626; --es-idle: #9ca3af; --es-bar: #94a3b8; color: var(--es-text); font-size: 14px; }
            .dark .es { --es-line: #374151; --es-muted: #9ca3af; --es-soft: #111827; --es-card: #1f1f2e; --es-text: #e5e7eb; --es-bar: #64748b; }
            .es-intro { color: var(--es-muted); max-width: 95ch; margin: 4px 0 0; }
            .es-tally { display: flex; flex-wrap: wrap; gap: 8px; margin: 14px 0; }
            .es-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(460px, 1fr)); gap: 14px; }
            .es-card { background: var(--es-card); border-radius: 6px; box-shadow: 0 1px 2px rgba(0, 0, 0, .06); padding: 16px; border-left: 4px solid var(--es-idle); display: flex; flex-direction: column; gap: 12px; }
            .es-card.is-ok { border-left-color: var(--es-ok); }
            .es-card.is-warn { border-left-color: var(--es-warn); }
            .es-card.is-error { border-left-color: var(--es-error); }
            .es-head { display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; }
            .es-title { font-size: 16px; font-weight: 700; }
            .es-desc { color: var(--es-muted); font-size: 13px; }
            .es-badge { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; color: #fff; background: var(--es-idle); white-space: nowrap; }
            .es-badge.is-ok { background: var(--es-ok); }
            .es-badge.is-warn { background: var(--es-warn); }
            .es-badge.is-error { background: var(--es-error); }
            .es-reason { font-size: 13px; color: var(--es-muted); }
            .es-card.is-error .es-reason { color: var(--es-error); }
            .es-card.is-warn .es-reason { color: var(--es-warn); }
            .es-kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
            .es-kpi { background: var(--es-soft); border-radius: 6px; padding: 8px 10px; }
            .es-kpi-label { font-size: 11px; color: var(--es-muted); text-transform: uppercase; letter-spacing: .03em; }
            .es-kpi-value { font-size: 18px; font-weight: 700; }
            .es-kpi-sub { font-size: 11px; color: var(--es-muted); }
            .es-kpi-value.is-error { color: var(--es-error); }
            .es-chart { display: flex; align-items: flex-end; gap: 3px; height: 54px; }
            .es-day { flex: 1; display: flex; flex-direction: column; justify-content: flex-end; height: 100%; }
            .es-day span { display: block; min-height: 0; }
            .es-day .ok { background: var(--es-bar); border-radius: 2px 2px 0 0; }
            .es-day .fail { background: var(--es-error); }
            .es-axis { display: flex; justify-content: space-between; font-size: 11px; color: var(--es-muted); margin-top: 2px; }
            .es-section { font-size: 12px; font-weight: 700; color: var(--es-muted); text-transform: uppercase; letter-spacing: .03em; margin-bottom: 4px; }
            .es-list { display: grid; grid-template-columns: max-content 1fr; gap: 3px 14px; font-size: 13px; }
            .es-list dt { color: var(--es-muted); }
            .es-list dd { margin: 0; word-break: break-word; }
            .es-tone-error { color: var(--es-error); font-weight: 600; }
            .es-tone-warn { color: var(--es-warn); font-weight: 600; }
            .es-runs { width: 100%; border-collapse: collapse; font-size: 13px; }
            .es-runs th { text-align: left; font-size: 11px; color: var(--es-muted); font-weight: 600; padding: 3px 6px 3px 0; border-bottom: 1px solid var(--es-line); }
            .es-runs td { padding: 4px 6px 4px 0; border-bottom: 1px solid var(--es-line); vertical-align: top; }
            .es-runs details summary { cursor: pointer; color: var(--es-muted); }
            .es-error-box { background: var(--es-soft); border-radius: 6px; padding: 8px 10px; font-size: 12px; font-family: ui-monospace, monospace; word-break: break-word; }
        </style>
    @endpush

    <div class="es">
        <p class="text-xl text-gray-800 dark:text-slate-50 font-bold">
            Externe koppelingen
        </p>

        <p class="es-intro">
            Hoe de koppelingen met de systemen buiten de PIM het doen: hoeveel verzoeken er uitgingen, hoeveel
            mislukten en hoe snel ze waren, plus de laatste runs van de nachtelijke syncs. Verzoeken worden per uur
            geteld; de grafiek toont de afgelopen {{ \App\Services\ExternalSystems\ExternalSystemsOverview::DAYS }} dagen
            (rood = mislukt).
        </p>

        <div class="es-tally">
            @foreach ($statusLabels as $status => $label)
                @if ($counts->get($status))
                    <span class="es-badge is-{{ $status }}">{{ $counts->get($status) }} × {{ $label }}</span>
                @endif
            @endforeach
        </div>

        <div class="es-grid">
            @foreach ($systems as $system)
                @php
                    $peak = max(1, collect($system['daily'])->max('requests'));
                @endphp

                <section class="es-card is-{{ $system['status'] }}" data-system="{{ $system['key'] }}">
                    <div class="es-head">
                        <div>
                            <div class="es-title">{{ $system['label'] }}</div>
                            <div class="es-desc">{{ $system['description'] }}</div>
                        </div>

                        <span class="es-badge is-{{ $system['status'] }}">{{ $statusLabels[$system['status']] }}</span>
                    </div>

                    <div class="es-reason">{{ $system['status_reason'] }}</div>

                    <div class="es-kpis">
                        <div class="es-kpi">
                            <div class="es-kpi-label">Verzoeken 24 u</div>
                            <div class="es-kpi-value">{{ $number($system['day']['requests']) }}</div>
                            <div class="es-kpi-sub">7 dagen: {{ $number($system['week']['requests']) }}</div>
                        </div>

                        <div class="es-kpi">
                            <div class="es-kpi-label">Mislukt 24 u</div>
                            <div class="es-kpi-value {{ $system['day']['failures'] > 0 ? 'is-error' : '' }}">{{ $number($system['day']['failures']) }}</div>
                            <div class="es-kpi-sub">{{ number_format($system['day']['failure_rate'], 1, ',', '.') }}% · 7 d: {{ $number($system['week']['failures']) }}</div>
                        </div>

                        <div class="es-kpi">
                            <div class="es-kpi-label">Gem. duur</div>
                            <div class="es-kpi-value">{{ $ms($system['day']['avg_ms'] ?? $system['week']['avg_ms']) }}</div>
                            <div class="es-kpi-sub">max 7 d: {{ $ms($system['week']['max_ms']) }}</div>
                        </div>

                        <div class="es-kpi">
                            <div class="es-kpi-label">Laatste contact</div>
                            <div class="es-kpi-value" style="font-size: 14px">{{ $system['last_activity']?->diffForHumans() ?? '–' }}</div>
                            <div class="es-kpi-sub">{{ $system['last_activity']?->format('d-m H:i') }}</div>
                        </div>
                    </div>

                    <div>
                        <div class="es-chart" role="img" aria-label="Verzoeken per dag">
                            @foreach ($system['daily'] as $day)
                                <div class="es-day" title="{{ $day['date']->format('d-m') }}: {{ $number($day['requests']) }} verzoeken, {{ $number($day['failures']) }} mislukt">
                                    <span class="ok" style="height: {{ round(($day['requests'] - $day['failures']) / $peak * 100, 1) }}%"></span>
                                    <span class="fail" style="height: {{ round($day['failures'] / $peak * 100, 1) }}%"></span>
                                </div>
                            @endforeach
                        </div>

                        <div class="es-axis">
                            <span>{{ $system['daily'][0]['date']->format('d-m') }}</span>
                            <span>vandaag</span>
                        </div>
                    </div>

                    @if ($system['facts'])
                        <div>
                            <div class="es-section">In de PIM</div>
                            <dl class="es-list">
                                @foreach ($system['facts'] as $fact)
                                    <dt>{{ $fact['label'] }}</dt>
                                    <dd class="{{ isset($fact['tone']) ? 'es-tone-'.$fact['tone'] : '' }}">{{ $fact['value'] }}</dd>
                                @endforeach
                            </dl>
                        </div>
                    @endif

                    @if ($system['runs']->isNotEmpty())
                        <div>
                            <div class="es-section">Laatste runs</div>
                            <table class="es-runs">
                                <thead>
                                    <tr>
                                        <th>Gestart</th>
                                        <th>Duur</th>
                                        <th>Uitkomst</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($system['runs'] as $run)
                                        <tr>
                                            <td>{{ $run->started_at->format('d-m H:i') }}</td>
                                            <td>{{ $run->durationSeconds() === null ? '–' : gmdate($run->durationSeconds() >= 3600 ? 'G:i:s' : 'i:s', $run->durationSeconds()) }}</td>
                                            <td>
                                                <span class="{{ $run->status === \App\Models\IntegrationRun::FAILED ? 'es-tone-error' : '' }}">{{ $runLabels[$run->status] ?? $run->status }}</span>

                                                @if ($run->error)
                                                    <div class="es-tone-error">{{ \Illuminate\Support\Str::limit($run->error, 200) }}</div>
                                                @endif

                                                @if ($lines = $overview->summaryLines($run->summary))
                                                    <details @if ($loop->first) open @endif>
                                                        <summary>Samenvatting</summary>
                                                        <dl class="es-list">
                                                            @foreach ($lines as $line)
                                                                <dt>{{ $line['label'] }}</dt>
                                                                <dd>{{ $line['value'] }}</dd>
                                                            @endforeach
                                                        </dl>
                                                    </details>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    @if ($system['last_error'])
                        <div>
                            <div class="es-section">Laatste fout · {{ $when($system['last_error']->last_error_at) }}</div>
                            <div class="es-error-box">{{ $system['last_error']->last_error }}</div>
                        </div>
                    @endif
                </section>
            @endforeach
        </div>
    </div>
</x-admin::layouts>
