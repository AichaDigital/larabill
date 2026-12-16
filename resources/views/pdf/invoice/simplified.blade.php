<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Factura simplificada #{{ $invoice->fiscal_number }}</title>
    <style>
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 12px;
            line-height: 1.4;
            color: #333;
            margin: 0;
            padding: 20px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            margin-bottom: 30px;
            border-bottom: 2px solid #333;
            padding-bottom: 20px;
        }

        .company-info {
            flex: 1;
        }

        .invoice-info {
            text-align: right;
            flex: 1;
        }

        .company-name {
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 10px;
        }

        .invoice-title {
            font-size: 24px;
            font-weight: bold;
            margin-bottom: 10px;
        }

        .client-section {
            margin-bottom: 30px;
            display: flex;
            justify-content: space-between;
        }

        .client-info {
            flex: 1;
        }

        .section-title {
            font-weight: bold;
            margin-bottom: 10px;
            text-transform: uppercase;
            font-size: 14px;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 30px;
        }

        .items-table th,
        .items-table td {
            border: 1px solid #ddd;
            padding: 8px;
            text-align: left;
        }

        .items-table th {
            background-color: #f5f5f5;
            font-weight: bold;
        }

        .items-table .text-right {
            text-align: right;
        }

        .collection-section {
            margin-top: 6mm;
        }

        .totals-section {
            display: flex;
            justify-content: flex-end;
            margin-bottom: 30px;
        }

        .totals-table {
            width: 300px;
            border-collapse: collapse;
        }

        .totals-table td {
            padding: 5px 10px;
            border-bottom: 1px solid #ddd;
        }

        .totals-table .total-row {
            font-weight: bold;
            border-top: 2px solid #333;
            border-bottom: 2px solid #333;
        }

        .qr-section {
            text-align: center;
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #ddd;
        }

        .qr-code {
            margin: 10px 0;
        }

        .footer {
            margin-top: 40px;
            padding-top: 20px;
            border-top: 1px solid #ddd;
            font-size: 10px;
            color: #666;
        }

        .legal-notes {
            margin-top: 20px;
            font-size: 10px;
            color: #666;
        }

        .payment-terms {
            margin-top: 20px;
            padding: 10px;
            background-color: #f8f9fa;
            border-left: 4px solid #007bff;
            font-size: 11px;
        }

        .notes {
            margin-top: 20px;
            padding: 10px;
            background-color: #fff3cd;
            border-left: 4px solid #ffc107;
            font-size: 11px;
        }
    </style>
