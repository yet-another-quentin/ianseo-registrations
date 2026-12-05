<?php
/*
 * Registrations — image of the places left: pure logic, without database or IANSEO (public parameters, cache
 * fingerprint and ETag, texts, dates, line breaks). Ported from the SessionPlaces module. Tested by tests/core.test.php.
 */

const RG_IMG_LANGS = array('fr', 'en');
const RG_IMG_FORMATS = array('full', 'compact');

/**
 * Competition code from the public URL (image.php?c=…), or '' when it is not acceptable. IANSEO's ToCode is a
 * varchar(8); only letters, digits, "_", "-" and "." (not first) get through: nothing else reaches SQL, and the code
 * is never used in a path, a header or the image.
 */
function rg_img_valid_code($c) {
	if (!is_string($c) or !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,7}$/D', $c)) return '';
	return $c;
}

// The public query string must be exactly "c=<code>" or "c=<code>&f=compact", checked on the raw string: any other
// parameter or value, array, duplicate (PHP would keep the last one) or encoded character is refused.
function rg_img_valid_query($queryString, $get) {
	if (!is_string($queryString) or !preg_match('/^c=[A-Za-z0-9_.-]{1,8}(&f=compact)?$/D', $queryString) or !is_array($get)) return false;
	$keys = array_keys($get);
	return is_string($get['c'] ?? null) and ($keys === array('c') or ($keys === array('c', 'f') and ($get['f'] ?? null) === 'compact'));
}

function rg_img_format($f) {
	return $f === 'compact' ? 'compact' : 'full';
}

// Text drawn in the image (names entered in IANSEO): valid UTF-8, no control or bidi characters, one line, limited.
function rg_img_text($s, $max = 80) {
	$s = (string)$s;
	if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
	$s = preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $s);
	$s = trim(preg_replace('/\s+/u', ' ', $s));
	return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
}

/**
 * Settings of the image (settings.image), cleaned against the sessions:
 *   public: served by public/image.php; lang; hidden: sessions left out; divisions: chips of the bow type quotas;
 *   couples: chips of the places per distance and face (target layout).
 */
function rg_clean_image($s, $orders, $defaultLang = 'fr') {
	$s = is_array($s) ? $s : array();
	$hidden = array_values(array_intersect($orders, array_map('intval', array_filter((array)($s['hidden'] ?? array()), 'is_scalar'))));
	sort($hidden);
	return array(
		'public' => !empty($s['public']),
		'lang' => in_array($s['lang'] ?? '', RG_IMG_LANGS, true) ? $s['lang'] : $defaultLang,
		'hidden' => $hidden,
		'divisions' => !isset($s['divisions']) || !empty($s['divisions']),
		'couples' => !isset($s['couples']) || !empty($s['couples']),
	);
}

// Label of a physical face for the image: "40 cm", "trispot 40 cm", "80 cm réduit"…
function rg_img_face_label($key, $lang) {
	if (!preg_match('/^([a-z0-9]+)-(\d+)$/', (string)$key, $m)) return (string)$key;
	$w = intval($m[2]);
	switch ($m[1]) {
		case 'tri': return ($lang === 'fr' ? 'trispot ' : 'triple spot ') . $w . ' cm';
		case 'outsmall': return $w . ' cm ' . ($lang === 'fr' ? 'réduit' : 'reduced');
		default: return $w . ' cm';
	}
}

// "18 m · 40 cm" from a size "18 m|40" (rg_couple_size()).
function rg_img_size_label($size) {
	$p = explode('|', (string)$size, 2);
	return count($p) === 2 ? $p[0] . ' · ' . $p[1] . ' cm' : (string)$size;
}

// "18 m · trispot 40 cm" from a couple "18 m|tri-40".
function rg_img_couple_label($couple, $lang) {
	$p = explode('|', (string)$couple, 2);
	return count($p) === 2 ? $p[0] . ' · ' . rg_img_face_label($p[1], $lang) : (string)$couple;
}

/**
 * Sessions drawn: not hidden, with targets. Places from rg_places(); chips per bow type quota and per size (distance and
 * diameter: a 40 cm place takes a single face or a triple spot) when asked, only the sizes with places left. $sessions: [{order, name, start}]. Returns [{order, name, start, capacity, used, free, divisions: [{name,
 * free}], couples: [{label, free}]}].
 */
function rg_img_sessions($sessions, $places, $settings, $divNames, $lang) {
	$out = array();
	foreach ($sessions as $s) {
		$p = $places[$s['order']] ?? null;
		if (!$p or $p['capacity'] <= 0 or in_array($s['order'], $settings['hidden'], true)) continue;
		// a chip never shows more places than the session has left: a full session is full for everyone
		$divs = $couples = array();
		if ($settings['divisions']) foreach ($p['divisions'] as $id => $d) $divs[] = array('name' => (string)($divNames[$id] ?? $id), 'free' => min($d['free'], $p['free']));
		if ($settings['couples'] and $p['layout']) {
			// deduced plan: the couples of one size share their places; configured layout: each has its own slots
			$sizes = array();
			foreach ($p['couples'] as $key => $c) {
				$size = rg_couple_size($key) ?? (string)$key;
				$sizes[$size] = empty($p['deduced']) ? ($sizes[$size] ?? 0) + $c['free'] : max($sizes[$size] ?? 0, $c['free']);
			}
			ksort($sizes);
			foreach ($sizes as $size => $free) if (($free = min($free, $p['free'])) > 0) $couples[] = array('label' => rg_img_size_label($size), 'free' => $free);
		}
		$out[] = array('order' => $s['order'], 'name' => (string)$s['name'], 'start' => (string)$s['start'], 'capacity' => $p['capacity'],
			'used' => $p['used'], 'free' => $p['free'], 'divisions' => $divs, 'couples' => $couples);
	}
	return $out;
}

