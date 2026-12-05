<?php
// Pure logic of Registrations/core.php (no IANSEO, no database): php tests/core.test.php
require_once(__DIR__ . '/../Registrations/core.php');
require_once(__DIR__ . '/../Registrations/file.php');   // its pure helpers (the rest needs IANSEO)

$failed = 0;
$count = 0;
function check($name, $got, $want) {
	global $failed, $count;
	$count++;
	if ($got !== $want) {
		$failed++;
		echo "FAIL $name\n  got:  " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n  want: " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
	}
}

// ---------- licenses ----------
check('license normalised', rg_norm_license(' 012 345-6.a '), '0123456A');
check('license valid 7 digits', rg_valid_license('0123456A'), true);
check('license valid 6 digits', rg_valid_license('123456A'), true);
check('license invalid', rg_valid_license('12345A'), false);
check('variants of a 6-digit license', rg_license_variants('123456a'), array('0123456A', '123456A'));
check('variants of a 7-digit license with 0', rg_license_variants('0123456A'), array('0123456A', '123456A'));
check('variants of another license', rg_license_variants('1234567A'), array('1234567A'));
check('same key for both forms', rg_license_key('123456A'), rg_license_key('0123456A'));
check('email without +', rg_valid_email('a.b@club.fr'), true);
check('email with + refused (ListLoad)', rg_valid_email('a+b@club.fr'), false);
check('line value', rg_line_value("a\tb;c\n"), 'a b c');

// ---------- categories ----------
check('like %', rg_like('CLS1H', 'CL%'), true);
check('like _', rg_like('COU18F', 'CO___F'), true);
check('like no match', rg_like('BBS1H', 'CL%'), false);
check('like is case-insensitive', rg_like('cls1h', 'CL%'), true);
check('regexp', rg_regexp('CLU11H', '^CLU1[13]'), true);
check('regexp invalid matches nothing', rg_regexp('CL', '(('), false);
check('distance label from names', rg_distance_label(array('18m-1', '18m-2')), '18 m');
check('distance label two distances', rg_distance_label(array('50m-1', '30m-2')), '50 m / 30 m');
check('distance label from metres', rg_distance_label(array('dist-1'), array(70)), '70 m');
$groups = rg_distance_groups(array(
	array('pattern' => 'CLU11%', 'names' => array('15m-1', '15m-2')),
	array('pattern' => '%', 'names' => array('18m-1', '18m-2')),
));
check('distance: first match wins', rg_distance_for('CL', 'U11H', $groups), '15 m');
check('distance: fallback', rg_distance_for('CO', 'S1H', $groups), '18 m');

// ---------- faces ----------
check('face key: recurve and compound 40 cm are the same paper', rg_face_key(1, 40), rg_face_key(3, 40));
check('face key: triple spots', rg_face_key(2, 40), 'tri-40');
check('face key: CO triple spot', rg_face_key(4, 40), 'tri-40');
check('face key: other target', rg_face_key(27, 45), 't27-45');
$faces = array(
	array('id' => 1, 'name' => '40 cm', 'classes' => 'CL%', 'regexp' => '', 'isDefault' => true, 'key' => 'full-40'),
	array('id' => 2, 'name' => 'Trispot', 'classes' => 'CL%', 'regexp' => '', 'isDefault' => false, 'key' => 'tri-40'),
	array('id' => 3, 'name' => 'Trispot CO', 'classes' => 'CO%', 'regexp' => '', 'isDefault' => true, 'key' => 'tri-40'),
	array('id' => 4, 'name' => '60 cm', 'classes' => '', 'regexp' => '^CLU1[13]', 'isDefault' => true, 'key' => 'full-60'),
);
check('faces of a senior recurve: default first', array_column(rg_faces_for($faces, 'CL', 'S1H'), 'id'), array(1, 2));
check('faces of a young recurve: regexp default first, one default only',
	array_column(rg_faces_for($faces, 'CL', 'U11H'), 'id'), array(4, 2));
