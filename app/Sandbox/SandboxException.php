<?php

namespace App\Sandbox;

use RuntimeException;

/**
 * The sandbox itself failed (Docker unreachable, missing image...), not the student's code.
 */
class SandboxException extends RuntimeException {}
