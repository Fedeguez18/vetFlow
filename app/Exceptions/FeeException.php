<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A honorario that can't be loaded, changed or sent in a remito (no pending honorarios, a date out of range...).
 */
class FeeException extends RuntimeException {}
