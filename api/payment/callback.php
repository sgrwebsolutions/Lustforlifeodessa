<?php
/**
 * Lustforlife Hotel — Monobank Webhook Callback
 * ============================================================
 * Monobank POSTs JSON to this URL whenever a payment status changes.
 * We verify the event by calling the Monobank status API, then
 * update the booking, write it to MySQL, and email the guest.
 *
 * Monobank docs: https://api.monobank.ua/docs/acquiring.html
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_helpers.php';

// ─── Only accept POST ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

// ─── Read JSON body ───────────────────────────────────────────────────────────
$body    = (string) file_get_contents('php://input');
$payload = json_decode($body, true);

if (!is_array($payload)) {
    http_response_code(400);
    error_log('[lfl-mono-cb] Invalid JSON body');
    exit('Bad Request');
}

$invoice_id = (string) ($payload['invoiceId'] ?? '');
$reference  = (string) ($payload['reference'] ?? '');   // = our booking ref
$status_raw = (string) ($payload['status']    ?? '');

error_log("[lfl-mono-cb] Received: invoiceId={$invoice_id} ref={$reference} status={$status_raw}");

if ($invoice_id === '') {
    http_response_code(400);
    error_log('[lfl-mono-cb] Missing invoiceId');
    exit('Bad Request');
}

// ─── Verify by calling Monobank status API ────────────────────────────────────
// We don't trust the webhook payload alone — we verify independently.
$verified = lfl_mono_verify_invoice($invoice_id);
if ($verified === null) {
    // API call failed — return 200 so Monobank won't keep retrying for a transient error
    error_log("[lfl-mono-cb] Could not verify invoice {$invoice_id} via API");
    http_response_code(200);
    exit('OK');
}

$confirmed_ref = $verified['reference'] ?? $reference;
$confirmed_status = $verified['status'] ?? $status_raw;

error_log("[lfl-mono-cb] Verified: status={$confirmed_status} ref={$confirmed_ref}");

// ─── Load booking ─────────────────────────────────────────────────────────────
$booking_file = BOOKINGS_DIR . "/{$confirmed_ref}.json";

if (!file_exists($booking_file)) {
    // If reference is empty, try scanning for the invoiceId
    if ($confirmed_ref === '' && $invoice_id !== '') {
        $booking_file = lfl_find_booking_by_invoice($invoice_id);
    }
    if (!$booking_file || !file_exists($booking_file)) {
        error_log("[lfl-mono-cb] Unknown booking ref: {$confirmed_ref} / invoiceId: {$invoice_id}");
        http_response_code(200);
        exit('OK');
    }
}

$booking = json_decode((string) file_get_contents($booking_file), true);
if (!is_array($booking)) {
    error_log("[lfl-mono-cb] Corrupt booking file: {$confirmed_ref}");
    http_response_code(500);
    exit('Internal Server Error');
}

// ─── Act on status ────────────────────────────────────────────────────────────

if ($confirmed_status === 'success') {

    if ($booking['status'] === STATUS_PAID) {
        // Already processed — idempotent, return 200
        http_response_code(200);
        exit('OK');
    }

    $booking['status']           = STATUS_PAID;
    $booking['paid_at']          = time();
    $booking['payment_method']   = 'monobank';
    $booking['mono_invoice_id']  = $invoice_id;
    $booking['mono_amount']      = $verified['amount']      ?? null;  // kopecks
    $booking['mono_final_amount']= $verified['finalAmount'] ?? null;

    lfl_save_booking($booking);
    $mysqlId = lfl_mysql_write_booking($booking, 'confirmed');

    // Mark discount / promo code as used now that payment is confirmed
    if (!empty($booking['discount_code'])) {
        $dcCode = $booking['discount_code'];
        $db = getDB();
        // Try single-use game code first
        $stmt = $db->prepare("UPDATE discount_codes SET used = 1, used_on_booking_id = ? WHERE code = ? AND used = 0");
        $stmt->execute([$mysqlId, $dcCode]);
        if ($stmt->rowCount() === 0) {
            // Try admin multi-use promo code
            $db->prepare("UPDATE promo_codes SET uses = uses + 1 WHERE code = ? AND active = 1")->execute([$dcCode]);
        }
        error_log("[lfl-mono-cb] Marked discount code {$dcCode} as used for booking " . $booking['ref']);
    }

    lfl_send_confirmation($booking);

} elseif (in_array($confirmed_status, ['failure', 'reversed', 'expired'], true)) {

    if ($booking['status'] === STATUS_PENDING) {
        $booking['status']        = STATUS_CANCELLED;
        $booking['cancelled_at']  = time();
        $booking['cancel_reason'] = 'mono_' . $confirmed_status;
        lfl_save_booking($booking);
    }

} else {
    // 'created', 'processing', 'hold' — intermediate, do nothing
    error_log("[lfl-mono-cb] Intermediate status '{$confirmed_status}' for {$confirmed_ref}");
}

http_response_code(200);
echo 'OK';
exit;


// ═══════════════════════════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════════════════════════

/**
 * Verify an invoice by calling the Monobank status API.
 * Returns the status data array, or null on error.
 */
