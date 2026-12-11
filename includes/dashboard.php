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
 * UPS Dashboard: the per-UPS drilldown. A draggable grid of panel/cards that
 * brings together a device's identity, min/avg/max bullet charts (sourced from
 * the UPS's RRD files over the selected Cacti timespan) and every Cacti graph
 * for the UPS in one place. Card order, expanded state, the selected UPS and
 * the auto-refresh interval persist per user; the graph timespan uses Cacti's
 * standard session timespan selector. Mirrors the card interaction model used
 * by the hmib, intropage, mactrack and syslog dashboards.
 */

if (!function_exists('apcupsd_dashboard_print_css')) {
	/**
	 * Emit this plugin's Dashboard stylesheet: the base rules plus the active
	 * theme's override file when one is shipped. The theme name is validated
	 * against the shipped whitelist before it reaches a path, since
	 * get_selected_theme() can return an unvalidated session value on older
	 * Cacti releases.
	 *
	 * @return void
	 *
	 * @global array $config Cacti global configuration array.
	 */
	function apcupsd_dashboard_print_css(): void {
		global $config;

		// Shared card chrome + chart-widget primitives. On Cacti 1.2.32+ these ship
		// in core and are loaded by the common page header; bundle the plugin's own
		// copy only when core does not provide them.
		// @codeCoverageIgnoreStart -- fallback runs only on cores lacking the bundle;
		// the end-to-end run installs a core that ships it, so CI cannot reach here.
		if (!file_exists($config['base_path'] . '/include/css/cards.css')) {
			print get_md5_include_css('plugins/apcupsd/css/cards.css');
		}

		if (!file_exists($config['base_path'] . '/include/css/card-widgets.css')) {
			print get_md5_include_css('plugins/apcupsd/css/card-widgets.css');
		}
		// @codeCoverageIgnoreEnd

		print get_md5_include_css('plugins/apcupsd/css/apcupsd.css');

		$theme = get_selected_theme();

		$shipped = ['classic', 'dark', 'deepness', 'emerald', 'midwinter', 'modern', 'paper-plane', 'paw', 'sunrise'];

		if (in_array($theme, $shipped, true)) {
			$theme_css = 'plugins/apcupsd/css/' . $theme . '.css';

			if (file_exists($config['base_path'] . '/' . $theme_css)) {
				print get_md5_include_css($theme_css);
			}
		}
	}
}

if (!function_exists('apcupsd_dashboard_ups_exists')) {
	/**
	 * Whether a UPS id refers to a UPS this plugin manages.
	 *
	 * @param int $ups_id The apcupsd_ups id to test.
	 *
	 * @return bool True when the UPS exists and the user may see it.
	 */
	function apcupsd_dashboard_ups_exists($ups_id): bool {
		if ((int) $ups_id <= 0) {
			return false;
		}

		$allowed = apcupsd_dashboard_allowed_sql();

		return db_fetch_cell_prepared('SELECT COUNT(*)
			FROM apcupsd_ups AS ups
			WHERE ups.id = ?' . ($allowed !== '' ? ' AND ' . $allowed : ''),
			[(int) $ups_id]) > 0;
	}
}

if (!function_exists('apcupsd_dashboard_allowed_sql')) {
	/**
	 * The condition (over the `ups` alias) limiting the dashboards to the UPSes
	 * the current user may see, or '' when the user sees every UPS. A user who
	 * may manage UPSes already sees all of them on the UPSes page, so the
	 * dashboards are not narrowed for them. Anyone else sees only the UPSes whose
	 * Cacti Device Cacti's device permissions allow; a UPS without a Device yet
	 * is left out. The UPS devices are checked in one get_allowed_devices()
	 * call rather than one permission lookup per UPS. The answer is kept for
	 * the request in
	 * $GLOBALS['apcupsd_dashboard_allowed_sql'], which unit tests unset and the
	 * Intropage panels set to the scope of the user they render for.
	 *
	 * @return string The condition; built from integers only, safe to embed.
	 */
	function apcupsd_dashboard_allowed_sql(): string {
		if (!isset($GLOBALS['apcupsd_dashboard_allowed_sql'])) {
			$GLOBALS['apcupsd_dashboard_allowed_sql'] = apcupsd_dashboard_allowed_sql_for((bool) api_user_realm_auth('upses.php'));
		}

		return $GLOBALS['apcupsd_dashboard_allowed_sql'];
	}
}

