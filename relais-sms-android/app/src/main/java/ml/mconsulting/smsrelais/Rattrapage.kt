package ml.mconsulting.smsrelais

import android.content.Context
import android.provider.Telephony

/**
 * « Envoyer les SMS des dernières heures » : relit la boîte de réception du téléphone et met en file
 * les SMS des expéditeurs autorisés reçus depuis N heures (SMS arrivés avant la configuration, pendant
 * une panne, ou écartés par un filtre mal réglé). Nécessite la permission READ_SMS.
 * La caisse écarte ceux qu'elle a déjà reçus (même texte à 2 minutes près).
 */
object Rattrapage {

    data class Bilan(val trouves: Int, val ajoutes: Int, val ignores: Int)

    fun mettreEnFile(context: Context, heures: Int): Bilan {
        val reglages = Reglages(context)
        val depuis = System.currentTimeMillis() - heures * 3600_000L
        val aEnvoyer = ArrayList<FileAttente.Sms>()
        var trouves = 0
        var ignores = 0

        val colonnes = arrayOf(
            Telephony.Sms._ID, Telephony.Sms.ADDRESS, Telephony.Sms.BODY, Telephony.Sms.DATE, Telephony.Sms.DATE_SENT,
        )
        context.contentResolver.query(
            Telephony.Sms.Inbox.CONTENT_URI, colonnes,
            Telephony.Sms.DATE + " >= ?", arrayOf(depuis.toString()),
            Telephony.Sms.DATE + " ASC",
        )?.use { c ->
            val iId = c.getColumnIndexOrThrow(Telephony.Sms._ID)
            val iAdresse = c.getColumnIndexOrThrow(Telephony.Sms.ADDRESS)
            val iTexte = c.getColumnIndexOrThrow(Telephony.Sms.BODY)
            val iDate = c.getColumnIndexOrThrow(Telephony.Sms.DATE)
            val iEnvoi = c.getColumnIndexOrThrow(Telephony.Sms.DATE_SENT)
            while (c.moveToNext()) {
                trouves++
                val expediteur = (c.getString(iAdresse) ?: "").trim()
                val texte = c.getString(iTexte) ?: ""
                if (expediteur.isEmpty() || texte.isEmpty() || !reglages.expediteurAutorise(expediteur)) {
                    ignores++
                    continue
                }
                // Heure d'émission (comme à la réception en direct), sinon heure d'arrivée sur le téléphone
                val heure = c.getLong(iEnvoi).takeIf { it > 0 } ?: c.getLong(iDate)
                aEnvoyer.add(
                    FileAttente.Sms(
                        id = "inbox-" + c.getLong(iId),
                        expediteur = expediteur,
                        message = texte,
                        recuLe = Envoi.iso8601(heure),
                        ajouteLe = System.currentTimeMillis(),
                        tentatives = 0,
                        rattrapage = true,
                    )
                )
            }
        }
        val ajoutes = if (aEnvoyer.isEmpty()) 0 else FileAttente.ajouterRattrapage(context, aEnvoyer)
        return Bilan(trouves, ajoutes, ignores)
    }
}
