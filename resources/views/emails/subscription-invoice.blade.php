<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Subscription invoice {{ $invoice->invoice_number }}</title>
</head>
<body style="margin:0;padding:24px;background:#f1f5f9;color:#0f172a;font-family:Arial,Helvetica,sans-serif">
    <main style="margin:0 auto;max-width:620px;border:1px solid #e2e8f0;border-radius:16px;background:#fff;padding:28px">
        <p style="font-size:13px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#0e7490">{{ $invoice->hospital->name }}</p>
        <h1 style="font-size:24px">Subscription invoice</h1>
        <p>Invoice {{ $invoice->invoice_number }} is due on {{ $invoice->due_date->format('M j, Y') }}.</p>
        <table role="presentation" style="width:100%;border-collapse:collapse">
            <thead><tr><th align="left" style="padding:10px 0;border-bottom:1px solid #cbd5e1">Description</th><th align="right" style="padding:10px 0;border-bottom:1px solid #cbd5e1">Amount</th></tr></thead>
            <tbody>
                @foreach ($invoice->line_items as $item)
                    <tr><td style="padding:10px 0;border-bottom:1px solid #e2e8f0">{{ $item['description'] }}</td><td align="right" style="padding:10px 0;border-bottom:1px solid #e2e8f0">KES {{ number_format((float) $item['amount'], 2) }}</td></tr>
                @endforeach
            </tbody>
            <tfoot><tr><th align="left" style="padding-top:14px">Total</th><th align="right" style="padding-top:14px">KES {{ number_format((float) $invoice->amount, 2) }}</th></tr></tfoot>
        </table>
        <p style="margin:28px 0"><a href="{{ $paymentUrl }}" style="display:inline-block;border-radius:8px;background:#0e7490;padding:12px 18px;color:#fff;text-decoration:none;font-weight:bold">View invoice and payment details</a></p>
        <p style="font-size:13px;line-height:1.6;color:#475569">This secure link expires in three months. To arrange payment, contact the MediDesk billing team and quote invoice {{ $invoice->invoice_number }}.</p>
    </main>
</body>
</html>
