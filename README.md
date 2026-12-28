# Registre de sorties – club d'aviron

Application web (PHP + HTML/CSS/JavaScript, sans framework ni dépendance) pour inscrire les
départs et retours de bateaux sur une borne tactile, et gérer la flotte, les rameurs et les
problèmes matériels depuis un écran d'administration.

## Prérequis

- PHP 8.0 ou plus récent, avec les extensions `pdo_sqlite` (ou `pdo_mysql`) et `mbstring`
- Un serveur web (Apache, Nginx, ou `php -S localhost:8000` pour essayer)

## Installation

1. Copier le dossier sur le serveur.
2. Vérifier que le dossier `data/` est accessible en écriture par PHP (base SQLite).
3. Ouvrir `install.php`, choisir le mot de passe d'administration.
4. Aller dans **Administration** pour saisir les bateaux et les rameurs.
5. Ouvrir `index.php` sur la borne (mode plein écran / kiosque du navigateur).

Pour MySQL/MariaDB, modifier `dsn`, `db_user` et `db_pass` dans `config.php`
(ou mieux, dans un fichier `config.local.php` qui surcharge `config.php`).

Avec Nginx, interdire l'accès direct aux dossiers `data/`, `lib/` et `lang/`
(les fichiers `.htaccess` fournis ne servent qu'à Apache).

## Tester avec Podman (macOS, Linux)

Prérequis sur Mac : `brew install podman`, puis une fois `podman machine init` et `podman machine start`.

```sh
./container/podman.sh up      # construit et lance : http://localhost:8080/install.php
./container/podman.sh dev     # le code est lu depuis ce dossier, sans reconstruire
./container/podman.sh logs    # journaux Apache et PHP
./container/podman.sh down    # arrête (la base est conservée dans le volume aviron-data)
./container/podman.sh reset   # arrête et efface la base
```

Autre port : `PORT=8090 ./container/podman.sh up`.

## Organisation

| Fichier | Rôle |
|---|---|
| `index.php` | Borne tactile : bateaux sur l'eau, nouvelle sortie, retour |
| `admin.php` | Administration (protégée par mot de passe) |
| `stats.php` | Statistiques (réservées à l'administration) |
| `api.php` | API JSON utilisée par les deux écrans |
| `install.php` | Création des tables et du mot de passe |
| `config.php` | Nom du club, base de données, langues, fuseau horaire |
| `lib/schema.php` | Structure de la base (SQLite et MySQL) |
| `lib/entities.php` | Description des tables pour l'administration |
| `lib/stats.php` | Calcul des statistiques |
| `lib/import.php` | Import de la flotte (inventaire Excel ou CSV) |
| `lib/xlsx.php` | Lecture des classeurs Excel, sans dépendance |
| `lib/lists.php` | Import des listes de référence |
| `lang/*.json` | Traductions |
| `assets/` | CSS et JavaScript |

## Base de données

- `boat_types` : liste ouverte des types (code, nombre de rameurs, barré ou non, brevet minimum)
- `boats` : nom, type, n° d'inventaire, fabricant, modèle, date d'achat, indisponibilité + raison,
  commentaires (repris de l'inventaire), notes (du club), archivage
- `issue_types` : liste ouverte des types de problèmes, avec leur portée (bateaux, matériel ou les deux)
- `boat_issues` : problèmes par bateau : type, précisions libres (place, côté, pièce), date d'anomalie, date de correction
- `equipment_categories` : liste ouverte des catégories de matériel (chariot, rack mobile, véhicule, coque de sécurité, ergomètre…)
- `equipment` : le matériel du club hors bateaux, avec indisponibilité et archivage
- `equipment_issues` : problèmes du matériel, même structure que ceux des bateaux
- `rower_categories` : liste ouverte des catégories
- `rowers` : nom, prénom, n° d'affiliation, catégorie, plus haut brevet obtenu, archivage
- `outings` + `outing_rowers` + `outing_guests` : date, heures de départ et d'arrivée, bateau, équipage
  (rameurs du club et invités), observations, brevets mémorisés au moment de la sortie

## Heures de départ

Une heure de départ dans le futur est refusée, sur la borne comme dans l'administration
(une sortie ne peut pas non plus être datée d'un jour futur). La référence est l'horloge
du serveur : la borne l'utilise pour pré-remplir l'heure, même si celle de la tablette dérive.

## Statistiques

Accessibles depuis l'administration, sur une période choisie :
nombre de sorties et heures sur l'eau, sorties dans le temps (par jour jusqu'à 2 mois,
par semaine jusqu'à 1 an, par mois au-delà), sorties par jour de la semaine selon la saison
(printemps mars–mai, été juin–août, automne sept.–nov., hiver déc.–févr.), délai médian de
réparation des problèmes, problèmes dans le temps et par bateau, bateaux les plus et les moins utilisés.
Les problèmes et les sorties sont comptés à leur date de début (date d'anomalie, date de sortie).

## Import de la flotte (Excel ou CSV)

Administration › Bateaux › « Importer un fichier » lit directement le classeur d'inventaire (.xlsx ou
.xlsm ; la feuille « Inventaire » est cherchée en premier, les macros ne sont jamais exécutées) ou un export
CSV (séparateur virgule ou point-virgule, UTF-8 ou Windows-1252). Colonnes reprises, quelle que soit leur
position : Matériel → type, N° club → n° d'inventaire, Marque → fabricant, Nom (Modèle) → nom,
Commentaires → commentaires. Année et Propriétaire ne sont pas repris.

- Un nom terminé par une parenthèse est coupé : « Davanti (Italia S) » → nom « Davanti », modèle « Italia S ».
  Sans parenthèse, le modèle déjà saisi dans l'application est conservé.

- Les lignes dont le matériel commence par Aviron, Coque de sécurité ou Moteur sont ignorées
  (liste réglable avec `import_skip_types` dans `config.php`).
- Un aperçu montre, avant tout enregistrement, la correspondance proposée entre les types du fichier
  et ceux de l'application (à créer sinon), et les lignes à vérifier.
- Un nom absent ou inexploitable (« ? », formule Excel cassée) est remplacé par « Marque + numéro »,
  à renommer ensuite ; un n° club en double est laissé vide sur la seconde ligne.
- « P476 » et « P 476 » sont considérés comme le même numéro, écrit « P 476 ».
- Réimporter un inventaire met à jour les bateaux existants (reconnus par leur n° d'inventaire, ou par
  nom et fabricant à défaut) au lieu de les créer une deuxième fois. Les bateaux absents du fichier ne
  sont ni supprimés ni modifiés.
- Option « Effacer les bateaux actuels avant l'import » : efface tous les bateaux, leurs sorties (équipages
  compris) et leurs problèmes, après avoir tapé EFFACER et confirmé. Rameurs, matériel et listes ne sont pas touchés.
- Option « Supprimer ensuite les types de bateaux qui ne servent plus » : nettoie la liste des types.
- Les **commentaires** d'un bateau sont la copie de la colonne du fichier et sont remplacés à chaque
  import ; les **notes** sont réservées au club et ne sont jamais modifiées par l'import.

## Import des listes (types de problèmes, catégories)

Sur les onglets Types de problèmes, Catégories de matériel et Catégories (rameurs), « Importer une liste »
lit la première colonne d'une feuille de classeur ou d'un CSV (la première cellule est le titre).
En mode « remplacer », les éléments actuels absents du fichier sont supprimés ; ceux qui sont déjà utilisés
sont rattachés à un élément du fichier (proposé automatiquement : « Portant cassé ou tordu » → « portant »),
retirés ou conservés, au choix, après confirmation.

Une installation neuve démarre avec les listes du club (« Liste des éléments défectueux ») :
27 éléments défectueux pour les types de problèmes, 11 types de matériel pour les catégories de matériel.
Le type de problème « autre » est toujours présent, en fin de liste : il est ajouté s'il manque et n'est
jamais supprimé par un import de liste.

## Problèmes et matériel

Sur la borne, « Signaler un problème » permet de déclarer un problème sur un bateau ou sur du
matériel à tout moment ; le retour d'un bateau le permet aussi. Pour le matériel, on choisit le type
(liste « Catégories de matériel ») puis on écrit son identification, par exemple « PM5 numéro 32 ».
Un matériel encore inconnu est ajouté automatiquement à Administration › Matériel ; les identifications
déjà connues sont proposées à la saisie et reconnues sans tenir compte des majuscules ni des espaces. Le type se choisit dans une liste
(modifiable dans Administration › Listes › Types de problèmes) et les précisions sont obligatoires :
un message rappelle d'indiquer la place et le côté, par exemple « portant n°1 tribord cassé ».

## Invités

Pendant le choix de l'équipage, « Ajouter un invité » inscrit une personne extérieure au club
(nom et brevet) pour cette seule sortie, sans l'ajouter à la liste des rameurs. Les invités
occupent une place, comptent dans les alertes de brevet et apparaissent dans les statistiques.

## Réservation d'un bateau

Dans la fiche d'un bateau (administration uniquement), le champ « Réservation » signale un usage
prioritaire, par exemple « équipage para-aviron PR3 », avec une date de fin facultative. Sur la borne, le
bateau reste disponible : la réservation est affichée sur sa tuile, rappelée au moment de composer
l'équipage et du départ, puis notée dans les observations de la sortie si le bateau part quand même.
Après la date de fin, la réservation n'est plus affichée sur la borne (la liste de l'administration
l'indique « échue » jusqu'à ce qu'on l'efface).

## Brevets

Chaque type de bateau a un brevet minimum (0 = aucun) et chaque rameur son plus haut brevet
obtenu. Sur la borne, un rameur sous le niveau du bateau reste sélectionnable : une alerte
s'affiche, et la sortie enregistrée porte une ligne « ⚠ Brevet insuffisant » dans ses observations.
Le nombre de niveaux se règle avec `brevet_levels` dans `config.php` (3 par défaut).

Le brevet exigé et celui de chaque personne sont mémorisés au moment de la sortie : la liste
« Sorties sans le brevet requis » de la page Statistiques reste juste même après l'obtention d'un
brevet. Pour les sorties enregistrées avant cette version, ce sont les brevets connus lors de la
mise à jour qui sont repris.

Les bases installées avec une version précédente reçoivent les nouvelles colonnes
automatiquement à la première ouverture d'une page.

Un bateau ou un rameur qui a déjà des sorties ne peut pas être supprimé (l'historique
serait faussé) : cocher « Archivé » pour le retirer de la borne.

## Ajouter une langue

1. Copier `lang/fr.json` en `lang/de.json` (par exemple) et traduire les valeurs.
2. Ajouter `'de' => 'Deutsch'` dans `languages` de `config.php`.

Une clé absente d'un fichier de langue s'affiche dans la langue par défaut.

## Ajouter un champ

1. Ajouter la colonne en base (`ALTER TABLE …`) et dans `lib/schema.php`.
2. Déclarer le champ dans `lib/entities.php`.
3. Ajouter le libellé `f.<champ>` dans chaque fichier de langue.

Le formulaire d'administration et l'API le prennent en charge automatiquement.
