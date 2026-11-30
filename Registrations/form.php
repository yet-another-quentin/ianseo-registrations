<?php
/*
 * Registrations — online form source: settings, what the public form shows and books, and its protections
 * (IANSEO itself has no CSRF tokens, captcha or rate limiting). Used by the public files in public/ and by the admin
 * page. rg_session_ini() must run BEFORE IANSEO's config.php, which starts the PHP session (Common/Globals.inc.php).
 */

require_once(__DIR__ . '/lib.php');

const RG_VERIFY_TTL = 1200;          // seconds a license + birth date check stays valid for submitting
const RG_LIMIT_VERIFY_IP = 10;       // checks per IP per 15 minutes
const RG_LIMIT_FAIL_LICENSE = 5;     // failed checks per license per hour (any IP)
const RG_LIMIT_SUBMIT_IP = 5;        // submissions per IP per hour

// ---------- settings ----------

// Settings of the form (settings.form): open, deadline, sessions and divisions offered (none = all), face choice.
function rg_clean_form($f, $ref) {
	$f = is_array($f) ? $f : array();
	$orders = array_column($ref['sessions'], 'order');
	$divisions = array_column($ref['divisions'], 'id');
	return array(
		'open' => !empty($f['open']),
		'deadline' => (isset($f['deadline']) and rg_valid_date($f['deadline'])) ? $f['deadline'] : '',
		'sessions' => array_values(array_intersect($orders, array_map('intval', (array)($f['sessions'] ?? array())))),
		'divisions' => array_values(array_intersect($divisions, array_map('strval', (array)($f['divisions'] ?? array())))),
		'allowFace' => !empty($f['allowFace']),
	);
}

/**
 * Why the form of a competition is closed ('' when open): 'closed' (not the form source, or not opened), 'deadline',
 * 'over'. Unknown and closed competitions look the same to visitors.
 */
function rg_form_closed($tour, $settings) {
	$today = date('Y-m-d');
	if ($settings['source'] !== 'form' or !$settings['form']['open']) return 'closed';
	if ($settings['form']['deadline'] and $today > $settings['form']['deadline']) return 'deadline';
	if ($tour->ToWhenTo and $today > $tour->ToWhenTo) return 'over';
	return '';
}

function rg_turnstile_keys() {
	$k = rg_param_get(0, 'turnstile', array());
	return array('site' => (string)($k['site'] ?? ''), 'secret' => (string)($k['secret'] ?? ''));
}

// The form can be used: Turnstile keys set and HTTPS (plain http only for a local test install).
function rg_form_ready() {
	$keys = rg_turnstile_keys();
	return $keys['site'] !== '' and $keys['secret'] !== '' and (rg_is_https() or rg_is_local());
}

