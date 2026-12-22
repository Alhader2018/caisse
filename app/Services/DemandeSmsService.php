<?php

namespace App\Services;

use App\Models\Demande;
use App\Models\Parametre;
use App\Models\TeteDePont;
use Throwable;

/**
 * SMS d'une demande à la tête de pont, envoyé par l'un de ces deux moyens :
 *  - la puce du commercial (« puce ») : l'application SYDRACI reçoit le texte et le numéro dans la réponse
 *    à la demande, envoie le SMS elle-même, puis signale « envoyé » ou « échec » (retourPuce) ;
 *  - l'API Orange SMS (« orange ») : juste après la réponse à l'application (le commercial n'attend pas Orange).
 * Orange prend le relais de la puce dès un échec signalé, ou après PUCE_SECONDES sans nouvelles du téléphone.
 * « demandes:renvoyer-sms » (toutes les minutes) fait ce relais et renvoie les SMS en échec (5 essais au plus, 24 h).
 */
class DemandeSmsService
{
    public const ESSAIS_MAX = 5;

    /** Attente des nouvelles du téléphone avant de passer par Orange. */
    public const PUCE_SECONDES = 90;

    /**
     * Moyens d'envoi au choix de la tête de pont. « puce_seule » : jamais d'API Orange, le commercial utilise ses propres SMS ;
     * si sa puce échoue, il relance l'envoi depuis l'application (aucun secours par la caisse).
     */
    public const CANAUX = [
        'puce' => 'Puce du commercial, Orange en secours',
        'puce_seule' => 'Puce du commercial uniquement (jamais Orange)',
        'orange' => 'API Orange SMS',
    ];

    public function __construct(private OrangeSmsClient $client) {}

    public function envoyer(Demande $demande): void
    {
        if ($demande->sms_statut === 'envoye') {
            return;
        }
        $tdp = $demande->teteDePont;
        if ($tdp && !self::actifPour($tdp)) {
            $demande->forceFill(['sms_statut' => 'desactive', 'sms_erreur' => 'SMS des demandes coupé par la tête de pont (Paramètres › App commerciaux).'])->save();
            return;
        }
        if ($tdp && !self::orangeAutorise($tdp)) {
            // Envoi par l'opérateur coupé : rien ne part de la caisse, et plus de nouvel essai par la commande
            $raison = match ($demande->sms_statut) {
                'puce' => 'Puce du CI : pas de nouvelles du téléphone après ' . self::PUCE_SECONDES . ' s',
                'a_envoyer' => 'Application à mettre à jour (1.6.1) ou SMS non autorisé sur le téléphone',
                default => (string) $demande->sms_erreur ?: 'SMS non parti de la puce du CI',
            };
            $demande->forceFill(['sms_statut' => 'echec', 'sms_erreur' => mb_substr($raison . ' (envoi par Orange coupé)', 0, 250), 'sms_essais' => self::ESSAIS_MAX])->save();
            return;
        }
        if (!OrangeSmsClient::estActif()) {
            $this->noterEchecOrange($demande, 'desactive', 'Envoi des SMS coupé dans Paramètres › SMS Orange.');
            return;
        }
        if (!$this->client->estConfigure()) {
            $this->noterEchecOrange($demande, 'desactive', 'API Orange SMS non configurée (Paramètres › SMS Orange).');
            return;
        }
        $numero = $tdp ? self::numeroPour($tdp) : '';
        if (strlen(preg_replace('/\D/', '', $numero)) < 8) {
            $demande->forceFill(['sms_statut' => 'echec', 'sms_erreur' => 'La tête de pont n’a pas de numéro de téléphone.'])->save();
            return;
        }
        try {
            $this->client->send($numero, $demande->texteSms());
            $demande->forceFill(['sms_statut' => 'envoye', 'sms_canal' => 'orange', 'sms_envoye_le' => now(), 'sms_erreur' => null, 'sms_essais' => $demande->sms_essais + 1])->save();
        } catch (Throwable $e) {
            $this->noterEchecOrange($demande, 'echec', mb_substr($e->getMessage(), 0, 250));
            $demande->forceFill(['sms_essais' => $demande->sms_essais + 1])->save();
            report($e);
        }
    }

    /**
     * La demande vient d'une application qui sait envoyer le SMS par la puce du commercial :
     * rend [numéro, texte] à lui confier (la demande passe en « puce »), ou null si le SMS doit partir par Orange.
     */
    public function confierALaPuce(Demande $demande): ?array
    {
        $tdp = $demande->teteDePont;
        if (!$tdp || !self::actifPour($tdp) || !self::pucePour($tdp)) {
            return null;
        }
        $numero = self::numero8(self::numeroPour($tdp));
        if (!preg_match('/^[5-9]\d{7}$/', $numero)) {
            return null; // pas de numéro valable : Orange notera l'erreur
        }
        $demande->forceFill(['sms_statut' => 'puce', 'sms_erreur' => null])->save();
        // secours : Orange prend le relais si la puce échoue (false en « puce_seule » : le commercial relance)
        return ['numero' => $numero, 'texte' => $demande->texteSms(), 'secours' => self::orangeAutorise($tdp)];
    }

