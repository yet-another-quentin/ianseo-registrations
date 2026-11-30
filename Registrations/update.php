<?php
/*
 * Registrations — updates from the GitHub releases of the module (administrators, one click).
 * Channels: "stable" (tagged releases, /releases/latest) and "latest" (build of main, pre-release tagged "latest",
 * its version in the release name: X.Y.(Z+1)-latest.STAMP.SHA, which version_compare() puts before X.Y.(Z+1)).
 */

function rg_version_info() {
	$v = @json_decode(@file_get_contents(__DIR__ . '/version.json'), true);
	return is_array($v) ? $v : array('version' => '0.0.0', 'repo' => '', 'asset' => RG_MODULE . '.zip');
}

/**
 * A test build: a build of main from the latest channel ("X.Y.Z-latest.STAMP.SHA") or the sources in development
 * ("0.0.0-dev"), i.e. any version with a suffix. Stable releases are plain "X.Y.Z".
 */
function rg_is_test_version($version) {
	return (bool)preg_match('/^\d+\.\d+\.\d+-/', (string)$version);
}

// Label of the menu entry: a test build is marked, so that nobody runs a competition with it unawares.
function rg_menu_label() {
	return rg_t('menu') . (rg_is_test_version(rg_version_info()['version']) ? ' 🧪' : '');
}

function rg_channel() {
	return rg_param_get(0, 'channel', 'stable') === 'latest' ? 'latest' : 'stable';
}

