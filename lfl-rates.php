<?php
/**
 * Lustforlife Hotel — Live Exchange Rate API
 * ============================================================
 * Fetches UAH/USD and UAH/EUR non-cash 'sale' rates from
 * PrivatBank (coursid=11), caches them server-side, and
 * exposes a tiny JSON endpoint the front-end JS polls.
 *
 * Usage (from index.html JS):
 *   fetch('./lfl-rates.php?action=rates')
 *
 * Hosted on Hostinger. Requires: PHP 7.4+, cURL or allow_url_fopen.
 * ============================================================
 */

declare(strict_types=1);

// ─── CONFIGURATION ────────────────────────────────────────────────────────────

define('LFL_API_URL',        'https://api.privatbank.ua/p24api/pubinfo?json&exchange&coursid=11');
define('LFL_CACHE_FILE',     __DIR__ . '/cache/privatbank_rates.json');
define('LFL_CACHE_SECONDS',  3600);      // Refresh at most once per hour
define('LFL_HTTP_TIMEOUT',   6);         // cURL / stream timeout in seconds

// Hard-coded fallback in case both live API and cache are unavailable.
// Update these once a year to stay roughly accurate.
define('LFL_FALLBACK_UAH_PER_USD', 41.00);
define('LFL_FALLBACK_UAH_PER_EUR', 44.00);

// Only serve the AJAX response when this file is accessed directly.
// When included from another PHP file the functions are just available.
if (basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__)) {
    // Strict: only allow the ?action=rates endpoint
    if (isset($_GET['action']) && $_GET['action'] === 'rates') {
        lfl_send_rates_response();
    } else {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'bad_request']);
    }
    exit;
}


// ─── PUBLIC API ───────────────────────────────────────────────────────────────

/**
 * Get live-or-cached rates.
 *
 * @param  bool  $force  When true, always bypass cache (use at checkout).
 * @return array  [
 *   'uah_per_usd' => float,  // e.g. 41.50  — PrivatBank sale rate
 *   'uah_per_eur' => float,  // e.g. 44.20
 *   'usd_per_uah' => float,  // e.g. 0.02410 — for JS multiplication
 *   'eur_per_uah' => float,  // e.g. 0.02261
 *   'source'      => string, // 'live' | 'cache' | 'stale_cache' | 'fallback'
 *   'fetched_at'  => int,    // Unix timestamp of last successful API fetch
 * ]
 */
function lfl_get_rates(bool $force = false): array
{
    // 1. Try fresh cache (unless force-refresh requested)
    if (!$force) {
        $cached = lfl_read_cache();
        if ($cached !== null && (time() - $cached['fetched_at']) < LFL_CACHE_SECONDS) {
            return array_merge($cached, ['source' => 'cache']);
        }
    }

    // 2. Attempt live fetch from PrivatBank
    $raw = lfl_http_get(LFL_API_URL, LFL_HTTP_TIMEOUT);
    if ($raw !== false) {
        $parsed = lfl_parse_privatbank($raw);
        if ($parsed !== null) {
            // Success: wipe old cache, write fresh data
            lfl_write_cache($parsed);
            return array_merge($parsed, ['source' => 'live']);
        }
    }

    // 3. Live fetch failed — fall back to stale cache (even if expired)
    $stale = lfl_read_cache();
    if ($stale !== null) {
        error_log('[lfl-rates] Live fetch failed, using stale cache from ' . date('Y-m-d H:i', $stale['fetched_at']));
        return array_merge($stale, ['source' => 'stale_cache']);
    }

    // 4. Last resort: hardcoded fallback
    error_log('[lfl-rates] Live fetch AND cache both failed — using hardcoded fallback rates');
    return lfl_fallback_rates();
}

/**
 * Convert a UAH amount using current rates.
 * Returns ['uah', 'usd', 'eur', 'rates'].
 */
function lfl_convert(float $uah, array $rates = null): array
{
    if ($rates === null) {
        $rates = lfl_get_rates();
    }
    return [
        'uah'   => $uah,
        'usd'   => round($uah / $rates['uah_per_usd'], 2),
        'eur'   => round($uah / $rates['uah_per_eur'], 2),
        'rates' => $rates,
    ];
}

