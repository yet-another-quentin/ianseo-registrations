<?php
/*
 * Registrations — file source: an export of the registrations (SportRegions, Google Forms, HelloAsso, spreadsheet…)
 * imported again and again. Each import is a snapshot: rows are matched with the requests already there by a stable
 * key (license + names), new ones are added, known ones updated, and the organiser's decisions (states, corrections,
 * notes) are kept. Ported from the EntryImport module (its core.js), server side.
 *
 * Request data (RqData, JSON) of a file request:
 *   line, src (field values read from the file), issues {errors, warnings} (i18n keys {k, p}), fix (organiser's
 *   corrections: license, division, class, face, sessions), ack (warnings accepted), missing (not in the last export),
 *   srState (pending|accepted|refused|null), exclBy ('source' | 'organiser').
 */

require_once(__DIR__ . '/lib.php');

// Fields read from the file. multi: several columns allowed (sessions as tick boxes); join: their values joined.
const RG_FILE_FIELDS = array(
	'license' => array('required' => true), 'session' => array('required' => true, 'multi' => true), 'division' => array('required' => true),
	'category' => array(), 'sex' => array(), 'lastName' => array(), 'firstName' => array(), 'club' => array(), 'birthDate' => array(),
	'targetFace' => array(), 'email' => array(), 'registeredAt' => array(), 'comment' => array('multi' => true, 'join' => true),
	'state' => array(), 'refusalReason' => array(),
);

// Common bow names (normalised) → IANSEO FR divisions.
const RG_FILE_DIVISIONS = array(
	'classique' => 'CL', 'arc classique' => 'CL', 'recurve' => 'CL',
	'compound' => 'CO', 'arc a poulies' => 'CO', 'poulies' => 'CO',
	'arc nu' => 'BB', 'barebow' => 'BB',
	'arc droit' => 'AD', 'longbow' => 'AD', 'arc libre' => 'AL', 'tir libre' => 'TL',
);

function rg_file_builtin_profiles() {
	return array(
		array(
			'id' => 'sportregions', 'name' => 'SportRegions', 'builtin' => true,
			'detect' => array('numero de licence', 'arme', "categorie d'age", 'depart', 'numero commande'),
			'columns' => array(
				'license' => array('Numéro de licence'), 'session' => array('Départ'), 'division' => array('Arme'), 'category' => array("Catégorie d'age"),
				'sex' => array('Sexe'), 'lastName' => array('Nom'), 'firstName' => array('Prénom'), 'club' => array('Club'),
				'birthDate' => array('Date de naissance'), 'targetFace' => array('Blason'), 'email' => array('Email'),
				'registeredAt' => array('Date et heure inscription'),
				'comment' => array('Renseignements supplémentaires', 'Informations complémentaires'),
				'state' => array('Demande traitée'), 'refusalReason' => array('Motif de refus'),
			),
			'values' => array('division' => array('Classique' => 'CL', 'Compound' => 'CO', 'Arc nu' => 'BB'),
				'state' => array('Non' => 'pending', 'Oui' => 'accepted', 'Refus' => 'refused')),
		),
		array(
			'id' => 'custom', 'name' => '', 'builtin' => true, 'detect' => array(),
			'columns' => array(
				'license' => array('numero de licence', 'licence', 'license', 'n licence', 'num licence', 'code'),
				'session' => array('depart', 'departs', 'session'), 'division' => array('arme', 'arc', 'division', "type d'arc", 'bow'),
				'category' => array("categorie d'age", 'categorie', 'classe', 'class', 'category'), 'sex' => array('sexe', 'genre', 'sex', 'gender'),
				'lastName' => array('nom', 'nom de famille', 'last name', 'family name', 'surname'), 'firstName' => array('prenom', 'first name', 'given name'),
				'club' => array('club', 'structure'), 'birthDate' => array('date de naissance', 'naissance', 'date of birth', 'birth date', 'dob'),
				'targetFace' => array('blason', 'target face'),
				'email' => array('email', 'e-mail', 'mail', 'courriel', 'adresse email', 'adresse mail'),
				'registeredAt' => array('date et heure inscription', 'date inscription', "date d'inscription", 'registration date', 'registered'),
				'comment' => array('commentaire', 'commentaires', 'remarque', 'remarques', 'comment', 'comments', 'renseignements supplementaires', 'informations complementaires'),
				'state' => array('demande traitee', "statut de l'inscription", 'statut inscription'), 'refusalReason' => array('motif de refus'),
			),
			'values' => array(),
		),
	);
}

// ---------- text helpers ----------

// Lower case, no accents, single spaces, straight apostrophes.
function rg_norm($s) {
	$s = (string)$s;
	if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
	if (class_exists('Normalizer')) {
		$s = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($s, Normalizer::FORM_D));
	} else {
		// without intl (iconv's transliteration depends on the server's locale): the usual Latin letters
		static $map = null;
		if ($map === null) {
			$map = array();
			foreach (array('a' => 'àáâãäåÀÁÂÃÄÅ', 'c' => 'çÇ', 'e' => 'èéêëÈÉÊË', 'i' => 'ìíîïÌÍÎÏ', 'n' => 'ñÑ', 'o' => 'òóôõöøÒÓÔÕÖØ',
				'u' => 'ùúûüÙÚÛÜ', 'y' => 'ýÿÝŸ', 'oe' => 'œŒ', 'ae' => 'æÆ') as $to => $chars) {
				foreach (preg_split('//u', $chars, -1, PREG_SPLIT_NO_EMPTY) as $ch) $map[$ch] = $to;
			}
		}
		$s = strtr($s, $map);
	}
	$s = str_replace(array('’', '`'), "'", $s);
	return trim(preg_replace('/\s+/u', ' ', mb_strtolower($s)));
}

