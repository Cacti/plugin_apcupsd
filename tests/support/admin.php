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

// Minimal presentation boundaries used by the UPS list and save controller.
const MAX_DISPLAY_PAGES = 10;

function validate_store_request_vars($filters, $key): void {
	$GLOBALS['__test_request'] += array_map(fn ($filter) => $filter['default'], $filters);
}

function array_rekey($rows, $id, $name): array {
	return array_column($rows, $name, $id);
}

function get_colored_device_status($disabled, $status): string {
	return 'state=' . $status;
}

function form_selectable_cell($text): void {
	echo $text;
}

function form_selectable_ecell($text): void {
	echo html_escape((string) $text);
}

function filter_value($text): string {
	return $text;
}

function html_escape_request_var($name): string {
	return html_escape(get_request_var($name));
}

function set_default_action(): void {}
function html_start_box(): void {}
function html_end_box(): void {}
function html_nav_bar(): string { return ''; }
function get_order_string(): string { return ''; }
function html_header_sort_checkbox(): void {}
function form_start(): void {}
function form_alternate_row(): void {}
function form_end_row(): void {}
function form_checkbox_cell(): void {}
function draw_actions_dropdown(): void {}
function form_end(): void {}
