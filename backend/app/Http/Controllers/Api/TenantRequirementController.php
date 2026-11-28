<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LandlordRequirement;
use App\Models\TenantRequirementSubmission;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TenantRequirementController extends Controller
{
    public function index(Request $request)
    {
        $form = LandlordRequirement::firstOrNew(['landlord_id' => $request->user()->id]);
        $submissions = TenantRequirementSubmission::whereHas('requirements', fn ($q) => $q->where('landlord_id', $request->user()->id))
            ->with(['tenant:id,name,email', 'invitation.rental:id,landlord_id,tenant_full_name,room_id', 'invitation.rental.room:id,room_number'])
            ->latest()->paginate(25);
        return response()->json(['requirements' => $form->requirements ?? [], 'submissions' => $submissions]);
    }

    public function update(Request $request, AuditLogger $audit)
    {
        $data = $request->validate(['requirements' => ['required', 'array', 'min:1', 'max:20'], 'requirements.*' => ['required', 'string', 'min:3', 'max:500']]);
        $form = LandlordRequirement::updateOrCreate(['landlord_id' => $request->user()->id], ['requirements' => array_values(array_map('trim', $data['requirements']))]);
        $audit->record($request->user()->id, 'tenant.requirements_updated', 'landlord_requirements', $form->id, null, ['count' => count($form->requirements)], $request);
        return response()->json(['requirements' => $form->requirements]);
    }

    public function review(Request $request, TenantRequirementSubmission $submission, AuditLogger $audit)
    {
        abort_unless($submission->requirements()->where('landlord_id', $request->user()->id)->exists(), 404);
        $data = $request->validate(['status' => ['required', Rule::in(['meets_requirements', 'does_not_meet'])], 'review_note' => ['nullable', 'string', 'max:2000']]);
        $before = ['status' => $submission->status];
        $submission->update([...$data, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        $audit->record($request->user()->id, 'tenant.requirements_reviewed', 'tenant_requirement_submission', $submission->id, $before, ['status' => $data['status']], $request);
        return response()->json(['submission' => $submission->fresh(['tenant:id,name,email', 'invitation.rental.room:id,room_number'])]);
    }
}
