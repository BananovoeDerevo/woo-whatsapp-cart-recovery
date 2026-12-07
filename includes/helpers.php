<?php
/**
 * Pure-ish helpers for Woo WhatsApp Cart Recovery.
 *
 * WordPress functions are used only when available so the core logic can be
 * unit-tested with small stubs (see tests/run-unit-tests.php).
 */

if (!defined('ABSPATH')) {
    exit;
}

function wacr_default_settings(): array
{
    return array(
        'provider' => 'none',
        'dry_run' => true,
        'meta_phone_number_id' => '',
        'meta_access_token' => '',
        'meta_api_version' => 'v21.0',
        'meta_template_name' => 'cart_recovery',
        'meta_template_language' => 'en_US',
        'meta_template_language_en' => 'en_US',
        'meta_template_language_es' => 'es_ES',
        'meta_template_language_pt' => 'pt_BR',
        'meta_template_vars' => 2,
        'meta_app_secret' => '',
        'meta_webhook_verify_token' => '',
        'twilio_account_sid' => '',
        'twilio_auth_token' => '',
        'twilio_from' => '',
        'twilio_content_sid' => '',
        'message_language' => 'en',
        'first_delay_minutes' => 60,
        'second_delay_hours' => 24,
        'max_attempts' => 5,
        'email_enabled' => true,
        'email_fallback_on_failure' => true,
        'email_from_name' => '',
        'email_from_email' => '',
        'email_subject' => '',
        'coupon_enabled' => false,
        'coupon_percent' => 10,
        'destination' => 'checkout',
        'default_country_code' => '34',
        'token_days' => 7,
        'capture_enabled' => true,
        'capture_popup_enabled' => true,
        'license_key' => '',
        'data_retention_days' => 180,
    );
}

function wacr_get_settings(): array
{
    $options = array();
    if (function_exists('get_option')) {
        $options = get_option('wacr_settings', array());
    }
    if (!is_array($options)) {
        $options = array();
    }
    return array_merge(wacr_default_settings(), $options);
}

function wacr_sanitize_text($value): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $value = (string) $value;
    if (function_exists('sanitize_text_field')) {
        return sanitize_text_field($value);
    }
    return trim(strip_tags($value));
}

function wacr_bool_value($value): bool
{
    return $value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'true';
}

function wacr_sanitize_settings(array $input, array $current = array()): array
{
    $merged = array_merge(wacr_default_settings(), is_array($current) ? $current : array());

    foreach (array_keys(wacr_default_settings()) as $key) {
        if (array_key_exists($key, $input)) {
            $merged[$key] = $input[$key];
        }
    }

    $provider = wacr_sanitize_text($merged['provider'] ?? 'none');
    $merged['provider'] = in_array($provider, array('none', 'meta', 'twilio'), true) ? $provider : 'none';

    $language = wacr_sanitize_text($merged['message_language'] ?? 'en');
    $language = strtolower(substr($language, 0, 2));
    $merged['message_language'] = in_array($language, array('en', 'es', 'pt'), true) ? $language : 'en';

    $text_fields = array(
        'meta_phone_number_id', 'meta_access_token', 'meta_api_version', 'meta_template_name',
        'meta_template_language', 'meta_template_language_en', 'meta_template_language_es',
        'meta_template_language_pt', 'meta_app_secret', 'meta_webhook_verify_token',
        'twilio_account_sid', 'twilio_auth_token', 'twilio_from',
        'twilio_content_sid', 'email_from_name', 'email_from_email', 'email_subject',
        'default_country_code', 'license_key',
    );
    foreach ($text_fields as $field) {
        $merged[$field] = wacr_sanitize_text($merged[$field] ?? '');
    }

    if (function_exists('sanitize_email') && !empty($merged['email_from_email'])) {
        $merged['email_from_email'] = sanitize_email($merged['email_from_email']);
    }

    if (!preg_match('/^v\d+\.\d+$/', $merged['meta_api_version'])) {
        $merged['meta_api_version'] = 'v21.0';
    }
    if (!preg_match('/^[A-Za-z]{2}(_[A-Za-z]{2})?$/', $merged['meta_template_language'])) {
        $merged['meta_template_language'] = 'en_US';
    }
    $meta_language_defaults = array('en' => 'en_US', 'es' => 'es_ES', 'pt' => 'pt_BR');
    foreach ($meta_language_defaults as $code => $default_value) {
        $field = 'meta_template_language_' . $code;
        if (!preg_match('/^[A-Za-z]{2}(_[A-Za-z]{2})?$/', (string) ($merged[$field] ?? ''))) {
            $merged[$field] = $default_value;
        }
    }

    foreach (array('dry_run', 'email_enabled', 'email_fallback_on_failure', 'coupon_enabled', 'capture_enabled', 'capture_popup_enabled') as $field) {
        $merged[$field] = wacr_bool_value($merged[$field] ?? false);
    }

    $merged['meta_template_vars'] = max(2, min(3, intval($merged['meta_template_vars'] ?? 2)));
    $merged['first_delay_minutes'] = max(1, min(60 * 24 * 7, intval($merged['first_delay_minutes'] ?? 60)));
    $merged['second_delay_hours'] = max(1, min(24 * 30, intval($merged['second_delay_hours'] ?? 24)));
    $merged['max_attempts'] = max(1, min(20, intval($merged['max_attempts'] ?? 5)));
    $merged['token_days'] = max(1, min(30, intval($merged['token_days'] ?? 7)));
    $merged['data_retention_days'] = max(30, min(3650, intval($merged['data_retention_days'] ?? 180)));
    $merged['coupon_percent'] = max(0, min(90, floatval($merged['coupon_percent'] ?? 10)));

    $country = preg_replace('/\D+/', '', (string) ($merged['default_country_code'] ?? ''));
    $merged['default_country_code'] = $country !== '' ? substr($country, 0, 3) : '34';
    $merged['destination'] = (($merged['destination'] ?? 'checkout') === 'cart') ? 'cart' : 'checkout';

    return $merged;
}

