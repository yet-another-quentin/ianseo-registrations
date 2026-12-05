# Registrations for IANSEO

[Français](#français) · English

IANSEO module that manages the registrations of a competition, from the request to the entry in IANSEO: an online form or the import of an export (SportRegions…), the places of each session down to the target faces, the waiting list and proposals, the image of the places left, and the emails to the archers. It replaces the EntryImport, SelfRegistration and SessionPlaces modules. Emails go through the [Mailer](https://github.com/yet-another-quentin/ianseo-mailer) module when it is installed.

Tested with IANSEO 2025-02-10 (FR rules).

## What it does

- **One source per competition**, and archers can always be added by hand, in the module or directly in IANSEO:
  - **online form**: the archer enters license and birth date (checked against IANSEO's license database), picks bow type, target face and sessions. A full session can be requested on the waiting list. Protected by Cloudflare Turnstile, CSRF tokens and rate limits; HTTPS required;
  - **file**: CSV or Excel export (SportRegions, Google Forms, HelloAsso…), imported again whenever it changes. Columns and values are mapped with reusable profiles (SportRegions recognised). Known rows are updated, new ones added; corrections, waiting list, proposals and notes are kept. Ready rows can be sent to IANSEO at once. A tab lists the decisions to record in SportRegions;
  - **by hand**: search the license database by number or name.
- **Requests**: to validate, validated, refused, withdrawn, waiting list (priority, rank), proposals. Every request has a private note of the organiser. File rows show their problems (unknown license, unmapped session, age class IANSEO would refuse…) and are fixed in the page.
- **Import through IANSEO itself**: validated requests go through IANSEO's **List load** page, one entry per session, with target face and email. The module never writes to the archer tables.
- **Compared with IANSEO** on every display: archers validated but missing there (to import again), refused but still there (to delete there), entered in another session (moved by hand), archers entered in IANSEO only.
- **Places**: capacity of each session, optional quotas per bow type, and optional **target configurations**. A configuration describes a target: a distance and its slots, each one a target face and a number of archers (a target may carry a triple spot on one side and a 40 cm face on the other). With the number of targets of each configuration per session, a request only takes a place that fits its archer. Faces are compared on paper: the recurve and compound triple spots are the same place. Instead of configurations, the places of each distance and face can be **deduced from IANSEO's target plan**: the free places of a target go to the faces of the archers already on it, compared by diameter (a 40 cm place takes a single face or a triple spot), an empty target takes any face.
- **Waiting list and proposals**: offer a freed place, or propose another session, held until an answer date; enter the archer's answer.
- **Image of the places left**: full or compact PNG, per session, per bow type and per distance and face, for the club's website or social media. Cached, redrawn only when something changes.
- **Emails** (Mailer): registration confirmed (once the archer is in IANSEO), place freed, refusal, proposals, and the organiser told of every online request. **No acknowledgement** when a request arrives: it would be read as a confirmation. Every email can be switched off per competition.
- **Updates**: IANSEO administrators get new versions in one click, on the stable or latest channel.
- **Language**: French or English.

## Installation

1. Download `Registrations.zip` from the [latest release](https://github.com/yet-another-quentin/ianseo-registrations/releases/latest).
2. Unzip it into IANSEO's `Modules/Custom/` folder, so that you get `Modules/Custom/Registrations/index.php`.
3. Open a competition. The module is in **Participants › Registrations**.

Prerequisites: the license database loaded (Participants › Athletes Sync.) and the qualification sessions defined. Online form: IANSEO reachable over HTTPS, a free [Cloudflare Turnstile](https://dash.cloudflare.com) widget, PHP `curl` (or `allow_url_fopen`). Image: PHP `gd` with FreeType.

## Putting IANSEO online safely

IANSEO's public release has **no login**: its IP lock only applies inside a competition. Protect the whole site at the reverse proxy and leave public only the files of `Registrations/public/`: the form and the image.

### Behind Nginx Proxy Manager

1. **Access List** on the IANSEO proxy host (users and/or allowed IPs, "Satisfy Any"), Force SSL.
2. **Proxy host › Advanced** (NPM applies the Access List to `location /` only; this block is matched first):

```nginx
# Public files of the Registrations module: form and image of the places left
location ~ ^/Modules/Custom/Registrations/public/(register\.php|register-api\.php|register-logo\.php|register\.js|register\.css|i18n\.js|image\.php)$ {
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $x_forwarded_proto;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_pass $forward_scheme://$server:$port$uri$is_args$args;
}
```

3. **IANSEO's Apache** must see the visitor's address and HTTPS (rate limits, HTTPS check). Replace `172.16.0.0/12` with the proxy's network:

```apache
# a2enmod remoteip
RemoteIPHeader X-Real-IP
RemoteIPInternalProxy 172.16.0.0/12
SetEnvIfExpr "%{CONN_REMOTE_ADDR} -ipmatch '172.16.0.0/12' && %{HTTP:X-Forwarded-Proto} == 'https'" HTTPS=on
```

4. **Check** from a private window: `https://your-site/` asks for the password; `…/Registrations/public/register.php?c=CODE` opens the form; `…/Registrations/public/image.php?c=CODE&x=1` answers 400.

### Short address

`https://inscription.example.org/CODE` for the form and `https://inscription.example.org/CODE/full/places.png` (or `compact`) for the image: a second proxy host, no Access List, with this in **Advanced**. Then enter `https://inscription.example.org/` in **Settings › Public address of the form** and add the sub-domain to the Turnstile widget.

```nginx
location = / { proxy_set_header Host $host; proxy_set_header X-Forwarded-Proto $x_forwarded_proto; proxy_set_header X-Real-IP $remote_addr;
    proxy_pass $forward_scheme://$server:$port/Modules/Custom/Registrations/public/register.php$is_args$args; }
location ~ ^/(?<rg_code>[A-Za-z0-9][A-Za-z0-9_.-]*)/(?<rg_format>full|compact)/places\.png$ {
    set $rg_query c=$rg_code;
    if ($rg_format = compact) { set $rg_query c=$rg_code&f=compact; }
    proxy_set_header Host $host; proxy_set_header X-Real-IP $remote_addr;
    proxy_pass $forward_scheme://$server:$port/Modules/Custom/Registrations/public/image.php?$rg_query; }
location ~ ^/([A-Za-z0-9_-]+)$ { proxy_set_header Host $host; proxy_set_header X-Forwarded-Proto $x_forwarded_proto; proxy_set_header X-Real-IP $remote_addr;
    proxy_pass $forward_scheme://$server:$port/Modules/Custom/Registrations/public/register.php?c=$1&$args; }
location ~ ^/(register\.php|register-api\.php|register-logo\.php|register\.js|register\.css|i18n\.js)$ { proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $x_forwarded_proto; proxy_set_header X-Real-IP $remote_addr;
    proxy_pass $forward_scheme://$server:$port/Modules/Custom/Registrations/public/$1$is_args$args; }
# nothing else of IANSEO on this sub-domain (regex locations win over NPM's "location /")
location ~ . { return 404; }
```

## Development

```sh
node --test tests/*.test.js     # translations, admin page on a fake DOM, latest build versioning
php tests/core.test.php         # places, target layouts, faces, proposals, comparison with IANSEO, file parsing, image

# Test IANSEO on http://localhost:8092/ (IANSEO_DIR = a COPY of the IANSEO sources, it gets Common/config.inc.php)
# MAILER_DIR=../../ianseo-mailer/Mailer mounts Mailer; Mailpit catches the emails on http://localhost:8027/
cd dev && IANSEO_DIR=/path/to/ianseo-copy docker compose up -d --build && IANSEO_DIR=/path/to/ianseo-copy ./seed.sh
```

**Releases**: push a `vX.Y.Z` tag for a stable release. Every push to `main` publishes the `latest` pre-release.

---

## Français

Module IANSEO qui gère les inscriptions d'une compétition, de la demande jusqu'au participant dans IANSEO : formulaire en ligne ou import d'un export (SportRegions…), places de chaque départ jusqu'au blason, liste d'attente et propositions, image des places restantes et emails aux archers. Il remplace les modules EntryImport, SelfRegistration et SessionPlaces. Les emails passent par le module [Mailer](https://github.com/yet-another-quentin/ianseo-mailer) quand il est installé.

- **Une source par compétition**, et l'on peut toujours ajouter des archers à la main, dans le module ou directement dans IANSEO :
  - **formulaire en ligne** : l'archer saisit sa licence et sa date de naissance (vérifiées dans la base des licences), choisit arme, blason et départs ; un départ complet peut être demandé en liste d'attente. Protégé par Cloudflare Turnstile, jetons CSRF et limitation des tentatives ; HTTPS obligatoire ;
  - **fichier** : export CSV ou Excel (SportRegions, Google Forms, HelloAsso…), réimporté à chaque changement. Colonnes et valeurs associées avec des profils réutilisables (SportRegions reconnu). Les lignes connues sont mises à jour, les nouvelles ajoutées ; corrections, liste d'attente, propositions et notes sont conservées. Les lignes prêtes peuvent partir directement dans IANSEO. Un onglet liste les décisions à reporter dans SportRegions ;
  - **à la main** : recherche dans la base des licences par numéro ou par nom.
- **Demandes** : à valider, validées, refusées, retirées, liste d'attente (priorité, rang), propositions. Note privée de l'organisateur. Les lignes de fichier affichent leurs problèmes (licence inconnue, départ non reconnu, classe d'âge que l'Import liste refuserait…) et se corrigent dans la page.
- **Import par IANSEO lui-même** : les demandes validées passent par l'écran **Import liste**, un participant par départ, avec blason et email. Le module n'écrit jamais dans les tables des archers.
- **Comparaison avec IANSEO** à chaque affichage : validés mais absents (à réimporter), refusés mais présents (à y supprimer), inscrits sur un autre départ (déplacés à la main), archers saisis dans IANSEO seulement.
- **Places** : capacité de chaque départ, quotas facultatifs par arme, et **configurations de cible** facultatives. Une configuration décrit une cible : une distance et ses emplacements, chacun avec un blason et un nombre d'archers (une cible peut porter un trispot d'un côté et un 40 cm de l'autre). Avec le nombre de cibles de chaque configuration par départ, une demande ne prend qu'une place qui convient à son archer. Les blasons sont comparés sur le papier : trispot classique et trispot poulies sont la même place. Au lieu des configurations, les places par distance et blason peuvent être **déduites du plan de cibles d'IANSEO** : les places libres d'une cible vont aux blasons des archers qui y sont déjà, comparés par diamètre (une place 40 cm accepte un mono ou un trispot), une cible vide accepte tous les blasons.
- **Liste d'attente et propositions** : proposer une place libérée ou un autre départ, retenu jusqu'à une date de réponse ; saisir la réponse de l'archer.
- **Image des places restantes** : PNG complet ou compact, par départ, par arme et par distance et blason, pour le site du club ou les réseaux sociaux. Mise en cache, redessinée seulement quand quelque chose change.
- **Emails** (Mailer) : inscription validée (une fois l'archer dans IANSEO), place libérée, refus, propositions, et l'organisateur prévenu de chaque demande en ligne. **Pas d'accusé de réception** à l'arrivée d'une demande : il serait pris pour une confirmation. Chaque email se désactive par compétition.
- **Mises à jour** en un clic, canal stable ou latest. **Langue** : français ou anglais.

### Installation

1. Télécharger `Registrations.zip` depuis la [dernière release](https://github.com/yet-another-quentin/ianseo-registrations/releases/latest).
2. Décompresser l'archive dans le dossier `Modules/Custom/` d'IANSEO, pour obtenir `Modules/Custom/Registrations/index.php`.
3. Ouvrir une compétition. Le module se trouve dans **Participants › Inscriptions**.

Prérequis : base des licences chargée et départs de qualification définis. Formulaire en ligne : IANSEO accessible en HTTPS, un widget Cloudflare Turnstile gratuit, PHP `curl`. Image : PHP `gd` avec FreeType.

### Mise en ligne sécurisée

IANSEO n'a **pas de connexion** : protéger tout le site au niveau du reverse proxy et ne laisser publics que les fichiers de `Registrations/public/` (formulaire et image). Configurations Nginx Proxy Manager et Apache complètes, adresse courte comprise, dans la partie anglaise.
