<?php
// Database Configuration
define('DB_HOST', 'localhost');
define('DB_NAME', 'u648774928_Lustforlife');
define('DB_USER', 'u648774928_Lustforlife');
define('DB_PASS', 'Maxim1996$');

// Admin credentials
define('ADMIN_LOGIN', 'Admin');
define('ADMIN_PASSWORD', 'Maxim1996$');

// Site settings
define('SITE_URL', 'https://lustforlifeodessa.com');

// Google Places API — Key 2 (server-side only, IP-restricted)
define('GOOGLE_PLACES_API_KEY', 'AIzaSyBScEZbsJY2rMCcC8uJ3DIkP4SjxkUAC48');
define('GOOGLE_PLACE_ID', 'ChIJY2gFcQDLx0ARSVY9ApxFVv0');
define('CANCELLATION_HOURS', 72);

// SMTP Email settings (outgoing — admin@lustforlifeodessa.com)
define('SMTP_HOST',      'smtp.hostinger.com');
define('SMTP_PORT',      465);
define('SMTP_USER',      'admin@lustforlifeodessa.com');
define('SMTP_PASS',      '2Ph1vJvHAk31$');
define('SMTP_FROM_NAME', 'Lustforlife Hotel');

// ─── REPLY INBOX (email-to-chat sync) ────────────────────────────────────────
// A dedicated mailbox that catches all guest/admin email replies.
// Every outgoing notification email sets Reply-To: reply+{bookingId}@...
// The cron job (api/email_cron.php) polls this inbox via IMAP every 5 minutes
// and saves replies into booking_messages so both threads stay in sync.
define('REPLY_EMAIL',     'reply@lustforlifeodessa.com');
define('REPLY_IMAP_HOST', 'imap.hostinger.com');
define('REPLY_IMAP_PORT', 993);                              // SSL
define('REPLY_IMAP_PASS', '2Ph1vJvHAk31$');      

/**
 * Reply-To address for all outgoing booking emails.
 * We use the plain reply@ mailbox (not plus-addressing) because
 * Hostinger does not route reply+{id}@... to the reply@ inbox by default.
 * The booking ID is instead embedded as <!-- LFL:{id} --> in every email body
 * and extracted by email_cron.php when the guest or admin replies.
 */
function bookingReplyTo(int $bookingId): string {
    return REPLY_EMAIL;   // reply@lustforlifeodessa.com
}

/**
 * Returns the public guest chat page URL for a given booking reply_token.
 * Guests can view the full conversation and send messages without logging in.
 */
function chatLink(string $token): string {
    return SITE_URL . '/chat.php?t=' . $token;
}

// ─── Secure session settings ──────────────────────────────────────────────────
// Must be set BEFORE session_start().
if (session_status() === PHP_SESSION_NONE) {
    // Give the session cookie a custom name (not the default "PHPSESSID" which
    // advertises that the site runs PHP to scanners and attackers).
    session_name('lfl_s');

    // JavaScript cannot read the cookie — blocks XSS-based session theft.
    ini_set('session.cookie_httponly', '1');

    // Cookie is only sent over HTTPS — the site already has an SSL certificate.
    ini_set('session.cookie_secure', '1');

    // SameSite=Lax prevents the cookie from being sent on cross-site requests
    // (CSRF protection without breaking normal navigation).
    ini_set('session.cookie_samesite', 'Lax');

    // Disallow session IDs passed in the URL (?PHPSESSID=…).
    ini_set('session.use_only_cookies', '1');

    // Reject unknown session IDs instead of silently creating a new one
    // (blocks session-fixation attacks where an attacker pre-sets an ID).
    ini_set('session.use_strict_mode', '1');

    session_start();
}

// Database connection
function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
                ]
            );
        } catch (PDOException $e) {
            http_response_code(500);
            die(json_encode(['error' => 'Database connection failed']));
        }
    }
    return $pdo;
}

// SMTP Email sender
// $replyTo — optional Reply-To address (for email-to-chat sync)
function sendEmail($to, $subject, $htmlBody, $replyTo = null) {
    $socket = null;
    try {
        $socket = @fsockopen('ssl://' . SMTP_HOST, SMTP_PORT, $errno, $errstr, 10);
        if (!$socket) return false;

        stream_set_timeout($socket, 10);

        fgets($socket, 512);
        if (stream_get_meta_data($socket)['timed_out']) { fclose($socket); return false; }

        fputs($socket, "EHLO " . SMTP_HOST . "\r\n");
        $resp = '';
        while ($line = fgets($socket, 512)) {
            if (stream_get_meta_data($socket)['timed_out']) { fclose($socket); return false; }
            $resp .= $line;
            if (substr($line, 3, 1) == ' ') break;
        }

        fputs($socket, "AUTH LOGIN\r\n");
        fgets($socket, 512);

        fputs($socket, base64_encode(SMTP_USER) . "\r\n");
        fgets($socket, 512);

        fputs($socket, base64_encode(SMTP_PASS) . "\r\n");
        $resp = fgets($socket, 512);
        if (stream_get_meta_data($socket)['timed_out'] || substr($resp, 0, 3) != '235') {
            fclose($socket);
            return false;
        }

        fputs($socket, "MAIL FROM:<" . SMTP_USER . ">\r\n");
        fgets($socket, 512);

        fputs($socket, "RCPT TO:<" . $to . ">\r\n");
        fgets($socket, 512);

        fputs($socket, "DATA\r\n");
        fgets($socket, 512);

        // RFC 2047: encode subject if it contains non-ASCII characters
        $encodedSubject = preg_match('/[^\x00-\x7F]/', $subject)
            ? '=?UTF-8?B?' . base64_encode($subject) . '?='
            : $subject;

        $headers  = "From: " . SMTP_FROM_NAME . " <" . SMTP_USER . ">\r\n";
        $headers .= "To: <" . $to . ">\r\n";
        if ($replyTo) {
            $headers .= "Reply-To: <" . $replyTo . ">\r\n";
        }
        $headers .= "Subject: " . $encodedSubject . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "Date: " . date('r') . "\r\n";

        fputs($socket, $headers . "\r\n" . $htmlBody . "\r\n.\r\n");
        $resp = fgets($socket, 512);
        if (stream_get_meta_data($socket)['timed_out']) { fclose($socket); return false; }

        fputs($socket, "QUIT\r\n");
        fclose($socket);

        return substr($resp, 0, 3) == '250';

    } catch (Exception $e) {
        if ($socket) @fclose($socket);
        return false;
    }
}

// Helper: JSON response
function jsonResponse($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// Helper: require login
function requireLogin() {
    if (!isset($_SESSION['user_id'])) {
        jsonResponse(['error' => 'Not logged in'], 401);
    }
}

// Helper: require admin
function requireAdmin() {
    if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
        jsonResponse(['error' => 'Unauthorized'], 403);
    }
}
?>