// 'H' or 'F', as used by IANSEO FR class codes ('' when unknown).
function rg_sex_code($v) {
	$n = rg_norm($v);
	if (preg_match('/^(h|homme|hommes|m|masculin|male|man|men|garcon|boy)$/', $n)) return 'H';
	if (preg_match('/^(f|femme|femmes|w|feminin|female|woman|women|dame|fille|girl)$/', $n)) return 'F';
	return '';
}

// "S1" + H → "S1H"; also "S1H", "S1 Homme", "S1 H". $classIds: classes of the competition (null = any).
function rg_build_class($category, $sex, $classIds = null) {
	$c = strtoupper(preg_replace('/\s+/', '', rg_norm($category)));
	$c = preg_replace_callback('/(HOMMES?|FEMMES?)$/', function ($m) { return $m[0][0]; }, $c);
	if ($c === '') return '';
	$ok = function ($id) use ($classIds) { return !$classIds or in_array($id, $classIds, true); };
	if ($sex and $ok($c . $sex) and !preg_match('/[HF]$/', $c)) return $c . $sex;
	if ($ok($c) and ($classIds or preg_match('/[HF]$/', $c))) return $c;
	if ($sex and $ok($c . $sex)) return $c . $sex;
	return '';
}

function rg_split_tokens($v) {
	return array_values(array_filter(array_map('trim', preg_split('/[,;\/+|]|\bet\b|\band\b/u', (string)$v)), 'strlen'));
}

// yyyy-mm-dd, dd/mm/yyyy or dd-mm-yy → yyyy-mm-dd ('' if invalid). $time: keep " hh:mm" when present.
function rg_iso_date($v, $time = false) {
	$s = trim((string)$v);
	$d = '';
	if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $m)) $d = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
	elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})#', $s, $m)) {
		$y = intval($m[3]);
		if ($y < 100) $y += $y > intval(date('y')) ? 1900 : 2000;
		$d = sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]);
	}
	if ($d === '' or !rg_valid_date($d)) return '';
	if ($time and preg_match('/[ T](\d{1,2})[:h](\d{2})/', $s, $t)) $d .= sprintf(' %02d:%02d', $t[1], $t[2]);
	return $d;
}

// "Close enough" identity: equal ignoring accents, case and punctuation, or one contains the other (compound names).
function rg_same_name($a, $b) {
	$x = preg_replace('/[^a-z]/', '', rg_norm($a));
	$y = preg_replace('/[^a-z]/', '', rg_norm($b));
	if ($x === '' or $y === '') return true;
	return $x === $y or strpos($x, $y) !== false or strpos($y, $x) !== false;
}

// ---------- reading files ----------

/**
 * Rows of a file (first row = headers). CSV / text: UTF-8 or Windows-1252, delimiter detected (; , tab).
 * xlsx / xls / ods: PhpSpreadsheet shipped with IANSEO; date cells as yyyy-mm-dd (with hh:mm when they carry a time),
 * because Excel's default date format comes out month-first.
 */
function rg_file_rows($name, $bytes) {
	$ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
	if (in_array($ext, array('xlsx', 'xls', 'ods'), true)) {
		global $CFG;
		require_once($CFG->DOCUMENT_PATH . 'Common/vendor/autoload.php');
		$tmp = tempnam(sys_get_temp_dir(), 'rgf') . '.' . $ext;
		file_put_contents($tmp, $bytes);
		try {
			$sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet();
		} finally {
			@unlink($tmp);
		}
		$rows = array();
		foreach ($sheet->getRowIterator() as $row) {
			$cells = $row->getCellIterator();
			$cells->setIterateOnlyExistingCells(false);
			$values = array();
			foreach ($cells as $cell) {
				$raw = $cell->getValue();
				if (is_numeric($raw) and \PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cell)) {
					$dt = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($raw);
					$values[] = $dt->format($dt->format('H:i') === '00:00' ? 'Y-m-d' : 'Y-m-d H:i');
				} else {
					$values[] = (string)$cell->getFormattedValue();
				}
			}
			if (array_filter($values, function ($v) { return trim($v) !== ''; })) $rows[] = $values;
		}
		return $rows;
	}
	return rg_parse_csv(rg_decode_text($bytes));
}

function rg_decode_text($bytes) {
	$text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
	return preg_replace('/^\xEF\xBB\xBF/', '', $text);
}

