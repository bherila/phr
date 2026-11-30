@php
    /** @var array<string, mixed> $summary */
    $stay = $summary['stay'];
    $patient = $summary['patient'];
    $status = static fn (?string $review): string => match ($review) {
        'pending_review' => 'Pending review',
        'rejected' => 'Rejected',
        default => '',
    };
    $join = static fn (array $parts, string $glue = ' · '): string => implode($glue, array_values(array_filter(
        array_map(static fn (mixed $part): string => is_scalar($part) ? trim((string) $part) : '', $parts),
        static fn (string $part): bool => $part !== '',
    )));
    $period = static function (?string $from, ?string $to) use ($join): string {
        if ($from === null && $to === null) {
            return '';
        }

        return $to === null || $to === $from ? (string) $from : $join([$from, $to], ' to ');
    };
    $more = static fn (array $section): int => max(0, (int) $section['total'] - count($section['items']));
    $actionLabel = static fn (string $action): string => ucfirst($action);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $summary['title'] }}</title>
    <style>
        @page {
            margin: 14mm;
        }

        body {
            color: #111827;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9px;
            line-height: 1.35;
            margin: 0;
        }

        h1 {
            font-size: 18px;
            line-height: 1.2;
            margin: 0 0 4px;
        }

        h2 {
            border-bottom: 1px solid #d1d5db;
            font-size: 12px;
            line-height: 1.25;
            margin: 0 0 5px;
            padding-bottom: 2px;
        }

        .patient {
            font-size: 11px;
            margin-bottom: 2px;
        }

        .generated {
            color: #646464;
            font-size: 9px;
            margin-bottom: 10px;
        }

        .section {
            margin-top: 11px;
        }

        .line {
            margin: 0 0 3px;
        }

        .muted {
            color: #646464;
        }

        .pending {
            border: 1px solid #b45309;
            color: #92400e;
            font-size: 8px;
            font-weight: bold;
            padding: 0 2px;
        }

        .notice {
            border: 1px solid #b45309;
            color: #92400e;
            margin: 6px 0 0;
            padding: 4px 6px;
        }

        table.facts {
            border-collapse: collapse;
            width: 100%;
        }

        table.facts td {
            padding: 1px 6px 1px 0;
            vertical-align: top;
        }

        table.facts td.label {
            color: #646464;
            width: 28%;
        }

        a {
            color: #1d4ed8;
            text-decoration: none;
        }
    </style>
