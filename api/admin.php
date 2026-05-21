<?php
require_once '../includes/config.php';
header('Content-Type: application/json');

requireAdmin();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db = getDB();

switch ($action) {

    // Dashboard stats
    case 'stats':
        $stats = [];
        // "Real" bookings = confirmed (website/BC guest) OR phone bookings (admin/blocked)
        // Excluded: BC закрыто (booking_com + blocked) = room closures, not actual guests
        $realCond = "(status = 'confirmed' OR (source = 'admin' AND status = 'blocked'))";
        $stats['total_bookings'] = $db->query("SELECT COUNT(*) FROM bookings WHERE $realCond")->fetchColumn();
        $stats['upcoming']       = $db->query("SELECT COUNT(*) FROM bookings WHERE $realCond AND check_in >= CURDATE()")->fetchColumn();
        $stats['total_revenue']  = $db->query("SELECT COALESCE(SUM(total_price), 0) FROM bookings WHERE $realCond")->fetchColumn();
        $stats['total_users']    = $db->query("SELECT COUNT(*) FROM users WHERE role = 'guest'")->fetchColumn();

        // Occupancy this calendar month (booked room-nights / total room-nights)
        $monthStart  = date('Y-m-01');
        $monthEnd    = date('Y-m-t');
        $daysInMonth = (int) date('t');
        $totalRooms  = (int) $db->query("SELECT COUNT(*) FROM rooms")->fetchColumn();
        $stmtOcc = $db->prepare("
            SELECT COALESCE(SUM(
                DATEDIFF(LEAST(check_out, ?), GREATEST(check_in, ?))
            ), 0) FROM bookings
            WHERE $realCond AND check_in < ? AND check_out > ?
        ");
        $stmtOcc->execute([$monthEnd, $monthStart, $monthEnd, $monthStart]);
        $bookedNights = (int) $stmtOcc->fetchColumn();
        $totalNights  = $totalRooms * $daysInMonth;
        $stats['occupancy_this_month'] = $totalNights > 0 ? round($bookedNights / $totalNights * 100) : 0;

        $stmt = $db->query("SELECT b.*, r.name_en, r.slug FROM bookings b JOIN rooms r ON b.room_id = r.id WHERE (b.status = 'confirmed' OR (b.source = 'admin' AND b.status = 'blocked') OR (b.source = 'website' AND b.status = 'blocked')) AND b.check_in >= CURDATE() ORDER BY b.check_in ASC LIMIT 10");
        $stats['next_bookings'] = $stmt->fetchAll();

        // Feature 1: Today's arrivals/departures
        $stmtArrivals = $db->query("SELECT b.id, b.guest_first_name, b.guest_last_name, b.check_in, b.check_out, b.status, b.source, r.name_en FROM bookings b JOIN rooms r ON b.room_id = r.id WHERE b.check_in = CURDATE() AND (b.status = 'confirmed' OR (b.source = 'admin' AND b.status = 'blocked')) ORDER BY b.guest_first_name");
        $stats['arriving_today'] = $stmtArrivals->fetchAll();

        $stmtDepartures = $db->query("SELECT b.id, b.guest_first_name, b.guest_last_name, b.check_in, b.check_out, b.status, b.source, r.name_en FROM bookings b JOIN rooms r ON b.room_id = r.id WHERE b.check_out = CURDATE() AND (b.status = 'confirmed' OR (b.source = 'admin' AND b.status = 'blocked')) ORDER BY b.guest_first_name");
        $stats['departing_today'] = $stmtDepartures->fetchAll();

        jsonResponse($stats);
        break;

    // Calendar data for a specific month
    case 'calendar':
        $year = intval($_GET['year'] ?? date('Y'));
        $month = intval($_GET['month'] ?? date('n'));
        $monthStart = sprintf('%04d-%02d-01', $year, $month);
        $monthEnd = date('Y-m-t', strtotime($monthStart));

        $stmt = $db->prepare("
            SELECT b.id, b.room_id, b.guest_first_name, b.guest_last_name, b.guest_email, b.guest_phone,
                   b.check_in, b.check_out, b.total_price, b.status, b.source, b.special_requests,
                   b.discount_code, b.discount_percent,
                   r.name_en, r.slug
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            WHERE b.status IN ('confirmed', 'blocked')
            AND b.check_out > ?
            AND b.check_in <= ?
            ORDER BY b.check_in
        ");
        $stmt->execute([$monthStart, $monthEnd]);
        $bookings = $stmt->fetchAll();

        $rooms = $db->query("SELECT * FROM rooms ORDER BY id")->fetchAll();

        jsonResponse([
            'year' => $year,
            'month' => $month,
            'bookings' => $bookings,
            'rooms' => $rooms
        ]);
        break;

    // Get single booking details
    case 'booking_detail':
        $id = intval($_GET['id'] ?? 0);
        if (!$id) jsonResponse(['error' => 'ID required'], 400);

        $stmt = $db->prepare("
            SELECT b.*, r.name_en, r.slug, r.room_type, r.price_per_night,
                   u.email as user_email, u.phone as user_phone, u.city, u.country
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            LEFT JOIN users u ON b.user_id = u.id
            WHERE b.id = ?
        ");
        $stmt->execute([$id]);
        $booking = $stmt->fetch();
        if (!$booking) jsonResponse(['error' => 'Booking not found'], 404);

        // Get messages
        $stmt = $db->prepare("SELECT * FROM booking_messages WHERE booking_id = ? ORDER BY sent_at ASC");
        $stmt->execute([$id]);
        $messages = $stmt->fetchAll();

        // Build chat link for this booking's reply_token
        $chatUrl = $booking['reply_token'] ? chatLink($booking['reply_token']) : null;

        jsonResponse(['booking' => $booking, 'messages' => $messages, 'chat_url' => $chatUrl]);
        break;

    // ── Admin: count unread incoming messages ─────────────────────────────────
    case 'unread_count':
        $count = $db->query("
            SELECT COUNT(*) FROM booking_messages
            WHERE direction = 'incoming' AND admin_read_at IS NULL
        ")->fetchColumn();
        jsonResponse(['unread' => (int) $count]);
        break;

    // ── Admin: mark all messages in a booking as read ─────────────────────────
    case 'mark_read':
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

    // Send message to guest from booking page (saves to DB + sends email with chat link)
    case 'send_email':
        $data      = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        $body      = trim($data['body'] ?? '');

        if (!$bookingId || !$body) {
            jsonResponse(['error' => 'Message required'], 400);
        }

        // Get booking with reply_token
        $stmt = $db->prepare("SELECT guest_email, guest_first_name, reply_token FROM bookings WHERE id = ?");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();
        if (!$booking) jsonResponse(['error' => 'Booking not found'], 404);

        $email     = $booking['guest_email'];
        $name      = $booking['guest_first_name'];
        $chatUrl   = $booking['reply_token'] ? chatLink($booking['reply_token']) : (SITE_URL . '/user/account.html');
        $subject   = 'Message from Lustforlife Hotel — Booking #' . $bookingId;

        // ── Save to DB FIRST — always succeeds even if email fails ──
        $stmt = $db->prepare("INSERT INTO booking_messages (booking_id, direction, subject, body) VALUES (?, 'outgoing', ?, ?)");
        $stmt->execute([$bookingId, $subject, $body]);

        // ── Load conversation history for context ──
        $stmt = $db->prepare("
            SELECT direction, body, sent_at
            FROM booking_messages
            WHERE booking_id = ?
            ORDER BY sent_at ASC
        ");
        $stmt->execute([$bookingId]);
        $history = $stmt->fetchAll();

        // Build conversation history HTML (all messages including the one just saved)
        $historyHtml = '';
        foreach ($history as $msg) {
            $isHotel = $msg['direction'] === 'outgoing';
            $label   = $isHotel ? 'Lustforlife Hotel' : htmlspecialchars($name);
            $bgColor = $isHotel ? '#F5F1EB' : '#E8EEF2';
            $border  = $isHotel ? '#C8A96E' : '#1B3A4B';
            $date    = date('d M Y, H:i', strtotime($msg['sent_at']));
            $historyHtml .= "
            <div style='margin-bottom:0.75rem;padding:0.75rem 1rem;background:{$bgColor};border-left:3px solid {$border};'>
                <p style='margin:0 0 4px;font-size:11px;color:#999;'>{$label} · {$date}</p>
                <p style='margin:0;'>" . nl2br(htmlspecialchars($msg['body'])) . "</p>
            </div>";
        }

        // ── Build HTML email with chat reply button ──
        $htmlBody = "
        <html>
        <body style='font-family:Arial,sans-serif;color:#3D3529;max-width:600px;margin:0 auto;'>
            <h2 style='color:#1B3A4B;'>Message from Lustforlife Hotel</h2>
            <p>Dear " . htmlspecialchars($name) . ",</p>
            <div style='padding:1rem;background:#F5F1EB;border-left:3px solid #C8A96E;margin:1rem 0;'>
                " . nl2br(htmlspecialchars($body)) . "
            </div>
            <p style='text-align:center;margin:1.5rem 0;'>
                <a href='{$chatUrl}' style='display:inline-block;background:#1B3A4B;color:white;padding:12px 28px;text-decoration:none;letter-spacing:0.08em;font-size:14px;'>REPLY TO THIS MESSAGE</a>
            </p>
            " . (count($history) > 1 ? "
            <hr style='border:none;border-top:1px solid #eee;margin:1.5rem 0;'>
            <p style='color:#7A7062;font-size:12px;margin-bottom:0.5rem;'>Conversation history:</p>
            {$historyHtml}
            " : "") . "
            <hr style='border:none;border-top:1px solid #eee;margin:2rem 0;'>
            <p style='color:#C8A96E;font-size:12px;'>Lustforlife — Boutique Family Hotel by the Black Sea</p>
        </body>
        </html>";

        // ── Attempt email (non-critical — DB record already saved) ──
        $sent = sendEmail($email, $subject, $htmlBody);

        jsonResponse(['success' => true, 'sent' => $sent]);
        break;

    // Block dates (manual booking)
    case 'block_dates':
        $data = json_decode(file_get_contents('php://input'), true);
        $roomId = intval($data['room_id'] ?? 0);
        $checkIn = $data['check_in'] ?? '';
        $checkOut = $data['check_out'] ?? '';
        $guestName = trim($data['guest_name'] ?? 'Walk-in Guest');
        $guestPhone = trim($data['guest_phone'] ?? '');
        $note = trim($data['note'] ?? '');

        if (!$roomId || !$checkIn || !$checkOut) {
            jsonResponse(['error' => 'Room, check-in, and check-out required'], 400);
        }

        // Check availability
        $stmt = $db->prepare("SELECT COUNT(*) FROM bookings WHERE room_id = ? AND status IN ('confirmed','blocked') AND check_in < ? AND check_out > ?");
        $stmt->execute([$roomId, $checkOut, $checkIn]);
        if ($stmt->fetchColumn() > 0) {
            jsonResponse(['error' => 'Room already booked for these dates'], 409);
        }

        $nameParts = explode(' ', $guestName, 2);
        $firstName = $nameParts[0];
        $lastName = $nameParts[1] ?? '';

        $nights = (strtotime($checkOut) - strtotime($checkIn)) / 86400;
        $stmt = $db->prepare("SELECT price_per_night FROM rooms WHERE id = ?");
        $stmt->execute([$roomId]);
        $room = $stmt->fetch();
        $totalPrice = $room['price_per_night'] * $nights;

        $stmt = $db->prepare("INSERT INTO bookings (room_id, guest_first_name, guest_last_name, guest_email, guest_phone, check_in, check_out, total_price, special_requests, status, source) VALUES (?, ?, ?, 'phone-booking', ?, ?, ?, ?, ?, 'blocked', 'admin')");
        $stmt->execute([$roomId, $firstName, $lastName, $guestPhone, $checkIn, $checkOut, $totalPrice, $note]);

        jsonResponse(['success' => true, 'booking_id' => $db->lastInsertId()]);
        break;

    // Cancel booking
    case 'admin_cancel':
        $data = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        $stmt = $db->prepare("UPDATE bookings SET status = 'cancelled', cancelled_at = NOW() WHERE id = ? AND status IN ('confirmed','blocked')");
        $stmt->execute([$bookingId]);
        jsonResponse(['success' => $stmt->rowCount() > 0]);
        break;

    // Confirm wire transfer — changes blocked → confirmed, updates JSON file, emails guest
    case 'confirm_wire':
        $data      = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        if (!$bookingId) jsonResponse(['error' => 'booking_id required'], 400);

        // Fetch the booking with room info
        $stmt = $db->prepare("
            SELECT b.*, r.name_en
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            WHERE b.id = ?
        ");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();

        if (!$booking)                        jsonResponse(['error' => 'Booking not found'], 404);
        if ($booking['status'] !== 'blocked') jsonResponse(['error' => 'Not a wire-pending booking', 'status' => $booking['status']], 409);

        // Update MySQL: blocked → confirmed
        $db->prepare("UPDATE bookings SET status = 'confirmed' WHERE id = ? AND status = 'blocked'")
           ->execute([$bookingId]);

        // Extract LFL ref from special_requests column ([LFL:XXX] tag written by db_helpers.php)
        $lflRef = null;
        if (preg_match('/\[LFL:([A-Z0-9\-]+)\]/', $booking['special_requests'] ?? '', $m)) {
            $lflRef = $m[1];
        }

        // Update the JSON booking file: status → paid, paid_at → now
        $jsonUpdated = false;
        if ($lflRef) {
            $bookingsDir = __DIR__ . '/../bookings_data';
            $jsonFile    = $bookingsDir . '/' . $lflRef . '.json';
            if (file_exists($jsonFile)) {
                $json = json_decode((string) @file_get_contents($jsonFile), true);
                if (is_array($json)) {
                    $json['status']         = 'paid';
                    $json['paid_at']        = time();
                    $json['payment_method'] = 'wire';
                    $tmp = $jsonFile . '.tmp';
                    if (file_put_contents($tmp, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
                        rename($tmp, $jsonFile);
                        $jsonUpdated = true;
                    }
                }
            }
        }

        // Send booking confirmation email to guest
        $guestEmail = $booking['guest_email'];
        $guestName  = $booking['guest_first_name'];
        $roomName   = $booking['name_en'];
        $checkIn    = $booking['check_in'];
        $checkOut   = $booking['check_out'];
        $total      = number_format((float) $booking['total_price'], 0, ',', ' ');
        $ref        = $lflRef ?? ('Booking #' . $bookingId);

        $subject  = 'Booking Confirmed — ' . $ref . ' | Lustforlife Hotel';
        $htmlBody = "
        <html>
        <body style='font-family:Georgia,serif;color:#2c2c2c;max-width:600px;margin:0 auto;padding:24px'>
          <h2 style='color:#b89c6e;border-bottom:1px solid #e8dcc8;padding-bottom:8px'>
            &#10003; Your Booking is Confirmed!
          </h2>
          <p>Dear " . htmlspecialchars($guestName) . ",</p>
          <p>Great news — we have received your wire transfer and your booking is now confirmed.
             We look forward to welcoming you to Lustforlife Hotel!</p>
          <table style='width:100%;border-collapse:collapse;margin:16px 0'>
            <tr><td style='padding:6px 0;color:#888'>Booking Reference</td>
                <td style='font-weight:bold'>" . htmlspecialchars($ref) . "</td></tr>
            <tr><td style='padding:6px 0;color:#888'>Room</td>
                <td>" . htmlspecialchars($roomName) . "</td></tr>
            <tr><td style='padding:6px 0;color:#888'>Check-in</td>
                <td>" . htmlspecialchars($checkIn) . "</td></tr>
            <tr><td style='padding:6px 0;color:#888'>Check-out</td>
                <td>" . htmlspecialchars($checkOut) . "</td></tr>
            <tr><td style='padding:6px 0;color:#888'>Amount Paid</td>
                <td style='color:#b89c6e;font-weight:bold'>{$total} \u20b4</td></tr>
          </table>
          <p style='color:#888;font-size:0.9em'>If you have any questions, please reply to this email — we are happy to help.</p>
          <p style='color:#b89c6e'>&#10022; &nbsp;Lustforlife Hotel — Boutique by the Black Sea</p>
        </body>
        </html>";

        $sent = sendEmail($guestEmail, $subject, $htmlBody);

        jsonResponse(['success' => true, 'email_sent' => $sent, 'json_updated' => $jsonUpdated, 'ref' => $ref]);
        break;

    // Messages overview — all real-guest bookings with message counts, sorted unread first
    case 'messages_overview':
        $archived = intval($_GET['archived'] ?? 0); // 0 = Main, 1 = Archive
        $stmt = $db->prepare("
            SELECT b.id, b.guest_first_name, b.guest_last_name, b.guest_email,
                   b.check_in, b.check_out, b.status, b.chat_archived,
                   r.name_en,
                   COUNT(m.id)                                                              AS msg_count,
                   SUM(CASE WHEN m.direction='incoming' AND m.admin_read_at IS NULL THEN 1 ELSE 0 END) AS unread_count,
                   MAX(m.sent_at)                                                           AS last_msg_at,
                   (SELECT SUBSTRING(body,1,90) FROM booking_messages
                    WHERE booking_id = b.id ORDER BY sent_at DESC LIMIT 1)                 AS last_msg_body
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            LEFT JOIN booking_messages m ON m.booking_id = b.id
            WHERE b.guest_email != 'booking.com'
              AND b.chat_archived = ?
            GROUP BY b.id
            ORDER BY unread_count DESC, last_msg_at DESC, b.check_in DESC
        ");
        $stmt->execute([$archived]);
        jsonResponse(['bookings' => $stmt->fetchAll()]);
        break;

    case 'archive_chat':
        $data = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        if (!$bookingId) jsonResponse(['error' => 'booking_id required'], 400);
        $db->prepare("UPDATE bookings SET chat_archived = 1 WHERE id = ?")->execute([$bookingId]);
        jsonResponse(['success' => true]);
        break;

    case 'unarchive_chat':
        $data = json_decode(file_get_contents('php://input'), true);
        $bookingId = intval($data['booking_id'] ?? 0);
        if (!$bookingId) jsonResponse(['error' => 'booking_id required'], 400);
        $db->prepare("UPDATE bookings SET chat_archived = 0 WHERE id = ?")->execute([$bookingId]);
        jsonResponse(['success' => true]);
        break;

    // All bookings list
    case 'all_bookings':
        $filter = $_GET['filter'] ?? 'all';
        $roomFilter = $_GET['room'] ?? '';
        $sql = "SELECT b.*, r.name_en, r.slug, r.room_type FROM bookings b JOIN rooms r ON b.room_id = r.id";
        // Exclude only BC закрыто (room closures); keep phone bookings (admin/blocked)
        $conditions = ["NOT (b.source = 'booking_com' AND b.status = 'blocked')"];
        $params = [];
        if ($filter === 'upcoming') { $conditions[] = "b.check_in >= CURDATE() AND (b.status = 'confirmed' OR (b.source = 'admin' AND b.status = 'blocked'))"; }
        elseif ($filter === 'past') { $conditions[] = "b.check_out < CURDATE()"; }
        elseif ($filter === 'cancelled') { $conditions[] = "b.status = 'cancelled'"; }
        if ($roomFilter) { $conditions[] = "r.slug = ?"; $params[] = $roomFilter; }
        $dateFrom = $_GET['date_from'] ?? '';
        $dateTo   = $_GET['date_to']   ?? '';
        if ($dateFrom) { $conditions[] = "b.check_in >= ?"; $params[] = $dateFrom; }
        if ($dateTo)   { $conditions[] = "b.check_in <= ?"; $params[] = $dateTo;   }
        if ($conditions) $sql .= " WHERE " . implode(" AND ", $conditions);
        $sql .= " ORDER BY b.check_in DESC";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        jsonResponse(['bookings' => $stmt->fetchAll()]);
        break;

    // Rooms list
    case 'rooms':
        jsonResponse(['rooms' => $db->query("SELECT * FROM rooms ORDER BY id")->fetchAll()]);
        break;

    // ── Monthly revenue + occupancy chart (last 12 months) ───────────────────
    case 'monthly_revenue':
        $totalRooms = (int) $db->query("SELECT COUNT(*) FROM rooms")->fetchColumn();
        $realCond   = "(status = 'confirmed' OR (source = 'admin' AND status = 'blocked'))";
        $months     = [];
        for ($i = 11; $i >= 0; $i--) {
            $ts         = strtotime("-{$i} months");
            $year       = date('Y', $ts);
            $month      = date('m', $ts);
            $monthStart = "{$year}-{$month}-01";
            $monthEnd   = date('Y-m-t', strtotime($monthStart));
            $daysInMonth = (int) date('t', strtotime($monthStart));

            // Revenue + booking count for the month
            $stmtRev = $db->prepare("
                SELECT COALESCE(SUM(total_price),0) as revenue, COUNT(*) as bookings
                FROM bookings
                WHERE $realCond AND check_in >= ? AND check_in <= ?
            ");
            $stmtRev->execute([$monthStart, $monthEnd]);
            $row = $stmtRev->fetch();

            // Occupancy
            $occupancy = 0;
            if ($totalRooms > 0) {
                $stmtOcc = $db->prepare("
                    SELECT COALESCE(SUM(
                        DATEDIFF(LEAST(check_out,?), GREATEST(check_in,?))
                    ),0) FROM bookings
                    WHERE $realCond AND check_in < ? AND check_out > ?
                ");
                $stmtOcc->execute([$monthEnd, $monthStart, $monthEnd, $monthStart]);
                $bookedNights = (int) $stmtOcc->fetchColumn();
                $totalNights  = $totalRooms * $daysInMonth;
                $occupancy    = $totalNights > 0 ? round($bookedNights / $totalNights * 100) : 0;
            }

            $months[] = [
                'label'     => "{$year}-{$month}",
                'revenue'   => (float) $row['revenue'],
                'bookings'  => (int)   $row['bookings'],
                'occupancy' => $occupancy,
            ];
        }
        jsonResponse(['months' => $months]);
        break;

    // ── Users list ────────────────────────────────────────────────────────────
    case 'users':
        $search = trim($_GET['search'] ?? '');
        $sql    = "
            SELECT u.id, u.email, u.first_name, u.last_name, u.phone,
                   u.city, u.country, u.created_at,
                   COUNT(b.id)                              AS booking_count,
                   COALESCE(SUM(b.total_price), 0)          AS total_spent
            FROM users u
            LEFT JOIN bookings b ON b.user_id = u.id
                AND (b.status = 'confirmed' OR (b.source = 'admin' AND b.status = 'blocked'))
            WHERE u.role = 'guest'
        ";
        $params = [];
        if ($search) {
            $s       = '%' . $search . '%';
            $sql    .= " AND (u.email LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?)";
            $params  = [$s, $s, $s];
        }
        $sql .= " GROUP BY u.id ORDER BY u.created_at DESC";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        jsonResponse(['users' => $stmt->fetchAll()]);
        break;

    // ── Single user detail + their bookings ───────────────────────────────────
    case 'user_bookings':
        $userId = intval($_GET['user_id'] ?? 0);
        if (!$userId) jsonResponse(['error' => 'User ID required'], 400);

        $stmt = $db->prepare("SELECT id, email, first_name, last_name, phone, city, country, created_at FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) jsonResponse(['error' => 'User not found'], 404);

        $stmt = $db->prepare("
            SELECT b.*, r.name_en, r.slug, r.room_type
            FROM bookings b JOIN rooms r ON b.room_id = r.id
            WHERE b.user_id = ?
            ORDER BY b.check_in DESC
        ");
        $stmt->execute([$userId]);
        jsonResponse(['user' => $user, 'bookings' => $stmt->fetchAll()]);
        break;

    // ── Admin promo codes ─────────────────────────────────────────────────────
    case 'promo_list':
        $stmt = $db->query("SELECT * FROM promo_codes ORDER BY created_at DESC");
        $promos = $stmt->fetchAll();
        // Also return game-generated single-use codes from discount_codes table
        $stmt2 = $db->query("SELECT id, code, percent_off AS percent, used, expires_at, created_at,
                              COALESCE(user_id, 0) AS user_id
                              FROM discount_codes ORDER BY created_at DESC LIMIT 200");
        $gameCodes = $stmt2->fetchAll();
        jsonResponse(['promos' => $promos, 'game_codes' => $gameCodes]);
        break;

    case 'create_promo':
        $data    = json_decode(file_get_contents('php://input'), true);
        $code    = strtoupper(trim($data['code'] ?? ''));
        $percent = intval($data['percent'] ?? 0);
        $maxUses = intval($data['max_uses'] ?? 0);

        if (!$code)                      jsonResponse(['error' => 'Code is required'], 400);
        if ($percent < 1 || $percent > 99) jsonResponse(['error' => 'Percent must be 1–99'], 400);
        if (!preg_match('/^[A-Z0-9_\-]+$/', $code)) jsonResponse(['error' => 'Code may only contain letters, numbers, - and _'], 400);

        // Check uniqueness across both tables
        $stmt = $db->prepare("SELECT id FROM promo_codes WHERE code = ?");
        $stmt->execute([$code]);
        if ($stmt->fetch()) jsonResponse(['error' => 'This code already exists'], 409);

        $stmt = $db->prepare("INSERT INTO promo_codes (code, percent, active, max_uses, uses) VALUES (?, ?, 1, ?, 0)");
        $stmt->execute([$code, $percent, $maxUses]);
        jsonResponse(['success' => true, 'id' => (int) $db->lastInsertId()]);
        break;

    case 'toggle_promo':
        $data    = json_decode(file_get_contents('php://input'), true);
        $promoId = intval($data['promo_id'] ?? 0);
        $active  = intval($data['active'] ?? 0) ? 1 : 0;
        if (!$promoId) jsonResponse(['error' => 'promo_id required'], 400);

        $stmt = $db->prepare("UPDATE promo_codes SET active = ? WHERE id = ?");
        $stmt->execute([$active, $promoId]);
        jsonResponse(['success' => $stmt->rowCount() > 0]);
        break;

    case 'delete_promo':
        $data    = json_decode(file_get_contents('php://input'), true);
        $promoId = intval($data['promo_id'] ?? 0);
        if (!$promoId) jsonResponse(['error' => 'promo_id required'], 400);

        $stmt = $db->prepare("DELETE FROM promo_codes WHERE id = ?");
        $stmt->execute([$promoId]);
        jsonResponse(['success' => $stmt->rowCount() > 0]);
        break;

    // Feature 4: Revenue per room breakdown
    case 'room_revenue':
        $realCond = "(b.status = 'confirmed' OR (b.source = 'admin' AND b.status = 'blocked'))";
        $stmt = $db->query("
            SELECT r.id, r.name_en,
                   COALESCE(SUM(b.total_price), 0) as revenue,
                   COUNT(b.id) as bookings
            FROM rooms r
            LEFT JOIN bookings b ON b.room_id = r.id AND $realCond
            GROUP BY r.id, r.name_en
            ORDER BY revenue DESC
        ");
        jsonResponse(['rooms' => $stmt->fetchAll()]);
        break;

    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}
?>
