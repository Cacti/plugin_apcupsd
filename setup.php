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

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The nonce attribute when supported, otherwise empty string.
 */
function plugin_apcupsd_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * Installs the APCUPSD plugin: registers its Cacti hooks (config_arrays,
 * config_settings, poller_bottom, draw_navigation_text, replicate_out and the
 * top tab hooks), registers its upses.php management realm and its
 * apcupsd.php dashboard realm, creates its database tables and registers
 * its Fleet Dashboard cards as Intropage panels. Invoked by
 * Cacti's plugin architecture when an administrator installs this plugin from
 * Console > Plugin Management.
 *
 * @return void
 */
function plugin_apcupsd_install(): void {
	global $config;

	require_once($config['base_path'] . '/plugins/apcupsd/includes/database.php');

	api_plugin_register_hook('apcupsd', 'config_arrays',        'apcupsd_config_arrays',        'setup.php');
	api_plugin_register_hook('apcupsd', 'config_settings',      'apcupsd_config_settings',      'setup.php');
	api_plugin_register_hook('apcupsd', 'poller_bottom',        'apcupsd_poller_bottom',        'setup.php');
	api_plugin_register_hook('apcupsd', 'draw_navigation_text', 'apcupsd_draw_navigation_text', 'setup.php');
	api_plugin_register_hook('apcupsd', 'replicate_out',        'apcupsd_replicate_out',        'setup.php');

	apcupsd_setup_tab_hooks();

	api_plugin_register_realm('apcupsd', 'upses.php', __('Manage UPS\'s', 'apcupsd'), 1);

	apcupsd_setup_viewer_realm();

	apcupsd_setup_table();

	include_once(__DIR__ . '/includes/intropage.php');

	apcupsd_intropage_sync(true);
}

/**
 * Registers the hooks that print the UPS top tab on Cacti's console and
 * graph headers. Called on install and on upgrade so existing installs gain
 * the tab.
 *
 * @return void
 */
function apcupsd_setup_tab_hooks(): void {
	api_plugin_register_hook('apcupsd', 'top_header_tabs',       'apcupsd_show_tab', 'setup.php');
	api_plugin_register_hook('apcupsd', 'top_graph_header_tabs', 'apcupsd_show_tab', 'setup.php');
}

/**
 * Registers the realm guarding the apcupsd.php dashboards. When the realm is
 * new, it is granted to Cacti's administrator account and to every user and
 * user group already allowed to manage UPSes, so nobody loses the dashboards
 * they could open from upses.php before. It is registered without core's
 * admin flag, which would also grant it to whichever user's request happened
 * to run the upgrade.
 *
 * @return void
 */
function apcupsd_setup_viewer_realm(): void {
	$realm_sql = 'SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND file = ?';

	$existed = (int) db_fetch_cell_prepared($realm_sql, ['apcupsd', 'apcupsd.php']) > 0;

	api_plugin_register_realm('apcupsd', 'apcupsd.php', __('View UPS Dashboards', 'apcupsd'), 0);

	if ($existed) {
		return;
	}

	$manage = (int) db_fetch_cell_prepared($realm_sql, ['apcupsd', 'upses.php']);
	$viewer = (int) db_fetch_cell_prepared($realm_sql, ['apcupsd', 'apcupsd.php']);

	if ($manage <= 0 || $viewer <= 0) {
		return;
	}

	$admin = (int) read_config_option('admin_user');

	// Plugin realms are stored in the auth tables offset by 100.
	if ($admin > 0) {
		db_execute_prepared('INSERT IGNORE INTO user_auth_realm (realm_id, user_id)
			VALUES (?, ?)',
			[$viewer + 100, $admin]);
	}

	db_execute_prepared('INSERT IGNORE INTO user_auth_realm (realm_id, user_id)
		SELECT ?, user_id
		FROM user_auth_realm
		WHERE realm_id = ?',
		[$viewer + 100, $manage + 100]);

	if (db_table_exists('user_auth_group_realm')) {
		db_execute_prepared('INSERT IGNORE INTO user_auth_group_realm (realm_id, group_id)
			SELECT ?, group_id
			FROM user_auth_group_realm
			WHERE realm_id = ?',
			[$viewer + 100, $manage + 100]);
	}
}

/**
 * Uninstalls the APCUPSD plugin, withdrawing its Intropage panels and
 * dropping its apcupsd_ups and apcupsd_ups_stats tables. Invoked by Cacti's plugin architecture when
 * an administrator uninstalls this plugin from Console > Plugin
 * Management.
 *
 * @return bool Always returns true.
 */
