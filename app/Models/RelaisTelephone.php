<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Téléphone « Relais SMS » d'une tête de pont. Chaque téléphone a son propre jeton :
 * on peut en ajouter, en retirer (son jeton cesse aussitôt de fonctionner) ou en régénérer le fichier de configuration.
 */
class RelaisTelephone extends Model
{
    protected $table = 'relais_telephones';

    protected $fillable = ['tete_de_pont_id', 'nom', 'expediteurs'];

    protected $hidden = ['jeton_hash'];

    protected function casts(): array
    {
        return ['dernier_contact_le' => 'datetime', 'expediteurs_ignores' => 'array'];
    }

    /** Même règle que l'application : noms comparés sans casse ni espaces, numéro reçu = numéro autorisé avec indicatif. */
    public function expediteurAutorise(string $expediteur): bool
    {
        $liste = $this->listeExpediteurs();
        if ($liste === []) {
            return true;
        }
        $cle = fn (string $s) => preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($s));
        $chiffresRecus = preg_replace('/\D/', '', $expediteur);
        foreach ($liste as $autorise) {
            if ($cle($autorise) !== '' && $cle($autorise) === $cle($expediteur)) {
                return true;
            }
            $chiffres = preg_replace('/\D/', '', $autorise);
            if (preg_match('/^[\d+ ]+$/', $autorise) && strlen($chiffres) >= 4 && str_ends_with($chiffresRecus, $chiffres)) {
                return true;
            }
        }
        return false;
    }

    /** Expéditeurs ignorés par le téléphone et toujours pas autorisés, du plus récent au plus ancien. */
    public function ignoresEnAttente(): array
    {
        $liste = array_filter((array) $this->expediteurs_ignores, fn ($i) => !$this->expediteurAutorise((string) ($i['expediteur'] ?? '')));
        usort($liste, fn ($a, $b) => strcmp((string) ($b['dernier'] ?? ''), (string) ($a['dernier'] ?? '')));
        return array_values($liste);
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    /** Crée (ou remplace) le jeton ; le jeton en clair n'est retourné qu'une fois, seule son empreinte est gardée. */
    public function genererJeton(): string
    {
        $jeton = bin2hex(random_bytes(32));
        $this->forceFill(['jeton_hash' => hash('sha256', $jeton)])->save();
        return $jeton;
    }

    public static function parJeton(string $jeton): ?self
    {
        return $jeton === '' ? null : static::with('teteDePont')->where('jeton_hash', hash('sha256', $jeton))->first();
    }

    /** @return list<string> */
    public function listeExpediteurs(): array
    {
        return self::normaliserExpediteurs((string) $this->expediteurs);
    }

    /** @return list<string> */
    public static function normaliserExpediteurs(string $texte): array
    {
        $liste = array_map('trim', preg_split('/[\r\n,;]+/', $texte) ?: []);
        return array_values(array_unique(array_filter($liste, fn ($e) => $e !== '')));
    }

    public function enRetard(): bool
    {
        return !$this->dernier_contact_le || $this->dernier_contact_le->lt(now()->subHours(2));
    }

    /** Contenu du fichier de configuration à importer dans l'application (contient le jeton en clair). */
    public function configuration(string $jeton): array
    {
        return [
            'type' => 'relais-sms-config',
            'version' => 1,
            'url' => url('/api/sms-relais'),
            'jeton' => $jeton,
            'appareil' => $this->nom,
            'tete_de_pont' => $this->teteDePont?->nom,
            'expediteurs' => $this->listeExpediteurs(),
        ];
    }
}
