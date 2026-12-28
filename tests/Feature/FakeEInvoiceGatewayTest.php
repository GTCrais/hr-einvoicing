<?php

use GTCrais\HrEInvoicing\Contracts\EInvoiceGateway;
use GTCrais\HrEInvoicing\Contracts\FiscalizesAgain;
use GTCrais\HrEInvoicing\Contracts\ListsBusinessUnits;
use GTCrais\HrEInvoicing\DocumentStatus;
use GTCrais\HrEInvoicing\Exceptions\EInvoiceRefusedException;
use GTCrais\HrEInvoicing\Exceptions\EInvoiceUnavailableException;
use GTCrais\HrEInvoicing\Exceptions\PaymentReportRefusedException;
use GTCrais\HrEInvoicing\FiscalizationStatus;
use GTCrais\HrEInvoicing\GatewayManager;
use GTCrais\HrEInvoicing\Testing\FakeEInvoiceGateway;
use GTCrais\HrEInvoicing\Testing\FakeIntermediary;
use Illuminate\Support\Carbon;

it('keeps what was sent and reported, and answers with the standing a test set and the tax authority answer to the payment', function () {
	$this->travelTo(Carbon::parse('2026-10-22 10:00:00', 'UTC'));
	$gateway = new FakeEInvoiceGateway;

	$sent = $gateway->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>');
	$gateway->setStatus($sent['electronicId'], DocumentStatus::DELIVERED, FiscalizationStatus::FAILED, 'S005 Poruka nije u skladu s XML shemom');
	$gateway->reportPayment($sent['electronicId'], '2026-10-22', 125.0);
	$gateway->ping();
	// The identifier the fake made up for the report
	$reference = $gateway->status('1001')['paymentReportList'][0]['reference'];

	expect($sent)->toBe(['electronicId' => '1001', 'status' => DocumentStatus::SENT])
		->and($gateway->sent)->toHaveCount(1)
		->and($gateway->status('1001'))->toBe(['status' => DocumentStatus::DELIVERED, 'fiscalization' => FiscalizationStatus::FAILED, 'error' => 'S005 Poruka nije u skladu s XML shemom', 'payment' => FiscalizationStatus::FISCALIZED, 'paymentError' => null, 'paymentReports' => 1, 'answersError' => null, 'rejectionReason' => null, 'fiscalizationError' => 'S005 Poruka nije u skladu s XML shemom', 'deliveryRetriesUntil' => null, 'accepted' => false, 'paymentReportList' => [
			['at' => '2026-10-22T12:00:00.000000+02:00', 'status' => FiscalizationStatus::FISCALIZED, 'error' => null, 'reference' => $reference, 'amount' => 125.0],
		], 'paymentReportTimesAreReceipt' => true])
		// One it never sent, nor was given a standing for, it does not know, as the real ones
		->and(fn () => $gateway->status('1002'))->toThrow(RuntimeException::class, 'The intermediary does not know the document 1002.')
		->and(fn () => $gateway->reportPayment('1002', '2026-10-22', 10.0))->toThrow(RuntimeException::class, 'The intermediary does not know the document 1002.')
		->and($gateway->payments)->toBe([['electronicId' => '1001', 'paidOn' => '2026-10-22', 'amount' => 125.0, 'intermediary' => null, 'environment' => null]])
		->and($gateway->pings)->toBe(1);

	// Asked to fiscalize again, it waits for the tax authority's answer once more
	$gateway->fiscalizeAgain('1001');

	expect($gateway->refiscalized)->toBe(['1001'])
		->and($gateway->status('1001')['fiscalization'])->toBe(FiscalizationStatus::WAITING);

	// A fiscalization taken stays taken whatever a later request says, as ePoslovanje's standing reads
	$gateway->setStatus('1001', DocumentStatus::DELIVERED, FiscalizationStatus::FISCALIZED);
	$gateway->fiscalizeAgain('1001');

	expect($gateway->refiscalized)->toBe(['1001', '1001'])
		->and($gateway->status('1001')['fiscalization'])->toBe(FiscalizationStatus::FISCALIZED);
});

it('fails, refuses and loses answers when told to, and finds a document whose answer was lost by its own number only', function () {
	$gateway = new FakeEInvoiceGateway;

	$gateway->failNext();
	$gateway->refuseNext();
	$gateway->unavailableNext();

	expect(fn () => $gateway->send('<Invoice/>'))->toThrow(RuntimeException::class, 'cURL error 28: Connection timed out')
		->and(fn () => $gateway->send('<Invoice/>'))->toThrow(EInvoiceRefusedException::class)
		->and(fn () => $gateway->ping())->toThrow(EInvoiceUnavailableException::class);

	$gateway->loseNextAnswer();

	expect(fn () => $gateway->send('<Invoice><cbc:ID>7/P1/1</cbc:ID></Invoice>'))->toThrow(RuntimeException::class, 'Operation timed out')
		->and($gateway->sentDocument('7/P1/1', Carbon::now()))->toBe(['electronicId' => '1001', 'status' => DocumentStatus::SENT])
		->and($gateway->sentDocument('8/P1/1', Carbon::now()))->toBeNull();

	// A storno sent later names the invoice in its billing reference, which is not its own number
	$gateway->send('<Invoice><cbc:ID>9/P1/1</cbc:ID><cac:BillingReference><cac:InvoiceDocumentReference><cbc:ID>7/P1/1</cbc:ID></cac:InvoiceDocumentReference></cac:BillingReference></Invoice>');

	expect($gateway->sentDocument('7/P1/1', Carbon::now())['electronicId'])->toBe('1001')
		// Nor is one sent before the day before the first try looked for
		->and($gateway->sentDocument('7/P1/1', Carbon::now()->addDays(3)))->toBeNull();

	// The same number of the next year's document is told apart by the day of issue
	$gateway->send('<Invoice><cbc:ID>11/P1/1</cbc:ID><cbc:IssueDate>2026-12-30</cbc:IssueDate></Invoice>');
	$gateway->send('<Invoice><cbc:ID>11/P1/1</cbc:ID><cbc:IssueDate>2027-01-05</cbc:IssueDate></Invoice>');

	expect($gateway->sentDocument('11/P1/1', Carbon::now(), '2026-12-30')['electronicId'])->toBe('1003')
		->and($gateway->sentDocument('11/P1/1', Carbon::now())['electronicId'])->toBe('1004')
		->and($gateway->sentDocument('11/P1/1', Carbon::now(), '2026-12-29'))->toBeNull();

	$gateway->setStatus('1001', DocumentStatus::REFUSED, error: 'HTTP 400: [HR-BR-37]');

	expect($gateway->sentDocument('7/P1/1', Carbon::now()))->toBe(['electronicId' => '1001', 'status' => DocumentStatus::REFUSED]);

	$gateway->reset();

	expect($gateway->sent)->toBe([])
		->and($gateway->sendStatus)->toBe(DocumentStatus::SENT);
});

