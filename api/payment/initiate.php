<?php
/**
 * Lustforlife Hotel — Payment Initiation Endpoint
 * ============================================================
 * POST  /api/payment/initiate.php
 *
 * Validates the booking request, checks availability, generates
 * a booking reference, creates a pending JSON record, calculates
 * pricing, creates a Monobank invoice, and returns the hosted
 * checkout URL plus wire transfer details to the frontend.
 *
 * Returns JSON:
 * {
 *   "ok": true,
 *   "ref": "LFL-2026-VIO-0714-K7M2",
 *   "room_name": "Violet Suite",
 *   "nights": 4,
 *   "base_uah": 15196,
 *   "wire_total": 15196,    // no fee
 *   "page_url": "https://pay.monobank.ua/…",   // Monobank hosted checkout
 *   "wire": { beneficiary, iban, bank_name, swift, reference, note }
 * }
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_helpers.php';
require_once __DIR__ . '/../../lfl-rates.php';   // lfl_get_rates(), lfl_convert()

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// ─── CORS (same-origin only, tighten as needed) ───────────────────────────────
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin === SITE_URL) {
    header('Access-Control-Allow-Origin: ' . SITE_URL);
}

// ─── Only accept POST ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

// ─── Read + decode body ───────────────────────────────────────────────────────
$body = (string) file_get_contents('php://input');
$data = json_decode($body, true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_json']);
    exit;
}

// ─── Validate inputs ──────────────────────────────────────────────────────────

$errors = [];

$first_name    = trim((string) ($data['first_name']    ?? ''));
$last_name     = trim((string) ($data['last_name']     ?? ''));
$email         = trim((string) ($data['email']         ?? ''));
$room_id       = (int) ($data['room_id'] ?? 0);
$check_in      = trim((string) ($data['check_in']      ?? ''));
$check_out     = trim((string) ($data['check_out']     ?? ''));
$requests      = trim((string) ($data['requests']      ?? ''));
$discount_code = strtoupper(trim((string) ($data['discount_code'] ?? '')));
$language      = in_array($data['language'] ?? '', ['en','ua','od','fr','nl']) ? $data['language'] : 'en';

if ($first_name === '') $errors[] = 'first_name_required';
if ($last_name  === '') $errors[] = 'last_name_required';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'email_invalid';

$room_key = ROOM_ID_MAP[$room_id] ?? null;
if ($room_key === null) $errors[] = 'room_invalid';

// Validate dates
$dt_in = $dt_out = null;
try {
    $dt_in  = new DateTimeImmutable($check_in,  new DateTimeZone('Europe/Kyiv'));
    $dt_out = new DateTimeImmutable($check_out, new DateTimeZone('Europe/Kyiv'));
} catch (Exception $e) {
    $errors[] = 'dates_invalid';
}

if ($dt_in && $dt_out) {
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Kyiv'));
    if ($dt_in < $today)          $errors[] = 'check_in_past';
    if ($dt_out <= $dt_in)        $errors[] = 'check_out_before_check_in';
    $nights = (int) $dt_in->diff($dt_out)->days;
    if ($nights < 1 || $nights > 30) $errors[] = 'nights_out_of_range';
}

if (!empty($errors)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'errors' => $errors]);
    exit;
}

/** @var array $room */
$room   = ROOMS[$room_key];
$nights = (int) $dt_in->diff($dt_out)->days;

// ─── Check availability ───────────────────────────────────────────────────────

lfl_ensure_bookings_dir();

// If this user is retrying, cancel their own unconfirmed previous attempt
// so it no longer blocks the room.
lfl_cancel_own_pending($email, $room_key);

$conflict = lfl_check_availability($room_key, $check_in, $check_out);
if (!$conflict) {
    // Also check MySQL bookings table (catches bookings made via other channels)
    $mysqlRoomId = ROOM_KEY_TO_ID[$room_key] ?? null;
    if ($mysqlRoomId) {
        $mysqlConflict = lfl_mysql_check_availability($mysqlRoomId, $check_in, $check_out);
        if ($mysqlConflict) {
            $conflict = $mysqlConflict;
        }
    }
}
if ($conflict) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'room_not_available', 'conflict_ref' => $conflict]);
    exit;
}

