<?php
require_once '../includes/config.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db = getDB();

switch ($action) {

    // Generate a discount after game win
    case 'generate':
        $data = json_decode(file_get_contents('php://input'), true);
        $percent = intval($data['percent'] ?? 0);
        $email = trim($data['email'] ?? '');
        $token = $data['token'] ?? '';

        // Validate percent
        if (!in_array($percent, [5, 10, 15])) {
            jsonResponse(['error' => 'Invalid discount'], 400);
        }

        // Generate unique code
        $prefix = 'LUST';
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = $prefix . $percent;
            for ($i = 0; $i < 4; $i++) {
                $code .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $stmt = $db->prepare("SELECT id FROM discount_codes WHERE code = ?");
            $stmt->execute([$code]);
        } while ($stmt->fetch());

        // Set expiry to end of current season (November 30)
        $year = date('Y');
        $month = date('n');
        if ($month > 11) $year++; // If December, next year's season
        $expires = $year . '-11-30';

        // Get user_id if logged in
        $userId = $_SESSION['user_id'] ?? null;

        // Save to database
        $stmt = $db->prepare("INSERT INTO discount_codes (user_id, code, percent_off, expires_at) VALUES (?, ?, ?, ?)");
        $stmt->execute([$userId, $code, $percent, $expires]);

        // Send email if provided
        if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $subject = 'Your Lustforlife Discount Code: ' . $percent . '% OFF!';
            $message = "
            <html>
            <body style='font-family:Arial,sans-serif;color:#3D3529;'>
                <h2 style='color:#1B3A4B;'>Congratulations! 🎉</h2>
                <p>You won a <strong style='color:#27AE60;font-size:1.3em;'>{$percent}% discount</strong> at Lustforlife Hotel!</p>
                <div style='text-align:center;margin:2rem 0;padding:1.5rem;background:#F5F1EB;border:2px dashed #C8A96E;'>
                    <p style='font-size:0.8rem;color:#7A7062;margin-bottom:0.5rem;'>YOUR DISCOUNT CODE</p>
                    <p style='font-family:monospace;font-size:1.8rem;letter-spacing:0.2em;color:#1B3A4B;font-weight:bold;'>{$code}</p>
                </div>
                <p>Use this code when booking your stay at Lustforlife. Enter it in the discount code field on your account booking page.</p>
                <p style='color:#7A7062;font-size:0.85rem;margin-top:1.5rem;'>This code is valid until {$expires} and applies to full-price bookings only (not combinable with other discounts).</p>
                <hr style='border:none;border-top:1px solid #eee;margin:2rem 0;'>
                <p style='color:#C8A96E;font-size:12px;'>Lustforlife — Boutique Family Hotel by the Black Sea</p>
            </body>
            </html>";

            sendEmail($email, $subject, $message);
        }

        jsonResponse(['success' => true, 'code' => $code, 'percent' => $percent, 'expires' => $expires]);
        break;

    // Validate a discount code
    case 'validate':
        $data = json_decode(file_get_contents('php://input'), true);
        $code = strtoupper(trim($data['code'] ?? ''));

        if (!$code) {
            jsonResponse(['error' => 'Please enter a code'], 400);
        }

        // ── Check single-use game codes first ──
        $stmt = $db->prepare("SELECT * FROM discount_codes WHERE code = ? AND used = 0 AND expires_at >= CURDATE()");
        $stmt->execute([$code]);
        $discount = $stmt->fetch();

        if ($discount) {
            jsonResponse([
                'valid'   => true,
                'code'    => $discount['code'],
                'percent' => $discount['percent_off'],
                'expires' => $discount['expires_at'],
                'type'    => 'single_use',
            ]);
        }

        // ── Check admin multi-use promo codes ──
        $stmt = $db->prepare("SELECT * FROM promo_codes WHERE code = ? AND active = 1");
        $stmt->execute([$code]);
        $promo = $stmt->fetch();

        if ($promo) {
            // Check max uses
            if ($promo['max_uses'] > 0 && $promo['uses'] >= $promo['max_uses']) {
                jsonResponse(['error' => 'This promo code has reached its usage limit.'], 400);
            }
            jsonResponse([
                'valid'   => true,
                'code'    => $promo['code'],
                'percent' => $promo['percent'],
                'expires' => null,
                'type'    => 'promo',
            ]);
        }

        // ── Neither found — give specific error if exists but invalid ──
        $stmt = $db->prepare("SELECT * FROM discount_codes WHERE code = ?");
        $stmt->execute([$code]);
        $any = $stmt->fetch();
        if ($any) {
            jsonResponse(['error' => $any['used'] ? 'This code has already been used.' : 'This code has expired.'], 400);
        }

        $stmt = $db->prepare("SELECT active FROM promo_codes WHERE code = ?");
        $stmt->execute([$code]);
        $anyPromo = $stmt->fetch();
        if ($anyPromo) {
            jsonResponse(['error' => 'This promo code is currently inactive.'], 400);
        }

        jsonResponse(['error' => 'Invalid discount code.'], 400);
        break;

    // Mark code as used (called when booking is confirmed)
    case 'use':
        $data      = json_decode(file_get_contents('php://input'), true);
        $code      = strtoupper(trim($data['code'] ?? ''));
        $bookingId = intval($data['booking_id'] ?? 0);

        // Try single-use game code first
        $stmt = $db->prepare("UPDATE discount_codes SET used = 1, used_on_booking_id = ? WHERE code = ? AND used = 0");
        $stmt->execute([$bookingId, $code]);
        if ($stmt->rowCount() > 0) {
            jsonResponse(['success' => true]);
        }

        // Try admin multi-use promo code
        $stmt = $db->prepare("UPDATE promo_codes SET uses = uses + 1 WHERE code = ? AND active = 1");
        $stmt->execute([$code]);
        jsonResponse(['success' => $stmt->rowCount() > 0]);
        break;

    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}
?>
