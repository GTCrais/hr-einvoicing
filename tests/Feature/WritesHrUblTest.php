<?php

use GTCrais\HrEInvoicing\Testing\UblSchema;
use GTCrais\HrEInvoicing\Tests\Fixtures\ExampleInvoiceBuilder;
use GTCrais\HrEInvoicing\Ubl\HrUbl;

function standardRate(float $percent): array
{
	return ['key' => 'S|' . $percent, 'id' => 'S', 'name' => 'HR:PDV' . rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.'), 'percent' => $percent, 'code' => null, 'reason' => null];
}

function exemption(?string $code, string $reason): array
{
	return ['key' => 'E|' . $code . '|' . $reason, 'id' => 'E', 'name' => 'HR:E', 'percent' => 0.0, 'code' => $code, 'reason' => $reason];
}

function outsideVat(string $reason): array
{
	return ['key' => 'O', 'id' => 'O', 'name' => 'HR:O', 'percent' => 0.0, 'code' => null, 'reason' => $reason];
}

/**
 * An invoice of a clinic in the VAT system to a company: an exempt examination and goods at two standard rates.
 */
function exampleInvoice(array $overrides = []): array
{
	return [...[
		'type' => HrUbl::TYPE_INVOICE,
		'profile' => HrUbl::PROFILE_INVOICE,
		'number' => '17/P1/1',
		'issuedAt' => '2026-10-23 10:15:00',
		'dueOn' => '2026-11-07',
		'vatRegistered' => true,
		'supplier' => ['oib' => '12345678903', 'name' => 'Poliklinika Primjer d.o.o.', 'street' => 'Ilica 1', 'city' => 'Zagreb', 'postalCode' => '10000', 'country' => 'HR'],
		'operator' => 'Ana Horvat',
		'customer' => ['oib' => '98765432106', 'name' => 'Tvrtka Kupac d.o.o.', 'street' => 'Vukovarska 10', 'city' => 'Split', 'postalCode' => '21000', 'country' => 'HR'],
		'iban' => 'HR12 1001 0051 8630 0016 0',
		'lines' => [
			['name' => 'Sistematski pregled', 'quantity' => 2, 'net' => 160.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132-1C', 'Oslobođeno PDV-a: zdravstvena usluga')],
			['name' => 'Krema za sunčanje', 'quantity' => 1, 'net' => 20.0, 'tax' => 5.0, 'kpd' => '20.42.19', 'category' => standardRate(25.0)],
			['name' => 'Laboratorijski nalaz', 'quantity' => 1, 'net' => 40.0, 'tax' => 2.0, 'kpd' => '86.90.15', 'category' => standardRate(5.0)],
		],
	], ...$overrides];
}

function exampleXpath(string $xml): DOMXPath
{
	$document = new DOMDocument;
	$document->loadXML($xml);
	$xpath = new DOMXPath($document);
	$xpath->registerNamespace('cn', HrUbl::CREDIT_NOTE_NAMESPACE);

	foreach (HrUbl::NAMESPACES as $prefix => $uri) {
		$xpath->registerNamespace($prefix === '' ? 'inv' : $prefix, $uri);
	}

	return $xpath;
}

it('writes an invoice the schema takes: the heading, both parties by OIB, VAT by category with the Croatian extension, and the lines', function () {
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice());
	$xpath = exampleXpath($xml);

	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('string(/inv:Invoice/cbc:CustomizationID)'))->toBe(HrUbl::CUSTOMIZATION_ID)
		->and($xpath->evaluate('string(/inv:Invoice/cbc:ProfileID)'))->toBe('P1')
		->and($xpath->evaluate('string(/inv:Invoice/cbc:IssueTime)'))->toBe('10:15:00')
		->and($xpath->evaluate('string(/inv:Invoice/cbc:InvoiceTypeCode)'))->toBe('380')
		->and($xpath->evaluate('string(/inv:Invoice/cac:AccountingSupplierParty/cac:Party/cbc:EndpointID/@schemeID)'))->toBe('9934')
		->and($xpath->evaluate('string(/inv:Invoice/cac:AccountingSupplierParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID)'))->toBe('HR12345678903')
		->and($xpath->evaluate('string(/inv:Invoice/cac:AccountingSupplierParty/cac:SellerContact/cbc:Name)'))->toBe('Ana Horvat')
		->and($xpath->evaluate('string(/inv:Invoice/cac:AccountingCustomerParty/cac:Party/cac:PartyIdentification/cbc:ID)'))->toBe('9934:98765432106')
		->and($xpath->evaluate('string(/inv:Invoice/cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID)'))->toBe('HR1210010051863000160')
		// Standard rates first, the highest first, then the exemption with its code and reason
		->and(collect(iterator_to_array($xpath->query('/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:Percent')))->map->textContent->all())->toBe(['25', '5', '0'])
		->and($xpath->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal[3]/cac:TaxCategory/cbc:TaxExemptionReasonCode)'))->toBe('VATEX-EU-132-1C')
		->and($xpath->evaluate('string(/inv:Invoice/cac:TaxTotal/cbc:TaxAmount)'))->toBe('7.00')
		->and($xpath->evaluate('count(//hrextac:HRFISK20Data/hrextac:HRTaxTotal/hrextac:HRTaxSubtotal)'))->toBe(3.0)
		->and($xpath->evaluate('string(/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount)'))->toBe('227.00')
		->and($xpath->evaluate('count(/inv:Invoice/cac:LegalMonetaryTotal/cbc:PrepaidAmount)'))->toBe(0.0)
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cbc:InvoicedQuantity)'))->toBe('2.000')
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cac:Price/cbc:PriceAmount)'))->toBe('80.000000')
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cac:Item/cac:CommodityClassification/cbc:ItemClassificationCode/@listID)'))->toBe('CG');

	// The rules forbid empty elements; only the signature block is left for the intermediary to fill
	expect(collect(iterator_to_array($xpath->query('//*[not(node())]')))->map->localName->all())->toBe(['SignatureInformation']);
});

