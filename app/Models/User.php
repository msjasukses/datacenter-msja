<?php

namespace App\Models;

use App\Concerns\HasRbac;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRbac;

    protected $fillable = [
        'name', 'email', 'password', 'nomor_hp', 'role', 'foto',
        'role_id', 'account_status', 'is_aktif', 'otp_enabled', 'otp_method',
        'last_seen_at', 'failed_login_count', 'locked_until',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_seen_at' => 'datetime',
            'locked_until' => 'datetime',
            'otp_enabled' => 'boolean',
            'is_aktif' => 'boolean',
        ];
    }

    /**
     * Relasi ke roles (RBAC). Tidak bisa diakses via $user->role karena
     * nama itu tertutup kolom string `role` ('admin').
     */
    public function peran(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /**
     * Role akun tersembunyi: hak akses setara admin (lihat HasRbac), tapi
     * tidak tampil & tidak bisa dikelola dari menu Akun Pengguna.
     */
    public const HIDDEN_ROLES = ['super-admin'];

    /** Hanya akun yang boleh tampil di Manajemen Pengguna. */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('role_id')
            ->orWhereNotIn('role_id', Role::whereIn('name', self::HIDDEN_ROLES)->select('id')));
    }

    public function isHidden(): bool
    {
        return in_array($this->peran?->name, self::HIDDEN_ROLES, true);
    }

    public function otpCodes(): MorphMany
    {
        return $this->morphMany(OtpCode::class, 'authable');
    }

    public function getUserTypeAttribute(): string
    {
        return $this->role ?: 'admin';
    }

    public function getUserNameAttribute(): string
    {
        return $this->email;
    }

    public function getProfilePhotoUrlAttribute(): ?string
    {
        return $this->foto ? asset('storage/'.$this->foto) : null;
    }
}