/**
 * Normalize a phone number to digits-only E.164 (no leading +).
 * Returns null when the number cannot be a plausible international number.
 */
function wacr_normalize_phone($raw, string $default_country_code = '34'): ?string
{
    if (!is_scalar($raw)) {
        return null;
    }
    $value = trim((string) $raw);
    if ($value === '') {
        return null;
    }

    $has_plus = strpos($value, '+') === 0;
    $digits = preg_replace('/\D+/', '', $value);
    if ($digits === '' || $digits === null) {
        return null;
    }

    if (!$has_plus && strpos($digits, '00') === 0) {
        $digits = substr($digits, 2);
        $has_plus = true;
    }

    $default = preg_replace('/\D+/', '', $default_country_code);
    if (!$has_plus && $default) {
        // National format: strip one trunk 0 (common in UA/ES/PT numbers pasted
        // locally), then prepend the configured country code when short.
        if (strlen($digits) <= 10) {
            if ($digits[0] === '0') {
                $digits = substr($digits, 1);
            }
            if (strpos($digits, $default) !== 0) {
                $digits = $default . $digits;
            }
        }
    }

    $length = strlen($digits);
    if ($length < 7 || $length > 15 || $digits[0] === '0') {
        return null;
    }
    return $digits;
}

function wacr_recoveries_table(): string
{
    global $wpdb;
    $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
    return $prefix . 'wacr_recoveries';
}

function wacr_logs_table(): string
{
    global $wpdb;
    $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
    return $prefix . 'wacr_logs';
}

function wacr_recovery_url(string $token): string
{
    $base = function_exists('home_url') ? home_url('/') : '/';
    return add_query_arg('wacr_recover', $token, $base);
}

/**
 * Decide which reminder stages are due for a record.
 * All timestamps are Unix timestamps (WordPress local time is fine because
 * every input uses the same clock).
 */
function wacr_due_stages(
    int $updated_ts,
    int $whatsapp_sent_ts,
    int $email_sent_ts,
    int $next_attempt_ts,
    array $settings,
    int $now
): array {
    if ($next_attempt_ts > $now) {
        return array('whatsapp' => false, 'email' => false);
    }

    $first_delay = max(1, intval($settings['first_delay_minutes'] ?? 60)) * 60;
    $second_delay = max(1, intval($settings['second_delay_hours'] ?? 24)) * 3600;

    return array(
        'whatsapp' => $whatsapp_sent_ts === 0 && $updated_ts <= $now - $first_delay,
        'email' => $email_sent_ts === 0 && $updated_ts <= $now - $second_delay,
    );
}

