package ml.mconsulting.smsrelais

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony

/**
 * Reçoit chaque SMS entrant, recolle les SMS longs (plusieurs morceaux) par expéditeur,
 * filtre les expéditeurs autorisés, met en file d'attente puis envoie en arrière-plan.
 */
class SmsReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return
        val morceaux = Telephony.Sms.Intents.getMessagesFromIntent(intent) ?: return
        if (morceaux.isEmpty()) return

        val appli = context.applicationContext
        val reglages = Reglages(appli)

        // Un même intent peut contenir les morceaux d'un SMS long : on les recolle par expéditeur
        val textes = LinkedHashMap<String, StringBuilder>()
        val heures = HashMap<String, Long>()
        for (m in morceaux) {
            if (m == null) continue
            val expediteur = (m.displayOriginatingAddress ?: m.originatingAddress ?: "").trim()
            textes.getOrPut(expediteur) { StringBuilder() }.append(m.displayMessageBody ?: m.messageBody ?: "")
            if (!heures.containsKey(expediteur)) heures[expediteur] = m.timestampMillis
        }

        var ajoutes = 0
        var serviceIgnore = false
        for ((expediteur, texte) in textes) {
            val heure = heures[expediteur]?.takeIf { it > 0 } ?: System.currentTimeMillis()
            val autorise = expediteur.isNotEmpty() && reglages.expediteurAutorise(expediteur)
            reglages.noterSmsCapte(expediteur.ifEmpty { "(inconnu)" }, heure, autorise)
            if (!autorise) {
                if (reglages.estExpediteurDeService(expediteur)) serviceIgnore = true
                continue
            }
            FileAttente.ajouter(appli, expediteur, texte.toString(), Envoi.iso8601(heure))
            ajoutes++
        }
        if (ajoutes == 0 && !serviceIgnore) return

        // Envoi immédiat hors du fil principal ; ce qui n'est pas parti est confié au JobScheduler.
        // Si un envoi est déjà en cours, on ne l'attend pas (il prendra aussi ce SMS) : le récepteur
        // doit rendre la main en quelques secondes.
        val enCours = goAsync()
        Thread {
            try {
                Envoi.planifierSignal(appli)
                // Expéditeur de service écarté par le filtre : signalé tout de suite à la caisse
                // (Paramètres › Relais SMS propose de l'autoriser), sans attendre le passage des 15 min
                if (serviceIgnore) Envoi.signalDeVie(appli)
                if (ajoutes > 0 || FileAttente.taille(appli) > 0) {
                    Envoi.viderFile(appli, System.currentTimeMillis() + 20_000L, attendre = false)
                    if (FileAttente.taille(appli) > 0) Envoi.planifierRenvoi(appli)
                }
            } catch (e: Exception) {
                Envoi.planifierRenvoi(appli)
            } finally {
                enCours.finish()
            }
        }.start()
    }
}
