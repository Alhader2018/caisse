package ml.mconsulting.smsrelais

import android.content.Context
import android.net.Uri
import org.json.JSONObject

/**
 * Import du fichier de configuration téléchargé dans la caisse (Paramètres › Relais SMS) :
 * { "type": "relais-sms-config", "version": 1, "url": "https://…/api/sms-relais", "jeton": "…",
 *   "appareil": "…", "tete_de_pont": "…", "expediteurs": ["OrangeMoney"] }
 */
object Configuration {
    private const val TAILLE_MAX = 64 * 1024

    class Invalide(message: String) : Exception(message)

    /** Lit et applique le fichier ; retourne une phrase de confirmation, ou lève [Invalide]. */
    fun importer(context: Context, uri: Uri): String {
        val texte = try {
            context.contentResolver.openInputStream(uri)?.use { flux ->
                val octets = flux.readBytes()
                if (octets.size > TAILLE_MAX) throw Invalide("Fichier trop volumineux : ce n'est pas un fichier de configuration Relais SMS.")
                String(octets, Charsets.UTF_8)
            } ?: throw Invalide("Impossible d'ouvrir le fichier.")
        } catch (e: Invalide) {
            throw e
        } catch (e: Exception) {
            throw Invalide("Impossible de lire le fichier (" + e.javaClass.simpleName + ").")
        }
        return appliquer(context, texte)
    }

    fun appliquer(context: Context, texte: String): String {
        val json = try {
            JSONObject(texte.trimStart(Char(0xFEFF)).trim())
        } catch (e: Exception) {
            throw Invalide("Ce fichier n'est pas un fichier de configuration Relais SMS.")
        }
        if (json.optString("type") != "relais-sms-config") {
            throw Invalide("Ce fichier n'est pas un fichier de configuration Relais SMS.")
        }
        val url = json.optString("url").trim()
        val jeton = json.optString("jeton").trim()
        if (!url.startsWith("https://")) throw Invalide("Adresse de la caisse invalide dans le fichier (https:// obligatoire).")
        if (jeton.length < 32) throw Invalide("Jeton absent ou invalide dans le fichier.")

        val reglages = Reglages(context)
        reglages.url = url
        reglages.jeton = jeton
        json.optString("appareil").takeIf { it.isNotBlank() }?.let { reglages.appareil = it }
        reglages.teteDePont = json.optString("tete_de_pont")
        val expediteurs = json.optJSONArray("expediteurs")
        reglages.expediteursTexte = if (expediteurs == null) "" else
            (0 until expediteurs.length()).map { expediteurs.optString(it) }.filter { it.isNotBlank() }.joinToString("\n")
        reglages.derniereErreur = ""

        // Signal de vie et tâche périodique tout de suite
        Envoi.planifierSignal(context.applicationContext)
        return "Configuration importée : « " + reglages.appareil + " »" +
            (if (reglages.teteDePont.isNotEmpty()) " (" + reglages.teteDePont + ")" else "") + "."
    }
}
