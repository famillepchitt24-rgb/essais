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
- Publication de trajets matin, après-midi ou journée avec 2 à 4 places voyageur.
- Disponibilité matin, après-midi ou journée complète par adhérent, avec réservations adaptées aux périodes. La période d’un trajet correspond à cette disponibilité, sans choix de période séparé.
- En mode direct, la proposition de véhicule et la participation à un voyage sont désactivées et la liste d’attente est vidée.
- Réservation pour une ou deux personnes, désistement et annulation par le conducteur.
- Le désistement supprime la réservation et l’attente associée, réinitialise la validation des choix et permet de changer de mode ou de période. Un passager peut également se désister d’un trajet annulé ; les anciennes participations annulées sont nettoyées lors d’une nouvelle réservation ou proposition de véhicule.
- Destination de la randonnée récupérée dans les articles d’agenda à la date du trajet.
- Création des trajets limitée aux événements de catégorie **Randonnée** ou **Randonnées**, sans autre mot avant ou après.
- Récapitulatif du jour dans chaque carte : participants, personnes en covoiturage et nombre de véhicules.
- Total des participants (conducteurs + passagers + participants directs) dans le détail par randonnée, l’export CSV et les pages d’événement.
- Liste d’attente par date et par créneau (matin, après-midi ou journée), avec le nombre de passagers en attente de voiture, même sans véhicule proposé.
- Allocation automatique des voyageurs en attente compatibles lorsque le conducteur publie ou réactive un trajet, ou lorsqu’une place se libère.
- Choix du conducteur affiché à côté de son nom : matin, après-midi ou journée.
- Indicateur du nombre de passagers en attente lorsqu’un conducteur annule son trajet.
- Administration des inscrits depuis le menu **Covoiturage > Participants**, avec modification ou suppression d’une ou plusieurs lignes.
- Réactivation possible d’un trajet annulé par son conducteur.
- Menu déroulant des dates d’agenda dans **Votre déplacement** pour afficher le lieu de la randonnée.
- Bilan des participants et du covoiturage reporté sur les articles d’agenda correspondants.
- Indicateurs visuels du conducteur et des places.
- Véhicules dessinés en vue de dessus avec volant, sièges passager avant et trois sièges arrière, états libre, occupé ou non proposé, et une carrosserie jaune le matin, bleue l’après-midi ou verte la journée. Tous les véhicules d’une même date sont regroupés dans une seule carte, avec prise en charge de jusqu’à 5 véhicules par jour.
- Le nom du conducteur et la liste des passagers sont affichés sous le véhicule concerné. Les places libres peuvent être cliquées pour réserver une place pour une personne ; après ce choix direct, seul **Je me désiste** est affiché pour modifier la réservation. Le formulaire **Mes choix** reste disponible pour une réservation de deux personnes.
- Récapitulatif des participants sur place et en covoiturage.
- Récapitulatif compact dans le bloc des trajets, avec détail par date et lieu et export CSV.
- Choix regroupés dans **Mes choix** dans chaque carte trajet : direct/covoiturage, disponibilité, proposition de véhicule avec nombre de places, participation à un voyage ou liste d’attente. Les options de covoiturage sont affichées après validation dans **Enregistrer mes choix**.
- Après **Enregistrer mes choix**, retour à la page d’origine avec le bloc concerné ouvert et la vue complète conservée.
- Les participants directs, conducteurs et voyageurs en attente avec leur statut ou leur créneau sont affichés dans l’en-tête de la date, entre la date et le lieu de randonnée ; les passagers réservés sont listés sous leur véhicule.
- Connexion avec initiale du nom demandée uniquement en cas de prénom similaire.

Les réservations sont gérées par période : un adhérent disponible toute la journée peut combiner le matin et l’après-midi sur des véhicules différents, tandis qu’une réservation pour la journée complète est exclusive.

Les tables WordPress sont créées à l’activation du plugin. Les données restent dans la base WordPress et ne sont pas envoyées à un service externe.

## Destination dans l’agenda

Chaque trajet affiche la destination d’un article publié dont le champ personnalisé `date_randonnee` correspond à la date du trajet. La destination est lue dans le champ `destination`, puis dans `randonnee_destination` ou `lieu` si nécessaire. Si aucun champ n’est renseigné, le titre de l’article est utilisé.

Si votre agenda utilise **The Events Calendar**, le plugin lit directement `_EventStartDate` pour la date et `_EventVenueID` pour récupérer le nom du lieu.

Chaque randonnée de l’agenda est présentée dans un cadre avec son bilan et un lien vers les trajets du jour sur la page Covoiturage. Les articles d’agenda correspondants affichent également le nombre de participants du club et le nombre de personnes en covoiturage pour cette date.

## Afficher les chiffres Railway

1. Dans **Covoiturage** dans le menu d’administration, indiquez l’URL de l’application Railway, par exemple `https://votre-application.up.railway.app`.
2. Configurez sur Railway la variable `STATS_TOKEN` avec un jeton aléatoire, puis saisissez le même jeton dans le champ **Jeton des statistiques Railway**.
3. Ajoutez le shortcode `[covoiturage_railway_stats]` dans une page WordPress.

Le shortcode appelle `GET /api/stats` côté serveur avec l’en-tête `Authorization: Bearer <jeton>`. Seuls les compteurs agrégés sont affichés ; aucun nom ou détail de trajet n’est exposé. Le jeton ne doit jamais être publié dans une page ou dans le code.
