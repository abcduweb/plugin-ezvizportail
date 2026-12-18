<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/* Callback du démon Ezviz (127.0.0.1) : configuration, jeton, événements. */

require_once __DIR__ . '/../../../../core/php/core.inc.php';

header('Content-Type: application/json; charset=utf-8');

if (!jeedom::apiAccess(init('apikey'), 'ezvizportail')) {
	http_response_code(401);
	echo json_encode(array('status' => 'error', 'message' => 'Clé API invalide'));
	die();
}

$payload = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($payload)) {
	http_response_code(400);
	echo json_encode(array('status' => 'error', 'message' => 'Requête invalide'));
	die();
}

try {
	echo json_encode(ezvizportail::daemonCallback($payload), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
	log::add('ezvizportail', 'error', 'Callback du démon : ' . $e->getMessage());
	echo json_encode(array('status' => 'error', 'message' => $e->getMessage()), JSON_UNESCAPED_UNICODE);
}
