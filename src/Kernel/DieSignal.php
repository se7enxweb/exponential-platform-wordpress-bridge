<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Kernel;

/** WordPress called wp_die(); thrown by the bridge's wp_die handler instead of exiting. */
final class DieSignal extends \RuntimeException
{
    /**
     * @readonly
     */
    public string $body;
    /**
     * @readonly
     */
    public int $status = 500;

    public function __construct(string $body, int $status = 500)
    {
        $this->body = $body;
        $this->status = $status;
        parent::__construct('WordPress stopped the request (wp_die)');
    }
}
