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

beforeEach(function () {
	require_once dirname(__DIR__, 2) . '/includes/collection.php';
	require_once dirname(__DIR__, 2) . '/includes/intropage.php';
	$GLOBALS['device_calls'] = $GLOBALS['automation'] = [];
	unset($GLOBALS['config']['connection'], $GLOBALS['remote_db_cnn_id'], $GLOBALS['local_db_cnn_id']);
	global $database_default, $database_hostname, $database_port, $database_sessions, $ups_database;
	require dirname(__DIR__, 2) . '/includes/field_maps.php';

	$database_default = 'fixture';
	$database_hostname = 'test';
	$database_port = 3306;
	$database_sessions = ['test:3306:fixture' => apcupsd_test_session()];
	$GLOBALS['requests'] = [];
	$GLOBALS['answers'] = [];
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['__test_cacti_log'] = [];
	$this->db = $database_sessions['test:3306:fixture'];
	$this->db->exec("INSERT INTO apcupsd_ups (id, hostname, type_id, name) VALUES (1, 'ups', 2, 'rack')");
	$this->ups = $this->db->query('SELECT * FROM apcupsd_ups')->fetch(PDO::FETCH_ASSOC);
});

afterEach(function () {
	unset($GLOBALS['new_host_id'], $GLOBALS['database_sessions'], $GLOBALS['requests'], $GLOBALS['answers'], $GLOBALS['reply']);
});

it('accepts only numeric uptime ticks including a fresh reboot', function ($ticks, bool $valid) {
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => $ticks, $GLOBALS['ups_database']['LOADPCT']['snmp_ci'] => '0'];
	$result = apcupsd_collect($this->ups);
	expect(apcupsd_publish($this->ups, $result))->toBeTrue()
		->and($result['error'] === '')->toBe($valid)
		->and(count($GLOBALS['requests']) > 1)->toBe($valid)
		->and((int) $this->db->query('SELECT status FROM apcupsd_ups')->fetchColumn())->toBe($valid ? 3 : 1);
})->with([
	'unknown' => ['U', false], 'empty' => ['', false], 'false' => [false, false],
	'negative' => [-1, false], 'reboot' => ['0', true], 'text' => ['25', true], 'integer' => [42, true]
]);

it('round trips the configured SNMP port', function (int $port) {
	$this->db->exec("UPDATE apcupsd_ups SET snmp_port = $port");
	$ups = $this->db->query('SELECT * FROM apcupsd_ups')->fetch(PDO::FETCH_ASSOC);
	apcupsd_collect($ups);
	expect((int) $GLOBALS['requests'][0][1])->toBe($port);
})->with([1, 161, 255, 256, 1161, 65535]);

it('removes a failed sample from current fleet totals', function (int $type) {
	$this->db->exec("UPDATE apcupsd_ups SET type_id = $type, status = 3, site_id = $type");
	$this->db->exec("INSERT INTO apcupsd_ups_stats (ups_id,ups_status,ups_load_percent,ups_nominal_power) VALUES (1,'ONLINE',42,1000)");
	$GLOBALS['reply'] = ['error' => 'No data', 'vars' => []];
	$this->ups['type_id'] = $type;
	expect(apcupsd_publish($this->ups, apcupsd_collect($this->ups)))->toBeTrue();
	$fleet = apcupsd_fleet_stats([$type]);
	expect((int) $fleet['online'])->toBe(0)->and($fleet['estWatts'])->toBeNull();
})->with(['NIS' => 1, 'NUT' => 3]);

