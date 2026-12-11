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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* UPS Dashboard adapter for the shared card chrome (js/cards.js). The
 * CactiCards controller owns drag/keyboard reorder, the per-card tools and the
 * debounced layout save; this adapter maps those hooks to apcupsd's apcupsd.php
 * endpoints and adds apcupsd's extras: the Site (Fleet) and UPS pickers, Cacti's
 * timespan selector (its graph and RRD-bullet cards follow the session
 * timespan), an auto-refresh interval and a manual refresh-all. Card markup uses
 * the shared .cc* contract and the card bodies the shared .cc* chart
 * primitives. */

/* The endpoint/scope configuration for a grid, read from its data attributes. */
function apcupsdDashCfg(grid) {
	return {
		page:          grid.dataset.page          || 'apcupsd.php',
		cardAction:    grid.dataset.cardAction    || 'dashboard_card',
		layoutAction:  grid.dataset.layoutAction  || 'dashboard_layout',
		refreshAction: grid.dataset.refreshAction || 'dashboard_refresh',
		scopeParam:    grid.dataset.scopeParam    || '',
		scope:         grid.dataset.scope         || '',
		reload:        grid.dataset.reload        || 'apcupsd.php'
	};
}

/* Build a POST payload for a grid, adding the CSRF token and the grid's scope
 * parameter (the UPS id for the per-UPS dashboard, the Site for the Fleet). */
function apcupsdDashPost(grid, extra) {
	var data = {__csrf_magic: csrfMagicToken};

	for (var key in extra) {
		if (Object.prototype.hasOwnProperty.call(extra, key)) {
			data[key] = extra[key];
		}
	}

	var cfg = apcupsdDashCfg(grid);

	if (cfg.scopeParam) {
		data[cfg.scopeParam] = cfg.scope;
	}

	return data;
}

/* Re-render a dashboard view in place through Cacti's ajax page loader rather
 * than a full browser navigation. Forced so re-selecting a URL that matches the
 * current one (e.g. after changing the refresh interval) still reloads. */
function apcupsdDashLoad(url) {
	var sep = url.indexOf('?') === -1 ? '?' : '&';

	loadPageNoHeader(url + sep + 'header=false', false, true);
}

/* Make a container's sortable headers focusable and screen-reader friendly. */
function apcupsdDashPrepSortHeaders(container) {
	if (!container) {
		return;
	}

	container.querySelectorAll('th.apcupsdDashSortable').forEach(function(th) {
		if (!th.hasAttribute('tabindex')) {
			th.setAttribute('tabindex', '0');
		}
		if (!th.hasAttribute('aria-sort')) {
			th.setAttribute('aria-sort', 'none');
		}
	});
}

/* Show (or clear) a layout-save error in the toolbar's live-region status span so
 * a rejected save is not silently lost on the next reload. */
function apcupsdDashShowSaveStatus(message) {
	var el = document.querySelector('.apcupsdDashSaveStatus');

	if (!el) {
		return;
	}

	if (message) {
		el.textContent = message;
		el.removeAttribute('hidden');
	} else {
		el.textContent = '';
		el.setAttribute('hidden', 'hidden');
	}
}

/* Sort a card table by the clicked column header, toggling asc/desc. Numeric
 * columns (data-sort="num") sort by the cell's data-sort-value when present. */
function apcupsdDashSortTable(th) {
	var table = th.closest('table');

	if (!table) {
		return;
	}

	var tbody   = table.tBodies[0];
	var headers = Array.prototype.slice.call(th.parentNode.children);
	var index   = headers.indexOf(th);
	var numeric = th.getAttribute('data-sort') === 'num';
	var asc     = th.getAttribute('aria-sort') !== 'ascending';

	headers.forEach(function(header) {
		if (header !== th) {
			header.setAttribute('aria-sort', 'none');
		}
	});

	th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');

	var rows = Array.prototype.slice.call(tbody.rows).filter(function(row) {
		return !row.classList.contains('apcupsdDashEmptyRow');
	});

	rows.sort(function(a, b) {
		var x = apcupsdDashCellValue(a.cells[index], numeric);
		var y = apcupsdDashCellValue(b.cells[index], numeric);

		if (x < y) {
			return asc ? -1 : 1;
		}
		if (x > y) {
			return asc ? 1 : -1;
		}
		return 0;
	});

	rows.forEach(function(row) {
		tbody.appendChild(row);
	});
}

/* The sort key of a cell: its data-sort-value when set, else its text; numeric
 * columns parse to a number so 9 sorts below 10. */
function apcupsdDashCellValue(cell, numeric) {
	if (!cell) {
		return numeric ? 0 : '';
	}

	var raw = cell.hasAttribute('data-sort-value') ? cell.getAttribute('data-sort-value') : cell.textContent;

	if (numeric) {
		var value = Number.parseFloat(raw);
		return Number.isNaN(value) ? 0 : value;
	}

	return (raw || '').trim().toLowerCase();
}

