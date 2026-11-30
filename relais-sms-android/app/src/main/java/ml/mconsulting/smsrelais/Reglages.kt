package ml.mconsulting.smsrelais

import android.content.Context
import android.content.SharedPreferences
import android.os.Build

/** Réglages saisis sur l'écran principal (adresse de la caisse, jeton, expéditeurs autorisés, nom de l'appareil). */
class Reglages(context: Context) {
    private val prefs: SharedPreferences =
        context.applicationContext.getSharedPreferences("reglages", Context.MODE_PRIVATE)

    var url: String
        get() = prefs.getString("url", "") ?: ""
        // Sans « / » final ni « /ping » : une barre finale provoque une redirection que l'envoi ne suit pas
        set(v) = prefs.edit().putString("url", v.trim().trimEnd('/').removeSuffix("/ping")).apply()

    var jeton: String
        get() = prefs.getString("jeton", "") ?: ""
        set(v) = prefs.edit().putString("jeton", v.trim()).apply()

    /** Liste brute saisie par l'utilisateur : un expéditeur par ligne ou séparés par des virgules. */
    var expediteursTexte: String
        get() = prefs.getString("expediteurs", "") ?: ""
        set(v) = prefs.edit().putString("expediteurs", v).apply()

    var appareil: String
        get() = prefs.getString("appareil", null)?.takeIf { it.isNotBlank() }
            ?: "${Build.MANUFACTURER} ${Build.MODEL}".take(100)
        set(v) = prefs.edit().putString("appareil", v.trim().take(100)).apply()

    /** Tête de pont du téléphone (information transmise par la caisse, affichée à l'écran). */
    var teteDePont: String
        get() = prefs.getString("tete_de_pont", "") ?: ""
        set(v) = prefs.edit().putString("tete_de_pont", v.trim().take(120)).apply()

    val estConfigure: Boolean
        get() = url.startsWith("https://") && jeton.isNotEmpty()

    private fun expediteurs(): List<String> =
        expediteursTexte.split(',', ';', '\n').map { it.trim() }.filter { it.isNotEmpty() }

    /** Liste vide = tous les expéditeurs sont relayés. */
    fun expediteurAutorise(expediteur: String): Boolean {
        val liste = expediteurs()
        if (liste.isEmpty()) return true
        val recu = expediteur.trim()
        val chiffresRecus = recu.filter { it.isDigit() }
        return liste.any { autorise ->
            if (autorise.equals(recu, ignoreCase = true)) return@any true
            // Numéro : l'expéditeur reçu « +22370000000 » correspond au numéro autorisé « 70000000 »
            // (indicatif en plus). L'inverse est refusé : « 0000 » ne correspond pas à « 70000000 ».
            val estNumero = autorise.all { it.isDigit() || it == '+' || it == ' ' }
            val chiffres = autorise.filter { it.isDigit() }
            estNumero && chiffres.length >= 4 && chiffresRecus.endsWith(chiffres)
        }
    }

    // État affiché à l'écran
    var dernierEnvoiReussi: Long
        get() = prefs.getLong("dernier_ok", 0L)
        set(v) = prefs.edit().putLong("dernier_ok", v).apply()

    /** Dernière réponse reçue de la caisse, quelle qu'elle soit (SMS ou signal de vie). */
    var dernierContact: Long
        get() = prefs.getLong("dernier_contact", 0L)
        set(v) = prefs.edit().putLong("dernier_contact", v).apply()

    var derniereErreur: String
        get() = prefs.getString("derniere_erreur", "") ?: ""
        set(v) = prefs.edit().putString("derniere_erreur", v).apply()
}