function plugin_apcupsd_uninstall(): bool {
	global $config;

	require_once($config['base_path'] . '/plugins/apcupsd/includes/database.php');
	include_once(__DIR__ . '/includes/intropage.php');

	apcupsd_intropage_unregister();

	apcupsd_drop_tables();

	return true;
}

/**
 * Verifies the plugin's configuration; currently a no-op placeholder.
 * Invoked by Cacti's plugin architecture on relevant page loads.
 *
 * @return bool Always returns true.
 */
function plugin_apcupsd_check_config(): bool {
	return true;
}

/**
 * Performs any schema/data migrations needed when upgrading to a newer
 * version of this plugin; currently a no-op placeholder. Invoked by
 * Cacti's plugin architecture when an installed plugin's version
 * increases.
 *
 * @return bool Always returns true.
 */
function plugin_apcupsd_upgrade(): bool {
	return true;
}

/**
 * Detects whether the installed plugin_config version differs from this
 * plugin's INFO file version and, if so, re-enables its hooks (to pick
 * up any newly added ones), reconciles the database schema, and updates
 * the stored plugin_config record. The schema reconciliation runs first:
 * the stored version is only advanced once apcupsd_upgrade_tables()
 * reports success, so a failed reconciliation is logged and retried on a
 * later request rather than being recorded as a completed upgrade. Only
 * runs on plugins.php/upses.php: apcupsd.php is guarded by the realm the
 * upgrade registers, which Cacti has already checked by the time this runs.
 * Called from apcupsd_config_arrays() on every relevant page load, and from
 * apcupsd_poller_check_upgrade() with $force so a code update does not wait
 * for someone to open those pages.
 *
 * @param bool $force Run outside plugins.php/upses.php, such as from the poller.
 *
 * @return bool False when the schema reconciliation failed and the stored
 *              version was left unchanged, otherwise true.
 *
 * @global array  $config           Cacti global configuration array; used
 *                                   to load database.php/functions.php.
 * @global object $database_default Cacti's default database connection
 *                                   handle (unused directly here;
 *                                   declared for parity with other
 *                                   database-touching functions in this
 *                                   file).
 */
function apcupsd_check_upgrade(bool $force = false): bool {
	global $config, $database_default;

	$files = ['plugins.php', 'upses.php'];

	if (!$force && isset($_SERVER['PHP_SELF']) && !in_array(basename($_SERVER['PHP_SELF']), $files, true)) {
		return true;
	}

	require_once($config['library_path'] . '/database.php');
	require_once($config['library_path'] . '/functions.php');
	require_once($config['base_path'] . '/plugins/apcupsd/includes/database.php');

	$info    = plugin_apcupsd_version();
	$current = $info['version'];
	$old     = db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		['apcupsd']);

	if ($current != $old) {
		apcupsd_setup_tab_hooks();
		apcupsd_setup_viewer_realm();

		if (api_plugin_is_enabled('apcupsd')) {
			// may sound ridiculous, but enables new hooks
			api_plugin_enable_hooks('apcupsd');
		}

		// Reconcile the schema before recording the new version. If it fails,
		// leave plugin_config.version untouched so the upgrade runs again on a
		// later request instead of being treated as complete.
		if (!apcupsd_upgrade_tables()) {
			cacti_log('WARNING: apcupsd schema reconciliation failed; leaving plugin_config.version unchanged so the upgrade retries on the next request', false, 'APCUPSD');

			return false;
		}

		db_execute_prepared('UPDATE plugin_config SET
			version = ?, name = ?, author = ?, webpage = ?
			WHERE directory = ?',
			[
				$info['version'],
				$info['longname'],
				$info['author'],
				$info['homepage'],
				$info['name']
			]
		);

		// Installations that ran the old install routine (which registered
		// 'replicate_out' twice) are stuck with a stale duplicate hook row
		// that re-enabling hooks alone does not remove.
		$hook_count = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hooks WHERE name = ? AND hook = ?', ['apcupsd', 'replicate_out']);

		if ($hook_count > 1) {
			$keep_id = db_fetch_cell_prepared('SELECT MIN(id) FROM plugin_hooks WHERE name = ? AND hook = ?', ['apcupsd', 'replicate_out']);
			db_execute_prepared('DELETE FROM plugin_hooks WHERE name = ? AND hook = ? AND id != ?', ['apcupsd', 'replicate_out', $keep_id]);
		}

		// Remove files tombstoned in manifest.json plus the dev-only tests/ tree.
		apcupsd_prune_files();
	}

	return true;
}

