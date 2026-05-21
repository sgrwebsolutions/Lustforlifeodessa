<?php
/**
 * Lustforlife Hotel — Token-Based Guest Chat API
 * ================================================
 * All guest messaging goes through this file using a secret reply_token
 * stored in the bookings table. No login required for guests.
 *
 * Actions:
 *   GET  ?action=messages&token=TOKEN  — load full conversation
 *   POST ?action=send                  — guest sends message to hotel
 *        body: { token, body }
 *   POST ?action=admin_send            — admin sends message (requires admin session)
 *        body: { booking_id, body }
 *   GET  ?action=unread_count          — admin: count unread incoming messages (requires admin)
 *   POST ?action=mark_read             — admin: mark all messages in booking as read (requires admin)
 *        body: { booking_id }
 */

require_once '../includes/config.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db     = getDB();

switch ($action) {

    // ── Load messages by token (guest or admin, no login required) ─────────────
    case 'messages':
        $token = trim($_GET['token'] ?? '');
        if (!$token) jsonResponse(['error' => 'Token required'], 400);

        $stmt = $db->prepare("
            SELECT b.id, b.guest_first_name, b.guest_last_name, b.guest_email,
                   b.check_in, b.check_out, b.total_price, b.status,
                   r.name_en, r.name_ua, r.name_od
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            WHERE b.reply_token = ?
        ");
        $stmt->execute([$token]);
        $booking = $stmt->fetch();

        if (!$booking) jsonResponse(['error' => 'Invalid or expired link'], 404);

        $stmt = $db->prepare("
            SELECT id, direction, body, sent_at
            FROM booking_messages
            WHERE booking_id = ?
            ORDER BY sent_at ASC
        ");
        $stmt->execute([$booking['id']]);
        $messages = $stmt->fetchAll();

        jsonResponse(['booking' => $booking, 'messages' => $messages]);
        break;

    // ── Guest sends a message via token link (no login required) ──────────────
    case 'send':
        $data  = json_decode(file_get_contents('php://input'), true);
        $token = trim($data['token'] ?? '');
        $body  = trim($data['body'] ?? '');

        if (!$token || !$body) jsonResponse(['error' => 'Token and message required'], 400);
        if (mb_strlen($body) > 3000) jsonResponse(['error' => 'Message too long'], 400);

        // Look up booking by token
        $stmt = $db->prepare("
            SELECT id, guest_first_name, guest_last_name, guest_email
            FROM bookings WHERE reply_token = ?
        ");
        $stmt->execute([$token]);
        $booking = $stmt->fetch();
        if (!$booking) jsonResponse(['error' => 'Invalid or expired link'], 404);

        $bookingId = $booking['id'];

        // Save to DB
        $subject = 'Guest message — Booking #' . $bookingId;
        $stmt = $db->prepare("
            INSERT INTO booking_messages (booking_id, direction, subject, body)
            VALUES (?, 'incoming', ?, ?)
        ");
        $stmt->execute([$bookingId, $subject, $body]);

        // Auto-unarchive: new guest message always moves chat back to Main
        $db->prepare("UPDATE bookings SET chat_archived = 0 WHERE id = ?")->execute([$bookingId]);

        // Notify admin by email with direct admin panel link
        $guestName = htmlspecialchars($booking['guest_first_name'] . ' ' . $booking['guest_last_name']);
        $adminLink = SITE_URL . '/lfl-hq/';
        $adminHtml = "
        <html><body style='font-family:Arial,sans-serif;color:#3D3529;'>
            <h2 style='color:#1B3A4B;'>New message from guest — Booking #{$bookingId}</h2>
            <p><strong>From:</strong> {$guestName}</p>
            <div style='padding:1rem;background:#F5F1EB;border-left:3px solid #C8A96E;margin:1rem 0;'>
                " . nl2br(htmlspecialchars($body)) . "
            </div>
            <p style='color:#7A7062;font-size:0.85rem;'>
                <a href='{$adminLink}' style='display:inline-block;background:#1B3A4B;color:white;padding:10px 24px;text-decoration:none;letter-spacing:0.05em;font-size:14px;'>OPEN ADMIN PANEL</a>
            </p>
            <hr style='border:none;border-top:1px solid #eee;margin:2rem 0;'>
            <p style='color:#C8A96E;font-size:12px;'>Lustforlife — Boutique Family Hotel by the Black Sea</p>
        </body></html>";

        sendEmail(SMTP_USER, $subject, $adminHtml);

        jsonResponse(['success' => true]);
        break;

    // ── Admin sends a message to guest (requires admin session) ──────────────
    case 'admin_send':
        requireAdmin();
        $data      = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        $body      = trim($data['body'] ?? '');

        if (!$bookingId || !$body) jsonResponse(['error' => 'Booking ID and message required'], 400);
        if (mb_strlen($body) > 3000) jsonResponse(['error' => 'Message too long'], 400);

        // Get booking + reply_token
        $stmt = $db->prepare("
            SELECT b.id, b.guest_first_name, b.guest_last_name, b.guest_email, b.reply_token
            FROM bookings b WHERE b.id = ?
        ");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();
        if (!$booking) jsonResponse(['error' => 'Booking not found'], 404);

        // Load previous messages for context (to include in email)
        $stmt = $db->prepare("
            SELECT direction, body, sent_at
            FROM booking_messages
            WHERE booking_id = ?
            ORDER BY sent_at ASC
        ");
        $stmt->execute([$bookingId]);
        $history = $stmt->fetchAll();

        // Save new outgoing message to DB
        $subject = 'Message from Lustforlife Hotel — Booking #' . $bookingId;
        $stmt = $db->prepare("
            INSERT INTO booking_messages (booking_id, direction, subject, body)
            VALUES (?, 'outgoing', ?, ?)
        ");
        $stmt->execute([$bookingId, $subject, $body]);

        // Build conversation history HTML (all previous messages + this new one)
        $historyHtml = '';
        foreach ($history as $msg) {
            $isHotel = $msg['direction'] === 'outgoing';
            $label   = $isHotel ? 'Lustforlife Hotel' : htmlspecialchars($booking['guest_first_name']);
            $bgColor = $isHotel ? '#F5F1EB' : '#E8EEF2';
            $border  = $isHotel ? '#C8A96E' : '#1B3A4B';
            $date    = date('d M Y, H:i', strtotime($msg['sent_at']));
            $historyHtml .= "
            <div style='margin-bottom:1rem;padding:0.75rem 1rem;background:{$bgColor};border-left:3px solid {$border};'>
                <p style='margin:0 0 4px;font-size:11px;color:#999;'>{$label} · {$date}</p>
                <p style='margin:0;'>" . nl2br(htmlspecialchars($msg['body'])) . "</p>
            </div>";
        }
        // Add the new message we just sent
        $nowDate = date('d M Y, H:i');
        $historyHtml .= "
        <div style='margin-bottom:1rem;padding:0.75rem 1rem;background:#F5F1EB;border-left:3px solid #C8A96E;'>
            <p style='margin:0 0 4px;font-size:11px;color:#999;'>Lustforlife Hotel · {$nowDate}</p>
            <p style='margin:0;'>" . nl2br(htmlspecialchars($body)) . "</p>
        </div>";

        // Build chat link for the guest
        $guestName  = htmlspecialchars($booking['guest_first_name']);
        $chatUrl    = chatLink($booking['reply_token']);
        $guestEmail = $booking['guest_email'];

        $htmlBody = "
        <html><body style='font-family:Arial,sans-serif;color:#3D3529;max-width:600px;margin:0 auto;'>
            <h2 style='color:#1B3A4B;'>Message from Lustforlife Hotel</h2>
            <p>Dear {$guestName},</p>

            <div style='padding:1rem;background:#F5F1EB;border-left:3px solid #C8A96E;margin:1rem 0;'>
                " . nl2br(htmlspecialchars($body)) . "
            </div>

            <p style='text-align:center;margin:2rem 0;'>
                <a href='{$chatUrl}' style='display:inline-block;background:#1B3A4B;color:white;padding:12px 28px;text-decoration:none;letter-spacing:0.08em;font-size:14px;'>REPLY TO THIS MESSAGE</a>
            </p>

            " . (count($history) > 0 ? "
            <hr style='border:none;border-top:1px solid #eee;margin:2rem 0;'>
            <p style='color:#7A7062;font-size:12px;margin-bottom:0.5rem;'>Full conversation history:</p>
            {$historyHtml}
            " : "") . "

            <hr style='border:none;border-top:1px solid #eee;margin:2rem 0;'>
            <p style='color:#C8A96E;font-size:12px;'>Lustforlife — Boutique Family Hotel by the Black Sea</p>
        </body></html>";

        $sent = sendEmail($guestEmail, $subject, $htmlBody);

        jsonResponse(['success' => true, 'sent' => $sent]);
        break;

    // ── Admin: count all unread incoming messages across all bookings ──────────
    case 'unread_count':
        requireAdmin();
        $count = $db->query("
            SELECT COUNT(*) FROM booking_messages
            WHERE direction = 'incoming' AND admin_read_at IS NULL
        ")->fetchColumn();
        jsonResponse(['unread' => (int) $count]);
        break;

    // ── Admin: mark all messages in a booking as read ─────────────────────────
    case 'mark_read':
        requireAdmin();
        $data      = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        if (!$bookingId) jsonResponse(['error' => 'Booking ID required'], 400);

        $db->prepare("
            UPDATE booking_messages
            SET admin_read_at = NOW()
            WHERE booking_id = ? AND direction = 'incoming' AND admin_read_at IS NULL
        ")->execute([$bookingId]);

        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}
?>
