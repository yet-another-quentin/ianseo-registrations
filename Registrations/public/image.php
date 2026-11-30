<?php
/*
 * Registrations — PUBLIC image of the places left per session: public/image.php?c=<ToCode>, or
 * public/image.php?c=<ToCode>&f=compact (no header). Served only for competitions whose organiser publishes it.
 * - The query is checked BEFORE IANSEO starts: exactly "c", a short code of letters and digits, optionally followed
 *   by the fixed "&f=compact". IANSEO's own GET hooks (language, debug…) are never reached, and the code is only used
 *   in one SQL query.
 * - Malformed code, unknown competition, image not published: the same empty 404, after the same queries.
 * - No session cookie, no CORS header, nothing of the request echoed back.
 * - The PNG is drawn only when its data changed (fingerprint, rg_png()); a client holding it gets a 304.
 */

// No PHP session for this file: IANSEO's Globals.inc.php starts one, which would send a cookie and write a file on
// every view. The handler keeps nothing.
final class RgNoSession implements SessionHandlerInterface {
	public function open($path, $name): bool { return true; }
	public function close(): bool { return true; }
	public function read($id): string { return ''; }
	public function write($id, $data): bool { return true; }
	public function destroy($id): bool { return true; }
	#[\ReturnTypeWillChange]
	public function gc($max) { return 0; }
}

function rg_public_end($status, $headers = array()) {
	http_response_code($status);
	foreach ($headers as $h) header($h);
	header('Content-Length: 0');
	exit;
}

require_once(dirname(__DIR__) . '/image-core.php');

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox");
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' and $method !== 'HEAD') rg_public_end(405, array('Allow: GET, HEAD'));
if (!rg_img_valid_query($_SERVER['QUERY_STRING'] ?? '', $_GET)) rg_public_end(400);
$code = rg_img_valid_code($_GET['c']);
$format = rg_img_format($_GET['f'] ?? null);

session_set_save_handler(new RgNoSession(), false);
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
ini_set('session.cache_limiter', '');
$SKIP_AUTH = true;
require_once(dirname(__FILE__, 5) . '/config.php');
require_once(dirname(__DIR__) . '/places-image.php');
// IANSEO's Globals.inc.php sends no-cache headers
foreach (array('Expires', 'Last-Modified', 'Pragma', 'Set-Cookie') as $h) header_remove($h);
header('Cache-Control: no-store');

// a code refused by rg_img_valid_code() runs the same query as an unknown one ('' never matches)
$TourId = rg_img_tour_id($code);
$data = $TourId ? rg_image_data($TourId, $format) : null;
if (!$data or !$data['public'] or !function_exists('imagecreatetruecolor')) rg_public_end(404);

$etag = rg_img_etag($data['hash']);
// short freshness, then a revalidation that costs a 304 while nothing changes
$cache = array('ETag: ' . $etag, 'Cache-Control: public, max-age=60, must-revalidate', 'Cross-Origin-Resource-Policy: cross-origin', 'Vary: Accept-Encoding');
if (rg_img_etag_matches($_SERVER['HTTP_IF_NONE_MATCH'] ?? '', $etag)) rg_public_end(304, $cache);

$png = rg_png($data);
foreach ($cache as $h) header($h);
header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
if ($method === 'GET') echo $png;
