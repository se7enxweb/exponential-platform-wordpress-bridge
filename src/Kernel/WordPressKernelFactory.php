<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Kernel;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelFactoryInterface;
use Exponential\MultiKernel\Kernel\KernelMode;

/**
 * Builds in-process WordPress instances. Proxy instances are built by the bundle's proxy factory;
 * on their side the companion mu-plugin applies the signed identity.
 *
 * Instance options (exponential_multi_kernel.instances.<name>.options):
 *   table_prefix: wp_blog_
 *   constants:    { DB_NAME: ..., DB_USER: ..., DB_PASSWORD: '%env(EXP_MKB_BLOG_DB_PASSWORD)%', DB_HOST: ..., WP_HOME: ..., WP_SITEURL: ... }
 */
final class WordPressKernelFactory implements KernelFactoryInterface
{
    /**
     * @param mixed $mode
     */
    public function supports(string $kernelType, $mode, array $config): bool
    {
        return 'wordpress' === $kernelType && KernelMode::InProcess === $mode;
    }

    public function create(string $name, array $config): ForeignKernelInterface
    {
        $root = (string) ($config['root'] ?? '');
        if ('' === $root) {
            throw new \LogicException(sprintf('WordPress instance "%s" needs "root": the WordPress core directory.', $name));
        }
        $options = (array) ($config['options'] ?? []);
        $constants = (array) ($options['constants'] ?? []);
        $mount = null;
        if (!empty($config['public_base_url'])) {
            $path = rtrim((string) parse_url((string) $config['public_base_url'], PHP_URL_PATH), '/');
            $mount = '' === $path ? null : $path;
            $constants += ['WP_HOME' => rtrim((string) $config['public_base_url'], '/'), 'WP_SITEURL' => rtrim((string) $config['public_base_url'], '/')];
        }

        return new WordPressKernel($name, rtrim($root, '/'), $constants, (string) ($options['table_prefix'] ?? 'wp_' . $name . '_'), $mount);
    }
}
