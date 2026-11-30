<?php
/*
 * Registrations — PUBLIC JSON API of the form (no IANSEO login).
 * Actions: verify (license + birth date + Turnstile), offer (refresh places), submit (requests to validate).
 * Errors are i18n keys of public/i18n.js ({error: key, params}) translated by register.js.
 * The visitor never gets an IANSEO competition session: the competition comes from its code (c).
 */
require_once(dirname(__DIR__) . '/form.php');
rg_session_ini();
$SKIP_AUTH = true;
require_once(dirname(__FILE__, 5) . '/config.php');

try {
	rg_ensure_schema();
	rg_api_guard();

	$in = json_decode(file_get_contents('php://input'), true);
	if (!is_array($in)) rg_json(array('error' => 'err.request'), 400);
	$action = (string)($in['action'] ?? '');

	// competition: same answer for unknown and closed, so codes cannot be probed
	$TourId = rg_public_tour_id($in['c'] ?? '');
	$tour = $TourId ? rg_tour($TourId) : null;
	$settings = $tour ? rg_settings($TourId) : null;
	if (!$tour or ($closed = rg_form_closed($tour, $settings)) === 'closed') rg_json(array('error' => 'err.closed'), 404);
	if ($closed) rg_json(array('error' => 'err.' . $closed));
	if (!rg_form_ready()) rg_json(array('error' => 'err.unavailable'));

	$ip = rg_client_ip();

	switch ($action) {
		case 'verify':
			if (rg_rate_count('verify', 'ip', $ip, 900) >= RG_LIMIT_VERIFY_IP) rg_json(array('error' => 'err.rate'), 429);
			$license = rg_norm_license($in['license'] ?? '');
			$dob = (string)($in['dob'] ?? '');
			if (!rg_valid_license($license)) rg_json(array('error' => 'err.licenseFormat'));
			if (!rg_valid_date($dob)) rg_json(array('error' => 'err.dobFormat'));
			$key = rg_rate_key($license);
			if (rg_rate_count('verify', 'key', $key, 3600, true) >= RG_LIMIT_FAIL_LICENSE) rg_json(array('error' => 'err.rate'), 429);
			if (!rg_turnstile_verify($in['captcha'] ?? '', $ip)) {
				rg_rate_log($TourId, 'verify', $ip, '', false);
				rg_json(array('error' => 'err.captcha'));
			}
			$archer = rg_identify($tour, $license, $dob);
			rg_rate_log($TourId, 'verify', $ip, $key, (bool)$archer);
			if (!$archer) rg_json(array('error' => 'err.identity'));
			if (!$archer['valid']) rg_json(array('error' => 'err.licenseStatus'));
			rg_set_verified($TourId, $archer);
			// falls through: answer with the offer

		case 'offer':
			$archer = rg_verified($TourId);
			if (!$archer) rg_json(array('error' => 'err.expired'));
			$offer = rg_form_offer($TourId, $archer);
			if (!$offer['divisions']) rg_json(array('error' => 'err.noDivision'));
			rg_json(array(
				// only what the form needs: no birth date, no sex
				'archer' => array('code' => $archer['code'], 'lastName' => $archer['lastName'], 'firstName' => $archer['firstName'], 'club' => $archer['club']),
				'offer' => $offer,
				'allowFace' => $settings['form']['allowFace'],
				'ttl' => RG_VERIFY_TTL,
			));

		case 'submit':
			if (rg_rate_count('submit', 'ip', $ip, 3600) >= RG_LIMIT_SUBMIT_IP) rg_json(array('error' => 'err.rate'), 429);
			$archer = rg_verified($TourId);   // the license sent by the client, if any, is ignored
			if (!$archer) rg_json(array('error' => 'err.expired'));
			$req = array(
				'division' => (string)($in['division'] ?? ''),
				'face' => intval($in['face'] ?? 0),
				'sessions' => is_array($in['sessions'] ?? null) ? array_values($in['sessions']) : array(),
				'waitlist' => is_array($in['waitlist'] ?? null) ? array_values($in['waitlist']) : array(),
				'email' => trim((string)($in['email'] ?? '')),
				'consent' => !empty($in['consent']),
			);
			$comment = rg_clean_text($in['comment'] ?? '', 500);
			// language of the form the archer saw (it may come from ?Lang=): the emails to the archer are written in it
			$lang = in_array($in['lang'] ?? '', array('fr', 'en'), true) ? $in['lang'] : rg_public_lang();

			// places are checked again and booked under the competition's lock: two visitors cannot take the last place.
			// No rg_json() (exit) while the lock is held: the answer is sent after the lock is released.
			if (!rg_lock($TourId)) rg_json(array('error' => 'err.busy'), 503);
			try {
				$answer = rg_form_book($tour, $archer, $req, $comment, $lang);
			} finally {
				rg_unlock($TourId);
			}
			if (!empty($answer['ok'])) {
				rg_rate_log($TourId, 'submit', $ip, rg_rate_key($archer['code']), true);
				rg_clear_verified($TourId);
				// emails are queued here and sent after the answer reached the visitor (Mailer module, if configured)
				if (function_exists('rg_notify_new')) rg_notify_new($TourId, $answer['key']);
				unset($answer['key']);
			}
			rg_json($answer);
	}
	rg_json(array('error' => 'err.request'), 400);
} catch (Throwable $e) {
	error_log('Registrations: ' . $e->getMessage());
	rg_json(array('error' => 'err.server'), 500);
}