function wacr_cart_message(string $language, string $name, string $url, string $coupon = ''): string
{
    $language = strtolower(substr($language, 0, 2));
    if (!in_array($language, array('en', 'es', 'pt'), true)) {
        $language = 'en';
    }

    $greetings = array(
        'en' => 'there',
        'es' => 'hola',
        'pt' => 'olá',
    );
    $display_name = trim($name) !== '' ? trim($name) : $greetings[$language];

    $templates = array(
        'en' => 'Hi %s, you left something in your cart. Continue here: %s',
        'es' => 'Hola %s, dejaste productos en tu carrito. Continúa aquí: %s',
        'pt' => 'Olá %s, você deixou produtos no carrinho. Continue aqui: %s',
    );
    $coupon_lines = array(
        'en' => "\nYour discount code: %s",
        'es' => "\nTu código de descuento: %s",
        'pt' => "\nSeu código de desconto: %s",
    );

    $message = sprintf($templates[$language], $display_name, $url);
    if ($coupon !== '') {
        $message .= sprintf($coupon_lines[$language], $coupon);
    }
    return $message;
}

function wacr_email_subject(string $language, string $custom_subject = ''): string
{
    if (trim($custom_subject) !== '') {
        return $custom_subject;
    }
    $language = strtolower(substr($language, 0, 2));
    $subjects = array(
        'en' => 'Your cart is waiting for you',
        'es' => 'Tu carrito te está esperando',
        'pt' => 'Seu carrinho está esperando por você',
    );
    return $subjects[$language] ?? $subjects['en'];
}

function wacr_email_body(string $language, string $name, string $url, string $coupon = '', array $items = array(), string $total = ''): string
{
    $language = strtolower(substr($language, 0, 2));
    if (!in_array($language, array('en', 'es', 'pt'), true)) {
        $language = 'en';
    }

    $copy = array(
        'en' => array(
            'hello' => 'Hello',
            'intro' => 'We saved the items in your cart so you can finish your purchase whenever you are ready:',
            'button' => 'Continue to your cart',
            'coupon' => 'To say thanks, use this discount code:',
            'footer' => 'If you did not start this cart, you can ignore this email.',
        ),
        'es' => array(
            'hello' => 'Hola',
            'intro' => 'Guardamos los productos de tu carrito para que puedas terminar tu compra cuando quieras:',
            'button' => 'Continuar con mi carrito',
            'coupon' => 'Como agradecimiento, usa este código de descuento:',
            'footer' => 'Si no iniciaste este carrito, puedes ignorar este correo.',
        ),
        'pt' => array(
            'hello' => 'Olá',
            'hello_name' => 'Olá %s',
            'intro' => 'Guardamos os produtos do seu carrinho para você finalizar sua compra quando quiser:',
            'button' => 'Continuar para o carrinho',
            'coupon' => 'Como agradecimento, use este código de desconto:',
            'footer' => 'Se você não iniciou este carrinho, pode ignorar este e-mail.',
        ),
    );
    $lines = $copy[$language];

    $greeting = $lines['hello'];
    if ($language === 'pt' && trim($name) !== '') {
        $greeting = sprintf('Olá %s', trim($name));
    } elseif (trim($name) !== '') {
        $greeting .= ' ' . trim($name);
    }

    $body = $greeting . ",\n\n" . $lines['intro'] . "\n\n";
    foreach ($items as $item) {
        if (is_string($item) && trim($item) !== '') {
            $body .= '- ' . trim($item) . "\n";
        }
    }
    if ($total !== '') {
        $body .= "\nTotal: " . $total . "\n";
    }
    $body .= "\n" . $lines['button'] . ": " . $url . "\n";
    if ($coupon !== '') {
        $body .= "\n" . $lines['coupon'] . " " . $coupon . "\n";
    }
    $body .= "\n" . $lines['footer'] . "\n";
    return $body;
}

function wacr_supported_language($locale): ?string
{
    if (!is_string($locale)) {
        return null;
    }
    $language = strtolower(substr(trim($locale), 0, 2));
    return in_array($language, array('en', 'es', 'pt'), true) ? $language : null;
}

function wacr_resolve_language($record_locale = '', array $settings = array(), string $site_locale = ''): string
{
    $record_language = wacr_supported_language(is_string($record_locale) ? $record_locale : '');
    if ($record_language !== null) {
        return $record_language;
    }

    if (function_exists('get_locale') && $site_locale === '') {
        $site_locale = (string) get_locale();
    }
    $site_language = wacr_supported_language($site_locale);
    if ($site_language !== null) {
        return $site_language;
    }

    return wacr_supported_language((string) ($settings['message_language'] ?? 'en')) ?: 'en';
}

function wacr_is_optout_text(string $text): bool
{
    $normalized = trim($text);
    if ($normalized === '') {
        return false;
    }
    return (bool) preg_match('/\b(STOP|STOPALL|UNSUBSCRIBE|OPT\s*OUT|BAJA|PARAR|CANCELAR|CANCEL|SAIR|REMOVE)\b/i', $normalized);
}