/**
 * Upgrades the plugin from the poller when the code is newer than the
 * database, for example after a git pull, instead of polling against an
 * incomplete schema. A missing column, a column type that did not take or an
 * unfinished backfill is retried by reconciling the tables on every cycle.
 * When the stored version differs, the main poller runs the full upgrade
 * instead. A remote collector never compares versions, because
 * plugin_config there is a replica of main.
 *
 * @param int $poller_id Local collector.
 *
 * @return bool Whether the upgrade is complete and polling may proceed.
 */
function apcupsd_poller_check_upgrade(int $poller_id): bool {
	global $config;

	require_once($config['base_path'] . '/plugins/apcupsd/includes/database.php');

	$version = false;

	if ($poller_id === 1) {
		$info    = plugin_apcupsd_version();
		$version = db_fetch_cell_prepared('SELECT version
			FROM plugin_config
			WHERE directory = ?',
			['apcupsd']) != $info['version'];
	}

	if (!$version && apcupsd_schema_ready()) {
		return true;
	}

	$missing = apcupsd_missing_columns();

	cacti_log('NOTE: apcupsd database is older than the plugin code' . ($missing ? ', missing ' . implode(', ', $missing) : '') . '. Upgrading from the poller.', false, 'APCUPSD');

	$upgraded = $version ? apcupsd_check_upgrade(true) : apcupsd_upgrade_tables();

	if (!$upgraded || !apcupsd_schema_ready()) {
		$missing = apcupsd_missing_columns();

		cacti_log('ERROR: apcupsd database upgrade did not complete' . ($missing ? ', missing ' . implode(', ', $missing) : '') . '. UPS polling is skipped until the upgrade succeeds.', false, 'APCUPSD');

		return false;
	}

	return true;
}

/**
 * Hook implementation for Cacti's 'poller_bottom' filter. Re-syncs the
 * Intropage panel registrations (a no-op when unchanged) and launches
 * poller_apcupsd.php as a background process to poll all configured
 * UPS devices. Called by Cacti's poller via
 * api_plugin_hook('poller_bottom', ...) at the end of each polling cycle.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to locate
 *                        the PHP binary and this plugin's poller script.
 */
function apcupsd_poller_bottom(): void {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');
	include_once(__DIR__ . '/includes/intropage.php');

	apcupsd_intropage_sync();

	exec_background(read_config_option('path_php_binary'), ' -q ' . $config['base_path'] . '/plugins/apcupsd/poller_apcupsd.php');
}

/**
 * Reads this plugin's INFO file and returns its [info] section. Used by
 * Cacti's plugin architecture via the api_plugin_version hook, and
 * internally by apcupsd_check_upgrade() and poller_apcupsd.php's
 * display_version() to detect/report the plugin's version.
 *
 * @return array The parsed [info] section of the plugin's INFO file (keys
 *               such as name, version, author, homepage, longname).
 *
 * @global array $config Cacti global configuration array; used to locate
 *                        the plugin's base path.
 */
function plugin_apcupsd_version(): array {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/apcupsd/INFO', true);
	$info = is_array($info) ? $info : [];

	return isset($info['info']) && is_array($info['info']) ? $info['info'] : [];
}

/**
 * Determines whether the current request represents a "valid" auditable
 * event for this plugin's logging purposes (e.g. a POST submission or a
 * plugins.php mode change), excluding known noisy/irrelevant pages such
 * as graph_view.php and the login/password pages. Used by Cacti core's
 * auditing hook to decide whether to record an event for the current
 * page load, when the 'apcupsd_enabled' setting is on.
 *
 * @return bool True when the current request should be logged as a
 *              valid event.
 *
 * @global string $action Set to the detected action ('purge', or the
 *                         plugins.php 'mode' value) for the caller to
 *                         include in its log entry.
 */
function apcupsd_log_valid_event(): bool {
	global $action;

	$valid = false;

	if (read_config_option('apcupsd_enabled') == 'on') {
		if (strpos($_SERVER['SCRIPT_NAME'], 'graph_view.php') !== false) {
			$valid = false;
		} elseif (strpos($_SERVER['SCRIPT_NAME'], 'user_admin.php') !== false &&
			isset_request_var('action') && get_nfilter_request_var('action') == 'checkpass') {
			$valid = false;
		} elseif (strpos($_SERVER['SCRIPT_NAME'], 'plugins.php') !== false) {
			if (isset_request_var('mode')) {
				$valid  = true;
				$action = get_nfilter_request_var('mode');
			}
		} elseif (strpos($_SERVER['SCRIPT_NAME'], 'auth_profile.php') !== false) {
			$valid = false;
		} elseif (strpos($_SERVER['SCRIPT_NAME'], 'index.php') !== false) {
			$valid = false;
		} elseif (strpos($_SERVER['SCRIPT_NAME'], 'auth_changepassword.php') !== false) {
			$valid = false;
		} elseif (cacti_sizeof($_POST)) {
			$valid = true;
		} elseif (isset_request_var('purge_continue')) {
			$valid  = true;
			$action = 'purge';
		}
	}

	return $valid;
}