it('counts the payment reports it holds of each document, one whose answer it lost included, and leaves them unknown while the answers cannot be read', function () {
	$gateway = new FakeEInvoiceGateway;
	$first = $gateway->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>')['electronicId'];
	$second = $gateway->send('<Invoice><cbc:ID>2/P1/1</cbc:ID></Invoice>')['electronicId'];

	$gateway->reportPayment($first, '2026-10-22', 125.0);
	$gateway->loseNextPaymentAnswer();

	expect(fn () => $gateway->reportPayment($first, '2026-10-22', -125.0))->toThrow(RuntimeException::class, 'Operation timed out')
		->and($gateway->status($first)['paymentReports'])->toBe(2)
		->and($gateway->status($second)['paymentReports'])->toBe(0)
		->and(array_column($gateway->payments, 'amount'))->toBe([125.0, -125.0]);

	// A standing set later keeps the count, unless it names one
	$gateway->setStatus($first, DocumentStatus::DELIVERED, FiscalizationStatus::FISCALIZED);
	$gateway->setStatus($second, DocumentStatus::DELIVERED, paymentReports: 3);

	expect($gateway->status($first)['paymentReports'])->toBe(2)
		->and($gateway->status($second)['paymentReports'])->toBe(3);

	$gateway->setStatus($first, DocumentStatus::DELIVERED, answersError: 'HTTP 503: Service Unavailable');

	expect($gateway->status($first)['paymentReports'])->toBeNull();
});

it('refuses the next payment report at once when told to, as Moj-eRačun answers, still counting it, and answers the others later as paymentAnswer says', function () {
	$gateway = new FakeEInvoiceGateway;
	$electronicId = $gateway->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>')['electronicId'];
	$gateway->refusePaymentNext();

	expect(fn () => $gateway->reportPayment($electronicId, '2026-10-22', 125.0))->toThrow(PaymentReportRefusedException::class, 'HTTP 400: S006 Pristupna točka nije ovlaštena za dostavu podataka')
		->and($gateway->status($electronicId))->toMatchArray(['payment' => FiscalizationStatus::FAILED, 'paymentError' => 'S006 Pristupna točka nije ovlaštena za dostavu podataka', 'paymentReports' => 1])
		->and($gateway->payments)->toHaveCount(1);

	// Made again, it is taken and answered later, the ePoslovanje way
	$gateway->reportPayment($electronicId, '2026-10-22', 125.0);

	expect($gateway->status($electronicId))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentError' => null, 'paymentReports' => 2]);
});

/**
 * A fake that holds one delivered document, 1001, whose payments a test reports.
 */
function fakeWithDocument(): FakeEInvoiceGateway
{
	$gateway = new FakeEInvoiceGateway;
	$gateway->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>');
	$gateway->setStatus('1001', DocumentStatus::DELIVERED, FiscalizationStatus::FISCALIZED);

	return $gateway;
}

/**
 * The payment reports the fake lists of its document, each as the given fields alone.
 *
 * @return list<list<mixed>>
 */
function listedPayments(FakeEInvoiceGateway $gateway, string ...$fields): array
{
	return array_map(fn (array $report) => array_map(fn (string $field) => $report[$field], $fields), $gateway->status('1001')['paymentReportList']);
}

it('lists each payment report with the moment it took it by its own clock, whatever is answered later, its answer, its amount and an identifier of its own', function () {
	$this->travelTo(Carbon::parse('2026-12-28 09:00:00', 'UTC'));
	$gateway = fakeWithDocument();

	$gateway->refusePaymentNext('S007 OIB iz zahtjeva nije formalno ispravan');
	rescue(fn () => $gateway->reportPayment('1001', '2026-12-28', 125.0), report: false);

	// The intermediary's clock a minute and a half ahead, then as far behind
	$this->travelTo(Carbon::parse('2026-12-28 09:10:00', 'UTC'));
	$gateway->paymentClockSeconds = 90;
	$gateway->loseNextPaymentAnswer();
	rescue(fn () => $gateway->reportPayment('1001', '2026-12-28', 125.0), report: false);

	$this->travelTo(Carbon::parse('2026-12-28 09:20:00', 'UTC'));
	$gateway->paymentClockSeconds = -90;
	$gateway->paymentAnswer = null;
	$gateway->reportPayment('1001', '2026-12-28', -125.0);

	expect(listedPayments($gateway, 'at', 'status', 'error', 'amount'))->toBe([
		['2026-12-28T10:00:00.000000+01:00', FiscalizationStatus::FAILED, 'S007 OIB iz zahtjeva nije formalno ispravan', 125.0],
		['2026-12-28T10:11:30.000000+01:00', FiscalizationStatus::FISCALIZED, null, 125.0],
		// Taken with no answer: waited for
		['2026-12-28T10:18:30.000000+01:00', FiscalizationStatus::WAITING, null, -125.0],
	]);

	$references = array_column($gateway->status('1001')['paymentReportList'], 'reference');

	expect($references)->each->toBeUuid()
		->and(array_unique($references))->toHaveCount(3);

	// Answered ten minutes later, it keeps the moment it was taken at
	$this->travelTo(Carbon::parse('2026-12-28 09:30:00', 'UTC'));
	$gateway->setStatus('1001', DocumentStatus::DELIVERED, payment: FiscalizationStatus::FISCALIZED);

	expect(listedPayments($gateway, 'at', 'status')[2])->toBe(['2026-12-28T10:18:30.000000+01:00', FiscalizationStatus::FISCALIZED]);

	// Its clock set right after it ran three hours ahead: listed by the moment, not in the order taken
	$gateway->paymentClockSeconds = 10800;
	$gateway->reportPayment('1001', '2026-12-28', 125.0);
	$gateway->paymentClockSeconds = 0;
	$gateway->reportPayment('1001', '2026-12-28', -125.0);

	expect(array_slice(listedPayments($gateway, 'at', 'amount'), 3))->toBe([['2026-12-28T10:30:00.000000+01:00', -125.0], ['2026-12-28T13:30:00.000000+01:00', 125.0]]);
});

