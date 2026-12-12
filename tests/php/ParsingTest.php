<?php

namespace SilverShop\EInvoice\Tests;

use SilverShop\EInvoice\Build\BankAccount;
use SilverShop\EInvoice\Build\Identifiers;
use SilverShop\EInvoice\Build\NetAllocation;
use SilverShop\EInvoice\Build\Numbers;
use SilverShop\EInvoice\Build\PartyBuilder;
use SilverShop\EInvoice\Build\UnitCodes;
use SilverShop\EInvoice\Model\Identifier;
use SilverStripe\Dev\SapphireTest;

/**
 * The parts that need no shop: dividing an amount, identifiers per country, IBANs, units and numbers.
 */
class ParsingTest extends SapphireTest
{
    public function testAllocationAddsUp(): void
    {
        // 25.83 over a book (25.00) and its part of the shipping (3.16), both with VAT.
        $this->assertSame(['item-1' => 2293, 'cost-2' => 290], NetAllocation::allocate(2583, ['item-1' => 25.00, 'cost-2' => 3.16]));
        // With a discount, below zero.
        $parts = NetAllocation::allocate(4132, ['item-1' => 30.0, 'item-2' => 25.0, 'discount' => -5.0]);
        $this->assertSame(4132, array_sum($parts));
        $this->assertLessThan(0, $parts['discount']);
        // Thirds: the cent that is left goes to one of them, never more than one.
        $this->assertSame(['a' => 34, 'b' => 33, 'c' => 33], NetAllocation::allocate(100, ['a' => 1.0, 'b' => 1.0, 'c' => 1.0]));
        // Nothing to divide by: the biggest takes it.
        $this->assertSame(['a' => 0, 'b' => 7, 'c' => 0], NetAllocation::allocate(7, ['a' => 1.0, 'b' => -2.0, 'c' => 1.0]));
        $this->assertSame([], NetAllocation::allocate(5, []));
    }

    public function testEndpoints(): void
    {
        $this->assertSame('0208:0123456749', Identifiers::endpoint('BE', '0123.456.749', 'BE0123456749')?->participant());
        $this->assertSame('0208:0123456749', Identifiers::endpoint('BE', '', 'BE 0123.456.749')?->participant());
        // An old Belgian number of nine digits.
        $this->assertSame('0208:0123456749', Identifiers::endpoint('BE', '', 'BE123456749')?->participant());
        $this->assertSame('0106:81234567', Identifiers::endpoint('NL', '8123 4567', 'NL859012345B01')?->participant());
        $this->assertSame('9944:NL859012345B01', Identifiers::endpoint('NL', '', 'nl859012345b01')?->participant());
        $this->assertSame('9930:DE123456789', Identifiers::endpoint('DE', 'HRB 12345', 'DE123456789')?->participant());
        $this->assertSame('9933:EL123456789', Identifiers::endpoint('GR', '', 'EL123456789')?->participant());
        $this->assertSame('0009:34567890100012', Identifiers::endpoint('FR', '345 678 901 00012', 'FR40345678901')?->participant());
        $this->assertNull(Identifiers::endpoint('DE', 'HRB 12345', ''));
        $this->assertNull(Identifiers::endpoint('US', '', ''));
    }

    public function testLegalIdentifiers(): void
    {
        $this->assertSame('0106:81234567', Identifiers::legal('NL', '81234567', '')?->participant());
        $this->assertSame('0208:0123456749', Identifiers::legal('BE', '', 'BE0123456749')?->participant());
        $this->assertSame('0002:345678901', Identifiers::legal('FR', '345 678 901 00012', '')?->participant());
        // No scheme for a German register number.
        $legal = Identifiers::legal('DE', 'HRB 123456 B', 'DE123456789');
        $this->assertSame('HRB 123456 B', $legal?->value);
        $this->assertNull($legal?->scheme);
    }

    public function testParticipantIdentifiers(): void
    {
        $this->assertSame('0208:0123456749', Identifier::parse('iso6523-actorid-upis::0208:0123456749')?->participant());
        $this->assertSame('9944', Identifier::parse(' 9944:NL859012345B01 ')?->scheme);
        $this->assertNull(Identifier::parse('BE0123456749'));
        $this->assertNull(Identifier::parse(''));
    }

    public function testBankAccounts(): void
    {
        $this->assertSame(['iban' => 'NL91ABNA0417164300', 'bic' => null], BankAccount::find('NL91 ABNA 0417 1643 00 t.n.v. Voorbeeld B.V.'));
        $this->assertSame(
            ['iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX'],
            BankAccount::find('IBAN DE89 3704 0044 0532 0130 00, BIC COBADEFFXXX')
        );
        $this->assertSame('BE68539007547034', BankAccount::find('Rekening: BE68 5390 0754 7034')['iban'] ?? null);
        $this->assertNull(BankAccount::find('NL91 ABNA 0417 1643 01'), 'A wrong check digit');
        $this->assertNull(BankAccount::find('Pay with iDEAL'));
    }

    public function testUnitsAndNumbers(): void
    {
        $this->assertSame('C62', UnitCodes::of('3'));
        $this->assertSame('C62', UnitCodes::of(''));
        $this->assertSame('KGM', UnitCodes::of('2,5 kg'));
        $this->assertSame('MTK', UnitCodes::of('1.375 m²'));
        $this->assertSame('C62', UnitCodes::of('3 boxes'));

        $this->assertSame('21', Numbers::percent(0.21));
        $this->assertSame('5.5', Numbers::percent(0.055));
        $this->assertSame('0', Numbers::percent(0.0));
        $this->assertSame('2.375', Numbers::quantity(2.375));
        $this->assertSame('3', Numbers::quantity(3.0));
        $this->assertSame('10.00', Numbers::price(10.0));
        $this->assertSame('8.2645', Numbers::price(8.26446));
    }

    public function testFreeTextAddress(): void
    {
        $address = PartyBuilder::parseAddress("Old Street 1\n1000 AA Oldtown\nNetherlands", 'NL');
        $this->assertSame('Old Street 1', $address?->street);
        $this->assertSame('1000 AA', $address?->postalCode);
        $this->assertSame('Oldtown', $address?->city);
        $this->assertSame('NL', $address?->country);

        $address = PartyBuilder::parseAddress("12, Grand-Rue\nL-1660 Luxembourg", 'LU');
        $this->assertSame('1660', $address?->postalCode);
        $this->assertSame('Luxembourg', $address?->city);
    }
}
