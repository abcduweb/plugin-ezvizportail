# Ezviz Portail – plugin Jeedom

Plugin Jeedom pour les interphones vidéo **Ezviz HP7 / CP7** (platine extérieure + moniteur intérieur). Il pilote le portail relié à l'interphone et ajoute ce que l'application Ezviz ne sait pas faire.

## Fonctionnalités

**Portail**
* Ouverture du **portail** et de la **porte** (les deux relais de l'interphone) depuis le dashboard, les scénarios, Jeedom Connect, Google Home…
* Fermeture adaptée au moteur : mode **pas à pas** (impulsion), virtuel ou verrouillage.
* **Capteur d'ouverture** optionnel (Zigbee, Z-Wave…) : état réel avec anti-rebond ; *Ouvrir* et *Fermer* ne font rien si le portail est déjà dans l'état demandé ; commande *Impulsion* pour forcer.
* Alerte **portail resté ouvert** après X minutes, répétable.

**Interphone**
* **Appels** en temps réel par les notifications push Ezviz, avec la **photo** du visiteur.
* **Notifications** vers une ou plusieurs commandes (Jeedom Connect, Telegram…), avec photo jointe.
* **Mode absence** : quand on sonne et que personne n'est à la maison, notification et message dédiés.
* **Clip vidéo** MP4 enregistré à chaque sonnerie, conservation réglable, enregistrement à la demande.
* **Vidéo en direct** de la platine (flux cloud) en MPEG-TS (Jeedom Connect, VLC, go2rtc) et en MJPEG (navigateur).
* Détection de personne, ouvertures par badge / moniteur / application, état « en ligne ».

**Automatismes**
* **Ouverture automatique à l'approche** à partir de la position du téléphone (50 m par défaut), avec armement, **plage horaire**, **condition Jeedom**, mode « seulement en véhicule », pause ON/OFF.
* **Fermeture au départ** et **refermeture après une arrivée** (avec capteur).

**Suivi**
* **Journal** des ouvertures, fermetures, sonneries, clips et alertes, avec leur origine (utilisateur, scénario, approche, badge, moniteur, appli).
* **Page Historique** pour le téléphone (dernière photo, clips, journal), à placer dans un widget Web View de Jeedom Connect.

Le plugin passe par le cloud Ezviz, comme l'application officielle, grâce à la librairie communautaire [pyezvizapi](https://pypi.org/project/pyezvizapi/). L'API Ezviz n'est pas documentée publiquement : Ezviz peut la modifier sans préavis.

## Installation

* **Depuis GitHub** : *Réglages → Système → Configuration → Mises à jour/Market → GitHub* : activer GitHub, puis *Plugins → Gestion des plugins → Ajouter un plugin*, type de source **GitHub**, ID logique `ezvizportail`, utilisateur `abcduweb`, dépôt `plugin-ezvizportail`, branche `main`.
* **Depuis un fichier zip** : télécharger le dépôt en zip, activer la source *Fichier* dans la configuration des mises à jour, puis *Ajouter un plugin* → type **Fichier**.

Ensuite : activer le plugin, installer les **dépendances** (Python 3.12 + pyezvizapi + ffmpeg, 3 à 10 minutes), saisir le compte Ezviz dans la configuration du plugin et cliquer sur **Se connecter**. Le plugin apparaît dans **Plugins → Sécurité → Ezviz Portail**.

Prérequis : Jeedom 4.4 ou plus, système **64 bits**, accès Internet.

## Documentation

* Documentation complète : [docs/fr_FR/index.md](docs/fr_FR/index.md)
* Historique des versions : [docs/fr_FR/changelog.md](docs/fr_FR/changelog.md)
* Publication sur le Market Jeedom : [MARKET.md](MARKET.md)

## Limites connues

* Parler au visiteur (audio bidirectionnel) n'est pas géré : utilisez l'application Ezviz.
* Sans capteur, l'état du portail est estimé (le HP7 ne remonte pas la position réelle).
* Le HP7 n'ouvre pas de flux RTSP local : vidéo et clips passent par le cloud Ezviz.

## Confidentialité

Aucune donnée n'est envoyée ailleurs qu'au cloud Ezviz et aux commandes de notification que vous choisissez. Mot de passe, jeton, photos, clips et journal restent sur votre Jeedom ; le mot de passe n'est jamais écrit dans les logs. Les adresses vidéo, photo et historique affichées dans l'équipement contiennent la clé API du plugin : ne les partagez pas.

## Licence

[AGPL-3.0](LICENSE) – © ABCduWeb. Projet non affilié à Ezviz ni à Hikvision.
