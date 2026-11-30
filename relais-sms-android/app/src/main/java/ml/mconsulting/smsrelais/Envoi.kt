package ml.mconsulting.smsrelais

import android.app.job.JobInfo
import android.app.job.JobScheduler
import android.content.ComponentName
import android.content.Context
import android.util.Log
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone
import java.util.concurrent.locks.ReentrantLock

/**
 * Envoi des SMS en file d'attente vers la caisse Laravel (POST /api/sms-relais)
 * et signal de vie périodique (POST /api/sms-relais/ping).
 *
 * Règle d'or : rien ne doit bloquer le relais.
 *  - un SMS refusé par la caisse (erreur propre à ce SMS) est repoussé en fin de file, les suivants partent ;
 *  - un problème général (pas de réseau, jeton refusé, trop de requêtes) arrête le tour sans rien perdre ;
 *  - deux tâches planifiées (renvoi avec attente progressive + passage toutes les 15 min) relancent l'envoi.
 */
object Envoi {
    private const val TAG = "RelaisSMS"
    const val JOB_RENVOI = 4201
    const val JOB_SIGNAL = 4202
    private const val ECHECS_CONSECUTIFS_MAX = 3

    private enum class Resultat { OK, REJETE, ECHEC_SMS, PROBLEME_GENERAL }

    // Un seul envoi à la fois (récepteur, tâches planifiées et bouton peuvent se chevaucher)
    private val verrouEnvoi = ReentrantLock()

