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
$GLOBALS['wacr_test_options'] = array();
$GLOBALS['wacr_test_now'] = 1700000000;
if (!function_exists('get_option')) {
    function get_option($key, $default = false) {
        return $GLOBALS['wacr_test_options'][$key] ?? $default;
    }
}
if (!function_exists('update_option')) {
    function update_option($key, $value) {
        $GLOBALS['wacr_test_options'][$key] = $value;
        return true;
    }
}
if (!function_exists('current_timestamp')) {
    function current_timestamp() {
        return intval($GLOBALS['wacr_test_now'] ?? time());
    }
}

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/class-wacr-whatsapp.php';
require_once dirname(__DIR__) . '/includes/class-wacr-license.php';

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

// Language resolution (record locale -> site locale -> settings).
$language_settings = array('message_language' => 'en');
wacr_assert_same('record locale wins', 'es', wacr_resolve_language('es_ES', $language_settings, 'en_US'));
wacr_assert_same('site locale fallback', 'pt', wacr_resolve_language('fr_FR', $language_settings, 'pt_BR'));
wacr_assert_same('settings fallback', 'en', wacr_resolve_language('', $language_settings, 'de_DE'));

// Opt-out detection and inbound parsers.
wacr_assert_true('optout STOP', wacr_is_optout_text('STOP'));
wacr_assert_true('optout Spanish BAJA', wacr_is_optout_text('baja por favor'));
wacr_assert_same('non-optout text', false, wacr_is_optout_text('Hola, quiero mi carrito'));

$meta_inbound = wacr_parse_meta_inbound(array(
    'entry' => array(array('changes' => array(array('value' => array('messages' => array(
        array('from' => '34612345678', 'type' => 'text', 'text' => array('body' => 'STOP')),
    )))))),
), '34');
wacr_assert_same('meta inbound count', 1, count($meta_inbound));
wacr_assert_same('meta inbound phone', '34612345678', $meta_inbound[0]['phone']);

$twilio_inbound = wacr_parse_twilio_inbound(array('From' => 'whatsapp:+34612345678', 'Body' => 'UNSUBSCRIBE'), '34');
wacr_assert_same('twilio inbound count', 1, count($twilio_inbound));
wacr_assert_same('twilio inbound text', 'UNSUBSCRIBE', $twilio_inbound[0]['text']);

// Webhook signatures.
$raw_body = '{"ok":true}';
$meta_signature = 'sha256=' . hash_hmac('sha256', $raw_body, 'app-secret');
wacr_assert_true('meta signature valid', wacr_verify_meta_signature($raw_body, $meta_signature, 'app-secret'));
wacr_assert_same('meta signature invalid', false, wacr_verify_meta_signature($raw_body, 'sha256=badbadbadbadbadbadbadbadbadbadbadbadbad', 'app-secret'));

$twilio_params = array('Body' => 'STOP', 'From' => 'whatsapp:+34612345678');
$twilio_url = 'https://store.example/wp-json/wacr/v1/whatsapp/inbound';
$twilio_data = $twilio_url . 'BodySTOP' . 'Fromwhatsapp:+34612345678';
$twilio_signature = base64_encode(hash_hmac('sha1', $twilio_data, 'auth-token', true));
wacr_assert_true('twilio signature valid', wacr_verify_twilio_signature($twilio_url, $twilio_params, $twilio_signature, 'auth-token'));
wacr_assert_same('twilio signature invalid', false, wacr_verify_twilio_signature($twilio_url, $twilio_params, 'bad', 'auth-token'));

// Popup copy.
$popup_es = wacr_popup_strings('es');
wacr_assert_same('popup ES title', 'Guarda tu carrito', $popup_es['title']);

// v0.3: per-language Meta template language + retention clamp.
wacr_assert_same('retention clamp minimum', 30, wacr_sanitize_settings(array('data_retention_days' => 1))['data_retention_days']);
wacr_assert_same(
    'meta template language ES specific',
    'es_ES',
    wacr_meta_template_language(array('message_language' => 'es', 'meta_template_language' => 'en_US', 'meta_template_language_es' => 'es_ES'), 'es')
);
wacr_assert_same(
    'meta template language falls back to legacy',
    'en_GB',
    wacr_meta_template_language(array('message_language' => 'en', 'meta_template_language' => 'en_GB', 'meta_template_language_en' => ''), 'en')
);

$captured_meta_lang = array();
$meta_lang_sender = new WACR_WhatsApp_Sender(array(
    'provider' => 'meta',
    'dry_run' => false,
    'meta_phone_number_id' => '12345',
    'meta_access_token' => 'token',
    'meta_api_version' => 'v21.0',
    'meta_template_name' => 'cart_recovery',
    'meta_template_language' => 'en_US',
    'meta_template_language_es' => 'es_MX',
    'meta_template_vars' => 2,
    'message_language' => 'es',
), function ($url, $args) use (&$captured_meta_lang) {
    $captured_meta_lang = json_decode($args['body'], true);
    return array('code' => 200, 'body' => json_encode(array('messages' => array(array('id' => 'wamid.lang')))), 'error' => '');
});
$result = $meta_lang_sender->send('34612345678', 'Ana', 'https://example.test/r', '');
wacr_assert_true('meta language sender ok', $result['ok']);
wacr_assert_same('meta payload language ES', 'es_MX', $captured_meta_lang['template']['language']['code']);

