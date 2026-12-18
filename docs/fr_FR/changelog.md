# Changelog Ezviz Portail

## 1.3.0
* **Capteur d'ouverture** : l'état du portail suit un capteur (contact Zigbee, Z-Wave…), avec anti-rebond réglable. En mode pas à pas, *Ouvrir* et *Fermer* ne font plus rien si le portail est déjà dans l'état demandé ; nouvelle commande *Impulsion* pour forcer.
* **Portail resté ouvert** : alerte après X minutes, répétable ; nouvelle info *Ouvert depuis*.
* **Refermeture après une arrivée** automatique, X minutes après l'ouverture (capteur obligatoire).
* **Conditions de l'ouverture automatique** : plage horaire et condition Jeedom ; notification quand une ouverture est refusée.
* **Clips vidéo** : enregistrement MP4 à chaque sonnerie (durée réglable), rétention, commande *Enregistrer un clip*, info *Dernier clip*, lecture avec avance rapide.
* **Mode absence** : commandes de présence, notification et message dédiés quand on sonne en votre absence, avis quand le clip est prêt.
* **Journal** des ouvertures, fermetures, sonneries, clips et alertes avec leur origine (utilisateur, scénario, approche, badge, moniteur, appli Ezviz) ; info *Journal*.
* **Page Historique** pour le téléphone (dernière photo, clips, journal), utilisable dans un widget Web View de Jeedom Connect.
* Documentation complète.

## 1.2.0
* Ouverture automatique à l'approche : le portail s'ouvre quand une personne revient à moins de 50 m (réglable) et se referme derrière elle quand elle repart, à partir de la position de son téléphone (Jeedom Connect…).
* Garde-fous : armement à 150 m, confirmation du départ, fermeture seulement si le portail vient d'être ouvert, option « seulement en véhicule », pause par commandes *Approche auto ON / OFF*, notification à chaque action.
* Nouvelle info *Distance au portail* et suivi des distances dans la page de l'équipement.

## 1.1.1
* Notification d'appel vers plusieurs commandes à la fois (séparées par `&&`), par exemple les téléphones de toute la famille dans Jeedom Connect.
* Le bouton de sélection ajoute la commande choisie à la liste au lieu de la remplacer.

## 1.1.0
* Nouveau démon : une seule session Ezviz pour tout le plugin, relance automatique.
* Appels entrants : notifications push Ezviz (temps réel) et lecture régulière de l'historique ; commandes « Appel en cours », « Dernier appel ».
* Photo du visiteur à chaque appel ou passage, commande « Prendre une photo », commande « Photo ».
* Notification à l'appel (Jeedom Connect, Telegram…) avec la photo jointe.
* Vidéo en direct de la platine (flux cloud Ezviz) en MPEG-TS pour Jeedom Connect / VLC et en MJPEG pour le navigateur, avec aperçu dans la page de l'équipement.
* Détection de personne, ouvertures par badge / moniteur / application Ezviz dans « Dernier événement », état « En ligne ».
* Mode pas à pas : les ouvertures faites hors de Jeedom inversent la position estimée.
* Dépendances : ajout de ffmpeg ; réinstallation plus rapide si l'environnement Python est déjà valide.

## 1.0.2
* Nouveau mode « Impulsion (moteur en mode pas à pas) » pour la commande « Fermer » : elle envoie la même impulsion que « Ouvrir ».
* Dans ce mode, l'état reste ouvert après « Ouvrir » et fermé après « Fermer » (position estimée), ce qui convient à Google Home / Alexa.

## 1.0.1
* Correction : la page de configuration plantait (erreur 500) une fois connecté, car Jeedom renvoie le jeton déjà décodé.
* Diagnostic de connexion dans le log du plugin (étapes, code de réponse Ezviz, longueur du mot de passe reçu ; jamais le mot de passe lui-même).
* Code d'erreur Ezviz affiché dans le message d'échec.
* Option « Méthode de connexion » : standard (v6) ou ancienne méthode (v5).

## 1.0.0
* Première version : ouverture du portail / de la porte d'un interphone Ezviz HP7 / CP7 depuis Jeedom.
* Connexion au compte Ezviz avec gestion du CAPTCHA et du code de vérification (e-mail / SMS).
* Détection des appareils du compte, commande « Ouvrir », « Ouvrir 2e relais », « Fermer » (virtuel ou verrouillage), état temporisé.
