<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

require_once __DIR__ . '/../../../../core/php/core.inc.php';

/**
 * Plugin « Ezviz Portail » : ouvre le portail (ou la porte) relié à un
 * interphone vidéo Ezviz HP7 / CP7 via le cloud Ezviz.
 *
 * Le dialogue avec le cloud est délégué à resources/ezviz_bridge.py
 * (librairie pyezvizapi) ; PHP ne conserve que la configuration, le jeton
 * de session et l'état des commandes.
 */
class ezvizportail extends eqLogic {
	public static $_widgetPossibility = array('custom' => true);

	const BRIDGE_TIMEOUT = 60;
	const LOGIN_TIMEOUT = 330;
	const DAEMON_PORT = 55134;

	/* ------------------------------------------------------------------ */
	/* Chemins                                                             */
	/* ------------------------------------------------------------------ */

	public static function pluginDir() {
		return realpath(__DIR__ . '/../..');
	}

	public static function pythonPath() {
		return self::pluginDir() . '/resources/venv/bin/python';
	}

	public static function bridgePath() {
		return self::pluginDir() . '/resources/ezviz_bridge.py';
	}

	public static function dataDir() {
		$dir = self::tmpDir() . '/media';
		if (!is_dir($dir)) {
			mkdir($dir, 0750, true);
		}
		return $dir;
	}

	/** Dossier persistant du plugin (journal, clips vidéo). */
	public static function storeDir($sub = '') {
		$dir = self::pluginDir() . '/data' . ($sub !== '' ? '/' . $sub : '');
		if (!is_dir($dir)) {
			@mkdir($dir, 0775, true);
		}
		return $dir;
	}

	public static function clipsDir() {
		return self::storeDir('clips');
	}

	public static function daemonPort() {
		$port = (int) config::byKey('daemon_port', __CLASS__, self::DAEMON_PORT);
		return ($port >= 1024 && $port <= 65535) ? $port : self::DAEMON_PORT;
	}

	public static function tmpDir() {
		$dir = jeedom::getTmpFolder(__CLASS__);
		if (!is_dir($dir)) {
			mkdir($dir, 0700, true);
		}
		return $dir;
	}

	/* ------------------------------------------------------------------ */
	/* Dépendances (Python 3.12 + pyezvizapi dans resources/venv)          */
	/* ------------------------------------------------------------------ */

	public static function dependancy_info() {
		$return = array();
		$return['log'] = log::getPathToLog(__CLASS__ . '_update');
		$return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependance';
		if (file_exists($return['progress_file'])) {
			$return['state'] = 'in_progress';
			return $return;
		}
		$return['state'] = 'nok';
		$python = self::pythonPath();
		if (is_executable($python)) {
			$out = array();
			$code = 1;
			exec(escapeshellarg($python) . ' ' . escapeshellarg(self::bridgePath()) . ' selftest < /dev/null 2>&1', $out, $code);
			$data = json_decode(implode("\n", $out), true);
			$ffmpeg = trim((string) shell_exec('command -v ffmpeg 2>/dev/null'));
			if ($code === 0 && is_array($data) && ($data['status'] ?? '') === 'ok' && $ffmpeg !== '') {
				$return['state'] = 'ok';
			}
		}
		return $return;
	}

