@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-screen-2xl px-4 py-10 sm:px-6 lg:px-8">
    <div class="mb-8">
        <p class="text-sm font-semibold uppercase tracking-widest text-cyan-700">Care operations</p>
        <h1 class="mt-2 text-3xl font-bold text-slate-900">Broadcast patients</h1>
        <p class="mt-2 text-slate-500">Contact patients with appointments in the next 7 days or visits in the past 30 days.</p>
    </div>

    @if (session('status'))
        <div role="status" class="mb-5 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div role="alert" class="mb-5 rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
            <p class="font-semibold">Please correct the following:</p>
            <ul class="mt-2 list-inside list-disc">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="GET" action="{{ route('admin.broadcast.index') }}" class="mb-5 flex flex-wrap gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <label for="broadcast-search" class="sr-only">Search patients</label>
        <input id="broadcast-search" type="search" name="q" value="{{ $search }}" maxlength="120" placeholder="Search patient, phone or booking" class="w-full rounded-lg border-slate-200 text-sm focus:border-cyan-600 focus:ring-cyan-600 sm:max-w-md">
        <button type="submit" class="rounded-lg bg-slate-900 px-5 py-2 text-sm font-semibold text-white hover:bg-cyan-800">Search</button>
    </form>

    <form method="POST" action="{{ route('admin.broadcast.send') }}" class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        @csrf
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 p-4">
                <h2 class="font-semibold text-slate-900">Eligible appointment recipients</h2>
                <label class="flex items-center gap-2 text-sm text-slate-600">
                    <input type="checkbox" id="select-all-appointments" class="rounded border-slate-300 text-cyan-700 focus:ring-cyan-600">
                    Select this page
                </label>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                        <tr>
                            <th scope="col" class="px-4 py-3"><span class="sr-only">Select</span></th>
                            <th scope="col" class="px-4 py-3">Patient</th>
                            <th scope="col" class="px-4 py-3">Phone</th>
                            <th scope="col" class="px-4 py-3">Doctor</th>
                            <th scope="col" class="px-4 py-3">Appointment</th>
                            <th scope="col" class="px-4 py-3">Notification status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($appointments as $appointment)
                            <tr class="border-b border-slate-100">
                                <td class="px-4 py-3">
                                    <input type="checkbox" name="appointment_ids[]" value="{{ $appointment->id }}" aria-label="Select {{ $appointment->name }}" class="broadcast-appointment rounded border-slate-300 text-cyan-700 focus:ring-cyan-600">
                                </td>
                                <td class="px-4 py-3 font-medium text-slate-900">{{ $appointment->name }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-slate-600">{{ $appointment->phone }}</td>
                                <td class="px-4 py-3 text-slate-600">{{ $appointment->doctor?->name ?? '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-slate-600">{{ $appointment->preferred_date?->format('M j, Y') }}</td>
                                <td class="px-4 py-3">
                                    @php($latestNotifications = collect([$appointment->latestWhatsAppNotification, $appointment->latestSmsNotification])->filter())
                                    @forelse ($latestNotifications as $notification)
                                        @php($badgeClass = $notification->status === 'sent' ? 'bg-emerald-50 text-emerald-700' : ($notification->status === 'failed' ? 'bg-rose-50 text-rose-700' : 'bg-slate-100 text-slate-600'))
                                        <span title="{{ $notification->failure_code ?: $notification->status }}" class="mr-1 inline-flex rounded-full px-2 py-1 text-xs font-semibold {{ $badgeClass }}">
                                            {{ $notification->channel === 'whatsapp' ? 'WA' : strtoupper($notification->channel) }}: {{ ucfirst($notification->status) }}
                                        </span>
                                    @empty
                                        <span class="inline-flex rounded-full bg-slate-100 px-2 py-1 text-xs font-semibold text-slate-600">Pending</span>
                                    @endforelse
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-12 text-center text-slate-500">No eligible appointments found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t border-slate-100 p-4">{{ $appointments->links() }}</div>
        </section>

        <section class="h-fit rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold text-slate-900">Compose broadcast</h2>
            <fieldset class="mt-4">
                <legend class="text-sm font-medium text-slate-700">Delivery channels</legend>
                <label class="mt-2 flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="channels[]" value="whatsapp" @checked(in_array('whatsapp', old('channels', ['whatsapp']), true)) class="rounded border-slate-300 text-cyan-700 focus:ring-cyan-600">
                    WhatsApp (SMS fallback if it fails)
                </label>
                <label class="mt-2 flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="channels[]" value="sms" @checked(in_array('sms', old('channels', []), true)) class="rounded border-slate-300 text-cyan-700 focus:ring-cyan-600">
                    SMS
                </label>
            </fieldset>

            <label for="message" class="mt-4 block text-sm font-medium text-slate-700">Message</label>
            <textarea id="message" name="message" rows="7" maxlength="1000" required class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-cyan-600 focus:ring-cyan-600" placeholder="Write the message to send to selected patients.">{{ old('message') }}</textarea>
            <p class="mt-2 text-xs leading-5 text-slate-500">
                Placeholders: <code>{patient_name}</code>, <code>{doctor_name}</code>, <code>{appointment_date}</code>, <code>{appointment_time}</code>.
            </p>

            <p class="mt-3 text-xs text-slate-500">Selected: <span id="selected-appointment-count">0</span></p>
            <button type="submit" class="mt-4 w-full rounded-lg bg-cyan-800 px-4 py-3 text-sm font-semibold text-white hover:bg-cyan-700">
                Send broadcast to <span id="selected-appointment-button-count">0</span> patients
            </button>
        </section>
    </form>
</div>
<script>
    const appointmentCheckboxes = document.querySelectorAll('.broadcast-appointment');
    const selectedAppointmentCount = document.getElementById('selected-appointment-count');
    const selectedAppointmentButtonCount = document.getElementById('selected-appointment-button-count');
    const updateSelectedAppointmentCount = () => {
        const selectedCount = document.querySelectorAll('.broadcast-appointment:checked').length;
        selectedAppointmentCount.textContent = selectedCount;
        selectedAppointmentButtonCount.textContent = selectedCount;
    };

    appointmentCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', updateSelectedAppointmentCount));
    document.getElementById('select-all-appointments')?.addEventListener('change', (event) => {
        appointmentCheckboxes.forEach((checkbox) => {
            checkbox.checked = event.target.checked;
        });
        updateSelectedAppointmentCount();
    });
</script>
@endsection
