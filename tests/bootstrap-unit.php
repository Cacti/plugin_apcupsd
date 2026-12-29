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
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Test bootstrap.
 *
 * Apcupsd's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a database or a network: each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe default.
 *
 * The CI workflow checks out a pinned Cacti release next to this plugin so
 * Pest runs against Cacti's own Composer-managed vendor tree (Pest/PHPUnit)
 * instead of a vendor tree local to this plugin. The version check below
 * makes sure that checkout actually matches what tests/.cacti-version
 * expects before any plugin source is loaded.
 */

$cacti_root = dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

if (!is_readable($autoload)) {
	throw new RuntimeException("Cacti Composer autoloader is not readable: $autoload");
}

if (!is_readable($version)) {
	throw new RuntimeException("Cacti version file is not readable: $version");
}

if (!is_readable($expected)) {
	throw new RuntimeException("Expected Cacti version file is not readable: $expected");
}

$cacti_version    = trim((string) file_get_contents($version));
$expected_version = trim((string) file_get_contents($expected));

if ($cacti_version === '') {
	throw new RuntimeException("Cacti version file is empty: $version");
}

if ($expected_version === '') {
	throw new RuntimeException("Expected Cacti version file is empty: $expected");
}

// The CI workflow tracks a moving branch (1.2.x or develop) rather than a pinned release, so any actual version is accepted.
if (!in_array($expected_version, array('1.2.x', 'develop'), true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * apcupsd's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
	'is_web'          => false,
);

$GLOBALS['debug']            = false;
$GLOBALS['__test_db_calls']  = array();
$GLOBALS['__test_db_fixtures'] = array();

if (!function_exists('apcupsd_test_mock_db')) {
	function apcupsd_test_mock_db($fn, $match, $result) {
		$GLOBALS['__test_db_fixtures'][] = array('fn' => $fn, 'match' => $match, 'result' => $result);
	}
}

if (!function_exists('apcupsd_test_reset_db_mocks')) {
	function apcupsd_test_reset_db_mocks() {
		$GLOBALS['__test_db_fixtures'] = array();
	}
}

if (!function_exists('apcupsd_test_db_result')) {
	function apcupsd_test_db_result($fn, $sql, $params, $default) {
		foreach (array_reverse($GLOBALS['__test_db_fixtures']) as $fixture) {
			if ($fixture['fn'] !== $fn) {
				continue;
			}

			$match = $fixture['match'];

			if (is_callable($match)) {
				if (!$match($sql, $params)) {
					continue;
				}
			} elseif (strpos($sql, $match) === false) {
				continue;
			}

			$result = $fixture['result'];

			return is_callable($result) ? $result($sql, $params) : $result;
		}

		return $default;
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute', 'sql' => $sql, 'params' => array());

		return true;
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array(), $log = true, $db_conn = false, $execute_name = 'Exec', $default_value = true, $return_func = 'no_return_function', $return_params = array(), $redact = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute_prepared', 'sql' => $sql, 'params' => $params);

		return apcupsd_test_db_result('db_execute_prepared', $sql, $params, true);
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql) {
		return apcupsd_test_db_result('db_fetch_assoc', $sql, array(), array());
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		return apcupsd_test_db_result('db_fetch_assoc_prepared', $sql, $params, array());
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql) {
		return apcupsd_test_db_result('db_fetch_row', $sql, array(), array());
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		return apcupsd_test_db_result('db_fetch_row_prepared', $sql, $params, array());
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql) {
		return apcupsd_test_db_result('db_fetch_cell', $sql, array(), '');
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
		return apcupsd_test_db_result('db_fetch_cell_prepared', $sql, $params, '');
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists($table, $index) {
		return false;
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column) {
		return false;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'api_plugin_db_table_create', 'plugin' => $plugin, 'table' => $table, 'data' => $data, 'sql' => $table);

		return true;
	}
}

if (!function_exists('db_table_create')) {
	function db_table_create($table, $data, $log = true, $db_conn = false) {
		$GLOBALS['__test_db_calls'][] = ['fn' => 'db_table_create', 'table' => $table, 'data' => $data, 'sql' => $table];

		return true;
	}
}

if (!function_exists('db_update_table')) {
	function db_update_table($table, $data, $removecolumns = false, $log = true, $db_conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_update_table', 'table' => $table, 'data' => $data, 'sql' => $table);

		return $GLOBALS['__test_db_update_table_result'] ?? true;
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table, $log = true, $db_conn = false) {
		return $GLOBALS['__test_table_exists'][$table] ?? false;
	}
}

$GLOBALS['__test_registered_hooks'] = array();

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $subtype = '') {
		$GLOBALS['__test_registered_hooks'][] = array(
			'name'     => $plugin,
			'hook'     => $hook,
			'function' => $function,
			'file'     => $file,
		);

		return true;
	}
}

