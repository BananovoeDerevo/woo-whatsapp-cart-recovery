<?php
/**
 * WordPress admin dashboard and settings for Woo WhatsApp Cart Recovery.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WACR_Admin
{
    public function init(): void
    {
        add_action('admin_menu', array($this, 'register_menu'));
        add_action('admin_post_wacr_save_settings', array($this, 'handle_save_settings'));
        add_action('admin_post_wacr_test_send', array($this, 'handle_test_send'));
        add_action('admin_post_wacr_export_csv', array($this, 'handle_export_csv'));
        add_action('admin_post_wacr_test_email', array($this, 'handle_test_email'));
        add_action('admin_post_wacr_resend_recovery', array($this, 'handle_resend_recovery'));
        add_action('admin_post_wacr_delete_recovery', array($this, 'handle_delete_recovery'));
        add_action('admin_post_wacr_activate_license', array($this, 'handle_activate_license'));
        add_action('admin_post_wacr_deactivate_license', array($this, 'handle_deactivate_license'));
    }

    public function register_menu(): void
    {
        add_submenu_page(
            'woocommerce',
            __('WhatsApp Cart Recovery', 'woo-whatsapp-cart-recovery'),
            __('Cart Recovery', 'woo-whatsapp-cart-recovery'),
            'manage_woocommerce',
            'wacr-dashboard',
            array($this, 'render_page')
        );
    }

    public function handle_save_settings(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_save_settings');

        $input = array();
        if (isset($_POST['wacr_settings']) && is_array($_POST['wacr_settings'])) {
            $input = wp_unslash($_POST['wacr_settings']);
        }

        $current = get_option('wacr_settings', array());
        if (!is_array($current)) {
            $current = array();
        }
        update_option('wacr_settings', wacr_sanitize_settings($input, $current));

        wp_safe_redirect(add_query_arg(array(
            'page' => 'wacr-dashboard',
            'wacr_saved' => '1',
        ), admin_url('admin.php')));
        exit;
    }

    public function handle_test_send(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to send a test message.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_test_send');

        $settings = wacr_get_settings();
        $raw_phone = isset($_POST['wacr_test_phone']) ? sanitize_text_field(wp_unslash($_POST['wacr_test_phone'])) : '';
        $phone = wacr_normalize_phone($raw_phone, (string) ($settings['default_country_code'] ?? '34'));

        $redirect_base = admin_url('admin.php');
        if ($phone === null) {
            wp_safe_redirect(add_query_arg(array(
                'page' => 'wacr-dashboard',
                'wacr_test' => 'error',
                'wacr_msg' => rawurlencode('Please enter a valid phone number including country code.'),
            ), $redirect_base));
            exit;
        }

        if (($settings['provider'] ?? 'none') !== 'none' && empty($settings['dry_run']) && !WACR_License::allows_live_whatsapp()) {
            wp_safe_redirect(add_query_arg(array(
                'page' => 'wacr-dashboard',
                'wacr_test' => 'error',
                'wacr_msg' => rawurlencode('Live WhatsApp sending requires an active licence key or an active trial. Activate a key above or contact @sk422 on Telegram.'),
            ), $redirect_base));
            exit;
        }

        $sender = new WACR_WhatsApp_Sender($settings);
        $result = $sender->send($phone, 'Test', home_url('/'), '');
        WACR_Plugin::log_event(
            0,
            'whatsapp',
            !empty($result['ok']) ? 'test_success' : 'test_error',
            !empty($result['ok']) ? 'Test WhatsApp send succeeded.' : (string) ($result['error'] ?? 'Unknown error'),
            (string) ($result['provider_message_id'] ?? '')
        );

        $ok = !empty($result['ok']);
        wp_safe_redirect(add_query_arg(array(
            'page' => 'wacr-dashboard',
            'wacr_test' => $ok ? 'success' : 'error',
            'wacr_msg' => rawurlencode($ok ? 'Test send accepted by the provider (or dry-run completed).' : (string) ($result['error'] ?? 'Provider rejected the test message.')),
        ), $redirect_base));
        exit;
    }

    public function handle_activate_license(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to activate a licence.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_activate_license');

        $key = isset($_POST['wacr_license_key']) ? sanitize_text_field(wp_unslash($_POST['wacr_license_key'])) : '';
        $result = WACR_License::activate($key);
        $ok = !empty($result['ok']);

        if ($ok) {
            $message = 'Licence activated for this site.';
        } elseif (($result['status'] ?? '') === 'expired') {
            $message = 'This licence key has expired. Contact @sk422 on Telegram to renew.';
        } elseif (($result['status'] ?? '') === 'domain_mismatch') {
            $message = 'This licence key was issued for a different domain. Contact @sk422 on Telegram if you moved the store.';
        } elseif (($result['status'] ?? '') === 'openssl_missing') {
            $message = 'The PHP OpenSSL extension is required to validate licence keys.';
        } else {
            $message = 'Licence key was not accepted. Check the key or contact @sk422 on Telegram.';
        }

        wp_safe_redirect(add_query_arg(array(
            'page' => 'wacr-dashboard',
            'wacr_license' => $ok ? 'success' : 'error',
            'wacr_msg' => rawurlencode($message),
        ), admin_url('admin.php')));
        exit;
    }

    public function handle_deactivate_license(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to deactivate a licence.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_deactivate_license');

        WACR_License::deactivate();

        wp_safe_redirect(add_query_arg(array(
            'page' => 'wacr-dashboard',
            'wacr_license' => 'success',
            'wacr_msg' => rawurlencode('Licence key removed from this site.'),
        ), admin_url('admin.php')));
        exit;
    }

    public function handle_test_email(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to send a test email.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_test_email');

        $email = isset($_POST['wacr_test_email']) ? sanitize_email(wp_unslash($_POST['wacr_test_email'])) : '';
        $settings = wacr_get_settings();
        $base = admin_url('admin.php');

        if ($email === '' || !is_email($email)) {
            wp_safe_redirect(add_query_arg(array(
                'page' => 'wacr-dashboard',
                'wacr_email_test' => 'error',
                'wacr_msg' => rawurlencode('Please enter a valid email address.'),
            ), $base));
            exit;
        }

        $language = wacr_resolve_language('', $settings);
        $subject = wacr_email_subject($language, (string) ($settings['email_subject'] ?? ''));
        $body = wacr_email_body($language, 'Test', home_url('/'), '', array('Test product'), '');
        $headers = array('Content-Type: text/plain; charset=UTF-8');
        $from_email = sanitize_email((string) ($settings['email_from_email'] ?? ''));
        $from_name = wacr_sanitize_text((string) ($settings['email_from_name'] ?? ''));
        if ($from_email !== '' && is_email($from_email)) {
            $headers[] = sprintf('From: %s <%s>', $from_name !== '' ? $from_name : 'Store', $from_email);
        }

        $sent = wp_mail($email, $subject, $body, $headers);
        WACR_Plugin::log_event(
            0,
            'email',
            $sent ? 'test_success' : 'test_error',
            $sent ? 'Test email accepted by WordPress mail.' : 'wp_mail() returned false for the test email.'
        );

        wp_safe_redirect(add_query_arg(array(
            'page' => 'wacr-dashboard',
            'wacr_email_test' => $sent ? 'success' : 'error',
            'wacr_msg' => rawurlencode($sent ? 'Test email sent. Check spam if it does not arrive in the inbox.' : 'wp_mail() returned false. Check your site mail/SMTP setup.'),
        ), $base));
        exit;
    }

    public function handle_resend_recovery(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to resend recoveries.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_resend_recovery');

        $id = isset($_POST['wacr_recovery_id']) ? intval($_POST['wacr_recovery_id']) : 0;
        $ok = $id > 0 && WACR_Plugin::instance()->force_resend_record($id);

        wp_safe_redirect(add_query_arg(array(
            'page' => 'wacr-dashboard',
            'wacr_action' => $ok ? 'success' : 'error',
            'wacr_msg' => rawurlencode($ok ? 'Reminder resent for the selected record.' : 'Could not resend that record. It may be converted, expired or opted out.'),
        ), admin_url('admin.php')));
        exit;
    }

    public function handle_delete_recovery(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to delete recoveries.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_delete_recovery');

        $id = isset($_POST['wacr_recovery_id']) ? intval($_POST['wacr_recovery_id']) : 0;
        $ok = $id > 0 && WACR_Plugin::instance()->delete_record($id);

        wp_safe_redirect(add_query_arg(array(
            'page' => 'wacr-dashboard',
            'wacr_action' => $ok ? 'success' : 'error',
            'wacr_msg' => rawurlencode($ok ? 'Recovery record deleted.' : 'Recovery record not found.'),
        ), admin_url('admin.php')));
        exit;
    }

    public function handle_export_csv(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to export recoveries.', 'woo-whatsapp-cart-recovery'));
        }
        check_admin_referer('wacr_export_csv');

        global $wpdb;
        $table = wacr_recoveries_table();
        $rows = $wpdb->get_results(
            "SELECT id, email, phone, first_name, locale, cart_total, currency, coupon_code, status,
                    whatsapp_sent_at, email_sent_at, converted_order_id, recovered_total, created_at, updated_at
             FROM {$table}
             ORDER BY updated_at DESC
             LIMIT 10000",
            ARRAY_A
        );
        if (!is_array($rows)) {
            $rows = array();
        }

        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="wacr-recoveries-' . gmdate('Ymd-His') . '.csv"');

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }

        $headers = array('id', 'email', 'phone', 'first_name', 'locale', 'cart_total', 'currency', 'coupon_code', 'status', 'whatsapp_sent_at', 'email_sent_at', 'converted_order_id', 'recovered_total', 'created_at', 'updated_at');
        fputcsv($out, $headers, ',', '"', '');

        foreach ($rows as $row) {
            $values = array();
            foreach ($headers as $field) {
                $value = isset($row[$field]) && is_scalar($row[$field]) ? (string) $row[$field] : '';
                // Prevent spreadsheet formula injection from customer input.
                if (preg_match('/^\s*[=+\-@|]/', $value)) {
                    $value = "'" . $value;
                }
                $values[] = $value;
            }
            fputcsv($out, $values, ',', '"', '');
        }

        fclose($out);
        exit;
    }

    public function render_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to view this page.', 'woo-whatsapp-cart-recovery'));
        }

        global $wpdb;
        $settings = wacr_get_settings();
        $recoveries = wacr_recoveries_table();
        $logs = wacr_logs_table();

        $total = intval($wpdb->get_var("SELECT COUNT(*) FROM {$recoveries}"));
        $whatsapp_sent = intval($wpdb->get_var("SELECT COUNT(*) FROM {$recoveries} WHERE whatsapp_sent_at IS NOT NULL"));
        $email_sent = intval($wpdb->get_var("SELECT COUNT(*) FROM {$recoveries} WHERE email_sent_at IS NOT NULL"));
        $converted = intval($wpdb->get_var("SELECT COUNT(*) FROM {$recoveries} WHERE status = 'converted'"));
        $recovered_revenue = floatval($wpdb->get_var("SELECT COALESCE(SUM(recovered_total), 0) FROM {$recoveries} WHERE status = 'converted'"));

        $recent = $wpdb->get_results(
            "SELECT id, email, phone, first_name, cart_total, currency, status, coupon_code, whatsapp_sent_at, email_sent_at, updated_at, last_error
             FROM {$recoveries}
             ORDER BY updated_at DESC
             LIMIT 20",
            ARRAY_A
        );
        if (!is_array($recent)) {
            $recent = array();
        }

        $recent_logs = $wpdb->get_results(
            "SELECT id, recovery_id, channel, status, message, created_at
             FROM {$logs}
             ORDER BY created_at DESC
             LIMIT 20",
            ARRAY_A
        );
        if (!is_array($recent_logs)) {
            $recent_logs = array();
        }

        $saved = isset($_GET['wacr_saved']);
        $test_status = isset($_GET['wacr_test']) ? sanitize_text_field(wp_unslash($_GET['wacr_test'])) : '';
        $email_test_status = isset($_GET['wacr_email_test']) ? sanitize_text_field(wp_unslash($_GET['wacr_email_test'])) : '';
        $action_status = isset($_GET['wacr_action']) ? sanitize_text_field(wp_unslash($_GET['wacr_action'])) : '';
        $license_status = isset($_GET['wacr_license']) ? sanitize_text_field(wp_unslash($_GET['wacr_license'])) : '';
        $test_msg = isset($_GET['wacr_msg']) ? sanitize_text_field(wp_unslash($_GET['wacr_msg'])) : '';

        $license = WACR_License::status();
        $license_labels = array(
            'active' => __('Active', 'woo-whatsapp-cart-recovery'),
            'trial' => __('Trial', 'woo-whatsapp-cart-recovery'),
            'expired' => __('Expired', 'woo-whatsapp-cart-recovery'),
            'invalid' => __('Invalid key', 'woo-whatsapp-cart-recovery'),
            'trial_expired' => __('Trial ended', 'woo-whatsapp-cart-recovery'),
            'unlicensed' => __('No licence', 'woo-whatsapp-cart-recovery'),
        );
        $license_label = $license_labels[$license['status']] ?? $license['status'];
        if ($license['status'] === 'active') {
            $license_detail = !empty($license['expires_at'])
                ? sprintf(__('Active until %s.', 'woo-whatsapp-cart-recovery'), date_i18n(get_option('date_format'), intval($license['expires_at'])))
                : __('Active lifetime licence for this domain.', 'woo-whatsapp-cart-recovery');
        } elseif ($license['status'] === 'trial') {
            $license_detail = sprintf(__('Live WhatsApp sending is unlocked for %d more day(s).', 'woo-whatsapp-cart-recovery'), intval($license['days_left'] ?? 0));
        } elseif ($license['status'] === 'expired') {
            $license_detail = __('This licence key has expired. Contact @sk422 on Telegram to renew.', 'woo-whatsapp-cart-recovery');
        } elseif ($license['status'] === 'invalid') {
            $license_detail = __('The stored key is invalid for this domain or was not signed by the seller. Paste the correct key or contact @sk422.', 'woo-whatsapp-cart-recovery');
        } else {
            $license_detail = __('Live WhatsApp sending is locked. Cart capture, dashboard and email fallback remain available for evaluation.', 'woo-whatsapp-cart-recovery');
        }

        $provider_issues = wacr_provider_config_issues($settings);
        $issue_labels = array(
            'provider_not_configured' => __('No WhatsApp provider selected (Dry run only).', 'woo-whatsapp-cart-recovery'),
            'meta_phone_number_id' => __('Meta phone number ID is missing.', 'woo-whatsapp-cart-recovery'),
            'meta_access_token' => __('Meta access token is missing.', 'woo-whatsapp-cart-recovery'),
            'meta_template_name' => __('Meta template name is missing.', 'woo-whatsapp-cart-recovery'),
            'meta_app_secret' => __('Meta App Secret is missing — inbound STOP webhook signatures cannot be verified.', 'woo-whatsapp-cart-recovery'),
            'meta_webhook_verify_token' => __('Meta webhook verify token is missing.', 'woo-whatsapp-cart-recovery'),
            'twilio_account_sid' => __('Twilio Account SID is missing.', 'woo-whatsapp-cart-recovery'),
            'twilio_auth_token' => __('Twilio Auth Token is missing.', 'woo-whatsapp-cart-recovery'),
            'twilio_from' => __('Twilio WhatsApp From number is missing.', 'woo-whatsapp-cart-recovery'),
        );
        $next_cron = wp_next_scheduled('wacr_process_due');
        $latest_error = $wpdb->get_row(
            "SELECT message, created_at FROM {$logs} WHERE status IN ('failed', 'test_error') ORDER BY created_at DESC LIMIT 1",
            ARRAY_A
        );

        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '';
        ?>
        <div class="wrap wacr-admin">
            <h1><?php esc_html_e('WhatsApp Cart Recovery', 'woo-whatsapp-cart-recovery'); ?></h1>

            <div class="notice notice-warning" style="border-left-color:#d63638;">
                <p>
                    <strong><?php esc_html_e('Premium plugin.', 'woo-whatsapp-cart-recovery'); ?></strong>
                    <?php esc_html_e('Production use requires a paid licence. To buy a licence or ask about setup, contact', 'woo-whatsapp-cart-recovery'); ?>
                    <a href="https://t.me/sk422" target="_blank" rel="noopener noreferrer"><strong>@sk422 on Telegram</strong></a>.
                </p>
            </div>

            <?php if ($saved) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'woo-whatsapp-cart-recovery'); ?></p></div>
            <?php endif; ?>

            <?php if ($test_status !== '') : ?>
                <div class="notice <?php echo $test_status === 'success' ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                    <p><?php echo esc_html($test_msg); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($email_test_status !== '') : ?>
                <div class="notice <?php echo $email_test_status === 'success' ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                    <p><?php echo esc_html($test_msg); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($action_status !== '') : ?>
                <div class="notice <?php echo $action_status === 'success' ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                    <p><?php echo esc_html($test_msg); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($license_status !== '') : ?>
                <div class="notice <?php echo $license_status === 'success' ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                    <p><?php echo esc_html($test_msg); ?></p>
                </div>
            <?php endif; ?>

            <div class="postbox" style="padding:18px;margin:16px 0;">
                <h2>
                    <?php esc_html_e('Licence access', 'woo-whatsapp-cart-recovery'); ?>
                    <span style="display:inline-block;margin-left:10px;padding:4px 10px;border-radius:999px;font-size:12px;vertical-align:middle;background:<?php echo !empty($license['live_allowed']) ? '#e5f6ef;color:#087443' : '#fef0ef;color:#b42318'; ?>;"><?php echo esc_html($license_label); ?></span>
                </h2>
                <p style="margin-top:0;">
                    <?php echo esc_html($license_detail); ?>
                    <?php esc_html_e('Domain:', 'woo-whatsapp-cart-recovery'); ?> <code><?php echo esc_html($license['domain'] ?: '—'); ?></code>
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <?php wp_nonce_field('wacr_activate_license'); ?>
                    <input type="hidden" name="action" value="wacr_activate_license">
                    <input class="large-text" type="text" name="wacr_license_key" required autocomplete="off" placeholder="WACR1....">
                    <button class="button button-primary" type="submit"><?php esc_html_e('Activate licence', 'woo-whatsapp-cart-recovery'); ?></button>
                </form>
                <?php if (!empty($settings['license_key'])) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px;">
                        <?php wp_nonce_field('wacr_deactivate_license'); ?>
                        <input type="hidden" name="action" value="wacr_deactivate_license">
                        <button class="button" type="submit"><?php esc_html_e('Remove licence key from this site', 'woo-whatsapp-cart-recovery'); ?></button>
                    </form>
                <?php endif; ?>
                <p class="description" style="margin-bottom:0;">
                    <?php esc_html_e('Buy or renew a key:', 'woo-whatsapp-cart-recovery'); ?>
                    <a href="https://t.me/sk422" target="_blank" rel="noopener noreferrer"><strong>@sk422 on Telegram</strong></a>.
                    <?php esc_html_e('Keys are issued for a specific domain (or domains agreed with the seller).', 'woo-whatsapp-cart-recovery'); ?>
                </p>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:16px 0;">
                <div class="postbox" style="padding:14px;"><strong style="font-size:24px;"><?php echo esc_html($total); ?></strong><br><?php esc_html_e('Saved carts', 'woo-whatsapp-cart-recovery'); ?></div>
                <div class="postbox" style="padding:14px;"><strong style="font-size:24px;"><?php echo esc_html($whatsapp_sent); ?></strong><br><?php esc_html_e('WhatsApp sent', 'woo-whatsapp-cart-recovery'); ?></div>
                <div class="postbox" style="padding:14px;"><strong style="font-size:24px;"><?php echo esc_html($email_sent); ?></strong><br><?php esc_html_e('Emails sent', 'woo-whatsapp-cart-recovery'); ?></div>
                <div class="postbox" style="padding:14px;"><strong style="font-size:24px;"><?php echo esc_html($converted); ?></strong><br><?php esc_html_e('Recovered orders', 'woo-whatsapp-cart-recovery'); ?></div>
                <div class="postbox" style="padding:14px;"><strong style="font-size:24px;"><?php echo esc_html(number_format_i18n($recovered_revenue, 2)); ?> <?php echo esc_html($currency); ?></strong><br><?php esc_html_e('Recovered revenue', 'woo-whatsapp-cart-recovery'); ?></div>
            </div>

            <div class="postbox" style="padding:18px;margin-bottom:16px;">
                <h2><?php esc_html_e('Diagnostics', 'woo-whatsapp-cart-recovery'); ?></h2>
                <table class="widefat striped" style="margin-bottom:12px;">
                    <tbody>
                        <tr>
                            <th style="width:220px;"><?php esc_html_e('Plugin / database', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td><?php echo esc_html(WACR_VERSION); ?> / <?php echo esc_html((string) get_option('wacr_db_version', '—')); ?></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('WordPress / WooCommerce / PHP', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <?php echo esc_html(get_bloginfo('version')); ?> /
                                <?php echo esc_html(function_exists('WC') && WC() ? WC()->version : '—'); ?> /
                                <?php echo esc_html(PHP_VERSION); ?>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Next reminder check (WP-Cron)', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <?php if ($next_cron) : ?>
                                    <?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $next_cron)); ?>
                                    (<?php echo esc_html(human_time_diff(time(), $next_cron)); ?>)
                                <?php else : ?>
                                    <span style="color:#b42318;"><?php esc_html_e('Not scheduled — check your site cron.', 'woo-whatsapp-cart-recovery'); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Provider configuration', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <?php if (!$provider_issues) : ?>
                                    <span style="color:#087443;"><?php esc_html_e('Required provider fields are present.', 'woo-whatsapp-cart-recovery'); ?></span>
                                <?php else : ?>
                                    <ul style="margin:0;padding-left:18px;color:#b42318;">
                                        <?php foreach ($provider_issues as $issue) : ?>
                                            <li><?php echo esc_html($issue_labels[$issue] ?? $issue); ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php if (!empty($settings['dry_run'])) : ?>
                                    <p style="color:#8a6d00;margin:8px 0 0;"><?php esc_html_e('Dry run is ON: WhatsApp messages are logged instead of sent externally. Email reminders can still be sent.', 'woo-whatsapp-cart-recovery'); ?></p>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Licence', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td><?php echo esc_html($license_label); ?> — <?php echo esc_html($license_detail); ?></td>
                        </tr>
                        <?php if (is_array($latest_error)) : ?>
                            <tr>
                                <th><?php esc_html_e('Latest delivery error', 'woo-whatsapp-cart-recovery'); ?></th>
                                <td><?php echo esc_html($latest_error['created_at']); ?> — <?php echo esc_html($latest_error['message']); ?></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="postbox" style="padding:18px;">
                <h2><?php esc_html_e('Delivery settings', 'woo-whatsapp-cart-recovery'); ?></h2>
                <p>
                    <?php esc_html_e('Start with Dry run enabled, send a test message, then disable Dry run. Your provider message fees (Meta/Twilio) are billed by the provider to your own account.', 'woo-whatsapp-cart-recovery'); ?>
                </p>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('wacr_save_settings'); ?>
                    <input type="hidden" name="action" value="wacr_save_settings">

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="wacr-provider"><?php esc_html_e('WhatsApp provider', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <select id="wacr-provider" name="wacr_settings[provider]">
                                    <option value="none" <?php selected($settings['provider'], 'none'); ?>><?php esc_html_e('Dry run only (no external WhatsApp send)', 'woo-whatsapp-cart-recovery'); ?></option>
                                    <option value="meta" <?php selected($settings['provider'], 'meta'); ?>><?php esc_html_e('Meta WhatsApp Cloud API', 'woo-whatsapp-cart-recovery'); ?></option>
                                    <option value="twilio" <?php selected($settings['provider'], 'twilio'); ?>><?php esc_html_e('Twilio WhatsApp', 'woo-whatsapp-cart-recovery'); ?></option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Dry run', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <label>
                                    <input type="hidden" name="wacr_settings[dry_run]" value="0">
                                    <input type="checkbox" name="wacr_settings[dry_run]" value="1" <?php checked(!empty($settings['dry_run'])); ?>>
                                    <?php esc_html_e('Log intended messages instead of sending them', 'woo-whatsapp-cart-recovery'); ?>
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-meta-phone-id"><?php esc_html_e('Meta phone number ID', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td><input id="wacr-meta-phone-id" class="regular-text" type="text" name="wacr_settings[meta_phone_number_id]" value="<?php echo esc_attr($settings['meta_phone_number_id']); ?>"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-meta-token"><?php esc_html_e('Meta access token', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td><input id="wacr-meta-token" class="regular-text" type="password" autocomplete="off" name="wacr_settings[meta_access_token]" value="<?php echo esc_attr($settings['meta_access_token']); ?>"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-meta-template"><?php esc_html_e('Meta template name / language', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <input id="wacr-meta-template" class="regular-text" type="text" name="wacr_settings[meta_template_name]" value="<?php echo esc_attr($settings['meta_template_name']); ?>">
                                <input class="small-text" type="text" name="wacr_settings[meta_template_language_en]" value="<?php echo esc_attr($settings['meta_template_language_en'] ?? 'en_US'); ?>" aria-label="<?php esc_attr_e('Meta template language (English)', 'woo-whatsapp-cart-recovery'); ?>" title="EN">
                                <input class="small-text" type="text" name="wacr_settings[meta_template_language_es]" value="<?php echo esc_attr($settings['meta_template_language_es'] ?? 'es_ES'); ?>" aria-label="<?php esc_attr_e('Meta template language (Spanish)', 'woo-whatsapp-cart-recovery'); ?>" title="ES">
                                <input class="small-text" type="text" name="wacr_settings[meta_template_language_pt]" value="<?php echo esc_attr($settings['meta_template_language_pt'] ?? 'pt_BR'); ?>" aria-label="<?php esc_attr_e('Meta template language (Portuguese)', 'woo-whatsapp-cart-recovery'); ?>" title="PT">
                                <p class="description"><?php esc_html_e('Language codes are selected automatically from the store locale (EN / ES / PT boxes above). The approved template should normally have variables for customer name and recovery link (variables: 2). If it also has a coupon variable, set variables to 3 and enable coupons.', 'woo-whatsapp-cart-recovery'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-meta-vars"><?php esc_html_e('Meta template variables', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <select id="wacr-meta-vars" name="wacr_settings[meta_template_vars]">
                                    <option value="2" <?php selected(intval($settings['meta_template_vars']), 2); ?>>2 — name, link</option>
                                    <option value="3" <?php selected(intval($settings['meta_template_vars']), 3); ?>>3 — name, link, coupon</option>
                                </select>
                                <label style="margin-left:12px;"><?php esc_html_e('API version', 'woo-whatsapp-cart-recovery'); ?>
                                    <input class="small-text" type="text" name="wacr_settings[meta_api_version]" value="<?php echo esc_attr($settings['meta_api_version']); ?>">
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('WhatsApp inbound webhook (STOP / opt-out)', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <p style="margin-top:0;"><code><?php echo esc_url(rest_url('wacr/v1/whatsapp/inbound')); ?></code></p>
                                <label><?php esc_html_e('Meta App Secret', 'woo-whatsapp-cart-recovery'); ?>
                                    <input class="regular-text" type="password" autocomplete="off" name="wacr_settings[meta_app_secret]" value="<?php echo esc_attr($settings['meta_app_secret'] ?? ''); ?>">
                                </label><br>
                                <label style="margin-top:8px;display:inline-block;"><?php esc_html_e('Meta verify token', 'woo-whatsapp-cart-recovery'); ?>
                                    <input class="regular-text" type="text" autocomplete="off" name="wacr_settings[meta_webhook_verify_token]" value="<?php echo esc_attr($settings['meta_webhook_verify_token'] ?? ''); ?>">
                                </label>
                                <p class="description">
                                    <?php esc_html_e('For Meta, subscribe this callback URL in your WhatsApp app webhook settings and use the verify token above. For Twilio, set the same URL as the inbound WhatsApp webhook. Signatures are verified with the Meta App Secret or Twilio Auth Token. STOP / UNSUBSCRIBE / BAJA replies mark the customer as opted out.', 'woo-whatsapp-cart-recovery'); ?>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-twilio-sid"><?php esc_html_e('Twilio Account SID / Auth Token', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <input id="wacr-twilio-sid" class="regular-text" type="text" name="wacr_settings[twilio_account_sid]" value="<?php echo esc_attr($settings['twilio_account_sid']); ?>">
                                <input class="regular-text" type="password" autocomplete="off" name="wacr_settings[twilio_auth_token]" value="<?php echo esc_attr($settings['twilio_auth_token']); ?>" aria-label="<?php esc_attr_e('Twilio auth token', 'woo-whatsapp-cart-recovery'); ?>">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-twilio-from"><?php esc_html_e('Twilio WhatsApp From / Content SID', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <input id="wacr-twilio-from" class="regular-text" type="text" name="wacr_settings[twilio_from]" value="<?php echo esc_attr($settings['twilio_from']); ?>" placeholder="+34...">
                                <input class="regular-text" type="text" name="wacr_settings[twilio_content_sid]" value="<?php echo esc_attr($settings['twilio_content_sid']); ?>" placeholder="HX... (optional)">
                                <p class="description"><?php esc_html_e('With a Content SID, variables 1/2/3 are name/link/coupon. Without one, the plugin sends a body message, which Twilio only accepts inside an open customer-care window.', 'woo-whatsapp-cart-recovery'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-language"><?php esc_html_e('Message language', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <select id="wacr-language" name="wacr_settings[message_language]">
                                    <option value="en" <?php selected($settings['message_language'], 'en'); ?>>English</option>
                                    <option value="es" <?php selected($settings['message_language'], 'es'); ?>>Español</option>
                                    <option value="pt" <?php selected($settings['message_language'], 'pt'); ?>>Português</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Timing', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <label><?php esc_html_e('WhatsApp after', 'woo-whatsapp-cart-recovery'); ?>
                                    <input class="small-text" type="number" min="1" name="wacr_settings[first_delay_minutes]" value="<?php echo esc_attr($settings['first_delay_minutes']); ?>">
                                    <?php esc_html_e('minutes', 'woo-whatsapp-cart-recovery'); ?>
                                </label><br>
                                <label style="margin-top:8px;display:inline-block;"><?php esc_html_e('Email fallback after', 'woo-whatsapp-cart-recovery'); ?>
                                    <input class="small-text" type="number" min="1" name="wacr_settings[second_delay_hours]" value="<?php echo esc_attr($settings['second_delay_hours']); ?>">
                                    <?php esc_html_e('hours', 'woo-whatsapp-cart-recovery'); ?>
                                </label><br>
                                <label style="margin-top:8px;display:inline-block;"><?php esc_html_e('Max delivery attempts', 'woo-whatsapp-cart-recovery'); ?>
                                    <input class="small-text" type="number" min="1" max="20" name="wacr_settings[max_attempts]" value="<?php echo esc_attr($settings['max_attempts'] ?? 5); ?>">
                                </label>
                                <p class="description"><?php esc_html_e('After this many failed attempts a record is marked failed and stops retrying automatically.', 'woo-whatsapp-cart-recovery'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Email', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <label>
                                    <input type="hidden" name="wacr_settings[email_enabled]" value="0">
                                    <input type="checkbox" name="wacr_settings[email_enabled]" value="1" <?php checked(!empty($settings['email_enabled'])); ?>>
                                    <?php esc_html_e('Send email reminder/fallback', 'woo-whatsapp-cart-recovery'); ?>
                                </label><br>
                                <label style="margin-top:8px;display:inline-block;">
                                    <input type="hidden" name="wacr_settings[email_fallback_on_failure]" value="0">
                                    <input type="checkbox" name="wacr_settings[email_fallback_on_failure]" value="1" <?php checked(!empty($settings['email_fallback_on_failure'])); ?>>
                                    <?php esc_html_e('If WhatsApp fails, email immediately instead of waiting', 'woo-whatsapp-cart-recovery'); ?>
                                </label><br>
                                <input class="regular-text" type="text" name="wacr_settings[email_from_name]" value="<?php echo esc_attr($settings['email_from_name']); ?>" placeholder="<?php esc_attr_e('From name (optional)', 'woo-whatsapp-cart-recovery'); ?>">
                                <input class="regular-text" type="email" name="wacr_settings[email_from_email]" value="<?php echo esc_attr($settings['email_from_email']); ?>" placeholder="<?php esc_attr_e('From email (optional)', 'woo-whatsapp-cart-recovery'); ?>"><br>
                                <input style="margin-top:8px;" class="regular-text" type="text" name="wacr_settings[email_subject]" value="<?php echo esc_attr($settings['email_subject']); ?>" placeholder="<?php esc_attr_e('Custom subject (optional)', 'woo-whatsapp-cart-recovery'); ?>">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Coupon', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <label>
                                    <input type="hidden" name="wacr_settings[coupon_enabled]" value="0">
                                    <input type="checkbox" name="wacr_settings[coupon_enabled]" value="1" <?php checked(!empty($settings['coupon_enabled'])); ?>>
                                    <?php esc_html_e('Create a one-time percent coupon for each recovery message', 'woo-whatsapp-cart-recovery'); ?>
                                </label><br>
                                <label style="margin-top:8px;display:inline-block;"><?php esc_html_e('Percent off', 'woo-whatsapp-cart-recovery'); ?>
                                    <input class="small-text" type="number" min="0" max="90" step="1" name="wacr_settings[coupon_percent]" value="<?php echo esc_attr($settings['coupon_percent']); ?>">
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-destination"><?php esc_html_e('Recovery link opens', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <select id="wacr-destination" name="wacr_settings[destination]">
                                    <option value="checkout" <?php selected($settings['destination'], 'checkout'); ?>><?php esc_html_e('Checkout', 'woo-whatsapp-cart-recovery'); ?></option>
                                    <option value="cart" <?php selected($settings['destination'], 'cart'); ?>><?php esc_html_e('Cart', 'woo-whatsapp-cart-recovery'); ?></option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-country"><?php esc_html_e('Default country code', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td><input id="wacr-country" class="small-text" type="text" name="wacr_settings[default_country_code]" value="<?php echo esc_attr($settings['default_country_code']); ?>"> <span class="description"><?php esc_html_e('Used only when a customer phone has no country code (for example 34 for Spain, 380 for Ukraine, 55 for Brazil).', 'woo-whatsapp-cart-recovery'); ?></span></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wacr-retention"><?php esc_html_e('Data retention', 'woo-whatsapp-cart-recovery'); ?></label></th>
                            <td>
                                <input id="wacr-retention" class="small-text" type="number" min="30" max="3650" name="wacr_settings[data_retention_days]" value="<?php echo esc_attr($settings['data_retention_days'] ?? 180); ?>">
                                <?php esc_html_e('days', 'woo-whatsapp-cart-recovery'); ?>
                                <p class="description"><?php esc_html_e('Older expired/opted-out/active records and logs are deleted. Older converted orders are anonymized (customer/cart details removed, revenue total kept). Minimum 30 days.', 'woo-whatsapp-cart-recovery'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Capture', 'woo-whatsapp-cart-recovery'); ?></th>
                            <td>
                                <label>
                                    <input type="hidden" name="wacr_settings[capture_enabled]" value="0">
                                    <input type="checkbox" name="wacr_settings[capture_enabled]" value="1" <?php checked(!empty($settings['capture_enabled'])); ?>>
                                    <?php esc_html_e('Save carts on add-to-cart and checkout fields', 'woo-whatsapp-cart-recovery'); ?>
                                </label>
                                <label style="display:block;margin-top:8px;">
                                    <input type="hidden" name="wacr_settings[capture_popup_enabled]" value="0">
                                    <input type="checkbox" name="wacr_settings[capture_popup_enabled]" value="1" <?php checked(!empty($settings['capture_popup_enabled'])); ?>>
                                    <?php esc_html_e('Show save-cart popup after add-to-cart', 'woo-whatsapp-cart-recovery'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Optional early capture: add the shortcode [wacr_remember_cart] on your cart page so customers can save their cart before checkout. The popup is skipped for logged-in customers and after checkout contact details are already known.', 'woo-whatsapp-cart-recovery'); ?></p>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button(__('Save settings', 'woo-whatsapp-cart-recovery')); ?>
                </form>

                <hr>
                <h2><?php esc_html_e('Send a test WhatsApp message', 'woo-whatsapp-cart-recovery'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <?php wp_nonce_field('wacr_test_send'); ?>
                    <input type="hidden" name="action" value="wacr_test_send">
                    <input class="regular-text" type="tel" name="wacr_test_phone" required placeholder="+34 600 000 000">
                    <button class="button button-secondary" type="submit"><?php esc_html_e('Send test', 'woo-whatsapp-cart-recovery'); ?></button>
                </form>

                <hr>
                <h2><?php esc_html_e('Send a test email', 'woo-whatsapp-cart-recovery'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <?php wp_nonce_field('wacr_test_email'); ?>
                    <input type="hidden" name="action" value="wacr_test_email">
                    <input class="regular-text" type="email" name="wacr_test_email" required placeholder="you@example.com">
                    <button class="button button-secondary" type="submit"><?php esc_html_e('Send test email', 'woo-whatsapp-cart-recovery'); ?></button>
                </form>
            </div>

            <div class="postbox" style="padding:18px;margin-top:16px;">
                <h2><?php esc_html_e('Recent recoveries', 'woo-whatsapp-cart-recovery'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:12px;">
                    <?php wp_nonce_field('wacr_export_csv'); ?>
                    <input type="hidden" name="action" value="wacr_export_csv">
                    <button class="button" type="submit"><?php esc_html_e('Export CSV', 'woo-whatsapp-cart-recovery'); ?></button>
                </form>
                <?php if (!$recent) : ?>
                    <p><?php esc_html_e('No carts saved yet. Add a product to the cart on your storefront in Dry run mode to see records here.', 'woo-whatsapp-cart-recovery'); ?></p>
                <?php else : ?>
                    <div style="overflow-x:auto;">
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Customer', 'woo-whatsapp-cart-recovery'); ?></th>
                                    <th><?php esc_html_e('Cart', 'woo-whatsapp-cart-recovery'); ?></th>
                                    <th><?php esc_html_e('Status', 'woo-whatsapp-cart-recovery'); ?></th>
                                    <th><?php esc_html_e('Coupon', 'woo-whatsapp-cart-recovery'); ?></th>
                                    <th><?php esc_html_e('WhatsApp', 'woo-whatsapp-cart-recovery'); ?></th>
                                    <th><?php esc_html_e('Email', 'woo-whatsapp-cart-recovery'); ?></th>
                                    <th><?php esc_html_e('Updated', 'woo-whatsapp-cart-recovery'); ?></th>
                                    <th><?php esc_html_e('Actions', 'woo-whatsapp-cart-recovery'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent as $row) : ?>
                                    <tr>
                                        <td>
                                            <?php echo esc_html($row['first_name']); ?><br>
                                            <small><?php echo esc_html($row['email']); ?><br><?php echo esc_html($row['phone']); ?></small>
                                        </td>
                                        <td><?php echo esc_html(number_format_i18n(floatval($row['cart_total']), 2)); ?> <?php echo esc_html($row['currency']); ?></td>
                                        <td><?php echo esc_html($row['status']); ?><?php if (!empty($row['last_error'])) : ?><br><small style="color:#b42318;"><?php echo esc_html($row['last_error']); ?></small><?php endif; ?></td>
                                        <td><?php echo esc_html($row['coupon_code']); ?></td>
                                        <td><?php echo esc_html($row['whatsapp_sent_at'] ?: '—'); ?></td>
                                        <td><?php echo esc_html($row['email_sent_at'] ?: '—'); ?></td>
                                        <td><?php echo esc_html($row['updated_at']); ?></td>
                                        <td style="white-space:nowrap;">
                                            <?php if (!in_array((string) $row['status'], array('converted', 'expired', 'opted_out'), true)) : ?>
                                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;">
                                                    <?php wp_nonce_field('wacr_resend_recovery'); ?>
                                                    <input type="hidden" name="action" value="wacr_resend_recovery">
                                                    <input type="hidden" name="wacr_recovery_id" value="<?php echo esc_attr($row['id']); ?>">
                                                    <button class="button button-small" type="submit"><?php esc_html_e('Resend now', 'woo-whatsapp-cart-recovery'); ?></button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;" onsubmit="return confirm('<?php echo esc_js(__('Delete this recovery record?', 'woo-whatsapp-cart-recovery')); ?>');">
                                                <?php wp_nonce_field('wacr_delete_recovery'); ?>
                                                <input type="hidden" name="action" value="wacr_delete_recovery">
                                                <input type="hidden" name="wacr_recovery_id" value="<?php echo esc_attr($row['id']); ?>">
                                                <button class="button button-small" type="submit"><?php esc_html_e('Delete', 'woo-whatsapp-cart-recovery'); ?></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="postbox" style="padding:18px;margin-top:16px;">
                <h2><?php esc_html_e('Recent delivery logs', 'woo-whatsapp-cart-recovery'); ?></h2>
                <?php if (!$recent_logs) : ?>
                    <p><?php esc_html_e('No delivery attempts logged yet.', 'woo-whatsapp-cart-recovery'); ?></p>
                <?php else : ?>
                    <div style="overflow-x:auto;">
                        <table class="widefat striped">
                            <thead>
                                <tr><th><?php esc_html_e('When', 'woo-whatsapp-cart-recovery'); ?></th><th><?php esc_html_e('Channel', 'woo-whatsapp-cart-recovery'); ?></th><th><?php esc_html_e('Status', 'woo-whatsapp-cart-recovery'); ?></th><th><?php esc_html_e('Message', 'woo-whatsapp-cart-recovery'); ?></th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_logs as $log) : ?>
                                    <tr>
                                        <td><?php echo esc_html($log['created_at']); ?></td>
                                        <td><?php echo esc_html($log['channel']); ?></td>
                                        <td><?php echo esc_html($log['status']); ?></td>
                                        <td><?php echo esc_html($log['message']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <p>
                    <?php esc_html_e('Licence and setup help:', 'woo-whatsapp-cart-recovery'); ?>
                    <a href="https://t.me/sk422" target="_blank" rel="noopener noreferrer">@sk422 on Telegram</a>
                </p>
            </div>
        </div>
        <?php
    }
}