/* Delegate clicks and keyboard activation on a container's sortable headers. */
function apcupsdDashBindSort(container, namespace) {
	if (!container) {
		return;
	}

	apcupsdDashPrepSortHeaders(container);

	$(container).off('click.' + namespace).on('click.' + namespace, 'th.apcupsdDashSortable', function() {
		apcupsdDashSortTable(this);
	});

	$(container).off('keydown.' + namespace).on('keydown.' + namespace, 'th.apcupsdDashSortable', function(event) {
		if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
			event.preventDefault();
			apcupsdDashSortTable(this);
		}
	});
}

/* Cacti's page timer reads the refreshPage, refreshMSeconds and refreshIsLogout
 * globals, and while a dashboard is shown with Refresh set they point at it.
 * Cacti's ajax navigation cancels every timer and interval (clearAllTimeouts())
 * and the next page's footer normally arms its own timer. If, once the grid has
 * left the screen without another dashboard grid taking its place, the globals
 * still point at this dashboard, put back the timer Cacti's footer arms without
 * a page refresh (data-core-timer), so the dashboard cannot be loaded over the
 * page shown now. A MutationObserver is used because, unlike a timer, it
 * survives that sweep, and runs after Cacti has swapped the page in. It watches
 * the whole body: page loads empty #main, but top-tab loads replace
 * #cactiContent, the parent of #main. */
function apcupsdDashGuardPageTimer(grid, gridSelector, match) {
	var timer  = $(grid).data('coreTimer');
	var target = $('body').get(0);

	if (window.apcupsdDashTimerGuard) {
		window.apcupsdDashTimerGuard.disconnect();
		window.apcupsdDashTimerGuard = null;
	}

	if (!timer || !target || typeof window.MutationObserver !== 'function') {
		return;
	}

	var observer = new MutationObserver(function() {
		if ($(grid).closest('body').length) {
			return;
		}

		observer.disconnect();

		if (window.apcupsdDashTimerGuard === observer) {
			window.apcupsdDashTimerGuard = null;
		}

		if ($(gridSelector).length || typeof window.refreshPage !== 'string' || !match.test(window.refreshPage)) {
			return;
		}

		if (typeof window.myRefresh !== 'undefined') {
			clearTimeout(window.myRefresh);
		}

		window.refreshIsLogout = timer.logout === true;
		window.refreshPage     = timer.page || ((window.urlPath || '/') + 'index.php');

		// Cacti's "never" timers (99999999 s) exceed what setTimeout() accepts and
		// would fire at once; setupPageTimeout() arms nothing while it is undefined.
		window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;

		if (typeof window.refreshMSeconds !== 'undefined' && typeof window.setupPageTimeout === 'function') {
			window.setupPageTimeout();
		}
	});

	observer.observe(target, {childList: true, subtree: true});
	window.apcupsdDashTimerGuard = observer;
}

/* Wire the per-UPS dashboard grid to the shared card chrome plus apcupsd's
 * extras: the UPS picker, Cacti's timespan selector, the auto-refresh interval
 * and the manual refresh-all. */