$GLOBALS['__test_registered_realms'] = array();

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($name, $file, $description, $enabled) {
		$GLOBALS['__test_registered_realms'][] = array(
			'name'        => $name,
			'file'        => $file,
			'description' => $description,
			'enabled'     => $enabled,
		);

		return true;
	}
}

if (!function_exists('api_plugin_is_enabled')) {
	function api_plugin_is_enabled($plugin) {
		return true;
	}
}

$GLOBALS['__test_enabled_hooks_calls'] = array();

if (!function_exists('api_plugin_enable_hooks')) {
	function api_plugin_enable_hooks($plugin) {
		$GLOBALS['__test_enabled_hooks_calls'][] = $plugin;

		return true;
	}
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return isset($GLOBALS['__test_request'][$name]);
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return isset($GLOBALS['__test_config_options'][$name]) ? $GLOBALS['__test_config_options'][$name] : '';
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
		$GLOBALS['__test_set_config_calls'][] = array($name, $value);
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars((string) $string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__')) {
	// Mirrors Cacti's __(): with more than the text it formats at once, and the trailing text domain is
	// just one more sprintf argument. A placeholder with too few values therefore throws, as it does in Cacti.
	function __($text, ...$args) {
		if ($args === [] || preg_match('/%(?!%)[-+0-9.\']*[bcdeEfFgGosuxX]/', (string) $text) !== 1) {
			return $text;
		}

		return str_replace('%%', '%', sprintf($text, ...$args));
	}
}

if (!function_exists('__esc')) {
	function __esc($text, ...$args) {
		return htmlspecialchars((string) __($text, ...$args), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$args = func_get_args();
		$GLOBALS["__test_cacti_log"][] = isset($args[0]) ? (string) $args[0] : "";
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

/*
 * Realm checks by file. A file listed in $GLOBALS['__test_realm_auth'] gets
 * that answer; otherwise $GLOBALS['__test_realm_allowed'] decides, and unset
 * allows.
 */
if (!function_exists('api_user_realm_auth')) {
	function api_user_realm_auth($filename = '') {
		if (isset($GLOBALS['__test_realm_auth'][$filename])) {
			return $GLOBALS['__test_realm_auth'][$filename];
		}

		return !array_key_exists('__test_realm_allowed', $GLOBALS) || !empty($GLOBALS['__test_realm_allowed']);
	}
}

// Device permissions: the ids in $GLOBALS['__test_allowed_devices'], or every device when unset.
if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device_id, $user_id = 0) {
		return !isset($GLOBALS['__test_allowed_devices']) || in_array((int) $device_id, $GLOBALS['__test_allowed_devices'], true);
	}
}

// Bulk device permissions over an 'h.id IN (...)' condition, each call recorded in $GLOBALS['__test_allowed_devices_calls'].
if (!function_exists('get_allowed_devices')) {
	function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0, $device_id = 0) {
		$GLOBALS['__test_allowed_devices_calls'][] = $sql_where;

		preg_match_all('/\\d+/', $sql_where, $ids);

		$rows = [];

		foreach ($ids[0] as $id) {
			if (is_device_allowed((int) $id)) {
				$rows[] = ['id' => $id];
			}
		}

		$total_rows = count($rows);

		return $rows;
	}
}

// RRD fetches: the series in $GLOBALS['__rrd_data'][local_data_id][cf], each call recorded in $GLOBALS['__rrd_calls'].
if (!function_exists('rrdtool_function_fetch')) {
	function rrdtool_function_fetch($local_data_id, $start, $end, $resolution = 0, $show_unknown = false, $rrd_file = '', $cf = 'AVERAGE') {
		$GLOBALS['__rrd_calls'][] = [(int) $local_data_id, $cf];

		return $GLOBALS['__rrd_data'][(int) $local_data_id][$cf] ?? [];
	}
}

// Realms by id: for a user checked by id the answer in $GLOBALS['__test_user_realms'][user],
// otherwise the answer in $GLOBALS['__test_realms'], or allowed when unset.
if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm, $check_user = false) {
		if ($check_user !== false && isset($GLOBALS['__test_user_realms'][(int) $check_user][(int) $realm])) {
			return $GLOBALS['__test_user_realms'][(int) $check_user][(int) $realm];
		}

		return $GLOBALS['__test_realms'][(int) $realm] ?? true;
	}
}

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = '', $force = false) {
		return $GLOBALS['__user_settings'][$name] ?? $default;
	}
}

