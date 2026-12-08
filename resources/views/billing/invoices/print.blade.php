<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invoice {{ $invoice->invoice_number }}</title>
    <style>
        body { color: #0f172a; font-family: Arial, sans-serif; margin: 0 auto; max-width: 760px; padding: 32px; }
        table { border-collapse: collapse; margin-top: 24px; width: 100%; }
        th, td { border-bottom: 1px solid #cbd5e1; padding: 12px 8px; text-align: left; }
        th:last-child, td:last-child { text-align: right; }
        .actions { margin-top: 24px; }
        @media print { .actions { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
    <header>
        <p>{{ $invoice->hospital->name }}</p>
        <h1>Subscription invoice</h1>
        <p>Invoice: {{ $invoice->invoice_number }}</p>
        <p>Due date: {{ $invoice->due_date->format('M j, Y') }}</p>
        <p>Status: {{ ucfirst($invoice->status) }}</p>
    </header>
    <table>
        <thead><tr><th>Description</th><th>Amount</th></tr></thead>
        <tbody>
            @foreach ($invoice->line_items as $item)
                <tr><td>{{ $item['description'] }}</td><td>KES {{ number_format((float) $item['amount'], 2) }}</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr><th>Total</th><th>KES {{ number_format((float) $invoice->amount, 2) }}</th></tr></tfoot>
    </table>
    <div class="actions"><button type="button" onclick="window.print()">Print / save as PDF</button></div>
</body>
</html>