</head>
<body>
    <h1>{{ $summary['title'] }}</h1>
    <div class="patient"><strong>{{ $patient['name'] }}</strong> · Date of birth {{ $patient['birth_date'] ?? 'not recorded' }}</div>
    <div class="generated">Generated {{ $summary['generated_at'] }}</div>
    @if ($summary['pending_review_count'] > 0)
        <div class="notice">
            {{ $summary['pending_review_count'] === 1 ? '1 record in this summary has' : $summary['pending_review_count'].' records in this summary have' }}
            not been reviewed yet. Each is marked <span class="pending">Pending review</span>.
        </div>
    @endif

    <section class="section">
        <h2>
            {{ $stay['visit_type'] ?? 'Stay' }}
            @if ($status($stay['review_status']) !== '')
                <span class="pending">{{ $status($stay['review_status']) }}</span>
            @endif
        </h2>
        <table class="facts">
            @foreach ([
                'Dates' => $period($stay['started_at'] ?? $stay['visit_date'], $stay['ended_at']),
                'Facility' => $join([$stay['facility_name'], $stay['location']], ', '),
                'Encounter class' => $stay['encounter_class_label'],
                'Encounter status' => $stay['encounter_state_label'],
                'Provider' => $stay['provider_name'],
                'Admitted from' => $stay['admitted_from'],
                'Discharged to' => $stay['discharged_to'],
                'Reason for visit' => $stay['chief_complaint'],
                'Assessment' => $stay['assessment'],
                'Plan' => $stay['plan'],
            ] as $label => $value)
                @if ($value !== null && $value !== '')
                    <tr><td class="label">{{ $label }}</td><td>{{ $value }}</td></tr>
                @endif
            @endforeach
            @if ($stay['diagnoses'] !== [])
                <tr>
                    <td class="label">Diagnoses</td>
                    <td>
                        @foreach ($stay['diagnoses'] as $diagnosis)
                            <div>{{ $join([$diagnosis['name'], $diagnosis['code'] ? '('.$diagnosis['code'].')' : null, $diagnosis['primary'] ? 'primary' : null], ' ') }}</div>
                        @endforeach
                    </td>
                </tr>
            @endif
        </table>
    </section>

    <section class="section">
        <h2>Care team</h2>
        @forelse ($summary['care_team']['items'] as $member)
            <div class="line">{{ $join([$member['name'], $member['role'], $member['specialty'], $member['is_primary'] ? 'primary' : null]) }}</div>
        @empty
            <div class="line muted">No care team recorded.</div>
        @endforelse
    </section>

    <section class="section">
        <h2>Encounters in this episode of care</h2>
        @forelse ($summary['encounters']['items'] as $encounter)
            <div class="line">
                {{ $join([$period($encounter['started_at'], $encounter['ended_at']), $encounter['visit_type'] ?? 'Encounter', $encounter['encounter_class_label'], $encounter['facility_name']]) }}
                @if ($encounter['is_this_visit'])
                    <span class="muted">(this {{ $summary['title'] === 'Hospital stay summary' ? 'stay' : 'visit' }})</span>
                @endif
                @if ($status($encounter['review_status']) !== '')
                    <span class="pending">{{ $status($encounter['review_status']) }}</span>
                @endif
            </div>
        @empty
            <div class="line muted">No other encounters are grouped with this one.</div>
        @endforelse
        @if ($summary['episodes']['items'] !== [])
            <div class="line muted">Episodes of care: {{ $join(array_map(static fn (array $episode): string => $episode['title'].($status($episode['review_status']) !== '' ? ' ('.$status($episode['review_status']).')' : ''), $summary['episodes']['items']), '; ') }}</div>
        @endif
    </section>

    <section class="section">
        <h2>Medication changes</h2>
        @forelse ($summary['medication_changes']['items'] as $change)
            <div class="line">
                <strong>{{ $change['medication']['name'] ?? 'Medication' }}</strong>
                @if ($change['kind'] === 'new')
                    <span class="muted">(new)</span>
                @endif
                @if ($change['medication'] !== null && $change['medication']['regimen'] !== null)
                    <span class="muted">{{ $change['medication']['regimen'] }}</span>
                @endif
                @if ($change['medication'] !== null && $status($change['medication']['review_status']) !== '')
                    <span class="pending">{{ $status($change['medication']['review_status']) }}</span>
                @endif
                @foreach ($change['steps'] as $step)
                    <div>
                        {{ ucfirst($step['phase']) }}: {{ $actionLabel($step['action']) }}@if ($step['order_medication'] !== null) — {{ $join([$step['order_medication']['name'], $step['order_medication']['regimen']]) }}@endif
                        @if ($step['order_medication'] !== null && $status($step['order_medication']['review_status']) !== '')
                            <span class="pending">{{ $status($step['order_medication']['review_status']) }}</span>
                        @endif
                        @if ($step['note'] !== null)
                            <span class="muted">({{ $step['note'] }})</span>
                        @endif
                        @if ($status($step['review_status']) !== '')
                            <span class="pending">{{ $status($step['review_status']) }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @empty
            <div class="line muted">No medication changes recorded.</div>
        @endforelse
    </section>

    @foreach ([
        'lab_results' => ['Labs', 'No labs attached or dated during this stay.'],
        'vitals' => ['Vitals', 'No vitals attached or dated during this stay.'],
        'procedures' => ['Procedures', 'No procedures attached or dated during this stay.'],
    ] as $key => [$heading, $empty])
        <section class="section">
            <h2>{{ $heading }}</h2>
            @forelse ($summary[$key]['items'] as $record)
                <div class="line">
                    {{ $join([
                        $record['date'],
                        $join([$record['name'], isset($record['panel']) && $record['panel'] !== null ? '('.$record['panel'].')' : null], ' '),
                        $join([$record['value'] ?? null, $record['unit'] ?? null], ' '),
                        $record['abnormal_flag'] ?? null,
                        isset($record['reference_range']) && $record['reference_range'] !== null ? 'ref '.$record['reference_range'] : null,
                        $record['status'] ?? null,
                        $record['performer_name'] ?? null,
                    ]) }}
                    @unless ($record['attached'])
                        <span class="muted">(dated during the stay, not attached)</span>
                    @endunless
                    @if ($status($record['review_status']) !== '')
                        <span class="pending">{{ $status($record['review_status']) }}</span>
                    @endif
                </div>
            @empty
                <div class="line muted">{{ $empty }}</div>
            @endforelse
            @if ($more($summary[$key]) > 0)
                <div class="line muted">{{ $more($summary[$key]) }} more not shown.</div>
            @endif
        </section>
    @endforeach

    @foreach (['clinical_notes' => ['Clinical notes', 'No clinical notes attached.'], 'documents' => ['Documents', 'No documents attached.']] as $key => [$heading, $empty])
        @if (array_key_exists($key, $summary))
            <section class="section">
                <h2>{{ $heading }}</h2>
                @forelse ($summary[$key]['items'] as $document)
                    <div class="line">
                        <a href="{{ $recordUrl('documents', $document['id']) }}">{{ $document['title'] }}</a>
                        <span class="muted">{{ $join([$document['document_type_label'], $document['date'], $document['author_name']]) }}</span>
                        @if ($status($document['review_status']) !== '')
                            <span class="pending">{{ $status($document['review_status']) }}</span>
                        @endif
                    </div>
                @empty
                    <div class="line muted">{{ $empty }}</div>
                @endforelse
                @if ($more($summary[$key]) > 0)
                    <div class="line muted">{{ $more($summary[$key]) }} more not shown.</div>
                @endif
            </section>
        @endif
    @endforeach
</body>
</html>
