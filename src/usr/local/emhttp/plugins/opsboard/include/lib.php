<?php
// Opsboard shared helpers: settings, the list of jobs the page may start, job state.
//
// Everything specific to a server lives in one settings file on the flash drive (OB_CFG), written by
// root (for example by your own scripts' installer). The page can only start what that file lists:
// nothing from a request is ever put into a command line, only a job key and a mode, both checked
// against the settings.

const OB_CFG = '/boot/config/plugins/opsboard/opsboard.json';
const OB_US  = '/boot/config/plugins/user.scripts/scripts';
const OB_RUN = '/tmp/opsboard';                     // job logs, pid files, finished markers (RAM)
const OB_MODES = ['dry', 'go', 'rollback', 'on', 'off'];   // on/off: "switch" jobs only (no dry run needed)

function opb_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }

// The settings, or null when the file is missing or not valid JSON (the page then says so).
function opb_cfg() {
    static $c = false;
    if ($c === false) {
        $c = @json_decode((string)@file_get_contents(OB_CFG), true);
        if (!is_array($c)) $c = null;
    }
    return $c;
}
function opb_title()  { return (string)(opb_cfg()['title'] ?? 'Opsboard'); }
function opb_window() { return 60 * max(1, (int)(opb_cfg()['go_window_minutes'] ?? 30)); }   // GO needs a dry run this recent

// Jobs keyed by their key. Each: label, desc, and per mode a spec: "us:<User Scripts folder>" or
// "cmd:<fixed command>". A mode may name a file in "<mode>_if_file": the mode only exists when it does.
function opb_jobs() {
    $out = [];
    foreach ((opb_cfg()['jobs'] ?? []) as $j) {
        $k = (string)($j['key'] ?? '');
        if (!preg_match('/^[a-z0-9_]{1,40}$/', $k)) continue;
        $out[$k] = $j;
    }
    return $out;
}

// The command for a job's mode, or null if that mode doesn't exist on this server.
function opb_command($job, $mode) {
    $j = opb_jobs()[$job] ?? null;
    if (!$j || !in_array($mode, OB_MODES, true)) return null;
    $spec = (string)($j[$mode] ?? '');
    if ($spec === '') return null;
    $need = (string)($j[$mode . '_if_file'] ?? '');
    if ($need !== '' && !is_file($need)) return null;
    if (strncmp($spec, 'us:', 3) === 0) {
        $folder = substr($spec, 3);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $folder)) return null;
        $f = OB_US . '/' . $folder . '/script';
        return is_file($f) ? 'bash ' . escapeshellarg($f) : null;
    }
    if (strncmp($spec, 'cmd:', 4) === 0) return substr($spec, 4);   // fixed text from the settings, never from the request
    return null;
}

function opb_paths($job, $mode) {
    @mkdir(OB_RUN, 0755, true);
    $b = OB_RUN . "/$job.$mode";
    return ['log' => "$b.log", 'pid' => "$b.pid", 'done' => "$b.done"];
}
function opb_running($job, $mode) {
    $pid = (int)@file_get_contents(opb_paths($job, $mode)['pid']);
    return $pid > 0 && is_dir("/proc/$pid");
}
function opb_any_running($job) {
    foreach (OB_MODES as $m) if (opb_running($job, $m)) return $m;
    return null;
}
// Seconds since this job's dry run finished, or null if it never finished.
function opb_dry_age($job) {
    $p = opb_paths($job, 'dry');
    return is_file($p['done']) ? time() - (int)file_get_contents($p['done']) : null;
}

// Start a job detached. Output goes to its log; a finished marker is written at the end.
function opb_start($job, $mode, $cmd) {
    $p = opb_paths($job, $mode);
    @unlink($p['done']);
    $sh = 'cd /tmp; echo "== started $(date \'+%F %T\')"; ' . $cmd . '; rc=$?; echo; echo "== finished $(date \'+%F %T\'), exit $rc"; date +%s > ' . escapeshellarg($p['done']);
    $full = 'nohup setsid bash -c ' . escapeshellarg($sh) . ' > ' . escapeshellarg($p['log']) . ' 2>&1 < /dev/null & echo $!';
    $pid = (int)trim((string)shell_exec($full));
    file_put_contents($p['pid'], (string)$pid);
    return $pid;
}

