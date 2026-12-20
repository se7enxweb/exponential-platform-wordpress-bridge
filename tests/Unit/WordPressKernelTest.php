<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Tests\Unit;

use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\WordPress\Kernel\WordPressKernel;
use Exponential\MultiKernel\WordPress\Kernel\WordPressKernelFactory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Runs the bridge against a stand-in WordPress (tests/Fixtures/fake-wordpress). Every test runs in
 * its own process: WordPress, real or not, loads once per process.
 */
final class WordPressKernelTest extends TestCase
{
    /**
     * @var string
     */
    private const ROOT = __DIR__ . '/../Fixtures/fake-wordpress';

    private static function kernel(): WordPressKernel
    {
        return (new WordPressKernelFactory())->create('blog', [
            'root' => self::ROOT,
            'public_base_url' => 'https://www.example.com/blog',
            'options' => ['table_prefix' => 'wp_blog_', 'constants' => ['DB_NAME' => 'x']],
        ]);
    }

    private static function request(string $path, string $method = 'GET'): Request
    {
        return Request::create('https://www.example.com' . $path, $method, [], [
            'PHPSESSID' => 'platform',
            'eZSESSID21' => 'legacy',
            'wordpress_test_cookie' => 'WP Cookie check',
        ], [], ['REMOTE_ADDR' => '203.0.113.9']);
    }

    /**
     * @runInSeparateProcess
     */
    public function testRendersPageAndRestoresPlatformState(): void
    {
        $_SERVER['REQUEST_URI'] = '/platform';
        date_default_timezone_set('Europe/Berlin');
        $cwd = getcwd();
        $kernel = self::kernel();
        self::assertSame(KernelMode::InProcess, $kernel->getMode());
        self::assertFalse($kernel->isBooted(), 'lazy');
        $response = $kernel->handle(self::request('/blog/2026/hello/?x=1'));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Fake WordPress: /blog/2026/hello/?x=1', (string) $response->getContent());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('content-type'));
        self::assertFalse($response->headers->has('x-pingback'), 'empty WordPress headers are dropped');
        self::assertSame('wp_blog_', $GLOBALS['fake_wp_table_prefix_seen']);
        self::assertSame(['wordpress_test_cookie' => 'WP Cookie check'], $GLOBALS['fake_wp_cookies'], 'platform cookies never reach WordPress');
        self::assertTrue(\defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS, 'updaters and file edits are off');
        self::assertSame('https://www.example.com/blog', WP_HOME);
        self::assertSame('/platform', $_SERVER['REQUEST_URI']);
        self::assertSame('Europe/Berlin', date_default_timezone_get());
        self::assertSame($cwd, getcwd());
    }

    /**
     * @runInSeparateProcess
     */
    public function testRedirectInsteadOfExit(): void
    {
        $response = self::kernel()->handle(self::request('/blog/redirect'));
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://www.example.com/blog/target/', $response->headers->get('location'));
    }

    /**
     * @runInSeparateProcess
     */
    public function testWpDieInsteadOfExit(): void
    {
        $response = self::kernel()->handle(self::request('/blog/die'));
        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('not allowed', (string) $response->getContent());
    }

    /**
     * @runInSeparateProcess
     */
    public function testStatusFromWordPress(): void
    {
        self::assertSame(404, self::kernel()->handle(self::request('/blog/missing'))->getStatusCode());
    }

    /**
     * @runInSeparateProcess
     */
    public function testSecondMainRequestIsRefused(): void
    {
        $kernel = self::kernel();
        $kernel->handle(self::request('/blog/'));
        $this->expectException(\LogicException::class);
        $kernel->handle(self::request('/blog/again'));
    }

    /**
     * @runInSeparateProcess
     */
    public function testRunInsideBootsOnceAndMatches(): void
    {
        $kernel = self::kernel();
        self::assertTrue($kernel->matches(self::request('/blog/anything')));
        self::assertFalse($kernel->matches(self::request('/shop')));
        self::assertSame('x', $kernel->runInside(static fn (): string => DB_NAME));
        self::assertSame(1, $kernel->runInside(static fn (): int => $GLOBALS['fake_wp_booted']));
        self::assertSame(1, $GLOBALS['fake_wp_booted']);
    }

    public function testFatalErrorGivesAPlainErrorPage(): void
    {
        // A fatal error ends the process, so it runs in a child PHP and its output is inspected.
        $script = sys_get_temp_dir() . '/mkb-wp-fatal-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($script, sprintf(<<<'PHP'
            <?php
            require %s;
            ini_set('error_log', %s);
            ini_set('display_errors', '0');
            $k = (new Exponential\MultiKernel\WordPress\Kernel\WordPressKernelFactory())->create('blog', ['root' => %s, 'public_base_url' => 'https://www.example.com/blog']);
            $k->handle(Symfony\Component\HttpFoundation\Request::create('https://www.example.com/blog/fatal'));
            PHP, var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true), var_export($script . '.log', true), var_export(self::ROOT, true)));
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>/dev/null', $out);
        $page = implode("\n", $out);
        self::assertStringContainsString('This page could not be loaded', $page);
        self::assertStringNotContainsString('half a page', $page, 'the partial WordPress output is dropped');
        self::assertStringContainsString('fatal error inside in-process WordPress', (string) file_get_contents($script . '.log'));
        @unlink($script);
        @unlink($script . '.log');
    }

    public function testFactorySupportsOnlyInProcessWordPress(): void
    {
        $f = new WordPressKernelFactory();
        self::assertTrue($f->supports('wordpress', KernelMode::InProcess, []));
        self::assertFalse($f->supports('wordpress', KernelMode::Proxy, []));
        self::assertFalse($f->supports('drupal', KernelMode::InProcess, []));
    }
}
