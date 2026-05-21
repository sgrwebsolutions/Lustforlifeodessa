<?php
/**
 * Lustforlife Hotel — Cleanup Cron Job
 * ============================================================
 * Run every hour via Hostinger cPanel → Advanced → Cron Jobs:
 *   Command: curl -s "https://lustforlifeodessa.com/api/email_cron.php?key=LustSync2026Secret"
 *   Schedule: 0 * * * *
 *
 * What it does:
 *   Deletes booking JSON files in bookings_data/ that are stuck in
 *   pending_payment or expired status and are older than 6 hours.
 *   This keeps the bookings_data/ folder clean of abandoned sessions.
 *
 * Email/chat messaging is now handled entirely by:
 *   - api/chat.php         (token-based chat API — no IMAP, no polling)
 *   - chat.php             (public guest reply page)
 *   - api/admin.php        (admin send_email, unread_count, mark_read)
 * ============================================================
 */

$cronKey = $_GET['key'] ?? (php_sapi_name() === 'cli' ? 'LustSync2026Secret' : '');
if ($cronKey !== 'LustSync2026Secret') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../includes/config.php';

lfl_cron_log('=== cleanup_cron start ===');
lfl_cleanup_stale_bookings();
lfl_cron_log('=== cleanup_cron done ===');
exit(0);


/**
 * Write a timestamped entry to the PHP error log.
 */
function lfl_cron_log(string $msg): void
{
    error_log('[lfl-cron] ' . date('Y-m-d H:i:s') . ' ' . $msg);
}

/**
 * Delete booking JSON files stuck in pending_payment or expired
 * that are older than 6 hours. Safe — never touches paid/wire bookings.
 */
function lfl_cleanup_stale_bookings(): void
{
    $dir = __DIR__ . '/../bookings_data';
    if (!is_dir($dir)) return;

    $deletable = ['pending_payment', 'expired'];
    $cutoff    = time() - (6 * 3600);   // 6 hours ago
    $count     = 0;

    foreach (glob("{$dir}/LFL-*.json") ?: [] as $file) {
        $b = json_decode((string) @file_get_contents($file), true);
        if (!is_array($b)) continue;

        $status     = $b['status'] ?? '';
        $created_at = (int) ($b['created_at'] ?? 0);

        if (!in_array($status, $deletable, true)) continue;
        if ($created_at > $cutoff) continue;    // not old enough yet

        $ref = $b['ref'] ?? basename($file, '.json');
        if (@unlink($file)) {
            $count++;
            lfl_cron_log("Deleted stale booking {$ref} (status={$status})");
        }
    }

    lfl_cron_log("Stale booking cleanup: removed {$count} file(s).");
}
?>