it('lists the moment a payment report was answered at instead when told to, as Moj-eRačun may, and none while it waits', function () {
	$this->travelTo(Carbon::parse('2026-12-28 09:00:00', 'UTC'));
	$gateway = fakeWithDocument();
	$gateway->paymentReportTimesAreReceipt = false;

	// Taken at once, then refused on the spot: answered as they are taken
	$gateway->reportPayment('1001', '2026-12-28', 125.0);
	$this->travelTo(Carbon::parse('2026-12-28 09:01:00', 'UTC'));
	$gateway->refusePaymentNext();
	rescue(fn () => $gateway->reportPayment('1001', '2026-12-28', -125.0), report: false);
	$this->travelTo(Carbon::parse('2026-12-28 09:02:00', 'UTC'));
	$gateway->paymentAnswer = FiscalizationStatus::WAITING;
	$gateway->reportPayment('1001', '2026-12-28', 125.0);

	expect($gateway->status('1001')['paymentReportTimesAreReceipt'])->toBeFalse()
		->and(listedPayments($gateway, 'at', 'status'))->toBe([
			['2026-12-28T10:00:00.000000+01:00', FiscalizationStatus::FISCALIZED],
			['2026-12-28T10:01:00.000000+01:00', FiscalizationStatus::FAILED],
			[null, FiscalizationStatus::WAITING],
		]);

	// Answered ten minutes later, by a clock a minute and a half ahead; still waiting is no answer
	$this->travelTo(Carbon::parse('2026-12-28 09:12:00', 'UTC'));
	$gateway->paymentClockSeconds = 90;
	$gateway->setStatus('1001', DocumentStatus::DELIVERED, payment: FiscalizationStatus::WAITING);

	expect(listedPayments($gateway, 'at')[2])->toBe([null]);

	$gateway->setStatus('1001', DocumentStatus::DELIVERED, payment: FiscalizationStatus::FISCALIZED);

	expect(listedPayments($gateway, 'at', 'status')[2])->toBe(['2026-12-28T10:13:30.000000+01:00', FiscalizationStatus::FISCALIZED]);

	// Nor does one taken with no answer at all have a moment
	$gateway->paymentAnswer = null;
	$gateway->reportPayment('1001', '2026-12-28', -125.0);

	expect(listedPayments($gateway, 'at', 'status')[3])->toBe([null, FiscalizationStatus::WAITING]);
});

