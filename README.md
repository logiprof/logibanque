# LogiBanque

Banque de questions commune à tous les jeux de LogiProf (LogiTour, LogiPoly…). Une correction dans la banque est vue aussitôt par tous les jeux.

## Installation
Téléversez `logibanque.zip` (Extensions › Ajouter › Téléverser), puis activez **LogiBanque**. À l'activation, la banque reprend le classement des questions de LogiTour et de LogiPoly s'ils sont installés ; sinon, elle lit les questions de Sensei. Les différences entre les deux jeux sont listées dans **LogiBanque › Écarts**.

**Synchronisation avec Sensei.** La banque suit Sensei toute seule : à chaque enregistrement d'une question Sensei, une fois par jour et à chaque mise à jour de l'extension (bouton « Synchroniser avec Sensei maintenant » dans **Importer / exporter**). Questions publiées ajoutées, questions à la corbeille retirées (classement gardé pour une restauration), titres et catégories mis à jour. Le texte et les réponses sont toujours lus en direct dans Sensei. Les listes de `includes/exclusions.php` (numéros seulement) écartent des questions des jeux, une seule fois.

Mises à jour automatiques : dès que le numéro `Version:` de `logibanque.php` augmente sur la branche `main`, WordPress propose la mise à jour.

## Brancher un jeu
Dans l'en-tête de l'extension du jeu : `Requires Plugins: logibanque`. Puis :

```php
// Une question Stockage de charge 2, en 1re et 2e années (tronc commun + maths), sans répéter les questions déjà tirées.
$id = lb_draw( array( 'annees' => '1,2', 'orientations' => array( 'tc' ), 'maths' => true, 'domaine' => 'stockage', 'charge' => 2 ), $deja_tirees );
$q  = lb_question( $id, $avec_reponse = false, $graine = $tirage_id ); // texte, type, choix, image, module, repère, thème, domaine, charge
lb_record( $id, 'monjeu' );            // tirage
lb_record( $id, 'monjeu', $juste );    // verdict
```

| Fonction | Rôle |
| --- | --- |
| `logibanque_ready()` | La banque est installée et contient des questions. |
| `lb_domaines()`, `lb_charges()`, `lb_statuts()`, `lb_types()` | Vocabulaire commun. |
| `lb_modules( $filtres )` | Modules (annees, orientations, maths, domaine). |
| `lb_pool( $criteres )` | IDs des questions jouables. |
| `lb_draw( $criteres, $exclure )` | Une question au hasard (0 si aucune). |
| `lb_matrix( $criteres )` | Nombre de questions par domaine et par charge. |
| `lb_question( $id, $avec_reponse, $graine )` | Contenu prêt pour l'appli. |
| `lb_row( $id )` | Classement d'une question. |
| `lb_record( $id, $jeu, $juste )` | Statistiques communes. |

Critères : `annees`, `orientations`, `maths`, `modules`, `domaine`, `domaine_map` (module => domaine imposé par le jeu), `charge`, `mots`, `source`, `contexte`, `revoir`. Détail dans `includes/class-lb-api.php`.

Action WordPress `logibanque_question_updated` ($id) à chaque modification.

## Données
Les questions ne sont **pas** dans ce dépôt : elles restent sur le site (Sensei et tables `wp_lb_*`).
