@if ($steps !== [])
    <section aria-labelledby="facility-onboarding-heading" class="rounded-2xl border border-cyan-200 bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <p class="text-sm font-semibold uppercase tracking-widest text-cyan-800">Facility setup</p>
                <h2 id="facility-onboarding-heading" class="mt-1 text-xl font-bold text-slate-900">Welcome to MediDesk</h2>
                <p class="mt-2 text-sm text-slate-600">Complete these steps to prepare your hospital for patient bookings.</p>
            </div>
        </div>

        <ol class="mt-5 grid gap-3 md:grid-cols-2">
            @foreach ($steps as $step)
                <li data-onboarding-step="{{ $step['key'] }}" data-status="{{ $step['complete'] ? 'complete' : 'pending' }}" class="flex items-start gap-3 rounded-xl border border-slate-200 p-4">
                    <span aria-hidden="true" @class([
                        'grid h-7 w-7 shrink-0 place-items-center rounded-full text-sm font-bold',
                        'bg-emerald-100 text-emerald-800' => $step['complete'],
                        'bg-slate-100 text-slate-600' => ! $step['complete'],
                    ])>{{ $step['complete'] ? '✓' : $loop->iteration }}</span>
                    <div class="min-w-0 flex-1">
                        <a href="{{ $step['url'] }}" class="font-semibold text-cyan-900 underline decoration-cyan-300 underline-offset-2 hover:text-cyan-700">{{ $step['title'] }}</a>
                        <p class="mt-1 text-sm text-slate-600">{{ $step['description'] }}</p>
                    </div>
                    <span class="shrink-0 text-xs font-semibold {{ $step['complete'] ? 'text-emerald-800' : 'text-slate-500' }}">{{ $step['complete'] ? 'Complete' : 'To do' }}</span>
                </li>
            @endforeach
        </ol>
    </section>
@endif
