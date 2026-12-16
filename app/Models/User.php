<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $locale
 * @property Carbon|null $email_verified_at
 * @property string|null $idp_id
 * @property string|null $login_code_hash
 * @property Carbon|null $login_code_expires_at
 * @property bool $is_service
 * @property int|null $last_organization_id
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'locale'])]
#[Hidden(['login_code_hash', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable;

    /**
     * @return BelongsToMany<Organization, $this>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Labels this user owns. Becomes an organization relation later.
     *
     * @return HasMany<Label, $this>
     */
    public function labels(): HasMany
    {
        return $this->hasMany(Label::class);
    }

    /**
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)
            ->withPivot('level', 'own_issues_only')
            ->withTimestamps();
    }

    /**
     * @return HasMany<ProjectVisit, $this>
     */
    public function projectVisits(): HasMany
    {
        return $this->hasMany(ProjectVisit::class);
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
            'login_code_expires_at' => 'datetime',
            'is_service' => 'boolean',
        ];
    }

    /**
     * The app is passwordless and has no password column, but Laravel refuses
     * a remember-me cookie unless this returns a string.
     */
    public function getAuthPassword(): string
    {
        return '';
    }

    /**
     * Machine identities: they hold API tokens and project memberships but can
     * never sign in. See DenyServiceAccountSessions.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeServiceAccounts(Builder $query): Builder
    {
        return $query->where('is_service', true);
    }
}