// ─── Calculate pricing with seasonal discounts ───────────────────────────────

$base_uah = lfl_calc_stay_price($room_key, $check_in, $nights);

// ─── Apply promo / discount code if provided ─────────────────────────────────

$discount_percent = 0;
if ($discount_code !== '') {
    $db = getDB();

    // Check single-use game codes
    $stmt = $db->prepare("SELECT percent_off FROM discount_codes WHERE code = ? AND used = 0 AND expires_at >= CURDATE()");
    $stmt->execute([$discount_code]);
    $dc = $stmt->fetch();
    if ($dc) {
        $discount_percent = (int) $dc['percent_off'];
    } else {
        // Check admin multi-use promo codes
        $stmt = $db->prepare("SELECT percent FROM promo_codes WHERE code = ? AND active = 1 AND (max_uses = 0 OR uses < max_uses)");
        $stmt->execute([$discount_code]);
        $pc = $stmt->fetch();
        if ($pc) {
            $discount_percent = (int) $pc['percent'];
        } else {
            $discount_code = ''; // invalid or used — ignore silently
        }
    }
}

if ($discount_percent > 0) {
    $base_uah = (int) round($base_uah * (1 - $discount_percent / 100));
}

// Monobank: 1.3% acquiring fee is passed to the guest.
$mono_fee   = (int) ceil($base_uah * 0.013);
$mono_total = $base_uah + $mono_fee;
// Wire: base amount, no fee.
$wire_total = $base_uah;

// Exchange rate display
$rates    = lfl_get_rates();
$wire_fxc = lfl_convert((float) $wire_total, $rates);

// ─── Generate unique booking reference ───────────────────────────────────────

$ref = lfl_generate_ref($room_key, $check_in);

// ─── Write pending booking to file ───────────────────────────────────────────

$booking = [
    'ref'              => $ref,
    'status'           => STATUS_PENDING,
    'room_key'         => $room_key,
    'room_name'        => $room['name'],
    'first_name'       => $first_name,
    'last_name'        => $last_name,
    'email'            => $email,
    'check_in'         => $check_in,
    'check_out'        => $check_out,
    'nights'           => $nights,
    'base_uah'         => $base_uah,
    'mono_total'       => $mono_total,
    'mono_fee'         => $mono_fee,
    'wire_total'       => $wire_total,
    'requests'         => $requests,
    'discount_code'    => $discount_code,
    'discount_percent' => $discount_percent,
    'language'         => $language,
    'created_at'       => time(),
    'paid_at'          => null,
    'payment_method'   => null,
    'mono_invoice_id'  => null,
];

lfl_write_booking($booking);

// ─── Create Monobank invoice ──────────────────────────────────────────────────

$redirect_url = PAYMENT_RESULT_BASE . '?ref=' . urlencode($ref);
$mono_result  = lfl_mono_create_invoice($ref, $mono_total, $room['name'], $nights, $check_in, $check_out, $redirect_url);

if (!$mono_result['ok']) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'payment_gateway_error', 'detail' => $mono_result['error']]);
    exit;
}

// Store invoiceId in the booking file for webhook lookup
$booking['mono_invoice_id'] = $mono_result['invoice_id'];
lfl_write_booking($booking);

// ─── Wire details ─────────────────────────────────────────────────────────────

$wire_note = str_replace('{REF}', $ref, WIRE_BANK['note_template']);
$wire = array_merge(WIRE_BANK, ['reference' => $ref, 'note' => $wire_note]);
unset($wire['note_template']);

// ─── Return ───────────────────────────────────────────────────────────────────