/**
 * Extract inbound text messages from a Meta WhatsApp webhook payload.
 * Returns a list of ['phone' => digits-only E.164, 'text' => string].
 */
function wacr_parse_meta_inbound(array $payload, string $default_country_code = '34'): array
{
    $messages = array();
    $entries = isset($payload['entry']) && is_array($payload['entry']) ? $payload['entry'] : array();
    foreach ($entries as $entry) {
        $changes = isset($entry['changes']) && is_array($entry['changes']) ? $entry['changes'] : array();
        foreach ($changes as $change) {
            $value = isset($change['value']) && is_array($change['value']) ? $change['value'] : array();
            $items = isset($value['messages']) && is_array($value['messages']) ? $value['messages'] : array();
            foreach ($items as $item) {
                if (!is_array($item) || empty($item['from'])) {
                    continue;
                }
                $text = '';
                if (isset($item['text']['body'])) {
                    $text = (string) $item['text']['body'];
                } elseif (isset($item['button']['text'])) {
                    $text = (string) $item['button']['text'];
                } elseif (isset($item['interactive']['button_reply']['title'])) {
                    $text = (string) $item['interactive']['button_reply']['title'];
                } elseif (isset($item['interactive']['list_reply']['title'])) {
                    $text = (string) $item['interactive']['list_reply']['title'];
                }
                $phone = wacr_normalize_phone('+' . preg_replace('/\D+/', '', (string) $item['from']), $default_country_code);
                if ($phone !== null && trim($text) !== '') {
                    $messages[] = array('phone' => $phone, 'text' => $text);
                }
            }
        }
    }
    return $messages;
}

/**
 * Extract an inbound message from Twilio WhatsApp webhook POST params.
 * Returns a list with zero or one item, in the same shape as Meta parsing.
 */
function wacr_parse_twilio_inbound(array $params, string $default_country_code = '34'): array
{
    $from = isset($params['From']) && is_string($params['From']) ? $params['From'] : '';
    $body = isset($params['Body']) && is_string($params['Body']) ? $params['Body'] : '';
    $from = preg_replace('/^whatsapp:/i', '', trim($from));
    $phone = $from !== '' ? wacr_normalize_phone($from, $default_country_code) : null;
    if ($phone === null || trim($body) === '') {
        return array();
    }
    return array(array('phone' => $phone, 'text' => $body));
}

function wacr_verify_meta_signature(string $raw_body, string $signature_header, string $app_secret): bool
{
    if ($app_secret === '' || $signature_header === '') {
        return false;
    }
    $expected = 'sha256=' . hash_hmac('sha256', $raw_body, $app_secret);
    return hash_equals($expected, $signature_header);
}

function wacr_verify_twilio_signature(string $url, array $params, string $signature_header, string $auth_token): bool
{
    if ($auth_token === '' || $signature_header === '' || $url === '') {
        return false;
    }
    ksort($params, SORT_STRING);
    $data = $url;
    foreach ($params as $key => $value) {
        if (is_scalar($value)) {
            $data .= (string) $key . (string) $value;
        }
    }
    $expected = base64_encode(hash_hmac('sha1', $data, $auth_token, true));
    return hash_equals($expected, $signature_header);
}

function wacr_meta_template_language(array $settings, string $language = ''): string
{
    $resolved = wacr_supported_language($language)
        ?: wacr_supported_language((string) ($settings['message_language'] ?? 'en'))
        ?: 'en';

    $specific = (string) ($settings['meta_template_language_' . $resolved] ?? '');
    if (preg_match('/^[A-Za-z]{2}(_[A-Za-z]{2})?$/', $specific)) {
        return $specific;
    }

    $legacy = (string) ($settings['meta_template_language'] ?? '');
    if (preg_match('/^[A-Za-z]{2}(_[A-Za-z]{2})?$/', $legacy)) {
        return $legacy;
    }

    $defaults = array('en' => 'en_US', 'es' => 'es_ES', 'pt' => 'pt_BR');
    return $defaults[$resolved];
}

/**
 * Canonical JSON for cart snapshots so change detection is not confused by
 * key order or int/float representation after a database round-trip.
 */