check('faces of a compound', array_column(rg_faces_for($faces, 'CO', 'S1H'), 'id'), array(3));
check('face index: matching faces ordered by TfId', rg_face_index($faces, 'CL', 'U11H', 4), 2);
check('face index of the trispot', rg_face_index($faces, 'CL', 'S1H', 2), 1);
check('face index unknown', rg_face_index($faces, 'CO', 'S1H', 2), null);
check('couple', rg_couple('18 m', 'tri-40'), '18 m|tri-40');
check('couple without distance', rg_couple(null, 'tri-40'), null);

// ---------- settings ----------
$configs = rg_clean_configs(array(
	array('id' => 'c1', 'name' => '18 m · 40 cm', 'distance' => '18 m', 'slots' => array(array('face' => 'full-40', 'archers' => 2), array('face' => 'full-40', 'archers' => 2))),
	array('id' => 'c2', 'name' => '<b>Mixte</b>', 'distance' => '18 m', 'slots' => array(array('face' => 'tri-40', 'archers' => 2), array('face' => 'full-40', 'archers' => 2))),
	array('id' => 'c1', 'name' => 'duplicate', 'distance' => '18 m', 'slots' => array(array('face' => 'full-40', 'archers' => 4))),
	array('id' => 'c3', 'name' => 'unknown distance', 'distance' => '90 m', 'slots' => array(array('face' => 'full-40', 'archers' => 4))),
	array('id' => 'c4', 'name' => 'unknown face', 'distance' => '18 m', 'slots' => array(array('face' => 'x-1', 'archers' => 4))),
	array('id' => 'c5', 'name' => '60', 'distance' => '18 m', 'slots' => array(array('face' => 'full-60', 'archers' => 2), array('face' => 'full-60', 'archers' => 0))),
), array('18 m'), array('full-40', 'tri-40', 'full-60'));
check('configs cleaned', array_column($configs, 'id'), array('c1', 'c2', 'c5'));
check('config name without tags', $configs[1]['name'], 'Mixte');
check('config slot with 0 archers dropped', count($configs[2]['slots']), 1);
check('layout cleaned', rg_clean_layout(array('1' => array('c1' => '3', 'c2' => 1, 'zz' => 4), '9' => array('c1' => 2), '2' => array('c1' => 0)), array(1, 2), array('c1', 'c2')),
	array(1 => array('c1' => 3, 'c2' => 1)));
check('quotas cleaned', rg_clean_quotas(array('1' => array('CO' => '8', 'XX' => 3, 'CL' => 0)), array(1), array('CO', 'CL')), array(1 => array('CO' => 8)));

// ---------- places ----------
$sessions = array(
	array('order' => 1, 'capacity' => 16, 'perTarget' => 4, 'targets' => 4),
	array('order' => 2, 'capacity' => 8, 'perTarget' => 4, 'targets' => 2),
);
$occ = array(
	array('session' => 1, 'division' => 'CL', 'couple' => '18 m|full-40', 'n' => 5),
	array('session' => 1, 'division' => 'CO', 'couple' => '18 m|tri-40', 'n' => 2),
	array('session' => 1, 'division' => 'CL', 'couple' => '18 m|full-60', 'n' => 1),
	array('session' => 2, 'division' => 'CO', 'couple' => '18 m|tri-40', 'n' => 8),
	array('session' => 9, 'division' => 'CO', 'couple' => null, 'n' => 3),
);
$p = rg_places($sessions, $occ, array(
	'quotas' => array(1 => array('CO' => 2)),
	'configs' => $configs,
	'layout' => array(1 => array('c1' => 2, 'c2' => 2)),
));
check('session free', $p[1]['free'], 8);
check('full session', $p[2]['free'], 0);
check('quota', $p[1]['divisions']['CO'], array('quota' => 2, 'used' => 2, 'free' => 0));
check('layout planned targets', $p[1]['targets'], 4);
check('couple 40 cm: 2 × 4 + 2 × 2 slots', $p[1]['couples']['18 m|full-40'], array('capacity' => 12, 'used' => 5, 'free' => 7));
check('couple triple spot: mixed targets', $p[1]['couples']['18 m|tri-40'], array('capacity' => 4, 'used' => 2, 'free' => 2));
check('archer outside the layout', $p[1]['outside'], array('18 m|full-60' => 1));
check('no layout in session 2', $p[2]['layout'], false);
check('no mismatch', $p[1]['mismatch'], array());
$p5 = rg_places($sessions, array(), array('configs' => $configs, 'layout' => array(1 => array('c5' => 1))));
check('mismatch: 2 archers on a target of 4', $p5[1]['mismatch'], array('c5'));

