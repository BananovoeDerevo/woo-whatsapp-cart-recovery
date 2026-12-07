<?php
/**
 * Plugin Name: Woo WhatsApp Cart Recovery
 * Plugin URI: https://t.me/sk422
 * Description: Premium WooCommerce abandoned-cart recovery by WhatsApp (Meta Cloud API or Twilio) with email fallback, one-time coupons and recovered-revenue reporting. Production use requires a paid licence — contact @sk422 on Telegram.
 * Version: 0.5.0
 * Author: SK422
 * Author URI: https://t.me/sk422
 * License: Commercial
 * Text Domain: woo-whatsapp-cart-recovery
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * WC requires at least: 8.0
 * WC tested up to: 9.3
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('WACR_VERSION')) {
    define('WACR_VERSION', '0.5.0');
}
if (!defined('WACR_PLUGIN_FILE')) {
    define('WACR_PLUGIN_FILE', __FILE__);
}
if (!defined('WACR_PLUGIN_DIR')) {
    define('WACR_PLUGIN_DIR', plugin_dir_path(__FILE__));
}

require_once WACR_PLUGIN_DIR . 'includes/helpers.php';
require_once WACR_PLUGIN_DIR . 'includes/class-wacr-whatsapp.php';
require_once WACR_PLUGIN_DIR . 'includes/class-wacr-license.php';

class WACR_Plugin
{
    const DB_VERSION = '1.2.0';

    /** @var WACR_Plugin|null */
    private static $instance = null;

    public static function instance(): WACR_Plugin
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        register_activation_hook(WACR_PLUGIN_FILE, array(__CLASS__, 'activate'));
        register_deactivation_hook(WACR_PLUGIN_FILE, array(__CLASS__, 'deactivate'));

        add_action('init', array($this, 'maybe_create_tables'));
        add_action('init', array('WACR_License', 'ensure_state'));
        add_filter('cron_schedules', array($this, 'add_cron_interval'));
        add_action('wacr_process_due', array($this, 'process_due'));

        add_action('woocommerce_add_to_cart', array($this, 'capture_cart_from_request'), 20, 0);
        add_action('woocommerce_cart_item_removed', array($this, 'handle_cart_item_removed'), 20, 0);
        add_action('woocommerce_cart_emptied', array($this, 'handle_cart_emptied'), 20, 0);
        add_action('woocommerce_checkout_update_order_review', array($this, 'capture_from_checkout_update'), 20, 1);
        add_action('woocommerce_after_checkout_validation', array($this, 'capture_from_checkout_validation'), 20, 2);
        add_action('woocommerce_checkout_order_created', array($this, 'mark_converted_from_order'), 20, 4);

        add_action('template_redirect', array($this, 'handle_recovery_redirect'), 5);
        add_shortcode('wacr_remember_cart', array($this, 'render_remember_form'));
        add_action('admin_post_wacr_remember_cart', array($this, 'handle_remember_cart_post'));
        add_action('admin_post_nopriv_wacr_remember_cart', array($this, 'handle_remember_cart_post'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_popup_assets'));
        add_action('wp_ajax_wacr_popup_capture', array($this, 'handle_popup_capture'));
        add_action('wp_ajax_nopriv_wacr_popup_capture', array($this, 'handle_popup_capture'));
        add_action('rest_api_init', array($this, 'register_webhook_routes'));

        if (is_admin()) {
            require_once WACR_PLUGIN_DIR . 'includes/class-wacr-admin.php';
            $admin = new WACR_Admin();
            $admin->init();
        }
    }

    public static function activate(): void
    {
        self::create_tables();
        if (get_option('wacr_settings', false) === false) {
            add_option('wacr_settings', wacr_default_settings());
        }
        update_option('wacr_db_version', self::DB_VERSION);
        if (!wp_next_scheduled('wacr_process_due')) {
            wp_schedule_event(time() + 300, 'wacr_5min', 'wacr_process_due');
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('wacr_process_due');
    }

    public function maybe_create_tables(): void
    {
        if (get_option('wacr_db_version', '') !== self::DB_VERSION) {
            self::create_tables();
            update_option('wacr_db_version', self::DB_VERSION);
        }
    }

    public static function create_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $recoveries = wacr_recoveries_table();
        $logs = wacr_logs_table();

        $sql = "CREATE TABLE {$recoveries} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_key varchar(64) NOT NULL,
  email varchar(255) DEFAULT '',
  phone varchar(32) DEFAULT '',
  first_name varchar(100) DEFAULT '',
  locale varchar(10) NOT NULL DEFAULT '',
  cart_payload longtext NOT NULL,
  cart_total decimal(12,2) NOT NULL DEFAULT 0.00,
  currency varchar(10) NOT NULL DEFAULT '',
  coupon_code varchar(64) DEFAULT '',
  recovery_token varchar(64) NOT NULL,
  token_hash char(64) NOT NULL,
  token_expires_at datetime DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  whatsapp_sent_at datetime DEFAULT NULL,
  email_sent_at datetime DEFAULT NULL,
  attempts int(11) unsigned NOT NULL DEFAULT 0,
  next_attempt_at datetime DEFAULT NULL,
  converted_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  recovered_total decimal(12,2) NOT NULL DEFAULT 0.00,
  last_error text,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY session_key (session_key),
  KEY status_next (status,next_attempt_at),
  KEY email_idx (email),
  KEY phone_idx (phone),
  KEY token_hash_idx (token_hash),
  KEY updated_at_idx (updated_at)
) {$charset_collate};
CREATE TABLE {$logs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  recovery_id bigint(20) unsigned NOT NULL DEFAULT 0,
  channel varchar(30) NOT NULL DEFAULT '',
  status varchar(30) NOT NULL DEFAULT '',
  provider_message_id varchar(191) DEFAULT '',
  message text,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY recovery_id (recovery_id),
  KEY created_at (created_at)
) {$charset_collate};";

        dbDelta($sql);
    }

    public static function log_event(int $recovery_id, string $channel, string $status, string $message = '', string $provider_message_id = ''): void
    {
        global $wpdb;
        $wpdb->insert(
            wacr_logs_table(),
            array(
                'recovery_id' => $recovery_id,
                'channel' => $channel,
                'status' => $status,
                'provider_message_id' => $provider_message_id,
                'message' => $message,
                'created_at' => current_time('mysql'),
            )
        );
    }

    public function add_cron_interval(array $schedules): array
    {
        $schedules['wacr_5min'] = array(
            'interval' => 300,
            'display' => __('Every 5 minutes (WhatsApp Cart Recovery)', 'woo-whatsapp-cart-recovery'),
        );
        return $schedules;
    }

    // ---------------------------------------------------------------------
    // Capture
    // ---------------------------------------------------------------------

    private function session_key(): string
    {
        if (is_user_logged_in()) {
            return 'user-' . get_current_user_id();
        }
        if (function_exists('WC') && WC() && isset(WC()->session) && WC()->session) {
            $customer_id = WC()->session->get_customer_id();
            if (is_string($customer_id) && $customer_id !== '') {
                return 'sess-' . hash('sha256', $customer_id);
            }
        }
        return 'anon-' . hash('sha256', wp_generate_password(24, false, false));
    }

    private function cart_snapshot(): array
    {
        $items = array();
        $total = 0.0;

        if (!function_exists('WC') || !WC() || !isset(WC()->cart) || !WC()->cart) {
            return array('items' => $items, 'total' => $total);
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            if (empty($cart_item['product_id'])) {
                continue;
            }
            $product_id = intval($cart_item['product_id']);
            $variation_id = intval($cart_item['variation_id'] ?? 0);
            $quantity = floatval($cart_item['quantity'] ?? 1);
            $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
            $name = $product ? $product->get_name() : '';

            $items[] = array(
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'quantity' => $quantity,
                'variation' => isset($cart_item['variation']) && is_array($cart_item['variation']) ? $cart_item['variation'] : array(),
                'name' => $name,
            );
            $total += floatval($cart_item['line_total'] ?? 0);
        }

        return array('items' => $items, 'total' => $total);
    }

    private function find_row_by_session(string $session_key): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . wacr_recoveries_table() . ' WHERE session_key = %s LIMIT 1', $session_key),
            ARRAY_A
        );
        return is_array($row) ? $row : null;
    }

    private function find_row_by_contact(string $email, string $phone): ?array
    {
        global $wpdb;
        $table = wacr_recoveries_table();

        if ($email !== '') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE email = %s ORDER BY updated_at DESC LIMIT 1",
                    $email
                ),
                ARRAY_A
            );
            if (is_array($row)) {
                return $row;
            }
        }
        if ($phone !== '') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE phone = %s ORDER BY updated_at DESC LIMIT 1",
                    $phone
                ),
                ARRAY_A
            );
            if (is_array($row)) {
                return $row;
            }
        }
        return null;
    }

    private function find_active_by_contact(string $email, string $phone): ?array
    {
        global $wpdb;
        $table = wacr_recoveries_table();
        $statuses = array('active', 'sent_whatsapp', 'sent_email');
        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        if ($email !== '') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE email = %s AND status IN ({$placeholders}) ORDER BY updated_at DESC LIMIT 1",
                    array_merge(array($email), $statuses)
                ),
                ARRAY_A
            );
            if (is_array($row)) {
                return $row;
            }
        }
        if ($phone !== '') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE phone = %s AND status IN ({$placeholders}) ORDER BY updated_at DESC LIMIT 1",
                    array_merge(array($phone), $statuses)
                ),
                ARRAY_A
            );
            if (is_array($row)) {
                return $row;
            }
        }
        return null;
    }

    private function generate_token(): string
    {
        return wp_generate_password(32, false, false);
    }

    public function capture_cart(string $email = '', string $phone_raw = '', string $first_name = ''): ?int
    {
        $settings = wacr_get_settings();
        if (empty($settings['capture_enabled'])) {
            return null;
        }
        if (!function_exists('WC') || !WC() || !isset(WC()->cart) || !WC()->cart || WC()->cart->is_empty()) {
            return null;
        }

        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            if ($user && $user->exists()) {
                if ($email === '') {
                    $email = (string) $user->user_email;
                }
                if ($phone_raw === '') {
                    $phone_raw = (string) get_user_meta($user->ID, 'billing_phone', true);
                    if ($phone_raw === '') {
                        $phone_raw = (string) get_user_meta($user->ID, 'phone', true);
                    }
                }
                if ($first_name === '') {
                    $first_name = (string) get_user_meta($user->ID, 'billing_first_name', true);
                    if ($first_name === '') {
                        $first_name = (string) $user->first_name;
                    }
                }
            }
        }

        $email = $email !== '' ? sanitize_email($email) : '';
        $phone = $phone_raw !== '' ? wacr_normalize_phone($phone_raw, (string) ($settings['default_country_code'] ?? '34')) : null;
        $phone = $phone ?: '';
        $first_name = wacr_sanitize_text($first_name);

        $snapshot = $this->cart_snapshot();
        if (!$snapshot['items']) {
            return null;
        }

        $session_key = $this->session_key();
        $session_existing = $this->find_row_by_session($session_key);
        $contact_existing = ($email !== '' || $phone !== '')
            ? $this->find_row_by_contact($email, $phone)
            : null;
        $existing = $session_existing ?: $contact_existing;

        // Same customer returning in a new browser/session: prefer the record
        // that already has contact details, and retire the blank session row
        // created on add-to-cart so reminders are not duplicated.
        if ($contact_existing && $session_existing
            && intval($contact_existing['id']) !== intval($session_existing['id'])
            && empty($session_existing['email']) && empty($session_existing['phone'])) {
            global $wpdb;
            // Delete (rather than merely expire) so the contact record can
            // safely adopt the current session_key under the unique index.
            $wpdb->delete(
                wacr_recoveries_table(),
                array('id' => intval($session_existing['id']))
            );
            $existing = $contact_existing;
        }

        $now_db = current_time('mysql');
        $now_ts = current_timestamp();
        $token_days = max(1, intval($settings['token_days'] ?? 7));

        $data = array(
            'session_key' => $session_key,
            'email' => $email !== '' ? $email : ($existing['email'] ?? ''),
            'phone' => $phone !== '' ? $phone : ($existing['phone'] ?? ''),
            'first_name' => $first_name !== '' ? $first_name : ($existing['first_name'] ?? ''),
            'locale' => wacr_supported_language(function_exists('get_locale') ? (string) get_locale() : '') ?: ($existing['locale'] ?? ''),
            'cart_payload' => wacr_canonical_cart_payload($snapshot['items']),
            'cart_total' => $snapshot['total'],
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '',
            'updated_at' => $now_db,
        );

        if ($existing) {
            $reset_after_purchase = ($existing['status'] ?? '') === 'converted';
            $token_expired = empty($existing['token_expires_at']) || strtotime((string) $existing['token_expires_at']) <= $now_ts;

            if ($reset_after_purchase || $token_expired || empty($existing['recovery_token'])) {
                $token = $this->generate_token();
                $data['recovery_token'] = $token;
                $data['token_hash'] = hash('sha256', $token);
                $data['token_expires_at'] = date('Y-m-d H:i:s', $now_ts + $token_days * 86400);
            }

            if ($reset_after_purchase) {
                $data['status'] = 'active';
                $data['coupon_code'] = '';
                $data['whatsapp_sent_at'] = null;
                $data['email_sent_at'] = null;
                $data['attempts'] = 0;
                $data['next_attempt_at'] = null;
                $data['converted_order_id'] = 0;
                $data['recovered_total'] = 0;
                $data['last_error'] = null;
            }

            // If the customer changed the cart after a reminder was already
            // sent, treat this as a fresh abandonment so a new reminder can
            // be scheduled from the latest update time.
            $existing_payload = json_decode((string) ($existing['cart_payload'] ?? '[]'), true);
            $payload_changed = wacr_canonical_cart_payload($existing_payload) !== $data['cart_payload'];
            $contact_changed = ($email !== '' && $email !== (string) ($existing['email'] ?? ''))
                || ($phone !== '' && $phone !== (string) ($existing['phone'] ?? ''));
            $total_changed = abs(floatval($existing['cart_total'] ?? 0) - floatval($snapshot['total'])) > 0.0001;
            $reset_after_reminder = in_array((string) ($existing['status'] ?? ''), array('sent_whatsapp', 'sent_email'), true)
                && ($payload_changed || $contact_changed || $total_changed);

            if ($reset_after_reminder) {
                $data['status'] = 'active';
                $data['coupon_code'] = '';
                $data['whatsapp_sent_at'] = null;
                $data['email_sent_at'] = null;
                $data['attempts'] = 0;
                $data['next_attempt_at'] = null;
                $data['last_error'] = null;
            }

            global $wpdb;
            $wpdb->update(wacr_recoveries_table(), $data, array('id' => intval($existing['id'])));
            return intval($existing['id']);
        }

        $token = $this->generate_token();
        $data['recovery_token'] = $token;
        $data['token_hash'] = hash('sha256', $token);
        $data['token_expires_at'] = date('Y-m-d H:i:s', $now_ts + $token_days * 86400);
        $data['status'] = 'active';
        $data['created_at'] = $now_db;

        global $wpdb;
        $inserted = $wpdb->insert(wacr_recoveries_table(), $data);
        return $inserted ? intval($wpdb->insert_id) : null;
    }

    public function capture_cart_from_request(): void
    {
        $this->capture_cart();
    }

    public function handle_cart_item_removed(): void
    {
        if (function_exists('WC') && WC() && isset(WC()->cart) && WC()->cart && WC()->cart->is_empty()) {
            $this->mark_session_expired();
            return;
        }
        $this->capture_cart();
    }

    public function handle_cart_emptied(): void
    {
        $this->mark_session_expired();
    }

    private function mark_session_expired(): void
    {
        global $wpdb;
        $existing = $this->find_row_by_session($this->session_key());
        if ($existing && ($existing['status'] ?? '') !== 'converted') {
            $wpdb->update(
                wacr_recoveries_table(),
                array('status' => 'expired', 'updated_at' => current_time('mysql')),
                array('id' => intval($existing['id']))
            );
        }
    }

    public function capture_from_checkout_update($posted_data = null): void
    {
        $data = array();
        if (is_string($posted_data) && $posted_data !== '') {
            wp_parse_str($posted_data, $data);
        } elseif (is_array($posted_data)) {
            $data = $posted_data;
        }
        $this->capture_from_checkout_data($data);
    }

    public function capture_from_checkout_validation($data = null, $errors = null): void
    {
        if (is_array($data)) {
            $this->capture_from_checkout_data($data);
        }
    }

    private function capture_from_checkout_data(array $data): void
    {
        $email = '';
        $phone = '';
        $first_name = '';

        foreach (array('billing_email', 'email', 'account_email') as $key) {
            if (!empty($data[$key]) && is_string($data[$key])) {
                $email = $data[$key];
                break;
            }
        }
        foreach (array('billing_phone', 'phone', 'billing_phone_number') as $key) {
            if (!empty($data[$key]) && is_string($data[$key])) {
                $phone = $data[$key];
                break;
            }
        }
        if ($phone === '') {
            foreach ($data as $key => $value) {
                if (is_string($value) && strpos((string) $key, 'phone') !== false) {
                    $phone = $value;
                    break;
                }
            }
        }
        foreach (array('billing_first_name', 'first_name', 'shipping_first_name') as $key) {
            if (!empty($data[$key]) && is_string($data[$key])) {
                $first_name = $data[$key];
                break;
            }
        }

        $this->capture_cart($email, $phone, $first_name);
    }

    // ---------------------------------------------------------------------
    // Optional early-capture form ([wacr_remember_cart])
    // ---------------------------------------------------------------------

    public function render_remember_form($atts = null): string
    {
        $settings = wacr_get_settings();
        if (empty($settings['capture_enabled'])) {
            return '';
        }

        ob_start();
        if (isset($_GET['wacr_saved']) && function_exists('wc_get_page_id')) {
            echo '<p class="wacr-saved" style="background:#eef7ee;border:1px solid #b7ddb7;padding:10px 12px;border-radius:8px;">'
                . esc_html__('Cart saved. We will remind you before checkout closes.', 'woo-whatsapp-cart-recovery')
                . '</p>';
        }
        ?>
        <form class="wacr-remember-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="border:1px solid #dbe2ea;border-radius:12px;padding:16px;margin:16px 0;background:#fff;">
            <?php wp_nonce_field('wacr_remember_cart'); ?>
            <input type="hidden" name="action" value="wacr_remember_cart">
            <input type="hidden" name="redirect_to" value="<?php echo esc_url(function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/cart')); ?>">
            <p style="margin-top:0;"><strong><?php esc_html_e('Save this cart', 'woo-whatsapp-cart-recovery'); ?></strong><br>
            <span style="color:#637386;"><?php esc_html_e('Get a WhatsApp reminder if checkout is interrupted.', 'woo-whatsapp-cart-recovery'); ?></span></p>
            <label style="display:block;margin:10px 0;">
                <?php esc_html_e('Email', 'woo-whatsapp-cart-recovery'); ?><br>
                <input required type="email" name="wacr_email" style="width:100%;padding:10px;">
            </label>
            <label style="display:block;margin:10px 0;">
                <?php esc_html_e('WhatsApp phone (with country code)', 'woo-whatsapp-cart-recovery'); ?><br>
                <input required type="tel" name="wacr_phone" placeholder="+34 600 000 000" style="width:100%;padding:10px;">
            </label>
            <button type="submit" style="padding:10px 14px;"><?php esc_html_e('Save cart & remind me', 'woo-whatsapp-cart-recovery'); ?></button>
            <p style="font-size:12px;color:#637386;"><?php esc_html_e('Premium plugin by SK422. Help: @sk422 on Telegram.', 'woo-whatsapp-cart-recovery'); ?></p>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    public function handle_remember_cart_post(): void
    {
        check_admin_referer('wacr_remember_cart');

        $email = isset($_POST['wacr_email']) ? sanitize_email(wp_unslash($_POST['wacr_email'])) : '';
        $phone = isset($_POST['wacr_phone']) ? sanitize_text_field(wp_unslash($_POST['wacr_phone'])) : '';

        if ($this->contact_rate_limited($email, $phone)) {
            wp_die(esc_html__('Too many requests. Please try again later.', 'woo-whatsapp-cart-recovery'));
        }

        $this->capture_cart($email, $phone, '');

        $fallback = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/cart');
        $redirect = $fallback;
        if (isset($_POST['redirect_to']) && is_string($_POST['redirect_to'])) {
            $redirect = wp_validate_redirect(esc_url_raw(wp_unslash($_POST['redirect_to'])), $fallback);
        }

        wp_safe_redirect(add_query_arg('wacr_saved', '1', $redirect));
        exit;
    }

    private function contact_rate_limited(string $email, string $phone): bool
    {
        $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $digits = preg_replace('/\D+/', '', $phone);
        $rate_key = 'wacr_contact_' . substr(hash('sha256', $remote_ip . '|' . strtolower($email) . '|' . $digits), 0, 32);
        $rate_count = intval(get_transient($rate_key) ?: 0);
        if ($rate_count >= 3) {
            return true;
        }
        set_transient($rate_key, $rate_count + 1, HOUR_IN_SECONDS);
        return false;
    }

    public function enqueue_popup_assets(): void
    {
        $settings = wacr_get_settings();
        if (empty($settings['capture_enabled']) || empty($settings['capture_popup_enabled']) || is_admin() || is_user_logged_in()) {
            return;
        }

        wp_enqueue_style('wacr-popup', plugins_url('assets/wacr-popup.css', WACR_PLUGIN_FILE), array(), WACR_VERSION);
        wp_enqueue_script('wacr-popup', plugins_url('assets/wacr-popup.js', WACR_PLUGIN_FILE), array(), WACR_VERSION, true);
        wp_localize_script('wacr-popup', 'WACRPopup', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wacr_popup_capture'),
            'strings' => wacr_popup_strings(wacr_resolve_language('', $settings)),
        ));
    }

    public function handle_popup_capture(): void
    {
        if (!check_ajax_referer('wacr_popup_capture', 'nonce', false)) {
            wp_send_json_error(array('code' => 'invalid'), 403);
        }

        $settings = wacr_get_settings();
        if (empty($settings['capture_enabled']) || empty($settings['capture_popup_enabled'])) {
            wp_send_json_error(array('code' => 'generic'), 403);
        }

        $email = isset($_POST['wacr_email']) ? sanitize_email(wp_unslash($_POST['wacr_email'])) : '';
        $phone = isset($_POST['wacr_phone']) ? sanitize_text_field(wp_unslash($_POST['wacr_phone'])) : '';
        $normalized_phone = wacr_normalize_phone($phone, (string) ($settings['default_country_code'] ?? '34'));
        if ($email === '' || $normalized_phone === null) {
            wp_send_json_error(array('code' => 'invalid'), 422);
        }

        if ($this->contact_rate_limited($email, $phone)) {
            wp_send_json_error(array('code' => 'generic'), 429);
        }

        $id = $this->capture_cart($email, $phone, '');
        if (!$id) {
            wp_send_json_error(array('code' => 'generic'), 422);
        }

        wp_send_json_success(array('id' => $id));
    }

    public function register_webhook_routes(): void
    {
        register_rest_route('wacr/v1', '/whatsapp/inbound', array(
            'methods' => array('GET', 'POST'),
            'callback' => array($this, 'handle_whatsapp_webhook'),
            'permission_callback' => '__return_true',
        ));
    }

    public function handle_whatsapp_webhook($request)
    {
        $settings = wacr_get_settings();
        $method = strtoupper((string) $request->get_method());

        if ($method === 'GET') {
            $mode = (string) $request->get_param('hub.mode');
            $token = (string) $request->get_param('hub.verify_token');
            $challenge = (string) $request->get_param('hub.challenge');
            $expected_token = trim((string) ($settings['meta_webhook_verify_token'] ?? ''));
            if ($mode === 'subscribe' && $expected_token !== '' && hash_equals($expected_token, $token)) {
                status_header(200);
                echo $challenge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Meta challenge must be returned verbatim.
                exit;
            }
            return new WP_Error('wacr_forbidden', __('Webhook verification failed.', 'woo-whatsapp-cart-recovery'), array('status' => 403));
        }

        $provider = (string) ($settings['provider'] ?? 'none');
        $messages = array();

        if ($provider === 'meta') {
            $raw_body = (string) $request->get_body();
            $app_secret = trim((string) ($settings['meta_app_secret'] ?? ''));
            $signature = (string) $request->get_header('x_hub_signature_256');
            if (!wacr_verify_meta_signature($raw_body, $signature, $app_secret)) {
                return new WP_Error('wacr_forbidden', __('Invalid Meta webhook signature.', 'woo-whatsapp-cart-recovery'), array('status' => 403));
            }
            $payload = json_decode($raw_body, true);
            if (!is_array($payload)) {
                return new WP_Error('wacr_bad_request', __('Invalid webhook payload.', 'woo-whatsapp-cart-recovery'), array('status' => 400));
            }
            $messages = wacr_parse_meta_inbound($payload, (string) ($settings['default_country_code'] ?? '34'));
        } elseif ($provider === 'twilio') {
            $params = $request->get_params();
            if (!is_array($params)) {
                $params = array();
            }
            $signature = (string) $request->get_header('x_twilio_signature');
            $auth_token = trim((string) ($settings['twilio_auth_token'] ?? ''));
            $webhook_url = rest_url('wacr/v1/whatsapp/inbound');
            if (!wacr_verify_twilio_signature($webhook_url, $params, $signature, $auth_token)) {
                return new WP_Error('wacr_forbidden', __('Invalid Twilio webhook signature.', 'woo-whatsapp-cart-recovery'), array('status' => 403));
            }
            $messages = wacr_parse_twilio_inbound($params, (string) ($settings['default_country_code'] ?? '34'));
        } else {
            return new WP_Error('wacr_bad_request', __('A WhatsApp provider must be configured before webhooks are accepted.', 'woo-whatsapp-cart-recovery'), array('status' => 400));
        }

        $opted_out = 0;
        foreach ($messages as $message) {
            if (wacr_is_optout_text((string) ($message['text'] ?? ''))) {
                $opted_out += $this->mark_phone_opted_out((string) $message['phone']);
            }
        }

        return new WP_REST_Response(array('ok' => true, 'opted_out' => $opted_out), 200);
    }

    private function mark_phone_opted_out(string $phone): int
    {
        global $wpdb;
        $table = wacr_recoveries_table();
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                    SET status = 'opted_out', next_attempt_at = NULL, last_error = NULL, updated_at = %s
                  WHERE phone = %s AND status IN ('active', 'sent_whatsapp', 'sent_email')",
                current_time('mysql'),
                $phone
            )
        );
        if ($updated) {
            $ending = strlen($phone) >= 4 ? substr($phone, -4) : $phone;
            self::log_event(0, 'whatsapp', 'opted_out', 'Customer opted out (phone ending ' . $ending . ').');
        }
        return intval($updated ?: 0);
    }

    // ---------------------------------------------------------------------
    // Conversion and recovery link
    // ---------------------------------------------------------------------

    public function mark_converted_from_order($order_id = 0, $order = null, $available_gateways = null, $order_received = null): void
    {
        if (!$order && $order_id && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
        }
        if (!$order || !method_exists($order, 'get_billing_email')) {
            return;
        }

        $settings = wacr_get_settings();
        $email = sanitize_email((string) $order->get_billing_email());
        $phone = wacr_normalize_phone((string) $order->get_billing_phone(), (string) ($settings['default_country_code'] ?? '34')) ?: '';
        $row = $this->find_active_by_contact($email, $phone);
        if (!$row) {
            return;
        }

        global $wpdb;
        $wpdb->update(
            wacr_recoveries_table(),
            array(
                'status' => 'converted',
                'converted_order_id' => intval($order_id ?: $order->get_id()),
                'recovered_total' => floatval($order->get_total()),
                'next_attempt_at' => null,
                'last_error' => null,
                'updated_at' => current_time('mysql'),
            ),
            array('id' => intval($row['id']))
        );
        self::log_event(intval($row['id']), 'order', 'converted', 'Order completed after cart capture.');
    }

    public function handle_recovery_redirect(): void
    {
        if (empty($_GET['wacr_recover']) || !is_string($_GET['wacr_recover'])) {
            return;
        }
        if (!function_exists('WC') || !WC() || !isset(WC()->cart) || !WC()->cart) {
            return;
        }

        $token = sanitize_text_field(wp_unslash($_GET['wacr_recover']));
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . wacr_recoveries_table() . ' WHERE token_hash = %s LIMIT 1',
                hash('sha256', $token)
            ),
            ARRAY_A
        );

        $cart_url = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/cart');
        if (!is_array($row)) {
            if (function_exists('wc_add_notice')) {
                wc_add_notice(__('This recovery link is invalid. Please review your cart.', 'woo-whatsapp-cart-recovery'), 'notice');
            }
            wp_safe_redirect($cart_url);
            exit;
        }

        $now_ts = current_timestamp();
        $expires_ts = !empty($row['token_expires_at']) ? strtotime((string) $row['token_expires_at']) : 0;
        if (($row['status'] ?? '') === 'converted' || ($row['status'] ?? '') === 'expired' || ($expires_ts && $expires_ts < $now_ts)) {
            if (function_exists('wc_add_notice')) {
                wc_add_notice(__('This recovery link has expired. Your cart may still be available.', 'woo-whatsapp-cart-recovery'), 'notice');
            }
            wp_safe_redirect($cart_url);
            exit;
        }

        $items = json_decode((string) ($row['cart_payload'] ?? '[]'), true);
        if (!is_array($items)) {
            $items = array();
        }

        WC()->cart->empty_cart(false);
        $added = 0;
        foreach ($items as $item) {
            if (empty($item['product_id'])) {
                continue;
            }
            $variation = isset($item['variation']) && is_array($item['variation']) ? $item['variation'] : array();
            $result = WC()->cart->add_to_cart(
                intval($item['product_id']),
                floatval($item['quantity'] ?? 1),
                intval($item['variation_id'] ?? 0),
                $variation
            );
            if ($result) {
                $added++;
            }
        }

        if (!empty($row['coupon_code']) && method_exists(WC()->cart, 'has_discount') && !WC()->cart->has_discount((string) $row['coupon_code'])) {
            WC()->cart->apply_coupon((string) $row['coupon_code']);
        }

        if ($added === 0 && function_exists('wc_add_notice')) {
            wc_add_notice(__('Some saved items are no longer available. Please review your cart.', 'woo-whatsapp-cart-recovery'), 'notice');
        }

        $settings = wacr_get_settings();
        $destination = (($settings['destination'] ?? 'checkout') === 'cart')
            ? $cart_url
            : (function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : $cart_url);

        wp_safe_redirect($destination);
        exit;
    }

    // ---------------------------------------------------------------------
    // Scheduler
    // ---------------------------------------------------------------------

    public function process_due(): void
    {
        global $wpdb;
        $now_db = current_time('mysql');
        $table = wacr_recoveries_table();
        $this->purge_old_data(wacr_get_settings());
        $statuses = array('active', 'sent_whatsapp', 'sent_email');
        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE status IN ({$placeholders})
                   AND (email <> '' OR phone <> '')
                   AND (next_attempt_at IS NULL OR next_attempt_at <= %s)
                 ORDER BY updated_at ASC
                 LIMIT 50",
                array_merge($statuses, array($now_db))
            ),
            ARRAY_A
        );

        if (!is_array($rows)) {
            return;
        }
        $settings = wacr_get_settings();
        foreach ($rows as $row) {
            $this->process_record($row, $settings);
        }
    }

    private function purge_old_data(array $settings): void
    {
        global $wpdb;
        $days = max(30, min(3650, intval($settings['data_retention_days'] ?? 180)));
        $cutoff_db = date('Y-m-d H:i:s', current_timestamp() - $days * 86400);
        $recoveries = wacr_recoveries_table();
        $logs = wacr_logs_table();

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$recoveries}
                  WHERE updated_at < %s
                    AND status IN ('expired', 'opted_out', 'active', 'sent_whatsapp', 'sent_email')",
                $cutoff_db
            )
        );
        $anonymized = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$recoveries}
                    SET email = '', phone = '', first_name = '', locale = '', cart_payload = '[]',
                        coupon_code = '', recovery_token = '', token_hash = '', last_error = NULL
                  WHERE status = 'converted'
                    AND updated_at < %s
                    AND (email <> '' OR phone <> '' OR first_name <> '' OR cart_payload <> '[]' OR coupon_code <> '')",
                $cutoff_db
            )
        );
        $logs_deleted = $wpdb->query(
            $wpdb->prepare("DELETE FROM {$logs} WHERE created_at < %s", $cutoff_db)
        );

        $total = intval($deleted ?: 0) + intval($anonymized ?: 0) + intval($logs_deleted ?: 0);
        if ($total > 0) {
            self::log_event(
                0,
                'retention',
                'cleanup',
                sprintf(
                    'Retention cleanup: %d deleted, %d anonymized, %d logs deleted (older than %d days).',
                    intval($deleted ?: 0),
                    intval($anonymized ?: 0),
                    intval($logs_deleted ?: 0),
                    $days
                )
            );
        }
    }

    public function force_resend_record(int $id): bool
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . wacr_recoveries_table() . ' WHERE id = %d LIMIT 1', $id),
            ARRAY_A
        );
        if (!is_array($row)) {
            return false;
        }
        if (in_array((string) ($row['status'] ?? ''), array('converted', 'expired', 'opted_out'), true)) {
            return false;
        }

        $this->process_record($row, wacr_get_settings(), true);
        return true;
    }

    public function delete_record(int $id): bool
    {
        global $wpdb;
        $deleted = $wpdb->delete(wacr_recoveries_table(), array('id' => $id));
        if ($deleted) {
            self::log_event(0, 'admin', 'deleted', 'Recovery record #' . $id . ' deleted by an administrator.');
            return true;
        }
        return false;
    }

    private function process_record(array $row, array $settings, bool $force = false): void
    {
        global $wpdb;
        $table = wacr_recoveries_table();
        $now_ts = current_timestamp();
        $now_db = current_time('mysql');
        $updated_ts = !empty($row['updated_at']) ? strtotime((string) $row['updated_at']) : $now_ts;
        if ($updated_ts === false) {
            $updated_ts = $now_ts;
        }

        $record_settings = $settings;
        $record_settings['message_language'] = wacr_resolve_language((string) ($row['locale'] ?? ''), $settings);
        $record_settings['license_allows_live'] = WACR_License::allows_live_whatsapp();

        $token_days = max(1, intval($settings['token_days'] ?? 7));
        if ($updated_ts < $now_ts - $token_days * 86400) {
            $wpdb->update(
                $table,
                array('status' => 'expired', 'updated_at' => $now_db),
                array('id' => intval($row['id']))
            );
            return;
        }

        $expires_ts = !empty($row['token_expires_at']) ? strtotime((string) $row['token_expires_at']) : 0;
        if ($expires_ts && $expires_ts <= $now_ts) {
            $token = $this->generate_token();
            $row['recovery_token'] = $token;
            $row['token_hash'] = hash('sha256', $token);
            $row['token_expires_at'] = date('Y-m-d H:i:s', $now_ts + $token_days * 86400);
            $wpdb->update(
                $table,
                array(
                    'recovery_token' => $row['recovery_token'],
                    'token_hash' => $row['token_hash'],
                    'token_expires_at' => $row['token_expires_at'],
                ),
                array('id' => intval($row['id']))
            );
        }

        $due = wacr_due_stages(
            $updated_ts,
            !empty($row['whatsapp_sent_at']) ? strtotime((string) $row['whatsapp_sent_at']) : 0,
            !empty($row['email_sent_at']) ? strtotime((string) $row['email_sent_at']) : 0,
            !empty($row['next_attempt_at']) ? strtotime((string) $row['next_attempt_at']) : 0,
            $settings,
            $now_ts
        );
        if ($force) {
            $due = array(
                'whatsapp' => !empty($row['phone']),
                'email' => !empty($row['email']) && !empty($settings['email_enabled']),
            );
        }
        if (empty($due['whatsapp']) && empty($due['email'])) {
            return;
        }

        $coupon = (string) ($row['coupon_code'] ?? '');
        if (!empty($due['whatsapp']) || !empty($due['email'])) {
            $coupon = $this->ensure_coupon($row, $settings);
            $row['coupon_code'] = $coupon;
        }

        $recovery_url = wacr_recovery_url((string) ($row['recovery_token'] ?? ''));
        $failure = false;
        $error_message = '';
        $sent_this_run = false;
        $license_blocked = false;

        if (!empty($due['whatsapp'])) {
            if (!empty($row['phone'])) {
                $is_live_send = (($settings['provider'] ?? 'none') !== 'none' && empty($settings['dry_run']));
                if ($is_live_send && empty($record_settings['license_allows_live'])) {
                    $license_blocked = true;
                    $notice_key = 'wacr_license_notice_' . intval($row['id']);
                    if (!get_transient($notice_key)) {
                        self::log_event(intval($row['id']), 'license', 'license_required', 'A valid licence key or an active trial is required for live WhatsApp sending. Activate a key in WooCommerce → Cart Recovery.');
                        set_transient($notice_key, 1, DAY_IN_SECONDS);
                    }
                } else {
                $sender = new WACR_WhatsApp_Sender($record_settings);
                $result = $sender->send(
                    (string) $row['phone'],
                    (string) ($row['first_name'] ?? ''),
                    $recovery_url,
                    $coupon
                );
                self::log_event(
                    intval($row['id']),
                    'whatsapp',
                    !empty($result['ok']) ? 'sent' : 'failed',
                    !empty($result['ok']) ? 'WhatsApp reminder accepted.' : (string) ($result['error'] ?? 'Unknown provider error'),
                    (string) ($result['provider_message_id'] ?? '')
                );
                if (!empty($result['ok'])) {
                    $row['whatsapp_sent_at'] = $now_db;
                    $wpdb->update($table, array('whatsapp_sent_at' => $now_db), array('id' => intval($row['id'])));
                    $sent_this_run = true;
                } else {
                    $failure = true;
                    $error_message = (string) ($result['error'] ?? 'WhatsApp send failed.');
                }
                }
            } elseif (empty($settings['email_enabled'])) {
                $failure = true;
                $error_message = 'No WhatsApp phone number on this recovery record.';
            }
        }

        $should_email = !empty($due['email'])
            || ($failure && !empty($settings['email_enabled']) && !empty($settings['email_fallback_on_failure']) && empty($row['email_sent_at']));

        if ($should_email && !empty($settings['email_enabled']) && !empty($row['email'])) {
            $email_result = $this->send_email_reminder($row, $coupon, $record_settings, $recovery_url);
            self::log_event(
                intval($row['id']),
                'email',
                !empty($email_result['ok']) ? 'sent' : 'failed',
                !empty($email_result['ok']) ? 'Email reminder accepted by WordPress mail.' : (string) ($email_result['error'] ?? 'Email send failed.')
            );
            if (!empty($email_result['ok'])) {
                $row['email_sent_at'] = $now_db;
                $wpdb->update($table, array('email_sent_at' => $now_db), array('id' => intval($row['id'])));
                $sent_this_run = true;
            } else {
                $failure = true;
                $error_message = (string) ($email_result['error'] ?? 'Email send failed.');
            }
        }

        $status = 'active';
        if (!empty($row['email_sent_at'])) {
            $status = 'sent_email';
        } elseif (!empty($row['whatsapp_sent_at'])) {
            $status = 'sent_whatsapp';
        }

        $update = array(
            'status' => $status,
            'updated_at' => $now_db,
        );
        if ($failure) {
            // Even if the email fallback succeeded, retry WhatsApp later
            // rather than on the next 5-minute cron tick.
            $new_attempts = $sent_this_run ? 0 : intval($row['attempts'] ?? 0) + 1;
            $max_attempts = max(1, min(20, intval($settings['max_attempts'] ?? 5)));
            $update['attempts'] = $new_attempts;
            if (!$sent_this_run && $new_attempts >= $max_attempts) {
                $update['status'] = 'failed';
                $update['next_attempt_at'] = null;
            } else {
                $update['next_attempt_at'] = date('Y-m-d H:i:s', $now_ts + ($license_blocked ? 86400 : 900));
            }
            $update['last_error'] = $error_message;
        } elseif ($license_blocked) {
            $update['next_attempt_at'] = date('Y-m-d H:i:s', $now_ts + 86400);
            $update['last_error'] = 'A valid licence key or an active trial is required for live WhatsApp sending.';
        } elseif ($sent_this_run) {
            $update['attempts'] = 0;
            $update['next_attempt_at'] = null;
            $update['last_error'] = null;
        }

        $wpdb->update($table, $update, array('id' => intval($row['id'])));
    }

    private function ensure_coupon(array $row, array $settings): string
    {
        if (!empty($row['coupon_code'])) {
            return (string) $row['coupon_code'];
        }
        if (empty($settings['coupon_enabled']) || !class_exists('WC_Coupon')) {
            return '';
        }

        global $wpdb;
        $percent = max(0, min(90, floatval($settings['coupon_percent'] ?? 10)));
        if ($percent <= 0) {
            return '';
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $raw = function_exists('wp_generate_password') ? wp_generate_password(10, false, false) : bin2hex(random_bytes(5));
            $code = 'WACR-' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $raw));
            if (function_exists('wc_get_coupon_id_by_code') && wc_get_coupon_id_by_code($code)) {
                continue;
            }

            $coupon = new WC_Coupon($code);
            $coupon->set_discount_type('percent');
            $coupon->set_amount($percent);
            $coupon->set_description(__('Woo WhatsApp Cart Recovery', 'woo-whatsapp-cart-recovery'));
            $coupon->set_individual_use(true);
            $coupon->set_usage_limit(1);
            $coupon->set_usage_limit_per_user(1);
            $coupon->set_date_expires(date_create('@' . (current_timestamp() + 7 * 86400)));
            if (!empty($row['email'])) {
                $coupon->set_email_restrictions(array((string) $row['email']));
            }
            $coupon->save();

            $wpdb->update(
                wacr_recoveries_table(),
                array('coupon_code' => $code),
                array('id' => intval($row['id']))
            );
            return $code;
        }

        return '';
    }

    private function send_email_reminder(array $row, string $coupon, array $settings, string $recovery_url): array
    {
        $email = sanitize_email((string) ($row['email'] ?? ''));
        if ($email === '') {
            return array('ok' => false, 'error' => 'No email address on this recovery record.');
        }

        $language = (string) ($settings['message_language'] ?? 'en');
        $items = array();
        $payload = json_decode((string) ($row['cart_payload'] ?? '[]'), true);
        if (is_array($payload)) {
            foreach ($payload as $item) {
                if (!is_array($item) || empty($item['name'])) {
                    continue;
                }
                $qty = floatval($item['quantity'] ?? 1);
                $items[] = ($qty > 1 ? ($qty . ' × ') : '') . (string) $item['name'];
            }
        }

        $total_text = '';
        if (!empty($row['cart_total'])) {
            $total_text = number_format_i18n(floatval($row['cart_total']), 2) . ' ' . (string) ($row['currency'] ?? '');
        }

        $subject = wacr_email_subject($language, (string) ($settings['email_subject'] ?? ''));
        $body = wacr_email_body(
            $language,
            (string) ($row['first_name'] ?? ''),
            $recovery_url,
            $coupon,
            $items,
            $total_text
        );

        $headers = array('Content-Type: text/plain; charset=UTF-8');
        $from_email = sanitize_email((string) ($settings['email_from_email'] ?? ''));
        $from_name = wacr_sanitize_text((string) ($settings['email_from_name'] ?? ''));
        if ($from_email !== '' && function_exists('is_email') && is_email($from_email)) {
            $headers[] = sprintf('From: %s <%s>', $from_name !== '' ? $from_name : 'Store', $from_email);
        }

        $sent = wp_mail($email, $subject, $body, $headers);
        return array('ok' => (bool) $sent, 'error' => $sent ? '' : 'wp_mail() returned false. Check your site mail setup or install an SMTP plugin.');
    }
}

function wacr_cart_recovery_bootstrap(): void
{
    WACR_Plugin::instance();
}
add_action('plugins_loaded', 'wacr_cart_recovery_bootstrap', 20);