function opb_tail($file, $lines = 300) {
    if (!is_file($file)) return '';
    $a = @file($file, FILE_IGNORE_NEW_LINES) ?: [];
    return implode("\n", array_slice($a, -$lines));
}

// ---- the self-check (optional): a job that writes a JSON result the page and Dashboard tile show.
// Result file: {"result": "...", "at": "<ISO time>", "checks": [{"item": 1, "name": "...", "status": "PASS|WARN|FAIL|MANUAL", "detail": "..."}]}
function opb_check()      { $c = opb_cfg()['check'] ?? null; return is_array($c) && !empty($c['run']) ? $c : null; }
function opb_last() {
    $c = opb_check(); if (!$c || empty($c['result_file'])) return null;
    $j = @json_decode((string)@file_get_contents($c['result_file']), true);
    return is_array($j) ? $j : null;
}
function opb_level($last) {   // fail if any FAIL, warn if any WARN, else ok; none if no result
    if (!$last) return 'none';
    $st = array_column($last['checks'] ?? [], 'status');
    if (in_array('FAIL', $st, true)) return 'fail';
    if (in_array('WARN', $st, true)) return 'warn';
    return 'ok';
}
function opb_check_command() {
    $c = opb_check(); if (!$c) return null;
    $spec = (string)$c['run'];
    if (strncmp($spec, 'us:', 3) === 0) {
        $folder = substr($spec, 3);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $folder)) return null;
        $f = OB_US . '/' . $folder . '/script';
        return is_file($f) ? 'bash ' . escapeshellarg($f) : null;
    }
    return strncmp($spec, 'cmd:', 4) === 0 ? substr($spec, 4) : null;
}
function opb_ago($iso) {
    $t = strtotime((string)$iso); if (!$t) return 'never';
    $s = time() - $t;
    if ($s < 120) return 'just now';
    if ($s < 7200) return intdiv($s, 60) . ' min ago';
    if ($s < 172800) return intdiv($s, 3600) . ' h ago';
    return intdiv($s, 86400) . ' days ago';
}

// ---- Status tab (optional): run records written on the server by its own wrapper script.
// Settings: "status": {"dir": "...", "fills": [...], "pins": [...], ...} (see the README). In that folder:
//   _catalog.json  {"jobs": [{"id","folder","name","group","schedule","desc"}]}   every job the tab lists
//   <id>.json      the latest run: state, started, finished, rc, duration, level, summary, metrics, spark
//   <id>.hist      one tab-separated line per finished run: finished rc duration level summary metrics-json
// Reading these never runs anything.
function opb_status_cfg() { $s = opb_cfg()['status'] ?? null; return is_array($s) && !empty($s['dir']) ? $s : null; }
function opb_sdir()       { return rtrim((string)(opb_status_cfg()['dir'] ?? ''), '/'); }
function opb_valid_id($id){ return is_string($id) && preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $id); }
function opb_json($f)     { $j = @json_decode((string)@file_get_contents($f), true); return is_array($j) ? $j : null; }
function opb_catalog()    { $c = opb_json(opb_sdir() . '/_catalog.json'); return $c['jobs'] ?? []; }
function opb_run($id)     { return opb_valid_id($id) ? opb_json(opb_sdir() . "/$id.json") : null; }

// Last N history lines of a job, oldest first: [finished, rc, duration, level, summary, metrics]
function opb_hist($id, $n = 30) {
    if (!opb_valid_id($id)) return [];
    $f = opb_sdir() . "/$id.hist";
    if (!is_file($f)) return [];
    $lines = array_slice(@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -$n);
    $out = [];
    foreach ($lines as $l) {
        $p = explode("\t", $l);
        if (count($p) < 6) continue;
        $out[] = ['at' => (int)$p[0], 'rc' => (int)$p[1], 'dur' => (int)$p[2], 'level' => $p[3], 'summary' => $p[4],
                  'metrics' => json_decode($p[5], true) ?: []];
    }
    return $out;
}

