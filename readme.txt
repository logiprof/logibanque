=== LogiQ – banque de questions ===
Contributors: logiprof
Requires at least: 6.5
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 1.8.1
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
= 1.8.1 =
* Modules : champs « Formation » (CFC, AFP, CFC et AFP), « Année AFP » (1re ou 2e) et « Semestre AFP » (S1 à S4) dans LogiQ › Modules : un module commun peut avoir une autre année et un autre semestre en AFP. Rappel des modules AFP sans année AFP ou au semestre qui ne correspond pas.
* lb_modules() accepte le filtre « formations » (cfc, afp ; un module sans formation compte comme CFC).
* includes/semestres.php accepte aussi la formation, l'année et le semestre AFP.
= 1.8.0 =
* Modules : nouveau champ « Semestre » (1 à 6) dans LogiQ › Modules, gardé dans les sauvegardes. Rappel en haut de la page : modules sans semestre, et semestre qui ne correspond pas à l'année (S1–S2 = 1re année, S3–S4 = 2e, S5–S6 = 3e).
* lb_modules() accepte le filtre « semestres » (ex. array( 3, 4 )) et renvoie le semestre de chaque module.
* Semestres fournis avec l'extension (includes/semestres.php) : appliqués une fois aux modules qui n'en ont pas encore ; un semestre choisi à la main n'est jamais remplacé.
= 1.7.2 =
* Traductions › encadré « Questions écartées des jeux » (banque qui ne suit pas Sensei : sauvegarde importée, édition autonome) : supprimer d'un coup les questions exclues et les doublons, en français, en allemand et en italien, avec confirmation. Elles ne comptent plus dans les traductions « à faire ».
* Les questions supprimées sur un site (une à une ou d'un coup) sont retenues : une sauvegarde importée plus tard les laisse de côté (compte rendu de l'import). Lien « Oublier cette liste » pour pouvoir les remettre.
= 1.7.1 =
* Question modifiée en français : LogiQ le dit clairement. Avertissement en haut des pages LogiQ (« N questions modifiées en français : la traduction en allemand et en italien doit aussi être refaite »), après l'enregistrement d'une question propre ou du français dans « Texte et traductions », et dans le compte rendu de la comparaison avec Sensei. Nouvelle liste Traductions › « Français modifié : à retraduire » (avec l'ancienne traduction) ; compteur sur le menu Traductions et sur les cartes de langue. Dans « Texte et traductions », la langue porte « à refaire : français modifié » et l'ancienne traduction est proposée pour être corrigée. En attendant, les jeux affichent ces questions en français.
* Supprimer une question dans « Texte et traductions » (banque qui ne suit pas Sensei : sauvegarde importée, édition autonome) : la question est retirée en français, en allemand et en italien, avec son classement, ses mots-clés et ses écarts. Une question propre supprimée, ou une question effacée dans Sensei, est aussi retirée dans toutes les langues (comme avant).
= 1.7.0 =
* Édition autonome : une sauvegarde LogiQ rangée dans le dossier banque/ de l'extension est importée toute seule à la première ouverture de l'administration si la banque du site est vide (sans reprendre Sensei ni les jeux à l'activation) ; sinon, encadré « Banque incluse » avec le bouton « Importer la banque incluse ». Pas de comparaison avec Sensei avant cet import. Les mises à jour de l'extension gardent la banque (elle est dans la base de données du site).
* Modifier le français dans LogiQ (page « Texte et traductions ») quand la banque ne suit pas Sensei (sauvegarde importée, édition autonome) ou que Sensei n'a pas la question : question, texte complémentaire, réponses, explication, thème ; les traductions de la question sont alors à refaire.
* LogiQ › Questions : lien « texte et traductions » pour chaque question.
= 1.6.0 =
* Énoncés des exercices de maths : un titre Sensei fait seulement d'un numéro d'exercice (« M802 – Mathématiques – Ex2 », « Ex 3 », « Exercice n° 1 ») est remplacé dans la banque par l'énoncé complet du texte de la question (question, données du calcul, listes) ; tableaux et images restent affichés sous l'énoncé. Devant une vraie question (« Ex 3 : Combien… ? »), seul le numéro est enlevé. Appliqué à la copie depuis Sensei, une fois aux questions déjà copiées (même sans Sensei) et aux sauvegardes importées ; les traductions de ces questions sont refaites.
* Importer / exporter : encadré « Énoncés des exercices » avec les exercices sans énoncé dans Sensei et les questions qui renvoient à un autre exercice (« exercice précédent »), à vérifier.
= 1.5.1 =
* Traductions › « Traduire avec Claude » : modèle de fichier téléchargeable, à remplir ou rempli (cinq questions inventées de chaque type délicat), avec les consignes de l'export actuel.
= 1.5.0 =
* Traduire avec Claude (par fichiers), page Traductions : exporter les questions à traduire (à traduire, à relire ou toutes ; allemand, italien ; par module ; 25 à 200 questions par fichier, zip s'il y en a plusieurs). Chaque fichier JSON contient les consignes de traduction (allemand et italien de Suisse, réponses, HTML, textes à trous), le français et les champs à remplir ; « à relire » : la traduction actuelle est dans le fichier.
* Importer les fichiers rendus (plusieurs .json ou un .zip ; texte autour du JSON accepté) : mêmes contrôles que pour l'IA du site (nombre de réponses, séparateurs « || »), question au français modifié depuis l'export laissée de côté, titres des modules repris. Marquées « à relire », ou « relues » si on le coche ; une traduction déjà relue n'est remplacée que par une traduction marquée relue. Compte rendu détaillé.
= 1.4.1 =
* Correction : le lien « Réglages › Connecteurs » de la page Traductions menait à « La page demandée n’existe pas » avec les versions récentes de WordPress. L’adresse est maintenant lue dans le menu Réglages.
= 1.4.0 =
* Sauvegarde complète (Importer / exporter) : un fichier .zip avec toute la banque (questions, réponses, explications, traductions allemandes et italiennes avec leur état, modules, mots-clés, statistiques, questions propres, images). Avec ou sans les images.
* Reprendre une sauvegarde sur un autre site, même sans Sensei : import en plusieurs étapes avec avancement (la page reste ouverte), images ajoutées à la médiathèque et adresses remplacées, questions propres recréées (modifiables), traductions gardées. Option « vider la banque avant ». Gros fichier : dépôt par FTP dans wp-content/uploads/logiq-import/.
* Source des questions au choix : « Sensei de ce site » (copie comparée de temps en temps) ou « Sauvegarde importée » (aucun lien avec Sensei). Une sauvegarde d'un autre site passe la source sur « Sauvegarde importée » ; revenir à Sensei peut remplacer les questions Sensei de la banque par celles du Sensei de ce site (les questions propres restent).
* Banque vide : la page Importer / exporter propose les deux possibilités.
= 1.3.0 =
* LogiQ fonctionne sans Sensei : si Sensei est désactivé ou supprimé, la banque et les jeux continuent avec la copie de LogiQ, et rien n'est retiré (la comparaison s'arrête et le dit).
* Fréquence de la comparaison avec Sensei au choix (Importer / exporter) : chaque nuit, chaque semaine (par défaut), chaque mois ou jamais (bouton seulement).
* Page Importer / exporter : état de Sensei (actif ou non) et nombre de questions copiées dans LogiQ.
* Une question n'est écartée des jeux que si Sensei l'a encore à la corbeille ou en brouillon ; si Sensei n'a plus du tout la question, la copie de LogiQ est jouée. Nouvelles fonctions pour les jeux : lb_jouable_sql(), lb_sensei_present().
= 1.2.0 =
* Nouveau nom : LogiQ (anciennement LogiBanque ; identifiant « logibanque » inchangé, aucune réinstallation).
* LogiQ garde sa propre copie des questions (texte, réponses, explication, image) : les jeux ne lisent plus Sensei pendant une partie.
* Comparaison avec Sensei une fois par semaine (nuit du samedi au dimanche, 2 h 30) et bouton « Comparer avec Sensei maintenant » : questions nouvelles ajoutées, modifiées recopiées, retirées enlevées. Plus de lien direct avec Sensei.
* Questions et réponses en allemand et en italien, traduites par l'IA du site (AI Client de WordPress, fournisseur au choix, ex. AI Provider for Anthropic) : en arrière-plan ou « Traduire en continu » ; traduction jouable tout de suite et marquée « à relire » ; page de relecture et de correction ; titres des modules traduits.
* Interface pour les jeux : lb_question( $id, $avec_reponse, $graine, $langue ), lb_langues(), lb_module_titre().
= 1.1.0 =
* Synchronisation automatique avec Sensei : à chaque enregistrement d'une question, une fois par jour et à la mise à jour. Les questions publiées qui manquent sont ajoutées (module lu dans la catégorie, une catégorie connue ou le cours du quiz ; charge proposée d'après la leçon ; mot-clé « nouvelle-sensei »), les questions mises à la corbeille ou effacées sont retirées (classement gardé et repris si elles sont restaurées), titres et catégories suivent Sensei, une question rangée dans la catégorie d'un autre module change de module.
* Plus aucune question à la corbeille ou en brouillon n'est tirée.
* Listes d'exclusion : la liste « Propositions questions Sensei M101 » (12.12.2026) écarte ses questions des jeux (statut « exclue », mot-clé « revue-m101 »).
* Importer / exporter : bouton « Synchroniser avec Sensei maintenant » et compte rendu de la dernière synchronisation.
= 1.0.0 =
* Première version : banque commune, questions propres, modules, écarts, statistiques, import Sensei, import et export CSV, mises à jour depuis GitHub.
