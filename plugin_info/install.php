<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

require_once __DIR__ . '/../../../core/php/core.inc.php';

function ezvizportail_defaults() {
	$defaults = array('push' => 1, 'poll_push' => 60, 'poll_nopush' => 20, 'live_max' => 300, 'daemon_port' => 55134);
	foreach ($defaults as $key => $value) {
		if (config::byKey($key, 'ezvizportail', '') === '') {
			config::save($key, $value, 'ezvizportail');
		}
	}
}

function ezvizportail_install() {
	ezvizportail_defaults();
}

function ezvizportail_update() {
	ezvizportail_defaults();
	// Recrée les commandes ajoutées par les nouvelles versions.
	foreach (eqLogic::byType('ezvizportail') as $eqLogic) {
		$eqLogic->save();
	}
}

function ezvizportail_remove() {
	ezvizportail::deamon_stop();
	foreach (listener::byClass('ezvizportail') as $listener) {
		$listener->remove();
	}
}