// ---- cron: the most recent minute at or before $t that the 5-field schedule fires (server time zone).
function opb_cron_field($f, $lo, $hi) {
    $ok = [];
    foreach (explode(',', $f) as $part) {
        $step = 1;
        if (strpos($part, '/') !== false) { [$part, $s] = explode('/', $part, 2); $step = max(1, (int)$s); }
        if ($part === '*') { $a = $lo; $b = $hi; }
        elseif (strpos($part, '-') !== false) { [$a, $b] = array_map('intval', explode('-', $part, 2)); }
        elseif (is_numeric($part)) { $a = (int)$part; $b = ($step > 1) ? $hi : $a; }
        else return null;
        for ($v = $a; $v <= $b; $v += $step) if ($v >= $lo && $v <= $hi + ($hi === 6 ? 1 : 0)) $ok[$v === 7 && $hi === 6 ? 0 : $v] = true;
    }
    return $ok;
}
function opb_cron_last($expr, $t) {
    $f = preg_split('/\s+/', trim((string)$expr));
    if (count($f) !== 5) return null;
    [$mi, $ho, $dm, $mo, $dw] = [opb_cron_field($f[0], 0, 59), opb_cron_field($f[1], 0, 23), opb_cron_field($f[2], 1, 31),
                                 opb_cron_field($f[3], 1, 12), opb_cron_field($f[4], 0, 6)];
    if (in_array(null, [$mi, $ho, $dm, $mo, $dw], true)) return null;
    $domAny = $f[2] === '*'; $dowAny = $f[4] === '*';
    $hours = array_keys($ho); rsort($hours); $mins = array_keys($mi); rsort($mins);
    $day = strtotime(date('Y-m-d 00:00:00', $t));
    for ($i = 0; $i < 40; $i++, $day = strtotime('-1 day', $day)) {
        [$y, $m, $d, $w] = array_map('intval', explode(' ', date('Y n j w', $day)));
        if (empty($mo[$m])) continue;
        $dmOk = !empty($dm[$d]); $dwOk = !empty($dw[$w]);
        $dayOk = ($domAny || $dowAny) ? ($dmOk && $dwOk) : ($dmOk || $dwOk);   // cron: both set = either matches
        if (!$dayOk) continue;
        foreach ($hours as $h) foreach ($mins as $mn) {
            $at = mktime($h, $mn, 0, $m, $d, $y);
            if ($at <= $t) return $at;
        }
    }
    return null;
}

