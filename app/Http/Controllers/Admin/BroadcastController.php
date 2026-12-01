<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Services\AnnouncementService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BroadcastController extends Controller
{
    public function index(Request $request): View
    {
        $hospital = $this->currentHospital();
        $search = trim((string) $request->query('q', ''));
        $appointments = $this->eligibleAppointments($hospital)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $matches) use ($search): void {
                    $matches->where('name', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%')
                        ->orWhere('reason', 'like', '%'.$search.'%')
                        ->orWhere('booking_reference', 'like', '%'.$search.'%');
                });
            })
            ->with([
                'doctor:id,name',
                'latestWhatsAppNotification',
                'latestSmsNotification',
            ])
            ->orderBy('preferred_date')
            ->orderBy('slot_start_time')
            ->orderBy('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.broadcast.index', compact('appointments', 'search'));
    }

    public function send(Request $request, AnnouncementService $announcements): RedirectResponse
    {
        $hospital = $this->currentHospital();
        $validated = $request->validate([
            'appointment_ids' => ['required', 'array', 'min:1', 'max:500'],
            'appointment_ids.*' => ['required', 'integer', 'distinct'],
            'channels' => ['required', 'array', 'min:1', 'max:2'],
            'channels.*' => ['required', 'string', 'distinct', Rule::in(['whatsapp', 'sms'])],
            'message' => ['required', 'string', 'max:1000'],
        ]);
        $appointmentIds = collect($validated['appointment_ids'])
            ->map(static fn (string|int $id): int => (int) $id)
            ->unique()
            ->values();
        $eligibleAppointmentIds = $this->eligibleAppointments($hospital)
            ->whereIn('id', $appointmentIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id);

        if ($eligibleAppointmentIds->count() !== $appointmentIds->count()) {
            throw ValidationException::withMessages([
                'appointment_ids' => 'One or more selected appointments are no longer eligible for broadcast.',
            ]);
        }

        $channels = array_values($validated['channels']);
        sort($channels);
        $announcement = $hospital->announcements()->create([
            'sent_by_user_id' => $request->user()->id,
            'type' => 'announcement',
            'message' => $validated['message'],
            'audience_filter' => [
                'appointment_date' => 'selected',
                'appointment_ids' => $eligibleAppointmentIds->all(),
            ],
            'channel' => count($channels) === 2 ? 'both' : $channels[0],
            'status' => 'draft',
        ]);
        $queuedCount = $announcements->dispatchAnnouncement($announcement);

        if ($queuedCount === 0) {
            return redirect()
                ->route('admin.announcements.show', $announcement)
                ->with('error', 'No eligible patients were found for this broadcast.');
        }

        return redirect()
            ->route('admin.announcements.show', $announcement)
            ->with('status', "Broadcast queued for {$queuedCount} appointment recipients.");
    }

    private function eligibleAppointments(Hospital $hospital): Builder
    {
        $today = CarbonImmutable::today();

        return AppointmentRequest::query()
            ->where('hospital_id', $hospital->id)
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where(function (Builder $query) use ($today): void {
                $query->where(function (Builder $future) use ($today): void {
                    $future->whereDate('preferred_date', '>=', $today->toDateString())
                        ->whereDate('preferred_date', '<=', $today->addDays(7)->toDateString())
                        ->whereIn('status', [
                            AppointmentRequest::STATUS_PENDING,
                            AppointmentRequest::STATUS_CONFIRMED,
                        ]);
                })->orWhere(function (Builder $past) use ($today): void {
                    $past->whereDate('preferred_date', '>=', $today->subDays(30)->toDateString())
                        ->whereDate('preferred_date', '<', $today->toDateString())
                        ->whereIn('status', [
                            AppointmentRequest::STATUS_COMPLETED,
                            AppointmentRequest::STATUS_NO_SHOW,
                        ]);
                });
            });
    }

    private function currentHospital(): Hospital
    {
        $hospital = hospital();
        abort_unless($hospital instanceof Hospital, 403, 'No hospital is bound to this request.');

        return $hospital;
    }
}
