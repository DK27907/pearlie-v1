@extends('layouts.app')

@section('title', 'Billing | '.pearlie_config('hospital.name'))

@section('content')
    <div class="mx-auto max-w-6xl space-y-6 p-6 sm:p-8">
        <header>
            <p class="text-sm font-semibold uppercase tracking-widest text-cyan-800">{{ $hospital->name }}</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight text-slate-900">Billing</h1>
            <p class="mt-2 text-sm text-slate-600">View your current subscription and invoices.</p>
        </header>

        <section class="grid gap-4 sm:grid-cols-2" aria-label="Subscription details">
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Current plan</h2>
                <p class="mt-2 text-2xl font-bold capitalize text-slate-900">{{ $hospital->subscription_plan }}</p>
                <p class="mt-1 text-sm capitalize text-slate-600">Status: {{ $hospital->subscription_status }}</p>
            </article>
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Renewal date</h2>
                <p class="mt-2 text-2xl font-bold text-slate-900">{{ $renewalDate?->format('M j, Y') ?? 'Not set' }}</p>
                @if ($hospital->subscription_status === 'trial' && $hospital->trial_ends_at)
                    <p class="mt-1 text-sm text-slate-600">Trial ends {{ $hospital->trial_ends_at->format('M j, Y') }}.</p>
                @endif
            </article>
        </section>

        @if (session('status'))
            <p role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-900">{{ session('status') }}</p>
        @endif

        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-100 p-5">
                <h2 class="font-bold text-slate-900">Invoices</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[42rem] text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr><th class="px-5 py-3">Invoice</th><th class="px-5 py-3">Amount</th><th class="px-5 py-3">Due date</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Details</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($invoices as $invoice)
                            <tr>
                                <td class="px-5 py-4 font-semibold text-slate-900">{{ $invoice->invoice_number }}</td>
                                <td class="px-5 py-4">KES {{ number_format((float) $invoice->amount, 2) }}</td>
                                <td class="px-5 py-4">{{ $invoice->due_date->format('M j, Y') }}</td>
                                <td class="px-5 py-4"><span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $invoice->status === 'paid' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800' }}">{{ ucfirst($invoice->status) }}</span></td>
                                <td class="px-5 py-4"><a class="font-semibold text-cyan-800 underline" href="{{ route('admin.billing.invoices.print', $invoice) }}">View / print</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-8 text-center text-slate-500">No invoices are available.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t border-slate-100 p-4">{{ $invoices->links() }}</div>
        </section>
    </div>
@endsection
