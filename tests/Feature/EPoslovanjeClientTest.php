<?php

use GTCrais\HrEInvoicing\Contracts\AccountsByEnvironment;
use GTCrais\HrEInvoicing\DocumentStatus;
use GTCrais\HrEInvoicing\EPoslovanje\ConfigAccountProvider;
use GTCrais\HrEInvoicing\EPoslovanje\Contracts\AccountProvider;
use GTCrais\HrEInvoicing\EPoslovanje\EPoslovanjeClient;
use GTCrais\HrEInvoicing\Exceptions\EInvoiceRefusedException;
use GTCrais\HrEInvoicing\Exceptions\EInvoiceUnavailableException;
use GTCrais\HrEInvoicing\Exceptions\PaymentReportRefusedException;
use GTCrais\HrEInvoicing\FiscalizationStatus;
use GTCrais\HrEInvoicing\GatewayManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The query of a GET request, which the HTTP client keeps in the URL.
 *
 * @return array<string, string>
 */
function queryOf(Request $request): array
{
	parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

	return $query;
}

/**
 * The list of outgoing documents as the server pages it: newest first, from the offset asked for, never more than its
 * own page size whatever the limit asked for.
 *
 * @param  list<array<string, mixed>>  $documents
 */
function outgoingListing(array $documents, int $serverPageSize = 1000): Closure
{
	return function (Request $request) use ($documents, $serverPageSize) {
		$query = queryOf($request);

		return Http::response(array_slice($documents, (int) ($query['offset'] ?? 0), min((int) ($query['limit'] ?? 1000), $serverPageSize)));
	};
}

beforeEach(function () {
	config(['hrEInvoicing.ePoslovanje' => [
		'environment' => 'demo',
		'apiKey' => '1234567890abcdef1234567890abcdef',
		'oib' => '12345678903',
		'softwareId' => 'EMTOO',
	]]);

	Http::preventStrayRequests();
});

it('sends the document with the key in the header and the software identifier, and keeps its identifier', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/send' => Http::response(['id' => 12345, 'insertedOn' => '2026-10-24T12:00:00.123+02:00', 'message' => 'Dokument uspješno zaprimljen i digitalno potpisan. Čeka fiskalizaciju izlaznog računa i slanje primatelju.']),
	]);

	expect(app(EPoslovanjeClient::class)->send('<Invoice/>'))->toBe(['electronicId' => '12345', 'status' => DocumentStatus::SENT]);

	Http::assertSent(fn (Request $request) => $request->url() === 'https://test.eposlovanje.hr/api/v2/document/send'
		&& $request->hasHeader('Authorization', '1234567890abcdef1234567890abcdef')
		&& $request->data() === ['document' => '<Invoice/>', 'softwareId' => 'EMTOO']);
});

it('says why a document was refused, a refusal no new try changes, unlike an answer that never came or an account to put right', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/send' => Http::sequence()
			// The test server's own words of 2026-10-24
			->push(['error' => 'Greška pri validaciji dokumenta', 'details' => '[HR-BR-25] - Stavka 1: Svaki artikl MORA imati identifikator klasifikacije artikla'], 400)
			// Words never seen before are the document's: its refusal waits for a person, never sent again until it passes
			->push(['error' => 'Dokument nije zaprimljen', 'details' => 'Primatelj nije registriran u AMS-u'], 400)
			->push(['error' => 'Service Unavailable'], 503)
			// Refusals of the account, not of the document, in the API description's words: they pass once it is put right
			->push(['error' => 'Dokument nije zaprimljen', 'details' => 'Nema dovoljno sredstava na računu'], 400)
			->push(['error' => 'Greška pri autentifikaciji korisnika', 'details' => 'Korisnički račun nije aktiviran'], 400)
			->push('', 200),
	]);
	$client = app(EPoslovanjeClient::class);

	expect(fn () => $client->send('<Invoice/>'))
		->toThrow(EInvoiceRefusedException::class, 'HTTP 400: Greška pri validaciji dokumenta ([HR-BR-25] - Stavka 1: Svaki artikl MORA imati identifikator klasifikacije artikla)')
		->and(fn () => $client->send('<Invoice/>'))
		->toThrow(EInvoiceRefusedException::class, 'HTTP 400: Dokument nije zaprimljen (Primatelj nije registriran u AMS-u)');

	foreach (['HTTP 503: Service Unavailable', 'HTTP 400: Dokument nije zaprimljen (Nema dovoljno sredstava na računu)', 'HTTP 400: Greška pri autentifikaciji korisnika (Korisnički račun nije aktiviran)'] as $message) {
		$exception = rescue(fn () => $client->send('<Invoice/>'), fn (Throwable $exception) => $exception, false);

		expect($exception)->toBeInstanceOf(RuntimeException::class)
			->not->toBeInstanceOf(EInvoiceRefusedException::class)
			->and($exception->getMessage())->toBe($message);
	}

	expect(fn () => $client->send('<Invoice/>'))->toThrow(RuntimeException::class, 'The intermediary answered without a document identifier.');
});

it('reads a 400 as the account\'s only when its words name the account, and its fields whatever their shape', function () {
	// About the recipient or the buyer, whatever state of an account it names, or the document's means of payment
	$documentWords = ['Primatelj nije aktivan u AMS-u', 'Korisnik 12345678901 nije aktivan u AMS-u', 'Primatelj nije autoriziran za primanje eRačuna', 'Korisnički račun kupca je suspendiran', 'Recipient account is blocked', 'Nedostaje ovlaštena osoba', 'Nema sredstva plaćanja'];
	// The caller's own words first, whatever else is named, and the funds always the clinic's
	$accountWords = ['Korisnički račun je deaktiviran', 'Korisnički račun je blokiran', 'Sredstva na računu su potrošena', 'Nedostatna sredstva na računu', 'Nema dovoljno sredstava za slanje primatelju', 'Pretplata je istekla', 'Greška pri autentifikaciji prema AMS servisu', 'Not authorized', 'Insufficient funds', 'Account is inactive'];
	$sequence = Http::sequence();

	foreach ([...$documentWords, ...$accountWords] as $words) {
		$sequence->push(['error' => 'Dokument nije zaprimljen', 'details' => $words], 400);
	}

	$sequence->push(['error' => 'Dokument nije zaprimljen', 'details' => ['primatelj' => 'Nije registriran u AMS-u']], 400);
	$sequence->push(['error' => 'Dokument nije zaprimljen', 'details' => ['apiKey' => 'Neispravan format datuma']], 400);
	Http::fake(['https://test.eposlovanje.hr/api/v2/document/send' => $sequence]);
	$client = app(EPoslovanjeClient::class);

	foreach ($documentWords as $words) {
		expect(fn () => $client->send('<Invoice/>'))->toThrow(EInvoiceRefusedException::class, $words);
	}

	foreach ($accountWords as $words) {
		$exception = rescue(fn () => $client->send('<Invoice/>'), fn (Throwable $exception) => $exception, false);

		expect($exception)->toBeInstanceOf(RuntimeException::class)
			->not->toBeInstanceOf(EInvoiceRefusedException::class)
			->and($exception->getMessage())->toContain($words);
	}

	// Details given as an object are read as their text, never cast to "Array"
	expect(fn () => $client->send('<Invoice/>'))->toThrow(EInvoiceRefusedException::class, 'HTTP 400: Dokument nije zaprimljen ({"primatelj":"Nije registriran u AMS-u"})')
		// The keys of the details are never weighed: an "apiKey" field names no refusal of the key
		->and(fn () => $client->send('<Invoice/>'))->toThrow(EInvoiceRefusedException::class, 'Neispravan format datuma');
});

