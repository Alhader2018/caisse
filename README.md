# Caisse UV de la tête de pont

Application web progressive (**PWA**) fonctionnant **100 % hors ligne** (IndexedDB + Service Worker) avec **synchronisation bidirectionnelle** vers **PostgreSQL** sur hébergement **cPanel** (PHP 8+, sans Node.js ni étape de build).

## Fonctionnalités

- **Saisie rapide des opérations** : achat d'UV (espèces ou crédit), retour d'UV (espèces ou règlement de dette en UV), règlement de dette en espèces, envoi annulé (doublon), approvisionnement UV, versement banque / apport espèces.
- **Calculs automatiques instantanés** : Caisse théorique (espèces), Stock d'UV théorique, Crédit accordé aux PDV ce jour, et écarts de fermeture.
- **Clôture de journée** : fond de caisse, espèces comptées, stock UV du matin, solde UV opérateur à la fermeture — sauvegardés automatiquement à la sortie du champ (`blur`).
- **Comptes des PDV** : calcul multi-têtes de pont (jusqu'à 62 jours) selon la formule :
  `Dette = UV reçues − envois annulés (doublons) − payé en espèces − payé en UV`, avec export CSV.
- **Rapprochement opérateur (`.xlsx` / `.csv`)** : lecture **100 % locale** sur l'appareil (aucun envoi serveur), sélection automatique de l'onglet correspondant à la tête de pont, détection des opérations manquantes et ajout en 1 clic au journal.
- **Hors ligne & Synchronisation** : toutes les saisies sont stockées localement dans IndexedDB et placées en file d'attente ; elles se synchronisent automatiquement dès que la connexion revient (ou sur clic sur « Synchroniser »).
- **Paramètres dynamiques** : gestion des Têtes de pont, de l'annuaire PDV (avec import Excel/CSV) et des comptes utilisateurs (rôles `admin` et `caissier`).
- **Impression propre** : mise en page dédiée (`Aperçu avant impression`).

---

## Déploiement sur cPanel + PostgreSQL (5 minutes)

### 1. Créer la base PostgreSQL dans cPanel
1. Ouvrez **cPanel → PostgreSQL Databases**.
2. Créez une base de données (ex. `votreuser_caisse_uv`).
3. Créez un utilisateur PostgreSQL avec un mot de passe fort.
4. Associez l'utilisateur à la base avec **tous les privilèges (ALL PRIVILEGES)**.

### 2. Vérifier PHP 8+ et l'extension `pdo_pgsql`
1. Dans **cPanel → Select PHP Version** (ou *MultiPHP Manager*), choisissez **PHP 8.1, 8.2 ou 8.3**.
2. Dans l'onglet **Extensions**, vérifiez que **`pdo_pgsql`** (et `pgsql`, `json`, `mbstring`) sont bien cochées.

### 3. Envoyer les fichiers sur cPanel
1. Envoyez tout le contenu de ce dossier dans `public_html/` (ou dans un sous-domaine, ex. `caisse.votredomaine.com`) via le **Gestionnaire de fichiers cPanel** ou FTP/SFTP.
2. Assurez-vous que le fichier `.htaccess` est bien présent à la racine du dossier (dans le Gestionnaire de fichiers cPanel, cochez *Afficher les fichiers masqués / Show Hidden Files*).
3. Activez **HTTPS (SSL / AutoSSL)** sur votre domaine dans cPanel (**obligatoire** pour le Service Worker et l'installation PWA hors ligne).

### 4. Configurer la connexion PostgreSQL
1. Dupliquez `api/config.example.php` en **`api/config.local.php`**.
2. Modifiez `api/config.local.php` avec vos paramètres cPanel :
   ```php
   return [
       'db' => [
           'host'    => '127.0.0.1',
           'port'    => '5432',
           'name'    => 'votreuser_caisse_uv',
           'user'    => 'votreuser_dbuser',
           'pass'    => 'VOTRE_MOT_DE_PASSE_DB',
           'sslmode' => 'prefer',
       ],
       'app_secret'     => 'METTEZ_ICI_UNE_LONGUE_CHAINE_ALEATOIRE_64_CARACTERES',
       'token_ttl_days' => 30,
       'timezone'       => 'Africa/Bamako',
       'debug'          => false,
       'setup_key'      => 'UNE-CLE-TEMPORAIRE-POUR-INSTALLER',
   ];
   ```
   *(Le fichier `.htaccess` bloque automatiquement l'accès HTTP direct à `config.local.php` et au dossier `database/`.)*

### 5. Créer les tables et le premier compte Administrateur
- **Méthode rapide (navigateur)** :
  1. Ouvrez `https://votredomaine.com/scripts/setup.php`
  2. Saisissez votre `setup_key`, choisissez l'identifiant et le mot de passe du compte administrateur, puis validez.
  3. **Important sécurité** : supprimez `scripts/setup.php` juste après l'installation !
- **Méthode recommandée en production (Terminal cPanel / SSH)** : crée les tables et **uniquement** le compte administrateur (aucun compte de démonstration). Un mot de passe fort est généré et affiché une seule fois.
  ```bash
  cd ~/public_html
  php scripts/seed_admin.php admin "Prénom Nom"
  # Réinitialiser plus tard le mot de passe admin :
  php scripts/seed_admin.php admin "Prénom Nom" --reset
  ```
  Les comptes tête de pont et agents de saisie se créent ensuite dans l'application (Paramètres → Utilisateurs).

### 6. Utiliser hors ligne (Installation PWA)
1. Connectez-vous une première fois en ligne avec votre compte.
2. Sur Android (Chrome) ou PC (Chrome / Edge), cliquez sur **« Installer l'application »** dans la barre d'adresse.
3. L'application s'ouvre désormais même sans connexion internet, enregistre chaque opération localement et synchronise tout vers PostgreSQL au retour du réseau.

---

## Architecture technique

| Couche | Fichiers | Rôle |
| --- | --- | --- |
| Base PostgreSQL | `database/schema.sql` | Tables `users`, `tetes_de_pont`, `pdvs`, `operations`, `clotures`, `user_tokens` + index |
| API PHP 8 | `api/*.php`, `.htaccess` | Auth par jeton Bearer HMAC, endpoint `/api/sync` transactionnel idempotent, rapports PDV, admin |
| Stockage hors ligne | `js/db.js`, `js/sync.js`, `sw.js` | IndexedDB + file de synchronisation FIFO + Cache-First Service Worker |
| Métier & Excel | `js/calc.js`, `js/xlsx-reader.js`, `js/reconcile.js` | Calculs caisse/UV/dettes PDV + lecteur `.xlsx`/`.csv` natif sans dépendance |
| Interface PWA | `index.html`, `css/app.css`, `js/app.js`, `js/settings.js` | Interface responsive + feuille de style `@media print` |
