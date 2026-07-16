# Cahier des charges — Réécriture de Calibre-Web en PHP 8.5

**Statut : validé — tous les points ouverts de la section 9 sont tranchés, y compris via audit réel du contrat d'hébergement (§2.1). Prêt pour le découpage en lots de développement (§13).**

## 1. Contexte

Le projet actuel (`cps/`) est une application **Python 3 / Flask** complète (96 fichiers, ~19 000 lignes hors table de données statique) qui expose une interface web de consultation d'une bibliothèque **Calibre** (fichier `metadata.db` au format SQLite natif Calibre), avec gestion de comptes, étagères, recherche, OPDS, synchronisation Kobo, intégrations tierces (Google Drive, LDAP, OAuth, Gmail, Goodreads) et conversion de formats via les binaires Calibre.

**Objectif** : obtenir une application équivalente en **PHP 8.5**, déployable sur un **hébergement mutualisé standard type Ionos**, sans accès shell, sans process persistant, sans droits root, avec les seules extensions PHP habituellement disponibles chez ce type d'hébergeur.

Ce document liste, module par module, ce qu'il faut réimplémenter, son équivalent PHP envisagé, et signale explicitement tout ce qui est incompatible avec la cible d'hébergement.

## 2. Contraintes de la cible « hébergement mutualisé »

Ces contraintes structurent l'intégralité du document et expliquent pourquoi certaines fonctionnalités Python actuelles ne peuvent pas être portées à l'identique :

| Contrainte | Conséquence |
|:---|:---|
| Pas de process persistant, uniquement PHP-FPM à la requête | Pas de thread worker, pas de scheduler en mémoire (APScheduler), pas de serveur applicatif (gevent/tornado) |
| Pas de `shell_exec`/`proc_open` (généralement désactivés) | Pas de binaire Calibre (`ebook-convert`, `calibredb`), pas de `kepubify`, pas de `unrar` |
| Extensions PHP non garanties : LDAP, Imagick | LDAP et conversion d'images avancée à traiter comme optionnelles/best-effort |
| Extensions PHP quasi garanties : PDO (SQLite/MySQL), ZipArchive, DOM/libxml, Fileinfo, GD, cURL, mbstring, intl/gettext, OpenSSL/Sodium | Base technique fiable pour la quasi-totalité du portage |
| CRON disponible mais à intervalle limité (souvent 5–15 min minimum chez Ionos) | Remplace le scheduler ; tâches de fond en file d'attente SQL consommée par un script CLI PHP |
| Quotas disque/écriture, pas de garantie sur `/tmp` global | Utiliser un répertoire temporaire dédié au compte, hors webroot |
| Droits DDL (`ALTER TABLE`) potentiellement restreints selon l'offre | Éviter les migrations « auto-ALTER » à la Python ; utiliser un système de migrations versionnées appliqué explicitement |
| Pas de contrôle sur Apache/nginx, TLS et port gérés par la plateforme | Toute la couche serveur HTTP actuelle (`server.py`, `gevent_wsgi.py`, `tornado_wsgi.py`) disparaît purement et simplement |

## 2.1 Environnement confirmé — contrat IONOS Pro (books.laumaille.net)