    /**
     * Nouvelles du téléphone après l'envoi par la puce. Rend true si Orange doit prendre le relais (échec).
     * Sans effet si la demande n'attend plus la puce (Orange a déjà pris le relais après le délai).
     * Sans Orange (« puce_seule »), un SMS en échec peut être relancé depuis l'application : son résultat compte encore.
     */
    public function retourPuce(Demande $demande, bool $envoye, string $erreur = ''): bool
    {
        $tdp = $demande->teteDePont;
        $relance = $demande->sms_statut === 'echec' && $tdp && !self::orangeAutorise($tdp);
        if ($demande->sms_statut !== 'puce' && !$relance) {
            return false;
        }
        if ($envoye) {
            $demande->forceFill(['sms_statut' => 'envoye', 'sms_canal' => 'puce', 'sms_envoye_le' => now(), 'sms_erreur' => null])->save();
            return false;
        }
        $demande->forceFill(['sms_statut' => 'echec', 'sms_erreur' => mb_substr('Puce du CI : ' . ($erreur !== '' ? $erreur : 'SMS non parti'), 0, 250)])->save();
        if ($tdp && !self::orangeAutorise($tdp)) {
            $demande->forceFill(['sms_essais' => self::ESSAIS_MAX])->save(); // pas d'Orange : le commercial relance
            return false;
        }
        return true;
    }

    /** Le SMS des demandes peut partir de la puce du commercial (« puce » ou « puce_seule »). */
    public static function pucePour(TeteDePont $tdp): bool
    {
        return in_array(self::canalPour($tdp), ['puce', 'puce_seule'], true);
    }

    /** La caisse peut envoyer par l'API Orange (tout sauf « puce_seule »). */
    public static function orangeAutorise(TeteDePont $tdp): bool
    {
        return self::canalPour($tdp) !== 'puce_seule';
    }

    /** Échec côté Orange : l'échec de la puce qui précède reste lisible dans l'erreur. */
    private function noterEchecOrange(Demande $demande, string $statut, string $erreur): void
    {
        $avant = (string) $demande->sms_erreur;
        if (str_starts_with($avant, 'Puce du CI') && !str_contains($avant, ' · ')) {
            $erreur = $avant . ' · ' . $erreur;
        }
        $demande->forceFill(['sms_statut' => $statut, 'sms_erreur' => mb_substr($erreur, 0, 250)])->save();
    }

    /** La tête de pont veut-elle un SMS à chaque demande ? (oui par défaut) */
    public static function actifPour(TeteDePont $tdp): bool
    {
        return Parametre::lire('demandes_sms_actif_' . $tdp->id, '1') === '1';
    }

    /** Moyen d'envoi choisi par la tête de pont : « puce » (par défaut) ou « orange ». */
    public static function canalPour(TeteDePont $tdp): string
    {
        $c = (string) Parametre::lire('demandes_sms_canal_' . $tdp->id, 'puce');
        return isset(self::CANAUX[$c]) ? $c : 'puce';
    }

    /** Numéro qui reçoit les SMS des demandes : celui choisi par la tête de pont, sinon son propre numéro. */
    public static function numeroPour(TeteDePont $tdp): string
    {
        return (string) (Parametre::lire('demandes_sms_numero_' . $tdp->id) ?: $tdp->numero);
    }

    /** Numéro choisi à part (vide = numéro de la tête de pont). */
    public static function numeroChoisi(TeteDePont $tdp): string
    {
        return (string) Parametre::lire('demandes_sms_numero_' . $tdp->id, '');
    }

    /** « +223 94 95 22 21 », « 0022394952221 » → « 94952221 ». */
    private static function numero8(string $brut): string
    {
        $d = (string) preg_replace('/\D/', '', $brut);
        if (str_starts_with($d, '00223')) {
            $d = substr($d, 5);
        } elseif (strlen($d) === 11 && str_starts_with($d, '223')) {
            $d = substr($d, 3);
        }
        return $d;
    }

    /**
     * SMS à envoyer par Orange : en échec ou jamais partis (de moins de 24 h, moins de 5 essais),
     * et ceux confiés à la puce du commercial sans nouvelles du téléphone depuis PUCE_SECONDES.
     */
    public function renvoyerEnAttente(): int
    {
        $n = 0;
        Demande::query()
            ->where('created_at', '>=', now()->subDay())
            ->where(fn ($q) => $q
                ->where(fn ($a) => $a->whereIn('sms_statut', ['a_envoyer', 'echec'])
                    ->where('sms_essais', '<', self::ESSAIS_MAX)
                    ->where('created_at', '<=', now()->subMinute())) // laisse le premier envoi se faire
                ->orWhere(fn ($p) => $p->where('sms_statut', 'puce')
                    ->where('created_at', '<=', now()->subSeconds(self::PUCE_SECONDES))))
            ->orderBy('id')->limit(100)->get()
            ->each(function (Demande $d) use (&$n) {
                if ($d->sms_statut === 'puce') {
                    $d->sms_erreur = 'Puce du CI : pas de nouvelles du téléphone après ' . self::PUCE_SECONDES . ' s';
                }
                $this->envoyer($d);
                $n++;
            });
        return $n;
    }
}
