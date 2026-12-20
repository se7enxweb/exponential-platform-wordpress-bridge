<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Kernel;

/** WordPress asked for a redirect; thrown instead of the `exit` that follows it in WordPress. */
final class RedirectSignal extends \RuntimeException
{
    public function __construct(public readonly string $location, public readonly int $status = 302)
    {
        parent::__construct(sprintf('WordPress redirect to %s (%d)', $location, $status));
    }
}