// Every row the Status tab shows, grouped. A row: id, name, group, schedule, state, label, summary, last
// (epoch of the last start), dur, spark (svg points or ''), sparkLabel. States: ok warn fail skip missed running
// stopped waiting off. Manual jobs (schedule "disabled") show only when they ran in the last manual_days days.
function opb_status_rows() {
    $cfg = opb_status_cfg(); if (!$cfg) return [];
    $now = time();
    $grace = 60 * max(1, (int)($cfg['grace_minutes'] ?? 15));
    $manualDays = (int)($cfg['manual_days'] ?? 7);
    $hide = $cfg['hide_groups'] ?? [];
    $groups = [];
    foreach (opb_catalog() as $j) {
        $id = (string)($j['id'] ?? ''); if (!opb_valid_id($id)) continue;
        $g = (string)($j['group'] ?? 'Other'); if (in_array($g, $hide, true)) continue;
        $sched = (string)($j['schedule'] ?? 'disabled');
        $r = opb_run($id);
        $row = ['id' => $id, 'name' => (string)($j['name'] ?? $id), 'group' => $g, 'schedule' => $sched,
                'last' => (int)($r['started'] ?? 0), 'dur' => isset($r['duration']) ? (int)$r['duration'] : null,
                'summary' => (string)($r['summary'] ?? ''), 'spark' => '', 'sparkLabel' => ''];
        if ($sched === 'disabled' && (!$r || $now - (int)($r['started'] ?? 0) > $manualDays * 86400)) continue;
        if (!$r) { $row['state'] = 'waiting'; $row['summary'] = 'No run recorded yet'; }
        elseif (($r['state'] ?? '') === 'running') {
            $pid = (int)($r['pid'] ?? 0);
            if ($pid > 0 && is_dir("/proc/$pid")) { $row['state'] = 'running'; $row['summary'] = 'Running since ' . date('H:i', (int)$r['started']); }
            else { $row['state'] = 'stopped'; $row['summary'] = 'Stopped before it finished (reboot or killed)'; }
        } else $row['state'] = in_array($r['level'] ?? '', ['ok', 'warn', 'fail', 'skip'], true) ? $r['level'] : 'ok';
        if ($sched !== 'disabled' && $sched !== 'start' && $row['state'] !== 'running') {
            $due = opb_cron_last($sched, $now - $grace);
            if ($due !== null && $r && (int)($r['started'] ?? 0) < $due - 60) {
                $row['state'] = 'missed';
                $row['summary'] = 'Due ' . date('D H:i', $due) . ', last ran ' . ($row['last'] ? date('D H:i', $row['last']) : 'never') . ($row['summary'] !== '' ? ' · ' . $row['summary'] : '');
            }
        }
        if (!empty($r['spark'])) {
            $vals = [];
            foreach (opb_hist($id, 30) as $h) if (isset($h['metrics'][$r['spark']])) $vals[] = (float)$h['metrics'][$r['spark']];
            if (count($vals) >= 2) { $row['spark'] = opb_spark_points($vals, 110, 28); $row['sparkLabel'] = $r['spark'] . ': last ' . count($vals) . ' runs, now ' . end($vals); }
        }
        $groups[$g][] = $row;
    }
    foreach (opb_jobs() as $k => $j) {
        if (!opb_is_switch($j) || empty($j['group'])) continue;
        $w = opb_switch_state($k);
        $groups[(string)$j['group']][] = ['id' => '', 'name' => (string)($j['label'] ?? $k), 'group' => (string)$j['group'], 'schedule' => 'pinned',
            'state' => $w['level'], 'badge' => $w['badge'], 'summary' => $w['summary'], 'last' => 0, 'dur' => null, 'spark' => '', 'sparkLabel' => '', 'pin' => true];
    }
    foreach (($cfg['pins'] ?? []) as $p) {
        if (!is_array($p) || empty($p['label'])) continue;
        $g = (string)($p['group'] ?? 'Notes');
        $groups[$g][] = ['id' => '', 'name' => (string)$p['label'], 'group' => $g, 'schedule' => (string)($p['schedule'] ?? 'pinned'),
                         'state' => in_array($p['level'] ?? '', ['ok', 'warn', 'fail', 'off'], true) ? $p['level'] : 'off',
                         'summary' => (string)($p['text'] ?? ''), 'last' => 0, 'dur' => null, 'spark' => '', 'sparkLabel' => '', 'pin' => true];
    }
    return $groups;
}
function opb_spark_points($vals, $w, $h) {
    $mx = max($vals); $mn = min($vals); $rg = ($mx - $mn) ?: 1; $n = count($vals); $pts = [];
    foreach ($vals as $i => $v) $pts[] = round(1 + $i * ($w - 2) / ($n - 1), 1) . ',' . round($h - 2 - ($v - $mn) / $rg * ($h - 4), 1);
    return implode(' ', $pts);
}

