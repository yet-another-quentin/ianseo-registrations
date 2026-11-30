<?php
/*
 * Registrations — emails through the optional Mailer module (Modules/Custom/Mailer). Templates: mailer-templates.php.
 * Nothing here fails when Mailer is missing or not configured: no email is sent, the page shows the texts instead.
 * No acknowledgement of a request: it would be read as a confirmation.
 *
 * UnNotified on a unit: 1 the validation (or "place freed") email was sent, 2 the refusal email. Units are claimed
 * with one UPDATE before the email is queued, so that two admin calls at the same time never send it twice; a new
 * decision resets the flag (rg_set_state()).
 */

require_once(__DIR__ . '/lib.php');

const RG_MAILS = array('validated', 'promoted', 'refused', 'proposal', 'organiser');

// Emails switched on per competition (settings.mails). Not set: on, except with the file source (its archers are
// told by SportRegions) where they start off.
function rg_clean_mails($m, $source) {
	$m = is_array($m) ? $m : array();
	$out = array();
	foreach (RG_MAILS as $k) $out[$k] = isset($m[$k]) ? !empty($m[$k]) : $source !== 'file';
	return $out;
}

function rg_mailer_installed() {
	return is_file(dirname(__DIR__) . '/Mailer/api.php');
}

function rg_mailer() {
	static $ok = null;
	if ($ok !== null) return $ok;
	if (!rg_mailer_installed()) return $ok = false;
	require_once(dirname(__DIR__) . '/Mailer/api.php');
	return $ok = (defined('MAILER_API') and MAILER_API >= 1 and mailer_available());
}

function rg_mailer_info($TourId) {
	global $CFG;
	$installed = rg_mailer_installed();
	$available = rg_mailer();
	return array(
		'installed' => $installed, 'available' => $available,
		'url' => $installed ? $CFG->ROOT_DIR . 'Modules/Custom/Mailer/index.php' : '',
		'contact' => $available ? mailer_contact($TourId)['email'] : '',
	);
}

// "Départ 1 – Samedi matin – samedi 16 janvier 2027 à 10:00", one line per session.
function rg_mail_sessions($ref, $orders, $lang) {
	$byOrder = array();
	foreach ($ref['sessions'] as $s) $byOrder[$s['order']] = $s;
	$orders = array_values(array_unique(array_map('intval', $orders)));
	sort($orders);
	return implode("\n", array_map(function ($o) use ($byOrder, $lang) {
		$s = $byOrder[$o] ?? array('name' => '', 'start' => '');
		return implode(' – ', array_filter(array(($lang === 'fr' ? 'Départ ' : 'Session ') . $o, $s['name'],
			$s['start'] ? mailer_format_date($s['start'], $lang, true) : ''), 'strlen'));
	}, $orders));
}

/**
 * Variables of an email about a request ($r: rg_requests_raw() row). {sessions} lists $orders; {waitlist} the
 * sessions of the request still on the waiting list (so "validated for session 1" is not read as "refused for 2").
 */
function rg_mail_vars($ref, $r, $orders, $lang) {
	$div = '';
	foreach ($ref['divisions'] as $d) if ($d['id'] === $r['division']) $div = $d['name'];
	$cls = '';
	foreach ($ref['classes'] as $c) if ($c['id'] === $r['class']) $cls = $c['name'];
	$waiting = array();
	foreach ($r['units'] as $u) if ($u['state'] === RG_WAITING) $waiting[] = $u['session'];
	return array(
		'archer.firstName' => $r['firstName'], 'archer.lastName' => $r['lastName'], 'archer.license' => $r['code'], 'archer.club' => $r['club'],
		'category' => implode(' – ', array_filter(array($div ?: $r['division'], $cls ?: $r['class']), 'strlen')),
		'face' => $r['face'] ? ($ref['facesById'][$r['face']]['name'] ?? '') : '',
		'sessions' => rg_mail_sessions($ref, $orders, $lang),
		'waitlist' => rg_mail_sessions($ref, $waiting, $lang),
		'reference' => strtoupper(substr($r['key'], 0, 8)),
		'comment' => $r['comment'],
	);
}

// Language of the archer's emails: the form's, else the competition's.
function rg_mail_lang($TourId, $r) {
	return in_array($r['lang'], array('fr', 'en'), true) ? $r['lang'] : mailer_default_lang($TourId);
}

/**
 * Claims units for an email: UnNotified from 0 to $flag in one UPDATE, only while still in $state. Only the call that
 * changed every unit sends the email. Returns false (and releases what it took) when another call was first.
 */
function rg_claim($ids, $state, $flag) {
	$in = implode(',', array_map('intval', $ids));
	safe_w_sql("update RegUnits set UnNotified=" . intval($flag) . " where UnId in ($in) and UnNotified=0 and UnState=" . intval($state));
	$n = safe_w_affected_rows();
	if ($n === count($ids)) return true;
	if ($n > 0) rg_unclaim($ids, $flag);
	return false;
}

function rg_unclaim($ids, $flag) {
	safe_w_sql("update RegUnits set UnNotified=0 where UnId in (" . implode(',', array_map('intval', $ids)) . ") and UnNotified=" . intval($flag));
}

