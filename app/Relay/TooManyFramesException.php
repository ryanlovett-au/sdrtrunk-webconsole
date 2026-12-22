<?php

namespace App\Relay;

use RuntimeException;

/**
 * A browser sends more WebSocket frames than the console page ever would.
 */
class TooManyFramesException extends RuntimeException {}