function rg_parse_csv($text, $delim = null) {
	if ($delim === null) {
		$first = preg_split('/\r?\n/', $text, 2)[0];
		$counts = array(';' => 0, ',' => 0, "\t" => 0);
		$q = false;
		for ($i = 0, $n = strlen($first); $i < $n; $i++) {
			$c = $first[$i];
			if ($c === '"') $q = !$q;
			elseif (!$q and isset($counts[$c])) $counts[$c]++;
		}
		arsort($counts);
		$delim = array_key_first($counts);
	}
	$rows = array();
	$row = array();
	$field = '';
	$q = false;
	for ($i = 0, $n = strlen($text); $i < $n; $i++) {
		$c = $text[$i];
		if ($q) {
			if ($c === '"') {
				if (($text[$i + 1] ?? '') === '"') { $field .= '"'; $i++; } else $q = false;
			} else $field .= $c;
		} elseif ($c === '"') $q = true;
		elseif ($c === $delim) { $row[] = $field; $field = ''; }
		elseif ($c === "\n" or $c === "\r") {
			if ($c === "\r" and ($text[$i + 1] ?? '') === "\n") $i++;
			$row[] = $field;
			$rows[] = $row;
			$row = array();
			$field = '';
		} else $field .= $c;
	}
	if ($field !== '' or $row) { $row[] = $field; $rows[] = $row; }
	return array_values(array_filter($rows, function ($r) { return (bool)array_filter($r, function ($v) { return trim($v) !== ''; }); }));
}

// ---------- profiles and mapping ----------

// Built-in profiles + the ones saved on this installation.
function rg_file_profiles() {
	$saved = rg_param_get(0, 'profiles', array());
	return array_merge(rg_file_builtin_profiles(), is_array($saved) ? array_values($saved) : array());
}

function rg_file_detect_profile($headers, $profiles) {
	$nh = array_map('rg_norm', $headers);
	foreach ($profiles as $p) {
		if (!empty($p['detect']) and !array_diff(array_map('rg_norm', $p['detect']), $nh)) return $p;
	}
	foreach ($profiles as $p) if ($p['id'] === 'custom') return $p;
	return $profiles[0];
}

// Column names → indexes in $headers: exact match first, then "starts with". Returns [field => [index…]].
function rg_file_resolve_columns($headers, $columns) {
	$nh = array_map('rg_norm', $headers);
	$used = array();
	$map = array();
	foreach (RG_FILE_FIELDS as $key => $f) {
		$found = array();
		foreach ((array)($columns[$key] ?? array()) as $w) {
			$nw = rg_norm($w);
			$hit = null;
			foreach ($nh as $i => $h) if (!isset($used[$i]) and $h === $nw) { $hit = $i; break; }
			if ($hit === null and empty($f['multi'])) foreach ($nh as $i => $h) if (!isset($used[$i]) and $nw !== '' and strpos($h, $nw) === 0) { $hit = $i; break; }
			if ($hit !== null) {
				$found[] = $hit;
				$used[$hit] = true;
				if (empty($f['multi'])) break;
			}
		}
		$map[$key] = $found;
	}
	return $map;
}

/**
 * Records of the file. Stable key (to find the request again on the next import): license + last name + first name as
 * typed, normalised; otherwise the content of the row. Identical rows get "#2", "#3"… Changing this computation would
 * orphan the requests already imported.
 */
function rg_file_records($headers, $rows, $map) {
	$truthy = '/^(oui|yes|x|1|true|vrai|ok|✓|✔)$/iu';
	$falsy = '/^(non|no|0|false|faux|-)?$/iu';
	$seen = array();
	$out = array();
	foreach ($rows as $i => $r) {
		$src = array();
		foreach (RG_FILE_FIELDS as $key => $f) {
			$idx = $map[$key] ?? array();
			if ($key === 'session') {
				$tokens = array();
				foreach ($idx as $c) {
					$v = trim((string)($r[$c] ?? ''));
					if (count($idx) > 1) {
						if (preg_match($falsy, $v)) continue;
						if (preg_match($truthy, $v)) { $tokens[] = trim((string)$headers[$c]); continue; }
					}
					$tokens = array_merge($tokens, rg_split_tokens($v));
				}
				$src[$key] = array_values(array_unique($tokens));
			} elseif (!empty($f['join'])) {
				$src[$key] = implode(' / ', array_filter(array_map(function ($c) use ($r) { return trim((string)($r[$c] ?? '')); }, $idx), 'strlen'));
			} else {
				$src[$key] = $idx ? trim((string)($r[$idx[0]] ?? '')) : '';
			}
		}
		// no status column: the file says nothing about the decision
		if (empty($map['state'])) $src['state'] = null;
		$key = rg_norm_license($src['license']) . '|' . rg_norm($src['lastName']) . '|' . rg_norm($src['firstName']);
		if ($key === '||') $key = 'row:' . sha1(json_encode($src));
		$seen[$key] = ($seen[$key] ?? 0) + 1;
		if ($seen[$key] > 1) $key .= '#' . $seen[$key];
		// the key is stored in RqKey (64 characters at most)
		if (strlen($key) > 64) $key = 'h:' . sha1($key);
		$out[] = array('line' => $i + 2, 'key' => $key, 'src' => $src);
	}
	return $out;
}

// ---------- values ----------

