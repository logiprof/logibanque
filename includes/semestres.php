<?php
/**
 * LogiQ 1.8.0 · Semestre de chaque module (1 à 6), fourni avec l'extension.
 * Appliqué aux modules qui n'ont pas encore de semestre (LB_DB::semestres_par_defaut).
 * Règle de Carlos (23.12.2026) : S1 et S2 = 1re année (tronc commun) ; S3 et S4 = 2e année ;
 * S5 et S6 = 3e année (tronc commun et orientation stockage). Liste à compléter quand Carlos l'aura donnée.
 * 1.8.1 : la valeur peut aussi être un tableau, pour un module AFP ou commun CFC et AFP :
 *   'M104' => array( 'semestre' => 1, 'formation' => 'cfc,afp', 'annee_afp' => 1, 'semestre_afp' => 2 ),
 * (AFP : 1re année = S1–S2, 2e année = S3–S4 ; pas de distinction tronc commun / stockage.)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	// 'M101' => 1,
);