	public static function dependancy_install() {
		log::remove(__CLASS__ . '_update');
		return array(
			'script' => self::pluginDir() . '/resources/install.sh ' . jeedom::getTmpFolder(__CLASS__) . '/dependance',
			'log' => log::getPathToLog(__CLASS__ . '_update'),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Compte / jeton                                                      */
	/* ------------------------------------------------------------------ */

	public static function featureCode() {
		$code = config::byKey('feature_code', __CLASS__, '');
		if (!preg_match('/^[0-9a-f]{32}$/', (string) $code)) {
			$code = bin2hex(random_bytes(16));
			config::save('feature_code', $code, __CLASS__);
		}
		return $code;
	}

	public static function getToken() {
		// Jeedom décode lui-même les valeurs JSON de sa configuration : on accepte les deux formes.
		$raw = config::byKey('token', __CLASS__, '');
		if (is_array($raw)) {
			$token = $raw;
		} elseif (is_string($raw) && $raw !== '') {
			$token = json_decode($raw, true);
		} else {
			return null;
		}
		return (is_array($token) && !empty($token['session_id'])) ? $token : null;
	}

	public static function accountParams() {
		return array(
			'account' => trim((string) config::byKey('account', __CLASS__, '')),
			'password' => (string) config::byKey('password', __CLASS__, ''),
			'url' => trim((string) config::byKey('url', __CLASS__, 'apiieu.ezvizlife.com')) ?: 'apiieu.ezvizlife.com',
			'feature_code' => self::featureCode(),
			'token' => self::getToken(),
		);
	}

	public static function connectionInfo() {
		$token = self::getToken();
		return array(
			'connected' => $token !== null,
			'account' => (string) config::byKey('account', __CLASS__, ''),
			'api_url' => $token['api_url'] ?? '',
		);
	}

	public static function logout() {
		config::remove('token', __CLASS__);
		self::loginCleanup();
		self::deamon_stop();
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Démon (session Ezviz unique, événements, photos, vidéo)             */
	/* ------------------------------------------------------------------ */

	private static function pidFile() {
		return self::tmpDir() . '/daemon.pid';
	}

	public static function deamon_info() {
		$return = array('log' => __CLASS__ . '_daemon', 'state' => 'nok', 'launchable' => 'ok');
		$pidFile = self::pidFile();
		if (file_exists($pidFile)) {
			$pid = (int) trim((string) file_get_contents($pidFile));
			if ($pid > 0 && @posix_getsid($pid) !== false) {
				$return['state'] = 'ok';
			} else {
				@unlink($pidFile);
			}
		}
		if (self::getToken() === null) {
			$return['launchable'] = 'nok';
			$return['launchable_message'] = __('Compte Ezviz non connecté', __FILE__);
		} elseif (!is_executable(self::pythonPath())) {
			$return['launchable'] = 'nok';
			$return['launchable_message'] = __('Dépendances non installées', __FILE__);
		}
		return $return;
	}

	public static function deamon_start() {
		self::deamon_stop();
		$info = self::deamon_info();
		if ($info['launchable'] !== 'ok') {
			throw new Exception($info['launchable_message'] ?? __('Configuration incomplète', __FILE__));
		}
		$callback = network::getNetworkAccess('internal', 'http:127.0.0.1:port:comp') . '/plugins/ezvizportail/core/php/jeeEzvizportail.php';
		$cmd = escapeshellarg(self::pythonPath()) . ' ' . escapeshellarg(self::pluginDir() . '/resources/ezvizd.py')
			. ' --port ' . self::daemonPort()
			. ' --callback ' . escapeshellarg($callback)
			. ' --apikey ' . escapeshellarg(jeedom::getApiKey(__CLASS__))
			. ' --pid ' . escapeshellarg(self::pidFile())
			. ' --datadir ' . escapeshellarg(self::dataDir())
			. ' --loglevel ' . escapeshellarg(log::convertLogLevel(log::getLogLevel(__CLASS__)));
		log::add(__CLASS__, 'info', 'Lancement du démon Ezviz');
		exec('nohup ' . $cmd . ' >> ' . escapeshellarg(log::getPathToLog(__CLASS__ . '_daemon')) . ' 2>&1 &');
		for ($i = 0; $i < 30; $i++) {
			if (self::deamon_info()['state'] === 'ok') {
				message::removeAll(__CLASS__, 'unableStartDeamon');
				return true;
			}
			sleep(1);
		}
		log::add(__CLASS__, 'error', __('Impossible de lancer le démon Ezviz : consultez le log ezvizportail_daemon', __FILE__), 'unableStartDeamon');
		return false;
	}

	public static function deamon_stop() {
		$pidFile = self::pidFile();
		if (file_exists($pidFile)) {
			$pid = (int) trim((string) file_get_contents($pidFile));
			if ($pid > 0) {
				system::kill($pid);
			}
		}
		system::kill('ezvizd.py');
		@unlink($pidFile);
		sleep(1);
	}

	private static function restartDaemonIfNeeded() {
		$running = self::deamon_info()['state'] === 'ok';
		if ($running || (int) config::byKey('deamonAutoMode', __CLASS__, 1) === 1) {
			try {
				self::deamon_start();
			} catch (Exception $e) {
				log::add(__CLASS__, 'warning', 'Redémarrage du démon impossible : ' . $e->getMessage());
			}
		}
	}

	/** Appel HTTP vers l'API locale du démon ; null si le démon est injoignable. */
	public static function daemonCall(array $body, $timeout = 45) {
		if (self::deamon_info()['state'] !== 'ok') {
			return null;
		}
		$context = stream_context_create(array('http' => array(
			'method' => 'POST',
			'header' => "Content-Type: application/json\r\nX-Ezviz-Key: " . jeedom::getApiKey(__CLASS__) . "\r\n",
			'content' => json_encode($body),
			'timeout' => $timeout,
			'ignore_errors' => true,
		)));
		$raw = @file_get_contents('http://127.0.0.1:' . self::daemonPort() . '/cmd', false, $context);
		if ($raw === false) {
			log::add(__CLASS__, 'warning', 'Démon injoignable, repli sur le pont ponctuel');
			return null;
		}
		$data = json_decode($raw, true);
		return is_array($data) ? $data : null;
	}

	/** Réponse au callback du démon (core/php/jeeEzvizportail.php). */
	public static function daemonCallback(array $payload) {
		switch ($payload['action'] ?? '') {
			case 'config':
				$equipments = array();
				foreach (eqLogic::byType(__CLASS__, true) as $eqLogic) {
					$equipments[] = array(
						'id' => (int) $eqLogic->getId(),
						'serial' => (string) $eqLogic->getConfiguration('serial', ''),
						'clip_seconds' => (int) $eqLogic->getConfiguration('clip_duree', 15),
					);
				}
				return array_merge(array('status' => 'ok'), self::accountParams(), array(
					'login_api' => (string) config::byKey('login_api', __CLASS__, ''),
					'push' => (int) config::byKey('push', __CLASS__, 1) === 1,
					'poll_push' => max(15, (int) config::byKey('poll_push', __CLASS__, 60)),
					'poll_nopush' => max(10, (int) config::byKey('poll_nopush', __CLASS__, 20)),
					'live_max' => max(30, (int) config::byKey('live_max', __CLASS__, 300)),
					'live_idle' => 15,
					'mjpeg_width' => 960,
					'mjpeg_fps' => 5,
					'ffmpeg' => trim((string) shell_exec('command -v ffmpeg 2>/dev/null')) ?: 'ffmpeg',
					'clips_dir' => self::clipsDir(),
					'equipments' => $equipments,
				));
			case 'token':
				if (is_array($payload['token'] ?? null) && !empty($payload['token']['session_id'])) {
					config::save('token', json_encode($payload['token']), __CLASS__);
				}
				return array('status' => 'ok');
			case 'need_login':
				log::add(__CLASS__, 'error', 'Session Ezviz expirée : reconnectez le compte dans la configuration du plugin (' . ($payload['message'] ?? '') . ')');
				config::remove('token', __CLASS__);
				return array('status' => 'ok');
			case 'push_state':
				config::save('push_state', (string) ($payload['state'] ?? ''), __CLASS__);
				config::save('push_message', (string) ($payload['message'] ?? ''), __CLASS__);
				return array('status' => 'ok');
			case 'started':
				log::add(__CLASS__, 'info', 'Démon Ezviz démarré');
				return array('status' => 'ok');
		}
		$eqLogic = eqLogic::byId((int) ($payload['eqLogic_id'] ?? 0));
		if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== __CLASS__) {
			return array('status' => 'error', 'message' => 'équipement inconnu');
		}
		switch ($payload['action'] ?? '') {
			case 'status':
				$eqLogic->checkAndUpdateCmd('en_ligne', !empty($payload['online']) ? 1 : 0);
				break;
			case 'last_event':
				$eqLogic->checkAndUpdateCmd('dernier_evenement', self::eventLabel($payload));
				break;
			case 'event':
				$eqLogic->handleEvent($payload);
				break;
			case 'clip':
				$eqLogic->handleClip((string) ($payload['file'] ?? ''), (int) ($payload['time'] ?? time()), (int) ($payload['duration'] ?? 0));
				break;
			case 'clip_error':
				$eqLogic->journal('clip', 'Clip vidéo non enregistré : ' . substr((string) ($payload['message'] ?? 'erreur inconnue'), 0, 120));
				break;
		}
		return array('status' => 'ok');
	}

	public static function eventLabel(array $event) {
		$method = trim((string) ($event['method'] ?? ''));
		switch ($event['kind'] ?? '') {
			case 'ring':
				$label = __('Appel au portail', __FILE__);
				break;
			case 'motion':
				$label = __('Personne détectée', __FILE__);
				break;
			case 'unlock':
				$label = ($event['relay'] ?? 'gate') === 'door' ? __('Ouverture porte', __FILE__) : __('Ouverture portail', __FILE__);
				break;
			default:
				$label = trim((string) ($event['name'] ?? '')) ?: __('Événement', __FILE__);
		}
		if ($method !== '') {
			$label .= ' (' . $method . ')';
		}
		return $label . ' – ' . date('d/m/Y H:i:s', (int) ($event['time'] ?? time()));
	}

	/** URL (relative à Jeedom) d'une image ou d'un flux de l'équipement. */
	public function mediaUrl($type = 'snapshot', $withKey = false, array $extra = array()) {
		$params = array_merge(array('eq' => $this->getId(), 'type' => $type), $extra);
		if ($withKey) {
			$params = array_merge(array('apikey' => jeedom::getApiKey(__CLASS__)), $params);
		}
		return '/plugins/ezvizportail/core/php/media.php?' . http_build_query($params);
	}

	/** Page « Historique » (journal + clips), utilisable dans un widget Web View. */
	public function historyUrl($withKey = false) {
		$params = array('eq' => $this->getId());
		if ($withKey) {
			$params = array_merge(array('apikey' => jeedom::getApiKey(__CLASS__)), $params);
		}
		return '/plugins/ezvizportail/core/php/history.php?' . http_build_query($params);
	}

	/* ------------------------------------------------------------------ */
	/* Appel du pont Python                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Exécute une commande ponctuelle du pont et renvoie sa réponse décodée.
	 * Le jeton rafraîchi renvoyé par le pont est enregistré au passage.
	 */
	public static function callBridge($command, array $extra = array(), $timeout = self::BRIDGE_TIMEOUT) {
		$python = self::pythonPath();
		if (!is_executable($python)) {
			throw new Exception(__('Dépendances non installées : lancez leur installation depuis la configuration du plugin.', __FILE__));
		}
		$params = array_merge(self::accountParams(), $extra);
		if (empty($params['token'])) {
			throw new Exception(__('Compte Ezviz non connecté : ouvrez la configuration du plugin et cliquez sur « Se connecter ».', __FILE__));
		}

		$lock = fopen(self::tmpDir() . '/bridge.lock', 'c');
		if ($lock === false || !flock($lock, LOCK_EX)) {
			throw new Exception(__('Impossible de verrouiller le pont Ezviz.', __FILE__));
		}
		try {
			$result = self::runProcess(array($python, self::bridgePath(), $command), json_encode($params), $timeout);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}

		if (isset($result['token']) && is_array($result['token']) && !empty($result['token']['session_id'])) {
			if ($result['token'] != self::getToken()) {
				config::save('token', json_encode($result['token']), __CLASS__);
			}
		}
		unset($result['token']);
		if (($result['status'] ?? '') !== 'ok' && !empty($result['need_login'])) {
			config::remove('token', __CLASS__);
		}
		return $result;
	}

	private static function runProcess(array $argv, $stdin, $timeout) {
		$descriptors = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$env = array_merge(getenv(), array('PYTHONIOENCODING' => 'utf-8', 'PYTHONUNBUFFERED' => '1'));
		$process = proc_open($argv, $descriptors, $pipes, self::pluginDir() . '/resources', $env);
		if (!is_resource($process)) {
			throw new Exception(__('Impossible de lancer le pont Python.', __FILE__));
		}
		fwrite($pipes[0], $stdin);
		fclose($pipes[0]);
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		$stdout = '';
		$stderr = '';
		$deadline = time() + $timeout;
		while (true) {
			$status = proc_get_status($process);
			$read = array($pipes[1], $pipes[2]);
			$write = null;
			$except = null;
			if (@stream_select($read, $write, $except, 1) > 0) {
				foreach ($read as $stream) {
					$chunk = fread($stream, 8192);
					if ($chunk !== false && $chunk !== '') {
						if ($stream === $pipes[1]) {
							$stdout .= $chunk;
						} else {
							$stderr .= $chunk;
						}
					}
				}
			}
			if (!$status['running']) {
				$stdout .= stream_get_contents($pipes[1]);
				$stderr .= stream_get_contents($pipes[2]);
				break;
			}
			if (time() > $deadline) {
				proc_terminate($process, 9);
				fclose($pipes[1]);
				fclose($pipes[2]);
				proc_close($process);
				throw new Exception(__('Délai dépassé en attendant le cloud Ezviz.', __FILE__));
			}
		}
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);

		if (trim($stderr) !== '') {
			log::add(__CLASS__, 'debug', 'bridge stderr : ' . trim($stderr));
		}
		$lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), 'strlen'));
		$data = $lines ? json_decode(end($lines), true) : null;
		if (!is_array($data)) {
			throw new Exception(__('Réponse illisible du pont Ezviz', __FILE__) . ' : ' . trim($stderr ?: $stdout));
		}
		return $data;
	}

	private static function bridgeOrThrow($command, array $extra = array()) {
		$result = null;
		if (in_array($command, array('unlock', 'lock', 'devices', 'capture'), true)) {
			$result = self::daemonCall(array_merge(array('action' => $command), $extra));
		}
		if ($result === null) {
			if ($command === 'capture') {
				throw new Exception(__('La photo nécessite le démon : démarrez-le dans la page du plugin.', __FILE__));
			}
			$result = self::callBridge($command, $extra);
		}
		if (($result['status'] ?? '') !== 'ok') {
			$message = $result['message'] ?? __('Erreur inconnue', __FILE__);
			if (!empty($result['need_login'])) {
				$message .= ' ' . __('Reconnectez-vous dans la configuration du plugin.', __FILE__);
			}
			throw new Exception($message);
		}
		return $result;
	}

	/* ------------------------------------------------------------------ */
	/* Connexion interactive (CAPTCHA / code MFA)                          */
	/* ------------------------------------------------------------------ */

	private static function loginDir() {
		return self::tmpDir() . '/login';
	}

	public static function loginCleanup() {
		$dir = self::loginDir();
		if (is_dir($dir)) {
			foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: array() as $file) {
				if (is_file($file)) {
					@unlink($file);
				}
			}
			@rmdir($dir);
		}
	}

	public static function loginStart(array $in) {
		if (!is_executable(self::pythonPath())) {
			throw new Exception(__('Dépendances non installées : installez-les d\'abord (bouton « Relancer » dans le cadre Dépendances).', __FILE__));
		}
		$account = trim((string) ($in['account'] ?? ''));
		$password = (string) ($in['password'] ?? '');
		if ($account === '' || $password === '') {
			throw new Exception(__('Renseignez l\'identifiant et le mot de passe Ezviz.', __FILE__));
		}
		$mfaChannel = (string) ($in['mfa_channel'] ?? '');
		if (!in_array($mfaChannel, array('', 'email', 'sms', 'voice', 'whatsapp', 'zalo'), true)) {
			throw new Exception(__('Canal MFA invalide.', __FILE__));
		}
		$loginApi = (string) ($in['login_api'] ?? '');
		if (!in_array($loginApi, array('', 'v6', 'v5'), true)) {
			throw new Exception(__('Méthode de connexion invalide.', __FILE__));
		}
		$url = trim((string) ($in['url'] ?? '')) ?: 'apiieu.ezvizlife.com';
		if (!preg_match('/^[a-z0-9.-]+$/i', $url)) {
			throw new Exception(__('Serveur API invalide.', __FILE__));
		}
		foreach (array('account' => $account, 'password' => $password, 'url' => $url,
			'mfa_channel' => $mfaChannel, 'mfa_account' => trim((string) ($in['mfa_account'] ?? '')),
			'login_api' => $loginApi) as $key => $value) {
			config::save($key, $value, __CLASS__);
		}

		self::loginCleanup();
		$dir = self::loginDir();
		mkdir($dir, 0700, true);
		$params = array(
			'account' => $account,
			'password' => $password,
			'url' => $url,
			'feature_code' => self::featureCode(),
			'mfa_channel' => $mfaChannel,
			'mfa_account' => trim((string) ($in['mfa_account'] ?? '')),
			'login_api' => $loginApi === 'v5' ? 'v5' : 'v6',
			'push' => (int) config::byKey('push', __CLASS__, 1) === 1,
		);
		$paramsFile = $dir . '/params.json';
		file_put_contents($paramsFile, json_encode($params));
		chmod($paramsFile, 0600);
		file_put_contents($dir . '/started', (string) time());

		$command = sprintf(
			'nohup %s %s login --state-dir %s > %s 2>&1 &',
			escapeshellarg(self::pythonPath()),
			escapeshellarg(self::bridgePath()),
			escapeshellarg($dir),
			escapeshellarg($dir . '/bridge.log')
		);
		exec($command);
		log::add(__CLASS__, 'info', 'Connexion Ezviz démarrée pour ' . $account . ' (mot de passe : '
			. mb_strlen($password, 'UTF-8') . ' caractères, méthode ' . ($loginApi === 'v5' ? 'v5' : 'v6') . ')');
		return array('status' => 'running');
	}

	public static function loginStatus() {
		$dir = self::loginDir();
		$stateFile = $dir . '/state.json';
		if (!is_file($stateFile)) {
			$started = is_file($dir . '/started') ? (int) file_get_contents($dir . '/started') : 0;
			if ($started === 0) {
				return array('status' => 'idle');
			}
			if (time() - $started > 30) {
				$tail = is_file($dir . '/bridge.log') ? trim((string) file_get_contents($dir . '/bridge.log')) : '';
				self::loginCleanup();
				return array('status' => 'error', 'message' => __('Le processus de connexion ne répond pas', __FILE__) . ($tail !== '' ? ' : ' . $tail : '.'));
			}
			return array('status' => 'running', 'message' => __('Démarrage…', __FILE__));
		}
		$state = json_decode((string) file_get_contents($stateFile), true);
		if (!is_array($state)) {
			return array('status' => 'running');
		}
		if ($state['status'] === 'done') {
			if (empty($state['token']['session_id'])) {
				self::loginCleanup();
				return array('status' => 'error', 'message' => __('Connexion terminée sans session valide.', __FILE__));
			}
			config::save('token', json_encode($state['token']), __CLASS__);
			self::loginCleanup();
			log::add(__CLASS__, 'info', 'Connexion Ezviz réussie' . self::traceText($state));
			self::restartDaemonIfNeeded();
			return array('status' => 'done', 'message' => $state['message'] ?? '');
		}
		if ($state['status'] === 'error') {
			self::loginCleanup();
			log::add(__CLASS__, 'error', 'Connexion Ezviz échouée : ' . ($state['message'] ?? '') . self::traceText($state));
			return array('status' => 'error', 'message' => $state['message'] ?? '');
		}
		if ($state['status'] === 'running' && time() - (int) ($state['ts'] ?? time()) > self::LOGIN_TIMEOUT) {
			self::loginCleanup();
			return array('status' => 'error', 'message' => __('Délai de connexion dépassé.', __FILE__));
		}
		return array_intersect_key($state, array_flip(array('status', 'message', 'image', 'content_type')));
	}

	private static function traceText(array $state) {
		if (empty($state['trace']) || !is_array($state['trace'])) {
			return '';
		}
		return ' — diagnostic : ' . implode(' | ', array_map('strval', $state['trace']));
	}

	public static function loginAnswer($value, $cancel = false) {
		$dir = self::loginDir();
		if (!is_dir($dir)) {
			throw new Exception(__('Aucune connexion en cours.', __FILE__));
		}
		$tmp = $dir . '/.answer.tmp';
		file_put_contents($tmp, json_encode($cancel ? array('cancel' => true) : array('value' => trim((string) $value))));
		chmod($tmp, 0600);
		rename($tmp, $dir . '/answer.json');
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Appareils du compte                                                 */
	/* ------------------------------------------------------------------ */

	public static function probe($capture = false, $command = 'probe') {
		$command = in_array($command, array('streamtest', 'livediag'), true) ? $command : 'probe';
		$extra = array('capture' => (bool) $capture, 'ffmpeg' => trim((string) shell_exec('command -v ffmpeg 2>/dev/null')) ?: 'ffmpeg', 'eq_media_dir' => self::dataDir());
		$result = self::callBridge($command, $extra, 150);
		if (($result['status'] ?? '') !== 'ok') {
			throw new Exception($result['message'] ?? __('Erreur inconnue', __FILE__));
		}
		unset($result['status']);
		return $result;
	}

	public static function listDevices() {
		$result = self::bridgeOrThrow('devices');
		return $result['devices'] ?? array();
	}

	/* ------------------------------------------------------------------ */
	/* Équipement                                                          */
	/* ------------------------------------------------------------------ */

	public function preSave() {
		if ($this->getConfiguration('relais_portail', '') === '') {
			$this->setConfiguration('relais_portail', 'gate');
		}
		if (!in_array($this->getConfiguration('fermer_mode', ''), array('virtuel', 'verrouillage', 'impulsion'), true)) {
			$this->setConfiguration('fermer_mode', 'virtuel');
		}
		$duration = (int) $this->getConfiguration('duree_etat', 5);
		$this->setConfiguration('duree_etat', max(1, min(120, $duration ?: 5)));
		$call = (int) $this->getConfiguration('duree_appel', 60);
		$this->setConfiguration('duree_appel', max(5, min(600, $call ?: 60)));
		$this->setConfiguration('serial', strtoupper(trim((string) $this->getConfiguration('serial', ''))));
		$radius = (int) $this->getConfiguration('auto_rayon', 50);
		$radius = max(15, min(500, $radius ?: 50));
		$this->setConfiguration('auto_rayon', $radius);
		$arm = (int) $this->getConfiguration('auto_armement', 150);
		$this->setConfiguration('auto_armement', max($radius + 50, min(5000, $arm ?: 150)));
		$window = (int) $this->getConfiguration('auto_fenetre', 10);
		$this->setConfiguration('auto_fenetre', max(1, min(120, $window ?: 10)));
		foreach (array('auto_lat', 'auto_lng') as $key) {
			$value = str_replace(',', '.', trim((string) $this->getConfiguration($key, '')));
			$this->setConfiguration($key, is_numeric($value) ? $value : '');
		}
		$bounds = array(
			'capteur_delai' => array(0, 30, 3), 'alerte_ouvert' => array(0, 1440, 0), 'alerte_repeter' => array(0, 1440, 0),
			'auto_refermer' => array(0, 120, 0), 'clip_duree' => array(0, 60, 15), 'clip_garder' => array(1, 500, 20),
		);
		foreach ($bounds as $key => $b) {
			$raw = $this->getConfiguration($key, '');
			$value = ($raw === '' || $raw === null) ? $b[2] : (int) $raw;
			$this->setConfiguration($key, max($b[0], min($b[1], $value)));
		}
		if (!in_array($this->getConfiguration('clip_notif', ''), array('jamais', 'absence', 'toujours'), true)) {
			$this->setConfiguration('clip_notif', 'absence');
		}
		$plage = trim((string) $this->getConfiguration('auto_plage', ''));
		if ($plage !== '' && self::parseTimeRange($plage) === null) {
			throw new Exception(__('Plage horaire invalide (format attendu 06:30-22:00)', __FILE__) . ' : ' . $plage);
		}
		$this->_daemonKey = $this->getConfiguration('serial', '') . '|' . $this->getIsEnable() . '|' . $this->getConfiguration('clip_duree', 15);
	}

	private $_daemonKey = null;

	public function preRemove() {
		foreach (array('onPosition', 'onSensor') as $function) {
			$listener = listener::byClassAndFunction(__CLASS__, $function, array('eqLogic_id' => intval($this->getId())));
			if (is_object($listener)) {
				$listener->remove();
			}
		}
	}

	public function postSave() {
		$this->ensureCmd('ouvrir', 'Ouvrir', 'action', 'other', array('generic_type' => 'GB_OPEN', 'order' => 1));
		$this->ensureCmd('fermer', 'Fermer', 'action', 'other', array('generic_type' => 'GB_CLOSE', 'order' => 2));
		$this->ensureCmd('ouvrir_2', 'Ouvrir 2e relais', 'action', 'other', array('order' => 3));
		$this->ensureCmd('etat', 'État', 'info', 'binary', array('generic_type' => 'GARAGE_STATE', 'order' => 4, 'template' => 'core::door'));
		$this->ensureCmd('derniere_action', 'Dernière action', 'info', 'string', array('order' => 5));
		$this->ensureCmd('statut', 'Statut', 'info', 'string', array('order' => 6));
		$this->ensureCmd('appel', 'Appel en cours', 'info', 'binary', array('order' => 7));
		$this->ensureCmd('dernier_appel', 'Dernier appel', 'info', 'string', array('order' => 8));
		$this->ensureCmd('detection', 'Personne détectée', 'info', 'binary', array('order' => 9));
		$this->ensureCmd('dernier_evenement', 'Dernier événement', 'info', 'string', array('order' => 10));
		$this->ensureCmd('photo', 'Photo', 'info', 'string', array('order' => 11, 'visible' => 0));
		$this->ensureCmd('en_ligne', 'En ligne', 'info', 'binary', array('order' => 12));
		$this->ensureCmd('photo_capture', 'Prendre une photo', 'action', 'other', array('order' => 13));
		$created = $this->ensureCmd('auto_actif', 'Approche auto', 'info', 'binary', array('order' => 14));
		$this->ensureCmd('auto_on', 'Approche auto ON', 'action', 'other', array('order' => 15, 'value' => 'auto_actif'));
		$this->ensureCmd('auto_off', 'Approche auto OFF', 'action', 'other', array('order' => 16, 'value' => 'auto_actif'));
		$this->ensureCmd('auto_distance', 'Distance au portail', 'info', 'numeric', array('order' => 17, 'unite' => 'm', 'visible' => 0));
		$this->ensureCmd('impulsion', 'Impulsion', 'action', 'other', array('order' => 18));
		$this->ensureCmd('journal', 'Journal', 'info', 'string', array('order' => 19));
		$this->ensureCmd('dernier_clip', 'Dernier clip', 'info', 'string', array('order' => 20, 'visible' => 0));
		$this->ensureCmd('ouvert_depuis', 'Ouvert depuis', 'info', 'numeric', array('order' => 21, 'unite' => 'min', 'visible' => 0));
		$this->ensureCmd('clip_enregistrer', 'Enregistrer un clip', 'action', 'other', array('order' => 22));
		if ($created) {
			$this->checkAndUpdateCmd('auto_actif', 1);
		}
		$this->syncApproachListener();
		$this->syncSensorListener();
		$sensor = $this->sensorCmd();
		if (is_object($sensor)) {
			// L'état suit le capteur dès son ajout.
			$this->applySensorState(self::sensorOpen($sensor->execCmd(), (int) $this->getConfiguration('capteur_valeur_ouvert', 0)), false);
		}

		// Le démon garde la liste des équipements : on le relance si elle change.
		$previous = cache::byKey('ezvizportail::daemonkey::' . $this->getId())->getValue('');
		if ($this->_daemonKey !== null && $previous !== $this->_daemonKey) {
			cache::set('ezvizportail::daemonkey::' . $this->getId(), $this->_daemonKey);
			if ($previous !== '' && self::deamon_info()['state'] === 'ok') {
				self::deamon_start();
			}
		}
	}

	private function ensureCmd($logicalId, $name, $type, $subType, array $options = array()) {
		$cmd = $this->getCmd(null, $logicalId);
		$created = !is_object($cmd);
		if ($created) {
			$cmd = new ezvizportailCmd();
			$cmd->setLogicalId($logicalId);
			$cmd->setEqLogic_id($this->getId());
			$cmd->setName(__($name, __FILE__));
			$cmd->setIsVisible(isset($options['visible']) ? (int) $options['visible'] : 1);
			if (isset($options['order'])) {
				$cmd->setOrder($options['order']);
			}
			if (!empty($options['template'])) {
				$cmd->setTemplate('dashboard', $options['template']);
				$cmd->setTemplate('mobile', $options['template']);
			}
			if (!empty($options['generic_type'])) {
				$cmd->setGeneric_type($options['generic_type']);
			}
			if (!empty($options['unite'])) {
				$cmd->setUnite($options['unite']);
			}
		}
		$cmd->setType($type);
		$cmd->setSubType($subType);
		$cmd->save();
		if (!empty($options['value'])) {
			$info = $this->getCmd(null, $options['value']);
			if (is_object($info) && (string) $cmd->getValue() !== (string) $info->getId()) {
				$cmd->setValue($info->getId());
				$cmd->save();
			}
		}
		return $created;
	}

	/* ------------------------------------------------------------------ */
	/* Actions                                                             */
	/* ------------------------------------------------------------------ */

	/** Remet une commande info binaire à 0 après quelques secondes (tâche de fond). */
	public function scheduleReset($logicalId, $seconds) {
		$stamp = microtime(true);
		cache::set('ezvizportail::reset::' . $this->getId() . '::' . $logicalId, $stamp);
		exec(sprintf(
			'nohup php %s %d %d %s %s > /dev/null 2>&1 &',
			escapeshellarg(self::pluginDir() . '/resources/reset_state.php'),
			$this->getId(),
			max(1, (int) $seconds),
			escapeshellarg((string) $stamp),
			escapeshellarg($logicalId)
		));
	}

	private function markOwnCommand() {
		cache::set('ezvizportail::owncmd::' . $this->getId(), time());
	}

	public function openRelay($relay, $source = 'Jeedom') {
		$gate = $relay === $this->getConfiguration('relais_portail', 'gate');
		$sensor = $this->hasSensor();
		if ($gate && $sensor && $this->isStepByStep() && $this->gateState() === 1) {
			// Moteur pas à pas : une impulsion sur un portail déjà ouvert le refermerait.
			$this->checkAndUpdateCmd('statut', 'Portail déjà ouvert');
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : « Ouvrir » ignoré, le capteur indique un portail déjà ouvert');
			return false;
		}
		$this->pulse($relay, $source);
		$label = $relay === 'door' ? 'porte' : 'portail';
		$now = date('d/m/Y H:i:s');
		$this->checkAndUpdateCmd('derniere_action', 'Ouverture ' . $label . ' le ' . $now);
		$this->checkAndUpdateCmd('statut', 'OK');
		log::add(__CLASS__, 'info', $this->getHumanName() . ' : ouverture ' . $label . ' envoyée (' . $source . ')');
		$this->journal('ouverture', 'Ouverture ' . ($relay === 'door' ? 'de la porte' : 'du portail'), array('source' => $source));

		if ($gate && !$sensor) {
			$this->checkAndUpdateCmd('etat', 1);
			if ($this->isStepByStep()) {
				// Moteur pas à pas : l'état reste « ouvert » jusqu'à la commande « Fermer ».
				cache::set('ezvizportail::reset::' . $this->getId() . '::etat', 0);
				return true;
			}
			$this->scheduleReset('etat', (int) $this->getConfiguration('duree_etat', 5));
		}
		return true;
	}

	/** Impulsion brute sur un relais (sans contrôle d'état). */
	private function pulse($relay, $source) {
		$this->markOwnCommand();
		try {
			self::bridgeOrThrow('unlock', array('serial' => trim((string) $this->getConfiguration('serial', '')), 'relay' => $relay, 'eqLogic_id' => (int) $this->getId()));
		} catch (Exception $e) {
			$this->checkAndUpdateCmd('statut', $e->getMessage());
			log::add(__CLASS__, 'error', $this->getHumanName() . ' : commande impossible (' . $source . ') : ' . $e->getMessage());
			$this->journal('erreur', 'Commande du portail impossible : ' . substr($e->getMessage(), 0, 120), array('source' => $source));
			throw $e;
		}
	}

	/** Commande « Impulsion » : toujours envoyée, quel que soit l'état connu. */
	public function rawPulse($source = 'Jeedom') {
		$relay = $this->getConfiguration('relais_portail', 'gate');
		$this->pulse($relay, $source);
		$this->checkAndUpdateCmd('statut', 'OK');
		$this->journal('impulsion', 'Impulsion sur le portail', array('source' => $source));
		if (!$this->hasSensor() && $this->isStepByStep()) {
			$this->checkAndUpdateCmd('etat', $this->gateState() === 1 ? 0 : 1);
		}
	}

	public function isStepByStep() {
		return $this->getConfiguration('fermer_mode', 'virtuel') === 'impulsion';
	}

	/** 1 = ouvert, 0 = fermé (capteur si présent, sinon position estimée). */
	public function gateState() {
		$etat = $this->getCmd(null, 'etat');
		return is_object($etat) ? ((int) $etat->execCmd() === 1 ? 1 : 0) : 0;
	}

	public function closeGate($source = 'Jeedom') {
		$sensor = $this->hasSensor();
		if ($this->isStepByStep()) {
			if ($sensor && $this->gateState() === 0) {
				$this->checkAndUpdateCmd('statut', 'Portail déjà fermé');
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : « Fermer » ignoré, le capteur indique un portail déjà fermé');
				return false;
			}
			// Moteur pas à pas : une nouvelle impulsion sur le même relais referme le portail.
			$this->pulse($this->getConfiguration('relais_portail', 'gate'), $source);
			cache::set('ezvizportail::reset::' . $this->getId() . '::etat', 0);
			$this->checkAndUpdateCmd('statut', 'OK');
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : impulsion de fermeture envoyée (' . $source . ')');
		} elseif ($this->getConfiguration('fermer_mode', 'virtuel') === 'verrouillage') {
			$relay = $this->getConfiguration('relais_portail', 'gate');
			try {
				self::bridgeOrThrow('lock', array('serial' => trim((string) $this->getConfiguration('serial', '')), 'relay' => $relay, 'eqLogic_id' => (int) $this->getId()));
			} catch (Exception $e) {
				$this->checkAndUpdateCmd('statut', $e->getMessage());
				log::add(__CLASS__, 'error', $this->getHumanName() . ' : verrouillage impossible : ' . $e->getMessage());
				throw $e;
			}
			$this->checkAndUpdateCmd('statut', 'OK');
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : commande de verrouillage envoyée (' . $source . ')');
		} else {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : « Fermer » en mode virtuel (aucune commande envoyée à l\'interphone)');
		}
		if (!$sensor) {
			$this->checkAndUpdateCmd('etat', 0);
		}
		$this->checkAndUpdateCmd('derniere_action', 'Fermeture portail le ' . date('d/m/Y H:i:s'));
		$this->journal('fermeture', 'Fermeture du portail', array('source' => $source));
		return true;
	}

	public function takePhoto() {
		$result = self::bridgeOrThrow('capture', array('eqLogic_id' => (int) $this->getId(), 'min_interval' => 3));
		$this->checkAndUpdateCmd('photo', $this->mediaUrl('snapshot', false, array('img' => 'capture', 't' => time())));
		$this->checkAndUpdateCmd('statut', 'OK');
		return $result;
	}

	/** Événement remonté par le démon (appel, passage, ouverture…). */
	public function handleEvent(array $event) {
		$kind = (string) ($event['kind'] ?? 'other');
		$duplicate = !empty($event['duplicate']);
		$when = (int) ($event['time'] ?? time());
		$label = self::eventLabel($event);

		if (!empty($event['image'])) {
			$this->checkAndUpdateCmd('photo', $this->mediaUrl('snapshot', false, array('img' => 'last', 't' => $when)));
		}
		if ($duplicate) {
			return;
		}
		$this->checkAndUpdateCmd('dernier_evenement', $label);
		log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . $label);

		switch ($kind) {
			case 'ring':
				$this->checkAndUpdateCmd('appel', 1);
				$this->checkAndUpdateCmd('dernier_appel', date('d/m/Y H:i:s', $when));
				$this->scheduleReset('appel', (int) $this->getConfiguration('duree_appel', 60));
				$absent = $this->nobodyHome();
				cache::set('ezvizportail::lastring::' . $this->getId(), json_encode(array('t' => $when, 'absent' => $absent)));
				$this->journal('appel', $absent ? 'On a sonné (personne à la maison)' : 'On a sonné', array('photo' => !empty($event['image'])));
				$absenceCmds = $absent ? $this->resolveCmds('absence_notif_cmd', 'action') : array();
				if ($absent && count($absenceCmds) === 0) {
					$this->sendNotification('ring_absent', $label, $when);
				} else {
					$this->sendNotification('ring', $label, $when);
					if ($absent) {
						$this->sendNotification('ring_absent', $label, $when, $absenceCmds);
					}
				}
				break;
			case 'motion':
				$this->checkAndUpdateCmd('detection', 1);
				$this->scheduleReset('detection', (int) $this->getConfiguration('duree_appel', 60));
				if ((int) $this->getConfiguration('notif_motion', 0) === 1) {
					$this->sendNotification('motion', $label, $when);
				}
				break;
			case 'unlock':
				$this->checkAndUpdateCmd('derniere_action', $label);
				$own = (int) cache::byKey('ezvizportail::owncmd::' . $this->getId())->getValue(0);
				$isOurs = $own > 0 && abs($when - $own) <= 40;
				$gateRelay = $this->getConfiguration('relais_portail', 'gate');
				if (!$isOurs) {
					$this->journal('ouverture', (($event['relay'] ?? 'gate') === 'door' ? 'Ouverture de la porte' : 'Ouverture du portail'), array('source' => self::methodSource((string) ($event['method'] ?? ''))));
				}
				if (!$isOurs && ($event['relay'] ?? 'gate') === $gateRelay && !$this->hasSensor()) {
					// Ouverture faite hors de Jeedom (badge, moniteur, appli Ezviz).
					if ($this->isStepByStep()) {
						$current = (int) $this->getCmd(null, 'etat')->execCmd();
						$this->checkAndUpdateCmd('etat', $current ? 0 : 1);
					} else {
						$this->checkAndUpdateCmd('etat', 1);
						$this->scheduleReset('etat', (int) $this->getConfiguration('duree_etat', 5));
					}
				}
				break;
		}
	}

	/**
	 * Résout une liste de commandes saisie dans la configuration.
	 * Plusieurs commandes peuvent être séparées par « && » ou « ; ».
	 */
	public function resolveCmds($key, $type) {
		$raw = trim((string) $this->getConfiguration($key, ''));
		if ($raw === '') {
			return array();
		}
		$cmds = array();
		foreach (preg_split('/\s*(?:&&|;|,)\s*/', $raw) as $ref) {
			$ref = trim($ref);
			if ($ref === '') {
				continue;
			}
			$cmd = null;
			try {
				if (preg_match('/^#?(\d+)#?$/', $ref, $m)) {
					$cmd = cmd::byId($m[1]);
				} else {
					$cmd = cmd::byString($ref);
				}
			} catch (Exception $e) {
				$cmd = null;
			}
			if (!is_object($cmd) || $cmd->getType() !== $type) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : commande introuvable ou de mauvais type (' . $ref . ')');
				continue;
			}
			$cmds[$cmd->getId()] = $cmd;
		}
		return array_values($cmds);
	}

	private function notificationCommands() {
		return $this->resolveCmds('notif_cmd', 'action');
	}

	private function sendNotification($kind, $label, $when, array $cmds = null) {
		if ($cmds === null) {
			$cmds = $this->notificationCommands();
		}
		if (count($cmds) === 0) {
			return;
		}
		$defaults = array(
			'ring' => array('Portail', 'On sonne au portail (#heure#)'),
			'motion' => array('Portail', 'Quelqu\'un est devant le portail (#heure#)'),
			'ring_absent' => array('Portail', 'On sonne au portail et personne n\'est à la maison (#heure#)'),
		);
		$title = trim((string) $this->getConfiguration('notif_title', '')) ?: $defaults[$kind][0];
		if ($kind === 'ring') {
			$message = trim((string) $this->getConfiguration('notif_message', '')) ?: $defaults['ring'][1];
		} elseif ($kind === 'ring_absent') {
			$message = trim((string) $this->getConfiguration('absence_message', '')) ?: $defaults['ring_absent'][1];
		} else {
			$message = $defaults['motion'][1];
		}
		$tags = array('#heure#' => date('H:i:s', $when), '#date#' => date('d/m/Y', $when), '#evenement#' => $label, '#equipement#' => $this->getName());
		$options = array(
			'title' => str_replace(array_keys($tags), array_values($tags), $title),
			'message' => str_replace(array_keys($tags), array_values($tags), $message),
		);
		$image = self::dataDir() . '/' . $this->getId() . '_' . ($kind === 'motion' ? 'motion' : 'ring') . '.jpg';
		if (!file_exists($image)) {
			$image = self::dataDir() . '/' . $this->getId() . '_last.jpg';
		}
		if (file_exists($image) && (int) $this->getConfiguration('notif_photo', 1) === 1) {
			$options['files'] = array($image);
		}
		foreach ($cmds as $cmd) {
			try {
				$cmd->execCmd($options);
			} catch (Exception $e) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : notification non envoyée via ' . $cmd->getHumanName() . ' : ' . $e->getMessage());
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Ouverture automatique à l'approche                                  */
	/* ------------------------------------------------------------------ */

	/** Crée, met à jour ou supprime l'écouteur des commandes de position. */
	public function syncApproachListener() {
		$cmds = array();
		if ($this->getIsEnable() && (int) $this->getConfiguration('auto_enable', 0) === 1) {
			$cmds = $this->resolveCmds('auto_cmds', 'info');
		}
		$this->syncListener('onPosition', $cmds);
	}

	public function syncSensorListener() {
		$sensor = $this->getIsEnable() ? $this->sensorCmd() : null;
		$this->syncListener('onSensor', is_object($sensor) ? array($sensor) : array());
	}

	private function syncListener($function, array $cmds) {
		$listener = listener::byClassAndFunction(__CLASS__, $function, array('eqLogic_id' => intval($this->getId())));
		if (count($cmds) === 0) {
			if (is_object($listener)) {
				$listener->remove();
			}
			return;
		}
		if (!is_object($listener)) {
			$listener = new listener();
		}
		$listener->setClass(__CLASS__);
		$listener->setFunction($function);
		$listener->setOption(array('eqLogic_id' => intval($this->getId())));
		$listener->emptyEvent();
		foreach ($cmds as $cmd) {
			$listener->addEvent($cmd->getId());
		}
		$listener->save();
	}

	/** Appelé par Jeedom à chaque nouvelle position. */
	public static function onPosition($_option) {
		$eqLogic = self::byId((int) ($_option['eqLogic_id'] ?? 0));
		if (!is_object($eqLogic) || !$eqLogic->getIsEnable()) {
			return;
		}
		$eqLogic->handlePosition((int) trim((string) ($_option['event_id'] ?? '0'), '#'), (string) ($_option['value'] ?? ''));
	}

	/**
	 * Lit une position « lat,lng[,altitude,activité,…] » (Jeedom Connect, Life360,
	 * Traccar…). Renvoie null si la valeur n'est pas une position.
	 */
	public static function parsePosition($value) {
		$parts = array_map('trim', explode(',', str_replace(';', ',', (string) $value)));
		if (count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
			return null;
		}
		$lat = (float) $parts[0];
		$lng = (float) $parts[1];
		if (abs($lat) > 90 || abs($lng) > 180 || ($lat == 0 && $lng == 0)) {
			return null;
		}
		$activity = '';
		foreach (array_slice($parts, 2) as $part) {
			if ($part !== '' && !is_numeric($part)) {
				$activity = strtolower($part);
				break;
			}
		}
		return array('lat' => $lat, 'lng' => $lng, 'activity' => $activity);
	}

	/** Distance en mètres (formule de haversine). */
	public static function distance($lat1, $lng1, $lat2, $lng2) {
		$r = 6371008.8;
		$dLat = deg2rad($lat2 - $lat1);
		$dLng = deg2rad($lng2 - $lng1);
		$a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
		return 2 * $r * asin(min(1, sqrt($a)));
	}

	private function approachKey($cmdId) {
		return 'ezvizportail::approach::' . $this->getId() . '::' . $cmdId;
	}

	/** Position actuelle d'une commande (bouton « Position actuelle »). */
	public static function currentPosition($ref) {
		$ref = trim(preg_split('/\s*(?:&&|;|,)\s*/', trim((string) $ref))[0] ?? '');
		$cmd = preg_match('/^#?(\d+)#?$/', $ref, $m) ? cmd::byId($m[1]) : cmd::byString($ref);
		if (!is_object($cmd) || $cmd->getType() !== 'info') {
			throw new Exception(__('Commande de position introuvable', __FILE__) . ' : ' . $ref);
		}
		$pos = self::parsePosition($cmd->execCmd());
		if ($pos === null) {
			throw new Exception(__('Cette commande ne contient pas de position (latitude,longitude)', __FILE__));
		}
		return array('lat' => round($pos['lat'], 6), 'lng' => round($pos['lng'], 6), 'date' => $cmd->getValueDate());
	}

	/** État de suivi de chaque commande de position (pour la page de l'équipement). */
	public function approachStatus() {
		$rows = array();
		foreach ($this->resolveCmds('auto_cmds', 'info') as $cmd) {
			$state = json_decode((string) cache::byKey($this->approachKey($cmd->getId()))->getValue(''), true);
			$rows[] = array(
				'cmd' => $cmd->getHumanName(),
				'value' => (string) $cmd->execCmd(),
				'distance' => is_array($state) ? (int) round($state['d']) : null,
				'armed' => is_array($state) ? (bool) $state['armed'] : null,
				'inside' => is_array($state) ? (bool) $state['inside'] : null,
				'time' => is_array($state) ? date('d/m/Y H:i:s', (int) $state['t']) : '',
			);
		}
		return $rows;
	}

	public function handlePosition($cmdId, $value) {
		if ((int) $this->getConfiguration('auto_enable', 0) !== 1 || $cmdId <= 0) {
			return;
		}
		$pos = self::parsePosition($value);
		$lat = $this->getConfiguration('auto_lat', '');
		$lng = $this->getConfiguration('auto_lng', '');
		if ($pos === null) {
			log::add(__CLASS__, 'debug', $this->getHumanName() . ' : approche : position illisible (' . $value . ')');
			return;
		}
		if ($lat === '' || $lng === '') {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' : approche : coordonnées du portail non renseignées');
			return;
		}
		$openRadius = (int) $this->getConfiguration('auto_rayon', 50);
		$closeRadius = $openRadius + 15;
		$armRadius = max($openRadius + 50, (int) $this->getConfiguration('auto_armement', 150));
		$d = self::distance((float) $lat, (float) $lng, $pos['lat'], $pos['lng']);
		$this->checkAndUpdateCmd('auto_distance', (int) round($d));

		$key = $this->approachKey($cmdId);
		$state = json_decode((string) cache::byKey($key)->getValue(''), true);
		$who = $this->personName($cmdId);
		if (!is_array($state)) {
			// Première position connue : on observe sans agir.
			$state = array('d' => $d, 'armed' => $d > $armRadius, 'inside' => $d <= $openRadius, 'out' => 0, 't' => time());
			cache::set($key, json_encode($state));
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' à ' . round($d) . ' m (premier relevé)');
			return;
		}
		log::add(__CLASS__, 'debug', $this->getHumanName() . ' : approche : ' . $who . ' à ' . round($d) . ' m (activité ' . ($pos['activity'] ?: '?') . ')');

		$event = null;
		if ($d > $armRadius && !$state['armed']) {
			$state['armed'] = true;
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' s\'est éloigné (' . round($d) . ' m), ouverture au retour armée');
		}
		if ($d <= $openRadius) {
			$state['out'] = 0;
			if ($state['armed']) {
				$state['armed'] = false;
				$event = 'arrival';
			}
			$state['inside'] = true;
		} elseif ($d > $closeRadius && $state['inside']) {
			$state['out'] = (int) $state['out'] + 1;
			// Deux relevés de suite hors zone (ou un relevé franchement loin) : départ confirmé.
			if ($state['out'] >= 2 || $d > 2 * $closeRadius) {
				$state['inside'] = false;
				$state['out'] = 0;
				$event = 'departure';
			}
		} elseif ($d <= $closeRadius) {
			$state['out'] = 0;
		}
		$state['d'] = $d;
		$state['t'] = time();
		cache::set($key, json_encode($state));

		if ($event === null) {
			return;
		}
		if ((int) $this->getConfiguration('auto_vehicule', 0) === 1 && $pos['activity'] !== ''
			&& !in_array($pos['activity'], array('in_vehicle', 'on_bicycle', 'automotive', 'cycling', 'driving', 'unknown'), true)) {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' ' . ($event === 'arrival' ? 'arrive' : 'part') . ' à pied (' . $pos['activity'] . '), rien n\'est fait');
			return;
		}
		$auto = $this->getCmd(null, 'auto_actif');
		if (is_object($auto) && (int) $auto->execCmd() !== 1) {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' ' . ($event === 'arrival' ? 'arrive' : 'part') . ', automatisme en pause');
			return;
		}
		if ($event === 'arrival') {
			$blocked = $this->approachBlockedReason();
			if ($blocked !== '') {
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' arrive, ouverture non faite (' . $blocked . ')');
				$this->journal('auto', 'Ouverture automatique non faite pour ' . $who . ' : ' . $blocked);
				$this->approachNotify('Ouverture automatique non faite pour ' . $who . ' : ' . $blocked);
				return;
			}
			$this->approachArrival($who, $d);
		} else {
			$this->approachDeparture($who, $d);
		}
	}

	/** Plage horaire « HH:MM-HH:MM » → minutes [début, fin], ou null si invalide. */
	public static function parseTimeRange($range) {
		if (!preg_match('/^\s*(\d{1,2})[:h](\d{2})\s*-\s*(\d{1,2})[:h](\d{2})\s*$/', (string) $range, $m)) {
			return null;
		}
		$start = (int) $m[1] * 60 + (int) $m[2];
		$end = (int) $m[3] * 60 + (int) $m[4];
		if ($start > 1440 || $end > 1440 || (int) $m[2] > 59 || (int) $m[4] > 59) {
			return null;
		}
		return array($start, $end);
	}

	public static function inTimeRange($range, $time = null) {
		$bounds = self::parseTimeRange($range);
		if ($bounds === null) {
			return true;
		}
		$time = $time ?? time();
		$now = (int) date('G', $time) * 60 + (int) date('i', $time);
		list($start, $end) = $bounds;
		return $start <= $end ? ($now >= $start && $now < $end) : ($now >= $start || $now < $end);
	}

	/** Évalue une condition Jeedom (ex. « #[Maison][Alarme][Statut]# == 0 »). */
	public static function evaluateCondition($expression) {
		if (method_exists('jeedom', 'evaluateExpression')) {
			$result = jeedom::evaluateExpression($expression);
		} else {
			$result = evaluate(scenarioExpression::setTags(jeedom::fromHumanReadable($expression)));
		}
		if (is_bool($result)) {
			return $result;
		}
		$text = strtolower(trim((string) $result));
		if (in_array($text, array('true', 'vrai', 'on'), true)) {
			return true;
		}
		return is_numeric($text) && (float) $text != 0;
	}

	/** Raison pour laquelle l'ouverture automatique est bloquée ('' si elle est permise). */
	public function approachBlockedReason($time = null) {
		$range = trim((string) $this->getConfiguration('auto_plage', ''));
		if ($range !== '' && !self::inTimeRange($range, $time)) {
			return 'hors de la plage horaire ' . $range;
		}
		$condition = trim((string) $this->getConfiguration('auto_condition', ''));
		if ($condition !== '') {
			try {
				if (!self::evaluateCondition($condition)) {
					return 'condition non remplie';
				}
			} catch (Exception $e) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : condition d\'ouverture automatique invalide : ' . $e->getMessage());
				return 'condition invalide';
			}
		}
		return '';
	}

	/** Le portail actuellement ouvert l'a-t-il été par l'arrivée automatique ? */
	public function isAutoOpening($openedAt) {
		$auto = (int) cache::byKey('ezvizportail::autoopen::' . $this->getId())->getValue(0);
		return $auto > 0 && $openedAt !== false && abs((int) $openedAt - $auto) <= 120;
	}

	private function personName($cmdId) {
		$cmd = cmd::byId($cmdId);
		if (is_object($cmd)) {
			$eq = $cmd->getEqLogic();
			if (is_object($eq)) {
				return $eq->getName();
			}
		}
		return 'commande ' . $cmdId;
	}

	private function approachArrival($who, $d) {
		$etat = $this->getCmd(null, 'etat');
		if (is_object($etat) && (int) $etat->execCmd() === 1) {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' arrive, portail déjà ouvert');
			return;
		}
		try {
			if (!$this->openRelay($this->getConfiguration('relais_portail', 'gate'), 'Approche automatique (' . $who . ')')) {
				return;
			}
		} catch (Exception $e) {
			$this->approachNotify('Ouverture automatique impossible pour ' . $who . ' : ' . $e->getMessage());
			return;
		}
		cache::set('ezvizportail::autoopen::' . $this->getId(), time());
		$this->checkAndUpdateCmd('derniere_action', 'Ouverture automatique (' . $who . ' à ' . round($d) . ' m) le ' . date('d/m/Y H:i:s'));
		log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' à ' . round($d) . ' m, portail ouvert');
		$this->approachNotify('Portail ouvert pour ' . $who . ' (' . round($d) . ' m) à ' . date('H:i'));
	}

	private function approachDeparture($who, $d) {
		if ((int) $this->getConfiguration('auto_fermeture', 1) !== 1) {
			return;
		}
		if ($this->getConfiguration('fermer_mode', 'virtuel') === 'virtuel') {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' part, fermeture en mode virtuel : rien n\'est envoyé');
			return;
		}
		$etat = $this->getCmd(null, 'etat');
		if (!is_object($etat) || (int) $etat->execCmd() !== 1) {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' part, portail déjà fermé');
			return;
		}
		$openedAt = strtotime((string) $etat->getValueDate());
		$window = (int) $this->getConfiguration('auto_fenetre', 10) * 60;
		if ($openedAt === false || time() - $openedAt > $window) {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' part, portail ouvert depuis plus de ' . ($window / 60) . ' min : pas de fermeture automatique');
			return;
		}
		if ($this->isAutoOpening($openedAt)) {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' repart, portail ouvert par l\'arrivée automatique : pas de fermeture');
			return;
		}
		try {
			if (!$this->closeGate('Départ automatique (' . $who . ')')) {
				return;
			}
		} catch (Exception $e) {
			$this->approachNotify('Fermeture automatique impossible : ' . $e->getMessage());
			return;
		}
		$this->checkAndUpdateCmd('derniere_action', 'Fermeture automatique derrière ' . $who . ' le ' . date('d/m/Y H:i:s'));
		log::add(__CLASS__, 'info', $this->getHumanName() . ' : approche : ' . $who . ' à ' . round($d) . ' m, portail refermé');
		$this->approachNotify('Portail refermé derrière ' . $who . ' à ' . date('H:i'));
	}

	private function approachNotify($message, $key = 'auto_notif_cmd') {
		$cmds = $this->resolveCmds($key, 'action');
		if (count($cmds) === 0 && $key !== 'auto_notif_cmd') {
			$cmds = $this->resolveCmds('auto_notif_cmd', 'action');
		}
		if (count($cmds) === 0 && $key !== 'auto_notif_cmd') {
			$cmds = $this->notificationCommands();
		}
		foreach ($cmds as $cmd) {
			try {
				$cmd->execCmd(array('title' => 'Portail', 'message' => $message));
			} catch (Exception $e) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : notification non envoyée via ' . $cmd->getHumanName() . ' : ' . $e->getMessage());
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Origine des commandes                                               */
	/* ------------------------------------------------------------------ */

	public static function sourceFromOptions($options) {
		if (is_array($options)) {
			if (!empty($options['user_login'])) {
				return 'Jeedom (' . $options['user_login'] . ')';
			}
			if (!empty($options['scenario_id'])) {
				return 'Scénario ' . $options['scenario_id'];
			}
		}
		return 'Jeedom';
	}

	public static function methodSource($method) {
		$method = trim($method);
		return $method === '' ? 'Interphone Ezviz' : $method;
	}

	/* ------------------------------------------------------------------ */
	/* Capteur d'ouverture                                                 */
	/* ------------------------------------------------------------------ */

	public function sensorCmd() {
		if (trim((string) $this->getConfiguration('capteur_cmd', '')) === '') {
			return null;
		}
		$cmds = $this->resolveCmds('capteur_cmd', 'info');
		return $cmds[0] ?? null;
	}

	public function hasSensor() {
		return trim((string) $this->getConfiguration('capteur_cmd', '')) !== '';
	}

	/** Valeur brute du capteur → 1 (ouvert) ou 0 (fermé). */
	public static function sensorOpen($value, $openValue = 0) {
		$text = strtolower(trim((string) $value));
		$on = in_array($text, array('1', 'true', 'on', 'open', 'ouvert', 'opened'), true) || (is_numeric($text) && (float) $text != 0);
		return ((int) $on) === ((int) $openValue ? 1 : 0) ? 1 : 0;
	}

	public static function onSensor($_option) {
		$eqLogic = self::byId((int) ($_option['eqLogic_id'] ?? 0));
		if (!is_object($eqLogic) || !$eqLogic->getIsEnable()) {
			return;
		}
		$eqLogic->handleSensor((string) ($_option['value'] ?? ''));
	}

	public function handleSensor($value) {
		$open = self::sensorOpen($value, (int) $this->getConfiguration('capteur_valeur_ouvert', 0));
		$delay = (int) $this->getConfiguration('capteur_delai', 3);
		if ($delay <= 0) {
			$this->applySensorState($open);
			return;
		}
		// Anti-rebond : l'état n'est retenu que s'il ne change plus pendant le délai.
		$stamp = sprintf('%.4f', microtime(true));
		cache::set('ezvizportail::sensor::' . $this->getId(), json_encode(array('stamp' => $stamp, 'open' => $open)));
		exec(sprintf(
			'nohup php %s %d %d %s > /dev/null 2>&1 &',
			escapeshellarg(self::pluginDir() . '/resources/sensor_apply.php'),
			$this->getId(),
			$delay,
			escapeshellarg($stamp)
		));
	}

	/** Appelé par resources/sensor_apply.php après le délai anti-rebond. */
	public function applyDeferredSensor($stamp) {
		$pending = json_decode((string) cache::byKey('ezvizportail::sensor::' . $this->getId())->getValue(''), true);
		if (!is_array($pending) || (string) $pending['stamp'] !== (string) $stamp) {
			return false;
		}
		$this->applySensorState((int) $pending['open']);
		return true;
	}

	public function applySensorState($open, $withJournal = true) {
		$open = $open ? 1 : 0;
		$etat = $this->getCmd(null, 'etat');
		if (is_object($etat) && $this->gateState() === $open && (string) $etat->getValueDate() !== '') {
			return;
		}
		$this->checkAndUpdateCmd('etat', $open);
		if ($withJournal) {
			$this->journal('etat', $open ? 'Portail ouvert (capteur)' : 'Portail fermé (capteur)');
		}
		if (!$open) {
			$this->checkAndUpdateCmd('ouvert_depuis', 0);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Présence                                                            */
	/* ------------------------------------------------------------------ */

	/** Vrai si des commandes de présence sont définies et qu'aucune n'indique quelqu'un. */
	public function nobodyHome() {
		if (trim((string) $this->getConfiguration('presence_cmds', '')) === '') {
			return false;
		}
		$cmds = $this->resolveCmds('presence_cmds', 'info');
		if (count($cmds) === 0) {
			return false;
		}
		foreach ($cmds as $cmd) {
			$text = strtolower(trim((string) $cmd->execCmd()));
			if (in_array($text, array('1', 'true', 'on', 'present', 'présent', 'home'), true) || (is_numeric($text) && (float) $text != 0)) {
				return false;
			}
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Clips vidéo                                                         */
	/* ------------------------------------------------------------------ */

	public static function validClipName($file) {
		return (bool) preg_match('/^\d+_\d{8}-\d{6}\.mp4$/', (string) $file);
	}

	public function clips() {
		$files = glob(self::clipsDir() . '/' . $this->getId() . '_*.mp4') ?: array();
		rsort($files);
		$out = array();
		foreach ($files as $path) {
			$name = basename($path);
			if (!self::validClipName($name)) {
				continue;
			}
			$out[] = array('file' => $name, 'time' => filemtime($path), 'size' => filesize($path));
		}
		return $out;
	}

	/** Commande « Enregistrer un clip » : enregistrement immédiat par le démon. */
	public function recordClip() {
		$seconds = (int) $this->getConfiguration('clip_duree', 15) ?: 15;
		$result = self::daemonCall(array('action' => 'clip', 'eqLogic_id' => (int) $this->getId(), 'seconds' => $seconds));
		if ($result === null) {
			throw new Exception(__('L\'enregistrement d\'un clip nécessite le démon : démarrez-le dans la page du plugin.', __FILE__));
		}
		if (($result['status'] ?? '') !== 'ok') {
			throw new Exception($result['message'] ?? __('Erreur inconnue', __FILE__));
		}
		$this->journal('clip', 'Enregistrement d\'un clip demandé (' . $seconds . ' s)');
	}

	public function handleClip($file, $when, $duration) {
		if (!self::validClipName($file) || strpos($file, $this->getId() . '_') !== 0 || !file_exists(self::clipsDir() . '/' . $file)) {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' : clip inconnu (' . $file . ')');
			return;
		}
		$this->checkAndUpdateCmd('dernier_clip', $this->mediaUrl('clip', false, array('file' => $file)));
		$this->journal('clip', 'Clip vidéo de la sonnerie' . ($duration > 0 ? ' (' . $duration . ' s)' : ''), array('file' => $file));
		log::add(__CLASS__, 'info', $this->getHumanName() . ' : clip vidéo enregistré (' . $file . ')');
		// Rétention : on garde les N clips les plus récents.
		$keep = max(1, (int) $this->getConfiguration('clip_garder', 20));
		foreach (array_slice($this->clips(), $keep) as $old) {
			@unlink(self::clipsDir() . '/' . $old['file']);
		}
		$mode = $this->getConfiguration('clip_notif', 'absence');
		$ring = json_decode((string) cache::byKey('ezvizportail::lastring::' . $this->getId())->getValue(''), true);
		$absent = is_array($ring) && !empty($ring['absent']);
		if ($mode === 'toujours' || ($mode === 'absence' && $absent)) {
			$message = 'Clip de la sonnerie de ' . date('H:i', $when) . ' disponible dans l\'historique du portail';
			$this->approachNotify($message, $absent ? 'absence_notif_cmd' : 'notif_cmd');
		}
	}

	/* ------------------------------------------------------------------ */
	/* Journal                                                             */
	/* ------------------------------------------------------------------ */

	const JOURNAL_MAX = 300;

	private function journalPath() {
		return self::storeDir() . '/' . $this->getId() . '_journal.json';
	}

	public function journal($type, $label, array $extra = array()) {
		$fp = @fopen($this->journalPath(), 'c+');
		if ($fp === false) {
			return;
		}
		flock($fp, LOCK_EX);
		$items = json_decode((string) stream_get_contents($fp), true);
		if (!is_array($items)) {
			$items = array();
		}
		$items[] = array_merge(array('t' => time(), 'type' => $type, 'label' => $label), $extra);
		if (count($items) > self::JOURNAL_MAX) {
			$items = array_slice($items, -self::JOURNAL_MAX);
		}
		ftruncate($fp, 0);
		rewind($fp);
		fwrite($fp, json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		fflush($fp);
		flock($fp, LOCK_UN);
		fclose($fp);
		$text = date('d/m H:i') . ' – ' . $label . (!empty($extra['source']) ? ' (' . $extra['source'] . ')' : '');
		$this->checkAndUpdateCmd('journal', $text);
	}

	public function journalEntries($limit = 100) {
		$items = json_decode((string) @file_get_contents($this->journalPath()), true);
		if (!is_array($items)) {
			return array();
		}
		return array_slice(array_reverse($items), 0, max(1, (int) $limit));
	}

	/* ------------------------------------------------------------------ */
	/* Surveillance (tâche Jeedom chaque minute)                           */
	/* ------------------------------------------------------------------ */

	public static function cron() {
		foreach (eqLogic::byType(__CLASS__, true) as $eqLogic) {
			try {
				$eqLogic->watch();
			} catch (Throwable $e) {
				log::add(__CLASS__, 'error', $eqLogic->getHumanName() . ' : surveillance : ' . $e->getMessage());
			}
		}
	}

	public function watch($now = null) {
		$now = $now ?? time();
		$etat = $this->getCmd(null, 'etat');
		if (!is_object($etat) || $this->gateState() !== 1) {
			cache::set('ezvizportail::alert::' . $this->getId(), '');
			return;
		}
		$openedAt = strtotime((string) $etat->getValueDate());
		if ($openedAt === false) {
			return;
		}
		$minutes = (int) floor(max(0, $now - $openedAt) / 60);
		$this->checkAndUpdateCmd('ouvert_depuis', $minutes);

		// Refermeture après une ouverture automatique (capteur obligatoire).
		$reclose = (int) $this->getConfiguration('auto_refermer', 0);
		if ($reclose > 0 && $this->hasSensor() && $this->isAutoOpening($openedAt) && $now - $openedAt >= $reclose * 60) {
			$key = 'ezvizportail::reclose::' . $this->getId();
			if ((string) cache::byKey($key)->getValue('') !== (string) $openedAt) {
				cache::set($key, (string) $openedAt);
				try {
					if ($this->closeGate('Refermeture automatique')) {
						$this->approachNotify('Portail refermé automatiquement ' . $reclose . ' min après l\'arrivée');
					}
				} catch (Exception $e) {
					$this->approachNotify('Refermeture automatique impossible : ' . $e->getMessage());
				}
				return;
			}
		}

		// Alerte « portail resté ouvert ».
		$alert = (int) $this->getConfiguration('alerte_ouvert', 0);
		if ($alert <= 0 || $now - $openedAt < $alert * 60) {
			return;
		}
		$key = 'ezvizportail::alert::' . $this->getId();
		$state = json_decode((string) cache::byKey($key)->getValue(''), true);
		$repeat = (int) $this->getConfiguration('alerte_repeter', 0);
		$send = !is_array($state) || (int) $state['opened'] !== $openedAt
			|| ($repeat > 0 && $now - (int) $state['last'] >= $repeat * 60);
		if (!$send) {
			return;
		}
		cache::set($key, json_encode(array('opened' => $openedAt, 'last' => $now)));
		$label = 'Le portail est ouvert depuis ' . self::durationText($now - $openedAt);
		$this->journal('alerte', $label);
		$this->approachNotify($label, 'alerte_notif_cmd');
	}

	public static function durationText($seconds) {
		$minutes = (int) floor($seconds / 60);
		if ($minutes < 60) {
			return $minutes . ' min';
		}
		return floor($minutes / 60) . ' h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
	}

	/** Données de la page « Historique » (journal + clips). */
	public function history($limit = 100) {
		$clips = array();
		foreach (array_slice($this->clips(), 0, 30) as $clip) {
			$clip['url'] = $this->mediaUrl('clip', false, array('file' => $clip['file']));
			$clip['date'] = date('d/m/Y H:i:s', $clip['time']);
			$clips[] = $clip;
		}
		$journal = array();
		foreach ($this->journalEntries($limit) as $entry) {
			$entry['date'] = date('d/m/Y H:i:s', (int) $entry['t']);
			$journal[] = $entry;
		}
		return array('journal' => $journal, 'clips' => $clips);
	}
}

class ezvizportailCmd extends cmd {
	public function execute($_options = array()) {
		$eqLogic = $this->getEqLogic();
		$source = ezvizportail::sourceFromOptions($_options);
		switch ($this->getLogicalId()) {
			case 'ouvrir':
				$eqLogic->openRelay($eqLogic->getConfiguration('relais_portail', 'gate'), $source);
				break;
			case 'ouvrir_2':
				$other = $eqLogic->getConfiguration('relais_portail', 'gate') === 'gate' ? 'door' : 'gate';
				$eqLogic->openRelay($other, $source);
				break;
			case 'fermer':
				$eqLogic->closeGate($source);
				break;
			case 'impulsion':
				$eqLogic->rawPulse($source);
				break;
			case 'clip_enregistrer':
				$eqLogic->recordClip();
				break;
			case 'photo_capture':
				$eqLogic->takePhoto();
				break;
			case 'auto_on':
				$eqLogic->checkAndUpdateCmd('auto_actif', 1);
				$eqLogic->journal('auto', 'Approche automatique activée', array('source' => $source));
				break;
			case 'auto_off':
				$eqLogic->checkAndUpdateCmd('auto_actif', 0);
				$eqLogic->journal('auto', 'Approche automatique en pause', array('source' => $source));
				break;
		}
	}
}
