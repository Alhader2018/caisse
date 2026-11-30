package ml.mconsulting.smsrelais

import android.app.job.JobParameters
import android.app.job.JobService

/**
 * Deux tâches planifiées :
 *  - JOB_RENVOI : renvoie la file quand le réseau revient (attente progressive tant qu'il reste des SMS) ;
 *  - JOB_SIGNAL : toutes les 15 min, signal de vie à la caisse puis envoi de ce qui reste en file.
 * Elles ne se reprogramment jamais elles-mêmes (jobFinished s'en charge).
 */
class RenvoiJobService : JobService() {

    @Volatile private var fil: Thread? = null

    override fun onStartJob(params: JobParameters): Boolean {
        fil = Thread {
            var vide = false
            try {
                if (params.jobId == Envoi.JOB_SIGNAL) Envoi.signalDeVie(applicationContext)
                vide = Envoi.viderFile(applicationContext, System.currentTimeMillis() + 5 * 60_000L, depuisTache = true)
            } catch (e: Exception) {
                // on réessaiera
            }
            // La tâche périodique revient d'elle-même ; seule la tâche de renvoi demande un nouvel essai
            jobFinished(params, params.jobId == Envoi.JOB_RENVOI && !vide)
        }.also { it.start() }
        return true
    }

    override fun onStopJob(params: JobParameters): Boolean {
        fil?.interrupt()
        return params.jobId == Envoi.JOB_RENVOI && FileAttente.taille(applicationContext) > 0
    }
}
