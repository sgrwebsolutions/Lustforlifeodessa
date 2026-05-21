<?php
/**
 * Lustforlife Hotel — Booking Status Polling Endpoint
 * ============================================================
 * GET  /api/payment/status.php?ref=LFL-2026-VIO-0714-K7M2
 *
 * Frontend polls this every 2 s during the payment flow.
 * Returns JSON with current booking status.
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$ref = trim((string) ($_GET['ref'] ?? ''));

// Basic ref format sanity check (LFL-YYYY-XXX-MMDD-XXXX)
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

// Auto-expire pending bookings that timed out
if (
    $booking['status'] === STATUS_PENDING
    && (time() - (int) ($booking['created_at'] ?? 0)) > BOOKING_EXPIRY_SECONDS
) {
    $booking['status']       = STATUS_EXPIRED;
    $booking['cancelled_at'] = time();
    // Save the updated status
    $tmp = $file . '.tmp';
    if (file_put_contents($tmp, json_encode($booking, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
        rename($tmp, $file);
    }
}

// What the frontend needs:
$status = $booking['status'];

// Map internal status → frontend-friendly signal
$frontend_signal = match($status) {
    STATUS_PAID         => 'paid',
    STATUS_WIRE_PENDING => 'wire_pending',
    STATUS_CANCELLED    => 'payment_failed',
    STATUS_EXPIRED      => 'expired',
    default             => 'pending',   // STATUS_PENDING
};

echo json_encode([
    'ok'             => true,
    'ref'            => $ref,
    'status'         => $frontend_signal,
    'room_name'      => $booking['room_name']      ?? '',
    'check_in'       => $booking['check_in']       ?? '',
    'check_out'      => $booking['check_out']      ?? '',
    'nights'         => $booking['nights']         ?? 0,
    'base_uah'       => $booking['base_uah']       ?? 0,
    'paid_at'        => $booking['paid_at']        ?? null,
    'payment_method' => $booking['payment_method'] ?? null,
]);

exit;
