<?php

namespace App\Support\Fetch;

use RuntimeException;

/** The URL, or an address it resolved to, may not be fetched. */
class BlockedUrl extends RuntimeException {}
