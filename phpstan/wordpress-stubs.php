<?php

// Declarations of the WordPress functions and constants the bridge calls, for static analysis
// only (phpstan.neon.dist scanFiles). Never loaded at run time.

define('ABSPATH', '/');
define('WPINC', 'wp-includes');

/** @param callable $callback */
function add_filter(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    return true;
}

/** @param callable|string $callback */
function remove_action(string $hook, $callback, int $priority = 10): bool
{
    return true;
}

/** @param int|false $priority */
function remove_all_actions(string $hook, $priority = false): bool
{
    return true;
}

/** @param array<string, mixed>|string $queryVars */
function wp($queryVars = ''): void
{
}
