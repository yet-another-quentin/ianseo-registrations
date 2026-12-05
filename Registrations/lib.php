<?php
/*
 * Registrations — PHP helpers shared by the admin page and its API (and, later, the public pages).
 * The module never writes to IANSEO's archer tables (Entries, Qualifications…): validated requests are imported
 * through Partecipants/ListLoad.php by the administrator's browser. It only writes to its own tables (RegRequests,
 * RegUnits) and to ModulesParameters.
 * Every function takes the competition id explicitly: public pages have no IANSEO competition session.
 * Module tables are never joined to IANSEO tables on string columns (collations may differ on upgraded installs).
 */

require_once(__DIR__ . '/core.php');
require_once(__DIR__ . '/update.php');

const RG_MODULE = 'Registrations';
const RG_SCHEMA = 2;

// URL of a module asset with a cache buster: version + file time (the version stays 0.0.0-dev in development).
function rg_asset($file) {
	return $file . '?v=' . rawurlencode(rg_version_info()['version'] . '-' . intval(@filemtime(__DIR__ . '/' . $file)));
}

// ---------- language ----------

// 'fr' or 'en', following IANSEO's language.
function rg_lang() {
	return preg_match('/^fr/i', (string)SelectLanguage()) ? 'fr' : 'en';
}

// Server-side messages (API errors, menu, updates). The pages have their own dictionary (i18n.js).
function rg_t($key, $params = array()) {
	static $dict = array(
		'en' => array(
			'menu' => 'Registrations',
			'noTournament' => 'No competition open',
			'forbidden' => 'Insufficient rights',
			'adminOnly' => 'Administrator only',
			'unknownAction' => 'Unknown action',
			'invalid' => 'Invalid data',
			'invalidUrl' => 'Invalid address: https://… without ? or #',
			'busy' => 'Another operation is in progress, try again',
			'licenseInvalid' => 'Invalid license number',
			'licenseUnknown' => 'License not found in the license database',
			'division' => 'Bow type not offered to this archer',
			'face' => 'Target face not offered for this category',
			'noSession' => 'Choose at least one session',
			'session' => 'Unknown session',
			'already' => 'Already registered in session {n}',
			'unavailable' => 'Session {n}: {reason}',
			'reason.full' => 'full',
			'reason.quota' => 'quota of the bow type reached',
			'reason.couple' => 'no place left for this distance and target face',
			'reason.noCouple' => 'no target planned for this distance and target face',
			'email' => 'Invalid email address (no "+", as IANSEO requires)',
			'notFound' => 'Request not found',
			'until' => 'Invalid answer date',
			'fileColumn' => 'No column chosen for the field "{field}"',
			'fileFormat' => 'Unreadable file: CSV, xlsx, xls or ods expected',
			'fileTooBig' => 'File too large (10 MB at most)',
			'fileEmpty' => 'The file holds no row',
			'profileName' => 'Give the profile a name',
			'hasEntries' => 'This request has entries in IANSEO: refuse it instead',
			'channelInvalid' => 'Invalid channel',
			'repoMissing' => 'Repository not configured',
			'connection' => 'connection failed',
			'connectionFopen' => 'connection failed (curl missing, allow_url_fopen or SSL?)',
			'githubUnexpected' => 'unexpected GitHub answer',
			'noRelease' => 'no release published yet',
			'noUpdate' => 'No new version',
			'manual' => ' — Manual update: download {asset} and unzip it into Modules/Custom/.',
			'zipMissing' => 'PHP "zip" extension missing',
			'notWritable' => 'Module folder not writable by the web server',
			'downloadFailed' => 'Download failed: {error}',
			'zipUnreadable' => 'Unreadable archive',
			'zipRefused' => 'Archive refused: unexpected path "{name}"',
			'zipIncomplete' => 'Incomplete archive',
			'versionInvalid' => 'Invalid version.json in the archive',
			'backupFailed' => 'Backup failed',
			'copyFailed' => 'Cannot copy the new files: previous version restored',
		),
		'fr' => array(
			'menu' => 'Inscriptions',
			'noTournament' => 'Aucune compétition ouverte',
			'forbidden' => 'Droits insuffisants',
			'adminOnly' => 'Réservé à l\'administrateur',
			'unknownAction' => 'Action inconnue',
			'invalid' => 'Données invalides',
			'invalidUrl' => 'Adresse invalide : https://… sans ? ni #',
			'busy' => 'Une autre opération est en cours, réessayer',
			'licenseInvalid' => 'Numéro de licence invalide',
			'licenseUnknown' => 'Licence absente de la base des licences',
			'division' => 'Arme non proposée à cet archer',
			'face' => 'Blason non proposé pour cette catégorie',
			'noSession' => 'Choisir au moins un départ',
			'session' => 'Départ inconnu',
			'already' => 'Déjà inscrit au départ {n}',
			'unavailable' => 'Départ {n} : {reason}',
			'reason.full' => 'complet',
			'reason.quota' => 'quota de l\'arme atteint',
			'reason.couple' => 'plus de place pour cette distance et ce blason',
			'reason.noCouple' => 'aucune cible prévue pour cette distance et ce blason',
			'email' => 'Adresse email invalide (sans « + », comme l\'exige IANSEO)',
			'notFound' => 'Demande introuvable',
			'until' => 'Date de réponse invalide',
			'fileColumn' => 'Aucune colonne choisie pour le champ « {field} »',
			'fileFormat' => 'Fichier illisible : CSV, xlsx, xls ou ods attendu',
			'fileTooBig' => 'Fichier trop gros (10 Mo au plus)',
			'fileEmpty' => 'Le fichier ne contient aucune ligne',
			'profileName' => 'Donner un nom au profil',
			'hasEntries' => 'Cette demande a des participants dans IANSEO : la refuser plutôt',
			'channelInvalid' => 'Canal invalide',
			'repoMissing' => 'Dépôt non configuré',
			'connection' => 'connexion impossible',
			'connectionFopen' => 'connexion impossible (curl absent, allow_url_fopen ou SSL ?)',
			'githubUnexpected' => 'réponse GitHub inattendue',
			'noRelease' => 'aucune version publiée pour le moment',
			'noUpdate' => 'Aucune nouvelle version',
			'manual' => ' — Mise à jour manuelle : télécharger {asset} et décompresser son contenu dans Modules/Custom/.',
			'zipMissing' => 'Extension PHP « zip » absente',
			'notWritable' => 'Dossier du module non modifiable par le serveur web',
			'downloadFailed' => 'Téléchargement impossible : {error}',
			'zipUnreadable' => 'Archive illisible',
			'zipRefused' => 'Archive refusée : chemin inattendu « {name} »',
			'zipIncomplete' => 'Archive incomplète',
			'versionInvalid' => 'version.json invalide dans l\'archive',
			'backupFailed' => 'Sauvegarde impossible',
			'copyFailed' => 'Copie des nouveaux fichiers impossible : ancienne version restaurée',
		),
	);
	$s = $dict[rg_lang()][$key] ?? $dict['en'][$key] ?? $key;
	foreach ($params as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
	return $s;
}

// Error shown to the organiser: the message travels as an exception up to the API.
class RgError extends Exception {}

function rg_fail($key, $params = array()) {
	throw new RgError(rg_t($key, $params));
}

// ---------- parameters ----------
// Stored like setModuleParameter() does (serialized), but the value is always a JSON string, so that no PHP object
// is ever unserialized. Direct SQL: setModuleParameter() replaces an empty TourId with the open competition, and
// public pages have no open competition. TourId 0 = installation-wide. MpParameter is at most 30 characters.

function rg_param_get($TourId, $param, $default = null) {
	$q = safe_r_sql("select MpValue from ModulesParameters where MpModule=" . StrSafe_DB(RG_MODULE)
		. " and MpParameter=" . StrSafe_DB($param) . " and MpTournament=" . intval($TourId));
	if ($r = safe_fetch($q)) {
		$v = @unserialize($r->MpValue, array('allowed_classes' => false));
		$d = json_decode(is_string($v) ? $v : $r->MpValue, true);
		return $d === null ? $default : $d;
	}
	return $default;
}

function rg_param_set($TourId, $param, $value) {
	$v = StrSafe_DB(serialize(json_encode($value, JSON_UNESCAPED_UNICODE)));
	safe_w_sql("insert into ModulesParameters set MpModule=" . StrSafe_DB(RG_MODULE)
		. ", MpParameter=" . StrSafe_DB($param) . ", MpTournament=" . intval($TourId) . ", MpValue=$v"
		. " on duplicate key update MpValue=$v");
}

/**
 * Settings of a competition, cleaned against what exists ($ref = rg_reference()):
 *   source:       'none' | 'file' | 'form' (the organiser can always add archers by hand)
 *   directImport: file source: ready rows are imported at once (else they wait for validation like the others)
 *   waitlist:     a full session can still be requested, on a waiting list
 *   quotas:       [session => [division => max]]
 *   configs:      target configurations [{id, name, distance, slots: [{face, archers}]}]
 *   layout:       [session => [configId => targets]]
 *   deduceLayout: the places of each distance and face come from IANSEO's target plan (configs and layout ignored)
 */
function rg_clean_settings($s, $ref) {
	$s = is_array($s) ? $s : array();
	$orders = array_column($ref['sessions'], 'order');
	$configs = rg_clean_configs($s['configs'] ?? array(), $ref['distances'], array_keys($ref['faceKeys']));
	return array(
		'source' => in_array($s['source'] ?? '', RG_SOURCES, true) ? $s['source'] : 'none',
		'directImport' => !isset($s['directImport']) || !empty($s['directImport']),
		'waitlist' => !isset($s['waitlist']) || !empty($s['waitlist']),
		// days the archer has to answer a proposal (another session, or a freed place)
		'proposalDays' => max(1, min(30, intval($s['proposalDays'] ?? 3) ?: 3)),
		'quotas' => rg_clean_quotas($s['quotas'] ?? array(), $orders, array_column($ref['divisions'], 'id')),
		'configs' => $configs,
		'layout' => rg_clean_layout($s['layout'] ?? array(), $orders, array_column($configs, 'id')),
		'deduceLayout' => !empty($s['deduceLayout']),
		'form' => rg_clean_form($s['form'] ?? array(), $ref),
		'image' => rg_clean_image($s['image'] ?? array(), $orders),
		'mails' => rg_clean_mails($s['mails'] ?? null, in_array($s['source'] ?? '', RG_SOURCES, true) ? $s['source'] : 'none'),
	);
}

function rg_settings($TourId, $ref = null) {
	return rg_clean_settings(rg_param_get($TourId, 'settings', array()), $ref ?: rg_reference($TourId));
}

// For JSON: empty maps must reach JavaScript as {} (json_encode turns an empty array into []).
function rg_settings_json($settings) {
	foreach (array('quotas', 'layout') as $k) if (!$settings[$k]) $settings[$k] = new stdClass();
	return $settings;
}

// ---------- schema (module tables only) ----------

function rg_ensure_schema() {
	static $done = false;
	if ($done) return;
	$done = true;
	$version = intval(rg_param_get(0, 'schema', 0));
	if ($version >= RG_SCHEMA) return;
	// v2: attempts of the public form (rate limiting)
	safe_w_sql("CREATE TABLE IF NOT EXISTS `RegAttempts` (
		`RaId` int unsigned NOT NULL AUTO_INCREMENT,
		`RaTournament` int unsigned NOT NULL,
		`RaIp` varchar(45) NOT NULL,
		`RaKey` varchar(64) NOT NULL DEFAULT '',
		`RaType` varchar(10) NOT NULL,
		`RaOk` tinyint NOT NULL DEFAULT 0,
		`RaTime` datetime NOT NULL,
		PRIMARY KEY (`RaId`),
		KEY `RaIp` (`RaType`, `RaIp`, `RaTime`),
		KEY `RaKey` (`RaType`, `RaKey`, `RaTime`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	// one row per archer and competition
	safe_w_sql("CREATE TABLE IF NOT EXISTS `RegRequests` (
		`RqId` int unsigned NOT NULL AUTO_INCREMENT,
		`RqTournament` int unsigned NOT NULL,
		`RqSource` varchar(8) NOT NULL,
		`RqKey` varchar(64) NOT NULL,
		`RqCode` varchar(25) NOT NULL,
		`RqLastName` varchar(60) NOT NULL DEFAULT '',
		`RqFirstName` varchar(60) NOT NULL DEFAULT '',
		`RqSex` tinyint NOT NULL DEFAULT 0,
		`RqDob` date NULL,
		`RqClub` varchar(80) NOT NULL DEFAULT '',
		`RqDivision` varchar(4) NOT NULL,
		`RqClass` varchar(6) NOT NULL,
		`RqFace` int NOT NULL DEFAULT 0,
		`RqEmail` varchar(100) NOT NULL DEFAULT '',
		`RqLang` varchar(5) NOT NULL DEFAULT '',
		`RqComment` varchar(1000) NOT NULL DEFAULT '',
		`RqNote` varchar(1000) NOT NULL DEFAULT '',
		`RqRegistered` datetime NOT NULL,
		`RqCreated` datetime NOT NULL,
		`RqUpdated` datetime NOT NULL,
		`RqExcluded` tinyint NOT NULL DEFAULT 0,
		`RqExclReason` varchar(200) NOT NULL DEFAULT '',
		`RqSourceState` tinyint NULL,
		`RqSourceReason` varchar(200) NOT NULL DEFAULT '',
		`RqData` mediumtext NULL,
		PRIMARY KEY (`RqId`),
		UNIQUE KEY `RqTourKey` (`RqTournament`, `RqSource`, `RqKey`),
		KEY `RqTourCode` (`RqTournament`, `RqCode`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	// one row per request and requested session
	safe_w_sql("CREATE TABLE IF NOT EXISTS `RegUnits` (
		`UnId` int unsigned NOT NULL AUTO_INCREMENT,
		`UnRequest` int unsigned NOT NULL,
		`UnTournament` int unsigned NOT NULL,
		`UnSession` tinyint unsigned NOT NULL,
		`UnState` tinyint NOT NULL DEFAULT 0,
		`UnPriority` tinyint NOT NULL DEFAULT 0,
		`UnOffered` tinyint unsigned NOT NULL DEFAULT 0,
		`UnUntil` date NULL,
		`UnSentAt` datetime NULL,
		`UnFrom` tinyint unsigned NOT NULL DEFAULT 0,
		`UnForced` tinyint NOT NULL DEFAULT 0,
		`UnWaited` tinyint NOT NULL DEFAULT 0,
		`UnImported` datetime NULL,
		`UnDecided` datetime NULL,
		`UnNotified` tinyint NOT NULL DEFAULT 0,
		`UnCreated` datetime NOT NULL,
		PRIMARY KEY (`UnId`),
		UNIQUE KEY `UnRequestSession` (`UnRequest`, `UnSession`),
		KEY `UnTourState` (`UnTournament`, `UnState`, `UnSession`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	rg_param_set(0, 'schema', RG_SCHEMA);
}

// IANSEO's tour_delete() does not know the module tables: rows of deleted competitions are removed here.
function rg_purge_orphans() {
	safe_w_sql("delete from RegUnits where UnTournament not in (select ToId from Tournament)");
	safe_w_sql("delete from RegRequests where RqTournament not in (select ToId from Tournament)");
	safe_w_sql("delete from RegAttempts where RaTime < " . StrSafe_DB(date('Y-m-d H:i:s', time() - 86400)));
	safe_w_sql("delete from ModulesParameters where MpModule=" . StrSafe_DB(RG_MODULE)
		. " and MpTournament>0 and MpTournament not in (select ToId from Tournament)");
}

// Per-competition lock around changes that book places. Returns false when it cannot be taken in time.
function rg_lock($TourId) {
	return (bool)intval(safe_fetch(safe_w_sql("select get_lock(" . StrSafe_DB('registrations_' . intval($TourId)) . ", 5) as l"))->l);
}

function rg_unlock($TourId) {
	safe_w_sql("select release_lock(" . StrSafe_DB('registrations_' . intval($TourId)) . ")");
}

// ---------- competition ----------

function rg_tour($TourId) {
	return safe_fetch(safe_r_sql("select ToId, ToCode, ToName, ToComDescr, ToWhere, ToVenue, ToIocCode, ToWhenFrom, ToWhenTo,
		ToType, ToNumDist from Tournament where ToId=" . intval($TourId)));
}

// Qualification sessions; capacity = targets × archers per target, as in Partecipants/CheckSession.php.
function rg_sessions($TourId) {
	$out = array();
	$q = safe_r_sql("select SesOrder, SesName, SesTar4Session, SesAth4Target, SesDtStart from Session
		where SesTournament=" . intval($TourId) . " and SesType='Q' order by SesOrder");
	while ($r = safe_fetch($q)) {
		$out[] = array(
			'order' => intval($r->SesOrder),
			'name' => (string)$r->SesName,
			'start' => ($r->SesDtStart and substr($r->SesDtStart, 0, 4) != '0000') ? (string)$r->SesDtStart : '',
			'targets' => intval($r->SesTar4Session),
			'perTarget' => intval($r->SesAth4Target),
			'capacity' => intval($r->SesTar4Session) * intval($r->SesAth4Target),
		);
	}
	return $out;
}

function rg_divisions($TourId) {
	$out = array();
	$q = safe_r_sql("select DivId, DivDescription, DivIsPara from Divisions
		where DivTournament=" . intval($TourId) . " and DivAthlete='1' order by DivViewOrder");
	while ($r = safe_fetch($q)) $out[] = array('id' => (string)$r->DivId, 'name' => (string)$r->DivDescription, 'para' => intval($r->DivIsPara) == 1);
	return $out;
}

function rg_classes($TourId) {
	$out = array();
	$q = safe_r_sql("select ClId, ClDescription, ClDivisionsAllowed, ClSex, ClAgeFrom, ClAgeTo from Classes
		where ClTournament=" . intval($TourId) . " and ClAthlete='1' order by ClViewOrder");
	while ($r = safe_fetch($q)) {
		$allowed = trim((string)$r->ClDivisionsAllowed);
		$out[] = array('id' => (string)$r->ClId, 'name' => (string)$r->ClDescription,
			'divisions' => $allowed === '' ? array() : array_map('trim', explode(',', $allowed)));
	}
	return $out;
}

// Target faces of the competition, with their physical face (rg_face_key(), from the first distance).
function rg_faces($TourId) {
	$out = array();
	$q = safe_r_sql("select TfId, TfName, TfClasses, TfRegExp, TfDefault, TfT1, TfW1 from TargetFaces
		where TfTournament=" . intval($TourId) . " order by TfId");
	while ($r = safe_fetch($q)) {
		$out[] = array(
			'id' => intval($r->TfId), 'name' => get_text($r->TfName, 'Tournament', '', true),
			'classes' => (string)$r->TfClasses, 'regexp' => (string)$r->TfRegExp, 'isDefault' => (bool)$r->TfDefault,
			'key' => rg_face_key($r->TfT1, $r->TfW1), 'family' => explode('-', rg_face_key($r->TfT1, $r->TfW1))[0],
			'width' => intval($r->TfW1),
		);
	}
	return $out;
}

// Distance groups of the competition (Competition › Distances), in IANSEO's table order.
function rg_distance_groups_of($tour) {
	$n = max(1, min(8, intval($tour->ToNumDist)));
	$rows = array();
	$q = safe_r_sql("select * from TournamentDistances where TdTournament=" . intval($tour->ToId)
		. " and TdType=" . intval($tour->ToType) . " order by TdClasses");
	while ($r = safe_fetch($q)) {
		$names = $metres = array();
		for ($i = 1; $i <= $n; $i++) {
			$names[] = (string)$r->{'Td' . $i};
			$metres[] = intval($r->{'TdDist' . $i} ?? 0);
		}
		$rows[] = array('pattern' => (string)$r->TdClasses, 'names' => $names, 'metres' => $metres);
	}
	return rg_distance_groups($rows);
}

/**
 * Everything places are computed from, read once per request: sessions, divisions, classes, faces, distances, and
 * the categories (division + class) with their distance and faces.
 * categories: ["DivClass" => {division, class, distance, faces: [faceId…] (default first)}]
 * faceKeys:   [key => {key, family, width, names: [TfName…]}]  physical faces in use
 * couples:    [key => {distance, face, categories: [DivClass…], defaultFor: [DivClass…]}]
 */
function rg_reference($TourId) {
	static $cache = array();
	$TourId = intval($TourId);
	if (isset($cache[$TourId])) return $cache[$TourId];
	$tour = rg_tour($TourId);
	$sessions = rg_sessions($TourId);
	$divisions = rg_divisions($TourId);
	$classes = rg_classes($TourId);
	$faces = rg_faces($TourId);
	$groups = $tour ? rg_distance_groups_of($tour) : array();
	$byId = array();
	foreach ($faces as $f) $byId[$f['id']] = $f;
	$categories = $faceKeys = $couples = array();
	foreach ($divisions as $d) {
		foreach ($classes as $c) {
			if ($c['divisions'] and !in_array($d['id'], $c['divisions'], true)) continue;
			$cat = $d['id'] . $c['id'];
			$distance = rg_distance_for($d['id'], $c['id'], $groups);
			$offered = rg_faces_for($faces, $d['id'], $c['id']);
			$categories[$cat] = array('division' => $d['id'], 'class' => $c['id'], 'distance' => $distance,
				'faces' => array_column($offered, 'id'));
			foreach ($offered as $i => $f) {
				if (!isset($faceKeys[$f['key']])) $faceKeys[$f['key']] = array('key' => $f['key'], 'family' => $f['family'], 'width' => $f['width'], 'names' => array());
				if (!in_array($f['name'], $faceKeys[$f['key']]['names'], true)) $faceKeys[$f['key']]['names'][] = $f['name'];
				$key = rg_couple($distance, $f['key']);
				if ($key === null) continue;
				if (!isset($couples[$key])) $couples[$key] = array('distance' => $distance, 'face' => $f['key'], 'categories' => array(), 'defaultFor' => array());
				if (!in_array($cat, $couples[$key]['categories'], true)) $couples[$key]['categories'][] = $cat;
				if ($i === 0) $couples[$key]['defaultFor'][] = $cat;
			}
		}
	}
	ksort($couples);
	return $cache[$TourId] = array(
		'tour' => $tour, 'sessions' => $sessions, 'divisions' => $divisions, 'classes' => $classes,
		'faces' => $faces, 'facesById' => $byId, 'groups' => $groups,
		'distances' => array_values(array_unique(array_column($groups, 'label'))),
		'categories' => $categories, 'faceKeys' => $faceKeys, 'couples' => $couples,
	);
}

// Couple (distance, physical face) of an archer: the face chosen (TfId), else the category's default face.
function rg_couple_of($ref, $div, $class, $faceId) {
	$cat = $ref['categories'][trim($div) . trim($class)] ?? null;
	if (!$cat) return null;
	$faceId = intval($faceId);
	if (!$faceId or !isset($ref['facesById'][$faceId])) $faceId = $cat['faces'][0] ?? 0;
	if (!$faceId or !isset($ref['facesById'][$faceId])) return null;
	return rg_couple($cat['distance'], $ref['facesById'][$faceId]['key']);
}

// ---------- entries of IANSEO ----------

// Every entry of the competition in a qualification session: [{id, code, division, class, face, session, target, athlete}]
// (target: number in IANSEO's target plan, 0 when not placed).
function rg_entries($TourId) {
	$out = array();
	$q = safe_r_sql("select EnId, EnCode, EnDivision, EnClass, EnTargetFace, EnAthlete, QuSession, QuTarget from Entries
		inner join Qualifications on QuId=EnId where EnTournament=" . intval($TourId) . " and QuSession>0");
	while ($r = safe_fetch($q)) {
		$out[] = array('id' => intval($r->EnId), 'code' => strtoupper((string)$r->EnCode), 'division' => (string)$r->EnDivision,
			'class' => (string)$r->EnClass, 'face' => intval($r->EnTargetFace), 'session' => intval($r->QuSession),
			'target' => intval($r->QuTarget), 'athlete' => intval($r->EnAthlete) === 1);
	}
	return $out;
}

/**
 * Places taken: every archer entered in IANSEO (any origin and status, as IANSEO's own session check), plus the units
 * holding a place: pending ones not yet in IANSEO, and offered places until their answer date (rg_held_session()).
 * Validated units count through their entry; the waiting list holds no place.
 */
function rg_occupants($ref, $entries, $requests) {
	$entered = array();
	$out = array();
	$today = date('Y-m-d');
	foreach ($entries as $e) {
		if (!$e['athlete']) continue;
		$entered[rg_license_key($e['code']) . '|' . $e['session']] = true;
		$out[] = array('session' => $e['session'], 'division' => $e['division'], 'n' => 1, 'target' => $e['target'] ?? 0,
			'couple' => rg_couple_of($ref, $e['division'], $e['class'], $e['face']));
	}
	foreach ($requests as $r) {
		// file rows in error (unknown license, session or category…) take no place until fixed
		if ($r['excluded'] or rg_file_status_of($r['data'] ?? null) === 'error') continue;
		$couple = rg_couple_of($ref, $r['division'], $r['class'], $r['face']);
		foreach ($r['units'] as $u) {
			$session = rg_held_session($u, $today);
			if (!$session or isset($entered[rg_license_key($r['code']) . '|' . $session])) continue;
			$out[] = array('session' => $session, 'division' => $r['division'], 'couple' => $couple, 'n' => 1);
		}
	}
	return $out;
}

function rg_places_of($ref, $settings, $entries, $requests) {
	return rg_places($ref['sessions'], rg_occupants($ref, $entries, $requests),
		array('quotas' => $settings['quotas'], 'configs' => $settings['configs'], 'layout' => $settings['layout'],
			'deduced' => $settings['deduceLayout']));
}

// For JSON: the maps of each session must reach JavaScript as {} even when empty.
function rg_places_json($places) {
	foreach ($places as &$p) {
		foreach (array('divisions', 'couples', 'outside', 'sizes') as $k) if (!$p[$k]) $p[$k] = new stdClass();
	}
	unset($p);
	return $places ?: new stdClass();
}

// ---------- license database ----------

/**
 * License lookup, with the same query as Partecipants/ListLoad.php (exact LueCode + competition IOC code,
 * ORDER BY LueDefault DESC) on both forms of the license: the code returned is the table's, so the import finds the
 * same archer. Validity like Partecipants/SearchArcher.php: status 5 when the license expires before the competition.
 */
function rg_lookup($tour, $code) {
	$in = implode(',', array_map('StrSafe_DB', rg_license_variants($code)));
	$r = safe_fetch(safe_r_sql("select * from LookUpEntries where LueCode in ($in) and LueIocCode=" . StrSafe_DB($tour->ToIocCode)
		. " order by LueDefault desc limit 1"));
	return $r ? rg_archer_row($tour, $r) : null;
}

function rg_archer_row($tour, $r) {
	$status = intval($r->LueStatus);
	if ($r->LueStatusValidUntil and $r->LueStatusValidUntil != '0000-00-00' and $tour->ToWhenFrom > $r->LueStatusValidUntil) $status = 5;
	$label = get_text('Status_' . $status);
	return array(
		'code' => strtoupper((string)$r->LueCode),
		'lastName' => (string)$r->LueFamilyName,
		'firstName' => (string)$r->LueName,
		'sex' => intval($r->LueSex),
		'para' => intval($r->LueClassified) > 0,
		'dob' => ($r->LueCtrlCode and $r->LueCtrlCode != '0000-00-00') ? (string)$r->LueCtrlCode : '',
		'club' => (string)($r->LueCoShort ?: $r->LueCoDescr),
		'division' => (string)$r->LueDivision,
		'status' => $status,
		'statusLabel' => $label ? strip_tags($label) : (string)$status,
		'valid' => in_array($status, array(0, 1), true),
	);
}

// Search by license number (either form) or by name ("NAME", "NAME First name").
function rg_search($tour, $q) {
	$q = trim((string)$q);
	if ($q === '') return array();
	if (rg_valid_license($q)) {
		$a = rg_lookup($tour, $q);
		return $a ? array($a) : array();
	}
	$words = preg_split('/\s+/u', $q);
	$res = array();
	foreach (array(array($words[0], implode(' ', array_slice($words, 1))), array($q, '')) as $try) {
		if (mb_strlen($try[0]) < 2) continue;
		$sql = "select * from LookUpEntries where LueIocCode=" . StrSafe_DB($tour->ToIocCode)
			. " and LueFamilyName like " . StrSafe_DB(str_replace(array('%', '_'), array('\%', '\_'), $try[0]) . '%');
		if ($try[1] !== '') $sql .= " and LueName like " . StrSafe_DB(str_replace(array('%', '_'), array('\%', '\_'), $try[1]) . '%');
		$r = safe_r_sql($sql . " order by LueFamilyName, LueName, LueDefault desc limit 30");
		while ($row = safe_fetch($r)) {
			$code = strtoupper((string)$row->LueCode);
			if (!isset($res[$code])) $res[$code] = rg_archer_row($tour, $row);
		}
		if ($res) break;
	}
	return array_values($res);
}

/**
 * Class the archer will be entered in for a division: their age class, computed like ListLoad does
 * (calculateAgeClass(): age = year of the competition end − birth year, classes ordered by ClViewOrder). ListLoad keeps
 * a class that is one of the age classes, so the import agrees. Returns ['id', 'name'] or null.
 */
function rg_class_for($tour, $dob, $sex, $div) {
	if (!$dob) return null;
	$age = intval(substr($tour->ToWhenTo, 0, 4)) - intval(substr($dob, 0, 4));
	$r = safe_fetch(safe_r_sql("select distinct ClId, ClDescription from Classes
		inner join Divisions on DivTournament=ClTournament and DivAthlete=ClAthlete and DivId=" . StrSafe_DB($div) . "
		where ClTournament=" . intval($tour->ToId) . " and DivAthlete='1'
			and (ClDivisionsAllowed='' or find_in_set(DivId, ClDivisionsAllowed))
			and ClSex in (-1, " . intval($sex) . ")
			and ClAgeFrom<=$age and ClAgeTo>=$age
		order by ClViewOrder, DivViewOrder limit 1"));
	return $r ? array('id' => (string)$r->ClId, 'name' => (string)$r->ClDescription) : null;
}

// Every age class of the archer for a division, in ListLoad's order: the classes List load accepts for them.
function rg_age_classes($tour, $dob, $sex, $div) {
	if (!$dob) return array();
	$age = intval(substr($tour->ToWhenTo, 0, 4)) - intval(substr($dob, 0, 4));
	$out = array();
	$q = safe_r_sql("select distinct ClId from Classes
		inner join Divisions on DivTournament=ClTournament and DivAthlete=ClAthlete and DivId=" . StrSafe_DB($div) . "
		where ClTournament=" . intval($tour->ToId) . " and DivAthlete='1'
			and (ClDivisionsAllowed='' or find_in_set(DivId, ClDivisionsAllowed))
			and ClSex in (-1, " . intval($sex) . ") and ClAgeFrom<=$age and ClAgeTo>=$age
		order by ClViewOrder, DivViewOrder");
	while ($r = safe_fetch($q)) $out[] = (string)$r->ClId;
	return $out;
}

// ---------- requests ----------

// Requests of a competition with their units (module tables only), by id.
function rg_requests_raw($TourId) {
	$TourId = intval($TourId);
	$out = array();
	$q = safe_r_sql("select * from RegRequests where RqTournament=$TourId order by RqRegistered, RqId");
	while ($r = safe_fetch($q)) {
		$out[intval($r->RqId)] = array(
			'id' => intval($r->RqId), 'source' => (string)$r->RqSource, 'key' => (string)$r->RqKey,
			'code' => strtoupper((string)$r->RqCode), 'lastName' => (string)$r->RqLastName, 'firstName' => (string)$r->RqFirstName,
			'sex' => intval($r->RqSex), 'dob' => (string)$r->RqDob, 'club' => (string)$r->RqClub,
			'division' => (string)$r->RqDivision, 'class' => (string)$r->RqClass, 'face' => intval($r->RqFace),
			'email' => (string)$r->RqEmail, 'lang' => (string)$r->RqLang, 'comment' => (string)$r->RqComment, 'note' => (string)$r->RqNote,
			// ISO 8601 with offset: IANSEO runs PHP in UTC, the browser shows local time
			'registered' => date('c', strtotime($r->RqRegistered)),
			'excluded' => intval($r->RqExcluded) === 1, 'exclReason' => (string)$r->RqExclReason,
			// file source: what was read, its issues and the organiser's corrections (file.php)
			'data' => $r->RqSource === 'file' ? (json_decode((string)$r->RqData, true) ?: null) : null,
			'units' => array(),
		);
	}
	$q = safe_r_sql("select * from RegUnits where UnTournament=$TourId order by UnSession");
	while ($u = safe_fetch($q)) {
		if (!isset($out[intval($u->UnRequest)])) continue;
		$out[intval($u->UnRequest)]['units'][] = array(
			'id' => intval($u->UnId), 'session' => intval($u->UnSession), 'state' => intval($u->UnState),
			'priority' => intval($u->UnPriority), 'offered' => intval($u->UnOffered), 'until' => (string)$u->UnUntil,
			'from' => intval($u->UnFrom), 'forced' => intval($u->UnForced) === 1, 'waited' => intval($u->UnWaited) === 1,
			'notified' => intval($u->UnNotified),
			'imported' => $u->UnImported ? date('c', strtotime($u->UnImported)) : null,
			'decided' => $u->UnDecided ? date('c', strtotime($u->UnDecided)) : null,
		);
	}
	return $out;
}

/**
 * Requests for the admin page: units with their state in IANSEO (rg_compare()), the rank on the waiting list, and the
 * archer's sessions entered in IANSEO outside the request.
 */
function rg_requests_view($ref, $requests, $entries) {
	$cmp = rg_compare(array_values($requests), $entries);
	$waiting = array();
	foreach ($requests as $r) {
		foreach ($r['units'] as $u) {
			if ($u['state'] === RG_WAITING and !$r['excluded']) {
				$waiting[$u['session']][] = array('id' => $u['id'], 'priority' => $u['priority'], 'registered' => $r['registered']);
			}
		}
	}
	$rank = array();
	foreach ($waiting as $list) foreach (rg_waitlist_sort($list) as $i => $w) $rank[$w['id']] = $i + 1;
	$today = date('Y-m-d');
	$out = array();
	foreach ($requests as $r) {
		$c = $cmp[$r['id']];
		foreach ($r['units'] as &$u) {
			$u['ianseo'] = $c['units'][$u['id']] ?? '';
			$u['rank'] = $rank[$u['id']] ?? null;
			$u['expired'] = rg_proposal_expired($u, $today);
		}
		unset($u);
		$r['elsewhere'] = $c['elsewhere'];
		$r['toDelete'] = $c['toDelete'];
		$r['couple'] = rg_couple_of($ref, $r['division'], $r['class'], $r['face']);
		$r['faceName'] = $r['face'] ? ($ref['facesById'][$r['face']]['name'] ?? '') : '';
		$out[] = $r;
	}
	return $out;
}

// Archers entered in IANSEO without a request of the module, per session (entered by hand in IANSEO).
function rg_outside_counts($entries, $requests) {
	$known = array();
	foreach ($requests as $r) $known[rg_license_key($r['code'])] = true;
	$out = array();
	foreach ($entries as $e) {
		if ($e['athlete'] and !isset($known[rg_license_key($e['code'])])) $out[$e['session']] = ($out[$e['session']] ?? 0) + 1;
	}
	return $out;
}

/**
 * Everything the form of the manual addition (and, later, the public form) offers to an identified archer:
 * divisions (para ones only to classified archers) with the archer's class, the faces of the category, and for each
 * face the availability of each session: [order => {reason, free}], reason '' or one of rg_unavailable(), 'already'
 * when the archer is in it; free = the places left for this bow type and face (session, quota and couple).
 */
function rg_archer_offer($TourId, $archer, $sessionsOffered = null, $divisionsOffered = null) {
	$ref = rg_reference($TourId);
	$settings = rg_settings($TourId, $ref);
	$requests = rg_requests_raw($TourId);
	$entries = rg_entries($TourId);
	$places = rg_places_of($ref, $settings, $entries, $requests);
	$taken = rg_taken_sessions($archer['code'], $entries, $requests);
	$divisions = array();
	foreach ($ref['divisions'] as $d) {
		if ($divisionsOffered and !in_array($d['id'], $divisionsOffered, true)) continue;
		if ($d['para'] and empty($archer['para'])) continue;
		$class = rg_class_for($ref['tour'], $archer['dob'], $archer['sex'], $d['id']);
		if (!$class) continue;
		$faces = array();
		foreach ($ref['categories'][$d['id'] . $class['id']]['faces'] ?? array() as $faceId) {
			$f = $ref['facesById'][$faceId];
			$couple = rg_couple_of($ref, $d['id'], $class['id'], $faceId);
			$avail = array();
			foreach ($ref['sessions'] as $s) {
				if ($sessionsOffered !== null and !in_array($s['order'], $sessionsOffered, true)) continue;
				$p = $places[$s['order']] ?? null;
				$free = $p ? $p['free'] : 0;
				if ($p and isset($p['divisions'][$d['id']])) $free = min($free, $p['divisions'][$d['id']]['free']);
				if (($cf = rg_couple_free($p, $couple)) !== null) $free = min($free, $cf);
				$avail[$s['order']] = array('reason' => in_array($s['order'], $taken, true) ? 'already' : rg_unavailable($p, $d['id'], $couple), 'free' => $free);
			}
			$faces[] = array('id' => $faceId, 'name' => $f['name'], 'key' => $f['key'], 'couple' => $couple, 'sessions' => $avail ?: new stdClass());
		}
		$divisions[] = array('id' => $d['id'], 'name' => $d['name'], 'para' => $d['para'], 'class' => $class, 'faces' => $faces);
	}
	return array('archer' => $archer, 'divisions' => $divisions);
}

// Sessions in which this license already has an entry, or a unit that is not refused nor withdrawn.
function rg_taken_sessions($code, $entries, $requests) {
	$key = rg_license_key($code);
	$taken = array();
	foreach ($entries as $e) if (rg_license_key($e['code']) === $key) $taken[$e['session']] = true;
	foreach ($requests as $r) {
		if ($r['excluded'] or rg_license_key($r['code']) !== $key) continue;
		foreach ($r['units'] as $u) {
			if (in_array($u['state'], array(RG_REFUSED, RG_WITHDRAWN), true)) continue;
			$taken[$u['session']] = true;
			if ($u['state'] === RG_PROPOSED and $u['offered']) $taken[$u['offered']] = true;
		}
	}
	return array_keys($taken);
}

/**
 * Proposes a place to the archer of a unit (waiting list or pending): another session ($to ≠ its session), or the
 * freed place of its own session ($to = its session). The place is held until $until (yyyy-mm-dd, default: today +
 * the proposalDays setting). Checked under the competition's lock; $force books it even without a free place.
 * Returns the unit's request id.
 */
function rg_propose($TourId, $unitId, $to, $until = '', $force = false) {
	$TourId = intval($TourId);
	$ref = rg_reference($TourId);
	$to = intval($to);
	if (!in_array($to, array_column($ref['sessions'], 'order'), true)) rg_fail('session');
	$settings = rg_settings($TourId, $ref);
	if ($until === '') $until = date('Y-m-d', time() + 86400 * $settings['proposalDays']);
	if (!rg_valid_date($until) or $until < date('Y-m-d')) rg_fail('until');
	if (!rg_lock($TourId)) rg_fail('busy');
	try {
		$requests = rg_requests_raw($TourId);
		$entries = rg_entries($TourId);
		$req = $unit = null;
		foreach ($requests as $r) foreach ($r['units'] as $u) if ($u['id'] === intval($unitId)) { $req = $r; $unit = $u; }
		if (!$unit or $req['excluded'] or !in_array($unit['state'], array(RG_WAITING, RG_PENDING), true)) rg_fail('notFound');
		if ($to !== $unit['session'] and in_array($to, rg_taken_sessions($req['code'], $entries, $requests), true)) rg_fail('already', array('n' => $to));
		// its own pending place does not count against it
		$others = $requests;
		foreach ($others[$req['id']]['units'] as &$u) if ($u['id'] === $unit['id']) $u['state'] = RG_WAITING;
		unset($u);
		$places = rg_places_of($ref, $settings, $entries, $others);
		$reason = rg_unavailable($places[$to] ?? null, $req['division'], rg_couple_of($ref, $req['division'], $req['class'], $req['face']));
		if ($reason !== '' and !$force) rg_fail('unavailable', array('n' => $to, 'reason' => rg_t('reason.' . $reason)));
		safe_w_sql("update RegUnits set UnState=" . RG_PROPOSED . ", UnOffered=$to, UnUntil=" . StrSafe_DB($until)
			. ", UnSentAt=" . StrSafe_DB(date('Y-m-d H:i:s')) . ", UnForced=" . ($reason !== '' ? 1 : 0)
			. ", UnWaited=if(UnState=" . RG_WAITING . ", 1, UnWaited)"
			. " where UnTournament=$TourId and UnId=" . intval($unit['id']));
		return $req['id'];
	} finally {
		rg_unlock($TourId);
	}
}

// Answer of the archer to a proposal, entered by the organiser (rg_answer_changes()).
function rg_answer($TourId, $unitId, $answer) {
	$TourId = intval($TourId);
	$u = safe_fetch(safe_r_sql("select * from RegUnits where UnTournament=$TourId and UnId=" . intval($unitId)));
	if (!$u) rg_fail('notFound');
	$ch = rg_answer_changes(array('state' => intval($u->UnState), 'session' => intval($u->UnSession),
		'offered' => intval($u->UnOffered), 'waited' => intval($u->UnWaited)), (string)$answer);
	if (!$ch) rg_fail('invalid');
	$target = intval($ch['unit']['session'] ?? $u->UnSession);
	if ($target !== intval($u->UnSession)) {
		$dup = safe_fetch(safe_r_sql("select UnId, UnState from RegUnits where UnRequest=" . intval($u->UnRequest) . " and UnSession=$target"));
		// the request already has this session (refused or withdrawn earlier): that row goes, this one moves there
		if ($dup) safe_w_sql("delete from RegUnits where UnId=" . intval($dup->UnId) . " and UnState in (" . RG_REFUSED . "," . RG_WITHDRAWN . ")");
	}
	$set = array();
	foreach ($ch['unit'] as $k => $v) {
		$col = array('state' => 'UnState', 'session' => 'UnSession', 'from' => 'UnFrom', 'offered' => 'UnOffered', 'until' => 'UnUntil', 'sentAt' => 'UnSentAt')[$k];
		$set[] = $col . '=' . ($v === null ? 'NULL' : intval($v));
	}
	$set[] = 'UnDecided=' . StrSafe_DB(date('Y-m-d H:i:s'));
	$set[] = 'UnNotified=0';
	safe_w_sql("update RegUnits set " . implode(', ', $set) . " where UnTournament=$TourId and UnId=" . intval($u->UnId));
	if ($ch['add']) {
		$a = $ch['add'];
		safe_w_sql("delete from RegUnits where UnRequest=" . intval($u->UnRequest) . " and UnSession=" . intval($a['session'])
			. " and UnState in (" . RG_REFUSED . "," . RG_WITHDRAWN . ")");
		safe_w_sql("insert into RegUnits set UnRequest=" . intval($u->UnRequest) . ", UnTournament=$TourId, UnSession=" . intval($a['session'])
			. ", UnState=" . intval($a['state']) . ", UnFrom=" . intval($a['from']) . ", UnWaited=1, UnCreated=" . StrSafe_DB(date('Y-m-d H:i:s')));
	}
}

/**
 * Adds a request by hand (source "manual"). $in: code, division, face (TfId, 0 = default), sessions [n…],
 * wait [n…] (full sessions put on the waiting list), force [n…] (full sessions booked anyway), email, comment, note.
 * The archer must be in the license database. Places are checked again and booked under the competition's lock.
 * Returns the request id.
 */
function rg_add_manual($TourId, $in) {
	$ref = rg_reference($TourId);
	$tour = $ref['tour'];
	if (!rg_valid_license($in['code'] ?? '')) rg_fail('licenseInvalid');
	$archer = rg_lookup($tour, $in['code']);
	if (!$archer) rg_fail('licenseUnknown');
	$division = (string)($in['division'] ?? '');
	$offer = rg_archer_offer($TourId, $archer);
	$div = null;
	foreach ($offer['divisions'] as $d) if ($d['id'] === $division) $div = $d;
	if (!$div) rg_fail('division');
	$faceId = intval($in['face'] ?? 0);
	if ($faceId and !in_array($faceId, array_column($div['faces'], 'id'), true)) rg_fail('face');
	$email = trim((string)($in['email'] ?? ''));
	if ($email !== '' and !rg_valid_email($email)) rg_fail('email');
	$sessions = array_values(array_unique(array_map('intval', (array)($in['sessions'] ?? array()))));
	if (!$sessions) rg_fail('noSession');
	$orders = array_column($ref['sessions'], 'order');
	foreach ($sessions as $s) if (!in_array($s, $orders, true)) rg_fail('session');
	$wait = array_map('intval', (array)($in['wait'] ?? array()));
	$force = array_map('intval', (array)($in['force'] ?? array()));

	if (!rg_lock($TourId)) rg_fail('busy');
	try {
		$settings = rg_settings($TourId, $ref);
		$requests = rg_requests_raw($TourId);
		$entries = rg_entries($TourId);
		$places = rg_places_of($ref, $settings, $entries, $requests);
		$taken = rg_taken_sessions($archer['code'], $entries, $requests);
		$couple = rg_couple_of($ref, $division, $div['class']['id'], $faceId);
		$units = array();
		foreach ($sessions as $s) {
			if (in_array($s, $taken, true)) rg_fail('already', array('n' => $s));
			$reason = rg_unavailable($places[$s] ?? null, $division, $couple);
			if ($reason === '' or in_array($s, $force, true)) $units[$s] = array('state' => RG_PENDING, 'forced' => $reason !== '');
			elseif (in_array($s, $wait, true)) $units[$s] = array('state' => RG_WAITING, 'forced' => false);
			else rg_fail('unavailable', array('n' => $s, 'reason' => rg_t('reason.' . $reason)));
		}
		$now = date('Y-m-d H:i:s');
		$data = array(
			'source' => 'manual', 'key' => bin2hex(random_bytes(8)), 'code' => $archer['code'],
			'lastName' => $archer['lastName'], 'firstName' => $archer['firstName'], 'sex' => $archer['sex'], 'dob' => $archer['dob'],
			'club' => $archer['club'], 'division' => $division, 'class' => $div['class']['id'], 'face' => $faceId,
			'email' => $email, 'lang' => rg_lang(), 'comment' => rg_clean_text($in['comment'] ?? '', 1000),
			'note' => rg_clean_text($in['note'] ?? '', 1000), 'registered' => $now,
		);
		return rg_insert_request($TourId, $data, $units);
	} finally {
		rg_unlock($TourId);
	}
}

// Inserts a request and its units ([session => {state, forced}]). Returns the request id.
function rg_insert_request($TourId, $d, $units) {
	$TourId = intval($TourId);
	$now = date('Y-m-d H:i:s');
	$s = function ($v, $max) { return StrSafe_DB(mb_substr((string)$v, 0, $max)); };
	safe_w_sql("insert into RegRequests set RqTournament=$TourId, RqSource=" . $s($d['source'], 8) . ", RqKey=" . $s($d['key'], 64)
		. ", RqCode=" . $s($d['code'], 25) . ", RqLastName=" . $s($d['lastName'], 60) . ", RqFirstName=" . $s($d['firstName'], 60)
		. ", RqSex=" . intval($d['sex']) . ", RqDob=" . (rg_valid_date($d['dob']) ? StrSafe_DB($d['dob']) : 'NULL')
		. ", RqClub=" . $s($d['club'], 80) . ", RqDivision=" . $s($d['division'], 4) . ", RqClass=" . $s($d['class'], 6)
		. ", RqFace=" . intval($d['face']) . ", RqEmail=" . $s($d['email'], 100) . ", RqLang=" . $s($d['lang'], 5)
		. ", RqComment=" . $s($d['comment'], 1000) . ", RqNote=" . $s($d['note'], 1000)
		. ", RqRegistered=" . StrSafe_DB($d['registered']) . ", RqCreated=" . StrSafe_DB($now) . ", RqUpdated=" . StrSafe_DB($now));
	$id = intval(safe_w_last_id());
	foreach ($units as $session => $u) {
		safe_w_sql("insert into RegUnits set UnRequest=$id, UnTournament=$TourId, UnSession=" . intval($session)
			. ", UnState=" . intval($u['state']) . ", UnForced=" . (empty($u['forced']) ? 0 : 1)
			. ", UnWaited=" . ($u['state'] === RG_WAITING ? 1 : 0) . ", UnCreated=" . StrSafe_DB($now));
	}
	return $id;
}

// Units of the competition among $ids, with their request: [{unit row + request row}].
function rg_units_of($TourId, $ids, $states = null) {
	$ids = array_values(array_filter(array_map('intval', (array)$ids)));
	if (!$ids) return array();
	$out = array();
	$q = safe_r_sql("select * from RegUnits where UnTournament=" . intval($TourId) . " and UnId in (" . implode(',', $ids) . ")"
		. ($states !== null ? " and UnState in (" . implode(',', array_map('intval', $states)) . ")" : '') . " order by UnId");
	while ($u = safe_fetch($q)) $out[] = $u;
	if (!$out) return array();
	$req = array();
	$q = safe_r_sql("select * from RegRequests where RqTournament=" . intval($TourId) . " and RqId in ("
		. implode(',', array_unique(array_map(function ($u) { return intval($u->UnRequest); }, $out))) . ")");
	while ($r = safe_fetch($q)) $req[intval($r->RqId)] = $r;
	$res = array();
	foreach ($out as $u) if (isset($req[intval($u->UnRequest)])) $res[] = array('unit' => $u, 'request' => $req[intval($u->UnRequest)]);
	return $res;
}

/**
 * "List load" lines for units $ids: pending ones, waiting-list ones (entering from the waiting list = validating), and
 * validated ones whose entry is missing in IANSEO (import again). The units are marked validated.
 * A unit whose archer already has an entry in that session is only marked (no second entry). Places are not checked:
 * the organiser decides (the page warns before going over).
 */
function rg_validate($TourId, $ids) {
	$TourId = intval($TourId);
	$ref = rg_reference($TourId);
	$rows = rg_units_of($TourId, $ids, array(RG_PENDING, RG_WAITING, RG_VALIDATED));
	if (!$rows) return array('lines' => array(), 'ids' => array());
	$entries = rg_entries($TourId);
	$has = array();
	foreach ($entries as $e) $has[rg_license_key($e['code']) . '|' . $e['session']] = true;
	$lines = array();
	$done = array();
	foreach ($rows as $row) {
		$u = $row['unit'];
		$r = $row['request'];
		// file rows: only ready ones (no error, warnings accepted)
		if (intval($r->RqExcluded) or ($r->RqSource === 'file' and rg_file_status_of(json_decode((string)$r->RqData, true)) !== 'ok')) continue;
		$done[] = intval($u->UnId);
		if (isset($has[rg_license_key($r->RqCode) . '|' . intval($u->UnSession)])) continue;
		$lines[] = array(
			'code' => $r->RqCode, 'session' => intval($u->UnSession), 'division' => $r->RqDivision, 'class' => $r->RqClass,
			'faceIndex' => intval($r->RqFace) ? rg_face_index($ref['faces'], $r->RqDivision, $r->RqClass, intval($r->RqFace)) : null,
			'email' => $r->RqEmail,
		);
	}
	if ($done) {
		$now = StrSafe_DB(date('Y-m-d H:i:s'));
		// MySQL applies the assignments in order: the ones reading UnState come before it changes. Importing again a
		// validated unit keeps its decision date and its "email sent" flag.
		safe_w_sql("update RegUnits set UnNotified=if(UnState=" . RG_VALIDATED . ", UnNotified, 0)"
			. ", UnDecided=if(UnState=" . RG_VALIDATED . " and UnDecided is not null, UnDecided, $now)"
			. ", UnState=" . RG_VALIDATED . ", UnImported=$now"
			. " where UnTournament=$TourId and UnId in (" . implode(',', $done) . ")");
	}
	// entries these archers already have, per division and class (they count in the ##TARGET## lines)
	return array('lines' => rg_build_lines($lines, rg_existing_entries($entries, $lines)), 'ids' => $done);
}

// Entries already in the competition per "code|division|class" of the lines to send (for the ##TARGET## lines).
function rg_existing_entries($entries, $lines) {
	$want = array();
	foreach ($lines as $l) $want[rg_line_value($l['code']) . '|' . $l['division'] . '|' . $l['class']] = true;
	$out = array();
	foreach ($entries as $e) {
		$k = rg_line_value($e['code']) . '|' . $e['division'] . '|' . $e['class'];
		if (isset($want[$k])) $out[$k] = ($out[$k] ?? 0) + 1;
	}
	return $out;
}

// Changes the state of units (refuse, back to pending, withdraw, waiting list). A new decision resets "email sent".
function rg_set_state($TourId, $ids, $state, $from = null) {
	$ids = array_values(array_filter(array_map('intval', (array)$ids)));
	if (!$ids or !in_array($state, RG_STATES, true)) return 0;
	$now = StrSafe_DB(date('Y-m-d H:i:s'));
	safe_w_sql("update RegUnits set UnNotified=if(UnState=" . intval($state) . ", UnNotified, 0), UnState=" . intval($state)
		. ", UnDecided=" . ($state === RG_PENDING ? 'NULL' : $now)
		. ($state === RG_WAITING ? ', UnWaited=1' : '')
		. " where UnTournament=" . intval($TourId) . " and UnId in (" . implode(',', $ids) . ")"
		. ($from !== null ? " and UnState in (" . implode(',', array_map('intval', $from)) . ")" : ''));
	return safe_w_affected_rows();
}

function rg_set_priority($TourId, $ids, $priority) {
	$ids = array_values(array_filter(array_map('intval', (array)$ids)));
	if (!$ids or !in_array(intval($priority), RG_PRIORITIES, true)) return 0;
	safe_w_sql("update RegUnits set UnPriority=" . intval($priority)
		. " where UnTournament=" . intval($TourId) . " and UnId in (" . implode(',', $ids) . ")");
	return safe_w_affected_rows();
}

// Organiser's private note on a request: never shown to the archer nor sent by email.
function rg_set_note($TourId, $id, $note) {
	safe_w_sql("update RegRequests set RqNote=" . StrSafe_DB(rg_clean_text($note, 1000)) . ", RqUpdated=" . StrSafe_DB(date('Y-m-d H:i:s'))
		. " where RqTournament=" . intval($TourId) . " and RqId=" . intval($id));
	return safe_w_affected_rows();
}

/**
 * Deletes a request added by mistake: only when none of its units was ever sent to IANSEO (otherwise refusing it keeps
 * the trace, and the comparison flags the entries to delete in IANSEO).
 */
function rg_delete_request($TourId, $id) {
	$TourId = intval($TourId);
	$id = intval($id);
	$r = safe_fetch(safe_r_sql("select RqId from RegRequests where RqTournament=$TourId and RqId=$id"));
	if (!$r) rg_fail('notFound');
	$n = safe_fetch(safe_r_sql("select count(*) as n from RegUnits where UnRequest=$id and UnImported is not null"));
	if (intval($n->n)) rg_fail('hasEntries');
	safe_w_sql("delete from RegUnits where UnTournament=$TourId and UnRequest=$id");
	safe_w_sql("delete from RegRequests where RqTournament=$TourId and RqId=$id");
}

// ---------- admin page context ----------

function rg_context($TourId) {
	global $CFG;
	$TourId = intval($TourId);
	// validated archers now in IANSEO (back from List load's report) get their email (Mailer)
	rg_notify_validated($TourId);
	$ref = rg_reference($TourId);
	$settings = rg_settings($TourId, $ref);
	$requests = rg_requests_raw($TourId);
	$entries = rg_entries($TourId);
	$tour = $ref['tour'];
	$lookup = safe_fetch(safe_r_sql("select count(*) as n from LookUpEntries where LueIocCode=" . StrSafe_DB($tour->ToIocCode)));
	// couples of the archers already there (IANSEO and module, waiting list included): the suggested configurations
	$used = array();
	foreach ($entries as $e) if ($e['athlete']) $used[rg_couple_of($ref, $e['division'], $e['class'], $e['face'])] = true;
	foreach ($requests as $r) if (!$r['excluded']) $used[rg_couple_of($ref, $r['division'], $r['class'], $r['face'])] = true;
	$couples = array();
	foreach ($ref['couples'] as $key => $c) $couples[] = array('key' => $key, 'used' => isset($used[$key])) + $c;
	$version = rg_version_info();
	$isAdmin = hasFullACL(AclRoot, '', AclReadWrite);
	rg_base_url(true);
	$keys = rg_turnstile_keys();
	return array(
		'mailer' => rg_mailer_info($TourId),
		'image' => array(
			// public address of the image; the hash busts the preview's cache when something drawn changes
			'publicUrl' => ($base = rg_base_url()) !== '' ? $base . 'public/image.php?c=' . rawurlencode($tour->ToCode) : '',
			'gd' => function_exists('imagecreatetruecolor'),
			'hash' => substr(sha1(json_encode(array($settings['image'], rg_places_of($ref, $settings, $entries, $requests), $tour->ToName))), 0, 12),
		),
		'form' => array(
			'publicUrl' => rg_public_url($tour->ToCode),
			'closed' => rg_form_closed($tour, $settings),
			'turnstile' => $keys['site'] !== '' and $keys['secret'] !== '',
			'https' => rg_is_https() || rg_is_local(),
			'turnstileSite' => $isAdmin ? $keys['site'] : '',
			'trustCf' => (bool)rg_param_get(0, 'trustCf', false),
			'formUrl' => $isAdmin ? (string)rg_param_get(0, 'formUrl', '') : '',
		),
		'lang' => rg_lang(),
		'tour' => array('code' => $tour->ToCode, 'name' => $tour->ToName, 'ioc' => $tour->ToIocCode, 'from' => $tour->ToWhenFrom, 'to' => $tour->ToWhenTo),
		'sessions' => $ref['sessions'],
		'divisions' => $ref['divisions'],
		'distances' => $ref['distances'],
		'faceKeys' => array_values($ref['faceKeys']),
		'couples' => $couples,
		'settings' => rg_settings_json($settings),
		'places' => rg_places_json(rg_places_of($ref, $settings, $entries, $requests)),
		'outside' => rg_outside_counts($entries, $requests) ?: new stdClass(),
		'requests' => ($view = rg_requests_view($ref, $requests, $entries)),
		'file' => array(
			'mapping' => rg_param_get($TourId, 'fileMapping', null),
			'profiles' => array_map(function ($p) { return array('id' => $p['id'], 'name' => $p['name'], 'builtin' => !empty($p['builtin']),
				'columns' => $p['columns'] ?: new stdClass(), 'values' => $p['values'] ?: new stdClass()); }, rg_file_profiles()),
			'fields' => array_keys(RG_FILE_FIELDS),
			'required' => array_keys(array_filter(RG_FILE_FIELDS, function ($f) { return !empty($f['required']); })),
			'report' => rg_file_report($view),
			'faces' => array_map(function ($f) { return array('id' => $f['id'], 'name' => $f['name']); }, $ref['faces']),
			'classes' => $ref['classes'],
		),
		'lookupCount' => intval($lookup->n),
		'isAdmin' => $isAdmin,
		'channel' => rg_channel(),
		'version' => $version['version'],
		'testBuild' => rg_is_test_version($version['version']),
		'listLoadUrl' => $CFG->ROOT_DIR . 'Partecipants/ListLoad.php',
		'syncUrl' => $CFG->ROOT_DIR . 'Partecipants/LookupTableLoad.php',
		'distancesUrl' => $CFG->ROOT_DIR . 'Tournament/ManDistances.php',
		'sessionsUrl' => $CFG->ROOT_DIR . 'Tournament/ManSessions_kiss.php',
	);
}

// The online form source (settings, protections) is part of every page: rg_clean_settings() uses rg_clean_form().
require_once(__DIR__ . '/form.php');
require_once(__DIR__ . '/file.php');
require_once(__DIR__ . '/image-core.php');
require_once(__DIR__ . '/mail.php');
