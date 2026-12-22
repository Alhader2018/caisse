package ml.mconsulting.sydraci

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.telephony.SmsManager
import android.telephony.SubscriptionManager
import org.json.JSONObject

/**
 * SMS de la demande envoyé à la tête de pont depuis la puce CI du commercial (au lieu de l'API Orange de la caisse).
 *
 *  1. La demande part à la caisse avec « sms_puce » si le téléphone peut envoyer (autorisation, puce choisie).
 *  2. Si la tête de pont l'accepte, la réponse contient {numero, texte} : le SMS part aussitôt de la puce.
 *  3. Android dit si le SMS a quitté le téléphone (SmsEnvoiReceiver) ; la caisse en est informée.
 *     Échec → la caisse envoie aussitôt par Orange. Sans nouvelles après 90 s, elle le fait aussi.
 *
 * Le SMS n'est envoyé qu'au numéro renvoyé par la caisse (HTTPS), jamais à un autre.
 */
object SmsPuce {
    const val ACTION_ENVOYE = "ml.mconsulting.sydraci.SMS_ENVOYE"

    const val ENVOI = "envoi"
    const val ENVOYE = "envoye"
    const val ECHEC = "echec"

    /** Une puce du téléphone : identifiant Android, emplacement (SIM 1, SIM 2), opérateur et numéro s'il est connu. */
    class Puce(val id: Int, val emplacement: Int, val operateur: String, val numero: String) {
        val libelle: String get() = "SIM ${emplacement + 1}" + (if (operateur.isNotBlank()) " · $operateur" else "") +
            (if (numero.isNotBlank()) " · ${Numeros.affiche(numero)}" else "")
    }

    fun autorise(c: Context): Boolean =
        Build.VERSION.SDK_INT < 23 || c.checkSelfPermission(Manifest.permission.SEND_SMS) == PackageManager.PERMISSION_GRANTED

    private fun lectureSim(c: Context): Boolean =
        Build.VERSION.SDK_INT < 23 || c.checkSelfPermission(Manifest.permission.READ_PHONE_STATE) == PackageManager.PERMISSION_GRANTED

    /** Puces actives (vide si la lecture n'est pas autorisée : Android choisit alors la puce des SMS par défaut). */
    @SuppressLint("MissingPermission")
    fun puces(c: Context): List<Puce> {
        if (!lectureSim(c)) return emptyList()
        return try {
            val sm = c.getSystemService(Context.TELEPHONY_SUBSCRIPTION_SERVICE) as SubscriptionManager
            (sm.activeSubscriptionInfoList ?: emptyList()).map { info ->
                @Suppress("DEPRECATION")
                val numero = try { Numeros.numero8(info.number ?: "") } catch (e: Exception) { "" }
                Puce(info.subscriptionId, info.simSlotIndex, info.carrierName?.toString() ?: "", numero)
            }.sortedBy { it.emplacement }
        } catch (e: Exception) {
            emptyList()
        }
    }

    /**
     * Puce qui enverra les SMS : celle choisie, sinon celle qui porte le numéro CI, sinon la seule puce.
     * null avec plusieurs puces et aucun choix possible : il faut demander au commercial.
     */
    fun puceChoisie(c: Context, r: Reglages): Puce? {
        val liste = puces(c)
        liste.firstOrNull { it.id == r.puceSms }?.let { return it }
        if (r.numero.isNotBlank()) liste.firstOrNull { it.numero == r.numero }?.let { return it }
        return liste.singleOrNull()
    }

    /** Plusieurs puces et aucune ne peut être choisie toute seule. */
    fun choixNecessaire(c: Context, r: Reglages): Boolean = puces(c).size > 1 && puceChoisie(c, r) == null

    /** Le téléphone peut envoyer le SMS de la demande lui-même. */
    fun pret(c: Context, r: Reglages): Boolean = r.smsPuce && autorise(c) && !choixNecessaire(c, r)

    private fun prefs(c: Context) = c.applicationContext.getSharedPreferences("sydraci_sms", Context.MODE_PRIVATE)

    /** État du SMS d'une demande : ENVOI, ENVOYE, ECHEC, ou null s'il n'a pas été confié à la puce. */
    fun etat(c: Context, clientId: String): String? = lire(c, clientId)?.optString("etat")

    fun erreur(c: Context, clientId: String): String = lire(c, clientId)?.optString("erreur") ?: ""

    /** Orange prend le relais si la puce échoue (false : envoi par l'opérateur coupé par la tête de pont). */
    fun secours(c: Context, clientId: String): Boolean = lire(c, clientId)?.optBoolean("secours", true) ?: true

    /** Relance un SMS en échec (sans Orange en secours) avec le numéro et le texte reçus de la caisse. */
    fun relancer(c: Context, clientId: String): Boolean {
        val o = lire(c, clientId) ?: return false
        if (o.optString("etat") != ECHEC || o.optString("numero").isBlank()) return false
        if (o.optBoolean("a_signaler")) ecrire(c, clientId, o.put("a_signaler", false))
        envoyer(c, o.optString("numero"), o.optString("texte"), clientId, o.optBoolean("secours", true))
        return true
    }
    private fun lire(c: Context, clientId: String): JSONObject? =
        prefs(c).getString(clientId, null)?.let { try { JSONObject(it) } catch (e: Exception) { null } }

    @Synchronized
    private fun ecrire(c: Context, clientId: String, o: JSONObject) {
        prefs(c).edit().putString(clientId, o.toString()).apply()
    }

