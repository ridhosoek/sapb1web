<?php

namespace App\Domain\Sap\Enums;

/**
 * Processing state of one event read from the SAP change queue @ZWEBSYNCQ (TD-15). `Pending` and `Failed` are picked
 * up again by the next cycle; `Done`, `Skipped` and `Dead` are final.
 */
enum ChangeEventStatus: string
{
    case Pending = 'PENDING';
    case Done = 'DONE';
    case Skipped = 'SKIPPED';
    case Failed = 'FAILED';
    case Dead = 'DEAD';
}