it('writes an issuer outside the VAT system as Moj-eRačun\'s example does: both parties by OIB under the FRE scheme, every line outside the scope of VAT with no rate, its amount out of scope in the Croatian extension', function () {
	$reason = 'Obveznik nije u sustavu PDV-a';
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice([
		'vatRegistered' => false,
		'lines' => [
			['name' => 'Sistematski pregled', 'quantity' => 1, 'net' => 80.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => outsideVat($reason)],
			['name' => 'Krema za sunčanje', 'quantity' => 2, 'net' => 45.0, 'tax' => 0.0, 'kpd' => '20.42.19', 'category' => outsideVat($reason)],
		],
	]));
	$xpath = exampleXpath($xml);

	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('string(//cac:AccountingSupplierParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID)'))->toBe('12345678903')
		->and($xpath->evaluate('string(//cac:AccountingSupplierParty/cac:Party/cac:PartyTaxScheme/cac:TaxScheme/cbc:ID)'))->toBe('FRE')
		// No buyer VAT identifier on an invoice outside the scope of VAT (BR-O-02)
		->and($xpath->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID)'))->toBe('98765432106')
		->and($xpath->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cac:PartyTaxScheme/cac:TaxScheme/cbc:ID)'))->toBe('FRE')
		// One breakdown, O, with its reason; the lines O with no rate (BR-O-05)
		->and($xpath->evaluate('count(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal)'))->toBe(1.0)
		->and($xpath->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:ID)'))->toBe('O')
		->and($xpath->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxableAmount)'))->toBe('125.00')
		->and($xpath->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReason)'))->toBe($reason)
		->and($xpath->evaluate('count(/inv:Invoice/cac:InvoiceLine/cac:Item/cac:ClassifiedTaxCategory[cbc:ID="O"][cbc:Name="HR:O"])'))->toBe(2.0)
		->and($xpath->evaluate('count(/inv:Invoice/cac:InvoiceLine/cac:Item/cac:ClassifiedTaxCategory/cbc:Percent)'))->toBe(0.0)
		->and($xpath->evaluate('string(//hrextac:HRTaxSubtotal/hrextac:HRTaxCategory/cbc:Name)'))->toBe('HR:O')
		->and($xpath->evaluate('string(//hrextac:HRLegalMonetaryTotal/cbc:TaxExclusiveAmount)'))->toBe('0.00')
		->and($xpath->evaluate('string(//hrextac:HRLegalMonetaryTotal/hrextac:OutOfScopeOfVATAmount)'))->toBe('125.00')
		->and($xpath->evaluate('count(//cbc:TaxExemptionReasonCode)'))->toBe(0.0);
});

