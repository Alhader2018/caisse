<?php

namespace App\Models;

use App\Support\Caisse;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasFactory;

    protected $fillable = ['username', 'nom', 'password', 'role', 'tete_de_pont_id', 'actif'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'actif'    => 'boolean',
        ];
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isTdp(): bool
    {
        return $this->role === 'tete_de_pont';
    }

    public function isAgent(): bool
    {
        return $this->role === 'agent_saisie';
    }

    public function isConsulter(): bool
    {
        return $this->role === 'consulter';
    }

    /** Peut valider / ouvrir / clôturer (tête de pont ou admin). */
    public function canManage(): bool
    {
        return in_array($this->role, ['admin', 'tete_de_pont'], true);
    }

    /** Rôles limités à une seule tête de pont. */
    public function isScoped(): bool
    {
        return in_array($this->role, ['tete_de_pont', 'agent_saisie'], true);
    }

    public function canAccessTdp(int $tdpId): bool
    {
        return !$this->isScoped() || (int) $this->tete_de_pont_id === $tdpId;
    }

    public function roleLabel(): string
    {
        return Caisse::roleLabel($this->role);
    }
}
