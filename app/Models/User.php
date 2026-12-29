<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property-read string $profile_photo_url Jetstream's HasProfilePhoto accessor.
 * @property-read Collection<int, Team> $ownedTeams Jetstream's HasTeams relation.
 * @property-read Team|null $currentTeam Jetstream's HasTeams relation (its trait declares it without types).
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasTeams;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The person with this address, whatever capitals it was typed with. MariaDB reads é and e as the same letter, so what it finds is
     * compared again here.
     */
    public static function whoHasTheAddress(string $email): ?self
    {
        $email = mb_strtolower(trim($email));

        return self::query()->whereRaw('lower(email) = ?', [$email])->get()->first(fn (self $user): bool => mb_strtolower($user->email) === $email);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'bio',
        'preferences',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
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
            'comment_emails' => 'boolean',
            'preferences' => 'array',
        ];
    }
}
