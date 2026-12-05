<?php
/*
 * Registrations — pure logic, without database or IANSEO: licenses, target faces and distances, places per session
 * (capacity, bow type quotas, target layouts), "List load" lines, comparison of the requests with IANSEO's entries.
 * Tested by tests/core.test.php.
 */

// States of a unit (one requested session of a request)
const RG_PENDING = 0;     // holds a place, waits for the organiser
const RG_VALIDATED = 1;   // sent to List load: counted through its entry in IANSEO
const RG_REFUSED = 2;
const RG_WAITING = 3;     // waiting list: holds no place
const RG_PROPOSED = 4;    // another session (or a freed place) offered: holds a place in the offered session
const RG_WITHDRAWN = 5;   // the archer left this session
const RG_STATES = array(RG_PENDING, RG_VALIDATED, RG_REFUSED, RG_WAITING, RG_PROPOSED, RG_WITHDRAWN);

const RG_SOURCES = array('none', 'file', 'form');
const RG_PRIORITIES = array(1, 0, -1);   // high, normal, low
const RG_MAX_TARGETS = 999;

// ---------- text and identity ----------

// French license: 6 or 7 digits + 1 letter (spaces, dots and dashes are ignored).
function rg_norm_license($s) {
	return strtoupper(preg_replace('/[\s.\-]/', '', (string)$s));
}

function rg_valid_license($s) {
	return (bool)preg_match('/^[0-9]{6,7}[A-Z]$/', rg_norm_license($s));
}

// Old 6-digit licenses now carry a leading 0: both forms name the same archer.
function rg_license_variants($s) {
	$s = rg_norm_license($s);
	if (preg_match('/^[0-9]{6}[A-Z]$/', $s)) return array('0' . $s, $s);
	if (preg_match('/^0([0-9]{6}[A-Z])$/', $s, $m)) return array($s, $m[1]);
	return array($s);
}

// Same key for both forms of a license (the 7-digit one), to compare requests and entries.
function rg_license_key($s) {
	return rg_license_variants($s)[0];
}

