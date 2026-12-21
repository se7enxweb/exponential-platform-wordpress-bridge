<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Kernel;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\RoutePath;
use Exponential\MultiKernel\Runtime\StateGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * WordPress 6.x and 7.x running inside the platform's PHP process.
 *
 * - Boot is lazy: nothing of WordPress loads until the first call that needs it.
 * - WordPress is loaded the way WP-CLI loads it: constants first, then wp-settings.php from a
 *   function scope, with the config globals put into the global scope explicitly.
 * - A request runs inside the {@see StateGuard}: the platform's superglobals, cwd, handlers,
 *   locale, timezone and buffers are put back afterwards.
 * - WordPress ends many paths with `exit` (redirects, wp_die). Those are turned into exceptions
 *   by filters installed before WordPress runs, so control returns to the platform; a shutdown
 *   guard covers the rest (MKB-R04).
 * - A full front-end request (`handle()`) can run once per process: WordPress's main query is
 *   global state that cannot be reset. A second `handle()` is refused; persistent workers use
 *   proxy mode.
 */
final class WordPressKernel implements ForeignKernelInterface
{
    /**
     * @readonly
     */
    private string $name;
    /**
     * @readonly
     */
    private string $root;
    /**
     * @var array<string, mixed>
     *
     * @readonly
     */
    private array $constants;
    /**
     * @readonly
     */
    private string $tablePrefix = 'wp_';
    /**
     * @readonly
     */
    private ?string $mount = null;
    /**
     * @readonly
     */
    private ?CaptureState $capture = null;
    private bool $booted = false;
    private bool $handled = false;
    private bool $finished = false;
    /**
     * @readonly
     */
    private StateGuard $guard;

    /** @var array<string, mixed> request superglobals for the next run */
    private array $requestGlobals = [];

