# Caisse UV Print — agent d'impression directe

Petit programme Windows installé sur chaque **poste de caisse**. Il reçoit les tickets
envoyés par l'application web (`https://caisse.sydraci.ml`) et les imprime directement sur
l'imprimante ticket : pas de fenêtre d'impression, coupe du papier et ouverture du tiroir-caisse.

```
Navigateur ──(1) GET /operations/{id}/ticket?format=escpos──▶ Laravel (ticket ESC/POS en base64)
     │
     └──(2) POST http://127.0.0.1:9310/print {data}──▶ Agent ──(3) RAW──▶ Imprimante ticket
```

Sans agent, ou si l'agent échoue, la caisse revient automatiquement à l'impression du
navigateur (ticket HTML 80 mm). Rien ne casse sur un poste qui n'a pas l'agent.

## Installation sur un poste de caisse

1. Installer le pilote Windows de l'imprimante ticket (Xprinter, Epson, …).
2. Dans la caisse : **Paramètres → Ticket de caisse → Télécharger l'agent pour Windows**.
3. Double-cliquer sur `CaisseUVPrint.exe`. Windows SmartScreen peut avertir (programme non signé) :
   « Informations complémentaires » → « Exécuter quand même ».
   L'agent se copie dans `%LOCALAPPDATA%\CaisseUVPrint`, démarre avec Windows et affiche
   une icône orange près de l'horloge. Aucun droit administrateur n'est nécessaire.
4. Clic droit sur l'icône → **Imprimante ticket** → choisir l'imprimante, puis
   **Imprimer un ticket de test**.
5. Dans la caisse, Paramètres → Ticket de caisse doit afficher « Agent détecté sur ce poste ».
   Au premier ticket, Chrome / Edge peut demander d'autoriser l'accès aux appareils du réseau
   local : répondre **Autoriser**.

Mise à jour : relancer simplement le nouveau `CaisseUVPrint.exe` téléchargé (l'ancien est remplacé).
Désinstallation : `"%LOCALAPPDATA%\CaisseUVPrint\CaisseUVPrint.exe" /desinstaller`, puis supprimer le dossier.

## Configuration

`%LOCALAPPDATA%\CaisseUVPrint\config.ini` (menu « Modifier la configuration… », redémarrer l'agent ensuite) :

| Clé | Rôle | Défaut |
|---|---|---|
| `imprimante` | Nom exact de l'imprimante Windows (vide = imprimante par défaut) | vide |
| `origines` | Adresses autorisées à imprimer, séparées par des virgules | `https://caisse.sydraci.ml` |
| `application` | Adresse ouverte par « Ouvrir la caisse » | `https://caisse.sydraci.ml` |
| `port` | Port local (doit rester 9310, valeur attendue par `public/js/ticket-print.js`) | `9310` |

Côté caisse, la largeur du papier (48 / 42 / 32 caractères) et l'ouverture du tiroir se règlent
par tête de pont dans Paramètres → Ticket de caisse.

## Sécurité

- Écoute uniquement sur `127.0.0.1` : injoignable depuis le réseau.
- Refuse toute page dont l'en-tête `Origin` n'est pas dans `origines` (un autre site ne peut ni imprimer ni détecter l'agent).
- Refuse tout en-tête `Host` autre que `127.0.0.1:9310` / `localhost:9310` (protection contre le DNS rebinding).
- Le ticket est produit par le serveur : les caractères de contrôle venus des saisies sont retirés.

## API locale

| Requête | Réponse |
|---|---|
| `GET /status` | `{"ok":true,"version":"1.0.0","printer":"…","printers":[…],"poste":"…"}` |
| `POST /print` `{"data":"<base64 ESC/POS>","titre":"Ticket"}` | `{"ok":true,"printer":"…"}` ou `{"ok":false,"error":"…"}` (HTTP 500) |

## Compiler

Aucun outil à installer : le compilateur C# de .NET Framework 4 est fourni avec Windows.

```powershell
powershell -ExecutionPolicy Bypass -File agent\build.ps1
```

Le fichier produit, `public/telechargements/CaisseUVPrint.exe`, est proposé au téléchargement dans
Paramètres → Ticket de caisse dès qu'il est présent sur le serveur. Le code est écrit en C# 5
(pas d'interpolation `$"…"`, pas de `?.`) pour rester compatible avec ce compilateur.