function rg_file_default_session($token, $sessions) {
	$n = rg_norm($token);
	foreach ($sessions as $s) if ($s['name'] !== '' and rg_norm($s['name']) === $n) return $s['order'];
	if (!preg_match('/\d+/', (string)$token, $m)) return 0;
	$num = intval($m[0]);
	return in_array($num, array_column($sessions, 'order'), true) ? $num : 0;
}

function rg_file_default_division($value, $divisions) {
	$n = rg_norm($value);
	if ($n === '') return '';
	$up = strtoupper(trim((string)$value));
	$ids = array_column($divisions, 'id');
	if (in_array($up, $ids, true)) return $up;
	$d = RG_FILE_DIVISIONS[$n] ?? '';
	return ($d and in_array($d, $ids, true)) ? $d : '';
}

/**
 * What a face value of the file asks for: '*' the category's default face, 'tri' its triple spot, a face name,
 * '' nothing (empty cell) or '?' not recognised.
 */
function rg_file_auto_face($value, $faces) {
	$n = rg_norm($value);
	if ($n === '') return '';
	if (preg_match('/^(standard|unique|simple|normal|normale|mono|monospot|defaut|par defaut|default)$/', $n)) return '*';
	foreach ($faces as $f) if (rg_norm($f['name']) === $n) return $f['name'];
	if (strpos($n, 'tri') !== false) return 'tri';
	return '?';
}

// What a status value means: 'pending' (to process, also an empty cell), 'accepted', 'refused', '' unknown.
function rg_file_auto_state($value) {
	$n = rg_norm($value);
	if (preg_match('/^(non|no|a traiter|en attente|pending)?$/', $n)) return 'pending';
	if (preg_match('/^(oui|yes|acceptee?|validee?|accepted)$/', $n)) return 'accepted';
	if (preg_match('/^(refus|refusee?|annulee?|refused|cancell?ed)$/', $n)) return 'refused';
	return '';
}

/**
 * Distinct values of the file to map, with what the module understands by itself:
 * [field => [{value, auto}]] for session (order), division (id), face ('*', 'tri', a face name, '', '?'), state.
 */
function rg_file_values($records, $ref) {
	$out = array('session' => array(), 'division' => array(), 'face' => array(), 'state' => array());
	foreach ($records as $r) {
		foreach ($r['src']['session'] as $t) $out['session'][$t] = rg_file_default_session($t, $ref['sessions']);
		$out['division'][$r['src']['division']] = rg_file_default_division($r['src']['division'], $ref['divisions']);
		$out['face'][$r['src']['targetFace']] = rg_file_auto_face($r['src']['targetFace'], $ref['faces']);
		if ($r['src']['state'] !== null) $out['state'][$r['src']['state']] = rg_file_auto_state($r['src']['state']);
	}
	$list = array();
	foreach ($out as $field => $values) {
		ksort($values, SORT_NATURAL);
		$list[$field] = array();
		foreach ($values as $v => $auto) $list[$field][] = array('value' => (string)$v, 'auto' => $auto);
	}
	return $list;
}

// ---------- resolution ----------

/**
 * Resolves one record with the value mapping and the organiser's corrections ($fix), against the competition ($ref)
 * and the license database ($base: rg_lookup() result or null). Returns
 * {code, sessions, division, class, face (TfId, 0 = default), srState, refusalReason, errors, warnings, identity}.
 */
