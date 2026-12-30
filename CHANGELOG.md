# ChangeLog

--- develop ---

* issue#118: Encode the search text and location on the UPSes page, so a search containing `&`, `#` or `+` filters by the whole text
* issue#118: Limit the UPS Name and Hostname boxes to the 40 and 64 characters their columns store
* security#116: Ask for the NUT password and SNMP v3 passphrases again when a UPS's type, hostname, port, SNMP version or TLS option changes, instead of using the saved ones for the new connection. Other edits still keep the saved values, and saved secrets the new connection does not use are cleared
* issue#116: Enable and Disable on the UPSes page no longer stop with a TypeError when the linked devices cannot be read from the database
* issue#114: The poller now upgrades the plugin's tables itself when the code is newer than the database, for example after a `git pull`. Before, UPS samples were rejected with `Undefined array key "config_revision"` until someone opened the Plugins or UPSes page.
* tests: Follow a fleet link in Chrome and verify the UPS dashboard keeps its own session timeout after the fleet refresh interval.

* issue#107: Check the five-row fallback without Intropage even when Pest runs the panel tests in random order
* tests: Measure fleet history with real RRD files and disposable database fixtures at 10, 100 and 1,000 devices.
* issue: The UPS Dashboard opened from the Fleet Dashboard no longer goes back to the Fleet Dashboard when the Fleet Dashboard's Refresh interval passes. The dashboards now set Cacti's page refresh variables from their ready function instead of storing the refresh in the session with `set_page_refresh()`. The cards' RRD reads closed the session before Cacti could clear that refresh, so it was applied to the next page. A refresh left in the session by an earlier release is cleared when a dashboard is next opened.

--- 2.0.3 ---

* tests: Cover offline collection, repeated sync, graph ownership and reassignment with an optional second database server.

* issue: Publish UPS measurements atomically and exclude failed or expired attempts from live readings.
* issue: Validate the full SNMP port range and retry missing fields after recovery.
* issue: Preserve remote samples during sync, provision devices on main and leave duplicate UPSes disabled and unlinked.
* issue: Retry interrupted graph checks on the next cycle and serialize collection per poller.
* tests: Exercise collection and replication with the PHP 8.2 Pest harness and disposable database sessions. Share stream fixtures and document the upgrade and verification steps.

--- 2.0.2 ---

* security#100: Require TLS 1.2 or 1.3 for encrypted connections to a NUT server; a server that only offers TLS 1.0 or 1.1 is refused

--- 2.0.1 ---

* issue#94: Re-sign `templates/UPS_UPSD_Device.xml.gz` with the `scripts/ss_upsd.php` that reports time on battery as 0 for NUT UPSes on line power, so the graph check no longer skips the Power Status graph for NUT UPSes (Cacti/cacti#9486, Cacti/cacti#9487)
* feature#92: Normalize the UPS Graph Templates: replace the separate 1.2.x and develop Device Packages with one signed `templates/UPS_UPSD_Device.xml.gz` (Device Template `UPS - UPSD Device`) that adds Load (Watts), Environment, Power Status (on-battery periods as TICK marks), and Battery Charge, Time Left, Battery Voltage and Voltages Thresholds Graph Templates, and ships the matching `scripts/ss_upsd.php`; run the Device Template's Sync Devices action after importing it so existing UPS devices get the new graphs
* feature#93: Share the Apcupsd dashboard cards with Intropage: register the six Fleet Dashboard cards as Intropage panels (per user, checked against the plugin's "View UPS Dashboards" realm and the user's device permissions) when Intropage is installed; they are registered on install, re-synced by the poller, withdrawn on uninstall, and scoped to the Sites Intropage passes in the panel's `site` variable
* feature#93: Make the Fleet Dashboard's Site filter a multi-select, so the cards can cover several Sites and No Site at once; nothing selected shows every Site, and a saved single Site still works
* feature#95: Add an Emerald theme stylesheet (css/emerald.css) that matches the Emerald core theme's www.cacti.net palette

