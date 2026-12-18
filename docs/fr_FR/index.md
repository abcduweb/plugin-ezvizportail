# Plugin Ezviz Portail

Ouvrez votre portail (ou votre porte) relié à un interphone vidéo **Ezviz HP7 / CP7** directement depuis Jeedom : bouton sur le dashboard, scénarios, application mobile (Jeedom Connect…), géolocalisation. Le plugin remonte aussi les **appels** (quelqu'un sonne), les **passages** et les **ouvertures** avec la **photo** du visiteur, et diffuse la **vidéo en direct** de la platine.

Le plugin passe par le cloud Ezviz, exactement comme l'application Ezviz. Aucun matériel supplémentaire n'est nécessaire.

> **Important** : l'API cloud d'Ezviz n'est pas documentée officiellement. Le plugin s'appuie sur la librairie communautaire *pyezvizapi*, qui reproduit l'application mobile. Ezviz peut modifier son service sans préavis ; une mise à jour des dépendances suffit en général à rétablir le fonctionnement.

## Prérequis

* Jeedom 4.4 ou plus, sur un système **64 bits** (Raspberry Pi OS 64 bits, Debian 12…).
* Un accès Internet depuis Jeedom (PyPI, GitHub, cloud Ezviz).
* Un compte Ezviz sur lequel l'interphone est déjà enregistré et fonctionne dans l'application.
* Le portail doit être relié à l'un des deux relais de l'interphone (bouton « Portail » ou « Porte » de l'application Ezviz).

## Installation

1. Installer le plugin, l'activer.
2. Dans le cadre **Dépendances** de la page de configuration, cliquer sur **Relancer**. Le plugin installe un environnement Python dédié (Python 3.12 requis par pyezvizapi ; il est téléchargé automatiquement si votre système est plus ancien). Compter 3 à 10 minutes selon la machine.
3. Renseigner l'identifiant et le mot de passe Ezviz, **Sauvegarder**, puis **Se connecter**.
   * Si Ezviz demande une vérification, un champ apparaît : recopier les caractères de l'image (CAPTCHA) ou le code reçu par e-mail / SMS.
   * La connexion n'est à refaire que si Ezviz invalide la session. Le plugin se reconnecte seul tant que c'est possible.

> Le plugin s'enregistre auprès d'Ezviz comme un nouveau terminal nommé « Hassio ». Ezviz limite le nombre de terminaux par compte ; en cas de refus, supprimez un ancien appareil connecté dans l'application Ezviz.

## Créer l'équipement

1. *Plugins → Sécurité → Ezviz Portail → Ajouter*.
2. Choisir l'objet parent, activer l'équipement.
3. **Numéro de série** : cliquer sur **Détecter** et choisir la **platine extérieure** (appareil de catégorie « platine extérieure »). C'est elle qui porte les relais, pas le moniteur intérieur. Laissé vide, le plugin détecte la platine seul s'il n'y en a qu'une sur le compte.
4. **Relais relié au portail** : *Portail (relais 1)* par défaut. Choisir *Porte (relais 2)* si votre portail est câblé sur le second relais.
5. **Durée de l'état « ouvert »** : l'interphone envoie une simple impulsion, il ne sait pas si le portail est réellement ouvert. L'état passe à 1 puis revient à 0 après ce délai.
6. Sauvegarder.

## Commandes

| Commande | Type | Rôle |
|---|---|---|
| Ouvrir | action | Impulsion sur le relais choisi (portail par défaut) |
| Prendre une photo | action | Déclenche une photo sur la platine (visible dans *Photo*) |
| Appel en cours | info binaire | 1 quand on sonne, revient à 0 après la durée choisie |
| Dernier appel | info texte | Date et heure du dernier appel |
| Personne détectée | info binaire | 1 lors d'une détection de personne par la platine |
| Dernier événement | info texte | Dernier appel, passage ou ouverture (avec badge / moniteur / appli) |
| Photo | info texte | Adresse de la dernière photo (appel, passage ou capture) |
| En ligne | info binaire | Platine joignable par le cloud Ezviz |
| Ouvrir 2e relais | action | Impulsion sur l'autre relais (porte ou portail) |
| Fermer | action | Voir ci-dessous |
| État | info binaire | 1 pendant la durée configurée après une ouverture, puis 0 |
| Dernière action | info texte | Date de la dernière ouverture / fermeture |
| Statut | info texte | `OK` ou le dernier message d'erreur |
| Approche auto | info binaire | 1 si l'ouverture automatique à l'approche est active |
| Approche auto ON / OFF | action | Active ou met en pause l'ouverture automatique |
| Distance au portail | info numérique | Dernière distance calculée (m), masquée par défaut |

### À propos de « Fermer »

Le HP7 ne propose qu'une **impulsion d'ouverture** (comme les boutons de l'application Ezviz) et ne remonte aucun état du portail. La commande *Fermer* a donc trois modes (option de l'équipement) :

* **Virtuel** (défaut) : remet seulement l'état à 0. À utiliser si votre portail se referme tout seul (fermeture automatique du moteur).
* **Impulsion (moteur en mode pas à pas)** : *Fermer* envoie la même impulsion que *Ouvrir* ; le moteur inverse son mouvement à chaque impulsion. L'état reste à 1 après *Ouvrir* et à 0 après *Fermer* : c'est une **position estimée**, car le moteur ne renvoie rien. Si le portail est manœuvré par la télécommande, cette position peut être fausse ; une commande de plus remet tout d'aplomb.
* **Envoyer la commande de verrouillage** : envoie la commande de verrouillage Ezviz. *Expérimental, non vérifié sur HP7.*

Si votre portail ne se referme pas seul et que le moteur n'est pas en pas à pas, la fermeture doit être assurée par la motorisation (fermeture automatique ou télécommande) ou par un second actionneur.

## Commande vocale (Google Home)

Avec le plugin officiel **Google Smarthome** : cochez *Transmettre* sur l'équipement, type **Portail**, puis synchronisez. « Ok Google, ouvre le portail » appelle *Ouvrir*, « Ok Google, ferme le portail » appelle *Fermer* (mode *Impulsion* recommandé pour un moteur pas à pas).

## Ouverture automatique à l'approche (version 1.2)

Le plugin peut ouvrir le portail quand vous rentrez et le refermer derrière vous quand vous partez, à partir de la position envoyée par votre téléphone (commande *Position* de Jeedom Connect, ou toute commande info « latitude,longitude »). Section *Ouverture automatique à l'approche* de l'équipement :

* **Commande(s) de position** : une par personne, séparées par `&&`.
* **Position du portail** : latitude et longitude. Le bouton ⌖ reprend la position actuelle du premier téléphone : utilisez-le debout devant le portail, le téléphone ayant envoyé sa position.
* **Distance d'ouverture** (50 m par défaut, de 15 à 500 m).
* **Armement** (150 m par défaut) : le retour n'ouvre le portail que si la personne s'est d'abord éloignée au-delà de cette distance. Les sauts du GPS quand on est à la maison n'ouvrent donc rien.
* **Fermeture au départ** : quand la personne quitte la zone (distance d'ouverture + 15 m, confirmée par deux relevés ou un relevé franchement plus loin), le portail est refermé s'il est ouvert depuis moins de 10 min (réglable) et s'il n'a pas été ouvert par l'arrivée automatique. Nécessite le mode *Impulsion* ou *Verrouillage* de la commande *Fermer*.
* **Seulement en véhicule ou à vélo** : ignore les arrivées et départs à pied quand le téléphone indique l'activité.
* **Notification** : commande(s) message prévenues à chaque ouverture ou fermeture automatique.

Les commandes *Approche auto ON / OFF* mettent l'automatisme en pause (vacances, invités…). Le suivi (distance, zone, armement) est affiché dans la page de l'équipement et détaillé dans le log du plugin.

Conseils :

* Dans Jeedom Connect, ajoutez une zone de géorepérage centrée sur le portail : le téléphone envoie alors sa position en passant à proximité, même quand il bouge peu.
* La position est **estimée** en mode pas à pas (le HP7 ne remonte pas l'état réel). Une manœuvre à la télécommande fausse cette position : un capteur d'ouverture sur le portail, lu dans un scénario qui met à jour *État*, rend l'automatisme fiable.
* Le GPS d'un téléphone a une précision de 5 à 20 m dehors. En dessous de 30 m, l'ouverture peut se faire tardivement.

## Utilisation dans un scénario

* Ouvrir sur un autre déclencheur : bloc **Action** → commande `[Maison][Portail][Ouvrir]`.
* Éviter les ouvertures répétées : tester `#[Maison][Portail][État]#` == 0 avant d'ouvrir.

> Sécurité : n'ouvrez automatiquement le portail qu'avec une géolocalisation fiable et pensez à un garde-fou (heure, présence confirmée, notification).

## Dépannage

| Symptôme | Piste |
|---|---|
| Dépendances en erreur | Consulter le log `ezvizportail_update`. Système 32 bits non supporté ; vérifier l'accès à pypi.org et github.com. |
| « Identifiant ou mot de passe incorrect » | Se connecter une fois dans l'application Ezviz pour vérifier le compte ; certains comptes sont créés par téléphone (utiliser le numéro tel que saisi dans l'application). |
| « Terminal limit » | Supprimer un appareil connecté dans l'application Ezviz. |
| Erreur 400 « device feature not registered » | Vérifier d'abord que l'équipement cible la **platine extérieure** et non le moniteur intérieur. Cette erreur a été signalée sur d'autres interphones Ezviz (HPD7) : si elle persiste, le modèle n'est pas pris en charge par l'API. |
| L'ouverture ne déclenche rien | Vérifier que le bouton « Portail » (ou « Porte ») de l'application Ezviz ouvre bien le portail ; essayer l'autre relais. |
| « Session expirée » | Cliquer sur **Se connecter** dans la configuration du plugin. |

Les journaux se trouvent dans *Analyse → Logs → ezvizportail* (passer en niveau `debug` pour plus de détails).


## Démon : appels, photos et vidéo (version 1.1)

Le plugin lance un **démon** (cadre *Démon* de la page du plugin). Il garde une seule session Ezviz pour tout le plugin et :

* reçoit les **notifications push** Ezviz : l'appel arrive dans Jeedom en quelques secondes ;
* relit l'historique Ezviz régulièrement (toutes les 60 s avec le push, 20 s sans) pour ne rien manquer ;
* télécharge la photo de chaque événement et, à défaut, prend une photo au moment de l'appel ;
* diffuse la vidéo de la platine à la demande.

Les notifications push nécessitent une connexion « profil mobile » : après la mise à jour, cliquez une fois sur **Se connecter** dans la configuration du plugin (Ezviz peut redemander un code). L'état des notifications est affiché dans la configuration.

### Notification quand on sonne

Dans l'équipement, section *Appels et notifications* : choisissez une ou plusieurs commandes message (notification Jeedom Connect, Telegram…), séparées par `&&` : `#[Maison][Téléphone A][Interphone]# && #[Maison][Téléphone B][Interphone]#`. La photo du visiteur est jointe. Tags du message : `#heure#`, `#date#`, `#evenement#`, `#equipement#`.

Avec Jeedom Connect, le titre `title Portail | gotoWidgetId 123` ouvre directement le widget caméra (123) quand on touche la notification.

### Vidéo en direct

Le HP7 n'ouvre pas de flux RTSP local : la vidéo passe par le **cloud Ezviz**, comme dans l'application. La page de l'équipement affiche les adresses à utiliser :

* **Flux vidéo** (MPEG-TS) : widget *Caméra* de Jeedom Connect (champ *URL flux*, cocher *Flux vidéo optimisé (go2rtc)* pour l'accès hors du domicile), VLC ;
* **Photo / snapshot** : champ *URL SnapShot* de Jeedom Connect ;
* **Flux MJPEG** : navigateur, design Jeedom.

Ces adresses contiennent la clé API du plugin : ne les partagez pas. Le flux s'arrête quinze secondes après le départ du dernier spectateur, et au plus tard après la durée maximale réglée dans la configuration (5 minutes par défaut).

### Ce qui n'est pas possible

**Parler au visiteur** (audio bidirectionnel) n'est pas géré : ni Jeedom ni Jeedom Connect ne savent relayer l'audio d'un interphone Ezviz par le cloud. Gardez l'application Ezviz pour converser ; Jeedom vous prévient, montre le visiteur et ouvre le portail.

### État du portail en mode pas à pas

Une ouverture faite hors de Jeedom (badge, moniteur intérieur, application Ezviz) est détectée dans l'historique Ezviz : la position estimée du portail est alors inversée. Les ouvertures lancées par Jeedom ne sont pas comptées deux fois.
