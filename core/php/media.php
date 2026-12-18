<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/*
 * Photos et vidéo de l'interphone, relayées depuis le démon (127.0.0.1).
 *   type=snapshot  image JPEG (img=last|ring|motion|capture, fresh=1 pour une nouvelle photo)
 *   type=live      flux vidéo MPEG-TS (Jeedom Connect, VLC, go2rtc)
 *   type=mjpeg     flux MJPEG (navigateur, dashboard Jeedom)
 *   type=clip      clip vidéo MP4 enregistré à la sonnerie (file=...), lecture partielle (Range) gérée
 * Accès : session Jeedom ouverte, ou clé API du plugin (apikey=...).
 */

require_once __DIR__ . '/../../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');

if (!isConnect() && !jeedom::apiAccess(init('apikey'), 'ezvizportail')) {
	http_response_code(401);
	echo '401 - Accès non autorisé';
	die();
}
// Libère la session Jeedom : un flux vidéo ne doit pas bloquer les autres pages.
if (session_status() === PHP_SESSION_ACTIVE) {
	session_write_close();
}

$eqLogic = eqLogic::byId((int) init('eq'));
if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
	http_response_code(404);
	echo 'Équipement inconnu';
	die();
}
$type = init('type', 'snapshot');
$img = init('img', 'last');
if (!in_array($img, array('last', 'ring', 'motion', 'capture'), true)) {
	$img = 'last';
}
$port = ezvizportail::daemonPort();
$key = jeedom::getApiKey('ezvizportail');
$daemonUp = ezvizportail::deamon_info()['state'] === 'ok';

function ezvizportail_send_file($path) {
	if (!file_exists($path)) {
		http_response_code(404);
		echo 'Aucune image disponible';
		return;
	}
	header('Content-Type: image/jpeg');
	header('Cache-Control: no-store');
	header('Content-Length: ' . filesize($path));
	readfile($path);
}

if ($type === 'snapshot') {
	if ($daemonUp) {
		$query = http_build_query(array('eq' => $eqLogic->getId(), 'img' => $img, 'fresh' => init('fresh') === '1' ? '1' : '0'));
		$context = stream_context_create(array('http' => array(
			'header' => 'X-Ezviz-Key: ' . $key . "\r\n",
			'timeout' => 30,
			'ignore_errors' => true,
		)));
		$data = @file_get_contents('http://127.0.0.1:' . $port . '/snapshot.jpg?' . $query, false, $context);
		if ($data !== false && substr($data, 0, 3) === "\xff\xd8\xff") {
			header('Content-Type: image/jpeg');
			header('Cache-Control: no-store');
			header('Content-Length: ' . strlen($data));
			echo $data;
			die();
		}
	}
	$file = ezvizportail::dataDir() . '/' . $eqLogic->getId() . '_' . $img . '.jpg';
	if (!file_exists($file)) {
		$file = ezvizportail::dataDir() . '/' . $eqLogic->getId() . '_last.jpg';
	}
	ezvizportail_send_file($file);
	die();
}

if ($type === 'clip') {
	$file = basename((string) init('file'));
	$path = ezvizportail::clipsDir() . '/' . $file;
	if (!ezvizportail::validClipName($file) || strpos($file, $eqLogic->getId() . '_') !== 0 || !is_file($path)) {
		http_response_code(404);
		echo 'Clip introuvable';
		die();
	}
	$size = filesize($path);
	$start = 0;
	$end = $size - 1;
	header('Content-Type: video/mp4');
	header('Accept-Ranges: bytes');
	header('Cache-Control: private, max-age=3600');
	header('Content-Disposition: inline; filename="' . $file . '"');
	if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
		if ($m[1] === '' && $m[2] !== '') {
			$start = max(0, $size - (int) $m[2]);
		} else {
			$start = (int) $m[1];
			if ($m[2] !== '') {
				$end = min($end, (int) $m[2]);
			}
		}
		if ($start > $end || $start >= $size) {
			http_response_code(416);
			header('Content-Range: bytes */' . $size);
			die();
		}
		http_response_code(206);
		header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
	}
	header('Content-Length: ' . ($end - $start + 1));
	$fp = fopen($path, 'rb');
	fseek($fp, $start);
	$left = $end - $start + 1;
	while ($left > 0 && !feof($fp) && !connection_aborted()) {
		$chunk = fread($fp, min(65536, $left));
		if ($chunk === false) {
			break;
		}
		echo $chunk;
		$left -= strlen($chunk);
	}
	fclose($fp);
	die();
}

if ($type !== 'live' && $type !== 'mjpeg') {
	http_response_code(400);
	echo 'Type inconnu';
	die();
}
if (!$daemonUp) {
	http_response_code(503);
	echo 'Démon Ezviz arrêté';
	die();
}

// Relais du flux en continu.
set_time_limit(0);
ignore_user_abort(false);
while (ob_get_level() > 0) {
	ob_end_clean();
}
$path = $type === 'live' ? '/live.ts' : '/live.mjpeg';
$socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 5);
if ($socket === false) {
	http_response_code(503);
	echo 'Démon Ezviz injoignable';
	die();
}
fwrite($socket, 'GET ' . $path . '?eq=' . (int) $eqLogic->getId() . " HTTP/1.1\r\nHost: 127.0.0.1\r\nX-Ezviz-Key: " . $key . "\r\nConnection: close\r\n\r\n");
stream_set_timeout($socket, 40);

// En-têtes du démon
$status = 502;
$contentType = $type === 'live' ? 'video/mpeg' : 'multipart/x-mixed-replace; boundary=ezvizframe';
while (($line = fgets($socket)) !== false) {
	$line = rtrim($line, "\r\n");
	if ($line === '') {
		break;
	}
	if (preg_match('#^HTTP/\d\.\d\s+(\d{3})#', $line, $m)) {
		$status = (int) $m[1];
	} elseif (stripos($line, 'Content-Type:') === 0) {
		$contentType = trim(substr($line, 13));
	}
}
if ($status !== 200) {
	http_response_code($status === 401 ? 500 : $status);
	echo 'Flux indisponible';
	fclose($socket);
	die();
}
header('Content-Type: ' . $contentType);
header('Cache-Control: no-store');
header('X-Accel-Buffering: no');
header('Connection: close');
flush();
while (!feof($socket) && !connection_aborted()) {
	$chunk = fread($socket, 65536);
	if ($chunk === false) {
		break;
	}
	if ($chunk === '') {
		$meta = stream_get_meta_data($socket);
		if (!empty($meta['timed_out'])) {
			break;
		}
		continue;
	}
	echo $chunk;
	flush();
}
fclose($socket);