check('available', rg_unavailable($p[1], 'CL', '18 m|full-40'), '');
check('quota reached', rg_unavailable($p[1], 'CO', '18 m|tri-40'), 'quota');
check('session full', rg_unavailable($p[2], 'CL', null), 'full');
check('no slot for that couple', rg_unavailable($p[1], 'CL', '18 m|full-60'), 'noCouple');
check('unknown session', rg_unavailable(null, 'CL', null), 'full');
check('couple full with planned extra', rg_unavailable($p[1], 'BB', '18 m|tri-40', array('couple' => array('18 m|tri-40' => 2))), 'couple');
check('session full with planned extra', rg_unavailable($p[1], 'BB', '18 m|full-40', array('total' => 8)), 'full');

// target layout deduced from IANSEO's target plan
$plan = array(
	array('session' => 1, 'division' => 'CL', 'couple' => '18 m|full-60', 'n' => 1, 'target' => 1),
	array('session' => 1, 'division' => 'CO', 'couple' => '18 m|tri-40', 'n' => 3, 'target' => 2),
	array('session' => 1, 'division' => 'CO', 'couple' => '18 m|tri-40', 'n' => 2, 'target' => 3),
	array('session' => 1, 'division' => 'CL', 'couple' => '18 m|full-40', 'n' => 1, 'target' => 3),
	array('session' => 1, 'division' => 'CL', 'couple' => '18 m|full-60', 'n' => 2),   // requests: not placed yet
	array('session' => 1, 'division' => 'CL', 'couple' => '18 m|full-80', 'n' => 1, 'target' => 0),
	array('session' => 1, 'division' => 'CL', 'couple' => null, 'n' => 1),
);
$d = rg_places($sessions, $plan, array('deduced' => true, 'configs' => $configs, 'layout' => array(1 => array('c1' => 4))));
check('deduced: session places', array($d[1]['used'], $d[1]['free'], $d[1]['layout'], $d[1]['deduced']), array(11, 5, true, true));
check('deduced: occupied targets', $d[1]['targets'], 3);
check('deduced: 60 cm target filled by the requests', $d[1]['couples']['18 m|full-60'], array('capacity' => 6, 'used' => 3, 'free' => 3));
check('deduced: triple spot on its target, the mixed one and the empty one', $d[1]['couples']['18 m|tri-40'], array('capacity' => 9, 'used' => 5, 'free' => 4));
check('deduced: single 40 cm shares the triple spot targets', $d[1]['couples']['18 m|full-40'], array('capacity' => 5, 'used' => 1, 'free' => 4));
check('deduced: face on no target uses the empty one', $d[1]['couples']['18 m|full-80'], array('capacity' => 3, 'used' => 1, 'free' => 2));
check('deduced: places left on the empty target', $d[1]['open'], 2);
check('deduced: unknown distance reported', $d[1]['outside'], array('' => 1));
check('deduced: configurations ignored', $d[1]['mismatch'], array());
check('deduced: new face on an empty target', rg_unavailable($d[1], 'CL', '18 m|full-70'), '');
check('deduced: empty targets taken', rg_unavailable($d[1], 'CL', '18 m|full-70', array('couple' => array('18 m|full-70' => 2))), 'couple');
check('deduced: session with no archer placed, any face', array($d[2]['targets'], $d[2]['open'], $d[2]['couples'], rg_unavailable($d[2], 'CL', '18 m|full-60')), array(0, 8, array(), ''));
check('couple free without layout', rg_couple_free($p[2], '18 m|tri-40'), null);
$full = rg_places(array(array('order' => 1, 'capacity' => 8, 'perTarget' => 4, 'targets' => 2)), array(
	array('session' => 1, 'division' => 'CL', 'couple' => '18 m|full-60', 'n' => 1, 'target' => 1),
	array('session' => 1, 'division' => 'CO', 'couple' => '18 m|tri-40', 'n' => 2, 'target' => 2),
), array('deduced' => true));
check('deduced: every target taken, other face refused', rg_unavailable($full[1], 'CL', '18 m|full-80'), 'couple');
check('deduced: room on its own target', rg_unavailable($full[1], 'CO', '18 m|tri-40'), '');
check('deduced: single 40 cm on a triple spot target', rg_unavailable($full[1], 'CL', '18 m|full-40'), '');
check('couple size', array(rg_couple_size('18 m|tri-40'), rg_couple_size('18 m|full-40'), rg_couple_size(null), rg_couple_size('x')), array('18 m|40', '18 m|40', null, null));
$imgDeduced = rg_img_sessions(array(array('order' => 1, 'name' => '', 'start' => '')), array(1 => $full[1]),
	array('hidden' => array(), 'divisions' => false, 'couples' => true), array(), 'fr');