it('finds a document sent before among the outgoing ones by its number, the newest of that number, and nothing for one it does not hold', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/outgoing*' => outgoingListing([
			['id' => 12346, 'documentId' => '456/P1/1', 'status' => 3],
			['id' => 12345, 'documentId' => '455/P1/1', 'status' => 9],
			['id' => 12350, 'documentId' => '455/P1/1', 'status' => 2],
		]),
	]);
	$client = app(EPoslovanjeClient::class);
	$since = Carbon::parse('2026-10-22 14:48:09', 'UTC');

	expect($client->sentDocument('455/P1/1', $since))->toBe(['electronicId' => '12350', 'status' => DocumentStatus::SENT])
		->and($client->sentDocument('457/P1/1', $since))->toBeNull();

	Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://test.eposlovanje.hr/api/v2/document/outgoing?')
		&& queryOf($request) === ['insertedFrom' => '2026-10-21T14:48:09+00:00', 'limit' => '1000', 'offset' => '0']);
});

it('tells a number of one year from the same number of the next by the day of issue', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/outgoing*' => outgoingListing([
			['id' => 22001, 'documentId' => '7/WEB1/1', 'status' => 3, 'issuedOn' => '2027-01-05T08:00:00.000+01:00'],
			['id' => 21900, 'documentId' => '7/WEB1/1', 'status' => 2, 'issuedOn' => '2026-12-30T10:15:00.000+01:00'],
		]),
	]);
	$client = app(EPoslovanjeClient::class);
	$since = Carbon::parse('2026-12-30 09:15:00', 'UTC');

	expect($client->sentDocument('7/WEB1/1', $since, '2026-12-30'))->toBe(['electronicId' => '21900', 'status' => DocumentStatus::SENT])
		->and($client->sentDocument('7/WEB1/1', $since, '2026-12-29'))->toBeNull()
		->and($client->sentDocument('7/WEB1/1', $since)['electronicId'])->toBe('22001');
});

it('pages through the outgoing documents until it finds the number or the list ends', function () {
	$documents = [...array_map(fn (int $id) => ['id' => $id, 'documentId' => $id . '/WEB1/1', 'status' => 4], range(5999, 5000)), ['id' => 3999, 'documentId' => '7/WEB1/1', 'status' => 3]];
	Http::fake(['https://test.eposlovanje.hr/api/v2/document/outgoing*' => outgoingListing($documents)]);

	expect(app(EPoslovanjeClient::class)->sentDocument('7/WEB1/1', Carbon::parse('2026-10-22 14:48:09', 'UTC')))->toBe(['electronicId' => '3999', 'status' => DocumentStatus::SENT]);

	Http::assertSent(fn (Request $request) => (queryOf($request)['offset'] ?? null) === '1000');
});

it('reads on past pages shorter than asked for, and throws for a list that answers the same page again', function () {
	$documents = [...array_map(fn (int $id) => ['id' => $id, 'documentId' => $id . '/WEB1/1', 'status' => 4], range(5249, 5000)), ['id' => 3999, 'documentId' => '7/WEB1/1', 'status' => 3]];
	$since = Carbon::parse('2026-10-22 14:48:09', 'UTC');

	// A server that answers 100 at a time: the document on its third page is found, one it does not hold is not; then
	// one that ignores the offset and gives the same page every time, which can never say the document is not there
	$ignoresOffset = false;
	$listing = outgoingListing($documents, 100);
	Http::fake(['https://test.eposlovanje.hr/api/v2/document/outgoing*' => function (Request $request) use (&$ignoresOffset, $listing, $documents) {
		return $ignoresOffset ? Http::response(array_slice($documents, 0, 100)) : $listing($request);
	}]);
	$client = app(EPoslovanjeClient::class);

	expect($client->sentDocument('7/WEB1/1', $since)['electronicId'])->toBe('3999')
		->and($client->sentDocument('8/WEB1/1', $since))->toBeNull();

	Http::assertSent(fn (Request $request) => (queryOf($request)['offset'] ?? null) === '200');

	$ignoresOffset = true;

	expect(fn () => $client->sentDocument('8/WEB1/1', $since))->toThrow(RuntimeException::class, 'answers the same page again');
});

it('gives up on a list of outgoing documents that never ends rather than read on for ever', function () {
	// A new page at every offset, one document each, never the one looked for
	Http::fake(['https://test.eposlovanje.hr/api/v2/document/outgoing*' => fn (Request $request) => Http::response([
		['id' => 9000000 - (int) (queryOf($request)['offset'] ?? 0), 'documentId' => 'other/WEB1/1', 'status' => 4],
	])]);

	expect(fn () => app(EPoslovanjeClient::class)->sentDocument('8/WEB1/1', Carbon::parse('2026-10-22 14:48:09', 'UTC')))
		->toThrow(RuntimeException::class, 'runs past 1000 pages');
});

it('gives up on a list of outgoing documents it cannot read through in its time, so the lock it is looked up under outlasts it', function () {
	// Every page takes the server twenty seconds
	Http::fake(['https://test.eposlovanje.hr/api/v2/document/outgoing*' => function (Request $request) {
		Carbon::setTestNow(Carbon::now()->addSeconds(20));

		return Http::response([['id' => 9000000 - (int) (queryOf($request)['offset'] ?? 0), 'documentId' => 'other/WEB1/1', 'status' => 4]]);
	}]);

	expect(fn () => app(EPoslovanjeClient::class)->sentDocument('8/WEB1/1', Carbon::parse('2026-10-22 14:48:09', 'UTC')))
		->toThrow(RuntimeException::class, 'could not be read through in 60 seconds');

	// Three pages read in the minute, the fourth not asked for
	Http::assertSentCount(3);
	Carbon::setTestNow();
});

