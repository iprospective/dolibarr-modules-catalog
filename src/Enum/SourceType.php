<?php

namespace App\Enum;

/** Where a module record was collected from. */
enum SourceType: string
{
    case Local = 'local';
    case Git = 'git';
    case Dolistore = 'dolistore';
    case Github = 'github';
    /** Another marketplace (WooCommerce shop of an editor…); the site is in the payload. */
    case Marketplace = 'marketplace';
}