check('image: deduced plan, one chip per size, full ones left out', $imgDeduced[0]['couples'], array(array('label' => '18 m · 40 cm', 'free' => 2), array('label' => '18 m · 60 cm', 'free' => 3)));

// ---------- waiting list ----------
check('waiting list order', array_column(rg_waitlist_sort(array(
	array('id' => 1, 'priority' => 0, 'registered' => '2026-01-02'),
	array('id' => 2, 'priority' => 1, 'registered' => '2026-01-05'),
	array('id' => 3, 'priority' => 0, 'registered' => '2026-01-01'),
	array('id' => 4, 'priority' => -1, 'registered' => '2025-12-01'),
)), 'id'), array(2, 3, 1, 4));

// ---------- proposals ----------
$prop = array('state' => RG_PROPOSED, 'session' => 1, 'offered' => 2, 'until' => '2027-01-10', 'waited' => true);
check('proposal held until its date', rg_held_session($prop, '2027-01-10'), 2);
check('proposal expired the day after', rg_held_session($prop, '2027-01-11'), 0);
check('expired flag', rg_proposal_expired($prop, '2027-01-11'), true);
check('pending holds its session', rg_held_session(array('state' => RG_PENDING, 'session' => 3, 'offered' => 0, 'until' => ''), '2027-01-01'), 3);
check('waiting holds nothing', rg_held_session(array('state' => RG_WAITING, 'session' => 3, 'offered' => 0, 'until' => ''), '2027-01-01'), 0);
$clear = array('offered' => 0, 'until' => null, 'sentAt' => null);
check('accept another session: moved', rg_answer_changes($prop, 'accept'),
	array('unit' => array('state' => RG_PENDING) + $clear + array('session' => 2, 'from' => 1), 'add' => null));
check('accept and stay waiting: a new pending unit', rg_answer_changes($prop, 'acceptWait'),
	array('unit' => array('state' => RG_WAITING) + $clear, 'add' => array('session' => 2, 'state' => RG_PENDING, 'from' => 1)));
$offer = array('state' => RG_PROPOSED, 'session' => 2, 'offered' => 2, 'until' => '2027-01-10', 'waited' => true);
check('accept a freed place: pending in its session', rg_answer_changes($offer, 'accept'),
	array('unit' => array('state' => RG_PENDING) + $clear, 'add' => null));