if (!function_exists('apcupsd_dashboard_allowed_sql_for')) {
	/**
	 * Build the condition (over the `ups` alias) limiting the dashboards to the
	 * UPSes a user may see: '' when the user sees every UPS, otherwise the UPSes
	 * whose Cacti Device the user's device permissions allow.
	 *
	 * @param bool $sees_all Whether the user may manage UPSes and so sees them all.
	 * @param int  $user_id  The user to check the devices for; 0 for the session user.
	 *
	 * @return string The condition; built from integers only, safe to embed.
	 */
	function apcupsd_dashboard_allowed_sql_for(bool $sees_all, int $user_id = 0): string {
		if ($sees_all) {
			return '';
		}

		$allowed = [];
		$hosts   = db_fetch_assoc('SELECT DISTINCT host_id
			FROM apcupsd_ups
			WHERE host_id > 0');
		$ids     = array_map('intval', array_column(is_array($hosts) ? $hosts : [], 'host_id'));

		if (cacti_sizeof($ids)) {
			$total = 0;

			foreach (get_allowed_devices('h.id IN (' . implode(', ', $ids) . ')', 'description', '', $total, $user_id) as $device) {
				$allowed[] = (int) $device['id'];
			}

			sort($allowed);
		}

		return cacti_sizeof($allowed) ? 'ups.host_id IN (' . implode(', ', $allowed) . ')' : '1=0';
	}
}

if (!function_exists('apcupsd_dashboard_resolve_ups')) {
	/**
	 * Resolve the UPS the Dashboard should display. A validated 'id' request
	 * variable wins and is remembered as the user's last-viewed UPS; otherwise
	 * the previously remembered UPS is used. Returns 0 when neither yields a
	 * known UPS.
	 *
	 * @return int The resolved apcupsd_ups id, or 0 when none is available.
	 */
	function apcupsd_dashboard_resolve_ups(): int {
		$ups_id = 0;

		if (isset_request_var('id')) {
			$candidate = get_nfilter_request_var('id');

			if (preg_match('/^[0-9]+$/', (string) $candidate)) {
				$candidate = (int) $candidate;

				if (apcupsd_dashboard_ups_exists($candidate)) {
					$ups_id = $candidate;

					if ((int) read_user_setting('apcupsd_dashboard_ups', 0) !== $ups_id) {
						set_user_setting('apcupsd_dashboard_ups', $ups_id);
					}
				}
			}
		}

		if ($ups_id === 0) {
			$stored = (int) read_user_setting('apcupsd_dashboard_ups', 0);

			if (apcupsd_dashboard_ups_exists($stored)) {
				$ups_id = $stored;
			}
		}

		return $ups_id;
	}
}

if (!function_exists('apcupsd_dashboard_ups')) {
	/**
	 * Memoized UPS row joined to its latest polled readings and linked Cacti
	 * device, used by every Dashboard card.
	 *
	 * @param int $ups_id The UPS to load.
	 *
	 * @return array The joined apcupsd_ups/apcupsd_ups_stats/host row, or [].
	 */
	function apcupsd_dashboard_ups($ups_id): array {
		static $cache = [];

		$ups_id = (int) $ups_id;

		if (!array_key_exists($ups_id, $cache)) {
			$allowed = apcupsd_dashboard_allowed_sql();

			$row = db_fetch_row_prepared('SELECT ups.*, stats.*, host.description AS host_description,
				host.status AS host_status, host.disabled AS host_disabled
				FROM apcupsd_ups AS ups
				LEFT JOIN apcupsd_ups_stats AS stats ON stats.ups_id = ups.id
				LEFT JOIN host ON host.id = ups.host_id
				WHERE ups.id = ?' . ($allowed !== '' ? ' AND ' . $allowed : ''),
				[$ups_id]);

			$cache[$ups_id] = is_array($row) ? $row : [];
		}

		return $cache[$ups_id];
	}
}

if (!function_exists('apcupsd_dashboard_init_timespan')) {
	/**
	 * Restore Cacti's standard graph timespan from the session/request so the
	 * graph cards and RRD bullet queries share a single selected window. Safe to
	 * call more than once per request.
	 *
	 * @return void
	 */
	function apcupsd_dashboard_init_timespan(): void {
		static $done = false;

		if ($done) {
			return;
		}

		$done = true;

		// Intropage renders panels from several plugins in one request, and
		// timespan_settings.php declares functions, so never load it twice.
		if (function_exists('initialize_timespan')) {
			return;
		}

		global $config;

		include($config['base_path'] . '/lib/timespan_settings.php');
	}
}

if (!function_exists('apcupsd_dashboard_graphs')) {
	/**
	 * The permitted Cacti graphs for a UPS's linked device, in title order.
	 *
	 * @param int $host_id The UPS's Cacti host id (0 when none is linked).
	 *
	 * @return array<int, array{local_graph_id: int, title_cache: string}>
	 */
	function apcupsd_dashboard_graphs($host_id): array {
		static $cache = [];

		$host_id = (int) $host_id;

		if ($host_id <= 0) {
			return [];
		}

		if (!array_key_exists($host_id, $cache)) {
			$total = 0;
			$graphs = get_allowed_graphs('gl.host_id=' . $host_id, 'gtg.title_cache', '', $total);
			$cache[$host_id] = is_array($graphs) ? $graphs : [];
		}

		return $cache[$host_id];
	}
}

if (!function_exists('apcupsd_dashboard_metrics')) {
	/**
	 * The catalogue of numeric UPS readings that can be shown as min/avg/max
	 * bullet charts. Each entry defines its live apcupsd_ups_stats column, unit,
	 * value grouping, the RRD data-source name aliases used to locate the
	 * matching RRD, a sensible full-scale floor and whether it is a percentage.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	function apcupsd_dashboard_metrics(): array {
		return [
			'line_voltage' => [
				'label'   => __('Line Voltage', 'apcupsd'),
				'col'     => 'ups_line_voltage',
				'unit'    => ' V',
				'group'   => 'power',
				'aliases' => ['line_volts', 'linev', 'line_voltage', 'voltage', 'inputv'],
				'scale'   => 150.0,
				'nominal' => 'ups_nominal_voltage',
				'pct'     => false,
			],
			'output_voltage' => [
				'label'   => __('Output Voltage', 'apcupsd'),
				'col'     => 'ups_output_voltage',
				'unit'    => ' V',
				'group'   => 'power',
				'aliases' => ['output_volts', 'outputv', 'output_voltage', 'outv'],
				'scale'   => 150.0,
				'nominal' => 'ups_nominal_output_voltage',
				'pct'     => false,
			],
			'line_frequency' => [
				'label'   => __('Line Frequency', 'apcupsd'),
				'col'     => 'ups_line_frequency',
				'unit'    => ' Hz',
				'group'   => 'power',
				'aliases' => ['linefreq', 'line_frequency', 'frequency', 'freq'],
				'scale'   => 70.0,
				'nominal' => '',
				'pct'     => false,
			],
			'load_percent' => [
				'label'   => __('Load', 'apcupsd'),
				'col'     => 'ups_load_percent',
				'unit'    => '%',
				'group'   => 'power',
				'aliases' => ['loadpct', 'load_percent', 'load', 'percent'],
				'scale'   => 100.0,
				'nominal' => '',
				'pct'     => true,
			],
			'battery_charge' => [
				'label'   => __('Battery Charge', 'apcupsd'),
				'col'     => 'ups_battery_charge',
				'unit'    => '%',
				'group'   => 'battery',
				'aliases' => ['batt_charge', 'bcharge', 'battery_charge', 'charge'],
				'scale'   => 100.0,
				'nominal' => '',
				'pct'     => true,
			],
			'battery_voltage' => [
				'label'   => __('Battery Voltage', 'apcupsd'),
				'col'     => 'ups_battery_voltage',
				'unit'    => ' V',
				'group'   => 'battery',
				'aliases' => ['batt_volts', 'battv', 'battery_voltage', 'batteryv'],
				'scale'   => 30.0,
				'nominal' => 'ups_nominal_batt_voltage',
				'pct'     => false,
			],
			'timeleft' => [
				'label'   => __('Time Left', 'apcupsd'),
				'col'     => 'ups_timeleft',
				'unit'    => ' min',
				'group'   => 'battery',
				'aliases' => ['timeleft', 'runtime', 'time_left'],
				'scale'   => 30.0,
				'nominal' => 'ups_maxtime',
				'pct'     => false,
			],
			'temperature' => [
				'label'   => __('Temperature', 'apcupsd'),
				'col'     => 'ups_internal_temp',
				'unit'    => '°C',
				'group'   => 'battery',
				'aliases' => ['itemp', 'internal_temp', 'temp', 'ambtemp'],
				'scale'   => 80.0,
				'nominal' => '',
				'pct'     => false,
			],
		];
	}
}

if (!function_exists('apcupsd_dashboard_metric_severity')) {
	/**
	 * Map a reading to a severity token used to tint its bullet band. Only the
	 * readings with a meaningful "good/bad" direction carry a severity; the rest
	 * render neutral.
	 *
	 * @param string     $metric The metric key.
	 * @param float|null $value  The current value, or null when unknown.
	 *
	 * @return string One of 'up', 'recovering', 'down' or '' (neutral).
	 */
	function apcupsd_dashboard_metric_severity(string $metric, ?float $value): string {
		if ($value === null) {
			return '';
		}

		switch ($metric) {
			case 'load_percent':
				return $value >= 90 ? 'down' : ($value >= 70 ? 'recovering' : 'up');
			case 'battery_charge':
				return $value < 30 ? 'down' : ($value < 60 ? 'recovering' : 'up');
			case 'timeleft':
				return $value < 5 ? 'down' : ($value < 15 ? 'recovering' : 'up');
		}

		return '';
	}
}

if (!function_exists('apcupsd_dashboard_find_data_source')) {
	/**
	 * Locate the RRD data source on a device whose name best matches a reading,
	 * so its historical min/avg/max can be fetched. Exact alias matches win over
	 * substring matches.
	 *
	 * @param int      $host_id The device to search.
	 * @param string[] $aliases Candidate data-source names for the reading.
	 *
	 * @return array{0: int, 1: string} [local_data_id, data_source_name]; [0, '']
	 *                                   when no data source matches.
	 */
	function apcupsd_dashboard_find_data_source($host_id, array $aliases): array {
		$host_id = (int) $host_id;

		if ($host_id <= 0) {
			return [0, ''];
		}

		static $cache = [];

		if (!array_key_exists($host_id, $cache)) {
			$rows = db_fetch_assoc_prepared('SELECT dl.id AS local_data_id, dtr.data_source_name
				FROM data_local AS dl
				INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id = dl.id
				WHERE dl.host_id = ?',
				[$host_id]);

			$cache[$host_id] = is_array($rows) ? $rows : [];
		}

		$rows = $cache[$host_id];

		foreach ($rows as $row) {
			$name = strtolower((string) $row['data_source_name']);

			foreach ($aliases as $alias) {
				if ($name === strtolower($alias)) {
					return [(int) $row['local_data_id'], (string) $row['data_source_name']];
				}
			}
		}

		foreach ($rows as $row) {
			$name = strtolower((string) $row['data_source_name']);

			foreach ($aliases as $alias) {
				if ($alias !== '' && strpos($name, strtolower($alias)) !== false) {
					return [(int) $row['local_data_id'], (string) $row['data_source_name']];
				}
			}
		}

		return [0, ''];
	}
}

if (!function_exists('apcupsd_dashboard_rrd_consolidations')) {
	/**
	 * The consolidation functions a data source's RRD keeps, from its data source
	 * profile. Cacti's current default profiles keep AVERAGE, MIN, MAX and LAST,
	 * but RRDs created from older or customised profiles often have no MIN
	 * archive, and fetching a consolidation the file lacks only returns an error.
	 *
	 * @param int $local_data_id The data source to look up.
	 *
	 * @return string[] Any of 'AVERAGE', 'MIN', 'MAX', 'LAST'; AVERAGE and MAX when the profile cannot be read.
	 */
	function apcupsd_dashboard_rrd_consolidations($local_data_id): array {
		static $cache = [];

		$local_data_id = (int) $local_data_id;

		if (!array_key_exists($local_data_id, $cache)) {
			$rows = db_fetch_assoc_prepared('SELECT dspc.consolidation_function_id AS cf
				FROM data_template_data AS dtd
				INNER JOIN data_source_profiles_cf AS dspc ON dspc.data_source_profile_id = dtd.data_source_profile_id
				WHERE dtd.local_data_id = ?',
				[$local_data_id]);

			$names = [1 => 'AVERAGE', 2 => 'MIN', 3 => 'MAX', 4 => 'LAST'];
			$cfs   = [];

			foreach (is_array($rows) ? $rows : [] as $row) {
				if (isset($names[(int) $row['cf']])) {
					$cfs[] = $names[(int) $row['cf']];
				}
			}

			$cache[$local_data_id] = cacti_sizeof($cfs) ? $cfs : ['AVERAGE', 'MAX'];
		}

		return $cache[$local_data_id];
	}
}

if (!function_exists('apcupsd_dashboard_rrd_series')) {
	/**
	 * Fetch the finite values of one data source over a window from its RRD file,
	 * oldest first, for one consolidation function.
	 *
	 * @param int    $local_data_id The data source to read.
	 * @param string $ds_name       The RRD data-source (column) name.
	 * @param int    $start         The window start (absolute, or relative seconds when negative).
	 * @param int    $end           The window end (absolute, or relative seconds when <= 0).
	 * @param string $cf            'AVERAGE', 'MIN', 'MAX' or 'LAST'.
	 *
	 * @return float[] The values, or [] when the RRD is missing, empty or has no such column.
	 */
	function apcupsd_dashboard_rrd_series($local_data_id, string $ds_name, $start, $end, string $cf): array {
		if ((int) $local_data_id <= 0) {
			return [];
		}

		// Resolve the RRD path explicitly: on Cacti develop the sixth parameter of
		// rrdtool_function_fetch() is a non-nullable string, so passing null raises a
		// TypeError. Passing the path is also compatible with Cacti 1.2.x.
		$rrd_path = get_data_source_path((int) $local_data_id, true);

		if (empty($rrd_path)) {
			return [];
		}

		$fetch = rrdtool_function_fetch((int) $local_data_id, $start, $end, 0, false, $rrd_path, $cf);

		if (!is_array($fetch) || empty($fetch['data_source_names']) || empty($fetch['values'])) {
			return [];
		}

		$index = array_search($ds_name, $fetch['data_source_names'], true);

		if ($index === false || !isset($fetch['values'][$index])) {
			return [];
		}

		$numbers = [];

		foreach ($fetch['values'][$index] as $value) {
			if (is_numeric($value)) {
				$number = (float) $value;

				if (is_finite($number)) {
					$numbers[] = $number;
				}
			}
		}

		return $numbers;
	}
}

if (!function_exists('apcupsd_dashboard_rrd_stats')) {
	/**
	 * The min, average, max and most recent value of a data source over a window.
	 * The averages are always read. MIN and MAX archives are used when the RRD
	 * keeps them; without one (RRDs often have no MIN archive) the window is
	 * bounded by its averages instead, so the lower and upper bounds are not lost.
	 * Memoized per request.
	 *
	 * @param int    $local_data_id The data source to read.
	 * @param string $ds_name       The RRD data-source (column) name.
	 * @param int    $start         The window start.
	 * @param int    $end           The window end.
	 *
	 * @return array{min: float|null, avg: float|null, max: float|null, last: float|null} All null when the RRD has no data in the window.
	 */
	function apcupsd_dashboard_rrd_stats($local_data_id, string $ds_name, $start, $end): array {
		static $cache = [];

		$key = (int) $local_data_id . ':' . $ds_name . ':' . $start . ':' . $end;

		if (array_key_exists($key, $cache)) {
			return $cache[$key];
		}

		$average = apcupsd_dashboard_rrd_series($local_data_id, $ds_name, $start, $end, 'AVERAGE');
		$cfs     = apcupsd_dashboard_rrd_consolidations($local_data_id);
		$mins    = in_array('MIN', $cfs, true) ? apcupsd_dashboard_rrd_series($local_data_id, $ds_name, $start, $end, 'MIN') : [];
		$maxs    = in_array('MAX', $cfs, true) ? apcupsd_dashboard_rrd_series($local_data_id, $ds_name, $start, $end, 'MAX') : [];

		if (!cacti_sizeof($average) && !cacti_sizeof($mins) && !cacti_sizeof($maxs)) {
			apcupsd_dashboard_debug(sprintf('no RRD data for data source %d (%s) between %s and %s', (int) $local_data_id, $ds_name, $start, $end));

			return $cache[$key] = ['min' => null, 'avg' => null, 'max' => null, 'last' => null];
		}

		// The average and latest value only exist when the AVERAGE archive has data;
		// the bounds fall back to the averages when a MIN or MAX archive is missing.
		$lows  = cacti_sizeof($mins) ? $mins : $average;
		$highs = cacti_sizeof($maxs) ? $maxs : $average;

		return $cache[$key] = [
			'min'  => cacti_sizeof($lows) ? min($lows) : null,
			'avg'  => cacti_sizeof($average) ? array_sum($average) / count($average) : null,
			'max'  => cacti_sizeof($highs) ? max($highs) : null,
			'last' => cacti_sizeof($average) ? (float) end($average) : null,
		];
	}
}

if (!function_exists('apcupsd_dashboard_debug')) {
	/**
	 * Write a line to the Cacti log at debug verbosity, to help work out why a
	 * dashboard reading has no RRD history (no matching data source, no data in
	 * the window, ...).
	 *
	 * @param string $message The message.
	 *
	 * @return void
	 */
	function apcupsd_dashboard_debug(string $message): void {
		cacti_log('DEBUG: ' . $message, false, 'APCUPSD', defined('POLLER_VERBOSITY_DEBUG') ? POLLER_VERBOSITY_DEBUG : 5);
	}
}

if (!function_exists('apcupsd_dashboard_bullet')) {
	/**
	 * Render a min/avg/max bullet chart: a 0..scale track, a translucent band
	 * from min to max, and a strong marker at the current value. The track ends
	 * are labelled with the axis (0 and the full-scale value); the current, min,
	 * average and max readings are written above it, leaving out any that are
	 * unknown rather than printing N/A.
	 *
	 * @param string     $label    The reading label.
	 * @param float|null $current  The current value (marker), or null.
	 * @param float|null $min      The window minimum, or null.
	 * @param float|null $avg      The window average, or null.
	 * @param float|null $max      The window maximum, or null.
	 * @param float      $scale    The axis maximum (full-width value).
	 * @param string     $unit     The value unit suffix (e.g. ' V', '%').
	 * @param string     $severity 'up'/'recovering'/'down' band tint, else ''.
	 *
	 * @return string The bullet HTML.
	 */
	function apcupsd_dashboard_bullet(string $label, ?float $current, ?float $min, ?float $avg, ?float $max, float $scale, string $unit, string $severity): string {
		$marker_value = $current !== null ? $current : $avg;

		$summary = [];

		if ($current !== null) {
			$summary[] = __('now %s', apcupsd_dashboard_format_value($current, $unit), 'apcupsd');
		}

		if ($min !== null) {
			$summary[] = __('min %s', apcupsd_dashboard_format_value($min, $unit), 'apcupsd');
		}

		if ($avg !== null) {
			$summary[] = __('avg %s', apcupsd_dashboard_format_value($avg, $unit), 'apcupsd');
		}

		if ($max !== null) {
			$summary[] = __('max %s', apcupsd_dashboard_format_value($max, $unit), 'apcupsd');
		}

		$head = '<div class="ccBulletHead">'
			. '<span class="ccBulletLabel">' . html_escape($label) . '</span>'
			. '<span class="ccBulletAvg">' . html_escape(implode(' · ', $summary)) . '</span>'
			. '</div>';

		if ($marker_value === null || $scale <= 0) {
			return '<div class="ccBullet">' . $head . '<div class="ccBulletTrack"></div></div>';
		}

		$lo = max(0.0, min($scale, (float) ($min !== null ? $min : $marker_value)));
		$hi = max(0.0, min($scale, (float) ($max !== null ? $max : $marker_value)));
		$mk = max(0.0, min($scale, (float) $marker_value));

		$left  = $lo / $scale * 100;
		$width = max(0.75, ($hi - $lo) / $scale * 100);
		$mark  = $mk / $scale * 100;

		$sev = ($severity === 'recovering') ? 'warn' : (in_array($severity, ['up', 'down'], true) ? $severity : 'none');

		// A faint tick marks the historical average, distinct from the strong marker
		// at the current reading, so both are visible when they differ.
		$avg_marker = '';

		if ($avg !== null) {
			$avg_pos = max(0.0, min($scale, (float) $avg)) / $scale * 100;
			$avg_marker = '<div class="ccBulletAvgMarker" style="left:' . number_format($avg_pos, 2, '.', '') . '%" title="' . __esc('Average', 'apcupsd') . '"></div>';
		}

		return '<div class="ccBullet">' . $head
			. '<div class="ccBulletTrack">'
			. '<div class="ccBulletRange ccBulletRange--' . $sev . '" style="left:' . number_format($left, 2, '.', '') . '%;width:' . number_format($width, 2, '.', '') . '%"></div>'
			. $avg_marker
			. '<div class="ccBulletMarker" style="left:' . number_format($mark, 2, '.', '') . '%"></div>'
			. '</div>'
			. '<div class="ccBulletScale"><span>' . html_escape(apcupsd_dashboard_format_value(0.0, $unit)) . '</span><span>' . html_escape(apcupsd_dashboard_format_value($scale, $unit)) . '</span></div>'
			. '</div>';
	}
}

if (!function_exists('apcupsd_dashboard_gauge')) {
	/**
	 * Render a half-donut gauge: a 0..scale semicircular track, a current-value
	 * sweep tinted by severity, faint ticks at the window min and max, and the
	 * value printed large in the centre. Mirrors the intropage / hmib gauge
	 * visuals that sit alongside the bullet charts.
	 *
	 * @param float|null $current      The current value (sweep + centre), or null.
	 * @param float|null $min          The window minimum (faint tick), or null.
	 * @param float|null $max          The window maximum (faint tick), or null.
	 * @param float      $scale        The axis maximum (full sweep value).
	 * @param string     $severity     'up'/'recovering'/'down' sweep tint, else ''.
	 * @param string     $center_label The large value printed inside the dial.
	 * @param string     $sub_label    An optional caption under the value.
	 *
	 * @return string The gauge HTML.
	 */
	function apcupsd_dashboard_gauge(?float $current, ?float $min, ?float $max, float $scale, string $severity, string $center_label, string $sub_label = ''): string {
		$sev = ($severity === 'recovering') ? 'warn' : (in_array($severity, ['up', 'down'], true) ? $severity : 'none');

		$frac = ($current !== null && $scale > 0) ? max(0.0, min(1.0, $current / $scale)) : 0.0;
		$dash = number_format($frac * 100, 2, '.', '');

		// Faint radial ticks mark the window min and max on the 180° arc (centre
		// (60,60), radius 50), straddling the 11px-wide value band.
		$tick = function(?float $value) use ($scale): string {
			if ($value === null || $scale <= 0) {
				return '';
			}

			$frac  = max(0.0, min(1.0, $value / $scale));
			$angle = M_PI * (1 - $frac);
			$ix = 60 + 44 * cos($angle);
			$iy = 60 - 44 * sin($angle);
			$ox = 60 + 56 * cos($angle);
			$oy = 60 - 56 * sin($angle);

			return '<line class="ccGaugeTick" x1="' . number_format($ix, 2, '.', '') . '" y1="' . number_format($iy, 2, '.', '')
				. '" x2="' . number_format($ox, 2, '.', '') . '" y2="' . number_format($oy, 2, '.', '') . '" />';
		};

		return '<div class="ccGauge">'
			. '<svg class="ccGaugeSvg" viewBox="0 0 120 68" role="img" aria-label="' . html_escape($center_label) . '">'
			. '<path class="ccGaugeTrack" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" />'
			. '<path class="ccGaugeValue ccGaugeValue--' . $sev . '" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" stroke-dasharray="' . $dash . ' 100" />'
			. $tick($min) . $tick($max)
			. '</svg>'
			. '<div class="ccGaugeText">'
			. '<span class="ccGaugeValueText">' . html_escape($center_label) . '</span>'
			. ($sub_label !== '' ? '<span class="ccGaugeSub">' . html_escape($sub_label) . '</span>' : '')
			. '</div></div>';
	}
}

if (!function_exists('apcupsd_dashboard_render_bullets')) {
	/**
	 * Render every reading in a bullet group for a UPS, pulling the current value
	 * from the latest poll and the min/avg/max from the UPS's RRD files over the
	 * selected timespan (falling back to a current-only bullet when no matching
	 * RRD is found).
	 *
	 * @param string $group  The metric group ('power' or 'battery').
	 * @param int    $ups_id The UPS to render for.
	 *
	 * @return string The bullets HTML, or an empty-state message.
	 */
	function apcupsd_dashboard_render_bullets(string $group, $ups_id): string {
		$ups = apcupsd_dashboard_ups($ups_id);

		if (!cacti_sizeof($ups)) {
			return '<p class="ccEmpty">' . __esc('No readings have been collected for this UPS yet.', 'apcupsd') . '</p>';
		}

		apcupsd_dashboard_init_timespan();

		$start   = get_current_graph_start();
		$end     = get_current_graph_end();
		$host_id = (int) ($ups['host_id'] ?? 0);

		$out  = '';
		$rows = 0;

		foreach (apcupsd_dashboard_metrics() as $key => $def) {
			if ($def['group'] !== $group) {
				continue;
			}

			$current = isset($ups[$def['col']]) && is_numeric($ups[$def['col']]) ? (float) $ups[$def['col']] : null;

			list($local_data_id, $ds_name) = apcupsd_dashboard_find_data_source($host_id, $def['aliases']);

			$min = $avg = $max = null;

			if ($local_data_id > 0) {
				$stats = apcupsd_dashboard_rrd_stats($local_data_id, $ds_name, $start, $end);

				$min = $stats['min'];
				$avg = $stats['avg'];
				$max = $stats['max'];

				if ($current === null) {
					$current = $stats['last'];
				}
			}

			if ($current === null && $avg === null) {
				continue;
			}

			$scale = (float) $def['scale'];

			if (!$def['pct']) {
				if (!empty($def['nominal']) && isset($ups[$def['nominal']]) && is_numeric($ups[$def['nominal']]) && (float) $ups[$def['nominal']] > 0) {
					$scale = max($scale, (float) $ups[$def['nominal']] * 1.3);
				}

				foreach ([$current, $max] as $candidate) {
					if ($candidate !== null) {
						$scale = max($scale, (float) $candidate * 1.15);
					}
				}
			}

			$severity = apcupsd_dashboard_metric_severity($key, $current);

			$out .= apcupsd_dashboard_bullet($def['label'], $current, $min, $avg, $max, $scale, $def['unit'], $severity);
			$rows++;
		}

		if ($rows === 0) {
			return '<p class="ccEmpty">' . __esc('No readings are available for this group yet.', 'apcupsd') . '</p>';
		}

		return $out;
	}
}

if (!function_exists('apcupsd_dashboard_format_value')) {
	/**
	 * Format a reading with its unit, dropping decimals for whole or large values.
	 *
	 * @param float|null $value The value, or null for an unknown reading.
	 * @param string     $unit  The unit suffix (e.g. ' V', '%').
	 *
	 * @return string The formatted value, or a localized 'N/A'.
	 */
	function apcupsd_dashboard_format_value(?float $value, string $unit): string {
		if ($value === null) {
			return __('N/A', 'apcupsd');
		}

		$decimals = (abs($value) >= 100 || floor($value) == $value) ? 0 : 1;

		return number_format_i18n($value, $decimals) . $unit;
	}
}

if (!function_exists('apcupsd_dashboard_gauge_cards')) {
	/**
	 * The per-UPS gauge cards, each mapping a card key to the metric it renders.
	 * One gauge per card, mirroring the hmib CPU/memory/swap gauge cards.
	 *
	 * @return array<string, string> Card key => metric key.
	 */
	function apcupsd_dashboard_gauge_cards(): array {
		return [
			'gauge_charge'  => 'battery_charge',
			'gauge_load'    => 'load_percent',
			'gauge_voltage' => 'line_voltage',
			'gauge_runtime' => 'timeleft',
		];
	}
}

if (!function_exists('apcupsd_dashboard_metric_reading')) {
	/**
	 * Resolve a UPS metric's current value plus its min/avg/max from the RRD files
	 * over the selected timespan, and the display scale for a gauge.
	 *
	 * @param string $key    A key from apcupsd_dashboard_metrics().
	 * @param int    $ups_id The UPS to read.
	 *
	 * @return array{label: string, current: float|null, min: float|null, avg: float|null, max: float|null, scale: float, unit: string, severity: string}|null
	 */
	function apcupsd_dashboard_metric_reading(string $key, $ups_id): ?array {
		// Memoized per request so the gauge card header and body resolve one reading
		// (and read the RRD once) rather than twice.
		static $cache = [];

		$cache_key = $key . ':' . (int) $ups_id;

		if (array_key_exists($cache_key, $cache)) {
			return $cache[$cache_key];
		}

		$metrics = apcupsd_dashboard_metrics();

		if (!isset($metrics[$key])) {
			return $cache[$cache_key] = null;
		}

		$ups = apcupsd_dashboard_ups($ups_id);

		if (!cacti_sizeof($ups)) {
			return $cache[$cache_key] = null;
		}

		apcupsd_dashboard_init_timespan();

		$start   = get_current_graph_start();
		$end     = get_current_graph_end();
		$host_id = (int) ($ups['host_id'] ?? 0);
		$def     = $metrics[$key];

		$current = isset($ups[$def['col']]) && is_numeric($ups[$def['col']]) ? (float) $ups[$def['col']] : null;

		list($local_data_id, $ds_name) = apcupsd_dashboard_find_data_source($host_id, $def['aliases']);

		$min = $avg = $max = null;

		if ($local_data_id > 0) {
			$stats = apcupsd_dashboard_rrd_stats($local_data_id, $ds_name, $start, $end);

			$min = $stats['min'];
			$avg = $stats['avg'];
			$max = $stats['max'];

			if ($current === null) {
				$current = $stats['last'];
			}
		} else {
			apcupsd_dashboard_debug(sprintf('no data source on device %d matches %s (looked for %s)', $host_id, $key, implode(', ', $def['aliases'])));
		}

		$scale = (float) $def['scale'];

		if (!$def['pct']) {
			if (!empty($def['nominal']) && isset($ups[$def['nominal']]) && is_numeric($ups[$def['nominal']]) && (float) $ups[$def['nominal']] > 0) {
				$scale = max($scale, (float) $ups[$def['nominal']] * 1.3);
			}

			foreach ([$current, $max] as $candidate) {
				if ($candidate !== null) {
					$scale = max($scale, (float) $candidate * 1.15);
				}
			}
		}

		// Severity follows the value the gauge actually displays (the polled reading,
		// else the RRD fallback) so the card header accent matches the sweep.
		$display = $current !== null ? $current : $avg;

		return $cache[$cache_key] = [
			'label'    => $def['label'],
			'current'  => $current,
			'min'      => $min,
			'avg'      => $avg,
			'max'      => $max,
			'scale'    => $scale,
			'unit'     => $def['unit'],
			'severity' => apcupsd_dashboard_metric_severity($key, $display),
		];
	}
}

if (!function_exists('apcupsd_dashboard_stats_caption')) {
	/**
	 * The "min x · avg y · max z" caption under a gauge. Only the readings that
	 * are known are listed; an unknown one is left out rather than printed as N/A.
	 *
	 * @param float|null $min  The window minimum, or null.
	 * @param float|null $avg  The window average, or null (also null to leave it out, e.g. when it is the centre value).
	 * @param float|null $max  The window maximum, or null.
	 * @param string     $unit The value unit suffix.
	 *
	 * @return string The caption, or '' when nothing is known.
	 */
	function apcupsd_dashboard_stats_caption(?float $min, ?float $avg, ?float $max, string $unit): string {
		$parts = [];

		if ($min !== null) {
			$parts[] = __('min %s', apcupsd_dashboard_format_value($min, $unit), 'apcupsd');
		}

		if ($avg !== null) {
			$parts[] = __('avg %s', apcupsd_dashboard_format_value($avg, $unit), 'apcupsd');
		}

		if ($max !== null) {
			$parts[] = __('max %s', apcupsd_dashboard_format_value($max, $unit), 'apcupsd');
		}

		return implode(' · ', $parts);
	}
}

if (!function_exists('apcupsd_dashboard_gauge_from_reading')) {
	/**
	 * Render a gauge from a resolved reading: the current value swept on the dial
	 * with the value in the centre and a min/avg/max caption from the RRD window.
	 *
	 * @param array|null $reading A reading from apcupsd_dashboard_metric_reading()
	 *                            or apcupsd_dashboard_est_power_reading().
	 *
	 * @return string The gauge HTML, or an empty-state message.
	 */
	function apcupsd_dashboard_gauge_from_reading(?array $reading): string {
		if (!is_array($reading)) {
			return '<p class="ccEmpty">' . __esc('No readings have been collected for this UPS yet.', 'apcupsd') . '</p>';
		}

		$value = $reading['current'] !== null ? $reading['current'] : $reading['avg'];

		if ($value === null && $reading['min'] === null && $reading['max'] === null) {
			return '<p class="ccEmpty">' . __esc('No readings are available for this gauge yet.', 'apcupsd') . '</p>';
		}

		$unit   = $reading['unit'];
		$center = apcupsd_dashboard_format_value($value, $unit);
		$sub    = apcupsd_dashboard_stats_caption($reading['min'], $reading['avg'], $reading['max'], $unit);

		return apcupsd_dashboard_gauge($value, $reading['min'], $reading['max'], $reading['scale'], $reading['severity'], $center, $sub);
	}
}

if (!function_exists('apcupsd_dashboard_gauge_card_body')) {
	/**
	 * Render a single-metric gauge card body.
	 *
	 * @param string $metric_key A key from apcupsd_dashboard_metrics().
	 * @param int    $ups_id     The UPS to render for.
	 *
	 * @return string The gauge HTML, or an empty-state message.
	 */
	function apcupsd_dashboard_gauge_card_body(string $metric_key, $ups_id): string {
		return apcupsd_dashboard_gauge_from_reading(apcupsd_dashboard_metric_reading($metric_key, $ups_id));
	}
}

if (!function_exists('apcupsd_dashboard_est_power_reading')) {
	/**
	 * Estimate real output power for UPSes that do not report it, via the shared
	 * apcupsd_estimate_watts() formula (nominal power x load %), with the
	 * min/avg/max derived from the load's RRD window. Complements the Fleet
	 * Dashboard's fleet-wide estimate with the per-UPS drilldown card. Returns
	 * null when no nominal power rating or load reading is available.
	 *
	 * @param int $ups_id The UPS to read.
	 *
	 * @return array{label: string, current: float|null, min: float|null, avg: float|null, max: float|null, scale: float, unit: string, severity: string}|null
	 */
	function apcupsd_dashboard_est_power_reading($ups_id): ?array {
		$ups = apcupsd_dashboard_ups($ups_id);

		if (!cacti_sizeof($ups)) {
			return null;
		}

		$nominal = isset($ups['ups_nominal_power']) && is_numeric($ups['ups_nominal_power']) ? (float) $ups['ups_nominal_power'] : 0.0;

		if ($nominal <= 0) {
			return null;
		}

		$load = apcupsd_dashboard_metric_reading('load_percent', $ups_id);

		if ($load === null) {
			return null;
		}

		$watts = function(?float $pct) use ($nominal): ?float {
			return apcupsd_estimate_watts($nominal, $pct);
		};

		$load_display = $load['current'] !== null ? $load['current'] : $load['avg'];

		return [
			'label'    => __('Estimated Power', 'apcupsd'),
			'current'  => $watts($load['current']),
			'min'      => $watts($load['min']),
			'avg'      => $watts($load['avg']),
			'max'      => $watts($load['max']),
			'scale'    => $nominal,
			'unit'     => ' W',
			'severity' => apcupsd_dashboard_metric_severity('load_percent', $load_display),
		];
	}
}

if (!function_exists('apcupsd_dashboard_card_meta')) {
	/**
	 * The Dashboard card registry for a UPS: each fixed card plus one card per
	 * Cacti graph on the UPS's device. Values are the card title, column span
	 * (out of 8) and whether the card clips with a "show more" control.
	 *
	 * @param int $ups_id The UPS the cards describe.
	 *
	 * @return array<string, array{title: string, span: int, expandable: bool}>
	 */
	function apcupsd_dashboard_card_meta($ups_id): array {
		$metrics = apcupsd_dashboard_metrics();

		$meta = [
			'identity' => ['title' => __('UPS Information', 'apcupsd'), 'span' => 4, 'expandable' => false],
		];

		foreach (apcupsd_dashboard_gauge_cards() as $card_key => $metric_key) {
			if (isset($metrics[$metric_key])) {
				$meta[$card_key] = ['title' => (string) $metrics[$metric_key]['label'], 'span' => 2, 'expandable' => false];
			}
		}

		$meta['gauge_est_power'] = ['title' => __('Estimated Power', 'apcupsd'), 'span' => 2, 'expandable' => false];

		$meta['power']   = ['title' => __('Input and Load', 'apcupsd'),       'span' => 2, 'expandable' => false];
		$meta['battery'] = ['title' => __('Battery and Runtime', 'apcupsd'),  'span' => 2, 'expandable' => false];
		$meta['events']  = ['title' => __('Events and Transfers', 'apcupsd'), 'span' => 4, 'expandable' => true];

		$ups = apcupsd_dashboard_ups($ups_id);
		$host_id = (int) ($ups['host_id'] ?? 0);

		foreach (apcupsd_dashboard_graphs($host_id) as $graph) {
			$meta['graph_' . (int) $graph['local_graph_id']] = [
				'title'      => (string) $graph['title_cache'],
				'span'       => 4,
				'expandable' => false,
			];
		}

		return $meta;
	}
}

if (!function_exists('apcupsd_dashboard_available_cards')) {
	/**
	 * The Dashboard card keys available for a UPS, in default order.
	 *
	 * @param int $ups_id The UPS the cards describe.
	 *
	 * @return string[]
	 */
	function apcupsd_dashboard_available_cards($ups_id): array {
		return array_keys(apcupsd_dashboard_card_meta($ups_id));
	}
}

if (!function_exists('apcupsd_dashboard_card_state')) {
	/**
	 * The header severity accent for a card, or '' for a neutral header. The
	 * load and battery cards reflect the UPS's live status.
	 *
	 * @param string $key    The card identifier.
	 * @param int    $ups_id The UPS the card describes.
	 *
	 * @return string One of 'up', 'recovering', 'down' or '' (neutral).
	 */
	function apcupsd_dashboard_card_state(string $key, $ups_id): string {
		$ups = apcupsd_dashboard_ups($ups_id);

		if (!cacti_sizeof($ups)) {
			return '';
		}

		$status = strtoupper((string) ($ups['ups_status'] ?? ''));

		if (strncmp($key, 'gauge_', 6) === 0) {
			if ($key === 'gauge_est_power') {
				$reading = apcupsd_dashboard_est_power_reading($ups_id);

				return $reading !== null ? $reading['severity'] : '';
			}

			$cards = apcupsd_dashboard_gauge_cards();

			if (isset($cards[$key])) {
				// Reuse the gauge body's resolved reading so the header accent and the
				// sweep share one value (and one RRD read).
				$reading = apcupsd_dashboard_metric_reading($cards[$key], $ups_id);

				if ($reading !== null) {
					return $reading['severity'];
				}
			}

			return '';
		}

		if ($key === 'power') {
			if (strpos($status, 'ONBATT') !== false) {
				return 'recovering';
			}

			$load = isset($ups['ups_load_percent']) && is_numeric($ups['ups_load_percent']) ? (float) $ups['ups_load_percent'] : null;

			return $load === null ? '' : apcupsd_dashboard_metric_severity('load_percent', $load);
		}

		if ($key === 'battery') {
			$charge = isset($ups['ups_battery_charge']) && is_numeric($ups['ups_battery_charge']) ? (float) $ups['ups_battery_charge'] : null;

			return $charge === null ? '' : apcupsd_dashboard_metric_severity('battery_charge', $charge);
		}

		return '';
	}
}

if (!function_exists('apcupsd_dashboard_status_pill')) {
	/**
	 * Render a coloured status pill for a UPS STATUS string (ONLINE, ONBATT,
	 * etc.).
	 *
	 * @param string $status The raw UPS status string.
	 *
	 * @return string The pill HTML.
	 */
	function apcupsd_dashboard_status_pill(string $status): string {
		$status = trim($status);
		$upper  = strtoupper($status);

		$class = 'ccPill--none';

		if ($upper === '') {
			$status = __('Unknown', 'apcupsd');
		} elseif (strpos($upper, 'ONBATT') !== false || strpos($upper, 'LOWBATT') !== false) {
			$class = 'ccPill--down';
		} elseif (strpos($upper, 'ONLINE') !== false) {
			$class = 'ccPill--up';
		} elseif (strpos($upper, 'CAL') !== false || strpos($upper, 'TRIM') !== false || strpos($upper, 'BOOST') !== false) {
			$class = 'ccPill--warn';
		}

		return '<span class="ccPill ' . $class . '">' . html_escape($status) . '</span>';
	}
}

if (!function_exists('apcupsd_dashboard_card_body')) {
	/**
	 * Render the inner body HTML of a single Dashboard card for a UPS.
	 *
	 * @param string $key    The card identifier.
	 * @param int    $ups_id The UPS to render for.
	 *
	 * @return string The card body HTML (empty for an unknown key).
	 */
	function apcupsd_dashboard_card_body(string $key, $ups_id): string {
		global $config;

		$ups = apcupsd_dashboard_ups($ups_id);

		if (strncmp($key, 'graph_', 6) === 0) {
			$local_graph_id = (int) substr($key, 6);
			$host_id        = (int) ($ups['host_id'] ?? 0);

			$allowed = false;

			foreach (apcupsd_dashboard_graphs($host_id) as $graph) {
				if ((int) $graph['local_graph_id'] === $local_graph_id) {
					$allowed = true;

					break;
				}
			}

			if (!$allowed) {
				return '<p class="ccEmpty">' . __esc('This graph is no longer available.', 'apcupsd') . '</p>';
			}

			apcupsd_dashboard_init_timespan();

			$start = get_current_graph_start();
			$end   = get_current_graph_end();

			$image = $config['url_path'] . 'graph_image.php?action=view&local_graph_id=' . $local_graph_id
				. '&rra_id=0&graph_start=' . $start . '&graph_end=' . $end
				. '&graph_height=180&graph_width=500';

			$view = $config['url_path'] . 'graph.php?action=view&local_graph_id=' . $local_graph_id . '&rra_id=0';

			return '<div class="apcupsdDashGraph">'
				. '<a href="' . html_escape($view) . '">'
				. '<img class="apcupsdDashGraphImg" loading="lazy" src="' . html_escape($image) . '" alt="' . __esc('UPS graph', 'apcupsd') . '">'
				. '</a></div>';
		}

		if (strncmp($key, 'gauge_', 6) === 0) {
			if ($key === 'gauge_est_power') {
				$reading = apcupsd_dashboard_est_power_reading($ups_id);

				if ($reading === null) {
					return '<p class="ccEmpty">' . __esc('Estimated power needs a nominal power rating and a load reading.', 'apcupsd') . '</p>';
				}

				return apcupsd_dashboard_gauge_from_reading($reading);
			}

			$cards = apcupsd_dashboard_gauge_cards();

			if (!isset($cards[$key])) {
				return '<p class="ccEmpty">' . __esc('This gauge is no longer available.', 'apcupsd') . '</p>';
			}

			return apcupsd_dashboard_gauge_card_body($cards[$key], $ups_id);
		}

		ob_start();

		switch ($key) {
			case 'identity':
				if (!cacti_sizeof($ups)) {
					print '<p class="ccEmpty">' . __esc('No information has been collected for this UPS yet.', 'apcupsd') . '</p>';

					break;
				}

				$kv = function(string $label, $value): void {
					$value = trim((string) $value);

					// Hide anything we have no value for: show only what the database holds.
					if ($value === '') {
						return;
					}

					print '<tr><th>' . html_escape($label) . '</th><td>' . html_escape($value) . '</td></tr>';
				};

				$type = [1 => __('APC UPSD', 'apcupsd'), 2 => __('SNMP', 'apcupsd'), 3 => __('NUT', 'apcupsd')][(int) ($ups['type_id'] ?? 0)] ?? '';
				$port = (int) ($ups['type_id'] ?? 0) !== 2 ? ($ups['port'] ?? '') : ($ups['snmp_port'] ?? '');
				$host = trim((string) ($ups['hostname'] ?? '')) . ($port !== '' ? ':' . $port : '');

				$volts = function($value): string {
					if ($value === null || !is_numeric($value)) {
						return '';
					}

					$decimals = floor((float) $value) == (float) $value ? 0 : 1;

					return number_format_i18n((float) $value, $decimals) . ' V';
				};

				$watts = function($value): string {
					return $value !== null && is_numeric($value) ? number_format_i18n((float) $value, 0) . ' W' : '';
				};

				print '<div class="apcupsdDashStatus">' . apcupsd_dashboard_status_pill((string) ($ups['ups_status'] ?? '')) . '</div>';
				print '<table class="apcupsdDashTable apcupsdDashKv"><tbody>';
				$kv(__('UPS Name', 'apcupsd'), $ups['name'] ?? '');
				$kv(__('Model', 'apcupsd'), $ups['ups_model'] ?? '');
				$kv(__('Serial Number', 'apcupsd'), $ups['ups_serialno'] ?? '');
				$kv(__('Firmware', 'apcupsd'), $ups['ups_firmware'] ?? '');
				$cable  = trim((string) ($ups['ups_cable'] ?? ''));
				$driver = trim((string) ($ups['ups_driver'] ?? ''));
				$kv(__('Cable / Driver', 'apcupsd'), implode(' / ', array_filter([$cable, $driver], 'strlen')));
				$kv(__('Collector', 'apcupsd'), $type);
				$kv(__('Hostname', 'apcupsd'), $host);
				$kv(__('Nominal Power', 'apcupsd'), $watts($ups['ups_nominal_power'] ?? null));
				$kv(__('Nominal Input Voltage', 'apcupsd'), $volts($ups['ups_nominal_voltage'] ?? null));
				$kv(__('Nominal Battery Voltage', 'apcupsd'), $volts($ups['ups_nominal_batt_voltage'] ?? null));
				$kv(__('Output Voltage', 'apcupsd'), $volts($ups['ups_output_voltage'] ?? null));
				$kv(__('Recorded Line Min', 'apcupsd'), $volts($ups['ups_min_line_voltage'] ?? null));
				$kv(__('Recorded Line Max', 'apcupsd'), $volts($ups['ups_max_line_voltage'] ?? null));
				$kv(__('Battery Date', 'apcupsd'), $ups['ups_battery_date'] ?? '');
				$kv(__('Manufactured', 'apcupsd'), $ups['ups_mandate'] ?? '');
				$kv(__('Last Updated', 'apcupsd'), $ups['last_updated'] ?? '');
				print '</tbody></table>';

				break;
			case 'power':
				print apcupsd_dashboard_render_bullets('power', $ups_id);

				break;
			case 'battery':
				print apcupsd_dashboard_render_bullets('battery', $ups_id);

				break;
			case 'events':
				if (!cacti_sizeof($ups)) {
					print '<p class="ccEmpty">' . __esc('No event data has been collected for this UPS yet.', 'apcupsd') . '</p>';

					break;
				}

				$kv = function(string $label, $value): void {
					$value = trim((string) $value);

					if ($value === '') {
						$value = __('N/A', 'apcupsd');
					}

					print '<tr><th>' . html_escape($label) . '</th><td>' . html_escape($value) . '</td></tr>';
				};

				print '<table class="apcupsdDashTable apcupsdDashKv"><tbody>';
				$kv(__('Last Transfer Reason', 'apcupsd'), $ups['ups_lastxfer'] ?? '');
				$kv(__('Number of Transfers', 'apcupsd'), isset($ups['ups_numxfers']) && $ups['ups_numxfers'] !== null ? number_format_i18n((int) $ups['ups_numxfers'], 0) : '');
				$kv(__('Time on Battery', 'apcupsd'), isset($ups['ups_tonbatt']) && $ups['ups_tonbatt'] !== null ? number_format_i18n((int) $ups['ups_tonbatt'], 0) . ' ' . __('sec', 'apcupsd') : '');
				$kv(__('Cumulative on Battery', 'apcupsd'), isset($ups['ups_cumonbatt']) && $ups['ups_cumonbatt'] !== null ? number_format_i18n((int) $ups['ups_cumonbatt'], 0) . ' ' . __('sec', 'apcupsd') : '');
				$kv(__('Last Self Test', 'apcupsd'), $ups['ups_laststest'] ?? '');
				$kv(__('Self Test Result', 'apcupsd'), $ups['ups_selftest'] ?? '');
				$kv(__('Last On Battery', 'apcupsd'), $ups['ups_xonbatt'] ?? '');
				$kv(__('Last Off Battery', 'apcupsd'), isset($ups['ups_xoffbatt']) && $ups['ups_xoffbatt'] !== null ? number_format_i18n((int) $ups['ups_xoffbatt'], 0) : '');
				print '</tbody></table>';

				break;
		}

		return (string) ob_get_clean();
	}
}

if (!function_exists('apcupsd_dashboard_card_chrome')) {
	/**
	 * Wrap a card body in the shared panel/card chrome (section, drag handle,
	 * title and the expand/collapse/maximize/refresh/remove toolbar). Shared by
	 * the per-UPS and fleet dashboards.
	 *
	 * @param string $key        The card identifier (data-card).
	 * @param string $title      The card title.
	 * @param int    $span       The column span (out of 8).
	 * @param bool   $expandable Whether the card clips with a "show more" control.
	 * @param bool   $expanded   Whether it opens expanded.
	 * @param string $state      Header severity accent ('up'/'recovering'/'down'/'').
	 * @param string $body       The card body HTML.
	 *
	 * @return string The card HTML.
	 */
	function apcupsd_dashboard_card_chrome(string $key, string $title, int $span, bool $expandable, bool $expanded, string $state, string $body): string {
		$tools = '';

		if ($expandable) {
			$tools .= '<button type="button" class="ccTool" data-tool="expand" aria-label="' . __esc('Show more', 'apcupsd') . '" title="' . __esc('Show more', 'apcupsd') . '"><i class="fas fa-chevron-down" aria-hidden="true"></i></button>';
			$tools .= '<button type="button" class="ccTool" data-tool="collapse" aria-label="' . __esc('Show less', 'apcupsd') . '" title="' . __esc('Show less', 'apcupsd') . '"><i class="fas fa-chevron-up" aria-hidden="true"></i></button>';
		}

		$tools .= '<button type="button" class="ccTool" data-tool="maximize" aria-label="' . __esc('Open in a dialog', 'apcupsd') . '" title="' . __esc('Open in a dialog', 'apcupsd') . '"><i class="fas fa-window-maximize" aria-hidden="true"></i></button>';
		$tools .= '<button type="button" class="ccTool" data-tool="refresh" aria-label="' . __esc('Refresh', 'apcupsd') . '" title="' . __esc('Refresh', 'apcupsd') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
		$tools .= '<button type="button" class="ccTool" data-tool="remove" aria-label="' . __esc('Remove from page', 'apcupsd') . '" title="' . __esc('Remove from page', 'apcupsd') . '"><i class="fas fa-times" aria-hidden="true"></i></button>';

		$classes = 'ccCard ccW' . $span;

		if ($expandable) {
			$classes .= ' ccCardExpandable';
		}

		if ($expanded) {
			$classes .= ' ccCardExpanded';
		}

		$severity = ($state === 'recovering') ? 'warn' : (($state === 'up' || $state === 'down') ? $state : 'none');

		return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . $severity . '"'
			. ($expandable ? ' data-expandable="1"' : '')
			. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
			. '<header class="ccCardHeader">'
			. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'apcupsd') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
			. '<h2 class="ccTitle">' . html_escape($title) . '</h2>'
			. '<span class="ccTools">' . $tools . '</span>'
			. '</header>'
			. '<div class="ccCardBody">' . $body . '</div>'
			. '</section>';
	}
}

