{{-- Issued attestations keep using the version they were made with: copy this file to v2 instead of changing it. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 22mm 18mm 24mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; line-height: 1.45; color: #1f2937; }
        .association { font-size: 9pt; color: #4b5563; }
        .association strong { font-size: 12pt; color: #111827; }
        h1 { margin: 14mm 0 1mm; font-size: 20pt; color: #111827; }
        .number { margin: 0 0 9mm; font-size: 11pt; color: #4b5563; }
        .company { margin-bottom: 7mm; }
        .company strong { font-size: 12pt; }
        table { width: 100%; table-layout: fixed; border-collapse: collapse; margin: 6mm 0; font-size: 9pt; }
        th { text-align: left; color: #4b5563; font-weight: normal; border-bottom: 1px solid #6b7280; padding: 2mm 2mm 2mm 0; }
        td { vertical-align: top; word-wrap: break-word; border-bottom: 1px solid #e5e7eb; padding: 2.5mm 2mm 2.5mm 0; }
        tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        .signature { margin-top: 12mm; page-break-inside: avoid; }
        .footer { position: fixed; bottom: -14mm; left: 0; right: 0; font-size: 8pt; color: #6b7280; }
        .footer .page:after { content: counter(page); }
        .preview { position: fixed; top: 95mm; left: 0; right: 0; text-align: center; font-size: 72pt; color: #ef4444; opacity: 0.25; transform: rotate(-30deg); }
    </style>
</head>
<body>
    <div class="footer">{{ $isPreview ? 'Aperçu sans valeur' : 'Attestation '.$attestation->number }} · page <span class="page"></span></div>
    @if ($isPreview)
        <div class="preview">APERÇU</div>
    @endif

    <div class="association">
        <strong>{{ $association['name'] }}</strong><br>
        {!! nl2br(e($association['address'])) !!}
    </div>

    <h1>Attestation</h1>
    <p class="number">
        @unless ($isPreview) N° {{ $attestation->number }} · @endunless
        valable du {{ $attestation->valid_from->format('d/m/Y') }} au {{ $attestation->valid_until->format('d/m/Y') }}
    </p>

    <div class="company">
        Délivrée à<br>
        <strong>{{ $company['legal_name'] }}</strong><br>
        {!! implode('<br>', array_map(e(...), $company['address'])) !!}
    </div>

    <p>{!! nl2br(e($association['wording'])) !!}</p>

    <table>
        <thead>
            <tr><th style="width: 29%">Produit</th><th style="width: 17%">Marque</th><th style="width: 16%">Catégorie</th><th style="width: 15%">Formule</th><th style="width: 23%">Décision</th></tr>
        </thead>
        <tbody>
            @foreach ($attestation->products as $product)
                <tr>
                    <td>{{ $product->snapshot['name'] }}</td>
                    <td>{{ $product->snapshot['brand'] }}</td>
                    <td>{{ $product->snapshot['category'] ?? '-' }}</td>
                    <td>{{ $product->snapshot['formula_code'] }} v{{ $product->snapshot['formula_version'] }}</td>
                    <td>{{ $product->decisionLabel() }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="signature">
        Fait le {{ $issuedOn }}<br><br>
        <strong>{{ $association['signatory_name'] }}</strong><br>
        {{ $association['signatory_role'] }}
    </div>
</body>
</html>