it('reads the document standing and the tax authority answer off the status answer', function () {
	$this->travelTo(Carbon::parse('2026-10-26 10:00:00', 'UTC'));
	$request = fn (array $fields) => ['type' => 1, 'description' => 'Evidencija izlaznog računa', ...$fields];
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'documentId' => '455/P1/1', 'status' => 4, 'eReportingRequests' => [
			$request(['createdOn' => '2026-10-24T12:00:00+02:00', 'success' => true, 'completedOn' => '2026-10-24T12:00:05+02:00', 'referenceId' => 'af2cd-1234']),
		]]),
		'https://test.eposlovanje.hr/api/v2/document/status/2' => Http::response(['id' => 2, 'status' => 3, 'eReportingRequests' => [
			// The latest fiscalization request counts; a payment report's does not
			$request(['createdOn' => '2026-10-24T12:00:00+02:00', 'success' => false, 'errorCode' => 'S005', 'errorDescription' => 'Poruka nije u skladu s XML shemom']),
			$request(['createdOn' => '2026-10-24T11:00:00+02:00', 'success' => true, 'completedOn' => '2026-10-24T11:00:05+02:00']),
			['type' => 4, 'description' => 'Evidencija naplate računa', 'createdOn' => '2026-10-24T13:00:00+02:00', 'success' => true],
		]]),
		'https://test.eposlovanje.hr/api/v2/document/status/3' => Http::response(['id' => 3, 'status' => 2, 'eReportingRequests' => [$request(['createdOn' => '2026-10-24T12:00:00+02:00'])]]),
		'https://test.eposlovanje.hr/api/v2/document/status/4' => Http::response(['id' => 4, 'status' => 1, 'eReportingRequests' => []]),
		'https://test.eposlovanje.hr/api/v2/document/status/5' => Http::response(['id' => 5, 'status' => 6, 'statusHistory' => [
			['createdOn' => '2026-10-24T12:00:00+02:00', 'status' => 4, 'statusText' => 'Zaprimljen od strane primatelja'],
			['createdOn' => '2026-10-24T12:30:00+02:00', 'status' => 6, 'statusText' => 'Odbijen', 'note' => 'Odbijen jer iznos nije ispravan'],
		], 'eReportingRequests' => [$request(['createdOn' => '2026-10-24T12:00:00+02:00', 'success' => true, 'completedOn' => '2026-10-24T12:00:05+02:00'])]]),
		'https://test.eposlovanje.hr/api/v2/document/status/6' => Http::response(['id' => 6, 'status' => 9, 'insertedOn' => '2026-10-24T12:00:00+02:00', 'statusHistory' => [
			['createdOn' => '2026-10-24T12:30:00+02:00', 'status' => 9, 'statusText' => 'Neuspješna isporuka'],
		]]),
		'https://test.eposlovanje.hr/api/v2/document/status/7' => Http::response(['id' => 7, 'status' => 7, 'eReportingRequests' => []]),
		'https://test.eposlovanje.hr/api/v2/document/status/8' => Http::response(['error' => 'Status dokumenta nije moguće dohvatiti', 'details' => 'Dokument sa ID-em ne pripada korisniku'], 400),
		// The test server's answer of 2026-10-24: a refused request is stamped completed too
		'https://test.eposlovanje.hr/api/v2/document/status/229872' => Http::response([
			'id' => 229872, 'insertedOn' => '2026-10-24T20:05:59.5', 'modifiedOn' => '2026-10-24T20:12:02.497', 'documentId' => '5/WEB1/1',
			'documentType' => 'Invoice', 'issuedOn' => '2026-10-24T20:05:59', 'amount' => 129.00, 'currency' => 'EUR',
			'supplierPartyName' => 'BlueM2 Consulting j.d.o.o.', 'supplierPartyVATId' => '25038668428', 'customerPartyName' => 'Test d.o.o.', 'customerPartyVATId' => '50930104221',
			'status' => 4,
			'statusHistory' => [
				['createdOn' => '2026-10-24T20:05:59.5', 'status' => 1, 'statusText' => 'Zaprimljeno u sustav, čeka validaciju'],
				['createdOn' => '2026-10-24T20:05:59.525', 'status' => 2, 'statusText' => 'Validacija završena, čeka slanje'],
				['createdOn' => '2026-10-24T20:12:01.62', 'status' => 3, 'statusText' => 'Poslano inf. posredniku primatelja', 'note' => ''],
				['createdOn' => '2026-10-24T20:12:02.277', 'status' => 4, 'statusText' => 'Primatelj preuzeo', 'note' => ''],
			],
			'eReportingRequests' => [
				['type' => 1, 'description' => 'Evidencija izlaznog računa', 'createdOn' => '2026-10-24T20:12:02.277', 'success' => false, 'errorCode' => 'S006',
					'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka', 'completedOn' => '2026-10-24T20:12:02.497'],
			],
		]),
		'https://test.eposlovanje.hr/api/v2/document/status/10' => Http::response(['id' => 10, 'status' => 4, 'eReportingRequests' => [
			$request(['createdOn' => '2026-10-24T12:00:00+02:00', 'success' => false, 'completedOn' => '2026-10-24T12:00:05+02:00']),
		]]),
		// The test server's payment report of 2026-10-24, refused by the tax authority after the call was taken
		'https://test.eposlovanje.hr/api/v2/document/status/11' => Http::response(['id' => 11, 'status' => 4, 'eReportingRequests' => [
			$request(['createdOn' => '2026-10-24T20:12:02.277', 'success' => false, 'errorCode' => 'S006', 'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka', 'completedOn' => '2026-10-24T20:12:02.497']),
			['type' => 4, 'description' => 'Evidencija naplate računa', 'createdOn' => '2026-10-24T20:18:19.1', 'success' => false, 'errorCode' => 'S006', 'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka', 'completedOn' => '2026-10-24T20:18:19.197'],
		]]),
		// Rejected by the buyer, and its fiscalization refused by the tax authority too
		'https://test.eposlovanje.hr/api/v2/document/status/12' => Http::response(['id' => 12, 'status' => 6, 'statusHistory' => [
			['createdOn' => '2026-10-24T12:30:00+02:00', 'status' => 6, 'statusText' => 'Odbijen', 'note' => 'iznos nije ispravan'],
		], 'eReportingRequests' => [
			$request(['createdOn' => '2026-10-24T12:00:00+02:00', 'success' => false, 'errorCode' => 'S006', 'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka', 'completedOn' => '2026-10-24T12:00:05+02:00']),
		]]),
	]);
	$client = app(EPoslovanjeClient::class);

	// The reason to keep is the tax authority's for any but a rejected document, which it is kept apart for too
	$answer = fn (DocumentStatus $status, ?FiscalizationStatus $fiscalization, ?string $error, ?FiscalizationStatus $payment = null, ?string $paymentError = null, int $paymentReports = 0, array $paymentReportList = []) => [...compact('status', 'fiscalization', 'error', 'payment', 'paymentError', 'paymentReports'), 'answersError' => null, 'rejectionReason' => null, 'fiscalizationError' => $error, 'deliveryRetriesUntil' => null, 'accepted' => false, 'paymentReportList' => $paymentReportList, 'paymentReportTimesAreReceipt' => true];
	$rejected = fn (?FiscalizationStatus $fiscalization, string $reason, ?string $fiscalizationError = null) => [...$answer(DocumentStatus::REJECTED, $fiscalization, $reason), 'rejectionReason' => $reason, 'fiscalizationError' => $fiscalizationError, 'deliveryRetriesUntil' => null, 'accepted' => false];

	expect($client->status('1'))->toBe($answer(DocumentStatus::DELIVERED, FiscalizationStatus::FISCALIZED, null))
		// A fiscalization taken stays taken, a refused duplicate after it changes nothing; the payment report is apart
		->and($client->status('2'))->toBe($answer(DocumentStatus::SENT, FiscalizationStatus::FISCALIZED, null, FiscalizationStatus::FISCALIZED, paymentReports: 1, paymentReportList: [
			['at' => '2026-10-24T13:00:00.000000+02:00', 'status' => FiscalizationStatus::FISCALIZED, 'error' => null, 'reference' => null, 'amount' => null],
		]))
		->and($client->status('3'))->toBe($answer(DocumentStatus::SENT, FiscalizationStatus::WAITING, null))
		->and($client->status('4'))->toBe($answer(DocumentStatus::SENT, null, null))
		->and($client->status('5'))->toBe($rejected(FiscalizationStatus::FISCALIZED, 'Odbijen jer iznos nije ispravan'))
		// A failed delivery is tried again, so the document is on its way still
		->and($client->status('6'))->toBe([...$answer(DocumentStatus::SENT, null, null), 'deliveryRetriesUntil' => '2026-10-31T23:59:59+01:00'])
		// The buyer's note is the reason a rejected document keeps, though the tax authority refused it too, whose reason
		// stays apart
		->and($client->status('12'))->toBe($rejected(FiscalizationStatus::FAILED, 'iznos nije ispravan', 'S006 Pristupna točka nije ovlaštena za dostavu podataka'))
		->and($client->status('7')['status'])->toBe(DocumentStatus::DELIVERED)
		->and(fn () => $client->status('8'))->toThrow(RuntimeException::class, 'HTTP 400: Status dokumenta nije moguće dohvatiti (Dokument sa ID-em ne pripada korisniku)')
		->and($client->status('229872'))->toBe($answer(DocumentStatus::DELIVERED, FiscalizationStatus::FAILED, 'S006 Pristupna točka nije ovlaštena za dostavu podataka'))
		// No reason given: none made up, the app words it
		->and($client->status('10'))->toBe($answer(DocumentStatus::DELIVERED, FiscalizationStatus::FAILED, null))
		->and($client->status('11'))->toBe($answer(DocumentStatus::DELIVERED, FiscalizationStatus::FAILED, 'S006 Pristupna točka nije ovlaštena za dostavu podataka', FiscalizationStatus::FAILED, 'S006 Pristupna točka nije ovlaštena za dostavu podataka', 1, [
			['at' => '2026-10-24T20:18:19.100000+02:00', 'status' => FiscalizationStatus::FAILED, 'error' => 'S006 Pristupna točka nije ovlaštena za dostavu podataka', 'reference' => null, 'amount' => null],
		]));
});