if (!function_exists('raise_message')) {
	function raise_message($id, $text = '', $level = 0) {
		$GLOBALS['__test_messages'][] = $id;

		if ($level === MESSAGE_LEVEL_ERROR) {
			$GLOBALS['__test_error'] = true;
		}
	}
}

$GLOBALS['__test_config_options'] = array();

if (!function_exists('test_set_config_option')) {
	function test_set_config_option($name, $value) {
		$GLOBALS['__test_config_options'][$name] = $value;
	}
}

$GLOBALS['__test_request'] = array();

if (!function_exists('test_set_request')) {
	function test_set_request(array $vars) {
		$GLOBALS['__test_request'] = $vars;
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name) {
		return isset($GLOBALS['__test_request'][$name]) ? $GLOBALS['__test_request'][$name] : '';
	}
}

if (!function_exists('get_nfilter_request_var')) {
	function get_nfilter_request_var($name) {
		return isset($GLOBALS['__test_request'][$name]) ? $GLOBALS['__test_request'][$name] : '';
	}
}

if (!function_exists('get_filter_request_var')) {
	function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
		return $GLOBALS['__test_request'][$name] ?? '';
	}
}

if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name, $regex, $optional, $error) {
		// As in core: a blank value passes only when optional, any other must match.
		if ($value == '' ? !$optional : ($regex != '' && !preg_match('/' . $regex . '/', $value))) {
			$GLOBALS['__test_error'] = true;
		}

		return $value;
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return $GLOBALS['__test_error'] ?? false;
	}
}

if (!function_exists('sql_save')) {
	function sql_save($array, $table, $key = 'id') {
		$GLOBALS['__test_saved'][] = $array;

		return $GLOBALS['__test_save_result'] ?? ($array['id'] ?: 1);
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', '/var/www/html/cacti');
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
	define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}


/**
 * Create a private suite scratch directory and remove it even on fatal exit.
 *
 * @return string Absolute path.
 */
function apcupsd_test_directory(): string {
	$path = sys_get_temp_dir() . '/apcupsd-' . bin2hex(random_bytes(10));
	mkdir($path, 0700);
	register_shutdown_function(static function () use ($path) {
		if (is_dir($path)) {
			apcupsd_rmtree($path);
		}
	});

	return $path;
}

/**
 * Keep core includes from redeclaring the existing test doubles.
 *
 * @return void
 */
function apcupsd_test_library(): void {
	$path = apcupsd_test_directory();

	foreach (['database', 'functions'] as $name) {
		touch($path . '/' . $name . '.php');
	}

	$GLOBALS['config']['library_path'] = $path;
}
