<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Rental;
use App\Models\TenantConcern;
use App\Notifications\RentFlowNotification;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TenantConcernController extends Controller
{
    public function tenantIndex(Request $request)
    {
        return TenantConcern::where('tenant_user_id', $request->user()->id)->with('rental.room:id,room_number')->latest()->paginate(25);
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $data = $request->validate(['subject' => ['required', 'string', 'max:180'], 'description' => ['required', 'string', 'max:10000']]);
        $rental = Rental::where('tenant_user_id', $request->user()->id)->where('status', 'active')->latest()->first();
        if (! $rental) {
            abort(422, 'You need an active rental to send a concern.');
        }
        $concern = TenantConcern::create([...$data, 'rental_id' => $rental->id, 'tenant_user_id' => $request->user()->id, 'landlord_id' => $rental->landlord_id, 'status' => 'pending']);
        $audit->record($request->user()->id, 'tenant_concern.created', 'tenant_concern', $concern->id, null, ['status' => 'pending'], $request);
        $rental->landlord?->notify(new RentFlowNotification('tenant_concern.created', 'Tenant concern received', 'A tenant submitted a new concern.', '/landlord/concerns'));
        return response()->json(['concern' => $concern], 201);
    }

    public function landlordIndex(Request $request)
    {
        $concerns = TenantConcern::where('landlord_id', $request->user()->id)
            ->with(['rental.room:id,room_number', 'tenant:id,name,deleted_at'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest()->get();
        return response()->json(['data' => $concerns]);
    }

    public function respond(Request $request, TenantConcern $concern, AuditLogger $audit)
    {
        abort_unless($concern->landlord_id === $request->user()->id, 404);
        $data = $request->validate(['status' => ['required', Rule::in(['pending', 'resolved'])], 'landlord_response' => ['nullable', 'string', 'max:10000']]);
        $before = $concern->only(['status', 'landlord_response']);
        $concern->update([...$data, 'responded_at' => now(), 'resolved_at' => $data['status'] === 'resolved' ? now() : null]);
        $audit->record($request->user()->id, 'tenant_concern.updated', 'tenant_concern', $concern->id, $before, $concern->only(['status', 'landlord_response']), $request);
        $concern->tenant?->notify(new RentFlowNotification('tenant_concern.updated', 'Concern updated', 'Your landlord updated your concern: '.$concern->subject, '/tenant/concerns'));
        return response()->json(['concern' => $concern->fresh()]);
    }

    public function destroy(Request $request, TenantConcern $concern, AuditLogger $audit)
    {
        abort_unless($concern->landlord_id === $request->user()->id, 404);
        DB::transaction(function () use ($request, $concern, $audit) {
            $locked = TenantConcern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id, 404);
            $before = ['deleted_at' => null, 'status' => $locked->status];
            $locked->delete();
            $audit->record($request->user()->id, 'tenant_concern.trashed', 'tenant_concern', $locked->id, $before, ['deleted_at' => $locked->deleted_at], $request);
        });
        return response()->json(['message' => 'Concern moved to Trash.']);
    }
}
