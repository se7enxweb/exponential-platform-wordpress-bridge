<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Tests\Unit;

use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\KeyRing;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The mu-plugin companion verifies what the bundle's signer issues, and refuses everything else.
 * It runs inside WordPress, so the few WordPress functions it calls are stubbed here.
 */
final class CompanionTest extends TestCase
{
    /**
     * @var string
     */
    private const SECRET = 'companion-test-secret-32-bytes!!';

    private static function boot(?string $token, string $uri = '/blog/wp-admin/', string $method = 'GET'): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
            \define('EXP_MKB_INSTANCE', 'blog');
            \define('EXP_MKB_KEYS', json_encode(['k1' => base64_encode(self::SECRET)]));
            \define('EXP_MKB_LINK_BY_LOGIN', true);
            require __DIR__ . '/../Fixtures/wp-stubs.php';
        }
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['REQUEST_METHOD'] = $method;
        if (null === $token) {
            unset($_SERVER['HTTP_X_EXP_KERNEL_IDENTITY']);
        } else {
            $_SERVER['HTTP_X_EXP_KERNEL_IDENTITY'] = $token;
        }
        require __DIR__ . '/../../companion/mu-plugins/exp-mkb-companion.php';
    }

    private static function token(string $audience = 'blog', string $path = '/blog/wp-admin/', string $secret = self::SECRET): string
    {
        return (new AssertionSigner(new KeyRing(['k1' => $secret])))->sign(new Identity('14', 'editor', ['editor'], 'eng'), $audience, 'GET', $path, '', 'rid-9');
    }

    /**
     * @runInSeparateProcess
     */
    public function testValidAssertionLinksUserByLogin(): void
    {
        self::boot(self::token());
        self::assertNull(\Exp_Mkb_Companion::$error);
        self::assertSame('14', \Exp_Mkb_Companion::claims()['sub']);
        self::assertSame(42, \Exp_Mkb_Companion::determineUser(0));
        self::assertSame('14', $GLOBALS['stub_user_meta'][42]['exp_mkb_user_id']);
        self::assertSame(['editor'], $GLOBALS['stub_user_roles'][42], 'the asserted role WordPress knows replaces the old one (MKB-R14)');
        self::assertArrayNotHasKey('HTTP_X_EXP_KERNEL_IDENTITY', $_SERVER, 'the raw header is not left for plugins to read');
    }

    /**
     * @runInSeparateProcess
     */
    public function testForgedAssertionIsIgnored(): void
    {
        self::boot(self::token('blog', '/blog/wp-admin/', str_repeat('x', 32)));
        self::assertSame('bad signature', \Exp_Mkb_Companion::$error);
        self::assertNull(\Exp_Mkb_Companion::claims());
        self::assertSame(0, \Exp_Mkb_Companion::determineUser(0));
    }

    /**
     * @runInSeparateProcess
     */
    public function testOtherAudienceAndOtherPathAreRefused(): void
    {
        self::boot(self::token('shop'));
        self::assertSame('wrong audience', \Exp_Mkb_Companion::$error);
    }

    /**
     * @runInSeparateProcess
     */
    public function testBoundToPath(): void
    {
        self::boot(self::token('blog', '/blog/other/'));
        self::assertSame('bound to another request', \Exp_Mkb_Companion::$error);
    }

    /**
     * @runInSeparateProcess
     */
    public function testNoHeaderMeansAnonymous(): void
    {
        self::boot(null);
        self::assertNull(\Exp_Mkb_Companion::$error);
        self::assertNull(\Exp_Mkb_Companion::claims());
    }
}
