# Publier Ezviz Portail sur le Market Jeedom

Ce dépôt est prêt pour le Market : structure de plugin standard, `plugin_info/info.json` complet (catégorie *Sécurité*, liens documentation / changelog / issues), icône `plugin_info/ezvizportail_icon.png`, documentation et changelog en français, licence AGPL.

## Étapes

1. Se connecter sur [market.jeedom.com](https://market.jeedom.com) avec le compte développeur ABCduWeb (le créer si besoin, depuis le profil Market).
2. **Ajouter un plugin** : ID `ezvizportail`, source **GitHub**, dépôt `abcduweb/plugin-ezvizportail`, branche `main` (stable) — une branche `beta` peut servir aux versions de test.
3. Renseigner la fiche :
   * **Nom** : Ezviz Portail
   * **Catégorie** : Sécurité
   * **Prix** : gratuit, ou payant (le Market reverse les ventes ; le code reste public sous AGPL)
   * **Description courte** : reprendre celle de `info.json`
   * **Description longue** : reprendre la section *Fonctionnalités* du `README.md`
   * **Compatibilité** : Jeedom 4.4+, Debian 11/12 64 bits, Raspberry Pi 64 bits, Atlas / Luna / Smart (64 bits)
   * **Documentation** et **changelog** : liens de `info.json`
4. Ajouter 3 à 5 **captures** : page de l'équipement (sections Interphone, Capteur, Approche), page Historique sur téléphone, widgets Jeedom Connect, notification d'appel avec photo.
5. Soumettre pour validation. L'équipe Jeedom vérifie l'installation, les dépendances et la documentation avant publication.

## Avant chaque version

* Mettre à jour `docs/fr_FR/changelog.md`.
* Vérifier l'installation des dépendances sur une Debian 12 propre (`resources/install.sh`).
* Vérifier qu'aucune donnée personnelle (numéros de série, adresses IP, clés, coordonnées) n'est présente dans le dépôt.
