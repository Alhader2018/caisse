<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SessionCaisse extends Model
{
    protected $table = 'sessions_caisse';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'journee'   => 'date:Y-m-d',
            'ouverture_auto' => 'boolean',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'solde_ouv_especes' => 'integer', 'solde_ouv_uv' => 'integer',
            'solde_ferm_especes' => 'integer', 'solde_ferm_uv' => 'integer',
            'theorique_especes' => 'integer', 'theorique_uv' => 'integer',
            'ecart_especes' => 'integer', 'ecart_uv' => 'integer',
            'report_ref_especes' => 'integer', 'report_ref_uv' => 'integer',
            'ecart_report_especes' => 'integer', 'ecart_report_uv' => 'integer',
        ];
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(Operation::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isOpen(): bool
    {
        return $this->statut === 'ouverte';
    }

    /**
     * Espèces clôturées (comptage du soir) : la caisse est figée, mais la session reste ouverte aux opérations
     * sans espèces jusqu'à l'ouverture de la journée suivante, qui la ferme automatiquement.
     */
    public function especesCloturees(): bool
    {
        return $this->closed_at !== null;
    }

    /** Une opération de ce type ne peut plus être saisie, modifiée, validée ni annulée dans cette session. */
    public function verrouillePour(string $type, string $reglement): bool
    {
        return !$this->isOpen() || ($this->especesCloturees() && \App\Support\Caisse::mouvementEspeces($type, $reglement));
    }

    public function libelleStatut(): string
    {
        return !$this->isOpen() ? 'Fermée' : ($this->especesCloturees() ? 'Espèces clôturées' : 'Ouverte');
    }

    public function journeeIso(): string
    {
        return $this->journee->format('Y-m-d');
    }

    public function hasReportGap(): bool
    {
        return (int) $this->ecart_report_especes !== 0 || (int) $this->ecart_report_uv !== 0;
    }
}
