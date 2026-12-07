<?php
/**
 * Seller tool: create the EC signing keypair used for offline licence keys.
 *
 * Usage:
 *   php tools/generate-keypair.php [--private=path/to/license-private.pem] [--force]
 *
 * Keep the private key secret. It is git-ignored by default
 * (tools/license-private.pem). Paste the printed public key into
 * includes/class-wacr-license.php (self::$public_key).
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$private_path = __DIR__ . '/license-private.pem';
$force = false;
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--private=') === 0) {
        $private_path = substr($arg, strlen('--private='));
    } elseif ($arg === '--force') {
        $force = true;
    }
}

if (!function_exists('openssl_pkey_new')) {
    fwrite(STDERR, "OpenSSL extension is required. On Windows try: php -d extension=openssl ... (with the correct extension_dir for your PHP build).\n");
    exit(2);
}

if (file_exists($private_path) && !$force) {
    fwrite(STDERR, "Private key already exists at {$private_path}. Use --force to replace it (existing licence keys will stop validating).\n");
    exit(2);
}

$key = openssl_pkey_new(array(
    'private_key_type' => OPENSSL_KEYTYPE_EC,
    'curve_name' => 'prime256v1',
));
if ($key === false) {
    fwrite(STDERR, "Failed to generate EC key. Check OpenSSL configuration (OPENSSL_CONF on Windows).\n");
    exit(1);
}
if (!openssl_pkey_export($key, $private_pem)) {
    fwrite(STDERR, "Failed to export private key.\n");
    exit(1);
}
$details = openssl_pkey_get_details($key);
if ($details === false || empty($details['key'])) {
    fwrite(STDERR, "Failed to read public key.\n");
    exit(1);
}
if (file_put_contents($private_path, $private_pem) === false) {
    fwrite(STDERR, "Failed to write private key to {$private_path}\n");
    exit(1);
}
if (PHP_OS_FAMILY !== 'Windows') {
    @chmod($private_path, 0600);
}

echo "Private key written to: {$private_path}\n";
echo "Keep it secret and back it up securely. Never commit it.\n\n";
echo "Public key (paste into includes/class-wacr-license.php):\n";
echo $details['key'];
