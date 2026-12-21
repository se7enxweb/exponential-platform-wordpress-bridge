<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress\Kernel;

/** WordPress asked for a redirect; thrown instead of the `exit` that follows it in WordPress. */
final class RedirectSignal extends \RuntimeException
{
    /**
     * @readonly
     */
    public string $location;
    /**
     * @readonly
     */
    public int $status = 302;

    public function __construct(string $location, int $status = 302)
    {
        $this->location = $location;
        $this->status = $status;
        parent::__construct(sprintf('WordPress redirect to %s (%d)', $location, $status));
    }
}