if (!function_exists('apcupsd_dashboard_render_card')) {
	/**
	 * Render a complete Dashboard card (section, header toolbar and body) for a
	 * UPS.
	 *
	 * @param string $key      The card identifier.
	 * @param int    $ups_id   The UPS to render for.
	 * @param bool   $expanded Whether the card opens in its expanded state.
	 *
	 * @return string The card HTML, or '' for an unknown key.
	 */
	function apcupsd_dashboard_render_card(string $key, $ups_id, bool $expanded = false): string {
		$meta = apcupsd_dashboard_card_meta($ups_id);

		if (!isset($meta[$key])) {
			return '';
		}

		$def = $meta[$key];

		return apcupsd_dashboard_card_chrome(
			$key,
			(string) $def['title'],
			(int) $def['span'],
			(bool) $def['expandable'],
			$expanded,
			apcupsd_dashboard_card_state($key, $ups_id),
			apcupsd_dashboard_card_body($key, $ups_id)
		);
	}
}

if (!function_exists('apcupsd_dashboard_layout_key')) {
	/**
	 * The settings_user key the shared Dashboard layout is stored under. It holds
	 * the fixed-card arrangement and expanded state used by every UPS, so the key
	 * is constant; $ups_id is accepted for call compatibility but ignored. Graph
	 * cards are device-specific and live under apcupsd_dashboard_layout_graphs_key().
	 *
	 * @param int $ups_id The UPS id (ignored).
	 *
	 * @return string The settings key.
	 */
	function apcupsd_dashboard_layout_key($ups_id): string {
		return 'apcupsd_dashboard_layout_shared';
	}
}

