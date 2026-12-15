<?php

declare(strict_types=1);

/**
 * Catalogue de traduction anglais (cahier des charges §10). La clé est la chaîne source française
 * utilisée dans les templates via le filtre `trans` ; une chaîne absente ici reste affichée en
 * français (repli gracieux), ce qui permet d'étendre la couverture progressivement.
 */
return [
    // Navigation / chrome
    'Bibliothèque' => 'Library',
    'Recherche' => 'Search',
    'Étagères' => 'Shelves',
    'Ajouter un livre' => 'Add a book',
    'Utilisateurs' => 'Users',
    'Tâches' => 'Tasks',
    'Diagnostics' => 'Diagnostics',
    'Déconnexion' => 'Log out',
    'Connexion' => 'Log in',
    'Langue' => 'Language',

    // Accueil / catalogue
    'Livres récents' => 'Recent books',
    'Aucun livre.' => 'No books.',
    'Affichage' => 'View',
    'Grille' => 'Grid',
    'Liste' => 'List',

    // Vue Manga
    'Mangas' => 'Manga',
    'Par série' => 'By series',
    '%s% séries' => '%s% series',
    '%s% série' => '%s% series',
    // (« %n% tomes » / « 1 tome » : compteur de tomes d'une série)
    '%n% livres' => '%n% books',
    '1 livre' => '1 book',
    'Sans série' => 'No series',
    '%n% tomes' => '%n% volumes',
    '1 tome' => '1 volume',
    'Tout télécharger' => 'Download all',
    'Arrêter' => 'Stop',
    'Terminé' => 'Done',
    'Télécharger les %n% tomes de « %name% » (%format%, %size%), un fichier par tome ? Le navigateur peut demander l\'autorisation de télécharger plusieurs fichiers.' => 'Download the %n% volumes of “%name%” (%format%, %size%), one file per volume? Your browser may ask for permission to download multiple files.',
    'Divers' => 'Mixed',
    'Manga' => 'Manga',
    'Mangas par série' => 'Manga by series',
    '« Précédent' => '« Previous',
    'Suivant »' => 'Next »',
    'Page %page% / %total%' => 'Page %page% / %total%',

    // Connexion
    "Nom d'utilisateur" => 'Username',
    'Mot de passe' => 'Password',
    'Se souvenir de moi' => 'Remember me',
    'Se connecter' => 'Sign in',
    'Se connecter sans mot de passe (Magic Link)' => 'Sign in without a password (Magic Link)',

    // Fiche livre
    'Éditer les métadonnées' => 'Edit metadata',
    'Note :' => 'Rating:',
    'Tags :' => 'Tags:',
    'Langue(s) :' => 'Language(s):',
    'Télécharger %format%' => 'Download %format%',
    'Envoyer %format% vers Kindle' => 'Send %format% to Kindle',
    'Préparer un format liseuse' => 'Prepare an e-reader format',
    'Convertir en AZW3 (Kindle)' => 'Convert to AZW3 (Kindle)',
    'Convertir en KEPUB (Kobo)' => 'Convert to KEPUB (Kobo)',
    'Retour à la fiche' => 'Back to the book',
    'Trier par auteur' => 'Sort by author',
    'Par auteur et série' => 'By author and series',
    'Voir les ajouts récents' => 'Show recent additions',
];