check('no "stay waiting" for a freed place', rg_answer_changes($offer, 'acceptWait'), null);
check('refuse and stay waiting', rg_answer_changes($prop, 'refuseWait')['unit']['state'], RG_WAITING);
check('refuse and leave', rg_answer_changes($prop, 'refuse')['unit']['state'], RG_WITHDRAWN);
check('cancel: back to the waiting list', rg_answer_changes($prop, 'cancel')['unit']['state'], RG_WAITING);
check('cancel: back to pending when it was not waiting', rg_answer_changes(array('waited' => false) + $prop, 'cancel')['unit']['state'], RG_PENDING);
check('no answer without a proposal', rg_answer_changes(array('state' => RG_WAITING) + $prop, 'accept'), null);
check('unknown answer', rg_answer_changes($prop, 'maybe'), null);

// ---------- comparison with IANSEO ----------
$cmp = rg_compare(array(
	array('id' => 1, 'code' => '123456A', 'excluded' => false, 'units' => array(
		array('id' => 11, 'session' => 1, 'state' => RG_VALIDATED),
		array('id' => 12, 'session' => 2, 'state' => RG_VALIDATED),
		array('id' => 13, 'session' => 3, 'state' => RG_PENDING),
		array('id' => 14, 'session' => 4, 'state' => RG_REFUSED),
	)),
	array('id' => 2, 'code' => '0999999B', 'excluded' => true, 'units' => array(array('id' => 21, 'session' => 1, 'state' => RG_PENDING))),
	array('id' => 3, 'code' => '7777777C', 'excluded' => false, 'units' => array(array('id' => 31, 'session' => 1, 'state' => RG_WITHDRAWN))),
), array(
	array('code' => '0123456A', 'session' => 1),
	array('code' => '0123456A', 'session' => 4),
	array('code' => '0123456A', 'session' => 5),
	array('code' => '0999999B', 'session' => 1),
	array('code' => '7777777C', 'session' => 1),
));
check('entered (other form of the license)', $cmp[1]['units'][11], 'entered');
check('validated but missing', $cmp[1]['units'][12], 'missing');
check('pending, not entered', $cmp[1]['units'][13], '');
check('refused but still in IANSEO', $cmp[1]['units'][14], 'toDelete');
check('entry in a session not asked for', $cmp[1]['elsewhere'], array(5));
check('excluded request still in IANSEO', $cmp[2]['toDelete'], array(1));
check('excluded request: nothing elsewhere', $cmp[2]['elsewhere'], array());
check('withdrawn unit still in IANSEO', $cmp[3]['units'][31], 'toDelete');
check('withdrawn unit: not elsewhere', $cmp[3]['elsewhere'], array());

// ---------- List load ----------
check('lines: entries, then targets, then emails', rg_build_lines(array(
	array('code' => '0123456A', 'session' => 1, 'division' => 'CL', 'class' => 'S1H', 'faceIndex' => 1, 'email' => 'a@b.fr'),
	array('code' => '0123456A', 'session' => 3, 'division' => 'CL', 'class' => 'S1H', 'faceIndex' => 1, 'email' => 'a@b.fr'),
	array('code' => '0222222B', 'session' => 2, 'division' => 'CO', 'class' => 'S2F', 'faceIndex' => null, 'email' => 'bad+x@b.fr'),
), array('0123456A|CL|S1H' => 1)), array(
	"0123456A\t1\tCL\tS1H",
	"0123456A\t3\tCL\tS1H",
	"0222222B\t2\tCO\tS2F",
	"##TARGET##\t0123456A\tCL\tS1H\t3",
	"##TARGET##\t0123456A\tCL\tS1H\t4",
	"##TARGET##\t0123456A\tCL\tS1H\t5",
	"##EMAIL##\t0123456A\ta@b.fr",
));