function rg_file_resolve($src, $ref, $values, $fix, $base) {
	$errors = $warnings = array();
	$msg = function ($k, $p = null) { return $p ? array('k' => $k, 'p' => $p) : array('k' => $k); };
	$get = function ($field, $v) use ($values) { return (isset($values[$field][$v]) and $values[$field][$v] !== '') ? $values[$field][$v] : null; };

	// status in the source: a refused registration is set aside
	$srState = null;
	if ($src['state'] !== null) {
		$srState = $get('state', $src['state']) ?? rg_file_auto_state($src['state']);
		if (!in_array($srState, array('pending', 'accepted', 'refused'), true)) {
			$warnings[] = $msg('warn.stateUnknown', array('v' => $src['state']));
			$srState = 'pending';
		}
	}

	$written = rg_norm_license($fix['license'] ?? $src['license']);
	$code = $base ? $base['code'] : $written;
	if ($written === '') $errors[] = $msg('err.licenseMissing');
	elseif (!$base) $errors[] = $msg('err.licenseUnknown', array('v' => $written));

	// sessions
	$sessions = array();
	if (isset($fix['sessions'])) $sessions = array_map('intval', (array)$fix['sessions']);
	else {
		foreach ($src['session'] as $t) {
			$o = intval($get('session', $t) ?? rg_file_default_session($t, $ref['sessions']));
			if ($o) $sessions[] = $o; else $errors[] = $msg('err.sessionUnmapped', array('v' => $t));
		}
	}
	$orders = array_column($ref['sessions'], 'order');
	foreach ($sessions as $s) if (!in_array($s, $orders, true)) $errors[] = $msg('err.sessionUnknown', array('s' => $s));
	$sessions = array_values(array_unique(array_filter($sessions)));
	sort($sessions);
	if (!$sessions and !array_filter($errors, function ($e) { return $e['k'] === 'err.sessionUnmapped'; })) $errors[] = $msg('err.noSession');

	// division
	$division = (string)($fix['division'] ?? ($get('division', $src['division']) ?? rg_file_default_division($src['division'], $ref['divisions'])));
	if ($division === '') $errors[] = $msg('err.divisionUnmapped', array('v' => $src['division']));
	elseif (!in_array($division, array_column($ref['divisions'], 'id'), true)) $errors[] = $msg('err.divisionUnknown', array('d' => $division));

	// class: correction, else the file's category + sex, else the archer's age class from the license database
	$classIds = array_column($ref['classes'], 'id');
	$sex = rg_sex_code($src['sex']) ?: ($base ? ($base['sex'] ? 'F' : 'H') : '');
	$class = (string)($fix['class'] ?? rg_build_class($src['category'], $sex, $classIds));
	if ($class === '' and $base and $division !== '' and $base['dob']) {
		$c = rg_class_for($ref['tour'], $base['dob'], $base['sex'], $division);
		if ($c) $class = $c['id'];
	}
	if ($class === '') $errors[] = $msg('err.classUndetermined', array('cat' => $src['category'], 'sex' => $src['sex']));
	elseif (!in_array($class, $classIds, true)) $errors[] = $msg('err.classUnknown', array('c' => $class));
	elseif ($division !== '' and !isset($ref['categories'][$division . $class])) $errors[] = $msg('err.classNotAllowed', array('c' => $class, 'd' => $division));
	elseif ($base and $base['dob'] and $division !== '') {
		// List load recomputes the age class from the birth date and refuses a class that is not one of them
		$ages = rg_age_classes($ref['tour'], $base['dob'], $base['sex'], $division);
		if ($ages and !in_array($class, $ages, true)) $errors[] = $msg('err.classAge', array('c' => $class, 'expected' => $ages[0]));
	}

	// target face, among the faces offered to the category (first = default)
	$face = 0;
	if (isset($ref['categories'][$division . $class])) {
		$allowed = $ref['categories'][$division . $class]['faces'];
		$wanted = isset($fix['face']) ? (intval($fix['face']) ? $ref['facesById'][intval($fix['face'])]['name'] ?? '?' : '*')
			: ($get('face', $src['targetFace']) ?? rg_file_auto_face($src['targetFace'], $ref['faces']));
		$byName = function ($pred) use ($allowed, $ref) { foreach ($allowed as $id) if ($pred($ref['facesById'][$id])) return $id; return 0; };
		if (!$allowed) $errors[] = $msg('err.faceNone', array('d' => $division, 'c' => $class));
		elseif ($wanted === '' or $wanted === '?') {
			if ($src['targetFace'] !== '') $warnings[] = $msg('warn.faceDefault', array('v' => $src['targetFace'], 'face' => $ref['facesById'][$allowed[0]]['name']));
		} elseif ($wanted === 'tri') {
			$face = $byName(function ($f) { return $f['family'] === 'tri'; });
			if (!$face) $errors[] = $msg('err.faceNoTrispot', array('d' => $division, 'c' => $class));
		} elseif ($wanted !== '*') {
			$face = $byName(function ($f) use ($wanted) { return rg_norm($f['name']) === rg_norm($wanted); });
			if (!$face) $errors[] = $msg('err.faceNotAllowed', array('face' => $wanted, 'd' => $division, 'c' => $class));
		}
		if ($face === ($allowed[0] ?? 0)) $face = 0;
	}

	// to check: license validity and identity
	if ($base) {
		if ($base['code'] !== $written) $warnings[] = $msg('info.licenseNewForm', array('from' => $written, 'to' => $base['code']));
		if (!$base['valid']) $warnings[] = $msg('warn.licenseInvalid', array('status' => $base['statusLabel']));
		$sexOk = (!rg_sex_code($src['sex']) or rg_sex_code($src['sex']) === ($base['sex'] ? 'F' : 'H'));
		if (!rg_same_name($base['lastName'], $src['lastName']) or !rg_same_name($base['firstName'], $src['firstName']) or !$sexOk) {
			$warnings[] = $msg('warn.identity', array('name' => $base['lastName'] . ' ' . $base['firstName']));
		}
	}
	// the "new form of the license" is information, not something to accept
	$warnings = array_values(array_filter($warnings, function ($w) { return $w['k'] !== 'info.licenseNewForm'; }));
	return array(
		'code' => $code, 'sessions' => $sessions, 'division' => $division, 'class' => $class, 'face' => $face,
		'srState' => $srState, 'refusalReason' => (string)$src['refusalReason'], 'errors' => $errors, 'warnings' => $warnings,
	);
}

// ---------- import ----------

/**
 * Imports a snapshot of the file. $table: [headers, rows…]; $mapping: {columns: [field => [header…]], values}.
 * Under the competition's lock: new rows become requests (their sessions take the free places in registration order;
 * the others go to the waiting list, or are booked over the places when the waiting list is off), known ones are updated
 * from the file while the organiser's decisions stay, and requests missing from the export are flagged.
 * Returns {added, updated, missing, errors, warnings, ready: [unit ids ready to import]}.
 */
