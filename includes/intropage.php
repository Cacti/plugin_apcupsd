<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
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
 * Intropage integration: publishes each Fleet Dashboard card as an Intropage
 * panel through Intropage's panel registration API. Every call into Intropage
 * is guarded with function_exists(), so the plugin keeps working when
 * Intropage is absent or disabled.
 */

if (!function_exists('apcupsd_intropage_cards')) {
	/**
	 * The Fleet Dashboard cards published as Intropage panels, keyed by panel id.
	 *
	 * @return array<string, string> Map of panel id => fleet card key.
	 */
	function apcupsd_intropage_cards(): array {
		return [
			'apcupsd_fleet_overview' => 'overview',
			'apcupsd_fleet_status'   => 'status',
			'apcupsd_fleet_readings' => 'readings',
			'apcupsd_fleet_power'    => 'power',
			'apcupsd_fleet_gauges'   => 'gauges',
			'apcupsd_fleet_upses'    => 'upses',
		];
	}
}

if (!function_exists('apcupsd_intropage_site_var_type')) {
	/**
	 * The type of the panels' `site` request variable: `numeric_list` when the
	 * installed Intropage supports it, otherwise `string`, since older Intropage
	 * releases reject the whole registration for an unknown type. The type is
	 * part of the definitions, so upgrading Intropage changes the sync hash and
	 * re-registers the panels.
	 *
	 * @return string
	 */
	function apcupsd_intropage_site_var_type(): string {
		return (function_exists('intropage_registration_request_var_types') && isset(intropage_registration_request_var_types()['numeric_list'])) ? 'numeric_list' : 'string';
	}
}

if (!function_exists('apcupsd_intropage_panels')) {
	/**
	 * The Intropage panel definitions, one per Fleet Dashboard card. Intropage's
	 * grid has three columns: quarter-panel takes one and any other width two,
	 * so only the wide UPSes table is a half-panel. Every panel is per user,
	 * since the fleet is limited to the UPSes each user's device permissions
	 * allow.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	function apcupsd_intropage_panels(): array {
		$cards = [
			'overview' => [
				'name'        => __('Fleet Overview', 'apcupsd'),
				'description' => __('UPS counts by status across the fleet, with the estimated total power draw.', 'apcupsd'),
			],
			'status' => [
				'name'        => __('Status Distribution', 'apcupsd'),
				'description' => __('How the fleet\'s UPSes divide between online, on battery, other and disabled.', 'apcupsd'),
			],
			'readings' => [
				'name'        => __('Fleet Readings', 'apcupsd'),
				'description' => __('Fleet minimum, average and maximum load, battery charge and time left.', 'apcupsd'),
			],
			'power' => [
				'name'        => __('Fleet Power', 'apcupsd'),
				'description' => __('Estimated fleet power draw against the rated capacity of the counted UPSes.', 'apcupsd'),
			],
			'gauges' => [
				'name'        => __('Fleet Gauges', 'apcupsd'),
				'description' => __('Gauges of the fleet\'s average load, battery charge and time left.', 'apcupsd'),
			],
			'upses' => [
				'name'        => __('UPSes', 'apcupsd'),
				'description' => __('Every UPS with its status, load, charge, time left and estimated power.', 'apcupsd'),
			],
		];

		$panels = [];

		foreach (apcupsd_intropage_cards() as $panel_id => $key) {
			$card = $cards[$key];

			$panels[] = [
				'panel_id'     => $panel_id,
				'plugin'       => 'apcupsd',
				'name'         => $card['name'],
				'description'  => $card['description'],
				'class'        => 'apcupsd',
				'level'        => defined('PANEL_USER') ? PANEL_USER : 1,
				'width'        => $key === 'upses' ? 'half-panel' : 'quarter-panel',
				'height'       => 'normal',
				'refresh'      => 300,
				'trefresh'     => 0,
				'update_func'  => 'apcupsd_intropage_update',
				'include_file' => 'plugins/apcupsd/includes/intropage.php',
				'enabled'      => true,
				'request_vars' => [
					['name' => 'site', 'type' => apcupsd_intropage_site_var_type(), 'required' => false, 'default' => '-1'],
				],
			];
		}

		return $panels;
	}
}

if (!function_exists('apcupsd_intropage_sync')) {
	/**
	 * Register this plugin's panels with Intropage. Cheap when nothing changed:
	 * the definitions and plugin version are hashed (SHA-256), and the registration is
	 * skipped while the stored hash matches and Intropage holds one registration
	 * per definition. Panels this plugin registered earlier but no longer
	 * defines are withdrawn.
	 *
	 * @param bool $force Register even when the stored hash matches.
	 *
	 * @return void
	 */
	function apcupsd_intropage_sync(bool $force = false): void {
		$panels  = apcupsd_intropage_panels();
		$info    = function_exists('plugin_apcupsd_version') ? plugin_apcupsd_version() : [];
		$hash    = hash('sha256', (string) json_encode($panels) . ($info['version'] ?? ''));
		$current = function_exists('intropage_get_panel_registrations') ? intropage_get_panel_registrations('apcupsd') : [];

		$unchanged = !$force && read_config_option('apcupsd_intropage_sync', true) === $hash && cacti_sizeof($current) === cacti_sizeof($panels);

		if ($unchanged || !function_exists('intropage_register_panel')) {
			return;
		}

		$ok  = true;
		$ids = [];

		foreach ($panels as $panel) {
			$ids[]  = $panel['panel_id'];
			$result = intropage_register_panel($panel);

			if ($result !== true) {
				$ok = false;

				cacti_log('WARNING: Unable to register the Intropage panel ' . $panel['panel_id'] . ': ' . (is_array($result) ? implode(' ', $result) : 'unknown error'), false, 'APCUPSD');
			}
		}

		if (function_exists('intropage_unregister_panel')) {
			foreach ($current as $row) {
				if (isset($row['panel_id']) && !in_array($row['panel_id'], $ids, true)) {
					intropage_unregister_panel((string) $row['panel_id']);
				}
			}
		}

		if ($ok) {
			set_config_option('apcupsd_intropage_sync', $hash);
		}
	}
}

