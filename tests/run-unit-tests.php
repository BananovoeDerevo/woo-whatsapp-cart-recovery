<?php
/**
 * Dependency-free unit tests for the pure helpers and WhatsApp sender.
 * Run with: php tests/run-unit-tests.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

define('ABSPATH', __DIR__ . '/');

function sanitize_text_field($value) {
    return is_scalar($value) ? trim(strip_tags((string) $value)) : '';
}
function sanitize_email($value) {
    return is_scalar($value) ? trim((string) $value) : '';
}
function wp_json_encode($value) {
    return json_encode($value);
}
function add_query_arg($key, $value = null, $url = null) {
    if (is_array($key)) {
        $url = $value;
        $separator = (strpos((string) $url, '?') === false) ? '?' : '&';
        $parts = array();
        foreach ($key as $k => $v) {
            $parts[] = urlencode((string) $k) . '=' . urlencode((string) $v);
        }
        return $url . $separator . implode('&', $parts);
    }
    $separator = (strpos((string) $url, '?') === false) ? '?' : '&';
    return $url . $separator . urlencode((string) $key) . '=' . urlencode((string) $value);
}
function home_url($path = '') {
    return 'https://store.example' . $path;
}

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/class-wacr-whatsapp.php';

$failures = 0;
function wacr_assert_same($name, $expected, $actual) {
    global $failures;
    if ($expected === $actual) {
        echo "PASS {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
}
function wacr_assert_true($name, $actual) {
    wacr_assert_same($name, true, (bool) $actual);
}
function wacr_assert_contains($name, $needle, $haystack) {
    global $failures;
    if (strpos((string) $haystack, (string) $needle) !== false) {
        echo "PASS {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}: expected to contain " . var_export($needle, true) . " in " . var_export($haystack, true) . "\n";
}

// Phone normalization.
wacr_assert_same('phone ES national', '34612345678', wacr_normalize_phone('612 345 678', '34'));
wacr_assert_same('phone UA national trunk zero', '380671234567', wacr_normalize_phone('067 123 4567', '380'));
wacr_assert_same('phone already international', '34612345678', wacr_normalize_phone('+34 612-345-678', '34'));
wacr_assert_same('phone invalid short', null, wacr_normalize_phone('123', '34'));

// Settings sanitization.
$sanitized = wacr_sanitize_settings(array(
    'provider' => 'carrier-pigeon',
    'message_language' => 'fr',
    'first_delay_minutes' => '999999',
    'dry_run' => '1',
    'default_country_code' => '+34',
));
wacr_assert_same('settings invalid provider becomes none', 'none', $sanitized['provider']);
wacr_assert_same('settings invalid language becomes en', 'en', $sanitized['message_language']);
wacr_assert_same('settings delay clamped', 60 * 24 * 7, $sanitized['first_delay_minutes']);
wacr_assert_same('settings country digits', '34', $sanitized['default_country_code']);

// Scheduling.
$settings = wacr_default_settings();
$settings['first_delay_minutes'] = 60;
$settings['second_delay_hours'] = 24;
$now = 1700000000;
$due = wacr_due_stages($now - 7200, 0, 0, 0, $settings, $now);
wacr_assert_same('whatsapp due after 2h with 1h delay', true, $due['whatsapp']);
wacr_assert_same('email not due after 2h with 24h delay', false, $due['email']);
$due = wacr_due_stages($now - 90000, 0, 0, $now + 60, $settings, $now);
wacr_assert_same('next_attempt in future blocks whatsapp', false, $due['whatsapp']);

// Localized messages.
wacr_assert_contains('spanish message has coupon', 'WACR-TEST', wacr_cart_message('es', 'Ana', 'https://example.test/r', 'WACR-TEST'));
wacr_assert_same('email subject ES', 'Tu carrito te está esperando', wacr_email_subject('es', ''));

// Dry-run sender.
$dry = new WACR_WhatsApp_Sender(array('provider' => 'none', 'dry_run' => true));
$result = $dry->send('34612345678', 'Ana', 'https://example.test/r', '');
wacr_assert_true('dry run sender ok', $result['ok']);
wacr_assert_same('dry run provider id', 'dry-run', $result['provider_message_id']);

// Meta sender with injected HTTP.
$captured = array();
$meta_sender = new WACR_WhatsApp_Sender(array(
    'provider' => 'meta',
    'dry_run' => false,
    'meta_phone_number_id' => '12345',
    'meta_access_token' => 'token',
    'meta_api_version' => 'v21.0',
    'meta_template_name' => 'cart_recovery',
    'meta_template_language' => 'es_ES',
    'meta_template_vars' => 3,
), function ($url, $args) use (&$captured) {
    $captured = array('url' => $url, 'args' => $args);
    return array('code' => 200, 'body' => json_encode(array('messages' => array(array('id' => 'wamid.test')))), 'error' => '');
});
$result = $meta_sender->send('34612345678', 'Ana', 'https://example.test/r?x=1', 'WACR-TEST');
wacr_assert_true('meta sender ok', $result['ok']);
wacr_assert_same('meta provider id', 'wamid.test', $result['provider_message_id']);
$payload = json_decode($captured['args']['body'], true);
wacr_assert_same('meta template var count', 3, count($payload['template']['components'][0]['parameters']));
wacr_assert_same('meta coupon param', 'WACR-TEST', $payload['template']['components'][0]['parameters'][2]['text']);

// Twilio sender with injected HTTP.
$captured = array();
$twilio_sender = new WACR_WhatsApp_Sender(array(
    'provider' => 'twilio',
    'dry_run' => false,
    'twilio_account_sid' => 'ACtest',
    'twilio_auth_token' => 'token',
    'twilio_from' => '+34600000000',
    'twilio_content_sid' => 'HXtest',
    'message_language' => 'en',
), function ($url, $args) use (&$captured) {
    $captured = array('url' => $url, 'args' => $args);
    return array('code' => 201, 'body' => json_encode(array('sid' => 'SMtest')), 'error' => '');
});
$result = $twilio_sender->send('34612345678', 'Ana', 'https://example.test/r', 'WACR-TEST');
wacr_assert_true('twilio sender ok', $result['ok']);
wacr_assert_same('twilio to whatsapp', 'whatsapp:+34612345678', $captured['args']['body']['To']);
wacr_assert_contains('twilio content variables coupon', 'WACR-TEST', $captured['args']['body']['ContentVariables']);

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} test(s) failed\n");
    exit(1);
}

echo "\nAll unit tests passed\n";
