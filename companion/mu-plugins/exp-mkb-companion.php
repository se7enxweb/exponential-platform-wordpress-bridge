<?php
/**
 * Plugin Name: Exponential Multi-Kernel companion
 * Description: Applies the identity the Exponential platform signed for this request (proxy mode). Installed by exponential:kernel:add; do not edit.
 * License: GPL-2.0-or-later
 *
 * Settings, as constants in wp-config.php or environment variables (never literal secrets in files
 * that are versioned):
 *   EXP_MKB_INSTANCE   the instance name the platform signs for (the assertion's audience)
 *   EXP_MKB_KEYS       JSON object: key id => base64 secret, current key first
 *   EXP_MKB_KEYS_FILE  path to a file with that JSON (preferred for PHP-FPM pools)
 *   EXP_MKB_USERS      platform-master (default), two-way or separate
 *   EXP_MKB_LINK_BY_LOGIN  1 to link a platform user to the WordPress user with the same login
 *
 * Works on every PHP version WordPress 6.x and 7.x supports; it has no dependency on the platform's code.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Exp_Mkb_Companion
{
    const HEADER = 'HTTP_X_EXP_KERNEL_IDENTITY';
    const TYPE = 'exp-mkb-identity+jwt';
    const MAX_TTL = 30;
    const LEEWAY = 5;
    const META = 'exp_mkb_user_id';

    /** @var array|null verified claims of this request */
    private static $claims = null;

    /** @var string|null why the assertion was refused */
    public static $error = null;

    public static function setting($name, $default = null)
    {
        if (defined($name)) {
            return constant($name);
        }
        $env = getenv($name);

        return false === $env ? $default : $env;
    }

    public static function boot()
    {
        // Strip-and-set at the edge already removed client X-Exp-* headers; anything that arrives
        // here unsigned or badly signed is ignored, never believed.
        if (empty($_SERVER[self::HEADER])) {
            return;
        }
        $token = (string) $_SERVER[self::HEADER];
        unset($_SERVER[self::HEADER]);
        try {
            self::$claims = self::verify($token);
        } catch (Exception $e) {
            self::$error = $e->getMessage();
            error_log('exp-mkb-companion: identity refused: ' . $e->getMessage());

            return;
        }
        if ('separate' !== self::setting('EXP_MKB_USERS', 'platform-master')) {
            add_filter('determine_current_user', array(__CLASS__, 'determineUser'), 30);
        }
        if (!empty(self::$claims['rid']) && !headers_sent()) {
            header('X-Request-Id: ' . preg_replace('/[^A-Za-z0-9._-]/', '', (string) self::$claims['rid']));
        }
    }

    public static function claims()
    {
        return self::$claims;
    }

    public static function determineUser($userId)
    {
        $claims = self::$claims;
        if (null === $claims || null === $claims['sub']) {
            return $userId;
        }
        $found = get_users(array('meta_key' => self::META, 'meta_value' => (string) $claims['sub'], 'number' => 1, 'fields' => 'ID'));
        if (!empty($found)) {
            return self::applyRoles((int) $found[0], $claims);
        }
        if (self::setting('EXP_MKB_LINK_BY_LOGIN') && !empty($claims['login'])) {
            $user = get_user_by('login', (string) $claims['login']);
            if ($user) {
                update_user_meta($user->ID, self::META, (string) $claims['sub']);

                return self::applyRoles((int) $user->ID, $claims);
            }
        }

        return $userId;
    }

    /**
     * MKB-R14, R17: the roles the platform asserted (the instance's role map) that exist in this
     * WordPress become the user's roles; asserted roles WordPress does not know are ignored, and
     * with none it knows the user is left as it is. EXP_MKB_APPLY_ROLES=0 turns this off.
     */
    public static function applyRoles($userId, array $claims)
    {
        if ('0' === (string) self::setting('EXP_MKB_APPLY_ROLES', '1') || !function_exists('wp_roles')) {
            return $userId;
        }
        $known = array_keys(wp_roles()->roles);
        $want = array_values(array_unique(array_intersect(isset($claims['roles']) ? (array) $claims['roles'] : array(), $known)));
        if (array() === $want) {
            return $userId;
        }
        $user = new WP_User($userId);
        $have = array_values($user->roles);
        sort($have);
        $sorted = $want;
        sort($sorted);
        if ($have !== $sorted) {
            $user->set_role(array_shift($want));
            foreach ($want as $role) {
                $user->add_role($role);
            }
        }

        return $userId;
    }

    /** @return array the claims */
    public static function verify($token)
    {
        $parts = explode('.', $token);
        if (3 !== count($parts)) {
            throw new Exception('malformed');
        }
        $header = json_decode(self::b64($parts[0]), true);
        if (!is_array($header) || 'HS256' !== (isset($header['alg']) ? $header['alg'] : null) || self::TYPE !== (isset($header['typ']) ? $header['typ'] : null)) {
            throw new Exception('unsupported header');
        }
        $keys = self::keys();
        $kid = isset($header['kid']) ? (string) $header['kid'] : '';
        if (!is_array($keys) || !isset($keys[$kid])) {
            throw new Exception('unknown key id');
        }
        $secret = base64_decode((string) $keys[$kid], true);
        if (false === $secret || strlen($secret) < 32) {
            throw new Exception('bad key');
        }
        if (!hash_equals(hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true), self::b64($parts[2]))) {
            throw new Exception('bad signature');
        }
        $c = json_decode(self::b64($parts[1]), true);
        if (!is_array($c)) {
            throw new Exception('malformed claims');
        }
        if ((isset($c['aud']) ? $c['aud'] : null) !== self::setting('EXP_MKB_INSTANCE')) {
            throw new Exception('wrong audience');
        }
        $now = time();
        $iat = (int) (isset($c['iat']) ? $c['iat'] : 0);
        $exp = (int) (isset($c['exp']) ? $c['exp'] : 0);
        if ($exp - $iat > self::MAX_TTL || $iat > $now + self::LEEWAY || $exp < $now - self::LEEWAY) {
            throw new Exception('expired');
        }
        $req = isset($c['req']) && is_array($c['req']) ? $c['req'] : array();
        $path = (string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
        $method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
        $bodyHash = rtrim(strtr(base64_encode(hash('sha256', (string) file_get_contents('php://input'), true)), '+/', '-_'), '=');
        if ((isset($req['m']) ? $req['m'] : null) !== $method || (isset($req['p']) ? $req['p'] : null) !== $path || !hash_equals((string) (isset($req['bh']) ? $req['bh'] : ''), $bodyHash)) {
            throw new Exception('bound to another request');
        }
        $nonce = isset($c['nonce']) ? (string) $c['nonce'] : '';
        if ('' === $nonce || !self::rememberNonce($nonce, $exp + self::LEEWAY - $now)) {
            throw new Exception('replayed');
        }

        return $c;
    }

    /**
     * Key id => base64 secret, from EXP_MKB_KEYS (JSON) or EXP_MKB_KEYS_FILE (a JSON file readable
     * only by the pool user). The file form keeps the secret out of the environment and avoids
     * PHP-FPM's ini parser, which strips the double quotes of a JSON value in env[].
     */
    private static function keys()
    {
        $file = self::setting('EXP_MKB_KEYS_FILE');
        $json = (null !== $file && is_readable((string) $file)) ? (string) file_get_contents((string) $file) : (string) self::setting('EXP_MKB_KEYS', '{}');
        $keys = json_decode($json, true);

        return is_array($keys) ? $keys : array();
    }

    private static function rememberNonce($nonce, $ttl)
    {
        $key = 'exp_mkb_n_' . md5($nonce);
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            return apcu_add($key, 1, max(1, $ttl));
        }
        if (false !== get_transient($key)) {
            return false;
        }
        set_transient($key, 1, max(1, $ttl));

        return true;
    }

    private static function b64($data)
    {
        $decoded = base64_decode(strtr((string) $data, '-_', '+/') . str_repeat('=', (4 - strlen((string) $data) % 4) % 4), true);
        if (false === $decoded) {
            throw new Exception('not base64url');
        }

        return $decoded;
    }
}

Exp_Mkb_Companion::boot();