it('names a Croatian buyer by its VAT identifier, HR and its OIB, on an invoice at standard rates and on one all exempt', function () {
	// HR-BR-S-1 and HR-BR-E-1 ask for it whether or not the buyer is in the VAT system; the intermediaries' validators
	// refuse the invoice without it, or with the OIB under the FRE scheme
	$exempt = exampleInvoice(['lines' => [
		['name' => 'Sistematski pregled', 'quantity' => 1, 'net' => 80.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132-1C', 'Oslobođeno PDV-a: zdravstvena usluga')],
	]]);

	foreach ([exampleInvoice(), $exempt] as $invoice) {
		$xpath = exampleXpath((new ExampleInvoiceBuilder)->build($invoice));

		expect($xpath->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID)'))->toBe('HR98765432106')
			->and($xpath->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cac:PartyTaxScheme/cac:TaxScheme/cbc:ID)'))->toBe('VAT');
	}
});

it('gives lines exempt on different grounds one breakdown naming every ground, each line keeping its own', function () {
	$health = 'Oslobođeno PDV-a prema čl. 39. Zakona o PDV-u';
	$outside = 'Oslobođeno PDV-a prema čl. 40. Zakona o PDV-u';
	$build = fn (array $lines) => (new ExampleInvoiceBuilder)->build(exampleInvoice(['lines' => $lines]));

	$xml = $build([
		['name' => 'Sistematski pregled', 'quantity' => 1, 'net' => 80.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132', $health)],
		['name' => 'Krema za sunčanje', 'quantity' => 2, 'net' => 45.0, 'tax' => 0.0, 'kpd' => '20.42.19', 'category' => exemption(null, $outside)],
		['name' => 'Kontrolni pregled', 'quantity' => 1, 'net' => 40.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132', $health)],
	]);
	$xpath = exampleXpath($xml);

	// Exactly one breakdown for the exemption (EN 16931 BR-E-01) over every exempt line (BR-E-08), in the extension too;
	// the code only one of the grounds has is left to its lines
	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('count(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal)'))->toBe(1.0)
		->and($xpath->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxableAmount)'))->toBe('165.00')
		->and($xpath->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReason)'))->toBe($health . '; ' . $outside)
		->and($xpath->evaluate('count(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReasonCode)'))->toBe(0.0)
		->and($xpath->evaluate('count(//hrextac:HRTaxTotal/hrextac:HRTaxSubtotal)'))->toBe(1.0)
		->and($xpath->evaluate('string(//hrextac:HRTaxSubtotal/cbc:TaxableAmount)'))->toBe('165.00')
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cac:Item/cac:ClassifiedTaxCategory/cbc:TaxExemptionReasonCode)'))->toBe('VATEX-EU-132')
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[2]/cac:Item/cac:ClassifiedTaxCategory/cbc:TaxExemptionReason)'))->toBe($outside);

	// Lines that share their ground and code keep both on the one breakdown
	$shared = exampleXpath($build([
		['name' => 'Sistematski pregled', 'quantity' => 1, 'net' => 80.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132', $health)],
		['name' => 'Kontrolni pregled', 'quantity' => 1, 'net' => 40.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132', $health)],
	]));

	expect($shared->evaluate('count(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal)'))->toBe(1.0)
		->and($shared->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReasonCode)'))->toBe('VATEX-EU-132')
		->and($shared->evaluate('string(/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReason)'))->toBe($health);
});

it('leaves the Croatian extension out when every line is at a standard rate', function () {
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice(['lines' => [
		['name' => 'Krema za sunčanje', 'quantity' => 1, 'net' => 20.0, 'tax' => 5.0, 'kpd' => '20.42.19', 'category' => standardRate(25.0)],
	]]));

	expect(UblSchema::errors($xml))->toBe([])
		->and(exampleXpath($xml)->evaluate('count(//hrextac:HRFISK20Data)'))->toBe(0.0);
});

it('states an issuer\'s cash-basis VAT first in the Croatian extension, at standard rates too, and never for an issuer outside the VAT system', function () {
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice(['cashBasis' => true, 'lines' => [
		['name' => 'Krema za sunčanje', 'quantity' => 1, 'net' => 20.0, 'tax' => 5.0, 'kpd' => '20.42.19', 'category' => standardRate(25.0)],
	]]));
	$xpath = exampleXpath($xml);
	$outside = (new ExampleInvoiceBuilder)->build(exampleInvoice(['cashBasis' => true, 'vatRegistered' => false, 'lines' => [
		['name' => 'Sistematski pregled', 'quantity' => 1, 'net' => 80.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => outsideVat('Obveznik nije u sustavu PDV-a')],
	]]));

	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('string(//hrextac:HRFISK20Data/*[1][self::hrextac:HRObracunPDVPoNaplati])'))->toBe(HrUbl::CASH_BASIS_NOTE)
		->and($xpath->evaluate('string(//hrextac:HRFISK20Data/hrextac:HRTaxTotal/cbc:TaxAmount)'))->toBe('5.00')
		->and(UblSchema::errors($outside))->toBe([])
		->and(exampleXpath($outside)->evaluate('count(//hrextac:HRObracunPDVPoNaplati)'))->toBe(0.0);
});