</head>
<body>
    <!-- Header -->
    <div class="header">
        <div class="company-info">
            <div class="company-name">{{ $company['name'] }}</div>
            <div>{{ $company['address'] }}</div>
            <div>{{ $company['postal_code'] }} {{ $company['city'] }}</div>
            <div>{{ $company['country'] }}</div>
            <div>{{ $company['tax_id'] }}</div>
        </div>

        <div class="invoice-info">
            <div class="invoice-title">FACTURA SIMPLIFICADA</div>
            <div><strong>Número:</strong> {{ $invoice->fiscal_number }}</div>
            <div><strong>Fecha de expedición:</strong> {{ $invoice->invoice_date->format('d/m/Y') }}</div>
            @if ($operation_date)
                <div><strong>Fecha de operación:</strong> {{ $operation_date }}</div>
            @endif
            <div><strong>Estado:</strong> {{ $invoice->status?->label() }}</div>
        </div>
    </div>

    {{-- Simplified invoice (RD 1619/2012 art. 7.1, AID-2376): no recipient data. --}}

    <!-- Items Table -->
    <table class="items-table">
        <thead>
            <tr>
                <th>Descripción</th>
                <th class="text-right">Cantidad</th>
                <th class="text-right">Precio Unit.</th>
                <th class="text-right">% IVA</th>
                <th class="text-right">Importe IVA</th>
                <th class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($items as $item)
                <tr>
                    <td>{{ $item['description'] }}</td>
                    <td class="text-right">{{ $item['quantity'] }}</td>
                    <td class="text-right">{{ $item['unit_price'] }} €</td>
                    <td class="text-right">{{ $item['taxes'] ? collect($item['taxes'])->pluck('rate')->implode('% + ').'%' : '—' }}</td>
                    <td class="text-right">{{ $item['tax_amount'] }} €</td>
                    <td class="text-right">{{ $item['total'] }} €</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <!-- Totals -->
    <div class="totals-section">
        <table class="totals-table">
            <tr>
                <td>Subtotal:</td>
                <td class="text-right">{{ $totals['subtotal'] }} €</td>
            </tr>
            @foreach($totals['tax_breakdown'] as $tax)
                <tr>
                    <td>{{ $tax['name'] }} ({{ $tax['rate'] }}% s/ {{ $tax['base'] }} €):</td>
                    <td class="text-right">{{ $tax['amount'] }} €</td>
                </tr>
            @endforeach
            <tr class="total-row">
                <td>TOTAL:</td>
                <td class="text-right">{{ $totals['total'] }} €</td>
            </tr>
        </table>
    </div>

    @if($collection)
    <div class="collection-section">
        <table class="totals-table">
            <tr><th colspan="2">{{ __('larabill::pdf.collection.title') }}</th></tr>
            <tr><td>{{ __('larabill::pdf.collection.credit_applied') }}:</td><td class="text-right">{{ $collection['credit_applied'] }} €</td></tr>
            <tr><td>{{ __('larabill::pdf.collection.amount_paid') }}:</td><td class="text-right">{{ $collection['amount_paid'] }} €</td></tr>
            <tr class="total-row"><td>{{ __('larabill::pdf.collection.amount_due') }}:</td><td class="text-right">{{ $collection['amount_due'] }} €</td></tr>
        </table>
    </div>
    @endif

    {{-- Fiscal mentions (RD 1619/2012 art. 7.1.i, AID-2376 gate rounds 1-2, F5 and V3): the stock wording of the reverse-charge and exempt views, only when the document charges no tax — a document that charges VAT is neither exempt nor reverse-charged. --}}
    @if(empty($fiscal_data['charges_tax']) && !empty($fiscal_data['reverse_charge']))
        <div class="fiscal-mention">
            <strong>INVERSIÓN DEL SUJETO PASIVO:</strong><br>
            Esta factura está sujeta al mecanismo de inversión del sujeto pasivo.
        </div>
    @elseif(empty($fiscal_data['charges_tax']) && !empty($fiscal_data['exempt']))
        <div class="fiscal-mention">
            <strong>FACTURA EXENTA DE IVA:</strong><br>
            Esta factura está exenta de IVA según la normativa fiscal aplicable.
        </div>
    @endif

    <!-- QR Code Section (only for fiscal invoices) -->
    @if($include_qr && (!empty($qr_data['qr_svg']) || !empty($qr_data['qr_png'])))
        <div class="qr-section">
            <div><strong>QR tributario:</strong></div>
            <div class="qr-code">
                @if(!empty($qr_data['qr_svg']))
                    <div style="width: 35mm; height: 35mm;">{!! $qr_data['qr_svg'] !!}</div>
                @elseif(!empty($qr_data['qr_png']))
                    <img src="{{ $qr_data['qr_png'] }}" alt="QR tributario" style="width: 35mm; height: 35mm;">
                @endif
            </div>
            @if(($qr_data['source'] ?? null) === 'fiscal_verification')
                <div class="verifactu-legend" style="margin-top: 8px; font-size: 10px; color: #555;">
                    Factura verificable en la sede electrónica de la AEAT — VERI*FACTU
                </div>
            @endif
            @if(!empty($qr_data['qr_url']))
                <div style="font-size: 10px; color: #666;">
                    URL: {{ $qr_data['qr_url'] }}
                </div>
            @endif
        </div>
    @endif

    <!-- Payment Terms -->
    @if($payment_terms)
        <div class="payment-terms">
            <p><strong>Términos de pago:</strong></p>
            <p>{{ $payment_terms }}</p>
        </div>
    @endif

    <!-- Notes -->
    @if($notes)
        <div class="notes">
            <p><strong>Notas:</strong></p>
            <p>{{ $notes }}</p>
        </div>
    @endif

    <!-- Legal Notes -->
    <div class="legal-notes">
        <p><strong>Notas legales:</strong></p>
        <p>Esta factura es válida fiscalmente y cumple con la normativa española.</p>
        <p>El IVA aplicado corresponde a la legislación vigente.</p>
        <p>Generado el {{ $generated_at->format('d/m/Y H:i:s') }}</p>
    </div>

    <!-- Footer -->
    <div class="footer">
        <p>{{ $company['name'] }} - {{ $company['address'] }} - {{ $company['tax_id'] }}</p>
    </div>
</body>
</html>
