<?php
if (!isConnect('admin')) {
	throw new Exception('{{401 - Accès non autorisé}}');
}
$plugin = plugin::byId('ezvizportail');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = eqLogic::byType($plugin->getId());
?>

<div class="row row-overflow">
	<!-- Liste des équipements -->
	<div class="col-xs-12 eqLogicThumbnailDisplay">
		<legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
		<div class="eqLogicThumbnailContainer">
			<div class="cursor eqLogicAction logoPrimary" data-action="add">
				<i class="fas fa-plus-circle"></i>
				<br>
				<span>{{Ajouter}}</span>
			</div>
			<div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
				<i class="fas fa-wrench"></i>
				<br>
				<span>{{Configuration}}</span>
			</div>
		</div>
		<legend><i class="fas fa-table"></i> {{Mes portails}}</legend>
		<?php
		if (count($eqLogics) == 0) {
			echo '<br><div class="text-center" style="font-size:1.2em;font-weight:bold;">{{Aucun équipement Ezviz Portail trouvé, cliquez sur "Ajouter" pour commencer.}}</div>';
		} else {
			echo '<div class="input-group" style="margin:5px;">';
			echo '<input class="form-control roundedLeft" placeholder="{{Rechercher}}" id="in_searchEqlogic">';
			echo '<div class="input-group-btn">';
			echo '<a id="bt_resetSearch" class="btn" style="width:30px"><i class="fas fa-times"></i></a>';
			echo '<a class="btn roundedRight hidden" id="bt_pluginDisplayAsTable" data-coreSupport="1" data-state="0"><i class="fas fa-grip-lines"></i></a>';
			echo '</div>';
			echo '</div>';
			echo '<div class="eqLogicThumbnailContainer">';
			foreach ($eqLogics as $eqLogic) {
				$opacity = ($eqLogic->getIsEnable()) ? '' : 'disableCard';
				echo '<div class="eqLogicDisplayCard cursor ' . $opacity . '" data-eqLogic_id="' . $eqLogic->getId() . '">';
				echo '<img src="' . $plugin->getPathImgIcon() . '"/>';
				echo '<br>';
				echo '<span class="name">' . $eqLogic->getHumanName(true, true) . '</span>';
				echo '</div>';
			}
			echo '</div>';
		}
		?>
	</div>

	<!-- Équipement -->
	<div class="col-xs-12 eqLogic" style="display: none;">
		<div class="input-group pull-right" style="display:inline-flex;">
			<span class="input-group-btn">
				<a class="btn btn-sm btn-default eqLogicAction roundedLeft" data-action="configure"><i class="fas fa-cogs"></i><span class="hidden-xs"> {{Configuration avancée}}</span></a><a class="btn btn-sm btn-default eqLogicAction" data-action="copy"><i class="fas fa-copy"></i><span class="hidden-xs"> {{Dupliquer}}</span></a><a class="btn btn-sm btn-success eqLogicAction" data-action="save"><i class="fas fa-check-circle"></i> {{Sauvegarder}}</a><a class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove"><i class="fas fa-minus-circle"></i> {{Supprimer}}</a>
			</span>
		</div>
		<ul class="nav nav-tabs" role="tablist">
			<li role="presentation"><a href="#" class="eqLogicAction" aria-controls="home" role="tab" data-toggle="tab" data-action="returnToThumbnailDisplay"><i class="fas fa-arrow-circle-left"></i></a></li>
			<li role="presentation" class="active"><a href="#eqlogictab" aria-controls="home" role="tab" data-toggle="tab"><i class="fas fa-tachometer-alt"></i> {{Équipement}}</a></li>
			<li role="presentation"><a href="#commandtab" aria-controls="home" role="tab" data-toggle="tab"><i class="fas fa-list"></i> {{Commandes}}</a></li>
		</ul>
		<div class="tab-content">
			<!-- Onglet équipement -->
			<div role="tabpanel" class="tab-pane active" id="eqlogictab">
				<br>
				<div class="row">
					<div class="col-lg-7">
						<form class="form-horizontal">
							<fieldset>
								<legend><i class="fas fa-wrench"></i> {{Général}}</legend>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Nom de l'équipement}}</label>
									<div class="col-sm-6">
										<input type="text" class="eqLogicAttr form-control" data-l1key="id" style="display:none;">
										<input type="text" class="eqLogicAttr form-control" data-l1key="name" placeholder="{{Portail}}">
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Objet parent}}</label>
									<div class="col-sm-6">
										<select id="sel_object" class="eqLogicAttr form-control" data-l1key="object_id">
											<option value="">{{Aucun}}</option>
											<?php
											$options = '';
											foreach ((jeeObject::buildTree(null, false)) as $object) {
												$options .= '<option value="' . $object->getId() . '">' . str_repeat('&nbsp;&nbsp;', $object->getConfiguration('parentNumber')) . $object->getName() . '</option>';
											}
											echo $options;
											?>
										</select>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Catégorie}}</label>
									<div class="col-sm-6">
										<?php
										foreach (jeedom::getConfiguration('eqLogic:category') as $key => $value) {
											echo '<label class="checkbox-inline">';
											echo '<input type="checkbox" class="eqLogicAttr" data-l1key="category" data-l2key="' . $key . '" >' . $value['name'];
											echo '</label>';
										}
										?>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Options}}</label>
									<div class="col-sm-6">
										<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable" checked>{{Activer}}</label>
										<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible" checked>{{Visible}}</label>
									</div>
								</div>

								<legend><i class="fas fa-door-open"></i> {{Interphone Ezviz}}</legend>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Numéro de série de la platine extérieure}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Laissez vide pour une détection automatique (une seule platine sur le compte). Le relais portail/porte est porté par la platine extérieure, pas par le moniteur intérieur.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<div class="input-group">
											<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="serial" placeholder="{{Détection automatique}}">
											<span class="input-group-btn">
												<a class="btn btn-default" id="bt_ezvizDetect"><i class="fas fa-search"></i> {{Détecter}}</a>
											</span>
										</div>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Relais relié au portail}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Le HP7 a deux relais : « Portail » (gate, n°1) et « Porte » (door, n°2), comme les deux boutons de l'application Ezviz.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<select class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="relais_portail">
											<option value="gate">{{Portail (relais 1)}}</option>
											<option value="door">{{Porte (relais 2)}}</option>
										</select>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Durée de l'état « ouvert » (secondes)}}
										<sup><i class="fas fa-question-circle tooltips" title="{{L'interphone envoie une simple impulsion : l'état repasse à fermé après ce délai.}}"></i></sup>
									</label>
									<div class="col-sm-2">
										<input type="number" min="1" max="120" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="duree_etat" placeholder="5">
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Commande « Fermer »}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Impulsion : pour un moteur en mode pas à pas, « Fermer » envoie la même impulsion que « Ouvrir » et l'état reste ouvert/fermé (position estimée, sans retour du moteur). Virtuel : remet seulement l'état à fermé (portail à fermeture automatique). Verrouillage : commande de verrouillage Ezviz, expérimentale et non vérifiée sur HP7.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<select class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="fermer_mode">
											<option value="virtuel">{{Virtuel (aucune commande envoyée)}}</option>
											<option value="impulsion">{{Impulsion (moteur en mode pas à pas)}}</option>
											<option value="verrouillage">{{Envoyer la commande de verrouillage (expérimental)}}</option>
										</select>
									</div>
								</div>

								<legend><i class="fas fa-bell"></i> {{Appels et notifications}}</legend>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Durée de « Appel en cours » (secondes)}}
										<sup><i class="fas fa-question-circle tooltips" title="{{« Appel en cours » et « Personne détectée » repassent à 0 après ce délai.}}"></i></sup>
									</label>
									<div class="col-sm-2">
										<input type="number" min="5" max="600" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="duree_appel" placeholder="60">
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Commande de notification}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Commande(s) message envoyée(s) quand on sonne (ex. notification Jeedom Connect, Telegram). Plusieurs commandes : séparez-les par &&. La photo du visiteur est jointe.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<div class="input-group">
											<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="notif_cmd" placeholder="{{Aucune (plusieurs : #cmd1# && #cmd2#)}}">
											<span class="input-group-btn">
												<a class="btn btn-default" id="bt_ezvizNotifCmd"><i class="fas fa-list-alt"></i></a>
											</span>
										</div>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Titre}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Jeedom Connect : « title Portail | gotoWidgetId 123 » ouvre le widget caméra au toucher.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="notif_title" placeholder="Portail">
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Message}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Tags : #heure#, #date#, #evenement#, #equipement#}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="notif_message" placeholder="On sonne au portail (#heure#)">
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Options}}</label>
									<div class="col-sm-6">
										<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="notif_photo" checked>{{Joindre la photo}}</label>
										<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="notif_motion">{{Notifier aussi les détections de personne}}</label>
									</div>
								</div>

								<legend><i class="fas fa-location-arrow"></i> {{Ouverture automatique à l'approche}}</legend>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Activer}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Ouvre le portail quand une personne revient et arrive à moins de la distance choisie ; peut le refermer quand elle repart. Les commandes « Approche auto ON / OFF » mettent l'automatisme en pause.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="auto_enable">{{Activer}}</label>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Commande(s) de position}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Commande info « latitude,longitude » mise à jour par le téléphone (ex. Position de Jeedom Connect). Plusieurs personnes : séparez par &&.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<div class="input-group">
											<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="auto_cmds" placeholder="#[Maison][Téléphone][Position]#">
											<span class="input-group-btn">
												<a class="btn btn-default" id="bt_ezvizAutoCmd"><i class="fas fa-list-alt"></i></a>
											</span>
										</div>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Position du portail}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Latitude et longitude du portail. « Position actuelle » reprend la position du premier téléphone : utilisez-le debout devant le portail.}}"></i></sup>
									</label>
									<div class="col-sm-3">
										<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="auto_lat" placeholder="{{Latitude}}">
									</div>
									<div class="col-sm-3">
										<div class="input-group">
											<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="auto_lng" placeholder="{{Longitude}}">
											<span class="input-group-btn">
												<a class="btn btn-default" id="bt_ezvizAutoHere" title="{{Position actuelle}}"><i class="fas fa-crosshairs"></i></a>
											</span>
										</div>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Distance d'ouverture (m)}}
										<sup><i class="fas fa-question-circle tooltips" title="{{15 à 500 m. Le portail s'ouvre en dessous de cette distance. La fermeture au départ se fait 15 m plus loin.}}"></i></sup>
									</label>
									<div class="col-sm-2">
										<input type="number" min="15" max="500" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="auto_rayon" placeholder="50">
									</div>
									<label class="col-sm-2 control-label">{{Armement (m)}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Il faut s'être éloigné au-delà de cette distance pour que le retour ouvre le portail (évite les ouvertures intempestives quand on est à la maison).}}"></i></sup>
									</label>
									<div class="col-sm-2">
										<input type="number" min="65" max="5000" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="auto_armement" placeholder="150">
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Fermeture au départ}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Referme le portail quand la personne quitte la zone, seulement s'il a été ouvert depuis moins de la durée indiquée et pas par l'ouverture automatique (moteur pas à pas ou verrouillage).}}"></i></sup>
									</label>
									<div class="col-sm-4">
										<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="auto_fermeture" checked>{{Refermer si ouvert depuis moins de}}</label>
									</div>
									<div class="col-sm-2">
										<div class="input-group">
											<input type="number" min="1" max="120" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="auto_fenetre" placeholder="10">
											<span class="input-group-addon">min</span>
										</div>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Options}}</label>
									<div class="col-sm-6">
										<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="auto_vehicule">{{Seulement en véhicule ou à vélo (si le téléphone l'indique)}}</label>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Notification}}
										<sup><i class="fas fa-question-circle tooltips" title="{{Commande(s) message prévenue(s) à chaque ouverture ou fermeture automatique. Plusieurs : séparez par &&.}}"></i></sup>
									</label>
									<div class="col-sm-6">
										<div class="input-group">
											<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="auto_notif_cmd" placeholder="{{Aucune}}">
											<span class="input-group-btn">
												<a class="btn btn-default" id="bt_ezvizAutoNotif"><i class="fas fa-list-alt"></i></a>
											</span>
										</div>
									</div>
								</div>
								<div class="form-group">
									<label class="col-sm-4 control-label">{{Suivi}}</label>
									<div class="col-sm-6">
										<div id="ezvizApproach" class="small"><i>{{Enregistrez puis rechargez la page pour voir les distances.}}</i></div>
									</div>
								</div>
							</fieldset>
						</form>
					</div>
					<div class="col-lg-5">
						<form class="form-horizontal">
							<fieldset>
								<legend><i class="fas fa-info"></i> {{Informations}}</legend>
								<div class="form-group">
									<div class="col-sm-12">
										<div class="alert alert-info">
											{{Le compte Ezviz se configure une fois pour toutes dans la page de configuration du plugin (bouton « Configuration »). Les commandes « Ouvrir » et « Ouvrir 2e relais » s'utilisent dans les scénarios, le design ou l'application mobile.}}
										</div>
									</div>
								</div>

								<legend><i class="fas fa-video"></i> {{Photo et vidéo}}</legend>
								<div class="form-group">
									<div class="col-sm-12">
										<img id="ezvizPreview" style="max-width:100%;display:none;border:1px solid var(--al-border-color, #ccc);border-radius:4px;" alt="">
										<div style="margin-top:6px;">
											<a class="btn btn-sm btn-default" id="bt_ezvizPhoto"><i class="fas fa-camera"></i> {{Prendre une photo}}</a>
											<a class="btn btn-sm btn-default" id="bt_ezvizLive"><i class="fas fa-play"></i> {{Vidéo en direct}}</a>
										</div>
									</div>
								</div>
								<div class="form-group">
									<div class="col-sm-12">
										<p class="help-block">{{Adresses à utiliser dans Jeedom Connect (widget Caméra) ou VLC. Elles contiennent la clé API du plugin : ne les partagez pas.}}</p>
										<table class="table table-condensed" id="ezvizUrls" style="font-size:12px;word-break:break-all;"><tbody></tbody></table>
									</div>
								</div>
							</fieldset>
						</form>
					</div>
				</div>
			</div>

			<!-- Onglet commandes -->
			<div role="tabpanel" class="tab-pane" id="commandtab">
				<br>
				<div class="table-responsive">
					<table id="table_cmd" class="table table-bordered table-condensed">
						<thead>
							<tr>
								<th class="hidden-xs" style="min-width:50px;width:70px;">ID</th>
								<th style="min-width:200px;width:350px;">{{Nom}}</th>
								<th>{{Type}}</th>
								<th>{{Options}}</th>
								<th style="min-width:80px;width:200px;">{{Actions}}</th>
							</tr>
						</thead>
						<tbody>
						</tbody>
					</table>
				</div>
			</div>
		</div>
	</div>
</div>

<?php include_file('desktop', 'ezvizportail', 'js', 'ezvizportail'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
