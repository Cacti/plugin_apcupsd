<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Renders the Fleet Dashboard page against a throwaway Cacti tree (an empty
 * lib/timespan_settings.php and the plugin's dashboard script), so the Site
 * picker and the Site-scoped grid can be checked without a live Cacti.
 */

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = '', $force = false) {
		return $GLOBALS['__user_settings'][$name] ?? $default;
	}
}

if (!function_exists('set_user_setting')) {
	function set_user_setting($name, $value) {
		$GLOBALS['__user_settings'][$name] = $value;
	}
}

if (!function_exists('get_md5_include_css')) {
	function get_md5_include_css($path) {
		return '';
	}
}

if (!function_exists('get_selected_theme')) {
	function get_selected_theme() {
		return $GLOBALS['__test_theme'] ?? 'modern';
	}
}

if (!function_exists('number_format_i18n')) {
	function number_format_i18n($number, $decimals = 0) {
		return number_format((float) $number, (int) $decimals, '.', ',');
	}
}

require_once __DIR__ . '/../../setup.php';
require_once __DIR__ . '/../../includes/dashboard.php';

describe('Fleet Dashboard page', function () {
	beforeEach(function () {
		$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'apcupsd-fleet-render';

		foreach (['lib', 'include/js', 'plugins/apcupsd/js'] as $dir) {
			if (!is_dir($root . '/' . $dir)) {
				mkdir($root . '/' . $dir, 0777, true);
			}
		}

		file_put_contents($root . '/lib/timespan_settings.php', "<?php\n");
		file_put_contents($root . '/include/js/cards.js', '');
		file_put_contents($root . '/plugins/apcupsd/js/apcupsd_dashboard.js', '');

		$GLOBALS['__test_base_path']     = $GLOBALS['config']['base_path'];
		$GLOBALS['config']['base_path']  = $root;
		$GLOBALS['__user_settings']      = [];
		$GLOBALS['__test_request']       = ['site' => '3'];

		apcupsd_test_reset_db_mocks();
		apcupsd_test_mock_db('db_fetch_assoc', 'LEFT JOIN sites AS s', [
			['site_id' => 0, 'name' => null],
			['site_id' => 3, 'name' => 'Datacenter'],
		]);
	});

	afterEach(function () {
		$GLOBALS['config']['base_path'] = $GLOBALS['__test_base_path'];
		$GLOBALS['__test_request']      = [];
		$GLOBALS['__user_settings']     = [];

		apcupsd_test_reset_db_mocks();
	});

	it('offers the Site picker with the chosen Site selected and scopes the grid to it', function () {
		$seen = [];

		apcupsd_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$seen) {
			if (strpos($sql, 'FROM apcupsd_ups AS ups') !== false) {
				$seen[] = $params;
			}

			return false;
		}, []);

		ob_start();
		apcupsd_fleet_dashboard();
		$html = (string) ob_get_clean();

		expect($html)->toContain('<select id="apcupsd_dashboard_site" class="apcupsdDashSite">');
		expect($html)->toContain('<option value="-1">All Sites</option>');
		expect($html)->toContain('<option value="3" selected>Datacenter</option>');
		expect($html)->toContain('<option value="0">No Site</option>');
		expect($html)->toContain('data-scope-param="site" data-scope="3"');
		expect($html)->toContain('data-reload="apcupsd.php?action=dashboard&amp;site=3"');
		expect($html)->toContain('data-card="upses"');
		expect($html)->toContain('href=\'apcupsd.php?action=dashboard\'');
		expect($GLOBALS['__user_settings']['apcupsd_fleet_site'])->toBe(3);
	});
});
