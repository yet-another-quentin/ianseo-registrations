<?php
/*
 * Registrations — PUBLIC form (no IANSEO login): public/register.php?c=<competition code>.
 * Stand-alone HTML page (no IANSEO template or menu) with a strict CSP: no inline script, the context is a JSON data
 * block read by register.js. Without a code, lists the competitions open for registration.
 * Only the files of this folder are meant to be reachable from the Internet (README › Putting IANSEO online safely).
 */
require_once(dirname(__DIR__) . '/form.php');
rg_session_ini();
$SKIP_AUTH = true;
require_once(dirname(__FILE__, 5) . '/config.php');

rg_ensure_schema();
rg_security_headers(true);
header('Content-Type: text/html; charset=UTF-8');

$keys = rg_turnstile_keys();
$lang = rg_public_lang();
$ctx = array('lang' => $lang, 'csrf' => rg_csrf_token(), 'turnstileSite' => $keys['site'], 'state' => 'list', 'tournaments' => array(), 'tour' => null);

$code = (string)($_GET['c'] ?? '');
if ($code === '') {
	$ctx['tournaments'] = rg_open_tournaments();
} else {
	$TourId = rg_public_tour_id($code);
	$tour = $TourId ? rg_tour_with_images($TourId) : null;
	$settings = $tour ? rg_settings($TourId) : null;
	$closed = $tour ? rg_form_closed($tour, $settings) : 'closed';
	if ($closed === 'closed') {
		// unknown and closed competitions look the same
		http_response_code(404);
		$ctx['state'] = 'closed';
	} else {
		$ctx['tour'] = rg_tour_public($tour);
		// schedule of the sessions open for registration (places are only shown once the archer is identified)
		$ctx['tour']['sessions'] = array_map(function ($s) {
			return array('order' => $s['order'], 'name' => $s['name'], 'start' => $s['start']);
		}, rg_form_sessions(rg_reference($TourId), $settings));
		$ctx['state'] = $closed ?: (rg_form_ready() ? 'form' : 'unavailable');
	}
}
$asset = function ($f) { return $f . '?v=' . rawurlencode(rg_version_info()['version'] . '-' . intval(@filemtime(__DIR__ . '/' . $f))); };
?>
<!DOCTYPE html>
<html lang="<?php echo $lang; ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo htmlspecialchars($ctx['tour']['name'] ?? ($lang === 'fr' ? 'Inscriptions en ligne' : 'Online registration'), ENT_QUOTES); ?></title>
<link rel="stylesheet" href="<?php echo $asset('register.css'); ?>">
<script type="application/json" id="rg-ctx"><?php echo json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
<script src="<?php echo $asset('i18n.js'); ?>"></script>
<script src="<?php echo $asset('register.js'); ?>" defer></script>
<?php if ($ctx['state'] === 'form') { ?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>
<?php } ?>
</head>
<body>
<main id="sr-app">
	<noscript><?php echo $lang === 'fr' ? 'JavaScript est nécessaire pour s\'inscrire.' : 'JavaScript is required to register.'; ?></noscript>
</main>
</body>
</html>