if (!function_exists('apcupsd_intropage_unregister')) {
	/**
	 * Withdraw every panel this plugin registered with Intropage and forget the
	 * registration hash.
	 *
	 * @return void
	 */
	function apcupsd_intropage_unregister(): void {
		if (function_exists('intropage_unregister_plugin_panels')) {
			intropage_unregister_plugin_panels('apcupsd');
		}

		db_execute_prepared('DELETE FROM settings
			WHERE name = ?',
			['apcupsd_intropage_sync']);
	}
}

if (!function_exists('apcupsd_intropage_realm_allowed')) {
	/**
	 * Whether a user holds one of this plugin's realms, directly or through a
	 * user group. Works without a session, so the poller can check any user.
	 *
	 * @param string $file    The realm's file (apcupsd.php or upses.php).
	 * @param int    $user_id The user to check.
	 *
	 * @return bool
	 */
	function apcupsd_intropage_realm_allowed(string $file, int $user_id): bool {
		$realm = (int) db_fetch_cell_prepared('SELECT id
			FROM plugin_realms
			WHERE plugin = ?
			AND file = ?',
			['apcupsd', $file]);

		if ($realm <= 0 || $user_id <= 0) {
			return false;
		}

		// Plugin realms are stored in the auth tables offset by 100.
		return (bool) is_realm_allowed($realm + 100, $user_id);
	}
}

if (!function_exists('apcupsd_intropage_alarm')) {
	/**
	 * Map a card severity to an Intropage alarm colour.
	 *
	 * @param string $state The card severity ('down', 'recovering', 'up', ...).
	 *
	 * @return string One of red, yellow, green or grey.
	 */
	function apcupsd_intropage_alarm(string $state): string {
		switch (strtolower($state)) {
			case 'down':
			case 'crit':
			case 'critical':
			case 'error':
				return 'red';
			case 'recovering':
			case 'warn':
			case 'warning':
				return 'yellow';
			case 'up':
			case 'ok':
				return 'green';
		}

		return 'grey';
	}
}