/**
 * Validated units whose entry now exists in IANSEO (the List load import went through): one email per request, once
 * every validated session of it is in IANSEO. Called on every admin page load and API call. Only units decided in the
 * last 7 days, so that switching emails on later does not write to archers validated long ago. A request with a unit
 * taken from the waiting list gets the "place freed" email.
 */
function rg_notify_validated($TourId) {
	if (!rg_mailer()) return;
	$ref = rg_reference($TourId);
	$mails = rg_settings($TourId, $ref)['mails'];
	if (!$mails['validated'] and !$mails['promoted']) return;
	$entries = rg_entries($TourId);
	$has = array();
	foreach ($entries as $e) $has[rg_license_key($e['code']) . '|' . $e['session']] = true;
	$since = date('c', time() - 7 * 86400);
	foreach (rg_requests_raw($TourId) as $r) {
		if ($r['excluded'] or !rg_valid_email($r['email'])) continue;
		$todo = array_filter($r['units'], function ($u) use ($since) {
			return $u['state'] === RG_VALIDATED and !$u['notified'] and $u['decided'] and $u['decided'] >= $since;
		});
		if (!$todo) continue;
		foreach ($todo as $u) if (!isset($has[rg_license_key($r['code']) . '|' . $u['session']])) continue 2;
		$promoted = (bool)array_filter($todo, function ($u) { return $u['waited']; });
		if (!$mails[$promoted ? 'promoted' : 'validated']) continue;
		$ids = array_column($todo, 'id');
		if (!rg_claim($ids, RG_VALIDATED, 1)) continue;
		$lang = rg_mail_lang($TourId, $r);
		if (!mailer_queue($promoted ? 'registrations.promoted' : 'registrations.validated', $TourId, $r['email'],
			rg_mail_vars($ref, $r, array_column($todo, 'session'), $lang), array('lang' => $lang, 'ref' => 'rq' . $r['id']))) {
			rg_unclaim($ids, 1);
		}
	}
}

// Refused units: one email per request, listing the refused sessions.
function rg_notify_refused($TourId, $ids) {
	$ids = array_values(array_filter(array_map('intval', (array)$ids)));
	if (!$ids or !rg_mailer()) return;
	$ref = rg_reference($TourId);
	if (!rg_settings($TourId, $ref)['mails']['refused']) return;
	foreach (rg_requests_raw($TourId) as $r) {
		if (!rg_valid_email($r['email'])) continue;
		$units = array_filter($r['units'], function ($u) use ($ids) { return in_array($u['id'], $ids, true) and $u['state'] === RG_REFUSED and !$u['notified']; });
		if (!$units or !rg_claim(array_column($units, 'id'), RG_REFUSED, 2)) continue;
		$lang = rg_mail_lang($TourId, $r);
		if (!mailer_queue('registrations.refused', $TourId, $r['email'], rg_mail_vars($ref, $r, array_column($units, 'session'), $lang),
			array('lang' => $lang, 'ref' => 'rq' . $r['id']))) {
			rg_unclaim(array_column($units, 'id'), 2);
		}
	}
}

// Proposal of another session, or freed place offered: emailed when possible. Returns true when queued.
function rg_notify_proposal($TourId, $unitId) {
	if (!rg_mailer()) return false;
	$ref = rg_reference($TourId);
	if (!rg_settings($TourId, $ref)['mails']['proposal']) return false;
	foreach (rg_requests_raw($TourId) as $r) {
		foreach ($r['units'] as $u) {
			if ($u['id'] !== intval($unitId) or $u['state'] !== RG_PROPOSED or !rg_valid_email($r['email'])) continue;
			$lang = rg_mail_lang($TourId, $r);
			$vars = rg_mail_vars($ref, $r, array($u['session']), $lang) + array(
				'requestedSession' => rg_mail_sessions($ref, array($u['session']), $lang),
				'proposedSession' => rg_mail_sessions($ref, array($u['offered']), $lang),
				'deadline' => mailer_format_date($u['until'], $lang, true),
			);
			return (bool)mailer_queue($u['offered'] === $u['session'] ? 'registrations.offer' : 'registrations.proposal', $TourId, $r['email'], $vars,
				array('lang' => $lang, 'ref' => 'un' . $u['id']));
		}
	}
	return false;
}

// New request of the online form: notification of the competition's contact (reply-to: the archer).
function rg_notify_new($TourId, $key) {
	if (!rg_mailer()) return;
	$ref = rg_reference($TourId);
	if (!rg_settings($TourId, $ref)['mails']['organiser']) return;
	$contact = mailer_contact($TourId);
	if ($contact['email'] === '') return;
	foreach (rg_requests_raw($TourId) as $r) {
		if ($r['source'] !== 'form' or $r['key'] !== $key) continue;
		$lang = mailer_default_lang($TourId);
		$booked = array();
		foreach ($r['units'] as $u) if ($u['state'] === RG_PENDING) $booked[] = $u['session'];
		$base = rg_base_url();
		$vars = rg_mail_vars($ref, $r, $booked, $lang) + array('email' => $r['email'], 'adminUrl' => $base !== '' ? $base . 'index.php' : '');
		mailer_queue('registrations.new', $TourId, $contact['email'], $vars, array('lang' => $lang, 'replyTo' => $r['email'], 'ref' => 'rq' . $r['id']));
	}
}
