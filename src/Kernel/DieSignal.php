<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Kernel;

/** WordPress called wp_die(); thrown by the bridge's wp_die handler instead of exiting. */
final class DieSignal extends \RuntimeException
{
    public function __construct(public readonly string $body, public readonly int $status = 500)
    {
        parent::__construct('WordPress stopped the request (wp_die)');
    }
}
