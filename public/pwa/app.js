/*
 * SYDRACI — version web des commerciaux (iPhone et tout navigateur), installable sur l'écran d'accueil.
 * Même parcours que l'application Android, sur la même API /api/commercial :
 *   première fois : numéro privé → code reçu par SMS → code PIN choisi (deux fois) ;
 *   ensuite : code PIN → accueil (soldes du jour, Envoi UV / Retour / Versement, Mes demandes, Reporting Orange).
 * Le jeton du téléphone est gardé dans le navigateur ; la session (code PIN) se verrouille après 5 minutes d'inactivité.
 * Sans réseau, une demande est gardée et repart toute seule (identifiant client_id : jamais de doublon).
 * Le SMS à la tête de pont part par la caisse (Orange) ; si la tête de pont n'accepte que la puce du commercial,
 * le SMS est préparé dans Messages et le commercial touche Envoyer (un iPhone n'envoie pas de SMS tout seul).
 */
(function () {
    'use strict';

    var app = document.getElementById('app');
    var API = app.dataset.api;
    var LOGO = app.dataset.logo;
    var VERSION = app.dataset.version || '';
    var VERROU_MS = 5 * 60 * 1000;
    var LIB = { achat: 'Envoi UV', retrait: 'Retour', versement: 'Versement' };
    var CLS = { achat: 'achat', retrait: 'retrait', versement: 'versement' };
    var K = { jeton: 'sy.jeton', tel: 'sy.tel', profil: 'sy.profil', file: 'sy.file', recents: 'sy.recents' };

    var LS = {
        get: function (k, d) { try { var v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
        set: function (k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* stockage plein ou privé */ } },
        del: function (k) { try { localStorage.removeItem(k); } catch (e) { /* rien */ } }
    };
    var session = sessionStorage.getItem('sy.session') || '';
    var profil = LS.get(K.profil, null);
    var codeSms = '';
    var form = { type: 'achat', numero: '', montant: '', nom: '' };
    var activite = Date.now();
    var ecran = '';
    var envoiFileEnCours = false;

    // ------------------------------------------------------------------ outils

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]; });
    }
    function montant(n) {
        n = Math.round(Number(n) || 0);
        var s = String(Math.abs(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
        return (n < 0 ? '-' : '') + s + ' F';
    }
    function num8(s) {
        var d = String(s || '').replace(/\D/g, '');
        if (d.length === 13 && d.indexOf('00223') === 0) d = d.slice(5);
        if (d.length === 11 && d.indexOf('223') === 0) d = d.slice(3);
        return d;
    }
    function valide(n) { return /^[5-9]\d{7}$/.test(n); }
    function affiche(n) { return String(n || '').replace(/(\d{2})(?=\d)/g, '$1 '); }
    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function aujourdhui() { return iso(new Date()); }
    function decaler(jour, n) { var d = new Date(jour + 'T12:00:00'); d.setDate(d.getDate() + n); return iso(d); }
    function libelleJour(jour) {
        if (jour === aujourdhui()) return "Aujourd'hui";
        if (jour === decaler(aujourdhui(), -1)) return 'Hier';
        var d = new Date(jour + 'T12:00:00');
        return d.toLocaleDateString('fr-FR', { weekday: 'short', day: '2-digit', month: '2-digit' });
    }
    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 3 | 8)).toString(16);
        });
    }
    function estIos() { return /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1); }
    function installee() { return window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches; }
    function appareil() {
        var ua = navigator.userAgent;
        return (/iPhone/.test(ua) ? 'iPhone' : /iPad/.test(ua) ? 'iPad' : /Android/.test(ua) ? 'Android' : 'Navigateur') + ' (web)';
    }
    function toast(t) {
        var el = document.createElement('div');
        el.className = 'toast';
        el.textContent = t;
        document.body.appendChild(el);
        setTimeout(function () { el.remove(); }, 2600);
    }
    function rendre(nom, html) {
        ecran = nom;
        app.innerHTML = html;
        window.scrollTo(0, 0);
    }
    function $(sel) { return app.querySelector(sel); }
    function sur(sel, ev, fn) { var el = $(sel); if (el) el.addEventListener(ev, fn); return el; }

    // ------------------------------------------------------------------ API

    function api(methode, chemin, corps, bearer) {
        var headers = { 'Accept': 'application/json' };
        if (corps) headers['Content-Type'] = 'application/json';
        if (bearer) headers['Authorization'] = 'Bearer ' + bearer;
        return fetch(API + chemin, { method: methode, headers: headers, body: corps ? JSON.stringify(corps) : undefined, cache: 'no-store', credentials: 'omit' })
            .then(function (r) {
                return r.json().catch(function () { return null; }).then(function (json) {
                    var ok = r.ok && (!json || json.ok !== false);
                    return { statut: r.status, ok: ok, json: json, erreur: ok ? null : ((json && json.error) || (r.status === 429 ? 'Trop d’essais : patientez une minute.' : 'Erreur de la caisse (' + r.status + ').')) };
                });
            })
            .catch(function () { return { statut: 0, ok: false, json: null, erreur: 'Pas de connexion à la caisse : vérifiez internet.' }; });
    }
    function apiSession(methode, chemin, corps) {
        return api(methode, chemin, corps, session).then(function (r) {
            if (r.statut === 401) {
                fermerSession();
                if (ecran !== 'pin') afficherPin('Session terminée : retapez votre code PIN.');
            }
            return r;
        });
    }
    function ouvrirSession(json) {
        session = json.session;
        sessionStorage.setItem('sy.session', session);
        majProfil(json);
        activite = Date.now();
    }
    function fermerSession() {
        session = '';
        sessionStorage.removeItem('sy.session');
    }
    function majProfil(json) {
        profil = profil || {};
        ['commercial', 'tete_de_pont', 'portefeuille', 'petit_montant_max', 'soldes', 'sms_puce', 'sms_orange'].forEach(function (k) {
            if (json && k in json) profil[k] = json[k];
        });
        LS.set(K.profil, profil);
    }
    function nomCommercial() { return (profil && profil.commercial && profil.commercial.nom) || 'SYDRACI'; }
    function puceSeule() { return !!(profil && profil.sms_puce && profil.sms_orange === false); }

    // ------------------------------------------------------------------ clavier (numéro, code SMS, code PIN)

    function clavier(o) {
        var saisie = '';
        var nom = o.nom;
        var classes = o.longueur === 8 ? 'cases large' : o.longueur === 6 ? 'cases six' : 'cases';
        var cases = '';
        for (var i = 0; i < o.longueur; i++) cases += '<span></span>';
        rendre(nom,
            '<div class="ecran marine">' +
            (o.avant || '') +
            '<img class="logo" src="' + esc(LOGO) + '" alt="">' +
            '<h1>' + esc(o.titre) + '</h1>' +
            '<p class="sous">' + esc(o.sous || '') + '</p>' +
            '<div class="' + classes + '" id="cases">' + cases + '</div>' +
            '<div class="message' + (o.ok ? ' ok' : ' erreur') + '" id="msg">' + esc(o.message || '') + '</div>' +
            '<div class="clavier" id="clavier">' +
            ['1', '2', '3', '4', '5', '6', '7', '8', '9', '', '0', '⌫'].map(function (t) {
                return '<button type="button" class="' + (t === '' ? 'vide' : t === '⌫' ? 'effacer' : '') + '" data-t="' + t + '"' + (t === '' ? ' disabled' : '') + '>' + t + '</button>';
            }).join('') +
            '</div>' +
            (o.liens || []).map(function (l, i) { return '<button type="button" class="lien" data-lien="' + i + '">' + esc(l.texte) + '</button>'; }).join('') +
            '</div>');
        var spans = app.querySelectorAll('#cases span');
        function dessiner() {
            for (var i = 0; i < spans.length; i++) {
                var c = saisie.charAt(i);
                spans[i].textContent = c ? (o.masque ? '•' : c) : '';
                spans[i].className = c ? 'plein' : '';
            }
        }
        var occupe = false;
        function touche(t) {
            if (occupe || ecran !== nom) return;
            if (t === '⌫') { saisie = saisie.slice(0, -1); dessiner(); return; }
            if (!/^\d$/.test(t) || saisie.length >= o.longueur) return;
            saisie += t;
            dessiner();
            if (saisie.length === o.longueur) {
                occupe = true;
                var valeur = saisie;
                setTimeout(function () {
                    Promise.resolve(o.complet(valeur, function (message) {
                        // Erreur : on efface et on réaffiche le message
                        saisie = '';
                        dessiner();
                        var m = $('#msg');
                        if (m) { m.className = 'message erreur'; m.textContent = message || ''; }
                    })).then(function () { occupe = false; }, function () { occupe = false; });
                }, 120);
            }
        }
        sur('#clavier', 'click', function (e) { var b = e.target.closest('button[data-t]'); if (b) touche(b.dataset.t); });
        app.querySelectorAll('[data-lien]').forEach(function (b) { b.addEventListener('click', function () { o.liens[+b.dataset.lien].action(); }); });
        clavierPhysique = function (e) {
            if (e.key === 'Backspace') touche('⌫'); else if (/^\d$/.test(e.key)) touche(e.key);
        };
        dessiner();
    }
    var clavierPhysique = null;
    document.addEventListener('keydown', function (e) {
        if (clavierPhysique && /^(numero|code|choixPin|confirmPin|pin)$/.test(ecran)) clavierPhysique(e);
    });

    // ------------------------------------------------------------------ activation

    function aideInstallation() {
        if (installee()) return '';
        return estIos()
            ? '<div class="installer">Pour l\'installer : touchez <b>Partager</b> (carré avec une flèche) puis <b>« Sur l\'écran d\'accueil »</b>, et ouvrez <b>SYDRACI</b> depuis l\'icône. Faites l\'activation dans l\'application installée.</div>'
            : '<div class="installer">Astuce : menu du navigateur › <b>« Ajouter à l\'écran d\'accueil »</b> pour l\'ouvrir comme une application.</div>';
    }

    function afficherNumero(message) {
        clavier({
            nom: 'numero', longueur: 8, titre: 'Activer SYDRACI', sous: 'Tapez votre numéro privé (celui donné à votre tête de pont)',
            avant: aideInstallation(), message: message,
            complet: function (n, erreur) {
                if (!valide(n)) return erreur('Numéro invalide : 8 chiffres, par exemple 76 12 34 56.');
                return api('POST', '/activation', { telephone: n }).then(function (r) {
                    if (!r.ok && r.statut !== 429) return erreur(r.erreur);
                    LS.set(K.tel, n);
                    afficherCodeSms(r.ok ? r.json.message : r.erreur, r.ok);
                });
            }
        });
    }

    function afficherCodeSms(message, ok) {
        var tel = LS.get(K.tel, '');
        clavier({
            nom: 'code', longueur: 6, titre: 'Code reçu par SMS', sous: 'Envoyé au ' + affiche(tel) + ' : tapez les 6 chiffres', message: message, ok: ok,
            complet: function (c) { codeSms = c; afficherChoixPin(); },
            liens: [
                { texte: 'Renvoyer le code', action: function () {
                    api('POST', '/activation', { telephone: tel }).then(function (r) { afficherCodeSms(r.ok ? r.json.message : r.erreur, r.ok); });
                } },
                { texte: 'Changer de numéro', action: function () { afficherNumero(); } }
            ]
        });
    }

    function afficherChoixPin(message) {
        clavier({
            nom: 'choixPin', longueur: 4, masque: true, titre: 'Choisissez votre code PIN', sous: '4 chiffres, à garder pour vous', message: message,
            complet: function (p, erreur) {
                if (/^(\d)\1{3}$/.test(p) || p === '1234' || p === '4321') return erreur('Code PIN trop simple (1234, 0000…) : choisissez-en un autre.');
                afficherConfirmationPin(p);
            }
        });
    }

    function afficherConfirmationPin(choisi) {
        clavier({
            nom: 'confirmPin', longueur: 4, masque: true, titre: 'Retapez le code PIN', sous: 'Pour être sûr de ne pas vous tromper',
            complet: function (p) {
                if (p !== choisi) return afficherChoixPin('Les deux codes ne sont pas pareils : recommencez.');
                return api('POST', '/activation/confirmer', { telephone: LS.get(K.tel, ''), code: codeSms, pin: p, appareil: appareil() }).then(function (r) {
                    if (r.ok) {
                        LS.set(K.jeton, r.json.jeton);
                        ouvrirSession(r.json);
                        toast('Application activée');
                        return afficherAccueil();
                    }
                    var code = r.json && r.json.code;
                    if (code === 'pin_simple') return afficherChoixPin(r.erreur);
                    if (code === 'code_faux' || code === 'code_expire') return afficherCodeSms(r.erreur);
                    if (r.statut === 0) return afficherChoixPin(r.erreur);
                    afficherNumero(r.erreur);
                });
            }
        });
    }

    // ------------------------------------------------------------------ code PIN

    function afficherPin(message) {
        fermerSession();
        clavier({
            nom: 'pin', longueur: 4, masque: true, titre: 'Bonjour ' + nomCommercial(), sous: 'Tapez votre code PIN', message: message,
            complet: function (p, erreur) {
                return api('POST', '/connexion', { pin: p, appareil: appareil() }, LS.get(K.jeton, '')).then(function (r) {
                    if (r.ok) { ouvrirSession(r.json); return afficherAccueil(); }
                    if (r.statut === 401) { LS.del(K.jeton); return afficherNumero(r.erreur); }
                    erreur(r.erreur);
                });
            },
            liens: [{ texte: 'Réactiver avec mon numéro (code oublié, autre numéro)', action: reinitialiser }]
        });
    }

    function reinitialiser() {
        if (!confirm('Réactiver l’application ? Vous recevrez un nouveau code par SMS. Si l’application est bloquée, votre tête de pont doit d’abord la réinitialiser.')) return;
        var file = LS.get(K.file, []);
        if (file.length && !confirm(file.length + ' demande(s) pas encore envoyée(s) seront perdues. Continuer ?')) return;
        [K.jeton, K.profil, K.file].forEach(LS.del);
        profil = null;
        fermerSession();
        afficherNumero();
    }

    // ------------------------------------------------------------------ pages claires (barre + menu)

    function page(nom, titre, contenu, opts) {
        opts = opts || {};
        rendre(nom,
            '<div class="ecran">' +
            '<div class="barre" style="' + (opts.couleur ? 'background:' + opts.couleur : '') + '">' +
            (opts.retour ? '<button type="button" id="btnRetour" aria-label="Retour">‹</button>' : '<button type="button" id="btnMenu" aria-label="Menu">☰</button>') +
            '<h2>' + esc(titre) + '</h2></div>' +
            '<div class="contenu">' + contenu + '</div></div>');
        sur('#btnRetour', 'click', opts.retour || function () {});
        sur('#btnMenu', 'click', ouvrirMenu);
    }

    function ouvrirMenu() {
        var voile = document.createElement('div');
        voile.className = 'voile';
        var menu = document.createElement('div');
        menu.className = 'menu';
        var tdp = (profil && profil.tete_de_pont && profil.tete_de_pont.nom) || '';
        menu.innerHTML =
            '<div class="tete"><strong>' + esc(nomCommercial()) + '</strong><span>' + esc(tdp ? 'Tête de pont : ' + tdp : '') + '</span></div>' +
            '<button type="button" class="el" data-m="accueil">🏠 Accueil</button>' +
            '<button type="button" class="el" data-m="demandes">📋 Mes demandes</button>' +
            '<button type="button" class="el" data-m="reporting">📊 Reporting Orange</button>' +
            (installee() ? '' : '<button type="button" class="el" data-m="installer">📲 Installer sur l’écran d’accueil</button>') +
            '<button type="button" class="el" data-m="verrouiller">🔒 Verrouiller</button>' +
            '<div class="pied">SYDRACI web · ' + esc(VERSION) + '</div>';
        function fermer() { voile.remove(); menu.remove(); }
        voile.addEventListener('click', fermer);
        menu.addEventListener('click', function (e) {
            var b = e.target.closest('[data-m]');
            if (!b) return;
            fermer();
            ({
                accueil: afficherAccueil,
                demandes: function () { afficherHistorique(aujourdhui()); },
                reporting: function () { afficherReporting('MOIS'); },
                installer: function () {
                    alert(estIos()
                        ? 'Dans Safari : touchez Partager (carré avec une flèche), puis « Sur l’écran d’accueil ». Ouvrez ensuite SYDRACI depuis l’icône et réactivez-la avec votre numéro.'
                        : 'Dans le menu du navigateur : « Ajouter à l’écran d’accueil » ou « Installer l’application ».');
                },
                verrouiller: function () { afficherPin(); }
            })[b.dataset.m]();
        });
        document.body.appendChild(voile);
        document.body.appendChild(menu);
    }

    // ------------------------------------------------------------------ accueil

    function carteSoldes(s) {
        if (!s) return '';
        var lignes = ['achat', 'retrait', 'versement'].map(function (t) {
            var x = s[t] || { nombre: 0, montant: 0, valide: 0, en_attente: 0 };
            var sous = x.nombre ? x.nombre + ' demande' + (x.nombre > 1 ? 's' : '') + ' · ' + montant(x.valide) + ' validé' + (x.en_attente ? ' · ' + x.en_attente + ' en attente' : '') : 'aucune demande';
            return '<div class="ligne"><div class="lib c-' + t + '">' + LIB[t] + '<small>' + esc(sous) + '</small></div><div class="val c-' + t + '">' + montant(x.montant) + '</div></div>';
        }).join('');
        return '<div class="carte soldes"><h3>Mes soldes du jour</h3>' + lignes + '</div>';
    }

    function afficherAccueil() {
        if (!session) return afficherPin();
        var file = LS.get(K.file, []);
        var refusees = file.filter(function (d) { return d.erreur; }).length;
        var bandeau = file.length
            ? '<div class="bandeau' + (refusees ? ' rouge' : '') + '" id="bandeauFile">' + (refusees
                ? refusees + ' demande(s) refusée(s) : touchez pour voir'
                : file.length + ' demande(s) en attente de réseau : elles partiront toutes seules') + '</div>'
            : '';
        page('accueil', nomCommercial(),
            bandeau +
            '<div id="soldes">' + carteSoldes(profil && profil.soldes) + '</div>' +
            '<button type="button" class="gros achat" data-type="achat"><span class="ic">↑</span>ENVOI UV</button>' +
            '<button type="button" class="gros retrait" data-type="retrait"><span class="ic">↓</span>RETOUR</button>' +
            '<button type="button" class="gros versement" data-type="versement"><span class="ic">💵</span>VERSEMENT</button>' +
            '<button type="button" class="bouton blanc" id="btnDemandes" style="margin-top:20px">Mes demandes du jour</button>');
        app.querySelectorAll('[data-type]').forEach(function (b) {
            b.addEventListener('click', function () { form = { type: b.dataset.type, numero: '', montant: '', nom: '' }; afficherFormulaire(); });
        });
        sur('#btnDemandes', 'click', function () { afficherHistorique(aujourdhui()); });
        sur('#bandeauFile', 'click', function () { afficherHistorique(aujourdhui()); });
        envoyerFile();
        apiSession('GET', '/demandes?date=' + aujourdhui()).then(function (r) {
            if (!r.ok || ecran !== 'accueil') return;
            if (r.json.soldes) { majProfil({ soldes: r.json.soldes }); $('#soldes').innerHTML = carteSoldes(r.json.soldes); }
            var n = (r.json.demandes || []).length + LS.get(K.file, []).filter(function (d) { return !d.erreur; }).length;
            $('#btnDemandes').textContent = 'Mes demandes du jour (' + n + ')';
        });
    }

    // ------------------------------------------------------------------ formulaire

    function annuaire() {
        var liste = ((profil && profil.portefeuille) || []).map(function (p) { return { numero: p.numero, nom: p.nom || '', pf: true }; });
        LS.get(K.recents, []).forEach(function (r) {
            if (!liste.some(function (p) { return p.numero === r.numero; })) liste.push({ numero: r.numero, nom: r.nom || '', pf: false });
        });
        return liste;
    }
    function nomPour(n) {
        var p = annuaire().filter(function (x) { return x.numero === n; })[0];
        return p ? p.nom : '';
    }

    function afficherFormulaire() {
        var t = form.type;
        var versement = t === 'versement';
        var couleur = { achat: '#F47D03', retrait: '#022C7B', versement: '#1E8E4F' }[t];
        page('formulaire', LIB[t],
            (versement ? '<p class="aide" style="margin:0 0 4px">Espèces que vous remettez à votre tête de pont. Elle confirmera la réception dans la caisse.</p>' : '') +
            (versement ? '' :
                '<label class="etiq" for="numero" style="margin-top:0">NUMÉRO DU PDV</label>' +
                '<input class="champ" id="numero" type="tel" inputmode="numeric" autocomplete="off" placeholder="8 chiffres" value="' + esc(form.numero) + '">' +
                '<div class="aide" id="nomPdv"></div>' +
                '<div class="suggestions" id="sugg" hidden></div>' +
                '<label class="etiq" for="nom">NOM DU PDV (FACULTATIF)</label>' +
                '<input class="champ petit" id="nom" type="text" autocomplete="off" maxlength="120" placeholder="Ex. Boutique Awa" value="' + esc(form.nom) + '">') +
            '<label class="etiq" for="montant"' + (versement ? ' style="margin-top:10px"' : '') + '>MONTANT (FCFA)</label>' +
            '<input class="champ" id="montant" type="text" inputmode="numeric" autocomplete="off" placeholder="Ex. 1500000" value="' + esc(form.montant) + '">' +
            '<div class="apercu" id="apercu" style="color:' + couleur + '"></div>' +
            '<button type="button" class="bouton" id="btnEnvoyer" style="background:' + couleur + ';min-height:60px;font-size:19px">Envoyer</button>',
            { couleur: couleur, retour: afficherAccueil });

        var champNumero = $('#numero'), champNom = $('#nom'), champMontant = $('#montant'), btn = $('#btnEnvoyer');
        function ok() {
            var m = parseInt(String(form.montant).replace(/\D/g, ''), 10);
            return (versement || valide(num8(form.numero))) && m >= 100;
        }
        function suggestions() {
            var zone = $('#sugg');
            if (!zone) return;
            var q = String(form.numero).replace(/\D/g, '');
            var n = num8(form.numero);
            if (valide(n) || document.activeElement !== champNumero) { zone.hidden = true; return; }
            var liste = annuaire().filter(function (p) { return !q || p.numero.indexOf(q) !== -1; }).slice(0, 8);
            zone.hidden = !liste.length;
            zone.innerHTML = liste.map(function (p) {
                return '<button type="button" data-n="' + esc(p.numero) + '"><b>' + esc(affiche(p.numero)) + '</b><span>' + esc(p.nom) + '</span></button>';
            }).join('');
        }
        function maj() {
            if (champNumero) {
                var n = num8(form.numero);
                champNumero.className = 'champ' + (valide(n) ? ' ok' : n.length >= 8 ? ' ko' : '');
                var connu = valide(n) ? nomPour(n) : '';
                if (connu && !form.nom) { form.nom = connu; champNom.value = connu; }
                $('#nomPdv').textContent = valide(n)
                    ? (annuaire().some(function (p) { return p.numero === n && p.pf; }) ? '✓ Dans votre portefeuille' : (profil && (profil.portefeuille || []).length ? '⚠ Pas dans votre portefeuille' : ''))
                    : (n.length >= 8 ? 'Numéro invalide : 8 chiffres commençant par 5 à 9.' : '');
                suggestions();
            }
            var m = parseInt(String(form.montant).replace(/\D/g, ''), 10);
            $('#apercu').textContent = m ? montant(m) : '';
            btn.disabled = !ok();
        }
        if (champNumero) {
            champNumero.addEventListener('input', function () { form.numero = champNumero.value; form.nom = ''; champNom.value = ''; maj(); });
            champNumero.addEventListener('focus', suggestions);
            champNumero.addEventListener('blur', function () { setTimeout(suggestions, 200); });
            champNom.addEventListener('input', function () { form.nom = champNom.value; });
            sur('#sugg', 'click', function (e) {
                var b = e.target.closest('[data-n]');
                if (!b) return;
                form.numero = b.dataset.n; champNumero.value = form.numero;
                form.nom = nomPour(form.numero); champNom.value = form.nom;
                champMontant.focus();
                maj();
            });
        }
        champMontant.addEventListener('input', function () { form.montant = champMontant.value; maj(); });
        btn.addEventListener('click', function () { if (ok()) afficherConfirmation(); });
        maj();
        setTimeout(function () { (versement || form.numero ? champMontant : champNumero).focus(); }, 50);
    }

    function afficherConfirmation() {
        var t = form.type;
        var versement = t === 'versement';
        var couleur = { achat: '#F47D03', retrait: '#022C7B', versement: '#1E8E4F' }[t];
        var n = versement ? '' : num8(form.numero);
        var m = parseInt(String(form.montant).replace(/\D/g, ''), 10);
        var nom = versement ? '' : String(form.nom || '').trim();
        var petit = m <= ((profil && profil.petit_montant_max) || 25000);
        var pf = (profil && profil.portefeuille) || [];
        var hors = !versement && pf.length && !pf.some(function (p) { return p.numero === n; });
        page('confirmation', LIB[t],
            '<h3 style="margin:4px 0 0;font-size:21px">Envoyer cette demande ?</h3>' +
            '<div class="carte recap" style="margin-top:14px"><div class="type" style="color:' + couleur + '">' + LIB[t] + '</div>' +
            '<div class="montant">' + montant(m) + '</div>' +
            '<div class="pdv">' + (versement ? 'Espèces remises à la tête de pont' : 'PDV <b>' + esc(affiche(n)) + '</b> ' + esc(nom)) + '</div></div>' +
            (petit ? '<div class="alerte">Montant très petit : ce n\'est pas des milliers ?</div>' : '') +
            (hors ? '<div class="alerte">Ce PDV n\'est pas dans votre portefeuille.</div>' : '') +
            '<div class="boutons"><button type="button" class="bouton blanc" id="btnCorriger">Corriger</button>' +
            '<button type="button" class="bouton" id="btnOk" style="background:' + couleur + ';font-size:18px">Envoyer</button></div>',
            { couleur: couleur, retour: afficherFormulaire });
        sur('#btnCorriger', 'click', afficherFormulaire);
        sur('#btnOk', 'click', function (e) {
            e.target.disabled = true; // pas de double envoi
            var d = { client_id: uuid(), type: t, pdv_numero: n, montant: m, nom_contact: nom, cree_le: new Date().toISOString(), petit_montant_confirme: petit };
            var file = LS.get(K.file, []);
            file.push(d);
            LS.set(K.file, file);
            if (!versement && nom) retenirContact(n, nom);
            e.target.textContent = 'Envoi…';
            envoyerUne(d).then(function (r) { afficherResultat(d, r); });
        });
    }

    function retenirContact(numero, nom) {
        var r = LS.get(K.recents, []).filter(function (x) { return x.numero !== numero; });
        r.unshift({ numero: numero, nom: nom });
        LS.set(K.recents, r.slice(0, 80));
    }

    // ------------------------------------------------------------------ envoi (et file sans réseau)

    function retirerDeFile(clientId) {
        LS.set(K.file, LS.get(K.file, []).filter(function (x) { return x.client_id !== clientId; }));
    }
    function marquerErreur(clientId, erreur) {
        LS.set(K.file, LS.get(K.file, []).map(function (x) { if (x.client_id === clientId) x.erreur = erreur; return x; }));
    }

    function envoyerUne(d) {
        var corps = {};
        Object.keys(d).forEach(function (k) { if (k !== 'erreur') corps[k] = d[k]; });
        corps.sms_puce = puceSeule();
        return apiSession('POST', '/demandes', corps).then(function (r) {
            if (r.ok) { retirerDeFile(d.client_id); return r; }
            if (r.statut === 0 || r.statut === 401 || r.statut === 429 || r.statut >= 500) { r.garde = true; return r; } // repartira
            marquerErreur(d.client_id, r.erreur);
            return r;
        });
    }

    function envoyerFile() {
        if (envoiFileEnCours || !session || !navigator.onLine) return;
        var file = LS.get(K.file, []).filter(function (d) { return !d.erreur; });
        if (!file.length) return;
        envoiFileEnCours = true;
        var envoyees = 0;
        (function suivante(i) {
            if (i >= file.length) {
                envoiFileEnCours = false;
                if (envoyees) { toast(envoyees + ' demande(s) en attente envoyée(s)'); if (ecran === 'accueil') afficherAccueil(); }
                return;
            }
            envoyerUne(file[i]).then(function (r) {
                if (r.garde) { envoiFileEnCours = false; return; }
                if (r.ok) envoyees++;
                suivante(i + 1);
            });
        })(0);
    }
    window.addEventListener('online', envoyerFile);

    function lienSms(sms) {
        var num = '+223' + num8(sms.numero);
        return 'sms:' + num + (estIos() ? '&' : '?') + 'body=' + encodeURIComponent(sms.texte);
    }

    function afficherResultat(d, r) {
        if (r.statut === 401) return; // session terminée : l'écran du code PIN est affiché, la demande repartira ensuite
        var couleur = { achat: '#F47D03', retrait: '#022C7B', versement: '#1E8E4F' }[d.type];
        var html;
        if (r.ok) {
            var dem = r.json.demande || {};
            html = '<div class="resultat"><div class="rond" style="background:#1E8E4F">✓</div>' +
                '<h3>' + (r.json.doublon ? 'Demande déjà reçue' : 'Demande envoyée') + '</h3>' +
                '<div class="ref">Référence <code>' + esc(dem.reference) + '</code></div>' +
                '<p class="aide">' + esc(LIB[d.type]) + ' de ' + montant(d.montant) + (d.pdv_numero ? ' · PDV ' + esc(affiche(d.pdv_numero)) : '') + '<br>' +
                esc(dem.statut_libelle || 'En attente') + ' : la tête de pont va la traiter.</p>' +
                (r.json.sms ? '<a class="bouton" id="btnSms" style="display:flex;align-items:center;justify-content:center;text-decoration:none;background:#0156A7" href="' + esc(lienSms(r.json.sms)) + '">📩 Envoyer le SMS à la tête de pont</a>' +
                    '<p class="aide">Le message s\'ouvre tout prêt dans Messages : touchez Envoyer.</p>' : '') +
                '</div>';
        } else if (r.garde) {
            html = '<div class="resultat"><div class="rond" style="background:#F47D03">⏳</div><h3>Pas de réseau</h3>' +
                '<p class="aide">La demande est gardée sur le téléphone et partira toute seule dès le retour du réseau.</p></div>';
        } else {
            html = '<div class="resultat"><div class="rond" style="background:#C62828">✕</div><h3>Demande refusée</h3>' +
                '<p class="aide" style="color:#C62828;font-weight:700">' + esc(r.erreur) + '</p></div>';
            retirerDeFile(d.client_id);
        }
        page('resultat', LIB[d.type], html +
            '<div class="boutons">' +
            (r.ok || r.garde ? '<button type="button" class="bouton blanc" id="btnNouvelle">Nouvelle demande</button>' : '<button type="button" class="bouton blanc" id="btnCorr">Corriger</button>') +
            '<button type="button" class="bouton" id="btnAccueil" style="background:' + couleur + '">Accueil</button></div>',
            { couleur: couleur });
        sur('#btnNouvelle', 'click', function () { form = { type: d.type, numero: '', montant: '', nom: '' }; afficherFormulaire(); });
        sur('#btnCorr', 'click', afficherFormulaire);
        sur('#btnAccueil', 'click', afficherAccueil);
        sur('#btnSms', 'click', function () {
            apiSession('POST', '/demandes/sms', { client_id: d.client_id, envoye: true });
        });
    }

    // ------------------------------------------------------------------ mes demandes

    function carteDemande(o, locale) {
        var statut = locale ? (o.erreur ? 'rejetee' : 'local') : o.statut;
        var libStatut = locale ? (o.erreur ? 'Refusée' : 'Pas encore envoyée') : (o.statut_libelle || o.statut);
        var heure = locale ? new Date(o.cree_le).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : o.heure;
        var controle = !locale && o.controle_libelle ? '<div class="info" style="color:' + (o.controle_statut === 'conforme' ? '#1E8E4F' : '#C62828') + '">Orange : ' + esc(o.controle_libelle) +
            (o.montant_operateur && o.montant_operateur !== o.montant ? ' (' + montant(o.montant_operateur) + ')' : '') + '</div>' : '';
        return '<div class="carte dem"><div class="haut"><strong class="c-' + o.type + '">' + LIB[o.type] + '</strong><span class="m c-' + o.type + '">' + montant(o.montant) + '</span></div>' +
            '<div class="info">' + (o.type === 'versement' ? 'Espèces remises' : 'PDV ' + esc(affiche(o.pdv_numero)) + (o.nom_contact ? ' · ' + esc(o.nom_contact) : '')) + ' · ' + esc(heure) +
            (o.reference ? ' · ' + esc(o.reference) : '') + '</div>' +
            '<div class="info"><span class="pastille p-' + statut + '">' + esc(libStatut) + '</span></div>' +
            (o.motif_rejet || o.erreur ? '<div class="info" style="color:#C62828">' + esc(o.motif_rejet || o.erreur) + '</div>' : '') + controle +
            (locale && o.erreur ? '<button type="button" class="bouton blanc" data-oublier="' + esc(o.client_id) + '" style="min-height:44px;margin-top:10px">Retirer</button>' : '') +
            '</div>';
    }

    function afficherHistorique(jour) {
        page('historique', 'Mes demandes',
            '<div class="jour"><button type="button" id="jPrec">‹</button><strong>' + esc(libelleJour(jour)) + '</strong><button type="button" id="jSuiv"' + (jour >= aujourdhui() ? ' disabled' : '') + '>›</button></div>' +
            '<div id="liste"><p class="vide-liste">Chargement…</p></div>',
            { retour: afficherAccueil });
        sur('#jPrec', 'click', function () { afficherHistorique(decaler(jour, -1)); });
        sur('#jSuiv', 'click', function () { afficherHistorique(decaler(jour, 1)); });
        var locales = jour === aujourdhui() ? LS.get(K.file, []) : [];
        apiSession('GET', '/demandes?date=' + jour).then(function (r) {
            if (ecran !== 'historique') return;
            var zone = $('#liste');
            if (!r.ok && !locales.length) { zone.innerHTML = '<p class="vide-liste">' + esc(r.erreur) + '</p>'; return; }
            var liste = (r.ok ? r.json.demandes : []) || [];
            var html = locales.map(function (d) { return carteDemande(d, true); }).join('') + liste.map(function (d) { return carteDemande(d, false); }).join('');
            zone.innerHTML = html || '<p class="vide-liste">Aucune demande ce jour-là.</p>';
            zone.querySelectorAll('[data-oublier]').forEach(function (b) {
                b.addEventListener('click', function () { retirerDeFile(b.dataset.oublier); afficherHistorique(jour); });
            });
        });
    }

    // ------------------------------------------------------------------ reporting Orange

    var PERIODES = { JOUR: "Aujourd'hui", SEMAINE: '7 jours', MOIS: 'Ce mois', MOIS_PASSE: 'Mois dernier' };

    function bornes(p) {
        var a = aujourdhui();
        if (p === 'JOUR') return [a, a];
        if (p === 'SEMAINE') return [decaler(a, -6), a];
        if (p === 'MOIS') return [a.slice(0, 8) + '01', a];
        var debut = new Date(a.slice(0, 8) + '01T12:00:00');
        debut.setMonth(debut.getMonth() - 1);
        var fin = new Date(a.slice(0, 8) + '01T12:00:00');
        fin.setDate(0);
        return [iso(debut), iso(fin)];
    }

    function afficherReporting(p) {
        var b = bornes(p);
        page('reporting', 'Reporting Orange',
            '<div class="periodes">' + Object.keys(PERIODES).map(function (k) {
                return '<button type="button" data-p="' + k + '" class="' + (k === p ? 'choisi' : '') + '">' + PERIODES[k] + '</button>';
            }).join('') + '</div><div id="rep"><p class="vide-liste">Chargement…</p></div>',
            { retour: afficherAccueil, couleur: '#F47D03' });
        app.querySelectorAll('[data-p]').forEach(function (x) { x.addEventListener('click', function () { afficherReporting(x.dataset.p); }); });
        apiSession('GET', '/reporting?du=' + b[0] + '&au=' + b[1]).then(function (r) {
            if (ecran !== 'reporting') return;
            var zone = $('#rep');
            if (!r.ok) { zone.innerHTML = '<p class="vide-liste">' + esc(r.erreur) + '</p>'; return; }
            var j = r.json, t = j.types || {}, c = j.controle || {};
            var lignes = ['achat', 'retrait', 'versement'].map(function (k) {
                var x = t[k] || {};
                return '<tr><td class="c-' + k + '"><b>' + LIB[k] + '</b><br><span class="aide">' + (x.nombre || 0) + ' demande(s)' + (x.en_attente ? ' · ' + x.en_attente + ' en attente' : '') + (x.rejetees ? ' · ' + x.rejetees + ' rejetée(s)' : '') + '</span></td>' +
                    '<td class="n">' + montant(x.montant) + '<br><span class="aide">validé ' + montant(x.valide) + '</span></td></tr>';
            }).join('');
            var html = '<div class="carte"><table class="tableau">' + lignes + '</table></div>' +
                '<div class="titre-bloc">Contrôle avec le relevé Orange</div>' +
                '<div class="carte"><table class="tableau">' +
                '<tr><td>✅ Conformes</td><td class="n" style="color:#1E8E4F">' + (c.conforme || 0) + '</td></tr>' +
                '<tr><td>⚠️ Écart de montant</td><td class="n" style="color:#C62828">' + (c.ecart || 0) + '</td></tr>' +
                '<tr><td>❌ Absentes du relevé</td><td class="n" style="color:#C62828">' + (c.absente || 0) + '</td></tr>' +
                '<tr><td>⏳ Pas encore contrôlées</td><td class="n">' + (c.non_controle || 0) + '</td></tr></table></div>';
            if ((j.anomalies || []).length) {
                html += '<div class="titre-bloc">Anomalies</div>' + j.anomalies.map(function (d) { return carteDemande(d, false); }).join('');
            }
            if ((j.jours || []).length) {
                html += '<div class="titre-bloc">Par jour</div><div class="carte"><table class="tableau">' + j.jours.map(function (x) {
                    return '<tr><td><b>' + esc(libelleJour(x.date)) + '</b><br><span class="aide">' + (x.conformes ? x.conformes + ' conforme(s)' : '') + (x.anomalies ? ' · ' + x.anomalies + ' anomalie(s)' : '') + '</span></td>' +
                        '<td class="n"><span class="c-achat">↑ ' + montant(x.achat) + '</span><br><span class="c-retrait">↓ ' + montant(x.retrait) + '</span>' + (x.versement ? '<br><span class="c-versement">' + montant(x.versement) + '</span>' : '') + '</td></tr>';
                }).join('') + '</table></div>';
            }
            zone.innerHTML = html;
        });
    }

    // ------------------------------------------------------------------ verrouillage et démarrage

    ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, function () { activite = Date.now(); }, { passive: true }); });
    function verifierVerrou() {
        if (session && Date.now() - activite > VERROU_MS && !/^(numero|code|choixPin|confirmPin|pin)$/.test(ecran)) afficherPin();
    }
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') { verifierVerrou(); envoyerFile(); }
    });
    setInterval(verifierVerrou, 30000);

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/app-ci-sw.js', { scope: '/app-ci' }).catch(function () { /* hors ligne non disponible */ });
    }

    if (!LS.get(K.jeton, '')) afficherNumero();
    else if (session) afficherAccueil();
    else afficherPin();
})();
