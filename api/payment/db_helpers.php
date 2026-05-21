<?php
/**
 * Lustforlife Hotel — Payment → MySQL Bridge
 * ============================================================
 * Functions that write payment-confirmed bookings into the
 * main MySQL `bookings` table so the admin panel, availability
 * checker, and iCal export all see them immediately.
 *
 * Included by callback.php and wire_confirm.php.
 * ============================================================
 */

declare(strict_types=1);

// Bootstrap — gives us getDB(), SITE_URL, etc.
require_once __DIR__ . '/../../includes/config.php';

/**
 * Write a confirmed (or blocked) booking from the payment JSON
 * into the MySQL `bookings` table.
 *
 * @param array  $booking  The decoded booking JSON array
 * @param string $status   'confirmed' (paid) or 'blocked' (wire pending)
 * @return int|null  The new MySQL booking ID, or null if already exists / failed
 */
function lfl_mysql_write_booking(array $booking, string $status): ?int
{
    $db = getDB();

    // ── Idempotency: don't insert the same LFL ref twice ──────────────────────
    // We store the LFL reference in special_requests so we can find it later.
    $stmt = $db->prepare(
        "SELECT id FROM bookings WHERE special_requests LIKE ? LIMIT 1"
    );
    $stmt->execute(['%[LFL:' . $booking['ref'] . ']%']);
    if ($stmt->fetch()) {
        error_log('[lfl-db] Booking ' . $booking['ref'] . ' already in MySQL — skipping insert.');
        return null;
    }

    // ── Map room key → MySQL room ID ──────────────────────────────────────────
    $roomId = ROOM_KEY_TO_ID[$booking['room_key']] ?? null;
    if (!$roomId) {
        error_log('[lfl-db] Unknown room_key: ' . ($booking['room_key'] ?? 'null'));
        return null;
    }

    // ── Determine total price ─────────────────────────────────────────────────
    // Card paid (Monobank) → use base_uah (no fee passed to guest)
    // Wire pending → use wire_total (base amount, no fee)
    $total = ($status === 'confirmed')
        ? (float) ($booking['base_uah'])
        : (float) ($booking['wire_total'] ?? $booking['base_uah']);

    $originalPrice = (float) ($booking['base_uah'] ?? $total);

    // ── Build special_requests string ─────────────────────────────────────────
    // Keep any guest requests AND embed the LFL reference for future lookups.
    $guestRequests = trim($booking['requests'] ?? '');
    $lflTag        = '[LFL:' . $booking['ref'] . ']';
    $payMethod     = ($status === 'confirmed') ? 'Monobank card' : 'Wire transfer pending';
    $specialReqs   = trim(
        ($guestRequests ? $guestRequests . "\n" : '') .
        $lflTag . ' Payment: ' . $payMethod
    );

    // ── Look up user_id by email so booking appears in guest's account page ─────
    $userStmt = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $userStmt->execute([$booking['email']]);
    $userRow = $userStmt->fetch();
    $userId  = $userRow ? (int) $userRow['id'] : null;

    // ── Insert into MySQL ─────────────────────────────────────────────────────
    try {
        $replyToken = bin2hex(random_bytes(32));

        $stmt = $db->prepare("
            INSERT INTO bookings
                (user_id, room_id, guest_first_name, guest_last_name, guest_email,
                 check_in, check_out, total_price, original_price,
                 special_requests, status, source, reply_token)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'website', ?)
        ");

        $stmt->execute([
            $userId,
            $roomId,
            $booking['first_name'],
            $booking['last_name'],
            $booking['email'],
            $booking['check_in'],
            $booking['check_out'],
            $total,
            $originalPrice,
            $specialReqs,
            $status,
            $replyToken,
        ]);

        $mysqlId = (int) $db->lastInsertId();
        error_log('[lfl-db] Booking ' . $booking['ref'] . ' inserted into MySQL as id=' . $mysqlId . ' status=' . $status);

        // Auto-import guest's special requests as the first chat message.
        // Strip the [LFL:ref] idempotency tag — it's internal metadata, not a guest message.
        $guestRequests = trim(preg_replace('/\[LFL:[A-Z0-9-]+\]\s*Payment:[^\n]*/i', '', $guestRequests ?? ''));
        if ($guestRequests) {
            $checkMsg = $db->prepare(
                "SELECT id FROM booking_messages WHERE booking_id = ? AND subject = 'Booking request' LIMIT 1"
            );
            $checkMsg->execute([$mysqlId]);
            if (!$checkMsg->fetch()) {
                $insertMsg = $db->prepare(
                    "INSERT INTO booking_messages (booking_id, direction, subject, body)
                     VALUES (?, 'incoming', 'Booking request', ?)"
                );
                $insertMsg->execute([$mysqlId, $guestRequests]);
            }
        }

        return $mysqlId;

    } catch (PDOException $e) {
        error_log('[lfl-db] Failed to insert booking ' . $booking['ref'] . ': ' . $e->getMessage());
        return null;
    }
}

/**
 * Update a booking's MySQL status by its LFL reference.
 * Used when wire transfer is later confirmed by the hotel.
 *
 * @param string $lflRef  e.g. LFL-2026-VIO-0714-K7M2
 * @param string $status  New status: 'confirmed' or 'cancelled'
 */
function lfl_mysql_update_booking_status(string $lflRef, string $status): bool
{
    $db = getDB();
    try {
        $stmt = $db->prepare(
            "UPDATE bookings SET status = ?,
             cancelled_at = IF(? = 'cancelled', NOW(), NULL)
             WHERE special_requests LIKE ? LIMIT 1"
        );
        $stmt->execute([$status, $status, '%[LFL:' . $lflRef . ']%']);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        error_log('[lfl-db] Failed to update booking ' . $lflRef . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Check MySQL bookings table for date/room conflicts.
 * Called by initiate.php alongside the JSON file check.
 *
 * @return string|false  Conflicting special_requests excerpt, or false if clear
 */
function lfl_mysql_check_availability(int $roomId, string $checkIn, string $checkOut): string|false
{
    $db = getDB();
    try {
        $stmt = $db->prepare("
            SELECT id FROM bookings
            WHERE room_id = ?
              AND status IN ('confirmed', 'blocked')
              AND check_in  < ?
              AND check_out > ?
            LIMIT 1
        ");
        $stmt->execute([$roomId, $checkOut, $checkIn]);
        $row = $stmt->fetch();
        return $row ? ('mysql#' . $row['id']) : false;
    } catch (PDOException $e) {
        error_log('[lfl-db] Availability check failed: ' . $e->getMessage());
        return false;  // Fail open — let JSON check handle it
    }
}
