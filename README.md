# Graph'in Object Cache

Cache objet persistant pour les sites WordPress de Graph'in, sans serveur Redis.

- **APCu** quand le serveur l'active (mémoire de PHP, le plus rapide) ;
- sinon des **fichiers** : un par clé, écrits puis renommés (atomique), sans aucun verrou, dans
  `wp-content/cache/graphin-object-cache/files/`, protégé par un `.htaccess` ;
- **SQLite** reste disponible sur demande (disque local seulement).

WordPress voit alors un cache persistant (test « cache objet persistant » de Santé du site au vert)
et n'interroge plus la base pour les options, menus, termes et articles déjà lus.

## Fonctionnement

- L'activation copie le drop-in `drop-in/object-cache.php` dans `wp-content/object-cache.php`.
  Elle refuse de remplacer un cache objet qui appartient à une autre extension.
- La désactivation retire le drop-in ; la suppression efface aussi la base SQLite.
- Après une mise à jour de l'extension, le drop-in est remplacé automatiquement.
- Chaque site a son propre préfixe (chemin, base, préfixe de tables) : plusieurs sites sur le même
  serveur ne partagent jamais leurs données. « Vider le cache » ne touche que le site concerné.
- Toute panne du stockage fait retomber le site sur un cache limité à la requête, sans erreur.
- Si une écriture ou une suppression échoue, le stockage de ce site est vidé : une valeur périmée ne
  reste jamais lisible (c'est ce qui faisait revenir des modifications à leur état précédent).

Écran : **Outils > Cache objet** : stockage utilisé, lectures servies par le cache, vidage, retrait,
et choix du stockage (automatique, fichiers, SQLite seul ou APCu seul). Le choix est écrit dans le drop-in,
qui se charge avant la base de données. L'écran affiche aussi un diagnostic d'OPcache (le cache du code
PHP) : mémoire, limite de fichiers, vidages complets, réglages de l'hébergeur et lecture en phrases.

## Réglages (wp-config.php, facultatifs)

| Constante | Effet |
|---|---|
| `GOC_DISABLE` | `true` : coupe le cache persistant (interrupteur d'urgence) |
| `GOC_BACKEND` | `'auto'` (défaut : APCu sinon fichiers), `'apcu'`, `'files'` ou `'sqlite'` |
| `GOC_FILES_PATH` | Dossier du stockage fichiers |
| `GOC_SQLITE_PATH` | Chemin du fichier SQLite |
| `GOC_SQLITE_JOURNAL` | `TRUNCATE` (défaut), `WAL` (disque local uniquement), `DELETE` |
| `WP_CACHE_KEY_SALT` | Ajouté au préfixe des clés |

## Limites à connaître

- APCu est propre à chaque serveur PHP. Sur un hébergement réparti sur plusieurs serveurs (offres
  mutualisées d'entrée de gamme), une modification faite sur un serveur ne serait pas vue des autres :
  utiliser alors `GOC_BACKEND` = `'files'`, ou ne pas activer le cache objet.
- SQLite pose un verrou de fichier à chaque lecture et chaque écriture : sur un disque réseau
  (hébergements mutualisés), ou dès que plusieurs requêtes arrivent ensemble, les requêtes s'attendent
  et le site peut tomber en erreur 500. Le stockage fichiers n'a pas ce défaut.

## Tests

`php bin/test-dropin.php` : tests fonctionnels, panne d'écriture simulée et cohérence avec 8 processus
en parallèle, pour chaque stockage disponible.

## Publication

Chaque push sur `main` dont la version (en-tête `Version:`) n'a pas encore de tag crée une release
GitHub avec `graphin-object-cache.zip` et son empreinte SHA-256, pour la console Graph'in.