it('reports a payment by bank transfer, and says the reason when the intermediary refuses one', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/ereporting/paid/12345' => Http::sequence()
			->push('', 200)
			->push(['error' => 'Greška u parametrima zahtjeva', 'details' => 'Dokument nije fiskaliziran kao izlazni dokument'], 400),
	]);
	$client = app(EPoslovanjeClient::class);

	// ePoslovanje's answer names no identifier of the report, so there is none to return
	expect($client->reportPayment('12345', '2026-10-22', 167.0))->toBeNull();

	Http::assertSent(fn (Request $request) => $request->url() === 'https://test.eposlovanje.hr/api/v2/ereporting/paid/12345'
		&& $request->data() === ['paymentDate' => '2026-10-22', 'paidAmount' => 167.0, 'paymentType' => 1]);
	// Refused on the spot: said as such, for the app to word it as a refusal rather than a line that failed
	expect(fn () => $client->reportPayment('12345', '2026-10-22', 167.0))
		->toThrow(PaymentReportRefusedException::class, 'HTTP 400: Greška u parametrima zahtjeva (Dokument nije fiskaliziran kao izlazni dokument)');
});

it('takes a refusal of the key, the funds or the account on a payment report for one that passes once the account is put right, never for the report refused', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/ereporting/paid/12345' => Http::sequence()
			// The test server's words for a key it does not take (2026-11-11)
			->push(['error' => 'Greška pri autentifikaciji korisnika', 'details' => 'Neispravan, onemogućen ili istekao API ključ.'], 400)
			->push(['error' => 'Zahtjev nije zaprimljen', 'details' => 'Nema dovoljno sredstava na računu'], 400)
			->push(['error' => 'Zahtjev nije zaprimljen', 'details' => 'Korisnički račun je deaktiviran'], 400)
			// The test server's words for an identifier not the account's (2026-11-11): the report's
			->push(['error' => 'Dokument nije pronađen'], 400),
	]);
	$client = app(EPoslovanjeClient::class);
	$messages = ['HTTP 400: Greška pri autentifikaciji korisnika (Neispravan, onemogućen ili istekao API ključ.)', 'HTTP 400: Zahtjev nije zaprimljen (Nema dovoljno sredstava na računu)', 'HTTP 400: Zahtjev nije zaprimljen (Korisnički račun je deaktiviran)'];

	foreach ($messages as $message) {
		$exception = rescue(fn () => $client->reportPayment('12345', '2026-10-22', 167.0), fn (Throwable $exception) => $exception, false);

		expect($exception)->toBeInstanceOf(RuntimeException::class)
			->not->toBeInstanceOf(PaymentReportRefusedException::class)
			->and($exception->getMessage())->toBe($message);
	}

	expect(fn () => $client->reportPayment('12345', '2026-10-22', 167.0))->toThrow(PaymentReportRefusedException::class, 'HTTP 400: Dokument nije pronađen');
});

it('tells a service that is down from a key it refuses when the connection is tested, and an account that fiscalizes nothing', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/ping' => Http::sequence()
			->push('<title>502 Bad Gateway</title>', 502)
			->push(['error' => 'Greška pri autentifikaciji korisnika', 'details' => 'Korisnički račun nije aktiviran'], 400)
			->push(['status' => 'OK', 'message' => 'Svi servisi su pokrenuti i ispravno rade...'])
			->push(['status' => 'OK', 'message' => 'Svi servisi su pokrenuti i ispravno rade...']),
		// The keys as the test server wrote them on 2026-10-24
		'https://test.eposlovanje.hr/api/v2/account/f2settings' => Http::sequence()
			->push(['AutomaticFiscalizeOutgoingInvoices' => true, 'AutomaticFiscalizeIncomingInvoices' => true])
			->push(['AutomaticFiscalizeOutgoingInvoices' => false, 'AutomaticFiscalizeIncomingInvoices' => true]),
	]);
	$client = app(EPoslovanjeClient::class);

	expect(fn () => $client->ping())->toThrow(EInvoiceUnavailableException::class, 'HTTP 502');

	$exception = rescue(fn () => $client->ping(), fn (Throwable $exception) => $exception, false);

	expect($exception)->toBeInstanceOf(RuntimeException::class)
		->not->toBeInstanceOf(EInvoiceUnavailableException::class)
		->and($exception->getMessage())->toBe('HTTP 400: Greška pri autentifikaciji korisnika (Korisnički račun nije aktiviran)');

	$client->ping();

	expect(fn () => $client->ping())->toThrow(RuntimeException::class, 'switch on automatic fiscalization of outgoing documents');

	Http::assertSentCount(6);
});

it('finds the service down, never the key refused, when the account\'s settings get no answer, an answer cut off on its way or a server error', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/ping' => Http::response(['status' => 'OK', 'message' => 'Svi servisi su pokrenuti i ispravno rade...']),
		'https://test.eposlovanje.hr/api/v2/account/f2settings' => Http::sequence()
			->pushFailedConnection('cURL error 28: Operation timed out after 15001 milliseconds')
			->pushResponse(answerCutOff(502, '<title>502 Bad Gate'))
			->push(['error' => 'Service Unavailable'], 503)
			->push(['error' => 'Greška pri autentifikaciji korisnika', 'details' => 'Korisnički račun nije aktiviran'], 400),
	]);
	$client = app(EPoslovanjeClient::class);

	expect(fn () => $client->ping())->toThrow(EInvoiceUnavailableException::class, 'cURL error 28: Operation timed out after 15001 milliseconds')
		->and(fn () => $client->ping())->toThrow(EInvoiceUnavailableException::class, 'HTTP 502: <title>502 Bad Gate')
		->and(fn () => $client->ping())->toThrow(EInvoiceUnavailableException::class, 'HTTP 503');

	// A refusal of the settings is the account's
	$exception = rescue(fn () => $client->ping(), fn (Throwable $exception) => $exception, false);

	expect($exception)->toBeInstanceOf(RuntimeException::class)
		->not->toBeInstanceOf(EInvoiceUnavailableException::class)
		->and($exception->getMessage())->toBe('HTTP 400: Greška pri autentifikaciji korisnika (Korisnički račun nije aktiviran)');
});

it('never says the account\'s API key, however the answer carries it', function () {
	config(['hrEInvoicing.ePoslovanje.apiKey' => '1234567890abcdef&1234567890abcdef']);
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/send' => Http::sequence()
			->push(['error' => 'Greška pri autentifikaciji korisnika', 'details' => 'Ključ 1234567890abcdef&1234567890abcdef nije pronađen'], 400)
			->push('<html><body>Unauthorized: 1234567890abcdef&1234567890abcdef</body></html>', 401)
			// Written as HTML escapes it
			->push('<html><body>Unauthorized: 1234567890abcdef&amp;1234567890abcdef</body></html>', 401),
	]);
	$client = app(EPoslovanjeClient::class);

	$messages = array_map(fn () => rescue(fn () => $client->send('<Invoice/>'), fn (Throwable $exception) => $exception->getMessage(), false), range(1, 3));

	expect($messages)->toBe([
		'HTTP 400: Greška pri autentifikaciji korisnika (Ključ [redacted] nije pronađen)',
		'HTTP 401: <html><body>Unauthorized: [redacted]</body></html>',
		'HTTP 401: <html><body>Unauthorized: [redacted]</body></html>',
	]);
});

