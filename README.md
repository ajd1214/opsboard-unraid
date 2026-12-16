# Opsboard for Unraid

A small Unraid page (Utilities → Opsboard) and Dashboard tile for the routine jobs on your server, in three tabs:
**Status**, **Jobs** and **History** (Status and History need the optional `status` settings below).

- **Self-check (optional):** a button that runs your own check script, and a table of its last result
  (PASS / WARN / FAIL / MANUAL per item). The Dashboard tile shows it at a glance.
- **Jobs:** each job has a **Dry run / check** button and, if you give it one, a **GO** (and optionally a
  **Roll back**). GO unlocks only for a while after a finished dry run of the same job, and that is enforced
  on the server, not just in the browser. Output streams into the card.

Opening the page runs nothing. The page can only start the jobs listed in your settings file: a request only
picks a job and a mode, never a command.

## Install

Plugins → Install Plugin, paste:

```
https://raw.githubusercontent.com/ajd1214/opsboard-unraid/main/opsboard.plg
```

Updates then show on the Plugins tab like any other plugin.

## Settings: `/boot/config/plugins/opsboard/opsboard.json`

Opsboard has no settings page on purpose: the file is meant to be written by your own scripts' installer, so
the buttons always match the scripts they run. Without the file the page says so and the tile is hidden.

```json
{
  "title": "My Server Ops",
  "go_window_minutes": 30,
  "check": {
    "label": "Run all checks",
    "run": "us:my-self-check",
    "result_file": "/mnt/cache/appdata/my-ops/last.json",
    "note": "MANUAL items are hand checks."
  },
  "jobs": [
    { "key": "docker_cln", "label": "Docker housekeeping", "desc": "Removes dangling images.",
      "dry": "us:docker-housekeeping-check", "go": "us:docker-housekeeping-go" },
    { "key": "unraid_upd", "label": "Unraid update check", "desc": "Check only.",
      "dry": "cmd:/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/unraidcheck" },
    { "key": "ca_upd", "label": "Container updates", "desc": "Runs Auto Update Applications now.",
      "dry": "us:docker-pull-check",
      "go": "cmd:php /usr/local/emhttp/plugins/ca.update.applications/scripts/updateDocker.php",
      "go_if_file": "/usr/local/emhttp/plugins/ca.update.applications/scripts/updateDocker.php" }
  ]
}
```

- `key`: lowercase letters, digits and `_`. Jobs with any other key are ignored.
- `dry`, `go`, `rollback`: `us:<folder>` runs that User Scripts entry
  (`/boot/config/plugins/user.scripts/scripts/<folder>/script`); `cmd:<command>` runs a fixed command.
  A job without `go` is check-only.
- `<mode>_if_file`: that mode only exists when the file does (for jobs that depend on another plugin).
- `apps` (optional): each becomes a tab showing that web screen, loaded only when you open the tab:
  `{"key": "unearth", "label": "Unearth", "desc": "Recovery bench", "url": "http://192.168.1.61:8765/"}`, or instead of
  `url` a `link_file`: JSON the app writes itself (`{"url": ..., "probe": ..., "at": <unix time>}`), so a changing
  address or access key never goes into these settings. The tab shows ONLINE / OFFLINE (a quick connect to the
  app's host and port) and an **Open in a new tab** link. A browser won't show an http app inside an https page:
  if Unraid is open over https, use the link.
- `check.result_file`: JSON your check script writes:
  `{"result": "short summary", "at": "<ISO time>", "checks": [{"item": 1, "name": "...", "status": "PASS", "detail": "..."}]}`.
  The banner colour comes from the statuses: any FAIL is red, any WARN is amber, otherwise green.

Commands run as root, so treat the settings file like a script: only root should write it (the flash drive
is root-only on Unraid).

## Status and History tabs (optional): `"status"` in the settings

The Status tab shows how every job last went, from files your own scripts write. Opsboard only reads them;
opening the page runs nothing. Without a `status` section the page is the Jobs list, as before.

```json
"status": {
  "dir": "/mnt/cache/appdata/my-ops/status",
  "grace_minutes": 15,
  "manual_days": 7,
  "fill_warn": 75, "fill_alert": 80,
  "fills": [ { "label": "cache", "path": "/mnt/cache", "note": "appdata" } ],
  "pins":  [ { "group": "Backups", "label": "Offsite copy", "level": "off", "text": "Not set up yet." } ],
  "hide_groups": []
}
```

Files in `dir` (ids: lower case letters, digits and `-`):

- `_catalog.json`: `{"jobs": [{"id", "name", "group", "schedule", "desc"}]}`. `schedule` is a 5-field cron line,
  `start` or `disabled` (manual). Every job listed here gets a row; a manual job shows only if it ran in the
  last `manual_days` days.
- `<id>.json`, the latest run: `{"state": "running"|"done", "started", "finished", "pid", "rc", "duration",
  "level": "ok"|"warn"|"fail"|"skip", "summary", "metrics": {"name": number}, "spark": "name"}` (times in epoch seconds).
- `<id>.hist`, one line per finished run, tab-separated: `finished  rc  duration  level  summary  metrics-json`.
  The trend line and the History chart use the `spark` metric (or the run time when there is none).

A scheduled job is **MISSED** when it has not started since its last scheduled time (plus `grace_minutes`).
A `running` record whose process is gone shows as **STOPPED**. Fill bars use statfs only, so they never wake a
sleeping disk. Pins are fixed notes you want in a group (for example a job you turned off on purpose).

## Job groups and switch jobs

- Any job may carry `"group": "..."`: the Jobs tab then shows a heading per group, in the order groups first appear.
- A **switch job** (`"kind": "switch"`) turns something ON or OFF by running one of two commands, and shows its
  state read from files another tool keeps current. No dry run is needed. Its state also shows as a row in its
  group on the Status tab (not counted in the totals).

```json
{ "key": "fastlane", "kind": "switch", "group": "Recovery", "label": "Fast Lane",
  "on": "us:040-fast-lane-on", "off": "us:050-fast-lane-off",
  "state": { "dir": "/mnt/cache/agent", "flag": "fastlane",
             "version_file": "version", "min_version": 9, "below_min_note": "older versions keep it on",
             "heartbeat_file": "heartbeat", "heartbeat_label": "Relay", "stale_seconds": 300,
             "fields": [ { "label": "Share", "file": "share_mode", "map": { "array": "Array only" } },
                         { "label": "Waiting", "file": "queue", "format": "files_bytes", "empty": "nothing" } ] } }
```

`flag` present = ON. Below `min_version`, without the state folder, or without both commands it shows NOT INSTALLED
(buttons off). A heartbeat older than `stale_seconds` turns the row amber with "NOT RUNNING". `files_bytes` reads
`<files> <bytes>`. Reading the state runs nothing.

## Build

`./build.sh` packs `src/` into `packages/opsboard-<version>.txz` and writes its SHA256 into `opsboard.plg`.
Bump the version in `opsboard.plg` first and add a `###<version>` note under `<CHANGES>`.

## License

MIT (see LICENSE).
