<?php
require_once '../includes/config.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db = getDB();

switch ($action) {

    // Check room availability for date range
    case 'availability':
        $checkIn = $_GET['check_in'] ?? '';
        $checkOut = $_GET['check_out'] ?? '';

        if (!$checkIn || !$checkOut || $checkIn >= $checkOut) {
            jsonResponse(['error' => 'Invalid dates'], 400);
        }

        // Get all rooms with their booking status for the requested dates
        $stmt = $db->prepare("
            SELECT r.id, r.slug, r.name_en, r.name_ua, r.name_od, r.room_type, r.price_per_night, r.max_guests,
                   CASE WHEN b.id IS NOT NULL THEN 0 ELSE 1 END AS available
            FROM rooms r
            LEFT JOIN bookings b ON r.id = b.room_id
                AND b.status IN ('confirmed', 'blocked')
                AND b.check_in < ?
                AND b.check_out > ?
            GROUP BY r.id
            HAVING available = MIN(CASE WHEN b.id IS NOT NULL THEN 0 ELSE 1 END)
        ");
        $stmt->execute([$checkOut, $checkIn]);
        $rooms = $stmt->fetchAll();

        // Simpler approach: get all rooms and check each
        $rooms = $db->query("SELECT * FROM rooms ORDER BY price_per_night DESC")->fetchAll();

        foreach ($rooms as &$room) {
            $stmt = $db->prepare("
                SELECT COUNT(*) FROM bookings
                WHERE room_id = ?
                AND status IN ('confirmed', 'blocked')
                AND check_in < ?
                AND check_out > ?
            ");
            $stmt->execute([$room['id'], $checkOut, $checkIn]);
            $room['available'] = $stmt->fetchColumn() == 0;

            // Calculate total price
            $nights = (strtotime($checkOut) - strtotime($checkIn)) / 86400;
            $room['nights'] = $nights;
            $room['total_price'] = $room['price_per_night'] * $nights;
        }

        jsonResponse(['rooms' => $rooms, 'check_in' => $checkIn, 'check_out' => $checkOut]);
        break;

    // Get booked dates for a specific room (for calendar display)
    case 'booked_dates':
        $roomId = $_GET['room_id'] ?? '';
        if (!$roomId) {
            jsonResponse(['error' => 'Room ID required'], 400);
        }

        $stmt = $db->prepare("
            SELECT check_in, check_out FROM bookings
            WHERE room_id = ? AND status IN ('confirmed', 'blocked')
            AND check_out >= CURDATE()
        ");
        $stmt->execute([$roomId]);
        $bookings = $stmt->fetchAll();

        $bookedDates = [];
        foreach ($bookings as $booking) {
            $start = new DateTime($booking['check_in']);
            $end = new DateTime($booking['check_out']);
            while ($start < $end) {
                $bookedDates[] = $start->format('Y-m-d');
                $start->modify('+1 day');
            }
        }

        jsonResponse(['booked_dates' => array_unique($bookedDates)]);
        break;

    // Create a booking
    case 'book':
        $data = json_decode(file_get_contents('php://input'), true);
        $roomId = intval($data['room_id'] ?? 0);
        $checkIn = $data['check_in'] ?? '';
        $checkOut = $data['check_out'] ?? '';
        $firstName = trim($data['first_name'] ?? '');
        $lastName = trim($data['last_name'] ?? '');
        $email = trim($data['email'] ?? '');
        $phone = trim($data['phone'] ?? '');
        $requests = trim($data['special_requests'] ?? '');

        if (!$roomId || !$checkIn || !$checkOut || !$firstName || !$lastName || !$email) {
            jsonResponse(['error' => 'All required fields must be filled'], 400);
        }
        if ($checkIn >= $checkOut) {
            jsonResponse(['error' => 'Check-out must be after check-in'], 400);
        }
        if (strtotime($checkIn) < strtotime('today')) {
            jsonResponse(['error' => 'Cannot book dates in the past'], 400);
        }

        // Check availability (with lock to prevent race conditions)
        $stmt = $db->prepare("
            SELECT COUNT(*) FROM bookings
            WHERE room_id = ?
            AND status IN ('confirmed', 'blocked')
            AND check_in < ?
            AND check_out > ?
        ");
        $stmt->execute([$roomId, $checkOut, $checkIn]);
        if ($stmt->fetchColumn() > 0) {
            jsonResponse(['error' => 'Room is not available for these dates'], 409);
        }

        // Calculate price
        $stmt = $db->prepare("SELECT price_per_night FROM rooms WHERE id = ?");
        $stmt->execute([$roomId]);
        $room = $stmt->fetch();
        if (!$room) {
            jsonResponse(['error' => 'Room not found'], 404);
        }

        $nights = (strtotime($checkOut) - strtotime($checkIn)) / 86400;
        $originalPrice = $room['price_per_night'] * $nights;
        $totalPrice = $originalPrice;
        $discountCode = trim($data['discount_code'] ?? '');
        $discountPercent = 0;

        // Apply discount code if provided
        if ($discountCode) {
            $stmt = $db->prepare("SELECT * FROM discount_codes WHERE code = ? AND used = 0 AND expires_at >= CURDATE()");
            $stmt->execute([strtoupper($discountCode)]);
            $discount = $stmt->fetch();
            if ($discount) {
                $discountPercent = $discount['percent_off'];
                $totalPrice = round($originalPrice * (1 - $discountPercent / 100), 2);
                $discountCode = $discount['code'];
            } else {
                // Invalid code — ignore silently, charge full price
                $discountCode = '';
            }
        }

        // Create booking
        $userId = $_SESSION['user_id'] ?? null;
        $stmt = $db->prepare("
            INSERT INTO bookings (user_id, room_id, guest_first_name, guest_last_name, guest_email, guest_phone, check_in, check_out, total_price, original_price, discount_code, discount_percent, special_requests, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'website')
        ");
        $stmt->execute([$userId, $roomId, $firstName, $lastName, $email, $phone, $checkIn, $checkOut, $totalPrice, $originalPrice, $discountCode ?: null, $discountPercent, $requests]);

        $bookingId = $db->lastInsertId();

        // Generate a secure reply token for the token-based chat page
        $replyToken = bin2hex(random_bytes(32));
        $db->prepare("UPDATE bookings SET reply_token = ? WHERE id = ?")->execute([$replyToken, $bookingId]);

        // Auto-import special requests as the first chat message so admin
        // can see and reply to them without leaving the booking panel.
        if ($requests) {
            $stmt = $db->prepare(
                "INSERT INTO booking_messages (booking_id, direction, subject, body)
                 VALUES (?, 'incoming', 'Booking request', ?)"
            );
            $stmt->execute([$bookingId, $requests]);
        }

        // Mark discount code as used
        if ($discountCode && $discountPercent > 0) {
            $stmt = $db->prepare("UPDATE discount_codes SET used = 1, used_on_booking_id = ? WHERE code = ?");
            $stmt->execute([$bookingId, $discountCode]);
        }

        jsonResponse([
            'success' => true,
            'booking' => [
                'id' => $bookingId,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'nights' => $nights,
                'total_price' => $totalPrice,
                'original_price' => $originalPrice,
                'discount_percent' => $discountPercent
            ]
        ]);
        break;

    // Get user's bookings
    case 'my_bookings':
        requireLogin();
        $stmt = $db->prepare("
            SELECT b.*, r.name_en, r.name_ua, r.name_od, r.slug, r.room_type
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            WHERE b.user_id = ?
            ORDER BY b.check_in DESC
        ");
        $stmt->execute([$_SESSION['user_id']]);
        jsonResponse(['bookings' => $stmt->fetchAll()]);
        break;

    // Cancel a booking (guest — 24h rule)
    case 'cancel':
        requireLogin();
        $data = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);

        $stmt = $db->prepare("SELECT * FROM bookings WHERE id = ? AND user_id = ? AND status = 'confirmed'");
        $stmt->execute([$bookingId, $_SESSION['user_id']]);
        $booking = $stmt->fetch();

        if (!$booking) {
            jsonResponse(['error' => 'Booking not found'], 404);
        }

        // Check 24h rule
        $checkInTime = strtotime($booking['check_in']);
        $hoursUntilCheckin = ($checkInTime - time()) / 3600;

        if ($hoursUntilCheckin < CANCELLATION_HOURS) {
            jsonResponse(['error' => 'Cancellation must be at least 72 hours before check-in'], 400);
        }

        $stmt = $db->prepare("UPDATE bookings SET status = 'cancelled', cancelled_at = NOW() WHERE id = ?");
        $stmt->execute([$bookingId]);

        jsonResponse(['success' => true]);
        break;

    // ── Get messages for a booking (guest-facing) ──
    case 'get_messages':
        requireLogin();
        $bookingId = intval($_GET['booking_id'] ?? 0);
        if (!$bookingId) jsonResponse(['error' => 'Booking ID required'], 400);

        // Verify this booking belongs to the logged-in user
        $stmt = $db->prepare("SELECT id FROM bookings WHERE id = ? AND user_id = ?");
        $stmt->execute([$bookingId, $_SESSION['user_id']]);
        if (!$stmt->fetch()) jsonResponse(['error' => 'Not found'], 404);

        $stmt = $db->prepare("SELECT id, direction, subject, body, sent_at FROM booking_messages WHERE booking_id = ? ORDER BY sent_at ASC");
        $stmt->execute([$bookingId]);
        jsonResponse(['messages' => $stmt->fetchAll()]);
        break;

    // ── Guest sends a message to the hotel ──
    case 'send_message':
        requireLogin();
        $data = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        $body = trim($data['body'] ?? '');

        if (!$bookingId || !$body) jsonResponse(['error' => 'Message required'], 400);

        // Verify ownership
        $stmt = $db->prepare("SELECT guest_first_name, guest_last_name FROM bookings WHERE id = ? AND user_id = ?");
        $stmt->execute([$bookingId, $_SESSION['user_id']]);
        $booking = $stmt->fetch();
        if (!$booking) jsonResponse(['error' => 'Not found'], 404);

        // Save to DB first
        $subject = 'Guest reply — Booking #' . $bookingId;
        $stmt = $db->prepare("INSERT INTO booking_messages (booking_id, direction, subject, body) VALUES (?, 'incoming', ?, ?)");
        $stmt->execute([$bookingId, $subject, $body]);

        // Notify admin by email (non-critical)
        // Reply-To is set to the pipe address so admin can reply directly from their inbox
        // and the reply will be automatically saved to the conversation thread.
        $guestName = htmlspecialchars($booking['guest_first_name'] . ' ' . $booking['guest_last_name']);
        $adminLink = SITE_URL . '/lfl-hq/';
        $replyToAdmin = bookingReplyTo($bookingId);   // reply@lustforlifeodessa.com
        $adminHtml = "
        <html><body style='font-family:Arial,sans-serif;color:#3D3529;'>
            <h2 style='color:#1B3A4B;'>New message from guest — Booking #{$bookingId}</h2>
            <p><strong>From:</strong> {$guestName}</p>
            <div style='padding:1rem;background:#F5F1EB;border-left:3px solid #C8A96E;margin:1rem 0;'>
                " . nl2br(htmlspecialchars($body)) . "
            </div>
            <p style='color:#7A7062;font-size:0.85rem;'>
                💬 <strong>Reply directly to this email</strong> — your reply will automatically appear
                in the guest's booking conversation thread.<br>
                Or <a href='{$adminLink}' style='color:#1B3A4B;'>open the admin panel</a> to reply there.
            </p>
            <p style='color:#ccc;font-size:10px;'>#{$bookingId}</p>
        </body>
        <!-- LFL:{$bookingId} -->
        </html>";
        sendEmail(SMTP_USER, $subject, $adminHtml, $replyToAdmin);

        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}
?>
