# Komi — le boîtier (Waveshare ESP32-S3 AMOLED 1,75")

Le boîtier, c'est le **corps** : le visage, les oreilles et la voix. Le **cerveau**, lui, tourne sur ton serveur (`relay.php` sur ton hébergement), qui interroge Claude avec le modèle le moins cher.

## 1. Mettre à jour le serveur (une seule fois)

1. Pose `relay.php` sur ton hébergement. Renomme `relay-config.exemple.php` en `relay-config.php`, à côté, et mets-y tes clés : `$ANTHROPIC_KEY`, `$AZURE_KEY`, `$AZURE_REGION`, `$PHRASE_SECRETE` (et `$PRIM_KEY`, Spotify… si tu t'en sers). Aux mises à jour suivantes, remplace seulement `relay.php` : tes clés restent dans `relay-config.php`.
2. Dans `relay-config.php`, remplis **`$CODE_APPAREIL`** avec un code d'au moins 12 caractères. La page de réglages du boîtier peut t'en créer un avec le bouton « Créer ».
3. **`$AZURE_KEY` est indispensable** pour que le boîtier comprenne ta voix. Elle sert aussi pour qu'il parle. Pour l'obtenir : portal.azure.com → Créer une ressource → « Speech » → offre gratuite F0. La clé et la région se trouvent dans « Clés et point de terminaison ».

## 2. Installer le programme (une seule fois, avec un câble)

Il faut un ordinateur avec **Chrome** ou **Edge** (pas Safari ni Firefox) et un câble USB-C **qui transfère des données** (certains câbles ne font que charger).

**Le plus simple : l'installateur en un clic**

1. Mets le dossier `installer/` du site en ligne (il contient déjà `komi-complet.bin`), puis ouvre `https://ton-site.fr/installer/`.
2. Branche la carte, clique sur **Installer Komi**, choisis le port (souvent « USB JTAG/serial debug unit »), puis confirme.
3. Attends 100 % (environ 1 minute). La carte redémarre toute seule.

**Sinon, à la main**

1. Ouvre https://espressif.github.io/esptool-js/ dans Chrome, clique sur **Connect** et choisis le port.
2. Dans « Flash Address », mets **0x0** et choisis **`komi-complet.bin`**.
3. Clique sur **Program**, attends 100 %, puis débranche et rebranche la carte.

**Si la carte n'apparaît pas** : débranche-la, maintiens le bouton **BOOT**, rebranche-la, puis relâche. Essaie un autre câble ou un autre port USB.

> `komi-complet.bin` sert **uniquement** à la toute première installation (au câble). Pour les mises à jour, c'est `komi-maj.bin`, sans câble.

### Les mises à jour suivantes (sans câble)

1. Ouvre **http://komi.local** sur le même Wi-Fi (identifiant `komi`, code à 6 chiffres affiché sur l'écran).
2. Tout en bas, dans **Mise à jour**, choisis **`komi-maj.bin`** et envoie-le.
3. Attends la fin : Komi redémarre et montre « Quoi de neuf ? ». En cas de problème, il garde l'ancienne version.

## 3. Premier démarrage

1. L'écran affiche un **QR code**. Scanne-le avec l'appareil photo du téléphone pour rejoindre le Wi-Fi « Komi-XXXX ».
2. La page de réglages s'ouvre toute seule. Sinon, va sur `192.168.4.1`.
3. Dans **Wi-Fi**, ajoute ta box **et** le partage de connexion de ton téléphone. Le boîtier prendra tout seul celui qui est disponible (seulement en 2,4 GHz).
4. Une fois connecté, l'écran montre son adresse et un code à 6 chiffres.

## 4. Brancher le cerveau

Ouvre **http://komi.local** (ou l'adresse affichée), avec l'identifiant `komi` et le code à 6 chiffres. Ensuite :

1. Dans « Adresse du relais », mets l'adresse de ton relais, par exemple `https://ton-site.fr/relay.php`.
2. Dans « Code appareil », mets le même code que `$CODE_APPAREIL`.
3. Clique sur **Enregistrer**, puis sur **Tester**. Chaque ligne doit afficher ✓.

## 5. Les gestes

| Geste | Effet |
|---|---|
| Toucher le visage (ou le bouton BOOT) | Il t'écoute. Parle, puis tais-toi : il comprend tout seul que tu as fini. |
| Toucher pendant qu'il parle | Il se tait et t'écoute. |
| Appui long sur le visage | Câlin 😍 |
| Fiche ouverte : glisser vers le haut ou vers le bas | Faire défiler le contenu. |
| Fiche ouverte : tirer vers le bas | Fermer la fiche. |
| Plusieurs pages (petits points en bas) : glisser sur le côté | Page suivante. |
| Après avoir fermé : glisser vers le haut | Revoir la dernière fiche. |
| Quiz : toucher une réponse | Répondre. |
| Petit visage au-dessus d'une fiche : le toucher | Poser une autre question. |
| Glisser sur le visage | La grille de toutes les applis, comme une montre |
| Secouer le boîtier | Il réagit 😮 |

Les infos n'apparaissent **que quand tu les demandes**, par exemple :

- « c'est quoi un trou noir ? »
- « prochain métro à Hôtel de Ville vers Saint-Paul »
- « la météo de demain »
- « les infos du jour »
- « fais-moi un quiz »
- « quelle heure est-il ? »
- « tes infos »
- « mets un minuteur de 10 minutes »

**Boutons** : **BOOT** — appui court = parler, double appui = changer de personnalité, appui long (1,5 s) = mes infos (adresse, code). **PWR** — appui court = veille / réveil, appui long (6 s) = éteindre ; appui court quand il est éteint = rallumer.

**Veille** : sans activité, il montre une grande horloge, la météo et de petits yeux. Le tout bouge un peu chaque minute pour ne pas marquer l'écran. Le jour, l'écran s'éteint 30 minutes plus tard. La nuit, il garde une petite horloge très sombre. Un toucher le réveille.

## 6. Bluetooth

Le boîtier fait du Bluetooth basse consommation. Il ne peut **pas** partager Internet ni servir d'enceinte : pour Internet, utilise le partage de connexion **Wi-Fi** du téléphone.

1. Installe une application « UART Bluetooth » : *Serial Bluetooth Terminal* (Android) ou *Bluefruit Connect* (iPhone).
2. Connecte-toi à « Komi ». Le code s'affiche alors sur l'écran du boîtier (après 5 codes faux, c'est bloqué 5 minutes).
3. Envoie `code 123456` (avec ton code), puis par exemple :
   - `wifi MaBox;motdepasse`
   - `? c'est quoi la plus haute montagne`
   - `dis bonjour`
   - `humeur content`
   - `volume 60`
   - `carte heure`
   - `etat`
   - `tais-toi`

## Pour les curieux

- Le code est dans `src/`. Chaque modification poussée sur GitHub est compilée automatiquement, et les fichiers `.bin` apparaissent dans la branche `firmware`.
- Le dossier `lib/` contient des copies réduites des pilotes de la carte (écran CO5300, codec ES8311, QR code), avec leurs licences.
