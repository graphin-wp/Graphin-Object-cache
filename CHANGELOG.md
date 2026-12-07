# Historique des versions de Graph'in Object Cache

## 1.2.1 (2026-12-07)

Mises à jour depuis les releases GitHub, installées automatiquement 24 h après leur publication.
- Le zip n'est installé que si son empreinte SHA-256 correspond au fichier .sha256 de la release.
- `define( 'GRAPHIN_AUTOUPDATE', false );` dans wp-config.php coupe l'installation automatique du site.
- Le drop-in passe en 1.2.1 sans changement de code (l'extension et le drop-in portent la même version).
- Tests : `bin/test-updater.php`.

## 1.2.0 (2026-11-17)

Diagnostic d'OPcache dans l'écran Outils > Cache objet, pour savoir si le cache du code PHP est plein
avant de chercher ailleurs la cause d'une lenteur (constaté sur un site client, hébergement mutualisé OVH).
- Nouveau bloc « Cache du code PHP (OPcache) » : mémoire utilisée et libre, fichiers en cache face à
  la limite, lectures servies par le cache, vidages complets (par manque de mémoire ou de clés), réglages
  de l'hébergeur, et nombre de fichiers PHP chargés par la page.
- Une lecture en phrases : alerte si la mémoire a manqué ou si la limite de fichiers est atteinte,
  avertissement si moins de 5 % de mémoire libre ou si le taux de réussite est bas.
- Quand l'hébergeur désactive OPcache ou en cache les statistiques, l'écran le dit au lieu de deviner.
- Le drop-in passe en 1.2.0 sans changement de code (l'extension et le drop-in portent la même version).
- Tests : `bin/test-opcache.php`.

## 1.1.0 (2026-11-17)

Correction des erreurs 500 et des modifications qui revenaient à leur état précédent (constatées sur
un site client, hébergement mutualisé OVH sans APCu).
- Nouveau stockage « fichiers » : un fichier par clé, écriture atomique, aucun verrou. En mode automatique,
  il remplace SQLite quand APCu est absent. SQLite reste disponible dans l'écran Outils > Cache objet.
- SQLite posait un verrou de fichier à chaque lecture et écriture : sous plusieurs requêtes simultanées
  (ou sur disque réseau) elles s'attendaient jusqu'à l'erreur 500.
- Si une écriture ou une suppression échoue, le stockage du site est vidé au lieu d'être simplement coupé :
  l'ancienne valeur ne reste plus lisible. Même réflexe quand APCu refuse une écriture.
- SQLite : `synchronous` repasse à NORMAL (OFF pouvait abîmer la base).
- Tests : `bin/test-dropin.php`.

## 1.0.0 (2026-10-22)

Première version. Drop-in de cache objet persistant avec stockage APCu ou SQLite, préfixe par site,
vidage global et par groupe (par numéros de génération), groupes non persistants, multisite,
repli automatique sans cache en cas de panne du stockage, écran Outils > Cache objet,
installation et retrait automatiques du drop-in, refus de remplacer un cache objet tiers.
