<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Add;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Add\AddRefusedException;
use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\AddStepProviderInterface;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Exponential\MultiKernel\System\ComposerSnapshot;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Exponential\MultiKernel\System\TablePrefixCheckerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * WordPress's part of `exponential:kernel:add wordpress`:
 *
 * 1. composer   require johnpbloch/wordpress-core (Composer only, decision 8)
 * 2. content    the instance's own wp-content (outside vendor/) with the companion in mu-plugins
 * 3. static     a web server snippet that serves WordPress's static assets (never its PHP)
 * 4. proxy      (proxy mode) PHP-FPM pool, front controller, wp-config.php, signing key file
 *
 * Planning is read only; the table prefix is checked against the database here, so a clash
 * refuses the add before anything changes. Secrets are never written into configuration: the
 * database credentials come from DATABASE_URL (same database) or the env names printed in the
 * plan, and the signing keys live in a file outside the repository, referenced by an env var.
 */
final class WordPressAddSteps implements AddStepProviderInterface
{
    /**
     * @readonly
     */
    private ComposerRunnerInterface $composer;
    /**
     * @readonly
     */
    private ?TablePrefixCheckerInterface $prefixes = null;
    /**
     * @readonly
     */
    private Filesystem $fs;
    /**
     * @var string
     */
    public const CORE_PACKAGE = 'johnpbloch/wordpress-core';

    public function __construct(ComposerRunnerInterface $composer, ?TablePrefixCheckerInterface $prefixes = null, ?Filesystem $fs = null)
    {
        $fs ??= new Filesystem();
        $this->composer = $composer;
        $this->prefixes = $prefixes;
        $this->fs = $fs;
    }

    public function supports(string $kernel): bool
    {
        return 'wordpress' === $kernel;
    }

