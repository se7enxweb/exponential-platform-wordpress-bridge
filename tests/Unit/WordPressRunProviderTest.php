<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Tests\Unit;

use Exponential\MultiKernel\Run\RunContext;
use Exponential\MultiKernel\WordPress\Run\WordPressRunProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class WordPressRunProviderTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mkb-wprun-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->project . '/vendor/bin/wp', "<?php\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    public function testRefusesCodeChangesOutsideComposer(): void
    {
        $p = new WordPressRunProvider();
        self::assertNotNull($p->refuse(['plugin', 'install', 'akismet', '--activate']));
        self::assertNotNull($p->refuse(['--quiet', 'core', 'update']));
        self::assertNull($p->refuse(['plugin', 'list']));
        self::assertNull($p->refuse(['core', 'install', '--url=x']));
        self::assertSame(['cron', 'event', 'run', '--due-now'], $p->cronArguments());
    }

    public function testInProcessRunGetsAGeneratedConfigWithoutValues(): void
    {
        $context = new RunContext('blog', 'wordpress', [
            'mode' => 'in-process',
            'root' => '/srv/wp/core',
            'public_base_url' => 'https://www.example.com/blog',
            'options' => ['table_prefix' => 'wp_blog_', 'constants' => ['DB_NAME' => 'site', 'DB_PASSWORD' => 's3cret']],
        ], $this->project, ['option', 'get', 'home']);
        $spec = (new WordPressRunProvider())->spec($context);
        self::assertSame([$this->project . '/vendor/bin/wp', '--path=/srv/wp/core', 'option', 'get', 'home'], $spec->script);
        self::assertSame('"s3cret"', $spec->env['EXP_MKB_RUN_C_DB_PASSWORD']);
        self::assertSame('wp_blog_', $spec->env['EXP_MKB_RUN_TABLE_PREFIX']);
        $config = (string) file_get_contents($spec->env['WP_CONFIG_PATH']);
        self::assertStringNotContainsString('s3cret', $config, 'values live only in the environment');
        self::assertStringContainsString("require_once ABSPATH . 'wp-settings.php';", $config, 'the line wp-cli looks for');
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($spec->env['WP_CONFIG_PATH']), $out, $code);
        self::assertSame(0, $code);
    }

    public function testProxyRunUsesTheInstanceConfig(): void
    {
        $spec = (new WordPressRunProvider())->spec(new RunContext('news', 'wordpress', [
            'mode' => 'proxy', 'root' => '/srv/site/wordpress/news', 'options' => ['core' => '/srv/site/vendor/johnpbloch/wordpress-core'],
        ], $this->project, ['cache', 'flush']));
        self::assertSame('--path=/srv/site/vendor/johnpbloch/wordpress-core', $spec->script[1]);
        self::assertSame(['WP_CONFIG_PATH' => '/srv/site/wordpress/news/wp-config.php'], $spec->env);
    }

    public function testMissingWpCliNamesTheComposerCommand(): void
    {
        $this->expectExceptionMessage('composer require wp-cli/wp-cli-bundle');
        (new WordPressRunProvider(new Filesystem(), static fn (): ?string => null))->spec(new RunContext('blog', 'wordpress', ['mode' => 'in-process', 'root' => '/x', 'options' => ['wp_cli' => '/nonexistent']], '/nonexistent-project', []));
    }
}
