# Registrations for IANSEO

[Français](#français) · English

IANSEO module that manages the registrations of a competition: requests, places, waiting list, import into IANSEO. It replaces the EntryImport, SelfRegistration and SessionPlaces modules. Emails go through the [Mailer](https://github.com/yet-another-quentin/ianseo-mailer) module when it is installed.

> Work in progress. This version manages requests added by hand. The file import, the online form, the image of the places left and the emails come next.

- **Requests**: one request per archer, one line per requested session. To validate, validated, refused, withdrawn, waiting list. Each request has a private note of the organiser.
- **Add an archer by hand**: search the license database by license number (both forms of old licenses) or name. Pick the bow type (the archer's category is computed like IANSEO does), the target face and the sessions. A full session can be put on the waiting list or booked anyway. Archers entered directly in IANSEO also count.
- **Import through IANSEO itself**: validated requests are sent to IANSEO's **List load** page, one entry per session, with target face and email. The module never writes to the archer tables.
- **Compared with IANSEO** on every display:
  - archers in IANSEO;
  - validated but missing there (deleted, or failed import), to import again;
  - refused or withdrawn but still there, to delete in IANSEO;
  - entered in another session (moved by hand).
- **Places**:
  - capacity of each session (targets × archers per target);
  - optional quotas per bow type;
  - optional **target configurations**. A configuration describes a target: a distance and its slots, each one a target face and a number of archers. A target may carry different faces, e.g. a triple spot on one side and a 40 cm face on the other. The organiser enters how many targets of each configuration each session uses. The places of each distance and face follow, and a request only takes a place that fits its archer. Faces are compared on paper: the recurve and compound triple spots are the same place.
- **Updates**: IANSEO administrators get new versions in one click, on the stable or latest channel.
- **Language**: French or English, following IANSEO's language.

Tested with IANSEO 2025-02-10 (FR rules).

## Installation

1. Download `Registrations.zip` from the [latest release](https://github.com/yet-another-quentin/ianseo-registrations/releases/latest).
2. Unzip it into IANSEO's `Modules/Custom/` folder, so that you get `Modules/Custom/Registrations/index.php`.
3. Open a competition. The module is in **Participants › Registrations**.

Prerequisites: the license database loaded (Participants › Athletes Sync.) and the qualification sessions defined.

## Development

```sh
node --test tests/*.test.js     # translations, admin page (fake DOM), latest build versioning
php tests/core.test.php         # places, target layouts, faces, comparison with IANSEO, List load lines

# Test IANSEO on http://localhost:8092/ (IANSEO_DIR = a COPY of the IANSEO sources, it gets Common/config.inc.php)
cd dev && IANSEO_DIR=/path/to/ianseo-copy docker compose up -d --build && IANSEO_DIR=/path/to/ianseo-copy ./seed.sh
```

**Releases**: push a `vX.Y.Z` tag for a stable release. Every push to `main` publishes the `latest` pre-release.

---

## Français

Module IANSEO qui gère les inscriptions d'une compétition : demandes, places, liste d'attente, import dans IANSEO. Il remplace les modules EntryImport, SelfRegistration et SessionPlaces. Les emails passent par le module [Mailer](https://github.com/yet-another-quentin/ianseo-mailer) quand il est installé.

> En cours de construction. Cette version gère les demandes ajoutées à la main. L'import de fichier, le formulaire en ligne, l'image des places restantes et les emails viennent ensuite.

- **Demandes** : une demande par archer, une ligne par départ demandé. À valider, validée, refusée, retirée, liste d'attente. Chaque demande a une note privée de l'organisateur.
- **Ajout manuel d'un archer** : recherche dans la base des licences par numéro (les deux formes des anciennes licences) ou par nom. On choisit l'arme (la catégorie est calculée comme le fait IANSEO), le blason et les départs. Un départ complet peut aller en liste d'attente ou être réservé quand même. Les archers saisis directement dans IANSEO comptent aussi.
- **Import par IANSEO lui-même** : les demandes validées passent par l'écran **Import liste** d'IANSEO, un participant par départ, avec blason et email. Le module n'écrit jamais dans les tables des archers.
- **Comparaison avec IANSEO** à chaque affichage :
  - archers présents dans IANSEO ;
  - validés mais absents (supprimés, ou import échoué), à réimporter ;
  - refusés ou retirés mais encore présents, à supprimer dans IANSEO ;
  - inscrits sur un autre départ (déplacés à la main).
- **Places** :
  - capacité de chaque départ (cibles × archers par cible) ;
  - quotas facultatifs par arme ;
  - **configurations de cible** facultatives. Une configuration décrit une cible : une distance et ses emplacements, chacun avec un blason et un nombre d'archers. Une cible peut porter des blasons différents, par exemple un trispot d'un côté et un 40 cm de l'autre. L'organisateur indique combien de cibles de chaque configuration utilise chaque départ. Les places de chaque distance et blason en découlent, et une demande ne prend qu'une place qui convient à son archer. Les blasons sont comparés sur le papier : le trispot classique et le trispot poulies sont la même place.
- **Mises à jour** : un administrateur IANSEO installe les nouvelles versions en un clic, sur le canal stable ou latest.
- **Langue** : français ou anglais, selon la langue d'IANSEO.

### Installation

1. Télécharger `Registrations.zip` depuis la [dernière release](https://github.com/yet-another-quentin/ianseo-registrations/releases/latest).
2. Décompresser l'archive dans le dossier `Modules/Custom/` d'IANSEO, pour obtenir `Modules/Custom/Registrations/index.php`.
3. Ouvrir une compétition. Le module se trouve dans **Participants › Inscriptions**.

Prérequis : la base des licences chargée (Participants › Synchronisation des compétiteurs) et les départs de qualification définis.