    public function steps(AddContext $context): array
    {
        $name = $context->name;
        $project = rtrim($context->projectDir, '/');
        $core = $project . '/vendor/' . self::CORE_PACKAGE;
        $base = $project . '/wordpress/' . $name;
        $content = $base . '/wp-content';
        $prefix = (string) ($context->option('table-prefix') ?? 'wp_' . preg_replace('/[^a-z0-9]+/', '_', strtolower($name)) . '_');
        $dbMode = (string) $context->option('db-mode', 'same');
        $publicBase = rtrim((string) ($context->instance['public_base_url'] ?? '/' . $name), '/');
        $constraint = preg_match('/^\d+$/', $context->version) ? '^' . $context->version . '.0' : $context->version;

        if (!preg_match('/^[a-z0-9_]+$/', $prefix)) {
            throw new AddRefusedException(sprintf('Table prefix "%s" may only hold a-z, 0-9 and "_".', $prefix));
        }

        // Preflight: the prefix must be free (decision 6).
        $prefixPlan = ['prefix' => $prefix, 'db_mode' => $dbMode];
        $dsn = self::resolveDsn((string) $context->option('db-dsn', 'env:DATABASE_URL'));
        if ('same' === $dbMode && null !== $dsn && null !== $this->prefixes) {
            $tables = $this->prefixes->tablesWithPrefix($dsn, $prefix);
            if (null === $tables) {
                $prefixPlan['check'] = 'skipped: the database could not be reached';
            } elseif ([] !== $tables && !$context->option('reconfigure')) {
                throw new AddRefusedException(sprintf('Tables with prefix "%s" exist already (%s). Choose --table-prefix, or --reconfigure to reuse them.', $prefix, implode(', ', \array_slice($tables, 0, 5))));
            } else {
                $prefixPlan['check'] = 'free';
            }
        } else {
            $prefixPlan['check'] = 'skipped: no database URL';
        }

        // What the instance entry gets. Credentials stay env references.
        $env = 'EXP_MKB_' . strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $name));
        $dbConstants = 'same' === $dbMode ? [
            'DB_NAME' => '%env(key:path:url:DATABASE_URL)%',
            'DB_USER' => '%env(key:user:url:DATABASE_URL)%',
            'DB_PASSWORD' => '%env(key:pass:url:DATABASE_URL)%',
            'DB_HOST' => '%env(key:host:url:DATABASE_URL)%:%env(key:port:url:DATABASE_URL)%',
        ] : [
            'DB_NAME' => '%env(' . $env . '_DB_NAME)%',
            'DB_USER' => '%env(' . $env . '_DB_USER)%',
            'DB_PASSWORD' => '%env(' . $env . '_DB_PASSWORD)%',
            'DB_HOST' => '%env(' . $env . '_DB_HOST)%',
        ];
        $context->instance['root'] = $context->isProxy() ? $base : $core;
        $context->instance['options'] = [
            'table_prefix' => $prefix,
            'constants' => $dbConstants + [
                'DB_CHARSET' => 'utf8mb4',
                'DB_COLLATE' => '',
                'WP_CONTENT_DIR' => $content,
                'WP_CONTENT_URL' => $publicBase . '/wp-content',
            ],
        ];

        $steps = [];

        // 1. Composer. Without the project's scripts (a DXP project runs yarn and asset builds on
        // every update); all or nothing through a snapshot of composer.json and composer.lock.
        if (!$context->option('no-composer')) {
            $composerJson = $project . '/composer.json';
            $alreadyRequired = is_file($composerJson) && isset((json_decode((string) file_get_contents($composerJson), true)['require'] ?? [])[self::CORE_PACKAGE]);
            $composer = $this->composer;
            /** @var ComposerSnapshot|null $snapshot set by the apply step, read by its rollback */
            $snapshot = null;
            $steps[] = new AddStep(
                'composer',
                sprintf('composer require %s:%s --no-scripts', self::CORE_PACKAGE, $constraint),
                ['packages' => [self::CORE_PACKAGE . ':' . $constraint], 'already_required' => $alreadyRequired],
                static function () use ($composer, $project, $constraint, &$snapshot): void {
                    $taken = ComposerSnapshot::take($project);
                    $snapshot = $taken;
                    try {
                        $composer->run($project, ['require', self::CORE_PACKAGE . ':' . $constraint, '--no-scripts']);
                    } catch (\Throwable $e) {
                        $taken->restore($composer);
                        throw $e;
                    }
                },
                $alreadyRequired ? null : static function () use ($composer, &$snapshot): void {
                    ($nullsafeVariable1 = $snapshot) ? $nullsafeVariable1->restore($composer) : null;
                },
            );
        }

        // 2. wp-content and the companion.
        $fs = $this->fs;
        $companion = \dirname(__DIR__, 2) . '/companion/mu-plugins/exp-mkb-companion.php';
        $contentExisted = is_dir($content);
        $steps[] = new AddStep(
            'content',
            sprintf('create %s (uploads, plugins, themes, mu-plugins with the companion); tables %s* in the %s database (%s)', $content, $prefix, $dbMode, $prefixPlan['check']),
            ['dir' => $content, 'companion' => $companion, 'database' => $prefixPlan],
            static function () use ($fs, $content, $companion): void {
                foreach (['uploads', 'plugins', 'themes', 'mu-plugins'] as $dir) {
                    $fs->mkdir($content . '/' . $dir);
                }
                $fs->symlink($companion, $content . '/mu-plugins/exp-mkb-companion.php');
            },
            $contentExisted ? null : static function () use ($fs, $content): void {
                $fs->remove($content);
            },
        );

        // 3. Static assets at the edge (the web server, never WordPress's PHP).
        $system = $context->systemDir();
        $staticFile = $system . '/static-assets.conf';
        $steps[] = new AddStep(
            'static',
            sprintf('write %s (Apache and nginx rules for %s/wp-includes, wp-content and wp-admin assets)', $staticFile, $publicBase),
            ['file' => $staticFile],
            static function () use ($fs, $staticFile, $publicBase, $core, $content): void {
                $fs->dumpFile($staticFile, StaticAssets::snippet((string) parse_url($publicBase, PHP_URL_PATH), $core, $content));
            },
            static function () use ($fs, $staticFile): void {
                $fs->remove($staticFile);
            },
        );

        // 4. Proxy mode: the instance's own pool and front controller.
        if ($context->isProxy()) {
            $site = $context->site;
            $socket = FpmPoolGenerator::socketPath($site, $name);
            $user = (string) ($context->option('pool-user') ?? self::owner($project));
            $keysFile = $project . '/var/multi-kernel/secrets/' . $name . '-keys.json';
            $pool = (new FpmPoolGenerator())->generate(
                FpmPoolGenerator::poolName($site, $name),
                $socket,
                $user,
                $user,
                (string) ($context->option('pool-listen-owner') ?? $user),
                [$base, $core, \dirname($companion), \dirname($keysFile), sys_get_temp_dir()],
                ['EXP_MKB_INSTANCE' => $name, 'EXP_MKB_KEYS_FILE' => $keysFile, 'EXP_MKB_USERS' => 'platform-master'],
            );
            $poolFile = $system . '/php-fpm-pool.conf';
            $context->instance['options'] += array_filter(['core' => $core, 'pool_user' => $user, 'pool_php' => $context->option('pool-php')]);
            $context->instance['transport'] = [
                'type' => 'fastcgi',
                'address' => 'unix://' . $socket,
                'script_filename' => $base . '/index.php',
                'script_name' => '/index.php',
            ];
            $context->instance['identity'] = ['mode' => 'assertion', 'keys' => '%env(json:file:' . $env . '_KEYS_FILE)%'];
            $steps[] = new AddStep(
                'proxy',
                sprintf('write %s, %s/index.php, %s/wp-config.php and the signing key file', $poolFile, $base, $base),
                ['pool' => $poolFile, 'socket' => $socket, 'pool_user' => $user, 'pool_php' => $context->option('pool-php'), 'keys_file' => $keysFile, 'env' => [$env . '_KEYS_FILE' => $keysFile]],
                static function () use ($fs, $poolFile, $pool, $base, $core, $keysFile, $prefix, $env): void {
                    $fs->dumpFile($poolFile, $pool);
                    // What wp-blog-header.php does after wp-load.php; wp-load.php would look for a
                    // wp-config.php next to core, which lives in vendor/.
                    $fs->dumpFile($base . '/index.php', "<?php\n// Generated by exponential:kernel:add (proxy mode).\ndefine('WP_USE_THEMES', true);\nrequire __DIR__ . '/wp-config.php';\nwp();\nrequire ABSPATH . WPINC . '/template-loader.php';\n");
                    $fs->dumpFile($base . '/wp-config.php', WpConfig::proxy($core, $base . '/wp-content', $prefix, $env));
                    if (!is_file($keysFile)) {
                        $fs->dumpFile($keysFile, (string) json_encode(['k' . date('Ymd') => base64_encode(random_bytes(32))]));
                        $fs->chmod($keysFile, 0640);
                    }
                },
                static function () use ($fs, $poolFile, $base): void {
                    $fs->remove([$poolFile, $base . '/index.php', $base . '/wp-config.php']);
                },
            );
        }

        return $steps;
    }

    private static function resolveDsn(string $value): ?string
    {
        if (strncmp($value, 'env:', strlen('env:')) === 0) {
            $env = $_SERVER[substr($value, 4)] ?? $_ENV[substr($value, 4)] ?? getenv((string) substr($value, 4));

            return \is_string($env) && '' !== $env ? $env : null;
        }

        return '' === $value ? null : $value;
    }

    private static function owner(string $path): string
    {
        $uid = @fileowner($path);
        if (false !== $uid && \function_exists('posix_getpwuid')) {
            $info = posix_getpwuid($uid);
            if (\is_array($info)) {
                return $info['name'];
            }
        }

        return 'www-data';
    }
}