// ---------- file source ----------
check('norm: accents, case, spaces, apostrophes', rg_norm("  Catégorie  d’âge "), "categorie d'age");
check('norm: Windows-1252 text', rg_norm("D\xE9part"), 'depart');
check('sex', array(rg_sex_code('Homme'), rg_sex_code('femme'), rg_sex_code('M'), rg_sex_code('?')), array('H', 'F', 'H', ''));
check('class from category and sex', rg_build_class('S1', 'H', array('S1H', 'S1F')), 'S1H');
check('class "S1 Homme"', rg_build_class('S1 Homme', '', array('S1H')), 'S1H');
check('class unknown', rg_build_class('X9', 'H', array('S1H')), '');
check('tokens', rg_split_tokens('1, 3 et 4'), array('1', '3', '4'));
check('date dd/mm/yyyy', rg_iso_date('01/09/2026 10:05'), '2026-09-01');
check('date with time', rg_iso_date('01/09/2026 10:05', true), '2026-09-01 10:05');
check('date iso', rg_iso_date('2026-09-01'), '2026-09-01');
check('date invalid', rg_iso_date('31/02/2026'), '');
check('csv: ; quoted fields, doubled quotes, CRLF, empty lines dropped',
	rg_parse_csv("\"a\";\"b c\"\r\n\"1\";\"x \"\"y\"\"\"\r\n\r\n;\r\n"), array(array('a', 'b c'), array('1', 'x "y"')));
check('csv: comma delimiter detected', rg_parse_csv("a,b\n1,2\n"), array(array('a', 'b'), array('1', '2')));
$headers = array('Numéro de licence', 'Nom', 'Prénom', 'Départ 1', 'Départ 2', 'Arme');
$map = rg_file_resolve_columns($headers, array('license' => array('numero de licence'), 'lastName' => array('nom'),
	'firstName' => array('prenom'), 'session' => array('Départ 1', 'Départ 2'), 'division' => array('arme')));
check('columns resolved', array($map['license'], $map['session'], $map['division'], $map['club']), array(array(0), array(3, 4), array(5), array()));
check('profile detected', rg_file_detect_profile(array('Numéro de licence', 'Arme', "Catégorie d'age", 'Départ', 'Numéro commande'), rg_file_builtin_profiles())['id'], 'sportregions');
$recs = rg_file_records($headers, array(
	array('123 456-a', 'Dupont', 'Jean', 'X', '', 'Classique'),
	array('123456A', 'DUPONT', 'Jéan', 'oui', 'oui', 'Classique'),
	array('', '', '', '1', '', 'Classique'),
), $map);
check('record key: license and names, normalised; duplicates numbered', array($recs[0]['key'], $recs[1]['key']), array('123456A|dupont|jean', '123456A|dupont|jean#2'));
check('sessions as ticked columns', $recs[1]['src']['session'], array('Départ 1', 'Départ 2'));
check('no status column: state null', $recs[0]['src']['state'], null);
check('row without identity: content key', substr($recs[2]['key'], 0, 4), 'row:');
check('face values', array(rg_file_auto_face('Standard', array()), rg_file_auto_face('Trispot', array()), rg_file_auto_face('', array()), rg_file_auto_face('Vegas', array())), array('*', 'tri', '', '?'));
check('state values', array(rg_file_auto_state('Non'), rg_file_auto_state('Oui'), rg_file_auto_state('Refus'), rg_file_auto_state('peut-être')), array('pending', 'accepted', 'refused', ''));
check('default session by name or number', array(rg_file_default_session('Samedi matin', array(array('order' => 1, 'name' => 'Samedi matin'))),
	rg_file_default_session('Départ 2', array(array('order' => 2, 'name' => ''))), rg_file_default_session('9', array(array('order' => 1, 'name' => '')))), array(1, 2, 0));
check('default division', array(rg_file_default_division('Arc à poulies', array(array('id' => 'CO'))), rg_file_default_division('cl', array(array('id' => 'CL')))), array('CO', 'CL'));
check('same name', array(rg_same_name('DUPONT', 'Dupont'), rg_same_name('Le Gall', 'LEGALL'), rg_same_name('Martin', 'Durand')), array(true, true, false));

