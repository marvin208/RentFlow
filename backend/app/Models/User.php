<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'status',
        'last_login_at',
        'last_activity_at',
        'landlord_inactivity_warning_at',
        'landlord_inactivity_deactivate_at',
        'landlord_inactivity_warning_sent_at',
        'landlord_deactivated_for_inactivity',
        'landlord_inactivity_recovered_at',
        'deleted_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'landlord_inactivity_warning_at' => 'datetime',
            'landlord_inactivity_deactivate_at' => 'datetime',
            'landlord_inactivity_warning_sent_at' => 'datetime',
            'landlord_inactivity_recovered_at' => 'datetime',
            'deleted_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'landlord_deactivated_for_inactivity' => 'boolean',
        ];
    }

    public function adminProfile(): HasOne { return $this->hasOne(AdminProfile::class); }
    public function landlordProfile(): HasOne { return $this->hasOne(LandlordProfile::class); }
    public function tenantProfile(): HasOne { return $this->hasOne(TenantProfile::class); }
    public function ownedProperties(): HasMany { return $this->hasMany(Property::class, 'landlord_id'); }
    public function leasesAsTenant(): HasMany { return $this->hasMany(Lease::class, 'tenant_user_id'); }
    public function leasesAsLandlord(): HasMany { return $this->hasMany(Lease::class, 'landlord_id'); }
    public function rooms(): HasMany { return $this->hasMany(Room::class, 'landlord_id'); }
    public function rentalsAsLandlord(): HasMany { return $this->hasMany(Rental::class, 'landlord_id'); }
    public function rentalsAsTenant(): HasMany { return $this->hasMany(Rental::class, 'tenant_user_id'); }
    public function landlordDeletionRequest(): HasOne { return $this->hasOne(LandlordDeletionRequest::class, 'landlord_user_id'); }
}
