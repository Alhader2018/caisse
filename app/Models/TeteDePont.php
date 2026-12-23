<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeteDePont extends Model
{
    protected $table = 'tetes_de_pont';

    protected $fillable = ['code', 'nom', 'numero', 'sheet_name', 'actif', 'ticket_auto', 'ticket_pied', 'ticket_largeur', 'ticket_tiroir', 'ticket_copies', 'saisie_interface', 'ticket_mise_en_page', 'types_pdv'];

    /**
     * Mise en page du ticket de caisse (Paramètres › Ticket de caisse) et valeurs par défaut.
     * logo_taille : part de la largeur du ticket (%) ; montant : « grand » ou « normal » ;
     * entete : lignes libres sous le nom (adresse, téléphone…) ; les autres clés : lignes affichées ou non.
     */
    public const TICKET_MISE_EN_PAGE = [
        'logo' => true,
        'logo_taille' => 60,
        'nom_societe' => true,
        'nom_tdp' => true,
        'code_numero' => true,
        'entete' => '',
        'responsable' => true,
        'reference' => true,
        'operateurs' => true,
        'commentaire' => true,
        'montant' => 'grand',
        'date_impression' => true,
    ];

    /** Lignes que l'on peut afficher ou masquer sur le ticket (case à cocher → libellé). */
    public const TICKET_LIGNES = [
        'nom_societe' => 'Nom de la société',
        'nom_tdp' => 'Nom de la tête de pont',
        'code_numero' => 'Code et numéro de la tête de pont',
        'responsable' => 'Responsable du PDV',
        'reference' => 'Référence opérateur',
        'operateurs' => 'Saisi par / Validé par',
        'commentaire' => 'Commentaire de la saisie',
        'date_impression' => "Date d'impression",
    ];

    /** @return array<string, mixed> */
    public function ticketMiseEnPage(): array
    {
        return array_merge(self::TICKET_MISE_EN_PAGE, array_intersect_key((array) ($this->ticket_mise_en_page ?? []), self::TICKET_MISE_EN_PAGE));
    }

    /** Écrans de Saisie au choix de la tête de pont (Paramètres › Écran de saisie). */
    public const INTERFACES_SAISIE = [
        'complete' => 'Interface complète',
        'simple'   => 'Interface simplifiée',
    ];

    /** Types de PDV (clés de Caisse::TYPES_PDV) dont la tête de pont reçoit les opérations. Jamais vide : tous par défaut. */
    public function typesPdv(): array
    {
        $types = array_values(array_intersect(array_keys(\App\Support\Caisse::TYPES_PDV), (array) ($this->types_pdv ?? [])));
        return $types ?: array_keys(\App\Support\Caisse::TYPES_PDV);
    }

    public function accepteTypePdv(?string $type): bool
    {
        return $type === null || in_array($type, $this->typesPdv(), true);
    }

    public function saisieSimple(): bool
    {
        return $this->saisie_interface === 'simple';
    }

    /** Banques proposées dans « Achat › Payé par › Banque » (Paramètres › Écran de saisie), une par ligne. */
    public function banques(): array
    {
        $texte = (string) Parametre::lire("banques_tdp_{$this->id}", '');
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $texte)), fn ($b) => $b !== '')));
    }

    public function ecrireBanques(array $banques): void
    {
        $propres = array_values(array_unique(array_filter(array_map(fn ($b) => mb_substr(trim((string) $b), 0, 60), $banques), fn ($b) => $b !== '')));
        Parametre::ecrire("banques_tdp_{$this->id}", implode("\n", array_slice($propres, 0, 30)));
    }

    protected function casts(): array
    {
        return ['actif' => 'boolean', 'ticket_auto' => 'boolean', 'ticket_tiroir' => 'boolean', 'ticket_largeur' => 'integer', 'ticket_copies' => 'integer', 'ticket_mise_en_page' => 'array', 'types_pdv' => 'array'];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(SessionCaisse::class);
    }

    /** Téléphones « Relais SMS » qui transmettent les SMS de l'opérateur reçus par cette tête de pont. */
    public function relaisTelephones(): HasMany
    {
        return $this->hasMany(RelaisTelephone::class);
    }

    public function label(): string
    {
        return "{$this->nom} ({$this->code})";
    }
}
