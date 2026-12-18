<?php
/* Anti-rebond du capteur d'ouverture : applique l'état du portail s'il n'a plus changé
 * pendant le délai choisi. Lancé en tâche de fond par ezvizportail::handleSensor().
 * Usage : php sensor_apply.php <id_equipement> <secondes> <horodatage>
 */
if (php_sapi_name() !== 'cli') {
	exit(1);
}
require_once __DIR__ . '/../../../core/php/core.inc.php';

$id = (int) ($argv[1] ?? 0);
$seconds = max(0, min(30, (int) ($argv[2] ?? 3)));
$stamp = (string) ($argv[3] ?? '');
if ($id <= 0 || $stamp === '') {
	exit(1);
}
sleep($seconds);
$eqLogic = eqLogic::byId($id);
if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
	exit(0);
}
$eqLogic->applyDeferredSensor($stamp);