if (!function_exists('apcupsd_dashboard_layout_graphs_key')) {
	/**
	 * The settings_user key a UPS's graph-card order is stored under. Graph cards
	 * are keyed by local_graph_id, which only exists on that UPS's device, so
	 * they are kept per UPS while the fixed cards are shared.
	 *
	 * @param int $ups_id The UPS id.
	 *
	 * @return string The settings key.
	 */
	function apcupsd_dashboard_layout_graphs_key($ups_id): string {
		return 'apcupsd_dashboard_layout_graphs_' . (int) $ups_id;
	}
}

if (!function_exists('apcupsd_dashboard_layout_normalize')) {
	/**
	 * Reduce a stored layout document to the cards a UPS has available: retired
	 * combined 'gauges' cards expand to the per-metric gauge cards, and unknown or
	 * duplicate keys are dropped.
	 *
	 * @param array    $saved     The {order, expanded} document.
	 * @param string[] $available The card keys available for the UPS.
	 *
	 * @return array{order: string[], expanded: array<string, bool>}
	 */
	function apcupsd_dashboard_layout_normalize(array $saved, array $available): array {
		$order = [];

		foreach (isset($saved['order']) && is_array($saved['order']) ? $saved['order'] : [] as $key) {
			// Migrate the retired combined 'gauges' card to the per-metric gauge cards
			// so existing layouts surface the new gauges where the old card sat.
			if ($key === 'gauges') {
				foreach (array_keys(apcupsd_dashboard_gauge_cards()) as $gauge_key) {
					if (in_array($gauge_key, $available, true) && !in_array($gauge_key, $order, true)) {
						$order[] = $gauge_key;
					}
				}

				continue;
			}

			if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
				$order[] = $key;
			}
		}

		$expanded = [];

		if (isset($saved['expanded']) && is_array($saved['expanded'])) {
			foreach ($saved['expanded'] as $key => $on) {
				if ($on && in_array((string) $key, $available, true)) {
					$expanded[(string) $key] = true;
				}
			}
		}

		return ['order' => $order, 'expanded' => $expanded];
	}
}

if (!function_exists('apcupsd_dashboard_layout_split')) {
	/**
	 * Split a flat card order into the shared fixed-card order and the UPS's
	 * graph runs. Each run of consecutive graph cards becomes one 'graphs_slot'
	 * marker in the shared order and one list in the runs, so graphs interleaved
	 * with fixed cards keep their placement.
	 *
	 * @param string[] $order A validated card order.
	 *
	 * @return array{0: string[], 1: array<int, string[]>} The shared order and the graph runs.
	 */
	function apcupsd_dashboard_layout_split(array $order): array {
		$shared = [];
		$runs   = [];
		$in_run = false;

		foreach ($order as $key) {
			if (strncmp($key, 'graph_', 6) === 0) {
				if (!$in_run) {
					$shared[] = 'graphs_slot';
					$runs[]   = [];
					$in_run   = true;
				}

				$runs[count($runs) - 1][] = $key;
			} else {
				$shared[] = $key;
				$in_run   = false;
			}
		}

		return [$shared, $runs];
	}
}

if (!function_exists('apcupsd_dashboard_layout_keep_slots')) {
	/**
	 * Carry the 'graphs_slot' markers of an existing shared order into a new
	 * fixed-card order. Each slot stays after the nearest preceding fixed card
	 * that is still present (or at the start), so a UPS with no graphs of its
	 * own can reorder or remove fixed cards without moving other UPSes' graphs.
	 *
	 * @param array    $old_order   The stored shared order, markers included.
	 * @param string[] $fixed_order The new fixed-card order.
	 *
	 * @return string[] The new shared order with the markers re-anchored.
	 */
	function apcupsd_dashboard_layout_keep_slots(array $old_order, array $fixed_order): array {
		$present = array_flip($fixed_order);
		$after   = [];
		$anchor  = '';

		foreach ($old_order as $key) {
			if ($key === 'graphs_slot') {
				$after[$anchor] = ($after[$anchor] ?? 0) + 1;
			} elseif (is_string($key) && isset($present[$key])) {
				$anchor = $key;
			}
		}

		$out = [];

		for ($i = 0; $i < ($after[''] ?? 0); $i++) {
			$out[] = 'graphs_slot';
		}

		foreach ($fixed_order as $key) {
			$out[] = $key;

			for ($i = 0; $i < ($after[$key] ?? 0); $i++) {
				$out[] = 'graphs_slot';
			}
		}

		return $out;
	}
}

if (!function_exists('apcupsd_dashboard_layout_graphs_encode')) {
	/**
	 * Encode a UPS's graph runs for settings_user, or null when they do not fit.
	 * Cacti 1.2.x caps settings_user.value at 4096 characters; refuse rather than
	 * silently truncate a layout and lose the user's saved preferences.
	 *
	 * @param array<int, string[]> $runs The graph runs.
	 *
	 * @return string|null The JSON document, or null when it cannot be saved.
	 */
	function apcupsd_dashboard_layout_graphs_encode(array $runs): ?string {
		$json = json_encode(['runs' => $runs]);

		return $json === false || strlen($json) > 4096 ? null : $json;
	}
}

if (!function_exists('apcupsd_dashboard_layout_store')) {
	/**
	 * Persist a layout for the current user. Fixed cards and expanded state go to
	 * the shared row; graph cards go to the UPS's own row, with one 'graphs_slot'
	 * marker per run of graphs in the shared order so another UPS places its own
	 * graphs in the same spots. A UPS with no graphs leaves the shared graph
	 * slots in place.
	 *
	 * @param int      $ups_id   The UPS the layout was arranged for.
	 * @param string[] $order    The validated card order.
	 * @param array    $expanded The validated expanded state.
	 *
	 * @return bool False, without saving anything, when a document exceeds the settings size cap.
	 */
	function apcupsd_dashboard_layout_store($ups_id, array $order, array $expanded): bool {
		[$shared, $runs] = apcupsd_dashboard_layout_split($order);

		if (!cacti_sizeof($runs)) {
			$existing = json_decode((string) read_user_setting(apcupsd_dashboard_layout_key($ups_id), '', true), true);

			if (is_array($existing) && isset($existing['order']) && is_array($existing['order'])) {
				$shared = apcupsd_dashboard_layout_keep_slots($existing['order'], $shared);
			}
		}

		$shared_json = json_encode(['order' => $shared, 'expanded' => $expanded]);
		$graphs_json = apcupsd_dashboard_layout_graphs_encode($runs);

		if ($shared_json === false || strlen($shared_json) > 4096 || $graphs_json === null) {
			return false;
		}

		set_user_setting(apcupsd_dashboard_layout_key($ups_id), $shared_json);
		set_user_setting(apcupsd_dashboard_layout_graphs_key($ups_id), $graphs_json);

		return true;
	}
}

if (!function_exists('apcupsd_dashboard_layout_legacy')) {
	/**
	 * A layout authored under the earlier per-UPS row, or failing that the
	 * pre-release combined map, for a UPS.
	 *
	 * @param int $ups_id The UPS id.
	 *
	 * @return array|null The {order, expanded} document, or null when none exists.
	 */
	function apcupsd_dashboard_layout_legacy($ups_id): ?array {
		$legacy = json_decode((string) read_user_setting('apcupsd_dashboard_layout_' . (int) $ups_id, '', true), true);

		if (!is_array($legacy) || !isset($legacy['order']) || !is_array($legacy['order'])) {
			$all    = json_decode((string) read_user_setting('apcupsd_dashboard_layout', '', true), true);
			$legacy = is_array($all) && isset($all[(string) $ups_id]) && is_array($all[(string) $ups_id]) ? $all[(string) $ups_id] : null;
		}

		return is_array($legacy) && isset($legacy['order']) && is_array($legacy['order']) ? $legacy : null;
	}
}

if (!function_exists('apcupsd_dashboard_layout_read')) {
	/**
	 * Read the stored Dashboard layout for a UPS: the shared fixed-card order with
	 * the UPS's own graph runs filled into the shared graph slots (extra runs go
	 * last). A UPS with no graph row yet migrates its own legacy graph selection
	 * and persists it, or else shows all of its graphs in default order, leaving
	 * the shared fixed-card layout unchanged. When the shared row is not yet
	 * present, a legacy layout is persisted to it so every UPS picks it up.
	 *
	 * @param int      $ups_id    The UPS the layout is read for.
	 * @param string[] $available The card keys available for the UPS.
	 *
	 * @return array{order: string[], expanded: array<string, bool>}|null The layout, or null when none saved.
	 */
	function apcupsd_dashboard_layout_read($ups_id, array $available): ?array {
		$saved = json_decode((string) read_user_setting(apcupsd_dashboard_layout_key($ups_id), '', true), true);

		if (is_array($saved) && isset($saved['order']) && is_array($saved['order'])) {
			$own = json_decode((string) read_user_setting(apcupsd_dashboard_layout_graphs_key($ups_id), '', true), true);

			if (is_array($own) && isset($own['runs']) && is_array($own['runs'])) {
				$runs = array_values($own['runs']);
			} else {
				$legacy = apcupsd_dashboard_layout_legacy($ups_id);

				if ($legacy !== null) {
					[, $runs] = apcupsd_dashboard_layout_split(apcupsd_dashboard_layout_normalize($legacy, $available)['order']);

					$json = apcupsd_dashboard_layout_graphs_encode($runs);

					if ($json !== null) {
						set_user_setting(apcupsd_dashboard_layout_graphs_key($ups_id), $json);
					}
				} else {
					$runs = [[]];

					foreach ($available as $key) {
						if (strncmp($key, 'graph_', 6) === 0) {
							$runs[0][] = $key;
						}
					}
				}
			}

			$order = [];
			$next  = 0;

			foreach ($saved['order'] as $key) {
				if ($key !== 'graphs_slot') {
					$order[] = $key;

					continue;
				}

				foreach (is_array($runs[$next] ?? null) ? $runs[$next] : [] as $graph_key) {
					$order[] = $graph_key;
				}

				$next++;
			}

			for (; $next < count($runs); $next++) {
				foreach (is_array($runs[$next]) ? $runs[$next] : [] as $graph_key) {
					$order[] = $graph_key;
				}
			}

			return ['order' => $order, 'expanded' => isset($saved['expanded']) && is_array($saved['expanded']) ? $saved['expanded'] : []];
		}

		$legacy = apcupsd_dashboard_layout_legacy($ups_id);

		if ($legacy === null) {
			return null;
		}

		$migrated = apcupsd_dashboard_layout_normalize($legacy, $available);

		apcupsd_dashboard_layout_store($ups_id, $migrated['order'], $migrated['expanded']);

		return $migrated;
	}
}