    /**
     * @param string               $root      the WordPress core directory (holds wp-settings.php)
     * @param array<string, mixed> $constants wp-config constants (DB_NAME, DB_USER, ...); secrets come in as resolved env values
     * @param string|null          $mount     path prefix the instance is mounted at, e.g. "/blog"
     */
    public function __construct(
        string $name,
        string $root,
        array $constants,
        string $tablePrefix = 'wp_',
        ?string $mount = null,
        ?CaptureState $capture = null
    ) {
        $this->name = $name;
        $this->root = $root;
        $this->constants = $constants;
        $this->tablePrefix = $tablePrefix;
        $this->mount = $mount;
        $this->capture = $capture;
        $this->guard = new StateGuard($root, function (): void {
            foreach ($this->requestGlobals as $key => $value) {
                $GLOBALS[$key] = $value;
            }
            $_SERVER = $this->requestGlobals['_SERVER'] ?? $_SERVER;
            $_GET = $this->requestGlobals['_GET'] ?? $_GET;
            $_POST = $this->requestGlobals['_POST'] ?? $_POST;
            $_COOKIE = $this->requestGlobals['_COOKIE'] ?? $_COOKIE;
            $_FILES = $this->requestGlobals['_FILES'] ?? $_FILES;
            $_REQUEST = $this->requestGlobals['_REQUEST'] ?? $_REQUEST;
            // Facade calls from the console have no request; WordPress still reads these.
            $_SERVER += ['REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => (string) parse_url((string) ($this->constants['WP_HOME'] ?? 'http://localhost'), PHP_URL_HOST)];
        });
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKernelType(): string
    {
        return 'wordpress';
    }

    public function getMode(): string
    {
        return KernelMode::InProcess;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    /**
     * @return mixed
     */
    public function runInside(callable $callback)
    {
        return $this->guard->run(function () use ($callback) {
            $this->boot();

            return $callback();
        });
    }

    public function matches(Request $request): bool
    {
        if (null !== $this->mount) {
            return RoutePath::under($this->mount, $request->getPathInfo());
        }

        return $this->runInside(static function () use ($request): bool {
            if ('/' === $request->getPathInfo()) {
                return true;
            }

            return \function_exists('url_to_postid') && url_to_postid($request->getUri()) > 0;
        });
    }

    public function reset(): void
    {
        $this->finish();
        $this->requestGlobals = [];
    }

    /** Runs WordPress's shutdown actions once, inside. Called by reset() and at process end. */
    public function finish(): void
    {
        if (!$this->booted || $this->finished || $this->guard->isInside()) {
            return;
        }
        $this->finished = true;
        $this->guard->run(static function (): void {
            self::runShutdownInside();
        });
    }

    public function handle(Request $request): Response
    {
        if ($this->handled) {
            throw new \LogicException(sprintf('WordPress instance "%s" already served a main request in this process; use proxy mode for persistent workers.', $this->name));
        }
        $this->handled = true;
        $this->requestGlobals = self::superglobalsFor($request);
        $capture = $this->capture ?? new CaptureState();

        $body = '';
        try {
            $body = $this->guard->run(function () use ($capture): string {
                if (!\defined('WP_USE_THEMES')) {
                    \define('WP_USE_THEMES', true);
                }
                $capture->arm();
                ob_start();
                try {
                    $this->boot();
                    $capture->hook();
                    \wp();
                    require ABSPATH . WPINC . '/template-loader.php';
                    self::runShutdownInside();
                    $this->finished = true;
                } finally {
                    $output = (string) ob_get_clean();
                }

                return $output;
            });
        } catch (RedirectSignal $r) {
            $body = '';
            $capture->status = $r->status;
            $capture->headers['location'] = [$r->location];
        } catch (DieSignal $d) {
            $body = $d->body;
            $capture->status = $d->status;
        } finally {
            $capture->disarm();
            $capture->collectRawHeaders();
        }

        $response = new Response($body . $this->guard->lastLeakedOutput(), $capture->status ?? 200);
        foreach ($capture->headers as $name => $values) {
            if ('set-cookie' === $name) {
                foreach ($values as $cookie) {
                    $response->headers->set('set-cookie', $cookie, false);
                }
                continue;
            }
            $response->headers->set($name, $values);
        }

        return $response;
    }

    private function boot(): void
    {
        if ($this->booted) {
            return;
        }
        if (!is_file($this->root . '/wp-settings.php')) {
            throw new \RuntimeException(sprintf('"%s" is not a WordPress core directory (no wp-settings.php).', $this->root));
        }
        if (\defined('ABSPATH') && rtrim((string) \constant('ABSPATH'), '/') !== rtrim($this->root, '/')) {
            throw new \LogicException('Another WordPress is already loaded in this process; the second instance must run in proxy mode.');
        }
        foreach ($this->constants as $constant => $value) {
            if (!\defined($constant)) {
                \define($constant, $value);
            }
        }
        // Cron runs from a systemd timer (exponential:kernel:run <name> -- cron event run --due-now),
        // never from a visitor's request inside the platform process.
        foreach (['AUTOMATIC_UPDATER_DISABLED' => true, 'DISALLOW_FILE_MODS' => true, 'DISALLOW_FILE_EDIT' => true, 'WP_AUTO_UPDATE_CORE' => false, 'DISABLE_WP_CRON' => true] as $constant => $value) {
            if (!\defined($constant)) {
                \define($constant, $value);
            }
        }
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', rtrim($this->root, '/') . '/');
        }
        // wp-config.php sets these at file scope; WordPress reads them as globals.
        $GLOBALS['table_prefix'] = $this->tablePrefix;

        // Registered before WordPress registers its own: WordPress's shutdown actions then run
        // inside the guard, with WordPress's view of the request, and nothing is left for later.
        register_shutdown_function(function (): void {
            $this->finish();
        });

        self::loadSettings();
        $this->booted = true;
    }

    /**
     * WordPress runs its `shutdown` actions from a PHP shutdown function, after the platform has
     * taken its state back. Run them now, inside, and leave nothing for the end of the process.
     * Its output-buffer flush is skipped: the bridge owns the buffers.
     */
    private static function runShutdownInside(): void
    {
        if (!\function_exists('do_action')) {
            return;
        }
        \remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        \do_action('shutdown');
        \remove_all_actions('shutdown');
    }

    /** Loads wp-settings.php; it globalizes what it needs, as it does under WP-CLI. */
    private static function loadSettings(): void
    {
        global $wp_version, $wp_db_version, $tinymce_version, $required_php_version, $required_mysql_version, $wp_local_package;
        global $wpdb, $wp_query, $wp_rewrite, $wp, $wp_the_query, $wp_object_cache, $wp_filter, $wp_actions, $wp_current_filter;
        global $table_prefix, $blog_id, $wp_locale, $wp_embed, $wp_widget_factory, $wp_roles, $pagenow, $post, $posts;
        require ABSPATH . 'wp-settings.php';
    }

    /**
     * Platform session and login cookies never reach WordPress (decision 51).
     *
     * @var mixed[]
     */
    public const PLATFORM_COOKIES = ['PHPSESSID', 'eZSESSID*', 'IBX_SESSION_ID*', 'REMEMBERME', 'is_logged_in'];

    /**
     * @param array<string, mixed> $cookies
     *
     * @return array<string, mixed>
     */
    public static function foreignCookies(array $cookies): array
    {
        foreach (array_keys($cookies) as $name) {
            foreach (self::PLATFORM_COOKIES as $pattern) {
                if (0 === substr_compare($pattern, '*', -strlen('*')) ? 0 === strncmp((string) $name, substr($pattern, 0, -1), strlen(substr($pattern, 0, -1))) : $name === $pattern) {
                    unset($cookies[$name]);
                }
            }
        }

        return $cookies;
    }

    /** @return array<string, array<mixed>> */
    public static function superglobalsFor(Request $request): array
    {
        $server = $request->server->all();
        $server['REQUEST_URI'] = $request->getRequestUri();
        $server['REQUEST_METHOD'] = $request->getMethod();
        $server['HTTP_HOST'] = $request->getHttpHost();
        $server['SERVER_NAME'] = $request->getHost();
        $server['SERVER_PORT'] = (string) $request->getPort();
        $server['QUERY_STRING'] = (string) $request->server->get('QUERY_STRING', '');
        $server['SCRIPT_NAME'] = '/index.php';
        $server['PHP_SELF'] = '/index.php';
        if ($request->isSecure()) {
            $server['HTTPS'] = 'on';
        } else {
            unset($server['HTTPS']);
        }
        foreach ($request->headers->all() as $name => $values) {
            if ('cookie' === $name) {
                continue;
            }
            $server['HTTP_' . strtoupper(str_replace('-', '_', (string) $name))] = implode(', ', array_map('strval', (array) $values));
        }
        $cookie = [];
        foreach (self::foreignCookies($request->cookies->all()) as $k => $v) {
            if (\is_string($v)) {
                $cookie[] = $k . '=' . rawurlencode($v);
            }
        }
        unset($server['HTTP_COOKIE']);
        if ([] !== $cookie) {
            $server['HTTP_COOKIE'] = implode('; ', $cookie);
        }

        return [
            '_SERVER' => $server,
            '_GET' => $request->query->all(),
            '_POST' => $request->request->all(),
            '_COOKIE' => self::foreignCookies($request->cookies->all()),
            '_FILES' => [],
            '_REQUEST' => array_merge($request->query->all(), $request->request->all()),
        ];
    }
}
