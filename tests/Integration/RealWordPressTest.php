<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Tests\Integration;

use Exponential\MultiKernel\Runtime\GlobalState;
use Exponential\MultiKernel\WordPress\Kernel\WordPressKernelFactory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Real WordPress 6.x and 7.x in-process. Needs an installed WordPress and its database:
 *   MKB_WP_ROOT=/path/to/wordpress-core MKB_WP_DB_NAME=... MKB_WP_DB_USER=... MKB_WP_DB_PASSWORD=...
 *   MKB_WP_DB_HOST=127.0.0.1:3306 MKB_WP_TABLE_PREFIX=wp_ MKB_WP_HOME=http://wp0.local/blog
 *   MKB_WP_EXPECT="text the front page shows" MKB_WP_MAJOR=7 (default 6)
 */
final class RealWordPressTest extends TestCase
{
    protected function setUp(): void
    {
        if (!getenv('MKB_WP_ROOT')) {
            self::markTestSkipped('MKB_WP_ROOT is not set.');
        }
    }

    private static function kernel(): \Exponential\MultiKernel\WordPress\Kernel\WordPressKernel
    {
        return (new WordPressKernelFactory())->create('blog', [
            'root' => (string) getenv('MKB_WP_ROOT'),
            'public_base_url' => (string) getenv('MKB_WP_HOME'),
            'options' => [
                'table_prefix' => (string) (getenv('MKB_WP_TABLE_PREFIX') ?: 'wp_'),
                'constants' => [
                    'DB_NAME' => (string) getenv('MKB_WP_DB_NAME'),
                    'DB_USER' => (string) getenv('MKB_WP_DB_USER'),
                    'DB_PASSWORD' => (string) getenv('MKB_WP_DB_PASSWORD'),
                    'DB_HOST' => (string) getenv('MKB_WP_DB_HOST'),
                    'DB_CHARSET' => 'utf8mb4',
                    'DB_COLLATE' => '',
                    'WP_DEBUG' => false,
                ],
            ],
        ]);
    }

    /**
     * @runInSeparateProcess
     */
    public function testFrontPageInProcess(): void
    {
        $home = rtrim((string) getenv('MKB_WP_HOME'), '/');
        $before = GlobalState::capture()->fingerprint();
        $start = hrtime(true);
        $response = self::kernel()->handle(Request::create($home . '/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']));
        $ms = (hrtime(true) - $start) / 1e6;
        self::assertSame(200, $response->getStatusCode(), substr((string) $response->getContent(), 0, 500));
        self::assertStringContainsString('<html', (string) $response->getContent());
        if (getenv('MKB_WP_EXPECT')) {
            self::assertStringContainsString((string) getenv('MKB_WP_EXPECT'), (string) $response->getContent());
        }
        self::assertSame($before, GlobalState::capture()->fingerprint(), 'platform state unchanged after a real WordPress request');
        if (getenv('MKB_TIMING_FILE')) {
            file_put_contents((string) getenv('MKB_TIMING_FILE'), sprintf("in-process WordPress front page: %.1f ms, %d bytes\n", $ms, \strlen((string) $response->getContent())), FILE_APPEND);
        }
    }

    /**
     * @runInSeparateProcess
     */
    public function testFacadeCallsInsideWordPress(): void
    {
        $kernel = self::kernel();
        $titles = $kernel->runInside(static fn (): array => array_map(static fn ($p): string => $p->post_title, get_posts(['numberposts' => 5])));
        self::assertNotEmpty($titles);
        $version = $kernel->runInside(static fn (): string => $GLOBALS['wp_version']);
        self::assertMatchesRegularExpression('/^' . preg_quote((string) (getenv('MKB_WP_MAJOR') ?: '6'), '/') . '\./', $version);
    }

    /**
     * @runInSeparateProcess
     */
    public function testLoginPageIsServedWithoutExit(): void
    {
        $home = rtrim((string) getenv('MKB_WP_HOME'), '/');
        $response = self::kernel()->handle(Request::create($home . '/wp-admin/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']));
        // wp-admin is not served through the front controller; the front request for it ends in
        // WordPress's redirect, which must come back as a response, not as exit().
        self::assertContains($response->getStatusCode(), [200, 301, 302, 404]);
    }
}
