<?php
/*
 * Registrations — drawing of the image of the places left with GD. Only called by rg_png() (places-image.php) when the image is not cached.
 * Two formats: 'full' (header with the logo and the competition, a card per session, footer) and 'compact' (a narrow
 * list of the sessions, nothing else). Drawn at twice the size then reduced, for smooth shapes. The layout runs twice: once without an image to know the
 * height, then for real. Fonts: IANSEO's own (Roboto, else FreeSans, in Common/tcpdf/fonts); without FreeType,
 * GD's built-in font with ASCII text.
 */

const RG_W = 1080;   // width of the image
const RG_W_COMPACT = 640;
const RG_SS = 2;     // supersampling

function rg_render($data) {
	$fonts = rg_fonts();
	$compact = $data['format'] === 'compact';
	$W = $compact ? RG_W_COMPACT : RG_W;
	$logo = !$compact && $data['head']['logo'] ? rg_tour_logo($data['tourId']) : null;
	$layout = function ($im) use ($compact, $data, $fonts, $logo) {
		return $compact ? rg_layout_compact($data, $im, $fonts) : rg_layout($data, $im, $fonts, $logo);
	};
	$h = $layout(null);
	$im = imagecreatetruecolor($W * RG_SS, $h * RG_SS);
	imagealphablending($im, true);
	$layout($im);
	if ($logo) imagedestroy($logo);
	$out = imagecreatetruecolor($W, $h);
	imagecopyresampled($out, $im, 0, 0, 0, 0, $W, $h, $W * RG_SS, $h * RG_SS);
	imagedestroy($im);
	ob_start();
	imagepng($out, null, 9);
	imagedestroy($out);
	return ob_get_clean();
}

function rg_fonts() {
	if (!function_exists('imagettftext')) return null;
	$dir = dirname(__DIR__, 3) . '/Common/tcpdf/fonts/';
	foreach (array(array('Roboto-Regular.ttf', 'Roboto-Bold.ttf'), array('FreeSans.ttf', 'FreeSansBold.ttf')) as $f) {
		if (is_file($dir . $f[0]) and is_file($dir . $f[1])) return array($dir . $f[0], $dir . $f[1]);
	}
	return null;
}

/**
 * Colours and drawing helpers: $width(text, size, bold), $text(x, baseline, text, size, colour, bold, align),
 * $box(x, y, w, h, radius, colour). Coordinates and sizes at scale 1, multiplied by RG_SS when drawing; without
 * $im, nothing is drawn (measuring pass).
 */
function rg_tools($im, $fonts) {
	$S = RG_SS;
	$col = array();
	foreach (array('bg' => 0xf4f2ec, 'card' => 0xffffff, 'line' => 0xdedbd3, 'text' => 0x1d1d1b, 'muted' => 0x6b6a66,
		'green' => 0x2f6f4f, 'greenBg' => 0xe1efe6, 'orange' => 0xa35f00, 'orangeBg' => 0xfbefd9, 'red' => 0xb3261e,
		'redBg' => 0xf6e1df, 'bar' => 0xe7e4dc) as $k => $rgb) {
		$col[$k] = $im ? imagecolorallocate($im, $rgb >> 16, ($rgb >> 8) & 255, $rgb & 255) : 0;
	}

	// text helpers: size in points at scale 1
	$width = function ($text, $size, $bold = false) use ($fonts, $S) {
		if (!$fonts) return strlen(rg_ascii($text)) * imagefontwidth(5) / $S * ($size / 13);
		$b = imagettfbbox($size * $S, 0, $fonts[$bold ? 1 : 0], $text);
		return (max($b[2], $b[4]) - min($b[0], $b[6])) / $S;
	};
	$text = function ($x, $baseline, $text, $size, $color, $bold = false, $align = 'left') use ($im, $fonts, $S, $width) {
		if (!$im or $text === '') return;
		if ($align === 'right') $x -= $width($text, $size, $bold);
		if ($fonts) {
			imagettftext($im, $size * $S, 0, intval($x * $S), intval($baseline * $S), $color, $fonts[$bold ? 1 : 0], $text);
		} else {
			imagestring($im, 5, intval($x * $S), intval(($baseline - 12) * $S), rg_ascii($text), $color);
		}
	};
	$box = function ($x, $y, $w, $h, $r, $color) use ($im, $S) {
		if ($im) rg_round_rect($im, $x * $S, $y * $S, $w * $S, $h * $S, $r * $S, $color);
	};
	return array($col, $width, $text, $box);
}

