@php
    $statusLabel = ['ok' => 'Complete', 'pending' => 'Awaiting verification', 'expired' => 'Expired', 'missing' => 'Missing'];
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Compliance pack — {{ $entity->legal_name ?? $entity->name }}</title>
    <style>
        @page { margin: 18mm 16mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; line-height: 1.45; color: #111; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 18px 0 4px; }
        .muted { color: #666; }
        table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        th { text-align: left; border-bottom: 1.5px solid #111; padding: 4px; }
        td { border-bottom: 1px solid #e3e3e3; padding: 4px; vertical-align: top; }
    </style>
</head>
<body>
    <h1>Compliance pack</h1>
    <div>{{ $entity->legal_name ?? $entity->name }}@if($entity->registration_number) · Reg. No. {{ $entity->registration_number }}@endif</div>
    <div class="muted">Prepared {{ $generatedAt->toDateString() }} by {{ $by }}. Beneficial owners: {{ $report['threshold'] }}% or more, directly or through other companies.</div>

    @foreach ($report['parties'] as $i => $party)
        <h2>{{ sprintf('%02d', $i + 1) }}. {{ $party['person']['legalName'] ?? $party['person']['name'] }}</h2>
        <div>
            @if ($party['officerRoles'])Officer: {{ implode(', ', $party['officerRoles']) }}.@endif
            @if ($party['owner'])Beneficial owner: {{ $party['owner']['percent'] }}%{{ $party['owner']['direct'] ? ', held directly' : ', held in part through other companies' }}.@endif
            Status: {{ $statusLabel[$party['status']] ?? $party['status'] }}.
        </div>
        <table>
            <tr><th>Requirement</th><th>Status</th></tr>
            @foreach ($party['requirements'] as $r)
                <tr><td>{{ $r['label'] }}</td><td>{{ $statusLabel[$r['status']] ?? $r['status'] }}</td></tr>
            @endforeach
        </table>
        @php $current = array_filter($party['documents'], fn ($d) => ! $d['expired']); @endphp
        @if ($current)
            <table>
                <tr><th>Document</th><th>File</th><th>Valid until</th><th>Verified</th></tr>
                @foreach ($current as $d)
                    <tr>
                        <td>{{ $d['typeLabel'] }}@if($d['description'])<br><span class="muted">{{ $d['description'] }}</span>@endif</td>
                        <td>{{ $d['type'] }}-{{ $d['id'] }}</td>
                        <td>{{ $d['expiresOn'] ?? '—' }}</td>
                        <td>{{ $d['verifiedAt'] ? substr($d['verifiedAt'], 0, 10).($d['verifiedBy'] ? ' by '.$d['verifiedBy'] : '') : 'No' }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    @endforeach
</body>
</html>