function rg_file_import($TourId, $table, $mapping) {
	$TourId = intval($TourId);
	$ref = rg_reference($TourId);
	$headers = array_map('strval', (array)($table[0] ?? array()));
	$rows = array_slice((array)$table, 1);
	$map = rg_file_resolve_columns($headers, $mapping['columns'] ?? array());
	foreach (RG_FILE_FIELDS as $k => $f) if (!empty($f['required']) and empty($map[$k])) rg_fail('fileColumn', array('field' => $k));
	$values = is_array($mapping['values'] ?? null) ? $mapping['values'] : array();
	$records = rg_file_records($headers, $rows, $map);
	usort($records, function ($a, $b) {
		$x = rg_iso_date($a['src']['registeredAt'], true) ?: "\u{FFFF}";
		$y = rg_iso_date($b['src']['registeredAt'], true) ?: "\u{FFFF}";
		return strcmp($x, $y) ?: $a['line'] - $b['line'];
	});
	// license database, once
	$base = array();
	foreach ($records as $r) {
		$c = rg_norm_license($r['src']['license']);
		if ($c !== '' and !array_key_exists($c, $base)) $base[$c] = rg_valid_license($c) ? rg_lookup($ref['tour'], $c) : null;
	}

	if (!rg_lock($TourId)) rg_fail('busy');
	try {
		$existing = array();
		$q = safe_r_sql("select RqId, RqKey, RqData, RqExcluded from RegRequests where RqTournament=$TourId and RqSource='file'");
		while ($r = safe_fetch($q)) $existing[$r->RqKey] = $r;
		$res = array('added' => 0, 'updated' => 0, 'missing' => 0, 'errors' => 0, 'warnings' => 0, 'ready' => array());
		$seen = array();
		foreach ($records as $r) {
			$seen[$r['key']] = true;
			$old = $existing[$r['key']] ?? null;
			$data = $old ? (json_decode((string)$old->RqData, true) ?: array()) : array();
			$data['line'] = $r['line'];
			$data['src'] = $r['src'];
			$data['missing'] = false;
			// the license corrected by the organiser, if any, else the file's
			$lic = rg_norm_license($data['fix']['license'] ?? $r['src']['license']);
			if (!array_key_exists($lic, $base)) $base[$lic] = rg_valid_license($lic) ? rg_lookup($ref['tour'], $lic) : null;
			$id = rg_file_apply($TourId, $ref, $old ? intval($old->RqId) : 0, $r['key'], $data, $values, $base[$lic]);
			$res[$old ? 'updated' : 'added']++;
			$st = rg_file_status($TourId, $id);
			if ($st === 'error') $res['errors']++;
			elseif ($st === 'warn') $res['warnings']++;
		}
		foreach ($existing as $key => $old) {
			if (isset($seen[$key])) continue;
			$data = json_decode((string)$old->RqData, true) ?: array();
			if (empty($data['missing'])) {
				$data['missing'] = true;
				safe_w_sql("update RegRequests set RqData=" . StrSafe_DB(json_encode($data, JSON_UNESCAPED_UNICODE)) . " where RqId=" . intval($old->RqId));
			}
			$res['missing']++;
		}
		rg_param_set($TourId, 'fileMapping', array('columns' => $mapping['columns'] ?? new stdClass(), 'values' => $values ?: new stdClass(),
			'profile' => (string)($mapping['profile'] ?? ''), 'importedAt' => date('c')));
		$res['ready'] = rg_file_ready_units($TourId);
		return $res;
	} finally {
		rg_unlock($TourId);
	}
}

/**
 * Writes one file request (new when $id = 0) from its data (src, fix, ack…), re-resolved, and adjusts its units to
 * the sessions it asks for. Caller holds the competition's lock. Returns the request id.
 */
