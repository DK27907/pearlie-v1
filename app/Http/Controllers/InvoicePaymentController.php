<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use Illuminate\View\View;

class InvoicePaymentController extends Controller
{
    public function show(int $invoice): View
    {
        $record = Invoice::withoutGlobalScope('hospital')
            ->with('hospital')
            ->findOrFail($invoice);

        return view('billing.invoices.payment', ['invoice' => $record]);
    }
}
