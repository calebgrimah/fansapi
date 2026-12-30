<?php

namespace App\Logging;

use Illuminate\Log\Logger;

/** Attaches RedactSecrets to standard Laravel channels (single, daily, etc.). */
class TapRedactSecrets
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(new RedactSecrets);
        }
    }
}
