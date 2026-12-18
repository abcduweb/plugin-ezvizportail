<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

require_once __DIR__ . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect()) {
	include_file('desktop', '404', 'php');
	die();
}
?>
<form class="form-horizontal">
	<fieldset>
		<legend><i class="fas fa-user"></i> {{Compte Ezviz}}</legend>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Identifiant (e-mail ou téléphone)}}</label>
			<div class="col-md-4">
				<input class="configKey form-control" data-l1key="account" autocomplete="off" />
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Mot de passe}}</label>
			<div class="col-md-4">
				<input type="password" class="configKey form-control" data-l1key="password" autocomplete="new-password" />
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Serveur API}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Europe : apiieu.ezvizlife.com. Si votre compte est ailleurs, Ezviz vous redirige automatiquement.}}"></i></sup>
			</label>
			<div class="col-md-4">
				<input class="configKey form-control" data-l1key="url" placeholder="apiieu.ezvizlife.com" />
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Canal du code de vérification}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Utilisé uniquement si Ezviz demande une vérification à la première connexion.}}"></i></sup>
			</label>
			<div class="col-md-4">
				<select class="configKey form-control" data-l1key="mfa_channel">
					<option value="">{{Par défaut (e-mail)}}</option>
					<option value="email">{{E-mail}}</option>
					<option value="sms">{{SMS}}</option>
				</select>
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Contact de vérification (facultatif)}}
				<sup><i class="fas fa-question-circle tooltips" title="{{À renseigner seulement si Ezviz ne trouve pas votre e-mail ou téléphone validé.}}"></i></sup>
			</label>
			<div class="col-md-4">
				<input class="configKey form-control" data-l1key="mfa_account" autocomplete="off" />
			</div>
		</div>

		<div class="form-group">
			<label class="col-md-4 control-label">{{Méthode de connexion}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Laissez « Standard ». Essayez « Ancienne méthode » seulement si Ezviz refuse un mot de passe correct.}}"></i></sup>
			</label>
			<div class="col-md-4">
				<select class="configKey form-control" data-l1key="login_api">
					<option value="">{{Standard (v6)}}</option>
					<option value="v5">{{Ancienne méthode (v5)}}</option>
				</select>
			</div>
		</div>

		<legend><i class="fas fa-plug"></i> {{Connexion}}</legend>
		<div class="form-group">
			<label class="col-md-4 control-label">{{État}}</label>
			<div class="col-md-8">
				<span id="ezvizStatus" class="label label-default">{{Vérification…}}</span>
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label"></label>
			<div class="col-md-8">
				<a class="btn btn-success" id="bt_ezvizLogin"><i class="fas fa-sign-in-alt"></i> {{Se connecter}}</a>
				<a class="btn btn-warning" id="bt_ezvizLogout"><i class="fas fa-sign-out-alt"></i> {{Déconnecter}}</a>
				<span class="help-block">{{Saisissez l'identifiant et le mot de passe, cliquez sur « Sauvegarder » (en haut) puis sur « Se connecter ». La connexion n'est à refaire que si Ezviz invalide la session.}}</span>
			</div>
		</div>
		<div class="form-group" id="ezvizChallenge" style="display:none;">
			<label class="col-md-4 control-label" id="ezvizChallengeLabel">{{Vérification}}</label>
			<div class="col-md-8">
				<p><img id="ezvizCaptchaImg" style="display:none; background:#fff; border:1px solid #ccc; padding:4px; max-width:260px;" /></p>
				<div class="input-group" style="max-width:320px;">
					<input class="form-control" id="ezvizAnswer" autocomplete="off" />
					<span class="input-group-btn">
						<a class="btn btn-primary" id="bt_ezvizAnswer"><i class="fas fa-check"></i> {{Valider}}</a>
						<a class="btn btn-default" id="bt_ezvizCancel"><i class="fas fa-times"></i></a>
					</span>
				</div>
			</div>
		</div>

		<legend><i class="fas fa-bell"></i> {{Démon, appels et vidéo}}</legend>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Notifications instantanées (push Ezviz)}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Détecte les appels en temps réel. Après activation, reconnectez le compte (bouton « Se connecter »).}}"></i></sup>
			</label>
			<div class="col-md-4">
				<input type="checkbox" class="configKey" data-l1key="push" />
				<span id="ezvizPushState" class="label label-default" style="margin-left:10px;"><?php
					$state = config::byKey('push_state', 'ezvizportail', '');
					$labels = array('active' => __('actives', __FILE__), 'inactive' => __('reconnexion nécessaire', __FILE__), 'error' => __('en erreur', __FILE__), 'disabled' => __('désactivées', __FILE__));
					echo $labels[$state] ?? __('état inconnu (démon arrêté ?)', __FILE__);
				?></span>
				<?php $pushMessage = config::byKey('push_message', 'ezvizportail', ''); if ($pushMessage !== '') { echo '<span class="help-block">' . htmlspecialchars($pushMessage) . '</span>'; } ?>
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Vérification de l'historique (secondes)}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Intervalle de lecture des événements Ezviz : avec notifications push actives / sans.}}"></i></sup>
			</label>
			<div class="col-md-2">
				<input class="configKey form-control" data-l1key="poll_push" placeholder="60" />
			</div>
			<div class="col-md-2">
				<input class="configKey form-control" data-l1key="poll_nopush" placeholder="20" />
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Durée maximale d'une vidéo (secondes)}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Le flux cloud est coupé après ce délai, même si quelqu'un regarde encore (protège la bande passante).}}"></i></sup>
			</label>
			<div class="col-md-2">
				<input class="configKey form-control" data-l1key="live_max" placeholder="300" />
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Port local du démon}}</label>
			<div class="col-md-2">
				<input class="configKey form-control" data-l1key="daemon_port" placeholder="55134" />
			</div>
		</div>
	</fieldset>