it('rolls back both sides of a failed publication', function (string $table, string $condition) {
	$this->db->exec("UPDATE apcupsd_ups SET status=1, error_message='previous'");
	$this->db->exec("INSERT INTO apcupsd_ups_stats (ups_id,ups_load_percent) VALUES (1,42)");
	$this->db->exec("ALTER TABLE $table ADD CHECK ($condition)");
	$result = ['attempt' => 1000000000000000, 'status' => 3, 'error' => '', 'stats' => ['ups_load_percent' => 87], 'checked' => 0, 'skipped' => ''];

	expect(apcupsd_publish($this->ups, $result))->toBeFalse()
		->and($this->db->inTransaction())->toBeFalse()
		->and((int) $this->db->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(42)
		->and($this->db->query('SELECT error_message FROM apcupsd_ups')->fetchColumn())->toBe('previous')
		->and((int) $this->db->query('SELECT last_attempt FROM apcupsd_ups')->fetchColumn())->toBe(0);
})->with([
	'sample write' => ['apcupsd_ups_stats', 'ups_load_percent <> 87'],
	'metadata write' => ['apcupsd_ups', 'status <> 3']
]);

it('refuses a late, unassigned or superseded result', function (string $change) {
	$result = apcupsd_collect($this->ups);
	$this->db->exec("UPDATE apcupsd_ups SET $change");
	expect(apcupsd_publish($this->ups, $result))->toBeFalse()->and($this->db->inTransaction())->toBeFalse();
})->with(['newer poll' => 'last_attempt=9000000000000000', 'disabled' => "enabled=''", 'moved' => 'poller_id=2', 'edited' => "config_revision='new'"]);

it('retries transient failures, bounds repeated misses and rediscovers them on recovery', function () {
	$load = $GLOBALS['ups_database']['LOADPCT']['snmp_ci'];
	$status = $GLOBALS['ups_database']['STATUS']['snmp_ci'];
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 42, $load => 'U', $status => 2];

	foreach (['initial', 'retry', 'healthy', 'failure', 'recovery', 'expired'] as $state) {
		$GLOBALS['requests'] = [];
		$GLOBALS['answers']['.1.3.6.1.2.1.1.3.0'] = $state === 'failure' ? 'U' : 42;
		$GLOBALS['answers'][$GLOBALS['ups_database']['AMBTEMP']['snmp_ci']] = $state === 'initial' ? '' : 23;
		$ups = $this->db->query('SELECT * FROM apcupsd_ups')->fetch(PDO::FETCH_ASSOC);

		if ($state === 'expired') {
			$ups['snmp_checked'] = 1;
		}

		expect(apcupsd_publish($ups, apcupsd_collect($ups)))->toBeTrue();
		$oids = array_column($GLOBALS['requests'], 0);
		expect(in_array($load, $oids, true))->toBe(in_array($state, ['initial', 'retry', 'recovery', 'expired'], true))
			->and(in_array($GLOBALS['ups_database']['AMBTEMP']['snmp_ci'], $oids, true))->toBe($state !== 'failure');
	}
});

it('keeps the entire mapped capability list without clipping', function () {
	$keys = array_keys(array_filter($GLOBALS['ups_database'], fn ($field) => preg_match('/^\.?\d/', $field['snmp_ci'] ?? '')));
	$skipped = implode(',', $keys);
	$this->db->prepare('UPDATE apcupsd_ups SET snmp_skipped = ?')->execute([$skipped]);
	expect(strlen($skipped))->toBeGreaterThan(255)
		->and($this->db->query('SELECT snmp_skipped FROM apcupsd_ups')->fetchColumn())->toBe($skipped);
});

it('does not treat an expired last success as a current reading', function () {
	$this->db->exec("UPDATE apcupsd_ups SET status = 3, last_updated = DATE_SUB(NOW(), INTERVAL 601 SECOND)");
	$this->db->exec("INSERT INTO apcupsd_ups_stats (ups_id,ups_status,ups_load_percent) VALUES (1,'ONLINE',42)");
	expect(apcupsd_dashboard_ups(1)['ups_load_percent'])->toBeNull();
});

it('does not move the host or transient state to a duplicate', function () {
	$ups = array_replace($this->ups, ['enabled' => 'on', 'host_id' => 77, 'status' => 3, 'error_message' => 'stale']);
	$copy = apcupsd_duplicate_definition($ups, '<ups> copy');
	expect($copy)->toMatchArray(['id' => 0, 'name' => 'rack copy', 'host_id' => 0, 'enabled' => ''])
		->not->toHaveKeys(['error_message', 'status', 'snmp_skipped', 'last_attempt', 'last_updated', 'snmp_checked']);
});

