<?php

namespace App\Models;

use App\Services\ControleOperateurService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Demande d'achat UV, de retrait ou de versement (espèces remises à la tête de pont, sans PDV)
 * faite par un commercial depuis l'application mobile.
 * Elle arrive « en attente » sur la page Demandes ; la tête de pont la valide ou la rejette.
 * Un SMS au format fixe est envoyé en même temps au numéro de la tête de pont : par la puce du commercial
 * (application SYDRACI 1.6.0 et plus, Orange en secours), sinon par l'API Orange SMS.
 */
class Demande extends Model
{
    public const TYPES = ['achat' => 'Achat UV', 'retrait' => 'Retrait', 'versement' => 'Versement'];

    public const STATUTS = [
        'en_attente' => ['label' => 'En attente', 'badge' => 'warn'],
        'validee' => ['label' => 'Validée', 'badge' => 'ok'],
        'rejetee' => ['label' => 'Rejetée', 'badge' => 'danger'],
    ];

    public const SMS_STATUTS = [
        'a_envoyer' => 'SMS en cours d’envoi',
        'puce' => 'SMS en cours d’envoi par la puce du CI',
        'envoye' => 'SMS envoyé',
        'echec' => 'SMS non envoyé',
        'desactive' => 'SMS désactivé',
    ];

    protected $table = 'demandes';

    protected $guarded = ['id'];

    /** Valeurs par défaut aussi sur le modèle : la réponse de création les contient sans relire la base. */
    protected $attributes = [
        'statut' => 'en_attente',
        'sms_statut' => 'a_envoyer',
        'sms_essais' => 0,
        'nom_contact' => '',
    ];

    protected function casts(): array
    {
        return [
            'journee' => 'date:Y-m-d',
            'montant' => 'integer',
            'traite_le' => 'datetime',
            'sms_envoye_le' => 'datetime',
            'montant_operateur' => 'integer',
            'controle_le' => 'datetime',
        ];
    }

    public function commercial(): BelongsTo
    {
        return $this->belongsTo(Commercial::class);
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    public function reclamation(): BelongsTo
    {
        return $this->belongsTo(Reclamation::class);
    }

    /** Opération de caisse créée à la validation. */
    public function operation(): BelongsTo
    {
        return $this->belongsTo(Operation::class);
    }

    /**
     * Opération de caisse correspondant à la demande (règle fixe, sans choix à la validation) :
     * Envoi UV → achat payé en espèces ; Retour → retour remboursé en espèces ; Versement → entrée de caisse.
     */
    public const TUILE_OPERATION = [
        'achat' => 'achat_uv:especes',
        'retrait' => 'retour_uv:especes',
        'versement' => 'apport_caisse:especes',
    ];

    /** Libellé court pour la tête de pont (le type « achat » est un envoi d'UV au PDV). */
    public const LIBELLES_CAISSE = ['achat' => 'Envoi UV', 'retrait' => 'Retour', 'versement' => 'Versement'];

    public function traitePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traite_par');
    }

    /** Référence lisible : A0912-0001 (achat) / R0912-0001 (retrait) / V0912-0001 (versement), numérotée par jour et par tête de pont. */
    public static function prochaineReference(int $tdpId, string $journee, string $type): string
    {
        $n = self::where('tete_de_pont_id', $tdpId)->where('journee', $journee)->count() + 1;
        $prefixe = (['achat' => 'A', 'versement' => 'V'][$type] ?? 'R') . substr($journee, 8, 2) . substr($journee, 5, 2) . '-';
        do {
            $ref = $prefixe . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $n++;
        } while (self::where('tete_de_pont_id', $tdpId)->where('reference', $ref)->exists());
        return $ref;
    }

    /**
     * Texte du SMS envoyé à la tête de pont : format fixe, montant toujours complet.
     * Sans accents : un seul caractère accentué ferait passer le SMS en Unicode (70 caractères au lieu de 160)
     * et le ferait compter comme 2 ou 3 SMS.
     */
    public function texteSms(): string
    {
        $this->loadMissing('commercial');
        $c = $this->commercial;
        // Ligne par ligne : Str::ascii remplace aussi les retours à la ligne
        return implode("\n", array_map(fn (string $l) => Str::ascii($l), array_filter([
            'SYDRACI ' . (['achat' => 'ACHAT UV', 'versement' => 'VERSEMENT'][$this->type] ?? 'RETRAIT'),
            $this->pdv_numero !== '' ? 'PDV ' . $this->pdv_numero . ($this->nom_contact !== '' ? ' (' . $this->nom_contact . ')' : '') : null,
            'Montant ' . number_format($this->montant, 0, ',', ' ') . ' F',
            'CI ' . ($c?->nom ?? '') . ($c?->numero ? ' ' . $c->numero : ''),
            $this->journee->format('d/m') . ' ' . $this->heure . ' Ref ' . $this->reference,
        ])));
    }

    /** État du SMS pour la page Demandes : « SMS envoyé par la puce du CI à 10:31 ». */
    public function libelleSms(): string
    {
        $l = self::SMS_STATUTS[$this->sms_statut] ?? $this->sms_statut;
        if ($this->sms_statut === 'envoye') {
            $l .= ['puce' => ' par la puce du CI', 'orange' => ' par Orange'][$this->sms_canal ?? ''] ?? '';
        }
        return $l . ($this->sms_envoye_le ? ' à ' . $this->sms_envoye_le->format('H:i') : '');
    }

    public function pourApi(): array
    {
        return [
            'reference' => $this->reference,
            'client_id' => $this->client_id,
            'type' => $this->type,
            'pdv_numero' => $this->pdv_numero,
            'nom_contact' => $this->nom_contact,
            'montant' => $this->montant,
            'journee' => $this->journee->format('Y-m-d'),
            'heure' => $this->heure,
            'statut' => $this->statut,
            'statut_libelle' => self::STATUTS[$this->statut]['label'] ?? $this->statut,
            'motif_rejet' => $this->motif_rejet,
            'sms_statut' => $this->sms_statut,
            'sms_canal' => $this->sms_canal,
            // Contrôle avec le relevé Orange : null tant que l'administrateur n'a pas importé le relevé de la journée
            'controle_statut' => $this->controle_statut,
            'controle_libelle' => $this->controle_statut
                ? (ControleOperateurService::STATUTS[$this->controle_statut]['label'] ?? $this->controle_statut) : null,
            'montant_operateur' => $this->montant_operateur,
        ];
    }
}