if (!function_exists('apcupsd_dashboard_layout')) {
	/**
	 * The current user's saved layout for a UPS: the present cards in order plus
	 * their expanded state. With no saved layout every card is present in the
	 * default order; cards absent from a saved order live in the "Add" catalogue.
	 *
	 * @param int $ups_id The UPS the layout is rendered for.
	 *
	 * @return array{order: string[], expanded: array<string, bool>}
	 */
	function apcupsd_dashboard_layout($ups_id): array {
		$available = apcupsd_dashboard_available_cards($ups_id);
		$saved     = apcupsd_dashboard_layout_read($ups_id, $available);

		if ($saved === null) {
			return ['order' => $available, 'expanded' => []];
		}

		return apcupsd_dashboard_layout_normalize($saved, $available);
	}
}

if (!function_exists('apcupsd_dashboard_layout_save')) {
	/**
	 * Persist the posted layout (card order and expanded state) for the current
	 * user, validated to the current UPS's known cards and shared across every UPS.
	 *
	 * @return string A JSON status document.
	 */
	function apcupsd_dashboard_layout_save(): string {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
			return (string) json_encode(['error' => __('Invalid request. Please try again.', 'apcupsd')]);
		}

		$ups_id = apcupsd_dashboard_resolve_ups();

		if ($ups_id === 0) {
			return (string) json_encode(['error' => __('No UPS selected.', 'apcupsd')]);
		}

		$available = apcupsd_dashboard_available_cards($ups_id);
		$posted    = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

		$order    = [];
		$expanded = [];

		if (is_array($posted)) {
			if (isset($posted['order']) && is_array($posted['order'])) {
				foreach ($posted['order'] as $key) {
					if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
						$order[] = $key;
					}
				}
			}

			if (isset($posted['expanded']) && is_array($posted['expanded'])) {
				foreach ($posted['expanded'] as $key => $on) {
					if ($on && is_string($key) && in_array($key, $available, true)) {
						$expanded[$key] = true;
					}
				}
			}
		}

		if (!apcupsd_dashboard_layout_store($ups_id, $order, $expanded)) {
			return (string) json_encode(['error' => __('This dashboard has too many cards to save its layout.', 'apcupsd')]);
		}

		return (string) json_encode(['ok' => true]);
	}
}

if (!function_exists('apcupsd_dashboard_core_timer')) {
	/**
	 * Return the page timer Cacti's footer arms when no page refresh is set.
	 *
	 * @return array{seconds: int, page: string, logout: bool}
	 */
	function apcupsd_dashboard_core_timer(): array {
		global $config;

		// Mirrors include/global_session.php: remembered sessions, the guest user
		// and Basic authentication never time out, a console user's own auto
		// logout time applies, and otherwise the session lifetime.
		// apcupsdDashGuardPageTimer() restores it once the dashboard has left the
		// screen, so the dashboard's refresh cannot outlive it.

		$never  = ['seconds' => 99999999, 'page' => '', 'logout' => false];
		$logout = $config['url_path'] . 'logout.php?action=timeout';

		if (read_config_option('auth_cache_enabled') == 'on' && !empty($_SESSION['cacti_remembers'])) {
			$timer = $never;
		} elseif (read_user_setting('user_auto_logout_time') > 0 && is_realm_allowed(8)) {
			$timer = ['seconds' => (int) read_user_setting('user_auto_logout_time'), 'page' => $logout, 'logout' => true];
		} else {
			$timer = ['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => $logout, 'logout' => true];
		}

		$guest = isset($_SESSION['sess_user_id']) && $_SESSION['sess_user_id'] == read_config_option('guest_user');

		if ($guest || read_config_option('auth_method') == 2) {
			$timer = $never;
		}

		return $timer;
	}
}

if (!function_exists('apcupsd_dashboard_print_refresh')) {
	/**
	 * Arm Cacti's page refresh for a dashboard.
	 *
	 * @param int    $seconds The auto-refresh interval; 0 or less leaves Cacti's default timer.
	 * @param string $page    The URL Cacti falls back to re-fetching on each tick.
	 *
	 * @return void
	 */
	function apcupsd_dashboard_print_refresh(int $seconds, string $page): void {
		if ($seconds <= 0 || !function_exists('set_page_refresh')) {
			return;
		}

		// set_page_refresh() stores the interval and page in the session, and
		// Cacti's footer turns them into the refreshMSeconds, refreshPage and
		// refreshIsLogout globals that setupPageTimeout() reads, the same way
		// graph_view.php is refreshed. Those globals outlive Cacti's ajax
		// navigation, so apcupsdDashGuardPageTimer() (js/apcupsd_dashboard.js)
		// puts back Cacti's own timer (apcupsd_dashboard_core_timer()) once the
		// dashboard has left the screen.
		set_page_refresh([
			'seconds' => $seconds,
			'page'    => $page,
			'logout'  => 'false'
		]);
	}
}

if (!function_exists('apcupsd_dashboard_refresh_save')) {
	/**
	 * Persist the posted auto-refresh interval for the current user. Accepts only
	 * a CSRF-validated POST carrying a value the refresh picker offers (0 = off,
	 * or a key of $page_refresh_interval), so a drive-by GET cannot force a
	 * reload loop.
	 *
	 * @return string A JSON status document.
	 *
	 * @global array $page_refresh_interval Cacti's allowed refresh intervals.
	 */
	function apcupsd_dashboard_refresh_save(): string {
		global $page_refresh_interval;

		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
			return (string) json_encode(['error' => __('Invalid request. Please try again.', 'apcupsd')]);
		}

		$posted    = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';
		$intervals = (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) ? $page_refresh_interval : [30 => '', 60 => '', 300 => ''];
		$allowed   = array_map('intval', array_keys($intervals));
		$allowed[] = 0;

		if (!preg_match('/^[0-9]+$/', $posted) || !in_array((int) $posted, $allowed, true)) {
			return (string) json_encode(['error' => __('Invalid refresh interval.', 'apcupsd')]);
		}

		set_user_setting('apcupsd_dashboard_refresh', (int) $posted);

		return (string) json_encode(['ok' => true]);
	}
}

if (!function_exists('apcupsd_dashboard_card_ajax')) {
	/**
	 * AJAX: render a single Dashboard card, used when adding one from the
	 * catalogue or refreshing one in place.
	 *
	 * @return string A JSON document with the card key and rendered HTML.
	 */
	function apcupsd_dashboard_card_ajax(): string {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
			return (string) json_encode(['error' => __('Invalid request. Please try again.', 'apcupsd')]);
		}

		$ups_id = apcupsd_dashboard_resolve_ups();

		if ($ups_id === 0) {
			return (string) json_encode(['error' => __('No UPS selected.', 'apcupsd')]);
		}

		$key = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

		if (!in_array($key, apcupsd_dashboard_available_cards($ups_id), true)) {
			return (string) json_encode(['error' => __('Unknown card.', 'apcupsd')]);
		}

		$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

		return (string) json_encode(['card' => $key, 'html' => apcupsd_dashboard_render_card($key, $ups_id, $expanded)]);
	}
}

if (!function_exists('apcupsd_dashboard')) {
	/**
	 * Render the per-UPS Dashboard view: a draggable grid of panel cards bringing
	 * together the UPS's identity, min/avg/max bullet charts (from the UPS's RRD
	 * files over the selected Cacti timespan) and every Cacti graph for the UPS.
	 * Card order, expanded state, the selected UPS and the auto-refresh interval
	 * persist per user. Called from apcupsd.php's dispatcher when action=view.
	 *
	 * @return void
	 *
	 * @global array $config                Cacti global configuration array.
	 * @global array $page_refresh_interval Cacti's standard refresh-interval list.
	 */
	function apcupsd_dashboard(): void {
		global $config, $page_refresh_interval;

		$ups_id = apcupsd_dashboard_resolve_ups();

		if ($ups_id === 0) {
			apcupsd_dashboard_print_css();
			apcupsd_dashboard_tabs('view');
			html_start_box(__('UPS Dashboard', 'apcupsd'), '100%', false, 3, 'center', '');
			print '<tr class="even"><td class="textArea"><p>' . __esc('Open a UPS Dashboard from the Fleet Dashboard\'s UPSes card by clicking the UPS\'s dashboard glyph. The Dashboard remembers the last UPS you opened.', 'apcupsd') . '</p></td></tr>';
			html_end_box();

			return;
		}

		apcupsd_dashboard_print_css();
		apcupsd_dashboard_tabs('view');

		apcupsd_dashboard_init_timespan();

		$current_refresh = (int) read_user_setting('apcupsd_dashboard_refresh', 0);
		$refresh_page    = $config['url_path'] . 'plugins/apcupsd/apcupsd.php?action=view&id=' . $ups_id . '&header=false';

		// The dashboard script goes first: when Cacti loads this page through ajax the
		// scripts run in order, and the refresh script below needs its functions.
		// @codeCoverageIgnoreStart -- bundled copy loads only on cores lacking it.
		if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
			print '<script type="text/javascript" ' . plugin_apcupsd_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/apcupsd/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/apcupsd/js/cards.js') . '"></script>';
		}
		// @codeCoverageIgnoreEnd
		print '<script type="text/javascript" ' . plugin_apcupsd_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/apcupsd/js/apcupsd_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/apcupsd/js/apcupsd_dashboard.js') . '"></script>';

		apcupsd_dashboard_print_refresh($current_refresh, $refresh_page);

		$ups  = apcupsd_dashboard_ups($ups_id);
		$meta = apcupsd_dashboard_card_meta($ups_id);
		$layout = apcupsd_dashboard_layout($ups_id);
		$absent = array_values(array_diff(apcupsd_dashboard_available_cards($ups_id), $layout['order']));

		if (empty($page_refresh_interval) || !is_array($page_refresh_interval)) {
			$page_refresh_interval = [0 => __('No Refresh', 'apcupsd'), 30 => __('30 Seconds', 'apcupsd'), 60 => __('1 Minute', 'apcupsd'), 300 => __('5 Minutes', 'apcupsd')];
		}

		print '<div class="ccToolbar">';

		print '<label class="ccToolbarLabel" for="apcupsd_dashboard_ups">' . __esc('UPS', 'apcupsd') . '</label>';
		print '<select id="apcupsd_dashboard_ups" class="apcupsdDashUps">';

		$allowed = apcupsd_dashboard_allowed_sql();

		$upses = db_fetch_assoc("SELECT ups.id, ups.name
			FROM apcupsd_ups AS ups
			WHERE ups.name != ''" . ($allowed !== '' ? ' AND ' . $allowed : '') . '
			ORDER BY ups.name');

		if (cacti_sizeof($upses)) {
			foreach ($upses as $row) {
				print '<option value="' . (int) $row['id'] . '"' . ((int) $row['id'] === $ups_id ? ' selected' : '') . '>' . html_escape($row['name']) . '</option>';
			}
		}

		print '</select>';

		print '<label class="ccToolbarLabel" for="apcupsd_dashboard_timespan">' . __esc('Timespan', 'apcupsd') . '</label>';
		print '<select id="apcupsd_dashboard_timespan" class="apcupsdDashTimespan">';

		global $graph_timespans;
		$timespans = is_array($graph_timespans) ? $graph_timespans : [];

		$current_span = isset($_SESSION['sess_current_timespan']) ? (int) $_SESSION['sess_current_timespan'] : 0;

		foreach ($timespans as $key => $display_text) {
			print '<option value="' . (int) $key . '"' . ($current_span === (int) $key ? ' selected' : '') . '>' . html_escape($display_text) . '</option>';
		}

		print '</select>';

		print '<label class="ccToolbarLabel" for="apcupsd_dashboard_add">' . __esc('Add card', 'apcupsd') . '</label>';
		print '<select id="apcupsd_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'apcupsd') . '</option>';

		foreach ($absent as $key) {
			print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
		}

		print '</select>';

		print '<div class="ccRefresh">';
		print '<label class="ccToolbarLabel" for="apcupsd_dashboard_refresh">' . __esc('Refresh', 'apcupsd') . '</label>';
		print '<select id="apcupsd_dashboard_refresh" class="ccRefreshInterval">';
		print '<option value="0"' . ($current_refresh == 0 ? ' selected' : '') . '>' . __esc('No Refresh', 'apcupsd') . '</option>';

		foreach ($page_refresh_interval as $seconds => $display_text) {
			if ((int) $seconds === 0) {
				continue;
			}

			print '<option value="' . (int) $seconds . '"' . ($current_refresh == $seconds ? ' selected' : '') . '>' . html_escape($display_text) . '</option>';
		}

		print '</select>';
		print '<button type="button" id="apcupsd_dashboard_refresh_now" class="ccTool apcupsdDashRefreshNow" aria-label="' . __esc('Refresh', 'apcupsd') . '" title="' . __esc('Refresh', 'apcupsd') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
		print '</div>';
		print '<span class="apcupsdDashSaveStatus" role="status" aria-live="polite" hidden></span>';
		print '</div>';

		print '<div id="apcupsd_dashboard" class="ccGrid" data-ups="' . $ups_id . '"'
			. ' data-scope-param="id" data-scope="' . $ups_id . '"'
			. ' data-refresh-page="' . html_escape($refresh_page) . '"'
			. ' data-core-timer="' . html_escape((string) json_encode(apcupsd_dashboard_core_timer())) . '"'
			. ' data-reload="' . html_escape('apcupsd.php?action=view&id=' . $ups_id) . '">';

		foreach ($layout['order'] as $key) {
			print apcupsd_dashboard_render_card($key, $ups_id, !empty($layout['expanded'][$key]));
		}

		print '</div>';

		print '<div id="apcupsd_dashboard_dialog" class="apcupsdDashDialog" style="display:none"></div>';

		$catalog = [];

		foreach (apcupsd_dashboard_available_cards($ups_id) as $key) {
			$catalog[$key] = $meta[$key]['title'];
		}

		// JSON_HEX_* prevents a card title from breaking out of the inline <script>.
		print '<script type="text/javascript" ' . plugin_apcupsd_csp_nonce() . '>var apcupsdDashCatalog = ' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initApcupsdDashboard();</script>';
	}
}

/* ============================================================================
 * Fleet Dashboard: a high-level overview across every managed UPS, with the
 * same draggable panel/card chrome as the per-UPS Dashboard. Each UPS row in
 * the overview carries a drilldown glyph into its per-UPS Dashboard.
 * ========================================================================== */

if (!function_exists('apcupsd_dashboard_tabs')) {
	/**
	 * Render the sub-tab bar under the UPS top tab, linking the Fleet
	 * Dashboard and (once a UPS has been opened) its per-UPS Dashboard. UPSes are
	 * reached from the Fleet Dashboard's UPSes card; they are managed from
	 * Console > Management > UPSes.
	 *
	 * @param string $current The current tab key ('dashboard' or 'view').
	 *
	 * @return void
	 */
	function apcupsd_dashboard_tabs(string $current): void {
		$tabs = [
			'dashboard' => ['label' => __('Fleet Dashboard', 'apcupsd'), 'url' => 'apcupsd.php?action=dashboard'],
		];

		$selected_ups = (int) read_user_setting('apcupsd_dashboard_ups', 0);

		if ($current === 'view' || apcupsd_dashboard_ups_exists($selected_ups)) {
			$tabs['view'] = [
				'label' => __('UPS Dashboard', 'apcupsd'),
				'url'   => 'apcupsd.php?action=view' . (apcupsd_dashboard_ups_exists($selected_ups) ? '&id=' . $selected_ups : ''),
			];
		}

		print "<div class='tabs'><nav><ul>";

		foreach ($tabs as $key => $tab) {
			print "<li><a class='pic" . ($key === $current ? " selected'" : "'") . " href='" . html_escape($tab['url']) . "'>" . html_escape($tab['label']) . '</a></li>';
		}

		print '</ul></nav></div>';
	}
}

