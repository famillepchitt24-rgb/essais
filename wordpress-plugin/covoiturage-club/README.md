# Covoiturage du club — plugin WordPress

Plugin WordPress PHP pour gérer les trajets et les places de covoiturage des adhérents d’un club.

## Prérequis

- WordPress 6.0 ou plus récent
- PHP 8.0 ou plus récent
- Une base MySQL/MariaDB compatible avec WordPress

## Installation

1. Copiez le dossier `covoiturage-club` dans `wp-content/plugins/`.
2. Activez **Covoiturage du club** dans **Extensions**.
3. Allez dans **Covoiturage** dans le menu d’administration et définissez le code d’accès privé du club.
4. Créez ou modifiez une page WordPress et ajoutez le shortcode :

```text
[covoiturage_club]
```

## Fonctionnalités

- Accès privé avec code d’accès stocké sous forme de hash.
- Profil avec prénom et initiale du nom.
- Choix entre déplacement direct sur place et covoiturage.
- Publication de trajets matin ou journée avec 2 à 4 places voyageur.
- Réservation, désistement et annulation par le conducteur.
- Indicateurs visuels du conducteur et des places.
- Récapitulatif des participants sur place et en covoiturage.

Les tables WordPress sont créées à l’activation du plugin. Les données restent dans la base WordPress et ne sont pas envoyées à un service externe.

## Afficher les chiffres Railway

1. Dans **Covoiturage** dans le menu d’administration, indiquez l’URL de l’application Railway, par exemple `https://votre-application.up.railway.app`.
2. Configurez sur Railway la variable `STATS_TOKEN` avec un jeton aléatoire, puis saisissez le même jeton dans le champ **Jeton des statistiques Railway**.
3. Ajoutez le shortcode `[covoiturage_railway_stats]` dans une page WordPress.

Le shortcode appelle `GET /api/stats` côté serveur avec l’en-tête `Authorization: Bearer <jeton>`. Seuls les compteurs agrégés sont affichés ; aucun nom ou détail de trajet n’est exposé. Le jeton ne doit jamais être publié dans une page ou dans le code.
