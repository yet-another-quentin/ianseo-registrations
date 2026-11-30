# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

IANSEO module (archery competition management software) that manages the registrations of a competition. It replaces three former modules of the same author: `../ianseo-entry-import` (CSV/Excel import), `../ianseo-self-registration` (online form) and `../ianseo-session-places` (image of the places left). `../ianseo-mailer` stays a separate module, used when installed. Those repositories are the reference for the parts not ported yet. Code, identifiers and comments are in English. The admin page is translated French/English (`Registrations/i18n.js`, `rg_t()` in `lib.php`).

## Plan

Delivered in lots, each one usable and tested in `dev/`:
1. Base, core and manual addition: tables, places (quotas, target layouts), validation and List load import, comparison with IANSEO. **Done.**
2. Waiting list and proposals: offer a freed place, propose another session with an answer date (from EntryImport).
3. Online form source (from SelfRegistration): public files under `Registrations/public/`, Turnstile, CSRF, rate limits, short address.
4. File source (from EntryImport, its `core.js` rewritten in PHP): snapshot upsert by key, column/value mapping, profiles, SportRegions status and report. Ready rows are imported at once, unless `settings.directImport` is off.
5. Image of the places left (from SessionPlaces), per distance and face from the target layout.
6. Emails through Mailer (`registrations.*` templates). **No acknowledgement email**: it would be read as a confirmation. Validation, place freed, refusal, proposal/offer, and the organiser's notification.

One source per competition (`settings.source`: none, file or form). Archers can always be added by hand, in the module or directly in IANSEO.

## Commands

```sh
node --test tests/*.test.js          # translations, admin page on a fake DOM (tests/fixtures), latest versioning
php tests/core.test.php              # pure logic of core.php (no IANSEO, no database)
for f in Registrations/*.php; do php -l "$f"; done
```

No local PHP? Use `docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/core.test.php`.

PHP and UI are verified against a real IANSEO in `dev/` (port 8092, compose project `registrations-dev`, Mailpit on 8027):

```sh
cd dev && IANSEO_DIR=/path/to/copy docker compose up -d --build && IANSEO_DIR=/path/to/copy ./seed.sh   # http://localhost:8092/
```

- `seed.sh` creates competition TEST26 (FR rules, indoor type 6, sub-rule 4) with 3 sessions. Session 1 (2 × 4) holds 6 archers entered in IANSEO. Licenses `09000xxX` include young archers (60 cm face), a compound archer, an expired license, and an old 6-digit license `123456A`.
- Open the competition with `Common/TourOn.php?ToId=…` before calling `api.php` (JSON body, same session cookie).
- `tests/fixtures/context.json` and `offer.json` are answers of `api.php` on that IANSEO (`isAdmin` false). Regenerate them when the context changes shape.
- Reference IANSEO sources are in `../ianseo`, read-only.

## Architecture

**The module never writes to the archer tables.** Validating builds "List load" lines (`rg_build_lines()`) that `admin.js` posts to `Partecipants/ListLoad.php` (`txtList`, `TextList=1`, **never** `OverwritePreviousArchers`, which would rewrite entries of other sessions). IANSEO imports them and shows its own report in another tab (opened during the click, or popup blockers stop it). Keep it that way.

