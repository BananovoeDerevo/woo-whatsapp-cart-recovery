<?php
/**
 * WhatsApp senders: Meta WhatsApp Cloud API and Twilio WhatsApp.
 *
 * The merchant uses their own WhatsApp account/number in both cases. The
 * plugin never charges per-contact fees on top of the provider; provider
 * message fees, if any, are billed by Meta/Twilio to the merchant.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WACR_WhatsApp_Sender
{
    /** @var array */
    private $settings;

    /** @var callable|null Returns ['code'=>int,'body'=>string,'error'=>string]. */
    private $http_post;

    /** @var array Last request description (without credentials/body secrets). */
    public $last_payload = array();

    public function __construct(array $settings, $http_post = null)
    {
        $this->settings = $settings;
        $this->http_post = $http_post;
    }

    /**
     * @return array{ok:bool,provider_message_id:string,error:string,dry_run:bool}
     */
    public function send(string $phone_digits, string $name, string $url, string $coupon = ''): array
    {
        $provider = $this->settings['provider'] ?? 'none';
        $template_vars = intval($this->settings['meta_template_vars'] ?? 2);

        if ($provider === 'none' || !empty($this->settings['dry_run'])) {
            $this->last_payload = array(
                'provider' => 'dry-run',
                'to' => $phone_digits,
                'template_vars' => $template_vars,
                'coupon_included' => $coupon !== '',
            );
            return array('ok' => true, 'provider_message_id' => 'dry-run', 'error' => '', 'dry_run' => true);
        }

        if ($provider === 'meta') {
            return $this->send_meta($phone_digits, $name, $url, $coupon, $template_vars);
        }

        if ($provider === 'twilio') {
            return $this->send_twilio($phone_digits, $name, $url, $coupon);
        }

        return $this->failure('Unsupported WhatsApp provider.');
    }

    private function send_meta(string $phone_digits, string $name, string $url, string $coupon, int $template_vars): array
    {
        $phone_number_id = trim((string) ($this->settings['meta_phone_number_id'] ?? ''));
        $access_token = trim((string) ($this->settings['meta_access_token'] ?? ''));
        $template_name = trim((string) ($this->settings['meta_template_name'] ?? 'cart_recovery'));
        $template_language = wacr_meta_template_language($this->settings, (string) ($this->settings['message_language'] ?? 'en'));
        $api_version = trim((string) ($this->settings['meta_api_version'] ?? 'v21.0'));

        if ($phone_number_id === '' || $access_token === '' || $template_name === '') {
            return $this->failure('Meta WhatsApp settings are incomplete (phone number ID, access token and template name are required).');
        }
        if ($template_vars >= 3 && $coupon === '') {
            return $this->failure('The selected Meta template expects a coupon variable, but no coupon was generated. Enable coupons or set template variables to 2.');
        }

        $parameters = array(
            array('type' => 'text', 'text' => $name !== '' ? $name : 'there'),
            array('type' => 'text', 'text' => $url),
        );
        if ($template_vars >= 3) {
            $parameters[] = array('type' => 'text', 'text' => $coupon);
        }

        $payload = array(
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $phone_digits,
            'type' => 'template',
            'template' => array(
                'name' => $template_name,
                'language' => array('code' => $template_language),
                'components' => array(
                    array('type' => 'body', 'parameters' => $parameters),
                ),
            ),
        );

        $endpoint = 'https://graph.facebook.com/' . $api_version . '/' . $phone_number_id . '/messages';
        $this->last_payload = array(
            'provider' => 'meta',
            'endpoint' => $endpoint,
            'template' => $template_name,
            'language' => $template_language,
            'to' => $phone_digits,
            'coupon_included' => $coupon !== '',
        );

        $result = $this->post_json($endpoint, $payload, array(
            'Authorization' => 'Bearer ' . $access_token,
        ));
        if (!$result['ok']) {
            return $result;
        }

        $decoded = json_decode($result['body'], true);
        $message_id = '';
        if (is_array($decoded) && isset($decoded['messages'][0]['id'])) {
            $message_id = (string) $decoded['messages'][0]['id'];
        }

        return array('ok' => true, 'provider_message_id' => $message_id, 'error' => '', 'dry_run' => false);
    }

    private function send_twilio(string $phone_digits, string $name, string $url, string $coupon = ''): array
    {
        $account_sid = trim((string) ($this->settings['twilio_account_sid'] ?? ''));
        $auth_token = trim((string) ($this->settings['twilio_auth_token'] ?? ''));
        $from = trim((string) ($this->settings['twilio_from'] ?? ''));
        $content_sid = trim((string) ($this->settings['twilio_content_sid'] ?? ''));

        if ($account_sid === '' || $auth_token === '' || $from === '') {
            return $this->failure('Twilio WhatsApp settings are incomplete (account SID, auth token and From number are required).');
        }

        $from_value = strpos($from, 'whatsapp:') === 0 ? $from : 'whatsapp:' . ltrim($from, '+');
        if (strpos($from_value, 'whatsapp:+') !== 0 && strpos($from_value, 'whatsapp:') === 0 && strpos(substr($from_value, 9), '+') !== 0) {
            // Accept values already stored with an explicit + country code.
            $from_value = 'whatsapp:+' . preg_replace('/\D+/', '', $from);
        }

        $form = array(
            'To' => 'whatsapp:+' . $phone_digits,
            'From' => $from_value,
        );

        if ($content_sid !== '') {
            $variables = array('1' => $name !== '' ? $name : 'there', '2' => $url);
            if ($coupon !== '') {
                $variables['3'] = $coupon;
            }
            $form['ContentSid'] = $content_sid;
            $form['ContentVariables'] = function_exists('wp_json_encode')
                ? wp_json_encode($variables)
                : json_encode($variables);
        } else {
            // Only valid inside Twilio's customer-care session window; outside
            // it Twilio requires an approved content template (set Content SID).
            $form['Body'] = wacr_cart_message((string) ($this->settings['message_language'] ?? 'en'), $name, $url, $coupon);
        }

        $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/' . $account_sid . '/Messages.json';
        $this->last_payload = array(
            'provider' => 'twilio',
            'endpoint' => $endpoint,
            'to' => $form['To'],
            'content_template' => $content_sid !== '',
            'coupon_included' => $coupon !== '',
        );

        $basic = base64_encode($account_sid . ':' . $auth_token);
        $result = $this->post_form($endpoint, $form, array(
            'Authorization' => 'Basic ' . $basic,
        ));
        if (!$result['ok']) {
            return $result;
        }

        $decoded = json_decode($result['body'], true);
        $message_id = is_array($decoded) && isset($decoded['sid']) ? (string) $decoded['sid'] : '';
        return array('ok' => true, 'provider_message_id' => $message_id, 'error' => '', 'dry_run' => false);
    }

    private function failure(string $message): array
    {
        return array('ok' => false, 'provider_message_id' => '', 'error' => $message, 'dry_run' => false);
    }

    private function post_json(string $url, array $payload, array $headers): array
    {
        $args = array(
            'method' => 'POST',
            'timeout' => 20,
            'headers' => array_merge(array('Content-Type' => 'application/json'), $headers),
            'body' => function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload),
        );
        return $this->interpret($this->request($url, $args));
    }

    private function post_form(string $url, array $form, array $headers): array
    {
        $args = array(
            'method' => 'POST',
            'timeout' => 20,
            'headers' => $headers,
            'body' => $form,
        );
        return $this->interpret($this->request($url, $args));
    }

    private function request(string $url, array $args): array
    {
        if (is_callable($this->http_post)) {
            $result = call_user_func($this->http_post, $url, $args);
            return is_array($result) ? $result : array('code' => 0, 'body' => '', 'error' => 'Invalid HTTP response');
        }

        if (!function_exists('wp_remote_post')) {
            return array('code' => 0, 'body' => '', 'error' => 'WordPress HTTP API is unavailable');
        }

        $response = wp_remote_post($url, $args);
        if (is_wp_error($response)) {
            return array('code' => 0, 'body' => '', 'error' => $response->get_error_message());
        }

        return array(
            'code' => intval(wp_remote_retrieve_response_code($response)),
            'body' => (string) wp_remote_retrieve_body($response),
            'error' => '',
        );
    }

    private function interpret(array $result): array
    {
        $code = intval($result['code'] ?? 0);
        $body = (string) ($result['body'] ?? '');
        $error = (string) ($result['error'] ?? '');

        if ($error !== '') {
            return $this->failure($error);
        }

        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['error']['message'])) {
            return $this->failure((string) $decoded['error']['message']);
        }
        if (is_array($decoded) && isset($decoded['message']) && $code >= 400) {
            return $this->failure((string) $decoded['message']);
        }

        if ($code < 200 || $code >= 300) {
            $message = $body !== '' ? substr(trim($body), 0, 300) : 'HTTP ' . $code;
            return $this->failure('Provider returned HTTP ' . $code . ($message !== '' ? ': ' . $message : ''));
        }

        return array('ok' => true, 'provider_message_id' => '', 'error' => '', 'dry_run' => false, 'body' => $body);
    }
}