/**
 * Lays out (and draws, when $im is given) the full image; returns its height at scale 1.
 */
function rg_layout($data, $im, $fonts, $logo) {
	$lang = $data['lang'];
	$S = RG_SS;
	$M = 56;          // outer margin
	$P = 32;          // card padding
	$W = RG_W;
	list($col, $width, $text, $box) = rg_tools($im, $fonts);

	$y = $M;
	if ($im) imagefilledrectangle($im, 0, 0, imagesx($im), imagesy($im), $col['bg']);

	// ----- header: logo, "PLACES LEFT", name of the competition, dates and town -----
	$tx = $M;
	$logoH = 0;
	if ($logo) {
		$lw = imagesx($logo);
		$lh = imagesy($logo);
		$scale = min(128 / $lw, 128 / $lh);
		$dw = max(1, intval($lw * $scale));
		$logoH = max(1, intval($lh * $scale));
		if ($im) imagecopyresampled($im, $logo, $M * $S, $y * $S, 0, 0, $dw * $S, $logoH * $S, $lw, $lh);
		$tx = $M + $dw + 28;
	}
	$tw = $W - $M - $tx;
	$ty = $y;
	$text($tx, $ty + 22, rg_img_t($lang, 'heading'), 15, $col['green'], true);
	$ty += 30;
	foreach (rg_img_wrap(rg_img_text($data['head']['name'], 120), $tw, function ($s) use ($width) { return $width($s, 29, true); }, 2) as $line) {
		$text($tx, $ty + 40, $line, 29, $col['text'], true);
		$ty += 48;
	}
	$sub = array_filter(array(rg_img_range($data['head']['from'], $data['head']['to'], $lang), rg_img_text($data['head']['where'], 60)));
	if ($sub) {
		$line = rg_img_wrap(implode(' · ', $sub), $tw, function ($s) use ($width) { return $width($s, 17); }, 1)[0];
		$text($tx, $ty + 30, $line, 17, $col['muted']);
		$ty += 36;
	}
	$y = max($y + $logoH, $ty) + 32;

	// ----- one card per session -----
	$cw = $W - 2 * $M;
	$ix = $M + $P;
	$iw = $cw - 2 * $P;
	if (!$data['places']) {
		$box($M, $y, $cw, 96, 16, $col['line']);
		$box($M + 1, $y + 1, $cw - 2, 94, 15, $col['card']);
		$text($ix, $y + 56, rg_img_t($lang, 'none'), 18, $col['muted']);
		$y += 96 + 20;
	}
	$noop = function () {};
	foreach ($data['places'] as $s) {
		// measured first (nothing drawn), so that the card background goes under the content
		$h = rg_card($s, $lang, $col, $width, $noop, $noop, $ix, $iw, $y + $P) - $y + $P;
		$box($M, $y, $cw, $h, 16, $col['line']);
		$box($M + 1, $y + 1, $cw - 2, $h - 2, 15, $col['card']);
		rg_card($s, $lang, $col, $width, $text, $box, $ix, $iw, $y + $P);
		$y += $h + 20;
	}

	// ----- footer -----
	$text($M, $y + 22, rg_img_t($lang, 'updated', array('date' => date('d/m/Y'), 'time' => date('H:i'))), 13, $col['muted']);
	return intval($y + 22 + $M - 16);
}

/**
 * Compact image: one line per session (name, places left), the date below, a thin fill bar and the places per bow
 * type and distance as small chips. No header, logo nor footer. Returns the height at scale 1.
 */