// Canonical cart payload: key order and int/float quantity must not matter.
$payload_a = wacr_canonical_cart_payload(array(array('product_id' => 5, 'variation_id' => 9, 'quantity' => 1, 'variation' => array('size' => 'M'), 'name' => 'Shirt')));
$payload_b = wacr_canonical_cart_payload(array(array('name' => 'Shirt', 'variation' => array('size' => 'M'), 'quantity' => 1.0, 'variation_id' => 9, 'product_id' => 5)));
wacr_assert_same('canonical payload stable', $payload_a, $payload_b);
$payload_c = wacr_canonical_cart_payload(array(array('product_id' => 5, 'variation_id' => 9, 'quantity' => 2, 'variation' => array('size' => 'M'), 'name' => 'Shirt')));
wacr_assert_same('canonical payload detects quantity change', false, $payload_a === $payload_c);

// v0.4: provider diagnostics + max attempts clamp.
$meta_issues = wacr_provider_config_issues(array('provider' => 'meta'));
wacr_assert_same('meta diagnostics flags phone id', true, in_array('meta_phone_number_id', $meta_issues, true));
wacr_assert_same('meta diagnostics flags app secret', true, in_array('meta_app_secret', $meta_issues, true));
$meta_complete = wacr_provider_config_issues(array(
    'provider' => 'meta',
    'meta_phone_number_id' => '123',
    'meta_access_token' => 'token',
    'meta_template_name' => 'cart_recovery',
    'meta_app_secret' => 'secret',
    'meta_webhook_verify_token' => 'verify',
));
wacr_assert_same('meta diagnostics complete is empty', array(), $meta_complete);
$twilio_issues = wacr_provider_config_issues(array(
    'provider' => 'twilio',
    'twilio_account_sid' => 'ACtest',
    'twilio_auth_token' => '',
    'twilio_from' => '+34600000000',
));
wacr_assert_same('twilio diagnostics flags missing token only', array('twilio_auth_token'), $twilio_issues);
wacr_assert_same('max attempts clamp', 20, wacr_sanitize_settings(array('max_attempts' => 99))['max_attempts']);

// v0.5: signed offline licence keys + trial status.
wacr_assert_same('license domain normalize', 'shop.example.com', wacr_license_normalize_domain('https://www.Shop.Example.com:443/path'));
if (function_exists('openssl_pkey_new') && function_exists('openssl_sign') && function_exists('openssl_verify')) {
    $test_key_resource = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
    openssl_pkey_export($test_key_resource, $test_private_pem);
    $test_details = openssl_pkey_get_details($test_key_resource);
    $test_public_pem = $test_details['key'];
    $license_payload = array(
        'v' => 1,
        'product' => 'woo-whatsapp-cart-recovery',
        'license_id' => 'TEST123',
        'customer' => 'buyer@example.com',
        'domains' => array('store.example'),
        'issued_at' => 1700000000,
        'expires_at' => 1800000000,
    );
    $test_license_key = wacr_license_generate_key($license_payload, $test_private_pem);
    wacr_assert_true('license key generated', is_string($test_license_key) && strpos($test_license_key, 'WACR1.') === 0);
    $validation = wacr_license_validate_key($test_license_key, 'www.store.example', 1700000000, $test_public_pem);
    wacr_assert_same('license valid for www domain', 'valid', $validation['status']);
    $validation = wacr_license_validate_key($test_license_key, 'other.example', 1700000000, $test_public_pem);
    wacr_assert_same('license domain mismatch', 'domain_mismatch', $validation['status']);

    $tampered = $test_license_key;
    $last_char = substr($tampered, -1);
    $tampered = substr($tampered, 0, -1) . ($last_char === 'A' ? 'B' : 'A');
    $validation = wacr_license_validate_key($tampered, 'store.example', 1700000000, $test_public_pem);
    wacr_assert_same('license tamper detected', 'invalid_signature', $validation['status']);

    $expired_payload = $license_payload;
    $expired_payload['expires_at'] = 1690000000;
    $expired_key = wacr_license_generate_key($expired_payload, $test_private_pem);
    $validation = wacr_license_validate_key($expired_key, 'store.example', 1700000000, $test_public_pem);
    wacr_assert_same('license expired detected', 'expired', $validation['status']);

    $GLOBALS['wacr_test_options'] = array(
        'wacr_settings' => array('license_key' => ''),
        'wacr_license_state' => array('first_seen_at' => 1700000000 - 86400),
    );
    $trial_status = WACR_License::status($test_public_pem);
    wacr_assert_same('license trial status', 'trial', $trial_status['status']);
    wacr_assert_same('license trial allows live', true, $trial_status['live_allowed']);

    $activation = WACR_License::activate($test_license_key, $test_public_pem);
    wacr_assert_true('license activate ok', $activation['ok']);
    wacr_assert_same('license settings stored', $test_license_key, $GLOBALS['wacr_test_options']['wacr_settings']['license_key']);
    $active_status = WACR_License::status($test_public_pem);
    wacr_assert_same('license active status', 'active', $active_status['status']);
    WACR_License::deactivate();
    wacr_assert_same('license deactivate clears key', '', $GLOBALS['wacr_test_options']['wacr_settings']['license_key']);
} else {
    echo "SKIP license tests (OpenSSL extension unavailable)\n";
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} test(s) failed\n");
    exit(1);
}

echo "\nAll unit tests passed\n";
