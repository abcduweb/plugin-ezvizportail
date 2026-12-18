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
					$equipments[] = array('id' => (int) $eqLogic->getId(), 'serial' => (string) $eqLogic->getConfiguration('serial', ''));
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
		$this->_daemonKey = $this->getConfiguration('serial', '') . '|' . $this->getIsEnable();
	}

	private $_daemonKey = null;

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
		if (!is_object($cmd)) {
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
		}
		$cmd->setType($type);
		$cmd->setSubType($subType);
		$cmd->save();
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

	public function openRelay($relay) {
		$serial = trim((string) $this->getConfiguration('serial', ''));
		$this->markOwnCommand();
		try {
			self::bridgeOrThrow('unlock', array('serial' => $serial, 'relay' => $relay, 'eqLogic_id' => (int) $this->getId()));
		} catch (Exception $e) {
			$this->checkAndUpdateCmd('statut', $e->getMessage());
			log::add(__CLASS__, 'error', $this->getHumanName() . ' : ouverture impossible : ' . $e->getMessage());
			throw $e;
		}
		$label = $relay === 'door' ? 'porte' : 'portail';
		$now = date('d/m/Y H:i:s');
		$this->checkAndUpdateCmd('derniere_action', 'Ouverture ' . $label . ' le ' . $now);
		$this->checkAndUpdateCmd('statut', 'OK');
		log::add(__CLASS__, 'info', $this->getHumanName() . ' : ouverture ' . $label . ' envoyée');

		if ($relay === $this->getConfiguration('relais_portail', 'gate')) {
			$this->checkAndUpdateCmd('etat', 1);
			if ($this->isStepByStep()) {
				// Moteur pas à pas : l'état reste « ouvert » jusqu'à la commande « Fermer ».
				cache::set('ezvizportail::reset::' . $this->getId() . '::etat', 0);
				return;
			}
			$this->scheduleReset('etat', (int) $this->getConfiguration('duree_etat', 5));
		}
	}

	public function isStepByStep() {
		return $this->getConfiguration('fermer_mode', 'virtuel') === 'impulsion';
	}

	public function closeGate() {
		if ($this->isStepByStep()) {
			// Moteur pas à pas : une nouvelle impulsion sur le même relais referme le portail.
			$relay = $this->getConfiguration('relais_portail', 'gate');
			$this->markOwnCommand();
			try {
				self::bridgeOrThrow('unlock', array('serial' => trim((string) $this->getConfiguration('serial', '')), 'relay' => $relay, 'eqLogic_id' => (int) $this->getId()));
			} catch (Exception $e) {
				$this->checkAndUpdateCmd('statut', $e->getMessage());
				log::add(__CLASS__, 'error', $this->getHumanName() . ' : fermeture impossible : ' . $e->getMessage());
				throw $e;
			}
			cache::set('ezvizportail::reset::' . $this->getId() . '::etat', 0);
			$this->checkAndUpdateCmd('statut', 'OK');
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : impulsion de fermeture envoyée (moteur pas à pas)');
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
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : commande de verrouillage envoyée');
		} else {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : « Fermer » en mode virtuel (aucune commande envoyée à l\'interphone)');
		}
		$this->checkAndUpdateCmd('etat', 0);
		$this->checkAndUpdateCmd('derniere_action', 'Fermeture portail le ' . date('d/m/Y H:i:s'));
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
				$this->sendNotification('ring', $label, $when);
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
				if (!$isOurs && ($event['relay'] ?? 'gate') === $gateRelay) {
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
	 * Résout la liste des commandes de notification.
	 * Plusieurs commandes peuvent être séparées par « && », « , » ou « ; ».
	 */
	private function notificationCommands() {
		$raw = trim((string) $this->getConfiguration('notif_cmd', ''));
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
			if (!is_object($cmd) || $cmd->getType() !== 'action') {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : commande de notification introuvable (' . $ref . ')');
				continue;
			}
			$cmds[$cmd->getId()] = $cmd;
		}
		return array_values($cmds);
	}

	private function sendNotification($kind, $label, $when) {
		$cmds = $this->notificationCommands();
		if (count($cmds) === 0) {
			return;
		}
		$defaults = array(
			'ring' => array('Portail', 'On sonne au portail (#heure#)'),
			'motion' => array('Portail', 'Quelqu\'un est devant le portail (#heure#)'),
		);
		$title = trim((string) $this->getConfiguration('notif_title', '')) ?: $defaults[$kind][0];
		$message = $kind === 'ring'
			? (trim((string) $this->getConfiguration('notif_message', '')) ?: $defaults['ring'][1])
			: $defaults['motion'][1];
		$tags = array('#heure#' => date('H:i:s', $when), '#date#' => date('d/m/Y', $when), '#evenement#' => $label, '#equipement#' => $this->getName());
		$options = array(
			'title' => str_replace(array_keys($tags), array_values($tags), $title),
			'message' => str_replace(array_keys($tags), array_values($tags), $message),
		);
		$image = self::dataDir() . '/' . $this->getId() . '_' . ($kind === 'ring' ? 'ring' : 'motion') . '.jpg';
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
}

class ezvizportailCmd extends cmd {
	public function execute($_options = array()) {
		$eqLogic = $this->getEqLogic();
		switch ($this->getLogicalId()) {
			case 'ouvrir':
				$eqLogic->openRelay($eqLogic->getConfiguration('relais_portail', 'gate'));
				break;
			case 'ouvrir_2':
				$other = $eqLogic->getConfiguration('relais_portail', 'gate') === 'gate' ? 'door' : 'gate';
				$eqLogic->openRelay($other);
				break;
			case 'fermer':
				$eqLogic->closeGate();
				break;
			case 'photo_capture':
				$eqLogic->takePhoto();
				break;
		}
	}
}