function rg_file_apply($TourId, $ref, $id, $key, $data, $values, $base) {
	$v = rg_file_resolve($data['src'], $ref, $values, $data['fix'] ?? array(), $base);
	// a session the archer already asked for through another request (added by hand, another row…) is not booked twice
	$requests = rg_requests_raw($TourId);
	foreach ($requests as $other) {
		if ($other['id'] === intval($id) or $other['excluded'] or rg_license_key($other['code']) !== rg_license_key($v['code'])) continue;
		foreach ($other['units'] as $u) {
			if (in_array($u['state'], array(RG_REFUSED, RG_WITHDRAWN), true) or !in_array($u['session'], $v['sessions'], true)) continue;
			$v['sessions'] = array_values(array_diff($v['sessions'], array($u['session'])));
			$v['warnings'][] = array('k' => 'warn.otherRequest', 'p' => array('s' => $u['session']));
		}
	}
	$data['issues'] = array('errors' => $v['errors'], 'warnings' => $v['warnings']);
	$data['srState'] = $v['srState'];
	$src = $data['src'];
	$now = date('Y-m-d H:i:s');
	// set aside: refused in the source (until the source says otherwise), or by the organiser
	$exclBy = $data['exclBy'] ?? '';
	if ($v['srState'] === 'refused' and $exclBy !== 'organiser') $exclBy = 'source';
	elseif ($exclBy === 'source') $exclBy = '';
	$data['exclBy'] = $exclBy;
	$reason = $exclBy === 'source' ? $v['refusalReason'] : ($exclBy === 'organiser' ? (string)($data['exclReason'] ?? '') : '');
	$registered = rg_iso_date($src['registeredAt'], true);
	$registered = $registered ? (strlen($registered) === 10 ? $registered . ' 00:00:00' : $registered . ':00') : $now;
	$s = function ($x, $max) { return StrSafe_DB(mb_substr((string)$x, 0, $max)); };
	$email = trim((string)$src['email']);
	$set = "RqCode=" . $s($v['code'], 25)
		. ", RqLastName=" . $s($base ? $base['lastName'] : $src['lastName'], 60) . ", RqFirstName=" . $s($base ? $base['firstName'] : $src['firstName'], 60)
		. ", RqSex=" . ($base ? intval($base['sex']) : (rg_sex_code($src['sex']) === 'F' ? 1 : 0))
		. ", RqDob=" . (($base and rg_valid_date($base['dob'])) ? StrSafe_DB($base['dob']) : 'NULL')
		. ", RqClub=" . $s($base ? $base['club'] : $src['club'], 80)
		. ", RqDivision=" . $s($v['division'], 4) . ", RqClass=" . $s($v['class'], 6) . ", RqFace=" . intval($v['face'])
		. ", RqEmail=" . $s(rg_valid_email($email) ? $email : '', 100) . ", RqComment=" . $s(rg_clean_text($src['comment'], 1000), 1000)
		. ", RqRegistered=" . StrSafe_DB($registered) . ", RqUpdated=" . StrSafe_DB($now)
		. ", RqExcluded=" . ($exclBy ? 1 : 0) . ", RqExclReason=" . $s($reason, 200)
		. ", RqSourceState=" . ($v['srState'] === null ? 'NULL' : array_search($v['srState'], array('pending', 'accepted', 'refused'), true))
		. ", RqSourceReason=" . $s($v['refusalReason'], 200)
		. ", RqData=" . StrSafe_DB(json_encode($data, JSON_UNESCAPED_UNICODE));
	if ($id) {
		safe_w_sql("update RegRequests set $set where RqTournament=" . intval($TourId) . " and RqId=" . intval($id));
	} else {
		safe_w_sql("insert into RegRequests set RqTournament=" . intval($TourId) . ", RqSource='file', RqKey=" . $s($key, 64)
			. ", RqLang='', RqNote='', RqCreated=" . StrSafe_DB($now) . ", $set");
		$id = intval(safe_w_last_id());
	}

	// units: the sessions the request asks for. A session moved by a proposal (UnFrom) stands for the one it came from.
	$units = array();
	$q = safe_r_sql("select * from RegUnits where UnRequest=" . intval($id));
	while ($u = safe_fetch($q)) $units[intval($u->UnSession)] = $u;
	$covered = array();
	foreach ($units as $o => $u) { $covered[$o] = true; if (intval($u->UnFrom)) $covered[intval($u->UnFrom)] = true; }
	$settings = rg_settings($TourId, $ref);
	$new = array_values(array_filter($v['sessions'], function ($o) use ($covered) { return !isset($covered[$o]); }));
	if ($new) {
		$requests = rg_requests_raw($TourId);   // again: this request is now written
		$places = rg_places_of($ref, $settings, rg_entries($TourId), $requests);
		$couple = rg_couple_of($ref, $v['division'], $v['class'], $v['face']);
		foreach ($new as $o) {
			// rows in error take no place: they are booked once fixed (rg_file_fix())
			$reason = $v['errors'] ? '' : rg_unavailable($places[$o] ?? null, $v['division'], $couple);
			$state = ($reason !== '' and $settings['waitlist']) ? RG_WAITING : RG_PENDING;
			safe_w_sql("insert into RegUnits set UnRequest=" . intval($id) . ", UnTournament=" . intval($TourId) . ", UnSession=" . intval($o)
				. ", UnState=$state, UnForced=" . (($reason !== '' and $state === RG_PENDING) ? 1 : 0)
				. ", UnWaited=" . ($state === RG_WAITING ? 1 : 0) . ", UnCreated=" . StrSafe_DB($now));
			if (isset($places[$o]) and $state === RG_PENDING) {
				$places[$o]['free']--;
				if (isset($places[$o]['divisions'][$v['division']])) $places[$o]['divisions'][$v['division']]['free']--;
				if (isset($places[$o]['couples'][$couple])) $places[$o]['couples'][$couple]['free']--;
			}
		}
	}
	// sessions the file no longer asks for (not when the request has errors: its sessions may just be unmapped)
	if (!$v['errors']) {
		foreach ($units as $o => $u) {
			$asked = (in_array($o, $v['sessions'], true) or (intval($u->UnFrom) and in_array(intval($u->UnFrom), $v['sessions'], true)));
			if ($asked or in_array(intval($u->UnState), array(RG_REFUSED, RG_WITHDRAWN), true)) continue;
			if ($u->UnImported) safe_w_sql("update RegUnits set UnState=" . RG_WITHDRAWN . ", UnDecided=" . StrSafe_DB($now) . " where UnId=" . intval($u->UnId));
			else safe_w_sql("delete from RegUnits where UnId=" . intval($u->UnId));
		}
	}
	return $id;
}

