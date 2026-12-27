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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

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
