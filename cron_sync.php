<?php
// CRON JOB SCRIPT
// Set this up in Hostinger hPanel → Cron Jobs
// Recommended command: php /home/u648774928/public_html/cron_sync.php
// Or URL-based:        https://lustforlifeodessa.com/cron_sync.php?key=LustSync2026Secret

// Security key to prevent unauthorized access
$allowedKey  = 'LustSync2026Secret';
$providedKey = $_GET['key'] ?? '';

// Allow CLI execution (cron) or key-based web execution
if (php_sapi_name() !== 'cli' && $providedKey !== $allowedKey) {
    http_response_code(403);
    die('Unauthorized');
}

// ── Log file setup ───────────────────────────────────────────────────────────
$logDir  = __DIR__ . '/logs';
$logFile = $logDir . '/cron_sync.log';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);

$timestamp = date('Y-m-d H:i:s');

// ── Use cURL (NOT file_get_contents) ────────────────────────────────────────
// file_get_contents() requires allow_url_fopen which is often OFF in CLI PHP
// on shared hosting. cURL works reliably in both CLI and web contexts.
if (!function_exists('curl_init')) {
    $msg = "[$timestamp] FATAL: cURL extension not available on this server.\n";
    echo $msg;
    file_put_contents($logFile, $msg, FILE_APPEND | LOCK_EX);
    exit(1);
}

$url = 'https://lustforlifeodessa.com/api/ical.php?action=import&format=json';

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 120,   // 2 min max for fetching all 4 feeds
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_USERAGENT      => 'LFL-Cron/1.0',
]);
$result    = curl_exec($ch);
$curlError = curl_error($ch);
$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

// ── Evaluate result ──────────────────────────────────────────────────────────
if ($curlError) {
    $logLine = "[$timestamp] CURL ERROR: $curlError\n";

} elseif ($httpCode !== 200) {
    $logLine = "[$timestamp] HTTP ERROR: server returned status $httpCode\n";

} else {
    $data = json_decode($result, true);

    if (!is_array($data) || !isset($data['imported'])) {
        $preview = substr($result ?? '', 0, 300);
        $logLine = "[$timestamp] PARSE ERROR: unexpected response — $preview\n";

    } elseif (!empty($data['errors']) && count($data['errors']) >= 4) {
        // All 4 feeds failed — this is a real failure, not just a partial issue
        $logLine = "[$timestamp] SYNC FAILED — all feeds unreachable: "
                 . implode('; ', $data['errors']) . "\n";

    } else {
        $logLine = "[$timestamp] OK — Imported: {$data['imported']}"
                 . ", Cancelled: {$data['cancelled']}";
        if (!empty($data['errors'])) {
            $logLine .= " | FEED ERRORS: " . implode('; ', $data['errors']);
        }
        $logLine .= "\n";
    }
}

echo $logLine;
file_put_contents($logFile, $logLine, FILE_APPEND | LOCK_EX);
?>
