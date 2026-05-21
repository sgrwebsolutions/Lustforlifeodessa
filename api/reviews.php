<?php
// Buffer ALL output — prevents stray PHP notices/warnings from corrupting JSON
ob_start();

require_once '../includes/config.php';

// Use server-side key from config (IP-restricted Key 2)
define('GOOGLE_API_KEY', GOOGLE_PLACES_API_KEY);
if (!defined('GOOGLE_PLACE_ID')) define('GOOGLE_PLACE_ID', 'ChIJY2gFcQDLx0ARSVY9ApxFVv0');
define('REVIEWS_CACHE_HOURS', 6);

// Sanitise lang parameter
$lang = preg_replace('/[^a-z]/', '', strtolower($_GET['lang'] ?? 'en'));
if (!in_array($lang, ['en', 'uk', 'fr', 'nl'])) $lang = 'en';

// Force-refresh flag (used by cron)
$forceRefresh = !empty($_GET['refresh']);

// Cache file per language (stored in system tmp — survives between requests on Hostinger)
$cacheFile = sys_get_temp_dir() . '/lfl_reviews_' . $lang . '.json';

// Default result structure (always has BC reviews + safe defaults)
$result = [
    'google'         => [],
    'booking'        => [],
    'rating_google'  => 5.0,
    'total_ratings'  => 0,
    'rating_booking' => 9.8,
    'cached_at'      => date('Y-m-d H:i:s')
];

// ─── Load Booking.com reviews from local JSON file ───
// Done first — these never fail (local file, no network)
$bcFile = dirname(__DIR__) . '/data/reviews_bc.json';
if (file_exists($bcFile)) {
    $bcRaw = @file_get_contents($bcFile);
    if ($bcRaw) {
        $bcReviews = json_decode($bcRaw, true);
        if (is_array($bcReviews)) {
            $result['booking'] = $bcReviews;
        }
    }
}

try {
    // Return cached data if still fresh (unless force-refresh)
    if (!$forceRefresh && file_exists($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        if ($raw) {
            $cache = json_decode($raw, true);
            $cacheValid = $cache
                && isset($cache['ts'])
                && (time() - $cache['ts']) < REVIEWS_CACHE_HOURS * 3600
                && isset($cache['d']['booking'])
                && is_array($cache['d']['booking']);
            if ($cacheValid) {
                // Always merge current BC reviews (so local JSON updates appear within cache TTL)
                $cache['d']['booking'] = $result['booking'];
                ob_end_clean();
                header('Content-Type: application/json; charset=UTF-8');
                header('Cache-Control: public, max-age=3600');
                echo json_encode($cache['d']);
                exit;
            } else {
                // Malformed or outdated cache — delete it so we re-fetch cleanly
                @unlink($cacheFile);
            }
        }
    }

    // ─── Fetch Google Places reviews ───
    $url = 'https://maps.googleapis.com/maps/api/place/details/json?' . http_build_query([
        'place_id'     => GOOGLE_PLACE_ID,
        'fields'       => 'reviews,rating,user_ratings_total',
        'key'          => GOOGLE_API_KEY,
        'language'     => $lang,
        'reviews_sort' => 'newest',
    ]);

    $ctx = stream_context_create([
        'http' => [
            'method'  => 'GET',
            'timeout' => 10,
            'header'  => "User-Agent: LustforlifeHotel/1.0\r\n",
        ],
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ],
    ]);

    $response = @file_get_contents($url, false, $ctx);

    if ($response) {
        $data = json_decode($response, true);
        if (isset($data['result'])) {
            $r = $data['result'];
            $result['rating_google']  = round((float)($r['rating'] ?? 5.0), 1);
            $result['total_ratings']  = (int)($r['user_ratings_total'] ?? 0);

            foreach (($r['reviews'] ?? []) as $review) {
                $text = trim($review['text'] ?? '');
                if (!$text) continue;
                $result['google'][] = [
                    'author'    => $review['author_name'] ?? 'Guest',
                    'rating'    => (int)($review['rating'] ?? 5),
                    'text'      => $text,
                    'time'      => $review['relative_time_description'] ?? '',
                    'date'      => date('Y-m-d', (int)($review['time'] ?? time())),
                    'photo'     => $review['profile_photo_url'] ?? '',
                    'lang'      => $review['language'] ?? 'en',
                    'timestamp' => (int)($review['time'] ?? 0),
                ];
            }

            // Sort newest first
            usort($result['google'], function($a, $b) {
                return $b['timestamp'] - $a['timestamp'];
            });
        }
    }

    // ─── Cache result ───
    @file_put_contents($cacheFile, json_encode(['ts' => time(), 'd' => $result]));

} catch (Throwable $e) {
    // Google fetch failed — BC reviews are already in $result, just serve them
    // Don't cache a failed result so next request retries Google
}

// Discard any stray output (PHP notices, warnings) and send clean JSON
ob_end_clean();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
echo json_encode($result);
?>