/**
 * Hook implementation for Cacti's 'config_arrays' filter. Adds the
 * "UPSes" entry under the Management section of Cacti's menu, augments
 * the System Administration role with this plugin's page where
 * supported, and triggers this plugin's upgrade check. Called by Cacti
 * core via api_plugin_hook('config_arrays', ...) while building the
 * navigation menu.
 *
 * @return void
 *
 * @global array $menu Cacti's main navigation menu array, extended here
 *                      with this plugin's entry.
 */
function apcupsd_config_arrays(): void {
	global $menu;

	$menu[__('Management')]['plugins/apcupsd/upses.php'] = __('UPSes', 'apcupsd');

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('Normal User'), ['apcupsd.php']);
		auth_augment_roles(__('System Administration'), ['upses.php', 'apcupsd.php']);
	}

	apcupsd_check_upgrade();
}

/**
 * Hook implementation for Cacti's 'config_settings' filter. Intended to
 * register this plugin's Settings page tab/fields; currently a no-op
 * (the function body is empty). Called by Cacti core via
 * api_plugin_hook('config_settings', ...) while building the Settings
 * page.
 *
 * @return void
 *
 * @global array $tabs                Cacti's registered Settings page
 *                                     tabs (unused directly here).
 * @global array $settings            Cacti's registered Settings page
 *                                     fields (unused directly here).
 * @global array $item_rows           Rows-per-page options offered by
 *                                     Cacti core (unused directly here).
 * @global array $apcupsd_retentions  Reserved for this plugin's data
 *                                     retention options (unused directly
 *                                     here).
 */
function apcupsd_config_settings(): void {
	global $tabs, $settings, $item_rows, $apcupsd_retentions;
}

/**
 * Replicate only this poller's definitions. Reconcile the remote schema
 * in place before taking any data locks, since DDL commits implicitly.
 *
 * @param array $data Cacti remote connection and collector ID.
 *
 * @return array The unchanged hook payload.
 */
function apcupsd_replicate_out($data): array {
	require_once __DIR__ . '/includes/database.php';
	require_once __DIR__ . '/includes/readings.php';

	$remote = $data['rcnn_id'];
	$poller = (int) $data['remote_poller_id'];
	$definitions = db_fetch_assoc_prepared('SELECT * FROM apcupsd_ups WHERE poller_id = ? ORDER BY id', [$poller]);

	if (!is_array($definitions) || !$remote instanceof PDO || $poller <= 1
		|| !apcupsd_remote_table('apcupsd_ups', apcupsd_ups_table_data(), $remote)
		|| !apcupsd_remote_table('apcupsd_ups_stats', apcupsd_ups_stats_table_data(), $remote)
		|| !apcupsd_sync_definitions($definitions, $remote)) {
		cacti_log('WARNING: Cannot synchronize UPS definitions for collector ' . $poller, false, 'APCUPSD');
	}

	return $data;
}

/**
 * Hook implementation for Cacti's 'draw_navigation_text' filter. Adds a
 * breadcrumb entry for upses.php's default view. Called by Cacti core
 * via api_plugin_hook('draw_navigation_text', ...) while rendering the
 * page breadcrumb trail.
 *
 * @param array $nav The existing breadcrumb map contributed by Cacti
 *                   core and other plugins.
 *
 * @return array The $nav array with this plugin's breadcrumb entry
 *               added.
 */
function apcupsd_draw_navigation_text($nav): array {
	$nav['upses.php:'] = [
		'title'   => __('Manage UPSes', 'apcupsd'),
		'mapping' => 'index.php:',
		'url'     => 'upses.php',
		'level'   => '1'
	];

	$nav['apcupsd.php:'] = [
		'title'   => __('UPS', 'apcupsd'),
		'mapping' => '',
		'url'     => 'apcupsd.php',
		'level'   => '0'
	];

	$nav['apcupsd.php:dashboard'] = [
		'title'   => __('Fleet Dashboard', 'apcupsd'),
		'mapping' => 'apcupsd.php:',
		'url'     => 'apcupsd.php?action=dashboard',
		'level'   => '1'
	];

	$nav['apcupsd.php:view'] = [
		'title'   => __('UPS Dashboard', 'apcupsd'),
		'mapping' => 'apcupsd.php:',
		'url'     => 'apcupsd.php?action=view',
		'level'   => '1'
	];

	return $nav;
}

