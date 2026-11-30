<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Sales Details {{ $from }} to {{ $to }}</title>
    <style>
        body { font-family: sans-serif; font-size: 11px; color: #222; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        p.period { color: #555; margin-top: 0; }
        table.overview td:first-child { font-weight: bold; width: 200px; }
        table.rows { width: 100%; border-collapse: collapse; margin-top: 14px; }
        table.rows th, table.rows td { padding: 3px 5px; border-bottom: 1px solid #eee; text-align: left; }
        table.rows th { background: #f5f5f5; }
        td.num, th.num { text-align: right; }
        tr.demo-row td { color: #b91c1c; font-weight: bold; }
    </style>
</head>
<body>
    <h1>Sales Details Report</h1>
    <p class="period">{{ $from }} to {{ $to }}</p>

    <table class="overview">
        <tr><td>Total Quantity</td><td>{{ $totalQuantity }}</td></tr>
        <tr><td>Total Sales</td><td>{{ number_format($totalSales, 2) }}</td></tr>
        @if (!is_null($totalProfit))
            <tr><td>Total Profit</td><td>{{ number_format($totalProfit, 2) }}</td></tr>
        @endif
    </table>

    <table class="rows">
        <thead>
            <tr>
                <th>Invoice #</th>
                <th>Date</th>
                <th>Customer</th>
                <th>Salesperson</th>
                <th>Branch</th>
                <th>Category</th>
                <th>Product</th>
                <th>SKU</th>
                <th>IMEI</th>
                <th class="num">Qty</th>
                <th class="num">Unit Price</th>
                <th class="num">Discount</th>
                <th class="num">Line Total</th>
                @if ($canViewCost)
                    <th class="num">Unit Cost</th>
                    <th class="num">Profit</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr @if ($row['is_demo']) class="demo-row" @endif>
                    <td>{{ $row['invoice_number'] }}</td>
                    <td>{{ $row['sale_date'] }}</td>
                    <td>{{ $row['customer'] ?? '-' }}</td>
                    <td>{{ $row['salesperson'] ?? '-' }}</td>
                    <td>{{ $row['branch'] ?? '-' }}</td>
                    <td>{{ $row['category_name'] ?? '-' }}</td>
                    <td>{{ $row['display_name'] }}{{ $row['is_demo'] ? ' (DEMO)' : '' }}</td>
                    <td>{{ $row['sku'] }}</td>
                    <td>{{ $row['imei'] ?? '-' }}</td>
                    <td class="num">{{ $row['quantity'] }}</td>
                    <td class="num">{{ number_format($row['unit_price'], 2) }}</td>
                    <td class="num">{{ number_format($row['discount'], 2) }}</td>
                    <td class="num">{{ number_format($row['line_total'], 2) }}</td>
                    @if ($canViewCost)
                        <td class="num">{{ number_format($row['unit_cost'], 2) }}</td>
                        <td class="num">{{ number_format($row['profit'], 2) }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canViewCost ? 15 : 13 }}">No sales in this range.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