</form>

<script>
(function () {
	var ajaxUrl = 'plugins/ezvizportail/core/ajax/ezvizportail.ajax.php';
	var timer = null;
	var challengeKind = null;
	var ignoreChallengeUntil = 0;

	function call(data, onSuccess) {
		$.ajax({
			type: 'POST',
			url: ajaxUrl,
			data: data,
			dataType: 'json',
			global: false,
			error: function (request, status, error) { handleAjaxError(request, status, error); },
			success: function (reply) {
				if (reply.state != 'ok') {
					$('#div_alert').showAlert({message: reply.result, level: 'danger'});
					return;
				}
				onSuccess(reply.result);
			}
		});
	}

	function setStatus(connected, text) {
		$('#ezvizStatus')
			.removeClass('label-default label-success label-danger label-warning')
			.addClass(connected ? 'label-success' : 'label-danger')
			.text(text);
	}

	function refreshConnection() {
		call({action: 'connectionInfo'}, function (info) {
			if (info.connected) {
				setStatus(true, '{{Connecté}}' + (info.account ? ' (' + info.account + ')' : ''));
			} else {
				setStatus(false, '{{Non connecté}}');
			}
		});
	}

	function hideChallenge() {
		$('#ezvizChallenge').hide();
		$('#ezvizCaptchaImg').hide().attr('src', '');
		$('#ezvizAnswer').val('');
		challengeKind = null;
	}

	function stopPolling() {
		if (timer) { clearInterval(timer); timer = null; }
	}

	function poll() {
		call({action: 'loginStatus'}, function (state) {
			switch (state.status) {
				case 'done':
					stopPolling(); hideChallenge();
					$('#div_alert').showAlert({message: '{{Connexion à Ezviz réussie.}}', level: 'success'});
					refreshConnection();
					break;
				case 'error':
					stopPolling(); hideChallenge();
					$('#div_alert').showAlert({message: state.message || '{{Échec de la connexion.}}', level: 'danger'});
					refreshConnection();
					break;
				case 'idle':
					stopPolling();
					break;
				case 'captcha':
				case 'mfa':
					if (challengeKind === state.status || Date.now() < ignoreChallengeUntil) { return; }
					challengeKind = state.status;
					$('#ezvizChallengeLabel').text(state.message || '');
					if (state.status === 'captcha' && state.image) {
						$('#ezvizCaptchaImg').attr('src', 'data:' + (state.content_type || 'image/png') + ';base64,' + state.image).show();
					} else {
						$('#ezvizCaptchaImg').hide().attr('src', '');
					}
					$('#ezvizAnswer').val('').attr('placeholder', state.status === 'captcha' ? '{{Caractères de l’image}}' : '{{Code reçu}}');
					$('#ezvizChallenge').show();
					$('#ezvizAnswer').focus();
					break;
				default:
					setStatus(false, state.message || '{{Connexion en cours…}}');
			}
		});
	}

	$('#bt_ezvizLogin').off('click').on('click', function () {
		call({
			action: 'loginStart',
			account: $('.configKey[data-l1key=account]').value(),
			password: $('.configKey[data-l1key=password]').value(),
			url: $('.configKey[data-l1key=url]').value(),
			mfa_channel: $('.configKey[data-l1key=mfa_channel]').value(),
			mfa_account: $('.configKey[data-l1key=mfa_account]').value(),
			login_api: $('.configKey[data-l1key=login_api]').value()
		}, function () {
			hideChallenge();
			setStatus(false, '{{Connexion en cours…}}');
			stopPolling();
			timer = setInterval(poll, 2000);
		});
	});

	$('#bt_ezvizAnswer').off('click').on('click', function () {
		var value = $('#ezvizAnswer').val();
		if (value === '') { return; }
		call({action: 'loginAnswer', value: value}, function () {
			ignoreChallengeUntil = Date.now() + 3000;
			hideChallenge();
			setStatus(false, '{{Vérification en cours…}}');
		});
	});

	$('#ezvizAnswer').off('keydown').on('keydown', function (event) {
		if (event.which === 13) { event.preventDefault(); $('#bt_ezvizAnswer').click(); }
	});

	$('#bt_ezvizCancel').off('click').on('click', function () {
		call({action: 'loginAnswer', cancel: '1'}, function () { hideChallenge(); });
	});

	$('#bt_ezvizLogout').off('click').on('click', function () {
		call({action: 'logout'}, function () {
			$('#div_alert').showAlert({message: '{{Déconnecté de Ezviz.}}', level: 'success'});
			refreshConnection();
		});
	});

	refreshConnection();
	poll();
	timer = setInterval(poll, 2000);
})();
</script>
