<?php

namespace App\Models;

use App\Notifications\ResetAccountPasswordNotification;
use App\Notifications\VerifyAccountEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->identity_uuid ??= (string) Str::uuid();
            $user->email = mb_strtolower(trim($user->email));
        });
    }

    public function getRouteKeyName(): string
    {
        return 'identity_uuid';
    }

    public function hasValidIdentityUuid(): bool
    {
        return is_string($this->identity_uuid) && Str::isUuid($this->identity_uuid);
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyAccountEmailNotification);
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetAccountPasswordNotification($token));
    }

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
}