if (!function_exists('apcupsd_fleet_normalize_sites')) {
	/**
	 * Normalize a Site scope to a sorted list of unique Site ids. Accepts an
	 * array or a comma-separated string (a legacy single value still works):
	 * -1 or nothing means All Sites and gives an empty list, 0 is No Site and a
	 * positive value is a Site id. Values that are not whole numbers are dropped.
	 *
	 * @param mixed $value The Site scope.
	 *
	 * @return int[] The Site ids, empty for All Sites.
	 */
	function apcupsd_fleet_normalize_sites($value): array {
		if (is_int($value)) {
			$value = [$value];
		} elseif (!is_array($value)) {
			$value = explode(',', (string) $value);
		}

		$sites = [];

		foreach ($value as $site) {
			$site = trim((string) $site);

			if (!preg_match('/^-?[0-9]+$/', $site)) {
				continue;
			}

			if ((int) $site < 0) {
				return [];
			}

			$sites[(int) $site] = (int) $site;
		}

		sort($sites);

		return array_values($sites);
	}
}

if (!function_exists('apcupsd_fleet_sites_param')) {
	/**
	 * The request/setting form of a Site scope: the ids joined by commas, or -1
	 * for All Sites.
	 *
	 * @param int[] $sites The normalized Site ids.
	 *
	 * @return string The scope value.
	 */
	function apcupsd_fleet_sites_param(array $sites): string {
		return cacti_sizeof($sites) ? implode(',', $sites) : '-1';
	}
}

if (!function_exists('apcupsd_fleet_resolve_site')) {
	/**
	 * Resolve the Sites the Fleet Dashboard is scoped to, against the scopes the
	 * Site picker offers so the picker never shows a scope other than the one the
	 * cards use. The 'site' request variable is a comma-separated list validated
	 * as a numeric list. A requested scope wins and is remembered per user; a
	 * request naming only Sites the picker does not offer falls back to the
	 * remembered scope, and that in turn to all Sites.
	 *
	 * @return int[] The Site ids (0 for UPSes without a Site), empty for all.
	 */
	function apcupsd_fleet_resolve_site(): array {
		$offered = apcupsd_fleet_site_options();

		$filter = function (array $sites) use ($offered): array {
			return array_values(array_filter($sites, function ($site) use ($offered) {
				return isset($offered[$site]);
			}));
		};

		$stored = (string) read_user_setting('apcupsd_fleet_site', '-1');

		if (isset_request_var('site')) {
			get_filter_request_var('site', FILTER_VALIDATE_IS_NUMERIC_LIST);

			$requested = apcupsd_fleet_normalize_sites((string) get_request_var('site'));
			$sites     = $filter($requested);

			if (!cacti_sizeof($requested) || cacti_sizeof($sites)) {
				$param = apcupsd_fleet_sites_param($sites);

				if ($stored !== $param) {
					set_user_setting('apcupsd_fleet_site', $param);
				}

				return $sites;
			}
		}

		return $filter(apcupsd_fleet_normalize_sites($stored));
	}
}

if (!function_exists('apcupsd_fleet_scope')) {
	/**
	 * The UPS condition (over the `ups` alias) and bound values for a Site scope,
	 * limited to the UPSes the user may see (apcupsd_dashboard_allowed_sql()).
	 * The "No Site" scope also takes in UPSes whose Site was deleted, matching
	 * the picker, since deleting a Site does not clear plugin assignments.
	 *
	 * @param mixed $sites The Site scope (see apcupsd_fleet_normalize_sites()).
	 *
	 * @return array{0: string, 1: array}
	 */
	function apcupsd_fleet_scope($sites = []): array {
		$sites = apcupsd_fleet_normalize_sites($sites);
		$ids   = array_values(array_filter($sites, function ($site) {
			return $site > 0;
		}));

		$parts = [];

		if (cacti_sizeof($ids)) {
			$parts[] = 'ups.site_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
		}

		if (in_array(0, $sites, true)) {
			$parts[] = '(ups.site_id = 0 OR NOT EXISTS (SELECT 1 FROM sites AS fs WHERE fs.id = ups.site_id))';
		}

		if (!cacti_sizeof($parts)) {
			$scope = ['1=1', []];
		} elseif (count($parts) === 1) {
			$scope = [$parts[0], $ids];
		} else {
			$scope = ['(' . implode(' OR ', $parts) . ')', $ids];
		}

		$allowed = apcupsd_dashboard_allowed_sql();

		if ($allowed !== '') {
			$scope[0] = ($scope[0] === '1=1' ? '' : $scope[0] . ' AND ') . $allowed;
		}

		return $scope;
	}
}