function wacr_canonical_cart_payload($items): string
{
    if (!is_array($items)) {
        return '[]';
    }

    $normalized = array();
    foreach ($items as $item) {
        if (!is_array($item) || empty($item['product_id'])) {
            continue;
        }
        $variation = array();
        if (isset($item['variation']) && is_array($item['variation'])) {
            ksort($item['variation'], SORT_STRING);
            foreach ($item['variation'] as $key => $value) {
                $variation[(string) $key] = is_scalar($value) ? (string) $value : '';
            }
        }
        $normalized[] = array(
            'product_id' => intval($item['product_id']),
            'variation_id' => intval($item['variation_id'] ?? 0),
            'quantity' => floatval($item['quantity'] ?? 1),
            'variation' => $variation,
            'name' => isset($item['name']) && is_scalar($item['name']) ? (string) $item['name'] : '',
        );
    }

    $encoded = function_exists('wp_json_encode') ? wp_json_encode($normalized) : json_encode($normalized);
    return is_string($encoded) ? $encoded : '[]';
}

/**
 * Return machine-readable configuration issue codes for the selected
 * WhatsApp provider. An empty array means the required fields are present.
 */
function wacr_provider_config_issues(array $settings): array
{
    $provider = (string) ($settings['provider'] ?? 'none');
    $issues = array();

    $blank = static function ($key) use ($settings): bool {
        return trim((string) ($settings[$key] ?? '')) === '';
    };

    if ($provider === 'meta') {
        if ($blank('meta_phone_number_id')) {
            $issues[] = 'meta_phone_number_id';
        }
        if ($blank('meta_access_token')) {
            $issues[] = 'meta_access_token';
        }
        if ($blank('meta_template_name')) {
            $issues[] = 'meta_template_name';
        }
        if ($blank('meta_app_secret')) {
            $issues[] = 'meta_app_secret';
        }
        if ($blank('meta_webhook_verify_token')) {
            $issues[] = 'meta_webhook_verify_token';
        }
        return $issues;
    }

    if ($provider === 'twilio') {
        if ($blank('twilio_account_sid')) {
            $issues[] = 'twilio_account_sid';
        }
        if ($blank('twilio_auth_token')) {
            $issues[] = 'twilio_auth_token';
        }
        if ($blank('twilio_from')) {
            $issues[] = 'twilio_from';
        }
        return $issues;
    }

    $issues[] = 'provider_not_configured';
    return $issues;
}

function wacr_base64url_encode(string $binary): string
{
    return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
}

function wacr_base64url_decode(string $value): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]*$/', $value)) {
        return null;
    }
    $standard = strtr($value, '-_', '+/');
    $remainder = strlen($standard) % 4;
    if ($remainder === 1) {
        return null;
    }
    if ($remainder > 0) {
        $standard .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode($standard, true);
    return $decoded === false ? null : $decoded;
}

function wacr_license_normalize_domain($value): string
{
    $value = strtolower(trim((string) $value));
    if ($value === '' || $value === '*') {
        return $value;
    }
    if (strpos($value, '://') !== false) {
        $host = parse_url($value, PHP_URL_HOST);
        $value = is_string($host) ? $host : $value;
    } else {
        $value = explode('/', $value)[0];
        $parsed_host = parse_url('//' . $value, PHP_URL_HOST);
        if (is_string($parsed_host) && $parsed_host !== '') {
            $value = $parsed_host;
        }
    }
    $value = rtrim(strtolower(trim($value)), '.');
    if (strpos($value, 'www.') === 0) {
        $value = substr($value, 4);
    }
    return $value;
}

function wacr_license_domain_from_url($url): string
{
    return wacr_license_normalize_domain($url);
}

function wacr_license_domain_allowed(string $current_domain, array $allowed_domains): bool
{
    $current = wacr_license_normalize_domain($current_domain);
    if ($current === '') {
        return false;
    }
    foreach ($allowed_domains as $allowed) {
        $allowed = wacr_license_normalize_domain($allowed);
        if ($allowed === '*') {
            return true;
        }
        if (strpos($allowed, '*.') === 0) {
            $base = substr($allowed, 2);
            if ($current === $base || substr($current, -strlen('.' . $base)) === '.' . $base) {
                return true;
            }
            continue;
        }
        if ($current === $allowed) {
            return true;
        }
    }
    return false;
}

function wacr_license_generate_key(array $payload, string $private_key_pem): ?string
{
    if (!function_exists('openssl_sign') || !function_exists('openssl_pkey_get_private')) {
        return null;
    }
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return null;
    }
    $payload_segment = wacr_base64url_encode($json);
    $private_key = openssl_pkey_get_private($private_key_pem);
    if ($private_key === false) {
        return null;
    }
    $signature = '';
    if (!openssl_sign($payload_segment, $signature, $private_key, OPENSSL_ALGO_SHA256)) {
        return null;
    }
    return 'WACR1.' . $payload_segment . '.' . wacr_base64url_encode($signature);
}

