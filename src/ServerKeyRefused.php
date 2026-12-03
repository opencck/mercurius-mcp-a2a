<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use RuntimeException;

/** The key of Mercurius is not the pinned one: nothing is sent to it. */
final class ServerKeyRefused extends RuntimeException {}
