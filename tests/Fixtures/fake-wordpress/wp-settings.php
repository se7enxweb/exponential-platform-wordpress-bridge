<?php
// A stand-in for WordPress's wp-settings.php: just enough of the plugin API and the request cycle
// for the bridge's unit tests. The integration test runs against real WordPress.
define('WPINC', 'wp-includes');
$GLOBALS['wp_filter'] = [];
$GLOBALS['fake_wp_booted'] = ($GLOBALS['fake_wp_booted'] ?? 0) + 1;
$GLOBALS['fake_wp_table_prefix_seen'] = $GLOBALS['table_prefix'] ?? null;

function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['wp_filter'][$hook][$priority][] = [$callback, $args]; return true; }
function apply_filters($hook, $value, ...$rest) {
    $all = $GLOBALS['wp_filter'][$hook] ?? [];
    ksort($all);
    foreach ($all as $callbacks) { foreach ($callbacks as [$cb, $n]) { $value = $cb($value, ...array_slice($rest, 0, max(0, $n - 1))); } }
    return $value;
}
function status_header($code) { apply_filters('status_header', "HTTP/1.1 $code", $code); }
function wp_redirect($location, $status = 302) { $location = apply_filters('wp_redirect', $location, $status); if (!$location) { return false; } header("Location: $location", true, $status); return true; }
function wp_die($message = '', $title = '', $args = []) { $handler = apply_filters('wp_die_handler', '_default_wp_die_handler'); call_user_func($handler, $message, $title, $args); exit; }
function url_to_postid($url) { return strpos($url, '/blog/hello') !== false ? 7 : 0; }
function wp() {
    $GLOBALS['fake_wp_request'] = $_SERVER['REQUEST_URI'];
    $GLOBALS['fake_wp_cookies'] = $_COOKIE;
    apply_filters('wp_headers', ['Content-Type' => 'text/html; charset=UTF-8', 'X-Pingback' => '']);
}
function do_action($hook, ...$args) { apply_filters($hook, null, ...$args); }
function remove_action($hook, $cb, $priority = 10) { return true; }
function remove_all_actions($hook) { unset($GLOBALS['wp_filter'][$hook]); return true; }