echo json_encode([
    'ok'               => true,
    'ref'              => $ref,
    'room_name'        => $room['name'],
    'nights'           => $nights,
    'base_uah'         => $base_uah,
    'mono_total'       => $mono_total,
    'mono_fee'         => $mono_fee,
    'wire_total'       => $wire_total,
    'wire_fee'         => 0,
    'discount_code'    => $discount_code,
    'discount_percent' => $discount_percent,
    // Foreign equivalents (informational only)
    'wire_usd'     => $wire_fxc['usd'],
    'wire_eur'     => $wire_fxc['eur'],
    'uah_per_usd'  => $rates['uah_per_usd'],
    'uah_per_eur'  => $rates['uah_per_eur'],
    'rates_source' => $rates['source'],
    // Monobank: frontend just redirects to this URL
    'page_url'     => $mono_result['page_url'],
    // Wire details
    'wire'         => $wire,
], JSON_UNESCAPED_UNICODE);

exit;


// ═══════════════════════════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════════════════════════

/**
 * Calculate stay price applying per-night seasonal discounts.
 */
function lfl_calc_stay_price(string $room_key, string $check_in, int $nights): int
{
    $room      = ROOMS[$room_key];
    $base_rate = $room['uah_per_night'];
    $total     = 0;
    $cursor    = new DateTimeImmutable($check_in, new DateTimeZone('Europe/Kyiv'));

    for ($i = 0; $i < $nights; $i++) {
        $m   = (int) $cursor->format('n');
        $d   = (int) $cursor->format('j');
        $discount = 0.0;

        foreach (SEASONAL_DISCOUNTS as $rule) {
            if ($rule['month'] === $m && $d >= $rule['day_from'] && $d <= $rule['day_to']) {
                $discount = $rule['discount'];
                break;
            }
        }

        $total += (int) round($base_rate * (1 - $discount));
        $cursor = $cursor->modify('+1 day');
    }

    return $total;
}

/**
 * Generate a unique booking reference: LFL-2026-VIO-0714-K7M2
 */
function lfl_generate_ref(string $room_key, string $check_in): string
{
    $room_code = ROOMS[$room_key]['code'];
    $year      = (new DateTimeImmutable())->format('Y');
    $mmdd      = (new DateTimeImmutable($check_in))->format('md');

    // Loop to guarantee uniqueness
    do {
        $rand = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $ref  = "LFL-{$year}-{$room_code}-{$mmdd}-{$rand}";
    } while (file_exists(BOOKINGS_DIR . "/{$ref}.json"));

    return $ref;
}

/**
 * Check for overlapping confirmed/pending bookings.
 * Returns the conflicting ref, or false if available.
 */
function lfl_check_availability(string $room_key, string $check_in, string $check_out): string|false
{
    $dir = BOOKINGS_DIR;
    if (!is_dir($dir)) return false;

    $new_in  = strtotime($check_in);
    $new_out = strtotime($check_out);

    foreach (glob("{$dir}/LFL-*.json") ?: [] as $file) {
        $b = json_decode((string) @file_get_contents($file), true);
        if (!is_array($b)) continue;
        if (($b['room_key'] ?? '') !== $room_key) continue;

        $status = $b['status'] ?? '';
        // Expired or cancelled bookings don't block
        if (in_array($status, [STATUS_CANCELLED, STATUS_EXPIRED], true)) continue;
        // Monobank pending: expires after BOOKING_EXPIRY_SECONDS (30 min)
        if ($status === STATUS_PENDING) {
            $age = time() - (int) ($b['created_at'] ?? 0);
            if ($age > BOOKING_EXPIRY_SECONDS) continue;
        }
        // Wire pending: admin has 48 h to confirm; release after that window
        if ($status === STATUS_WIRE_PENDING) {
            $declared_at = (int) ($b['wire_declared_at'] ?? $b['created_at'] ?? 0);
            if ($declared_at > 0 && (time() - $declared_at) > WIRE_EXPIRY_SECONDS) continue;
        }

        $b_in  = strtotime($b['check_in']  ?? '');
        $b_out = strtotime($b['check_out'] ?? '');
        if (!$b_in || !$b_out) continue;

        // Overlap: new_in < b_out AND new_out > b_in
        if ($new_in < $b_out && $new_out > $b_in) {
            return $b['ref'];
        }
    }

    return false;
}

/**
 * Ensure bookings directory exists and is protected from web access.
 */
function lfl_ensure_bookings_dir(): void
{
    $dir = BOOKINGS_DIR;
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        file_put_contents($ht, "Require all denied\n");
        file_put_contents($dir . '/index.html', '');
    }
}

