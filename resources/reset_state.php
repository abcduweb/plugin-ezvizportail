<?php
/* Remet une commande info binaire (état, appel, détection) à 0 après quelques secondes.
 * Lancé en tâche de fond par ezvizportail::scheduleReset().
 * Usage : php reset_state.php <id_equipement> <secondes> <horodatage> [commande]
 */
if (php_sapi_name() !== 'cli') {
	exit(1);
}
require_once __DIR__ . '/../../../core/php/core.inc.php';

$id = (int) ($argv[1] ?? 0);
$seconds = max(1, min(600, (int) ($argv[2] ?? 5)));
$stamp = (string) ($argv[3] ?? '');
$logicalId = (string) ($argv[4] ?? 'etat');
if (!in_array($logicalId, array('etat', 'appel', 'detection'), true)) {
	exit(1);
}

sleep($seconds);

$eqLogic = eqLogic::byId($id);
if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
	exit(0);
}
// Une action plus récente a repris la main (nouvelle ouverture, nouvel appel) : on ne touche à rien.
$last = (string) cache::byKey('ezvizportail::reset::' . $id . '::' . $logicalId)->getValue('');
if ($last !== '' && abs((float) $last - (float) $stamp) < 0.0005) {
	$eqLogic->checkAndUpdateCmd($logicalId, 0);
}