if (!function_exists('apcupsd_intropage_card_state')) {
	/**
	 * The severity of a fleet card for its Intropage alarm. The fleet and UPSes
	 * cards follow the UPS statuses (any UPS on battery is down, any other
	 * non-online status is recovering), the readings and gauges cards take the
	 * worst of the average load, charge and time left, and the power card
	 * follows the estimated load on the rated capacity.
	 *
	 * @param string $key   The fleet card key.
	 * @param mixed  $sites The Site scope (see apcupsd_fleet_normalize_sites()).
	 *
	 * @return string One of 'down', 'recovering', 'up' or '' (unknown).
	 */
	function apcupsd_intropage_card_state(string $key, $sites = []): string {
		$stats   = apcupsd_fleet_stats($sites);
		$total   = (int) ($stats['total'] ?? 0);
		$enabled = (int) ($stats['enabled'] ?? 0);
		$online  = (int) ($stats['online'] ?? 0);
		$onbatt  = (int) ($stats['onbatt'] ?? 0);

		if ($key === 'readings' || $key === 'gauges') {
			if ($enabled === 0) {
				return '';
			}

			$readings = apcupsd_fleet_readings($sites);

			return apcupsd_intropage_worst_state([
				apcupsd_dashboard_metric_severity('load_percent', $readings['load']['avg']),
				apcupsd_dashboard_metric_severity('battery_charge', $readings['charge']['avg']),
				apcupsd_dashboard_metric_severity('timeleft', $readings['time']['avg']),
			]);
		}

		if ($key === 'power') {
			$watts    = isset($stats['estWatts']) && is_numeric($stats['estWatts']) ? (float) $stats['estWatts'] : null;
			$capacity = isset($stats['estCapacity']) && is_numeric($stats['estCapacity']) ? (float) $stats['estCapacity'] : null;

			if ((int) ($stats['estCount'] ?? 0) === 0 || $watts === null || $capacity === null || $capacity <= 0) {
				return '';
			}

			return apcupsd_dashboard_metric_severity('load_percent', $watts / $capacity * 100);
		}

		if ($total === 0) {
			return '';
		}

		if ($onbatt > 0) {
			return 'down';
		}

		if ($enabled - $online > 0) {
			return 'recovering';
		}

		return $online > 0 ? 'up' : '';
	}
}

if (!function_exists('apcupsd_intropage_worst_state')) {
	/**
	 * The most severe of several card severities.
	 *
	 * @param string[] $states Severities ('down', 'recovering', 'up' or '').
	 *
	 * @return string The worst severity, '' when none is known.
	 */
	function apcupsd_intropage_worst_state(array $states): string {
		$rank  = ['' => 0, 'up' => 1, 'recovering' => 2, 'down' => 3];
		$worst = '';

		foreach ($states as $state) {
			if (isset($rank[$state]) && $rank[$state] > $rank[$worst]) {
				$worst = $state;
			}
		}

		return $worst;
	}
}

if (!function_exists('apcupsd_intropage_fit')) {
	/**
	 * Keep panel HTML within Intropage's panel data column: HTML over the limit
	 * is replaced with a short notice pointing at the Fleet Dashboard.
	 *
	 * @param string $html  The panel HTML.
	 * @param int    $total The number of UPSes in the panel's scope.
	 * @param int    $limit The largest HTML size kept, in bytes.
	 *
	 * @return string The HTML, or the notice when it is too large.
	 */
	function apcupsd_intropage_fit(string $html, int $total, int $limit = 60000): string {
		global $config;

		if (strlen($html) <= $limit) {
			return $html;
		}

		return '<p class="ccEmpty">'
			. __esc('There are too many UPSes (%s) to list here.', number_format_i18n($total, 0), 'apcupsd') . ' '
			. '<a href="' . html_escape($config['url_path'] . 'plugins/apcupsd/apcupsd.php?action=dashboard') . '">' . __esc('Open the Fleet Dashboard', 'apcupsd') . '</a>'
			. '</p>';
	}
}

if (!function_exists('apcupsd_intropage_css_link')) {
	/**
	 * The stylesheet link prefixed to the panel HTML. Intropage loads only the
	 * shared Card API stylesheets, so the panels link css/intropage.css, which
	 * holds just the apcupsd-scoped rules the card bodies use.
	 *
	 * @return string The link tag, cache-busted with the plugin version.
	 *
	 * @global array $config Cacti global configuration array.
	 */
	function apcupsd_intropage_css_link(): string {
		global $config;

		$info = function_exists('plugin_apcupsd_version') ? plugin_apcupsd_version() : [];

		return "<link rel='stylesheet' href='" . html_escape($config['url_path'] . 'plugins/apcupsd/css/intropage.css?v=' . ($info['version'] ?? '')) . "'>";
	}
}