function lfl_mono_verify_invoice(string $invoice_id): ?array
{
    $url = MONO_API_BASE . '/api/merchant/invoice/status?invoiceId=' . urlencode($invoice_id);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['X-Token: ' . MONO_TOKEN],
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $http_code !== 200) {
        error_log("[lfl-mono-cb] Status API returned {$http_code} for {$invoice_id}");
        return null;
    }

    $data = json_decode($response, true);
    return is_array($data) ? $data : null;
}

/**
 * Scan bookings_data/ for a booking that holds the given Monobank invoiceId.
 * Fallback when `reference` is missing from the webhook.
 */
function lfl_find_booking_by_invoice(string $invoice_id): ?string
{
    foreach (glob(BOOKINGS_DIR . '/LFL-*.json') ?: [] as $file) {
        $b = json_decode((string) @file_get_contents($file), true);
        if (is_array($b) && ($b['mono_invoice_id'] ?? '') === $invoice_id) {
            return $file;
        }
    }
    return null;
}

/**
 * Atomically save a booking JSON file.
 */
function lfl_save_booking(array $booking): void
{
    $file = BOOKINGS_DIR . '/' . $booking['ref'] . '.json';
    $tmp  = $file . '.tmp';
    if (file_put_contents($tmp, json_encode($booking, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
        rename($tmp, $file);
    } else {
        error_log('[lfl-mono-cb] Failed to save booking: ' . $booking['ref']);
    }
}

/**
 * Send confirmation emails to guest and hotel using the SMTP function from config.php.
 */
function lfl_send_confirmation(array $b): void
{
    $ref        = $b['ref'];
    $first      = htmlspecialchars($b['first_name']);
    $name       = htmlspecialchars($b['first_name'] . ' ' . $b['last_name']);
    $email      = $b['email'];
    $room       = htmlspecialchars($b['room_name']);
    $check_in   = $b['check_in'];
    $check_out  = $b['check_out'];
    $nights     = (int) $b['nights'];
    $lang       = $b['language'] ?? 'en';

    // For Monobank: show the actual charged amount (with 1.3% fee), not base price
    $charged_raw = !empty($b['mono_total']) ? (int)$b['mono_total'] : (int)$b['base_uah'];
    $total_uah   = number_format($charged_raw, 0, ',', ' ') . ' ₴';
    $base_uah    = number_format((int)$b['base_uah'], 0, ',', ' ') . ' ₴';
    $fee_uah     = !empty($b['mono_fee']) ? number_format((int)$b['mono_fee'], 0, ',', ' ') . ' ₴' : null;

    // Format dates: "10 July 2026"
    $ci_fmt    = date('j F Y', strtotime($check_in));
    $co_fmt    = date('j F Y', strtotime($check_out));
    $nights_en = $nights . ' night' . ($nights !== 1 ? 's' : '');
    $nights_ua = $nights . ' ' . ($nights === 1 ? 'ніч' : ($nights < 5 ? 'ночі' : 'ночей'));

    $fee_row_en = $fee_uah ? "<tr>
      <td style='padding:13px 18px;color:#9a8e7e;font-size:0.83em;border-top:1px solid #ede8e0;'>Acquiring fee (1.3%)</td>
      <td style='padding:13px 18px;text-align:right;color:#9a8e7e;font-size:0.83em;border-top:1px solid #ede8e0;'>{$fee_uah}</td>
    </tr>" : '';

    $fee_row_ua = $fee_uah ? "<tr>
      <td style='padding:13px 18px;color:#9a8e7e;font-size:0.83em;border-top:1px solid #ede8e0;'>Комісія банку (1.3%)</td>
      <td style='padding:13px 18px;text-align:right;color:#9a8e7e;font-size:0.83em;border-top:1px solid #ede8e0;'>{$fee_uah}</td>
    </tr>" : '';

    // ── Helper: shared email wrapper ─────────────────────────────────────────
    $is_ua = in_array($lang, ['ua', 'od']);

    // ── Build the Ukrainian block (only if UA/OD guest) ──────────────────────
    $ua_block = '';
    if ($is_ua) {
        $greeting_ua = ($lang === 'od')
            ? "Ваш відпочинок підтверджено, {$first}."
            : "Ваше перебування підтверджено, {$first}.";
        $ua_block = "
  <!-- Ukrainian block -->
  <tr>
    <td style='padding:32px 40px 20px;'>
      <p style='margin:0 0 6px;color:#C8A96E;font-size:0.68rem;letter-spacing:0.28em;text-transform:uppercase;font-family:Arial,sans-serif;'>Підтвердження бронювання</p>
      <h2 style='margin:0 0 16px;color:#1B3A4B;font-size:1.35rem;font-weight:400;'>{$greeting_ua}</h2>
      <p style='margin:0;color:#6b6259;font-size:0.9rem;line-height:1.75;'>
        Дякуємо, що обрали Lustforlife. Оплату отримано — ваш номер заброньовано.
        Чекаємо на вас на березі Чорного моря!
      </p>
    </td>
  </tr>

  <!-- UA Reference badge -->
  <tr>
    <td style='padding:0 40px 20px;'>
      <table width='100%' cellpadding='0' cellspacing='0' style='background:#f8f5f0;border:1px solid #e8e0d2;border-radius:2px;'>
        <tr>
          <td style='padding:14px 20px;'>
            <p style='margin:0;color:#9a8e7e;font-size:0.68rem;letter-spacing:0.22em;text-transform:uppercase;font-family:Arial,sans-serif;'>Номер бронювання</p>
            <p style='margin:4px 0 4px;color:#1B3A4B;font-size:1.05rem;font-weight:bold;letter-spacing:0.12em;font-family:Arial,sans-serif;'>{$ref}</p>
            <p style='margin:0;color:#9a8e7e;font-size:0.75rem;font-family:Arial,sans-serif;'>Вказуйте цей номер у всіх питаннях та при банківському переказі.</p>
          </td>
        </tr>
      </table>
    </td>
  </tr>

  <!-- UA Details table -->
  <tr>
    <td style='padding:0 40px 20px;'>
      <table width='100%' cellpadding='0' cellspacing='0' style='border:1px solid #e8e0d2;border-radius:2px;overflow:hidden;'>
        <tr style='background:#f8f5f0;'>
          <td colspan='2' style='padding:12px 18px;color:#9a8e7e;font-size:0.68rem;letter-spacing:0.22em;text-transform:uppercase;font-family:Arial,sans-serif;border-bottom:1px solid #e8e0d2;'>Деталі перебування</td>
        </tr>
        <tr><td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;width:42%;'>Номер</td>
            <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;'>{$room}</td></tr>
        <tr style='background:#fcfaf7;'>
          <td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;border-top:1px solid #ede8e0;'>Заїзд</td>
          <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;border-top:1px solid #ede8e0;'>{$ci_fmt} <span style='color:#9a8e7e;font-size:0.82em;'>&nbsp;з 14:00</span></td>
        </tr>
        <tr>
          <td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;border-top:1px solid #ede8e0;'>Виїзд</td>
          <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;border-top:1px solid #ede8e0;'>{$co_fmt} <span style='color:#9a8e7e;font-size:0.82em;'>&nbsp;до 11:00</span></td>
        </tr>
        <tr style='background:#fcfaf7;'>
          <td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;border-top:1px solid #ede8e0;'>Тривалість</td>
          <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;border-top:1px solid #ede8e0;'>{$nights_ua}</td>
        </tr>
        <tr style='background:#f8f5f0;'>
          <td colspan='2' style='padding:12px 18px;color:#9a8e7e;font-size:0.68rem;letter-spacing:0.22em;text-transform:uppercase;font-family:Arial,sans-serif;border-top:1px solid #e8e0d2;'>Оплата</td>
        </tr>
        <tr>
          <td style='padding:13px 18px;color:#9a8e7e;font-size:0.85rem;'>Вартість номера ({$nights_ua})</td>
          <td style='padding:13px 18px;text-align:right;color:#1B3A4B;font-size:0.92rem;'>{$base_uah}</td>
        </tr>
        {$fee_row_ua}
        <tr style='background:#1B3A4B;'>
          <td style='padding:15px 18px;color:#C8A96E;font-size:0.85rem;letter-spacing:0.05em;border-top:1px solid #2a4f63;'>Всього сплачено</td>
          <td style='padding:15px 18px;text-align:right;color:#ffffff;font-size:1.05rem;font-weight:bold;border-top:1px solid #2a4f63;'>{$total_uah}</td>
        </tr>
        <tr>
          <td style='padding:12px 18px;color:#9a8e7e;font-size:0.82rem;'>Спосіб оплати</td>
          <td style='padding:12px 18px;text-align:right;color:#6b6259;font-size:0.82rem;'>Оплата карткою Monobank</td>
        </tr>
      </table>
    </td>
  </tr>

  <!-- UA Info block -->
  <tr>
    <td style='padding:0 40px 20px;'>
      <table width='100%' cellpadding='0' cellspacing='0' style='background:#f8f5f0;border-left:3px solid #C8A96E;'>
        <tr>
          <td style='padding:16px 20px;color:#6b6259;font-size:0.85rem;line-height:1.75;'>
            <strong style='color:#1B3A4B;display:block;margin-bottom:6px;'>Як до нас дістатися</strong>
            Одеса, Україна &nbsp;·&nbsp; 150 м від Чорного моря<br>
            Паркування за запитом &nbsp;·&nbsp; Wi-Fi включено
          </td>
        </tr>
      </table>
    </td>
  </tr>

  <!-- Bilingual divider -->
  <tr><td style='padding:0 40px 20px;'>
    <table width='100%' cellpadding='0' cellspacing='0'><tr>
      <td style='border-top:1px solid #e8e0d2;'></td>
      <td style='white-space:nowrap;padding:0 12px;color:#c8b89a;font-size:0.7rem;letter-spacing:0.18em;font-family:Arial,sans-serif;'>· ENGLISH BELOW ·</td>
      <td style='border-top:1px solid #e8e0d2;'></td>
    </tr></table>
  </td></tr>";
    }

    // ── English block (always shown) ─────────────────────────────────────────
    $en_greeting = $is_ua
        ? "Your stay is confirmed, {$first}. / Ваше бронювання підтверджено."
        : "Your stay is confirmed, {$first}.";

    $guest_subject = $is_ua
        ? "Бронювання підтверджено / Booking Confirmed — {$ref} | Lustforlife"
        : "Booking Confirmed — {$ref} | Lustforlife Hotel";

    $guest_body = "<!DOCTYPE html>
<html lang='uk'>
<head><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1'></head>
<body style='margin:0;padding:0;background:#f4f1ec;font-family:Georgia,\"Times New Roman\",serif;'>
<table width='100%' cellpadding='0' cellspacing='0' style='background:#f4f1ec;padding:32px 16px;'>
<tr><td align='center'>
<table width='100%' style='max-width:580px;background:#ffffff;border-radius:2px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,0.08);'>

  <!-- Header band -->
  <tr>
    <td style='background:#1B3A4B;padding:36px 40px 28px;text-align:center;'>
      <p style='margin:0 0 6px;color:#C8A96E;font-size:0.68rem;letter-spacing:0.32em;text-transform:uppercase;font-family:Arial,sans-serif;'>Boutique Hotel &nbsp;·&nbsp; Odessa, Ukraine</p>
      <h1 style='margin:0;color:#ffffff;font-size:1.85rem;font-weight:400;letter-spacing:0.06em;'>Lustforlife</h1>
    </td>
  </tr>
  <tr><td style='background:#C8A96E;height:3px;font-size:0;line-height:0;'>&nbsp;</td></tr>

  {$ua_block}

  <!-- English greeting -->
  <tr>
    <td style='padding:32px 40px 20px;'>
      <p style='margin:0 0 6px;color:#C8A96E;font-size:0.68rem;letter-spacing:0.28em;text-transform:uppercase;font-family:Arial,sans-serif;'>Booking Confirmation</p>
      <h2 style='margin:0 0 16px;color:#1B3A4B;font-size:1.35rem;font-weight:400;'>{$en_greeting}</h2>
      <p style='margin:0;color:#6b6259;font-size:0.9rem;line-height:1.75;'>
        Thank you for choosing Lustforlife. Your payment has been received and your room is reserved.
        We look forward to welcoming you to the Black Sea coast.
      </p>
    </td>
  </tr>

  <!-- EN Reference badge -->
  <tr>
    <td style='padding:0 40px 24px;'>
      <table width='100%' cellpadding='0' cellspacing='0' style='background:#f8f5f0;border:1px solid #e8e0d2;border-radius:2px;'>
        <tr>
          <td style='padding:16px 20px;'>
            <p style='margin:0;color:#9a8e7e;font-size:0.68rem;letter-spacing:0.22em;text-transform:uppercase;font-family:Arial,sans-serif;'>Booking Reference</p>
            <p style='margin:4px 0 6px;color:#1B3A4B;font-size:1.1rem;font-weight:bold;letter-spacing:0.12em;font-family:Arial,sans-serif;'>{$ref}</p>
            <p style='margin:0;color:#9a8e7e;font-size:0.75rem;font-family:Arial,sans-serif;'>Please quote this reference for all inquiries and for wire transfer payments.</p>
          </td>
        </tr>
      </table>
    </td>
  </tr>

  <!-- EN Stay details table -->
  <tr>
    <td style='padding:0 40px 28px;'>
      <table width='100%' cellpadding='0' cellspacing='0' style='border:1px solid #e8e0d2;border-radius:2px;overflow:hidden;'>
        <tr style='background:#f8f5f0;'>
          <td colspan='2' style='padding:12px 18px;color:#9a8e7e;font-size:0.68rem;letter-spacing:0.22em;text-transform:uppercase;font-family:Arial,sans-serif;border-bottom:1px solid #e8e0d2;'>Stay Details</td>
        </tr>
        <tr>
          <td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;width:42%;'>Room</td>
          <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;'>{$room}</td>
        </tr>
        <tr style='background:#fcfaf7;'>
          <td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;border-top:1px solid #ede8e0;'>Check-in</td>
          <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;border-top:1px solid #ede8e0;'>{$ci_fmt} <span style='color:#9a8e7e;font-size:0.82em;'>&nbsp;from 14:00</span></td>
        </tr>
        <tr>
          <td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;border-top:1px solid #ede8e0;'>Check-out</td>
          <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;border-top:1px solid #ede8e0;'>{$co_fmt} <span style='color:#9a8e7e;font-size:0.82em;'>&nbsp;by 11:00</span></td>
        </tr>
        <tr style='background:#fcfaf7;'>
          <td style='padding:14px 18px;color:#9a8e7e;font-size:0.85rem;border-top:1px solid #ede8e0;'>Duration</td>
          <td style='padding:14px 18px;color:#1B3A4B;font-size:0.92rem;text-align:right;border-top:1px solid #ede8e0;'>{$nights_en}</td>
        </tr>
        <tr style='background:#f8f5f0;'>
          <td colspan='2' style='padding:12px 18px;color:#9a8e7e;font-size:0.68rem;letter-spacing:0.22em;text-transform:uppercase;font-family:Arial,sans-serif;border-top:1px solid #e8e0d2;'>Payment</td>
        </tr>
        <tr>
          <td style='padding:13px 18px;color:#9a8e7e;font-size:0.85rem;'>Room rate ({$nights_en})</td>
          <td style='padding:13px 18px;text-align:right;color:#1B3A4B;font-size:0.92rem;'>{$base_uah}</td>
        </tr>
        {$fee_row_en}
        <tr style='background:#1B3A4B;'>
          <td style='padding:15px 18px;color:#C8A96E;font-size:0.85rem;letter-spacing:0.05em;border-top:1px solid #2a4f63;'>Total Charged</td>
          <td style='padding:15px 18px;text-align:right;color:#ffffff;font-size:1.05rem;font-weight:bold;border-top:1px solid #2a4f63;'>{$total_uah}</td>
        </tr>
        <tr>
          <td style='padding:12px 18px;color:#9a8e7e;font-size:0.82rem;'>Payment method</td>
          <td style='padding:12px 18px;text-align:right;color:#6b6259;font-size:0.82rem;'>Monobank card payment</td>
        </tr>
      </table>
    </td>
  </tr>

  <!-- Info block -->
  <tr>
    <td style='padding:0 40px 32px;'>
      <table width='100%' cellpadding='0' cellspacing='0' style='background:#f8f5f0;border-left:3px solid #C8A96E;'>
        <tr>
          <td style='padding:16px 20px;color:#6b6259;font-size:0.85rem;line-height:1.75;'>
            <strong style='color:#1B3A4B;display:block;margin-bottom:6px;'>Getting here</strong>
            Odessa, Ukraine &nbsp;·&nbsp; 150m from the Black Sea<br>
            Parking available on request &nbsp;·&nbsp; Wi-Fi included
          </td>
        </tr>
      </table>
    </td>
  </tr>

  <!-- Footer -->
  <tr>
    <td style='background:#1B3A4B;padding:24px 40px;text-align:center;'>
      <p style='margin:0 0 8px;color:#C8A96E;font-size:0.72rem;letter-spacing:0.2em;text-transform:uppercase;font-family:Arial,sans-serif;'>Questions? Simply reply to this email.</p>
      <p style='margin:0;color:rgba(255,255,255,0.45);font-size:0.72rem;font-family:Arial,sans-serif;'>© Lustforlife Hotel &nbsp;·&nbsp; www.lustforlifeodessa.com</p>
    </td>
  </tr>

</table>
</td></tr>
</table>
</body>
</html>";

    sendEmail($email, $guest_subject, $guest_body);

    // ── Hotel notification ────────────────────────────────────────────────────
    $hotel_subject = "[LFL] Monobank Payment — {$ref}";
    $hotel_body = "<!DOCTYPE html>
<html>
<body style='font-family:Arial,sans-serif;padding:24px;background:#f4f1ec;'>
<table style='max-width:500px;background:#fff;border-radius:2px;padding:24px;border-top:3px solid #C8A96E;'>
  <tr><td>
    <h3 style='color:#1B3A4B;margin:0 0 16px;'>New Monobank Payment Received</h3>
    <table style='border-collapse:collapse;width:100%;'>
      <tr><td style='padding:7px 0;color:#888;width:35%;'>Reference</td><td style='padding:7px 0;'><b>{$ref}</b></td></tr>
      <tr><td style='padding:7px 0;color:#888;border-top:1px solid #eee;'>Guest</td>    <td style='padding:7px 0;border-top:1px solid #eee;'>{$name} &lt;{$email}&gt;</td></tr>
      <tr><td style='padding:7px 0;color:#888;border-top:1px solid #eee;'>Room</td>     <td style='padding:7px 0;border-top:1px solid #eee;'>{$room}</td></tr>
      <tr><td style='padding:7px 0;color:#888;border-top:1px solid #eee;'>Check-in</td><td style='padding:7px 0;border-top:1px solid #eee;'>{$ci_fmt}</td></tr>
      <tr><td style='padding:7px 0;color:#888;border-top:1px solid #eee;'>Check-out</td><td style='padding:7px 0;border-top:1px solid #eee;'>{$co_fmt}</td></tr>
      <tr><td style='padding:7px 0;color:#888;border-top:1px solid #eee;'>Nights</td>  <td style='padding:7px 0;border-top:1px solid #eee;'>{$nights_str}</td></tr>
      <tr><td style='padding:7px 0;color:#888;border-top:1px solid #eee;'>Base rate</td><td style='padding:7px 0;border-top:1px solid #eee;'>{$base_uah}</td></tr>
      <tr><td style='padding:7px 0;color:#888;border-top:1px solid #eee;'>Total charged</td><td style='padding:7px 0;border-top:1px solid #eee;'><b style=\"color:#1B3A4B;\">{$total_uah}</b></td></tr>
    </table>
    <p style='color:#999;margin:16px 0 0;font-size:0.8em;'>Guest confirmation has been sent automatically to {$email}</p>
  </td></tr>
</table>
</body>
</html>";

    sendEmail(HOTEL_EMAIL, $hotel_subject, $hotel_body);
}