if (!function_exists('apcupsd_fleet_site_options')) {
	/**
	 * The Site picker options: All Sites, each Site holding a UPS the user may
	 * see, and "No Site".
	 *
	 * @return array<int, string>
	 */
	function apcupsd_fleet_site_options(): array {
		$options = [-1 => __('All Sites', 'apcupsd')];
		$allowed = apcupsd_dashboard_allowed_sql();

		$rows = db_fetch_assoc('SELECT DISTINCT ups.site_id, s.name
			FROM apcupsd_ups AS ups
			LEFT JOIN sites AS s
				ON s.id = ups.site_id
			' . ($allowed !== '' ? 'WHERE ' . $allowed . '
			' : '') . 'ORDER BY s.name');

		foreach (is_array($rows) ? $rows : [] as $row) {
			if ((int) $row['site_id'] > 0 && $row['name'] !== null) {
				$options[(int) $row['site_id']] = (string) $row['name'];
			}
		}

		$options[0] = __('No Site', 'apcupsd');

		return $options;
	}
}

if (!function_exists('apcupsd_fleet_site_filter')) {
	/**
	 * The Fleet Dashboard's multi-select Site filter: All Sites (-1) first, then
	 * No Site and the Sites holding a UPS the user may see. All Sites is selected
	 * for an empty scope. On a Cacti that ships select2 the select uses core's
	 * "N Selected" widget (select2-multi-count, set up by applySkin()); older
	 * releases get jquery.multiselect from js/apcupsd_dashboard.js.
	 *
	 * @param int[] $sites The resolved Site ids, empty for All Sites.
	 *
	 * @return string The label and select HTML.
	 *
	 * @global array $config Cacti global configuration array.
	 */
	function apcupsd_fleet_site_filter(array $sites): string {
		global $config;

		$options = apcupsd_fleet_site_options();
		$options = [-1 => $options[-1], 0 => $options[0]] + $options;

		if (file_exists($config['base_path'] . '/include/js/select2.js')) {
			$widget = 'select2-multi-count';
			$data   = ' data-select-all-text="' . __esc('All Sites', 'apcupsd') . '"'
				. ' data-select-count-text="' . __esc('Selected', 'apcupsd') . '"'
				. ' data-select-all-value="-1"'
				. ' data-select-zero-value="0"'
				. ' data-select-zero-text="' . __esc('No Site', 'apcupsd') . '"';
		} else {
			$widget = 'multiselect';
			$data   = ' data-none-selected="' . __esc('All Sites', 'apcupsd') . '"'
				. ' data-selected-text="' . __esc('# Selected', 'apcupsd') . '"';
		}

		$html = '<label class="ccToolbarLabel" for="site">' . __esc('Site', 'apcupsd') . '</label>'
			. '<select id="site" class="apcupsdSiteFilter ' . $widget . '" multiple="multiple"' . $data . '>';

		foreach ($options as $value => $label) {
			$selected = $value === -1 ? !cacti_sizeof($sites) : in_array((int) $value, $sites, true);

			$html .= '<option value="' . (int) $value . '"' . ($selected ? ' selected' : '') . '>' . html_escape($label) . '</option>';
		}

		return $html . '</select>';
	}
}

if (!function_exists('apcupsd_fleet_estimable_sql')) {
	/**
	 * The SQL condition (over the `ups` and `stats` aliases) for the UPSes whose
	 * power is estimated and counted in the fleet totals: enabled, not a slave
	 * (its draw is already part of its master's) and with a nominal power rating
	 * and a load reading.
	 *
	 * @return string The condition; constant text, safe to embed in a query.
	 */
	function apcupsd_fleet_estimable_sql(): string {
		return "ups.enabled = 'on' AND COALESCE(stats.ups_status, '') NOT LIKE '%SLAVE%' AND stats.ups_nominal_power > 0 AND stats.ups_load_percent >= 0";
	}
}

if (!function_exists('apcupsd_fleet_power_stats')) {
	/**
	 * The min, average and max of the fleet's estimated power draw over a window.
	 * Each counted UPS has a load RRD and a nominal power rating that is a
	 * constant, so its power history is the load history scaled by the rating; the
	 * fleet figure is the sum across UPSes. A UPS with no load history counts at
	 * its latest estimate, so the range stays consistent with the total shown. The
	 * minimum and maximum are the sums of each UPS's own minimum and maximum, so
	 * they bound the fleet's draw rather than being the exact extremes of the sum.
	 *
	 * @param int   $start The window start.
	 * @param int   $end   The window end.
	 * @param mixed $sites The Site scope (see apcupsd_fleet_normalize_sites()).
	 *
	 * @return array{min: float|null, avg: float|null, max: float|null} All null when no UPS has load history.
	 */
	function apcupsd_fleet_power_stats($start, $end, $sites = []): array {
		static $cache = [];

		[$scope, $params] = apcupsd_fleet_scope($sites);

		// Keyed by the resolved scope, which carries the user's permitted UPSes.
		$key = $start . ':' . $end . ':' . serialize([$scope, $params]);

		if (array_key_exists($key, $cache)) {
			return $cache[$key];
		}

		$rows = db_fetch_assoc_prepared('SELECT ups.host_id, stats.ups_nominal_power, stats.ups_load_percent
			FROM apcupsd_ups AS ups
			INNER JOIN apcupsd_ups_stats AS stats
				ON stats.ups_id = ups.id
			WHERE ' . apcupsd_fleet_estimable_sql() . ' AND ' . $scope,
			$params);

		$aliases = apcupsd_dashboard_metrics()['load_percent']['aliases'];
		$totals  = ['min' => 0.0, 'avg' => 0.0, 'max' => 0.0];
		$with    = 0;

		foreach (is_array($rows) ? $rows : [] as $row) {
			$nominal = (float) $row['ups_nominal_power'];
			$now     = (float) apcupsd_estimate_watts($nominal, $row['ups_load_percent']);
			$stats   = ['min' => null, 'avg' => null, 'max' => null];

			list($local_data_id, $ds_name) = apcupsd_dashboard_find_data_source((int) $row['host_id'], $aliases);

			if ($local_data_id > 0) {
				$stats = apcupsd_dashboard_rrd_stats($local_data_id, $ds_name, $start, $end);
			}

			if ($stats['avg'] !== null || $stats['min'] !== null || $stats['max'] !== null) {
				$with++;
			}

			foreach ($totals as $name => $total) {
				$watts = $stats[$name] !== null ? apcupsd_estimate_watts($nominal, $stats[$name]) : null;

				$totals[$name] += $watts !== null ? $watts : $now;
			}
		}

		return $cache[$key] = $with > 0 ? $totals : ['min' => null, 'avg' => null, 'max' => null];
	}
}

if (!function_exists('apcupsd_fleet_stats')) {
	/**
	 * Memoized fleet aggregates: UPS counts by status (online/on-battery/other/
	 * disabled), the min/avg/max of load, battery charge and runtime across the
	 * enabled UPSes, and the estimated total power draw (nominal power x load %)
	 * with the rated capacity and UPS count it was summed over. Slave UPSes are
	 * left out of the power figures: their draw is already part of the master's.
	 *
	 * @param mixed $sites The Site scope (see apcupsd_fleet_normalize_sites()).
	 *
	 * @return array The aggregate row.
	 */
	function apcupsd_fleet_stats($sites = []): array {
		static $cache = [];

		[$scope, $params] = apcupsd_fleet_scope($sites);

		// Keyed by the resolved scope, which carries the user's permitted UPSes.
		$key = serialize([$scope, $params]);

		if (!array_key_exists($key, $cache)) {
			$estimable = apcupsd_fleet_estimable_sql();

			$row = db_fetch_row_prepared("SELECT
				COUNT(*) AS total,
				SUM(CASE WHEN ups.enabled = 'on' THEN 1 ELSE 0 END) AS enabled,
				SUM(CASE WHEN ups.enabled <> 'on' THEN 1 ELSE 0 END) AS disabled,
				SUM(CASE WHEN ups.enabled = 'on' AND stats.ups_status LIKE '%ONLINE%' THEN 1 ELSE 0 END) AS online,
				SUM(CASE WHEN ups.enabled = 'on' AND stats.ups_status LIKE '%ONBATT%' THEN 1 ELSE 0 END) AS onbatt,
				MIN(CASE WHEN ups.enabled = 'on' THEN stats.ups_load_percent END) AS minLoad,
				AVG(CASE WHEN ups.enabled = 'on' THEN stats.ups_load_percent END) AS avgLoad,
				MAX(CASE WHEN ups.enabled = 'on' THEN stats.ups_load_percent END) AS maxLoad,
				MIN(CASE WHEN ups.enabled = 'on' THEN stats.ups_battery_charge END) AS minCharge,
				AVG(CASE WHEN ups.enabled = 'on' THEN stats.ups_battery_charge END) AS avgCharge,
				MAX(CASE WHEN ups.enabled = 'on' THEN stats.ups_battery_charge END) AS maxCharge,
				MIN(CASE WHEN ups.enabled = 'on' THEN stats.ups_timeleft END) AS minTime,
				AVG(CASE WHEN ups.enabled = 'on' THEN stats.ups_timeleft END) AS avgTime,
				MAX(CASE WHEN ups.enabled = 'on' THEN stats.ups_timeleft END) AS maxTime,
				SUM(CASE WHEN $estimable THEN stats.ups_nominal_power * stats.ups_load_percent / 100 END) AS estWatts,
				SUM(CASE WHEN $estimable THEN stats.ups_nominal_power END) AS estCapacity,
				SUM(CASE WHEN $estimable THEN 1 ELSE 0 END) AS estCount
				FROM apcupsd_ups AS ups
				LEFT JOIN apcupsd_ups_stats AS stats
					ON stats.ups_id = ups.id
				WHERE $scope",
				$params);

			$cache[$key] = is_array($row) ? $row : [];
		}

		return $cache[$key];
	}
}

if (!function_exists('apcupsd_fleet_card_meta')) {
	/**
	 * The Fleet Dashboard card registry: title, column span (out of 8) and
	 * whether the card clips with a "show more" control.
	 *
	 * @return array<string, array{title: string, span: int, expandable: bool}>
	 */
	function apcupsd_fleet_card_meta(): array {
		return [
			'overview' => ['title' => __('Fleet Overview', 'apcupsd'),    'span' => 4, 'expandable' => false],
			'status'   => ['title' => __('Status Distribution', 'apcupsd'), 'span' => 4, 'expandable' => false],
			'readings' => ['title' => __('Fleet Readings', 'apcupsd'),     'span' => 4, 'expandable' => false],
			'power'    => ['title' => __('Fleet Power', 'apcupsd'),        'span' => 4, 'expandable' => false],
			'gauges'   => ['title' => __('Fleet Gauges', 'apcupsd'),       'span' => 4, 'expandable' => false],
			'upses'    => ['title' => __('UPSes', 'apcupsd'),              'span' => 8, 'expandable' => true],
		];
	}
}

if (!function_exists('apcupsd_fleet_available_cards')) {
	/**
	 * The Fleet Dashboard card keys, in default order.
	 *
	 * @return string[]
	 */
	function apcupsd_fleet_available_cards(): array {
		return array_keys(apcupsd_fleet_card_meta());
	}
}

if (!function_exists('apcupsd_fleet_tile')) {
	/**
	 * Render a single fleet stat tile.
	 *
	 * @param string $value    The already-formatted value.
	 * @param string $label    The tile label.
	 * @param string $modifier An optional severity modifier ('up'/'rec'/'down').
	 *
	 * @return string The tile HTML.
	 */
	function apcupsd_fleet_tile(string $value, string $label, string $modifier = ''): string {
		return '<div class="apcupsdFleetTile' . ($modifier !== '' ? ' apcupsdFleetTile--' . $modifier : '') . '">'
			. '<span class="apcupsdFleetTileValue">' . html_escape($value) . '</span>'
			. '<span class="apcupsdFleetTileLabel">' . html_escape($label) . '</span>'
			. '</div>';
	}
}

if (!function_exists('apcupsd_fleet_rrd_stats')) {
	/**
	 * Aggregate a reading across every enabled, linked UPS from their RRD files
	 * over the selected timespan: the minimum of the per-UPS minimums, the mean of
	 * the per-UPS averages and the maximum of the per-UPS maximums.
	 *
	 * The result is held in a short-lived per-user session cache keyed by metric,
	 * window and fleet scope, so the separate "Refresh all" POSTs for the Fleet
	 * Readings and Fleet Gauges cards do not each re-read the same RRD files.
	 *
	 * @param string $metric_key A key from apcupsd_dashboard_metrics().
	 * @param mixed  $sites      The Site scope (see apcupsd_fleet_normalize_sites()).
	 *
	 * @return array{min: float|null, avg: float|null, max: float|null}
	 */
	function apcupsd_fleet_rrd_stats(string $metric_key, $sites = []): array {
		static $cache = [];

		[$where, $params] = apcupsd_fleet_scope($sites);

		$site = apcupsd_fleet_sites_param(apcupsd_fleet_normalize_sites($sites));
		$memo = $metric_key . '|' . serialize([$where, $params]);

		if (array_key_exists($memo, $cache)) {
			return $cache[$memo];
		}

		$metrics = apcupsd_dashboard_metrics();

		if (!isset($metrics[$metric_key])) {
			return $cache[$memo] = ['min' => null, 'avg' => null, 'max' => null];
		}

		apcupsd_dashboard_init_timespan();

		$start   = get_current_graph_start();
		$end     = get_current_graph_end();
		$aliases = $metrics[$metric_key]['aliases'];

		// Best-effort cross-request reuse: the Fleet Readings and Fleet Gauges cards
		// refresh as separate POSTs that request the same metrics over the same
		// window, which the request-local static above cannot span. The window is
		// quantized to the minute and the key carries the Site and a fleet-scope
		// count; entries expire quickly so fresh polls still surface. If the session
		// is read-only in this context the write is simply dropped and the value is
		// recomputed.
		$scope = (int) db_fetch_cell_prepared("SELECT COUNT(*)
			FROM apcupsd_ups AS ups
			WHERE ups.enabled = 'on' AND ups.host_id > 0 AND $where",
			$params);

		// The scope condition carries the user's permitted UPSes, so a permission change starts a fresh entry.
		$sig = $metric_key . '|' . (int) floor((int) $start / 60) . '|' . (int) floor((int) $end / 60) . '|' . $site . '|' . $scope . '|' . hash('sha256', serialize([$where, $params]));

		if (isset($_SESSION['apcupsd_fleet_rrd_cache'][$sig]['stats'], $_SESSION['apcupsd_fleet_rrd_cache'][$sig]['expires'])
			&& (int) $_SESSION['apcupsd_fleet_rrd_cache'][$sig]['expires'] > time()) {
			return $cache[$memo] = $_SESSION['apcupsd_fleet_rrd_cache'][$sig]['stats'];
		}

		$hosts = db_fetch_assoc_prepared("SELECT DISTINCT ups.host_id
			FROM apcupsd_ups AS ups
			WHERE ups.enabled = 'on' AND ups.host_id > 0 AND $where",
			$params);

		$mins = $avgs = $maxs = [];

		if (cacti_sizeof($hosts)) {
			foreach ($hosts as $host) {
				list($local_data_id, $ds_name) = apcupsd_dashboard_find_data_source((int) $host['host_id'], $aliases);

				if ($local_data_id <= 0) {
					continue;
				}

				$stats = apcupsd_dashboard_rrd_stats($local_data_id, $ds_name, $start, $end);

				if ($stats['min'] !== null) {
					$mins[] = $stats['min'];
				}

				if ($stats['avg'] !== null) {
					$avgs[] = $stats['avg'];
				}

				if ($stats['max'] !== null) {
					$maxs[] = $stats['max'];
				}
			}
		}

		$result = [
			'min' => cacti_sizeof($mins) ? min($mins) : null,
			'avg' => cacti_sizeof($avgs) ? array_sum($avgs) / count($avgs) : null,
			'max' => cacti_sizeof($maxs) ? max($maxs) : null,
		];

		// Prune expired entries before storing so the cache cannot grow unbounded.
		$kept = [];

		foreach ((array) ($_SESSION['apcupsd_fleet_rrd_cache'] ?? []) as $key => $entry) {
			if (is_array($entry) && (int) ($entry['expires'] ?? 0) > time()) {
				$kept[$key] = $entry;
			}
		}

		$kept[$sig] = ['expires' => time() + 30, 'stats' => $result];
		$_SESSION['apcupsd_fleet_rrd_cache'] = $kept;

		return $cache[$memo] = $result;
	}
}

if (!function_exists('apcupsd_fleet_readings')) {
	/**
	 * The fleet load, battery-charge and runtime aggregates shared by the reading
	 * and gauge cards: min/avg/max pulled from every enabled UPS's RRD files over
	 * the selected timespan, with each metric falling back to its latest-polled
	 * aggregate independently when that metric has no RRD history.
	 *
	 * @param mixed $sites The Site scope (see apcupsd_fleet_normalize_sites()).
	 *
	 * @return array<string, array{min: float|null, avg: float|null, max: float|null}>
	 */
	function apcupsd_fleet_readings($sites = []): array {
		$stats = apcupsd_fleet_stats($sites);

		$num = function($value): ?float {
			return $value !== null && is_numeric($value) ? (float) $value : null;
		};

		// Each metric falls back to its latest-polled aggregate independently, so a
		// metric with RRD history is never blanked just because another metric lacks
		// any.
		$resolve = function(string $metric_key, string $min_col, string $avg_col, string $max_col) use ($stats, $num, $sites): array {
			$rrd = apcupsd_fleet_rrd_stats($metric_key, $sites);

			if ($rrd['avg'] !== null) {
				return $rrd;
			}

			return [
				'min' => $num($stats[$min_col] ?? null),
				'avg' => $num($stats[$avg_col] ?? null),
				'max' => $num($stats[$max_col] ?? null),
			];
		};

		return [
			'load'   => $resolve('load_percent',   'minLoad',   'avgLoad',   'maxLoad'),
			'charge' => $resolve('battery_charge', 'minCharge', 'avgCharge', 'maxCharge'),
			'time'   => $resolve('timeleft',       'minTime',   'avgTime',   'maxTime'),
		];
	}
}

if (!function_exists('apcupsd_fleet_fit')) {
	/**
	 * How many items of a card body fit a row budget. Items are laid out
	 * $per_row to a row, each row costing $row_cost rows of the budget after
	 * $fixed rows of chrome (such as a table header). When they do not all fit,
	 * one row is kept back for the "+N more" line and at least one row of items
	 * is shown.
	 *
	 * @param int $count    The number of items.
	 * @param int $per_row  Items per row.
	 * @param int $row_cost Budget rows one row of items takes.
	 * @param int $limit    The row budget, 0 for no limit.
	 * @param int $fixed    Budget rows taken by everything else.
	 *
	 * @return int The number of items to show.
	 */
	function apcupsd_fleet_fit(int $count, int $per_row, int $row_cost, int $limit, int $fixed = 0): int {
		if ($limit <= 0 || $fixed + (int) ceil($count / $per_row) * $row_cost <= $limit) {
			return $count;
		}

		return min($count, max(1, intdiv($limit - $fixed - 1, $row_cost)) * $per_row);
	}
}

if (!function_exists('apcupsd_fleet_more')) {
	/**
	 * The muted "+N more" line closing a card body cut to a row budget, linking
	 * to the Fleet Dashboard.
	 *
	 * @param int $hidden The number of items left out.
	 *
	 * @return string The line HTML, '' when nothing was left out.
	 */
	function apcupsd_fleet_more(int $hidden): string {
		if ($hidden <= 0) {
			return '';
		}

		return '<p class="apcupsdFleetMore"><a href="apcupsd.php?action=dashboard">' . __esc('+%s more', number_format_i18n($hidden, 0), 'apcupsd') . '</a></p>';
	}
}

if (!function_exists('apcupsd_fleet_card_body')) {
	/**
	 * Render the inner body HTML of a single Fleet Dashboard card. With a row
	 * budget (Intropage panels) the body is cut to fit it: a table, list or bar
	 * row counts as one row, tiles two to a row, gauges two to a row at three
	 * rows each, and captions (the status legend, the power note) are dropped
	 * first; items left out are summed up in one "+N more" line. The Fleet
	 * Dashboard itself renders without a budget.
	 *
	 * @param string $key   The card identifier.
	 * @param mixed  $sites The Site scope (see apcupsd_fleet_normalize_sites()).
	 * @param int    $limit The row budget, 0 for no limit.
	 *
	 * @return string The card body HTML (empty for an unknown key).
	 */
	function apcupsd_fleet_card_body(string $key, $sites = [], int $limit = 0): string {
		$stats = apcupsd_fleet_stats($sites);

		$total    = (int) ($stats['total'] ?? 0);
		$enabled  = (int) ($stats['enabled'] ?? 0);
		$disabled = (int) ($stats['disabled'] ?? 0);
		$online   = (int) ($stats['online'] ?? 0);
		$onbatt   = (int) ($stats['onbatt'] ?? 0);
		$other    = max(0, $enabled - $online - $onbatt);

		$est_count    = (int) ($stats['estCount'] ?? 0);
		$est_watts    = isset($stats['estWatts']) && is_numeric($stats['estWatts']) ? (float) $stats['estWatts'] : null;
		$est_capacity = isset($stats['estCapacity']) && is_numeric($stats['estCapacity']) ? (float) $stats['estCapacity'] : null;

		ob_start();

		switch ($key) {
			case 'overview':
				if ($total === 0) {
					print '<p class="ccEmpty">' . __esc('No UPSes are configured yet.', 'apcupsd') . '</p>';

					break;
				}

				$tiles = [
					apcupsd_fleet_tile(number_format_i18n($total, 0), __('Total', 'apcupsd')),
					apcupsd_fleet_tile(number_format_i18n($online, 0), __('Online', 'apcupsd'), $online > 0 ? 'up' : ''),
					apcupsd_fleet_tile(number_format_i18n($onbatt, 0), __('On Battery', 'apcupsd'), $onbatt > 0 ? 'down' : ''),
					apcupsd_fleet_tile(number_format_i18n($other, 0), __('Other', 'apcupsd'), $other > 0 ? 'rec' : ''),
					apcupsd_fleet_tile(number_format_i18n($disabled, 0), __('Disabled', 'apcupsd')),
				];

				if ($est_count > 0) {
					$tiles[] = apcupsd_fleet_tile(apcupsd_dashboard_format_value($est_watts, ' W'), __('Est. Power', 'apcupsd'));
				}

				$shown = apcupsd_fleet_fit(count($tiles), 2, 1, $limit);

				print '<div class="apcupsdFleetTiles">' . implode('', array_slice($tiles, 0, $shown)) . '</div>';
				print apcupsd_fleet_more(count($tiles) - $shown);

				break;
			case 'status':
				$segments = [
					['count' => $online,   'class' => 'up',   'label' => __('Online', 'apcupsd')],
					['count' => $onbatt,   'class' => 'down', 'label' => __('On Battery', 'apcupsd')],
					['count' => $other,    'class' => 'rec',  'label' => __('Other', 'apcupsd')],
					['count' => $disabled, 'class' => 'dis',  'label' => __('Disabled', 'apcupsd')],
				];

				$bar_total = array_sum(array_column($segments, 'count'));

				if ($bar_total === 0) {
					print '<p class="ccEmpty">' . __esc('No UPSes are configured yet.', 'apcupsd') . '</p>';

					break;
				}

				print '<div class="apcupsdStackBar">';

				foreach ($segments as $segment) {
					if ($segment['count'] > 0) {
						$width = $segment['count'] / $bar_total * 100;
						print '<div class="apcupsdStackSeg apcupsdStackSeg--' . $segment['class'] . '" style="width:' . number_format($width, 2, '.', '') . '%" title="' . html_escape($segment['label'] . ': ' . $segment['count']) . '"></div>';
					}
				}

				print '</div>';

				// The legend wraps to about two rows; the bar's tooltips still carry the counts.
				if ($limit <= 0 || $limit >= 3) {
					print '<div class="apcupsdStackLegend">';

					foreach ($segments as $segment) {
						print '<span><span class="apcupsdStackChip apcupsdStackSeg--' . $segment['class'] . '"></span>' . html_escape($segment['label'] . ' (' . $segment['count'] . ')') . '</span>';
					}

					print '</div>';
				}

				break;
			case 'readings':
				if ($enabled === 0) {
					print '<p class="ccEmpty">' . __esc('No enabled UPSes are reporting readings yet.', 'apcupsd') . '</p>';

					break;
				}

				$readings = apcupsd_fleet_readings($sites);
				$load     = $readings['load'];
				$charge   = $readings['charge'];
				$time     = $readings['time'];

				$max_time   = $time['max'];
				$time_scale = max(30.0, $max_time !== null ? $max_time * 1.1 : 30.0);

				$bullets = [
					apcupsd_dashboard_bullet(__('Load', 'apcupsd'), null, $load['min'], $load['avg'], $load['max'], 100.0, '%', apcupsd_dashboard_metric_severity('load_percent', $load['avg'])),
					apcupsd_dashboard_bullet(__('Battery Charge', 'apcupsd'), null, $charge['min'], $charge['avg'], $charge['max'], 100.0, '%', apcupsd_dashboard_metric_severity('battery_charge', $charge['avg'])),
					apcupsd_dashboard_bullet(__('Time Left', 'apcupsd'), null, $time['min'], $time['avg'], $max_time, $time_scale, ' min', apcupsd_dashboard_metric_severity('timeleft', $time['avg'])),
				];

				$shown = apcupsd_fleet_fit(count($bullets), 1, 1, $limit);

				print implode('', array_slice($bullets, 0, $shown));
				print apcupsd_fleet_more(count($bullets) - $shown);

				break;
			case 'power':
				if ($est_count === 0 || $est_watts === null || $est_capacity === null || $est_capacity <= 0) {
					print '<p class="ccEmpty">' . __esc('Estimated power needs an enabled UPS with a nominal power rating and a load reading.', 'apcupsd') . '</p>';

					break;
				}

				$est_load = $est_watts / $est_capacity * 100;
				$rated    = __('%s of %s rated', apcupsd_dashboard_format_value($est_load, '%'), apcupsd_dashboard_format_value($est_capacity, ' W'), 'apcupsd');

				// The range comes from each UPS's load RRD scaled by its (constant) nominal power,
				// like the Load gauge; without load history the rating is the caption instead.
				apcupsd_dashboard_init_timespan();

				$range = apcupsd_fleet_power_stats(get_current_graph_start(), get_current_graph_end(), $sites);
				$sub   = apcupsd_dashboard_stats_caption($range['min'], $range['avg'], $range['max'], ' W');

				print '<div class="apcupsdGaugeGrid"><div class="apcupsdGaugeCell">'
					. '<span class="apcupsdGaugeCellLabel">' . __esc('Estimated Power', 'apcupsd') . '</span>'
					. apcupsd_dashboard_gauge($est_watts, $range['min'], $range['max'], $est_capacity, apcupsd_dashboard_metric_severity('load_percent', $est_load), apcupsd_dashboard_format_value($est_watts, ' W'), $sub !== '' ? $sub : $rated)
					. '</div></div>';

				// The gauge takes three rows and the note about two.
				if ($limit <= 0 || $limit >= 5) {
					print '<p class="apcupsdDashNote">' . html_escape($sub !== '' ? $rated . '. ' : '') . __esc('Estimated as nominal power x load %, from the latest poll.', 'apcupsd') . ' '
						. html_escape(__('Counted %s of %s enabled UPSes.', number_format_i18n($est_count, 0), number_format_i18n($enabled, 0), 'apcupsd')) . '</p>';
				}

				break;
			case 'gauges':
				if ($enabled === 0) {
					print '<p class="ccEmpty">' . __esc('No enabled UPSes are reporting readings yet.', 'apcupsd') . '</p>';

					break;
				}

				$readings = apcupsd_fleet_readings($sites);

				$gauges = [
					['metric' => 'load_percent',   'label' => __('Load', 'apcupsd'),           'reading' => $readings['load'],   'unit' => '%',    'scale' => 100.0],
					['metric' => 'battery_charge', 'label' => __('Battery Charge', 'apcupsd'), 'reading' => $readings['charge'], 'unit' => '%',    'scale' => 100.0],
					['metric' => 'timeleft',       'label' => __('Time Left', 'apcupsd'),      'reading' => $readings['time'],   'unit' => ' min', 'scale' => max(30.0, $readings['time']['max'] !== null ? $readings['time']['max'] * 1.1 : 30.0)],
				];

				$shown = apcupsd_fleet_fit(count($gauges), 2, 3, $limit);

				print '<div class="apcupsdGaugeGrid">';

				foreach (array_slice($gauges, 0, $shown) as $gauge) {
					$reading = $gauge['reading'];
					$center  = apcupsd_dashboard_format_value($reading['avg'], $gauge['unit']);

					$sub = apcupsd_dashboard_stats_caption($reading['min'], null, $reading['max'], $gauge['unit']);

					$severity = apcupsd_dashboard_metric_severity($gauge['metric'], $reading['avg']);

					print '<div class="apcupsdGaugeCell">'
						. '<span class="apcupsdGaugeCellLabel">' . html_escape($gauge['label']) . '</span>'
						. apcupsd_dashboard_gauge($reading['avg'], $reading['min'], $reading['max'], $gauge['scale'], $severity, $center, $sub)
						. '</div>';
				}

				print '</div>';
				print apcupsd_fleet_more(count($gauges) - $shown);

				break;
			case 'upses':
				[$scope, $params] = apcupsd_fleet_scope($sites);

				// Under a row budget the header takes a row and the total row goes before any
				// UPS does; the UPS count comes from the scoped aggregate, so only the UPSes
				// shown are fetched.
				$count = $total;
				$shown = apcupsd_fleet_fit($count, 1, 1, $limit, 1);

				$upses = db_fetch_assoc_prepared("SELECT ups.id, ups.name, ups.host_id, ups.enabled, ups.last_updated,
					stats.ups_status, stats.ups_load_percent, stats.ups_battery_charge, stats.ups_timeleft, stats.ups_nominal_power
					FROM apcupsd_ups AS ups
					LEFT JOIN apcupsd_ups_stats AS stats
						ON stats.ups_id = ups.id
					WHERE $scope
					ORDER BY ups.name" . ($limit > 0 ? ' LIMIT ' . (int) max(1, $shown) : ''),
					$params);

				if ($limit <= 0) {
					$count = cacti_sizeof($upses);
					$shown = $count;
				}

				// Sortable headers follow the HMIB dashboards: js/apcupsd_dashboard.js sorts
				// the rows client-side, numeric columns (data-sort="num") by the cell's
				// data-sort-value and the rest by their text. $align is '', 'right' or 'center'.
				$th = function(string $label, bool $numeric = false, string $align = '') {
					$classes = ['apcupsdDashSortable'];

					if ($align === 'right') {
						$classes[] = 'apcupsdDashNum';
					} elseif ($align === 'center') {
						$classes[] = 'apcupsdDashCenter';
					}

					return '<th class="' . implode(' ', $classes) . '"' . ($numeric ? ' data-sort="num"' : '') . '>' . html_escape($label) . '</th>';
				};

				$sort_num = function($value): string {
					return $value !== null && is_numeric($value) ? (string) (float) $value : '';
				};

				print '<table class="apcupsdDashTable"><thead><tr>'
					. '<th></th>'
					. $th(__('UPS', 'apcupsd'))
					. $th(__('Status', 'apcupsd'), false, 'center')
					. $th(__('Load', 'apcupsd'), true, 'right')
					. $th(__('Charge', 'apcupsd'), true, 'right')
					. $th(__('Time Left', 'apcupsd'), true, 'right')
					. $th(__('Est. Power', 'apcupsd'), true, 'right')
					. $th(__('Last Updated', 'apcupsd'), false, 'right')
					. '</tr></thead><tbody>';

				$show_total = $est_count > 0 && ($limit <= 0 || 2 + $shown + ($shown < $count ? 1 : 0) <= $limit);

				if (cacti_sizeof($upses)) {
					foreach (array_slice($upses, 0, $shown) as $ups) {
						$id   = (int) $ups['id'];
						$view = 'apcupsd.php?action=view&id=' . $id;
						$load   = isset($ups['ups_load_percent']) && is_numeric($ups['ups_load_percent']) ? number_format_i18n((float) $ups['ups_load_percent'], 0) . '%' : __('N/A', 'apcupsd');
						$charge = isset($ups['ups_battery_charge']) && is_numeric($ups['ups_battery_charge']) ? number_format_i18n((float) $ups['ups_battery_charge'], 0) . '%' : __('N/A', 'apcupsd');
						$time   = isset($ups['ups_timeleft']) && is_numeric($ups['ups_timeleft']) ? number_format_i18n((float) $ups['ups_timeleft'], 0) . ' ' . __('min', 'apcupsd') : __('N/A', 'apcupsd');

						// A disabled UPS is not being polled, so its last reading is not an estimate,
						// and a slave's draw is already counted in its master's power.
						$watts = ($ups['enabled'] ?? '') === 'on' && !apcupsd_is_slave_status($ups['ups_status'] ?? null) ? apcupsd_estimate_watts($ups['ups_nominal_power'] ?? null, $ups['ups_load_percent'] ?? null) : null;

						print '<tr>'
							. '<td><a class="apcupsdDashGlyph" href="' . html_escape($view) . '" title="' . __esc('Open UPS Dashboard', 'apcupsd') . '"><i class="fas fa-tachometer-alt" aria-hidden="true"></i></a></td>'
							. '<td><a href="' . html_escape($view) . '">' . html_escape($ups['name']) . '</a></td>'
							. '<td class="apcupsdDashCenter">' . apcupsd_dashboard_status_pill((string) ($ups['ups_status'] ?? '')) . '</td>'
							. '<td class="apcupsdDashNum" data-sort-value="' . $sort_num($ups['ups_load_percent'] ?? null) . '">' . html_escape($load) . '</td>'
							. '<td class="apcupsdDashNum" data-sort-value="' . $sort_num($ups['ups_battery_charge'] ?? null) . '">' . html_escape($charge) . '</td>'
							. '<td class="apcupsdDashNum" data-sort-value="' . $sort_num($ups['ups_timeleft'] ?? null) . '">' . html_escape($time) . '</td>'
							. '<td class="apcupsdDashNum" data-sort-value="' . $sort_num($watts) . '">' . html_escape(apcupsd_dashboard_format_value($watts, ' W')) . '</td>'
							. '<td class="apcupsdDashNum">' . html_escape((string) ($ups['last_updated'] ?? '')) . '</td>'
							. '</tr>';
					}
				} else {
					print '<tr class="apcupsdDashEmptyRow"><td colspan="8" class="ccEmpty">' . __esc('No UPSes are configured yet.', 'apcupsd') . '</td></tr>';
				}

				print '</tbody>';

				if ($show_total) {
					print '<tfoot><tr class="apcupsdDashTotalRow">'
						. '<td></td>'
						. '<td colspan="5">' . __esc('Fleet Total', 'apcupsd') . '</td>'
						. '<td class="apcupsdDashNum">' . html_escape(apcupsd_dashboard_format_value($est_watts, ' W')) . '</td>'
						. '<td></td>'
						. '</tr></tfoot>';
				}

				print '</table>';
				print apcupsd_fleet_more($count - $shown);

				break;
		}

		return (string) ob_get_clean();
	}
}

if (!function_exists('apcupsd_fleet_render_card')) {
	/**
	 * Render a complete Fleet Dashboard card.
	 *
	 * @param string $key      The card identifier.
	 * @param bool   $expanded Whether the card opens expanded.
	 * @param mixed  $sites    The Site scope (see apcupsd_fleet_normalize_sites()).
	 *
	 * @return string The card HTML, or '' for an unknown key.
	 */
	function apcupsd_fleet_render_card(string $key, bool $expanded = false, $sites = []): string {
		$meta = apcupsd_fleet_card_meta();

		if (!isset($meta[$key])) {
			return '';
		}

		$def   = $meta[$key];
		$state = '';

		if ($key === 'status') {
			$stats = apcupsd_fleet_stats($sites);

			if ((int) ($stats['onbatt'] ?? 0) > 0) {
				$state = 'down';
			}
		}

		return apcupsd_dashboard_card_chrome($key, (string) $def['title'], (int) $def['span'], (bool) $def['expandable'], $expanded, $state, apcupsd_fleet_card_body($key, $sites));
	}
}

if (!function_exists('apcupsd_fleet_layout')) {
	/**
	 * The current user's Fleet Dashboard layout (card order + expanded state).
	 * With no saved layout every card is present in the default order.
	 *
	 * @return array{order: string[], expanded: array<string, bool>}
	 */
	function apcupsd_fleet_layout(): array {
		$available = apcupsd_fleet_available_cards();
		$saved     = json_decode((string) read_user_setting('apcupsd_summary_layout', '', true), true);

		if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
			return ['order' => $available, 'expanded' => []];
		}

		$order = [];

		foreach ($saved['order'] as $key) {
			if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
				$order[] = $key;
			}
		}

		$expanded = [];

		if (isset($saved['expanded']) && is_array($saved['expanded'])) {
			foreach ($saved['expanded'] as $key => $on) {
				if ($on && in_array($key, $available, true)) {
					$expanded[(string) $key] = true;
				}
			}
		}

		return ['order' => $order, 'expanded' => $expanded];
	}
}

