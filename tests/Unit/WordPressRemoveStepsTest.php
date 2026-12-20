<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Tests\Unit;

use Exponential\MultiKernel\WordPress\Remove\WordPressRemoveSteps;
use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\System\TableStoreInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** kernel:remove --purge, WordPress's part: back up first, move rather than delete, undo. */
final class WordPressRemoveStepsTest extends TestCase
{
    /** @var string */
    private $project;

    /** @var string */
    private $outside;

    /** @var array<string, array<string, string>> database URL => table => rows */
    private $db = [];

    private function store(): TableStoreInterface
    {
        $db = &$this->db;

        return new class ($db) implements TableStoreInterface {
            /** @var array<string, array<string, string>> */
            private $db;

            public function __construct(array &$db)
            {
                $this->db = &$db;
            }

            public function tablesWithPrefix(string $dsn, string $prefix): ?array
            {
                if (!isset($this->db[$dsn])) {
                    return null;
                }

                return array_values(array_filter(array_map('strval', array_keys($this->db[$dsn])), static function (string $t) use ($prefix): bool {
                    return '' === $prefix || 0 === strpos($t, $prefix);
                }));
            }

            public function dump(string $dsn, array $tables, string $file): void
            {
                file_put_contents($file, (string) json_encode(array_intersect_key($this->db[$dsn], array_flip($tables))));
            }

            public function drop(string $dsn, array $tables): void
            {
                $this->db[$dsn] = array_diff_key($this->db[$dsn], array_flip($tables));
            }

            public function restore(string $dsn, string $file): void
            {
                $this->db[$dsn] += (array) json_decode((string) file_get_contents($file), true);
            }
        };
    }

    /** @param list<\Exponential\MultiKernel\Add\AddStep> $steps */
    private static function runWithLaterFailure(array $steps): \Exponential\MultiKernel\Add\StepResult
    {
        $steps[] = new \Exponential\MultiKernel\Add\AddStep('later', 'fails', [], static function (): void {
            throw new \RuntimeException('later failure');
        });

        return (new \Exponential\MultiKernel\Add\StepRunner())->run($steps);
    }

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mkb-rm-p-' . bin2hex(random_bytes(4));
        $this->outside = sys_get_temp_dir() . '/mkb-rm-o-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir([$this->project, $this->outside]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove([$this->project, $this->outside]);
        foreach (['EXP_MKB_SITE_DB_URL', 'MKB_WP_SEP_NAME', 'MKB_WP_SEP_HOST', 'MKB_WP_SEP_USER', 'MKB_WP_SEP_PASS'] as $k) {
            unset($_SERVER[$k]);
        }
    }

    /** @param array<string, mixed> $instance */
    private function context(string $name, array $instance, ?string $platform = 'mysql://u:p@127.0.0.1:3306/platform'): RemoveContext
    {
        return new RemoveContext($name, 'wordpress', $instance, $this->project, $this->project . '/var/multi-kernel/backup/t-' . $name, $platform, $this->store());
    }

    public function testSeparateDatabaseAndOutsideCompanion(): void
    {
        $_SERVER['MKB_WP_SEP_NAME'] = 'own';
        $_SERVER['MKB_WP_SEP_HOST'] = 'db.local:3307';
        $_SERVER['MKB_WP_SEP_USER'] = 'wp';
        $_SERVER['MKB_WP_SEP_PASS'] = 'p@ss';
        $dsn = 'mysql://wp:p%40ss@db.local:3307/own';
        $this->db[$dsn] = ['wp_news_posts' => 'a', 'wp_news_options' => 'b', 'other_t' => 'c'];
        (new Filesystem())->dumpFile($this->outside . '/wp-content/' . WordPressRemoveSteps::COMPANION, '<?php');
        $instance = ['root' => $this->outside, 'options' => ['table_prefix' => 'wp_news_', 'constants' => [
            'DB_NAME' => '%env(MKB_WP_SEP_NAME)%', 'DB_HOST' => '%env(MKB_WP_SEP_HOST)%', 'DB_USER' => '%env(MKB_WP_SEP_USER)%', 'DB_PASSWORD' => '%env(MKB_WP_SEP_PASS)%',
            'WP_CONTENT_DIR' => $this->outside . '/wp-content']]];
        $bridge = new WordPressRemoveSteps();
        $c = $this->context('news', $instance);
        $lines = $bridge->describe($c);
        self::assertTrue($c->tablesHandled);
        self::assertStringContainsString('2 tables with prefix "wp_news_" in mysql://db.local:3307/own', $lines[0]);
        self::assertCount(2, $lines);

        $result = self::runWithLaterFailure($bridge->removeSteps($c));
        self::assertTrue($result->rollbackComplete);
        self::assertCount(3, $this->db[$dsn], 'the dump came back');
        self::assertFileExists($this->outside . '/wp-content/' . WordPressRemoveSteps::COMPANION);

        $result = (new \Exponential\MultiKernel\Add\StepRunner())->run($bridge->removeSteps($this->context('news', $instance)));
        self::assertTrue($result->ok);
        self::assertSame(['other_t'], array_keys($this->db[$dsn]));
        self::assertFileDoesNotExist($this->outside . '/wp-content/' . WordPressRemoveSteps::COMPANION);
    }

    public function testSameDatabaseIsLeftToTheBundle(): void
    {
        $c = $this->context('blog', ['options' => ['table_prefix' => 'wp_blog_', 'constants' => ['DB_NAME' => '%env(key:path:url:DATABASE_URL)%']]]);
        $bridge = new WordPressRemoveSteps();
        self::assertSame([], $bridge->describe($c));
        self::assertFalse($c->tablesHandled);
        self::assertSame([], $bridge->removeSteps($c));
    }
}
