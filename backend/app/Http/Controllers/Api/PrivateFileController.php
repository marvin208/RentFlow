<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\LeaseDocument;
use App\Models\MaintenanceAttachment;
use App\Models\MessageAttachment;
use App\Models\PaymentProof;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PrivateFileController extends Controller
{
    public function message(Request $request, MessageAttachment $attachment)
    {
        $message = $attachment->message()->with('conversation.participants')->firstOrFail();
        abort_unless($message->conversation->participants->contains('id', $request->user()->id) || $request->user()->role === 'administrator', 404);
        return $this->download($attachment->storage_path, $attachment->original_name);
    }

    public function payment(Request $request, PaymentProof $proof)
    {
        $payment = $proof->payment()->with('lease')->firstOrFail();
        abort_unless($request->user()->role === 'administrator' || $payment->payer_user_id === $request->user()->id || $payment->lease->landlord_id === $request->user()->id, 404);
        return $this->download($proof->storage_path, $proof->original_name);
    }

    public function submission(Request $request, Payment $payment)
    {
        abort_unless($request->user()->role !== 'administrator', 404);
        $payment->load(['rental', 'submission']);
        abort_unless($payment->submission && ($payment->payer_user_id === $request->user()->id || $payment->rental?->landlord_id === $request->user()->id), 404);
        $mimeType = in_array($payment->submission->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true)
            ? $payment->submission->mime_type
            : 'application/octet-stream';
        $path = $payment->submission->receipt_path;
        abort_unless(Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->response($path, $payment->submission->original_name, [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function maintenance(Request $request, MaintenanceAttachment $attachment)
    {
        $issue = $attachment->maintenanceRequest()->with('unit.property')->firstOrFail();
        abort_unless($request->user()->role === 'administrator' || $issue->requested_by === $request->user()->id || $issue->unit->property->landlord_id === $request->user()->id, 404);
        return $this->download($attachment->storage_path, $attachment->original_name);
    }

    public function leaseDocument(Request $request, LeaseDocument $document)
    {
        $lease = $document->lease()->firstOrFail();
        abort_unless($request->user()->role === 'administrator' || $lease->landlord_id === $request->user()->id || $lease->tenant_user_id === $request->user()->id, 404);
        return $this->download($document->storage_path, $document->original_name);
    }

    public function expense(Request $request, Expense $expense)
    {
        abort_unless($expense->landlord_id === $request->user()->id || $request->user()->role === 'administrator', 404);
        abort_unless($expense->receipt_path, 404);
        return $this->download($expense->receipt_path, basename($expense->receipt_path));
    }

    private function download(string $path, string $name)
    {
        abort_unless(Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->download($path, $name);
    }
}
