<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The SAP change queue @ZWEBSYNCQ of a company could not be read (table missing, Service Layer error, odd answer).
 * No event was stored, and the portal does not fall back to the 2-minute progress poll by itself (TD-15).
 */
class PurchasingChangeQueueUnreadableException extends RuntimeException {}