Data model (module tables, created by `rg_ensure_schema()`; bump `RG_SCHEMA` and add the migration there):
- `RegRequests`: one row per archer and competition. `RqSource` (`manual`, later `file`/`form`) + `RqKey` unique per competition (the file source will upsert by it). Identity is copied from the license database at creation. Also: category, face (`RqFace` = TfId, 0 = the category's default), email, comment, private note, `RqExcluded`, source status (file).
- `RegUnits`: one row per request and session, `UnState`: 0 pending (holds a place), 1 validated (counted through its entry), 2 refused, 3 waiting list (no place), 4 offered (lot 2, holds a place in `UnOffered`), 5 withdrawn. `UnImported` = last time sent to List load: a request with an imported unit cannot be deleted, only refused.
- Never join module tables to IANSEO tables on string columns (collations may differ on upgraded installs): query separately and match in PHP (`rg_license_key()`).

In `Registrations/`:
- `core.php`: pure logic, tested by `tests/core.test.php`. Licenses (both forms: `rg_license_variants()`, `rg_license_key()`), LIKE/REGEXP as MySQL does, distance labels, faces (`rg_faces_for()` same order as `getTargets()`; `rg_face_index()` as ListLoad), places (`rg_places()`, `rg_unavailable()`), comparison with IANSEO (`rg_compare()`), List load lines.
- `lib.php`: database access. `rg_reference()` reads everything places depend on once per request (sessions, divisions, classes, faces, distances, categories → couples). Requests, manual addition (`rg_add_manual()` re-checks places under `GET_LOCK`), validation, states, context.
- `update.php`: self-update from GitHub releases (channels `stable` and `latest`).
- `index.php` + `admin.js` + `admin.css` + `api.php`: admin page. Rights: `AclParticipants`/`pAdvancedEntries` ReadWrite (like ListLoad); updates require `AclRoot`. `api.php` only accepts JSON bodies. `admin.js` re-renders through `innerHTML`: every value goes through `esc()`/`th()`.
- `menu.php`: included by `Common/Menu.php` from both `get_which_menu` and `get_which_run_menu`; in the latter `$acl` and `$ret['PART']` may be missing.

## Places

- Capacity of a session = `SesTar4Session × SesAth4Target` (as `Partecipants/CheckSession.php`).
- Taken = every entry of IANSEO with `EnAthlete=1` in the session (any origin and status), plus pending units not in IANSEO yet, plus offered places. The waiting list takes none.
- Quotas per bow type and session (`settings.quotas`).
- **Target layouts** (`settings.configs`, `settings.layout`):
  - A configuration is a distance + slots (physical face + archers). A target may mix faces.
  - The layout gives the targets of each configuration per session.
  - Places are counted per **couple** "distance|face key", e.g. `18 m|tri-40`.
  - The distance comes from `TournamentDistances` (first `TdClasses` match). The face key is `rg_face_key(TfT1, TfW1)`: IANSEO's recurve and compound target types of the same paper (1/3 complete, 2/4 triple spot, 5/9 outdoor) share a key.
  - An entry's couple uses its `EnTargetFace`, else the category's default face.
  - Archers whose couple no configuration of the session offers are reported (`outside`), never refused silently. A configuration whose slots do not add up to the session's archers per target is reported (`mismatch`).
  - Without a layout for a session, only its capacity and quotas count.

## IANSEO behaviour the code relies on (checked in the sources)

- **ListLoad**:
  - processes lines **in order** and inserts entries inline, so `##TARGET##` and `##EMAIL##` lines come after the entry lines;
  - a 4-column line (license, session, division, class) takes name, sex, birth date and club from `LookUpEntries` (exact `LueCode` + `ToIocCode`, `ORDER BY LueDefault DESC`);
  - inserted entries get the category's default face. `##TARGET##` crosses **all** the archer's entries with the same code, division and class with the matching faces ordered by `TfId`, and updates row `LIMIT n,1`: N such entries need N lines (`rg_build_lines()` counts the ones already there);
  - `##EMAIL##` refuses `+` in addresses; `;` is turned into a tab (`rg_line_value()`).
- **Class**: ListLoad recomputes the age class (`calculateAgeClass()`) and keeps the class sent when it is one of them. `rg_class_for()` sends the first age class.
- **License validity**: statuses 0 and 1 valid; status forced to 5 when `LueStatusValidUntil` < `ToWhenFrom`. `LueCtrlCode` holds the birth date.
- IANSEO stores the family name in `EnFirstName` and the given name in `EnName`.

## Persistence

- Parameters are stored like `setModuleParameter()` (serialized), but the value is always a JSON string. `rg_param_get/set($TourId, …)` use direct SQL, TourId 0 = installation-wide. `MpParameter` is at most 30 characters.
- Per competition: `settings` (`rg_clean_settings()`). Installation-wide: `channel`, `updateCheck`, `schema`.
- `rg_purge_orphans()` (admin page load) removes rows of deleted competitions: IANSEO's `tour_delete()` does not know the module tables.

## Releases and self-update

- A `vX.Y.Z` tag runs `release.yml` (stable release, read through `/releases/latest`).
- `latest.yml` publishes the `latest` pre-release on every push to `main`. Its version is `X.Y.(Z+1)-latest.<yyyymmddhhmm>.<sha>` (`scripts/latest-version.js`).
- `version.json` stays `0.0.0-dev` in the repo.
- The archive must contain only `Registrations/…` with `Registrations/version.json`.
- The GitHub repo (`yet-another-quentin/ianseo-registrations`) must be public: the module calls the API unauthenticated.

## Git

- Commit messages: [gitmoji](https://gitmoji.dev/) prefix (Unicode emoji), English, a single line, no `Co-Authored-By`.
- Commits are GPG-signed. If signing fails because pinentry cannot prompt, ask the user to run the commit.
