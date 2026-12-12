# SilverShop e-invoice

E-invoices for [silvershop-suite/invoicing](https://github.com/silvershop-suite/silvershop-invoicing): every issued invoice and
credit memo as structured XML in the European standard EN 16931, written as UBL 2.1.

- **Peppol BIS Billing 3.0** (the default): the format of the Peppol network and of most bookkeeping software.
- **NLCIUS / SI-UBL 2.0**: the Dutch variant, for Dutch bookkeeping software that wants it.

What staff get:

- **Download e-invoice (UBL)** on every issued invoice and credit memo in the CMS.
- **Export e-invoices** under Invoices and Credit memos: one ZIP with the XML of every document issued in a period, for the
  bookkeeper.
- Optionally, the XML **attached to the email** of the document to a business customer, next to the PDF (off by default).
- A note on the document when the e-invoice lacks something (the shop's electronic address, a complete address, an IBAN).

Sending e-invoices through the Peppol network is [silvershop-suite/peppol](https://github.com/silvershop-suite/silvershop-peppol).

## Requirements

- SilverShop core 6.2 or newer, Silverstripe CMS 6, PHP 8.3 or 8.4 with `xmlwriter` and `zip`.
- silvershop-suite/invoicing **1.6** or newer (for the hooks this module uses).
- Recommended: silvershop-suite/store-profile 1.3 (the shop's address in fields, registration number, bank account) and
  silvershop-suite/vat-compliance 1.6 (the customer's VAT number, intra-Community supply, reverse charge, export).

## Installation

```sh
composer require silvershop-suite/e-invoice
vendor/bin/sake db:build --flush
```

The module adds two tables and four settings, so it needs a `dev/build`.

## Settings

Settings → Shop → E-invoice:

| Setting | What it does |
| --- | --- |
| Format | Peppol BIS Billing 3.0 or NLCIUS. A document keeps the file it was given first. |
| Electronic address (Peppol ID) | Where the shop receives e-invoices, as `scheme:number`, such as `0208:0123456749` (Belgian enterprise number), `0106:12345678` (KVK) or `0088:…` (GLN). Empty: made from the registration number or the VAT number, see below. |
| Contact for invoices | A name or department for the seller's contact (BT-41), with the email and phone of the store profile. Empty: the shop's name. |
| Put the PDF in the e-invoice | On by default. Bookkeeping software shows it next to the data. |
| Attach the e-invoice to the email | Off by default. Only for business customers (a company name or VAT number); consumers get the PDF only. |

## What is recorded, and when

1. **When a document is issued**, its e-invoice data is recorded: the lines, the VAT, the details of the shop and the customer as
   they are at that moment. The PDF page of invoicing is recorded at the same moment, so both tell the same story even when the
   shop moves later. This is cheap (no PDF, no network) and never stops a payment: a problem is logged and the data is recorded
   the first time it is needed.
2. **The XML file is kept from its first use** (download, export, email, Peppol), as a protected file with a SHA-256 checksum,
   like invoicing keeps the PDF. Everybody gets the same file after that. A file that is gone is made again from the recorded
   data and compared with the checksum.
3. When an e-invoice is the legal invoice (Peppol), the file that was sent is that kept file, never changed.

Keep `assets/.protected/einvoice` in your backups, next to `assets/.protected/invoicing`.

Documents issued before this module was installed get their data the first time they are used, with the shop's details of that
moment; the CMS says so. To record them all at once, before the shop's details change, run once after installing:

```sh
vendor/bin/sake tasks:einvoice-record
```
 Documents issued before invoicing 1.3 have no frozen line data: they have no e-invoice, and the CMS and
the export say why.

## The amounts: the same as the PDF, to the cent

EN 16931 has an amount without VAT on every line (BT-131), every discount (BT-92) and every cost such as shipping (BT-99), and
wants them to add up to the taxable amount of each VAT rate (BR-S-08, BR-CO-10, BR-CO-13). A shop with prices with VAT rounds the
VAT once per rate on the document (or per line, see invoicing's `vat_rounding`). Rounding each line on its own would make the
e-invoice's VAT differ from the PDF by a cent here and there.

So the module starts from the document's VAT table and divides the amount without VAT of each rate over the lines, the discount
and the costs of that rate, in proportion to their amounts (largest remainder, whole cents). Each part is less than a cent from
its exact value, the parts add up exactly, and the VAT per rate is the PDF's. The rule that the VAT is the taxable amount times
the rate (BR-CO-17) holds within one cent, which the standard allows (the official rules check it within one unit). No rounding
amount (BT-114) is needed; it is there only as a safety net and the CMS warns when it is used.

- A discount over goods at several rates is one allowance per rate (reason code 95).
- Shipping that follows the goods is one charge per rate (reason code FC).
- The unit price is the document's price without VAT (four decimals); Peppol allows 0.02 between quantity × price and the line.
- A paid invoice has the paid amount as prepaid amount, so the amount to pay is 0.

## VAT categories

Peppol allows the categories S, Z, E, AE, K, G, O (and L, M, B for other regions):

| invoicing | e-invoice | Exemption code |
| --- | --- | --- |
| S (rate above 0) | S | |
| Z | Z | |
| E | E | the tax class's code (`VatExemptionCode`), else the text only |
| K intra-Community supply | K | VATEX-EU-IC |
| AE reverse charge | AE | VATEX-EU-AE |
| G export | G | VATEX-EU-G |
| O | O | VATEX-EU-O |
| F margin scheme | **E** | VATEX-EU-F |
| small business scheme | **E** | per country (`small_business_codes`, France VATEX-FR-FRANCHISE), else the text only |

The margin scheme has no category of its own in Peppol or EN 16931: E with VATEX-EU-F, with the full price and no VAT, as on the
PDF. A line from before invoicing 1.4 (no category) is S with its rate, else Z.

## Identifiers

The electronic address (BT-34, BT-49) and legal registration identifier (BT-30, BT-47) come from the registration number and
the VAT number, with rules per country in `_config/einvoice.yml`:

- Belgium: the enterprise number, `0208` (also the digits of a Belgian VAT number, so a Belgian business customer gets one).
- Netherlands: the KVK number, `0106`, else the VAT number, `9944`.
- France: SIRET `0009` or SIREN `0002`, else the VAT number `9957`.
- Every other country: the VAT number with the scheme of its country (`9930` Germany, `9938` Luxembourg, `9914` Austria …).

A consumer has none: such an e-invoice is fine for bookkeeping software, but can't go through Peppol (rule PEPPOL-EN16931-R010).

Add a country in your own YAML:

```yaml
SilverShop\EInvoice\Build\Identifiers:
  endpoint_rules:
    SE:
      - { scheme: '0007', from: registration_digits, pattern: '^[0-9]{10}$' }
```

## Writers and other syntaxes

A syntax is a writer class with its options:

```yaml
SilverShop\EInvoice\EInvoiceService:
  syntaxes:
    xrechnung-cii:
      title: 'XRechnung 3.0 (CII)'
      writer: App\EInvoice\CiiWriter
      customization: 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0'
```

A writer implements `SilverShop\EInvoice\Writer\EInvoiceWriter` and reads the model (`SilverShop\EInvoice\Model\EInvoice`),
which has no syntax in it. A CII writer (Factur-X, ZUGFeRD, XRechnung CII) can be added that way without a change to the model.

## Extension points

- `updateEInvoiceData(array &$data, $document)` on `SilverShop\EInvoice\Build\EInvoiceBuilder`: change the data before it is
  recorded, such as the buyer's purchase order number (`orderReference`, BT-13) from a field of your orders.
- `EInvoiceBuilder.buyer_reference_field`: a field of the order for the buyer reference (BT-10). Empty: the order reference.
- `Injector` can replace `PartyBuilder`, `EInvoiceBuilder` and the writers.

## Validation

The test files of the module were checked against the UBL 2.1 schema (OASIS), the EN 16931 rules (CEN, validation 1.3.17) and the
Peppol BIS Billing 3.0 rules (OpenPEPPOL 3.1.0). Business invoices and credit notes pass all three; an e-invoice to a consumer
fails only the Peppol rule that asks for the customer's electronic address. The NLCIUS files pass the schema and the EN 16931
rules; the SI-UBL 2.0 rules were checked on the points where NLCIUS differs.

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.

## License

BSD-3-Clause. See [LICENSE](LICENSE).
