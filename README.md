# apcupsd

UPS Monitor collects readings from apcupsd network information servers (NIS),
Network UPS Tools (NUT) servers and supported SNMP agents. Cacti stores the
latest sample for each UPS and uses its linked device for graphs and alerts.

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_apcupsd/blob/develop/INFO) | 2.0.3 | 1.2.29 |
| [Published v2.0.2](https://github.com/Cacti/plugin_apcupsd/releases/tag/v2.0.2) | 2.0.2 | 1.2.29 |
| [Published v2.0.1](https://github.com/Cacti/plugin_apcupsd/releases/tag/v2.0.1) | 2.0.1 | 1.2.29 |
| [Published v2.0](https://github.com/Cacti/plugin_apcupsd/releases/tag/v2.0) | 2.0 | 1.2.29 |
| [Published v1.2](https://github.com/Cacti/plugin_apcupsd/releases/tag/v1.2) | 1.2 | 1.2.24 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/apcupsd`**, using the directory
name `apcupsd` rather than `plugin_apcupsd`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_apcupsd/blob/develop/CHANGELOG.md) for the version history.

## Reading UPS status

A failed poll immediately removes the last good measurements from live totals.
If the collector stops, readings expire after two polling intervals. The UPS
remains visible. An on-battery response and a measured zero are both valid.
The last successful sample remains in the database for diagnosis. Historical
RRD data is unchanged.

The poller logs attempted, successful, failed and stale counts, the oldest
sample age in seconds and whether the collector skipped work. An interrupted
graph check retries on the next poll. A completed check runs daily.

## Features

* Three collector types: `apcupsd` (via the native apcupsd network protocol),
  SNMP, and NUT (via the native NUT network protocol)

* Fleet and per-UPS dashboards, with sortable tables, under their own UPS
  top tab.  The Fleet Dashboard has a multi-select Site filter that scopes
  every card to the UPSes of the chosen Sites and/or those without a Site.
  Its first option, All Sites, clears the others when picked, is cleared when
  another option is picked, and comes back when nothing is left selected.  It
  uses Cacti's own select2 "N Selected" widget where Cacti ships select2 and
  jquery.multiselect on older releases.  Its UPSes card opens
  each UPS's dashboard.  Viewing the dashboards needs the `View UPS Dashboards`
  permission; adding and editing UPSes stays under Console > Management >
  UPSes with the `Manage UPS's` permission.  A user who may manage UPSes sees
  every UPS on the dashboards, as on the UPSes page; anyone else sees only the
  UPSes whose Cacti Device their device permissions allow, and no UPS that has
  no Device yet.  When the permission is first added, it is given to Cacti's
  administrator account and to every user and user group who could manage
  UPSes.

* Fleet Dashboard cards as Intropage panels (see below)

## Intropage integration

When the Intropage plugin is installed, apcupsd registers each Fleet Dashboard
card as an Intropage panel through Intropage's panel registration API, so they
can be granted to users and added to Intropage dashboards like Intropage's own
panels.  Without Intropage nothing is registered and the plugin works as
before.

| Panel id | Title | Width |
| --- | --- | --- |
| `apcupsd_fleet_overview` | Fleet Overview | one column (quarter-panel) |
| `apcupsd_fleet_status` | Status Distribution | one column (quarter-panel) |
| `apcupsd_fleet_readings` | Fleet Readings | one column (quarter-panel) |
| `apcupsd_fleet_power` | Fleet Power | one column (quarter-panel) |
| `apcupsd_fleet_gauges` | Fleet Gauges | one column (quarter-panel) |
| `apcupsd_fleet_upses` | UPSes | two columns (half-panel) |

* The panels are registered on install, re-synced on every poller run (a
  hash-checked no-op when nothing changed) and withdrawn on uninstall.

* Every panel is a per-user panel (`PANEL_USER`) refreshed every 5 minutes.
  It needs the `View UPS Dashboards` permission and, like the dashboards, shows
  every UPS to a user who may manage UPSes and otherwise only the UPSes whose
  Cacti Device the user's device permissions allow.  The panel alarm follows
  the card: red when a UPS is on battery or a reading is critical, yellow for
  other non-online states or warning readings, green when all is well, and grey
  when there is nothing to show.

* Intropage loads only the shared Card API stylesheets, so each panel links
  `css/intropage.css`, which holds only the apcupsd-scoped rules the card
  bodies use (`css/apcupsd.css` also styles core classes and is not linked).

* Every panel registers at Intropage's normal height and fits its body to the
  same row budget as Intropage's own panels: the user's `Number of lines`
  setting (5 by default), doubled or tripled when the panel is made taller.
  Table and bar rows count one row each, tiles two to a row and gauges two to
  a row at three rows each; captions and the UPSes total row are dropped first,
  and whatever is left out is summed up in one `+N more` link to the Fleet
  Dashboard.

* A panel whose HTML would exceed 60000 bytes (a very large UPSes table) shows
  a link to the Fleet Dashboard instead.

* Each panel declares a `site` request variable, of type `numeric_list` when
  the installed Intropage supports it, otherwise `string` (upgrading Intropage
  re-registers the panels with the new type).  When Intropage passes `$panel['vars']['site']`
  (an array of ints or a comma-separated string), the panel is scoped to those
  Sites: `-1` or empty is All Sites, `0` is No Site (UPSes without a Site or
  whose Site was deleted), a positive value is a Site id, and values combine
  (for example `3,7,0`).  The plugin always hands its render to
  `save_panel_result()`; Intropage decides whether to persist it, keeping a
  dashboard-filtered render (`$panel['transient']`) for that request only, so
  it never overwrites the stored result.  The Fleet Dashboard's own Site filter uses the same
  `site` contract and remembers the selection per user.

## Cacti compatibility

If you are running a version of Cacti below 1.2.31, please add the function
below to the `applySkin()` function in `include/layout.js` to enable the Cancel
buttons on forms to work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Installation

Copy the plugin to `plugins/apcupsd` on the main server and each collector.
Install and enable **UPS Monitor** in Plugin Management. The collector speaks
NIS and NUT directly over TCP. Neither client tool is required.

To monitor an `apcupsd` UPS, the `apcupsd` daemon on the UPS host must have its
network information server enabled (`NETSERVER on`, the default, on port 3551
unless `NISPORT` says otherwise) and the Cacti poller must be able to reach it:

* `NISIP` in `apcupsd.conf` is the address of the network interface the daemon
  *listens* on, not a list of clients that are allowed in.  The default,
  `0.0.0.0`, listens on every interface.  If it is set to `127.0.0.1`, the
  daemon only accepts connections from the UPS host itself and a remote poller
  cannot connect, so set it to the UPS host's own reachable address (or leave
  the default).  Do not put the poller's address there: the daemon would try to
  bind to an address it does not own and stop serving.

* Allowing the poller in is done outside `apcupsd.conf`: open TCP port 3551 to
  the poller in the UPS host's firewall, or, if your `apcupsd` was built with
  TCP Wrappers support, add a rule for the poller to `/etc/hosts.allow`.  The
  network information server has no authentication and is read-only, so only
  expose it to networks you trust.

After you have installed the plugin, install the Device Package in the 
templates folder (`templates/UPS_UPSD_Device.xml.gz`) from Console > 
Import/Export > Import Package.  This Device Template, `UPS - UPSD Device`, 
will be used for showing available graphs.

The package's graph templates cover battery charge, battery voltage, time
left, load in percent and in estimated watts (load percent times the UPS's
nominal power), line and output voltages, line frequency, internal
temperature, ambient temperature and humidity, time on battery and power
status (on-battery periods are marked on the graph), and battery times.  The
`- Thresholds` variants of the battery charge, time left, battery voltage and
voltage graphs also draw the UPS's shutdown charge and time settings or its
nominal voltages as dashed lines.

If you are upgrading from an earlier Device Package, import the new one and
then select the `UPS - UPSD Device` Device Template under Console > Templates >
Device and run its `Sync Devices` action.  Importing the package adds the new
Graph Templates to the Device Template, but only syncing adds them to UPS
devices that already exist, which the daily graph check below needs before it
can create their graphs.

**Check the graph reader before importing.** The signed package contains an
older `scripts/ss_upsd.php`. Until a refreshed package is available, use the
reader for your Cacti branch on each collector. See
[Cacti 1.2.x #10195](https://github.com/Cacti/cacti/pull/10195) or
[develop #10194](https://github.com/Cacti/cacti/pull/10194). Deselect the
bundled script in the import preview to keep the corrected reader. An older reader
can continue graphing expired samples or select a disabled UPS. Verify a
failed poll produces `U` for the affected data source.

The dashboards read each reading's min, average and max from the RRD files of
the UPS's Cacti Device, so the device needs its graphs.  They are created when
the device is first added, but if a device has none (for example the Device
Package was imported afterwards), tick the UPS on the UPSes page and choose
`Run Graph Automation` from the action dropdown.  It runs Cacti's graph
automation for the linked device, the same as `Apply Automation Rules` on the
Devices page, and leaves graphs that already exist alone.  It needs the
`Sites/Devices/Data` permission.

The data collector also checks every enabled UPS's device for missing graphs
once a day.  Before a graph is created from one of the device's Graph
Templates, its data sources are validated with the same check Cacti's graph
automation uses, so templates the UPS returns no data for (for example a
temperature graph for a UPS without a temperature sensor) are skipped and tried
again the next day.  Remote data collectors validate against the readings they
collected and create the graphs in the main Cacti database, so a collector
that is offline skips the check until it reconnects.  To run the check right
away, run the poller by hand with `--graphs`:

```shell
php plugins/apcupsd/poller_apcupsd.php --graphs
```

### Upgrading to 2.0.3

1. Back up both UPS tables. Upgrade the main server and all collectors
   together, then run a full sync. Keep their clocks synchronized. Main owns
   device links and configuration. Reconnection replays newer samples only
   for the same assignment and configuration. On Cacti 1.2.29, sync one
   collector per invocation with `php cli/poller_replicate.php --poller=N`
   (replace N with its ID). That version can reuse table metadata across
   collectors in one process, especially during a mixed-schema upgrade.
2. Review SNMP ports saved as 255. Older schemas could clip larger values.
   Confirm the port with the device administrator and re-enter it if needed.
   The supported range is 1 through 65535. Missing OIDs are retried before
   being skipped. Discovery runs again after three poll intervals, a failure
   or **Reset Detection**.
3. Check for shared devices with the query below. Keep the intended historical
   link and unlink the others before assigning separate devices. New copies
   start disabled and unlinked. To transfer a UPS, unlink it, change the
   collector assignment and link a device on that collector. Sync both
   collectors. The next successful poll can also create a missing device
   when the template is installed.

```sql
SELECT host_id, COUNT(*) AS linked_ups
FROM apcupsd_ups
WHERE host_id > 0
GROUP BY host_id
HAVING COUNT(*) > 1;
```

### Locks and high availability

The plugin serializes collection per poller, device linking on main and
graph creation. It uses the Cacti process registry when it can enforce
exclusive ownership across hosts. Older installations use named locks.
A named lock lives on one database server, so it
is neither shared by the nodes of a Galera cluster or a proxy that spreads
connections over them, nor kept across a failover.

| Cacti version | Lock used |
| --- | --- |
| 1.3.0 and later | The process registry, once the 1.3.0 upgrade has converted the `processes` table to InnoDB with its unique `task` key and per-host rows (Cacti/cacti#9353) |
| A 1.2.x release that includes Cacti/cacti#9360 | The process registry, which that release converts itself |
| 1.2.29 to 1.2.32 | `GET_LOCK()` |

On 1.2.x releases without Cacti/cacti#9360, poller maintenance removes every
registry row whose process is not running on its own host, including the live
row of a process on another host, so two hosts could hold the same task.
Apcupsd therefore keeps its named lock there, which is only safe when every
Cacti connection goes to one database server.  No manual change to the
`processes` table is needed or used.

A collector renews its registry entry before publishing each sample and releases it
when it finishes, also when the run ends in a fatal error.  An entry that is
not renewed for 10 minutes, for example because its process was killed, is
treated as abandoned and the next run takes the task over.  Each holder
releases only the registry row it won, by its row id, so a holder whose entry
expired cannot release a successor that runs under the same pid on another
host.

## Monitoring UPS' with NUT

Support for Network UPS Tools (NUT) is new in version 1.4.0.  The plugin talks
to the NUT `upsd` data server directly with a native PHP implementation of the
NUT network protocol, so the NUT client tools (`upsc`) do not have to be
installed on the Cacti poller, and `curl` is not involved.  The only
requirement is that the poller can open a TCP connection to `upsd`, which
listens on port 3493 by default.

To add a NUT UPS, go to the UPSes page, add a UPS, and choose the `NUT Based`
type:

* **Hostname** and **TCP Port**: the host running `upsd` and its port (3493).

* **NUT UPS Name**: the name of the UPS on that server, as listed by
  `upsc -l <host>` (the `ups` in `ups@host`).  One `upsd` can serve several
  UPS', so add one UPS here for each of them.

* **NUT Username** and **NUT Password**: optional.  NUT servers have always
  allowed anonymous read-only access and that is how they are normally
  monitored, so leave these blank unless your `upsd.users` is set up to require
  authentication.  A user with no actions is enough, as the plugin only reads
  data.  The password is stored in the Cacti database the same way SNMP
  community strings and passwords are.  The edit form never shows a saved
  NUT password, SNMP v3 password or privacy passphrase: leave the field blank
  to keep it, or type a new one to replace it.  Enter it again when you change
  the UPS type, hostname, port, SNMP version or TLS option; the saved one is
  not used for the new connection.

* **Use TLS (STARTTLS)**: encrypts the connection before any credentials are
  sent (the `openssl` PHP extension is required).  The NUT server must support
  TLS 1.2 or later.  The server certificate and
  host name are verified, so by default the certificate must be trusted by the
  Cacti poller.  For a homelab with a self-signed certificate there are two
  ways around that:

  * **CA / Certificate File** (recommended): the full path, on the poller, to a
    PEM file holding the CA certificate, or the self-signed server certificate
    itself (for example `/etc/nut/upsd.pem` copied from the NUT server).  The
    server is still authenticated against that file, and the Hostname must
    match a name in the certificate.

  * **Allow Self-Signed Certificate** with **Certificate SHA-256
    Fingerprint**: pins the server's certificate instead of checking it against
    a CA.  The host name is not checked, but any certificate whose fingerprint
    differs is refused.  Print the fingerprint on the NUT server with
    `openssl x509 -noout -fingerprint -sha256 -in upsd.pem` and paste the
    result.  The fingerprint is required: a self-signed certificate is not
    accepted without one, and it must be updated when the certificate is
    renewed.

* **Timeout (seconds)**: how long the poller waits for the NUT server, from 1
  to 120 seconds (5 by default).  It bounds the connection attempt and each
  reply, and the connection plus the whole conversation together never take
  longer than twice the timeout, so an unresponsive server cannot hold up the
  poller.  The same setting and bounds apply to `apcupsd` UPS'.  SNMP UPS' keep
  using the SNMP timeout.

On the NUT server, `upsd` only listens on localhost by default.  To let a
Cacti poller reach it, add a `LISTEN` line to `upsd.conf` (for example
`LISTEN 0.0.0.0 3493`), restart `upsd`, and allow the poller through the
firewall.

NUT reports power state with short flags.  These are translated into the
`apcupsd` vocabulary when the data is saved (`OL` becomes `ONLINE`, `OB` becomes
`ONBATT`, `LB` becomes `LOWBATT`, `RB` becomes `REPLACEBATT`, and `OVER`
becomes `OVERLOAD`), so the dashboards and fleet totals treat NUT and `apcupsd`
UPS' the same way.  A Cacti device is created for each NUT UPS automatically,
the same as for `apcupsd` UPS'.

## Running the tests

Use a disposable Cacti 1.2.x checkout with its locked dependencies installed.
The plugin CI workflow pins the Cacti plugin harness in `tools_ref`. Its Pest 3
and PHPUnit 11 run on PHP 8.2. The same tests run on Pest 4 and PHPUnit 12
with PHP 8.3 or later. Keep test dependencies outside this plugin.

From the Cacti root, set `CACTI_PEST_BIN` to the harness's Pest executable.
Set `UPS_TESTS` to the plugin's tests directory **relative to the harness
Composer root** so Pest discovers `tests/Pest.php`. For example, if the
harness and Cacti checkouts are siblings named `harness` and `cacti`, run

```sh
export CACTI_PEST_BIN="$PWD/../harness/vendor/bin/pest"
export UPS_TESTS=../cacti/plugins/apcupsd/tests
"$CACTI_PEST_BIN" --test-directory="$UPS_TESTS" --configuration="$PWD/plugins/apcupsd/phpunit.xml"
node plugins/apcupsd/tests/js/page_refresh.cjs
node plugins/apcupsd/tests/js/site_filter.cjs
```

Add `--parallel --processes=3` for independent files or
`--order-by=random --random-order-seed=314159` to reproduce an order.

Run the database suite in a separate process. Set `CACTI_E2E_DB_HOST`,
`CACTI_E2E_DB_PORT`, `CACTI_E2E_DB_NAME`, `CACTI_E2E_DB_USER` and
`CACTI_E2E_DB_PASS` for a **disposable** MariaDB or MySQL instance with the plugin installed.
Each case copies the installed schema into private temporary tables. Use a separate
server for concurrent database runs because named locks are server-wide.

```sh
"$CACTI_PEST_BIN" --test-directory="$UPS_TESTS" --configuration="$PWD/plugins/apcupsd/tests/phpunit-database.xml"
```

The reconnect test normally uses two connections to the disposable server.
For separate servers, install the same plugin on both. Set
`UPS_COLLECTOR_DB_HOST`, `UPS_COLLECTOR_DB_PORT`, `UPS_COLLECTOR_DB_NAME`,
`UPS_COLLECTOR_DB_USER` and `UPS_COLLECTOR_DB_PASS` for the second server.
The test changes the collector connection state, replays offline samples
and verifies graph ownership after a second sync. It uses test doubles for
the UPS response, device API and graph creation.

CI also runs the installed poller with `--graphs` and merges its Clover
report with both Pest reports before checking changed lines.

## Limitations

The SNMP field map targets APC devices. Measured real power (`ups.realpower`) is reported by many NUT UPS' but is not
stored yet; the plugin continues to estimate watts from the nominal power
rating and the load.

Got any ideas or complaints, please log an issue on GitHub.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
