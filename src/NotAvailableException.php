<?php

namespace SilverShop\EInvoice;

use RuntimeException;

/**
 * A document of which no e-invoice can be made: a draft, or one issued before silvershop-suite/invoicing 1.3. The message is
 * for staff.
 */
class NotAvailableException extends RuntimeException
{
}