it('reconciles a remote sample once and retires the former owner', function () {
	$remote = apcupsd_test_session();
	$this->db->exec("UPDATE apcupsd_ups SET poller_id=2, host_id=77, config_revision='same'");
	$remote->exec("INSERT INTO apcupsd_ups (id, name, poller_id, status, last_attempt, config_revision) VALUES (1, 'old', 2, 3, 1700000000000000, 'same')");
	$remote->exec('INSERT INTO apcupsd_ups_stats (ups_id,ups_load_percent) VALUES (1,42)');

	for ($i = 0; $i < 2; $i++) {
		expect(apcupsd_sync_definitions(db_fetch_assoc_prepared('SELECT * FROM apcupsd_ups WHERE poller_id = ?', [2]), $remote))->toBeTrue();
		expect((int) $remote->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(77)
			->and((int) $remote->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(42)
			->and((int) $this->db->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(42);
	}

	$remote->exec('UPDATE apcupsd_ups SET last_attempt=1800000000000000');
	$remote->exec('UPDATE apcupsd_ups_stats SET ups_load_percent=87');
	expect(apcupsd_sync_definitions(db_fetch_assoc_prepared('SELECT * FROM apcupsd_ups WHERE poller_id = ?', [2]), $remote))->toBeTrue();
	expect((int) $this->db->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(87);

	$this->db->exec('UPDATE apcupsd_ups SET poller_id=3');
	expect(apcupsd_sync_definitions(db_fetch_assoc_prepared('SELECT * FROM apcupsd_ups WHERE poller_id = ?', [2]), $remote))->toBeTrue();
	expect($remote->query('SELECT id FROM apcupsd_ups')->fetchColumn())->toBeFalse()
		->and($remote->query('SELECT ups_id FROM apcupsd_ups_stats')->fetchColumn())->toBeFalse();
});

it('saves a good sample before provisioning and leaves device status to Cacti', function (int $type) {
	$this->db->exec("UPDATE apcupsd_ups SET type_id=$type, error_message='timeout', port=3493");
	$this->db->prepare('INSERT INTO host_template VALUES (8, ?)')->execute([APCUPSD_HOST_TEMPLATE_HASH]);
	$GLOBALS['reply'] = ['vars' => ['STATUS' => 'ONLINE', 'LOADPCT' => 42, 'ups.status' => 'OL', 'ups.load' => 42], 'error' => '', 'version' => 'fixture'];
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 1, $GLOBALS['ups_database']['LOADPCT']['snmp_ci'] => 42];
	$cycle = apcupsd_poll_cycle(1);
	$row = $this->db->query('SELECT * FROM apcupsd_ups')->fetch(PDO::FETCH_ASSOC);

	expect($cycle)->toMatchArray(['attempted' => 1, 'succeeded' => 1, 'failed' => 0, 'stale' => 0])
		->and($row['error_message'])->toBe('')
		->and((int) $row['host_id'])->toBe(77)
		->and($GLOBALS['automation'])->toBe([77])
		->and($GLOBALS['device_calls'][0][11])->toBe($type === 2 ? 2 : 3)
		->and((int) $this->db->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(42);

	$this->db->exec('INSERT INTO host (id, status, availability_method) VALUES (77, 1, 2)');
	expect(apcupsd_poll_cycle(1)['succeeded'])->toBe(1)
		->and($GLOBALS['device_calls'])->toHaveCount(1)
		->and((int) $this->db->query('SELECT status FROM host')->fetchColumn())->toBe(1);
})->with(['NIS' => 1, 'SNMP' => 2, 'NUT' => 3]);

it('never provisions from a failed first attempt', function (int $type) {
	$this->db->exec("UPDATE apcupsd_ups SET type_id=$type");
	$this->db->prepare('INSERT INTO host_template VALUES (8, ?)')->execute([APCUPSD_HOST_TEMPLATE_HASH]);
	$GLOBALS['reply'] = ['vars' => [], 'error' => ''];
	expect(apcupsd_poll_cycle(1))->toMatchArray(['failed' => 1, 'succeeded' => 0, 'stale' => 1])
		->and($GLOBALS['device_calls'])->toBeEmpty()
		->and($GLOBALS['__test_cacti_log'][0])->toContain('rack');
})->with(['NIS' => 1, 'SNMP' => 2, 'NUT' => 3]);

it('keeps zero, scales time, maps battery power and omits malformed fields', function (string $date, bool $valid) {
	$map = $GLOBALS['ups_database'];
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 1];

	foreach (['LOADPCT' => '0', 'TIMELEFT' => 12000, 'DLOWBATT' => 'invalid', 'NOMPOWER' => '750 Watts', 'STATUS' => 3, 'BATTSTAT' => 'bad', 'LASTSTEST' => $date] as $field => $value) {
		$GLOBALS['answers'][$map[$field]['snmp_ci']] = $value;
	}

	$result = apcupsd_collect($this->ups);
	expect($result['stats'])->toMatchArray(['ups_status' => 'ONBATT', 'ups_load_percent' => '0', 'ups_timeleft' => 2, 'ups_nominal_power' => '750'])
		->and(isset($result['stats']['ups_laststest']))->toBe($valid)
		->and($result['status'])->toBe(1);
})->with(['valid' => ['01/02/2025', true], 'malformed' => ['invalid', false]]);

it('does not mark an answering agent with no UPS fields as healthy', function () {
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 1];
	expect(apcupsd_collect($this->ups)['error'])->not->toBeEmpty();
});

it('skips a second collector until the first releases its connection lock', function () {
	$other = apcupsd_test_session();
	$poller = (int) $other->query('SELECT CONNECTION_ID()')->fetchColumn();
	$this->db->exec("UPDATE apcupsd_ups SET poller_id = $poller");
	$lock = "cacti.apcupsd.collect.$poller";
	expect((int) $other->query("SELECT GET_LOCK('$lock', 0)")->fetchColumn())->toBe(1);

	try {
		expect(apcupsd_poll_cycle($poller))->toMatchArray(['attempted' => 0, 'skipped' => 1]);
	} finally {
		expect((int) $other->query("SELECT RELEASE_LOCK('$lock')")->fetchColumn())->toBe(1);
	}

	expect(apcupsd_poll_cycle($poller)['attempted'])->toBe(1);
});

it('publishes on main after reconnect and always restores the local session', function () {
	$main = apcupsd_test_session();
	$main->exec("INSERT INTO apcupsd_ups (id, name, poller_id, type_id) VALUES (1, 'main', 2, 2)");
	$main->prepare('INSERT INTO host_template VALUES (8, ?)')->execute([APCUPSD_HOST_TEMPLATE_HASH]);
	$this->db->exec('UPDATE apcupsd_ups SET poller_id=2');
	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['local_db_cnn_id'] = $this->db;
	$GLOBALS['remote_db_cnn_id'] = $main;
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 42, $GLOBALS['ups_database']['STATUS']['snmp_ci'] => 3];

	expect(apcupsd_poll_cycle(2)['succeeded'])->toBe(1)
		->and($GLOBALS['device_calls'])->toBeEmpty();

	$GLOBALS['config']['connection'] = 'online';
	expect(apcupsd_poll_cycle(2)['succeeded'])->toBe(1)
		->and($main->query('SELECT ups_status FROM apcupsd_ups_stats')->fetchColumn())->toBe('ONBATT')
		->and((int) $main->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(77)
		->and((int) $this->db->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(77)
		->and($GLOBALS['automation'])->toBe([77])
		->and(db_current_connection(false))->toBe($this->db);
});

it('rejects links to a different collector or another UPS', function () {
	$this->db->exec('INSERT INTO host (id, poller_id) VALUES (77,2)');
	$save = ['id' => 1, 'host_id' => 77, 'poller_id' => 1];
	expect(apcupsd_save_definition($save))->toBeFalse();
	$this->db->exec('UPDATE host SET poller_id = 1');
	$this->db->exec("INSERT INTO apcupsd_ups (id,host_id,enabled) VALUES (2,77,'')");
	expect(apcupsd_save_definition($save))->toBeFalse();
	$this->db->exec('UPDATE apcupsd_ups SET host_id = 0');
	expect(apcupsd_host_available(77, 1))->toBeTrue();
});

it('does not keep a stale reading live when the sample insert fails', function () {
	$this->db->exec("ALTER TABLE apcupsd_ups_stats ADD CHECK (ups_load_percent <> 87)");
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 1, $GLOBALS['ups_database']['LOADPCT']['snmp_ci'] => 87];
	$result = apcupsd_collect($this->ups);
	expect(apcupsd_record_poll($this->ups, $result))->toBeFalse()
		->and($this->db->query('SELECT error_message FROM apcupsd_ups')->fetchColumn())->toContain('Unable to store')
		->and(apcupsd_record_poll($this->ups, $result))->toBeFalse();
});

it('does not replay an old endpoint from a collector being upgraded', function () {
	$remote = apcupsd_test_session();
	$remote->exec("INSERT INTO apcupsd_ups (id, hostname, status, last_attempt) VALUES (1,'old',3,100)");
	$remote->exec('INSERT INTO apcupsd_ups_stats (ups_id,ups_load_percent) VALUES (1,87)');
	expect(apcupsd_sync_definitions([$this->ups], $remote))->toBeTrue()
		->and($remote->query('SELECT hostname FROM apcupsd_ups')->fetchColumn())->toBe('ups')
		->and($remote->query('SELECT ups_id FROM apcupsd_ups_stats')->fetchColumn())->toBeFalse()
		->and($this->db->query('SELECT ups_id FROM apcupsd_ups_stats')->fetchColumn())->toBeFalse();
});

it('continues the sync when a concurrent poll has already reached main', function () {
	$remote = apcupsd_test_session();
	$this->db->exec("UPDATE apcupsd_ups SET config_revision='one'");
	$before = $this->db->query('SELECT * FROM apcupsd_ups')->fetchAll(PDO::FETCH_ASSOC);
	expect(apcupsd_sync_definitions($before, $remote))->toBeTrue();
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 1, $GLOBALS['ups_database']['LOADPCT']['snmp_ci'] => 87];
	$poll = apcupsd_collect($before[0]);
	expect(apcupsd_publish($before[0], $poll, $remote))->toBeTrue()
		->and(apcupsd_publish($before[0], $poll))->toBeTrue();
	$this->db->exec('UPDATE apcupsd_ups SET host_id=77');
	$remote->exec('UPDATE apcupsd_ups SET host_id=77');
	expect(apcupsd_sync_definitions($before, $remote))->toBeTrue()
		->and((int) $remote->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(77)
		->and((int) $remote->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(87);
});

it('rejects a replay from a revision changed on main after the snapshot', function () {
	$remote = apcupsd_test_session();
	$remote->exec("INSERT INTO apcupsd_ups (id, status, config_revision, last_attempt) VALUES (1,3,'before',100)");
	$this->ups['config_revision'] = 'before';
	expect(apcupsd_sync_definitions([$this->ups], $remote))->toBeFalse()->and($remote->inTransaction())->toBeFalse();
});

it('keeps the reading but skips automation when device creation fails', function () {
	$GLOBALS['new_host_id'] = 0;
	$this->db->prepare('INSERT INTO host_template VALUES (8, ?)')->execute([APCUPSD_HOST_TEMPLATE_HASH]);
	$GLOBALS['answers'] = ['.1.3.6.1.2.1.1.3.0' => 1, $GLOBALS['ups_database']['LOADPCT']['snmp_ci'] => 42];

	expect(apcupsd_poll_cycle(1)['succeeded'])->toBe(1)
		->and((int) $this->db->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(0)
		->and($GLOBALS['automation'])->toBeEmpty()
		->and(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('Unable to link');
});

it('updates TCP availability only for an exclusively owned legacy device', function () {
	$fields = [
		'host_template_id', 'snmp_community', 'snmp_version', 'snmp_username', 'snmp_password',
		'snmp_port', 'snmp_timeout', 'ping_retries', 'notes', 'snmp_auth_protocol', 'snmp_priv_passphrase',
		'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id', 'max_oids', 'device_threads', 'site_id',
		'external_id', 'location', 'bulk_walk_size',
	];
	$columns = array_map(fn ($name) => "ADD $name VARCHAR(30) DEFAULT ''", $fields);
	$this->db->exec('ALTER TABLE host ' . implode(', ', $columns));
	$this->db->exec("INSERT INTO host (id,availability_method,description) VALUES (77,0,'original')");
	$this->db->exec('UPDATE apcupsd_ups SET host_id=77, type_id=1, port=3551');
	$this->db->exec('INSERT INTO apcupsd_ups (id,host_id) VALUES (2,77)');
	apcupsd_provision($this->ups);
	expect($GLOBALS['device_calls'])->toBeEmpty();

	$this->db->exec('DELETE FROM apcupsd_ups WHERE id=2');
	apcupsd_provision($this->ups);
	expect($GLOBALS['device_calls'])->toHaveCount(1)
		->and($GLOBALS['device_calls'][0])->toMatchArray([0 => 77, 2 => 'original', 11 => 3, 13 => 3551]);
});

it('rejects a stale host link when the assignment changes during synchronization', function () {
	$remote = apcupsd_test_session();
	$remote->exec("INSERT INTO apcupsd_ups (id, host_id, config_revision) VALUES (1,77,'before')");
	$this->ups['config_revision'] = 'before';
	expect(apcupsd_sync_definitions([$this->ups], $remote))->toBeFalse()
		->and((int) $remote->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(77);
});

it('preserves one device and graph through offline collection, reconnect and reassignment', function () {
	global $config, $database_sessions, $local_db_cnn_id, $remote_db_cnn_id;

	$main = $this->db;
	$collector = apcupsd_test_session(true);
	$main->exec("UPDATE apcupsd_ups SET type_id=1, poller_id=2, config_revision='original'");
	$main->prepare('INSERT INTO host_template VALUES (8, ?)')->execute([APCUPSD_HOST_TEMPLATE_HASH]);

	foreach ([$main, $collector] as $session) {
		$session->exec('CREATE TEMPORARY TABLE graph_templates (id INT PRIMARY KEY, name VARCHAR(40))');
		$session->exec('CREATE TEMPORARY TABLE host_graph (host_id INT, graph_template_id INT)');
		$session->exec('CREATE TEMPORARY TABLE graph_local (id INT AUTO_INCREMENT PRIMARY KEY, graph_template_id INT, host_id INT)');
	}

	$sync = static function () use ($main, $collector): bool {
		$definitions = $main->query('SELECT * FROM apcupsd_ups WHERE poller_id=2')->fetchAll(PDO::FETCH_ASSOC);

		return apcupsd_sync_definitions($definitions, $collector);
	};

	expect($sync())->toBeTrue();
	$local_db_cnn_id = $collector;
	$remote_db_cnn_id = $main;
	$database_sessions['test:3306:fixture'] = $collector;
	$config['poller_id'] = 2;
	$config['connection'] = 'online';
	$GLOBALS['reply'] = ['vars' => ['STATUS' => 'ONLINE', 'LOADPCT' => 42], 'error' => '', 'version' => 'fixture'];

	try {
		expect(apcupsd_poll_cycle(2)['succeeded'])->toBe(1)
			->and((int) $collector->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(77)
			->and((int) $main->query('SELECT host_id FROM apcupsd_ups')->fetchColumn())->toBe(77);

		$main->exec('INSERT INTO host (id, poller_id, availability_method) VALUES (77, 2, 3)');
		$main->exec("INSERT INTO graph_templates VALUES (5, 'UPS load')");
		$main->exec('INSERT INTO host_graph VALUES (77, 5)');
		expect(apcupsd_run_graph_check(2, true))->toMatchArray(['complete' => true, 'created' => 1]);

		// Drop the collector's main connection as well as its online flag.
		unset($config['connection'], $GLOBALS['remote_db_cnn_id']);
		$GLOBALS['reply']['vars']['LOADPCT'] = 87;
		expect(apcupsd_poll_cycle(2)['succeeded'])->toBe(1)
			->and(apcupsd_run_graph_check(2, true))->toBeNull()
			->and((int) $main->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(42)
			->and((int) $collector->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(87);

		$GLOBALS['remote_db_cnn_id'] = $main;
		$config['connection'] = 'online';
		db_switch_remote_to_main();
		expect($sync())->toBeTrue()->and($sync())->toBeTrue();
		db_switch_main_to_local();
		expect((int) $main->query('SELECT ups_load_percent FROM apcupsd_ups_stats')->fetchColumn())->toBe(87)
			->and(apcupsd_run_graph_check(2, true))->toMatchArray(['complete' => true, 'created' => 0])
			->and((int) $main->query('SELECT COUNT(*) FROM graph_local WHERE graph_template_id=5 AND host_id=77')->fetchColumn())->toBe(1)
			->and((int) $collector->query('SELECT COUNT(*) FROM graph_local')->fetchColumn())->toBe(0)
			->and($GLOBALS['device_calls'])->toHaveCount(1)
			->and(db_current_connection(false))->toBe($collector);

		$late = $collector->query('SELECT * FROM apcupsd_ups')->fetch(PDO::FETCH_ASSOC);
		$main->exec("UPDATE apcupsd_ups SET poller_id=3, host_id=0, config_revision='moved'");
		db_switch_remote_to_main();
		expect($sync())->toBeTrue()
			->and(apcupsd_publish($late, apcupsd_collect($late)))->toBeFalse();
		db_switch_main_to_local();
		expect(apcupsd_poll_cycle(2)['attempted'])->toBe(0)
			->and($collector->query('SELECT ups_id FROM apcupsd_ups_stats')->fetchColumn())->toBeFalse();
	} finally {
		$database_sessions['test:3306:fixture'] = $main;
		$config['poller_id'] = 1;
		unset($config['connection'], $GLOBALS['local_db_cnn_id'], $GLOBALS['remote_db_cnn_id']);
	}
});