function rg_layout_compact($data, $im, $fonts) {
	$lang = $data['lang'];
	$W = RG_W_COMPACT;
	$P = 20;          // padding
	list($col, $width, $text, $box) = rg_tools($im, $fonts);
	if ($im) {
		imagefilledrectangle($im, 0, 0, imagesx($im), imagesy($im), $col['line']);
		imagefilledrectangle($im, RG_SS, RG_SS, imagesx($im) - RG_SS - 1, imagesy($im) - RG_SS - 1, $col['card']);
	}
	$x = $P;
	$w = $W - 2 * $P;
	$y = 0;
	if (!$data['places']) {
		$text($x, 38, rg_img_t($lang, 'none'), 15, $col['muted']);
		return 60;
	}
	foreach ($data['places'] as $i => $s) {
		if ($i > 0 and $im) imagefilledrectangle($im, $x * RG_SS, $y * RG_SS, ($x + $w) * RG_SS - 1, $y * RG_SS + 1, $col['line']);
		$y += 14;
		$full = $s['free'] <= 0;
		$tone = $full ? 'red' : ($s['free'] <= max(2, intval($s['capacity'] / 10)) ? 'orange' : 'green');

		// right: "12 places left" or FULL
		if ($full) {
			$rw = $width(rg_img_t($lang, 'full'), 17, true);
			$text($x + $w, $y + 22, rg_img_t($lang, 'full'), 17, $col['red'], true, 'right');
		} else {
			$label = rg_img_t($lang, $s['free'] === 1 ? 'free.1' : 'free.n');
			$lw = $width($label, 13);
			$rw = $lw + 6 + $width((string)$s['free'], 20, true);
			$text($x + $w, $y + 22, $label, 13, $col['muted'], false, 'right');
			$text($x + $w - $lw - 6, $y + 22, (string)$s['free'], 20, $col[$tone], true, 'right');
		}

		// left: name (or "Session N"), then "Session N · day date · time"
		$tw = $w - $rw - 16;
		$name = rg_img_text($s['name'], 60);
		$title = $name !== '' ? $name : rg_img_t($lang, 'session', array('n' => $s['order']));
		$text($x, $y + 22, rg_img_wrap($title, $tw, function ($t) use ($width) { return $width($t, 16, true); }, 1)[0] ?? '', 16, $col['text'], true);
		$y += 30;
		$when = array_filter(array($name !== '' ? rg_img_t($lang, 'session', array('n' => $s['order'])) : '', rg_img_start($s['start'], $lang)));
		if ($when) {
			$text($x, $y + 16, rg_img_wrap(implode(' · ', $when), $tw, function ($t) use ($width) { return $width($t, 12); }, 1)[0] ?? '', 12, $col['muted']);
			$y += 24;
		}

		// thin fill bar
		$y += 4;
		$ratio = $s['capacity'] > 0 ? min(1, $s['used'] / $s['capacity']) : 1;
		$box($x, $y, $w, 6, 3, $col['bar']);
		if ($ratio > 0) $box($x, $y, max(6, $w * $ratio), 6, 3, $col[$tone]);
		$y += 6;

		// chips per bow type then per distance, on as many lines as needed
		$chips = array();
		foreach ($s['divisions'] as $d) $chips[] = array(rg_img_text($d['name'], 30), $d['free']);
		foreach ($s['couples'] as $d) $chips[] = array($d['label'], $d['free']);
		if ($chips) {
			$y += 10;
			$cx = $x;
			foreach ($chips as $chip) {
				$t = $chip[0] . ' · ' . ($chip[1] > 0 ? $chip[1] : rg_img_t($lang, 'chipFull'));
				$cwid = $width($t, 12, true) + 20;
				if ($cx > $x and $cx + $cwid > $x + $w) {
					$cx = $x;
					$y += 30;
				}
				$c = $chip[1] > 0 ? 'green' : 'red';
				$box($cx, $y, $cwid, 24, 12, $col[$c . 'Bg']);
				$text($cx + 10, $y + 17, $t, 12, $col[$c], true);
				$cx += $cwid + 6;
			}
			$y += 24;
		}
		$y += 14;
	}
	return intval($y);
}

/**
 * One session: name and date on the left, places left on the right, fill bar, then the places per bow type and per
 * distance as chips. Returns the y below the content.
 */
