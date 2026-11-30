<?php
/*
 * Registrations — JSON API of the administration page.
 * Same rights as Partecipants/ListLoad.php; module updates require administrator rights.
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once(__DIR__ . '/lib.php');

if (!CheckTourSession()) JsonOut(array('error' => rg_t('noTournament')));
if (!hasFullACL(AclParticipants, 'pAdvancedEntries', AclReadWrite)) JsonOut(array('error' => rg_t('forbidden')));
// JSON body only: a cross-site form cannot send it
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' or stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) JsonOut(array('error' => rg_t('invalid')));

$TourId = intval($_SESSION['TourId']);
$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) JsonOut(array('error' => rg_t('invalid')));
$action = (string)($in['action'] ?? '');

function rg_require_admin() {
	if (!hasFullACL(AclRoot, '', AclReadWrite)) JsonOut(array('error' => rg_t('adminOnly')));
}

try {
	rg_ensure_schema();
	switch ($action) {
		case 'context':
			JsonOut(rg_context($TourId));

		case 'settings':
			$ref = rg_reference($TourId);
			$s = rg_clean_settings($in['settings'] ?? array(), $ref);
			rg_param_set($TourId, 'settings', rg_settings_json($s));
			JsonOut(rg_context($TourId));

		case 'search':
			JsonOut(array('archers' => rg_search(rg_tour($TourId), $in['q'] ?? '')));

		case 'offer':
			$archer = rg_lookup(rg_tour($TourId), $in['code'] ?? '');
			if (!$archer) rg_fail('licenseUnknown');
			JsonOut(rg_archer_offer($TourId, $archer));

		case 'add':
			$id = rg_add_manual($TourId, $in);
			JsonOut(array('id' => $id) + rg_context($TourId));

		case 'validate':
			// lines for Partecipants/ListLoad.php; the units are marked validated
			JsonOut(rg_validate($TourId, $in['ids'] ?? array()));

		case 'refuse':
			rg_set_state($TourId, $in['ids'] ?? array(), RG_REFUSED);
			JsonOut(rg_context($TourId));

		case 'withdraw':
			rg_set_state($TourId, $in['ids'] ?? array(), RG_WITHDRAWN);
			JsonOut(rg_context($TourId));

		case 'reset':
			rg_set_state($TourId, $in['ids'] ?? array(), RG_PENDING, array(RG_REFUSED, RG_WITHDRAWN, RG_VALIDATED));
			JsonOut(rg_context($TourId));

		case 'wait':
			rg_set_state($TourId, $in['ids'] ?? array(), RG_WAITING, array(RG_PENDING));
			JsonOut(rg_context($TourId));

		case 'propose':
			// another session, or the freed place of the unit's own session; the email comes with Mailer (lot 6)
			rg_propose($TourId, $in['id'] ?? 0, $in['to'] ?? 0, (string)($in['until'] ?? ''), !empty($in['force']));
			JsonOut(rg_context($TourId));

		case 'answer':
			rg_answer($TourId, $in['id'] ?? 0, (string)($in['answer'] ?? ''));
			JsonOut(rg_context($TourId));

		case 'priority':
			rg_set_priority($TourId, $in['ids'] ?? array(), intval($in['priority'] ?? 0));
			JsonOut(rg_context($TourId));

		case 'note':
			rg_set_note($TourId, $in['id'] ?? 0, $in['note'] ?? '');
			JsonOut(rg_context($TourId));

		case 'delete':
			rg_delete_request($TourId, $in['id'] ?? 0);
			JsonOut(rg_context($TourId));

		case 'turnstile':
			rg_require_admin();
			$keys = rg_turnstile_keys();
			$site = trim((string)($in['site'] ?? ''));
			$secret = trim((string)($in['secret'] ?? ''));
			if ($site !== '' and !preg_match('/^[A-Za-z0-9_-]{10,100}$/', $site)) JsonOut(array('error' => rg_t('invalid')));
			if ($secret !== '' and !preg_match('/^[A-Za-z0-9_-]{10,100}$/', $secret)) JsonOut(array('error' => rg_t('invalid')));
			// an empty secret keeps the stored one (it is never sent back to the page), unless the keys are cleared
			rg_param_set(0, 'turnstile', array('site' => $site, 'secret' => $site === '' ? '' : ($secret !== '' ? $secret : $keys['secret'])));
			rg_param_set(0, 'trustCf', !empty($in['trustCf']));
			JsonOut(rg_context($TourId));

		case 'formUrl':
			rg_require_admin();
			$url = rg_valid_form_url($in['url'] ?? '');
			if ($url === null) JsonOut(array('error' => rg_t('invalidUrl')));
			rg_param_set(0, 'formUrl', $url);
			JsonOut(rg_context($TourId));

		case 'update-check':
			rg_require_admin();
			JsonOut(rg_update_check(!empty($in['force'])));

		case 'update-channel':
			rg_require_admin();
			if (!in_array($in['channel'] ?? '', array('stable', 'latest'), true)) JsonOut(array('error' => rg_t('channelInvalid')));
			rg_param_set(0, 'channel', $in['channel']);
			JsonOut(array('ok' => true, 'channel' => $in['channel']));

		case 'update-install':
			rg_require_admin();
			JsonOut(rg_update_install());
	}
	JsonOut(array('error' => rg_t('unknownAction')));
} catch (RgError $e) {
	JsonOut(array('error' => $e->getMessage()));
} catch (Throwable $e) {
	JsonOut(array('error' => $e->getMessage()));
}
