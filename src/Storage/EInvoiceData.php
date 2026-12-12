<?php

namespace SilverShop\EInvoice\Storage;

use SilverShop\EInvoice\Model\EInvoice;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\ORM\DataObject;

/**
 * The e-invoice data of an issued document ({@link EInvoice}), recorded when the document is issued, like its page. The details
 * of the shop and the customer can change later; the e-invoice keeps those of the moment of issue, so it tells the same as the
 * PDF. A document issued before this module was installed gets it the first time its e-invoice is made (AtIssue off).
 *
 * @property string $Data JSON of EInvoice::toArray()
 * @property bool $AtIssue
 * @property int $DocumentID
 * @property string $DocumentClass
 */
class EInvoiceData extends DataObject
{
    private static string $table_name = 'SilverShop_EInvoiceData';

    private static array $db = [
        'Data' => 'Text',
        'AtIssue' => 'Boolean',
    ];

    private static array $has_one = [
        'Document' => DataObject::class, // a ShopInvoice or ShopCreditMemo
    ];

    private static array $indexes = [
        'Document' => ['type' => 'unique', 'columns' => ['DocumentID', 'DocumentClass']],
    ];

    public static function of(DataObject $document): ?self
    {
        return self::get()->filter(['DocumentID' => $document->ID, 'DocumentClass' => $document->ClassName])->first();
    }

    public static function record(DataObject $document, EInvoice $invoice, bool $atIssue): self
    {
        $data = self::create();
        $data->DocumentID = $document->ID;
        $data->DocumentClass = $document->ClassName;
        $data->AtIssue = $atIssue;
        $data->Data = (string) json_encode($invoice->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $data->write();

        return $data;
    }

    public function invoice(): EInvoice
    {
        return EInvoice::fromArray((array) json_decode((string) $this->Data, true, 512, JSON_THROW_ON_ERROR));
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();
        $changed = $this->getChangedFields(true, DataObject::CHANGE_VALUE);
        unset($changed['LastEdited']);
        if ($this->isInDB() && $changed) {
            throw ValidationException::create('Recorded e-invoice data can\'t be changed.');
        }
    }

    public function canView($member = null): bool
    {
        return (bool) $this->Document()?->canView($member);
    }

    public function canEdit($member = null): bool
    {
        return false;
    }

    public function canDelete($member = null): bool
    {
        return false;
    }

    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }
}