if (!function_exists('apcupsd_intropage_lines')) {
	/**
	 * The row budget of a panel, sized like Intropage's own panels: the user's
	 * "Number of lines" setting, doubled or tripled for taller panels.
	 *
	 * @param array $panel   The Intropage panel row.
	 * @param int   $user_id The user the panel renders for.
	 *
	 * @return int The number of rows the panel body may take.
	 */
	function apcupsd_intropage_lines(array $panel, int $user_id): int {
		return function_exists('get_panel_lines_count') ? (int) get_panel_lines_count((string) ($panel['height'] ?? 'normal'), (int) $user_id) : 5;
	}
}

if (!function_exists('apcupsd_intropage_load')) {
	/**
	 * Load the Fleet Dashboard renderer and what it depends on.
	 *
	 * @return void
	 */
	function apcupsd_intropage_load(): void {
		global $config;

		include_once($config['base_path'] . '/lib/rrd.php');
		require_once(__DIR__ . '/functions.php');
		require_once(__DIR__ . '/dashboard.php');
	}
}

if (!function_exists('apcupsd_intropage_update')) {
	/**
	 * Intropage update function shared by every apcupsd panel: renders the body
	 * of the panel's Fleet Dashboard card for a user, limited to the UPSes the
	 * user may see and to the Sites in $panel['vars']['site'] when Intropage
	 * passes them, with the card's alarm. A user without the "View UPS
	 * Dashboards" realm gets a short notice instead. The unfiltered result is
	 * saved as the panel's shared result; a Site-filtered render is only
	 * returned, so a filtered view never overwrites the stored result.
	 *
	 * @param array $panel   The Intropage panel row merged with its definition.
	 * @param int   $user_id The user the panel renders for, 0 for the poller's fleet-wide run.
	 *
	 * @return array The panel with its rendered 'data' and 'alarm'.
	 *
	 * @global array $config Cacti global configuration array.
	 */
	function apcupsd_intropage_update(array $panel, int $user_id): array {
		global $config;

		$cards = apcupsd_intropage_cards();
		$key   = $cards[$panel['panel_id'] ?? ''] ?? '';

		if ($key === '') {
			$panel['data']  = '<p class="ccEmpty">' . __esc('Unknown panel.', 'apcupsd') . '</p>';
			$panel['alarm'] = 'grey';
		} elseif ($user_id > 0 && !apcupsd_intropage_realm_allowed('apcupsd.php', $user_id)) {
			$panel['data']  = '<p class="ccEmpty">' . __esc('You do not have permission to view the UPS Dashboards.', 'apcupsd') . '</p>';
			$panel['alarm'] = 'grey';
		} else {
			apcupsd_intropage_load();

			$sites    = apcupsd_fleet_normalize_sites($panel['vars']['site'] ?? '-1');
			$had      = array_key_exists('apcupsd_dashboard_allowed_sql', $GLOBALS);
			$previous = $had ? $GLOBALS['apcupsd_dashboard_allowed_sql'] : null;

			// Scope the fleet to the panel's user rather than whoever runs this request.
			$GLOBALS['apcupsd_dashboard_allowed_sql'] = $user_id > 0
				? apcupsd_dashboard_allowed_sql_for(apcupsd_intropage_realm_allowed('upses.php', $user_id), $user_id)
				: '';

			try {
				$body  = apcupsd_fleet_card_body($key, $sites, apcupsd_intropage_lines($panel, $user_id));
				$state = apcupsd_intropage_card_state($key, $sites);
				$stats = apcupsd_fleet_stats($sites);
			} finally {
				if ($had) {
					$GLOBALS['apcupsd_dashboard_allowed_sql'] = $previous;
				} else {
					unset($GLOBALS['apcupsd_dashboard_allowed_sql']);
				}
			}

			// The cards link relative to apcupsd.php, while Intropage shows them elsewhere.
			$body = str_replace('href="apcupsd.php', 'href="' . html_escape($config['url_path'] . 'plugins/apcupsd/apcupsd.php'), $body);
			$html = apcupsd_intropage_css_link() . '<div class="apcupsdIntropage">' . $body . '</div>';

			$panel['data']  = apcupsd_intropage_fit($html, (int) ($stats['total'] ?? 0));
			$panel['alarm'] = apcupsd_intropage_alarm($state);
		}

		if (!cacti_sizeof(apcupsd_fleet_normalize_sites($panel['vars']['site'] ?? '-1'))) {
			save_panel_result($panel, $user_id);
		}

		return $panel;
	}
}
