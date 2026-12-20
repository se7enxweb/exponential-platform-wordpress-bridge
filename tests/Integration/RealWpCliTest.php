<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Tests\Integration;

use Exponential\MultiKernel\Run\RunContext;
use Exponential\MultiKernel\WordPress\Run\WordPressRunProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Real wp-cli through the run provider. Needs MKB_WP_CLI (the wp-cli phar) and the MKB_WP_* settings of RealWordPressTest. */
final class RealWpCliTest extends TestCase
{
    public function testOptionGetThroughGeneratedConfig(): void
    {
        if (!getenv('MKB_WP_CLI') || !getenv('MKB_WP_ROOT')) {
            self::markTestSkipped('MKB_WP_CLI or MKB_WP_ROOT is not set.');
        }
        $project = sys_get_temp_dir() . '/mkb-wpcli-' . bin2hex(random_bytes(4));
        $spec = (new WordPressRunProvider())->spec(new RunContext('blog', 'wordpress', [
            'mode' => 'in-process',
            'root' => (string) getenv('MKB_WP_ROOT'),
            'options' => [
                'wp_cli' => (string) getenv('MKB_WP_CLI'),
                'table_prefix' => (string) (getenv('MKB_WP_TABLE_PREFIX') ?: 'wp_'),
                'constants' => [
                    'DB_NAME' => (string) getenv('MKB_WP_DB_NAME'), 'DB_USER' => (string) getenv('MKB_WP_DB_USER'),
                    'DB_PASSWORD' => (string) getenv('MKB_WP_DB_PASSWORD'), 'DB_HOST' => (string) getenv('MKB_WP_DB_HOST'),
                ],
            ],
        ], $project, ['option', 'get', 'blogname', '--allow-root']));
        $process = new Process(array_merge([PHP_BINARY], $spec->script), $spec->cwd, $spec->env);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertNotSame('', trim($process->getOutput()));
        (new \Symfony\Component\Filesystem\Filesystem())->remove($project);
    }
}
