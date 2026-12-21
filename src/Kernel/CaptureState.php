<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Kernel;

/**
 * Collects what WordPress wants to send (status, headers, cookies) instead of letting it reach the
 * SAPI, and turns WordPress's `exit` paths into exceptions:
 * - `wp_redirect` (followed by `exit` in WordPress) becomes a {@see RedirectSignal}
 * - `wp_die` becomes a {@see DieSignal} through the wp_die handlers
 * Raw `header()` calls are read back from headers_list() and removed, so they never mix with the
 * platform's response.
 */
final class CaptureState
{
    public ?int $status = null;

    /** @var array<string, list<string>> */
    public array $headers = [];

    /**
     * @var string
     */
    private const FATAL_PAGE = "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>500 This page could not be loaded</title></head><body><main><h1>This page could not be loaded</h1><p>Please try again in a moment.</p></main></body></html>\n";

    private bool $armed = false;
    private static bool $shutdownRegistered = false;

    /** @var list<string> headers the platform had set before WordPress ran */
    private array $platformHeaders = [];

    public function arm(): void
    {
        $this->armed = true;
        $this->platformHeaders = headers_list();
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(function (): void {
                if (!$this->armed) {
                    return;
                }
                $error = error_get_last();
                if (null !== $error && \in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                    // A fatal error inside WordPress (MKB-R04): no half page, the visitor gets a plain
                    // error page and the log says where it happened.
                    error_log(sprintf('exponential-multi-kernel: fatal error inside in-process WordPress: %s in %s:%d', $error['message'], $error['file'], $error['line']));
                    while (ob_get_level() > 0) {
                        ob_end_clean();
                    }
                    if (!headers_sent()) {
                        http_response_code(500);
                        header('Content-Type: text/html; charset=UTF-8');
                        header('Cache-Control: no-store, private');
                    }
                    echo self::FATAL_PAGE;

                    return;
                }
                // WordPress called exit while it ran in-process. Its output is still buffered; let it
                // out rather than send an empty page, and say so in the log.
                error_log('exponential-multi-kernel: WordPress ended the request with exit while running in-process; route this path through proxy mode.');
            });
        }
    }

    public function disarm(): void
    {
        $this->armed = false;
    }

    /** Installs the filters; WordPress's plugin API must be loaded. */
    public function hook(): void
    {
        \add_filter('wp_redirect', function ($location, $status) {
            if (\is_string($location) && '' !== $location) {
                throw new RedirectSignal($location, (int) $status);
            }

            return $location;
        }, PHP_INT_MAX, 2);

        $die = fn () => [$this, 'die'];
        foreach (['wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xmlrpc_handler', 'wp_die_xml_handler'] as $filter) {
            \add_filter($filter, $die, PHP_INT_MAX);
        }

        \add_filter('status_header', function ($header, $code) {
            $this->status = (int) $code;

            return $header;
        }, PHP_INT_MAX, 2);

        \add_filter('wp_headers', function ($headers) {
            foreach ((array) $headers as $name => $value) {
                if ('' !== (string) $value) {
                    $this->headers[strtolower((string) $name)] = [(string) $value];
                }
            }

            return $headers;
        }, PHP_INT_MAX);
    }

    /**
     * The wp_die handler: never returns.
     *
     * @param mixed $message
     * @param mixed $title
     * @param mixed $args
     *
     * @return never
     */
    public function die($message = '', $title = '', $args = [])
    {
        $status = 500;
        if (\is_array($args) && isset($args['response'])) {
            $status = (int) $args['response'];
        } elseif (is_numeric($args)) {
            $status = (int) $args;
        }
        if (\is_object($message) && method_exists($message, 'get_error_message')) {
            $message = $message->get_error_message();
        }
        $text = \is_scalar($message) ? (string) $message : 'WordPress stopped the request.';

        throw new DieSignal('<!DOCTYPE html><html><body><p>' . strip_tags($text, '<a><p><br><strong><em><code>') . '</p></body></html>', $status);
    }

    /** Reads raw header() calls made while WordPress ran and takes them back from the SAPI. */
    public function collectRawHeaders(): void
    {
        foreach (headers_list() as $line) {
            if (\in_array($line, $this->platformHeaders, true) || false === strpos($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $lower = strtolower(trim($name));
            if ('set-cookie' === $lower) {
                $this->headers['set-cookie'][] = trim($value);
            } elseif (!isset($this->headers[$lower])) {
                $this->headers[$lower] = [trim($value)];
            }
            header_remove(trim($name));
        }
        foreach ($this->platformHeaders as $line) {
            header($line, false);
        }
        if (null === $this->status) {
            $code = http_response_code();
            if (\is_int($code) && $code >= 200) {
                $this->status = $code;
            }
        }
    }
}
