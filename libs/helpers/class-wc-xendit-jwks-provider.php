<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Loads the integration notification signature public keys from Xendit's JWKS endpoint.
 *
 * The JWKS contains EC P-384 keys without `kid`, so callers must try every returned key.
 * Keys are converted to PEM and cached in a transient; a last-known-good copy is kept in an
 * option so a temporary outage of the JWKS endpoint does not break callbacks. When neither is
 * available, an empty list is returned and verification fails closed.
 *
 * @since 8.1.0
 */
class WC_Xendit_JWKS_Provider
{
    const DEFAULT_JWKS_URL = 'https://tpi-assets.xendit.co/keys/jwk.json';

    const CACHE_TRANSIENT = 'xendit_notification_jwks';
    const LAST_GOOD_OPTION = 'xendit_notification_jwks_last_good';
    const REFRESH_LOCK_TRANSIENT = 'xendit_notification_jwks_refresh_lock';

    const CACHE_TTL = 43200; // 12 hours
    const REFRESH_LOCK_TTL = 300; // 5 minutes between network fetches when cache is not usable
    const FETCH_TIMEOUT = 5;

    /** DER prefix of a SubjectPublicKeyInfo for an uncompressed EC P-384 (secp384r1) public key. */
    const P384_SPKI_PREFIX_HEX = '3076301006072a8648ce3d020106052b81040022036200';
    const P384_COORDINATE_LENGTH = 48;

    /**
     * Get the PEM-encoded public keys used to verify integration notifications.
     *
     * @param bool $force_refresh Bypass the cached key set (e.g. after a verification failure,
     *                            to pick up rotated keys). Network fetches are throttled.
     * @return string[] PEM public keys; empty when no keys could be loaded.
     */
    public static function get_public_keys(bool $force_refresh = false): array
    {
        if (!$force_refresh) {
            $cached = self::sanitize_pem_list(get_transient(self::CACHE_TRANSIENT));
            if (!empty($cached)) {
                return $cached;
            }
        }

        if (get_transient(self::REFRESH_LOCK_TRANSIENT)) {
            WC_Xendit_PG_Logger::log('JWKS refresh throttled, using cached public keys');
            return self::get_fallback_keys();
        }
        set_transient(self::REFRESH_LOCK_TRANSIENT, 1, self::REFRESH_LOCK_TTL);

        $keys = self::fetch_public_keys();
        if (!empty($keys)) {
            set_transient(self::CACHE_TRANSIENT, $keys, self::CACHE_TTL);
            update_option(self::LAST_GOOD_OPTION, $keys, false);
            return $keys;
        }

        return self::get_fallback_keys();
    }

    /**
     * Convert an EC P-384 JWK into a PEM-encoded SubjectPublicKeyInfo.
     *
     * @param array $jwk Decoded JWK
     * @return string|null PEM string, or null if the JWK is not a usable P-384 verification key
     */
    public static function jwk_to_pem(array $jwk): ?string
    {
        if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-384') {
            return null;
        }
        if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
            return null;
        }
        if (isset($jwk['key_ops']) && (!is_array($jwk['key_ops']) || !in_array('verify', $jwk['key_ops'], true))) {
            return null;
        }
        if (!isset($jwk['x'], $jwk['y']) || !is_string($jwk['x']) || !is_string($jwk['y'])) {
            return null;
        }

        $x = self::base64url_decode($jwk['x']);
        $y = self::base64url_decode($jwk['y']);
        if ($x === null || $y === null
            || strlen($x) !== self::P384_COORDINATE_LENGTH
            || strlen($y) !== self::P384_COORDINATE_LENGTH
        ) {
            return null;
        }

        $der = hex2bin(self::P384_SPKI_PREFIX_HEX) . "\x04" . $x . $y;
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        // Rejects points that are not on the curve.
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            while (openssl_error_string() !== false);
            return null;
        }

        return $pem;
    }

    /**
     * @return string[]
     */
    private static function fetch_public_keys(): array
    {
        $url = defined('XENDIT_NOTIFICATION_JWKS_URL') ? XENDIT_NOTIFICATION_JWKS_URL : self::DEFAULT_JWKS_URL;

        $response = wp_remote_get($url, array('timeout' => self::FETCH_TIMEOUT));
        if (is_wp_error($response)) {
            WC_Xendit_PG_Logger::log('JWKS fetch failed: ' . $response->get_error_message());
            return array();
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            WC_Xendit_PG_Logger::log('JWKS fetch failed: unexpected HTTP status ' . $status);
            return array();
        }

        $jwks = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($jwks) || empty($jwks['keys']) || !is_array($jwks['keys'])) {
            WC_Xendit_PG_Logger::log('JWKS fetch failed: malformed key set');
            return array();
        }

        $keys = array();
        foreach ($jwks['keys'] as $jwk) {
            $pem = is_array($jwk) ? self::jwk_to_pem($jwk) : null;
            if ($pem !== null) {
                $keys[] = $pem;
            }
        }

        if (empty($keys)) {
            WC_Xendit_PG_Logger::log('JWKS fetch failed: no usable EC P-384 verification keys');
            return array();
        }

        WC_Xendit_PG_Logger::log(sprintf('JWKS fetched: %d public key(s) loaded', count($keys)));
        return $keys;
    }

    /**
     * @return string[]
     */
    private static function get_fallback_keys(): array
    {
        $cached = self::sanitize_pem_list(get_transient(self::CACHE_TRANSIENT));
        if (!empty($cached)) {
            return $cached;
        }

        $last_good = self::sanitize_pem_list(get_option(self::LAST_GOOD_OPTION, array()));
        if (!empty($last_good)) {
            WC_Xendit_PG_Logger::log('Using last known good JWKS public keys');
            return $last_good;
        }

        WC_Xendit_PG_Logger::log('No JWKS public keys available');
        return array();
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    private static function sanitize_pem_list($value): array
    {
        if (!is_array($value)) {
            return array();
        }

        return array_values(array_filter($value, function ($pem) {
            return is_string($pem) && strpos($pem, '-----BEGIN PUBLIC KEY-----') !== false;
        }));
    }

    private static function base64url_decode(string $value): ?string
    {
        $b64 = strtr($value, '-_', '+/');
        $padding = strlen($b64) % 4;
        if ($padding) {
            $b64 .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($b64, true);
        return $decoded === false ? null : $decoded;
    }
}
