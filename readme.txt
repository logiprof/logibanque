=== LogiBanque – banque de questions ===
Contributors: logiprof
Requires at least: 6.5
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later

Banque de questions commune à tous les jeux de LogiProf (LogiTour, LogiPoly…).

== Description ==
* Une seule banque pour tous les jeux : une correction est vue aussitôt par chacun.
* Questions des cours Sensei (jamais modifiées) et questions propres à la banque (mêmes types que Sensei).
* Classement commun : module, domaine (réception, stockage, expédition, sécurité, maths), charge 1 à 4, statut, mots-clés.
* Statistiques communes : tirages et réussites de chaque question, tous jeux confondus, avec propositions de charge.
* Fusion à l'installation des copies de LogiTour et de LogiPoly ; page « Écarts » pour trancher les différences.
* Réservé aux administrateurs.

== Changelog ==
= 1.1.0 =
* Synchronisation automatique avec Sensei : à chaque enregistrement d'une question, une fois par jour et à la mise à jour. Les questions publiées qui manquent sont ajoutées (module lu dans la catégorie, une catégorie connue ou le cours du quiz ; charge proposée d'après la leçon ; mot-clé « nouvelle-sensei »), les questions mises à la corbeille ou effacées sont retirées (classement gardé et repris si elles sont restaurées), titres et catégories suivent Sensei, une question rangée dans la catégorie d'un autre module change de module.
* Plus aucune question à la corbeille ou en brouillon n'est tirée.
* Listes d'exclusion : la liste « Propositions questions Sensei M101 » (12.12.2026) écarte ses questions des jeux (statut « exclue », mot-clé « revue-m101 »).
* Importer / exporter : bouton « Synchroniser avec Sensei maintenant » et compte rendu de la dernière synchronisation.
= 1.0.0 =
* Première version : banque commune, questions propres, modules, écarts, statistiques, import Sensei, import et export CSV, mises à jour depuis GitHub.
