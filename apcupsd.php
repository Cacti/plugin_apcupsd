<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The APC UPS top tab: the Fleet Dashboard and the per-UPS Dashboard. UPSes
 * are managed from Console > Management > UPSes (upses.php).
 */

require('../../include/auth.php');

/** @var array<string,mixed> $config */
require_once($config['base_path'] . '/lib/rrd.php');
require_once(__DIR__ . '/includes/functions.php');
require_once(__DIR__ . '/includes/dashboard.php');

$apcupsd_json_actions = [
	'dashboard_card'    => 'apcupsd_dashboard_card_ajax',
	'dashboard_layout'  => 'apcupsd_dashboard_layout_save',
	'dashboard_refresh' => 'apcupsd_dashboard_refresh_save',
	'summary_card'      => 'apcupsd_fleet_card_ajax',
	'summary_layout'    => 'apcupsd_fleet_layout_save',
	'summary_refresh'   => 'apcupsd_fleet_refresh_save',
];

set_default_action('dashboard');

$action = (string) get_request_var('action');

if (isset($apcupsd_json_actions[$action])) {
	header('Content-Type: application/json; charset=UTF-8');
	print $apcupsd_json_actions[$action]();

	exit;
}

general_header();

if ($action === 'view') {
	apcupsd_dashboard();
} else {
	apcupsd_fleet_dashboard();
}

bottom_footer();
