<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentSubmission;
use App\Models\Announcement;
use App\Models\AdvancePayment;
use App\Models\AdvancePaymentTransaction;
use App\Models\AnnouncementRecipient;
use App\Models\RentCharge;
use App\Models\Rental;
use App\Models\MoveInOutRecord;
use App\Models\Room;
use App\Models\SecurityDeposit;
use App\Models\SecurityDepositTransaction;
use App\Models\TenantInvitation;
use App\Models\TenantProfile;
use App\Models\TenantRequirementSubmission;
use App\Models\LandlordRequirement;
use App\Models\User;
use App\Services\RentFlowSystemDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class RentFlowWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlords_register_directly_with_gender_aware_role_label(): void
    {
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/landlord', [
            'full_name' => 'Ava Landlady', 'gender' => 'Female', 'contact_number' => '09170000000',
            'username' => 'ava-landlady', 'email' => 'ava-landlady@gmail.com', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
        ])->assertCreated()->assertJsonPath('user.status', 'active')->assertJsonPath('user.role_label', 'Landlady');
        $user = User::where('username', 'ava-landlady')->firstOrFail();
        $this->assertTrue(Hash::check('secure-password-123', $user->password));
        $this->assertDatabaseHas('landlord_profiles', ['user_id' => $user->id, 'gender' => 'Female']);
    }

    public function test_tenant_registration_requires_and_consumes_invitation_for_correct_rental(): void
    {
        $owner = $this->user('landlord', 'owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'A1', 'room_type' => 'single', 'monthly_rent' => 8000, 'status' => 'available']);
        $rental = $this->rental($owner, $room, ['tenant_full_name' => 'Tess Tenant', 'tenant_gender' => 'Female', 'tenant_contact_number' => '09171111111', 'tenant_email' => 'tess@gmail.com', 'tenant_address' => 'Manila', 'emergency_contact_name' => 'Emergency Contact', 'emergency_contact_number' => '09172222222']);
        $code = Str::upper(Str::random(5));
        TenantInvitation::create(['rental_id' => $rental->id, 'lease_id' => null, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addDay()]);
        $payload = ['invitation_code' => $code, 'full_name' => 'Tess Tenant', 'gender' => 'Female', 'contact_number' => '09171111111', 'address' => 'Manila', 'emergency_contact_name' => 'Emergency Contact', 'emergency_contact_number' => '09172222222', 'username' => 'tess-tenant', 'email' => 'tess@gmail.com', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [...$payload, 'username' => 'wrong-recipient', 'email' => 'other@gmail.com'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', $payload)->assertCreated()->assertJsonPath('user.role', 'tenant');
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $code])->assertUnprocessable()->assertJsonValidationErrors('invitation_code');
        $duplicate = [...$payload, 'email' => 'different-tenant@gmail.com'];
        $this->postJson('/api/auth/register/tenant', $duplicate)->assertUnprocessable()->assertJsonPath('errors.username.0', 'This username already exists.');
        $tenant = User::where('username', 'tess-tenant')->firstOrFail();
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'tenant_user_id' => $tenant->id, 'status' => 'move_in_pending']);
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', $payload)->assertUnprocessable();
        $this->assertSame(1, User::where('role', 'tenant')->count());
    }

    public function test_landlord_can_view_rental_registration_record_without_secrets(): void
    {
        $owner = $this->user('landlord', 'record-owner@example.test');
        $tenant = $this->user('tenant', 'record-tenant@example.test');
        $tenant->update(['username' => 'record-tenant']);
        TenantProfile::create([
            'user_id' => $tenant->id, 'full_name' => 'Record Tenant', 'gender' => 'Female',
            'contact_number' => '09171111111', 'address' => 'Manila City',
            'emergency_contact_name' => 'Emergency Person', 'emergency_contact_number' => '09172222222',
        ]);
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'REC-1', 'room_type' => 'double', 'monthly_rent' => 8000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, [
            'tenant_user_id' => $tenant->id, 'tenant_full_name' => 'Record Tenant', 'tenant_gender' => 'Female',
            'tenant_contact_number' => '09171111111', 'tenant_email' => 'registered@gmail.com',
            'tenant_address' => 'Manila City', 'emergency_contact_name' => null, 'emergency_contact_number' => null,
            'advance_required' => 8000, 'security_deposit_required' => 8000, 'rent_due_day' => 15,
            'status' => 'active', 'planned_move_out_date' => now()->addMonths(6)->toDateString(),
        ]);
        $rental->additionalOccupants()->create(['full_name' => 'Additional Person', 'gender' => 'Male', 'contact_number' => '09173333333', 'relationship' => 'Sibling']);
        $code = 'ABCDE';
        $invitation = TenantInvitation::create([
            'rental_id' => $rental->id, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code),
            'code_encrypted' => Crypt::encryptString($code),
        ]);
        $requirementForm = LandlordRequirement::create(['landlord_id' => $owner->id, 'requirements' => ['Valid ID']]);
        TenantRequirementSubmission::create([
            'landlord_requirements_id' => $requirementForm->id, 'tenant_invitation_id' => $invitation->id,
            'tenant_user_id' => $tenant->id, 'requirements_snapshot' => ['Valid ID'],
            'responses' => ['Valid ID' => 'Submitted'], 'status' => 'meets_requirements', 'reviewed_by' => $owner->id,
            'reviewed_at' => now(), 'review_note' => 'Verified',
        ]);

        $response = $this->actingAs($owner)->getJson('/api/landlord/rentals/'.$rental->id.'/record')->assertOk()
            ->assertJsonPath('registration_details.full_name', 'Record Tenant')
            ->assertJsonPath('registration_details.gender', 'Female')
            ->assertJsonPath('registration_details.contact_number', '09171111111')
            ->assertJsonPath('registration_details.email', 'registered@gmail.com')
            ->assertJsonPath('registration_details.address', 'Manila City')
            ->assertJsonPath('emergency_contact.name', 'Emergency Person')
            ->assertJsonPath('emergency_contact.number', '09172222222')
            ->assertJsonPath('additional_occupants.0.full_name', 'Additional Person')
            ->assertJsonPath('room.number', 'REC-1')
            ->assertJsonPath('room.type', 'double')
            ->assertJsonPath('rental.status', 'active')
            ->assertJsonPath('rental.monthly_rent', '8000.00')
            ->assertJsonPath('rental.advance', '8000.00')
            ->assertJsonPath('rental.deposit', '8000.00')
            ->assertJsonPath('rental.due_day', 15)
            ->assertJsonPath('invitation.status', 'pending')
            ->assertJsonPath('invitation.code', $code)
            ->assertJsonPath('account.username', 'record-tenant')
            ->assertJsonPath('account.email', 'record-tenant@example.test')
            ->assertJsonPath('account.status', 'active')
            ->assertJsonPath('requirements.0.status', 'meets_requirements')
            ->assertJsonPath('requirements.0.responses.Valid ID', 'Submitted')
            ->assertJsonMissingPath('account.password')
            ->assertJsonMissingPath('account.password_hash')
            ->assertJsonMissingPath('invitation.code_hash');

        $this->assertDatabaseHas('activity_logs', [
            'actor_user_id' => $owner->id, 'action' => 'rental.record_viewed',
            'record_type' => 'rental', 'record_id' => (string) $rental->id,
        ]);

        $invitation->update(['used_at' => now(), 'used_by' => $tenant->id]);
        $this->actingAs($owner)->getJson('/api/landlord/rentals/'.$rental->id.'/record')
            ->assertOk()->assertJsonPath('invitation.status', 'used')->assertJsonMissingPath('invitation.code');
        $this->assertArrayNotHasKey('password', $response->json('account'));
        $this->assertArrayNotHasKey('password_hash', $response->json('account'));
    }

    public function test_rental_registration_record_is_forbidden_to_non_owners(): void
    {
        $owner = $this->user('landlord', 'record-access-owner@example.test');
        $otherLandlord = $this->user('landlord', 'record-access-other@example.test');
        $tenant = $this->user('tenant', 'record-access-tenant@example.test');
        $administrator = $this->user('administrator', 'record-access-admin@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'REC-ACCESS', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $rental = $this->rental($owner, $room);

        $this->actingAs($owner)->getJson('/api/landlord/rentals/'.$rental->id.'/record')->assertOk();
        $this->actingAs($otherLandlord)->getJson('/api/landlord/rentals/'.$rental->id.'/record')->assertForbidden();
        $this->actingAs($tenant)->getJson('/api/landlord/rentals/'.$rental->id.'/record')->assertForbidden();
        $this->actingAs($administrator)->getJson('/api/landlord/rentals/'.$rental->id.'/record')->assertForbidden();
    }

    public function test_tenant_registration_matches_normalized_name_address_and_contact_number(): void
    {
        $owner = $this->user('landlord', 'normalized-registration-owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'NORMALIZED-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $rental = $this->rental($owner, $room, [
            'tenant_full_name' => 'Tess Tenant', 'tenant_gender' => 'Female',
            'tenant_contact_number' => '09171111111', 'tenant_address' => 'Manila City',
        ]);
        $code = Str::upper(Str::random(5));
        TenantInvitation::create(['rental_id' => $rental->id, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code)]);

        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [
            'invitation_code' => $code, 'full_name' => '  tEsS   tEnAnT  ', 'gender' => 'Female',
            'contact_number' => ' 0917 111 1111 ', 'address' => '  mAnIlA    cItY ',
            'emergency_contact_name' => 'Emergency Person', 'emergency_contact_number' => '09172222222',
            'username' => 'normalized-tenant', 'email' => 'normalized@gmail.com',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
        ])->assertCreated();

        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'tenant_user_id' => User::where('username', 'normalized-tenant')->value('id')]);
    }

    public function test_landlord_can_create_tenant_without_email_and_tenant_registers_with_own_gmail(): void
    {
        $owner = $this->user('landlord', 'no-invite-email-owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'NO-EMAIL-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $created = $this->actingAs($owner)->postJson('/api/landlord/rentals', [
            'room_id' => $room->id, 'tenant_full_name' => 'Tenant Chooses Gmail', 'tenant_gender' => 'Female',
            'tenant_contact_number' => '09171112222', 'tenant_address' => 'Manila',
            'covered_bills' => ['regular_monthly'], 'advance_deposit_choice' => 'pay_later', 'amount_received' => 3000, 'payment_method' => 'cash',
            'planned_move_in_date' => now()->toDateString(),
        ])->assertCreated()->assertJsonStructure(['rental', 'invitation_code']);

        $rentalId = $created->json('rental.id');
        $code = $created->json('invitation_code');
        $this->assertDatabaseHas('rentals', ['id' => $rentalId, 'tenant_email' => null, 'status' => 'invitation_pending']);
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $code])->assertOk()->assertJsonPath('valid', true);
        $this->postJson('/api/auth/register/tenant', ['invitation_code' => $code])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [
            'invitation_code' => $code, 'full_name' => 'Tenant Chooses Gmail', 'gender' => 'Female',
            'contact_number' => '09171112222', 'address' => 'Manila', 'emergency_contact_name' => 'Contact',
            'emergency_contact_number' => '09173334444', 'username' => 'tenant-chooses-gmail',
            'email' => 'tenant-chosen@gmail.com', 'password' => 'secure-password-123',
            'password_confirmation' => 'secure-password-123',
        ])->assertCreated()->assertJsonPath('user.email', 'tenant-chosen@gmail.com');
        $this->assertDatabaseHas('rentals', ['id' => $rentalId, 'tenant_email' => null, 'status' => 'move_in_pending']);
        $this->assertDatabaseHas('users', ['username' => 'tenant-chooses-gmail', 'email' => 'tenant-chosen@gmail.com', 'role' => 'tenant']);
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $code])->assertUnprocessable();
    }

    public function test_announcement_trash_is_owner_scoped_and_restores_original_announcement(): void
    {
        $owner = $this->user('landlord', 'trash-owner@example.test');
        $other = $this->user('landlord', 'trash-other@example.test');
        $notice = Announcement::create(['created_by' => $owner->id, 'title' => 'Water outage', 'body' => 'Tomorrow morning', 'audience_type' => 'all', 'status' => 'published', 'publish_at' => now()]);
        $notice->recipients()->create(['user_id' => $this->user('tenant', 'trash-recipient@example.test')->id, 'read_at' => now()]);

        $this->actingAs($owner)->deleteJson('/api/landlord/announcements/'.$notice->id)->assertOk();
        $this->actingAs($owner)->getJson('/api/landlord/trash')->assertOk()->assertJsonPath('data.0.name', 'Water outage');
        $this->actingAs($other)->getJson('/api/landlord/trash')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other)->postJson('/api/landlord/trash/announcement/'.$notice->id.'/restore')->assertNotFound();

        $this->actingAs($owner)->postJson('/api/landlord/trash/announcement/'.$notice->id.'/restore')->assertOk();
        $this->assertDatabaseHas('announcements', ['id' => $notice->id, 'title' => 'Water outage', 'deleted_at' => null]);
        $this->assertDatabaseHas('announcement_recipients', ['announcement_id' => $notice->id]);
        $this->assertNotNull($notice->recipients()->first()->read_at);
        $this->actingAs($owner)->getJson('/api/landlord/announcements')->assertOk()->assertJsonPath('data.0.title', 'Water outage');
    }

    public function test_trash_cleanup_keeps_items_under_30_days_and_purges_expired_announcement_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00', 'Asia/Manila'));
        $owner = $this->user('landlord', 'trash-retention@example.test');
        $recent = Announcement::create(['created_by' => $owner->id, 'title' => 'Recent', 'body' => 'Keep', 'audience_type' => 'all', 'status' => 'draft']);
        $expired = Announcement::create(['created_by' => $owner->id, 'title' => 'Expired', 'body' => 'Purge', 'audience_type' => 'all', 'status' => 'draft']);
        $recent->delete(); $expired->delete();
        $recent->newQueryWithoutScopes()->whereKey($recent->id)->update(['deleted_at' => Carbon::now('Asia/Manila')->subDays(29)]);
        $expired->newQueryWithoutScopes()->whereKey($expired->id)->update(['deleted_at' => Carbon::now('Asia/Manila')->subDays(31)]);

        Artisan::call('rentflow:trash:purge');
        $this->assertNotNull(Announcement::onlyTrashed()->find($recent->id));
        $this->assertDatabaseMissing('announcements', ['id' => $expired->id]);
        Carbon::setTestNow();
    }

    public function test_permanent_announcement_deletion_requires_trash_item_and_cannot_be_restored(): void
    {
        $owner = $this->user('landlord', 'trash-permanent@example.test');
        $notice = Announcement::create(['created_by' => $owner->id, 'title' => 'Old notice', 'body' => 'Text', 'audience_type' => 'all', 'status' => 'draft']);
        $this->actingAs($owner)->deleteJson('/api/landlord/trash/announcement/'.$notice->id)->assertNotFound();
        $this->actingAs($owner)->deleteJson('/api/landlord/announcements/'.$notice->id)->assertOk();
        $this->actingAs($owner)->deleteJson('/api/landlord/trash/announcement/'.$notice->id)->assertOk();
        $this->assertDatabaseMissing('announcements', ['id' => $notice->id]);
        $this->actingAs($owner)->postJson('/api/landlord/trash/announcement/'.$notice->id.'/restore')->assertNotFound();
    }

    public function test_invitation_without_expiration_is_valid_but_missing_invitation_is_rejected(): void
    {
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => 'ABCDE'])->assertUnprocessable()->assertJsonPath('errors.invitation_code.0', 'Incorrect invitation code.');
        $owner = $this->user('landlord', 'expired-invite-owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'EXPIRED-CODE', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $rental = $this->rental($owner, $room, ['tenant_email' => 'expired@gmail.com']);
        $expiredCode = Str::upper(Str::random(5));
        TenantInvitation::create(['rental_id' => $rental->id, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $expiredCode), 'expires_at' => now()->subSecond()]);
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $expiredCode])->assertOk()->assertJsonPath('valid', true);
        $this->postJson('/api/auth/register/tenant', ['invitation_code' => Str::random(48), 'full_name' => 'No Invite', 'gender' => 'Male', 'contact_number' => '09170000000', 'address' => 'Manila', 'emergency_contact_name' => 'Person', 'emergency_contact_number' => '09170000001', 'username' => 'no-invite', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'])->assertUnprocessable()->assertJsonPath('errors.invitation_code.0', 'Incorrect invitation code.');
        $this->assertDatabaseMissing('users', ['username' => 'no-invite']);
    }

    public function test_reissuing_code_needs_no_email_and_preserves_existing_email_binding(): void
    {
        $owner = $this->user('landlord', 'reissue-owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'REISSUE-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $rental = $this->rental($owner, $room, ['tenant_email' => 'intended@gmail.com']);
        $oldCode = Str::upper(Str::random(5));
        $oldInvitation = TenantInvitation::create(['rental_id' => $rental->id, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $oldCode), 'expires_at' => now()->addDay()]);

        $response = $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/invitation')->assertOk()->assertJsonStructure(['invitation_code'])->assertJsonMissingPath('expires_at');
        $newCode = $response->json('invitation_code');
        $this->assertNotNull($oldInvitation->fresh()->revoked_at);
        $this->assertSame(1, TenantInvitation::where('rental_id', $rental->id)->whereNull('used_at')->whereNull('revoked_at')->count());
        $this->assertNull(TenantInvitation::where('rental_id', $rental->id)->where('code_hash', hash('sha256', $newCode))->firstOrFail()->expires_at);
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $oldCode])->assertUnprocessable();
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $newCode])->assertOk();
        $payload = ['invitation_code' => $newCode, 'full_name' => $rental->tenant_full_name, 'gender' => $rental->tenant_gender, 'contact_number' => $rental->tenant_contact_number, 'address' => $rental->tenant_address, 'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09170000001', 'username' => 'wrong-invite-email', 'email' => 'wrong@gmail.com', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $this->postJson('/api/auth/register/tenant', $payload)->assertUnprocessable()->assertJsonValidationErrors('email');
        $payload['username'] = 'right-invite-email';
        $payload['email'] = 'intended@gmail.com';
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', $payload)->assertCreated();
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $newCode])->assertUnprocessable();
    }

    public function test_initial_rental_receipt_is_one_payment_with_exact_covered_bill_allocations(): void
    {
        $owner = $this->user('landlord', 'initial-payments@example.test');
        $cases = [
            ['room' => 'ADV', 'covered_bills' => ['advance_deposit'], 'amount' => 6000, 'rent_status' => 'unpaid', 'ledger' => 3000],
            ['room' => 'MON', 'covered_bills' => ['regular_monthly'], 'amount' => 3000, 'rent_status' => 'paid', 'ledger' => 0, 'required' => 3000],
            ['room' => 'BOTH', 'covered_bills' => ['advance_deposit', 'regular_monthly'], 'amount' => 9000, 'rent_status' => 'paid', 'ledger' => 3000],
        ];

        foreach ($cases as $case) {
            $room = Room::create(['landlord_id' => $owner->id, 'room_number' => $case['room'], 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
            $payload = [
                'room_id' => $room->id, 'tenant_full_name' => 'Initial Tenant', 'tenant_gender' => 'Female',
                'tenant_contact_number' => '09170000000', 'tenant_email' => 'initial-tenant@gmail.com', 'tenant_address' => 'Manila', 'covered_bills' => $case['covered_bills'],
                ...($case['covered_bills'] === ['regular_monthly'] ? ['advance_deposit_choice' => 'pay_later'] : []),
                'amount_received' => $case['amount'], 'payment_method' => 'bank', 'reference_number' => 'RF-3000',
                'planned_move_in_date' => now()->toDateString(), 'planned_move_out_date' => null,
            ];
            $created = $this->actingAs($owner)->postJson('/api/landlord/rentals', $payload)->assertCreated();
            $rentalId = $created->json('rental.id');
            $rentalRows = $this->actingAs($owner)->getJson('/api/landlord/rentals?per_page=10')->assertOk()->json('data');
            $this->assertSame($created->json('invitation_code'), collect($rentalRows)->firstWhere('id', $rentalId)['invitation_code']);
            $payment = Payment::where('rental_id', $rentalId)->firstOrFail();
            $this->assertSame('initial_payment', $payment->payment_type);
            $this->assertSame(number_format($case['amount'], 2, '.', ''), $payment->amount);
            $this->assertSame('bank_transfer', $payment->method);
            $this->assertSame('RF-3000', $payment->reference_number);
            $this->assertSame(1, Payment::where('rental_id', $rentalId)->count());
            $this->assertSame($case['ledger'] > 0 ? 2 : 0, DB::table('rental_payment_allocations')->where('payment_id', $payment->id)->whereIn('category', ['advance', 'security_deposit'])->count());
            $this->assertDatabaseHas('rent_charges', ['rental_id' => $rentalId, 'status' => $case['rent_status']]);
            $this->assertDatabaseHas('rentals', ['id' => $rentalId, 'advance_required' => $case['required'] ?? $case['ledger'], 'security_deposit_required' => $case['required'] ?? $case['ledger']]);
            $this->assertSame($case['ledger'] > 0 ? 1 : 0, DB::table('advance_payment_transactions')->where('payment_id', $payment->id)->count());
            $this->assertSame($case['ledger'] > 0 ? 1 : 0, DB::table('security_deposit_transactions')->where('payment_id', $payment->id)->count());

            $this->actingAs($owner)->postJson('/api/landlord/rentals', [...$payload, 'amount_received' => $case['amount'] + 1])->assertUnprocessable();
            $this->actingAs($owner)->postJson('/api/landlord/rentals', $payload)->assertUnprocessable();
            $this->assertSame(1, Payment::where('rental_id', $rentalId)->count());
        }
    }

    public function test_landlord_can_set_advance_and_deposit_required_without_reducing_received_amounts(): void
    {
        $owner = $this->user('landlord', 'advance-deposit-setup-owner@example.test');
        $other = $this->user('landlord', 'advance-deposit-setup-other@example.test');
        $tenant = $this->user('tenant', 'advance-deposit-setup-tenant@example.test');
        $administrator = $this->user('administrator', 'advance-deposit-setup-admin@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'SET-REQ-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'advance_required' => 0, 'security_deposit_required' => 0]);
        $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 0]);
        AdvancePaymentTransaction::create(['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => 500, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 0]);
        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => 3500, 'status' => 'verified', 'recorded_by' => $owner->id]);

        $this->actingAs($other)->postJson('/api/landlord/rentals/'.$rental->id.'/advance-deposit-required')->assertForbidden();
        $this->actingAs($tenant)->postJson('/api/landlord/rentals/'.$rental->id.'/advance-deposit-required')->assertForbidden();
        $this->actingAs($administrator)->postJson('/api/landlord/rentals/'.$rental->id.'/advance-deposit-required')->assertForbidden();
        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/advance-deposit-required')->assertOk()
            ->assertExactJson(['message' => 'Advance and deposit requirements were updated.', 'advance_required' => 3000, 'security_deposit_required' => 3500]);

        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'advance_required' => 3000, 'security_deposit_required' => 3500]);
        $this->assertDatabaseHas('advance_payments', ['id' => $advance->id, 'required_amount' => 3000]);
        $this->assertDatabaseHas('security_deposits', ['id' => $deposit->id, 'required_amount' => 3500]);
        $this->assertDatabaseHas('activity_logs', ['actor_user_id' => $owner->id, 'action' => 'rental.advance_deposit_required_set', 'record_type' => 'rental', 'record_id' => (string) $rental->id]);
    }

    public function test_advance_deposit_requirement_endpoint_returns_zero_partial_and_fully_set_results(): void
    {
        $owner = $this->user('landlord', 'advance-requirement-cases@example.test');
        foreach ([['ZERO', 0, 0, 0], ['PART', 3000, 1500, 1000], ['FULL', 3000, 3000, 3000]] as [$number, $required, $receivedAdvance, $receivedDeposit]) {
            $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'REQ-'.$number, 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
            $rental = $this->rental($owner, $room, ['advance_required' => $required, 'security_deposit_required' => $required]);
            $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => $required]);
            $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => $required]);
            if ($receivedAdvance > 0) AdvancePaymentTransaction::create(['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => $receivedAdvance, 'status' => 'verified', 'recorded_by' => $owner->id]);
            if ($receivedDeposit > 0) SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => $receivedDeposit, 'status' => 'verified', 'recorded_by' => $owner->id]);
            $response = $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/advance-deposit-required');
            if ($number === 'FULL') {
                $response->assertStatus(409)->assertJsonPath('message', 'Advance and deposit are already fully received.');
            } else {
                $response->assertOk()->assertExactJson(['message' => 'Advance and deposit requirements were updated.', 'advance_required' => 3000, 'security_deposit_required' => 3000]);
            }
        }
    }

    public function test_pay_later_registration_allows_exact_tenant_bundle_payments_and_waived_stays_zero(): void
    {
        Storage::fake('local');
        $this->withoutMiddleware(ThrottleRequests::class);
        $owner = $this->user('landlord', 'pay-later-bundle-owner@example.test');
        $cases = [
            ['categories' => ['advance'], 'amount' => 3000],
            ['categories' => ['security_deposit'], 'amount' => 3000],
            ['categories' => ['advance', 'security_deposit'], 'amount' => 6000],
            ['categories' => ['advance', 'rent'], 'amount' => 6000],
            ['categories' => ['security_deposit', 'rent'], 'amount' => 6000],
            ['categories' => ['advance', 'security_deposit', 'rent'], 'amount' => 9000],
        ];

        foreach ($cases as $index => $case) {
            $email = 'pay-later-'.$index.'@gmail.com';
            $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'LATER-'.$index, 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
            $created = $this->actingAs($owner)->postJson('/api/landlord/rentals', [
                'room_id' => $room->id, 'tenant_full_name' => 'Pay Later Tenant', 'tenant_gender' => 'Female', 'tenant_contact_number' => '09170000000',
                'tenant_address' => 'Manila', 'covered_bills' => ['regular_monthly'], 'advance_deposit_choice' => 'pay_later',
                'amount_received' => 3000, 'payment_method' => 'cash', 'planned_move_in_date' => now()->toDateString(),
            ])->assertCreated();
            $rentalId = $created->json('rental.id');
            $registered = $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [
                'invitation_code' => $created->json('invitation_code'), 'full_name' => 'Pay Later Tenant', 'gender' => 'Female', 'contact_number' => '09170000000',
                'address' => 'Manila', 'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09170000001',
                'username' => 'pay-later-'.$index, 'email' => $email, 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
            ])->assertCreated();
            $tenant = User::findOrFail($registered->json('user.id'));
            $rental = Rental::findOrFail($rentalId);
            $this->assertSame('move_in_pending', $rental->status);
            $this->assertSame('3000.00', $rental->advance_required);
            $this->assertSame('3000.00', $rental->security_deposit_required);
            $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rentalId.'/move-in')->assertUnprocessable();
            $charge = null;
            if (in_array('rent', $case['categories'], true)) {
                $charge = RentCharge::create(['rental_id' => $rentalId, 'billing_month' => now()->addMonth()->format('Y-m'), 'due_date' => now()->addMonth()->toDateString(), 'amount' => 3000, 'status' => 'unpaid']);
            }
            $payload = [
                'categories' => $case['categories'], 'rental_id' => $rentalId, 'rent_charge_id' => $charge?->id,
                'amount' => $case['amount'], 'method' => 'gcash', 'paid_at' => now()->toDateTimeString(),
                'receipt' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
            ];
            $response = $this->actingAs($tenant)->post('/api/tenant/payments/bundle', $payload, ['Accept' => 'application/json'])->assertCreated();
            $payment = Payment::findOrFail($response->json('payment.id'));
            $this->assertSame((string) $case['amount'].'.00', $payment->amount);
            $this->assertSame($case['amount'], (int) DB::table('rental_payment_allocations')->where('payment_id', $payment->id)->sum('amount'));
            foreach ($case['categories'] as $category) $this->assertDatabaseHas('rental_payment_allocations', ['payment_id' => $payment->id, 'category' => $category]);
            $dashboardPending = $this->actingAs($tenant)->getJson('/api/tenant/dashboard')->assertOk()->json('rentals');
            $pendingRental = collect($dashboardPending)->firstWhere('id', $rentalId);
            $this->assertSame('3000.00', $pendingRental['advance_due']);
            $this->assertSame('3000.00', $pendingRental['deposit_due']);
            if (in_array('advance', $case['categories'], true)) {
                $this->assertSame('pending_verification', $pendingRental['advance_deposit_payment_status']['advance'][0]['status']);
                $this->assertSame('3000.00', $pendingRental['advance_deposit_payment_status']['advance'][0]['amount']);
                $this->assertNotEmpty($pendingRental['advance_deposit_payment_status']['advance'][0]['paid_at']);
            }
            if (in_array('security_deposit', $case['categories'], true)) {
                $this->assertSame('pending_verification', $pendingRental['advance_deposit_payment_status']['security_deposit'][0]['status']);
                $this->assertSame('3000.00', $pendingRental['advance_deposit_payment_status']['security_deposit'][0]['amount']);
                $this->assertNotEmpty($pendingRental['advance_deposit_payment_status']['security_deposit'][0]['paid_at']);
            }
            $this->actingAs($tenant)->getJson('/api/tenant/rentals')->assertOk()->assertJsonPath('0.advance_due', '3000.00')->assertJsonPath('0.deposit_due', '3000.00');
            $duplicatePayment = null;
            if ($index === 0) {
                $this->actingAs($tenant)->post('/api/tenant/payments/bundle', [...$payload, 'receipt' => UploadedFile::fake()->create('duplicate.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(409);
                $duplicateResponse = $this->actingAs($tenant)->post('/api/tenant/payments/bundle', [...$payload, 'allow_pending_duplicate' => '1', 'receipt' => UploadedFile::fake()->create('confirmed-duplicate.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
                $duplicatePayment = Payment::findOrFail($duplicateResponse->json('payment.id'));
            }
            $this->actingAs($owner)->postJson('/api/landlord/payments/'.$payment->id.'/decision', ['decision' => 'verified'])->assertOk();
            $verifiedRental = collect($this->actingAs($tenant)->getJson('/api/tenant/dashboard')->assertOk()->json('rentals'))->firstWhere('id', $rentalId);
            $this->assertSame(in_array('advance', $case['categories'], true) ? '0.00' : '3000.00', $verifiedRental['advance_due']);
            $this->assertSame(in_array('security_deposit', $case['categories'], true) ? '0.00' : '3000.00', $verifiedRental['deposit_due']);
            if ($duplicatePayment) $this->actingAs($owner)->postJson('/api/landlord/payments/'.$duplicatePayment->id.'/decision', ['decision' => 'verified'])->assertStatus(409);
            if (in_array('advance', $case['categories'], true)) $this->assertDatabaseHas('advance_payment_transactions', ['advance_payment_id' => $rental->advancePayment->id, 'payment_id' => $payment->id, 'amount' => '3000.00']);
            if (in_array('security_deposit', $case['categories'], true)) $this->assertDatabaseHas('security_deposit_transactions', ['security_deposit_id' => $rental->securityDeposit->id, 'payment_id' => $payment->id, 'amount' => '3000.00']);
            if ($charge) $this->assertDatabaseHas('rent_charges', ['id' => $charge->id, 'status' => 'paid']);
            if (in_array('security_deposit', $case['categories'], true)) {
                $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rentalId.'/move-in')->assertOk();
                $this->assertDatabaseHas('rentals', ['id' => $rentalId, 'status' => 'active']);
            } else {
                $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rentalId.'/move-in')->assertUnprocessable();
                $this->assertDatabaseHas('rentals', ['id' => $rentalId, 'status' => 'move_in_pending']);
            }
        }

        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'WAIVED-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $waived = $this->actingAs($owner)->postJson('/api/landlord/rentals', [
            'room_id' => $room->id, 'tenant_full_name' => 'Waived Tenant', 'tenant_gender' => 'Female', 'tenant_contact_number' => '09170000000',
            'tenant_address' => 'Manila', 'covered_bills' => ['regular_monthly'], 'advance_deposit_choice' => 'waived',
            'amount_received' => 3000, 'payment_method' => 'cash', 'planned_move_in_date' => now()->toDateString(),
        ])->assertCreated();
        $this->assertDatabaseHas('rentals', ['id' => $waived->json('rental.id'), 'advance_required' => 0, 'security_deposit_required' => 0]);
        $this->assertDatabaseHas('advance_payments', ['rental_id' => $waived->json('rental.id'), 'required_amount' => 0]);
        $this->assertDatabaseHas('security_deposits', ['rental_id' => $waived->json('rental.id'), 'required_amount' => 0]);
    }

    public function test_pending_rejected_verified_and_partial_advance_deposit_amounts_are_reported_correctly(): void
    {
        Storage::fake('local');
        $owner = $this->user('landlord', 'payment-status-owner@example.test');
        [$tenant, $rental, $charge, $advance, $deposit] = $this->makeBundleRental($owner, 'payment-status-tenant@example.test', 'STATUS-1');
        $base = ['categories' => ['advance'], 'rental_id' => $rental->id, 'amount' => 1000, 'method' => 'gcash', 'paid_at' => now()->toDateTimeString()];

        $pending = $this->actingAs($tenant)->post('/api/tenant/payments/bundle', [...$base, 'receipt' => UploadedFile::fake()->create('advance-pending.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        $dashboard = $this->actingAs($tenant)->getJson('/api/tenant/dashboard')->assertOk()->json('rentals.0');
        $this->assertSame('1000.00', $dashboard['advance_due']);
        $this->assertSame('pending_verification', $dashboard['advance_deposit_payment_status']['advance'][0]['status']);

        $this->actingAs($owner)->postJson('/api/landlord/payments/'.$pending->json('payment.id').'/decision', ['decision' => 'rejected', 'rejection_reason' => 'Receipt does not match.'])->assertOk();
        $rejected = $this->actingAs($tenant)->getJson('/api/tenant/dashboard')->assertOk()->json('rentals.0');
        $this->assertSame('1000.00', $rejected['advance_due']);
        $this->assertSame('rejected', $rejected['advance_deposit_payment_status']['advance'][0]['status']);

        $resubmitted = $this->actingAs($tenant)->post('/api/tenant/payments/bundle', [...$base, 'receipt' => UploadedFile::fake()->create('advance-verified.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($owner)->postJson('/api/landlord/payments/'.$resubmitted->json('payment.id').'/decision', ['decision' => 'verified'])->assertOk();
        $verified = $this->actingAs($tenant)->getJson('/api/tenant/dashboard')->assertOk()->json('rentals.0');
        $this->assertSame('0.00', $verified['advance_due']);

        [$partialTenant, $partialRental, , $partialAdvance, $partialDeposit] = $this->makeBundleRental($owner, 'partial-status-tenant@example.test', 'PARTIAL-STATUS');
        AdvancePaymentTransaction::create(['advance_payment_id' => $partialAdvance->id, 'transaction_type' => 'received', 'amount' => 400, 'status' => 'verified', 'recorded_by' => $owner->id]);
        SecurityDepositTransaction::create(['security_deposit_id' => $partialDeposit->id, 'transaction_type' => 'received', 'amount' => 500, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $partial = collect($this->actingAs($partialTenant)->getJson('/api/tenant/dashboard')->assertOk()->json('rentals'))->firstWhere('id', $partialRental->id);
        $this->assertSame('600.00', $partial['advance_due']);
        $this->assertSame('1500.00', $partial['deposit_due']);
        $partialMyRental = collect($this->actingAs($partialTenant)->getJson('/api/tenant/rentals')->assertOk()->json())->firstWhere('id', $partialRental->id);
        $this->assertSame('600.00', $partialMyRental['advance_due']);
        $this->assertSame('1500.00', $partialMyRental['deposit_due']);
    }

    public function test_tenant_registration_auto_activates_move_in_after_verified_initial_receipt(): void
    {
        $owner = $this->user('landlord', 'auto-move-owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'AUTO-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $created = $this->actingAs($owner)->postJson('/api/landlord/rentals', [
            'room_id' => $room->id, 'tenant_full_name' => 'Auto Move Tenant', 'tenant_gender' => 'Female', 'tenant_contact_number' => '09171112222', 'tenant_email' => 'auto-move-tenant@gmail.com',
            'tenant_address' => 'Manila', 'covered_bills' => ['advance_deposit'], 'amount_received' => 6000, 'payment_method' => 'cash',
            'planned_move_in_date' => now()->toDateString(),
        ])->assertCreated();
        $rentalId = $created->json('rental.id');
        $code = $created->json('invitation_code');

        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [
            'invitation_code' => $code, 'full_name' => 'Auto Move Tenant', 'gender' => 'Female', 'contact_number' => '09171112222', 'address' => 'Manila',
            'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09173334444', 'username' => 'auto-move-tenant',
            'email' => 'auto-move-tenant@gmail.com', 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
        ])->assertCreated();

        $this->assertDatabaseHas('rentals', ['id' => $rentalId, 'status' => 'active']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
        $this->assertDatabaseHas('move_in_out_records', ['rental_id' => $rentalId, 'event_type' => 'move_in']);
        $this->assertSame(1, Payment::where('rental_id', $rentalId)->count());
    }

    public function test_move_out_uses_advance_for_damage_before_security_deposit(): void
    {
        app(RentFlowSystemDate::class)->save('2026-10-15', null);
        $owner = $this->user('landlord', 'move-out-priority@example.test');
        $tenant = $this->user('tenant', 'move-out-priority-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'PRIORITY-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'advance_required' => 3000, 'security_deposit_required' => 3000]);
        $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 3000]);
        AdvancePaymentTransaction::create(['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => 3000, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 3000]);
        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => 3000, 'status' => 'verified', 'recorded_by' => $owner->id]);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-out', [
            // A client/browser date must not override the effective RentFlow date.
            'actual_move_out_date' => '2099-01-01',
            'deductions' => [['category' => 'Damage', 'reason' => 'Door repair', 'amount' => 4000]],
        ])->assertOk();

        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'ended', 'actual_move_out_date' => '2026-10-15 00:00:00']);
        $this->assertDatabaseHas('move_in_out_records', ['rental_id' => $rental->id, 'event_type' => 'move_out', 'event_date' => '2026-10-15 00:00:00']);
        $this->assertDatabaseHas('advance_payment_allocations', ['advance_payment_id' => $advance->id, 'rent_charge_id' => null, 'amount' => '3000.00']);
        $this->assertDatabaseHas('deposit_deductions', ['security_deposit_id' => $deposit->id, 'amount' => '1000.00']);
        $this->assertDatabaseHas('security_deposit_transactions', ['security_deposit_id' => $deposit->id, 'transaction_type' => 'refund', 'amount' => '2000.00']);
        $settlement = MoveInOutRecord::where('rental_id', $rental->id)->where('event_type', 'move_out')->firstOrFail()->inspection_details['financial_settlement'];
        $this->assertSame('3000.00', $settlement['original_advance_amount']);
        $this->assertSame('3000.00', $settlement['original_security_deposit_amount']);
        $this->assertSame('3000.00', $settlement['advance_used']);
        $this->assertSame('4000.00', $settlement['total_deductions']);
        $this->assertSame('2000.00', $settlement['remaining_refund']);
        $this->assertSame([
            'category' => 'Damage', 'reason' => 'Door repair', 'amount' => '4000.00',
            'advance_used' => '3000.00', 'security_deposit_used' => '1000.00',
        ], $settlement['deduction_breakdown'][0]);
    }

    public function test_move_out_without_deductions_records_full_original_balances_and_refund(): void
    {
        $owner = $this->user('landlord', 'move-out-refund-owner@example.test');
        $tenant = $this->user('tenant', 'move-out-refund-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'REFUND-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'advance_required' => 2000, 'security_deposit_required' => 3000, 'actual_move_in_date' => now()->subMonth()->toDateString()]);
        $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 2000]);
        AdvancePaymentTransaction::create(['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => 2000, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 3000]);
        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => 3000, 'status' => 'verified', 'recorded_by' => $owner->id]);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-out')->assertOk();

        $settlement = MoveInOutRecord::where('rental_id', $rental->id)->where('event_type', 'move_out')->firstOrFail()->inspection_details['financial_settlement'];
        $this->assertSame('2000.00', $settlement['original_advance_amount']);
        $this->assertSame('3000.00', $settlement['original_security_deposit_amount']);
        $this->assertSame('0.00', $settlement['advance_used']);
        $this->assertSame('0.00', $settlement['total_deductions']);
        $this->assertSame([], $settlement['deduction_breakdown']);
        $this->assertSame('5000.00', $settlement['remaining_refund']);
        $this->assertDatabaseHas('advance_payment_transactions', ['advance_payment_id' => $advance->id, 'transaction_type' => 'refund', 'amount' => '2000.00']);
        $this->assertDatabaseHas('security_deposit_transactions', ['security_deposit_id' => $deposit->id, 'transaction_type' => 'refund', 'amount' => '3000.00']);
    }

    public function test_move_out_rejects_deductions_exceeding_available_advance_and_deposit_without_partial_changes(): void
    {
        $owner = $this->user('landlord', 'move-out-excess-owner@example.test');
        $tenant = $this->user('tenant', 'move-out-excess-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'EXCESS-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'advance_required' => 1000, 'security_deposit_required' => 2000, 'actual_move_in_date' => now()->subMonth()->toDateString()]);
        $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 1000]);
        AdvancePaymentTransaction::create(['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => 1000, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 2000]);
        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => 2000, 'status' => 'verified', 'recorded_by' => $owner->id]);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-out', [
            'deductions' => [['category' => 'Damage', 'reason' => 'Repair exceeds balance', 'amount' => 3001]],
        ])->assertUnprocessable()->assertJsonValidationErrors('deductions');

        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'active']);
        $this->assertDatabaseCount('move_in_out_records', 0);
        $this->assertDatabaseCount('deposit_deductions', 0);
        $this->assertDatabaseCount('advance_payment_allocations', 0);
        $this->assertDatabaseCount('security_deposit_transactions', 1);
        $this->assertDatabaseCount('advance_payment_transactions', 1);
    }

    public function test_landlord_move_out_settlement_report_supports_filters_and_scopes_records_to_owner(): void
    {
        $owner = $this->user('landlord', 'move-out-report-owner@example.test');
        $tenant = $this->user('tenant', 'move-out-report-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'REPORT-ROOM', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'tenant_full_name' => 'Settlement Tenant', 'status' => 'active', 'actual_move_in_date' => now()->subMonth()->toDateString()]);
        AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 0]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 250]);
        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => 250, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-out', [
            'deductions' => [['category' => 'Cleaning', 'reason' => 'Deep clean', 'amount' => 250]],
        ])->assertOk();

        $this->actingAs($owner)->getJson('/api/landlord/reports?type=move_out_settlements&from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString().'&tenant=Settlement&room=REPORT-ROOM')
            ->assertOk()->assertJsonPath('rows.data.0.tenant_name', 'Settlement Tenant')
            ->assertJsonPath('rows.data.0.room', 'REPORT-ROOM')
            ->assertJsonPath('rows.data.0.deduction_breakdown.0.category', 'Cleaning')
            ->assertJsonPath('rows.data.0.deduction_breakdown.0.reason', 'Deep clean')
            ->assertJsonPath('rows.data.0.total_deductions', '250.00');
        $this->actingAs($this->user('landlord', 'move-out-report-other@example.test'))
            ->getJson('/api/landlord/reports?type=move_out_settlements')->assertOk()->assertJsonCount(0, 'rows.data');
    }

    public function test_landlord_tenant_delete_hides_account_and_preserves_financial_history(): void
    {
        $owner = $this->user('landlord', 'tenant-delete-owner@example.test');
        $tenant = $this->user('tenant', 'tenant-delete-person@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'DEL-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'under_maintenance']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'cancelled', 'planned_move_in_date' => now()->addDays(2)->toDateString()]);
        $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => now()->format('Y-m'), 'due_date' => now()->addDays(2)->toDateString(), 'amount' => 3000, 'status' => 'unpaid']);
        $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 3000]);
        AdvancePaymentTransaction::create(['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => 3000, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 3000]);
        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => 3000, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $payment = Payment::create(['rental_id' => $rental->id, 'payer_user_id' => $tenant->id, 'payment_type' => 'rent', 'amount' => 3000, 'method' => 'cash', 'status' => 'verified', 'paid_at' => now(), 'verified_by' => $owner->id, 'verified_at' => now()]);

        $this->actingAs($owner)->deleteJson('/api/landlord/tenants/'.$tenant->id)->assertOk()->assertJsonPath('message', 'Deleted successfully.');
        $this->assertDatabaseHas('users', ['id' => $tenant->id, 'status' => 'deactivated']);
        $this->assertNotNull($tenant->fresh()->deleted_at);
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'cancelled', 'tenant_user_id' => $tenant->id]);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'under_maintenance']);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'payer_user_id' => $tenant->id]);
        $this->assertDatabaseHas('advance_payment_transactions', ['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => '3000.00']);
        $this->assertDatabaseHas('security_deposit_transactions', ['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => '3000.00']);
        $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->assertJsonCount(0, 'rent_charges')->assertJsonCount(0, 'move_schedules');
        $this->assertDatabaseHas('rent_charges', ['id' => $charge->id, 'status' => 'unpaid']);
        $this->actingAs($this->user('administrator', 'tenant-delete-admin@example.test'))->getJson('/api/admin/tenants')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_landlord_can_cancel_unregistered_pending_move_in_and_preserve_history(): void
    {
        $owner = $this->user('landlord', 'cancel-pending-owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'CANCEL-PENDING', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['status' => 'move_in_pending']);
        $code = Str::upper(Str::random(5));
        $invitation = TenantInvitation::create(['rental_id' => $rental->id, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addDay()]);
        $payment = Payment::create(['rental_id' => $rental->id, 'payment_type' => 'initial_payment', 'amount' => 3000, 'method' => 'cash', 'status' => 'verified', 'paid_at' => now(), 'verified_by' => $owner->id, 'verified_at' => now()]);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/cancel-pending-move-in')->assertOk();
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'cancelled', 'tenant_user_id' => null]);
        $this->assertDatabaseHas('tenant_invitations', ['id' => $invitation->id, 'used_at' => null]);
        $this->assertNotNull($invitation->fresh()->revoked_at);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'rental_id' => $rental->id]);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'available']);
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $code])->assertUnprocessable()->assertJsonValidationErrors('invitation_code');
    }

    public function test_pending_move_in_cancellation_keeps_registered_account_and_used_invitation(): void
    {
        $owner = $this->user('landlord', 'cancel-registered-owner@example.test');
        $tenant = $this->user('tenant', 'cancel-registered-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'CANCEL-REGISTERED', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'move_in_pending']);
        $code = Str::upper(Str::random(5));
        $invitation = TenantInvitation::create(['rental_id' => $rental->id, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addDay(), 'used_at' => now(), 'used_by' => $tenant->id]);
        $payment = Payment::create(['rental_id' => $rental->id, 'payer_user_id' => $tenant->id, 'payment_type' => 'initial_payment', 'amount' => 3000, 'method' => 'cash', 'status' => 'verified', 'paid_at' => now(), 'verified_by' => $owner->id, 'verified_at' => now()]);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/cancel-pending-move-in')->assertOk();
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'cancelled', 'tenant_user_id' => $tenant->id]);
        $this->assertDatabaseHas('tenant_invitations', ['id' => $invitation->id, 'used_by' => $tenant->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'rental_id' => $rental->id, 'payer_user_id' => $tenant->id]);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'available']);
        $this->assertNull($tenant->fresh()->deleted_at);
        $this->assertSame('active', $tenant->fresh()->status);
        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $code])->assertUnprocessable();
    }

    public function test_landlord_can_complete_eligible_pending_move_in_only_once(): void
    {
        $owner = $this->user('landlord', 'complete-movein-owner@example.test');
        $tenant = $this->user('tenant', 'complete-movein-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'COMPLETE-IN', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'move_in_pending', 'advance_required' => 3000, 'security_deposit_required' => 3000]);
        $payment = Payment::create(['rental_id' => $rental->id, 'payer_user_id' => $tenant->id, 'payment_type' => 'initial_payment', 'amount' => 6000, 'method' => 'cash', 'status' => 'verified', 'paid_at' => now(), 'verified_by' => $owner->id, 'verified_at' => now()]);
        $payment->initialAllocations()->createMany([['category' => 'advance', 'amount' => 3000], ['category' => 'security_deposit', 'amount' => 3000]]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 3000]);
        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'payment_id' => $payment->id, 'transaction_type' => 'received', 'amount' => 3000, 'status' => 'verified', 'recorded_by' => $owner->id]);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-in')->assertOk();
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'active']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
        $this->assertDatabaseCount('move_in_out_records', 1);
        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-in')->assertStatus(409);
        $this->assertDatabaseCount('move_in_out_records', 1);
    }

    public function test_cancel_move_in_rejects_active_rental(): void
    {
        $owner = $this->user('landlord', 'cancel-active-owner@example.test');
        $tenant = $this->user('tenant', 'cancel-active-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'CANCEL-ACTIVE', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'actual_move_in_date' => now()->toDateString()]);
        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/cancel-pending-move-in')->assertStatus(409);
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'active']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
    }

    public function test_pending_move_in_cancellation_keeps_room_occupied_for_another_rental(): void
    {
        $owner = $this->user('landlord', 'cancel-shared-owner@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'CANCEL-SHARED', 'room_type' => 'double', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $pending = $this->rental($owner, $room, ['status' => 'move_in_pending']);
        $other = $this->rental($owner, $room, ['status' => 'active', 'tenant_full_name' => 'Existing tenant']);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$pending->id.'/cancel-pending-move-in')->assertOk();
        $this->assertDatabaseHas('rentals', ['id' => $other->id, 'status' => 'active']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
    }

    public function test_landlord_can_delete_tenant_without_payment_history(): void
    {
        $owner = $this->user('landlord', 'empty-tenant-delete-owner@example.test');
        $tenant = $this->user('tenant', 'empty-tenant-delete@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'EMPTY-DEL', 'room_type' => 'single', 'monthly_rent' => 2000, 'status' => 'under_maintenance']);
        $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'cancelled']);

        $this->actingAs($owner)->deleteJson('/api/landlord/tenants/'.$tenant->id)->assertOk();
        $this->assertNotNull($tenant->fresh()->deleted_at);
        $this->assertDatabaseMissing('payments', ['payer_user_id' => $tenant->id]);
    }

    public function test_landlord_can_archive_cancelled_rental_without_linked_tenant_user_into_own_trash(): void
    {
        $owner = $this->user('landlord', 'cancelled-rental-owner@example.test');
        $other = $this->user('landlord', 'cancelled-rental-other@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'CANCELLED-1', 'room_type' => 'single', 'monthly_rent' => 2000, 'status' => 'available']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => null, 'tenant_full_name' => 'Cancelled Applicant', 'status' => 'cancelled']);

        $this->actingAs($owner)->deleteJson('/api/landlord/rentals/'.$rental->id)->assertOk();
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'tenant_user_id' => null, 'status' => 'cancelled']);
        $this->assertNotNull($rental->fresh()->archived_at);
        $this->assertDatabaseHas('archive_records', ['owner_user_id' => $owner->id, 'record_type' => 'rental', 'record_id' => (string) $rental->id, 'status' => 'archived']);
        $this->actingAs($owner)->getJson('/api/landlord/trash')->assertOk()->assertJsonFragment(['id' => (string) $rental->id, 'type' => 'rental']);
        $this->actingAs($other)->getJson('/api/landlord/trash')->assertOk()->assertJsonMissing(['id' => (string) $rental->id]);
        $this->actingAs($other)->deleteJson('/api/landlord/rentals/'.$rental->id)->assertNotFound();
        $this->assertNotNull($rental->fresh()->archived_at);
    }

    public function test_landlord_cannot_delete_tenant_with_active_rental_through_direct_api(): void
    {
        $owner = $this->user('landlord', 'active-delete-owner@example.test');
        $tenant = $this->user('tenant', 'active-delete-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'ACTIVE-DEL', 'room_type' => 'single', 'monthly_rent' => 2500, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active']);

        $this->actingAs($owner)->deleteJson('/api/landlord/tenants/'.$tenant->id)->assertUnprocessable()->assertJsonValidationErrors('tenant');
        $this->assertNull($tenant->fresh()->deleted_at);
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'active', 'tenant_user_id' => $tenant->id]);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
    }

    public function test_landlord_rentals_payload_includes_deleted_at_for_tombstoned_tenant_filter(): void
    {
        $owner = $this->user('landlord', 'tombstone-list-owner@example.test');
        $tenant = $this->user('tenant', 'tombstone-list-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'TOMB-LIST', 'room_type' => 'single', 'monthly_rent' => 2500, 'status' => 'under_maintenance']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'ended']);
        $tenant->update(['status' => 'deactivated', 'deleted_at' => now()]);

        $this->actingAs($owner)->getJson('/api/landlord/rentals?per_page=100')
            ->assertOk()
            ->assertJsonPath('data.0.id', $rental->id)
            ->assertJsonPath('data.0.tenant.id', $tenant->id)
            ->assertJsonPath('data.0.tenant.deleted_at', $tenant->fresh()->deleted_at->toJSON());
    }

    public function test_landlord_can_only_delete_their_own_authenticated_account_and_history_remains(): void
    {
        $landlord = $this->user('landlord', 'self-delete-owner@example.test');
        $room = Room::create(['landlord_id' => $landlord->id, 'room_number' => 'SELF-DEL', 'room_type' => 'single', 'monthly_rent' => 2500, 'status' => 'available']);
        $rental = $this->rental($landlord, $room);
        $payment = Payment::create(['rental_id' => $rental->id, 'payment_type' => 'rent', 'amount' => 2500, 'method' => 'cash', 'status' => 'verified', 'paid_at' => now(), 'verified_by' => $landlord->id, 'verified_at' => now()]);

        $this->actingAs($landlord)->deleteJson('/api/landlord/account', ['confirmation' => 'DELETE', 'password' => 'wrong-password'])->assertForbidden();
        $this->assertNull($landlord->fresh()->deleted_at);
        $this->actingAs($landlord)->deleteJson('/api/landlord/account', ['confirmation' => 'DELETE', 'password' => 'secure-password-123'])->assertOk();

        $this->assertNotNull($landlord->fresh()->deleted_at);
        $this->assertDatabaseHas('rentals', ['id' => $rental->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id]);
        $this->assertDatabaseHas('archive_records', ['record_type' => 'landlord_account', 'record_id' => (string) $landlord->id]);
    }

    public function test_another_landlord_cannot_delete_a_tenant_with_an_active_rental(): void
    {
        $owner = $this->user('landlord', 'delete-owner@example.test');
        $other = $this->user('landlord', 'delete-other@example.test');
        $tenant = $this->user('tenant', 'protected-tenant@example.test');
        $room = Room::create(['landlord_id' => $other->id, 'room_number' => 'OWNED-ELSEWHERE', 'room_type' => 'single', 'monthly_rent' => 2500, 'status' => 'occupied']);
        $this->rental($other, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active']);

        $this->actingAs($owner)->deleteJson('/api/landlord/tenants/'.$tenant->id)->assertNotFound();
        $this->assertNull($tenant->fresh()->deleted_at);
        $this->assertSame('active', $tenant->fresh()->status);
    }

    public function test_tenant_registration_validates_invitation_without_landlord_requirements(): void
    {
        $owner = $this->user('landlord', 'requirements-owner@example.test');
        $otherOwner = $this->user('landlord', 'requirements-other@example.test');
        $this->actingAs($owner)->putJson('/api/landlord/requirements', ['requirements' => ['Must be 18 years old', 'Can provide valid identification']])->assertOk();
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'REQ-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $rental = $this->rental($owner, $room, ['tenant_full_name' => 'Applicant Tenant', 'tenant_gender' => 'Female', 'tenant_contact_number' => '09170000000', 'tenant_email' => 'requirements-applicant@gmail.com', 'tenant_address' => 'Manila', 'emergency_contact_name' => null, 'emergency_contact_number' => null]);
        $code = Str::upper(Str::random(5));
        TenantInvitation::create(['rental_id' => $rental->id, 'lease_id' => null, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addDay()]);

        $this->postJson('/api/auth/invitation/validate', ['invitation_code' => $code])->assertOk()->assertExactJson(['valid' => true, 'message' => 'Correct invitation code.']);
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [
            'invitation_code' => $code, 'full_name' => 'Applicant Tenant', 'gender' => 'Female', 'contact_number' => '09170000000', 'address' => 'Manila',
            'emergency_contact_name' => 'Tenant Contact', 'emergency_contact_number' => '09170000001', 'username' => 'requirements-applicant', 'email' => 'requirements-applicant@gmail.com',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
        ])->assertCreated();
        $this->assertDatabaseCount('tenant_requirement_submissions', 0);
        $this->assertSame(2, count($this->actingAs($owner)->getJson('/api/landlord/requirements')->assertOk()->json('requirements')));
        $this->assertSame(0, $this->actingAs($otherOwner)->getJson('/api/landlord/requirements')->assertOk()->json('submissions.total'));
    }

    public function test_moved_out_tenant_can_reactivate_through_a_new_invitation_without_losing_history(): void
    {
        $owner = $this->user('landlord', 'return-owner@example.test');
        $tenant = $this->user('tenant', 'return-tenant@gmail.com');
        $tenant->update(['status' => 'deactivated']);
        $oldRoom = Room::create(['landlord_id' => $owner->id, 'room_number' => 'OLD', 'room_type' => 'single', 'monthly_rent' => 7000, 'status' => 'available']);
        $this->rental($owner, $oldRoom, ['tenant_user_id' => $tenant->id, 'status' => 'ended', 'actual_move_out_date' => now()->subDay()->toDateString()]);
        $newRoom = Room::create(['landlord_id' => $owner->id, 'room_number' => 'NEW', 'room_type' => 'single', 'monthly_rent' => 8000, 'status' => 'available']);
        $newRental = $this->rental($owner, $newRoom, ['tenant_full_name' => 'Tenant One', 'tenant_gender' => 'Male', 'tenant_email' => 'return-tenant@gmail.com']);
        $code = Str::upper(Str::random(5));
        TenantInvitation::create(['rental_id' => $newRental->id, 'lease_id' => null, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addDay()]);

        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [
            'invitation_code' => $code, 'full_name' => 'Tenant One', 'gender' => 'Male', 'contact_number' => '09170000000', 'address' => 'Manila',
            'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09170000001', 'username' => 'return-tenant', 'email' => 'return-tenant@gmail.com',
            'password' => 'new-secure-password-123', 'password_confirmation' => 'new-secure-password-123',
        ])->assertCreated()->assertJsonPath('user.id', $tenant->id);

        $this->assertDatabaseHas('users', ['id' => $tenant->id, 'status' => 'active']);
        $this->assertDatabaseHas('rentals', ['id' => $newRental->id, 'tenant_user_id' => $tenant->id, 'status' => 'move_in_pending']);
        $this->assertDatabaseHas('rentals', ['tenant_user_id' => $tenant->id, 'status' => 'ended']);
    }

    public function test_landlord_can_only_access_own_rooms_and_marketplace_is_not_active(): void
    {
        $owner = $this->user('landlord', 'owner1@example.test');
        $other = $this->user('landlord', 'owner2@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'B1', 'room_type' => 'double', 'monthly_rent' => 12000, 'status' => 'available']);
        $this->actingAs($other)->getJson('/api/landlord/rooms/'.$room->id)->assertNotFound();
        $this->getJson('/api/listings')->assertNotFound();
    }

    public function test_administrator_summary_does_not_expose_tenant_or_payment_details(): void
    {
        $admin = $this->user('administrator', 'admin-summary@example.test');
        $owner = $this->user('landlord', 'summary-owner@example.test');
        $tenant = $this->user('tenant', 'private-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'PRIV-1', 'room_type' => 'single', 'monthly_rent' => 5000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'tenant_full_name' => 'Private Tenant', 'tenant_address' => 'Private address']);
        Payment::create(['lease_id' => null, 'rental_id' => $rental->id, 'payment_type' => 'advance', 'payer_user_id' => $tenant->id, 'amount' => 5000, 'method' => 'cash', 'status' => 'verified', 'paid_at' => now()]);

        $this->actingAs($admin)->getJson('/api/admin/landlords')->assertOk()->assertJsonPath('data.0.active_tenant_count', 1)->assertJsonMissing(['name' => 'Private Tenant'])->assertJsonMissing(['email' => 'private-tenant@example.test']);
        $this->actingAs($admin)->getJson('/api/admin/landlords?q=%20lAn%20')->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($admin)->getJson('/api/admin/landlords?q=lord')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($admin)->getJson('/api/admin/dashboard')->assertOk()
            ->assertJsonPath('metrics.landlords', 1)->assertJsonPath('metrics.tenants', 1)
            ->assertJsonPath('metrics.active_landlords', 1)->assertJsonPath('metrics.inactive_landlords', 0)
            ->assertJsonPath('distribution.tenants', 1)->assertJsonMissingPath('metrics.platform_activity_last_30_days');
        $this->actingAs($admin)->getJson('/api/admin/tenants?q=%20tEn%20&per_page=1')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $tenant->id);
        $this->actingAs($admin)->getJson('/api/admin/tenants?q=enant&per_page=1')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($tenant)->getJson('/api/admin/tenants')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/admin/payments')->assertNotFound();
    }

    public function test_administrator_can_view_tenant_registration_record_without_financial_or_secret_fields(): void
    {
        $admin = $this->user('administrator', 'admin-tenant-record@example.test');
        $owner = $this->user('landlord', 'admin-tenant-record-owner@example.test');
        $owner->update(['name' => 'Registration Landlord', 'username' => 'registration-landlord']);
        $tenant = $this->user('tenant', 'admin-tenant-record-tenant@example.test');
        $tenant->update(['name' => 'Current Profile Name', 'username' => 'tenant-record-user']);
        TenantProfile::create([
            'user_id' => $tenant->id, 'full_name' => 'Current Profile Name', 'gender' => 'Female',
            'contact_number' => '09171112222', 'address' => 'Current tenant address',
            'emergency_contact_name' => 'Current emergency contact', 'emergency_contact_number' => '09173334444',
        ]);
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'ADMIN-ROOM-7', 'room_type' => 'double', 'monthly_rent' => 99999, 'status' => 'available']);
        $this->rental($owner, $room, [
            'tenant_user_id' => $tenant->id, 'tenant_full_name' => 'Landlord Registration Name', 'tenant_gender' => 'Male',
            'tenant_contact_number' => '09175556666', 'tenant_email' => 'registered-at-landlord@gmail.com',
            'tenant_address' => 'Address entered by landlord', 'emergency_contact_name' => 'Landlord Emergency',
            'emergency_contact_number' => '09177778888', 'status' => 'ended',
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/tenants/'.$tenant->id.'/registration-record')
            ->assertOk()
            ->assertJsonPath('account.id', $tenant->id)
            ->assertJsonPath('account.username', 'tenant-record-user')
            ->assertJsonPath('account.email', 'admin-tenant-record-tenant@example.test')
            ->assertJsonPath('account.status', 'active')
            ->assertJsonPath('registrations.0.registration_details.full_name', 'Landlord Registration Name')
            ->assertJsonPath('registrations.0.registration_details.contact_number', '09175556666')
            ->assertJsonPath('registrations.0.registration_details.address', 'Address entered by landlord')
            ->assertJsonPath('registrations.0.registration_details.emergency_contact_name', 'Landlord Emergency')
            ->assertJsonPath('registrations.0.landlord.name', 'Registration Landlord')
            ->assertJsonPath('registrations.0.room.number', 'ADMIN-ROOM-7')
            ->assertJsonPath('registrations.0.status', 'ended');

        $keys = [];
        $payload = $response->json();
        array_walk_recursive($payload, function ($value, $key) use (&$keys) { $keys[] = (string) $key; });
        $this->assertSame([], array_values(array_intersect($keys, [
            'password', 'password_hash', 'remember_token', 'code_hash', 'invitation_code',
            'monthly_rent', 'advance_required', 'security_deposit_required', 'payments', 'advance', 'deposit',
        ])));
        $this->assertDatabaseHas('activity_logs', [
            'actor_user_id' => $admin->id,
            'action' => 'admin.tenant_registration_viewed',
            'record_type' => 'tenant',
            'record_id' => (string) $tenant->id,
        ]);
    }

    public function test_only_administrators_can_view_tenant_registration_records(): void
    {
        $owner = $this->user('landlord', 'admin-record-access-owner@example.test');
        $tenant = $this->user('tenant', 'admin-record-access-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'ADMIN-ACCESS-1', 'room_type' => 'single', 'monthly_rent' => 5000, 'status' => 'available']);
        $this->rental($owner, $room, ['tenant_user_id' => $tenant->id]);
        $path = '/api/admin/tenants/'.$tenant->id.'/registration-record';

        $this->actingAs($owner)->getJson($path)->assertForbidden();
        $this->actingAs($tenant)->getJson($path)->assertForbidden();
    }

    public function test_announcements_and_concerns_are_recipient_and_owner_scoped(): void
    {
        $owner = $this->user('landlord', 'communications-owner@example.test');
        $tenant = $this->user('tenant', 'communications-tenant@example.test');
        $otherTenant = $this->user('tenant', 'communications-other@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'COMM-1', 'room_type' => 'single', 'monthly_rent' => 6000, 'status' => 'occupied']);
        $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active']);

        $notice = $this->actingAs($owner)->postJson('/api/landlord/announcements', ['title' => 'Water service update', 'body' => 'Water is off from 1 PM to 2 PM.', 'status' => 'published'])->assertCreated()->json('announcement');
        $this->actingAs($tenant)->getJson('/api/tenant/announcements')->assertOk()->assertJsonPath('data.0.id', $notice['id']);
        $this->actingAs($otherTenant)->getJson('/api/tenant/announcements')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($tenant)->postJson('/api/tenant/announcements/'.$notice['id'].'/read')->assertOk();
        $this->assertNotNull(AnnouncementRecipient::where('announcement_id', $notice['id'])->where('user_id', $tenant->id)->value('read_at'));
        $otherOwner = $this->user('landlord', 'other-announcement-owner@example.test');
        $this->actingAs($otherOwner)->deleteJson('/api/landlord/announcements/'.$notice['id'])->assertNotFound();
        $this->actingAs($owner)->deleteJson('/api/landlord/announcements/'.$notice['id'])->assertOk()->assertJsonPath('message', 'Deleted successfully.');
        $this->assertSoftDeleted('announcements', ['id' => $notice['id']]);

        $concern = $this->actingAs($tenant)->postJson('/api/tenant/concerns', ['subject' => 'Request a rent receipt', 'description' => "Please share the receipt for last month's payment."])->assertCreated()->json('concern');
        $this->actingAs($owner)->getJson('/api/landlord/dashboard')->assertOk()
            ->assertJsonPath('new_concerns.0.id', $concern['id'])
            ->assertJsonPath('new_concerns.0.subject', 'Request a rent receipt')
            ->assertJsonPath('new_concerns.0.tenant.name', $tenant->name)
            ->assertJsonPath('new_concerns.0.rental.room.room_number', 'COMM-1');
        $this->actingAs($otherOwner)->getJson('/api/landlord/dashboard')->assertOk()->assertJsonCount(0, 'new_concerns');
        $this->actingAs($otherTenant)->getJson('/api/tenant/concerns')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($owner)->patchJson('/api/landlord/concerns/'.$concern['id'], ['status' => 'pending', 'landlord_response' => 'I will send it today.'])->assertOk();
        $this->actingAs($owner)->getJson('/api/landlord/dashboard')->assertOk()->assertJsonCount(0, 'new_concerns');
        $this->actingAs($owner)->getJson('/api/landlord/concerns')->assertOk()
            ->assertJsonPath('data.0.id', $concern['id'])
            ->assertJsonPath('data.0.landlord_response', 'I will send it today.');
        $this->actingAs($tenant)->getJson('/api/tenant/concerns')->assertOk()->assertJsonPath('data.0.status', 'pending');
        $this->actingAs($owner)->patchJson('/api/landlord/concerns/'.$concern['id'], ['status' => 'resolved'])->assertOk();
        $this->actingAs($owner)->getJson('/api/landlord/concerns')->assertOk()->assertJsonPath('data.0.status', 'resolved');
        $this->actingAs($tenant)->getJson('/api/tenant/concerns')->assertOk()->assertJsonPath('data.0.status', 'resolved');
        $this->actingAs($owner)->deleteJson('/api/landlord/concerns/'.$concern['id'])->assertOk();
        $this->assertSoftDeleted('tenant_concerns', ['id' => $concern['id']]);
        $this->actingAs($owner)->getJson('/api/landlord/concerns')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($otherOwner)->getJson('/api/landlord/trash')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($owner)->getJson('/api/landlord/trash')->assertOk()
            ->assertJsonFragment(['type' => 'tenant_concern', 'can_permanently_delete' => false]);
        $this->actingAs($otherOwner)->postJson('/api/landlord/trash/tenant_concern/'.$concern['id'].'/restore')->assertNotFound();
        $this->actingAs($owner)->postJson('/api/landlord/trash/tenant_concern/'.$concern['id'].'/restore')->assertOk();
        $this->actingAs($owner)->getJson('/api/landlord/concerns')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.landlord_response', 'I will send it today.');
        $this->assertDatabaseCount('tenant_concerns', 1);
    }

    public function test_manual_move_in_rejects_invalid_activation_and_move_out_preserves_history(): void
    {
        $owner = $this->user('landlord', 'moves-owner@example.test');
        $tenant = $this->user('tenant', 'moves-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'MOVE-1', 'room_type' => 'single', 'monthly_rent' => 7500, 'status' => 'available']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'security_deposit_required' => 2000, 'actual_move_in_date' => now()->subMonth()->toDateString()]);
        AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 0]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 2000]);

        SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => 2000, 'status' => 'verified', 'recorded_by' => $owner->id]);
        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-in', ['actual_move_in_date' => now()->toDateString()])->assertStatus(409);
        $this->actingAs($owner)->patchJson('/api/landlord/rooms/'.$room->id.'/status', ['status' => 'available'])->assertUnprocessable();

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$rental->id.'/move-out', [
            'actual_move_out_date' => now()->toDateString(), 'inspection_details' => ['condition' => 'Good'],
            'deductions' => [['category' => 'Cleaning', 'reason' => 'Extra cleaning required', 'amount' => 300]],
        ])->assertOk();
        $this->assertDatabaseHas('rentals', ['id' => $rental->id, 'status' => 'ended']);
        $this->assertDatabaseHas('users', ['id' => $tenant->id, 'status' => 'deactivated']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'under_maintenance']);
        $this->assertDatabaseHas('deposit_deductions', ['security_deposit_id' => $deposit->id, 'amount' => '300.00']);
        $this->assertDatabaseHas('security_deposit_transactions', ['security_deposit_id' => $deposit->id, 'transaction_type' => 'refund', 'amount' => '1700.00']);
        $settlement = MoveInOutRecord::where('rental_id', $rental->id)->where('event_type', 'move_out')->firstOrFail()->inspection_details['financial_settlement'];
        $this->assertSame('2000.00', $settlement['original_security_deposit_amount']);
        $this->assertSame('300.00', $settlement['total_deductions']);
        $this->assertSame('1700.00', $settlement['remaining_refund']);
        $this->assertSame([
            'category' => 'Cleaning', 'reason' => 'Extra cleaning required', 'amount' => '300.00',
            'advance_used' => '0.00', 'security_deposit_used' => '300.00',
        ], $settlement['deduction_breakdown'][0]);
        $this->actingAs($owner)->patchJson('/api/landlord/rooms/'.$room->id.'/status', ['status' => 'available'])->assertOk();
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'available']);
    }

    public function test_saved_system_date_controls_rental_creation_and_registration_move_in_date(): void
    {
        $this->travelTo(Carbon::parse('2026-11-22 12:00:00', 'Asia/Manila'));
        $owner = $this->user('landlord', 'effective-date-owner@example.test');
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-10-15'])->assertOk()->assertJsonPath('date', '2026-10-15');
        $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->assertJsonPath('system_date', '2026-10-15');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'EFFECTIVE-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'available']);
        $created = $this->actingAs($owner)->postJson('/api/landlord/rentals', [
            'room_id' => $room->id, 'tenant_full_name' => 'Effective Date Tenant', 'tenant_gender' => 'Female',
            'tenant_contact_number' => '09171112222', 'tenant_address' => 'Manila',
            'covered_bills' => ['advance_deposit', 'regular_monthly'], 'amount_received' => 9000,
            'payment_method' => 'cash', 'planned_move_in_date' => '2026-10-15 00:00:00',
        ])->assertCreated();
        $this->assertDatabaseHas('rentals', ['id' => $created->json('rental.id'), 'planned_move_in_date' => '2026-10-15 00:00:00']);
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/register/tenant', [
            'invitation_code' => $created->json('invitation_code'), 'full_name' => 'Effective Date Tenant', 'gender' => 'Female',
            'contact_number' => '09171112222', 'address' => 'Manila', 'emergency_contact_name' => 'Emergency',
            'emergency_contact_number' => '09173334444', 'username' => 'effective-date-tenant', 'email' => 'effective-date@gmail.com',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
        ])->assertCreated();
        $this->assertDatabaseHas('rentals', ['id' => $created->json('rental.id'), 'status' => 'active', 'actual_move_in_date' => '2026-10-15 00:00:00']);
        $this->assertDatabaseHas('move_in_out_records', ['rental_id' => $created->json('rental.id'), 'event_type' => 'move_in', 'event_date' => '2026-10-15 00:00:00']);
        $this->assertDatabaseHas('payments', ['rental_id' => $created->json('rental.id'), 'payment_type' => 'initial_payment', 'status' => 'verified']);

        app(RentFlowSystemDate::class)->save('2026-11-01', $owner->id);
        $this->assertDatabaseHas('rentals', ['id' => $created->json('rental.id'), 'actual_move_in_date' => '2026-10-15 00:00:00']);
        $this->assertDatabaseHas('move_in_out_records', ['rental_id' => $created->json('rental.id'), 'event_type' => 'move_in', 'event_date' => '2026-10-15 00:00:00']);
    }

    public function test_all_pending_rental_cancellations_record_saved_move_out_date_and_preserve_history(): void
    {
        $this->travelTo(Carbon::parse('2026-11-22 12:00:00', 'Asia/Manila'));
        app(RentFlowSystemDate::class)->save('2026-10-15', null);
        $owner = $this->user('landlord', 'cancel-date-owner@example.test');
        $firstTenant = $this->user('tenant', 'cancel-date-first@example.test');
        $secondTenant = $this->user('tenant', 'cancel-date-second@example.test');
        $activeTenant = $this->user('tenant', 'cancel-date-active@example.test');
        $firstRoom = Room::create(['landlord_id' => $owner->id, 'room_number' => 'CANCEL-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $secondRoom = Room::create(['landlord_id' => $owner->id, 'room_number' => 'CANCEL-2', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $first = $this->rental($owner, $firstRoom, ['tenant_user_id' => $firstTenant->id, 'status' => 'move_in_pending']);
        $second = $this->rental($owner, $secondRoom, ['status' => 'invitation_pending']);
        $active = $this->rental($owner, $secondRoom, ['tenant_user_id' => $activeTenant->id, 'status' => 'active', 'actual_move_in_date' => '2026-09-15']);
        $firstCharge = RentCharge::create(['rental_id' => $first->id, 'billing_month' => '2026-10', 'due_date' => '2026-10-15', 'amount' => 3000, 'status' => 'unpaid']);
        $secondCharge = RentCharge::create(['rental_id' => $second->id, 'billing_month' => '2026-10', 'due_date' => '2026-10-15', 'amount' => 3000, 'status' => 'unpaid']);
        $code = Str::upper(Str::random(5));
        $invitation = TenantInvitation::create(['rental_id' => $second->id, 'created_by' => $owner->id, 'code_hash' => hash('sha256', $code)]);

        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$first->id.'/cancel-pending-move-in')->assertOk();
        $this->actingAs($owner)->deleteJson('/api/landlord/rentals/'.$second->id.'/invitation')->assertOk();
        $this->assertSame('cancelled', $first->fresh()->status);
        $this->assertSame('2026-10-15', $first->fresh()->actual_move_out_date->toDateString());
        $this->assertSame('cancelled', $second->fresh()->status);
        $this->assertSame('2026-10-15', $second->fresh()->actual_move_out_date->toDateString());
        $this->assertDatabaseHas('move_in_out_records', ['rental_id' => $first->id, 'event_type' => 'move_out', 'event_date' => '2026-10-15 00:00:00']);
        $this->assertDatabaseHas('move_in_out_records', ['rental_id' => $second->id, 'event_type' => 'move_out', 'event_date' => '2026-10-15 00:00:00']);
        $this->assertSame(2, MoveInOutRecord::whereIn('rental_id', [$first->id, $second->id])->where('event_type', 'move_out')->count());
        $this->assertNotNull($invitation->fresh()->revoked_at);
        $this->assertDatabaseHas('rooms', ['id' => $firstRoom->id, 'status' => 'available']);
        $this->assertDatabaseHas('rooms', ['id' => $secondRoom->id, 'status' => 'occupied']);
        $this->assertDatabaseHas('rent_charges', ['id' => $firstCharge->id, 'status' => 'unpaid']);
        $this->assertDatabaseHas('rent_charges', ['id' => $secondCharge->id, 'status' => 'unpaid']);
        $this->assertDatabaseHas('rentals', ['id' => $active->id, 'status' => 'active', 'actual_move_out_date' => null]);
        $this->assertDatabaseHas('users', ['id' => $firstTenant->id, 'status' => 'active', 'deleted_at' => null]);
        $this->assertDatabaseHas('users', ['id' => $secondTenant->id, 'status' => 'active', 'deleted_at' => null]);
        $this->actingAs($owner)->postJson('/api/landlord/rentals/'.$first->id.'/cancel-pending-move-in')->assertStatus(409);
        $this->assertSame(1, MoveInOutRecord::where('rental_id', $first->id)->where('event_type', 'move_out')->count());
    }

    public function test_verified_payment_settles_full_rent_charge_and_is_owner_scoped(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-11-20 00:10:00', 'Asia/Manila'));
        $owner = $this->user('landlord', 'payments-owner@example.test');
        $tenant = $this->user('tenant', 'payments-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'C1', 'room_type' => 'single', 'monthly_rent' => 9000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active']);
        $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-21', 'amount' => 9000, 'status' => 'unpaid']);
        Artisan::call('rentflow:schedule:run');
        $reminder = $tenant->notifications()->where('data->rent_charge_id', $charge->id)->firstOrFail();
        $this->assertSame('day_before', $reminder->data['reminder_stage']);
        $this->actingAs($tenant)->post('/api/tenant/payments', [
            'payment_type' => 'rent', 'rent_charge_id' => $charge->id, 'amount' => 8999, 'method' => 'gcash',
            'paid_at' => now()->toDateTimeString(), 'receipt' => UploadedFile::fake()->create('partial.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertEmpty($tenant->notifications()->whereKey($reminder->id)->firstOrFail()->data['resolved_at'] ?? null);
        $this->actingAs($tenant)->post('/api/tenant/payments', [
            'payment_type' => 'rent', 'rent_charge_id' => $charge->id, 'amount' => 9000, 'method' => 'gcash',
            'reference_number' => 'GCASH-REF', 'paid_at' => now()->toDateTimeString(), 'receipt' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $payment = Payment::where('rental_id', $rental->id)->firstOrFail();
        $this->assertDatabaseHas('payment_submissions', ['payment_id' => $payment->id, 'submitted_by' => $tenant->id]);
        $this->assertEmpty($tenant->notifications()->whereKey($reminder->id)->firstOrFail()->data['resolved_at'] ?? null);
        $this->actingAs($tenant)->postJson('/api/notifications/'.$reminder->id.'/read')->assertOk();
        $readReminder = $tenant->notifications()->whereKey($reminder->id)->firstOrFail();
        $this->assertNotEmpty($readReminder->read_at);
        $this->assertEmpty($readReminder->data['resolved_at'] ?? null);
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'active_reminders')->assertJsonPath('active_reminders.0.id', $reminder->id);
        $this->actingAs($tenant)->post('/api/tenant/payments', [
            'payment_type' => 'rent', 'rent_charge_id' => $charge->id, 'amount' => 9000, 'method' => 'gcash',
            'paid_at' => now()->toDateTimeString(), 'receipt' => UploadedFile::fake()->create('duplicate.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(409);
        $this->actingAs($owner)->postJson('/api/landlord/payments/'.$payment->id.'/decision', ['decision' => 'verified'])->assertOk();
        $this->assertDatabaseHas('rent_charges', ['id' => $charge->id, 'status' => 'paid']);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'verified']);
        $this->assertNotEmpty($tenant->notifications()->whereKey($reminder->id)->firstOrFail()->data['resolved_at']);
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonCount(0, 'active_reminders');
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonFragment(['id' => $reminder->id])->assertJsonPath('unread_count', 1);
        $this->actingAs($tenant)->postJson('/api/notifications/'.$reminder->id.'/read')->assertOk();
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonFragment(['id' => $reminder->id]);
    }

    public function test_cash_bundle_records_one_payment_and_allocates_each_selected_category(): void
    {
        $owner = $this->user('landlord', 'bundle-owner@example.test');
        $tenant = $this->user('tenant', 'bundle-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'BUNDLE-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'advance_required' => 1000, 'security_deposit_required' => 2000]);
        $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => now()->format('Y-m'), 'due_date' => now()->toDateString(), 'amount' => 3000, 'status' => 'unpaid']);
        $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 1000]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 2000]);

        $this->actingAs($owner)->postJson('/api/landlord/payments/cash-bundle', [
            'categories' => ['rent', 'advance', 'security_deposit'], 'rental_id' => $rental->id,
            'rent_charge_id' => $charge->id, 'amount' => 6000, 'paid_at' => now()->toDateString(),
        ])->assertCreated();

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('rental_payment_allocations', 3);
        $this->assertDatabaseHas('payments', ['rental_id' => $rental->id, 'payment_type' => 'initial_payment', 'amount' => '6000.00', 'status' => 'verified']);
        $this->assertDatabaseHas('rent_charges', ['id' => $charge->id, 'status' => 'paid']);
        $this->assertDatabaseHas('advance_payment_transactions', ['advance_payment_id' => $advance->id, 'transaction_type' => 'received', 'amount' => '1000.00']);
        $this->assertDatabaseHas('security_deposit_transactions', ['security_deposit_id' => $deposit->id, 'transaction_type' => 'received', 'amount' => '2000.00']);
    }

    public function test_standalone_cash_payment_categories_store_received_date_and_correct_ledgers(): void
    {
        $owner = $this->user('landlord', 'standalone-cash-owner@example.test');
        $receivedAt = now('Asia/Manila')->subDays(2)->startOfDay();
        $categories = [
            ['payment_type' => 'advance', 'amount' => 1000],
            ['payment_type' => 'security_deposit', 'amount' => 2000],
            ['payment_type' => 'rent', 'amount' => 3000],
        ];

        foreach ($categories as $index => $category) {
            [, $rental, $charge, $advance, $deposit] = $this->makeBundleRental($owner, "standalone-cash-{$index}@example.test", "CASH-SINGLE-{$index}");
            $payload = [
                'payment_type' => $category['payment_type'], 'rental_id' => $rental->id,
                'amount' => $category['amount'], 'paid_at' => $receivedAt->toDateTimeString(),
            ];
            if ($category['payment_type'] === 'rent') $payload['rent_charge_id'] = $charge->id;

            $paymentId = $this->actingAs($owner)->postJson('/api/landlord/payments/cash', $payload)
                ->assertCreated()->json('payment.id');
            $payment = Payment::findOrFail($paymentId);
            $this->assertSame($category['payment_type'], $payment->payment_type);
            $this->assertSame($receivedAt->toDateTimeString(), $payment->paid_at->toDateTimeString());
            $this->assertSame($category['payment_type'] === 'advance', DB::table('advance_payment_transactions')->where('advance_payment_id', $advance->id)->where('payment_id', $paymentId)->exists());
            $this->assertSame($category['payment_type'] === 'security_deposit', DB::table('security_deposit_transactions')->where('security_deposit_id', $deposit->id)->where('payment_id', $paymentId)->exists());
            $this->assertSame($category['payment_type'] === 'rent' ? 'paid' : 'unpaid', $charge->fresh()->status);
        }
    }

    public function test_payment_submission_receipt_is_inline_and_private_to_payer_and_rental_owner(): void
    {
        Storage::fake('local');
        $owner = $this->user('landlord', 'receipt-owner@example.test');
        $otherLandlord = $this->user('landlord', 'receipt-other@example.test');
        $tenant = $this->user('tenant', 'receipt-tenant@example.test');
        $otherTenant = $this->user('tenant', 'receipt-other-tenant@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'RECEIPT-1', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active']);
        $payment = Payment::create([
            'rental_id' => $rental->id, 'payer_user_id' => $tenant->id, 'payment_type' => 'rent',
            'amount' => 3000, 'method' => 'gcash', 'reference_number' => 'RCPT-001',
            'status' => 'pending_verification', 'paid_at' => now(),
        ]);
        $path = "payment-submissions/{$owner->id}/{$payment->id}/receipt.pdf";
        Storage::disk('local')->put($path, '%PDF-1.4 test receipt');
        PaymentSubmission::create([
            'payment_id' => $payment->id, 'submitted_by' => $tenant->id, 'reference_number' => 'RCPT-001',
            'receipt_path' => $path, 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => Storage::disk('local')->size($path), 'submitted_at' => now(),
        ]);

        $url = '/api/files/payment-submissions/'.$payment->id;
        $this->actingAs($owner)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=receipt.pdf');
        $this->actingAs($tenant)->get($url)->assertOk();
        $this->actingAs($otherLandlord)->get($url)->assertNotFound();
        $this->actingAs($otherTenant)->get($url)->assertNotFound();
        $this->actingAs($this->user('administrator', 'receipt-admin@example.test'))->get($url)->assertNotFound();
    }

    public function test_tenant_bundle_accepts_each_payment_category_combination_and_posts_exact_allocations(): void
    {
        Storage::fake('local');
        $owner = $this->user('landlord', 'category-combinations-owner@example.test');
        $combinations = [
            ['advance'], ['security_deposit'], ['advance', 'security_deposit'],
            ['rent'], ['rent', 'advance'], ['rent', 'security_deposit'],
            ['rent', 'advance', 'security_deposit'],
        ];

        foreach ($combinations as $index => $categories) {
            [$tenant, $rental, $charge, $advance, $deposit] = $this->makeBundleRental($owner, "category-combination-{$index}@example.test", "TEN-BUNDLE-{$index}");
            $amounts = ['rent' => 3000, 'advance' => 1000, 'security_deposit' => 2000];
            $expectedAmount = array_sum(array_intersect_key($amounts, array_flip($categories)));
            $payload = [
                'categories' => $categories, 'rental_id' => $rental->id,
                'amount' => $expectedAmount, 'method' => 'gcash', 'reference_number' => 'SAME-REFERENCE',
                'paid_at' => now()->subDay()->toDateTimeString(),
                'receipt' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
            ];
            if (in_array('rent', $categories, true)) $payload['rent_charge_id'] = $charge->id;

            $response = $this->actingAs($tenant)->post('/api/tenant/payments/bundle', $payload, ['Accept' => 'application/json'])
                ->assertCreated();
            $paymentId = $response->json('payment.id');
            $allocations = DB::table('rental_payment_allocations')->where('payment_id', $paymentId)->get();
            $this->assertCount(count($categories), $allocations);
            $this->assertSame($expectedAmount, (int) $allocations->sum('amount'));
            foreach ($categories as $category) {
                $this->assertDatabaseHas('rental_payment_allocations', [
                    'payment_id' => $paymentId, 'category' => $category, 'amount' => $amounts[$category],
                ]);
            }

            $this->actingAs($owner)->postJson('/api/landlord/payments/'.$paymentId.'/decision', ['decision' => 'verified'])->assertOk();
            $this->assertSame(in_array('advance', $categories, true), DB::table('advance_payment_transactions')->where('advance_payment_id', $advance->id)->where('transaction_type', 'received')->exists());
            $this->assertSame(in_array('security_deposit', $categories, true), DB::table('security_deposit_transactions')->where('security_deposit_id', $deposit->id)->where('transaction_type', 'received')->exists());
            $this->assertSame(in_array('rent', $categories, true) ? 'paid' : 'unpaid', $charge->fresh()->status);
        }
    }

    public function test_landlord_cash_bundle_accepts_every_category_combination_and_uses_received_date(): void
    {
        $owner = $this->user('landlord', 'cash-category-combinations-owner@example.test');
        $combinations = [
            ['advance'], ['security_deposit'], ['advance', 'security_deposit'],
            ['rent'], ['rent', 'advance'], ['rent', 'security_deposit'],
            ['rent', 'advance', 'security_deposit'],
        ];
        $receivedAt = now('Asia/Manila')->subDays(3)->startOfDay();

        foreach ($combinations as $index => $categories) {
            [, $rental, $charge, $advance, $deposit] = $this->makeBundleRental($owner, "cash-combination-{$index}@example.test", "CASH-BUNDLE-{$index}");
            $this->actingAs($owner)->getJson('/api/landlord/payments/bundle-quote?rental_id='.$rental->id)
                ->assertOk()->assertJsonPath('advance', 1000)->assertJsonPath('security_deposit', 2000);
            $amounts = ['rent' => 3000, 'advance' => 1000, 'security_deposit' => 2000];
            $expectedAmount = array_sum(array_intersect_key($amounts, array_flip($categories)));
            $payload = [
                'categories' => $categories, 'rental_id' => $rental->id,
                'amount' => $expectedAmount, 'paid_at' => $receivedAt->toDateTimeString(),
            ];
            if (in_array('rent', $categories, true)) $payload['rent_charge_id'] = $charge->id;

            $response = $this->actingAs($owner)->postJson('/api/landlord/payments/cash-bundle', $payload)->assertCreated();
            $paymentId = $response->json('payment.id');
            $payment = Payment::findOrFail($paymentId);
            $this->assertSame($receivedAt->toDateTimeString(), $payment->paid_at->toDateTimeString());
            $this->assertSame($expectedAmount, (int) DB::table('rental_payment_allocations')->where('payment_id', $paymentId)->sum('amount'));
            foreach ($categories as $category) {
                $this->assertDatabaseHas('rental_payment_allocations', [
                    'payment_id' => $paymentId, 'category' => $category, 'amount' => $amounts[$category],
                ]);
            }
            $this->assertSame(in_array('advance', $categories, true), DB::table('advance_payment_transactions')->where('advance_payment_id', $advance->id)->where('payment_id', $paymentId)->exists());
            $this->assertSame(in_array('security_deposit', $categories, true), DB::table('security_deposit_transactions')->where('security_deposit_id', $deposit->id)->where('payment_id', $paymentId)->exists());
            $this->assertSame(in_array('rent', $categories, true) ? 'paid' : 'unpaid', $charge->fresh()->status);
        }
    }

    public function test_duplicate_payment_reference_keeps_distinct_records_and_is_flagged_in_landlord_report(): void
    {
        Storage::fake('local');
        $owner = $this->user('landlord', 'duplicate-reference-owner@example.test');
        $tenant = $this->user('tenant', 'duplicate-reference-tenant@example.test');
        $samePaidAt = now()->subDay()->toDateTimeString();
        $payments = [];

        foreach (['DUP-REF-1', 'DUP-REF-2'] as $roomNumber) {
            $room = Room::create(['landlord_id' => $owner->id, 'room_number' => $roomNumber, 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
            $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'tenant_full_name' => 'Same Tenant']);
            $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => now()->format('Y-m'), 'due_date' => now()->toDateString(), 'amount' => 3000, 'status' => 'unpaid']);
            $response = $this->actingAs($tenant)->post('/api/tenant/payments/bundle', [
                'categories' => ['rent'], 'rental_id' => $rental->id, 'rent_charge_id' => $charge->id,
                'amount' => 3000, 'method' => 'bank_transfer', 'reference_number' => 'DUPLICATE-REF',
                'paid_at' => $samePaidAt, 'receipt' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
            ], ['Accept' => 'application/json'])->assertCreated();
            $payments[] = $response->json('payment.id');
        }

        $this->assertNotSame($payments[0], $payments[1]);
        $this->assertSame(2, Payment::whereIn('id', $payments)->where('reference_number', 'DUPLICATE-REF')->count());
        $reportRows = $this->actingAs($owner)->getJson('/api/landlord/payment-report?per_page=100')->assertOk()->json('data');
        $duplicateRows = array_values(array_filter($reportRows, fn ($row) => $row['reference_number'] === 'DUPLICATE-REF'));
        $this->assertCount(2, $duplicateRows);
        foreach ($duplicateRows as $row) $this->assertSame(2, (int) $row['reference_reuse_count']);
    }

    public function test_tenant_bundle_requires_exact_total_and_verification_posts_separate_ledgers(): void
    {
        Storage::fake('local');
        $owner = $this->user('landlord', 'tenant-bundle-owner@example.test');
        $tenant = $this->user('tenant', 'tenant-bundle-user@example.test');
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'TEN-BUNDLE', 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, ['tenant_user_id' => $tenant->id, 'status' => 'active', 'advance_required' => 1000, 'security_deposit_required' => 2000]);
        $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => now()->format('Y-m'), 'due_date' => now()->toDateString(), 'amount' => 3000, 'status' => 'unpaid']);
        AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 1000]);
        SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 2000]);
        $payload = ['categories' => ['rent', 'advance', 'security_deposit'], 'rental_id' => $rental->id, 'rent_charge_id' => $charge->id, 'method' => 'gcash', 'paid_at' => now()->toDateTimeString(), 'receipt' => UploadedFile::fake()->create('bundle.pdf', 20, 'application/pdf')];
        $this->actingAs($tenant)->post('/api/tenant/payments/bundle', [...$payload, 'amount' => '6000.50'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $payload['receipt'] = UploadedFile::fake()->create('bundle.pdf', 20, 'application/pdf');
        $this->actingAs($tenant)->post('/api/tenant/payments/bundle', [...$payload, 'amount' => 6000], ['Accept' => 'application/json'])->assertCreated();
        $payment = Payment::where('rental_id', $rental->id)->firstOrFail();
        $this->actingAs($owner)->postJson('/api/landlord/payments/'.$payment->id.'/decision', ['decision' => 'verified'])->assertOk();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('rent_charges', ['id' => $charge->id, 'status' => 'paid']);
        $this->assertDatabaseHas('advance_payment_transactions', ['advance_payment_id' => $rental->advancePayment->id, 'payment_id' => $payment->id, 'amount' => '1000.00']);
        $this->assertDatabaseHas('security_deposit_transactions', ['security_deposit_id' => $rental->securityDeposit->id, 'payment_id' => $payment->id, 'amount' => '2000.00']);
    }

    private function makeBundleRental(User $owner, string $tenantEmail, string $roomNumber): array
    {
        $tenant = $this->user('tenant', $tenantEmail);
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => $roomNumber, 'room_type' => 'single', 'monthly_rent' => 3000, 'status' => 'occupied']);
        $rental = $this->rental($owner, $room, [
            'tenant_user_id' => $tenant->id, 'status' => 'active',
            'advance_required' => 1000, 'security_deposit_required' => 2000,
        ]);
        $charge = RentCharge::create([
            'rental_id' => $rental->id, 'billing_month' => now()->format('Y-m'),
            'due_date' => now()->toDateString(), 'amount' => 3000, 'status' => 'unpaid',
        ]);
        $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => 1000]);
        $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => 2000]);
        return [$tenant, $rental, $charge, $advance, $deposit];
    }

    private function rental(User $owner, Room $room, array $overrides = []): Rental
    {
        return Rental::create(array_merge([
            'landlord_id' => $owner->id, 'room_id' => $room->id, 'tenant_full_name' => 'Tenant One', 'tenant_gender' => 'Male', 'tenant_contact_number' => '09170000000',
            'tenant_address' => 'Manila', 'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09170000001', 'monthly_rent' => $room->monthly_rent,
            'advance_required' => 0, 'security_deposit_required' => 0, 'rent_due_day' => now()->day, 'planned_move_in_date' => now()->toDateString(), 'status' => 'invitation_pending', 'created_by' => $owner->id,
        ], $overrides));
    }

    private function user(string $role, string $email): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $email, 'username' => null, 'password' => 'secure-password-123', 'role' => $role, 'status' => 'active']);
    }
}