function wacr_license_validate_key(string $key, string $current_domain, $now = null, ?string $public_key_pem = null): array
{
    $result = array('valid' => false, 'status' => 'invalid_format', 'payload' => null);
    $now = is_numeric($now) ? intval($now) : time();

    if (!function_exists('openssl_verify') || !function_exists('openssl_pkey_get_public')) {
        $result['status'] = 'openssl_missing';
        return $result;
    }

    $parts = explode('.', trim($key));
    if (count($parts) !== 3 || $parts[0] !== 'WACR1') {
        return $result;
    }

    $payload_segment = $parts[1];
    $signature = wacr_base64url_decode($parts[2]);
    $payload_json = wacr_base64url_decode($payload_segment);
    if ($signature === null || $payload_json === null) {
        return $result;
    }

    $public_key = openssl_pkey_get_public((string) $public_key_pem);
    if ($public_key === false) {
        $result['status'] = 'invalid_signature';
        return $result;
    }
    if (openssl_verify($payload_segment, $signature, $public_key, OPENSSL_ALGO_SHA256) !== 1) {
        $result['status'] = 'invalid_signature';
        return $result;
    }

    $payload = json_decode($payload_json, true);
    if (!is_array($payload)) {
        return $result;
    }
    $result['payload'] = $payload;

    if (($payload['product'] ?? '') !== 'woo-whatsapp-cart-recovery') {
        $result['status'] = 'invalid_product';
        return $result;
    }

    $domains = array();
    if (isset($payload['domains']) && is_array($payload['domains'])) {
        $domains = $payload['domains'];
    } elseif (!empty($payload['domain'])) {
        $domains = array($payload['domain']);
    }
    if (!wacr_license_domain_allowed($current_domain, $domains)) {
        $result['status'] = 'domain_mismatch';
        return $result;
    }

    $expires_at = intval($payload['expires_at'] ?? 0);
    if ($expires_at > 0 && $now > $expires_at) {
        $result['status'] = 'expired';
        return $result;
    }

    $result['valid'] = true;
    $result['status'] = 'valid';
    return $result;
}

function wacr_popup_strings(string $language): array
{
    $language = wacr_supported_language($language) ?: 'en';
    $strings = array(
        'en' => array(
            'title' => 'Save your cart',
            'body' => 'Add your email and WhatsApp number and we will remind you to finish checkout.',
            'email_label' => 'Email',
            'phone_label' => 'WhatsApp phone (with country code)',
            'submit' => 'Save cart & remind me',
            'close' => 'No thanks',
            'consent_note' => 'We will only use these details for this cart reminder.',
            'error_invalid' => 'Please enter a valid email and phone number.',
            'error_generic' => 'Could not save your cart. Please try again.',
            'success' => 'Cart saved. We will remind you before checkout closes.',
        ),
        'es' => array(
            'title' => 'Guarda tu carrito',
            'body' => 'Añade tu correo y tu WhatsApp y te recordaremos terminar la compra.',
            'email_label' => 'Correo electrónico',
            'phone_label' => 'WhatsApp (con código de país)',
            'submit' => 'Guardar y recordar',
            'close' => 'No gracias',
            'consent_note' => 'Solo usaremos estos datos para este recordatorio.',
            'error_invalid' => 'Introduce un correo y un teléfono válidos.',
            'error_generic' => 'No pudimos guardar tu carrito. Inténtalo de nuevo.',
            'success' => 'Carrito guardado. Te recordaremos antes de cerrar la compra.',
        ),
        'pt' => array(
            'title' => 'Salve seu carrinho',
            'body' => 'Adicione seu e-mail e WhatsApp e lembraremos você de finalizar a compra.',
            'email_label' => 'E-mail',
            'phone_label' => 'WhatsApp (com código do país)',
            'submit' => 'Salvar e lembrar',
            'close' => 'Não obrigado',
            'consent_note' => 'Usaremos esses dados apenas para este lembrete.',
            'error_invalid' => 'Digite um e-mail e telefone válidos.',
            'error_generic' => 'Não foi possível salvar seu carrinho. Tente novamente.',
            'success' => 'Carrinho salvo. Lembraremos você antes de fechar a compra.',
        ),
    );
    return $strings[$language];
}
