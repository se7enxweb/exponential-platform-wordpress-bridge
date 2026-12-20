<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Remove;

use Exponential\MultiKernel\Remove\MoveIntoBackup;
use Exponential\MultiKernel\Remove\OwnDatabase;
use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\Remove\RemoveStepProviderInterface;

/**
 * WordPress's part of `exponential:kernel:remove --purge`:
 *
 * - `--db-mode=separate`: the instance's tables (its prefix) in its own database, dumped into the
 *   backup and dropped; the bundle's own prefix step, which works on the platform's database, is
 *   left out. In the platform's database (`same`) the bundle does it.
 * - the companion must-use plugin, when the content directory is outside the project (inside, it
 *   moves with the instance's directories).
 *
 * PHP 7.4 syntax: every branch.
 */
final class WordPressRemoveSteps implements RemoveStepProviderInterface
{
    public const COMPANION = 'mu-plugins/exp-mkb-companion.php';

    public function supports(string $kernel): bool
    {
        return 'wordpress' === $kernel;
    }

    public function describe(RemoveContext $context): array
    {
        $lines = [];
        if (self::separate($context)) {
            $context->tablesHandled = true;
            $lines = OwnDatabase::describe($context, self::dsn($context), self::prefix($context), 'WordPress database');
        }
        $companion = self::outsideCompanion($context);
        if (null !== $companion) {
            $lines[] = 'companion plugin ' . $companion . ' (outside the project)';
        }

        return $lines;
    }

    public function removeSteps(RemoveContext $context): array
    {
        $steps = [];
        if (self::separate($context)) {
            $steps = OwnDatabase::steps($context, self::dsn($context), self::prefix($context), 'WordPress database');
        }
        $companion = self::outsideCompanion($context);
        if (null !== $companion) {
            $step = MoveIntoBackup::step($context, 'companion', sprintf('move the companion plugin %s into the backup (WordPress stops trusting the platform\'s assertions)', $companion), [$companion => 'companion/' . basename($companion)]);
            if (null !== $step) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    /** `--db-mode=separate` (or `config`): DB_NAME is not taken from the platform's DATABASE_URL. */
    private static function separate(RemoveContext $context): bool
    {
        $name = (string) ($context->instance['options']['constants']['DB_NAME'] ?? '');

        return '' !== $name && false === strpos($name, 'DATABASE_URL');
    }

    private static function prefix(RemoveContext $context): string
    {
        return (string) ($context->instance['options']['table_prefix'] ?? 'wp_');
    }

    private static function dsn(RemoveContext $context): ?string
    {
        $c = (array) ($context->instance['options']['constants'] ?? []);
        $name = RemoveContext::resolve((string) ($c['DB_NAME'] ?? ''));
        $host = RemoveContext::resolve((string) ($c['DB_HOST'] ?? ''));
        if (null === $name || null === $host) {
            return null;
        }
        $user = (string) RemoveContext::resolve((string) ($c['DB_USER'] ?? ''));
        $pass = (string) RemoveContext::resolve((string) ($c['DB_PASSWORD'] ?? ''));

        return sprintf('mysql://%s%s@%s/%s', rawurlencode($user), '' !== $pass ? ':' . rawurlencode($pass) : '', $host, rawurlencode($name));
    }

    private static function outsideCompanion(RemoveContext $context): ?string
    {
        $content = (string) ($context->instance['options']['constants']['WP_CONTENT_DIR'] ?? '');
        if ('' === $content) {
            $content = $context->root() . '/wp-content';
        }
        $file = rtrim($content, '/') . '/' . self::COMPANION;

        return is_file($file) && !$context->insideProject($file) ? $file : null;
    }
}
