<?php
require_once '../includes/config.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db = getDB();

switch ($action) {

    case 'register':
        $data = json_decode(file_get_contents('php://input'), true);
        $email = trim($data['email'] ?? '');
        $password = $data['password'] ?? '';
        $passwordConfirm = $data['password_confirm'] ?? '';
        $firstName = trim($data['first_name'] ?? '');
        $lastName = trim($data['last_name'] ?? '');
        $birthdate = $data['birthdate'] ?? null;
        $gender = $data['gender'] ?? 'prefer_not_to_say';
        $city = trim($data['city'] ?? '');
        $country = trim($data['country'] ?? '');
        $phone = trim($data['phone'] ?? '');
        $preferredLanguage = in_array($data['preferred_language'] ?? '', ['en','ua','od','fr','nl'])
            ? $data['preferred_language'] : 'en';

        if (!$email || !$password || !$firstName || !$lastName) {
            jsonResponse(['error' => 'First name, last name, email, and password are required.'], 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonResponse(['error' => 'Please enter a valid email address.'], 400);
        }
        if (strlen($password) < 6) {
            jsonResponse(['error' => 'Password must be at least 6 characters.'], 400);
        }
        if ($password !== $passwordConfirm) {
            jsonResponse(['error' => 'Passwords do not match.'], 400);
        }

        $stmt = $db->prepare("SELECT id, email_verified FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $existing = $stmt->fetch();
        if ($existing) {
            if (!$existing['email_verified']) {
                $token = bin2hex(random_bytes(32));
                $stmt = $db->prepare("UPDATE users SET verification_token = ? WHERE id = ?");
                $stmt->execute([$token, $existing['id']]);
                sendVerificationEmail($email, $firstName, $token);
                jsonResponse(['success' => true, 'message' => 'Account exists but not verified. We sent a new verification email.']);
            }
            jsonResponse(['error' => 'This email is already registered. Please log in.'], 400);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $token = bin2hex(random_bytes(32));

        $stmt = $db->prepare("INSERT INTO users (email, password_hash, first_name, last_name, birthdate, gender, city, country, phone, preferred_language, role, email_verified, verification_token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'guest', 0, ?)");
        $stmt->execute([$email, $hash, $firstName, $lastName, $birthdate ?: null, $gender, $city, $country, $phone, $preferredLanguage, $token]);
        $newUserId = (int) $db->lastInsertId();

        // Link any bookings made with this email before the account was created
        $stmt = $db->prepare("UPDATE bookings SET user_id = ? WHERE guest_email = ? AND user_id IS NULL");
        $stmt->execute([$newUserId, $email]);

        sendVerificationEmail($email, $firstName, $token);

        jsonResponse(['success' => true, 'message' => 'Account created! Please check your email to verify your account.']);
        break;

    case 'verify':
        $token = $_GET['token'] ?? '';
        if (!$token) {
            jsonResponse(['error' => 'Invalid verification link.'], 400);
        }

        $stmt = $db->prepare("SELECT id, first_name FROM users WHERE verification_token = ? AND email_verified = 0");
        $stmt->execute([$token]);
        $user = $stmt->fetch();

        if (!$user) {
            jsonResponse(['error' => 'Invalid or expired verification link.'], 400);
        }

        $stmt = $db->prepare("UPDATE users SET email_verified = 1, verification_token = NULL WHERE id = ?");
        $stmt->execute([$user['id']]);

        jsonResponse(['success' => true, 'message' => 'Email verified! You can now log in.']);
        break;

    case 'login':
        $data = json_decode(file_get_contents('php://input'), true);
        $login = trim($data['login'] ?? '');
        $password = $data['password'] ?? '';

        if (!$login || !$password) {
            jsonResponse(['error' => 'Please enter login and password.'], 400);
        }

        // ── Brute-force rate limiting ─────────────────────────────────────────
        // Allow max 8 failed login attempts per IP per 15 minutes.
        // Uses a small temp file per hashed IP — no DB schema change required.
        checkLoginRateLimit();

        // ── Check admin login ─────────────────────────────────────────────────
        // hash_equals() does constant-time comparison — prevents timing attacks
        // where an attacker measures response time to guess the password.
        if (hash_equals(ADMIN_LOGIN, $login) && hash_equals(ADMIN_PASSWORD, $password)) {
            $stmt = $db->prepare("SELECT id, first_name FROM users WHERE role = 'admin' LIMIT 1");
            $stmt->execute();
            $admin = $stmt->fetch();
            if ($admin) {
                clearLoginFailures();
                // Regenerate session ID to prevent session-fixation attacks.
                session_regenerate_id(true);
                $_SESSION['user_id'] = $admin['id'];
                $_SESSION['role'] = 'admin';
                $_SESSION['user_name'] = 'Admin';
                jsonResponse(['success' => true, 'user' => ['name' => 'Admin', 'role' => 'admin']]);
            }
        }

        // ── Regular user login ────────────────────────────────────────────────
        $stmt = $db->prepare("SELECT id, password_hash, first_name, last_name, role, email_verified FROM users WHERE email = ?");
        $stmt->execute([$login]);
        $user = $stmt->fetch();

        if (!$user) {
            recordLoginFailure();
            jsonResponse(['error' => 'Invalid email or password.'], 401);
        }

        if (!password_verify($password, $user['password_hash'])) {
            recordLoginFailure();
            jsonResponse(['error' => 'Invalid email or password.'], 401);
        }

        if (!$user['email_verified']) {
            jsonResponse(['error' => 'Please verify your email first. Check your inbox.'], 403);
        }

        clearLoginFailures();
        // Regenerate session ID to prevent session-fixation attacks.
        session_regenerate_id(true);

        $_SESSION['user_id'] = $user['id'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['user_name'] = $user['first_name'];

        // Link any bookings made with this email that have no account attached yet
        $stmt = $db->prepare("UPDATE bookings SET user_id = ? WHERE guest_email = ? AND user_id IS NULL");
        $stmt->execute([$user['id'], $login]);

        jsonResponse(['success' => true, 'user' => [
            'id' => $user['id'],
            'name' => $user['first_name'],
            'last_name' => $user['last_name'],
            'role' => $user['role']
        ]]);
        break;

    case 'logout':
        session_destroy();
        jsonResponse(['success' => true]);
        break;

    case 'status':
        if (isset($_SESSION['user_id'])) {
            $stmt = $db->prepare("SELECT id, email, first_name, last_name, birthdate, gender, city, country, phone, role, created_at FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $user = $stmt->fetch();
            jsonResponse(['logged_in' => true, 'user' => $user]);
        }
        jsonResponse(['logged_in' => false]);
        break;

    case 'forgot_password':
        $data = json_decode(file_get_contents('php://input'), true);
        $email = trim($data['email'] ?? '');

        if (!$email) {
            jsonResponse(['error' => 'Please enter your email address.'], 400);
        }

        $stmt = $db->prepare("SELECT id, first_name FROM users WHERE email = ? AND email_verified = 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
            $stmt = $db->prepare("UPDATE users SET reset_token = ?, reset_expires = ? WHERE id = ?");
            $stmt->execute([$token, $expires, $user['id']]);
            sendResetEmail($email, $user['first_name'], $token);
        }

        jsonResponse(['success' => true, 'message' => 'If an account with that email exists, we sent a password reset link.']);
        break;

    case 'reset_password':
        $data = json_decode(file_get_contents('php://input'), true);
        $token = $data['token'] ?? '';
        $password = $data['password'] ?? '';
        $passwordConfirm = $data['password_confirm'] ?? '';

        if (!$token || !$password) {
            jsonResponse(['error' => 'Invalid request.'], 400);
        }
        if (strlen($password) < 6) {
            jsonResponse(['error' => 'Password must be at least 6 characters.'], 400);
        }
        if ($password !== $passwordConfirm) {
            jsonResponse(['error' => 'Passwords do not match.'], 400);
        }

        $stmt = $db->prepare("SELECT id FROM users WHERE reset_token = ? AND reset_expires > NOW()");
        $stmt->execute([$token]);
        $user = $stmt->fetch();

        if (!$user) {
            jsonResponse(['error' => 'Invalid or expired reset link.'], 400);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare("UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires = NULL WHERE id = ?");
        $stmt->execute([$hash, $user['id']]);

        jsonResponse(['success' => true, 'message' => 'Password reset! You can now log in.']);
        break;

    case 'update_profile':
        requireLogin();
        $data = json_decode(file_get_contents('php://input'), true);

        // Enforce field length limits to prevent oversized data being stored
        $firstName = substr(trim($data['first_name'] ?? ''), 0, 100);
        $lastName  = substr(trim($data['last_name']  ?? ''), 0, 100);
        $phone     = substr(trim($data['phone']      ?? ''), 0, 30);
        $city      = substr(trim($data['city']       ?? ''), 0, 100);
        $country   = substr(trim($data['country']    ?? ''), 0, 100);

        if (!$firstName || !$lastName) {
            jsonResponse(['error' => 'First and last name are required.'], 400);
        }

        $stmt = $db->prepare("UPDATE users SET first_name = ?, last_name = ?, phone = ?, city = ?, country = ? WHERE id = ?");
        $stmt->execute([
            $firstName,
            $lastName,
            $phone,
            $city,
            $country,
            $_SESSION['user_id']
        ]);

        $_SESSION['user_name'] = trim($data['first_name'] ?? '');
        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}

// ─── Login rate-limiting helpers ─────────────────────────────────────────────
// Tracks failed login attempts per IP in a small temp file.
// Max 8 failures in a 15-minute window before the IP is locked out.
// Uses sys_get_temp_dir() — always writable on Hostinger shared hosting.

function _lflRateLimitFile(): string {
    $ip = md5(($_SERVER['REMOTE_ADDR'] ?? 'unknown') . 'lfl_salt_2026');
    return sys_get_temp_dir() . '/lfl_login_' . $ip . '.json';
}

function checkLoginRateLimit(): void {
    $file = _lflRateLimitFile();
    $now  = time();
    $data = [];
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true) ?: [];
    }
    // Keep only attempts within the last 15 minutes
    $data = array_values(array_filter($data, fn($t) => ($now - $t) < 900));
    if (count($data) >= 8) {
        $wait = 15 - (int) floor(($now - min($data)) / 60);
        jsonResponse(['error' => "Too many login attempts. Please wait {$wait} minute(s) and try again."], 429);
    }
}

function recordLoginFailure(): void {
    $file = _lflRateLimitFile();
    $data = [];
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true) ?: [];
    }
    $data[] = time();
    // Keep only the last 20 entries to avoid the file growing unbounded
    $data = array_slice($data, -20);
    @file_put_contents($file, json_encode($data), LOCK_EX);
}

function clearLoginFailures(): void {
    $file = _lflRateLimitFile();
    if (file_exists($file)) {
        @unlink($file);
    }
}

// ─── Email functions using SMTP ───────────────────────────────────────────────
function sendVerificationEmail($email, $name, $token) {
    $verifyUrl = SITE_URL . '/user/verify.html?token=' . $token;
    $subject = 'Verify your Lustforlife account';
    $message = "
    <html>
    <body style='font-family:Arial,sans-serif;color:#3D3529;'>
        <h2 style='color:#1B3A4B;'>Welcome to Lustforlife, $name!</h2>
        <p>Thank you for creating an account. Please click the button below to verify your email:</p>
        <p style='text-align:center;margin:2rem 0;'>
            <a href='$verifyUrl' style='display:inline-block;background:#1B3A4B;color:white;padding:12px 30px;text-decoration:none;letter-spacing:0.1em;font-size:14px;'>VERIFY MY EMAIL</a>
        </p>
        <p style='color:#7A7062;font-size:13px;'>If the button doesn't work, copy this link:<br>$verifyUrl</p>
        <hr style='border:none;border-top:1px solid #eee;margin:2rem 0;'>
        <p style='color:#C8A96E;font-size:12px;'>Lustforlife — Boutique Family Hotel by the Black Sea</p>
    </body>
    </html>";

    return sendEmail($email, $subject, $message);
}

function sendResetEmail($email, $name, $token) {
    $resetUrl = SITE_URL . '/user/reset.html?token=' . $token;
    $subject = 'Reset your Lustforlife password';
    $message = "
    <html>
    <body style='font-family:Arial,sans-serif;color:#3D3529;'>
        <h2 style='color:#1B3A4B;'>Password Reset, $name</h2>
        <p>You requested a password reset. Click below to set a new password:</p>
        <p style='text-align:center;margin:2rem 0;'>
            <a href='$resetUrl' style='display:inline-block;background:#1B3A4B;color:white;padding:12px 30px;text-decoration:none;letter-spacing:0.1em;font-size:14px;'>RESET PASSWORD</a>
        </p>
        <p style='color:#7A7062;font-size:13px;'>This link expires in 1 hour. If you didn't request this, ignore this email.</p>
        <hr style='border:none;border-top:1px solid #eee;margin:2rem 0;'>
        <p style='color:#C8A96E;font-size:12px;'>Lustforlife — Boutique Family Hotel by the Black Sea</p>
    </body>
    </html>";

    return sendEmail($email, $subject, $message);
}
?>
