<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Purchases by Distributor {{ $data['from'] }} to {{ $data['to'] }}</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #222; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        h2 { font-size: 14px; margin: 18px 0 4px; }
        p.period { color: #555; margin-top: 0; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
        th, td { padding: 4px 6px; border-bottom: 1px solid #eee; text-align: left; }
        th { background: #f5f5f5; }
        td.num, th.num { text-align: right; }
        .overview td:first-child { font-weight: bold; width: 200px; }
        .distributor-block { margin-bottom: 16px; border: 1px solid #ddd; padding: 8px; }
        .distributor-title { font-size: 13px; font-weight: bold; margin-bottom: 4px; }
        .invoice-row td { font-weight: bold; background: #fafafa; }
        .item-row td:first-child { padding-left: 20px; }
        tr.subtotal-row td { font-weight: bold; border-top: 1px solid #999; }
        tr.grand-total-row td { font-weight: bold; border-top: 2px solid #333; font-size: 13px; }
    </style>
</head>
<body>
    <h1>Distributor-wise Purchase Report</h1>
    <p class="period">{{ $data['from'] }} to {{ $data['to'] }}</p>

    <table class="overview">
        <tr><td>Invoices</td><td>{{ $data['invoice_count'] }}</td></tr>
        <tr><td>Total Purchases</td><td>{{ number_format($data['total_purchases'], 2) }}</td></tr>
        <tr><td>Total Due to Distributors</td><td>{{ number_format($data['total_due'], 2) }}</td></tr>
    </table>

    @php $pdfTotalDiscount = collect($data['distributors'])->sum(fn ($d) => collect($d['invoices'])->sum('discount')); @endphp
    @if ($pdfTotalDiscount > 0)
        <p class="period">Total discount across these invoices: {{ number_format($pdfTotalDiscount, 2) }}</p>
    @endif

    @forelse ($data['distributors'] as $distributor)
        <div class="distributor-block">
            <div class="distributor-title">{{ $distributor['distributor_name'] }}</div>
            <table>
                <thead>
                    <tr><th>Invoice # / Product</th><th class="num">Qty</th><th class="num">Unit Cost</th><th class="num">Discount</th><th class="num">Line Total</th></tr>
                </thead>
                <tbody>
                    @foreach ($distributor['invoices'] as $invoice)
                        <tr class="invoice-row">
                            <td>{{ $invoice['invoice_number'] }} &middot; {{ $invoice['purchase_date'] }}</td>
                            <td class="num">{{ $invoice['quantity'] }}</td>
                            <td class="num"></td>
                            <td class="num">{{ number_format($invoice['discount'], 2) }}</td>
                            <td class="num">{{ number_format($invoice['total'], 2) }} (due {{ number_format($invoice['due_amount'], 2) }})</td>
                        </tr>
                        @foreach ($invoice['items'] as $item)
                            <tr class="item-row">
                                <td>{{ $item['display_name'] }} ({{ $item['sku'] }})</td>
                                <td class="num">{{ $item['quantity'] }}</td>
                                <td class="num">{{ number_format($item['unit_cost'], 2) }}</td>
                                <td class="num">{{ number_format($item['discount'], 2) }}</td>
                                <td class="num">{{ number_format($item['line_total'], 2) }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    <tr class="subtotal-row">
                        <td>Subtotal ({{ $distributor['invoice_count'] }} invoice(s))</td>
                        <td class="num">{{ $distributor['total_quantity'] }}</td>
                        <td class="num"></td>
                        <td class="num"></td>
                        <td class="num">{{ number_format($distributor['total_purchases'], 2) }} (due {{ number_format($distributor['total_due'], 2) }})</td>
                    </tr>
                </tbody>
            </table>
        </div>
    @empty
        <p>No purchases in this range.</p>
    @endforelse

    @if (count($data['distributors']) > 0)
        <table>
            <tr class="grand-total-row">
                <td>Grand Total</td>
                <td class="num"></td>
                <td class="num"></td>
                <td class="num">{{ number_format($data['total_purchases'], 2) }} (due {{ number_format($data['total_due'], 2) }})</td>
            </tr>
        </table>
    @endif
</body>
</html>
