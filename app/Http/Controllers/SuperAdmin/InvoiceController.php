<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Mail\SubscriptionInvoiceMail;
use App\Models\Hospital;
use App\Models\Invoice;
use App\Services\HospitalMailService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class InvoiceController extends Controller
{
    public function store(Request $request, Hospital $hospital, HospitalMailService $mail): RedirectResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'due_date' => ['required', 'date', 'after_or_equal:today'],
        ]);
        $invoice = DB::transaction(function () use ($hospital, $data): Invoice {
            $lockedHospital = Hospital::withoutGlobalScopes()
                ->whereKey($hospital->id)
                ->lockForUpdate()
                ->firstOrFail();
            $prefix = 'INV-'.mb_strtoupper($lockedHospital->slug).'-'.now()->format('Ym').'-';
            $sequence = $lockedHospital->invoices()
                ->where('invoice_number', 'like', $prefix.'%')
                ->count() + 1;
            $amount = number_format((float) $data['amount'], 2, '.', '');

            return $lockedHospital->invoices()->create([
                'invoice_number' => $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
                'amount' => $amount,
                'status' => Invoice::STATUS_UNPAID,
                'due_date' => $data['due_date'],
                'line_items' => [
                    ['description' => $data['description'], 'amount' => $amount],
                ],
            ]);
        });

        $recipient = $hospital->users()
            ->withoutGlobalScope('hospital')
            ->where(fn ($query) => $query
                ->where('is_admin', true)
                ->orWhere('role', 'hospital_admin'))
            ->orderBy('id')
            ->value('email');

        if (blank($recipient)) {
            return redirect()
                ->route('superadmin.hospitals.show', $hospital)
                ->with('warning', "Invoice {$invoice->invoice_number} was created, but no Facility Admin email is configured.");
        }

        try {
            $mail->runForHospital(
                (int) $hospital->id,
                fn (): mixed => $mail->send($recipient, new SubscriptionInvoiceMail($invoice)),
            );
        } catch (Throwable $exception) {
            Log::error('Subscription invoice email could not be sent.', [
                'hospital_id' => $hospital->id,
                'invoice_id' => $invoice->id,
                'exception_class' => $exception::class,
            ]);

            return redirect()
                ->route('superadmin.hospitals.show', $hospital)
                ->with('warning', "Invoice {$invoice->invoice_number} was created, but its email could not be sent. Check the hospital's email settings and retry.");
        }

        return redirect()
            ->route('superadmin.hospitals.show', $hospital)
            ->with('status', "Invoice {$invoice->invoice_number} was created and emailed to the Facility Admin.");
    }

    public function updateStatus(Request $request, int $invoice): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([Invoice::STATUS_PAID, Invoice::STATUS_UNPAID])],
        ]);
        $record = Invoice::withoutGlobalScope('hospital')
            ->with('hospital')
            ->findOrFail($invoice);
        $record->update(['status' => $data['status']]);

        return redirect()
            ->route('superadmin.hospitals.show', $record->hospital)
            ->with('status', "Invoice {$record->invoice_number} status updated.");
    }
}
