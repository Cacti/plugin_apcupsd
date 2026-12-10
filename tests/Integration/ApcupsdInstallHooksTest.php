<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Integration coverage for plugin_apcupsd_install(): verifies every hook
 * and the realm the plugin depends on at runtime are actually registered,
 * together with the tables it needs, in a single end-to-end pass.
 *
 * apcupsd_setup_table() include_once()s Cacti core's database.php via
 * $config['library_path'], so that is pointed at a throwaway empty stub
 * file for the duration of this test.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	$stubLibraryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'apcupsd-test-lib-stub';

	if (!is_dir($stubLibraryPath)) {
		mkdir($stubLibraryPath, 0777, true);
	}

	file_put_contents($stubLibraryPath . '/database.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stubLibraryPath;
});

beforeEach(function () {
	$GLOBALS['__test_registered_hooks']  = array();
	$GLOBALS['__test_registered_realms'] = array();
	$GLOBALS['__test_db_calls']          = array();
});

it('registers every hook apcupsd depends on, its realm, and provisions its tables', function () {
	plugin_apcupsd_install();

	$hooks = array();
	foreach ($GLOBALS['__test_registered_hooks'] as $registered) {
		$hooks[$registered['hook']] = $registered;
	}

	foreach (array('config_arrays', 'config_settings', 'poller_bottom', 'draw_navigation_text', 'replicate_out') as $expected) {
		expect($hooks)->toHaveKey($expected);
		expect($hooks[$expected]['name'])->toBe('apcupsd');
		expect($hooks[$expected]['file'])->toBe('setup.php');
	}

	foreach (array('top_header_tabs', 'top_graph_header_tabs') as $expected) {
		expect($hooks)->toHaveKey($expected);
		expect($hooks[$expected]['function'])->toBe('apcupsd_show_tab');
	}

	expect(array_column($GLOBALS['__test_registered_realms'], 'file'))->toBe(array('upses.php', 'apcupsd.php'));

	// Core's admin flag would also grant the realm to whoever's request ran the upgrade.
	expect($GLOBALS['__test_registered_realms'][1]['enabled'])->toBe(0);

	$sql = implode("\n", array_column($GLOBALS['__test_db_calls'], 'sql'));

	expect($sql)->toContain('apcupsd_ups');
	expect($sql)->toContain('apcupsd_ups_stats');
});

it('grants the new dashboard realm to the administrator account and everyone who could manage UPSes', function () {
	apcupsd_test_reset_db_mocks();
	apcupsd_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		return strpos($sql, 'FROM plugin_realms') !== false && $params === array('apcupsd', 'upses.php');
	}, 7);
	apcupsd_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		return strpos($sql, 'FROM plugin_realms') !== false && $params === array('apcupsd', 'apcupsd.php');
	}, function () {
		// Not registered yet on the first lookup, registered on the second.
		static $calls = 0;

		return $calls++ === 0 ? 0 : 9;
	});
	$GLOBALS['__test_table_exists']['user_auth_group_realm'] = true;
	$GLOBALS['__test_config_options']['admin_user']          = '1';

	apcupsd_setup_viewer_realm();

	$grants = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'INSERT IGNORE INTO user_auth') !== false;
	}));

	expect($grants)->toHaveCount(3);
	expect($grants[0]['sql'])->toContain('VALUES (?, ?)');
	expect($grants[0]['params'])->toBe(array(109, 1));
	expect($grants[1]['sql'])->toContain('user_auth_realm');
	expect($grants[1]['params'])->toBe(array(109, 107));
	expect($grants[2]['sql'])->toContain('user_auth_group_realm');

	unset($GLOBALS['__test_table_exists']['user_auth_group_realm'], $GLOBALS['__test_config_options']['admin_user']);
	apcupsd_test_reset_db_mocks();
});

it('leaves an already registered dashboard realm\'s grants alone', function () {
	apcupsd_test_reset_db_mocks();
	apcupsd_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_realms', 9);

	apcupsd_setup_viewer_realm();

	$grants = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'INSERT IGNORE INTO user_auth') !== false;
	});

	expect($grants)->toHaveCount(0);

	apcupsd_test_reset_db_mocks();
});
