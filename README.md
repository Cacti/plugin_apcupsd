# apcupsd

This plugin is to be used to track UPS status from the `apcupsd` daemon, from
the Network UPS Tools (NUT) `upsd` server, as well as from SNMP enabled UPS'.
The `apcupsd` daemon is able to provide information on APC and other types of
UPS' over various network typologies such as USB, Modbus, Ethernet, etc.  NUT
provides the same for a very wide range of UPS vendors.  I have added basic
SNMP support in order to provide direct access to certain models over the SNMP
protocol thus removing the need for an `apcupsd` host to provide the monitoring
details as well.

Each `apcupsd` UPS is defined by a network address and port name.  Cacti asks
the `apcupsd` daemon for its status over the apcupsd network protocol and stores
it in the Cacti database for `apcupsd` enabled UPS'.  The data stored in the
Cacti database can be used for Reporting, Graphing, and Alerting.

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_apcupsd/blob/develop/INFO) | 1.4.1 | 1.2.29 |
| [Published v1.2](https://github.com/Cacti/plugin_apcupsd/releases/tag/v1.2) | 1.2 | 1.2.24 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/apcupsd`**, using the directory
name `apcupsd` rather than `plugin_apcupsd`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_apcupsd/blob/develop/CHANGELOG.md) for the version history.

## Purpose

This plugin allows Cacti Administrators to easily track their Data Center
UPS's that do not support SNMP protocol, but that are supported by the
APCUPSD daemon or by NUT.

## Features

* Track UPS status'

* Log information to Cacti database

* Three collector types: `apcupsd` (via the native apcupsd network protocol),
  SNMP, and NUT (via the native NUT network protocol)

* Fleet and per-UPS dashboards, with sortable tables, under their own APC UPS
  top tab.  The Fleet Dashboard has a Site dropdown that scopes every card to
  the UPSes of one Site (or those without a Site), and its UPSes card opens
  each UPS's dashboard.  Viewing the dashboards needs the `View UPS Dashboards`
  permission; adding and editing UPSes stays under Console > Management >
  UPSes with the `Manage UPS's` permission.  On upgrade, everyone who could
  manage UPSes is also given `View UPS Dashboards`.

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

Install just like any other plugin, just throw it in the plugin directory, and
Install and Enabled from the Plugin Management Interface.  Neither `apcupsd`,
`apcaccess` nor NUT need to be installed on the Cacti poller: both are spoken
to over the network by the plugin itself.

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
templates folder from Console > Import/Export > Import Package.  This 
Device Template will be used for showing available graphs.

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

### Locks and high availability

Apcupsd keeps the work that must not run twice at once (the daily check for
missing graphs, `--graphs` runs and the UPSes page's `Run Graph Automation`
action, which all create graphs) in Cacti's process registry rather than in
`GET_LOCK()`.  A named lock lives on one database server, so it is neither
shared by the nodes of a Galera cluster or a proxy that spreads connections
over them, nor kept across a failover.  The registry is a table in the Cacti
database, so it is shared by every node once it is InnoDB with a unique key on
the task.  Until then Apcupsd keeps its named locks, which are only safe when
every Cacti connection goes to one database server.

Each holder releases only the registry row it won, by its row id, so a holder
whose entry expired cannot release a successor that runs under the same pid on
another host.  With more than one Cacti host sharing the database, use a Cacti
release whose poller maintenance only prunes its own host's registry entries
(Cacti/cacti#9353), as otherwise one host's maintenance can remove another
host's live entry.

#### The process registry must be InnoDB in an HA setup

| Cacti version | `processes` table | Action |
| --- | --- | --- |
| 1.2.32 and later 1.2.x | Converted to InnoDB with the unique `task` key by Cacti itself | None |
| 1.3.0 and later | Converted to InnoDB with the unique `task` key by the 1.3.0 upgrade, which also records each row's host | None |
| 1.2.29 to 1.2.31 | Created as `MEMORY`, keyed on the pid | Convert it by hand, as below, before relying on Apcupsd's locks in an HA setup |

On Cacti 1.2.29, 1.2.30 or 1.2.31 only, run the same change that 1.2.32 makes,
once, against the Cacti database, on one node and while the poller is stopped
(between cycles).  The statements run in this order because Galera does not
replicate changes to the rows of a `MEMORY` table: the table is made InnoDB
first, so the `DELETE` that follows replicates to every node.  The `DELETE`
keeps the newest row of any task registered twice, as the unique key can not
be added while duplicates exist:

```sql
ALTER TABLE processes ENGINE=InnoDB;

DELETE older
	FROM processes AS older
	INNER JOIN processes AS newer
	ON older.tasktype = newer.tasktype
	AND older.taskname = newer.taskname
	AND older.taskid = newer.taskid
	AND older.id < newer.id;

ALTER TABLE processes ADD UNIQUE KEY `task` (`tasktype`, `taskname`, `taskid`);
```

Each node converts its own `MEMORY` rows, and the `DELETE` replicates the rows
it removed rather than its condition, so nodes that held different
registrations still differ afterwards.  On a Galera cluster, stop the poller on
every Cacti host and run `TRUNCATE TABLE processes;` in place of the `DELETE`,
which empties the registry on every node before the key is added.  The registry
only holds short-lived entries, so nothing is lost.

Check the result with:

```sql
SELECT t.ENGINE,
	(SELECT COUNT(*)
		FROM information_schema.STATISTICS AS s
		WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
		AND s.TABLE_NAME = t.TABLE_NAME
		AND s.INDEX_NAME = 'task'
		AND s.NON_UNIQUE = 0) AS task_key
	FROM information_schema.TABLES AS t
	WHERE t.TABLE_SCHEMA = SCHEMA()
	AND t.TABLE_NAME = 'processes';
```

which should report `InnoDB` and a `task_key` of 3.  Apcupsd detects the
converted table and uses the registry from then on.  Do not run it on other
Cacti versions: later ones convert the table themselves.  A single database
server without failover does not need the change.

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
  community strings and passwords are.

* **Use TLS (STARTTLS)**: encrypts the connection before any credentials are
  sent (the `openssl` PHP extension is required).  The server certificate and
  host name are verified, so by default the certificate must be trusted by the
  Cacti poller.  For a homelab with a self-signed certificate there are two
  ways around that:

  * **CA / Certificate File** (recommended): the full path, on the poller, to a
    PEM file holding the CA certificate, or the self-signed server certificate
    itself (for example `/etc/nut/upsd.pem` copied from the NUT server).  The
    server is still authenticated against that file, and the Hostname must
    match a name in the certificate.

  * **Allow Self-Signed Certificate**: accepts any certificate without
    checking it.  The connection is encrypted but the server's identity is not
    verified, so a man-in-the-middle could still read the NUT credentials.  Use
    it only on a network you trust, and prefer the certificate file.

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

## Possible Bugs

If you figure out this problem, see the Cacti forums!

## Future Changes

Currently the SNMP based collection is functional but only covering APC UPS'.  
I will likely fix that in the next release.  Need some help from others.

Measured real power (`ups.realpower`) is reported by many NUT UPS' but is not
stored yet; the plugin continues to estimate watts from the nominal power
rating and the load.

Got any ideas or complaints, please log an issue on GitHub.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