--- 2.0 ---

* security: Require Cacti's device editing realm (Sites/Devices/Data) and permission on the device to link a UPS to a Cacti Device from the UPS form; without them a UPS manager could link any device and overwrite its hostname, description, location, Site and SNMP settings, or disable it. A linked UPS is still saved without them, but its device is not changed and its type, hostname, port and timeout, which the poller copies onto the device, cannot be changed; Enable, Disable and Run Graph Automation skip devices the user may not change
* security: Escape the Site, Location and Rows filter option values on the UPSes page, so a device location can no longer inject HTML or script
* security: Pin a self-signed NUT certificate by its SHA-256 fingerprint instead of accepting any certificate; Allow Self-Signed Certificate now requires the new Certificate SHA-256 Fingerprint, and the poller refuses a self-signed connection without one
* security: Refuse to start TLS when plain-text bytes follow the NUT server's STARTTLS reply, so a man-in-the-middle cannot inject replies that are read as encrypted
* security: Stop sending the saved NUT password, SNMP v3 password and privacy passphrase back to the browser; the edit form leaves them blank, and a blank field keeps the saved value
* security: Run the UPSes page bulk actions only on POST, where Cacti checks its CSRF token, URL-encode the filter in the paging links, and offer only the locations of devices the user may see in the Location autocomplete
* security: Limit the Fleet and UPS Dashboards to the UPSes whose Cacti Device the user's device permissions allow, unless the user may manage UPSes; the fleet totals, RRD readings, UPSes table, Site picker and a UPS opened by id no longer show other UPSes
* security: Register the "View UPS Dashboards" realm without core's admin flag and grant it to Cacti's administrator account explicitly, so it is no longer also granted to whichever user's request ran the upgrade
* security: Migrate every database query to Cacti's prepared statement helpers
* security: Add a version-safe CSP nonce (`plugin_apcupsd_csp_nonce()`) to every inline `<script>`
* security: Replace all inline javascript handlers, including the filter `onChange` handlers, with jQuery assigned handlers
* issue#82: Run the upgrade only from plugins.php and upses.php, so the first visit to the UPS tab after an upgrade is no longer refused; add the dashboards to the System Administration role, and show the UPSes list's dashboard icon and redirect old `upses.php?action=view`/`dashboard` links only for users with the "View UPS Dashboards" realm
* issue#83: Carry the `%%` battery charge setting descriptions into the translated catalogs, removing the stray percent signs and the stray "r" the old `%%%` text left in the translations, and test that no catalog has a `%%%` run
* issue#84: Use Cacti's process registry for the graph creation lock only on a Cacti whose registry is host-aware (1.3.0, or a 1.2.x release with Cacti/cacti#9360) and keep GET_LOCK() otherwise; release the lock on shutdown as well, so a fatal error no longer holds it, and renew it before each UPS with a 10 minute timeout instead of a fixed hour
* issue#66: Ignore non-finite RRD samples and power estimates in dashboard aggregates
* issue#10: Fix the Display Version function
* issue#9: Error: Unknown column 'ups_dipsw' in 'INSERT INTO'
* issue#8: Unable to edit or delete a UPS
* issue: Leaving the UPS or Fleet Dashboard with Refresh set no longer lets Cacti's page timer load the dashboard over another page (for example while the API or Graphs tab is shown); once the dashboard leaves the screen the timer is put back to Cacti's default
* issue: Re-render the Fleet and UPS Dashboards through `loadPageNoHeader` when the UPS, Timespan or Refresh dropdown changes instead of doing a full page refresh
* issue: Show the battery charge setting descriptions with one percent sign instead of two: use %% instead of %%% in the translatable text, and mark it as plain text for xgettext
* issue: Fix the Fleet Dashboard 500 error and other `__()` calls given too few values
* issue: Provide better logging when UPSes are having communication issues with the Cacti data collector, including NUT query failures
* issue: Save the Poller ID chosen on the UPS form; it was previously displayed, but never saved
* issue: Store the start time, manufacture date, master update, last on battery and last self test of `apcupsd_ups_stats` as unknown (NULL) when the UPS does not report them
* issue: If an SNMP device goes down, once it returns to service the UPS status is missed
* issue: Update the last updated time when a UPS is online
* issue: If there has been no LASTSTEST, errors appear in the Cacti Log
* issue: Follow Cacti's replication prototype for remote data collectors
* issue: Fix the Back button and the default value for the UPS location
* feature: Add a UPS top tab holding the Fleet and UPS Dashboards, guarded by a new "View UPS Dashboards" realm; UPSes are opened from the Fleet Dashboard's UPSes card and managed from Console > Management > UPSes, and old `upses.php?action=view`/`dashboard` links redirect to the tab
* feature: Introduce the Fleet Dashboard and per-UPS Dashboards built on Cacti's Card API, with gauges, min/avg/max bullet charts from the UPS's RRD files, the UPS's graphs, sortable tables, in-place timespan changes and auto-refresh through Cacti's page timer
* feature: Add a Site dropdown to the Fleet Dashboard that scopes every card to the UPSes of one Site (or those without a Site) and is remembered per user
* feature: Add support for monitoring UPSes through Network UPS Tools (NUT), including NUT TLS with self-signed certificates
* feature: Switch from using apcaccess to a native sockets based TCP client for apcupsd targets
* feature: Estimate each UPS's power draw as nominal power x load % for UPSes that do not report real wattage
* feature: Add a per-UPS Timeout (seconds) setting, 5 by default and limited to 1-120
* feature: Check UPS devices for missing graphs once a day, and on demand with `poller_apcupsd.php --graphs`, creating only graphs whose data sources return valid data and listing them in `--debug` output
* feature: Add a "Run Graph Automation" action to the UPSes list bulk-action dropdown
* feature: Allow Enable and Disable from the UPSes UI
* feature: Add a Cacti Device ID (DID) column to the UPSes list
* feature#2: Provide Site and Location filters when viewing UPSes
* feature: Add the missing language catalogs to match Cacti's 42 locales
* feature: Remove files listed as tombstones in `manifest.json`, and the `tests/` tree, from the plugin directory on upgrade
* dev: Move the schema and library files into includes/
* dev: Sync css/card-widgets.css and js/cards.js with the Cacti core Card API (Cacti/cacti#8928, Cacti/cacti#9088, Cacti/cacti#9095, Cacti/cacti#9322, Cacti/cacti#9323)
* dev: PHPStan level 8 typing pass, and PHPDoc blocks for every function
* dev: Add Pest unit, security and integration tests, and enforce patch coverage of changed lines in CI
* dev: Validate the translation template in CI and drop source line numbers from it
* dev: Test PHP 8.2 through 8.6 in CI, pin the database image, shared test dependencies and third-party actions, and run the CI poller with the shared runner group
* dev: Normalize line endings to LF, refresh the README release/source compatibility and installation guidance, and move the coding agent instructions to AGENTS.md

--- 1.2 ---

* issue: Fix issue with replication full sync errors
* issue: A new UPS was not being polled due to a SQL error
* feature: Provide more output when running poller_apcupsd.php --debug

--- 1.1 ---

* feature#3: When changing UPS snmp and other settings on the UPS edit page, transfer those changes to the Cacti device
* feature: Support the 'ONLINE SLAVE' status as being a good status
* feature: Add the unknown column MASTER or ups_master to the stats table
* issue#5: Initial table creation failed due to bogus defaults
* issue#6: Typo field name ups_abmtemp should be ups_ambtemp
* issue: Unable to locate apcaccess command path
* issue: Fix some minor GUI display issues
* issue: Dont run automation until you have some information in the stats table

--- 1.0 ---

* Initial Release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