it('takes an answer cut off on its way for one that never came, and the service down when the connection is tested', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => answerCutOff(503, '{"error":"Service Unav'),
		'https://test.eposlovanje.hr/api/v2/ping' => answerCutOff(502, '<title>502 Bad Gate'),
	]);
	$client = app(EPoslovanjeClient::class);

	expect(fn () => $client->status('1'))->toThrow(RuntimeException::class, 'HTTP 503: {"error":"Service Unav')
		->and(fn () => $client->ping())->toThrow(EInvoiceUnavailableException::class, 'HTTP 502: <title>502 Bad Gate');
});

it('asks for a document to be fiscalized again', function () {
	Http::fake(['https://test.eposlovanje.hr/api/v2/ereporting/fiscalize/229872' => Http::response('', 200)]);

	app(EPoslovanjeClient::class)->fiscalizeAgain('229872');

	Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === 'https://test.eposlovanje.hr/api/v2/ereporting/fiscalize/229872');
});

it('is not ready without the key, the OIB or the software identifier, and sends nothing', function () {
	config(['hrEInvoicing.ePoslovanje.apiKey' => null]);
	$client = app(EPoslovanjeClient::class);

	expect($client->ready())->toBeFalse()
		->and(fn () => $client->send('<Invoice/>'))->toThrow(RuntimeException::class, 'The intermediary account is not set up.')
		->and(fn () => $client->ping())->toThrow(RuntimeException::class, 'The intermediary account is not set up.');

	config(['hrEInvoicing.ePoslovanje.apiKey' => 'k', 'hrEInvoicing.ePoslovanje.softwareId' => null]);

	expect(app(EPoslovanjeClient::class)->ready())->toBeFalse();

	config(['hrEInvoicing.ePoslovanje.softwareId' => 'EMTOO', 'hrEInvoicing.ePoslovanje.oib' => null]);

	expect(app(EPoslovanjeClient::class)->ready())->toBeFalse();

	Http::assertNothingSent();
});

it('follows a document up on the service that carried it, with that service\'s account, or not at all without one', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 4]),
		'https://eracun.eposlovanje.hr/api/v2/document/status/2' => Http::response(['id' => 2, 'status' => 4]),
	]);
	config(['hrEInvoicing.allowProductionAnywhere' => true]);

	// A tenant on production now, its demo document followed up on the test server with its demo key
	app()->instance(AccountProvider::class, new class implements AccountProvider, AccountsByEnvironment
	{
		public function account(): ?array
		{
			return ['apiKey' => 'production-key', 'oib' => '12345678903', 'softwareId' => 'EMTOO', 'environment' => 'production'];
		}

		public function accountFor(string $environment): ?array
		{
			return ['apiKey' => $environment . '-key', 'oib' => '12345678903', 'softwareId' => 'EMTOO'];
		}
	});

	$manager = app(GatewayManager::class);

	expect($manager->driver('eposlovanje', 'demo')->status('1')['status'])->toBe(DocumentStatus::DELIVERED)
		->and($manager->driver('eposlovanje')->status('2')['status'])->toBe(DocumentStatus::DELIVERED);

	Http::assertSent(fn (Request $request) => $request->url() === 'https://test.eposlovanje.hr/api/v2/document/status/1' && $request->hasHeader('Authorization', 'demo-key'));
	Http::assertSent(fn (Request $request) => $request->url() === 'https://eracun.eposlovanje.hr/api/v2/document/status/2' && $request->hasHeader('Authorization', 'production-key'));

	// The installation's own account is on one service only: a document of the other has no account to go with
	app()->forgetInstance(AccountProvider::class);
	app()->bind(AccountProvider::class, ConfigAccountProvider::class);

	expect(app(EPoslovanjeClient::class)->onEnvironment('production')->ready())->toBeFalse()
		->and(app(EPoslovanjeClient::class)->onEnvironment('demo')->ready())->toBeTrue();
});

it('refuses the production server outside a production installation, sends to it when allowed, and lets the account pick its own environment', function () {
	config(['hrEInvoicing.ePoslovanje.environment' => 'production']);
	Http::fake([
		'https://eracun.eposlovanje.hr/api/v2/document/send' => Http::response(['id' => 1, 'insertedOn' => '2026-10-24T12:00:00+02:00', 'message' => 'OK']),
		'https://test.eposlovanje.hr/api/v2/document/send' => Http::response(['id' => 2, 'insertedOn' => '2026-10-24T12:00:00+02:00', 'message' => 'OK']),
	]);

	expect(fn () => app(EPoslovanjeClient::class)->send('<Invoice/>'))
		->toThrow(RuntimeException::class, 'The intermediary\'s production service is refused outside a production installation.');

	Http::assertNothingSent();

	config(['hrEInvoicing.allowProductionAnywhere' => true]);

	expect(app(EPoslovanjeClient::class)->send('<Invoice/>')['electronicId'])->toBe('1');

	// A tenant still on the test server while the installation's default is production
	app()->instance(AccountProvider::class, new class implements AccountProvider
	{
		public function account(): ?array
		{
			return ['apiKey' => 'test-key', 'oib' => '12345678903', 'softwareId' => 'EMTOO', 'environment' => 'demo'];
		}
	});

	expect(app(EPoslovanjeClient::class)->send('<Invoice/>')['electronicId'])->toBe('2');

	Http::assertSent(fn (Request $request) => $request->url() === 'https://test.eposlovanje.hr/api/v2/document/send' && $request->hasHeader('Authorization', 'test-key'));
});

it('tries a failed delivery again for a week from when ePoslovanje took the document, and holds it undelivered after, which a lookup finds held too', function () {
	$this->travelTo(Carbon::parse('2026-10-30 10:00:00', 'UTC'));
	$failed = fn (int $id, string $inserted) => Http::response(['id' => $id, 'status' => 9, 'insertedOn' => $inserted, 'statusHistory' => [
		['createdOn' => $inserted, 'status' => 2, 'statusText' => 'Validacija završena, čeka slanje'],
		['createdOn' => $inserted, 'status' => 9, 'statusText' => 'Neuspješna isporuka'],
	], 'eReportingRequests' => []]);
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => $failed(1, '2026-10-28T09:00:00+01:00'),
		'https://test.eposlovanje.hr/api/v2/document/status/2' => $failed(2, '2026-10-22T09:00:00+02:00'),
		'https://test.eposlovanje.hr/api/v2/document/status/3' => $failed(3, '0001-01-01T00:00:00'),
		'https://test.eposlovanje.hr/api/v2/document/outgoing*' => Http::sequence()
			->push([['id' => 2, 'documentId' => '7/P1/1', 'issuedOn' => '2026-10-22T09:00:00', 'insertedOn' => '2026-10-22T09:00:00+02:00', 'status' => 9]])
			->push([]),
	]);
	$client = app(EPoslovanjeClient::class);

	// A date before the year 2000 is read as it is written here, not as a blank one: long past its week
	expect($client->status('3'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'deliveryRetriesUntil' => null]);

	// Two days in: on its way still, tried until the end of the seventh day after ePoslovanje took it
	expect($client->status('1'))->toMatchArray(['status' => DocumentStatus::SENT, 'error' => null, 'fiscalization' => null, 'deliveryRetriesUntil' => '2026-11-04T23:59:59+01:00'])
		// Past the week: undelivered, never fiscalized, and held until deleted there; the status's own name is no reason
		->and($client->status('2'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'error' => null, 'fiscalization' => null, 'rejectionReason' => null, 'fiscalizationError' => null, 'deliveryRetriesUntil' => null])
		->and($client->sentDocument('7/P1/1', Carbon::parse('2026-10-22 07:00:00', 'UTC')))->toBe(['electronicId' => '2', 'status' => DocumentStatus::UNDELIVERED])
		->and(DocumentStatus::UNDELIVERED->isHeld())->toBeTrue();
});