/**
 * Checkout helper: force-refresh rates, return UAH total
 * plus display-only USD/EUR equivalents.
 *
 * Example usage (in your booking/checkout PHP page):
 *   require_once 'lfl-rates.php';
 *   $co = lfl_checkout('violet', '2026-07-10', '2026-07-15');
 *   // Pass $co['total_uah'] to Monobank as the amount (× 100 = kopecks).
 *   // Show $co['display_usd'] and $co['display_eur'] for info only.
 */
function lfl_checkout(string $room_key, string $check_in, string $check_out): array
{
    $room_prices = [
        'violet' => ['name' => 'Violet Suite',  'uah_per_night' => 4299],
        'beige'  => ['name' => 'Beige Suite',   'uah_per_night' => 3999],
        'white'  => ['name' => 'White Room',    'uah_per_night' => 3999],
        'grey'   => ['name' => 'Grey Room',     'uah_per_night' => 3499],
    ];

    if (!isset($room_prices[$room_key])) {
        throw new InvalidArgumentException('Unknown room key: ' . $room_key);
    }

    $room    = $room_prices[$room_key];
    $nights  = lfl_count_nights($check_in, $check_out);
    $uah     = $room['uah_per_night'] * $nights;

    // Force fresh rates at payment time
    $rates   = lfl_get_rates(true);
    $prices  = lfl_convert($uah, $rates);

    return [
        'room'         => $room['name'],
        'nights'       => $nights,
        'uah_per_night'=> $room['uah_per_night'],
        'total_uah'    => $uah,              // ← Pass this to Monobank as `amount` (×100 = kopecks)
        'display_usd'  => $prices['usd'],    // Informational only
        'display_eur'  => $prices['eur'],    // Informational only
        'rate_usd'     => $rates['uah_per_usd'],
        'rate_eur'     => $rates['uah_per_eur'],
        'rates_source' => $rates['source'],
        'rates_at'     => isset($rates['fetched_at'])
                            ? date('Y-m-d H:i T', $rates['fetched_at'])
                            : 'unknown',
    ];
}


// ─── HTTP ENDPOINT HANDLER ────────────────────────────────────────────────────

function lfl_send_rates_response(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Access-Control-Allow-Origin: *');   // tighten if needed

    $rates = lfl_get_rates();

    echo json_encode([
        // These two values match what the existing JS fxRates object expects:
        // fxRates.USD = how many USD per 1 UAH  (e.g. 0.02410)
        // fxRates.EUR = how many EUR per 1 UAH  (e.g. 0.02261)
        'USD'          => round($rates['usd_per_uah'], 6),
        'EUR'          => round($rates['eur_per_uah'], 6),

        // Raw PrivatBank sale rates (UAH per 1 unit of foreign currency)
        // Useful for displaying rate info or server-side conversion.
        'UAH_per_USD'  => $rates['uah_per_usd'],
        'UAH_per_EUR'  => $rates['uah_per_eur'],

        'source'       => $rates['source'],
        'fetched_at'   => isset($rates['fetched_at'])
                            ? date('Y-m-d H:i', $rates['fetched_at'])
                            : null,
    ], JSON_PRETTY_PRINT);
}


// ─── PRIVATBANK PARSER ────────────────────────────────────────────────────────

function lfl_parse_privatbank(string $raw): ?array
{
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        error_log('[lfl-rates] PrivatBank returned invalid JSON');
        return null;
    }

    $found = [];
    foreach ($data as $entry) {
        $ccy = strtoupper((string) ($entry['ccy']       ?? ''));
        $bcy = strtoupper((string) ($entry['base_ccy']  ?? ''));
        if ($bcy !== 'UAH') continue;
        if (!in_array($ccy, ['USD', 'EUR'], true)) continue;

        $sale = isset($entry['sale']) ? (float) $entry['sale'] : 0.0;
        if ($sale <= 0) {
            error_log("[lfl-rates] Skipping {$ccy}: sale rate is {$sale}");
            continue;
        }
        $found[$ccy] = $sale;
    }

    if (!isset($found['USD'], $found['EUR'])) {
        error_log('[lfl-rates] PrivatBank response missing USD or EUR sale rate');
        return null;
    }

    return [
        'uah_per_usd' => $found['USD'],
        'uah_per_eur' => $found['EUR'],
        'usd_per_uah' => round(1.0 / $found['USD'], 8),
        'eur_per_uah' => round(1.0 / $found['EUR'], 8),
        'fetched_at'  => time(),
    ];
}


