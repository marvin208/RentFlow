<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Rental;
use App\Models\RentCharge;
use App\Services\RentFlowSystemDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class CalendarController extends Controller
{
    public function saveSystemDate(Request $request, RentFlowSystemDate $systemDate)
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], 'Asia/Manila')->toDateString();

        $result = DB::transaction(function () use ($systemDate, $date, $request) {
            $systemDate->save($date, $request->user()->id);
            $exitCode = Artisan::call('rentflow:schedule:run', ['--date' => $date]);
            abort_unless($exitCode === 0, 500, 'The date could not be saved because reminder synchronization failed.');
            preg_match('/(\d+) valid rent charge\(s\) generated; (\d+) eligible event\(s\), (\d+) tenant reminder\(s\) sent or updated, (\d+) already active, (\d+) already resolved; (\d+) distinct tenant\(s\) notified/', Artisan::output(), $matches);
            return ['generated' => (int) ($matches[1] ?? 0), 'eligible' => (int) ($matches[2] ?? 0), 'synced' => (int) ($matches[3] ?? 0), 'notified' => (int) ($matches[6] ?? 0), 'already_active' => (int) ($matches[4] ?? 0), 'resolved' => (int) ($matches[5] ?? 0)];
        });

        return response()->json([
            'date' => $date,
            ...$result,
            'message' => "Generated {$result['generated']} rent charges. {$result['notified']} tenants notified.",
        ]);
    }

    public function landlord(Request $request, RentFlowSystemDate $systemDate)
    {
        $ownerId = $request->user()->id;
        $today = $systemDate->today();
        $rentals = Rental::where('landlord_id', $ownerId)
            ->whereIn('status', ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'])
            ->with(['tenant:id,name', 'room:id,room_number', 'rentCharges'])
            ->get();
        $charges = RentCharge::whereHas('rental', fn ($query) => $query
            ->where('landlord_id', $ownerId)
            ->whereIn('status', ['move_in_pending', 'active', 'move_out_pending']))
            ->whereIn('status', ['unpaid', 'overdue'])
            ->with('rental:id,tenant_full_name,room_id')
            ->with('rental.room:id,room_number')
            ->orderBy('due_date')
            ->get();

        $projected = [];
        foreach ($rentals->where('status', 'active') as $rental) {
            $latest = $rental->rentCharges->sortByDesc('billing_month')->first();
            $nextMonth = $latest
                ? CarbonImmutable::createFromFormat('!Y-m', $latest->billing_month, 'Asia/Manila')->addMonthNoOverflow()
                : CarbonImmutable::parse($rental->actual_move_in_date ?: $rental->planned_move_in_date, 'Asia/Manila')->startOfMonth()->addMonthNoOverflow();
            $due = $nextMonth->setDay(min((int) $rental->rent_due_day, $nextMonth->daysInMonth));
            if ($rental->rentCharges->contains('billing_month', $nextMonth->format('Y-m'))) continue;
            $projected[] = [
                'id' => 'projected-'.$rental->id.'-'.$nextMonth->format('Y-m'),
                'billing_month' => $nextMonth->format('Y-m'),
                'due_date' => $due->toDateString(),
                'amount' => $rental->monthly_rent,
                'status' => 'upcoming',
                'projected' => true,
                'rental' => ['id' => $rental->id, 'tenant_full_name' => $rental->tenant_full_name, 'room' => $rental->room],
            ];
        }

        $dueRentEvents = $charges->concat($projected)->values();

        return response()->json([
            'system_date' => $today->toDateString(),
            'rent_charges' => $dueRentEvents,
            'move_schedules' => $rentals->map(fn ($rental) => [
                'rental_id' => $rental->id,
                'tenant' => $rental->tenant_full_name,
                'room' => $rental->room?->room_number,
                'planned_move_in_date' => in_array($rental->status, ['invitation_pending', 'move_in_pending'], true) && ! $rental->actual_move_in_date ? $rental->planned_move_in_date : null,
                'planned_move_out_date' => in_array($rental->status, ['active', 'move_out_pending'], true) ? $rental->planned_move_out_date : null,
                'status' => $rental->status,
            ]),
        ]);
    }
}