// Storage fill bars: [{"label","path","note"}] from the settings. Uses statfs only (never wakes a sleeping disk).
function opb_fills() {
    $cfg = opb_status_cfg(); if (!$cfg) return [];
    $warn = (int)($cfg['fill_warn'] ?? 75); $alert = (int)($cfg['fill_alert'] ?? 80); $out = [];
    foreach (($cfg['fills'] ?? []) as $f) {
        $p = (string)($f['path'] ?? ''); if ($p === '' || !is_dir($p)) continue;
        $tot = @disk_total_space($p); $free = @disk_free_space($p);
        if (!$tot) continue;
        $pct = (int)round(100 * ($tot - $free) / $tot);
        $out[] = ['label' => (string)($f['label'] ?? $p), 'note' => (string)($f['note'] ?? ''), 'pct' => $pct,
                  'level' => $pct >= $alert ? 'fail' : ($pct >= $warn ? 'warn' : 'ok'),
                  'free' => opb_size($free), 'total' => opb_size($tot)];
    }
    return ['bars' => $out, 'alert' => $alert];
}
function opb_size($b) { $u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB']; $i = 0; while ($b >= 1024 && $i < 5) { $b /= 1024; $i++; } return round($b, $b < 10 ? 1 : 0) . ' ' . $u[$i]; }
function opb_dur($s) { if ($s === null) return ''; if ($s < 60) return "{$s}s"; if ($s < 3600) return intdiv($s, 60) . 'm ' . ($s % 60) . 's'; return intdiv($s, 3600) . 'h ' . intdiv($s % 3600, 60) . 'm'; }
function opb_when($t) { if (!$t) return '—'; return date('Y-m-d', $t) === date('Y-m-d') ? date('H:i', $t) : (time() - $t < 6 * 86400 ? date('D H:i', $t) : date('M j', $t)); }
function opb_sched_text($s) {
    if ($s === 'disabled') return 'manual'; if ($s === 'start') return 'at array start'; if ($s === 'pinned') return '';
    $f = preg_split('/\s+/', trim($s)); if (count($f) !== 5) return $s;
    [$m, $h, $dm, $mo, $dw] = $f; $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    if ($s === '* * * * *') return 'every minute';
    if (preg_match('#^\*/(\d+)$#', $m) && $h === '*' && $dm.$mo.$dw === '***') return 'every ' . substr($m, 2) . ' min';
    if (ctype_digit($m) && $h === '*' && $dm.$mo.$dw === '***') return 'hourly :' . sprintf('%02d', $m);
    if (ctype_digit($m) && preg_match('#^\*/(\d+)$#', $h, $x) && $dm.$mo.$dw === '***') return "every {$x[1]} h";
    if (ctype_digit($m) && preg_match('/^[\d,]+$/', $h) && $dm === '*' && $mo === '*') {
        $t = implode(', ', array_map(fn($x) => sprintf('%02d:%02d', $x, $m), explode(',', $h)));
        if ($dw === '*') return strpos($h, ',') === false ? "daily $t" : $t;
        if ($dw === '1-5') return "weekdays $t";
        if (ctype_digit($dw)) return $days[(int)$dw] . " $t";
    }
    return $s;
}
// Counts for the summary cards and the Dashboard tile.
function opb_status_counts($groups) {
    $n = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'missed' => 0, 'running' => 0, 'skip' => 0, 'stopped' => 0, 'waiting' => 0, 'off' => 0];
    foreach ($groups as $rows) foreach ($rows as $r) if (empty($r['pin'])) $n[$r['state']] = ($n[$r['state']] ?? 0) + 1;
    return $n;
}


