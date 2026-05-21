<?php
/**
 * Lustforlife Hotel — Payment System Configuration
 * ============================================================
 * Central config for Monobank Acquiring integration, bank wire transfer,
 * and file-based booking storage.
 *
 * !! IMPORTANT !!  Keep this file outside web-root if possible, or ensure
 * your .htaccess blocks direct access (already included).
 * ============================================================
 */

declare(strict_types=1);

// ─── MONOBANK ACQUIRING ────────────────────────────────────────────────────────
// Token from monobusiness.ua → Online Payment → Your terminal → Integration token
define('MONO_TOKEN',    'mhyjE1Lk5EVaCwiE1xKieqg');
define('MONO_API_BASE', 'https://api.monobank.ua');
// Invoice validity in seconds (how long the guest has to complete payment)
define('MONO_INVOICE_VALIDITY', 3600);  // 1 hour

// ─── SITE ─────────────────────────────────────────────────────────────────────

define('SITE_URL',   'https://lustforlifeodessa.com');   // No trailing slash

// Monobank server-to-server webhook URL (must be publicly reachable)
define('PAYMENT_CALLBACK_URL', SITE_URL . '/api/payment/callback.php');

// Monobank redirects to this URL after payment (ref appended per-booking in initiate.php)
define('PAYMENT_RESULT_BASE',  SITE_URL . '/booking-confirmed.html');

// ─── BOOKINGS STORAGE ─────────────────────────────────────────────────────────

// Directory for JSON booking files — keep outside web-root if possible,
// or protect with .htaccess (automatically written on first use).
define('BOOKINGS_DIR', __DIR__ . '/../../bookings_data');

// ─── WIRE TRANSFER BANK DETAILS ───────────────────────────────────────────────
// Shown to the guest on the payment modal.

define('WIRE_BANK', [
    'beneficiary'   => 'Сахнєвич Яніна В\'ячеславівна',
    'iban'          => 'UA293220010000026004370086056',
    'bank_name'     => 'Monobank',
    'swift'         => '',                // Not required for UAH domestic transfers
    'currency'      => 'UAH',
    'note_template' => 'Booking {REF}',   // {REF} replaced with booking reference
]);

// Wire-pending bookings hold the room for this long (seconds) before auto-release.
// Admin must confirm the booking in the admin panel within this window.
define('WIRE_EXPIRY_SECONDS', 172800);  // 48 hours

// ─── ROOM CATALOGUE ───────────────────────────────────────────────────────────

define('ROOMS', [
    'violet' => ['name' => 'Violet Suite', 'uah_per_night' => 4299, 'code' => 'VIO'],
    'beige'  => ['name' => 'Beige Suite',  'uah_per_night' => 3999, 'code' => 'BGE'],
    'white'  => ['name' => 'White Room',   'uah_per_night' => 3999, 'code' => 'WHT'],
    'grey'   => ['name' => 'Grey Room',    'uah_per_night' => 3499, 'code' => 'GRY'],
]);

// Map room selector value (numeric ID) → room key
define('ROOM_ID_MAP', [
    1 => 'beige',
    2 => 'violet',
    3 => 'white',
    4 => 'grey',
]);

// Reverse map: room key → MySQL rooms.id (used when writing confirmed bookings to DB)
define('ROOM_KEY_TO_ID', [
    'beige'  => 1,
    'violet' => 2,
    'white'  => 3,
    'grey'   => 4,
]);

// Hotel contact email — receives payment notifications and wire transfer alerts
define('HOTEL_EMAIL', 'admin@lustforlifeodessa.com');

// ─── SEASONAL DISCOUNTS ───────────────────────────────────────────────────────
// Each entry: [ month, day_from, day_to, discount_fraction ]
// Applied to each night individually when check-in/out spans multiple months.

define('SEASONAL_DISCOUNTS', [
    // Full month rules (day 1–31)
    ['month' => 5,  'day_from' =>  1, 'day_to' => 31, 'discount' => 0.30],   // May
    ['month' => 10, 'day_from' =>  1, 'day_to' => 31, 'discount' => 0.30],   // Oct
    ['month' => 11, 'day_from' =>  1, 'day_to' => 31, 'discount' => 0.30],   // Nov
    // June split
    ['month' => 6,  'day_from' =>  1, 'day_to' => 15, 'discount' => 0.15],
    ['month' => 6,  'day_from' => 16, 'day_to' => 30, 'discount' => 0.10],
    // September split
    ['month' => 9,  'day_from' =>  1, 'day_to' => 15, 'discount' => 0.15],
    ['month' => 9,  'day_from' => 16, 'day_to' => 30, 'discount' => 0.30],
]);

// ─── BOOKING STATUSES ─────────────────────────────────────────────────────────

define('STATUS_PENDING',      'pending_payment');   // Created, awaiting payment
define('STATUS_PAID',         'paid');              // Monobank webhook confirmed
define('STATUS_WIRE_PENDING', 'wire_pending');      // Guest declared wire sent
define('STATUS_CANCELLED',    'cancelled');
define('STATUS_EXPIRED',      'expired');           // Pending >30 min without payment

// Pending bookings older than this are considered expired (seconds)
define('BOOKING_EXPIRY_SECONDS', 1800);  // 30 minutes