it('returns a payment report\'s identifier, the one it lists, only when told to, and lists no amount, or gives no list, when told to', function () {
	$gateway = fakeWithDocument();

	$unnamed = $gateway->reportPayment('1001', '2026-12-28', 125.0);
	$gateway->paymentReferencesReturned = true;
	$named = $gateway->reportPayment('1001', '2026-12-28', -125.0);

	expect($unnamed)->toBeNull()
		->and($named)->toBeUuid()
		->and(listedPayments($gateway, 'reference', 'amount')[1])->toBe([$named, -125.0]);

	$gateway->paymentAmountsListed = false;

	expect(listedPayments($gateway, 'amount'))->toBe([[null], [null]]);

	// A gateway that gives no list still answers what it did before there was one
	$gateway->listsPaymentReports = false;

	expect($gateway->status('1001')['paymentReportList'])->toBeNull()
		->and($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentReports' => 2, 'answersError' => null]);
});

it('keeps a payment report told to be listed late out of the list, the count and the answer until told, then lists it with the moment it was taken at', function () {
	$this->travelTo(Carbon::parse('2026-12-28 09:00:00', 'UTC'));
	$gateway = fakeWithDocument();
	$gateway->listNextPaymentReportLate();
	$gateway->loseNextPaymentAnswer();

	expect(fn () => $gateway->reportPayment('1001', '2026-12-28', 125.0))->toThrow(RuntimeException::class, 'Operation timed out')
		->and($gateway->payments)->toHaveCount(1)
		->and($gateway->status('1001')['paymentReportList'])->toBe([])
		->and($gateway->status('1001'))->toMatchArray(['payment' => null, 'paymentReports' => 0]);

	$this->travelTo(Carbon::parse('2026-12-28 10:30:00', 'UTC'));
	$gateway->listLatePaymentReports();

	expect(listedPayments($gateway, 'at', 'status'))->toBe([['2026-12-28T10:00:00.000000+01:00', FiscalizationStatus::FISCALIZED]])
		->and($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentReports' => 1]);

	// Told once more, it lists nothing twice, and the next report is listed at once
	$gateway->listLatePaymentReports();
	$gateway->reportPayment('1001', '2026-12-28', -125.0);

	expect(listedPayments($gateway, 'amount'))->toBe([[125.0], [-125.0]])
		->and($gateway->status('1001')['paymentReports'])->toBe(2);

	// Two of them late, the second refused on the spot: both listed, and the payment's answer the refusal with its reason
	$gateway->listNextPaymentReportLate();
	$gateway->listNextPaymentReportLate();
	$gateway->reportPayment('1001', '2026-12-28', 125.0);
	$gateway->refusePaymentNext('S007 OIB iz zahtjeva nije formalno ispravan');
	rescue(fn () => $gateway->reportPayment('1001', '2026-12-28', -125.0), report: false);

	expect($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentReports' => 2]);

	$gateway->listLatePaymentReports();

	expect(listedPayments($gateway, 'amount'))->toBe([[125.0], [-125.0], [125.0], [-125.0]])
		->and($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FAILED, 'paymentError' => 'S007 OIB iz zahtjeva nije formalno ispravan', 'paymentReports' => 4]);
});

it('leaves the payment the answer of the report taken after one listed late, and lets no answer set meanwhile reach the one not listed', function () {
	$this->travelTo(Carbon::parse('2026-12-28 09:00:00', 'UTC'));
	$gateway = fakeWithDocument();
	$gateway->listNextPaymentReportLate();
	$gateway->refusePaymentNext('S007 OIB iz zahtjeva nije formalno ispravan');
	rescue(fn () => $gateway->reportPayment('1001', '2026-12-28', 125.0), report: false);

	// No report is listed to take this answer
	$gateway->setStatus('1001', DocumentStatus::DELIVERED, payment: FiscalizationStatus::WAITING);

	$this->travelTo(Carbon::parse('2026-12-28 09:10:00', 'UTC'));
	$gateway->reportPayment('1001', '2026-12-28', 125.0);
	$gateway->listLatePaymentReports();

	expect(listedPayments($gateway, 'at', 'status', 'error'))->toBe([
		['2026-12-28T10:00:00.000000+01:00', FiscalizationStatus::FAILED, 'S007 OIB iz zahtjeva nije formalno ispravan'],
		['2026-12-28T10:10:00.000000+01:00', FiscalizationStatus::FISCALIZED, null],
	])
		->and($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentError' => null, 'paymentReports' => 2]);
});

it('lists the payment reports a test gives it in the clients\' order, and answers the payment, its reason and the count from them as a client derives them, until its own are put back', function () {
	$gateway = fakeWithDocument();
	$gateway->reportPayment('1001', '2026-12-28', 125.0);
	$gateway->paymentClockSeconds = 90;
	$gateway->paymentAmountsListed = false;

	$gateway->setPaymentReportList('1001', [
		// The latest by its moment, though given first
		['at' => '2026-12-28T10:10:00.5', 'status' => FiscalizationStatus::FAILED, 'error' => 'S007 OIB iz zahtjeva nije formalno ispravan', 'reference' => 'r2', 'amount' => -125],
		['at' => '2026-12-28T09:09:00.25Z', 'status' => FiscalizationStatus::FISCALIZED, 'reference' => 'r1'],
		['at' => Carbon::parse('2026-12-28 09:00:00', 'UTC')],
	]);

	expect($gateway->status('1001')['paymentReportList'])->toBe([
		// Nothing left out is made up, a report without an answer waits for one, and neither the clock nor the amounts told
		// to be left out change what a test gave
		['at' => '2026-12-28T09:00:00.000000+00:00', 'status' => FiscalizationStatus::WAITING, 'error' => null, 'reference' => null, 'amount' => null],
		['at' => '2026-12-28T09:09:00.250000+00:00', 'status' => FiscalizationStatus::FISCALIZED, 'error' => null, 'reference' => 'r1', 'amount' => null],
		['at' => '2026-12-28T10:10:00.500000+01:00', 'status' => FiscalizationStatus::FAILED, 'error' => 'S007 OIB iz zahtjeva nije formalno ispravan', 'reference' => 'r2', 'amount' => -125.0],
	])
		->and($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FAILED, 'paymentError' => 'S007 OIB iz zahtjeva nije formalno ispravan', 'paymentReports' => 3]);

	// One without a moment is listed last, and counts as no earlier than those given before it
	$gateway->setPaymentReportList('1001', [
		['at' => '2026-12-28T10:00:00', 'status' => FiscalizationStatus::FAILED, 'error' => 'S007 OIB iz zahtjeva nije formalno ispravan'],
		['at' => ' ', 'status' => FiscalizationStatus::WAITING],
	]);

	expect($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::WAITING, 'paymentError' => null, 'paymentReports' => 2]);

	$gateway->setPaymentReportList('1001', [
		['at' => null, 'status' => FiscalizationStatus::WAITING],
		['at' => '2026-12-28T10:00:00', 'status' => FiscalizationStatus::FISCALIZED],
	]);

	expect(listedPayments($gateway, 'at'))->toBe([['2026-12-28T10:00:00.000000+01:00'], [null]])
		->and($gateway->status('1001')['payment'])->toBe(FiscalizationStatus::FISCALIZED);

	// In the middle too: later than the refusal before it, and the older report after it is not the latest
	$gateway->setPaymentReportList('1001', [
		['at' => '2026-12-28T10:00:00', 'status' => FiscalizationStatus::FAILED, 'error' => 'S007 OIB iz zahtjeva nije formalno ispravan'],
		['at' => null, 'status' => FiscalizationStatus::WAITING],
		['at' => '2026-12-28T09:00:00', 'status' => FiscalizationStatus::FISCALIZED],
	]);

	expect($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::WAITING, 'paymentError' => null, 'paymentReports' => 3]);

	// Of two of the same moment the one given last is the latest
	$gateway->setPaymentReportList('1001', [
		['at' => '2026-12-28T10:00:00', 'status' => FiscalizationStatus::FAILED, 'error' => 'S007 OIB iz zahtjeva nije formalno ispravan'],
		['at' => '2026-12-28T10:00:00', 'status' => FiscalizationStatus::FISCALIZED],
	]);

	expect($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentError' => null]);

	// So it is within one second, whatever the fractions say: the payment is the refusal, though the list ends with the other
	$gateway->setPaymentReportList('1001', [
		['at' => '2026-12-28T10:00:00.9', 'status' => FiscalizationStatus::FISCALIZED],
		['at' => '2026-12-28T10:00:00.1', 'status' => FiscalizationStatus::FAILED, 'error' => 'S007 OIB iz zahtjeva nije formalno ispravan'],
	]);

	expect($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FAILED, 'paymentError' => 'S007 OIB iz zahtjeva nije formalno ispravan'])
		->and(listedPayments($gateway, 'status'))->toBe([[FiscalizationStatus::FAILED], [FiscalizationStatus::FISCALIZED]]);

	// A date before 2000, such as .NET's empty one, is no moment, and an identifier of zeros alone, its empty one too, is none
	$gateway->setPaymentReportList('1001', [
		['at' => '0001-01-01T00:00:00', 'reference' => '00000000-0000-0000-0000-000000000000'],
		['at' => Carbon::parse('0001-01-01 00:00:00', 'UTC'), 'reference' => '00100'],
		['at' => '1999-12-31T23:59:59', 'reference' => ' '],
		['at' => '2000-01-01T00:00:00', 'reference' => '00000000-0000-0000-0000-000000000001'],
	]);

	expect(listedPayments($gateway, 'at', 'reference'))->toBe([['2000-01-01T00:00:00.000000+01:00', '00000000-0000-0000-0000-000000000001'], [null, null], [null, '00100'], [null, null]]);

	// An identifier is read as the clients read it: the spaces around it off, and of zeros and dashes alone, or blank, none
	$gateway->setPaymentReportList('1001', array_map(fn (string $reference) => ['reference' => $reference], [' r1 ', '0', '000', '0-0', "\t", '0 0', "\t0a1b-0"]));

	expect(listedPayments($gateway, 'reference'))->toBe([['r1'], [null], [null], [null], [null], ['0 0'], ['0a1b-0']]);

	$gateway->setPaymentReportList('1001', []);

	expect($gateway->status('1001')['paymentReportList'])->toBe([])
		->and($gateway->status('1001'))->toMatchArray(['payment' => null, 'paymentError' => null, 'paymentReports' => 0]);

	$gateway->setPaymentReportList('1001', null);

	expect(listedPayments($gateway, 'status'))->toBe([[FiscalizationStatus::FISCALIZED]])
		->and($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentReports' => 1]);
});

it('writes a payment answer a test sets to the latest payment report listed alone, leaves the listed ones as they are without one, and knows none while the answers cannot be read', function () {
	$gateway = fakeWithDocument();
	$gateway->reportPayment('1001', '2026-12-28', 125.0);
	$gateway->reportPayment('1001', '2026-12-28', -125.0);

	$gateway->setStatus('1001', DocumentStatus::DELIVERED, payment: FiscalizationStatus::FAILED, paymentError: 'S007 OIB iz zahtjeva nije formalno ispravan');

	$answered = [[FiscalizationStatus::FISCALIZED, null], [FiscalizationStatus::FAILED, 'S007 OIB iz zahtjeva nije formalno ispravan']];

	expect(listedPayments($gateway, 'status', 'error'))->toBe($answered)
		->and($gateway->status('1001'))->toMatchArray(['payment' => FiscalizationStatus::FAILED, 'paymentError' => 'S007 OIB iz zahtjeva nije formalno ispravan', 'paymentReports' => 2]);

	// A standing set without one tells of no payment, as before, and changes no report
	$gateway->setStatus('1001', DocumentStatus::DELIVERED);

	expect(listedPayments($gateway, 'status', 'error'))->toBe($answered)
		->and($gateway->status('1001'))->toMatchArray(['payment' => null, 'paymentError' => null, 'paymentReports' => 2]);

	// Unknown, though what its moments are is known all the same
	$gateway->paymentReportTimesAreReceipt = false;
	$gateway->setStatus('1001', DocumentStatus::DELIVERED, answersError: 'HTTP 503: Service Unavailable');

	expect($gateway->status('1001'))->toMatchArray(['paymentReportList' => null, 'paymentReportTimesAreReceipt' => false]);
});

it('forgets the payment reports and everything a test told it of them when reset, and those of an identifier it gives out again', function () {
	$this->travelTo(Carbon::parse('2026-12-28 09:00:00', 'UTC'));
	$gateway = fakeWithDocument();
	$gateway->paymentReportTimesAreReceipt = false;
	$gateway->paymentClockSeconds = 90;
	$gateway->paymentReferencesReturned = true;
	$gateway->paymentAmountsListed = false;
	$gateway->listsPaymentReports = false;
	$gateway->reportPayment('1001', '2026-12-28', 125.0);
	$gateway->setPaymentReportList('1001', [['at' => '2026-12-28T08:00:00', 'status' => FiscalizationStatus::FAILED]]);
	$gateway->listNextPaymentReportLate();

	$gateway->reset();
	$gateway->setStatus('1001', DocumentStatus::DELIVERED);

	expect($gateway->status('1001'))->toMatchArray(['payment' => null, 'paymentReports' => 0, 'paymentReportList' => [], 'paymentReportTimesAreReceipt' => true])
		->and($gateway->reportPayment('1001', '2026-12-28', 125.0))->toBeNull()
		->and(listedPayments($gateway, 'at', 'status', 'amount'))->toBe([['2026-12-28T10:00:00.000000+01:00', FiscalizationStatus::FISCALIZED, 125.0]]);

	// An identifier given out again, here once the fake was reset, is a new document
	$gateway->setPaymentReportList('1001', [['at' => '2026-12-28T08:00:00', 'status' => FiscalizationStatus::FAILED]]);
	$gateway->send('<Invoice><cbc:ID>2/P1/1</cbc:ID></Invoice>');

	expect($gateway->status('1001'))->toMatchArray(['payment' => null, 'paymentReports' => 0, 'paymentReportList' => []]);

	$gateway->setPaymentReportList('1001', null);

	expect($gateway->status('1001')['paymentReportList'])->toBe([]);
});

/**
 * The fake as the gateway, with an account at each intermediary on the configured services.
 */
function fakeWithAccounts(string $mojEracunEnvironment = 'demo', string $ePoslovanjeEnvironment = 'demo'): GatewayManager
{
	config([
		'hrEInvoicing.gateway' => 'fake',
		'hrEInvoicing.mojEracun' => ['environment' => $mojEracunEnvironment, 'username' => '10001', 'password' => 'tajna', 'oib' => '12345678903', 'businessUnit' => null, 'softwareId' => 'Test-002'],
		'hrEInvoicing.ePoslovanje' => ['environment' => $ePoslovanjeEnvironment, 'apiKey' => '1234567890abcdef1234567890abcdef', 'oib' => '12345678903', 'softwareId' => 'EMTOO'],
	]);

	return app(GatewayManager::class);
}

it('is the gateway itself, and stands in for each intermediary with only what its real client can do', function () {
	$manager = fakeWithAccounts();

	expect(app(EInvoiceGateway::class))->toBe($manager->fake())
		->and($manager->driver('eposlovanje'))->toBeInstanceOf(FiscalizesAgain::class)
		->and($manager->driver('eposlovanje'))->toBeInstanceOf(ListsBusinessUnits::class)
		->and($manager->driver('mojeracun'))->toBeInstanceOf(FakeIntermediary::class)
		->not->toBeInstanceOf(FiscalizesAgain::class)
		->not->toBeInstanceOf(ListsBusinessUnits::class)
		->and($manager->driver('fake'))->toBeInstanceOf(FiscalizesAgain::class)
		->and($manager->driver('fake'))->toBeInstanceOf(ListsBusinessUnits::class)
		->and(fn () => $manager->driver('fina'))->toThrow(InvalidArgumentException::class, 'Unknown e-invoice gateway [fina].');
});

it('stands in, switched on, for the intermediary the gateway names, as that intermediary', function () {
	$manager = fakeWithAccounts();
	config(['hrEInvoicing.gateway' => 'mojeracun', 'hrEInvoicing.fake' => true]);

	$mojEracun = $manager->driver('mojeracun');
	$sent = $mojEracun->send('<Invoice><cbc:ID>5/P1/1</cbc:ID></Invoice>');

	expect($mojEracun)->toBeInstanceOf(FakeIntermediary::class)
		->not->toBeInstanceOf(FiscalizesAgain::class)
		->and($manager->fake()->calls[0])->toBe(['method' => 'send', 'electronicId' => null, 'intermediary' => 'mojeracun', 'environment' => 'demo'])
		->and($mojEracun->sentDocument('5/P1/1', Carbon::now()->subMinute())['electronicId'])->toBe($sent['electronicId']);
});

it('records which intermediary and service each call was made through, whichever was handed out last', function () {
	$manager = fakeWithAccounts(mojEracunEnvironment: 'production');
	config(['hrEInvoicing.allowProductionAnywhere' => true]);
	$fake = $manager->fake();

	$ePoslovanje = $manager->driver('eposlovanje', 'demo');
	$sent = $ePoslovanje->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>');
	$mojEracun = $manager->driver('mojeracun', 'production');

	$ePoslovanje->reportPayment($sent['electronicId'], '2026-10-24', 10.0);
	$mojEracun->ping();

	expect($fake->payments[0])->toMatchArray(['intermediary' => 'eposlovanje', 'environment' => 'demo'])
		->and($fake->calls[1])->toBe(['method' => 'reportPayment', 'electronicId' => '1001', 'intermediary' => 'eposlovanje', 'environment' => 'demo'])
		->and($fake->calls[2])->toBe(['method' => 'ping', 'electronicId' => null, 'intermediary' => 'mojeracun', 'environment' => 'production']);
});

it('hands a payment report\'s identifier through from the fake when asked as an intermediary, and the list of the reports with it', function () {
	$manager = fakeWithAccounts();
	$mojEracun = $manager->driver('mojeracun');
	$electronicId = $mojEracun->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>')['electronicId'];

	$unnamed = $mojEracun->reportPayment($electronicId, '2026-12-28', 125.0);
	$manager->fake()->paymentReferencesReturned = true;
	$named = $mojEracun->reportPayment($electronicId, '2026-12-28', -125.0);

	expect($unnamed)->toBeNull()
		->and($named)->toBeUuid()
		->and($mojEracun->status($electronicId)['paymentReportList'][1]['reference'])->toBe($named);
});

it('finds a document only through the intermediary and the service it was sent through, as the real ones know nothing of the others', function () {
	$manager = fakeWithAccounts();
	$fake = $manager->fake();

	// Sent through ePoslovanje on the service its account is on, the configured test server
	$sent = $manager->driver('eposlovanje')->send('<Invoice><cbc:ID>4/P1/1</cbc:ID></Invoice>');

	expect($manager->driver('eposlovanje', 'demo')->sentDocument('4/P1/1', Carbon::now()))->toBe(['electronicId' => $sent['electronicId'], 'status' => DocumentStatus::SENT])
		->and($manager->driver('eposlovanje', 'demo')->status($sent['electronicId'])['status'])->toBe(DocumentStatus::SENT)
		->and($manager->driver('mojeracun')->sentDocument('4/P1/1', Carbon::now()))->toBeNull()
		->and(fn () => $manager->driver('mojeracun')->status($sent['electronicId']))->toThrow(RuntimeException::class, 'The intermediary does not know the document 1001.')
		->and(fn () => $manager->driver('mojeracun')->reportPayment($sent['electronicId'], '2026-10-24', 10.0))->toThrow(RuntimeException::class, 'The intermediary does not know the document 1001.')
		// A test asking the fake itself sees every document
		->and($fake->sentDocument('4/P1/1', Carbon::now())['electronicId'])->toBe($sent['electronicId'])
		->and($fake->payments)->toBe([]);

	// Held to the production server, with an account there, it knows nothing of a document on the test server
	config(['hrEInvoicing.ePoslovanje.environment' => 'production', 'hrEInvoicing.allowProductionAnywhere' => true]);

	expect(fn () => $manager->driver('eposlovanje', 'production')->status($sent['electronicId']))->toThrow(RuntimeException::class, 'The intermediary does not know the document 1001.');
});

it('refuses the production service outside a production installation, every call without an account, and itself in production', function () {
	$manager = fakeWithAccounts(mojEracunEnvironment: 'production');

	expect(fn () => $manager->driver('mojeracun')->send('<Invoice/>'))->toThrow(RuntimeException::class, 'The intermediary\'s production service is refused outside a production installation.')
		->and($manager->fake()->sent)->toBe([]);

	// Told it has no account, it refuses every call, as the real client does
	$fake = $manager->fake();
	$fake->ready = false;

	expect(fn () => $manager->driver('eposlovanje')->send('<Invoice/>'))->toThrow(RuntimeException::class, 'The intermediary account is not set up.')
		->and(fn () => $fake->ping())->toThrow(RuntimeException::class, 'The intermediary account is not set up.');

	$fake->ready = true;

	// A stray "fake" in a production installation would mark documents sent that never left
	app()['env'] = 'production';

	expect(fn () => app(GatewayManager::class)->driver())->toThrow(RuntimeException::class, 'The fake e-invoice gateway is refused in production.')
		->and(fn () => app(GatewayManager::class)->driver('mojeracun'))->toThrow(RuntimeException::class, 'The fake e-invoice gateway is refused in production.');

	app()['env'] = 'testing';
});

it('is ready and calls only with an account there, as the real client is', function () {
	$manager = fakeWithAccounts();
	config(['hrEInvoicing.mojEracun.username' => null]);

	expect($manager->driver('mojeracun')->ready())->toBeFalse()
		->and(fn () => $manager->driver('mojeracun')->send('<Invoice/>'))->toThrow(RuntimeException::class, 'The intermediary account is not set up.')
		->and($manager->driver('eposlovanje')->ready())->toBeTrue()
		// Held to the service its one account is not on, it has none
		->and($manager->driver('eposlovanje', 'production')->ready())->toBeFalse()
		->and($manager->fake()->sent)->toBe([]);
});

it('refuses a document of a number it holds for the year on the same intermediary and service, as the real ones do, unless the one it holds was refused', function () {
	$manager = fakeWithAccounts();
	$fake = $manager->fake();
	$invoice = '<Invoice><cbc:ID>12/P1/1</cbc:ID><cbc:IssueDate>2026-10-23</cbc:IssueDate></Invoice>';
	$mojEracun = $manager->driver('mojeracun');

	$first = $mojEracun->send($invoice);

	expect(fn () => $mojEracun->send($invoice))->toThrow(EInvoiceRefusedException::class, 'already exists with EID=1001')
		// The number of the next year's document, and the same document through another intermediary, are no duplicates
		->and($mojEracun->send(str_replace('2026-10-23', '2027-01-04', $invoice))['electronicId'])->toBe('1002')
		->and($manager->driver('eposlovanje')->send($invoice)['electronicId'])->toBe('1003');

	// Nor is it on the other service
	config(['hrEInvoicing.mojEracun.environment' => 'production', 'hrEInvoicing.allowProductionAnywhere' => true]);

	expect($manager->driver('mojeracun', 'production')->send($invoice)['electronicId'])->toBe('1004');

	// One the intermediary could not process is refused, and the corrected document goes again under its number
	$fake->setStatus($first['electronicId'], DocumentStatus::REFUSED, error: 'Neuspjelo');

	expect($mojEracun->send($invoice)['electronicId'])->toBe('1005')
		->and($fake->sent)->toHaveCount(5);
});

it('keeps a document whose answer was lost out of the next lookups of it when told to, refusing it sent again meanwhile, and finds it after', function () {
	$gateway = new FakeEInvoiceGateway;
	$invoice = '<Invoice><cbc:ID>7/P1/1</cbc:ID><cbc:IssueDate>2026-10-23</cbc:IssueDate></Invoice>';
	$gateway->loseNextAnswer();
	$gateway->hideFromLookup(2);

	expect(fn () => $gateway->send($invoice))->toThrow(RuntimeException::class, 'Operation timed out')
		->and($gateway->sentDocument('7/P1/1', Carbon::now(), '2026-10-23'))->toBeNull()
		->and(fn () => $gateway->send($invoice))->toThrow(EInvoiceRefusedException::class, 'already exists with EID=1001')
		->and($gateway->sentDocument('7/P1/1', Carbon::now(), '2026-10-23'))->toBeNull()
		->and($gateway->sentDocument('7/P1/1', Carbon::now(), '2026-10-23'))->toBe(['electronicId' => '1001', 'status' => DocumentStatus::SENT])
		->and($gateway->sent)->toHaveCount(1);
});

it('refuses a document only when one is sent and finds the service down only when the connection is tested, as the real clients throw them, so a lookup or a status asked first passes', function () {
	$gateway = new FakeEInvoiceGateway;
	$sent = $gateway->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>');
	$gateway->refuseNext();
	$gateway->unavailableNext();

	expect($gateway->sentDocument('2/P1/1', Carbon::now()))->toBeNull()
		->and($gateway->status($sent['electronicId'])['status'])->toBe(DocumentStatus::SENT)
		->and(fn () => $gateway->send('<Invoice><cbc:ID>2/P1/1</cbc:ID></Invoice>'))->toThrow(EInvoiceRefusedException::class, 'HR-BR-37')
		->and(fn () => $gateway->ping())->toThrow(EInvoiceUnavailableException::class, 'HTTP 500')
		->and($gateway->send('<Invoice><cbc:ID>2/P1/1</cbc:ID></Invoice>')['electronicId'])->toBe('1002')
		->and($gateway->pings)->toBe(0);
});

it('leaves the tax authority\'s answers and their reasons unknown while they cannot be read, as the real clients do, keeping why the buyer rejected a document', function () {
	$gateway = new FakeEInvoiceGateway;
	$delivered = $gateway->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>')['electronicId'];
	$rejected = $gateway->send('<Invoice><cbc:ID>2/P1/1</cbc:ID></Invoice>')['electronicId'];
	$gateway->setStatus($delivered, DocumentStatus::DELIVERED, FiscalizationStatus::FAILED, 'S006 Pristupna točka nije ovlaštena za dostavu podataka', FiscalizationStatus::FAILED, 'S007 OIB iz zahtjeva nije formalno ispravan', answersError: 'HTTP 503: Service Unavailable');
	$gateway->setStatus($rejected, DocumentStatus::REJECTED, FiscalizationStatus::FISCALIZED, 'Neuspješna dostava', answersError: 'HTTP 503: Service Unavailable');

	expect($gateway->status($delivered))->toBe(['status' => DocumentStatus::DELIVERED, 'fiscalization' => null, 'error' => null, 'payment' => null, 'paymentError' => null, 'paymentReports' => null, 'answersError' => 'HTTP 503: Service Unavailable', 'rejectionReason' => null, 'fiscalizationError' => null, 'deliveryRetriesUntil' => null, 'accepted' => false, 'paymentReportList' => null, 'paymentReportTimesAreReceipt' => true])
		->and($gateway->status($rejected))->toBe(['status' => DocumentStatus::REJECTED, 'fiscalization' => null, 'error' => 'Neuspješna dostava', 'payment' => null, 'paymentError' => null, 'paymentReports' => null, 'answersError' => 'HTTP 503: Service Unavailable', 'rejectionReason' => 'Neuspješna dostava', 'fiscalizationError' => null, 'deliveryRetriesUntil' => null, 'accepted' => false, 'paymentReportList' => null, 'paymentReportTimesAreReceipt' => true]);
});

it('keeps why the buyer rejected a document apart from why its fiscalization failed, and asked to fiscalize it again clears only the fiscalization\'s', function () {
	$gateway = new FakeEInvoiceGateway;
	$rejected = $gateway->send('<Invoice><cbc:ID>1/P1/1</cbc:ID></Invoice>')['electronicId'];
	$gateway->setStatus($rejected, DocumentStatus::REJECTED, FiscalizationStatus::FAILED, 'S006 Pristupna točka nije ovlaštena za dostavu podataka', rejectionReason: 'iznos nije ispravan');

	// As ePoslovanje answers such a document
	expect($gateway->status($rejected))->toBe(['status' => DocumentStatus::REJECTED, 'fiscalization' => FiscalizationStatus::FAILED, 'error' => 'iznos nije ispravan', 'payment' => null, 'paymentError' => null, 'paymentReports' => 0, 'answersError' => null, 'rejectionReason' => 'iznos nije ispravan', 'fiscalizationError' => 'S006 Pristupna točka nije ovlaštena za dostavu podataka', 'deliveryRetriesUntil' => null, 'accepted' => false, 'paymentReportList' => [], 'paymentReportTimesAreReceipt' => true]);

	$gateway->fiscalizeAgain($rejected);

	expect($gateway->status($rejected))->toMatchArray(['fiscalization' => FiscalizationStatus::WAITING, 'error' => 'iznos nije ispravan', 'rejectionReason' => 'iznos nije ispravan', 'fiscalizationError' => null, 'deliveryRetriesUntil' => null, 'accepted' => false]);

	// Given its error alone, as before, a rejected standing takes it for the rejection's reason, which fiscalizing
	// again keeps too
	$gateway->setStatus($rejected, DocumentStatus::REJECTED, FiscalizationStatus::FAILED, 'Neuspješna dostava');
	$gateway->fiscalizeAgain($rejected);

	expect($gateway->status($rejected))->toMatchArray(['fiscalization' => FiscalizationStatus::WAITING, 'error' => 'Neuspješna dostava', 'rejectionReason' => 'Neuspješna dostava', 'fiscalizationError' => null, 'deliveryRetriesUntil' => null, 'accepted' => false]);
});

it('answers a delivery tried again with its reason, holds an undelivered document until a test deletes it, and lists the business units a test gave', function () {
	$gateway = new FakeEInvoiceGateway;
	$xml = '<Invoice><cbc:ID>7/P1/1</cbc:ID><cbc:IssueDate>2026-10-30</cbc:IssueDate></Invoice>';
	$first = $gateway->send($xml)['electronicId'];

	$gateway->setStatus($first, DocumentStatus::SENT, error: 'Primatelj nema poslovnu jedinicu 1200', deliveryRetriesUntil: '2026-11-06T09:00:00+01:00');

	expect($gateway->status($first))->toMatchArray(['status' => DocumentStatus::SENT, 'error' => 'Primatelj nema poslovnu jedinicu 1200', 'fiscalizationError' => null, 'deliveryRetriesUntil' => '2026-11-06T09:00:00+01:00', 'accepted' => false]);

	// Undelivered: held, so the same number is refused until the document is deleted at the intermediary
	$gateway->setStatus($first, DocumentStatus::UNDELIVERED, error: 'Primatelj nema poslovnu jedinicu 1200');

	expect($gateway->status($first))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'error' => 'Primatelj nema poslovnu jedinicu 1200', 'deliveryRetriesUntil' => null])
		->and($gateway->sentDocument('7/P1/1', Carbon::now()->subMinute()))->toBe(['electronicId' => $first, 'status' => DocumentStatus::UNDELIVERED])
		->and(fn () => $gateway->send($xml))->toThrow(EInvoiceRefusedException::class, 'already exists');

	$gateway->deleteDocument($first);

	expect($gateway->sentDocument('7/P1/1', Carbon::now()->subMinute()))->toBeNull()
		->and($gateway->send($xml)['electronicId'])->not->toBe($first);

	$gateway->setStatus($first, DocumentStatus::DELIVERED, accepted: true);
	$gateway->businessUnits = ['69693144506' => [['name' => 'Podružnica Senj', 'code' => '1200']]];

	expect($gateway->status($first)['accepted'])->toBeTrue()
		->and($gateway->businessUnits('69693144506'))->toBe([['name' => 'Podružnica Senj', 'code' => '1200']])
		->and($gateway->businessUnits('12345678903'))->toBe([]);
});

it('leaves a document it never held unknown when a test deletes it, as the real one knows nothing of it', function () {
	$gateway = new FakeEInvoiceGateway;

	$gateway->deleteDocument('9999');

	expect(fn () => $gateway->status('9999'))->toThrow(RuntimeException::class, 'The intermediary does not know the document 9999.')
		->and($gateway->statuses)->toBe([]);
});
