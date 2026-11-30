<?php
/*
 * Registrations — image of the places left: data, fingerprint and cache. The drawing is in render.php, the public
 * address in public/image.php, the admin preview in preview.php. The image uses the very places of the module
 * (rg_places_of()): what the image shows is what the form and the import book.
 */

require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/image-core.php');

// Id of a competition from a code already checked by rg_img_valid_code(). The query runs for an empty code too, so
// that a refused code costs the same as an unknown one.
function rg_img_tour_id($code) {
	$r = safe_fetch(safe_r_sql("select ToId from Tournament where ToCode=" . StrSafe_DB((string)$code) . " and ToCode<>''"));
	return $r ? intval($r->ToId) : 0;
}

/**
 * Everything the image is drawn from, and its fingerprint (hash). Any change of an input — an entry, a request, a
 * setting, the competition's name or logo, the module version — changes the hash, hence the cached file and the ETag.
 * Anything new drawn in the image must be part of the fingerprint.
 */
function rg_image_data($TourId, $format = 'full') {
	$format = rg_img_format($format);
	$ref = rg_reference($TourId);
	$tour = safe_fetch(safe_r_sql("select ToId, ToCode, ToName, ToWhere, ToWhenFrom, ToWhenTo, length(ToImgL) as ImgL from Tournament where ToId=" . intval($TourId)));
	if (!$tour) return null;
	$settings = rg_settings($TourId, $ref);
	$img = $settings['image'];
	$places = rg_places_of($ref, $settings, rg_entries($TourId), rg_requests_raw($TourId));
	$divNames = array_column($ref['divisions'], 'name', 'id');
	$sessions = rg_img_sessions($ref['sessions'], $places, $img, $divNames, $img['lang']);
	$head = array('name' => (string)$tour->ToName, 'where' => (string)$tour->ToWhere, 'from' => (string)$tour->ToWhenFrom,
		'to' => (string)$tour->ToWhenTo, 'logo' => intval($tour->ImgL));
	$hash = rg_img_fingerprint(array(rg_version_info()['version'], intval(@filemtime(__DIR__ . '/render.php')), $format, $head, $img['lang'], $sessions));
	return array('tourId' => intval($tour->ToId), 'code' => (string)$tour->ToCode, 'format' => $format, 'head' => $head,
		'lang' => $img['lang'], 'places' => $sessions, 'public' => $img['public'], 'hash' => $hash);
}

// Left logo of the competition as a GD image, or null.
function rg_tour_logo($TourId) {
	if (!function_exists('imagecreatefromstring')) return null;
	$r = safe_fetch(safe_r_sql("select ToImgL as img from Tournament where ToId=" . intval($TourId)));
	if (!$r or !strlen((string)$r->img) or strlen($r->img) > 20000000) return null;
	$im = @imagecreatefromstring($r->img);
	return $im === false ? null : $im;
}

/**
 * Cache folder, outside the web folders, private to this installation and to the web server's user. On a shared
 * temporary folder, a folder created by someone else (or a link) is refused: the image is then drawn every time.
 */
function rg_cache_dir() {
	$dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ianseo-registrations-' . substr(sha1(__DIR__), 0, 12);
	if (!is_dir($dir) and !@mkdir($dir, 0700) and !is_dir($dir)) return null;
	if (is_link($dir) or !is_writable($dir)) return null;
	if (function_exists('posix_geteuid') and @fileowner($dir) !== posix_geteuid()) return null;
	return $dir;
}

/**
 * PNG of the data: read from the cache when its fingerprint is known, drawn otherwise. One drawing at a time per
 * competition (flock); the file is written aside then renamed, and the previous image of the competition removed.
 */
function rg_png($data) {
	require_once(__DIR__ . '/render.php');
	$dir = rg_cache_dir();
	if (!$dir) return rg_render($data);
	$id = intval($data['tourId']);
	$hash = preg_replace('/[^0-9a-f]/', '', $data['hash']);
	$prefix = $dir . DIRECTORY_SEPARATOR . $id . '-' . rg_img_format($data['format']) . '-';
	$file = $prefix . $hash . '.png';
	if (is_file($file) and ($png = @file_get_contents($file)) !== false and $png !== '') return $png;
	$lock = @fopen($dir . DIRECTORY_SEPARATOR . $id . '.lock', 'c');
	if ($lock) flock($lock, LOCK_EX);
	try {
		if (is_file($file) and ($png = @file_get_contents($file)) !== false and $png !== '') return $png;
		$png = rg_render($data);
		$tmp = @tempnam($dir, 'rg');
		if ($tmp and @file_put_contents($tmp, $png) === strlen($png) and @rename($tmp, $file)) {
			@chmod($file, 0600);
			foreach (glob($prefix . '*.png') ?: array() as $old) if ($old !== $file) @unlink($old);
		} elseif ($tmp) {
			@unlink($tmp);
		}
		return $png;
	} finally {
		if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
	}
}