Le contrat réel a été audité directement (SSH/SFTP, tests d'exécution réversibles, nettoyés après coup). Ces faits **remplacent** les hypothèses génériques de la section 2 pour ce déploiement précis :

| Point vérifié | Constat |
|:---|:---|
| Version PHP web (PHP-FPM/CGI) | **8.5.8** actif dès aujourd'hui, sélecteur panneau propose 8.2/8.3/8.4/8.5 |
| Version PHP CLI par défaut (`php`) | **PHP 4.4.9** (legacy) — **ne pas utiliser**. Le bon binaire est `/usr/bin/php8.5-cli` (present, avec équivalents 8.1 à 8.4 également disponibles côté CLI) |
| Extensions actives (web et CLI) | `pdo_sqlite`, `sqlite3`, `zip`, `gd`, `fileinfo`, `curl`, `mbstring`, `intl`, `gettext`, `sodium`, `openssl`, `dom`, `libxml`, `phar`, `opcache` — toutes confirmées chargées |
| `disable_functions` | Vide, **et vérifié fonctionnellement** : `shell_exec()`/`proc_open()` exécutent réellement des commandes (pas juste absents de la liste de blocage) |
| Montage du répertoire home | `rw,nosuid,noatime,...` — **pas de `noexec`**, confirmé en exécutant directement un binaire déposé par nos soins |
| Limite de temps process — contexte web | `ulimit -t` = **40 secondes** par process PHP-FPM/CGI (indépendant de `max_execution_time` en php.ini, qui est permissif à 50000s mais n'est pas la limite réelle) |
| Limite de temps process — contexte CLI (SSH) | `ulimit -t` = **1800 secondes (30 min)** — nettement plus permissif |
| Cron | **Un vrai crontab système existe** (`crontab -l`/`-e` fonctionnels), granularité à la minute confirmée par un test réel (4 exécutions consécutives à 1 minute d'intervalle, PID différent à chaque fois). Distinct du « Cron Job Manager » web du panneau (celui-ci reste limité à quotidien/hebdo/mensuel et à un déclenchement HTTP) |
| SSH / Composer | SSH actif, Composer absent — à installer soi-même (`composer.phar` dans le home) |
| Binaires système déjà présents | `convert` (ImageMagick CLI) et `gs` (Ghostscript) sont installés — utilisables en `proc_open()` pour le rendu de couverture PDF, en complément/à la place de GD pour ce cas précis. `unrar`/`7z`/`calibre`/`ebook-convert`/`kepubify` **absents**, à déployer nous-mêmes si retenu (§6.3, §6.5) |
| Stockage | Annoncé « illimité » par l'offre, mais **plafond de 262 144 fichiers (inodes)** — à surveiller pour le cache de vignettes et une grosse bibliothèque |
| Bases de données MySQL | Illimitées (non utilisées si SQLite est retenu, cf. §4.2) |
| Chemins | Vue SSH : `/homepages/23/d164100523/htdocs/books` ; vue web (`$_SERVER['DOCUMENT_ROOT']`) : `/kunden/homepages/23/d164100523/htdocs/books` — même stockage physique, deux points de montage différents. **Ne jamais coder en dur l'un ou l'autre** ; résoudre les chemins via `__DIR__`/chemins relatifs à l'exécution |
| Domaine cible | `books.laumaille.net` (déjà en DNS chez IONOS, nameservers `ns1122.ui-dns.*`) |

Conséquence directe sur l'architecture (§4.3) : le worker de tâches de fond peut être un **vrai script CLI PHP invoqué par crontab classique** (`* * * * * /usr/bin/php8.5-cli /chemin/vers/bin/worker.php`), pas un endpoint HTTP à sécuriser par jeton — plus simple et plus robuste que ce qui était envisagé initialement. La contrainte à retenir n'est pas la fréquence du cron (la minute est possible) mais la **limite de 40s en contexte web** : tout traitement long doit rester dans le contexte CLI, jamais dans une requête HTTP synchrone.

## 3. Périmètre fonctionnel — vue d'ensemble

| Domaine | Statut cible | Détail en section |
|:---|:---|:---|
| Catalogue, fiches livres, listing, tri, filtres, permissions | ✅ Porté intégralement | §5.1 |
| Comptes utilisateurs, rôles, sessions | ✅ Porté intégralement | §5.2 |
| Étagères / collections | ✅ Porté intégralement | §5.3 |
| Recherche simple et avancée | ✅ Porté intégralement | §5.4 |
| OPDS (flux liseuses) | ✅ Porté intégralement | §5.5 |
| Upload et édition de métadonnées | ✅ Porté (hors conversion) | §5.6 |
| Lecture en ligne (epub/pdf/txt/cbz/audio) + téléchargement | ✅ Porté, streaming à réimplémenter | §5.7 |
| Métadonnées EPUB / FB2 / CBZ / CBT | ✅ Porté intégralement | §6.1–6.3 |
| Métadonnées CBR (RAR) / CB7 (7-Zip) | ✅ Porté via binaire portable auto-hébergé, repli dégradé si indisponible | §6.3 |
| Métadonnées audio (ID3/Vorbis/MP4/ASF) | ⚠️ Porté via lib PHP tierce, effort élevé | §6.4 |
| **Conversion de formats (`ebook-convert`)** | ✅ Porté via Calibre portable auto-hébergé (priorité) + adaptateur API tierce (repli configurable) | §6.5 |
| Couvertures (extraction, redimensionnement, vignettes) | ✅ Porté via GD | §6.6 |
| Recherche de métadonnées externes (Amazon, ComicVine, Google Books, Douban, LubimyCzytac) | ✅ Porté | §7.1 |
| Recherche Google Scholar | ❌ Abandonné | §7.1 |
| Goodreads | ⚠️ API tierce quasi fermée depuis 2020, à ne pas prioriser | §7.1 |
| OAuth Google/GitHub (SSO) | ✅ Porté intégralement | §7.2 |
| Synchronisation Kobo | ✅ Porté intégralement | §7.3 |
| Google Drive comme backend de stockage | ❌ Abandonné | §7.4 |
| LDAP | ❌ Abandonné | §7.5 |
| Envoi mail SMTP | ✅ Porté | §7.6 |
| Envoi mail via API Gmail OAuth | ⚠️ Flow d'obtention de token à repenser | §7.6 |
| Tâches de fond (conversion exclue, backup métadonnées, vignettes, nettoyage) | ✅ Porté via table de jobs + CRON | §8.1 |
| Auto-update applicatif depuis GitHub | ❌ Supprimé du périmètre | §8.2 |
| Interface d'administration | ✅ Porté (hors `/shutdown`, auto-update, explorateur fichiers large) | §5.8 |
| Internationalisation (28 langues) | ✅ Porté, fichiers `.po`/`.mo` réutilisés tels quels | §10 |

## 4. Architecture cible

### 4.1 Modèle d'exécution

Un unique **front controller** (`public/index.php`) reçoit chaque requête HTTP, initialise un conteneur léger (config, connexions DB, session), route vers un contrôleur, puis meurt. Aucun état ne doit survivre entre deux requêtes (à la différence du process Python actuel qui reste résident en mémoire).

### 4.2 Base de données

Deux bases SQLite distinctes dans le projet actuel (`metadata.db` Calibre + `app.db` Calibre-Web), reliées en Python par un `ATTACH DATABASE` SQLite (technique impossible telle quelle en MySQL).

**Recommandation** : conserver **SQLite** via PDO (`PDO::SQLITE`) pour les deux bases, en ouvrant deux connexions distinctes (pas d'ATTACH) et en gérant les jointures « cross-base » au niveau applicatif (deux requêtes + jointure en PHP, ou dénormalisation ciblée). Ce choix préserve la **compatibilité bidirectionnelle native avec Calibre Desktop** (le fichier `metadata.db` reste un fichier Calibre standard modifiable par les deux outils), qui est la proposition de valeur centrale du projet. Passer à MySQL romprait cette compatibilité et imposerait une synchronisation applicative avec le format Calibre natif — voir le point ouvert §9.1.

Conséquences techniques à traiter explicitement dans le développement :

- **Colonnes personnalisées Calibre (« custom columns »)** : le schéma `custom_column_<id>` est généré dynamiquement par Calibre Desktop et lu dynamiquement par l'app Python (classes ORM créées au runtime). En PHP, il n'y a pas d'équivalent direct : nécessite une couche de **requêtage dynamique** (introspection du schéma via `sqlite_master`, construction de requêtes SQL paramétrées selon les colonnes réellement présentes), à concevoir comme un composant dédié plutôt qu'un ORM à mapping statique (Eloquent/Doctrine classiques ne conviennent pas ici).
- **Fonctions SQL custom SQLite** utilisées par Calibre (`title_sort`, `lower` avec translittération Unicode via `unidecode`) : à déplacer entièrement côté applicatif PHP (tri/normalisation effectués en PHP après lecture, ou fonction custom SQLite enregistrable via `PDO::sqliteCreateFunction`, disponible nativement en PHP — bonne nouvelle, plus simple qu'attendu).
- **Recherche plein texte (FTS5)** : détecter dynamiquement la présence de la table virtuelle `books_fts` (comme le fait le code Python) et l'utiliser si disponible ; sinon repli sur `LIKE` normalisé, à l'identique du comportement actuel.
- **Écriture concurrente** : SQLite gère mal les écritures multi-process concurrentes (Calibre Desktop + Calibre-Web PHP en simultané). À documenter comme limitation connue (déjà vraie côté Python) ; prévoir une stratégie de retry/backoff sur `SQLITE_BUSY`.
- **Migrations de schéma `app.db`** : remplacer les `ALTER TABLE` dynamiques « auto-détectés » (Python) par un système de **migrations versionnées explicites** (fichiers numérotés appliqués une fois, façon Phinx/Doctrine Migrations), plus sûr et plus prévisible qu'une introspection automatique en environnement où les droits DDL peuvent être limités.

### 4.3 Remplacement du worker asynchrone et du scheduler

Le `WorkerThread` (file en mémoire) et le `BackgroundScheduler` (APScheduler) Python n'ont pas d'équivalent direct en PHP-FPM. Remplacement retenu, confirmé viable par un test réel sur le contrat cible (§2.1 — un vrai crontab système existe, granularité minute) :

- Une table SQL **`task_queue`** (statut `waiting`/`running`/`success`/`failed`/`cancelled`, type de tâche, payload JSON, progression, utilisateur, horodatages).
- Un script **`bin/worker.php`** en CLI, invoqué par une **entrée crontab classique** (`* * * * * /usr/bin/php8.5-cli /chemin/absolu/bin/worker.php`, granularité à la minute confirmée fonctionnelle), qui dépile et exécute les tâches avec un verrou (fichier lock ou verrou applicatif SQLite) pour éviter le chevauchement entre deux invocations.
- Contrainte réelle à respecter : chaque invocation CLI dispose de 1800s max (§2.1), largement suffisant pour une conversion ou un lot de vignettes ; en revanche **aucun traitement long ne doit jamais être déclenché en synchrone dans une requête HTTP** (limite réelle de 40s côté web, indépendante de `max_execution_time`).
- Les tâches planifiées récurrentes (nettoyage temp, backup métadonnées `.opf`, génération de vignettes) deviennent des entrées crontab dédiées (fréquence à définir par tâche, ex. horaire pour le worker de conversion, quotidien pour le nettoyage) — la fenêtre horaire configurable actuelle (« schedule_start_time/duration ») perd son sens et doit être simplifiée en configuration crontab classique.
- La progression « temps réel » actuelle (lecture de stdout en streaming pendant la conversion, transfert SMTP octet par octet) doit être dégradée en statuts discrets consultables par polling AJAX sur la table `task_queue` — déjà en grande partie le modèle du frontend actuel (`/ajax/emailstat`), donc portable sans changement d'UX perceptible.
- Le « Cron Job Manager » du panneau web IONOS (HTTP GET, 60s max, granularité quotidienne au mieux) n'est **pas** utilisé pour ce mécanisme — il reste disponible en secours si l'accès crontab venait à être retiré, via un endpoint HTTP protégé par jeton secret, mais ce n'est plus la conception principale.

### 4.4 Cadre technique PHP recommandé

- **PHP 8.5**, `declare(strict_types=1)` partout, typage strict des paramètres/retours/propriétés, enums pour tous les jeux de valeurs fermés (rôles, statuts de tâche, types de colonnes personnalisées), promotion de constructeur, `readonly` pour les objets valeur — voir le skill **php-best-practices** installé (règles PSR-12, SOLID, gestion d'erreurs par exceptions typées, jamais de `@`).
- **Composer** pour l'autoload PSR-4 et les dépendances (le mutualisé Ionos supporte Composer en SSH ou en local avant déploiement du `vendor/`).
- **Templating** : Twig est recommandé (syntaxe très proche de Jinja2, réduit l'effort de portage des 43 templates existants) plutôt qu'un système de templates PHP natif.
- **Routage** : un routeur léger (ou fait main) gérant des routes paramétrées, y compris le cas particulier Kobo (`/kobo/<token>/v1/...`, token dans le chemin, interception avant le routage standard côté Python — équivalent : middleware de pré-routage PHP).
- Pas de framework complet nécessaire (Laravel/Symfony) : le projet n'a pas besoin de leur richesse et ils alourdissent le déploiement en mutualisé ; un assemblage de composants ciblés (routeur + PDO + Twig + mailer) est suffisant et plus proche de l'esprit « zero-dépendance lourde » du projet actuel. Point ouvert si préférence contraire — voir §9.2.

## 5. Cœur applicatif — routes et logique métier

### 5.1 Catalogue et fiches livres (`cps/web.py`, `cps/db.py`)

- Port intégral du moteur de listing/tri/filtre : ~15 modes de tri (récents, alpha, note, popularité...), pagination, listes par facette (auteur, série, éditeur, tag, langue, format, notes).
- **Moteur de filtrage central (`common_filters()`)** à reproduire à l'identique et à **isoler dans un composant unique réutilisé par tous les points d'entrée** (catalogue web, OPDS, API Kobo) pour garantir des règles de visibilité cohérentes partout : livres archivés par utilisateur, langue préférée, tags autorisés/interdits, colonne personnalisée de restriction (whitelist/blacklist admin).
- Tri des auteurs respectant le champ `author_sort` (algorithme de correspondance nom/sort, gestion des cas orphelins).
- Fiche livre détaillée, page couverture avec 4 résolutions et cache de vignettes.

### 5.2 Comptes, rôles, sessions (`cps/ub.py`, `cps/MyLoginManager.py`, `cps/cw_login/*`, `cps/usermanagement.py`)

**Usage réel confirmé** : cercle fermé (vous en admin, famille/amis en comptes restreints), connexion majoritairement depuis des liseuses (Kobo, Kindle, Meebook, Cybook, etc.) plutôt qu'un navigateur classique. Ça cadre les choix suivants, qui **réduisent le périmètre par rapport au projet Python d'origine** :

- **Pas d'inscription publique** : l'écran et le flux d'auto-inscription (`/register`, whitelist de domaines email) sont **retirés du portage**, pas juste désactivés par config — aucun cas d'usage chez vous, ça réduit d'autant la surface de code et d'attaque. Chaque compte est créé manuellement par l'admin (formulaire `/admin/user/new` existant, nom d'utilisateur + mot de passe initial communiqué hors-bande à la personne).
- **Pas d'authentification reverse-proxy** : retirée du portage également (pas de SSO externe envisagé).
- Modèle utilisateur avec **rôles en bitmask** (admin, upload, edit, delete, download, passwd, viewer, edit_shelves) — conservé tel quel. Cas d'usage concret : votre compte a tous les rôles, les comptes famille/amis n'ont que `download` (parcourir + télécharger, rien d'autre).
- **Restriction de contenu par tag par utilisateur** (`allowed_tags`/`denied_tags`) conservée et centrale à votre besoin — appliquée uniformément partout par le moteur de filtrage central (§5.1), y compris sur les flux OPDS/Kobo utilisés par les liseuses.
- Session PHP native + cookie « remember me » signé (HMAC-SHA256, `SECRET_KEY` applicative dédiée), avec fingerprint IP+User-Agent optionnel pour la protection anti-hijacking.
- Table `user_session` en base pour permettre la révocation de session et la limite de sessions concurrentes (portage direct).
- Deux modes d'authentification cumulables (au lieu de trois) : session classique, et **HTTP Basic Auth** (requis pour OPDS/liseuses génériques).
- Utilisateur virtuel « Guest » (navigation anonyme) : à garder désactivé par défaut, pas de besoin identifié chez vous — reste disponible en config si besoin futur.
- **Hash de mots de passe** : `password_hash()`/`password_verify()` PHP (Argon2id). Sans objet ici puisqu'il n'y a pas de base existante à migrer (§9.3).
- **Magic Link conservé** (`cps/remotelogin.py`, portage direct + nettoyage CRON des tokens expirés) — justifié spécifiquement par l'usage e-reader : évite de saisir un mot de passe au clavier e-ink, voir le détail par type d'appareil ci-dessous.

#### Parcours de connexion par type de liseuse

Trois mécanismes bien distincts coexistent, à ne pas confondre :

1. **Kobo** — pas de login/mot de passe sur l'appareil. Un token unique par appareil est généré une fois depuis un compte web (§7.3), puis configuré dans les réglages de la liseuse (détournement de l'URL du store Kobo). Ensuite la synchronisation est automatique, sans ré-authentification.
2. **Kindle** — pas de connexion directe possible : Amazon ne permet pas à un Kindle de parler à un serveur tiers (pas d'OPDS, écosystème fermé). Le seul chemin est « Envoyer vers liseuse » (§6.5) : connexion web classique (navigateur, le temps de cliquer sur « envoyer »), le serveur poste le fichier par email à l'adresse `@kindle.com` de l'utilisateur, Amazon convertit et pousse sur l'appareil de son côté.
3. **Liseuses génériques avec navigateur ou appli OPDS** (Meebook, Cybook, et assimilées) — deux options selon l'appareil : soit saisie du login/mot de passe une seule fois dans les réglages du catalogue OPDS de l'appli de lecture (Basic Auth, session mémorisée par l'appli ensuite), soit connexion via le navigateur embarqué de la liseuse en session classique. C'est là que le **Magic Link** prend tout son sens : ouvrir `/remote/login` dans le navigateur de la liseuse affiche un code à valider depuis un téléphone déjà connecté, sans taper le moindre caractère sur le clavier e-ink.

### 5.3 Étagères / collections (`cps/shelf.py`)

Portage direct, module autonome sans dépendance externe. Point d'attention : le stockage en mémoire process des « derniers résultats de recherche » (`ub.searched_ids`, utilisé pour les opérations de masse) doit devenir une **session PHP ou une table temporaire**, un process PHP-FPM ne conservant pas d'état entre requêtes.

### 5.4 Recherche (`cps/search.py`)

Portage direct de la recherche simple et du formulaire avancé multi-critères (auteur, titre, éditeur, dates, note, statut lu, tags inclus/exclus, séries, étagères, extensions, langues, colonnes personnalisées de tous types). Les critères de recherche avancée stockés en session Flask deviennent une session PHP standard.

### 5.5 OPDS (`cps/opds.py`)

Portage direct (~25 endpoints en lecture seule, génération XML Atom/OPDS 1.2). Authentification HTTP Basic obligatoire si navigation anonyme désactivée. Point d'attention plateforme : sur certaines configurations Apache mutualisées, l'en-tête `Authorization` n'est pas transmis à PHP-FPM par défaut (nécessite une règle `CGIPassAuth On` ou équivalent `.htaccess`) — à vérifier/documenter pour le déploiement Ionos. Prévoir cache HTTP (ETag/Last-Modified) pour limiter la charge CPU côté liseuses qui pollent régulièrement.

### 5.6 Upload et édition (`cps/editbooks.py`, `cps/uploader.py`)

- Port intégral du CRUD métadonnées (titre, auteurs, tags, séries, éditeur, langues, note, commentaires, identifiants, colonnes personnalisées), édition inline et édition en masse.
- Renommage en cascade des dossiers physiques (`auteur/titre/`) lors d'un changement de métadonnées, y compris fusion de dossiers auteurs homonymes — logique fine à spécifier précisément en tickets de dev séparés tant la surface de bugs potentiels est large (opérations fichiers + DB à garder synchronisées).
- Fusion de fiches livres (merge), échange titre/auteur, opérations de masse sur sélection.
- Suppression de livre : nettoyage cohérent des entrées liées dans `app.db` (étagères, téléchargements, statut lu, bookmarks) — ces liens ne sont pas des FK SQL strictes (deux bases séparées), donc à vérifier applicativement.
- Validation MIME réelle à l'upload via l'extension **Fileinfo** (équivalent direct de `python-magic`, disponible en standard).
- Limites **`upload_max_filesize`/`post_max_size`/`memory_limit`** à ajuster ; sur mutualisé ces plafonds sont souvent imposés par l'hébergeur et non modifiables — à valider concrètement avec l'offre Ionos choisie avant de promettre une taille max d'upload aux utilisateurs finaux.

### 5.7 Lecture en ligne et téléchargement (`cps/web.py`)

- Téléchargement et streaming de lecture avec support des **en-têtes `Range`** (HTTP 206) à réimplémenter proprement en PHP (lecture par blocs avec `fopen`/`fseek`/`fread`, pas de chargement en mémoire pour les gros fichiers audio/PDF).
- Lecteurs intégrés par format (epub/kepub via epub.js, pdf.js, lecteur txt, cbz/cbt via lecteur JS dédié, lecteur audio HTML5) : les lecteurs JS côté client (`cps/static/js`) sont a priori conservés tels quels, seul le backend de service de fichiers change.
- Détection/conversion d'encodage à la volée pour les fichiers `.txt` (remplacer `chardet` par `mb_detect_encoding`/`iconv`).
- Envoi vers liseuse (Kindle) par email : portage direct, sans dépendance à l'adaptateur de conversion (§6.5) — la conversion est faite côté serveurs Amazon à réception de l'email sur l'adresse `@kindle.com`.

### 5.8 Administration (`cps/admin.py`)

Port du dashboard, de la configuration (bibliothèque Calibre, réseau applicatif limité à ce qui a du sens en mutualisé, upload, OAuth, adaptateur de conversion tierce, reverse-proxy, Google Books, logs, politique de mot de passe, rate-limiting), de la gestion utilisateurs CRUD complète, des restrictions par tags/colonnes personnalisées, des domaines d'inscription autorisés, des paramètres email, des logs et du téléchargement de bundle de diagnostic. Les écrans de configuration LDAP et Google Drive (§7.4, §7.5) sont retirés.

**Explicitement exclus ou fortement restreints** :

- `POST /shutdown` (redémarrage du process serveur) : concept sans équivalent en PHP-FPM mutualisé → remplacé par une simple invalidation de cache/reconnexion DB.
- Mécanisme d'**auto-update** téléchargeant et remplaçant les fichiers applicatifs puis redémarrant le process : **à supprimer intégralement** (risque de sécurité et permissions incompatibles avec un mutualisé) — voir §8.2.
- **Explorateur de fichiers serveur** (sélecteur de chemin Calibre, parcourt tout le filesystem) : à conserver uniquement sous forme fortement restreinte (répertoire racine fixe autorisé, pas de remontée arbitraire) pour limiter la surface d'attaque.

## 6. Formats de fichiers et métadonnées

### 6.1 EPUB (`cps/epub.py`, `cps/epub_helper.py`)

Portage direct. Lecture/écriture du bloc `<metadata>` OPF via `DOMDocument`/`DOMXPath` (namespaces OPF/Dublin Core), extraction de couverture (cascade de stratégies identique au Python), édition de l'archive ZIP via `ZipArchive::addFromString` (plus simple qu'en Python où l'archive entière est recopiée). Protection anti-XXE à activer explicitement (`libxml_disable_entity_loader` / options DOM adéquates).

### 6.2 FB2 (`cps/fb2.py`)

Portage direct, module le plus simple du lot — parsing XML avec `DOMDocument`/`DOMXPath`, aucune dépendance particulière.

### 6.3 Bandes dessinées CBZ/CBT/CBR/CB7 (`cps/comic.py`)

| Format | Statut PHP mutualisé | Approche |
|:---|:---|:---|
| CBZ (ZIP) | ✅ Réaliste | `ZipArchive`, extraction complète des métadonnées et de la couverture |
| CBT (TAR) | ✅ Réaliste | `PharData`, extraction complète des métadonnées et de la couverture |
| CBR (RAR) | ✅ Réaliste (revu, §9.4) | Extraction réelle via un binaire **`unrar` ou `7z` portable statique déposé en SSH** hors webroot, invoqué en `proc_open()` depuis le worker CLI (§4.3/§8.1) — confirmé exécutable sur ce contrat (§2.1). Repli automatique si le binaire est absent/échoue : upload accepté sans extraction (saisie manuelle) |
| CB7 (7-Zip) | ✅ Réaliste (revu, §9.4) | Même approche que CBR, binaire `7z` portable. Même repli en cas d'échec |

Métadonnées ComicInfo.xml (CIX) et ComicBookInfo (CBI, JSON dans le commentaire ZIP) : portage direct pour tous les formats une fois l'archive normalisée en ZIP/TAR par le binaire d'extraction (DOM + `json_decode`).

**Décision retenue (§9.4, stratégie hybride)** : extraction locale via binaire portable en priorité ; si le binaire est indisponible (host modifié, mise à jour cassée) ou l'extraction échoue, dégradation automatique et transparente vers l'upload accepté sans métadonnées/couverture (saisie manuelle), sans jamais faire échouer l'upload lui-même. Le composant d'extraction doit être conçu comme un adaptateur remplaçable (interface commune), pas câblé en dur sur un binaire précis.

### 6.4 Livres audio (`cps/audio.py`)

Aucun équivalent PHP unique à `mutagen`. Solution retenue : bibliothèque PHP pure **`getID3`** (aucune extension système requise), qui couvre ID3v2 (MP3), Vorbis comments (OGG/FLAC), atomes MP4 (M4A/M4B), ASF/WMA en une seule lib. Effort de développement élevé (mapping des champs, extraction de couverture binaire) — **à prioriser MP3 et M4B** (formats audiobook dominants) et à considérer OGG/ASF/AAC brut comme un lot ultérieur optionnel.

### 6.5 Conversion de formats — stratégie hybride : Calibre portable auto-hébergé, API tierce en repli

`ebook-convert` (Calibre) et `kepubify` sont des binaires externes invoqués en subprocess. L'hypothèse initiale (« indisponible par nature sur mutualisé ») s'est révélée **fausse pour ce contrat précis** : l'audit réel (§2.1) confirme `proc_open()`/`shell_exec()` fonctionnels et l'absence de `noexec` sur le répertoire home — l'exécution de binaires que nous déployons nous-mêmes fonctionne réellement, testé de bout en bout.

**Décision retenue (§9.5, stratégie hybride)** :

1. **Solution principale — Calibre portable auto-hébergé** : déploiement de l'installation Linux autonome officielle de Calibre (« binary install », sans droits root, tout contenu dans un dossier dédié hors webroot) en SSH, avec `kepubify` de la même façon. Invocation via `proc_open()` depuis le worker CLI (§4.3/§8.1) — jamais en synchrone HTTP (limite réelle 40s, §2.1), toujours via la file `task_queue` traitée par le cron CLI (limite réelle 1800s, largement suffisante). Coût : zéro dépense récurrente, juste l'espace disque et la maintenance de la version Calibre déployée.
2. **Repli configurable — adaptateur API tierce** (type CloudConvert) : même interface `ConversionProviderInterface` que pour l'extraction CBR/CB7, activable par l'admin avec une clé API, utilisée automatiquement si le binaire local est absent, casse, ou si l'admin préfère ne pas maintenir de binaire Calibre à jour manuellement. Coût variable à l'usage, à plafonner côté admin (ex. limite de conversions/jour) si activé.
3. Le choix effectif (local vs API, ou les deux avec ordre de priorité) est **configurable par l'admin**, pas figé en dur — permet de s'adapter si le comportement de l'hébergeur change un jour (ex. activation future d'un `noexec`).

Points de vigilance à couvrir en développement, propres à la solution auto-hébergée :

- **Robustesse dans le temps** : ce mécanisme repose sur un comportement de l'hébergeur (exécution de binaires utilisateur) qui n'est ni contractuel ni garanti documentairement — à documenter explicitement comme une dépendance non standard, avec le repli API comme filet de sécurité.
- **Poids du binaire Calibre** (~300-400 Mo décompressé) à intégrer dans le budget de 262 144 inodes (§2.1) et l'espace disque — négligeable sur ce point précis vu le quota, mais à vérifier si la bibliothèque de livres est volumineuse.
- **Mise à jour manuelle** du binaire Calibre déployé (pas de gestionnaire de paquets) — processus de mise à jour à documenter (télécharger la nouvelle version, remplacer le dossier, retester).
- **Mémoire disponible** pour le process de conversion (`vmemory` ~640-780 Mo constaté en `ulimit`, §2.1) : à surveiller sur des fichiers source volumineux (gros PDF scannés notamment), le repli API prend alors tout son sens.

Cas d'usage couverts, indépendamment de la solution utilisée : conversion à la demande avant téléchargement (ex. EPUB→MOBI/AZW3), conversion EPUB→KEPUB pour la synchronisation Kobo (déjà non bloquante en soi, un Kobo lisant l'EPUB nativement, voir §7.3).

**Cas particulier Kindle** : l'envoi par email vers une adresse `@kindle.com` déclenche une conversion automatique **côté serveurs Amazon** à réception — l'envoi vers Kindle ne dépend d'aucun des deux mécanismes ci-dessus et fonctionne même si les deux sont désactivés.

L'export/embed de métadonnées via `calibredb export` (`cps/embed_helper.py`) : si Calibre portable est déployé (option 1), `calibredb` est également disponible localement et peut être utilisé directement ; sinon, repli sur la **génération OPF pure PHP** déjà prévue (§6.1), fonctionnellement équivalente.

### 6.6 Couvertures et vignettes (`cps/cover.py`, tâches `thumbnail.py`)

Base : extension **GD** (confirmée active, §2.1), suffisante pour PNG/JPEG/WebP/BMP → JPEG. Génération de vignettes multi-résolutions et mosaïques de séries portée en tâche CRON CLI (§4.3/§8.1).

Bonne surprise de l'audit réel (§2.1) : les binaires **`convert` (ImageMagick CLI)** et **`gs` (Ghostscript)** sont déjà installés sur ce contrat — utilisables directement en `proc_open()` pour le rendu de couverture PDF (1ère page → JPEG), un cas que GD seul ne sait pas traiter nativement (pas de lecture PDF). Cette étape reste dans le worker CLI (§4.3), jamais en synchrone HTTP.

### 6.7 Utilitaires transverses

- Détection MIME réelle (upload) : extension **Fileinfo** (`finfo_file`), équivalent direct de `python-magic`, standard sur mutualisé.
- Sanitization HTML anti-XSS (commentaires/description) : **HTMLPurifier** (lib PHP pure via Composer), équivalent direct de `bleach`.
- Translittération Unicode (noms de fichiers) : `iconv('UTF-8','ASCII//TRANSLIT', …)` ou lib `voku/portable-ascii`.

## 7. Intégrations externes

### 7.1 Fournisseurs de métadonnées externes (`cps/metadata_provider/*.py`)

| Fournisseur | Type | Portage PHP |
|:---|:---|:---|
| ComicVine | API REST JSON officielle | ✅ Facile — cURL + `json_decode`. **Retirer la clé API en dur du code source actuel**, à stocker en config chiffrée |
| Google Books | API REST JSON officielle | ✅ Facile |
| Amazon | Scraping HTML | ⚠️ Moyen — `DOMDocument::loadHTML` + `DOMXPath` (équivalent BeautifulSoup/lxml). Fragile par nature (structure HTML tierce), indépendant du langage |
| Douban | Scraping HTML | ⚠️ Moyen, même réserve |
| LubimyCzytac | Scraping HTML | ⚠️ Moyen-difficile (le plus complexe des scrapers), même réserve |
| Google Scholar | Lib `scholarly` (anti-bot) | ❌ Abandonné (§9.6) — pas d'équivalent PHP mûr, Google bloque agressivement le scraping |

Parallélisation des appels HTTP (5 providers simultanés côté Python via threads) : remplacée par `curl_multi_init` (natif PHP, standard sur mutualisé).

**Goodreads** (`services/goodreads_support.py`) : l'API officielle est fermée aux nouvelles clés depuis ~2020, la fonctionnalité est déjà moribonde côté Python indépendamment du portage. Recommandation : **ne pas prioriser**, documenter comme fonctionnalité en fin de vie plutôt que comme un chantier de portage à part entière.

### 7.2 OAuth Google/GitHub — SSO (`cps/oauth.py`, `cps/oauth_bb.py`)

Portage direct : flux Authorization Code OAuth2 standard, entièrement synchrone (redirection → callback → échange token → appel profil), sans process long-lived. Table de persistance des tokens conservée. **Correction à intégrer par rapport au code Python actuel** : chiffrer `client_id`/`client_secret` en base (le code Python actuel ne le fait pas, incohérence avec le traitement des autres secrets — à corriger, pas à reproduire).

### 7.3 Synchronisation Kobo (`cps/kobo.py`, `cps/kobo_auth.py`, `cps/kobo_sync_status.py`)

Portage direct — CRUD HTTP synchrone, pas de process long-lived nécessaire. Points de vigilance spécifiques :

- Authentification par **token dans le chemin d'URL** (`/kobo/<token>/v1/...`), à intercepter avant le routage standard (middleware de pré-routage dédié).
- **SyncToken** : état de synchronisation incrémentale sérialisé en base64/JSON dans un en-tête HTTP, 5 timestamps distincts à tracker, pagination par lot de 100 — logique la plus délicate à porter sans régression fonctionnelle (risque de désynchronisation silencieuse), à couvrir par des tests dédiés.
- Mode « proxy » optionnel relayant les requêtes non gérées vers le vrai store Kobo (API non documentée tierce, déjà un risque de maintenance côté Python) : à conserver en portage direct (HTTP synchrone simple), en acceptant le même risque de casse en cas de changement de l'API Kobo côté amont.
- La conversion EPUB→KEPUB à la volée pour la synchronisation s'appuie sur `kepubify` auto-hébergé (§6.5, solution principale) si déployé ; sinon un EPUB classique est envoyé tel quel — un Kobo le lit nativement (seules les statistiques de lecture avancées Kobo-spécifiques, liées au format KEPUB, sont alors absentes). Pas de blocage fonctionnel de la synchronisation dans tous les cas.

### 7.4 Google Drive comme backend de stockage — abandonné

**Décision retenue (§9.7) : abandonné.** Intégration la plus lourde en infrastructure du lot (webhook Google avec ré-abonnement CRON tous les 7 jours, pas de worker asynchrone disponible pour un upload initial massif, refresh token à sécuriser hors webroot). Le stockage est **exclusivement local disque**. Aucun portage de `cps/gdrive.py`/`cps/gdriveutils.py` prévu.

### 7.5 LDAP — abandonné

**Décision retenue (§9.8) : abandonné.** PHP dispose d'`ext-ldap` native (équivalente à `python-ldap`), mais cette extension n'est pas garantie sur une offre mutualisée grand public. L'authentification reste **locale (compte + mot de passe) et OAuth (§7.2)** uniquement. Aucun portage de `cps/services/simpleldap.py` prévu ; les écrans d'admin correspondants (config LDAP, import LDAP en masse) sont retirés du périmètre.

### 7.6 Email (`cps/services/gmail.py`, envoi SMTP)

- SMTP classique : portage direct via **PHPMailer** ou **Symfony Mailer**.
- API Gmail OAuth : l'envoi lui-même (une fois le token obtenu) est portable en HTTP/cURL standard. Le flux d'obtention initiale du token côté Python actuel (`run_local_server`, pensé pour un usage desktop/CLI) est **inadapté à un serveur web** et doit être **repensé en flux web standard** (identique au flux OAuth §7.2) plutôt que porté tel quel.

## 8. Tâches de fond et infrastructure

### 8.1 Table `task_queue` + CRON (remplace `WorkerThread`/`BackgroundScheduler`)

Tâches à migrer en scripts CLI PHP invoqués par la file `task_queue` (§4.3) :

| Tâche Python d'origine | Portage |
|:---|:---|
| `TaskClean` (nettoyage temp + sessions expirées) | ✅ Script CLI court, direct |
| `TaskReconnectDatabase` | Sans objet — chaque requête PHP ouvre une connexion fraîche, le concept de « reconnexion différée » disparaît |
| `TaskEmail` (envoi SMTP/Gmail) | ✅ Envoi synchrone via mailer, statut waiting/sent/failed (perte de la granularité de progression octet par octet, non nécessaire) |
| `TaskBackupMetadata` (régénération `.opf`) | ✅ Batch CRON, réutilise la brique OPF (§6.1) |
| Génération de vignettes (livres + mosaïques séries) | ✅ Batch CRON via GD |
| `TaskConvert` | ✅ Reste dans la file `task_queue`, traitée par le worker CLI (§4.3) qui invoque le Calibre portable auto-hébergé en priorité, ou l'adaptateur API tierce en repli (§6.5) |
| `TaskUpload` | Sans objet (tâche factice côté Python, aucun traitement réel) |

### 8.2 Auto-update applicatif — supprimé

Le mécanisme actuel réécrit les fichiers de l'application depuis un zip GitHub puis redémarre le process serveur (`os.execv`). **Incompatible et dangereux en mutualisé** (permissions restreintes, pas de rollback, pas de contrôle du process serveur). **Supprimé intégralement du périmètre** — les mises à jour se feront par déploiement manuel (Git/FTP) hors de l'application elle-même.

### 8.3 Couche serveur HTTP — sans objet

`cps/server.py`, `cps/gevent_wsgi.py`, `cps/tornado_wsgi.py` n'ont **aucun équivalent à écrire** : ce rôle est assuré nativement par Apache/PHP-FPM chez l'hébergeur. Seule la logique de lecture des en-têtes `X-Forwarded-*` (`ReverseProxied`) garde un sens et se limite à une lecture de `$_SERVER`.

### 8.4 Logs et diagnostic (`cps/logger.py`, `cps/error_handler.py`, `cps/debug_info.py`)

Portage direct : rotation de logs par écriture fichier (Monolog ou équivalent), pages d'erreur HTTP personnalisées, export zip de diagnostic (`ZipArchive`). Attention au chemin d'écriture des logs, qui doit rester dans un répertoire autorisé en écriture par le compte d'hébergement.

### 8.5 Assets statiques et cache-busting (`cps/cache_buster.py`)

Le calcul de hash MD5 par fichier statique, actuellement fait une fois en mémoire au démarrage du process Python, doit être **précalculé en tâche de build/déploiement** (manifeste JSON versionné) plutôt que recalculé à chaque requête PHP-FPM.

### 8.6 Vérification des dépendances au démarrage (`cps/dep_check.py`)

Concept obsolète dans l'écosystème PHP : **Composer** (via `composer.lock`) couvre déjà nativement la gestion de versions de dépendances. Aucun portage nécessaire.

## 9. Points ouverts nécessitant une décision avant développement

1. **Choix du SGBD** : conserver **SQLite** (recommandé — préserve la compatibilité native avec les fichiers `metadata.db` Calibre existants) ou migrer vers **MySQL/MariaDB** (rupture de compatibilité avec Calibre Desktop, mais parfois perçu comme « plus standard » en mutualisé). *Recommandation : SQLite.* ***Choix : SQLite***
2. **Stack technique** : assemblage minimal de composants (routeur + PDO + Twig + mailer) recommandé, vs. un micro-framework existant (Slim, Laravel Lumen…). *Recommandation : assemblage minimal, plus léger à déployer en mutualisé.* ***Choix : Assemblage minimal***
3. **Migration des mots de passe existants** : ré-hash différé au premier login (nécessite de vérifier temporairement un hash Werkzeug en PHP) vs. réinitialisation forcée pour tous les comptes migrés. *À trancher selon la présence ou non d'une base d'utilisateurs existante à migrer.* ***Pas de base utilisateur à migrer***
4. **Comics CBR/CB7** : ***Choix révisé après audit réel du contrat (§2.1) : extraction réelle via binaire `unrar`/`7z` portable auto-hébergé en priorité (proc_open confirmé fonctionnel), repli automatique en upload sans extraction si le binaire est indisponible (§6.3). Décision initiale « saisie manuelle uniquement » abandonnée, l'audit ayant prouvé l'exécution de binaires possible.***
5. **Conversion de formats** : ***Choix révisé après audit réel du contrat (§2.1) : stratégie hybride — Calibre portable auto-hébergé en solution principale (zéro coût récurrent, confirmé exécutable), adaptateur API tierce (type CloudConvert) en repli configurable si le binaire local casse ou n'est pas souhaité par l'admin (§6.5). Décision initiale « API tierce uniquement » revue à la hausse suite aux tests.***
6. **Google Scholar** : abandon de ce fournisseur de métadonnées, ou tentative d'implémentation fragile à assumer comme telle ? ***Abandon***
7. **Google Drive comme backend de stockage** : fonctionnalité de lot 2 (après V1 disque local uniquement), ou requise dès la V1 ? ***Abandon***
8. **LDAP** : à confirmer une fois l'offre Ionos précise choisie — vérifier concrètement la disponibilité d'`ext-ldap` avant d'engager ce chantier. ***Abandon***
9. **Offre d'hébergement Ionos précise** : ***Résolu — contrat IONOS Pro historique 1&1, domaine `books.laumaille.net`, audité directement (§2.1). PHP 8.5.8 actif, toutes les extensions nécessaires présentes, `proc_open`/`shell_exec` fonctionnels et testés, pas de `noexec`, vrai crontab système à la minute confirmé, SSH actif, Composer à installer, stockage illimité avec plafond de 262 144 fichiers, MySQL illimité (non utilisé, SQLite retenu).***

## 10. Internationalisation

Les 28 langues existantes (`cps/translations/`, format **GNU gettext** `.po`/`.mo`, ~877 chaînes par langue, ~4,4 Mo au total) sont **directement réutilisables sans retraduction**, via l'extension PHP native `gettext` ou un composant de traduction PHP sachant lire du `.po` (ex. Symfony Translation). Seule la couche d'intégration change (Flask-Babel → équivalent PHP). La table statique des noms de langues ISO (`iso_language_names.py`, ~11 000 entrées, 26 locales) est un simple jeu de données à transcoder en tableau PHP statique ou fichiers JSON par locale, sans logique à réécrire.

## 11. Frontend

43 templates Jinja2 (`cps/templates/`) à porter vers Twig (syntaxe très proche, portage majoritairement mécanique). Assets statiques (`cps/static/`, ~17 Mo : CSS, JS, polices, cmaps PDF.js, fichiers de locale JS) conservés tels quels, seule leur méthode de service/cache-busting change (§8.5). Les lecteurs JS (epub.js, pdf.js, lecteur CBZ, lecteur audio) sont a priori indépendants du backend et donc réutilisables sans modification.

## 12. Hors périmètre confirmé (récapitulatif)

- Auto-update applicatif depuis GitHub.
- Redémarrage du process serveur (`/shutdown`).
- Toute la couche serveur HTTP applicatif (gevent/tornado) — remplacée nativement par la plateforme d'hébergement.
- Vérification de dépendances au démarrage (remplacée par Composer).
- Google Drive comme backend de stockage, LDAP, Google Scholar (abandons confirmés §9.6–§9.8).
- **Inscription publique** (écran `/register`, whitelist de domaines email) — retirée du portage, comptes créés exclusivement par l'admin (§5.2).
- **Authentification déléguée par en-tête reverse-proxy** — retirée du portage, pas de SSO externe envisagé (§5.2).

Ne sont **plus** hors périmètre, suite à l'audit réel du contrat (§2.1) qui a invalidé l'hypothèse initiale « pas d'exécution de binaires en mutualisé » :

- La conversion de formats ebook (`ebook-convert`/`kepubify`) — Calibre portable auto-hébergé en priorité, API tierce en repli (§6.5).
- L'extraction de métadonnées/couverture pour CBR (RAR) et CB7 (7-Zip) — binaire portable auto-hébergé, dégradation en repli seulement si le binaire est indisponible (§6.3).
- `calibredb export` reste utilisable directement si Calibre portable est déployé, sinon repli sur la génération OPF pure PHP (§6.5).

## 13. Découpage en lots de développement

Ordre pensé pour rendre l'application réellement utilisable par la famille le plus tôt possible, plutôt que de suivre l'ordre des sections du document. Hypothèse structurante : vous continuerez probablement à cataloguer/enrichir les métadonnées via **Calibre Desktop** (le fichier `metadata.db` restant 100 % compatible, §4.2) et à déposer les fichiers par SFTP en attendant — donc l'upload/édition **via le site web** n'est pas sur le chemin critique pour un usage réel, contrairement au catalogue et à la connexion des liseuses.

### Lot 0 — Socle technique

Front controller, autoload Composer, connexions PDO vers `metadata.db` et `app.db` (§4.2), routeur, Twig, migrations versionnées pour `app.db`, config/secrets (clé de session, chiffrement), logger, table `task_queue` + squelette du worker CLI (§4.3) même vide de tâches réelles pour l'instant, premier déploiement SFTP/SSH sur `books.laumaille.net`.
**Dépend de** : rien. **Résultat** : rien de visible pour un utilisateur, mais l'app tourne, se connecte aux deux bases, et le pipeline de déploiement est validé.

### Lot 1 — Comptes, authentification, permissions

Modèle utilisateur (rôles bitmask, tags autorisés/interdits), session + remember me, table `user_session`, login/logout, Basic Auth (prêt pour OPDS/Kobo même non branché encore), Magic Link, écran admin de création/édition de compte (§5.2 — pas d'inscription publique).
**Dépend de** : Lot 0. **Résultat** : vous pouvez créer les comptes de votre famille/amis avec les bons rôles et restrictions de tags.

### Lot 2 — Catalogue, lecture, téléchargement (jalon MVP interne)

Moteur de listing/tri/filtre avec `common_filters()` central (§5.1), fiche livre, couvertures/vignettes (GD + `convert`/`gs` pour PDF, §6.6), téléchargement en streaming avec support `Range`, lecture en ligne (réutilisation des lecteurs JS existants), recherche simple et avancée, étagères.
**Dépend de** : Lot 1 (les restrictions par tag doivent exister avant d'exposer le catalogue). **Jalon** : à ce stade, vous et votre famille pouvez déjà parcourir, télécharger et lire en ligne la bibliothèque existante depuis un navigateur, avec les permissions et restrictions actives — utilisable réellement, même sans upload web ni liseuses branchées.

### Lot 3 — Liseuses : OPDS, Kobo, envoi Kindle

OPDS en lecture seule (§5.5), synchronisation Kobo complète avec token par appareil et SyncToken (§7.3), envoi vers Kindle par email (§6.5, cas particulier — dépend juste de SMTP, pas de conversion). Correspond directement à l'usage principal annoncé (connexion majoritairement depuis les liseuses).
**Dépend de** : Lot 2. **Jalon** : les trois parcours de connexion documentés en §5.2 (Kobo par token, Kindle par email, génériques par OPDS/Magic Link) sont opérationnels — l'usage réel visé est atteint.

### Lot 4 — Upload et édition de métadonnées via le web

Upload de nouveaux livres (EPUB/FB2/CBZ/CBT natifs, CBR/CB7 via binaire portable si déployé, §6.3), édition de métadonnées et colonnes personnalisées Calibre dynamiques (§4.2), suppression/fusion/renommage de dossiers.
**Dépend de** : Lot 2. Peut être différé sans bloquer l'usage réel puisque Calibre Desktop reste une voie d'administration parallèle valable pendant ce temps.

### Lot 5 — Tâches de fond et conversion de formats

Worker CLI branché sur un vrai crontab (§4.3, confirmé fonctionnel en §2.1), génération de vignettes en batch, backup métadonnées `.opf`, nettoyage, puis conversion de formats (Calibre portable auto-hébergé en priorité + repli API tierce, §6.5) et extraction CBR/CB7 réelle si pas déjà couverte au Lot 4.
**Dépend de** : Lot 0 (squelette worker) pour la partie infrastructure, Lot 3/4 pour les cas d'usage qui en profitent (kepubify pour Kobo, conversion à la demande).

### Lot 6 — Finitions

Internationalisation (28 langues, §10), recherche de métadonnées externes (§7.1), OAuth Google/GitHub si toujours pertinent vu l'absence d'inscription publique (à reconfirmer le moment venu), administration avancée (logs, diagnostics), durcissement sécurité, tests de non-régression.
**Dépend de** : les lots précédents selon la fonctionnalité concernée.

Chaque lot fera l'objet d'un plan d'implémentation détaillé au moment de son démarrage.