it('tries a failed delivery again until the end of the seventh day after ePoslovanje took the document, in Croatian time, as its tries run once a night around midnight', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 9, 'insertedOn' => '2026-10-28T00:10:00+01:00', 'statusHistory' => [
			['createdOn' => '2026-10-28T00:10:00+01:00', 'status' => 9, 'statusText' => 'Neuspješna isporuka'],
		], 'eReportingRequests' => []]),
	]);
	$client = app(EPoslovanjeClient::class);

	// Twenty past midnight a week after it was taken at ten past: that night's try may be still to come
	$this->travelTo(Carbon::parse('2026-11-03 23:20:00', 'UTC'));
	expect($client->status('1'))->toMatchArray(['status' => DocumentStatus::SENT, 'deliveryRetriesUntil' => '2026-11-04T23:59:59+01:00']);

	// Midnight once the seventh day is over: no try is left
	$this->travelTo(Carbon::parse('2026-11-04 23:00:00', 'UTC'));
	expect($client->status('1'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'deliveryRetriesUntil' => null]);
});

it('reads the moment ePoslovanje took the document, which it writes without an offset, in Croatian time whatever zone the app runs in, and one written with an offset by its offset', function () {
	$failed = fn (int $id, string $inserted) => Http::response(['id' => $id, 'status' => 9, 'insertedOn' => $inserted, 'statusHistory' => [
		['createdOn' => $inserted, 'status' => 9, 'statusText' => 'Neuspješna isporuka'],
	], 'eReportingRequests' => []]);
	Http::fake([
		// Taken at 23:30 in winter and at 22:30 in summer, Croatian time, written as ePoslovanje writes it (2026-11-11)
		'https://test.eposlovanje.hr/api/v2/document/status/1' => $failed(1, '2026-11-11T23:30:00.338685'),
		'https://test.eposlovanje.hr/api/v2/document/status/2' => $failed(2, '2026-07-10T22:30:00'),
		// The winter moment with its offset, and 23:30 UTC, half past midnight in Zagreb, whose offset outweighs Croatian time
		'https://test.eposlovanje.hr/api/v2/document/status/3' => $failed(3, '2026-11-11T23:30:00+01:00'),
		'https://test.eposlovanje.hr/api/v2/document/status/4' => $failed(4, '2026-11-11T23:30:00+00:00'),
	]);
	$client = app(EPoslovanjeClient::class);

	expect(config('app.timezone'))->toBe('UTC');

	// The last minute of the seventh day after 11 November in Zagreb (winter time, an hour ahead of UTC)
	$this->travelTo(Carbon::parse('2026-11-18 22:59:00', 'UTC'));
	expect($client->status('1'))->toMatchArray(['status' => DocumentStatus::SENT, 'deliveryRetriesUntil' => '2026-11-18T23:59:59+01:00'])
		->and($client->status('3'))->toMatchArray(['status' => DocumentStatus::SENT, 'deliveryRetriesUntil' => '2026-11-18T23:59:59+01:00'])
		->and($client->status('4'))->toMatchArray(['status' => DocumentStatus::SENT, 'deliveryRetriesUntil' => '2026-11-19T23:59:59+01:00']);

	// Past midnight in Zagreb: those taken at 23:30 Croatian time are given up, the one taken at half past midnight is not
	$this->travelTo(Carbon::parse('2026-11-18 23:00:01', 'UTC'));
	expect($client->status('1'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'deliveryRetriesUntil' => null])
		->and($client->status('3'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'deliveryRetriesUntil' => null])
		->and($client->status('4'))->toMatchArray(['status' => DocumentStatus::SENT, 'deliveryRetriesUntil' => '2026-11-19T23:59:59+01:00']);

	// Summer time, two hours ahead of UTC: the last minute of 17 July in Zagreb, then past its midnight
	$this->travelTo(Carbon::parse('2026-07-17 21:59:00', 'UTC'));
	expect($client->status('2'))->toMatchArray(['status' => DocumentStatus::SENT, 'deliveryRetriesUntil' => '2026-07-17T23:59:59+02:00']);

	$this->travelTo(Carbon::parse('2026-07-17 22:00:01', 'UTC'));
	expect($client->status('2'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'deliveryRetriesUntil' => null]);
});

it('gives the reason ePoslovanje notes beside a failed delivery, while it tries again and once it stopped, from the latest such entry of the history', function () {
	$this->travelTo(Carbon::parse('2026-10-30 10:00:00', 'UTC'));
	$failed = fn (int $id, string $inserted, array $history) => Http::response(['id' => $id, 'status' => 9, 'insertedOn' => $inserted, 'statusHistory' => $history, 'eReportingRequests' => []]);
	$entry = fn (string $createdOn, string $note) => ['createdOn' => $createdOn, 'status' => 9, 'statusText' => 'Neuspješna isporuka', 'note' => $note];
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/3' => $failed(3, '2026-10-28T09:00:00+01:00', [$entry('2026-10-28T09:05:00+01:00', ' Primatelj nema poslovnu jedinicu 1200 ')]),
		'https://test.eposlovanje.hr/api/v2/document/status/4' => $failed(4, '2026-10-22T09:00:00+02:00', [
			$entry('2026-10-23T09:05:00+02:00', 'Primatelj nema poslovnu jedinicu 1200'),
			$entry('2026-10-22T09:05:00+02:00', 'Primatelj nije dostupan'),
		]),
		'https://test.eposlovanje.hr/api/v2/document/status/5' => $failed(5, '2026-10-22T09:00:00+02:00', [$entry('2026-10-22T09:05:00+02:00', '  ')]),
	]);
	$client = app(EPoslovanjeClient::class);

	// Two days in: still tried, with the reason given so far
	expect($client->status('3'))->toMatchArray(['status' => DocumentStatus::SENT, 'error' => 'Primatelj nema poslovnu jedinicu 1200', 'deliveryRetriesUntil' => '2026-11-04T23:59:59+01:00'])
		// Past the week: undelivered, with the reason of its latest failed try, and neither a rejection nor a fiscalization
		->and($client->status('4'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'error' => 'Primatelj nema poslovnu jedinicu 1200', 'rejectionReason' => null, 'fiscalizationError' => null, 'deliveryRetriesUntil' => null])
		// A blank note is no reason
		->and($client->status('5'))->toMatchArray(['status' => DocumentStatus::UNDELIVERED, 'error' => null]);
});

