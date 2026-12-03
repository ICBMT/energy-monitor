<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'name',
        'email',
        'password',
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
            'password' => 'hashed',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Platform admins are users without a company scope.
     */
    public function isPlatformAdmin(): bool
    {
        return $this->company_id === null;
    }

    public function canProvisionDevices(): bool
    {
        return $this->isPlatformAdmin();
    }

    /**
     * Users without a company (legacy/admin) may manage any claimed device.
     * Company-scoped users may only manage devices claimed into their company.
     */
    public function canManageDevice(Device $device): bool
    {
        if (! $device->isClaimed()) {
            return false;
        }

        if ($this->isPlatformAdmin()) {
            return true;
        }

        if ($device->company_id !== null) {
            return (int) $this->company_id === (int) $device->company_id;
        }

        $device->loadMissing('site');

        return $device->site !== null
            && (int) $this->company_id === (int) $device->site->company_id;
    }

    /**
     * Claim-code reveal/regenerate: company owners of claimed devices, or platform
     * admins for still-unclaimed inventory.
     */
    public function canManageClaimCode(Device $device): bool
    {
        if ($this->canManageDevice($device)) {
            return true;
        }

        return $this->isPlatformAdmin() && $device->pairingStatus() === 'unclaimed';
    }
}
