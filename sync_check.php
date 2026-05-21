<?php
// ══════════════════════════════════════════════════════════════
//  Lustforlife — Sync Diagnostics Dashboard
//  Upload to: public_html/sync_check.php
//  Access at: https://lustforlifeodessa.com/sync_check.php?key=LustSync2026Secret
// ══════════════════════════════════════════════════════════════

$SECRET_KEY = 'LustSync2026Secret';
if (($_GET['key'] ?? '') !== $SECRET_KEY) {
    http_response_code(403);
    die('<h2 style="font-family:sans-serif;color:#c00;padding:2rem">403 — Unauthorized</h2>');
}

$BASE_URL  = 'https://lustforlifeodessa.com';
$LOG_FILE  = __DIR__ . '/logs/cron_sync.log';
$ROOMS     = [1 => 'Beige Suite', 2 => 'Violet Suite', 3 => 'White Room', 4 => 'Grey Room'];
$BC_FEEDS  = [
    1 => 'https://ical.booking.com/v1/export?t=f090a833-2d39-4dc2-82ac-6716d7dfa0f9',
    2 => 'https://ical.booking.com/v1/export?t=89a6b361-82f3-44be-8e2f-29f7b5de4889',
    3 => 'https://ical.booking.com/v1/export?t=a15e51e4-5e4a-4be8-9b72-b3d47374a19c',
    4 => 'https://ical.booking.com/v1/export?t=78e2e8ad-198a-4788-b63d-ad0d85cbbe0b',
];

// ── Manual trigger ────────────────────────────────────────────
$triggerResult = null;
if (isset($_GET['run'])) {
    $ch = curl_init("$BASE_URL/cron_sync.php?key=$SECRET_KEY");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    $out = curl_exec($ch);
    $triggerResult = ['output' => trim($out ?: 'No output'), 'error' => curl_error($ch)];
    curl_close($ch);
}

// ── Helper: fetch URL and measure time ───────────────────────
function fetchURL($url, $timeout = 15) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'LFL-SyncCheck/1.0',
    ]);
    $t0   = microtime(true);
    $body = curl_exec($ch);
    $ms   = round((microtime(true) - $t0) * 1000);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['body' => $body, 'code' => $code, 'ms' => $ms, 'error' => $err];
}

function countVEvents($ical) {
    return $ical ? substr_count($ical, 'BEGIN:VEVENT') : 0;
}

// ── 1. Export feeds (your site → Booking.com) ────────────────
$exports = [];
foreach ($ROOMS as $id => $name) {
    $url = "$BASE_URL/api/ical.php?action=export&room=$id";
    $r   = fetchURL($url);
    $exports[$id] = [
        'name'   => $name,
        'url'    => $url,
        'ok'     => ($r['code'] === 200 && !$r['error']),
        'code'   => $r['code'],
        'events' => countVEvents($r['body']),
        'ms'     => $r['ms'],
        'error'  => $r['error'],
    ];
}

// ── 2. Import feeds (Booking.com → your site) ────────────────
$imports = [];
foreach ($BC_FEEDS as $id => $feedUrl) {
    $r = fetchURL($feedUrl);
    $imports[$id] = [
        'name'   => $ROOMS[$id],
        'ok'     => ($r['code'] === 200 && !$r['error']),
        'code'   => $r['code'],
        'events' => countVEvents($r['body']),
        'ms'     => $r['ms'],
        'error'  => $r['error'],
    ];
}

// ── 3. DB import status ──────────────────────────────────────
$statusR  = fetchURL("$BASE_URL/api/ical.php?action=status");
$dbStatus = ($statusR['code'] === 200) ? json_decode($statusR['body'], true) : null;

// ── 4. Cron log ───────────────────────────────────────────────
$logLines    = [];
$logExists   = file_exists($LOG_FILE);
$totalRuns   = 0;
$successRuns = 0;
$lastRunTime = null;

