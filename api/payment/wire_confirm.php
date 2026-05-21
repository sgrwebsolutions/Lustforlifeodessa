<?php
/**
 * Lustforlife Hotel — Wire Transfer Confirmation Endpoint
 * ============================================================
 * POST  /api/payment/wire_confirm.php
 * Body: { "ref": "LFL-2026-VIO-0714-K7M2" }
 *
 * Called when the guest clicks "I've sent the transfer".
 * Marks booking as wire_pending, emails hotel to manually
 * verify and confirm the incoming transfer.
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

$body = (string) file_get_contents('php://input');
$data = json_decode($body, true);
$ref  = trim((string) ($data['ref'] ?? ''));

if (!preg_match('/^LFL-\d{4}-[A-Z]{3}-\d{4}-[A-Z0-9]{4}$/', $ref)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_ref']);
    exit;
}

$file = BOOKINGS_DIR . "/{$ref}.json";

if (!file_exists($file)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'not_found']);
    exit;
}

$booking = json_decode((string) @file_get_contents($file), true);

if (!is_array($booking)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'corrupt_data']);
    exit;
}

// Only transition from pending_payment → wire_pending
if ($booking['status'] !== STATUS_PENDING) {
    echo json_encode(['ok' => false, 'error' => 'already_processed', 'status' => $booking['status']]);
    exit;
}

// Update status
$booking['status']         = STATUS_WIRE_PENDING;
$booking['payment_method'] = 'wire';
$booking['wire_declared_at'] = time();

// Atomic save
$tmp = $file . '.tmp';
if (file_put_contents($tmp, json_encode($booking, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
    rename($tmp, $file);
} else {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'save_failed']);
    exit;
}

// Write to MySQL as 'blocked' (room held, wire pending)
lfl_mysql_write_booking($booking, 'blocked');

// Notify hotel
lfl_notify_hotel_wire($booking);

echo json_encode(['ok' => true, 'ref' => $ref, 'status' => STATUS_WIRE_PENDING]);
exit;


// ═══════════════════════════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════════════════════════

function lfl_notify_hotel_wire(array $b): void
{
    $hotel_email = HOTEL_EMAIL;
    $ref       = $b['ref'];
    $name      = $b['first_name'] . ' ' . $b['last_name'];
    $email     = $b['email'];
    $room      = $b['room_name'];
    $check_in  = $b['check_in'];
    $check_out = $b['check_out'];
    $nights    = $b['nights'];
    $total     = number_format($b['wire_total'] ?? $b['base_uah'], 0, ',', ' ') . ' ₴';
    $declared  = date('Y-m-d H:i T');
    $iban      = WIRE_BANK['iban'];

    $subject = "🏦 Wire Transfer Declared — {$ref}";
    $body = <<<HTML
<!DOCTYPE html>
<html><body style="font-family:monospace;padding:16px">
<h3 style="color:#b89c6e">Wire Transfer Declared by Guest</h3>
<p>A guest has clicked "I've sent the transfer". Please check your bank account.</p>
<table style="width:100%;border-collapse:collapse">
  <tr><td style="padding:4px 8px;color:#888">Ref</td>       <td><b>{$ref}</b></td></tr>
  <tr><td style="padding:4px 8px;color:#888">Guest</td>     <td>{$name} &lt;{$email}&gt;</td></tr>
  <tr><td style="padding:4px 8px;color:#888">Room</td>      <td>{$room}</td></tr>
  <tr><td style="padding:4px 8px;color:#888">Dates</td>     <td>{$check_in} → {$check_out} ({$nights} nights)</td></tr>
  <tr><td style="padding:4px 8px;color:#888">Amount</td>    <td><b>{$total}</b></td></tr>
  <tr><td style="padding:4px 8px;color:#888">IBAN</td>      <td>{$iban}</td></tr>
  <tr><td style="padding:4px 8px;color:#888">Reference</td> <td><b>{$ref}</b></td></tr>
  <tr><td style="padding:4px 8px;color:#888">Declared at</td><td>{$declared}</td></tr>
</table>
<p style="margin-top:16px;color:#888">
  Once you confirm the transfer has arrived, update the booking manually in the admin panel
  or log into Hostinger File Manager and change <code>status</code> from <code>wire_pending</code>
  to <code>paid</code> in <code>bookings_data/{$ref}.json</code>.
</p>
</body></html>
HTML;

    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=utf-8\r\n";
    $headers .= "From: Lustforlife Booking <{$hotel_email}>\r\n";

    $ok = mail($hotel_email, '=?utf-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    if (!$ok) {
        error_log("[lfl-wire] mail() failed for hotel notification: {$ref}");
    }

    // Guest acknowledgement email
    $g_subject = "⏳ We received your transfer notice — {$ref}";
    $g_body = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"></head>
<body style="font-family:Georgia,serif;color:#2c2c2c;max-width:600px;margin:0 auto;padding:24px">
  <h2 style="color:#b89c6e;border-bottom:1px solid #e8dcc8;padding-bottom:8px">
    Lustforlife Hotel — Transfer Notice Received
  </h2>
  <p>Dear {$name},</p>
  <p>Thank you — we have received your notice that the wire transfer has been sent.
     We will verify receipt within 1–2 business days and send you a confirmation email.</p>
  <table style="width:100%;border-collapse:collapse;margin:16px 0">
    <tr><td style="padding:6px 0;color:#888">Booking Reference</td>
        <td style="font-weight:bold">{$ref}</td></tr>
    <tr><td style="padding:6px 0;color:#888">Room</td><td>{$room}</td></tr>
    <tr><td style="padding:6px 0;color:#888">Check-in</td><td>{$check_in}</td></tr>
    <tr><td style="padding:6px 0;color:#888">Check-out</td><td>{$check_out}</td></tr>
    <tr><td style="padding:6px 0;color:#888">Amount</td>
        <td style="color:#b89c6e;font-weight:bold">{$total}</td></tr>
  </table>
  <p style="color:#888;font-size:0.9em">If you have questions, reply to this email.</p>
  <p style="color:#b89c6e">✦ &nbsp;Lustforlife Hotel</p>
</body></html>
HTML;

    $g_headers  = "MIME-Version: 1.0\r\n";
    $g_headers .= "Content-Type: text/html; charset=utf-8\r\n";
    $g_headers .= "From: Lustforlife Hotel <{$hotel_email}>\r\n";
    $g_headers .= "Reply-To: {$hotel_email}\r\n";

    mail($email, '=?utf-8?B?' . base64_encode($g_subject) . '?=', $g_body, $g_headers);
}
