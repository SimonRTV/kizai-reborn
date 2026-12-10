<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Manifeste du matériel – {{ $title }}</title>
    <style>
        @page { margin: 14mm 12mm 16mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8pt; color: #111827; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        .muted { color: #6b7280; }
        .mono { font-family: 'DejaVu Sans Mono', monospace; }
        .right { text-align: right; }
        .nowrap { white-space: nowrap; }

        .heading td { vertical-align: top; padding: 0; }
        .eyebrow { font-size: 7pt; letter-spacing: 1.2pt; text-transform: uppercase; color: #6b7280; }
        h1 { font-size: 16pt; margin: 2pt 0 3pt; font-weight: bold; }
        .subtitle { font-size: 9.5pt; }
        .meta { font-size: 7.5pt; text-align: right; }

        .summary { margin: 10pt 0 12pt; border-top: 1.2pt solid #111827; border-bottom: 0.5pt solid #d1d5db; }
        .summary td { padding: 6pt 12pt 6pt 0; vertical-align: top; }
        .summary .label { font-size: 6.5pt; letter-spacing: 0.8pt; text-transform: uppercase; color: #6b7280; }
        .summary .figure { font-size: 11pt; font-weight: bold; }

        .items th { font-size: 6.5pt; letter-spacing: 0.6pt; text-transform: uppercase; text-align: left; color: #374151; background: #f3f4f6; padding: 5pt 6pt; border-bottom: 0.8pt solid #9ca3af; }
        .items th.right { text-align: right; }
        .items td { padding: 4.5pt 6pt; border-bottom: 0.4pt solid #e5e7eb; vertical-align: top; word-wrap: break-word; }
        .items tr { page-break-inside: avoid; }
        .items .tag { font-weight: bold; font-size: 7.5pt; }
        .items .sub { font-size: 7pt; color: #6b7280; }
        .items .flag { font-size: 7pt; font-weight: bold; color: #b45309; }

        .empty { padding: 18pt 0; font-size: 9.5pt; }
        .footer { position: fixed; bottom: -11mm; left: 0; right: 0; font-size: 7.5pt; color: #6b7280; }
    </style>
</head>
<body>
    <div class="footer">{{ $station }} · Manifeste du matériel · {{ $title }}</div>

    <table class="heading">
        <tr>
            <td>
                <div class="eyebrow">{{ $station }} · Manifeste du matériel</div>
                <h1>{{ $title }}</h1>
                <div class="subtitle">
                    {{ $days }}@if ($location) · {{ $location }}@endif
                    @if ($client)<span class="muted"> · {{ $client }}</span>@endif
                </div>
            </td>
            <td class="meta muted" style="width: 30%;">
                Généré le {{ $generated_at }}<br>
                par {{ $generated_by }}
            </td>
        </tr>
    </table>

    <table class="summary">
        <tr>
            <td style="width: 16%;">
                <div class="label">Éléments</div>
                <div class="figure">{{ count($rows) }}</div>
            </td>
            <td style="width: 16%;">
                <div class="label">Réservations</div>
                <div class="figure">{{ $reservations_count }}</div>
            </td>
            <td style="width: 16%;">
                <div class="label">Non remis</div>
                <div class="figure">{{ $not_issued_count }}</div>
            </td>
            <td></td>
        </tr>
    </table>

    @if ($rows === [])
        <p class="empty muted">Aucun matériel réservé pour cette production.</p>
    @else
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 10%;">Identifiant</th>
                    <th>Désignation</th>
                    <th style="width: 15%;">Fabricant / modèle</th>
                    <th style="width: 15%;">N° de série</th>
                    <th style="width: 18%;">Kit</th>
                    <th style="width: 12%;">État</th>
                    <th style="width: 10%;">Statut actuel</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td class="mono tag">{{ $row['asset_tag'] }}</td>
                        <td>
                            {{ $row['name'] }}
                            @if ($row['category'])<div class="sub">{{ $row['category'] }}</div>@endif
                        </td>
                        <td>{{ $row['model'] }}</td>
                        <td class="mono">{{ $row['serial_number'] }}</td>
                        <td>{{ $row['kits'] }}</td>
                        <td>{{ $row['condition'] }}</td>
                        <td>
                            {{ $row['status'] }}
                            @if ($row['not_issued'])<div class="flag">Non remis</div>@endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
