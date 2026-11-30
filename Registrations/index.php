<?php
/*
 * Registrations — administration page of the open competition: requests, manual additions, places and target
 * layouts, settings.
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once(__DIR__ . '/lib.php');

CheckTourSession(true);
checkFullACL(AclParticipants, 'pAdvancedEntries', AclReadWrite);

rg_ensure_schema();
rg_purge_orphans();

$PAGE_TITLE = rg_t('menu');
$JS_SCRIPT = array(
	'<link href="./' . rg_asset('admin.css') . '" rel="stylesheet" type="text/css">',
	'<script src="./' . rg_asset('i18n.js') . '"></script>',
	'<script src="./' . rg_asset('admin.js') . '" defer></script>',
	'<script>window.RG_CONTEXT = ' . json_encode(rg_context($_SESSION['TourId']), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>',
);

include('Common/Templates/head.php');
?>
<div id="rg-admin">
	<noscript>JavaScript is required for this module.</noscript>
</div>
<?php
include('Common/Templates/tail.php');