it('writes a storno that points back at the invoice, and an advance with what was paid before', function () {
	$storno = (new ExampleInvoiceBuilder)->build(exampleInvoice([
		'type' => HrUbl::TYPE_CORRECTIVE,
		'profile' => HrUbl::PROFILE_CORRECTIVE,
		'number' => '18/P1/1',
		'dueOn' => null,
		'refersTo' => ['number' => '17/P1/1', 'issueDate' => '2026-10-23'],
		'lines' => [
			['name' => 'Krema za sunčanje', 'quantity' => -1, 'net' => -20.0, 'tax' => -5.0, 'kpd' => '20.42.19', 'category' => standardRate(25.0)],
		],
	]));
	$advance = (new ExampleInvoiceBuilder)->build(exampleInvoice([
		'type' => HrUbl::TYPE_ADVANCE,
		'profile' => HrUbl::PROFILE_ADVANCE,
		'number' => '19/P1/1',
		'dueOn' => '2026-10-23',
		'prepaid' => 125.0,
		'lines' => [
			['name' => 'Predujam za zahvat', 'quantity' => 1, 'net' => 100.0, 'tax' => 25.0, 'kpd' => null, 'category' => standardRate(25.0)],
		],
	]));
	$stornoXpath = exampleXpath($storno);
	$advanceXpath = exampleXpath($advance);

	expect(UblSchema::errors($storno))->toBe([])
		->and($stornoXpath->evaluate('string(/inv:Invoice/cbc:InvoiceTypeCode)'))->toBe('384')
		->and($stornoXpath->evaluate('string(/inv:Invoice/cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID)'))->toBe('17/P1/1')
		->and($stornoXpath->evaluate('count(/inv:Invoice/cbc:DueDate)'))->toBe(0.0)
		->and($stornoXpath->evaluate('string(/inv:Invoice/cac:InvoiceLine/cbc:InvoicedQuantity)'))->toBe('-1.000')
		->and($stornoXpath->evaluate('string(/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount)'))->toBe('-25.00')
		->and(UblSchema::errors($advance))->toBe([])
		->and($advanceXpath->evaluate('string(/inv:Invoice/cbc:ProfileID)'))->toBe('P4')
		->and($advanceXpath->evaluate('string(/inv:Invoice/cac:LegalMonetaryTotal/cbc:PrepaidAmount)'))->toBe('125.00')
		->and($advanceXpath->evaluate('string(/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount)'))->toBe('0.00')
		->and($advanceXpath->evaluate('count(//cac:CommodityClassification)'))->toBe(0.0);
});

it('writes a credit note as a CreditNote document, which the credit note schema takes', function () {
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice([
		'type' => HrUbl::TYPE_CREDIT_NOTE,
		'profile' => HrUbl::PROFILE_CREDIT_NOTE,
		'number' => '20/P1/1',
		'refersTo' => ['number' => '17/P1/1', 'issueDate' => '2026-10-23'],
		'lines' => [
			['name' => 'Sistematski pregled', 'quantity' => 1, 'net' => 80.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132-1C', 'Oslobođeno PDV-a: zdravstvena usluga')],
		],
	]));
	$xpath = exampleXpath($xml);

	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('string(/cn:CreditNote/cbc:CreditNoteTypeCode)'))->toBe('381')
		->and($xpath->evaluate('string(/cn:CreditNote/cac:CreditNoteLine/cbc:CreditedQuantity)'))->toBe('1.000')
		->and($xpath->evaluate('count(/cn:CreditNote/cac:Delivery)'))->toBe(0.0);
});

