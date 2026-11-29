<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Sales Summary {{ $data['from'] }} to {{ $data['to'] }}</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #222; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        h2 { font-size: 14px; margin: 18px 0 6px; border-bottom: 1px solid #ccc; padding-bottom: 2px; }
        p.period { color: #555; margin-top: 0; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        th, td { padding: 4px 6px; border-bottom: 1px solid #eee; text-align: left; }
        th { background: #f5f5f5; }
        td.num, th.num { text-align: right; }
        tr.category-row td { font-weight: bold; background: #fafafa; }
        tr.model-row td:first-child { padding-left: 20px; }
        .overview td:first-child { font-weight: bold; width: 200px; }
    </style>
</head>
<body>
    <h1>Sales Summary Report</h1>
    <p class="period">{{ $data['from'] }} to {{ $data['to'] }}</p>

    <table class="overview">
        <tr><td>Invoices</td><td>{{ $data['invoice_count'] }}</td></tr>
        <tr><td>Total Sales</td><td>{{ number_format($data['total_sales'], 2) }}</td></tr>
        <tr><td>Total Discount</td><td>{{ number_format($data['total_discount'], 2) }}</td></tr>
        <tr><td>Total Due</td><td>{{ number_format($data['total_due'], 2) }}</td></tr>
        @if (isset($data['total_profit']))
            <tr><td>Total Profit</td><td>{{ number_format($data['total_profit'], 2) }}</td></tr>
        @endif
    </table>

    <h2>By Category</h2>
    <table>
        <thead>
            <tr><th>Category / Model</th><th class="num">Quantity</th><th class="num">Total</th></tr>
        </thead>
        <tbody>
            @forelse ($data['by_category'] as $category)
                <tr class="category-row">
                    <td>{{ $category['category_name'] }}</td>
                    <td class="num">{{ $category['quantity'] }}</td>
                    <td class="num">{{ number_format($category['total'], 2) }}</td>
                </tr>
                @foreach ($category['models'] as $model)
                    <tr class="model-row">
                        <td>{{ $model['model_name'] }}</td>
                        <td class="num">{{ $model['quantity'] }}</td>
                        <td class="num">{{ number_format($model['total'], 2) }}</td>
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="3">No sales in this range.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>By Color</h2>
    <table>
        <thead>
            <tr><th>Color</th><th class="num">Quantity</th><th class="num">Total</th></tr>
        </thead>
        <tbody>
            @forelse ($data['by_color'] as $row)
                <tr><td>{{ $row['color_name'] }}</td><td class="num">{{ $row['quantity'] }}</td><td class="num">{{ number_format($row['total'], 2) }}</td></tr>
            @empty
                <tr><td colspan="3">No sales in this range.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>By Day</h2>
    <table>
        <thead>
            <tr><th>Date</th><th class="num">Invoices</th><th class="num">Total</th></tr>
        </thead>
        <tbody>
            @forelse ($data['by_day'] as $row)
                <tr><td>{{ $row['date'] }}</td><td class="num">{{ $row['count'] }}</td><td class="num">{{ number_format($row['total'], 2) }}</td></tr>
            @empty
                <tr><td colspan="3">No sales in this range.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>By Salesperson</h2>
    <table>
        <thead>
            <tr><th>Salesperson</th><th class="num">Invoices</th><th class="num">Total</th></tr>
        </thead>
        <tbody>
            @forelse ($data['by_salesperson'] as $row)
                <tr><td>{{ $row['name'] }}</td><td class="num">{{ $row['count'] }}</td><td class="num">{{ number_format($row['total'], 2) }}</td></tr>
            @empty
                <tr><td colspan="3">No sales in this range.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>By Customer</h2>
    <table>
        <thead>
            <tr><th>Customer</th><th class="num">Invoices</th><th class="num">Total</th></tr>
        </thead>
        <tbody>
            @forelse ($data['by_customer'] as $row)
                <tr><td>{{ $row['name'] }}</td><td class="num">{{ $row['count'] }}</td><td class="num">{{ number_format($row['total'], 2) }}</td></tr>
            @empty
                <tr><td colspan="3">No sales in this range.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
