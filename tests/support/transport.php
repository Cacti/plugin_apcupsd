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
 * A stream whose reads return exactly the pieces it was fed, one piece per read,
 * so a test decides where a reply is split. Stream sockets do not keep write
 * boundaries (a whole reply can come back from one fread()), which makes a
 * socket pair unable to prove that short reads are accumulated.
 *
 * A piece of '' is a read that finds nothing to read yet; the stream only reports
 * end of file once every piece has been handed out.
 */
class ApcupsdTestChunkedStream {
	public $context;

	/** @var array<int, string> The pieces still to hand out, in order. */
	public static $pieces = [];

	/** @var array<int, string> What the client wrote, one entry per write. */
	public static $written = [];

	/** @var int How many non-empty pieces have been read. */
	public static $reads = 0;

	/** @var int The next piece to hand out. */
	private static $next = 0;

	/**
	 * Load the pieces and reset the counters.
	 *
	 * @param array<int, string> $pieces The pieces to hand out, in order.
	 *
	 * @return void
	 */
	public static function feed(array $pieces): void {
		if (!in_array('apcupsdchunks', stream_get_wrappers(), true)) {
			stream_wrapper_register('apcupsdchunks', self::class);
		}

		self::$pieces  = array_values($pieces);
		self::$written = [];
		self::$reads   = 0;
		self::$next    = 0;
	}

	/**
	 * Open the stream the client reads from.
	 *
	 * @return resource
	 */
	public static function open() {
		return fopen('apcupsdchunks://reply', 'r+');
	}

	public function stream_open($path, $mode, $options, &$opened_path) {
		return true;
	}

	public function stream_read($count) {
		if (self::$next >= count(self::$pieces)) {
			return '';
		}

		$piece = self::$pieces[self::$next++];

		if ($piece !== '') {
			self::$reads++;
		}

		return $piece;
	}

	public function stream_write($data) {
		self::$written[] = $data;

		return strlen($data);
	}

	public function stream_eof() {
		return self::$next >= count(self::$pieces);
	}

	public function stream_set_option($option, $arg1, $arg2) {
		return true;
	}

	public function stream_stat() {
		return [];
	}
}

/**
 * Assert the warning raised by a deliberately failing socket operation.
 * Send unrelated warnings to the test runner and always restore its handler.
 *
 * @param callable $operation Client call with an expected transport failure.
 * @param string $prefix Expected PHP diagnostic prefix.
 *
 * @return mixed Client result.
 */
function apcupsd_test_transport_failure(callable $operation, string $prefix = 'stream_socket_client(): Unable to connect'): mixed {
	$warnings = [];
	$previous = set_error_handler(function ($level, $message, $file, $line) use (&$warnings, &$previous, $prefix) {
		if ($level === E_WARNING && str_starts_with($message, $prefix)) {
			$warnings[] = $message;

			return true;
		}

		return $previous ? $previous($level, $message, $file, $line) : false;
	});

	try {
		$result = $operation();
		expect($warnings)->not->toBeEmpty();

		return $result;
	} finally {
		restore_error_handler();
	}
}
