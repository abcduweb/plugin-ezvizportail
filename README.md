# Ezviz Portail – plugin Jeedom

Plugin Jeedom pour les interphones vidéo **Ezviz HP7 / CP7** (platine extérieure + moniteur intérieur) :

* ouverture du **portail** et de la **porte** (les deux relais de l'interphone) depuis Jeedom : dashboard, scénarios, Jeedom Connect, Google Home… ;
* mode **pas à pas** : « Fermer » envoie une impulsion, avec position estimée du portail ;
* **appels entrants** (quelqu'un sonne) en temps réel par les notifications push Ezviz, avec la **photo du visiteur** ;
* **notification** à l'appel (Jeedom Connect, Telegram…) avec la photo jointe ;
* **vidéo en direct** de la platine (flux cloud Ezviz) en MPEG-TS (Jeedom Connect, VLC, go2rtc) et en MJPEG (navigateur) ;
* **historique** : détection de personne, ouvertures par badge / moniteur / application, état « en ligne » ;
* **ouverture automatique à l'approche** : le portail s'ouvre quand vous rentrez (50 m par défaut) et se referme derrière vous quand vous partez, à partir de la position du téléphone (Jeedom Connect…), avec garde-fous et pause.

Le plugin passe par le cloud Ezviz, comme l'application officielle, grâce à la librairie communautaire [pyezvizapi](https://pypi.org/project/pyezvizapi/). L'API Ezviz n'est pas documentée publiquement : Ezviz peut la modifier sans préavis.

## Installation

Le plugin n'est pas (encore) sur le Market Jeedom. Deux possibilités :

* **Depuis GitHub** : *Réglages → Système → Configuration → Mises à jour/Market → GitHub* : activer GitHub, puis *Plugins → Gestion des plugins → Ajouter un plugin*, type de source **GitHub**, ID logique `ezvizportail`, utilisateur `abcduweb`, dépôt `plugin-ezvizportail`, branche `main`.
* **Depuis un fichier zip** : télécharger le dépôt en zip, activer la source *Fichier* dans la configuration des mises à jour, puis *Ajouter un plugin* → type **Fichier**.

Ensuite : activer le plugin, installer les **dépendances** (Python 3.12 + pyezvizapi + ffmpeg, 3 à 10 minutes), saisir le compte Ezviz dans la configuration du plugin et cliquer sur **Se connecter**.

Le plugin apparaît dans **Plugins → Sécurité → Ezviz Portail**.

Prérequis : Jeedom 4.4 ou plus, système **64 bits**, accès Internet.

## Documentation

Documentation complète : [docs/fr_FR/index.md](docs/fr_FR/index.md) · Historique : [docs/fr_FR/changelog.md](docs/fr_FR/changelog.md)

## Limites connues

* Parler au visiteur (audio bidirectionnel) n'est pas géré : utilisez l'application Ezviz.
* Le HP7 ne remonte pas la position réelle du portail : l'état est une estimation (un capteur d'ouverture sur le portail reste la solution fiable).
* Le HP7 n'ouvre pas de flux RTSP local : la vidéo passe par le cloud Ezviz.

## Confidentialité

Aucune donnée n'est envoyée ailleurs qu'au cloud Ezviz. Le mot de passe et le jeton de session restent dans la configuration de votre Jeedom ; le mot de passe n'est jamais écrit dans les logs. Les adresses vidéo/photo affichées dans l'équipement contiennent la clé API du plugin : ne les partagez pas.

## Licence

[AGPL-3.0](LICENSE) – © ABCduWeb. Projet non affilié à Ezviz ni à Hikvision.
