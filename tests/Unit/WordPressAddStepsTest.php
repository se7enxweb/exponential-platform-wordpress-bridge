<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Tests\Unit;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Add\AddRefusedException;
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Exponential\MultiKernel\System\TablePrefixCheckerInterface;
use Exponential\MultiKernel\WordPress\Add\WordPressAddSteps;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class WordPressAddStepsTest extends TestCase
{
    private string $project;

    /** @var list<list<string>> */
    private array $composerCalls = [];

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mkb-wp-add-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->project . '/composer.json', '{"require": {}}');
        $_SERVER['DATABASE_URL'] = 'mysql://app:secret@127.0.0.1:3306/site';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
        unset($_SERVER['DATABASE_URL']);
    }

    private function provider(?array $tables = [], bool $composerFails = false): WordPressAddSteps
    {
        $calls = &$this->composerCalls;
        $composer = new class ($calls, $composerFails) implements ComposerRunnerInterface {
            private array $calls;
            private bool $fail;
            public function __construct(array &$calls, bool $fail)
            {
                $this->calls = &$calls;
                $this->fail = $fail;
            }

            public function run(string $projectDir, array $arguments): void
            {
                $this->calls[] = $arguments;
                if ('require' === $arguments[0]) {
                    // Composer writes composer.json before its scripts run (and fail).
                    $json = json_decode((string) file_get_contents($projectDir . '/composer.json'), true);
                    $json['require'][explode(':', $arguments[1])[0]] = explode(':', $arguments[1])[1];
                    file_put_contents($projectDir . '/composer.json', json_encode($json));
                    if ($this->fail) {
                        throw new \RuntimeException('composer failed');
                    }
                }
            }
        };
        $prefixes = new class ($tables) implements TablePrefixCheckerInterface {
            private ?array $tables;
            public ?string $asked = null;

            public function __construct(?array $tables)
            {
                $this->tables = $tables;
            }

            public function tablesWithPrefix(string $dsn, string $prefix): ?array
            {
                $this->asked = $dsn . ' ' . $prefix;

                return $this->tables;
            }
        };

        return new WordPressAddSteps($composer, $prefixes);
    }

    private function context(string $mode = 'auto', array $options = []): AddContext
    {
        $decision = (new CompatibilityChecker())->decide('6.x', 'wordpress', '6', $mode);

        return new AddContext('blog', 'wordpress', '6', '6.x', $decision, $this->project, 'www.example.com', 'mysql', [
            'kernel' => 'wordpress', 'version' => '6', 'mode' => $decision->mode->value, 'public_base_url' => '/blog', 'identity' => ['mode' => 'none'],
        ], $options + ['db-dsn' => 'env:DATABASE_URL', 'db-mode' => 'same']);
    }

    public function testInProcessPlanAndApply(): void
    {
        $context = $this->context();
        $steps = $this->provider()->steps($context);
        self::assertSame(['composer', 'content', 'static'], array_map(static fn ($s) => $s->name, $steps));
        self::assertSame('composer require johnpbloch/wordpress-core:^6.0 --no-scripts', $steps[0]->summary);
        self::assertSame('free', $steps[1]->plan['database']['check']);
        self::assertSame($this->project . '/vendor/johnpbloch/wordpress-core', $context->instance['root']);
        self::assertSame('wp_blog_', $context->instance['options']['table_prefix']);
        self::assertSame('%env(key:pass:url:DATABASE_URL)%', $context->instance['options']['constants']['DB_PASSWORD'], 'no secret is written');
        self::assertSame([], $this->composerCalls, 'planning changes nothing');

        self::assertTrue((new StepRunner())->run($steps)->ok);
        self::assertSame([['require', 'johnpbloch/wordpress-core:^6.0', '--no-scripts']], $this->composerCalls);
        self::assertFileExists($this->project . '/wordpress/blog/wp-content/mu-plugins/exp-mkb-companion.php');
        $static = (string) file_get_contents($this->project . '/var/multi-kernel/system/blog/static-assets.conf');
        self::assertStringContainsString('AliasMatch "^/blog/wp-content/', $static);
        self::assertStringContainsString('Require all denied', $static, 'WordPress PHP is never served at the edge');
    }

    public function testPrefixClashRefuses(): void
    {
        $this->expectException(AddRefusedException::class);
        $this->expectExceptionMessage('wp_blog_options');
        $this->provider(['wp_blog_options'])->steps($this->context());
    }

    public function testUnreachableDatabaseIsNoted(): void
    {
        $steps = $this->provider(null)->steps($this->context());
        self::assertStringStartsWith('skipped', $steps[1]->plan['database']['check']);
    }

    public function testProxyModeGeneratesPoolFrontControllerAndKeys(): void
    {
        $context = $this->context('proxy', ['pool-user' => 'example']);
        $steps = $this->provider()->steps($context);
        self::assertSame(['composer', 'content', 'static', 'proxy'], array_map(static fn ($s) => $s->name, $steps));
        self::assertSame('unix:///run/php-fpm/exp-mk-www-example-com-blog.sock', $context->instance['transport']['address']);
        self::assertSame('%env(json:file:EXP_MKB_BLOG_KEYS_FILE)%', $context->instance['identity']['keys']);
        self::assertSame($this->project . '/wordpress/blog', $context->instance['root']);

        self::assertTrue((new StepRunner())->run($steps)->ok);
        $pool = (string) file_get_contents($this->project . '/var/multi-kernel/system/blog/php-fpm-pool.conf');
        self::assertStringContainsString('[exp-mk-www-example-com-blog]', $pool);
        self::assertStringContainsString('user = example', $pool);
        self::assertStringNotContainsString('app:secret', $pool, 'no database credential in the pool');
        $keys = json_decode((string) file_get_contents($this->project . '/var/multi-kernel/secrets/blog-keys.json'), true);
        self::assertSame(32, \strlen(base64_decode((string) reset($keys), true)));
        self::assertSame('0640', substr(sprintf('%o', fileperms($this->project . '/var/multi-kernel/secrets/blog-keys.json')), -4));
        self::assertStringContainsString("require ABSPATH . WPINC . '/template-loader.php';", (string) file_get_contents($this->project . '/wordpress/blog/index.php'));
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->project . '/wordpress/blog/wp-config.php'), $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
    }

    public function testComposerFailureRollsBackNothingElse(): void
    {
        $steps = $this->provider([], true)->steps($this->context());
        $result = (new StepRunner())->run($steps);
        self::assertFalse($result->ok);
        self::assertSame('composer', $result->failedStep);
        self::assertDirectoryDoesNotExist($this->project . '/wordpress');
        self::assertSame('{"require": {}}', file_get_contents($this->project . '/composer.json'), 'composer.json is restored');
        self::assertSame(['install', '--no-scripts'], end($this->composerCalls));
    }

    public function testExistingRequirementIsNotRemovedOnRollback(): void
    {
        file_put_contents($this->project . '/composer.json', '{"require": {"johnpbloch/wordpress-core": "^6.0"}}');
        $steps = $this->provider()->steps($this->context());
        self::assertTrue($steps[0]->plan['already_required']);
        self::assertNull($steps[0]->rollback);
    }
}
