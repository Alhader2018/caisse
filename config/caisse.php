<?php

return [
    /*
     * Heure à partir de laquelle une session de la veille non clôturée bloque la saisie.
     * Ex. « 04:00 » : la session du 29/11 accepte encore des saisies jusqu'au 30/11 à 04:00.
     */
    'heure_bascule' => env('CAISSE_HEURE_BASCULE', '04:00'),

    /*
     * Montant à partir duquel une saisie doit être confirmée (erreur de zéros, ex. « 2million 500 » lu 500 000 000 F).
     */
    'montant_eleve' => (int) env('CAISSE_MONTANT_ELEVE', 20000000),

    /*
     * Opérations d'une tête de pont validées par elle-même : signalées à l'administrateur à partir de ce montant.
     */
    'seuil_controle' => (int) env('CAISSE_SEUIL_CONTROLE', 5000000),

    /*
     * Sauvegardes de la base (commande « php artisan caisse:sauvegarde »).
     */
    'sauvegarde' => [
        'dossier'      => storage_path('app/sauvegardes'),
        'garder_jours' => (int) env('CAISSE_SAUVEGARDE_JOURS', 30),
        // Chemin de pg_dump si l'hébergement ne l'a pas dans le PATH (ex. /usr/pgsql-15/bin/pg_dump)
        'pg_dump'      => env('CAISSE_PG_DUMP', 'pg_dump'),
    ],
];