/**
 * Cancel any PENDING (unpaid) booking by the same user for the same room.
 * Called before the availability check so a user retrying their own abandoned
 * session doesn't get blocked by their previous pending invoice.
 */
function lfl_cancel_own_pending(string $email, string $room_key): void
{
    $dir = BOOKINGS_DIR;
    if (!is_dir($dir)) return;
    $email_lc = strtolower($email);

    foreach (glob("{$dir}/LFL-*.json") ?: [] as $file) {
        $b = json_decode((string) @file_get_contents($file), true);
        if (!is_array($b)) continue;
        if (($b['room_key'] ?? '') !== $room_key) continue;
        if (strtolower($b['email'] ?? '') !== $email_lc) continue;
        if (($b['status'] ?? '') !== STATUS_PENDING) continue;

        // Same user's own pending (unpaid) booking — cancel it so they can retry
        $b['status']        = STATUS_CANCELLED;
        $b['cancelled_at']  = time();
        $b['cancel_reason'] = 'user_retry';
        lfl_write_booking($b);
        error_log('[lfl-payment] Auto-cancelled pending booking ' . ($b['ref'] ?? '') . ' for user retry');
    }
}

/**
 * Write booking JSON atomically.
 */
function lfl_write_booking(array $booking): void
{
    $file = BOOKINGS_DIR . '/' . $booking['ref'] . '.json';
    $tmp  = $file . '.tmp';
    if (file_put_contents($tmp, json_encode($booking, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
        rename($tmp, $file);
    } else {
        error_log('[lfl-payment] Failed to write booking: ' . $booking['ref']);
    }
}

/**
 * Create a Monobank acquiring invoice.
 * Docs: https://api.monobank.ua/docs/acquiring.html#/paths/~1api~1merchant~1invoice~1create/post
 *
 * @return array { ok: bool, page_url: string, invoice_id: string } on success
 *               { ok: false, error: string } on failure
 */
function lfl_mono_create_invoice(
    string $ref,
    int    $amount_uah,
    string $room_name,
    int    $nights,
    string $check_in,
    string $check_out,
    string $redirect_url
): array {
    $amount_kopecks = $amount_uah * 100;  // Monobank uses kopecks

    $payload = [
        'amount'            => $amount_kopecks,
        'ccy'               => 980,   // 980 = UAH (ISO 4217 numeric)
        'merchantPaymInfo'  => [
            'reference'   => $ref,
            'destination' => "Lustforlife Hotel — {$room_name} ({$check_in}–{$check_out})",
            'basketOrder' => [[
                'name' => "{$room_name} · {$nights} night" . ($nights !== 1 ? 's' : ''),
                'qty'  => 1,
                'sum'  => $amount_kopecks,
                'unit' => 'booking',
                'code' => $ref,
            ]],
        ],
        'redirectUrl' => $redirect_url,
        'webHookUrl'  => PAYMENT_CALLBACK_URL,
        'validity'    => MONO_INVOICE_VALIDITY,
        'paymentType' => 'debit',
    ];

    $ch = curl_init(MONO_API_BASE . '/api/merchant/invoice/create');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'X-Token: '    . MONO_TOKEN,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_err  = curl_error($ch);
    curl_close($ch);

    if ($response === false || $curl_err) {
        error_log('[lfl-mono] cURL error: ' . $curl_err);
        return ['ok' => false, 'error' => 'curl_error: ' . $curl_err];
    }

    $body = json_decode($response, true);

    if ($http_code !== 200 || !isset($body['pageUrl'])) {
        $err = $body['errText'] ?? $body['errCode'] ?? "http_{$http_code}";
        error_log("[lfl-mono] Invoice creation failed [{$http_code}]: " . $response);
        return ['ok' => false, 'error' => $err];
    }

    error_log("[lfl-mono] Invoice created: {$body['invoiceId']} for {$ref}");

    return [
        'ok'         => true,
        'invoice_id' => $body['invoiceId'],
        'page_url'   => $body['pageUrl'],
    ];
}
