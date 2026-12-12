<?php

namespace SilverShop\EInvoice\Extension;

use SilverShop\EInvoice\Admin\EInvoiceExportButton;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\GridField\GridField;

/**
 * Adds "Export e-invoices" to Invoices and Credit memos of silvershop-suite/invoicing.
 *
 * @extends Extension<\SilverShop\Invoicing\InvoiceAdmin|\SilverShop\Invoicing\CreditMemoAdmin>
 */
class DocumentsAdminExtension extends Extension
{
    protected function updateDocumentsGridField(GridField $grid): void
    {
        $grid->getConfig()->addComponent(EInvoiceExportButton::create());
    }
}
