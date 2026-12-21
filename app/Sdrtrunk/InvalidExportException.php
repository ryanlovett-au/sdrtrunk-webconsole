<?php

namespace App\Sdrtrunk;

use RuntimeException;

/**
 * A file is not a configuration export that can be used. The message is written for an administrator.
 */
class InvalidExportException extends RuntimeException {}
