<?php
/*
 * Registrations — preview of the image of the places left for the admin page (open competition, same rights as the
 * page), shown even when the public image is off (?f=compact: compact format; ?v=… only busts the browser cache).
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once(__DIR__ . '/places-image.php');

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox");
if (!CheckTourSession() or !hasFullACL(AclParticipants, 'pAdvancedEntries', AclReadWrite)
	or !function_exists('imagecreatetruecolor') or !($data = rg_image_data($_SESSION['TourId'], $_GET['f'] ?? null))) {
	http_response_code(404);
	exit;
}
$png = rg_png($data);
header('Cache-Control: private, no-store');
header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
echo $png;
