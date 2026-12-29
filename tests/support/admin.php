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

function validate_store_request_vars($filters, $sess_prefix = '', $sort_columns = array()): void {
	$GLOBALS['__test_request'] += array_map(fn ($filter) => $filter['default'], $filters);
}

function array_rekey($array, $key, $key_value): array {
	return array_column($array, $key_value, $key);
}

function get_colored_device_status($disabled, $status, $thold_failure_count = -1, $status_event_count = -1): string {
	return 'state=' . $status;
}

function form_selectable_cell($contents, $id, $width = '', $style_or_class = '', $title = ''): void {
	echo $contents;
}

function form_selectable_ecell($contents, $id, $width = '', $style_or_class = '', $title = ''): void {
	echo html_escape((string) $contents);
}

function filter_value($value, $filter, $href = ''): string {
	return $value;
}

function html_escape_request_var($string): string {
	return html_escape(get_request_var($string));
}

function set_default_action($default = ''): void {}
function html_start_box($title, $width, $div, $cell_padding, $align, $add_text, $add_label = false): void {}
function html_end_box($trailing_br = true, $div = false): void {}
function html_nav_bar($base_url, $max_pages, $current_page, $rows_per_page, $total_rows, $colspan = 30, $object = '', $page_var = 'page', $return_to = '', $page_count = true): string { return ''; }
function get_order_string($sort_columns = array()): string { return ''; }
function html_header_sort_checkbox($header_items, $sort_column, $sort_direction, $include_form = true, $form_action = '', $return_to = '', $prefix = 'chk'): void {}
function form_start($action, $id = '', $multipart = false): void {}
function form_save_button($cancel_url, $force_type = '', $key_field = 'id'): void {}
function inject_form_variables($form_array, $values = []): array { return ['fields' => $form_array, 'values' => $values]; }
function draw_edit_form($array): void { $GLOBALS['__test_form'] = $array['fields']; }
function form_alternate_row($row_id = '', $light = false, $disabled = false): void {}
function form_end_row(): void {}
function form_checkbox_cell($title, $id, $disabled = false): void {}
function draw_actions_dropdown($actions_array, $delete_action = 1): void {}
function form_end($ajax = true): void {}