// ---- Switch jobs ("kind": "switch"): two User Scripts entries that turn something ON / OFF, plus its state
// read from files another tool keeps up to date. Settings (all optional except dir/flag):
//   "on": "us:<folder>", "off": "us:<folder>", "group": "...",
//   "state": {"dir": "...", "flag": "<file: exists = ON>", "version_file": "...", "min_version": 9,
//             "heartbeat_file": "<epoch seconds>", "stale_seconds": 300,
//             "fields": [{"label": "...", "file": "...", "map": {"value": "shown"}, "format": "files_bytes"}]}
// Reading the state never runs anything. Missing folder / old version / missing entries = "not installed".
function opb_is_switch($j) { return ($j['kind'] ?? '') === 'switch'; }
function opb_switch_state($key) {
    $j = opb_jobs()[$key] ?? null;
    $out = ['state' => 'not_installed', 'badge' => 'NOT INSTALLED', 'level' => 'waiting', 'summary' => '', 'can_on' => false, 'can_off' => false];
    if (!$j || !opb_is_switch($j)) return $out;
    $st = $j['state'] ?? [];
    $dir = rtrim((string)($st['dir'] ?? ''), '/');
    $read = function ($f) use ($dir) { return ($f === '' || $f === null) ? '' : trim((string)@file_get_contents("$dir/" . basename((string)$f))); };
    if ($dir === '' || !is_dir($dir)) { $out['summary'] = 'Not installed (no state folder)'; return $out; }
    $min = (int)($st['min_version'] ?? 0);
    if ($min > 0) {
        $ver = (int)$read($st['version_file'] ?? 'version');
        if ($ver < $min) { $out['summary'] = ($ver ? "Not installed: running v$ver, the switch needs v$min" : "Not installed: switch needs v$min") . (empty($st['below_min_note']) ? '' : ' (' . $st['below_min_note'] . ')'); return $out; }
    }
    if (opb_command($key, 'on') === null || opb_command($key, 'off') === null) { $out['summary'] = 'Not installed: the ON/OFF User Scripts entries are not there yet'; return $out; }
    $on = is_file("$dir/" . basename((string)($st['flag'] ?? 'flag')));
    $parts = [];
    foreach (($st['fields'] ?? []) as $f) {
        $v = $read($f['file'] ?? '');
        if ($v === '') continue;
        if (($f['format'] ?? '') === 'files_bytes') {
            [$n, $b] = array_map('intval', preg_split('/\s+/', $v) + [0, 0]);
            $v = $n ? "$n file" . ($n === 1 ? '' : 's') . ' (' . opb_size($b) . ')' : (string)($f['empty'] ?? 'none');
        } elseif (isset($f['map'][$v])) $v = (string)$f['map'][$v];
        $parts[] = (string)($f['label'] ?? $f['file']) . ': ' . $v;
    }
    $level = $on ? 'ok' : 'off';
    if (!empty($st['heartbeat_file'])) {
        $hb = (int)$read($st['heartbeat_file']); $age = time() - $hb;
        if ($hb <= 0 || $age > (int)($st['stale_seconds'] ?? 300)) {
            $level = 'warn';
            array_unshift($parts, ($st['heartbeat_label'] ?? 'Updater') . ' NOT RUNNING' . ($hb > 0 ? ' (last run ' . opb_dur($age) . ' ago)' : ''));
        } else $parts[] = ($st['heartbeat_label'] ?? 'Updater') . ' ran ' . opb_dur($age) . ' ago';
    }
    return ['state' => $on ? 'on' : 'off', 'badge' => $on ? 'ON' : 'OFF', 'level' => $level,
            'summary' => implode(' · ', $parts), 'can_on' => !$on, 'can_off' => $on];
}

// ---- App tabs: another machine's web screen shown inside Opsboard ----
// "apps": [{"key": "unearth", "label": "Unearth", "url": "http://host:port/"}] or, instead of "url",
// "link_file": a JSON file {"url": ..., "probe": ..., "at": ...} that the app itself keeps up to date
// (so an address or access key never has to be typed into the settings).
function opb_apps() {
    $out = [];
    foreach ((array)(opb_cfg()['apps'] ?? []) as $a) {
        $key = (string)($a['key'] ?? '');
        if (!preg_match('/^[a-z0-9_]{1,40}$/', $key) || isset($out[$key])) continue;
        $url = (string)($a['url'] ?? ''); $probe = (string)($a['probe'] ?? ''); $at = null;
        if (!$url && !empty($a['link_file'])) {
            $j = opb_json((string)$a['link_file']);
            $url = (string)($j['url'] ?? ''); $probe = (string)($j['probe'] ?? ''); $at = $j['at'] ?? null;
        }
        if (!preg_match('#^https?://[^\s"\'<>]+$#i', $url)) $url = '';
        $out[$key] = ['key' => $key, 'label' => (string)($a['label'] ?? $key), 'desc' => (string)($a['desc'] ?? ''),
                      'url' => $url, 'probe' => $probe ?: $url, 'at' => is_numeric($at) ? (int)$at : null];
    }
    return $out;
}
// Is the app answering? A quick connect to its host and port (1.5 s), nothing more.
function opb_app_up($probe) {
    $p = parse_url($probe);
    if (empty($p['host'])) return false;
    $port = $p['port'] ?? (($p['scheme'] ?? 'http') === 'https' ? 443 : 80);
    $fp = @fsockopen($p['host'], (int)$port, $errno, $errstr, 1.5);
    if (!$fp) return false;
    fclose($fp);
    return true;
}
