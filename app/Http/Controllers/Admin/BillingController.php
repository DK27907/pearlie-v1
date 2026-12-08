<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Hospital;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class BillingController extends Controller
{
    public function index(): View
    {
        $hospital = $this->currentHospital();

        return view('admin.billing.index', [
            'hospital' => $hospital,
            'renewalDate' => $hospital->subscription_renews_at ?? $hospital->trial_ends_at,
            'invoices' => $hospital->invoices()->latest('created_at')->paginate(15),
        ]);
    }

    public function print(int $invoice): View
    {
        $record = $this->currentHospital()->invoices()->findOrFail($invoice);

        return view('billing.invoices.print', ['invoice' => $record]);
    }

    private function currentHospital(): Hospital
    {
        $hospital = hospital();
        if (! $hospital instanceof Hospital) {
            throw new NotFoundHttpException('No hospital is bound to this request.');
        }

        return $hospital;
    }
}
