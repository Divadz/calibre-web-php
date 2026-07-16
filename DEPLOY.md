# Déploiement — books.laumaille.net (IONOS Pro)

Référence complète des contraintes et faits vérifiés : `CAHIER_DES_CHARGES.md` §2.1.

## Prérequis serveur (déjà vérifiés)

- PHP web (PHP-FPM/CGI) : sélectionner **8.5** dans le panneau IONOS pour le domaine.
- PHP CLI : utiliser `/usr/bin/php8.5-cli` (le `php` par défaut en SSH est une version 4.4 legacy — ne jamais l'utiliser).
- SSH actif, Composer absent du serveur : dépendances installées **en local** puis `vendor/` uploadé (évite d'installer Composer côté serveur pour l'instant).

## Structure servie

Le point d'entrée est `public/index.php`. Le docroot du domaine reste sur `.../htdocs/books` (racine du projet, non repointé) — le `.htaccess` à la racine redirige tout vers `/public/` et bloque l'accès direct à `src/`, `vendor/`, `database/`, `var/`, `bin/`, `templates/` et à tout fichier `.env*`. **Validé de bout en bout le 2026-07-16** (200 sur `/`, 403 confirmé sur `.env`/`vendor`/`src`/`database`).

Piège rencontré et corrigé : sur ce contrat, une cible de `RewriteRule` **relative** (`public/index.php`) provoque une 500 Apache, alors qu'une cible **absolue** (`/public/index.php`) fonctionne. Cause exacte non confirmée (probablement liée à la dualité de montage `/homepages` vs `/kunden/homepages`, §2.1) — retenir la règle empirique : toujours utiliser des chemins absolus dans les `RewriteRule` sur ce serveur.

Repointer le docroot directement vers `public/` dans le panneau IONOS reste théoriquement possible mais **non testé** et demanderait d'adapter `public/.htaccess` (qui cible actuellement `/public/index.php`, correct seulement en mode « docroot non repointé ») — ne pas changer sans revalider les deux `.htaccess` ensemble.

## ⚠️ Piège majeur : SFTP et SSH voient des stockages différents — déployer via SSH-exec

Découvert le 2026-07-16 : sur ce contrat, **le sous-système SFTP et le shell SSH écrivent sur deux systèmes de fichiers distincts au même chemin absolu**. Un fichier déposé en SFTP est invisible depuis le shell SSH et **n'est pas servi par Apache** (qui lit le FS du shell SSH). Un déploiement `sftp put` ne prend donc pas effet immédiatement (une synchro périodique SFTP→web finit par le propager, avec un délai imprévisible).

**Déployer en écrivant les fichiers via le canal SSH-exec**, pas via SFTP : pour chaque fichier, `mkdir -p` du dossier puis `base64 -d > fichier` en pipant le contenu encodé. Vérifier ensuite avec `grep`/`ls` **via SSH-exec** (pas via SFTP, qui lit l'autre FS et donnerait un faux positif), purger `var/cache/twig/*`, puis valider par `curl` sur l'URL publique. OPcache (`validate_timestamps=On`, `revalidate_freq=2`) se rafraîchit en ~2 s, ce n'est pas la cause des staleness observées.

## Déploiement initial

Depuis le poste local :

```
composer install --no-dev --optimize-autoloader
```

Uploader en SFTP vers `/homepages/23/d164100523/htdocs/books` (vue SSH) — tout le projet **sauf** `.git/`, `.idea/`, `cps/` (code Python d'origine, pas nécessaire en prod), `test/`, fichiers `.py*`.

Sur le serveur, créer le `.env` de production (ne jamais copier le `.env` de dev tel quel) :

```
APP_ENV=production
APP_DEBUG=false
APP_SECRET=<valeur aléatoire de 64 caractères, générée une fois, jamais réutilisée>
CALIBRE_LIBRARY_PATH=<chemin absolu vers le vrai metadata.db de la bibliothèque>
APP_DATABASE_PATH=var/app.db
APP_TIMEZONE=Europe/Paris
```

Générer `APP_SECRET` : `php -r "echo bin2hex(random_bytes(32));"` (à exécuter en local, coller la valeur, ne jamais committer).

Appliquer les migrations (en SSH, avec le bon binaire PHP) :

```
cd /homepages/23/d164100523/htdocs/books
/usr/bin/php8.5-cli bin/migrate.php
```

## Tâches de fond (Lot 5)

Un vrai crontab système est disponible (confirmé §2.1, granularité minute). Crontab installé en
production le 2026-07-16 (le worker draine la file `task_queue`, les tâches récurrentes s'y ajoutent
via `bin/enqueue.php`) :

```
# Calibre-Web PHP — tâches de fond (Lot 5)
* * * * * /usr/bin/php8.5-cli /homepages/23/d164100523/htdocs/books/bin/worker.php >/dev/null 2>&1
15 3 * * * /usr/bin/php8.5-cli /homepages/23/d164100523/htdocs/books/bin/enqueue.php cleanup >/dev/null 2>&1
30 3 * * 0 /usr/bin/php8.5-cli /homepages/23/d164100523/htdocs/books/bin/enqueue.php thumbnails >/dev/null 2>&1
```

Installation non interactive (le crontab était vide) : `printf '…\n' | crontab -`. Vérifier avec
`crontab -l`. Types de tâches disponibles : `cleanup`, `cover-backfill`, `thumbnails` (aussi
déclenchables depuis `/admin/tasks`). Reportés au-delà du MVP : conversion de formats, extraction
CBR/CB7, rendu de couverture PDF.

## Vérification post-déploiement

Ouvrir `https://books.laumaille.net/` — doit afficher la page de contrôle du Lot 0 (version PHP, statut des deux connexions DB, migrations appliquées). À retirer/remplacer dès le Lot 2 (vraie page d'accueil du catalogue).

Penser à supprimer `infos.php` du serveur s'il y est encore (déposé manuellement pendant l'audit §2.1, expose des informations système).
