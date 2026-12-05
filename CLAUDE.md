# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

IANSEO module (archery competition management software) that manages the registrations of a competition. It replaces three former modules of the same author: `../ianseo-entry-import` (CSV/Excel import), `../ianseo-self-registration` (online form) and `../ianseo-session-places` (image of the places left). `../ianseo-mailer` stays a separate module, used when installed. Those repositories are the reference for the parts not ported yet. Code, identifiers and comments are in English. The admin page is translated French/English (`Registrations/i18n.js`, `rg_t()` in `lib.php`).

## Scope

Built in six lots (all done): core and manual addition; waiting list and proposals; online form (from SelfRegistration); file source (from EntryImport, its `core.js` rewritten in PHP); image of the places left (from SessionPlaces); emails through Mailer.

One source per competition (`settings.source`: none, file or form). Archers can always be added by hand, in the module or directly in IANSEO. **No acknowledgement email** when a request arrives: it would be read as a confirmation (decision of the user).

Not ported from EntryImport (on purpose, for now): "import without database" (16-column List load lines for an unknown license), the para division suggestion, the CO maximum per session, the "keep the IANSEO session" action on an archer moved by hand.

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
- `tests/fixtures/sportregions.csv` is a SportRegions export (Windows-1252) of those licenses: trispot, several sessions, a session by name, unknown and expired licenses, a refusal.
- `MAILER_DIR=../../ianseo-mailer/Mailer` mounts Mailer; `seed.sh` points its SMTP to Mailpit (`mailpit:1025`): run "Send a test" from Mailer's page once. Emails on http://localhost:8027/ (API `/api/v1/messages`).
- Online form in dev: Cloudflare's Turnstile **test** keys (site `1x00000000000000000000AA`, secret `1x0000000000000000000000000000000AA` always passes); `localhost` is allowed over plain http.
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
- `update.php`: self-update from GitHub releases (channels `stable` and `latest`); `rg_http()` also posts (Turnstile).
- `form.php`: online form source: settings (`settings.form`), what the form offers (`rg_form_offer()`, availability per face) and books (`rg_form_book()`, under `GET_LOCK`), and the protections of the public pages (session cookie, CSP, CSRF token in `X-RG-Token` + Origin/Referer check with host names and scheme, Turnstile, rate limits in `RegAttempts`, verified identity in the PHP session only). `rg_session_ini()` must run before IANSEO's `config.php`.
- `public/`: the **only files meant to be reachable from the Internet**: `register.php` (+ `register.js`, `register.css`, `i18n.js` of the form), `register-api.php` (verify, offer, submit), `register-logo.php`, `image.php`. They include `../form.php` or `../image-core.php`, then IANSEO's `config.php` with `$SKIP_AUTH`. `register.js` builds the DOM with text nodes only; the context is a JSON block (strict CSP, no inline script). The form only uses relative URLs (short address served by a proxy, README).
- `file.php`: file source: CSV/Excel reading (PhpSpreadsheet shipped with IANSEO; Windows-1252 accepted), profiles (built-in SportRegions and custom, saved ones installation-wide in `profiles`), column and value mapping, record keys, resolution (`rg_file_resolve()`), import of a snapshot (`rg_file_import()`), corrections (`rg_file_fix()`), SportRegions report.
- `image-core.php` (pure), `places-image.php`, `render.php` (GD), `preview.php` (admin) and `public/image.php`: image of the places left.
- `mail.php` + `mailer-templates.php`: emails through Mailer.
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
- **Layout deduced from IANSEO's target plan** (`settings.deduceLayout`, configurations and layout then ignored; `rg_deduce_plan()`): IANSEO gives a face to each archer (`EnTargetFace`), never to a target, so a target's faces are those of the archers placed on it (`QuTarget`). Faces are compared by **size** (`rg_couple_size()`: distance + diameter, a 40 cm place takes a single face or a triple spot). A target's free places go to its sizes (any of them on a mixed target); empty targets are `open` (any size). Archers not placed (requests, entries with `QuTarget=0`) take a place on a target of their size, then on a mixed one, then an open one. `sizes[size]` and `couples[key].free` include `open`; a size on no target only has `open` (`rg_couple_free()`).

## File source

- A request of the file is keyed by license + last name + first name as typed, normalised (`rg_file_records()`; identical rows get `#2`…). **Changing the key computation orphans the requests already imported.**
- `RqData` (JSON) holds what was read (`src`, `line`), the problems (`issues.errors` / `issues.warnings`, i18n keys `issue.<k>` of the admin page), the organiser's corrections (`fix`: license, division, class, face, sessions), `ack` (warnings accepted), `missing` (not in the last export), `srState` and `exclBy` (`source` = refused in the file, `organiser`).
- Each import re-resolves every row with its corrections (`rg_file_apply()`). New sessions take the free places in registration order (others: waiting list, or booked over the places when the waiting list is off); sessions the file no longer asks for are deleted, or withdrawn when already sent to IANSEO. Rows in error take no place and are never validated; rows with warnings wait for `ack`.
- A session the archer already asked for in another request is not booked twice (`warn.otherRequest`).
- List load refuses a class that is not one of the archer's age classes (computed from the birth date): `err.classAge` tells it before sending (`rg_age_classes()`).
- Direct import: `file-import` returns the ready units; `admin.js` posts them to List load (window opened during the click).

## Image of the places left

- `public/image.php` checks the raw query string before IANSEO starts: exactly `c=<code>` or `c=<code>&f=compact` (else 400), GET/HEAD only (else 405); unknown code or unpublished image: the same empty 404. No PHP session (`RgNoSession`), no CORS.
- The fingerprint (`rg_image_data()`) covers everything drawn plus the module version and `render.php`'s mtime: **anything new drawn must be part of it**. It is the ETag (`304`), and the name of the cached PNG in `sys_get_temp_dir()/ianseo-registrations-…` (0700, one drawing at a time per competition).
- A chip never shows more places than its session has left (`rg_img_sessions()`). Face chips are per size ("18 m · 40 cm", single face and triple spot together); sizes with no place left are not drawn.

## Emails (optional Mailer module, `../ianseo-mailer`)

- Templates `registrations.validated`, `.promoted`, `.refused`, `.proposal`, `.offer`, `.new` (organiser). Check them with Mailer's `tests/templates.test.php`.
- `settings.mails.*` switch each one; default on, except with the file source (off).
- Validation email: `rg_notify_validated()` runs with every context (page load, API call) and writes once **every** validated unit of a request is in IANSEO (back from List load's report), for decisions of the last 7 days. `UnNotified` (1 validated, 2 refused) is claimed with one UPDATE before queuing (`rg_claim()`); a new decision resets it.
- MySQL applies the assignments of an UPDATE in order: put the ones that read `UnState` before `UnState=…` (`rg_validate()`, `rg_set_state()`).
- Proposals are emailed when possible (`rg_notify_proposal()`); otherwise the page shows the text to send by hand.
- Language of the archer's emails: the form's (`RqLang`), else the competition's.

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