    /**
     * Envoie [texte] au [numero] de la tête de pont depuis la puce choisie. Hors du fil principal ou non, peu importe :
     * l'envoi est confié à Android, le résultat arrive dans SmsEnvoiReceiver.
     */
    fun envoyer(c: Context, numero: String, texte: String, clientId: String, secours: Boolean = true) {
        val r = Reglages(c)
        nettoyer(c)
        if (etat(c, clientId) == ENVOI || etat(c, clientId) == ENVOYE) return // déjà parti (renvoi de la demande)
        if (!Numeros.estValide(numero) || texte.isBlank()) return
        try {
            val sms = gestionnaire(c, puceChoisie(c, r)?.id)
            val parties = sms.divideMessage(texte)
            // Numéro et texte gardés : sans Orange en secours, le commercial peut relancer l'envoi
            ecrire(c, clientId, JSONObject().put("etat", ENVOI).put("parties", parties.size).put("recues", 0).put("le", System.currentTimeMillis())
                .put("numero", numero).put("texte", texte).put("secours", secours))
            val accuses = ArrayList<PendingIntent>()
            for (i in parties.indices) {
                val intent = Intent(c, SmsEnvoiReceiver::class.java).setAction(ACTION_ENVOYE).putExtra("client_id", clientId).putExtra("partie", i)
                accuses.add(PendingIntent.getBroadcast(c, (clientId.hashCode() * 31) + i, intent,
                    PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE))
            }
            if (parties.size == 1) sms.sendTextMessage(numero, null, texte, accuses[0], null)
            else sms.sendMultipartTextMessage(numero, null, parties, accuses, null)
        } catch (e: Exception) {
            terminer(c, clientId, false, "envoi impossible (" + (e.message ?: e.javaClass.simpleName).take(80) + ")")
        }
    }

    @Suppress("DEPRECATION")
    private fun gestionnaire(c: Context, puce: Int?): SmsManager =
        if (Build.VERSION.SDK_INT >= 31) {
            val sm = c.getSystemService(SmsManager::class.java)
            if (puce != null) sm.createForSubscriptionId(puce) else sm
        } else {
            if (puce != null) SmsManager.getSmsManagerForSubscriptionId(puce) else SmsManager.getDefault()
        }

    /** Résultat d'Android pour une partie du SMS. Le SMS est envoyé quand toutes ses parties le sont. */
    @Synchronized
    fun partieTraitee(c: Context, clientId: String, codeResultat: Int) {
        val o = lire(c, clientId) ?: return
        if (o.optString("etat") != ENVOI) return
        if (codeResultat != Activity.RESULT_OK) {
            terminer(c, clientId, false, raison(codeResultat))
            return
        }
        val recues = o.optInt("recues") + 1
        if (recues >= o.optInt("parties", 1)) terminer(c, clientId, true, "")
        else ecrire(c, clientId, o.put("recues", recues))
    }

    private fun raison(code: Int): String = when (code) {
        SmsManager.RESULT_ERROR_GENERIC_FAILURE -> "refusé par le réseau (crédit épuisé ?)"
        SmsManager.RESULT_ERROR_RADIO_OFF -> "mode avion ou réseau coupé"
        SmsManager.RESULT_ERROR_NO_SERVICE -> "pas de réseau"
        SmsManager.RESULT_ERROR_NULL_PDU -> "erreur du téléphone"
        else -> "erreur $code"
    }

    @Synchronized
    private fun terminer(c: Context, clientId: String, envoye: Boolean, erreur: String) {
        val o = (lire(c, clientId) ?: JSONObject().put("le", System.currentTimeMillis()))
            .put("etat", if (envoye) ENVOYE else ECHEC).put("erreur", erreur).put("a_signaler", true)
        ecrire(c, clientId, o)
        Thread { signaler(c.applicationContext, clientId) }.start()
    }

    /** Informe la caisse du résultat (réessayé au prochain envoi de la file s'il n'y a pas de réseau). */
    private fun signaler(c: Context, clientId: String) {
        val o = lire(c, clientId) ?: return
        if (!o.optBoolean("a_signaler")) return
        val rep = Api.statutSms(Reglages(c), clientId, o.optString("etat") == ENVOYE, o.optString("erreur"))
        // Accepté, ou refus définitif (demande inconnue…) : plus rien à signaler
        if (rep.ok || rep.statut == 404 || rep.statut == 422) {
            synchronized(this) { lire(c, clientId)?.let { ecrire(c, clientId, it.put("a_signaler", false)) } }
        }
    }

    /** Résultats pas encore transmis à la caisse (réseau coupé juste après l'envoi). */
    fun signalerEnAttente(c: Context) {
        val cles = prefs(c).all.keys.toList()
        for (cle in cles) if (lire(c, cle)?.optBoolean("a_signaler") == true) signaler(c, cle)
    }

    /** Oublie les SMS de plus de 2 jours. */
    private fun nettoyer(c: Context) {
        val limite = System.currentTimeMillis() - 2 * 24 * 3600 * 1000L
        val e = prefs(c).edit()
        for (cle in prefs(c).all.keys) if ((lire(c, cle)?.optLong("le") ?: 0L) < limite) e.remove(cle)
        e.apply()
    }
}

/** Résultat d'Android pour chaque partie d'un SMS envoyé par la puce (seul Android peut le déclencher : non exporté). */
class SmsEnvoiReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != SmsPuce.ACTION_ENVOYE) return
        val clientId = intent.getStringExtra("client_id") ?: return
        SmsPuce.partieTraitee(context.applicationContext, clientId, resultCode)
    }
}
