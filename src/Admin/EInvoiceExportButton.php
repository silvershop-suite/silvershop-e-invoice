<?php

namespace SilverShop\EInvoice\Admin;

use SilverShop\EInvoice\EInvoiceExport;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\GridField\AbstractGridFieldComponent;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridField_ActionProvider;
use SilverStripe\Forms\GridField\GridField_FormAction;
use SilverStripe\Forms\GridField\GridField_HTMLProvider;
use SilverStripe\ORM\FieldType\DBHTMLText;

/**
 * "Export e-invoices" in the lists of invoices and credit memos: a period, and a ZIP with the XML of every invoice and credit
 * memo issued in it, for the bookkeeper. The period starts as the last month.
 */
class EInvoiceExportButton extends AbstractGridFieldComponent implements GridField_HTMLProvider, GridField_ActionProvider
{
    public function __construct(private readonly string $targetFragment = 'buttons-before-right')
    {
    }

    public function getHTMLFragments($gridField)
    {
        $button = GridField_FormAction::create(
            $gridField,
            'exporteinvoices',
            _t(self::class . '.EXPORT', 'Export e-invoices'),
            'exporteinvoices',
            null
        );
        $button->setIcon('down-circled');
        $button->addExtraClass('btn btn-secondary no-ajax');
        $button->setForm($gridField->getForm());
        [$from, $to] = EInvoiceExport::period('', '');
        $date = static fn (string $name, string $label, string $value): string => sprintf(
            '<label class="einvoice-export__date" style="display:inline-flex;align-items:center;gap:.3em;margin:0 .5em 0 0">%s '
            . '<input type="date" class="form-control" style="width:auto" name="%s" value="%s" /></label>',
            Convert::raw2xml($label),
            $name,
            $value
        );

        return [$this->targetFragment => DBHTMLText::create()->setValue(
            '<span class="einvoice-export" style="display:inline-flex;align-items:center;margin-left:.5em">'
            . $date('EInvoiceExportFrom', _t(self::class . '.FROM', 'From'), $from)
            . $date('EInvoiceExportTo', _t(self::class . '.TO', 'to'), $to)
            . $button->Field()
            . '</span>'
        )];
    }

    public function getActions($gridField)
    {
        return ['exporteinvoices'];
    }

    public function handleAction(GridField $gridField, $actionName, $arguments, $data)
    {
        if ($actionName !== 'exporteinvoices') {
            return null;
        }
        $export = EInvoiceExport::singleton()->zip(
            (string) ($data['EInvoiceExportFrom'] ?? ''),
            (string) ($data['EInvoiceExportTo'] ?? '')
        );

        return HTTPResponse::create($export['zip'])
            ->addHeader('Content-Type', 'application/zip')
            ->addHeader('Content-Disposition', 'attachment; filename="' . $export['fileName'] . '"');
    }
}