function rg_valid_date($s) {
	if (!is_string($s) or !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return false;
	return checkdate(intval($m[2]), intval($m[3]), intval($m[1])) and intval($m[1]) > 1900;
}

// Same rule as the ##EMAIL## line of Partecipants/ListLoad.php (no "+"), on top of PHP's own check.
function rg_valid_email($s) {
	$s = (string)$s;
	return strlen($s) <= 100 and filter_var($s, FILTER_VALIDATE_EMAIL) !== false
		and preg_match('/^[a-z0-9._#-]+@[a-z0-9._-]+$/i', $s);
}

// Free text kept in the module only (comment, note): no tags, no control characters, limited length.
function rg_clean_text($s, $max = 500) {
	$s = strip_tags((string)$s);
	$s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
	return mb_substr(trim($s), 0, $max);
}

// Value inserted in a "List load" line: ListLoad splits on tab, newline and ";" — none may get through.
function rg_line_value($s) {
	return trim(str_replace(array("\t", "\r", "\n", ';'), ' ', (string)$s));
}

// ---------- categories, distances and target faces ----------

// MySQL "LIKE" (case-insensitive, % and _ wildcards, \ escape), as IANSEO matches categories (TdClasses, TfClasses).
function rg_like($subject, $pattern) {
	$re = '';
	$len = strlen($pattern);
	for ($i = 0; $i < $len; $i++) {
		$ch = $pattern[$i];
		if ($ch === '\\' and $i + 1 < $len) $re .= preg_quote($pattern[++$i], '/');
		elseif ($ch === '%') $re .= '.*';
		elseif ($ch === '_') $re .= '.';
		else $re .= preg_quote($ch, '/');
	}
	return (bool)preg_match('/^' . $re . '$/is', (string)$subject);
}

// MySQL "REGEXP" (case-insensitive, unanchored) with PCRE; an invalid pattern matches nothing.
function rg_regexp($subject, $pattern) {
	$r = @preg_match('/' . str_replace('/', '\/', (string)$pattern) . '/i', (string)$subject);
	return $r === 1;
}

/**
 * Label of a series of distances ("70 m", "50 m / 30 m"): distinct distances in shooting order. Names first (IANSEO's
 * Competition › Distances page saves only them; the metres TdDist… may be 0 or stale), without the "-1", "-2" suffixes.
 */
function rg_distance_label($names, $metres = array()) {
	$out = array();
	foreach ($names as $i => $n) {
		$n = trim(preg_replace('/\s*-\s*\d+$/', '', (string)$n));
		$m = preg_match('/^(\d+)\s*m$/iD', $n, $mm) ? intval($mm[1]) : 0;
		if ($m <= 0) $m = intval($metres[$i] ?? 0);
		$n = $m > 0 ? $m . ' m' : mb_substr($n, 0, 12);
		if ($n !== '' and !in_array($n, $out, true)) $out[] = $n;
	}
	return implode(' / ', $out);
}

// TournamentDistances rows [{pattern, names, metres}] → [{pattern, label}] in table order (first match wins).
function rg_distance_groups($rows) {
	$out = array();
	foreach ($rows as $r) {
		$label = rg_distance_label($r['names'], $r['metres'] ?? array());
		if ($label !== '') $out[] = array('pattern' => (string)$r['pattern'], 'label' => $label);
	}
	return $out;
}

function rg_distance_for($div, $class, $groups) {
	$cat = trim($div) . trim($class);
	foreach ($groups as $g) {
		if (rg_like($cat, $g['pattern'])) return $g['label'];
	}
	return null;
}

/**
 * Physical face of a TargetFaces row: IANSEO has separate target types for the same paper (recurve and compound
 * scoring of the same 40 cm face, of the same vertical triple spot…). Places are counted per physical face.
 * Returns "<family>-<diameter>", e.g. "full-40", "tri-40", "out-122".
 */
function rg_face_key($tarId, $width) {
	static $family = array(1 => 'full', 3 => 'full', 2 => 'tri', 4 => 'tri', 5 => 'out', 9 => 'out', 10 => 'outsmall');
	$tarId = intval($tarId);
	return ($family[$tarId] ?? 't' . $tarId) . '-' . intval($width);
}

// The face row matches a category (Participants/getRows.php: TfRegExp when set, else TfClasses as LIKE).
function rg_face_offered($face, $div, $class) {
	$dc = trim($div) . trim($class);
	return $face['regexp'] !== '' ? rg_regexp($dc, $face['regexp']) : rg_like($dc, $face['classes']);
}

/**
 * Faces offered to a division + class, ordered like getTargets() (Participants/getRows.php): the first one is the
 * default face. Only the first default face is kept. $faces: [{id, name, classes, regexp, isDefault, key}].
 */
function rg_faces_for($faces, $div, $class) {
	$dc = trim($div) . trim($class);
	$rows = array_values(array_filter($faces, function ($f) use ($div, $class) { return rg_face_offered($f, $div, $class); }));
	$rank = function ($f) use ($dc) {
		$c = (string)$f['classes'];
		$first = substr($c, 0, 1);
		return array(
			$f['isDefault'] ? 0 : 1, $f['regexp'] !== '' ? 0 : 1, $dc === $c ? 0 : 1,
			($first !== '_' and $first !== '%') ? 0 : 1, $first === '_' ? 0 : 1,
		);
	};
	usort($rows, function ($a, $b) use ($rank) {
		$r = $rank($a) <=> $rank($b);
		// TfClasses descending, '%' last
		return $r ?: (strcmp((string)$b['classes'], (string)$a['classes']) ?: (($a['classes'] === '%') <=> ($b['classes'] === '%')));
	});
	$out = array();
	$hasDefault = false;
	foreach ($rows as $f) {
		if ($f['isDefault']) {
			if ($hasDefault) continue;
			$hasDefault = true;
		}
		$out[] = $f;
	}
	return $out;
}

// Index of a face for the ##TARGET## line: Partecipants/ListLoad.php orders the matching faces (LIKE or REGEXP) by TfId.
function rg_face_index($faces, $div, $class, $faceId) {
	$dc = trim($div) . trim($class);
	$match = array_values(array_filter($faces, function ($f) use ($dc) {
		return rg_like($dc, $f['classes']) or ($f['regexp'] !== '' and rg_regexp($dc, $f['regexp']));
	}));
	usort($match, function ($a, $b) { return intval($a['id']) <=> intval($b['id']); });
	foreach ($match as $i => $f) {
		if (intval($f['id']) === intval($faceId)) return $i;
	}
	return null;
}

// Couple (distance, physical face) an archer occupies, e.g. "18 m|full-40"; null when the distance is unknown.
function rg_couple($distance, $faceKey) {
	return ($distance === null or $faceKey === null or $faceKey === '') ? null : $distance . '|' . $faceKey;
}

// Size of a couple: distance and face diameter, e.g. "18 m|40" for "18 m|tri-40" and "18 m|full-40". Archers of the same
// size share a target whatever their face (one 40 cm place takes a single face or a triple spot); null when unknown.
function rg_couple_size($couple) {
	if ($couple === null or !preg_match('/^(.*)\|[a-z0-9]+-(\d+)$/', (string)$couple, $m)) return null;
	return $m[1] . '|' . $m[2];
}

// ---------- target layouts ----------

/**
 * Target configurations of the competition, cleaned: [{id, name, distance, slots: [{face, archers}]}].
 * A configuration needs a known distance and at least one slot of a known face with archers.
 */
function rg_clean_configs($configs, $distances, $faceKeys) {
	$out = array();
	$ids = array();
	foreach (is_array($configs) ? $configs : array() as $c) {
		if (!is_array($c)) continue;
		$id = preg_replace('/[^a-z0-9]/', '', strtolower((string)($c['id'] ?? '')));
		if ($id === '' or strlen($id) > 12 or isset($ids[$id])) continue;
		$distance = (string)($c['distance'] ?? '');
		if (!in_array($distance, $distances, true)) continue;
		$slots = array();
		foreach (is_array($c['slots'] ?? null) ? $c['slots'] : array() as $s) {
			$face = (string)($s['face'] ?? '');
			$n = is_numeric($s['archers'] ?? null) ? intval($s['archers']) : 0;
			if ($n > 0 and $n <= 12 and in_array($face, $faceKeys, true)) $slots[] = array('face' => $face, 'archers' => $n);
		}
		if (!$slots) continue;
		$ids[$id] = true;
		$out[] = array('id' => $id, 'name' => rg_clean_text($c['name'] ?? '', 40), 'distance' => $distance, 'slots' => $slots);
	}
	return $out;
}

// Targets of each configuration per session: [session => [configId => n]], only existing sessions and configurations.
function rg_clean_layout($layout, $orders, $configIds) {
	$out = array();
	foreach (is_array($layout) ? $layout : array() as $ses => $byConfig) {
		if (!in_array(intval($ses), $orders, true) or !is_array($byConfig)) continue;
		foreach ($byConfig as $id => $n) {
			$n = is_numeric($n) ? intval($n) : 0;
			if ($n > 0 and in_array((string)$id, $configIds, true)) $out[intval($ses)][(string)$id] = min(RG_MAX_TARGETS, $n);
		}
	}
	ksort($out);
	return $out;
}

// Quotas per session and bow type: [session => [division => max]].
function rg_clean_quotas($quotas, $orders, $divisions) {
	$out = array();
	foreach (is_array($quotas) ? $quotas : array() as $ses => $divs) {
		if (!in_array(intval($ses), $orders, true) or !is_array($divs)) continue;
		foreach ($divs as $div => $max) {
			if (in_array((string)$div, $divisions, true) and intval($max) > 0) $out[intval($ses)][(string)$div] = min(9999, intval($max));
		}
	}
	ksort($out);
	return $out;
}

// ---------- places ----------

/**
 * Places of each session.
 * $sessions:  [{order, capacity, perTarget, targets}]
 * $occupants: [{session, division, couple, n, target}]  entries in IANSEO and units holding a place; target: the target
 *             number of an entry placed in IANSEO's target plan (0 or missing: not placed)
 * $opts:      quotas [ses => [div => max]], configs (rg_clean_configs()), layout [ses => [configId => n]],
 *             deduced (bool): the places of each distance and face come from IANSEO's target plan (rg_deduce_plan())
 *             instead of the configurations
 * Without a layout for a session, its places are the session's capacity (and the quotas). With one, the places of a
 * couple (distance, face) are the slots of that face in the configurations of that distance; an occupant whose couple
 * no configuration of the session provides is "outside" (shown to the organiser, never refused silently).
 * Returns [order => {order, capacity, used, free, divisions: [div => {quota, used, free}], layout: bool,
 *   targets (planned, or occupied when deduced), mismatch: [configId…] (slots ≠ archers per target),
 *   couples: [key => {capacity, used, free}], outside: [key => n], deduced: bool, sizes and open (deduced, see
 *   rg_deduce_plan())}]
 */
function rg_places($sessions, $occupants, $opts = array()) {
	$configs = array();
	foreach ($opts['configs'] ?? array() as $c) $configs[$c['id']] = $c;
	$deduced = !empty($opts['deduced']);
	$out = $bySession = array();
	foreach ($sessions as $s) {
		$o = intval($s['order']);
		$p = array('order' => $o, 'capacity' => intval($s['capacity']), 'used' => 0, 'free' => 0, 'divisions' => array(),
			'layout' => $deduced, 'targets' => 0, 'mismatch' => array(), 'couples' => array(), 'outside' => array(),
			'deduced' => $deduced, 'sizes' => array(), 'open' => 0);
		foreach ($opts['quotas'][$o] ?? array() as $div => $max) $p['divisions'][(string)$div] = array('quota' => intval($max), 'used' => 0, 'free' => 0);
		if (!$deduced) foreach ($opts['layout'][$o] ?? array() as $id => $n) {
			if (!isset($configs[$id]) or $n <= 0) continue;
			$p['layout'] = true;
			$p['targets'] += $n;
			$total = 0;
			foreach ($configs[$id]['slots'] as $slot) {
				$key = rg_couple($configs[$id]['distance'], $slot['face']);
				if (!isset($p['couples'][$key])) $p['couples'][$key] = array('capacity' => 0, 'used' => 0, 'free' => 0);
				$p['couples'][$key]['capacity'] += $n * $slot['archers'];
				$total += $slot['archers'];
			}
			if (intval($s['perTarget']) > 0 and $total !== intval($s['perTarget'])) $p['mismatch'][] = $id;
		}
		$out[$o] = $p;
		$bySession[$o] = array('session' => $s, 'occupants' => array());
	}
	foreach ($occupants as $u) {
		$o = intval($u['session']);
		if (!isset($out[$o])) continue;
		$n = intval($u['n'] ?? 1);
		$out[$o]['used'] += $n;
		$div = (string)$u['division'];
		if (isset($out[$o]['divisions'][$div])) $out[$o]['divisions'][$div]['used'] += $n;
		if ($deduced) $bySession[$o]['occupants'][] = $u;
		elseif ($out[$o]['layout']) {
			$key = $u['couple'] ?? null;
			if ($key !== null and isset($out[$o]['couples'][$key])) $out[$o]['couples'][$key]['used'] += $n;
			else $out[$o]['outside'][(string)$key] = ($out[$o]['outside'][(string)$key] ?? 0) + $n;
		}
	}
	foreach ($out as $o => &$p) {
		$p['free'] = max(0, $p['capacity'] - $p['used']);
		foreach ($p['divisions'] as &$d) $d['free'] = max(0, $d['quota'] - $d['used']);
		unset($d);
		if ($deduced) $p = array_merge($p, rg_deduce_plan($bySession[$o]['session'], $bySession[$o]['occupants']));
		else foreach ($p['couples'] as &$c) $c['free'] = max(0, $c['capacity'] - $c['used']);
		unset($c);
		ksort($p['couples']);
		ksort($p['outside']);
	}
	unset($p);
	return $out;
}

/**
 * Places of each distance and face of a session deduced from IANSEO's target plan (IANSEO gives a face to each archer,
 * not to a target):
 * - faces are compared by size (rg_couple_size(): distance and diameter): a 40 cm place takes a single face or a
 *   triple spot;
 * - the free places of a target where archers are placed are for the size of those archers (any of them when the
 *   target mixes sizes);
 * - an empty target takes any size ("open" places);
 * - an archer not placed yet (request, entry without a target) takes a free place on a target of its size, else an
 *   open place.
 * couples[key].free counts the free places of the targets of that size plus the open places (the couples of one size
 * have the same free places); a couple on no target can only use the open places. Archers of an unknown distance are
 * "outside" (shown to the organiser).
 * Returns {targets (occupied), couples: [key => {capacity, used, free}], sizes: [size => free] (sizes on a target),
 * open, outside: [key => n]}.
 */
function rg_deduce_plan($session, $occupants) {
	$per = intval($session['perTarget']);
	$onTarget = $faces = $unplaced = $used = $outside = array();
	foreach ($occupants as $u) {
		$n = intval($u['n'] ?? 1);
		$key = $u['couple'] ?? null;
		$t = intval($u['target'] ?? 0);
		if ($key === null) $outside[''] = ($outside[''] ?? 0) + $n;
		else $used[$key] = ($used[$key] ?? 0) + $n;
		$size = rg_couple_size($key);
		if ($t > 0) {
			$onTarget[$t] = ($onTarget[$t] ?? 0) + $n;
			if ($size !== null) $faces[$t][$size] = true;
		} else {
			$unplaced[(string)$size] = ($unplaced[(string)$size] ?? 0) + $n;
		}
	}
	ksort($onTarget);
	$free = array();
	foreach ($onTarget as $t => $n) $free[$t] = max(0, $per - $n);
	$open = max(0, intval($session['targets']) - count($onTarget)) * $per;
	ksort($unplaced);
	// archers not placed yet: targets of their size only, then targets mixing it with others, then empty targets
	foreach ($unplaced as $key => $n) {
		if ($key !== '') {
			foreach (array(true, false) as $single) {
				foreach ($free as $t => $f) {
					if (!$n) break;
					if (!$f or !isset($faces[$t][$key]) or (count($faces[$t]) === 1) !== $single) continue;
					$take = min($f, $n);
					$free[$t] -= $take;
					$n -= $take;
				}
			}
		}
		$take = min($open, $n);
		$open -= $take;
	}
	$sizes = array();
	foreach ($free as $t => $left) foreach ($faces[$t] ?? array() as $size => $x) $sizes[$size] = ($sizes[$size] ?? $open) + $left;
	$couples = array();
	foreach ($used as $key => $n) {
		$f = $sizes[rg_couple_size($key)] ?? $open;
		$couples[$key] = array('capacity' => $n + $f, 'used' => $n, 'free' => $f);
	}
	ksort($sizes);
	return array('targets' => count($onTarget), 'couples' => $couples, 'sizes' => $sizes, 'open' => $open, 'outside' => $outside);
}

/**
 * Places left for one more archer of this couple in this session, as far as distances and faces go: null when they
 * do not limit it (no target layout), else the free places of its couple (deduced plan: of its size, the open
 * places when no target has that size yet).
 */
function rg_couple_free($place, $couple) {
	if (!$place or empty($place['layout'])) return null;
	if (!empty($place['deduced'])) return $place['sizes'][rg_couple_size($couple)] ?? intval($place['open']);
	return isset($place['couples'][(string)$couple]) ? $place['couples'][$couple]['free'] : 0;
}

/**
 * Can one more archer of this division and couple take a place in this session?
 * Returns '' when there is room, else 'full' (session), 'quota' (bow type), 'couple' (no place left on that
 * distance and face) or 'noCouple' (the session's target layout has no slot for that distance and face).
 * $extra: places already planned in this session by the same operation, ['total' => n, 'div' => [..], 'couple' => [..]].
 */
function rg_unavailable($place, $div, $couple, $extra = array()) {
	if (!$place) return 'full';
	if ($place['free'] - intval($extra['total'] ?? 0) <= 0) return 'full';
	if (isset($place['divisions'][$div]) and $place['divisions'][$div]['free'] - intval($extra['div'][$div] ?? 0) <= 0) return 'quota';
	if ($place['layout']) {
		if (empty($place['deduced']) and ($couple === null or !isset($place['couples'][$couple]))) return 'noCouple';
		if (rg_couple_free($place, $couple) - intval($extra['couple'][(string)$couple] ?? 0) <= 0) return 'couple';
	}
	return '';
}

// Waiting list of a session, in the order places are offered: priority (high first), then registration, then id.
function rg_waitlist_sort($rows) {
	usort($rows, function ($a, $b) {
		return array(-intval($a['priority']), (string)$a['registered'], intval($a['id']))
			<=> array(-intval($b['priority']), (string)$b['registered'], intval($b['id']));
	});
	return $rows;
}

// ---------- proposals ----------

// An offered place is held until its answer date (included); after it, the proposal has expired and holds nothing.
function rg_proposal_expired($unit, $today) {
	return intval($unit['state']) === RG_PROPOSED and (string)$unit['until'] !== '' and (string)$unit['until'] < $today;
}

/**
 * Session where a unit holds a place, or 0: pending units in their session, offered places (until their answer date)
 * in the offered session. Validated units count through their entry, the waiting list holds nothing.
 */
function rg_held_session($unit, $today) {
	$state = intval($unit['state']);
	if ($state === RG_PENDING) return intval($unit['session']);
	if ($state === RG_PROPOSED and !rg_proposal_expired($unit, $today)) return intval($unit['offered']);
	return 0;
}

/**
 * Changes of a unit when the archer answers a proposal (pure: returns the updates, or null when not allowed).
 * $unit: {state, session, offered, waited}; $answer:
 *   accept      takes the offered place: pending in the offered session (moved from its session when different);
 *   acceptWait  takes the offered place and stays on the waiting list of its full session (offered ≠ session);
 *   refuseWait  refuses, stays on the waiting list of its session;
 *   refuse      refuses and leaves (withdrawn);
 *   cancel      the organiser withdraws the proposal: back to the waiting list, or to pending when it was not waiting.
 * Returns ['unit' => [field => value], 'add' => {session, state, from} | null]: 'add' is a new unit (acceptWait).
 */
function rg_answer_changes($unit, $answer) {
	if (intval($unit['state']) !== RG_PROPOSED) return null;
	$session = intval($unit['session']);
	$offered = intval($unit['offered']);
	$back = !empty($unit['waited']) ? RG_WAITING : RG_PENDING;
	$clear = array('offered' => 0, 'until' => null, 'sentAt' => null);
	switch ($answer) {
		case 'accept':
			$u = array('state' => RG_PENDING) + $clear;
			if ($offered and $offered !== $session) $u += array('session' => $offered, 'from' => $session);
			return array('unit' => $u, 'add' => null);
		case 'acceptWait':
			if (!$offered or $offered === $session) return null;
			return array('unit' => array('state' => RG_WAITING) + $clear,
				'add' => array('session' => $offered, 'state' => RG_PENDING, 'from' => $session));
		case 'refuseWait':
			return array('unit' => array('state' => RG_WAITING) + $clear, 'add' => null);
		case 'refuse':
			return array('unit' => array('state' => RG_WITHDRAWN) + $clear, 'add' => null);
		case 'cancel':
			return array('unit' => array('state' => $back) + $clear, 'add' => null);
	}
	return null;
}

// ---------- comparison with IANSEO ----------

/**
 * Compares the units of the requests with the entries of IANSEO (license, either form, + session).
 * $requests: [{id, code, excluded, units: [{id, session, state}]}]
 * $entries:  [{code, session}]  every entry of the competition
 * Returns [requestId => {units: [unitId => 'entered'|'missing'|'toDelete'|''], elsewhere: [sessions…],
 *   toDelete: [sessions…]}]:
 * - entered:  the archer has an entry in that session;
 * - missing:  validated, but no entry (deleted in IANSEO, or the List load import failed): may be imported again;
 * - toDelete: refused or withdrawn unit (or excluded request) whose entry is still in IANSEO;
 * - elsewhere: sessions where the archer has an entry that no unit of the request asks for (moved by hand?).
 */
function rg_compare($requests, $entries) {
	$byCode = array();
	foreach ($entries as $e) $byCode[rg_license_key($e['code'])][intval($e['session'])] = true;
	$out = array();
	foreach ($requests as $r) {
		$in = $byCode[rg_license_key($r['code'])] ?? array();
		$res = array('units' => array(), 'elsewhere' => array(), 'toDelete' => array());
		$asked = array();
		foreach ($r['units'] as $u) {
			$s = intval($u['session']);
			$state = intval($u['state']);
			$has = isset($in[$s]);
			$gone = (!empty($r['excluded']) or $state === RG_REFUSED or $state === RG_WITHDRAWN);
			if ($gone) {
				$res['units'][$u['id']] = $has ? 'toDelete' : '';
				if ($has) $res['toDelete'][] = $s;
				continue;
			}
			$asked[$s] = true;
			if ($has) $res['units'][$u['id']] = 'entered';
			else $res['units'][$u['id']] = $state === RG_VALIDATED ? 'missing' : '';
		}
		if (empty($r['excluded'])) {
			foreach ($in as $s => $true) {
				if (!isset($asked[$s]) and !in_array($s, $res['toDelete'], true)) $res['elsewhere'][] = $s;
			}
		}
		sort($res['elsewhere']);
		sort($res['toDelete']);
		$out[$r['id']] = $res;
	}
	return $out;
}

// ---------- List load ----------

/**
 * "List load" lines (Partecipants/ListLoad.php, without "update": every line inserts an entry):
 * - one 4-column line per session (license, session, division, class): IANSEO takes name, sex, birth date and club
 *   from its license database, and creates one entry per session;
 * - then, once the entries exist (ListLoad processes lines in order), ##TARGET## and ##EMAIL##.
 *   ListLoad's ##TARGET## query crosses ALL the archer's entries (same code, division, class) with the matching faces
 *   ordered by TfId, and updates the entry of row n ("LIMIT n,1"). An archer with N such entries after the import
 *   needs N lines, n = faceIndex×N … faceIndex×N+N−1, to get the face on each of them.
 * $units:    [{code, session, division, class, faceIndex (int|null), email}]
 * $existing: ["code|division|class" => entries already in the competition]
 */
function rg_build_lines($units, $existing = array()) {
	$entries = array();
	$count = array();
	$faces = array();
	$emails = array();
	foreach ($units as $r) {
		$code = rg_line_value($r['code']);
		$div = rg_line_value($r['division']);
		$cl = rg_line_value($r['class']);
		$entries[] = implode("\t", array($code, intval($r['session']), $div, $cl));
		$key = "$code|$div|$cl";
		$count[$key] = ($count[$key] ?? 0) + 1;
		if ($r['faceIndex'] !== null and $r['faceIndex'] >= 0) $faces[$key] = array($code, $div, $cl, intval($r['faceIndex']));
		if (!empty($r['email']) and rg_valid_email($r['email'])) {
			$emails[$code] = implode("\t", array('##EMAIL##', $code, rg_line_value($r['email'])));
		}
	}
	$targets = array();
	foreach ($faces as $key => list($code, $div, $cl, $index)) {
		$n = $count[$key] + intval($existing[$key] ?? 0);
		for ($i = 0; $i < $n; $i++) $targets[] = implode("\t", array('##TARGET##', $code, $div, $cl, $index * $n + $i));
	}
	return array_merge($entries, $targets, array_values($emails));
}
