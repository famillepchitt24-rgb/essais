# Covoiturage du club

PWA privée pour organiser les trajets des adhérents d’un club. Elle fonctionne sur téléphone avec Node.js, sans framework ni dépendance externe.

## Fonctionnalités

- Accès réservé aux adhérents avec un code d’accès commun.
- Profil limité au prénom et à l’initiale du nom.
- Choix entre déplacement direct sur place et covoiturage, mémorisé sur le téléphone.
- Récapitulatif des participants sur place et en covoiturage.
- Publication d’un trajet pour le matin ou la journée.
- Choix de 2 à 4 places voyageur, en plus du conducteur.
- Indicateurs visuels du conducteur, des places occupées et des places disponibles.
- Réservation, désistement et annulation par le conducteur.
- Filtres par date et par période.
- Installation sur l’écran d’accueil d’un téléphone.

## Démarrage local

Node.js 20 ou plus récent est requis.

```bash
export CLUB_ACCESS_CODE='choisissez-un-code-prive'
export SESSION_SECRET='generez-une-longue-chaine-aleatoire'
npm start
```

Ouvrez `http://127.0.0.1:3000`. Les données sont créées dans `data/covoiturage.json`.

## Déploiement Railway

Le dépôt inclut un `Dockerfile` pour Node.js 22. Pour déployer l’application :

1. Créez un service Railway depuis le dépôt GitHub et sélectionnez la branche à déployer.
2. Dans **Settings > Volumes**, ajoutez un volume avec le chemin de montage `/app/data`. Le plan Free inclut 0,5 Go de stockage.
3. Dans **Variables**, configurez `CLUB_ACCESS_CODE` avec le code privé du club, `SESSION_SECRET` avec une longue chaîne aléatoire, `DATA_FILE` avec `/app/data/covoiturage.json` et `STATS_TOKEN` avec un jeton aléatoire distinct pour l’intégration WordPress.
4. Dans **Settings > Networking**, générez un domaine. Railway fournit le port via `PORT` ; le Dockerfile configure `HOST=0.0.0.0` et `NODE_ENV=production`.
5. Déployez le service, puis ouvrez le domaine HTTPS fourni par Railway sur votre téléphone.

Le fichier `data/covoiturage.json` sera alors stocké sur le volume persistant. Conservez le chemin de montage `/app/data` pour ne pas perdre l’accès aux données. Le plan Free met le service en veille après inactivité ; le premier accès peut donc prendre quelques secondes.

## Statistiques pour WordPress

`GET /api/stats` retourne uniquement les compteurs agrégés : participants, déplacements directs, covoiturage, conducteurs et passagers. L’endpoint exige l’en-tête `Authorization: Bearer <STATS_TOKEN>`. Ne rendez jamais ce jeton public.

## Déploiement générique

Déployez l’application sur un hébergeur Node.js avec HTTPS. Configurez `CLUB_ACCESS_CODE`, `SESSION_SECRET` et un volume persistant pour `DATA_FILE`. Les paramètres `HOST` et `PORT` peuvent être adaptés à la plateforme. L’installation de la PWA nécessite HTTPS, sauf sur localhost.

Le code d’accès doit être transmis uniquement aux adhérents. Ce premier niveau d’accès ne remplace pas une gestion individuelle des adhésions ; celle-ci nécessiterait un fournisseur d’identité. Le stockage JSON convient à un petit club ; une base de données managée est préférable si le volume de trafic augmente.

## Vérifications

```bash
npm run check
npm test
```

Les tests utilisent uniquement des connexions locales et un stockage temporaire.
