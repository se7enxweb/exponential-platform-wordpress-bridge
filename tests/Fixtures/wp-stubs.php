<?php
// The WordPress functions the companion calls, for its unit test.
ini_set('error_log', sys_get_temp_dir() . '/exp-mkb-companion-test.log');
$GLOBALS['stub_user_meta'] = [];
$GLOBALS['stub_transients'] = [];
function add_filter($hook, $cb, $priority = 10, $args = 1) { return true; }
function get_users($args) {
    foreach ($GLOBALS['stub_user_meta'] as $id => $meta) {
        if (($meta[$args['meta_key']] ?? null) === $args['meta_value']) { return [$id]; }
    }
    return [];
}
function get_user_by($field, $value) { return 'editor' === $value ? (object) ['ID' => 42] : false; }
function update_user_meta($id, $key, $value) { $GLOBALS['stub_user_meta'][$id][$key] = $value; return true; }
function get_transient($key) { return $GLOBALS['stub_transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['stub_transients'][$key] = $value; return true; }
$GLOBALS['stub_user_roles'] = [42 => ['subscriber']];
function wp_roles() { return (object) ['roles' => ['administrator' => [], 'editor' => [], 'subscriber' => []]]; }
class WP_User
{
    public $ID;
    public $roles;
    public function __construct($id) { $this->ID = $id; $this->roles = $GLOBALS['stub_user_roles'][$id] ?? []; }
    public function set_role($role) { $this->roles = [$role]; $GLOBALS['stub_user_roles'][$this->ID] = $this->roles; }
    public function add_role($role) { $this->roles[] = $role; $GLOBALS['stub_user_roles'][$this->ID] = $this->roles; }
}