if (!function_exists('apcupsd_fleet_layout_save')) {
	/**
	 * Persist the posted Fleet Dashboard layout for the current user, validated
	 * to the known fleet cards.
	 *
	 * @return string A JSON status document.
	 */
	function apcupsd_fleet_layout_save(): string {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
			return (string) json_encode(['error' => __('Invalid request. Please try again.', 'apcupsd')]);
		}

		$available = apcupsd_fleet_available_cards();
		$posted    = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

		$order    = [];
		$expanded = [];

		if (is_array($posted)) {
			if (isset($posted['order']) && is_array($posted['order'])) {
				foreach ($posted['order'] as $key) {
					if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
						$order[] = $key;
					}
				}
			}

			if (isset($posted['expanded']) && is_array($posted['expanded'])) {
				foreach ($posted['expanded'] as $key => $on) {
					if ($on && is_string($key) && in_array($key, $available, true)) {
						$expanded[$key] = true;
					}
				}
			}
		}

		set_user_setting('apcupsd_summary_layout', json_encode(['order' => $order, 'expanded' => $expanded]));

		return (string) json_encode(['ok' => true]);
	}
}

if (!function_exists('apcupsd_fleet_refresh_save')) {
	/**
	 * Persist the posted Fleet Dashboard auto-refresh interval for the current
	 * user. Accepts only a CSRF-validated POST carrying an offered value.
	 *
	 * @return string A JSON status document.
	 *
	 * @global array $page_refresh_interval Cacti's allowed refresh intervals.
	 */
	function apcupsd_fleet_refresh_save(): string {
		global $page_refresh_interval;

		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
			return (string) json_encode(['error' => __('Invalid request. Please try again.', 'apcupsd')]);
		}

		$posted    = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';
		$intervals = (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) ? $page_refresh_interval : [30 => '', 60 => '', 300 => ''];
		$allowed   = array_map('intval', array_keys($intervals));
		$allowed[] = 0;

		if (!preg_match('/^[0-9]+$/', $posted) || !in_array((int) $posted, $allowed, true)) {
			return (string) json_encode(['error' => __('Invalid refresh interval.', 'apcupsd')]);
		}

		set_user_setting('apcupsd_summary_refresh', (int) $posted);

		return (string) json_encode(['ok' => true]);
	}
}

if (!function_exists('apcupsd_fleet_card_ajax')) {
	/**
	 * AJAX: render a single Fleet Dashboard card.
	 *
	 * @return string A JSON document with the card key and rendered HTML.
	 */
	function apcupsd_fleet_card_ajax(): string {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
			return (string) json_encode(['error' => __('Invalid request. Please try again.', 'apcupsd')]);
		}

		$key = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

		if (!in_array($key, apcupsd_fleet_available_cards(), true)) {
			return (string) json_encode(['error' => __('Unknown card.', 'apcupsd')]);
		}

		$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

		return (string) json_encode(['card' => $key, 'html' => apcupsd_fleet_render_card($key, $expanded, apcupsd_fleet_resolve_site())]);
	}
}

if (!function_exists('apcupsd_fleet_dashboard')) {
	/**
	 * Render the high-level Fleet Dashboard: a draggable grid of overview, status
	 * distribution, fleet min/avg/max reading bullets and a UPSes table whose
	 * rows drill down into each UPS's per-UPS Dashboard. Card order, expanded
	 * state and the auto-refresh interval persist per user, as does the Site the
	 * dashboard is scoped to. Called from apcupsd.php's dispatcher when
	 * action=dashboard.
	 *
	 * @return void
	 *
	 * @global array $config                Cacti global configuration array.
	 * @global array $page_refresh_interval Cacti's standard refresh-interval list.
	 */
	function apcupsd_fleet_dashboard(): void {
		global $config, $page_refresh_interval;

		apcupsd_dashboard_print_css();
		apcupsd_dashboard_tabs('dashboard');

		apcupsd_dashboard_init_timespan();

		$sites           = apcupsd_fleet_resolve_site();
		$site_param      = apcupsd_fleet_sites_param($sites);
		$current_refresh = (int) read_user_setting('apcupsd_summary_refresh', 0);
		$refresh_page    = $config['url_path'] . 'plugins/apcupsd/apcupsd.php?action=dashboard&site=' . $site_param . '&header=false';

		// The dashboard script goes first: when Cacti loads this page through ajax the
		// scripts run in order, and the refresh script below needs its functions.
		// @codeCoverageIgnoreStart -- bundled copy loads only on cores lacking it.
		if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
			print '<script type="text/javascript" ' . plugin_apcupsd_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/apcupsd/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/apcupsd/js/cards.js') . '"></script>';
		}
		// @codeCoverageIgnoreEnd
		print '<script type="text/javascript" ' . plugin_apcupsd_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/apcupsd/js/apcupsd_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/apcupsd/js/apcupsd_dashboard.js') . '"></script>';

		apcupsd_dashboard_print_refresh($current_refresh, $refresh_page);

		$meta   = apcupsd_fleet_card_meta();
		$layout = apcupsd_fleet_layout();
		$absent = array_values(array_diff(apcupsd_fleet_available_cards(), $layout['order']));

		if (empty($page_refresh_interval) || !is_array($page_refresh_interval)) {
			$page_refresh_interval = [0 => __('No Refresh', 'apcupsd'), 30 => __('30 Seconds', 'apcupsd'), 60 => __('1 Minute', 'apcupsd'), 300 => __('5 Minutes', 'apcupsd')];
		}

		print '<div class="ccToolbar">';

		print apcupsd_fleet_site_filter($sites);

		print '<label class="ccToolbarLabel" for="apcupsd_dashboard_timespan">' . __esc('Timespan', 'apcupsd') . '</label>';
		print '<select id="apcupsd_dashboard_timespan" class="apcupsdDashTimespan">';

		global $graph_timespans;
		$timespans = is_array($graph_timespans) ? $graph_timespans : [];

		$current_span = isset($_SESSION['sess_current_timespan']) ? (int) $_SESSION['sess_current_timespan'] : 0;

		foreach ($timespans as $key => $display_text) {
			print '<option value="' . (int) $key . '"' . ($current_span === (int) $key ? ' selected' : '') . '>' . html_escape($display_text) . '</option>';
		}

		print '</select>';

		print '<label class="ccToolbarLabel" for="apcupsd_dashboard_add">' . __esc('Add card', 'apcupsd') . '</label>';
		print '<select id="apcupsd_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'apcupsd') . '</option>';

		foreach ($absent as $key) {
			print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
		}

		print '</select>';

		print '<div class="ccRefresh">';
		print '<label class="ccToolbarLabel" for="apcupsd_dashboard_refresh">' . __esc('Refresh', 'apcupsd') . '</label>';
		print '<select id="apcupsd_dashboard_refresh" class="ccRefreshInterval">';
		print '<option value="0"' . ($current_refresh == 0 ? ' selected' : '') . '>' . __esc('No Refresh', 'apcupsd') . '</option>';

		foreach ($page_refresh_interval as $seconds => $display_text) {
			if ((int) $seconds === 0) {
				continue;
			}

			print '<option value="' . (int) $seconds . '"' . ($current_refresh == $seconds ? ' selected' : '') . '>' . html_escape($display_text) . '</option>';
		}

		print '</select>';
		print '<button type="button" id="apcupsd_dashboard_refresh_now" class="ccTool apcupsdDashRefreshNow" aria-label="' . __esc('Refresh', 'apcupsd') . '" title="' . __esc('Refresh', 'apcupsd') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
		print '</div>';
		print '<span class="apcupsdDashSaveStatus" role="status" aria-live="polite" hidden></span>';
		print '</div>';

		print '<div id="apcupsd_dashboard" class="ccGrid"'
			. ' data-card-action="summary_card" data-layout-action="summary_layout" data-refresh-action="summary_refresh"'
			. ' data-scope-param="site" data-scope="' . $site_param . '"'
			. ' data-refresh-page="' . html_escape($refresh_page) . '"'
			. ' data-core-timer="' . html_escape((string) json_encode(apcupsd_dashboard_core_timer())) . '"'
			. ' data-reload="' . html_escape('apcupsd.php?action=dashboard&site=' . $site_param) . '">';

		foreach ($layout['order'] as $key) {
			print apcupsd_fleet_render_card($key, !empty($layout['expanded'][$key]), $sites);
		}

		print '</div>';

		print '<div id="apcupsd_dashboard_dialog" class="apcupsdDashDialog" style="display:none"></div>';

		$catalog = [];

		foreach (apcupsd_fleet_available_cards() as $key) {
			$catalog[$key] = $meta[$key]['title'];
		}

		// JSON_HEX_* prevents a card title from breaking out of the inline <script>.
		print '<script type="text/javascript" ' . plugin_apcupsd_csp_nonce() . '>var apcupsdDashCatalog = ' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initApcupsdDashboard();</script>';
	}
}

