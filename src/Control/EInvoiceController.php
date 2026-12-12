<?php

namespace SilverShop\EInvoice\Control;

use SilverShop\EInvoice\EInvoiceService;
use SilverShop\EInvoice\NotAvailableException;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Security\Security;

/**
 * The XML of an issued invoice or credit memo, for staff and for the customer who placed the order (the same people as its PDF,
 * when logged in):
 *
 *   einvoice/invoice/<id>[?syntax=nlcius]
 *   einvoice/creditmemo/<id>
 *
 * The first download keeps the file, see {@link \SilverShop\EInvoice\Storage\EInvoiceFile}.
 */
class EInvoiceController extends Controller
{
    private static array $url_handlers = [
        'invoice/$ID' => 'invoice',
        'creditmemo/$ID' => 'creditmemo',
    ];

    private static array $allowed_actions = [
        'invoice',
        'creditmemo',
    ];

    public function invoice(HTTPRequest $request): HTTPResponse
    {
        return $this->download(ShopInvoice::get()->byID((int) $request->param('ID')), $request);
    }

    public function creditmemo(HTTPRequest $request): HTTPResponse
    {
        return $this->download(ShopCreditMemo::get()->byID((int) $request->param('ID')), $request);
    }

    private function download(ShopInvoice|ShopCreditMemo|null $document, HTTPRequest $request): HTTPResponse
    {
        if (!$document || !$document->canView()) {
            return Security::getCurrentUser() ? $this->httpError(404) : Security::permissionFailure($this);
        }
        HTTPCacheControlMiddleware::singleton()->disableCache(true);
        $service = EInvoiceService::singleton();
        $syntax = $request->getVar('syntax');
        $syntax = is_string($syntax) && isset($service->syntaxes()[$syntax]) ? $syntax : null;
        try {
            $xml = $service->xml($document, $syntax, 'download');
        } catch (NotAvailableException $e) {
            return HTTPResponse::create($e->getMessage(), 404)->addHeader('Content-Type', 'text/plain; charset=utf-8');
        }

        return HTTPResponse::create($xml)
            ->addHeader('Content-Type', $service->writer($syntax)->mimeType() . '; charset=utf-8')
            ->addHeader('Content-Disposition', 'attachment; filename="' . $service->fileName($document, $syntax) . '"');
    }
}
