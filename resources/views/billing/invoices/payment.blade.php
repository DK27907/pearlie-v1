@extends('layouts.app')

@section('title', 'Invoice payment details')

@section('content')
    <main class="mx-auto max-w-3xl space-y-6 p-6 sm:p-8">
        <header>
            <p class="text-sm font-semibold uppercase tracking-widest text-cyan-800">{{ $invoice->hospital->name }}</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight text-slate-900">Invoice payment details</h1>
            <p class="mt-2 text-slate-600">Invoice {{ $invoice->invoice_number }}</p>
        </header>
        <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <dl class="grid gap-3 sm:grid-cols-2">
                <div><dt class="text-sm text-slate-500">Amount due</dt><dd class="mt-1 text-xl font-bold text-slate-900">KES {{ number_format((float) $invoice->amount, 2) }}</dd></div>
                <div><dt class="text-sm text-slate-500">Due date</dt><dd class="mt-1 font-semibold text-slate-900">{{ $invoice->due_date->format('M j, Y') }}</dd></div>
                <div><dt class="text-sm text-slate-500">Status</dt><dd class="mt-1 font-semibold capitalize text-slate-900">{{ $invoice->status }}</dd></div>
            </dl>
            <div class="border-t border-slate-100 pt-4">
                <h2 class="font-bold text-slate-900">Items</h2>
                <ul class="mt-3 grid gap-2">
                    @foreach ($invoice->line_items as $item)
                        <li class="flex justify-between gap-4 text-sm"><span>{{ $item['description'] }}</span><span>KES {{ number_format((float) $item['amount'], 2) }}</span></li>
                    @endforeach
                </ul>
            </div>
            <p class="border-t border-slate-100 pt-4 text-sm leading-6 text-slate-600">This secure invoice link displays your billing details. To arrange payment, contact the MediDesk billing team and quote the invoice number above. Your Facility Admin can confirm payment status in the dashboard.</p>
            <button type="button" onclick="window.print()" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-800 hover:bg-slate-50">Print / save as PDF</button>
        </section>
    </main>
@endsection