function rg_is_https() {
	return getMyScheme() === 'https'
		|| (rg_param_get(0, 'trustCf', false) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

// Local test install (http allowed): loopback client, or a localhost host name (Docker dev). A forged Host header
// only lets its sender use plain http for their own requests.
function rg_is_local() {
	$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
	return in_array($_SERVER['REMOTE_ADDR'] ?? '', array('127.0.0.1', '::1'), true) or in_array($host, array('localhost', '127.0.0.1', '[::1]'), true);
}

/**
 * Public address of the form chosen by the administrator (a short sub-domain served by the reverse proxy, README):
 * https (http for localhost only), no credentials, query or fragment. Returns it with a final "/" — the competition
 * code is appended to it — or null; '' clears the setting.
 */
function rg_valid_form_url($s) {
	$s = trim((string)$s);
	if ($s === '') return '';
	if (strlen($s) > 200 or !preg_match('#^https?://[^\s<>"\'\\\\]+$#i', $s)) return null;
	$u = parse_url($s);
	if (!$u or empty($u['host']) or isset($u['user']) or isset($u['pass']) or isset($u['query']) or isset($u['fragment'])) return null;
	$scheme = strtolower($u['scheme']);
	$host = strtolower($u['host']);
	if ($scheme === 'http' and $host !== 'localhost' and $host !== '127.0.0.1') return null;
	return $scheme . '://' . $host . (isset($u['port']) ? ':' . $u['port'] : '') . rtrim($u['path'] ?? '', '/') . '/';
}

/**
 * Address of the module folder, for the public link and the emails. Remembered from the admin pages (admin rights: a
 * trusted Host) when they are served over HTTPS, or when none is known yet. Public pages only read it: a visitor's
 * Host header is never put in an email.
 */
function rg_base_url($remember = false) {
	$stored = (string)rg_param_get(0, 'baseUrl', '');
	if ($remember and ($stored === '' or rg_is_https())) {
		$url = getMyScheme() . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/';
		if ($url !== $stored) rg_param_set(0, 'baseUrl', $url);
		return $url;
	}
	return $stored;
}

// Link to the form of a competition ('' when the site address is not known yet).
function rg_public_url($code) {
	$form = (string)rg_param_get(0, 'formUrl', '');
	if ($form !== '') return $form . rawurlencode($code);
	$base = rg_base_url();
	return $base === '' ? '' : $base . 'public/register.php?c=' . rawurlencode($code);
}

// ---------- what the form shows ----------

// Competition details entered in IANSEO (Competition › Competition data) and the URLs of its images.
function rg_tour_public($tour) {
	$images = array();
	foreach (array('L', 'R', 'B') as $t) {
		$size = intval($tour->{'Img' . $t} ?? 0);
		if ($size > 0) $images[$t] = 'register-logo.php?c=' . rawurlencode($tour->ToCode) . '&t=' . $t . '&v=' . $size;
	}
	return array(
		'code' => $tour->ToCode, 'name' => $tour->ToName, 'organiser' => (string)$tour->ToComDescr,
		'where' => (string)$tour->ToWhere, 'venue' => (string)$tour->ToVenue,
		'from' => $tour->ToWhenFrom, 'to' => $tour->ToWhenTo, 'images' => $images ?: new stdClass(),
	);
}

// Competition row with the sizes of its images (to know whether they exist, and as cache key).
function rg_tour_with_images($TourId) {
	return safe_fetch(safe_r_sql("select ToId, ToCode, ToName, ToComDescr, ToWhere, ToVenue, ToIocCode, ToWhenFrom, ToWhenTo,
		length(ToImgL) as ImgL, length(ToImgR) as ImgR, length(ToImgB) as ImgB from Tournament where ToId=" . intval($TourId)));
}

/**
 * Competition image (L: left logo, R: right logo, B: bottom banner), re-encoded as PNG with GD (and reduced), so that
 * only a real image ever leaves the server; without GD, sent as-is only when it is a PNG, JPEG or GIF.
 * Returns [mime, bytes] or null.
 */
function rg_tour_image($TourId, $type, $maxW = 1200, $maxH = 600) {
	if (!in_array($type, array('L', 'R', 'B'), true)) return null;
	$r = safe_fetch(safe_r_sql("select ToImg$type as img from Tournament where ToId=" . intval($TourId)));
	if (!$r or !strlen((string)$r->img)) return null;
	$data = $r->img;
	if (function_exists('imagecreatefromstring')) {
		$im = @imagecreatefromstring($data);
		if ($im === false) return null;
		$w = imagesx($im);
		$h = imagesy($im);
		$scale = min(1, $maxW / $w, $maxH / $h);
		if ($scale < 1) {
			$small = imagecreatetruecolor(max(1, intval($w * $scale)), max(1, intval($h * $scale)));
			imagealphablending($small, false);
			imagesavealpha($small, true);
			imagecopyresampled($small, $im, 0, 0, 0, 0, imagesx($small), imagesy($small), $w, $h);
			imagedestroy($im);
			$im = $small;
		} else {
			imagesavealpha($im, true);
		}
		ob_start();
		imagepng($im);
		imagedestroy($im);
		return array('image/png', ob_get_clean());
	}
	$info = @getimagesizefromstring($data);
	if (!$info or !in_array($info['mime'], array('image/png', 'image/jpeg', 'image/gif'), true)) return null;
	return array($info['mime'], $data);
}

function rg_open_tournaments() {
	$out = array();
	$q = safe_r_sql("select MpTournament from ModulesParameters where MpModule=" . StrSafe_DB(RG_MODULE)
		. " and MpParameter='settings' and MpTournament>0");
	while ($r = safe_fetch($q)) {
		$tour = rg_tour_with_images($r->MpTournament);
		if ($tour and rg_form_closed($tour, rg_settings($tour->ToId)) === '') $out[] = rg_tour_public($tour);
	}
	usort($out, function ($a, $b) { return strcmp($a['from'], $b['from']); });
	return $out;
}

// Sessions of the form: those ticked in its settings (none ticked = all), with targets.
function rg_form_sessions($ref, $settings) {
	return array_values(array_filter($ref['sessions'], function ($s) use ($settings) {
		return $s['capacity'] > 0 and (!$settings['form']['sessions'] or in_array($s['order'], $settings['form']['sessions'], true));
	}));
}

/**
 * What the form offers to an identified archer: divisions with the archer's class and faces; for each face, the
 * sessions with their availability: available (a free place for that bow type and face), or the reason why not, and
 * whether the waiting list takes it. Without face choice, only the category's default face is offered.
 */
function rg_form_offer($TourId, $archer) {
	$ref = rg_reference($TourId);
	$settings = rg_settings($TourId, $ref);
	$sessions = rg_form_sessions($ref, $settings);
	$offer = rg_archer_offer($TourId, $archer, array_column($sessions, 'order'), $settings['form']['divisions'] ?: null);
	$divisions = array();
	foreach ($offer['divisions'] as $d) {
		$faces = $settings['form']['allowFace'] ? $d['faces'] : array_slice($d['faces'], 0, 1);
		$d['faces'] = array_map(function ($f) use ($settings) {
			$list = array();
			foreach ($f['sessions'] as $order => $a) {
				$list[] = array('order' => intval($order), 'available' => $a['reason'] === '', 'reason' => $a['reason'], 'free' => $a['free'],
					'waitlist' => $settings['waitlist'] and $a['reason'] !== '' and $a['reason'] !== 'already');
			}
			return array('id' => $f['id'], 'name' => $f['name'], 'sessions' => $list);
		}, $faces);
		$divisions[] = $d;
	}
	return array(
		'sessions' => array_map(function ($s) { return array('order' => $s['order'], 'name' => $s['name'], 'start' => $s['start']); }, $sessions),
		'divisions' => $divisions,
	);
}

/**
 * Books a submission of the form: one unit per session, pending, or on the waiting list for the full sessions the
 * archer accepted to wait for ($req['waitlist']: the form showed them as such). A session that filled up while the
 * archer was choosing is reported, not silently put on the list. Caller holds the competition lock.
 * Returns ['ok', 'reference', 'sessions', 'waitlist'] or ['error' (i18n key), 'params', 'offer'].
 */
function rg_form_book($tour, $archer, $req, $comment, $lang) {
	$TourId = intval($tour->ToId);
	$settings = rg_settings($TourId);
	$offer = rg_form_offer($TourId, $archer);
	$div = null;
	foreach ($offer['divisions'] as $d) if ($d['id'] === (string)($req['division'] ?? '')) $div = $d;
	if (!$div) return array('error' => 'err.division');
	$face = null;
	foreach ($div['faces'] as $i => $f) if ($f['id'] === intval($req['face'] ?? 0) or (!intval($req['face'] ?? 0) and $i === 0)) $face = $f;
	if (!$face) return array('error' => 'err.face');
	$sessions = $req['sessions'] ?? array();
	if (!is_array($sessions) or !$sessions) return array('error' => 'err.noSession');
	$byOrder = array();
	foreach ($face['sessions'] as $s) $byOrder[$s['order']] = $s;
	$units = array();
	foreach ($sessions as $s) {
		if (!is_numeric($s) or !isset($byOrder[intval($s)]) or isset($units[intval($s)])) return array('error' => 'err.session');
		$a = $byOrder[intval($s)];
		if ($a['available']) $units[intval($s)] = array('state' => RG_PENDING, 'forced' => false);
		elseif ($a['waitlist'] and in_array(intval($s), array_map('intval', (array)($req['waitlist'] ?? array())), true)) $units[intval($s)] = array('state' => RG_WAITING, 'forced' => false);
		else return array('error' => 'err.sessionUnavailable', 'params' => array('order' => intval($s), 'reason' => $a['reason'] ?: 'full'), 'offer' => $offer);
	}
	if (!rg_valid_email($req['email'] ?? '')) return array('error' => 'err.email');
	if (empty($req['consent'])) return array('error' => 'err.consent');

	$key = bin2hex(random_bytes(8));
	$faceId = ($settings['form']['allowFace'] and $face !== $div['faces'][0]) ? $face['id'] : 0;
	rg_insert_request($TourId, array(
		'source' => 'form', 'key' => $key, 'code' => $archer['code'], 'lastName' => $archer['lastName'], 'firstName' => $archer['firstName'],
		'sex' => $archer['sex'], 'dob' => $archer['dob'], 'club' => $archer['club'], 'division' => $div['id'], 'class' => $div['class']['id'],
		'face' => $faceId, 'email' => (string)$req['email'], 'lang' => $lang, 'comment' => $comment, 'note' => '',
		'registered' => date('Y-m-d H:i:s'),
	), $units);
	$book = array_keys(array_filter($units, function ($u) { return $u['state'] === RG_PENDING; }));
	$wait = array_keys(array_filter($units, function ($u) { return $u['state'] === RG_WAITING; }));
	sort($book);
	sort($wait);
	return array('ok' => true, 'key' => $key, 'reference' => strtoupper(substr($key, 0, 8)), 'sessions' => $book, 'waitlist' => $wait);
}

// ---------- protections of the public pages ----------

function rg_request_is_https() {
	return (!empty($_SERVER['HTTPS']) and $_SERVER['HTTPS'] !== 'off')
		or strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

// Session cookie: not readable by scripts, not sent by cross-site requests, HTTPS only when served over HTTPS.
function rg_session_ini() {
	if (session_status() !== PHP_SESSION_NONE) return;
	ini_set('session.use_strict_mode', '1');
	ini_set('session.use_only_cookies', '1');
	ini_set('session.cookie_httponly', '1');
	ini_set('session.cookie_samesite', 'Lax');
	if (rg_request_is_https()) ini_set('session.cookie_secure', '1');
}

function rg_security_headers($html = false) {
	header('X-Content-Type-Options: nosniff');
	header('X-Frame-Options: DENY');
	header('Referrer-Policy: same-origin');
	header('Cache-Control: no-store');
	if ($html) {
		header("Content-Security-Policy: default-src 'self'; script-src 'self' https://challenges.cloudflare.com; "
			. "frame-src https://challenges.cloudflare.com; connect-src 'self'; style-src 'self'; img-src 'self' data:; "
			. "object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
	} else {
		header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
	}
}

// JSON answer of the public API. IANSEO's JsonOut() is not used: it allows any origin (CORS *).
function rg_json($data, $status = 200) {
	http_response_code($status);
	rg_security_headers(false);
	header('Content-Type: application/json; charset=UTF-8');
	$body = json_encode($data, JSON_UNESCAPED_UNICODE);
	// known length: the browser has the whole answer even if emails are then sent by this request (Mailer)
	header('Content-Length: ' . strlen($body));
	echo $body;
	exit;
}

function rg_client_ip() {
	if (rg_param_get(0, 'trustCf', false) and !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
		and filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
		return $_SERVER['HTTP_CF_CONNECTING_IP'];
	}
	return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function rg_csrf_token() {
	if (empty($_SESSION['RG']['csrf'])) $_SESSION['RG']['csrf'] = bin2hex(random_bytes(32));
	return $_SESSION['RG']['csrf'];
}

/**
 * Every public API call: POST only, from a page of this host (Origin, or Referer when Origin is absent) and scheme,
 * with the session's CSRF token in the X-RG-Token header. Host names are compared without the port (a reverse proxy
 * such as Nginx Proxy Manager forwards "Host: $host").
 */
function rg_api_guard() {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rg_json(array('error' => 'err.request'), 405);
	$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
	$from = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
	$fromHost = strtolower((string)parse_url($from, PHP_URL_HOST));
	$fromScheme = strtolower((string)parse_url($from, PHP_URL_SCHEME));
	if ($host === '' or $fromHost !== $host or $fromScheme !== (rg_is_https() ? 'https' : 'http')) rg_json(array('error' => 'err.request'), 403);
	$token = (string)($_SERVER['HTTP_X_RG_TOKEN'] ?? '');
	if (empty($_SESSION['RG']['csrf']) or !hash_equals($_SESSION['RG']['csrf'], $token)) rg_json(array('error' => 'err.expired'), 403);
}

// Cloudflare's documented test secret keys answer with a fixed hostname: the hostname check is skipped for them.
function rg_turnstile_is_test_key($secret) {
	return (bool)preg_match('/^[123]x0{31}AA$/', $secret);
}

function rg_turnstile_verify($token, $ip) {
	$keys = rg_turnstile_keys();
	if ($keys['secret'] === '' or !is_string($token) or $token === '' or strlen($token) > 2048) return false;
	list($code, $body, $err) = rg_http('https://challenges.cloudflare.com/turnstile/v0/siteverify', 'application/json', 5,
		array('secret' => $keys['secret'], 'response' => $token, 'remoteip' => $ip));
	$j = $err ? null : json_decode($body, true);
	if (!is_array($j) or empty($j['success'])) return false;
	if (!rg_turnstile_is_test_key($keys['secret'])) {
		$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
		if (strtolower((string)($j['hostname'] ?? '')) !== $host) return false;
	}
	return true;
}

// Rate limiting (RegAttempts; rows older than 24 h purged).
function rg_rate_key($license) {
	return hash('sha256', 'rg|' . rg_license_key($license));
}

function rg_rate_count($type, $field, $value, $seconds, $failedOnly = false) {
	$col = $field === 'ip' ? 'RaIp' : 'RaKey';
	$q = safe_r_sql("select count(*) as n from RegAttempts where RaType=" . StrSafe_DB($type)
		. " and $col=" . StrSafe_DB($value) . " and RaTime >= " . StrSafe_DB(date('Y-m-d H:i:s', time() - $seconds))
		. ($failedOnly ? " and RaOk=0" : ''));
	return intval(safe_fetch($q)->n);
}

function rg_rate_log($TourId, $type, $ip, $key, $ok) {
	safe_w_sql("insert into RegAttempts set RaTournament=" . intval($TourId) . ", RaIp=" . StrSafe_DB(substr($ip, 0, 45))
		. ", RaKey=" . StrSafe_DB($key) . ", RaType=" . StrSafe_DB($type) . ", RaOk=" . ($ok ? 1 : 0)
		. ", RaTime=" . StrSafe_DB(date('Y-m-d H:i:s')));
	if (mt_rand(1, 50) === 1) safe_w_sql("delete from RegAttempts where RaTime < " . StrSafe_DB(date('Y-m-d H:i:s', time() - 86400)));
}

/**
 * License + birth date check (rg_lookup() on both forms of the license). Returns null when unknown or when the birth
 * date does not match: callers must not tell the two cases apart.
 */
function rg_identify($tour, $code, $dob) {
	$a = rg_lookup($tour, $code);
	if (!$a or $a['dob'] === '' or !hash_equals($a['dob'], (string)$dob)) return null;
	return $a;
}

// The verified identity lives in the PHP session only, for RG_VERIFY_TTL seconds.
function rg_verified($TourId) {
	$v = $_SESSION['RG']['verified'][intval($TourId)] ?? null;
	if (!is_array($v) or time() - intval($v['at'] ?? 0) > RG_VERIFY_TTL) return null;
	return $v['archer'];
}

function rg_set_verified($TourId, $archer) {
	session_regenerate_id(true);
	$_SESSION['RG']['verified'][intval($TourId)] = array('archer' => $archer, 'at' => time());
}

function rg_clear_verified($TourId) {
	unset($_SESSION['RG']['verified'][intval($TourId)]);
}

// Language of the public pages: ?Lang=, IANSEO's language cookie, then the browser's languages by primary subtag
// ("fr-FR" counts as French; IANSEO's SelectLanguage() only knows exact codes).
function rg_public_lang() {
	foreach (array($_REQUEST['Lang'] ?? '', $_COOKIE['UseLanguage'] ?? '') as $l) {
		if (is_string($l) and preg_match('/^(fr|en)/i', $l, $m)) return strtolower($m[1]);
	}
	foreach (explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $l) {
		$l = strtolower(trim(explode(';', $l)[0]));
		if (preg_match('/^(fr|en)\b/', $l, $m)) return $m[1];
	}
	return 'en';
}

// Competition id from a public code, the same way for unknown and malformed codes.
function rg_public_tour_id($code) {
	$code = (string)$code;
	return preg_match('/^[A-Za-z0-9_.-]{1,20}$/', $code) ? intval(getIdFromCode($code)) : 0;
}
