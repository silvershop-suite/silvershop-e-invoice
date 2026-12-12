<?php

namespace SilverShop\EInvoice\Storage;

use Psr\Log\LoggerInterface;
use RuntimeException;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\ORM\DataObject;
use Throwable;

/**
 * The XML of an e-invoice, kept from the first time it leaves the shop (downloaded, exported, emailed or sent through Peppol):
 * everybody gets the same file after that, with the same SHA-256 checksum. One per document and syntax. It is a protected file,
 * like the PDF of silvershop-suite/invoicing, so backups of `assets/.protected/einvoice` are part of the records.
 *
 * A file that is gone or damaged is made again from the recorded data ({@link EInvoiceData}); the checksum says whether that gave
 * the same file.
 *
 * @property string $Syntax
 * @property string $Reason download, export, email, peppol or issue
 * @property bool $WithPdf
 * @property ?string $Checksum
 * @property ?string $FileName
 * @property ?string $FileHash
 * @property int $DocumentID
 * @property string $DocumentClass
 */
class EInvoiceFile extends DataObject
{
    private static string $table_name = 'SilverShop_EInvoiceFile';

    private static array $db = [
        'Syntax' => 'Varchar(40)',
        'Reason' => 'Varchar(20)',
        'WithPdf' => 'Boolean',
        'Checksum' => 'Varchar(64)',
        'FileName' => 'Varchar(255)',
        'FileHash' => 'Varchar(64)',
    ];

    private static array $has_one = [
        'Document' => DataObject::class, // a ShopInvoice or ShopCreditMemo
    ];

    private static array $indexes = [
        'DocumentSyntax' => ['type' => 'unique', 'columns' => ['DocumentID', 'DocumentClass', 'Syntax']],
    ];

    public static function of(DataObject $document, string $syntax): ?self
    {
        return self::get()->filter([
            'DocumentID' => $document->ID,
            'DocumentClass' => $document->ClassName,
            'Syntax' => $syntax,
        ])->first();
    }

    /**
     * Keeps the XML. When somebody else kept one at the same moment, that one.
     */
    public static function keep(DataObject $document, string $syntax, string $xml, string $reason, bool $withPdf, string $fileName): self
    {
        $file = self::create();
        $file->DocumentID = $document->ID;
        $file->DocumentClass = $document->ClassName;
        $file->Syntax = $syntax;
        $file->Reason = $reason;
        $file->WithPdf = $withPdf;
        $file->Checksum = hash('sha256', $xml);
        $file->FileName = sprintf('einvoice/%s/%s/%s', date('Y'), bin2hex(random_bytes(16)), $fileName);
        try {
            $file->store($xml);
            $file->write();
        } catch (Throwable $e) {
            $other = self::of($document, $syntax);
            if ($other) {
                return $other;
            }
            throw $e;
        }

        return $file;
    }

    /**
     * The kept file, when it is there and undamaged.
     */
    public function keptXml(): ?string
    {
        if (!$this->Checksum || !$this->FileHash) {
            return null;
        }
        try {
            $xml = (string) Injector::inst()->get(AssetStore::class)->getAsString($this->FileName, $this->FileHash);
        } catch (Throwable $e) {
            self::log('The e-invoice could not be read', $e);

            return null;
        }

        return hash_equals((string) $this->Checksum, hash('sha256', $xml)) ? $xml : null;
    }

    /**
     * For an XML that was made again because the file was gone: keeps it when it is the same file, else logs it.
     */
    public function restore(string $xml): void
    {
        if (!hash_equals((string) $this->Checksum, hash('sha256', $xml))) {
            self::log('The e-invoice is gone or damaged, and made again it is not the same file. Put it back from a backup: '
                . $this->FileName);

            return;
        }
        try {
            $this->store($xml);
            $this->write();
        } catch (Throwable $e) {
            self::log('The e-invoice could not be saved again', $e);
        }
    }

    private function store(string $xml): void
    {
        $store = Injector::inst()->get(AssetStore::class);
        if ($this->FileHash) {
            $store->delete($this->FileName, $this->FileHash);
        }
        $file = $store->setFromString($xml, $this->FileName, null, null, [
            'visibility' => AssetStore::VISIBILITY_PROTECTED,
            'conflict' => AssetStore::CONFLICT_OVERWRITE,
        ]);
        if ((string) $store->getAsString($file['Filename'], $file['Hash']) !== $xml) {
            $store->delete($file['Filename'], $file['Hash']);
            throw new RuntimeException('The saved e-invoice is not the same.');
        }
        $this->FileName = $file['Filename'];
        $this->FileHash = $file['Hash'];
    }

    private static function log(string $problem, ?Throwable $e = null): void
    {
        Injector::inst()->get(LoggerInterface::class)->error('E-invoice: ' . $problem, $e ? ['exception' => $e] : []);
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();
        if (!$this->isInDB()) {
            return;
        }
        $changed = $this->getChangedFields(true, DataObject::CHANGE_VALUE);
        unset($changed['FileName'], $changed['FileHash'], $changed['LastEdited']);
        if ($changed) {
            throw ValidationException::create('A kept e-invoice can\'t be changed.');
        }
    }

    protected function onAfterDelete(): void
    {
        parent::onAfterDelete();
        if ($this->FileHash) {
            Injector::inst()->get(AssetStore::class)->delete($this->FileName, $this->FileHash);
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