function initApcupsdDashboard() {
	$(function() {
		var grid = document.getElementById('apcupsd_dashboard');

		if (!grid || !window.CactiCards) {
			return;
		}

		var cfg = apcupsdDashCfg(grid);

		apcupsdDashGuardPageTimer(grid, '#apcupsd_dashboard', /plugins\/apcupsd\/apcupsd\.php\?action=(view|dashboard)\b/);

		function catalogue() {
			return typeof apcupsdDashCatalog !== 'undefined' ? apcupsdDashCatalog : null;
		}

		function syncAddOptions() {
			var add = document.getElementById('apcupsd_dashboard_add');
			var cat = catalogue();

			if (!add || !cat) {
				return;
			}

			var present = {};

			grid.querySelectorAll('.ccCard').forEach(function(card) {
				if (card.dataset.card) {
					present[card.dataset.card] = true;
				}
			});

			while (add.options.length > 1) {
				add.remove(1);
			}

			Object.keys(cat).forEach(function(key) {
				if (!present[key]) {
					var option = document.createElement('option');
					option.value = key;
					option.textContent = cat[key];
					add.appendChild(option);
				}
			});
		}

		function fetchCard(id, expanded) {
			return $.post(cfg.page, apcupsdDashPost(grid, {action: cfg.cardAction, card: id, expanded: expanded ? '1' : '0'}), null, 'json').then(function(d) {
				return d && d.html ? d.html : null;
			});
		}

		function maximize(card) {
			var dialog = document.getElementById('apcupsd_dashboard_dialog');

			if (!dialog) {
				return;
			}

			var title = card.querySelector('.ccTitle');
			var body  = card.querySelector('.ccCardBody');

			dialog.innerHTML = '<div class="ccDialogBody">' + (body ? body.innerHTML : '') + '</div>';

			apcupsdDashBindSort(dialog, 'apcupsddlgsort');

			$(dialog).dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: title ? title.textContent : ''
			});
		}

		var adapter = {
			addControl: 'apcupsd_dashboard_add',

			// The shared controller calls applyTheme after every swap (refresh,
			// resize, add and manual refresh-all). apcupsd has no per-card palette
			// to re-apply, but this is the hook that lets it re-enhance the sort
			// headers of freshly inserted, server-rendered markup so keyboard
			// users keep access to sorting after a refresh or re-add.
			applyTheme: function(g) {
				apcupsdDashPrepSortHeaders(g);
			},

			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded);
			},

			onAddCard: function(id) {
				return fetchCard(id, false);
			},

			onLayoutChange: function(state) {
				var expanded = {};

				state.order.forEach(function(id) {
					if (state.cards[id] && state.cards[id].expanded) {
						expanded[id] = true;
					}
				});

				$.post(cfg.page, apcupsdDashPost(grid, {
					action: cfg.layoutAction,
					layout: JSON.stringify({order: state.order, expanded: expanded})
				}), null, 'json').done(function(d) {
					// Surface a server-side rejection (e.g. the 4096-char layout
					// cap) instead of letting the change silently revert on reload.
					apcupsdDashShowSaveStatus(d && d.error ? d.error : '');
				});

				syncAddOptions();
			},

			maximize: function(id, mode, card) {
				maximize(card);
			}
		};

		CactiCards.init(grid, adapter);
		syncAddOptions();
		apcupsdDashBindSort(grid, 'apcupsdsort');

		// Cacti 1.2.x upgrades the Add card <select> to Select2, which emits a
		// jQuery 'change' but not the native event the shared controller listens
		// for. Forward the jQuery change to a native one (guarding re-entry and
		// the controller's own value reset) so choosing a card restores it on
		// both the bundled and the core controllers.
		var addSelect = document.getElementById('apcupsd_dashboard_add');
		if (addSelect && window.jQuery) {
			$(addSelect).on('change', function() {
				if (addSelect.__ccBridging || !addSelect.value) {
					return;
				}
				addSelect.__ccBridging = true;
				addSelect.dispatchEvent(new Event('change', {bubbles: true}));
				addSelect.__ccBridging = false;
			});
		}

		var ups = document.getElementById('apcupsd_dashboard_ups');
		if (ups) {
			$(ups).off('change.apcupsd').on('change.apcupsd', function() {
				if (this.value) {
					apcupsdDashLoad('apcupsd.php?action=view&id=' + encodeURIComponent(this.value));
				}
			});
		}

		// The Fleet's multi-select Site filter re-renders the dashboard scoped to the
		// chosen Sites, sent as a comma-separated list. "All Sites" (-1) excludes every
		// other option and an empty selection falls back to it. Cacti's own select2
		// "N Selected" widget (select2-multi-count, set up by applySkin()) is used when
		// the core ships it, jquery.multiselect otherwise.
		var site = document.getElementById('site');
		if (site && site.classList.contains('apcupsdSiteFilter')) {
			var $site = $(site);

			var applySites = function() {
				var param = apcupsdSiteParam($site.val() || []);

				if (param !== String(cfg.scope)) {
					apcupsdDashLoad('apcupsd.php?action=dashboard&site=' + encodeURIComponent(param));
				}
			};

			// Apply the All Sites rule to the <option>s after the user toggled one.
			var enforceSites = function(value, checked) {
				var keep = apcupsdSiteSelection($site.val() || [], String(value), checked);

				$site.find('option').each(function() {
					this.selected = keep.indexOf(this.value) !== -1;
				});
			};

			$site.off('.apcupsdSite');

			if (site.classList.contains('select2-multi-count')) {
				var atOpen = null;

				// Toggle through select2's own events so its open dropdown redraws too.
				var relay = function(type, option) {
					var instance = $site.data('select2');

					if (instance) {
						instance.trigger(type, {data: {id: option.value, text: option.text, element: option}});
					} else {
						option.selected = type === 'select';
						$site.trigger('change');
					}
				};

				var redraw = function() {
					var instance = $site.data('select2');

					if (instance && instance.results && instance.results.setClasses) {
						instance.results.setClasses();
					}
				};

				$site.on('select2:open.apcupsdSite', function() {
					atOpen = apcupsdSiteParam($site.val() || []);
				}).on('select2:select.apcupsdSite', function(event) {
					var keep = apcupsdSiteSelection($site.val() || [], String(event.params.data.id), true);

					$site.find('option:selected').each(function() {
						if (keep.indexOf(this.value) === -1) {
							relay('unselect', this);
						}
					});

					redraw();
				}).on('select2:unselect.apcupsdSite', function() {
					if (!$site.find('option:selected').length) {
						relay('select', $site.find('option[value="-1"]')[0]);
					}

					redraw();
				}).on('select2:close.apcupsdSite', function() {
					// Reload once, after select2's own close teardown, and only on a change.
					if (apcupsdSiteParam($site.val() || []) !== atOpen) {
						setTimeout(applySites, 0);
					}
				});
			} else if ($.fn.multiselect) {
				$site.multiselect({
					noneSelectedText: site.dataset.noneSelected || 'All Sites',
					selectedText: site.dataset.selectedText || '# Selected',
					selectedList: 2,
					header: false,
					height: 'auto',
					click: function(event, ui) {
						// The widget updates the clicked <option> after this callback.
						setTimeout(function() {
							enforceSites(ui.value, ui.checked);
							$site.multiselect('refresh');
						}, 0);
					},
					close: applySites
				});
			} else {
				var previous = $site.val() || [];

				$site.on('change.apcupsdSite', function() {
					var current = $site.val() || [];
					var added   = current.filter(function(value) { return previous.indexOf(value) === -1; });

					enforceSites(added.length ? added[0] : '', added.length > 0);
					previous = $site.val() || [];
					applySites();
				});
			}
		}

		// Changing the timespan re-renders the dashboard so Cacti's session timespan
		// selector picks up predefined_timespan, which drives the graph cards and
		// the RRD bullet queries.
		var timespan = document.getElementById('apcupsd_dashboard_timespan');
		if (timespan) {
			$(timespan).off('change.apcupsd').on('change.apcupsd', function() {
				var reload = cfg.reload;
				var sep = reload.indexOf('?') === -1 ? '?' : '&';
				apcupsdDashLoad(reload + sep + 'predefined_timespan=' + encodeURIComponent(this.value));
			});
		}

		// Changing the interval persists the preference through a CSRF-protected
		// POST (never a drive-by GET), then re-renders so Cacti's page refresh arms
		// the new interval. If the save fails the dropdown rolls back.
		var interval = document.getElementById('apcupsd_dashboard_refresh');
		if (interval) {
			$(interval).off('change.apcupsd').on('change.apcupsd', function() {
				$.post(cfg.page, apcupsdDashPost(grid, {action: cfg.refreshAction, refresh: this.value}), null, 'json').always(function() {
					apcupsdDashLoad(cfg.reload);
				});
			});
		}

		var refreshNow = document.getElementById('apcupsd_dashboard_refresh_now');
		if (refreshNow) {
			$(refreshNow).off('click.apcupsd').on('click.apcupsd', function() {
				var icon = this.querySelector('.fa, .fas');
				var cards = Array.prototype.slice.call(grid.querySelectorAll('.ccCard'));
				var pending = cards.length;

				if (!pending) {
					return;
				}

				if (icon) {
					icon.classList.add('fa-spin');
				}

				cards.forEach(function(card) {
					var wasExpanded = card.classList.contains('ccCardExpanded');
					fetchCard(card.dataset.card, wasExpanded).then(function(html) {
						if (html && card.parentNode && window.CactiCards) {
							CactiCards.replaceCard(grid, adapter, card, html, wasExpanded);
						}
					}).always(function() {
						pending--;
						if (pending <= 0 && icon) {
							icon.classList.remove('fa-spin');
						}
					});
				});
			});
		}
	});
}

/* The Site filter's selection after the user toggled one option: All Sites (-1)
 * clears every other option, any other option clears All Sites, and nothing
 * selected falls back to All Sites. */
function apcupsdSiteSelection(values, value, checked) {
	var keep = values.map(String);

	if (checked && value === '-1') {
		keep = ['-1'];
	} else if (checked) {
		keep = keep.filter(function(v) { return v !== '-1'; });

		if (keep.indexOf(value) === -1) {
			keep.push(value);
		}
	}

	return keep.length ? keep : ['-1'];
}

/* The site request value for a selection: the Site ids in numeric order (as the
 * server normalizes them, so an unchanged selection compares equal) joined by
 * commas, or -1. */
function apcupsdSiteParam(values) {
	var ids = values.map(String).filter(function(v) { return v !== '' && v !== '-1'; });

	ids.sort(function(a, b) { return Number(a) - Number(b); });

	return ids.length ? ids.join(',') : '-1';
}

/* Lets the Node regression tests (tests/js/*.cjs) load the helpers. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = {
		apcupsdDashGuardPageTimer: apcupsdDashGuardPageTimer,
		apcupsdSiteSelection: apcupsdSiteSelection,
		apcupsdSiteParam: apcupsdSiteParam
	};
}