it('writes text as XML 1.0 takes it, a pasted line break as a space and every character XML forbids left out, and leaves a value of only blanks out, so the document parses and holds to the schema', function () {
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice([
		'customer' => ['oib' => '98765432106', 'name' => "Tvrtka\x01 Kupac\u{FFFE} d.o.o.\x1F", 'street' => " \t\v ", 'city' => "Split\fZapad", 'postalCode' => '21000', 'country' => 'HR'],
		'lines' => [
			// Word's line break (U+000B), a noncharacter, and a NUL in the exemption's reason
			['name' => "Pregled\vkože\u{FFFF}", 'quantity' => 1, 'net' => 80.0, 'tax' => 0.0, 'kpd' => '86.22.19', 'category' => exemption('VATEX-EU-132-1C', "Oslobođeno PDV-a:\x00 zdravstvena usluga")],
			// A byte that is no UTF-8 (Windows-1250's "č")
			['name' => "Krema \xE8 za sunčanje", 'quantity' => 1, 'net' => 20.0, 'tax' => 5.0, 'kpd' => '20.42.19', 'category' => standardRate(25.0)],
		],
	]));
	$xpath = exampleXpath($xml);

	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cac:Item/cbc:Name)'))->toBe('Pregled kože')
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cac:Item/cac:ClassifiedTaxCategory/cbc:TaxExemptionReason)'))->toBe('Oslobođeno PDV-a: zdravstvena usluga')
		->and($xpath->evaluate('string(/inv:Invoice/cac:InvoiceLine[2]/cac:Item/cbc:Name)'))->toBe('Krema ? za sunčanje')
		->and($xpath->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cac:PartyLegalEntity/cbc:RegistrationName)'))->toBe('Tvrtka Kupac d.o.o.')
		->and($xpath->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cac:PostalAddress/cbc:CityName)'))->toBe('Split Zapad')
		->and($xpath->evaluate('count(//cac:AccountingCustomerParty/cac:Party/cac:PostalAddress/cbc:StreetName)'))->toBe(0.0)
		->and(collect(iterator_to_array($xpath->query('//*[not(node())]')))->map->localName->all())->toBe(['SignatureInformation']);
});

it('leaves out a part none of whose elements was written, and a reference without the number it refers by, so the document holds to the schema, but refuses a payment by transfer without the IBAN it is paid to', function () {
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice([
		'refersTo' => ['number' => ' ', 'issueDate' => '2026-10-23'],
		'operatorOib' => '',
		'operator' => '',
		'deliveredOn' => '',
		'lines' => [
			['name' => 'Krema za sunčanje', 'quantity' => 1, 'net' => 20.0, 'tax' => 5.0, 'kpd' => '', 'category' => standardRate(25.0)],
		],
	]));
	$xpath = exampleXpath($xml);

	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('count(//cac:BillingReference)'))->toBe(0.0)
		->and($xpath->evaluate('count(//cac:SellerContact)'))->toBe(0.0)
		->and($xpath->evaluate('count(//cac:Delivery)'))->toBe(0.0)
		->and($xpath->evaluate('count(//cac:CommodityClassification)'))->toBe(0.0)
		// What was written of a part stays
		->and($xpath->evaluate('count(/inv:Invoice/cac:AccountingSupplierParty/cac:Party)'))->toBe(1.0)
		->and(collect(iterator_to_array($xpath->query('//*[not(node())]')))->map->localName->all())->toBe(['SignatureInformation'])
		// A credit transfer (code 30) names the account it is paid to
		->and(fn () => (new ExampleInvoiceBuilder)->build(exampleInvoice(['iban' => " \t "])))->toThrow(InvalidArgumentException::class, 'EN 16931 BR-61');
});

it('says what the schema has against a document that breaks it', function () {
	expect(UblSchema::errors('<Invoice xmlns="' . HrUbl::NAMESPACES[''] . '"/>'))->not->toBe([])
		->and(UblSchema::errors('<CreditNote xmlns="' . HrUbl::CREDIT_NOTE_NAMESPACE . '"><Unknown/></CreditNote>'))->not->toBe([]);
});