// 'error', 'warn' (warnings not accepted yet) or 'ok' for a file request ('ok' for the other sources).
function rg_file_status_of($data) {
	if (!is_array($data)) return 'ok';
	if (!empty($data['issues']['errors'])) return 'error';
	if (!empty($data['issues']['warnings']) and empty($data['ack'])) return 'warn';
	return 'ok';
}

function rg_file_status($TourId, $id) {
	$r = safe_fetch(safe_r_sql("select RqData from RegRequests where RqTournament=" . intval($TourId) . " and RqId=" . intval($id)));
	return $r ? rg_file_status_of(json_decode((string)$r->RqData, true)) : 'ok';
}

// Pending units of ready file requests (no error, warnings accepted, not over the places, not in IANSEO yet).
function rg_file_ready_units($TourId) {
	$entries = rg_entries($TourId);
	$has = array();
	foreach ($entries as $e) $has[rg_license_key($e['code']) . '|' . $e['session']] = true;
	$out = array();
	foreach (rg_requests_raw($TourId) as $r) {
		if ($r['source'] !== 'file' or $r['excluded'] or rg_file_status_of($r['data']) !== 'ok') continue;
		foreach ($r['units'] as $u) {
			if ($u['state'] === RG_PENDING and !$u['forced'] and !$u['imported'] and !isset($has[rg_license_key($r['code']) . '|' . $u['session']])) $out[] = $u['id'];
		}
	}
	return $out;
}

/**
 * Organiser's correction of a file request: $fix (license, division, class, face, sessions; null removes a field),
 * $ack (accept the warnings), $exclude (set aside, with a reason, or back). Re-resolved at once and kept for the next
 * imports.
 */
function rg_file_fix($TourId, $id, $fix, $ack = null, $exclude = null, $reason = '') {
	$TourId = intval($TourId);
	$r = safe_fetch(safe_r_sql("select RqId, RqKey, RqData from RegRequests where RqTournament=$TourId and RqId=" . intval($id) . " and RqSource='file'"));
	if (!$r) rg_fail('notFound');
	$data = json_decode((string)$r->RqData, true) ?: array();
	$cur = is_array($data['fix'] ?? null) ? $data['fix'] : array();
	foreach ((array)$fix as $k => $val) {
		if (!in_array($k, array('license', 'division', 'class', 'face', 'sessions'), true)) continue;
		if ($val === null) unset($cur[$k]);
		elseif ($k === 'sessions') $cur[$k] = array_values(array_unique(array_map('intval', (array)$val)));
		elseif ($k === 'face') $cur[$k] = intval($val);
		else $cur[$k] = $k === 'license' ? rg_norm_license($val) : (string)$val;
	}
	$data['fix'] = $cur;
	if ($ack !== null) $data['ack'] = (bool)$ack;
	if ($exclude !== null) {
		$data['exclBy'] = $exclude ? 'organiser' : '';
		$data['exclReason'] = $exclude ? rg_clean_text($reason, 200) : '';
	}
	$ref = rg_reference($TourId);
	$mapping = rg_param_get($TourId, 'fileMapping', array());
	$license = rg_norm_license($cur['license'] ?? ($data['src']['license'] ?? ''));
	$base = rg_valid_license($license) ? rg_lookup($ref['tour'], $license) : null;
	if (!rg_lock($TourId)) rg_fail('busy');
	try {
		rg_file_apply($TourId, $ref, intval($r->RqId), $r->RqKey, $data, is_array($mapping['values'] ?? null) ? $mapping['values'] : array(), $base);
	} finally {
		rg_unlock($TourId);
	}
}

/**
 * What to record in the source (SportRegions) for the registrations still "to process" there:
 *   accept  every session asked for is validated and in IANSEO;
 *   refuse  set aside in the module, or every session refused or withdrawn, or deleted in IANSEO after validation.
 * Requests on the waiting list, with a proposal or still to validate are not decided yet: not listed.
 * $requests: rg_requests_view() rows.
 */
function rg_file_report($requests) {
	$out = array('accept' => array(), 'refuse' => array());
	foreach ($requests as $r) {
		if ($r['source'] !== 'file' or ($r['data']['srState'] ?? null) !== 'pending' or !empty($r['data']['missing'])) continue;
		$item = array('id' => $r['id'], 'code' => $r['code'], 'lastName' => $r['lastName'], 'firstName' => $r['firstName']);
		if ($r['excluded']) { $out['refuse'][] = $item + array('why' => 'excluded'); continue; }
		$states = array_column($r['units'], 'state');
		if (!$states or array_intersect($states, array(RG_PENDING, RG_WAITING, RG_PROPOSED))) continue;
		$active = array_filter($r['units'], function ($u) { return in_array($u['state'], array(RG_VALIDATED), true); });
		if (!$active) { $out['refuse'][] = $item + array('why' => 'refused'); continue; }
		$entered = array_filter($active, function ($u) { return $u['ianseo'] === 'entered'; });
		if (count($entered) === count($active)) $out['accept'][] = $item;
		elseif (!$entered) $out['refuse'][] = $item + array('why' => 'deleted');
	}
	return $out;
}
