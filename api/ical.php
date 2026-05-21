<?php
require_once '../includes/config.php';

$action = $_GET['action'] ?? '';

// iCal feed URLs from Booking.com (per room)
$ICAL_FEEDS = [
    1 => 'https://ical.booking.com/v1/export?t=f090a833-2d39-4dc2-82ac-6716d7dfa0f9', // Beige Suite
    2 => 'https://ical.booking.com/v1/export?t=89a6b361-82f3-44be-8e2f-29f7b5de4889', // Violet Suite
    3 => 'https://ical.booking.com/v1/export?t=a15e51e4-5e4a-4be8-9b72-b3d47374a19c', // White Room
    4 => 'https://ical.booking.com/v1/export?t=78e2e8ad-198a-4788-b63d-ad0d85cbbe0b', // Grey Room
];

switch ($action) {

    // EXPORT: Generate iCal feed for a room (Booking.com imports this)
    case 'export':
        $roomId = intval($_GET['room'] ?? 0);
        if (!$roomId || $roomId < 1 || $roomId > 5) {
            http_response_code(400);
            die('Invalid room');
        }

        $db = getDB();
        $stmt = $db->prepare("
            SELECT b.check_in, b.check_out, b.guest_first_name, b.guest_last_name, b.id, b.source
            FROM bookings b
            WHERE b.room_id = ? AND b.status IN ('confirmed', 'blocked')
            AND b.check_out >= CURDATE()
            ORDER BY b.check_in
        ");
        $stmt->execute([$roomId]);
        $bookings = $stmt->fetchAll();

        // Get room name
        $stmt = $db->prepare("SELECT name_en FROM rooms WHERE id = ?");
        $stmt->execute([$roomId]);
        $room = $stmt->fetch();
        $roomName = $room ? $room['name_en'] : 'Room ' . $roomId;

        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="lustforlife-' . $roomId . '.ics"');

        echo "BEGIN:VCALENDAR\r\n";
        echo "VERSION:2.0\r\n";
        echo "PRODID:-//Lustforlife Hotel//Booking System//EN\r\n";
        echo "CALSCALE:GREGORIAN\r\n";
        echo "METHOD:PUBLISH\r\n";
        echo "X-WR-CALNAME:Lustforlife - " . $roomName . "\r\n";

        foreach ($bookings as $b) {
            // Only export bookings NOT from booking.com import to avoid loops
            if ($b['source'] === 'booking_com') continue;

            $uid = 'lustforlife-' . $b['id'] . '@lustforlifeodessa.com';
            $dtstart = str_replace('-', '', $b['check_in']);
            $dtend = str_replace('-', '', $b['check_out']);
            $summary = 'Booked - ' . $b['guest_first_name'] . ' ' . substr($b['guest_last_name'], 0, 1) . '.';

            echo "BEGIN:VEVENT\r\n";
            echo "UID:" . $uid . "\r\n";
            echo "DTSTART;VALUE=DATE:" . $dtstart . "\r\n";
            echo "DTEND;VALUE=DATE:" . $dtend . "\r\n";
            echo "SUMMARY:" . $summary . "\r\n";
            echo "DESCRIPTION:Booking from Lustforlife website\r\n";
            echo "STATUS:CONFIRMED\r\n";
            echo "END:VEVENT\r\n";
        }

        echo "END:VCALENDAR\r\n";
        exit;

    // IMPORT: Fetch Booking.com iCal and update local database
    case 'import':
        // This should be called by a cron job every 15-30 minutes
        // Or manually from admin panel
        $db = getDB();
        $imported = 0;
        $cancelled = 0;
        $errors = [];

        foreach ($ICAL_FEEDS as $roomId => $feedUrl) {
            $icalData = @file_get_contents($feedUrl);
            if (!$icalData) {
                $errors[] = "Could not fetch feed for room $roomId";
                continue;
            }

            // Parse iCal events
            $events = parseIcal($icalData);

            // Collect all UIDs currently in the live feed
            $feedUids = [];
            foreach ($events as $event) {
                if (!empty($event['uid'])) $feedUids[] = $event['uid'];
            }

            // ── Cancellation detection ──
            // Any booking_com record whose UID is no longer in the feed has been
            // cancelled on Booking.com — mark it cancelled locally.
            $stmt = $db->prepare("
                SELECT id, special_requests FROM bookings
                WHERE room_id = ? AND source = 'booking_com'
                AND status IN ('confirmed', 'blocked')
            ");
            $stmt->execute([$roomId]);
            foreach ($stmt->fetchAll() as $existing) {
                if (preg_match('/iCal UID: (.+)$/', $existing['special_requests'], $m)) {
                    $existingUid = trim($m[1]);
                    if (!empty($existingUid) && !in_array($existingUid, $feedUids)) {
                        $db->prepare("UPDATE bookings SET status='cancelled' WHERE id=?")
                           ->execute([$existing['id']]);
                        $cancelled++;
                    }
                }
            }

            // ── Import new events ──
            foreach ($events as $event) {
                if (empty($event['dtstart']) || empty($event['dtend'])) continue;

                $checkIn  = formatIcalDate($event['dtstart']);
                $checkOut = formatIcalDate($event['dtend']);
                $uid      = $event['uid'] ?? '';
                $summary  = $event['summary'] ?? 'Booking.com Guest';

                if (!$checkIn || !$checkOut || $checkIn >= $checkOut) continue;
                if (strtotime($checkOut) < time()) continue; // Skip fully past events

                // Detect room closures vs real guest bookings
                $summaryLower = strtolower(trim($summary));
                $isBlock = (
                    strpos($summaryLower, 'closed') !== false ||
                    strpos($summaryLower, 'not available') !== false ||
                    strpos($summaryLower, 'unavailable') !== false ||
                    strpos($summaryLower, 'no vacancy') !== false
                );
                $bookingStatus = $isBlock ? 'blocked' : 'confirmed';

                // Deduplication: UID first (most reliable)
                if ($uid) {
                    $stmt = $db->prepare("
                        SELECT id FROM bookings
                        WHERE room_id = ? AND source = 'booking_com'
                        AND special_requests LIKE ?
                    ");
                    $stmt->execute([$roomId, '%iCal UID: ' . $uid . '%']);
                    if ($stmt->fetch()) continue;
                }

                // Fallback dedup: matching dates (covers records imported before UID tracking)
                $stmt = $db->prepare("
                    SELECT id FROM bookings
                    WHERE room_id = ? AND source = 'booking_com'
                    AND check_in = ? AND check_out = ?
                    AND status IN ('confirmed', 'blocked')
                ");
                $stmt->execute([$roomId, $checkIn, $checkOut]);
                if ($stmt->fetch()) continue;

                // Skip if a non-Booking.com booking already covers these dates
                $stmt = $db->prepare("
                    SELECT COUNT(*) FROM bookings
                    WHERE room_id = ? AND source != 'booking_com'
                    AND status IN ('confirmed', 'blocked')
                    AND check_in < ? AND check_out > ?
                ");
                $stmt->execute([$roomId, $checkOut, $checkIn]);
                if ($stmt->fetchColumn() > 0) continue;

                // Guest name / label
                if ($isBlock) {
                    $firstName = 'Закрыто';
                    $lastName  = 'BC';
                } else {
                    $guestName = trim(str_replace(['Booked', 'Reserved', '-'], '', $summary));
                    if (empty($guestName)) $guestName = 'Booking.com Guest';
                    $nameParts = explode(' ', $guestName, 2);
                    $firstName = $nameParts[0];
                    $lastName  = $nameParts[1] ?? '';
                }

                // Price (0 for closures)
                $price = 0;
                if (!$isBlock) {
                    $stmt = $db->prepare("SELECT price_per_night FROM rooms WHERE id = ?");
                    $stmt->execute([$roomId]);
                    $room   = $stmt->fetch();
                    $nights = (strtotime($checkOut) - strtotime($checkIn)) / 86400;
                    $price  = $room ? $room['price_per_night'] * $nights : 0;
                }

                // Insert
                $stmt = $db->prepare("
                    INSERT INTO bookings
                        (room_id, guest_first_name, guest_last_name, guest_email,
                         check_in, check_out, total_price, special_requests, status, source)
                    VALUES (?, ?, ?, 'booking.com', ?, ?, ?, ?, ?, 'booking_com')
                ");
                $stmt->execute([
                    $roomId, $firstName, $lastName,
                    $checkIn, $checkOut, $price,
                    'iCal UID: ' . $uid,
                    $bookingStatus
                ]);
                $imported++;
            }
        }

        // success = false only when ALL feeds failed (total outage)
        $totalFeeds  = count($ICAL_FEEDS);
        $feedSuccess = ($totalFeeds > 0) && (count($errors) < $totalFeeds);

        if (isset($_GET['format']) && $_GET['format'] === 'json') {
            header('Content-Type: application/json');
            echo json_encode([
                'success'   => $feedSuccess,
                'imported'  => $imported,
                'cancelled' => $cancelled,
                'errors'    => $errors
            ]);
        } else {
            echo "Imported: $imported | Cancelled: $cancelled\n";
            if ($errors) echo "Errors: " . implode(', ', $errors) . "\n";
        }
        exit;

    // STATUS: Check last sync status
    case 'status':
        header('Content-Type: application/json');
        $db = getDB();
        $stmt = $db->query("SELECT COUNT(*) FROM bookings WHERE source = 'booking_com'");
        $bcCount = $stmt->fetchColumn();
        $stmt = $db->query("SELECT MAX(created_at) FROM bookings WHERE source = 'booking_com'");
        $lastImport = $stmt->fetchColumn();

        echo json_encode([
            'booking_com_bookings' => $bcCount,
            'last_import' => $lastImport,
            'feeds_configured' => count($ICAL_FEEDS)
        ]);
        exit;

    default:
        http_response_code(400);
        die('Invalid action');
}

// Parse iCal format
function parseIcal($data) {
    $events = [];
    $current = null;

    // RFC 5545 §3.1: unfold long lines (CRLF + SPACE/TAB = continuation)
    $data = preg_replace("/\r\n[ \t]/", '', $data);
    $data = preg_replace("/\n[ \t]/",   '', $data);  // also handle bare-LF feeds

    $lines = explode("\n", str_replace("\r\n", "\n", $data));

    foreach ($lines as $line) {
        $line = trim($line);
        
        if ($line === 'BEGIN:VEVENT') {
            $current = [];
        } elseif ($line === 'END:VEVENT' && $current !== null) {
            $events[] = $current;
            $current = null;
        } elseif ($current !== null) {
            if (strpos($line, 'DTSTART') === 0) {
                $current['dtstart'] = extractIcalValue($line);
            } elseif (strpos($line, 'DTEND') === 0) {
                $current['dtend'] = extractIcalValue($line);
            } elseif (strpos($line, 'SUMMARY') === 0) {
                $current['summary'] = extractIcalValue($line);
            } elseif (strpos($line, 'UID') === 0) {
                $current['uid'] = extractIcalValue($line);
            }
        }
    }

    return $events;
}

function extractIcalValue($line) {
    // Handle both "DTSTART:20250601" and "DTSTART;VALUE=DATE:20250601"
    $pos = strpos($line, ':');
    if ($pos === false) return '';
    return trim(substr($line, $pos + 1));
}

function formatIcalDate($dateStr) {
    $dateStr = preg_replace('/[^0-9]/', '', substr($dateStr, 0, 8));
    if (strlen($dateStr) !== 8) return '';
    return substr($dateStr, 0, 4) . '-' . substr($dateStr, 4, 2) . '-' . substr($dateStr, 6, 2);
}
?>