it('names a buyer that receives e-invoices by business unit by its unit\'s code beside its OIB, the endpoint staying the OIB, as the HR CIUS\'s example has it', function () {
	$customer = exampleInvoice()['customer'];
	$identifier = fn (array $party) => exampleXpath((new ExampleInvoiceBuilder)->build(exampleInvoice(['customer' => $party])))->evaluate('string(/inv:Invoice/cac:AccountingCustomerParty/cac:Party/cac:PartyIdentification/cbc:ID)');
	$xml = (new ExampleInvoiceBuilder)->build(exampleInvoice(['customer' => [...$customer, 'businessUnit' => '1200']]));
	$xpath = exampleXpath($xml);

	expect(UblSchema::errors($xml))->toBe([])
		->and($xpath->evaluate('string(/inv:Invoice/cac:AccountingCustomerParty/cac:Party/cac:PartyIdentification/cbc:ID)'))->toBe('9934:98765432106::HR99:1200')
		->and($xpath->evaluate('string(/inv:Invoice/cac:AccountingCustomerParty/cac:Party/cbc:EndpointID)'))->toBe('98765432106')
		// The whole address as an intermediary lists it, blanks around it, or none at all
		->and($identifier([...$customer, 'businessUnit' => ' 9934:98765432106::HR99:1200 ']))->toBe('9934:98765432106::HR99:1200')
		->and($identifier([...$customer, 'businessUnit' => null]))->toBe('9934:98765432106')
		->and($identifier([...$customer, 'businessUnit' => '']))->toBe('9934:98765432106')
		->and(HrUbl::businessUnitCode('9934:98765432106::HR99:1200', '98765432106'))->toBe('1200');

	// Never another company's unit, nor a code that would break the address
	expect(fn () => $identifier([...$customer, 'businessUnit' => '9934:12345678903::HR99:1200']))->toThrow(InvalidArgumentException::class, 'is not one of the company 98765432106')
		->and(fn () => $identifier([...$customer, 'businessUnit' => 'PJ 12']))->toThrow(InvalidArgumentException::class, 'no space or colon')
		->and(fn () => $identifier([...$customer, 'businessUnit' => 'HR99:12']))->toThrow(InvalidArgumentException::class, 'no space or colon');
});

it('states what a company says of itself beside its name after the seller\'s name and OIB, word for word, and writes no element for a blank one, for none, or for the buyer', function () {
	['supplier' => $supplier, 'customer' => $customer] = exampleInvoice();
	$information = 'Trgovački sud u Zagrebu, MBS 080000000 · Temeljni kapital 2.500,00 EUR, uplaćen u cijelosti · Banka: Primjer & sin <banka> d.d.';
	// The buyer has no such term in EN 16931, so one given with it is not written
	$build = fn (array $seller) => (new ExampleInvoiceBuilder)->build(exampleInvoice(['supplier' => $seller, 'customer' => [...$customer, 'legalInformation' => $information]]));
	$legalEntity = fn (string $xml, string $party) => collect(iterator_to_array(exampleXpath($xml)->query('/inv:Invoice/cac:' . $party . '/cac:Party/cac:PartyLegalEntity/*')))
		->mapWithKeys(fn (DOMElement $element) => [$element->nodeName => $element->textContent])->all();
	$nameAndOib = ['cbc:RegistrationName' => 'Poliklinika Primjer d.o.o.', 'cbc:CompanyID' => '12345678903'];

	$stated = $build([...$supplier, 'legalInformation' => $information]);

	// Compared with their order, which is the one the schema asks for
	expect(UblSchema::errors($stated))->toBe([])
		->and($legalEntity($stated, 'AccountingSupplierParty'))->toBe([...$nameAndOib, 'cbc:CompanyLegalForm' => $information])
		->and($legalEntity($stated, 'AccountingCustomerParty'))->toBe(['cbc:RegistrationName' => 'Tvrtka Kupac d.o.o.', 'cbc:CompanyID' => '98765432106']);

	foreach (['blank' => [...$supplier, 'legalInformation' => " \t "], 'missing' => $supplier] as $which => $seller) {
		$unstated = $build($seller);

		expect(UblSchema::errors($unstated))->toBe([], $which)
			->and($legalEntity($unstated, 'AccountingSupplierParty'))->toBe($nameAndOib, $which);
	}
});