function rg_card($s, $lang, $col, $width, $text, $box, $x, $w, $y) {
	$full = $s['free'] <= 0;
	$tone = $full ? 'red' : ($s['free'] <= max(2, intval($s['capacity'] / 10)) ? 'orange' : 'green');

	// right: big number + "places left", or FULL
	if ($full) {
		$rw = $width(rg_img_t($lang, 'full'), 28, true);
		$text($x + $w, $y + 40, rg_img_t($lang, 'full'), 28, $col['red'], true, 'right');
		$rightH = 48;
	} else {
		$label = rg_img_t($lang, $s['free'] === 1 ? 'free.1' : 'free.n');
		$rw = max($width((string)$s['free'], 44, true), $width($label, 14));
		$text($x + $w, $y + 50, (string)$s['free'], 44, $col[$tone], true, 'right');
		$text($x + $w, $y + 76, $label, 14, $col['muted'], false, 'right');
		$rightH = 82;
	}

	// left: name (or "Session N") and "Session N · day date · time"
	$lw = $w - $rw - 24;
	$name = rg_img_text($s['name'], 60);
	$title = $name !== '' ? $name : rg_img_t($lang, 'session', array('n' => $s['order']));
	$title = rg_img_wrap($title, $lw, function ($t) use ($width) { return $width($t, 23, true); }, 1)[0] ?? '';
	$text($x, $y + 30, $title, 23, $col['text'], true);
	$when = array_filter(array($name !== '' ? rg_img_t($lang, 'session', array('n' => $s['order'])) : '', rg_img_start($s['start'], $lang)));
	$leftH = 36;
	if ($when) {
		$text($x, $y + 64, rg_img_wrap(implode(' · ', $when), $lw, function ($t) use ($width) { return $width($t, 16); }, 1)[0] ?? '', 16, $col['muted']);
		$leftH = 74;
	}
	$y += max($leftH, $rightH) + 18;

	// fill bar and "used / capacity registered"
	$ratio = $s['capacity'] > 0 ? min(1, $s['used'] / $s['capacity']) : 1;
	$box($x, $y, $w, 14, 7, $col['bar']);
	if ($ratio > 0) $box($x, $y, max(14, $w * $ratio), 14, 7, $col[$tone]);
	$y += 14;
	$text($x, $y + 28, rg_img_t($lang, 'taken', array('used' => $s['used'], 'capacity' => $s['capacity'])), 13, $col['muted']);
	$y += 36;

	// chips per bow type (SelfRegistration quotas) and per distance (targets set in the module)
	$groups = array();
	if ($s['divisions']) $groups[] = array(rg_img_t($lang, 'byDivision'), array_map(function ($d) { return array(rg_img_text($d['name'], 30), $d['free']); }, $s['divisions']));
	// places per distance and face, when the session has a target layout
	if ($s['couples']) $groups[] = array(rg_img_t($lang, 'byCouple'), array_map(function ($d) { return array($d['label'], $d['free']); }, $s['couples']));
	$labelW = 0;
	foreach ($groups as $g) $labelW = max($labelW, $width($g[0], 14) + 20);
	foreach ($groups as $g) {
		$y += 14;
		$text($x, $y + 24, $g[0], 14, $col['muted']);
		$cx = $x + $labelW;
		foreach ($g[1] as $chip) {
			$t = $chip[0] . ' · ' . ($chip[1] > 0 ? $chip[1] : rg_img_t($lang, 'chipFull'));
			$cwid = $width($t, 15, true) + 28;
			if ($cx > $x + $labelW and $cx + $cwid > $x + $w) {
				$cx = $x + $labelW;
				$y += 46;
			}
			$c = $chip[1] > 0 ? 'green' : 'red';
			$box($cx, $y, $cwid, 36, 18, $col[$c . 'Bg']);
			$text($cx + 14, $y + 25, $t, 15, $col[$c], true);
			$cx += $cwid + 10;
		}
		$y += 36;
	}
	return $y;
}

// Filled rectangle with rounded corners (pixels of the drawing).
function rg_round_rect($im, $x, $y, $w, $h, $r, $color) {
	$x = intval($x); $y = intval($y); $w = intval($w); $h = intval($h);
	$r = intval(min($r, $w / 2, $h / 2));
	if ($w <= 0 or $h <= 0) return;
	if ($r <= 0) { imagefilledrectangle($im, $x, $y, $x + $w - 1, $y + $h - 1, $color); return; }
	imagefilledrectangle($im, $x + $r, $y, $x + $w - 1 - $r, $y + $h - 1, $color);
	imagefilledrectangle($im, $x, $y + $r, $x + $w - 1, $y + $h - 1 - $r, $color);
	foreach (array(array($x + $r, $y + $r), array($x + $w - 1 - $r, $y + $r), array($x + $r, $y + $h - 1 - $r), array($x + $w - 1 - $r, $y + $h - 1 - $r)) as $c) {
		imagefilledellipse($im, $c[0], $c[1], 2 * $r, 2 * $r, $color);
	}
}

// Text for GD's built-in font (no FreeType): ASCII only.
function rg_ascii($s) {
	$a = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : false;
	return preg_replace('/[^\x20-\x7E]/', '?', $a === false ? $s : $a);
}
