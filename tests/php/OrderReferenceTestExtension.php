<?php

namespace SilverShop\EInvoice\Tests;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Gives every e-invoice a purchase order number, as a shop with such a field on its orders would.
 */
class OrderReferenceTestExtension extends Extension implements TestOnly
{
    protected function updateEInvoiceData(array &$data, $document): void
    {
        $data['orderReference'] = 'PO-4711';
    }
}
