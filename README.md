# LogiQ (anciennement LogiBanque)

Banque de questions commune à tous les jeux de LogiProf (LogiTour, LogiPoly…). Une correction dans la banque est vue aussitôt par tous les jeux.

## Installation
Téléversez `logibanque.zip` (Extensions › Ajouter › Téléverser), puis activez **LogiBanque**. À l'activation, la banque reprend le classement des questions de LogiTour et de LogiPoly s'ils sont installés ; sinon, elle lit les questions de Sensei. Les différences entre les deux jeux sont listées dans **LogiBanque › Écarts**.

**Traduire avec Claude (par fichiers).** Dans **Traductions**, « Exporter les questions à traduire » donne des fichiers JSON (consignes incluses) à faire traduire par Claude ; « Importer des traductions » reprend les fichiers rendus après contrôle.

**Source des questions, sauvegarde complète.** Dans **Importer / exporter**, la source est « Sensei de ce site » (copie comparée de temps en temps) ou « Sauvegarde importée » (aucun lien avec Sensei). Le bouton « Télécharger la sauvegarde complète » donne un .zip (questions, réponses, explications, traductions, modules, mots-clés, statistiques, questions propres, images) qui se reprend sur un autre site, même sans Sensei (« Reprendre une sauvegarde LogiQ », import par étapes). Le fichier contient le matériel de cours : à garder privé.

**Copie et comparaison avec Sensei.** LogiQ garde sa propre copie des questions (table `wp_lb_contenus` : texte, réponses, explication, image, thème, en `fr`, `de` et `it`). Les jeux ne lisent jamais Sensei, et LogiQ continue sans lui s'il est désactivé ou supprimé (rien n'est retiré). Chaque nuit, chaque semaine (par défaut, dimanche 2 h 30, heure du site), chaque mois ou jamais (réglage dans **Importer / exporter**), et avec le bouton « Comparer avec Sensei maintenant » (**Importer / exporter**), LogiQ compare sa copie aux questions publiées de Sensei (empreinte de chaque question) et reprend les différences : nouvelles ajoutées, modifiées recopiées (puis retraduites), retirées enlevées (classement gardé pour une restauration). Les listes de `includes/exclusions.php` (numéros seulement) écartent des questions des jeux, une seule fois.

**Traductions.** L'allemand et l'italien sont traduits par l'IA du site (AI Client de WordPress 7.0, fournisseur réglé dans Réglages › Connecteurs, par exemple AI Provider for Anthropic), en arrière-plan toutes les 10 minutes ou avec « Traduire en continu » (**LogiQ › Traductions**). Une traduction automatique est jouable tout de suite (état « à relire ») ; corrigée ou validée, elle devient « relue ». Une question dont le français change est retraduite. `lb_question( $id, $avec_reponse, $graine, 'de' )` renvoie la question en allemand (clé `langue` : langue réellement servie, le français si la traduction manque ; `a_relire`). Filtre `logibanque_traduire` pour brancher un autre moteur.

Mises à jour automatiques : dès que le numéro `Version:` de `logibanque.php` augmente sur la branche `main`, WordPress propose la mise à jour.

## Brancher un jeu
Dans l'en-tête de l'extension du jeu : `Requires Plugins: logibanque`. Puis :

```php
// Une question Stockage de charge 2, en 1re et 2e années (tronc commun + maths), sans répéter les questions déjà tirées.
// 1.8.0 : lb_modules( array( 'semestres' => array( 3, 4 ), 'orientations' => array( 'stockage' ) ) ) ; chaque module a aussi « semestre » (1 à 6, ou vide).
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
