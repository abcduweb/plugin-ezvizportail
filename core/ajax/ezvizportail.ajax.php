<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

try {
	require_once __DIR__ . '/../../../../core/php/core.inc.php';
	include_file('core', 'authentification', 'php');

	if (!isConnect('admin')) {
		throw new Exception(__('401 - Accès non autorisé', __FILE__));
	}

	ajax::init();

	switch (init('action')) {
		case 'connectionInfo':
			ajax::success(ezvizportail::connectionInfo());
			break;

		case 'loginStart':
			ajax::success(ezvizportail::loginStart(array(
				'account' => init('account'),
				'password' => init('password'),
				'url' => init('url'),
				'mfa_channel' => init('mfa_channel'),
				'mfa_account' => init('mfa_account'),
				'login_api' => init('login_api'),
			)));
			break;

		case 'loginStatus':
			ajax::success(ezvizportail::loginStatus());
			break;

		case 'loginAnswer':
			ajax::success(ezvizportail::loginAnswer(init('value'), init('cancel') === '1'));
			break;

		case 'logout':
			ajax::success(ezvizportail::logout());
			break;

		case 'probe':
			ajax::success(ezvizportail::probe(init('capture') === '1', init('command', 'probe')));
			break;

		case 'photo':
			$eqLogic = eqLogic::byId((int) init('id'));
			if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
				throw new Exception(__('Équipement introuvable', __FILE__));
			}
			ajax::success($eqLogic->takePhoto());
			break;

		case 'mediaUrls':
			$eqLogic = eqLogic::byId((int) init('id'));
			if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
				throw new Exception(__('Équipement introuvable', __FILE__));
			}
			$rows = array();
			foreach (array('internal' => __('réseau local', __FILE__), 'external' => __('accès externe', __FILE__)) as $mode => $where) {
				$base = rtrim((string) network::getNetworkAccess($mode), '/');
				if ($base === '') {
					continue;
				}
				$rows[] = array('label' => __('Flux vidéo', __FILE__) . ' (' . $where . ')', 'url' => $base . $eqLogic->mediaUrl('live', true));
				$rows[] = array('label' => __('Photo / snapshot', __FILE__) . ' (' . $where . ')', 'url' => $base . $eqLogic->mediaUrl('snapshot', true));
				$rows[] = array('label' => __('Flux MJPEG', __FILE__) . ' (' . $where . ')', 'url' => $base . $eqLogic->mediaUrl('mjpeg', true));
				$rows[] = array('label' => __('Page Historique', __FILE__) . ' (' . $where . ')', 'url' => $base . $eqLogic->historyUrl(true));
			}
			ajax::success($rows);
			break;

		case 'approachStatus':
			$eqLogic = eqLogic::byId((int) init('id'));
			if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
				throw new Exception(__('Équipement introuvable', __FILE__));
			}
			ajax::success($eqLogic->approachStatus());
			break;

		case 'history':
			$eqLogic = eqLogic::byId((int) init('id'));
			if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
				throw new Exception(__('Équipement introuvable', __FILE__));
			}
			ajax::success($eqLogic->history((int) init('limit', 50)));
			break;

		case 'recordClip':
			$eqLogic = eqLogic::byId((int) init('id'));
			if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
				throw new Exception(__('Équipement introuvable', __FILE__));
			}
			$eqLogic->recordClip();
			ajax::success();
			break;

		case 'approachPosition':
			ajax::success(ezvizportail::currentPosition(init('cmd')));
			break;

		case 'daemonHealth':
			$health = ezvizportail::daemonCall(array('action' => 'health'), 10);
			ajax::success($health ?? array('status' => 'stopped'));
			break;

		case 'devices':
			ajax::success(ezvizportail::listDevices());
			break;
	}

	throw new Exception(__('Aucune méthode correspondante à', __FILE__) . ' : ' . init('action'));
} catch (Exception $e) {
	ajax::error(displayException($e), $e->getCode());
}
