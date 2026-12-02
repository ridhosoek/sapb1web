<?php

namespace App\Integration\Sap\Exceptions;

use RuntimeException;

/**
 * No Service Layer session could be obtained, so the request that needed it was never sent to SAP. Callers may treat
 * the work as not done: nothing has to be reconciled.
 */
class SapSessionUnavailableException extends RuntimeException {}
