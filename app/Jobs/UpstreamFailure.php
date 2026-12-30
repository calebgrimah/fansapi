<?php

namespace App\Jobs;

use RuntimeException;

/** Thrown after the failure was already recorded; lets the queue apply retry/backoff rules. */
class UpstreamFailure extends RuntimeException {}