// ─── CACHE HELPERS ───────────────────────────────────────────────────────────

function lfl_read_cache(): ?array
{
    if (!file_exists(LFL_CACHE_FILE)) {
        return null;
    }
    $raw = @file_get_contents(LFL_CACHE_FILE);
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true);
    if (!isset($data['uah_per_usd'], $data['uah_per_eur'], $data['fetched_at'])) {
        return null;
    }
    return $data;
}

function lfl_write_cache(array $data): void
{
    $dir = dirname(LFL_CACHE_FILE);

    if (!is_dir($dir)) {
        if (!mkdir($dir, 0750, true) && !is_dir($dir)) {
            error_log('[lfl-rates] Cannot create cache directory: ' . $dir);
            return;
        }
        // Block direct web access to the cache directory
        file_put_contents($dir . '/.htaccess', "Require all denied\n");
        file_put_contents($dir . '/index.html', '');  // belt-and-suspenders
    }

    // Atomic write: write to .tmp then rename to avoid partial reads
    $payload = json_encode($data, JSON_PRETTY_PRINT);
    $tmp     = LFL_CACHE_FILE . '.tmp';

    if (file_put_contents($tmp, $payload, LOCK_EX) !== false) {
        rename($tmp, LFL_CACHE_FILE);
    } else {
        error_log('[lfl-rates] Failed to write cache file: ' . LFL_CACHE_FILE);
    }
}


// ─── HTTP CLIENT ─────────────────────────────────────────────────────────────

function lfl_http_get(string $url, int $timeout = 6): string|false
{
    // Prefer cURL (faster, more control, available on all Hostinger plans)
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL             => $url,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_TIMEOUT         => $timeout,
            CURLOPT_CONNECTTIMEOUT  => $timeout,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 3,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_USERAGENT       => 'Lustforlife/1.0 (rate-fetcher)',
            CURLOPT_HTTPHEADER      => ['Accept: application/json', 'Connection: close'],
            CURLOPT_ENCODING        => 'gzip, deflate',
        ]);
        $body = curl_exec($ch);
        $err  = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $err !== '') {
            error_log('[lfl-rates] cURL error: ' . $err);
            return false;
        }
        if ($code < 200 || $code >= 300) {
            error_log("[lfl-rates] HTTP {$code} from PrivatBank API");
            return false;
        }
        return $body;
    }

    // Fallback: file_get_contents (needs allow_url_fopen = On)
    if (!ini_get('allow_url_fopen')) {
        error_log('[lfl-rates] Neither cURL nor allow_url_fopen is available');
        return false;
    }
    $ctx = stream_context_create([
        'http' => [
            'timeout'    => $timeout,
            'user_agent' => 'Lustforlife/1.0 (rate-fetcher)',
            'header'     => "Accept: application/json\r\nConnection: close\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $result = @file_get_contents($url, false, $ctx);
    if ($result === false) {
        error_log('[lfl-rates] file_get_contents failed for: ' . $url);
    }
    return $result;
}


// ─── UTILITIES ───────────────────────────────────────────────────────────────

function lfl_count_nights(string $check_in, string $check_out): int
{
    $in  = new DateTimeImmutable($check_in);
    $out = new DateTimeImmutable($check_out);
    return max(1, (int) $in->diff($out)->days);
}

function lfl_fallback_rates(): array
{
    $usd = LFL_FALLBACK_UAH_PER_USD;
    $eur = LFL_FALLBACK_UAH_PER_EUR;
    return [
        'uah_per_usd' => $usd,
        'uah_per_eur' => $eur,
        'usd_per_uah' => round(1.0 / $usd, 8),
        'eur_per_uah' => round(1.0 / $eur, 8),
        'fetched_at'  => 0,
        'source'      => 'fallback',
    ];
}
