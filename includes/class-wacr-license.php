<?php
/**
 * Offline signed licence keys for Woo WhatsApp Cart Recovery.
 *
 * Keys are ECDSA-signed payloads (product, domains, expiry) issued by the
 * seller. The private signing key never ships in the plugin; only the
 * public key below is embedded for verification.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WACR_License
{
    const PRODUCT = 'woo-whatsapp-cart-recovery';
    const TRIAL_DAYS = 14;

    private static $public_key = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEBJh8SudVoD8QPv+Ll2MR8skBgguC\nG3uIW4AuVcHfFs2xq+bGSVTkzkJt06UtRWbrgOicM+NCB/46aWEMBePIHw==\n-----END PUBLIC KEY-----\n";

    public static function public_key(): string
    {
        return self::$public_key;
    }

    private static function now(): int
    {
        return function_exists('current_timestamp') ? intval(current_timestamp()) : time();
    }

    private static function current_domain(): string
    {
        $url = function_exists('home_url') ? (string) home_url('/') : '';
        return wacr_license_domain_from_url($url);
    }

    private static function load_state(): array
    {
        if (!function_exists('get_option')) {
            return array();
        }
        $state = get_option('wacr_license_state', array());
        return is_array($state) ? $state : array();
    }

    private static function save_state(array $state): void
    {
        if (function_exists('update_option')) {
            update_option('wacr_license_state', $state);
        }
    }

    public static function ensure_state(): array
    {
        $state = self::load_state();
        if (empty($state['first_seen_at'])) {
            $state['first_seen_at'] = self::now();
            self::save_state($state);
        }
        return $state;
    }

    /**
     * @return array{status:string,live_allowed:bool,domain:string,expires_at:int,trial_ends_at:int,days_left:?int,payload:?array,reason:string}
     */
    public static function status(?string $public_key = null): array
    {
        $now = self::now();
        $domain = self::current_domain();
        $settings = wacr_get_settings();
        $key = trim((string) ($settings['license_key'] ?? ''));

        $base = array(
            'status' => 'unlicensed',
            'live_allowed' => false,
            'domain' => $domain,
            'expires_at' => 0,
            'trial_ends_at' => 0,
            'days_left' => null,
            'payload' => null,
            'reason' => '',
        );

        if ($key !== '') {
            $validation = wacr_license_validate_key($key, $domain, $now, $public_key ?: self::$public_key);
            $base['payload'] = is_array($validation['payload'] ?? null) ? $validation['payload'] : null;
            $base['expires_at'] = intval($validation['payload']['expires_at'] ?? 0);
            $base['reason'] = (string) ($validation['status'] ?? 'invalid');

            if (!empty($validation['valid'])) {
                $base['status'] = 'active';
                $base['live_allowed'] = true;
                if ($base['expires_at'] > 0) {
                    $base['days_left'] = max(0, (int) ceil(($base['expires_at'] - $now) / 86400));
                }
                return $base;
            }

            $base['status'] = (($validation['status'] ?? '') === 'expired') ? 'expired' : 'invalid';
            if ($base['expires_at'] > 0) {
                $base['days_left'] = 0;
            }
            return $base;
        }

        $state = self::ensure_state();
        $first_seen = intval($state['first_seen_at'] ?? $now);
        $trial_ends = $first_seen + self::TRIAL_DAYS * 86400;
        $base['trial_ends_at'] = $trial_ends;

        if ($now <= $trial_ends) {
            $base['status'] = 'trial';
            $base['live_allowed'] = true;
            $base['days_left'] = max(0, (int) ceil(($trial_ends - $now) / 86400));
            return $base;
        }

        $base['status'] = 'trial_expired';
        $base['days_left'] = 0;
        return $base;
    }

    public static function allows_live_whatsapp(?string $public_key = null): bool
    {
        $status = self::status($public_key);
        return !empty($status['live_allowed']);
    }

    public static function activate(string $key, ?string $public_key = null): array
    {
        $key = trim($key);
        $now = self::now();
        $domain = self::current_domain();
        $validation = wacr_license_validate_key($key, $domain, $now, $public_key ?: self::$public_key);

        if (empty($validation['valid'])) {
            return array('ok' => false, 'status' => (string) ($validation['status'] ?? 'invalid'));
        }

        $settings = wacr_get_settings();
        $settings['license_key'] = $key;
        if (function_exists('update_option')) {
            update_option('wacr_settings', $settings);
        }

        $state = self::ensure_state();
        $state['key_hash'] = hash('sha256', $key);
        $state['last_validated_at'] = $now;
        self::save_state($state);

        return array('ok' => true, 'status' => 'active', 'payload' => $validation['payload'] ?? null);
    }

    public static function deactivate(): void
    {
        $settings = wacr_get_settings();
        $settings['license_key'] = '';
        if (function_exists('update_option')) {
            update_option('wacr_settings', $settings);
        }

        $state = self::load_state();
        $state['key_hash'] = '';
        self::save_state($state);
    }
}
