<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    protected $attributes = ['is_active' => true, 'is_admin' => false];

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public function tournaments(): BelongsToMany
    {
        return $this->belongsToMany(Tournament::class)->withPivot('role', 'court_id')->withTimestamps();
    }

    public function hasTournamentRole(Tournament $tournament, array $roles): bool
    {
        return $this->is_active && ($this->is_admin || $this->tournaments()
            ->where('tournaments.id', $tournament->id)->wherePivotIn('role', $roles)->exists());
    }

    public function panelRole(Tournament $tournament): ?string
    {
        if (! $this->is_active) {
            return null;
        }

        if ($this->is_admin) {
            return 'admin';
        }

        $role = $this->tournaments()->where('tournaments.id', $tournament->id)->first()?->pivot?->role;
        if ($role !== null && $this->tournaments()->wherePivot('role', '!=', $role)->exists()) {
            return null;
        }

        return $role === 'manager' ? 'admin' : $role;
    }

    public function operatorCourtId(Tournament $tournament): ?int
    {
        if ($this->is_admin || $this->panelRole($tournament) !== 'operator') {
            return null;
        }

        $courtId = $this->tournaments()->where('tournaments.id', $tournament->id)->first()?->pivot?->court_id;

        return $courtId === null ? (int) ($tournament->courts()->orderBy('id')->value('id') ?? -1) : (int) $courtId;
    }

    public function assertCanOperateCourt(Tournament $tournament, ?int $courtId): void
    {
        $assignedCourtId = $this->operatorCourtId($tournament);
        abort_if($assignedCourtId !== null && $assignedCourtId !== $courtId, 403);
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
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
