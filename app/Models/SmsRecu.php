<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SMS de l'opérateur reçu sur le téléphone d'une tête de pont et relayé à la caisse.
 * Consultation seule : l'agent de saisie le lit pour faire sa saisie habituelle.
 */
class SmsRecu extends Model
{
    protected $table = 'sms_recus';

    protected $fillable = ['tete_de_pont_id', 'relais_telephone_id', 'expediteur', 'message', 'recu_le', 'appareil', 'empreinte'];

    protected function casts(): array
    {
        return ['recu_le' => 'datetime', 'traite_le' => 'datetime'];
    }

    public function estTraite(): bool
    {
        return $this->traite_le !== null;
    }

    /** Marque le SMS traité (ou non traité). L'opération saisie depuis le SMS est gardée en lien. */
    public function marquerTraite(bool $traite, ?User $par = null, ?int $operationId = null): void
    {
        $this->forceFill($traite
            ? ['traite_le' => $this->traite_le ?? now(), 'traite_par' => $this->traite_par ?? $par?->id, 'operation_id' => $operationId ?? $this->operation_id]
            : ['traite_le' => null, 'traite_par' => null, 'operation_id' => null])->save();
    }

    public function traitePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traite_par');
    }

    /** Huit derniers chiffres du numéro de l'expéditeur : clé du contact (« +22376000001 » → « 76000001 »). */
    public function cleContact(): string
    {
        $chiffres = preg_replace('/\D/', '', $this->expediteur);
        return strlen($chiffres) >= 8 ? substr($chiffres, -8) : $this->expediteur;
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    /**
     * sha256(expediteur|message|recu_le), précédé de la tête de pont quand le SMS lui est rattaché.
     * L'identifiant envoyé par le téléphone n'en fait plus partie : certains téléphones signalent deux fois
     * le même SMS, et l'application lui donnait alors deux identifiants (doublons dans « SMS reçus »).
     * Même tête de pont, même expéditeur, même texte, même seconde = un seul SMS.
     */
    /**
     * Règle unique d'affichage des SMS (page « SMS reçus », alerte « Nouveau SMS », panneau « SMS du jour »,
     * rapprochement) : seuls les SMS des numéros de l'annuaire — PDV, commerciaux, têtes de pont — sont montrés.
     */
    public function estDeLAnnuaire(): bool
    {
        return RelaisTelephone::estNumeroConnu($this->expediteur);
    }

    public static function empreinte(?int $tdpId, string $expediteur, string $message, string $recuLe): string
    {
        $base = $expediteur . '|' . $message . '|' . $recuLe;
        if ($tdpId) {
            $base = $tdpId . '|' . $base;
        }
        return hash('sha256', $base);
    }

    /**
     * SMS visibles dans le contexte : ceux de la tête de pont affichée ;
     * l'admin voit en plus ceux reçus avec le jeton global (sans tête de pont).
     */
    public function scopeVisiblesPour(Builder $q, User $user, ?int $tdpId): Builder
    {
        return $q->where(function ($w) use ($user, $tdpId) {
            $w->where('tete_de_pont_id', $tdpId ?? 0);
            if ($user->isAdmin()) {
                $w->orWhereNull('tete_de_pont_id');
            }
        });
    }
}
