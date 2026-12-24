<?php

namespace App\Support\Fetch;

use RuntimeException;

/** The page could not be fetched: timeout, error status, too many redirects. */
class FetchFailed extends RuntimeException {}