/**
 * Top_header_tabs/top_graph_header_tabs hook: prints the UPS top tab
 * linking the Fleet Dashboard for users allowed to view the dashboards. Cacti's
 * modern themes turn the link into a text tab from its id, href and alt; the
 * classic theme shows the image, generated by core from the tab's title.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array.
 */
function apcupsd_show_tab(): void {
	global $config;

	if (!api_user_realm_auth('apcupsd.php')) {
		return;
	}

	$title = __('UPS', 'apcupsd');
	$down  = isset($_SERVER['REQUEST_URI']) && strpos((string) $_SERVER['REQUEST_URI'], 'apcupsd.php') !== false;
	$image = '';

	if (function_exists('get_selected_theme') && get_selected_theme() == 'classic' && function_exists('get_classic_tabimage')) {
		$image = (string) get_classic_tabimage($title, $down);
	}

	print '<a id="apcupsd" href="' . html_escape($config['url_path'] . 'plugins/apcupsd/apcupsd.php') . '"><img src="' . html_escape($image) . '" alt="' . html_escape($title) . '"></a>';
}

/**
 * Removes files and directories that a previous version of this plugin
 * shipped but that have since moved or been deleted, using the tombstone
 * and whitelist lists in manifest.json. Whitelisted (user-data) paths and
 * any VCS metadata (.git*) are never touched; the dev-only tests/ tree is
 * removed. Any path that resolves outside the plugin directory (a tampered
 * manifest.json) is refused, and any file/directory that cannot be removed
 * (e.g. read-only) is reported to the Cacti log. Any top-level entry that is
 * neither expected nor a tombstone nor whitelisted is logged to the Cacti
 * log and left in place. Called on a plugin version change.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the plugin directory.
 */
function apcupsd_prune_files(): void {
	global $config;

	$plugin_dir    = $config['base_path'] . '/plugins/apcupsd';
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path)) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: apcupsd manifest.json could not be parsed; skipping file prune', false, 'APCUPSD');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected'])   && is_array($manifest['expected'])   ? $manifest['expected']   : [];
	$whitelist  = isset($manifest['whitelist'])  && is_array($manifest['whitelist'])  ? $manifest['whitelist']  : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (strncmp($rel, '.git', 4) === 0 || strncmp($rel, '.md', 3) === 0) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim((string) $entry, '/');

			if ($entry !== '' && ($rel === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1) === 0)) {
				return true;
			}
		}

		return false;
	};

	// Security: resolve the plugin directory so a tampered manifest.json
	// cannot steer the prune outside of it.
	$plugin_real = realpath($plugin_dir);

	// Remove tombstoned (moved/deleted) paths plus the dev-only tests/
	// tree and the phpunit.xml test configuration.
	$remove   = $tombstones;
	$remove[] = 'tests/';
	$remove[] = 'phpunit.xml';

	foreach ($remove as $rel) {
		$rel = trim((string) $rel, '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		// A tombstone must never contain '.'/'..' segments; a tampered manifest
		// could use them to escape the plugin directory or target its root.
		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: apcupsd prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'APCUPSD');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		// Refuse any path that, after resolving symlinks and ../ segments,
		// escapes the plugin directory (protects user data from a tampered
		// manifest.json).
		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen((string) $plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: apcupsd prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'APCUPSD');

			continue;
		}

		if (is_dir($path) && !is_link($path)) {
			$removed = apcupsd_rmtree($path);
		} else {
			$removed = @unlink($path);
		}

		if (!$removed) {
			cacti_log(sprintf('WARNING: apcupsd upgrade could not remove %s (check file/directory permissions)', $rel), false, 'APCUPSD');
		}
	}

	// Surface any top-level entry the manifest does not account for.
	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim((string) $entry, '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: apcupsd upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'APCUPSD');
	}
}

/**
 * Recursively deletes a directory and its contents. Symlinks are removed
 * without being followed. Helper for apcupsd_prune_files().
 *
 * @param string $dir Absolute path to the directory to remove.
 *
 * @return bool True if the directory and everything under it was removed;
 *              false if any entry could not be deleted.
 */
function apcupsd_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!apcupsd_rmtree($path)) {
				$ok = false;
			}
		} elseif (!@unlink($path)) {
			$ok = false;
		}
	}

	if (!@rmdir($dir)) {
		$ok = false;
	}

	return $ok;
}
