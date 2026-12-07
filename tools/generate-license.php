<?php
/**
 * Seller tool: issue an offline signed licence key for Woo WhatsApp Cart Recovery.
 *
 * Examples:
 *   php tools/generate-license.php --domain=shop.example.com --customer=buyer@example.com --years=1
 *   php tools/generate-license.php --domain=shop.example.com,blog.shop.example.com --customer="Buyer Name" --lifetime
 *
 * The private key is read from --private=..., $WACR_LICENSE_PRIVATE_KEY_PATH,
 * or tools/license-private.pem (git-ignored). Never commit or share it.
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

define('ABSPATH', dirname(__DIR__) . '/');
require_once dirname(__DIR__) . '/includes/helpers.php';

$options = array(
    'domain' => '',
    'customer' => '',
    'years' => '1',
    'lifetime' => false,
    'license-id' => '',
    'private-key' => '',
);
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--lifetime') {
        $options['lifetime'] = true;
        continue;
    }
    if (strpos($arg, '--') === 0 && strpos($arg, '=') !== false) {
        list($name, $value) = explode('=', substr($arg, 2), 2);
        if (array_key_exists($name, $options)) {
            $options[$name] = $value;
        }
    }
}

$private_path = trim((string) $options['private-key']);
if ($private_path === '') {
    $env_path = getenv('WACR_LICENSE_PRIVATE_KEY_PATH');
    $private_path = is_string($env_path) && trim($env_path) !== '' ? trim($env_path) : __DIR__ . '/license-private.pem';
}

$domains = array();
foreach (explode(',', (string) $options['domain']) as $domain) {
    $normalized = wacr_license_normalize_domain($domain);
    if ($normalized !== '') {
        $domains[] = $normalized;
    }
}
if (!$domains) {
    fwrite(STDERR, "Usage: php tools/generate-license.php --domain=shop.example.com [--customer=buyer@example.com] [--years=1|--lifetime]\n");
    exit(2);
}

$private_pem = @file_get_contents($private_path);
if ($private_pem === false || trim($private_pem) === '') {
    fwrite(STDERR, "Private key not found at: {$private_path}\nRun tools/generate-keypair.php first, or pass --private=/secure/path/license-private.pem.\n");
    exit(2);
}

$now = time();
$years = max(1, intval($options['years']));
$payload = array(
    'v' => 1,
    'product' => 'woo-whatsapp-cart-recovery',
    'license_id' => trim((string) $options['license-id']) !== '' ? trim((string) $options['license-id']) : strtoupper(bin2hex(random_bytes(8))),
    'customer' => trim((string) $options['customer']),
    'domains' => $domains,
    'issued_at' => $now,
    'expires_at' => !empty($options['lifetime']) ? 0 : $now + $years * 365 * 86400,
);

$license_key = wacr_license_generate_key($payload, $private_pem);
if ($license_key === null) {
    fwrite(STDERR, "Could not generate licence key. Check the OpenSSL extension and private key (on Windows: php -d extension=openssl ... with the correct extension_dir).\n");
    exit(1);
}

echo $license_key . PHP_EOL;
