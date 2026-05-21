<?php
/**
 * Lustforlife Hotel — Abandoned Payment Cleanup
 * ============================================================
 * Deletes booking JSON files that are stuck in
 * "pending_payment" or "expired" status and are older than
 * CLEANUP_AFTER_SECONDS (default 6 hours).
 *
 * Safe: confirmed / wire_pending / paid / cancelled bookings
 * are NEVER touched.
 *
 * ── USAGE ────────────────────────────────────────────────────
 * 1. Via Hostinger cron (add a new cron job):
 *      Command:  curl -s "https://lustforlifeodessa.com/api/payment/cleanup.php?key=LustSync2026Secret"
 *      Schedule: 0 * * * *   (once per hour is plenty)
 *
 * 2. Automatic — already called at the end of email_cron.php
 *    which runs every 5 minutes. Nothing extra needed.
 * ============================================================
 */

declare(strict_types=1);

// ─── Auth ─────────────────────────────────────────────────────────────────────
$cronKey = $_GET['key'] ?? (php_sapi_name() === 'cli' ? 'LustSync2026Secret' : '');
if ($cronKey !== 'LustSync2026Secret') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/config.php';

// 6 hours in seconds
define('CLEANUP_AFTER_SECONDS', 6 * 3600);

// Statuses safe to delete
$deletable_statuses = [STATUS_PENDING, STATUS_EXPIRED];

$dir     = BOOKINGS_DIR;
$deleted = [];
$skipped = 0;
$now     = time();

if (!is_dir($dir)) {
    lfl_cleanup_log('bookings_data directory not found — nothing to clean.');
    exit(0);
}

foreach (glob("{$dir}/LFL-*.json") ?: [] as $file) {
    $booking = json_decode((string) @file_get_contents($file), true);

    if (!is_array($booking)) {
        lfl_cleanup_log('Skipping corrupt file: ' . basename($file));
        $skipped++;
        continue;
    }

    $status     = $booking['status'] ?? '';
    $created_at = (int) ($booking['created_at'] ?? 0);
    $age        = $now - $created_at;

    // Only delete pending/expired that are older than 6 h
    if (!in_array($status, $deletable_statuses, true)) {
        $skipped++;
        continue;
    }

    if ($age < CLEANUP_AFTER_SECONDS) {
        $skipped++;
        continue;
    }

    $ref = $booking['ref'] ?? basename($file, '.json');

    if (@unlink($file)) {
        $deleted[] = $ref;
        lfl_cleanup_log("Deleted {$ref} (status={$status}, age=" . round($age / 3600, 1) . "h)");
    } else {
        lfl_cleanup_log("Failed to delete {$ref}");
    }
}

$count = count($deleted);
lfl_cleanup_log("Cleanup done. Deleted: {$count}, Skipped: {$skipped}.");

// If called directly via browser/curl, return a short JSON report
if (php_sapi_name() !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok'      => true,
        'deleted' => $count,
        'refs'    => $deleted,
        'skipped' => $skipped,
    ], JSON_UNESCAPED_UNICODE);
}

exit(0);


// ─── Helper ───────────────────────────────────────────────────────────────────

function lfl_cleanup_log(string $msg): void
{
    error_log('[lfl-cleanup] ' . date('Y-m-d H:i:s') . ' ' . $msg);
}