    /** Date ISO 8601 en UTC, ex. 2026-11-30T09:55:12Z (le serveur la ramène à l'heure de Bamako). */
    fun iso8601(millis: Long): String {
        val f = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.US)
        f.timeZone = TimeZone.getTimeZone("UTC")
        return f.format(Date(millis))
    }

    /**
     * Envoie la file jusqu'à la date limite. Retourne true si la file est vide à la fin.
     * [attendre] = false (récepteur SMS) : si un envoi est déjà en cours, on ne l'attend pas ;
     * l'envoi en cours prendra aussi les SMS ajoutés entre-temps.
     * [depuisTache] = true : appelé par une tâche planifiée, qui gère elle-même sa reprogrammation.
     */
    fun viderFile(
        context: Context,
        limiteMillis: Long = Long.MAX_VALUE,
        attendre: Boolean = true,
        depuisTache: Boolean = false,
    ): Boolean {
        if (attendre) verrouEnvoi.lock() else if (!verrouEnvoi.tryLock()) return FileAttente.taille(context) == 0
        try {
            return viderFileVerrouille(context, limiteMillis, depuisTache)
        } finally {
            verrouEnvoi.unlock()
        }
    }

    private fun viderFileVerrouille(context: Context, limiteMillis: Long, depuisTache: Boolean): Boolean {
        val reglages = Reglages(context)
        val abandonnes = FileAttente.purgerAnciens(context)
        if (abandonnes > 0) {
            reglages.derniereErreur = "$abandonnes SMS non acceptés depuis plus de 7 jours ont été abandonnés."
        }
        if (!reglages.estConfigure) {
            reglages.derniereErreur = "Relais non configuré (adresse https:// et jeton requis)."
            return FileAttente.taille(context) == 0
        }

        val essayes = HashSet<String>()
        var echecsConsecutifs = 0
        while (System.currentTimeMillis() < limiteMillis && !Thread.currentThread().isInterrupted) {
            // Relu à chaque tour : les SMS arrivés pendant l'envoi partent dans le même passage
            val sms = FileAttente.tous(context).firstOrNull { it.id !in essayes } ?: break
            essayes.add(sms.id)
            when (envoyer(reglages, sms)) {
                Resultat.OK, Resultat.REJETE -> {
                    FileAttente.retirer(context, sms.id)
                    echecsConsecutifs = 0
                }
                Resultat.ECHEC_SMS -> {
                    FileAttente.repousser(context, sms.id) // ne bloque pas les suivants
                    if (++echecsConsecutifs >= ECHECS_CONSECUTIFS_MAX) break // caisse probablement en panne
                }
                Resultat.PROBLEME_GENERAL -> break
            }
        }

        val vide = FileAttente.taille(context) == 0
        if (!vide && !depuisTache) planifierRenvoi(context)
        return vide
    }

    private fun envoyer(reglages: Reglages, sms: FileAttente.Sms): Resultat {
        val corps = JSONObject()
            .put("id", sms.id)
            .put("expediteur", sms.expediteur.take(50))
            .put("message", sms.message)
            .put("recu_le", sms.recuLe)
            .put("appareil", reglages.appareil)
        if (sms.rattrapage) corps.put("rattrapage", true) // la caisse écarte ce qu'elle a déjà reçu
        val code = poster(reglages, reglages.url, corps)?.first ?: return Resultat.PROBLEME_GENERAL
        return when (code) {
            200, 201 -> {
                reglages.dernierEnvoiReussi = System.currentTimeMillis()
                reglages.derniereErreur = ""
                Resultat.OK
            }
            422, 413 -> {
                reglages.derniereErreur = "Un SMS a été refusé par la caisse (données invalides) et retiré de la file."
                Resultat.REJETE
            }
            else -> if (estProblemeGeneral(reglages, code)) Resultat.PROBLEME_GENERAL else {
                reglages.derniereErreur = "La caisse a répondu HTTP $code pour un SMS : il sera renvoyé plus tard, les autres continuent."
                Resultat.ECHEC_SMS
            }
        }
    }

    /**
     * Signal de vie : permet à la caisse de savoir que le relais fonctionne même sans SMS.
     * La réponse apporte les réglages gérés depuis la caisse (expéditeurs autorisés, nom du téléphone),
     * appliqués ici sans intervention sur le téléphone.
     */
    fun signalDeVie(context: Context) {
        val reglages = Reglages(context)
        if (!reglages.estConfigure) return
        // Expéditeurs de service écartés par le filtre : la caisse propose de les autoriser en un clic
        val ignores = org.json.JSONArray()
        reglages.ignoresASignaler().forEach {
            ignores.put(JSONObject().put("expediteur", it.expediteur).put("nombre", it.nombre).put("dernier", iso8601(it.dernier)))
        }
        val (code, corps) = poster(
            reglages, reglages.url + "/ping",
            JSONObject().put("appareil", reglages.appareil).put("expediteurs_ignores", ignores),
        ) ?: return
        if (code == 200) {
            reglages.dernierContact = System.currentTimeMillis()
            if (reglages.derniereErreur.startsWith("Jeton refusé")) reglages.derniereErreur = ""
            try {
                val reponse = JSONObject(corps)
                reponse.optJSONArray("expediteurs")?.let { liste ->
                    val avant = reglages.expediteursTexte.lines().map { it.trim() }.filter { it.isNotEmpty() }.toSet()
                    val apres = (0 until liste.length()).map { liste.optString(it).trim() }.filter { it.isNotEmpty() }
                    reglages.expediteursTexte = apres.joinToString("\n")
                    reglages.nettoyerIgnores()
                    // Expéditeur nouvellement autorisé dans la caisse : ses SMS des dernières 24 h sont rattrapés
                    // (la caisse écarte ceux qu'elle a déjà). Possible seulement avec la permission « Lire les SMS ».
                    val ajout = apres.any { it !in avant } || (avant.isNotEmpty() && apres.isEmpty())
                    if (ajout && context.checkSelfPermission(android.Manifest.permission.READ_SMS) == android.content.pm.PackageManager.PERMISSION_GRANTED) {
                        try { Rattrapage.mettreEnFile(context, 24) } catch (e: Exception) { Log.w(TAG, "Rattrapage impossible", e) }
                    }
                }
                reponse.optString("appareil").takeIf { it.isNotBlank() }?.let { reglages.appareil = it }
                reponse.optString("tete_de_pont").takeIf { it.isNotBlank() }?.let { reglages.teteDePont = it }
            } catch (e: Exception) {
                // réponse sans réglages (jeton global) : rien à appliquer
            }
        } else {
            estProblemeGeneral(reglages, code)
        }
    }

    /** Codes qui concernent toute la file (pas un SMS en particulier) ; renseigne le message d'erreur. */
    private fun estProblemeGeneral(reglages: Reglages, code: Int): Boolean {
        val message = when {
            code == 401 -> "Jeton refusé par la caisse (401) : vérifiez le jeton."
            code == 429 -> "Trop d'envois d'un coup (429) : la suite partira dans un instant."
            code in 300..399 -> "Adresse de la caisse incorrecte (redirection HTTP $code) : vérifiez l'adresse."
            code == 404 -> "Adresse de la caisse introuvable (404) : vérifiez l'adresse."
            code == 502 || code == 503 || code == 504 -> "Caisse momentanément indisponible (HTTP $code), nouvel essai plus tard."
            else -> return false
        }
        reglages.derniereErreur = message
        return true
    }

    /** POST JSON ; retourne (code HTTP, corps de la réponse), ou null si la caisse est injoignable (réseau, DNS, délai…). */
    private fun poster(reglages: Reglages, adresse: String, json: JSONObject): Pair<Int, String>? {
        var connexion: HttpURLConnection? = null
        return try {
            val corps = json.toString().toByteArray(Charsets.UTF_8)
            connexion = (URL(adresse).openConnection() as HttpURLConnection).apply {
                requestMethod = "POST"
                connectTimeout = 8000
                readTimeout = 8000
                doOutput = true
                instanceFollowRedirects = false
                setFixedLengthStreamingMode(corps.size)
                setRequestProperty("Content-Type", "application/json; charset=utf-8")
                setRequestProperty("Accept", "application/json")
                setRequestProperty("Authorization", "Bearer " + reglages.jeton)
            }
            connexion.outputStream.use { it.write(corps) }
            val code = connexion.responseCode
            reglages.dernierContact = System.currentTimeMillis()
            val flux = if (code < 400) connexion.inputStream else connexion.errorStream
            // Le signal de vie renvoie la liste des numéros acceptés (PDV, commerciaux, têtes de pont : plusieurs
            // milliers) : lecture limitée à 2 Mo
            val corpsReponse = flux?.use { lireAuPlus(it, 2 * 1024 * 1024) } ?: ""
            Pair(code, corpsReponse)
        } catch (e: Exception) {
            Log.w(TAG, "Caisse injoignable", e)
            reglages.derniereErreur = "Pas de connexion à la caisse (" + e.javaClass.simpleName + "), nouvel essai plus tard."
            null
        } finally {
            connexion?.disconnect()
        }
    }

    private fun lireAuPlus(flux: java.io.InputStream, max: Int): String {
        val sortie = java.io.ByteArrayOutputStream()
        val tampon = ByteArray(16 * 1024)
        while (sortie.size() < max) {
            val lu = flux.read(tampon, 0, minOf(tampon.size, max - sortie.size()))
            if (lu < 0) break
            sortie.write(tampon, 0, lu)
        }
        return String(sortie.toByteArray(), Charsets.UTF_8)
    }

    private fun planificateur(context: Context) =
        context.getSystemService(Context.JOB_SCHEDULER_SERVICE) as JobScheduler

    private fun dejaPlanifiee(context: Context, id: Int): Boolean =
        planificateur(context).allPendingJobs.any { it.id == id }

    /**
     * Programme un renvoi dès qu'un réseau est disponible (attente progressive en cas d'échec).
     * Jamais appelé depuis la tâche elle-même : reprogrammer une tâche en cours la remplacerait
     * sans attente et ferait tourner l'envoi en boucle.
     */
    fun planifierRenvoi(context: Context) {
        if (dejaPlanifiee(context, JOB_RENVOI)) return
        val tache = JobInfo.Builder(JOB_RENVOI, ComponentName(context, RenvoiJobService::class.java))
            .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
            .setBackoffCriteria(30_000L, JobInfo.BACKOFF_POLICY_EXPONENTIAL)
            .setPersisted(true)
            .build()
        planificateur(context).schedule(tache)
    }

    /** Passage toutes les 15 min : signal de vie + envoi de ce qui reste en file (filet de sécurité). */
    fun planifierSignal(context: Context) {
        if (dejaPlanifiee(context, JOB_SIGNAL)) return
        val tache = JobInfo.Builder(JOB_SIGNAL, ComponentName(context, RenvoiJobService::class.java))
            .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
            .setPeriodic(15 * 60_000L)
            .setPersisted(true)
            .build()
        planificateur(context).schedule(tache)
    }
}
