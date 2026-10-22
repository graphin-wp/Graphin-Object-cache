# Graph'in Object Cache

Cache objet persistant pour les sites WordPress de Graph'in, sans serveur Redis.

- **APCu** quand le serveur l'active (mémoire de PHP, le plus rapide) ;
- sinon **SQLite** : une base locale dans `wp-content/cache/graphin-object-cache/`, protégée par un `.htaccess`.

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

Écran : **Outils > Cache objet** : stockage utilisé, lectures servies par le cache, vidage, retrait,
et choix du stockage (automatique, SQLite seul ou APCu seul). Le choix est écrit dans le drop-in,
qui se charge avant la base de données.

## Réglages (wp-config.php, facultatifs)

| Constante | Effet |
|---|---|
| `GOC_DISABLE` | `true` : coupe le cache persistant (interrupteur d'urgence) |
| `GOC_BACKEND` | `'auto'` (défaut), `'apcu'` ou `'sqlite'` |
| `GOC_SQLITE_PATH` | Chemin du fichier SQLite |
| `GOC_SQLITE_JOURNAL` | `TRUNCATE` (défaut, sûr sur disque réseau), `WAL` (disque local uniquement), `DELETE` |
| `WP_CACHE_KEY_SALT` | Ajouté au préfixe des clés |

## Limites à connaître

- APCu est propre à chaque serveur PHP. Sur un hébergement réparti sur plusieurs serveurs (offres
  mutualisées d'entrée de gamme), une modification faite sur un serveur ne serait pas vue des autres :
  utiliser alors `GOC_BACKEND` = `'sqlite'`, ou ne pas activer le cache objet.
- SQLite sur un disque réseau reste plus lent qu'APCu ; mesurer avant de le laisser en place.

## Publication

Chaque push sur `main` dont la version (en-tête `Version:`) n'a pas encore de tag crée une release
GitHub avec `graphin-object-cache.zip` et son empreinte SHA-256, pour la console Graph'in.
