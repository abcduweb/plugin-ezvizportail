# Plugin Ezviz Portail

Pilotez depuis Jeedom le portail (ou la porte) relié à un interphone vidéo **Ezviz HP7 / CP7**. Le plugin fait tout ce que fait l'application Ezviz côté portail, et ajoute ce qu'elle ne sait pas faire :

* **ouvrir et fermer** le portail depuis le dashboard, les scénarios, Jeedom Connect ou la voix (Google Home) ;
* recevoir les **appels** (quelqu'un sonne) en temps réel, avec la **photo** du visiteur et un **clip vidéo** ;
* regarder la **vidéo en direct** de la platine ;
* **ouvrir automatiquement** le portail quand vous rentrez et le **refermer** derrière vous ;
* être alerté si le portail **reste ouvert** ;
* suivre un **journal** de tout ce qui s'est passé : ouvertures, fermetures, sonneries, clips.

Le plugin passe par le cloud Ezviz, comme l'application. Aucun matériel supplémentaire n'est nécessaire ; un **capteur d'ouverture** sur le portail est recommandé pour fiabiliser l'état et les automatismes.

> **Important** : l'API cloud d'Ezviz n'est pas documentée officiellement. Le plugin s'appuie sur la librairie communautaire *pyezvizapi*, qui reproduit l'application mobile. Ezviz peut modifier son service sans préavis ; une mise à jour des dépendances suffit en général à rétablir le fonctionnement.

## Sommaire

1. [Prérequis](#prérequis)
2. [Installation et connexion du compte Ezviz](#installation-et-connexion-du-compte-ezviz)
3. [Créer l'équipement](#créer-léquipement)
4. [Commandes](#commandes)
5. [Ouvrir, fermer : modes et état du portail](#ouvrir-fermer--modes-et-état-du-portail)
6. [Capteur d'ouverture](#capteur-douverture)
7. [Appels, notifications et mode absence](#appels-notifications-et-mode-absence)
8. [Photos, vidéo en direct et clips](#photos-vidéo-en-direct-et-clips)
9. [Journal et page Historique](#journal-et-page-historique)
10. [Portail resté ouvert](#portail-resté-ouvert)
11. [Ouverture automatique à l'approche](#ouverture-automatique-à-lapproche)
12. [Jeedom Connect](#jeedom-connect)
13. [Commande vocale (Google Home)](#commande-vocale-google-home)
14. [Scénarios](#scénarios)
15. [Configuration du plugin et démon](#configuration-du-plugin-et-démon)
16. [Limites connues](#limites-connues)
17. [Dépannage](#dépannage)
18. [Confidentialité et sécurité](#confidentialité-et-sécurité)

## Prérequis

* Jeedom 4.4 ou plus, sur un système **64 bits** (Raspberry Pi OS 64 bits, Debian 12…).
* Un accès Internet depuis Jeedom (PyPI, GitHub, cloud Ezviz).
* Un compte Ezviz sur lequel l'interphone est déjà enregistré et fonctionne dans l'application.
* Le portail relié à l'un des deux relais de l'interphone (bouton « Portail » ou « Porte » de l'application Ezviz).
* `ffmpeg` pour la vidéo et les clips (installé avec les dépendances).

## Installation et connexion du compte Ezviz

1. Installer le plugin (Market, GitHub ou fichier zip), l'activer. Il se trouve ensuite dans **Plugins → Sécurité → Ezviz Portail**.
2. Dans le cadre **Dépendances** de la page de configuration, cliquer sur **Relancer**. Le plugin installe un environnement Python dédié (Python 3.12 requis par pyezvizapi ; il est téléchargé automatiquement si votre système est plus ancien) et `ffmpeg`. Compter 3 à 10 minutes selon la machine.
3. Renseigner l'identifiant et le mot de passe Ezviz, **Sauvegarder**, puis **Se connecter**.
   * Si Ezviz demande une vérification, un champ apparaît : recopier les caractères de l'image (CAPTCHA) ou le code reçu par e-mail / SMS.
   * La connexion utilise le « profil mobile » d'Ezviz, nécessaire aux notifications instantanées. Si Ezviz le refuse, le plugin se replie sur la connexion classique et le signale dans le log.
   * La connexion n'est à refaire que si Ezviz invalide la session.
4. Le démon démarre seul (cadre **Démon**).

> Le plugin s'enregistre auprès d'Ezviz comme un nouveau terminal. Ezviz limite le nombre de terminaux par compte ; en cas de refus (« Terminal limit »), supprimez un ancien appareil connecté dans l'application Ezviz.

## Créer l'équipement

1. *Plugins → Sécurité → Ezviz Portail → Ajouter*.
2. Choisir l'objet parent, activer l'équipement.
3. **Numéro de série** : cliquer sur **Détecter** et choisir la **platine extérieure**. C'est elle qui porte les relais, pas le moniteur intérieur. Laissé vide, le plugin détecte la platine seul s'il n'y en a qu'une sur le compte.
4. **Relais relié au portail** : *Portail (relais 1)* par défaut ; *Porte (relais 2)* si votre portail est câblé sur le second relais.
5. **Commande « Fermer »** : voir [Ouvrir, fermer](#ouvrir-fermer--modes-et-état-du-portail).
6. Sauvegarder. Les autres sections sont facultatives et décrites plus bas.

## Commandes

| Commande | Type | Rôle |
|---|---|---|
| Ouvrir | action | Ouvre le portail (impulsion sur le relais choisi). Avec un capteur et un moteur pas à pas : ne fait rien si le portail est déjà ouvert |
| Fermer | action | Ferme le portail selon le mode choisi. Avec un capteur : ne fait rien si le portail est déjà fermé |
| Impulsion | action | Envoie toujours l'impulsion, quel que soit l'état connu (dépannage) |
| Ouvrir 2e relais | action | Impulsion sur l'autre relais (porte ou portail) |
| État | info binaire | 1 = ouvert. Suit le capteur s'il y en a un, sinon position estimée |
| Ouvert depuis | info numérique | Minutes depuis l'ouverture (masquée par défaut) |
| Dernière action | info texte | Dernière ouverture / fermeture et son origine |
| Statut | info texte | `OK` ou le dernier message d'erreur |
| Appel en cours | info binaire | 1 quand on sonne, revient à 0 après la durée choisie |
| Dernier appel | info texte | Date et heure du dernier appel |
| Personne détectée | info binaire | 1 lors d'une détection de personne par la platine |
| Dernier événement | info texte | Dernier appel, passage ou ouverture (badge / moniteur / appli) |
| Photo | info texte | Adresse de la dernière photo (masquée par défaut) |
| Prendre une photo | action | Déclenche une photo sur la platine |
| Dernier clip | info texte | Adresse du dernier clip vidéo (masquée par défaut) |
| Enregistrer un clip | action | Enregistre tout de suite un clip de la durée réglée |
| Journal | info texte | Dernière ligne du journal |
| En ligne | info binaire | Platine joignable par le cloud Ezviz |
| Approche auto | info binaire | 1 si l'ouverture automatique à l'approche est active |
| Approche auto ON / OFF | action | Active ou met en pause l'ouverture automatique |
| Distance au portail | info numérique | Dernière distance calculée (m), masquée par défaut |

## Ouvrir, fermer : modes et état du portail

Le HP7 ne propose qu'une **impulsion d'ouverture** (comme les boutons de l'application Ezviz) et ne remonte pas l'état du portail. La commande *Fermer* a trois modes :

* **Virtuel** (défaut) : remet seulement l'état à 0. Pour un portail qui se referme tout seul (fermeture automatique du moteur). L'état repasse à 0 après la **durée de l'état « ouvert »**.
* **Impulsion (moteur en mode pas à pas)** : *Fermer* envoie la même impulsion que *Ouvrir* ; le moteur inverse son mouvement à chaque impulsion.
* **Envoyer la commande de verrouillage** : commande de verrouillage Ezviz. *Expérimental, non vérifié sur HP7.*

Sans capteur, l'état est une **position estimée** : il passe à 1 à l'ouverture, à 0 à la fermeture, et s'inverse quand une ouverture est faite hors de Jeedom (badge, moniteur intérieur, application Ezviz), détectée dans l'historique Ezviz. Une manœuvre à la **télécommande du moteur** n'est pas vue par l'interphone et fausse cette estimation : c'est la raison d'être du [capteur d'ouverture](#capteur-douverture).

## Capteur d'ouverture

Un capteur posé sur le portail (contact magnétique Zigbee, Z-Wave…) donne l'**état réel**. Section *Capteur d'ouverture* de l'équipement :

* **Commande du capteur** : la commande info binaire du capteur.
* **Le capteur vaut 1 quand le portail est** : *fermé* pour un contact magnétique classique (aimant en face = 1), *ouvert* sinon.
* **Anti-rebond** (3 s par défaut, 0 à 30 s) : un changement n'est retenu que s'il dure ce temps. Sur un portail coulissant, l'aimant peut passer plusieurs fois devant le capteur.

Avec un capteur :

* l'**État** suit le capteur ;
* en mode pas à pas, **Ouvrir** ne fait rien si le portail est déjà ouvert et **Fermer** ne fait rien s'il est déjà fermé : une impulsion à contretemps ne peut plus inverser le mouvement ;
* la commande **Impulsion** reste disponible pour forcer une impulsion ;
* la **refermeture après une arrivée** devient possible ;
* chaque ouverture et fermeture vue par le capteur est inscrite au journal.

Conseil de pose : capteur sur le pilier côté fermeture, aimant sur le portail, alignés quand le portail est fermé. Préférez un modèle prévu pour l'extérieur (IP55 ou plus) ou un capteur sous boîtier étanche, et un relais Zigbee (prise connectée) près du portail si la portée est juste.

## Appels, notifications et mode absence

### Notification quand on sonne

Section *Appels et notifications* :

* **Commande de notification** : une ou plusieurs commandes message (Jeedom Connect, Telegram…), séparées par `&&`. Le bouton de liste ajoute une commande à la liste.
* **Titre** et **Message** : tags `#heure#`, `#date#`, `#evenement#`, `#equipement#`. Avec Jeedom Connect, le titre `title Portail | gotoWidgetId 123` ouvre le widget 123 quand on touche la notification.
* **Joindre la photo** : la photo du visiteur est jointe à la notification.
* **Notifier aussi les détections de personne**.
* **Durée de l'appel** : temps pendant lequel *Appel en cours* reste à 1.

### Mode absence

Section *Absence* :

* **Commande(s) de présence** : commandes info valant 1 quand quelqu'un est à la maison (zone de géolocalisation Jeedom Connect, plugin de présence…), séparées par `&&`. Si **aucune** ne vaut 1 quand on sonne, l'appel est traité « en absence ».
* **Notification en cas d'absence** : commande(s) prévenue(s) en plus de la notification normale (canal prioritaire, autre personne…). Laissée vide, ce sont les commandes de notification d'appel qui reçoivent le message d'absence.
* **Message d'absence** : mêmes tags que le message d'appel.

En absence, le journal le précise et, selon le réglage des clips, vous êtes prévenu quand le clip de la sonnerie est prêt.

## Photos, vidéo en direct et clips

Le **démon** du plugin garde une seule session Ezviz et :

* reçoit les **notifications push** Ezviz : l'appel arrive dans Jeedom en quelques secondes ;
* relit l'historique Ezviz régulièrement (toutes les 60 s avec le push, 20 s sans) pour ne rien manquer ;
* télécharge la photo de chaque événement et, à défaut, prend une photo au moment de l'appel ;
* diffuse la vidéo de la platine à la demande ;
* enregistre un **clip** à chaque sonnerie.

### Vidéo en direct

Le HP7 n'ouvre pas de flux RTSP local : la vidéo passe par le **cloud Ezviz**, comme dans l'application. La page de l'équipement affiche un aperçu (boutons *Prendre une photo* et *Vidéo en direct*) et les adresses à utiliser :

* **Flux vidéo** (MPEG-TS, H.264) : widget *Caméra* de Jeedom Connect (champ *URL flux* ; cochez *Flux vidéo optimisé (go2rtc)* pour l'accès hors du domicile), VLC ;
* **Photo / snapshot** : champ *URL SnapShot* de Jeedom Connect ;
* **Flux MJPEG** : navigateur, design Jeedom ;
* **Page Historique** : voir plus bas.

Le flux s'arrête quinze secondes après le départ du dernier spectateur, et au plus tard après la durée maximale réglée dans la configuration du plugin (5 minutes par défaut).

### Clips vidéo des sonneries

Section *Clips vidéo* :

* **Durée du clip à chaque sonnerie** (15 s par défaut, 0 = désactivé, 60 s maximum). L'enregistrement démarre dès que l'appel arrive dans Jeedom.
* **Nombre de clips conservés** (20 par défaut) : les plus anciens sont supprimés.
* **Prévenir quand le clip est prêt** : seulement en cas d'absence (défaut), toujours ou jamais.

Les clips sont des fichiers MP4 (vidéo seule) rangés dans `plugins/ezvizportail/data/clips`. Ils sont lisibles dans la page de l'équipement et dans la page Historique. La commande **Enregistrer un clip** en enregistre un à la demande (scénario, bouton).

> Le clip ne contient que ce qui se passe **après** l'arrivée de l'appel dans Jeedom : avec les notifications push actives, quelques secondes après la sonnerie ; sans elles, jusqu'à la minute suivante. L'ouverture du flux cloud prend 2 à 5 s. Pendant qu'on décroche dans l'application Ezviz, la platine peut refuser un second flux : le clip est alors signalé « non enregistré » dans le journal.

## Journal et page Historique

Le plugin tient un **journal** par équipement (300 dernières lignes) :

* ouvertures et fermetures, avec leur **origine** : utilisateur Jeedom, scénario, approche automatique (avec le nom de la personne), départ automatique, refermeture automatique, badge, moniteur ou application Ezviz ;
* changements d'état vus par le capteur ;
* sonneries (en précisant l'absence), clips, alertes « portail resté ouvert » ;
* mises en pause / reprises de l'approche automatique, ouvertures automatiques refusées (hors plage, condition), erreurs.

Les dernières lignes s'affichent dans la page de l'équipement ; la commande *Journal* donne la plus récente.

La **page Historique** (`plugins/ezvizportail/core/php/history.php?eq=ID`) regroupe la dernière photo, les clips (lecture directe) et le journal. Elle est pensée pour le téléphone, en thème clair ou sombre. Son adresse avec clé API figure dans le tableau des adresses de l'équipement : utilisez-la dans un widget **Web View** de Jeedom Connect.

## Portail resté ouvert

Section *Portail resté ouvert* :

* **Alerter après** X minutes (0 = jamais) ;
* **Répéter toutes les** Y minutes (0 = une seule alerte par ouverture) ;
* **Notification d'alerte** : commande(s) message ; vide = commandes de l'approche automatique, sinon celles de l'appel.

La vérification se fait chaque minute (tâche *cron* du plugin). L'alerte est aussi inscrite au journal. Avec Jeedom Connect, ajoutez à cette notification une action « Fermer le portail » pour refermer depuis la notification.

## Ouverture automatique à l'approche

Le plugin ouvre le portail quand vous rentrez et peut le refermer derrière vous quand vous partez, à partir de la position envoyée par votre téléphone (commande *Position* de Jeedom Connect, ou toute commande info « latitude,longitude »). Section *Ouverture automatique à l'approche* :

* **Activer**.
* **Commande(s) de position** : une par personne, séparées par `&&`. Chaque personne est suivie séparément.
* **Position du portail** : latitude et longitude. Le bouton ⌖ reprend la position actuelle du premier téléphone : utilisez-le debout devant le portail.
* **Distance d'ouverture** (50 m par défaut, de 15 à 500 m).
* **Armement** (150 m par défaut) : le retour n'ouvre le portail que si la personne s'est d'abord éloignée au-delà de cette distance. Les sauts du GPS à la maison n'ouvrent donc rien.
* **Fermeture au départ** : quand la personne quitte la zone (distance d'ouverture + 15 m, confirmée par deux relevés ou un relevé franchement plus loin), le portail est refermé s'il est ouvert depuis moins de 10 min (réglable) et s'il n'a pas été ouvert par l'arrivée automatique. Nécessite le mode *Impulsion* ou *Verrouillage*.
* **Seulement en véhicule ou à vélo** : ignore les arrivées et départs à pied quand le téléphone indique l'activité.
* **Plage horaire** : ouverture automatique seulement entre deux heures, par exemple `06:30-22:30` (une plage de nuit comme `22:00-06:00` est acceptée).
* **Condition** : expression Jeedom qui doit être vraie, par exemple `#[Maison][Alarme][Statut]# == 0` (pas d'ouverture alarme armée) ou `#njour# != 0` (pas le dimanche).
* **Refermer après une arrivée** : referme le portail X minutes après une ouverture automatique à l'arrivée (0 = jamais). **Capteur obligatoire** : sans lui, le plugin ne sait pas si le portail est encore ouvert et n'envoie rien.
* **Notification** : commande(s) message prévenues à chaque ouverture ou fermeture automatique, et quand une ouverture est refusée (hors plage, condition).

Les commandes *Approche auto ON / OFF* mettent l'automatisme en pause (vacances, invités…). Le suivi (distance, zone, armement) est affiché dans la page de l'équipement, détaillé dans le log et résumé dans le journal.

Conseils :

* Dans Jeedom Connect, ajoutez une zone de géorepérage centrée sur le portail : le téléphone envoie alors sa position en passant à proximité.
* Le GPS d'un téléphone a une précision de 5 à 20 m dehors. En dessous de 30 m, l'ouverture peut se faire tardivement.
* Les dispositifs de sécurité du moteur (cellules photoélectriques) restent indispensables pour toute fermeture automatique.

## Jeedom Connect

* **Widget Portail** : widget *Portail coulissant* avec *État*, *Ouvrir* et *Fermer*.
* **Widget Interphone** : widget *Caméra* avec les adresses *Flux vidéo* et *Photo / snapshot* de l'équipement.
* **Interrupteur Approche auto** : widget *Générique switch* avec *Approche auto ON / OFF* et *Approche auto*.
* **Historique** : widget *Web View* avec l'adresse de la page Historique.
* **Notification d'appel** : créez dans *Notifications* de chaque appareil une notification (canal prioritaire, « Mettre à jour l'existante ») avec des actions : *Ouvrir le portail* (`Ouvrir`), *Ouvrir la porte* (`Ouvrir 2e relais`), *Nouvelle photo* (`Prendre une photo`). Indiquez ces notifications dans *Commande de notification*, séparées par `&&`.

## Commande vocale (Google Home)

Avec le plugin officiel **Google Smarthome** : cochez *Transmettre* sur l'équipement, type **Portail**, puis synchronisez. « Ok Google, ouvre le portail » appelle *Ouvrir*, « Ok Google, ferme le portail » appelle *Fermer* (mode *Impulsion* recommandé pour un moteur pas à pas).

## Scénarios

* Ouvrir : bloc **Action** → `[Maison][Portail][Ouvrir]`. Avec un capteur, inutile de tester l'état : *Ouvrir* ne fait rien sur un portail déjà ouvert.
* Sans capteur, tester `#[Maison][Portail][État]# == 0` avant d'ouvrir.
* Déclencheurs utiles : `#[Maison][Portail][Appel en cours]# == 1`, `#[Maison][Portail][Personne détectée]# == 1`, `#[Maison][Portail][Ouvert depuis]# > 15`.
* Pause de l'approche automatique pendant les vacances : `[Maison][Portail][Approche auto OFF]`.

## Configuration du plugin et démon

Page de configuration du plugin :

* **Compte Ezviz** : identifiant, mot de passe, serveur API, canal et contact de vérification, méthode de connexion, boutons *Se connecter* / *Déconnecter*.
* **Démon, appels et vidéo** : notifications push (et leur état), intervalle de relecture de l'historique avec et sans push, durée maximale d'un flux vidéo, port local du démon.

Le démon écoute uniquement sur `127.0.0.1`. Il est relancé automatiquement par Jeedom et après chaque connexion du compte.

## Limites connues

* **Parler au visiteur** (audio bidirectionnel) n'est pas géré : gardez l'application Ezviz pour converser.
* Pas de flux RTSP local sur le HP7 : vidéo et clips passent par le cloud Ezviz.
* Sans capteur, l'état du portail est estimé.
* La gestion des badges et des codes de la platine reste dans l'application Ezviz.

## Dépannage

| Symptôme | Piste |
|---|---|
| Dépendances en erreur | Consulter le log `ezvizportail_update`. Système 32 bits non supporté ; vérifier l'accès à pypi.org et github.com. |
| « Identifiant ou mot de passe incorrect » | Se connecter une fois dans l'application Ezviz pour vérifier le compte ; certains comptes sont créés par téléphone (utiliser le numéro tel que saisi dans l'application). |
| « Terminal limit » | Supprimer un appareil connecté dans l'application Ezviz. |
| Erreur 400 « device feature not registered » | Vérifier que l'équipement cible la **platine extérieure** et non le moniteur intérieur. |
| L'ouverture ne déclenche rien | Vérifier que le bouton « Portail » (ou « Porte ») de l'application Ezviz ouvre bien le portail ; essayer l'autre relais. Avec un capteur : regarder *Statut* (« déjà ouvert ») et utiliser *Impulsion*. |
| « Session expirée » | Cliquer sur **Se connecter** dans la configuration du plugin. |
| Notifications d'appel en retard | Les notifications push sont inactives : cliquer sur **Se connecter** (profil mobile). |
| Pas de clip | Vérifier la durée des clips, l'état du démon et le journal (« Clip non enregistré » + raison). |
| L'approche n'ouvre pas | Voir la section *Suivi* de l'équipement et le journal : armement, plage horaire, condition, pause, activité. |

Les journaux se trouvent dans *Analyse → Logs* : `ezvizportail` (plugin), `ezvizportail_daemon` (démon), `ezvizportail_update` (dépendances). Passer en niveau `debug` pour plus de détails.

## Confidentialité et sécurité

* Le mot de passe Ezviz est stocké dans la configuration de Jeedom et n'apparaît jamais dans les logs.
* Les adresses de flux, de photo et de la page Historique contiennent la **clé API du plugin** : ne les partagez pas. Vous pouvez régénérer cette clé dans *Réglages → Système → Configuration → API*.
* Photos et clips restent sur votre Jeedom (dossier du plugin) ; ils ne sont envoyés qu'aux commandes de notification que vous choisissez.
* Toute automatisation du portail doit s'appuyer sur les sécurités du moteur (cellules, détection d'obstacle).