it('takes the latest payment report and failed delivery by the moment each was made, not by the text of its date, and one without an offset in Croatian time', function () {
	$this->travelTo(Carbon::parse('2026-10-26 10:00:00', 'UTC'));
	$refused = ['success' => false, 'errorCode' => 'S006', 'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka'];
	$fiscalized = ['type' => 1, 'createdOn' => '2026-10-24T12:00:00+02:00', 'success' => true, 'completedOn' => '2026-10-24T12:00:05+02:00'];
	Http::fake([
		// Refused at 02:40 summer time, then made again and taken 25 minutes later, at 02:05 winter time
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 4, 'eReportingRequests' => [
			$fiscalized,
			['type' => 4, 'createdOn' => '2026-10-25T02:40:00+02:00', ...$refused, 'completedOn' => '2026-10-25T02:40:01+02:00'],
			['type' => 4, 'createdOn' => '2026-10-25T02:05:00+01:00', 'success' => true, 'completedOn' => '2026-10-25T02:05:01+01:00'],
		]]),
		// Refused at 23:00 Croatian time that evening, written as ePoslovanje writes it (22:00 UTC), then taken at 22:30 UTC
		'https://test.eposlovanje.hr/api/v2/document/status/2' => Http::response(['id' => 2, 'status' => 4, 'eReportingRequests' => [
			$fiscalized,
			['type' => 4, 'createdOn' => '2026-10-25T22:30:00Z', 'success' => true, 'completedOn' => '2026-10-25T22:30:01Z'],
			['type' => 4, 'createdOn' => '2026-10-25T23:00:00', ...$refused, 'completedOn' => '2026-10-25T23:00:01'],
		]]),
		// Taken at 02:30 summer time, its delivery failed at 02:40 and again 25 minutes later, at 02:05 winter time
		'https://test.eposlovanje.hr/api/v2/document/status/3' => Http::response(['id' => 3, 'status' => 9, 'insertedOn' => '2026-10-25T02:30:00+02:00', 'statusHistory' => [
			['createdOn' => '2026-10-25T02:40:00+02:00', 'status' => 9, 'statusText' => 'Neuspješna isporuka', 'note' => 'Primatelj nije dostupan'],
			['createdOn' => '2026-10-25T02:05:00+01:00', 'status' => 9, 'statusText' => 'Neuspješna isporuka', 'note' => 'Primatelj nema poslovnu jedinicu 1200'],
		], 'eReportingRequests' => []]),
	]);
	$client = app(EPoslovanjeClient::class);

	expect(config('app.timezone'))->toBe('UTC')
		->and($client->status('1'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentError' => null, 'paymentReports' => 2])
		->and($client->status('2'))->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentError' => null, 'paymentReports' => 2])
		->and($client->status('3'))->toMatchArray(['status' => DocumentStatus::SENT, 'error' => 'Primatelj nema poslovnu jedinicu 1200']);
});

it('lists a payment report with the moment ePoslovanje took it, its answer, its identifier and its amount, as the test server answered one on 2026-12-28', function () {
	Http::fake([
		// The test server's answer to a report of 13:22:52 that day, Croatian time, its identifier made up here
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response('{"id":1,"status":4,"eReportingRequests":[{"type":4,"createdOn":"2026-12-28T13:22:52.898","success":true,"completedOn":"2026-12-28T13:22:53.148","referenceId":"3f0c1d2e-0000-4000-8000-000000000001","paymentDate":"2026-12-28","paidAmount":120,"paymentType":1}]}'),
	]);

	$answer = app(EPoslovanjeClient::class)->status('1');

	expect($answer['paymentReportList'])->toBe([
		['at' => '2026-12-28T13:22:52.898000+01:00', 'status' => FiscalizationStatus::FISCALIZED, 'error' => null, 'reference' => '3f0c1d2e-0000-4000-8000-000000000001', 'amount' => 120.0],
	])
		->and($answer['paymentReportTimesAreReceipt'])->toBeTrue()
		->and($answer)->toMatchArray(['payment' => FiscalizationStatus::FISCALIZED, 'paymentError' => null, 'paymentReports' => 1]);
});

it('lists the payment reports oldest first by the moment each was made, never by the listing or the text of the date, one without an offset in Croatian time and those without a moment last', function () {
	$report = fn (string $reference, ?string $createdOn) => ['type' => 4, 'createdOn' => $createdOn, 'success' => true, 'referenceId' => $reference];
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 4, 'eReportingRequests' => [
			$report('blank', ''),
			// 25 minutes after the one of 02:40 summer time, the night summer time ends
			$report('winter', '2026-10-25T02:05:00+01:00'),
			$report('summer', '2026-10-25T02:40:00+02:00'),
			// The same moment three ways, as listed
			$report('same-1', '2026-10-25T01:00:00+02:00'),
			$report('same-2', '2026-10-24T23:00:00Z'),
			$report('same-3', '2026-10-25T01:00:00'),
			// Half an hour before those in Croatian time, an hour and a half after them if read in the app's UTC
			$report('no-offset', '2026-10-25T00:30:00.25'),
			// 150 milliseconds before it
			$report('first', '2026-10-24T22:30:00.1Z'),
			$report('unreadable', 'nije vrijeme'),
			$report('none', null),
		]]),
	]);

	$list = app(EPoslovanjeClient::class)->status('1')['paymentReportList'];

	expect(config('app.timezone'))->toBe('UTC')
		->and(array_column($list, 'at', 'reference'))->toBe([
			'first' => '2026-10-24T22:30:00.100000+00:00',
			'no-offset' => '2026-10-25T00:30:00.250000+02:00',
			'same-1' => '2026-10-25T01:00:00.000000+02:00',
			'same-2' => '2026-10-24T23:00:00.000000+00:00',
			'same-3' => '2026-10-25T01:00:00.000000+02:00',
			'summer' => '2026-10-25T02:40:00.000000+02:00',
			'winter' => '2026-10-25T02:05:00.000000+01:00',
			'blank' => null,
			'unreadable' => null,
			'none' => null,
		]);
});

it('takes a date before the year 2000, such as .NET\'s empty one, for none, so the payment report is listed last without a moment', function (string $empty) {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 4, 'eReportingRequests' => [
			['type' => 4, 'createdOn' => $empty, 'success' => true, 'referenceId' => 'taken'],
			['type' => 4, 'createdOn' => '2026-12-28T10:00:00', 'success' => false, 'completedOn' => '2026-12-28T10:00:01', 'referenceId' => 'refused'],
			// The first moment of 2000 is a moment
			['type' => 4, 'createdOn' => '2000-01-01T00:00:00', 'success' => true, 'referenceId' => 'first'],
		]]),
	]);

	$answer = app(EPoslovanjeClient::class)->status('1');

	expect(array_column($answer['paymentReportList'], 'at', 'reference'))->toBe([
		'first' => '2000-01-01T00:00:00.000000+01:00',
		'refused' => '2026-12-28T10:00:00.000000+01:00',
		'taken' => null,
	])
		// The latest by its moment, one without a moment counting as the earliest here
		->and($answer)->toMatchArray(['payment' => FiscalizationStatus::FAILED, 'paymentReports' => 3]);
})->with([
	'.NET\'s empty date' => '0001-01-01T00:00:00',
	'with fractions' => '0001-01-01T00:00:00.0000000',
	'with an offset' => '0001-01-01T00:00:00+00:00',
	'the last moment of 1999' => '1999-12-31T23:59:59',
]);

it('reads each payment report\'s own answer, taken, refused with the tax authority\'s reason or still waited for, the latest of them the payment\'s, and lists no request of another kind', function () {
	$request = fn (int $minute, array $fields) => ['type' => 4, 'createdOn' => sprintf('2026-12-28T10:%02d:00', $minute), 'referenceId' => 'r' . $minute, ...$fields];
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 4, 'eReportingRequests' => [
			$request(0, ['type' => 1, 'success' => true, 'completedOn' => '2026-12-28T10:00:01']),
			$request(1, ['success' => true, 'completedOn' => '2026-12-28T10:01:01']),
			$request(2, ['success' => false, 'completedOn' => '2026-12-28T10:02:01']),
			$request(3, ['success' => false]),
			$request(4, []),
			$request(5, ['type' => 2, 'success' => true]),
			$request(6, ['success' => false, 'errorCode' => 'S006', 'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka', 'completedOn' => '2026-12-28T10:06:01']),
		]]),
	]);

	$answer = app(EPoslovanjeClient::class)->status('1');

	expect(array_map(fn (array $report) => [$report['reference'], $report['status'], $report['error']], $answer['paymentReportList']))->toBe([
		['r1', FiscalizationStatus::FISCALIZED, null],
		// Refused with no reason given: none made up
		['r2', FiscalizationStatus::FAILED, null],
		// Neither completed nor given a reason, so not answered yet
		['r3', FiscalizationStatus::WAITING, null],
		['r4', FiscalizationStatus::WAITING, null],
		['r6', FiscalizationStatus::FAILED, 'S006 Pristupna točka nije ovlaštena za dostavu podataka'],
	])
		->and($answer)->toMatchArray(['payment' => FiscalizationStatus::FAILED, 'paymentError' => 'S006 Pristupna točka nije ovlaštena za dostavu podataka', 'paymentReports' => 5]);
});