// Fingerprint of everything the image is drawn from: same inputs, same image.
function rg_img_fingerprint($inputs) {
	return sha1(json_encode($inputs, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

function rg_img_etag($hash) {
	return 'W/"rg-' . $hash . '"';
}

// If-None-Match holds this ETag (weak comparison, list or "*")?
function rg_img_etag_matches($header, $etag) {
	$header = trim((string)$header);
	if ($header === '') return false;
	if ($header === '*') return true;
	$want = preg_replace('#^W/#', '', $etag);
	foreach (explode(',', $header) as $tag) {
		if (preg_replace('#^W/#', '', trim($tag)) === $want) return true;
	}
	return false;
}

function rg_img_t($lang, $key, $params = array()) {
	static $dict = array(
		'fr' => array(
			'heading' => 'PLACES RESTANTES', 'session' => 'Départ {n}', 'free.1' => 'place restante', 'free.n' => 'places restantes',
			'full' => 'COMPLET', 'taken' => '{used} / {capacity} inscrits', 'byDivision' => 'Par arme', 'byCouple' => 'Par blason',
			'chipFull' => 'complet', 'none' => 'Aucun départ à afficher.', 'updated' => 'Mis à jour le {date} à {time}', 'range' => 'du {from} au {to}',
		),
		'en' => array(
			'heading' => 'PLACES LEFT', 'session' => 'Session {n}', 'free.1' => 'place left', 'free.n' => 'places left',
			'full' => 'FULL', 'taken' => '{used} / {capacity} registered', 'byDivision' => 'Bow type', 'byCouple' => 'Target face',
			'chipFull' => 'full', 'none' => 'No session to show.', 'updated' => 'Updated on {date} at {time}', 'range' => 'from {from} to {to}',
		),
	);
	$s = $dict[$lang][$key] ?? $dict['en'][$key] ?? $key;
	foreach ($params as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
	return $s;
}

// "Samedi 12 décembre · 10:00" / "Saturday 12 December · 10:00" from "2026-12-12 10:00:00"; '' when unknown.
function rg_img_start($dt, $lang) {
	if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2}))?/', (string)$dt, $m) or $m[1] === '0000') return '';
	$ts = mktime(12, 0, 0, intval($m[2]), intval($m[3]), intval($m[1]));
	$s = ucfirst(rg_img_day($ts, $lang)) . ' ' . intval($m[3]) . ' ' . rg_img_month(intval($m[2]), $lang);
	if (isset($m[4]) and ($m[4] . $m[5]) !== '0000') $s .= ' · ' . $m[4] . ':' . $m[5];
	return $s;
}

// Dates of the competition: "12 décembre 2026", "12–13 décembre 2026", "du 30 novembre au 1er décembre 2026".
function rg_img_range($from, $to, $lang) {
	$p = function ($d) { return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$d, $m) && $m[1] !== '0000' ? array(intval($m[1]), intval($m[2]), intval($m[3])) : null; };
	$a = $p($from);
	$b = $p($to) ?: $a;
	if (!$a) return '';
	$day = function ($d) use ($lang) { return $lang === 'fr' && $d === 1 ? '1er' : (string)$d; };
	if ($a === $b) return $day($a[2]) . ' ' . rg_img_month($a[1], $lang) . ' ' . $a[0];
	if ($a[0] === $b[0] and $a[1] === $b[1]) return $day($a[2]) . '–' . $day($b[2]) . ' ' . rg_img_month($a[1], $lang) . ' ' . $a[0];
	return rg_img_t($lang, 'range', array(
		'from' => $day($a[2]) . ' ' . rg_img_month($a[1], $lang) . ($a[0] !== $b[0] ? ' ' . $a[0] : ''),
		'to' => $day($b[2]) . ' ' . rg_img_month($b[1], $lang) . ' ' . $b[0],
	));
}

function rg_img_month($m, $lang) {
	$names = $lang === 'fr'
		? array('janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre')
		: array('January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December');
	return $names[($m - 1) % 12];
}

function rg_img_day($ts, $lang) {
	$names = $lang === 'fr'
		? array('dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi')
		: array('Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday');
	return $names[intval(date('w', $ts))];
}

/**
 * Splits a text into lines no wider than $max, measured by $width(text). A word wider than a line is cut.
 * At most $maxLines lines; the last one ends with "…" when text is left over.
 */
function rg_img_wrap($text, $max, $width, $maxLines = 2) {
	$lines = array();
	$line = '';
	foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
		$try = $line === '' ? $word : $line . ' ' . $word;
		if ($width($try) <= $max) { $line = $try; continue; }
		if ($line !== '') $lines[] = $line;
		while ($width($word) > $max and mb_strlen($word) > 1) {
			$cut = mb_strlen($word) - 1;
			while ($cut > 1 and $width(mb_substr($word, 0, $cut)) > $max) $cut--;
			$lines[] = mb_substr($word, 0, $cut);
			$word = mb_substr($word, $cut);
		}
		$line = $word;
	}
	if ($line !== '') $lines[] = $line;
	if (count($lines) > $maxLines) {
		$lines = array_slice($lines, 0, $maxLines);
		$last = $lines[$maxLines - 1];
		while ($width($last . '…') > $max and ($sp = mb_strrpos($last, ' ')) !== false) $last = rtrim(mb_substr($last, 0, $sp));
		while ($last !== '' and $width($last . '…') > $max) $last = rtrim(mb_substr($last, 0, -1));
		$lines[$maxLines - 1] = $last . '…';
	}
	return $lines;
}
