<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for apcupsd_config_arrays() in setup.php - wires up the
 * plugin's menu entry (it also calls apcupsd_check_upgrade() internally,
 * so the same library_path stub trick used for that function applies
 * here too).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	if (!function_exists('auth_augment_roles')) {
		function auth_augment_roles($role, $files) {
			$GLOBALS['__test_augmented_roles'][] = array($role, $files);
		}
	}

	if (!function_exists('api_user_realm_auth')) {
		function api_user_realm_auth($file) {
			return !empty($GLOBALS['__test_realm_allowed']);
		}
	}

	if (!function_exists('get_selected_theme')) {
		function get_selected_theme() {
			return $GLOBALS['__test_theme'] ?? 'modern';
		}
	}

	if (!function_exists('get_classic_tabimage')) {
		function get_classic_tabimage($text, $down = false) {
			return 'tab:' . $text . ($down ? ':down' : '');
		}
	}

	$stubLibraryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'apcupsd-test-lib-stub';

	if (!is_dir($stubLibraryPath)) {
		mkdir($stubLibraryPath, 0777, true);
	}

	file_put_contents($stubLibraryPath . '/database.php', "<?php\n");
	file_put_contents($stubLibraryPath . '/functions.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stubLibraryPath;
});

beforeEach(function () {
	$GLOBALS['menu'] = array();
	apcupsd_test_reset_db_mocks();
	$_SERVER['PHP_SELF'] = '/graphs.php';
});

it('registers the UPSes menu entry under Management', function () {
	global $menu;

	apcupsd_config_arrays();

	expect($menu)->toHaveKey('Management');
	expect($menu['Management'])->toBe(array(
		'plugins/apcupsd/upses.php' => 'UPSes',
	));
});

it('gives Normal Users the dashboards and System Administrators UPS management', function () {
	$GLOBALS['__test_augmented_roles'] = array();

	apcupsd_config_arrays();

	expect($GLOBALS['__test_augmented_roles'])->toBe(array(
		array('Normal User', array('apcupsd.php')),
		array('System Administration', array('upses.php')),
	));
});

describe('APC UPS top tab', function () {
	beforeEach(function () {
		$GLOBALS['__test_realm_allowed'] = true;
		$GLOBALS['__test_theme']         = 'modern';
		$_SERVER['REQUEST_URI']          = '/cacti/graph_view.php';
	});

	afterEach(function () {
		unset($GLOBALS['__test_realm_allowed'], $GLOBALS['__test_theme']);
	});

	it('prints nothing for users without the dashboard realm', function () {
		$GLOBALS['__test_realm_allowed'] = false;

		ob_start();
		apcupsd_show_tab();

		expect((string) ob_get_clean())->toBe('');
	});

	it('links the Fleet Dashboard with an id, href and alt that modern themes turn into a text tab', function () {
		ob_start();
		apcupsd_show_tab();

		expect((string) ob_get_clean())->toBe('<a id="apcupsd" href="/cacti/plugins/apcupsd/apcupsd.php"><img src="" alt="APC UPS"></a>');
	});

	it('uses the generated classic tab image, down while on the dashboards', function () {
		$GLOBALS['__test_theme'] = 'classic';
		$_SERVER['REQUEST_URI']  = '/cacti/plugins/apcupsd/apcupsd.php?action=dashboard';

		ob_start();
		apcupsd_show_tab();

		expect((string) ob_get_clean())->toContain('<img src="tab:APC UPS:down" alt="APC UPS">');
	});
});