// GET, or POST of a form ($post) without following redirects. Returns [HTTP code, body, error].
function rg_http($url, $accept = '*/*', $timeout = 60, $post = null) {
	$ua = 'IANSEO-' . RG_MODULE;
	if (function_exists('curl_init')) {
		$ch = curl_init($url);
		$opts = array(
			CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $post === null, CURLOPT_MAXREDIRS => 5,
			CURLOPT_CONNECTTIMEOUT => min(10, $timeout), CURLOPT_TIMEOUT => $timeout,
			CURLOPT_HTTPHEADER => array('User-Agent: ' . $ua, 'Accept: ' . $accept),
		);
		if ($post !== null) {
			$opts[CURLOPT_POST] = true;
			$opts[CURLOPT_POSTFIELDS] = http_build_query($post);
		}
		curl_setopt_array($ch, $opts);
		$body = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err = curl_error($ch);
		curl_close($ch);
		if ($body === false) return array(0, '', $err ?: rg_t('connection'));
		return array($code, $body, $code >= 400 ? "HTTP $code" : '');
	}
	$http = array('header' => "User-Agent: $ua\r\nAccept: $accept\r\n", 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => $post === null ? 1 : 0);
	if ($post !== null) {
		$http['method'] = 'POST';
		$http['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
		$http['content'] = http_build_query($post);
	}
	$body = @file_get_contents($url, false, stream_context_create(array('http' => $http)));
	if ($body === false) return array(0, '', rg_t('connectionFopen'));
	$code = 0;
	if (!empty($http_response_header)) {
		foreach ($http_response_header as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = intval($m[1]);
	}
	return array($code, $body, $code >= 400 ? "HTTP $code" : '');
}

/**
 * Is $latest an update for $current on this channel?
 * Stable: strictly newer version. Latest: any different build, unless the installed version is a newer stable.
 */
function rg_is_update($channel, $latest, $current) {
	if ($latest === '' or $latest === $current) return false;
	if ($channel === 'latest') return strpos($current, '-latest.') !== false or version_compare($latest, $current, '>');
	return version_compare($latest, $current, '>');
}

function rg_update_check($force = false) {
	$info = rg_version_info();
	$channel = rg_channel();
	$cache = rg_param_get(0, 'updateCheck', array());
	if (!$force and !empty($cache['at']) and time() - $cache['at'] < 86400
		and ($cache['current'] ?? '') === $info['version'] and ($cache['channel'] ?? '') === $channel) {
		return $cache;
	}
	$res = array('at' => time(), 'channel' => $channel, 'current' => $info['version'], 'latest' => '', 'notes' => '', 'asset' => '', 'url' => '', 'error' => '');
	if (empty($info['repo'])) {
		$res['error'] = rg_t('repoMissing');
	} else {
		// `api` (optional in version.json) allows testing against a fake release server
		$api = rtrim($info['api'] ?? 'https://api.github.com', '/');
		$path = $channel === 'latest' ? '/releases/tags/latest' : '/releases/latest';
		list($code, $body, $err) = rg_http($api . '/repos/' . $info['repo'] . $path, 'application/vnd.github+json');
		$j = $err ? null : json_decode($body, true);
		if ($code == 404) {
			$res['error'] = rg_t('noRelease');
		} elseif (!$j or empty($j['tag_name'])) {
			$res['error'] = $err ?: rg_t('githubUnexpected');
		} else {
			$res['notes'] = (string)($j['body'] ?? '');
			$res['url'] = (string)($j['html_url'] ?? '');
			foreach ((array)($j['assets'] ?? array()) as $a) {
				if (($a['name'] ?? '') === $info['asset']) $res['asset'] = $a['browser_download_url'];
			}
			// the latest tag is fixed ("latest"): its version is in the release name
			$res['latest'] = $channel === 'latest' ? trim((string)($j['name'] ?? '')) : ltrim($j['tag_name'], 'vV');
		}
	}
	$res['available'] = ($res['asset'] !== '' and rg_is_update($channel, $res['latest'], $info['version']));
	rg_param_set(0, 'updateCheck', $res);
	return $res;
}

function rg_rrmdir($dir) {
	if (!is_dir($dir)) return;
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
		$f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
	}
	@rmdir($dir);
}

function rg_rcopy($src, $dst) {
	if (!is_dir($dst) and !@mkdir($dst, 0775, true)) return false;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
	foreach ($it as $f) {
		$target = $dst . DIRECTORY_SEPARATOR . $it->getSubPathName();
		if ($f->isDir()) {
			if (!is_dir($target) and !@mkdir($target, 0775, true)) return false;
		} elseif (!@copy($f->getPathname(), $target)) {
			return false;
		}
	}
	return true;
}

/**
 * Installs the release found by rg_update_check(). The current version is backed up in the server's temporary
 * folder — not in Modules/Custom/, where IANSEO would load its menu.php — and restored if any step fails.
 * Files are copied rather than renamed (Windows/XAMPP may lock them).
 */
function rg_update_install() {
	$check = rg_update_check(true);
	if (!$check['available']) return array('error' => $check['error'] ?: rg_t('noUpdate'));
	$manual = rg_t('manual', array('asset' => $check['asset']));
	if (!class_exists('ZipArchive')) return array('error' => rg_t('zipMissing') . $manual);

	$dir = __DIR__;
	if (!is_writable($dir)) return array('error' => rg_t('notWritable') . $manual);

	list($code, $body, $err) = rg_http($check['asset'], 'application/octet-stream');
	if ($err or !$body) return array('error' => rg_t('downloadFailed', array('error' => $err)) . $manual);

	$tmp = tempnam(sys_get_temp_dir(), 'rg');
	$extracted = $tmp . '-new';
	$backup = $tmp . '-backup';
	file_put_contents($tmp, $body);
	$cleanup = function () use ($tmp, $extracted, $backup) { @unlink($tmp); rg_rrmdir($extracted); rg_rrmdir($backup); };

	$zip = new ZipArchive();
	if ($zip->open($tmp) !== true) { $cleanup(); return array('error' => rg_t('zipUnreadable') . $manual); }
	$hasVersion = false;
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$name = str_replace('\\', '/', $zip->getNameIndex($i));
		if (strpos($name, '..') !== false or substr($name, 0, strlen(RG_MODULE) + 1) !== RG_MODULE . '/') {
			$zip->close(); $cleanup();
			return array('error' => rg_t('zipRefused', array('name' => $name)));
		}
		if ($name === RG_MODULE . '/version.json') $hasVersion = true;
	}
	if (!$hasVersion or !$zip->extractTo($extracted)) { $zip->close(); $cleanup(); return array('error' => rg_t('zipIncomplete') . $manual); }
	$zip->close();

	$new = @json_decode(@file_get_contents($extracted . '/' . RG_MODULE . '/version.json'), true);
	if (empty($new['version'])) { $cleanup(); return array('error' => rg_t('versionInvalid')); }

	if (!rg_rcopy($dir, $backup)) { $cleanup(); return array('error' => rg_t('backupFailed') . $manual); }
	if (!rg_rcopy($extracted . '/' . RG_MODULE, $dir)) {
		rg_rcopy($backup, $dir);
		$cleanup();
		return array('error' => rg_t('copyFailed') . $manual);
	}
	$cleanup();
	if (function_exists('opcache_reset')) @opcache_reset();
	rg_param_set(0, 'updateCheck', array());
	return array('ok' => true, 'version' => $new['version']);
}