it('takes a request marked no success for waiting while its completedOn is no real date, and for refused once it is completed or gives a reason', function (string $completedOn, FiscalizationStatus $answer, array $reason = []) {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 4, 'eReportingRequests' => [
			['type' => 4, 'createdOn' => '2026-12-28T13:22:52.898', 'success' => false, 'completedOn' => $completedOn, ...$reason],
		]]),
	]);
	$error = $reason === [] ? null : 'S006 Pristupna točka nije ovlaštena za dostavu podataka';

	$status = app(EPoslovanjeClient::class)->status('1');

	expect($status)->toMatchArray(['payment' => $answer, 'paymentError' => $error])
		->and($status['paymentReportList'][0])->toMatchArray(['at' => '2026-12-28T13:22:52.898000+01:00', 'status' => $answer, 'error' => $error]);
})->with([
	'.NET\'s empty date' => ['0001-01-01T00:00:00', FiscalizationStatus::WAITING],
	'the last second before 2000' => ['1999-12-31T23:59:59', FiscalizationStatus::WAITING],
	'a word' => ['nepoznato', FiscalizationStatus::WAITING],
	'the first second of 2000' => ['2000-01-01T00:00:00', FiscalizationStatus::FAILED],
	'a moment' => ['2026-12-28T13:22:53.148', FiscalizationStatus::FAILED],
	'.NET\'s empty date, with a reason' => ['0001-01-01T00:00:00', FiscalizationStatus::FAILED, ['errorCode' => 'S006', 'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka']],
	'a blank one, with a reason' => ['', FiscalizationStatus::FAILED, ['errorCode' => 'S006', 'errorDescription' => 'Pristupna točka nije ovlaštena za dostavu podataka']],
]);

it('takes a payment report\'s blank identifier for none, and an amount that is missing or no number for unknown, never for zero', function () {
	$report = fn (int $minute, array $fields) => ['type' => 4, 'createdOn' => sprintf('2026-12-28T10:%02d:00', $minute), 'success' => true, ...$fields];
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/1' => Http::response(['id' => 1, 'status' => 4, 'eReportingRequests' => [
			$report(1, ['referenceId' => ' af2cd-1234 ', 'paidAmount' => 167.5]),
			// A payment taken back
			$report(2, ['referenceId' => '  ', 'paidAmount' => '-167.50']),
			$report(3, ['referenceId' => null, 'paidAmount' => null]),
			$report(4, ['paidAmount' => 'nepoznato']),
			$report(5, ['paidAmount' => '']),
			$report(6, []),
			// .NET's empty identifier, which every report would share
			$report(7, ['referenceId' => '00000000-0000-0000-0000-000000000000', 'paidAmount' => 0]),
			$report(8, ['referenceId' => '0']),
			$report(9, ['referenceId' => '000']),
			$report(10, ['referenceId' => '0-0']),
			// One that only begins, or ends, with zeros is an identifier like any other
			$report(11, ['referenceId' => '00000000-0000-0000-0000-000000000001']),
			$report(12, ['referenceId' => '00100']),
			$report(13, ['referenceId' => '0a1b-0']),
		]]),
	]);

	$list = app(EPoslovanjeClient::class)->status('1')['paymentReportList'];

	expect(array_column($list, 'reference'))->toBe(['af2cd-1234', null, null, null, null, null, null, null, null, null, '00000000-0000-0000-0000-000000000001', '00100', '0a1b-0'])
		->and(array_column($list, 'amount'))->toBe([167.5, -167.5, null, null, null, null, 0.0, null, null, null, null, null, null]);
});

it('takes a document the buyer approved or paid for accepted, after which no rejection comes, and the buyer\'s rejection with its note', function () {
	$document = fn (int $id, int $status, array $history = []) => Http::response(['id' => $id, 'status' => $status, 'statusHistory' => $history, 'eReportingRequests' => []]);
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/document/status/4' => $document(4, 4),
		'https://test.eposlovanje.hr/api/v2/document/status/5' => $document(5, 5),
		'https://test.eposlovanje.hr/api/v2/document/status/6' => $document(6, 6, [['createdOn' => '2026-10-29T10:00:00+01:00', 'status' => 6, 'statusText' => 'Odbijen', 'note' => 'Pogrešna poslovna jedinica']]),
		'https://test.eposlovanje.hr/api/v2/document/status/7' => $document(7, 7),
		'https://test.eposlovanje.hr/api/v2/document/status/8' => $document(8, 8),
	]);
	$client = app(EPoslovanjeClient::class);

	expect(collect([4, 5, 7, 8])->map(fn (int $id) => [$client->status((string) $id)['status'], $client->status((string) $id)['accepted']])->all())
		->toBe([[DocumentStatus::DELIVERED, false], [DocumentStatus::DELIVERED, true], [DocumentStatus::DELIVERED, true], [DocumentStatus::DELIVERED, true]])
		->and($client->status('6'))->toMatchArray(['status' => DocumentStatus::REJECTED, 'error' => 'Pogrešna poslovna jedinica', 'rejectionReason' => 'Pogrešna poslovna jedinica', 'accepted' => false]);
});

it('lists a company\'s business units by their own codes, and none for a company without any', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/businessunits/69693144506' => Http::response([
			['name' => 'HŠ D.O.O. UPRAVA ŠUMA PODRUŽNICA SENJ', 'code' => '9934:69693144506::HR99:1200'],
			['name' => 'Podružnica Split', 'code' => '9934:69693144506::HR99:1300'],
		]),
		'https://test.eposlovanje.hr/api/v2/businessunits/12345678903' => Http::response([]),
	]);
	$client = app(EPoslovanjeClient::class);

	expect($client->businessUnits('69693144506'))->toBe([
		['name' => 'HŠ D.O.O. UPRAVA ŠUMA PODRUŽNICA SENJ', 'code' => '1200'],
		['name' => 'Podružnica Split', 'code' => '1300'],
	])
		->and($client->businessUnits('12345678903'))->toBe([]);

	Http::assertSent(fn (Request $request) => $request->url() === 'https://test.eposlovanje.hr/api/v2/businessunits/69693144506' && $request->hasHeader('Authorization'));
});

it('leaves out a business unit whose code no document could name, rather than fail the listing of the others', function () {
	Http::fake([
		'https://test.eposlovanje.hr/api/v2/businessunits/69693144506' => Http::response([
			['name' => 'Podružnica Senj', 'code' => '9934:69693144506::HR99:1200'],
			// A space in its code, and another company's unit
			['name' => 'Podružnica Rab', 'code' => '9934:69693144506::HR99:PJ 1'],
			['name' => 'Podružnica Pag', 'code' => '9934:12345678903::HR99:1400'],
		]),
	]);

	expect(app(EPoslovanjeClient::class)->businessUnits('69693144506'))->toBe([['name' => 'Podružnica Senj', 'code' => '1200']]);
});
