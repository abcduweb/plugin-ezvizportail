<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/*
 * Page « Historique » du portail : dernière photo, clips vidéo des sonneries et
 * journal des ouvertures. Pensée pour le téléphone (widget Web View de Jeedom Connect).
 * Accès : session Jeedom ouverte, ou clé API du plugin (apikey=...).
 */

require_once __DIR__ . '/../../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');

$apikey = (string) init('apikey');
$byKey = !isConnect() && jeedom::apiAccess($apikey, 'ezvizportail');
if (!isConnect() && !$byKey) {
	http_response_code(401);
	echo '401 - Accès non autorisé';
	die();
}
if (session_status() === PHP_SESSION_ACTIVE) {
	session_write_close();
}
$eqLogic = eqLogic::byId((int) init('eq'));
if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'ezvizportail') {
	http_response_code(404);
	echo 'Équipement inconnu';
	die();
}

$withKey = function ($url) use ($byKey, $apikey) {
	return $byKey ? $url . '&apikey=' . rawurlencode($apikey) : $url;
};
$h = function ($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
$history = $eqLogic->history(150);
$icons = array(
	'ouverture' => '🔓', 'fermeture' => '🔒', 'impulsion' => '↔️', 'appel' => '🔔', 'clip' => '🎬',
	'etat' => '🚪', 'alerte' => '⚠️', 'auto' => '📍', 'erreur' => '❌',
);
$photo = $withKey($eqLogic->mediaUrl('snapshot', false, array('img' => 'last', 't' => time())));
$gateOpen = $eqLogic->gateState() === 1;
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo $h($eqLogic->getName()); ?> – Historique</title>
<style>
	:root { --bg: #f4f5f7; --card: #fff; --text: #1d2330; --muted: #6b7280; --line: #e5e7eb; --accent: #2563eb; }
	@media (prefers-color-scheme: dark) {
		:root { --bg: #0f1115; --card: #1a1d24; --text: #e8eaed; --muted: #9aa0a6; --line: #2a2e37; --accent: #60a5fa; }
	}
	* { box-sizing: border-box; }
	body { margin: 0; font: 15px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); }
	header { padding: 16px 16px 4px; display: flex; align-items: center; justify-content: space-between; }
	h1 { font-size: 20px; margin: 0; }
	h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); margin: 22px 16px 8px; }
	.state { font-size: 13px; padding: 4px 10px; border-radius: 999px; background: <?php echo $gateOpen ? '#fde68a' : '#bbf7d0'; ?>; color: #1d2330; }
	.card { background: var(--card); border-radius: 14px; margin: 0 12px 10px; overflow: hidden; border: 1px solid var(--line); }
	.photo img { width: 100%; display: block; }
	.clips { display: grid; gap: 10px; padding: 0 12px; }
	.clip { background: var(--card); border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
	.clip video { width: 100%; display: block; background: #000; }
	.clip div { padding: 8px 12px; font-size: 13px; color: var(--muted); }
	ul { list-style: none; margin: 0; padding: 0; }
	li { display: flex; gap: 10px; padding: 10px 14px; border-top: 1px solid var(--line); }
	li:first-child { border-top: 0; }
	.ico { width: 22px; text-align: center; }
	.what { flex: 1; }
	.when, .src { font-size: 12px; color: var(--muted); }
	.empty { padding: 14px; color: var(--muted); }
	a.refresh { color: var(--accent); text-decoration: none; font-size: 14px; }
</style>
</head>
<body>
<header>
	<h1><?php echo $h($eqLogic->getName()); ?></h1>
	<span class="state"><?php echo $gateOpen ? 'Ouvert' : 'Fermé'; ?></span>
</header>

<h2>Dernière photo</h2>
<div class="card photo"><img src="<?php echo $h($photo); ?>" alt="Dernière photo de l'interphone" loading="lazy"></div>

<h2>Clips des sonneries</h2>
<?php if (count($history['clips']) === 0) { ?>
<div class="card empty">Aucun clip pour l'instant.</div>
<?php } else { ?>
<div class="clips">
<?php foreach ($history['clips'] as $index => $clip) { ?>
	<div class="clip">
		<video controls playsinline preload="<?php echo $index === 0 ? 'metadata' : 'none'; ?>" src="<?php echo $h($withKey($clip['url'])); ?>"></video>
		<div><?php echo $h($clip['date']); ?> · <?php echo $h(round($clip['size'] / 1048576, 1)); ?> Mo</div>
	</div>
<?php } ?>
</div>
<?php } ?>

<h2>Journal</h2>
<div class="card">
<?php if (count($history['journal']) === 0) { ?>
	<div class="empty">Aucun événement enregistré.</div>
<?php } else { ?>
	<ul>
	<?php foreach ($history['journal'] as $entry) { ?>
		<li>
			<span class="ico"><?php echo $icons[$entry['type']] ?? '•'; ?></span>
			<span class="what"><?php echo $h($entry['label']); ?>
				<?php if (!empty($entry['source'])) { ?><br><span class="src"><?php echo $h($entry['source']); ?></span><?php } ?>
			</span>
			<span class="when"><?php echo $h(date('d/m H:i', (int) $entry['t'])); ?></span>
		</li>
	<?php } ?>
	</ul>
<?php } ?>
</div>
<p style="text-align:center;margin:18px 0 28px;"><a class="refresh" href="javascript:location.reload()">Actualiser</a></p>
</body>
</html>