if ($logExists) {
    $all = file($LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $totalRuns   = count($all);
    $successRuns = count(array_filter($all, fn($l) => str_contains($l, '] OK')));
    $logLines    = array_slice($all, -25);
    if (!empty($all)) {
        preg_match('/\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/', end($all), $m);
        $lastRunTime = $m[1] ?? null;
    }
}

$now = date('Y-m-d H:i:s');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="robots" content="noindex,nofollow">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sync Dashboard — Lustforlife</title>
<style>
  *{box-sizing:border-box;margin:0;padding:0}
  body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#f0ede8;color:#2d2520;min-height:100vh}
  .header{background:#1B3A4B;color:white;padding:1.2rem 2rem;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem}
  .header h1{font-size:1.1rem;letter-spacing:0.06em;font-weight:600}
  .header-right{font-size:0.75rem;color:rgba(255,255,255,0.55);display:flex;align-items:center;gap:1rem}
  .refresh-badge{background:rgba(255,255,255,0.1);border:1px solid rgba(255,255,255,0.2);padding:0.3rem 0.7rem;border-radius:20px;font-size:0.7rem;color:rgba(255,255,255,0.7)}
  .wrap{max-width:960px;margin:0 auto;padding:1.5rem 1rem}
  .section{margin-bottom:1.5rem}
  .section-title{font-size:0.65rem;letter-spacing:0.14em;text-transform:uppercase;color:#7A6B5E;margin-bottom:0.75rem;font-weight:600}
  .card{background:white;border-radius:8px;padding:1.25rem 1.5rem;box-shadow:0 1px 4px rgba(0,0,0,0.07)}
  .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:0.9rem}
  .room-card{background:white;border-radius:8px;padding:1rem 1.2rem;border-left:4px solid #ccc;box-shadow:0 1px 4px rgba(0,0,0,0.06)}
  .room-card.ok{border-left-color:#2e9e6b}
  .room-card.fail{border-left-color:#d94040}
  .room-name{font-size:0.78rem;font-weight:600;color:#3D3529;margin-bottom:0.4rem}
  .room-stat{font-size:0.72rem;color:#7A6B5E;margin-top:0.2rem}
  .room-stat span{font-weight:600;color:#2d2520}
  .badge{display:inline-block;padding:0.2rem 0.55rem;border-radius:12px;font-size:0.67rem;font-weight:600;letter-spacing:0.03em}
  .badge.ok{background:#e6f7ef;color:#1e7a50}
  .badge.fail{background:#fdeaea;color:#b02020}
  .badge.warn{background:#fff4e0;color:#9a6500}
  .stats-row{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:0.9rem;margin-bottom:1rem}
  .stat-box{background:white;border-radius:8px;padding:1rem;text-align:center;box-shadow:0 1px 4px rgba(0,0,0,0.06)}
  .stat-num{font-size:1.8rem;font-weight:700;color:#1B3A4B;line-height:1}
  .stat-label{font-size:0.65rem;letter-spacing:0.08em;text-transform:uppercase;color:#9A8C80;margin-top:0.3rem}
  .log-wrap{background:#1a1a1a;border-radius:8px;padding:1rem 1.2rem;max-height:320px;overflow-y:auto}
  .log-line{font-family:'SFMono-Regular',Consolas,monospace;font-size:0.72rem;line-height:1.7;white-space:pre-wrap;word-break:break-all}
  .log-line.ok{color:#6ecf99}
  .log-line.err{color:#f08080}
  .log-line.warn{color:#f0d080}
  .log-empty{color:#555;font-size:0.75rem;font-style:italic}
  .trigger-wrap{display:flex;align-items:center;gap:1rem;flex-wrap:wrap}
  .btn{display:inline-block;padding:0.6rem 1.4rem;border-radius:5px;font-size:0.82rem;font-weight:600;letter-spacing:0.06em;text-decoration:none;cursor:pointer;border:none;transition:all 0.2s}
  .btn-gold{background:#C8A96E;color:#1B3A4B}
  .btn-gold:hover{background:#D4BE8E}
  .trigger-result{font-size:0.78rem;padding:0.6rem 1rem;background:#f0f7f3;border:1px solid #b8e0cc;border-radius:5px;color:#1e5c3c;max-width:500px;word-break:break-all}
  .trigger-result.err{background:#fdf0f0;border-color:#f0b8b8;color:#7a1a1a}
  .info-row{display:flex;justify-content:space-between;align-items:center;padding:0.5rem 0;border-bottom:1px solid #f0ede8;font-size:0.8rem;gap:1rem;flex-wrap:wrap}
  .info-row:last-child{border-bottom:none}
  .info-label{color:#7A6B5E;font-size:0.75rem}
  .info-val{font-weight:600;text-align:right}
  .auto-tag{font-size:0.65rem;color:#9A8C80;background:#f0ede8;padding:0.15rem 0.4rem;border-radius:8px}
</style>
</head>
<body>

<div class="header">
  <h1>🔄 Sync Diagnostics — Lustforlife</h1>
  <div class="header-right">
    <span>Generated: <?= $now ?></span>
    <span class="refresh-badge" id="refreshBadge">Auto-refresh in <span id="countdown">30</span>s</span>
  </div>
</div>

<div class="wrap">

  <?php if ($triggerResult): ?>
  <div class="section">
    <div class="section-title">Manual Trigger Result</div>
    <div class="trigger-result <?= $triggerResult['error'] ? 'err' : '' ?>">
      <?= $triggerResult['error']
          ? '❌ cURL error: ' . htmlspecialchars($triggerResult['error'])
          : '✅ ' . htmlspecialchars($triggerResult['output']) ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- ── Summary stats ── -->
  <div class="section">
    <div class="section-title">Overview</div>
    <div class="stats-row">
      <div class="stat-box">
        <div class="stat-num"><?= $totalRuns ?></div>
        <div class="stat-label">Total Cron Runs</div>
      </div>
      <div class="stat-box">
        <div class="stat-num"><?= $successRuns ?></div>
        <div class="stat-label">Successful Runs</div>
      </div>
      <div class="stat-box">
        <div class="stat-num"><?= $totalRuns > 0 ? round($successRuns / $totalRuns * 100) : 0 ?>%</div>
        <div class="stat-label">Success Rate</div>
      </div>
      <div class="stat-box">
        <div class="stat-num"><?= $dbStatus['booking_com_bookings'] ?? '—' ?></div>
        <div class="stat-label">BC Bookings in DB</div>
      </div>
    </div>
    <div class="card">
      <div class="info-row">
        <span class="info-label">Last cron run</span>
        <span class="info-val"><?= $lastRunTime ? htmlspecialchars($lastRunTime) : '<span style="color:#c00">No log found</span>' ?></span>
      </div>
      <div class="info-row">
        <span class="info-label">Last Booking.com import</span>
        <span class="info-val"><?= $dbStatus['last_import'] ? htmlspecialchars($dbStatus['last_import']) : '—' ?></span>
      </div>
      <div class="info-row">
        <span class="info-label">Log file</span>
        <span class="info-val"><?= $logExists ? '✅ Found' : '<span style="color:#c00">❌ Not found — cron may never have run</span>' ?></span>
      </div>
      <div class="info-row">
        <span class="info-label">Cron schedule</span>
        <span class="info-val">Every 5 minutes <span class="auto-tag">*/5 * * * *</span></span>
      </div>
    </div>
  </div>

  <!-- ── Export feeds (your site → BC) ── -->
  <div class="section">
    <div class="section-title">Export Feeds — Your Site → Booking.com</div>
    <p style="font-size:0.75rem;color:#7A6B5E;margin-bottom:0.75rem">These are the iCal URLs Booking.com pulls from your site. Each must return HTTP 200 and contain your bookings as VEVENT entries.</p>
    <div class="grid">
      <?php foreach ($exports as $id => $e): ?>
      <div class="room-card <?= $e['ok'] ? 'ok' : 'fail' ?>">
        <div class="room-name"><?= htmlspecialchars($e['name']) ?></div>
        <div class="room-stat">Status: <span><?= $e['ok'] ? '✅ OK' : '❌ FAIL' ?></span> <span class="badge <?= $e['ok'] ? 'ok' : 'fail' ?>">HTTP <?= $e['code'] ?></span></div>
        <div class="room-stat">Events exported: <span><?= $e['events'] ?></span></div>
        <div class="room-stat">Response time: <span><?= $e['ms'] ?>ms</span></div>
        <?php if ($e['error']): ?>
        <div class="room-stat" style="color:#c00">Error: <span><?= htmlspecialchars($e['error']) ?></span></div>
        <?php endif; ?>
        <div style="margin-top:0.5rem">
          <a href="<?= htmlspecialchars($e['url']) ?>" target="_blank" style="font-size:0.68rem;color:#1B3A4B;text-decoration:underline">View raw feed ↗</a>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- ── Import feeds (BC → your site) ── -->
  <div class="section">
    <div class="section-title">Import Feeds — Booking.com → Your Site</div>
    <p style="font-size:0.75rem;color:#7A6B5E;margin-bottom:0.75rem">Your cron job fetches these Booking.com iCal feeds every 5 minutes and saves new bookings to your database.</p>
    <div class="grid">
      <?php foreach ($imports as $id => $im): ?>
      <div class="room-card <?= $im['ok'] ? 'ok' : 'fail' ?>">
        <div class="room-name"><?= htmlspecialchars($im['name']) ?></div>
        <div class="room-stat">Status: <span><?= $im['ok'] ? '✅ Reachable' : '❌ Unreachable' ?></span> <span class="badge <?= $im['ok'] ? 'ok' : 'fail' ?>">HTTP <?= $im['code'] ?></span></div>
        <div class="room-stat">BC events in feed: <span><?= $im['events'] ?></span></div>
        <div class="room-stat">Response time: <span><?= $im['ms'] ?>ms</span></div>
        <?php if ($im['error']): ?>
        <div class="room-stat" style="color:#c00">Error: <span><?= htmlspecialchars($im['error']) ?></span></div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- ── Manual trigger ── -->
  <div class="section">
    <div class="section-title">Manual Actions</div>
    <div class="card">
      <div class="trigger-wrap">
        <a href="?key=<?= $SECRET_KEY ?>&run=1" class="btn btn-gold">▶ Run Sync Now</a>
        <span style="font-size:0.75rem;color:#7A6B5E">Manually triggers cron_sync.php and shows the result immediately.</span>
      </div>
    </div>
  </div>

  <!-- ── Cron log ── -->
  <div class="section">
    <div class="section-title">Cron Log — Last 25 Entries</div>
    <div class="log-wrap">
      <?php if (!$logExists || empty($logLines)): ?>
        <div class="log-empty">No log entries found. The cron has not run yet, or the logs/ folder is missing.</div>
      <?php else: ?>
        <?php foreach (array_reverse($logLines) as $line): ?>
          <?php
            $cls = 'ok';
            if (str_contains($line, 'ERROR') || str_contains($line, 'FATAL') || str_contains($line, 'FAILED')) $cls = 'err';
            elseif (str_contains($line, 'FEED ERRORS') || str_contains($line, 'PARSE')) $cls = 'warn';
          ?>
          <div class="log-line <?= $cls ?>"><?= htmlspecialchars($line) ?></div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>

</div>

<script>
let t = 30;
const el = document.getElementById('countdown');
setInterval(() => {
  t--;
  el.textContent = t;
  if (t <= 0) window.location.href = '?key=<?= $SECRET_KEY ?>';
}, 1000);
</script>
</body>
</html>