// ---------- image of the places left ----------
require_once(__DIR__ . '/../Registrations/image-core.php');
check('public query: code only', rg_img_valid_query('c=TEST26', array('c' => 'TEST26')), true);
check('public query: compact', rg_img_valid_query('c=TEST26&f=compact', array('c' => 'TEST26', 'f' => 'compact')), true);
check('public query: other parameter refused', rg_img_valid_query('c=TEST26&Lang=fr', array('c' => 'TEST26', 'Lang' => 'fr')), false);
check('public query: order matters', rg_img_valid_query('f=compact&c=TEST26', array('f' => 'compact', 'c' => 'TEST26')), false);
check('public query: encoded character refused', rg_img_valid_query('c=TEST%26', array('c' => 'TEST&')), false);
check('public query: array refused', rg_img_valid_query('c[]=1', array('c' => array('1'))), false);
check('code', array(rg_img_valid_code('SP26'), rg_img_valid_code('.x'), rg_img_valid_code('TOOLONGCODE')), array('SP26', '', ''));
check('image settings', rg_clean_image(array('public' => 1, 'lang' => 'de', 'hidden' => array('2', 9)), array(1, 2), 'fr'),
	array('public' => true, 'lang' => 'fr', 'hidden' => array(2), 'divisions' => true, 'couples' => true));
check('face labels', array(rg_img_face_label('full-40', 'fr'), rg_img_face_label('tri-40', 'fr'), rg_img_face_label('tri-40', 'en'), rg_img_face_label('outsmall-80', 'fr')),
	array('40 cm', 'trispot 40 cm', 'triple spot 40 cm', '80 cm réduit'));
check('couple label', rg_img_couple_label('18 m|tri-40', 'fr'), '18 m · trispot 40 cm');
$imgSessions = rg_img_sessions(
	array(array('order' => 1, 'name' => 'Samedi', 'start' => ''), array('order' => 2, 'name' => '', 'start' => ''), array('order' => 3, 'name' => '', 'start' => '')),
	array(1 => $p[1], 2 => $p[2], 3 => array('capacity' => 0) + $p[2]),
	array('hidden' => array(2), 'divisions' => true, 'couples' => true), array('CO' => 'Arc à poulies'), 'fr');
check('image: hidden session and session without targets left out', array_column($imgSessions, 'order'), array(1));
check('image: quota chips', $imgSessions[0]['divisions'], array(array('name' => 'Arc à poulies', 'free' => 0)));
check('image: one chip per size (single face and triple spot)', $imgSessions[0]['couples'], array(array('label' => '18 m · 40 cm', 'free' => 8)));
$fullSession = rg_img_sessions(array(array('order' => 2, 'name' => '', 'start' => '')),
	array(2 => array('free' => 0, 'divisions' => array(), 'couples' => array('18 m|full-40' => array('free' => 3)), 'layout' => true) + $p[2]),
	array('hidden' => array(), 'divisions' => true, 'couples' => true), array(), 'fr');
check('image: no chip in a full session', $fullSession[0]['couples'], array());
check('etag', rg_img_etag_matches('W/"rg-abc", "x"', rg_img_etag('abc')), true);
check('etag *', rg_img_etag_matches('*', rg_img_etag('abc')), true);
check('etag other', rg_img_etag_matches('"rg-abd"', rg_img_etag('abc')), false);
check('date range, same month', rg_img_range('2027-01-16', '2027-01-17', 'fr'), '16–17 janvier 2027');
check('date range, months', rg_img_range('2026-11-30', '2026-12-01', 'fr'), 'du 30 novembre au 1er décembre 2026');
check('session start', rg_img_start('2027-01-16 10:00:00', 'fr'), 'Samedi 16 janvier · 10:00');
check('wrap', rg_img_wrap('un deux trois quatre', 9, 'mb_strlen', 2), array('un deux', 'trois…'));

// ---------- versions ----------
require_once(__DIR__ . '/../Registrations/update.php');
check('test builds', array(rg_is_test_version('1.2.4-latest.202611301200.abc1234'), rg_is_test_version('0.0.0-dev'),
	rg_is_test_version('1.2.3'), rg_is_test_version('')), array(true, true, false, false));

echo $failed ? "\n$failed of $count checks failed\n" : "$count checks passed\n";
exit($failed ? 1 : 0);
