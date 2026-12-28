<?php

namespace GTCrais\HrEInvoicing\Testing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use GTCrais\HrEInvoicing\Contracts\EInvoiceGateway;
use GTCrais\HrEInvoicing\Contracts\FiscalizesAgain;
use GTCrais\HrEInvoicing\Contracts\ListsBusinessUnits;
use GTCrais\HrEInvoicing\DocumentStatus;
use GTCrais\HrEInvoicing\Exceptions\EInvoiceRefusedException;
use GTCrais\HrEInvoicing\Exceptions\EInvoiceUnavailableException;
use GTCrais\HrEInvoicing\Exceptions\PaymentReportRefusedException;
use GTCrais\HrEInvoicing\FiscalizationStatus;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Answers in place of the intermediary: an identifier for every e-invoice sent, the standing a test set for it, and a
 * record of the payments reported, with the tax authority's answer to them and how many it holds of each document;
 * told to fail the next few calls, it does (a refusal of the document only when one is sent, the service down only when
 * the connection is tested, as the real clients throw them); told to refuse the next payment report, it refuses it at
 * once, as Moj-eRačun does, and still counts it; and told to lose the next answer, it keeps the document (or the
 * payment report) and fails as a timeout would, and can keep such a document out of the next lookups, as an
 * intermediary whose lists do not show it yet. Like the real ones, it refuses a document of a number it holds already
 * for the year, unless the one it holds was refused, an undelivered one included until a test deletes it
 * (deleteDocument(), as ePoslovanje's user deletes one in its web application); and it lists the business units a test
 * gave a company (businessUnits). It lists the payment reports it took one by one (status()'s paymentReportList), each
 * with its moment, its answer, an identifier of its own and its amount, as ePoslovanje does unless a test tells it
 * otherwise: whose moment it names (paymentReportTimesAreReceipt), a clock apart from the app's (paymentClockSeconds),
 * the identifier returned by reportPayment() (paymentReferencesReturned), no amounts (paymentAmountsListed), no list at
 * all (listsPaymentReports), a report listed late (listNextPaymentReportLate()) or a list of the test's own
 * (setPaymentReportList()). When
 * config('hrEInvoicing.gateway') is "fake" it is the gateway, one for the whole run, and GatewayManager hands it out
 * for every intermediary and service as a FakeIntermediary, which can do what that intermediary's real client can,
 * needs an account there as the client does, and makes its calls through this fake as that intermediary on that
 * service: every call is recorded with the intermediary and the service it was meant for (`calls`), and a document is
 * found only through the intermediary and the service it was sent through, as the real ones know nothing of the
 * others' documents. Asked directly, as a test does, it stands for none and finds every document. A test resets it
 * before it starts and reads what was sent.
 */
class FakeEInvoiceGateway implements EInvoiceGateway, FiscalizesAgain, ListsBusinessUnits
{
	/** The time zone the payment reports' moments are written in, and one a test gives without an offset is read in: Croatian time, as the real clients read it */
	protected const string TIMEZONE = 'Europe/Zagreb';

	/** The first year a moment a test gives a payment report can name, as the real clients read one: an earlier date is an empty one */
	protected const int EARLIEST_YEAR = 2000;

	/** @var list<string> */
	public array $sent = [];

	/** @var list<array{electronicId: string, paidOn: string, amount: float, intermediary: ?string, environment: ?string}> */
	public array $payments = [];

	/** The documents asked to be fiscalized again @var list<string> */
	public array $refiscalized = [];

	/** Every call with the intermediary and service it stood in for @var list<array{method: string, electronicId: ?string, intermediary: ?string, environment: ?string}> */
	public array $calls = [];

	public int $pings = 0;

	public bool $ready = true;

	/** Each document's standing: error is its failed fiscalization's reason (or a refused or undelivered one's, or the reason of a delivery still tried again), rejectionReason why the buyer rejected it, deliveryRetriesUntil until when a failed delivery is tried again, accepted whether the buyer approved or paid it @var array<string, array{status: DocumentStatus, fiscalization: ?FiscalizationStatus, error: ?string, payment: ?FiscalizationStatus, paymentError: ?string, paymentReports: int, answersError: ?string, rejectionReason: ?string, deliveryRetriesUntil: ?string, accepted: bool}> */
	public array $statuses = [];

	/** The business units of each company, by its OIB, as businessUnits() lists them @var array<string, list<array{name: string, code: string}>> */
	public array $businessUnits = [];

	/** The standing a freshly sent document gets */
	public DocumentStatus $sendStatus = DocumentStatus::SENT;

	/** The tax authority's answer to a payment as it is reported, which status() then tells */
	public ?FiscalizationStatus $paymentAnswer = FiscalizationStatus::FISCALIZED;

	/**
	 * Whether the moment of a listed payment report is the one the fake took it at, for good, as ePoslovanje lists it;
	 * false lists the moment its answer was given, null while it waits for one, as Moj-eRačun may
	 */
	public bool $paymentReportTimesAreReceipt = true;

	/** The seconds the intermediary's clock runs ahead of this one, or behind when negative, in the moments of the payment reports from now on */
	public int $paymentClockSeconds = 0;

	/** Whether reportPayment() returns the report's identifier, as Moj-eRačun does; the list carries it either way */
	public bool $paymentReferencesReturned = false;

	/** Whether the listed payment reports carry their amounts, as ePoslovanje's do; Moj-eRačun's carry none */
	public bool $paymentAmountsListed = true;

	/** Whether status() lists the payment reports at all; false stands for a gateway that gives no list, which is null then */
	public bool $listsPaymentReports = true;

	/** Sends whose document is kept but whose answer never comes back */
	public int $answersToLose = 0;

	/** Payment reports kept but whose answer never comes back */
	public int $paymentAnswersToLose = 0;

	/** The failures a test told it to come, each with the calls it fails (null: any) @var list<array{exception: RuntimeException, methods: ?list<string>}> */
	protected array $failures = [];

	/** The payment reports the tax authority is to refuse at once, as Moj-eRačun answers them, each with its reason @var list<string> */
	protected array $paymentRefusals = [];

	/** The payment reports to come that are listed only later */
	protected int $paymentReportsToListLate = 0;

	/** The payment reports taken of each document, by its identifier, in the order they were taken: answer is null for one taken with a null paymentAnswer, late says it is not listed yet @var array<string, list<array{takenAt: CarbonImmutable, answeredAt: ?CarbonImmutable, answer: ?FiscalizationStatus, error: ?string, reference: string, amount: float, late: bool}>> */
	protected array $paymentReportsTaken = [];

	/** The payment reports a test listed for a document in place of the fake's own, by its identifier, in the order given @var array<string, list<array{at: ?CarbonImmutable, status: FiscalizationStatus, error: ?string, reference: ?string, amount: ?float}>> */
	protected array $paymentReportsGiven = [];

	/** The lookups the next document whose answer is lost is kept out of */
	protected int $lookupsToHide = 0;

	/** The documents kept out of lookups, with how many more lookups of them they are kept out of, by identifier @var array<string, int> */
	protected array $hiddenFromLookups = [];

	/** When each document was sent, by its index in sent @var list<CarbonImmutable> */
	protected array $sentAt = [];

	/** The intermediary and service each document was sent through, by its identifier @var array<string, array{intermediary: string, environment: ?string}> */
	protected array $sentThrough = [];

	/** The intermediary and service the calls stand in for now, none when the fake is asked directly */
	protected ?string $intermediary = null;

	protected ?string $environment = null;

	public function __construct()
	{
		$this->reset();
	}

	public function reset(): void
	{
		$this->sent = [];
		$this->sentAt = [];
		$this->sentThrough = [];
		$this->payments = [];
		$this->refiscalized = [];
		$this->calls = [];
		$this->pings = 0;
		$this->ready = true;
		$this->statuses = [];
		$this->businessUnits = [];
		$this->sendStatus = DocumentStatus::SENT;
		$this->paymentAnswer = FiscalizationStatus::FISCALIZED;
		$this->paymentReportTimesAreReceipt = true;
		$this->paymentClockSeconds = 0;
		$this->paymentReferencesReturned = false;
		$this->paymentAmountsListed = true;
		$this->listsPaymentReports = true;
		$this->answersToLose = 0;
		$this->paymentAnswersToLose = 0;
		$this->failures = [];
		$this->paymentRefusals = [];
		$this->paymentReportsToListLate = 0;
		$this->paymentReportsTaken = [];
		$this->paymentReportsGiven = [];
		$this->lookupsToHide = 0;
		$this->hiddenFromLookups = [];
		$this->intermediary = null;
		$this->environment = null;
	}

	/**
	 * Stand in for the named intermediary on the given service (null: any) from now on, or for none; FakeIntermediary
	 * stands in for its own around each of its calls.
	 */
	public function standingInFor(?string $intermediary, ?string $environment = null): static
	{
		$this->intermediary = $intermediary;
		$this->environment = $environment;

		return $this;
	}

	/**
	 * Fail the next calls, whatever they are, with the given error, the way the intermediary does when it cannot be
	 * reached or answers with an error.
	 */
	public function failNext(int $times = 1, string $error = 'cURL error 28: Connection timed out'): void
	{
		for ($i = 0; $i < $times; $i++) {
			$this->failures[] = ['exception' => new RuntimeException($error), 'methods' => null];
		}
	}

	/**
	 * Refuse the next document sent, as the intermediary does with one that breaks its rules; only a send is refused so,
	 * as only the real clients' send() throws it, and a lookup or a status asked before it passes.
	 */
	public function refuseNext(string $error = 'HTTP 400: [HR-BR-37] - Račun mora sadržavati oznaku operatera (HR-BT-4)'): void
	{
		$this->failures[] = ['exception' => new EInvoiceRefusedException($error), 'methods' => ['send']];
	}

	/**
	 * Fail the next connection test (ping()) as the intermediary does while its service is down, so the account is never
	 * tried; only the real clients' ping() throws it.
	 */
	public function unavailableNext(string $error = 'HTTP 500'): void
	{
		$this->failures[] = ['exception' => new EInvoiceUnavailableException($error), 'methods' => ['ping']];
	}

	/**
	 * Keep the next document sent, but fail the send as a timeout would, as if the answer were lost on the way back.
	 */
	public function loseNextAnswer(): void
	{
		$this->answersToLose++;
	}

	/**
	 * Keep the next document whose answer is lost (loseNextAnswer()) out of the next lookups of it (sentDocument()), as
	 * an intermediary whose lists do not show a document yet minutes after it took it: a send of it again meanwhile is
	 * refused for its number, as the real ones refuse it; the lookup after those finds it.
	 */
	public function hideFromLookup(int $calls = 1): void
	{
		$this->lookupsToHide = max(0, $calls);
	}

	/**
	 * Keep the next payment report, but fail the call as a timeout would, as if the answer were lost on the way back.
	 */
	public function loseNextPaymentAnswer(): void
	{
		$this->paymentAnswersToLose++;
	}

	/**
	 * Have the tax authority refuse the next payment report at once, as Moj-eRačun answers one: reportPayment() throws
	 * the refusal ("HTTP 400: " and the reason), and the report still counts among those the intermediary holds
	 * (paymentReports), its answer failed with the reason (payment, paymentError), as Moj-eRačun's status() then reads
	 * it. A report not refused so is answered as paymentAnswer says, later in status(), as ePoslovanje answers.
	 */
	public function refusePaymentNext(string $reason = 'S006 Pristupna točka nije ovlaštena za dostavu podataka'): void
	{
		$this->paymentRefusals[] = $reason;
	}

	/**
	 * Take the next payment report, whatever comes of it, but keep it out of status(), out of the list, the count and the
	 * payment's answer alike, until listLatePaymentReports() is called, as an intermediary whose answers do not show a
	 * report yet minutes after it took it.
	 */
	public function listNextPaymentReportLate(): void
	{
		$this->paymentReportsToListLate++;
	}

	/**
	 * List the payment reports kept out of status() until now (listNextPaymentReportLate()), each with the moment it was
	 * taken at, not this one, and counted; the payment's answer is then the one of the report taken last, of all the fake
	 * holds.
	 */
	public function listLatePaymentReports(): void
	{
		foreach ($this->paymentReportsTaken as $electronicId => $reports) {
			$late = array_keys(array_filter($reports, fn (array $report) => $report['late']));

			foreach ($late as $index) {
				$this->paymentReportsTaken[$electronicId][$index]['late'] = false;
			}

			if ($late === [] || !isset($this->statuses[$electronicId])) {
				continue;
			}

			$this->statuses[$electronicId]['paymentReports'] += count($late);

			// A report taken after it, and listed before, keeps its own answer the payment's
			if (end($late) === array_key_last($reports)) {
				$this->statuses[$electronicId]['payment'] = end($reports)['answer'];
				$this->statuses[$electronicId]['paymentError'] = end($reports)['error'];
			}
		}
	}

	/**
	 * List these payment reports of a document from now on in place of the fake's own, each of a moment (at: a string,
	 * read in Croatian time when it carries no offset, or a date), a status (waiting when none is given, as a report no
	 * one has answered), an error, a reference and an amount, null where left out. They are answered as given, whatever
	 * paymentClockSeconds, paymentAmountsListed and setStatus() say, but for what both clients read otherwise: a moment that
	 * cannot be read, or of before EARLIEST_YEAR, is null (momentOf()), and so is a reference that names none, while one
	 * that is kept loses the spaces around it (referenceOf()). They are in the clients' order: the oldest first, those
	 * without a moment last. payment, paymentError and paymentReports are then answered from them as MojEracunClient derives
	 * them, whatever paymentReportTimesAreReceipt says: the answer of the latest by its moment, to the whole second, where
	 * the one given last is the latest of those within one second, and one without a moment counts as no earlier than those
	 * given before it; and how many there are. EPoslovanjeClient goes by the microsecond and counts one without a moment as
	 * the earliest, so a list with a report without a moment, or with two within one second, stands for Moj-eRačun alone.
	 * Null puts the fake's own reports back.
	 *
	 * @param  list<array{at?: string|DateTimeInterface|null, status?: ?FiscalizationStatus, error?: ?string, reference?: ?string, amount?: int|float|null}>|null  $list
	 */
	public function setPaymentReportList(string $electronicId, ?array $list): void
	{
		if ($list === null) {
			unset($this->paymentReportsGiven[$electronicId]);

			return;
		}

		$this->paymentReportsGiven[$electronicId] = array_map(fn (array $report) => [
			'at' => $this->momentOf($report['at'] ?? null),
			'status' => $report['status'] ?? FiscalizationStatus::WAITING,
			'error' => $report['error'] ?? null,
			'reference' => $this->referenceOf($report['reference'] ?? null),
			'amount' => isset($report['amount']) ? (float) $report['amount'] : null,
		], array_values($list));
	}

	/**
	 * What the intermediary will answer for a document from now on; with answersError, the standing alone, the tax
	 * authority's answers not read. The error is the failed fiscalization's reason (or a refused document's, or the
	 * failed delivery's, undelivered or tried again); for a REJECTED standing it is why the buyer rejected it, unless
	 * that is given apart as rejectionReason (the buyer's note), as ePoslovanje keeps it apart from the tax authority's
	 * answer. The payment reports it holds stay as many as were reported through it, unless a number is given, which
	 * changes the count alone: the list still holds every report made through the fake, no more and no fewer (one not
	 * listed yet is listNextPaymentReportLate()'s, another list setPaymentReportList()'s). A payment given is the answer of
	 * the report taken last of those listed too, with its reason, and where the moments listed are the answers'
	 * (paymentReportTimesAreReceipt false) it is given now; without one the reports keep the answers they have.
	 */
	public function setStatus(string $electronicId, DocumentStatus $status, ?FiscalizationStatus $fiscalization = null, ?string $error = null, ?FiscalizationStatus $payment = null, ?string $paymentError = null, ?string $answersError = null, ?int $paymentReports = null, ?string $rejectionReason = null, ?string $deliveryRetriesUntil = null, bool $accepted = false): void
	{
		$rejected = $status === DocumentStatus::REJECTED;
		// A REJECTED standing given no rejectionReason takes its error for it, as before the two were kept apart
		$errorIsRejection = $rejected && $rejectionReason === null;

		$this->statuses[$electronicId] = [
			'status' => $status, 'fiscalization' => $fiscalization, 'error' => $errorIsRejection ? null : $error, 'payment' => $payment, 'paymentError' => $paymentError,
			'paymentReports' => $paymentReports ?? $this->statuses[$electronicId]['paymentReports'] ?? $this->reportsOf($electronicId), 'answersError' => $answersError,
			'rejectionReason' => $rejected ? ($rejectionReason ?? $error) : null,
			'deliveryRetriesUntil' => $status === DocumentStatus::SENT ? $deliveryRetriesUntil : null, 'accepted' => $accepted,
		];

		if ($payment !== null) {
			$this->answerLatestPaymentReport($electronicId, $payment, $paymentError);
		}
	}

	/**
	 * Delete a document the intermediary holds, as ePoslovanje's user deletes an undelivered one in its web application:
	 * it is found no more, and its number may go again. One it never held stays unknown, as the real one knows nothing
	 * of it.
	 */
	public function deleteDocument(string $electronicId): void
	{
		if (!isset($this->statuses[$electronicId])) {
			return;
		}

		$this->statuses[$electronicId]['status'] = DocumentStatus::REFUSED;
		$this->hiddenFromLookups[$electronicId] = PHP_INT_MAX;
	}

	public function businessUnits(string $oib): array
	{
		$this->record('businessUnits', null);
		$this->refuseIfAsked('businessUnits');

		return $this->businessUnits[$oib] ?? [];
	}

	public function ready(): bool
	{
		return $this->ready;
	}

	public function send(string $xml): array
	{
		$this->record('send', null);
		$this->refuseIfAsked('send');
		$this->refuseDuplicate($xml);

		$this->sent[] = $xml;
		$this->sentAt[] = CarbonImmutable::now();

		$electronicId = (string) (1000 + count($this->sent));

		$this->statuses[$electronicId] = ['status' => $this->sendStatus, 'fiscalization' => null, 'error' => null, 'payment' => null, 'paymentError' => null, 'paymentReports' => 0, 'answersError' => null, 'rejectionReason' => null, 'deliveryRetriesUntil' => null, 'accepted' => false];
		// An identifier given out again, after a test emptied sent, is a new document
		unset($this->hiddenFromLookups[$electronicId], $this->paymentReportsTaken[$electronicId], $this->paymentReportsGiven[$electronicId]);

		if ($this->intermediary !== null) {
			$this->sentThrough[$electronicId] = ['intermediary' => $this->intermediary, 'environment' => $this->environment];
		}

		if ($this->answersToLose > 0) {
			$this->answersToLose--;

			if ($this->lookupsToHide > 0) {
				$this->hiddenFromLookups[$electronicId] = $this->lookupsToHide;
				$this->lookupsToHide = 0;
			}

			throw new RuntimeException('cURL error 28: Operation timed out after 15001 milliseconds');
		}

		return ['electronicId' => $electronicId, 'status' => $this->sendStatus];
	}

	/**
	 * The newest document sent since the day before the moment whose own number is the given one, as the real
	 * intermediaries match: not a number it refers to (a storno's or a credit note's billing reference); and, when a day
	 * of issue is given, issued that day. One kept out of lookups (hideFromLookup()) is passed over while it is.
	 */
	public function sentDocument(string $number, DateTimeInterface $since, ?string $issueDate = null): ?array
	{
		$this->record('sentDocument', null);
		$this->refuseIfAsked('sentDocument');

		$from = CarbonImmutable::instance($since)->subDay();

		foreach (array_reverse($this->sent, true) as $index => $xml) {
			$electronicId = (string) (1001 + $index);
			$issued = $this->issueDateOf($xml);

			if ($this->sentAt[$index]->lt($from) || $this->numberOf($xml) !== $number || !$this->holds($electronicId)
				|| ($issueDate !== null && $issued !== null && $issued !== $issueDate)) {
				continue;
			}

			if (($this->hiddenFromLookups[$electronicId] ?? 0) > 0) {
				$this->hiddenFromLookups[$electronicId]--;

				continue;
			}

			return ['electronicId' => $electronicId, 'status' => $this->statuses[$electronicId]['status'] ?? DocumentStatus::SENT];
		}

		return null;
	}

	/**
	 * The standing a test set, or the one the document was sent with. The reason in `error` is the rejection's for a
	 * rejected document (`rejectionReason`), else the one set: the tax authority's about its fiscalization
	 * (`fiscalizationError`) when it failed, which a rejected document answers apart, a refused document's, or a failed
	 * delivery's, undelivered or tried again. With answersError, the tax authority's answers are
	 * unknown, as the real clients leave them: fiscalization, payment, their reasons and the payment reports held, their
	 * list with them.
	 */
	public function status(string $electronicId): array
	{
		$this->record('status', $electronicId);
		$this->refuseIfAsked('status');
		$this->knowOrRefuse($electronicId);

		$answer = $this->statuses[$electronicId];
		$rejectionReason = $answer['status'] === DocumentStatus::REJECTED ? ($answer['rejectionReason'] ?? null) : null;

		if ($answer['answersError'] !== null) {
			return [
				'status' => $answer['status'], 'fiscalization' => null, 'error' => $rejectionReason, 'payment' => null, 'paymentError' => null, 'paymentReports' => null, 'answersError' => $answer['answersError'],
				'rejectionReason' => $rejectionReason, 'fiscalizationError' => null, 'deliveryRetriesUntil' => $answer['deliveryRetriesUntil'] ?? null, 'accepted' => $answer['accepted'] ?? false,
				'paymentReportList' => null, 'paymentReportTimesAreReceipt' => $this->paymentReportTimesAreReceipt,
			];
		}

		$given = $this->paymentReportsGiven[$electronicId] ?? null;
		$latestGiven = $given !== null ? $this->latestGiven($given) : null;

		return [
			'status' => $answer['status'], 'fiscalization' => $answer['fiscalization'], 'error' => $rejectionReason ?? $answer['error'],
			'payment' => $given !== null ? ($latestGiven['status'] ?? null) : $answer['payment'], 'paymentError' => $given !== null ? ($latestGiven['error'] ?? null) : $answer['paymentError'],
			'paymentReports' => $given !== null ? count($given) : $answer['paymentReports'], 'answersError' => null,
			'rejectionReason' => $rejectionReason, 'fiscalizationError' => $answer['fiscalization'] === FiscalizationStatus::FAILED ? $answer['error'] : null,
			'deliveryRetriesUntil' => $answer['deliveryRetriesUntil'] ?? null, 'accepted' => $answer['accepted'] ?? false,
			'paymentReportList' => $this->listsPaymentReports ? $this->listed($given ?? $this->ownPaymentReports($electronicId)) : null, 'paymentReportTimesAreReceipt' => $this->paymentReportTimesAreReceipt,
		];
	}

	/**
	 * Takes the report and answers it as paymentAnswer says, later in status(), as ePoslovanje answers; one a test had
	 * refused (refusePaymentNext()) is refused at once, as Moj-eRačun answers, and still counts among the reports held.
	 * Every report is listed with an identifier of its own, made up, which is returned only where a test asked for it
	 * (paymentReferencesReturned); one a test wants listed late (listNextPaymentReportLate()) is kept, and counts later.
	 */
	public function reportPayment(string $electronicId, string $paidOn, float $amount): ?string
	{
		$this->record('reportPayment', $electronicId);
		$this->refuseIfAsked('reportPayment');
		$this->knowOrRefuse($electronicId);

		$this->payments[] = ['electronicId' => $electronicId, 'paidOn' => $paidOn, 'amount' => $amount, 'intermediary' => $this->intermediary, 'environment' => $this->environment];
		$refusal = array_shift($this->paymentRefusals);
		$answer = $refusal === null ? $this->paymentAnswer : FiscalizationStatus::FAILED;
		$reference = (string) Str::uuid();
		$late = $this->paymentReportsToListLate > 0;
		$this->paymentReportsToListLate -= $late ? 1 : 0;

		$this->paymentReportsTaken[$electronicId][] = [
			'takenAt' => $this->intermediaryNow(), 'answeredAt' => $this->answeredAt($answer), 'answer' => $answer, 'error' => $refusal,
			'reference' => $reference, 'amount' => $amount, 'late' => $late,
		];

		if (!$late && isset($this->statuses[$electronicId])) {
			$this->statuses[$electronicId]['payment'] = $answer;
			$this->statuses[$electronicId]['paymentError'] = $refusal;
			$this->statuses[$electronicId]['paymentReports']++;
		}

		if ($this->paymentAnswersToLose > 0) {
			$this->paymentAnswersToLose--;

			throw new RuntimeException('cURL error 28: Operation timed out after 15001 milliseconds');
		}

		if ($refusal !== null) {
			throw new PaymentReportRefusedException('HTTP 400: ' . $refusal);
		}

		return $this->paymentReferencesReturned ? $reference : null;
	}

	/**
	 * Asked to fiscalize again, it waits for the tax authority's answer once more, the failed fiscalization's reason
	 * cleared and a rejection's kept, as ePoslovanje keeps the buyer's note whatever a new request does; unless the
	 * document is fiscalized already: as ePoslovanje's status() reads it, a fiscalization taken stays taken whatever a
	 * later request says.
	 */
	public function fiscalizeAgain(string $electronicId): void
	{
		$this->record('fiscalizeAgain', $electronicId);
		$this->refuseIfAsked('fiscalizeAgain');
		$this->knowOrRefuse($electronicId);

		$this->refiscalized[] = $electronicId;

		if (isset($this->statuses[$electronicId]) && $this->statuses[$electronicId]['fiscalization'] !== FiscalizationStatus::FISCALIZED) {
			$this->statuses[$electronicId]['fiscalization'] = FiscalizationStatus::WAITING;
			$this->statuses[$electronicId]['error'] = null;
		}
	}

	public function ping(): void
	{
		$this->record('ping', null);
		$this->refuseIfAsked('ping');

		$this->pings++;
	}

	/**
	 * Refuse a document of a number the intermediary holds already for the year (the year of its day of issue), as both
	 * real ones refuse it ("already exists"), unless the one it holds is refused: Moj-eRačun takes the corrected document
	 * under the number of one it could not process (50). The documents held are those of the intermediary and the
	 * service the fake stands in for now, as for a lookup.
	 */
	protected function refuseDuplicate(string $xml): void
	{
		$number = $this->numberOf($xml);

		if ($number === null || $number === '') {
			return;
		}

		$year = substr((string) $this->issueDateOf($xml), 0, 4);

		foreach ($this->sent as $index => $held) {
			$electronicId = (string) (1001 + $index);

			if ($this->numberOf($held) === $number && substr((string) $this->issueDateOf($held), 0, 4) === $year && $this->holds($electronicId)
				&& ($this->statuses[$electronicId]['status'] ?? DocumentStatus::SENT) !== DocumentStatus::REFUSED) {
				throw new EInvoiceRefusedException('HTTP 400: Document with identical internal number=' . $number . ($year !== '' ? ', for issue year ' . $year : '') . ' already exists with EID=' . $electronicId . '.');
			}
		}
	}

	/**
	 * Give the latest payment report listed of the document, the one taken last, this answer from now on; the moment it
	 * was taken at stays.
	 */
	protected function answerLatestPaymentReport(string $electronicId, FiscalizationStatus $answer, ?string $error): void
	{
		$index = array_key_last(array_filter($this->paymentReportsTaken[$electronicId] ?? [], fn (array $report) => !$report['late']));

		if ($index === null) {
			return;
		}

		$this->paymentReportsTaken[$electronicId][$index] = [...$this->paymentReportsTaken[$electronicId][$index], 'answer' => $answer, 'error' => $error, 'answeredAt' => $this->answeredAt($answer)];
	}

	/**
	 * The payment reports the fake took of the document and lists by now, in the order it took them, each with the moment
	 * and the amount a test has it list.
	 *
	 * @return list<array{at: ?CarbonImmutable, status: FiscalizationStatus, error: ?string, reference: ?string, amount: ?float}>
	 */
	protected function ownPaymentReports(string $electronicId): array
	{
		return array_map(fn (array $report) => [
			'at' => $this->paymentReportTimesAreReceipt ? $report['takenAt'] : $report['answeredAt'],
			'status' => $report['answer'] ?? FiscalizationStatus::WAITING, 'error' => $report['error'],
			'reference' => $report['reference'], 'amount' => $this->paymentAmountsListed ? $report['amount'] : null,
		], array_values(array_filter($this->paymentReportsTaken[$electronicId] ?? [], fn (array $report) => !$report['late'])));
	}

	/**
	 * Payment reports as status() lists them, in the real clients' order: the oldest first, those without a moment last,
	 * those of the same moment as they come; the moment written as the clients write it.
	 *
	 * @param  list<array{at: ?CarbonImmutable, status: FiscalizationStatus, error: ?string, reference: ?string, amount: ?float}>  $reports
	 * @return list<array{at: ?string, status: FiscalizationStatus, error: ?string, reference: ?string, amount: ?float}>
	 */
	protected function listed(array $reports): array
	{
		return collect($reports)
			->sortBy(fn (array $report) => $report['at']?->getPreciseTimestamp() ?? INF)
			->map(fn (array $report) => [...$report, 'at' => $report['at']?->format('Y-m-d\TH:i:s.uP')])
			->values()
			->all();
	}

	/**
	 * The latest of the payment reports a test listed, whose answer is the payment's: by the moment, to the whole second,
	 * the one given last of those within one second, and one without a moment counting as no earlier than those given
	 * before it, as MojEracunClient reads the latest answer.
	 *
	 * @param  list<array{at: ?CarbonImmutable, status: FiscalizationStatus, error: ?string, reference: ?string, amount: ?float}>  $reports
	 * @return array{at: ?CarbonImmutable, status: FiscalizationStatus, error: ?string, reference: ?string, amount: ?float}|null
	 */
	protected function latestGiven(array $reports): ?array
	{
		$latest = null;
		$latestAt = null;

		foreach ($reports as $report) {
			$at = $report['at']?->getTimestamp();

			if ($at === null || $latestAt === null || $at >= $latestAt) {
				$latest = $report;
				$latestAt = $at ?? $latestAt;
			}
		}

		return $latest;
	}

	/**
	 * The moment a test gave for a payment report, a date written without an offset read in Croatian time as the real
	 * clients read it; null when it gave none that can be read, or one before EARLIEST_YEAR.
	 */
	protected function momentOf(string|DateTimeInterface|null $at): ?CarbonImmutable
	{
		if ($at === null || (is_string($at) && trim($at) === '')) {
			return null;
		}

		try {
			$moment = is_string($at) ? CarbonImmutable::parse($at, self::TIMEZONE) : CarbonImmutable::instance($at);
		} catch (InvalidArgumentException) {
			return null;
		}

		return $moment->year >= self::EARLIEST_YEAR ? $moment : null;
	}

	/**
	 * The identifier a test gave for a payment report, as both clients read one: without the spaces around it, and null
	 * when it is blank or of zeros alone.
	 */
	protected function referenceOf(mixed $reference): ?string
	{
		$reference = is_scalar($reference) ? trim((string) $reference) : '';

		return trim($reference, '0-') !== '' ? $reference : null;
	}

	/**
	 * The moment by the intermediary's clock (paymentClockSeconds), in Croatian time as it writes one.
	 */
	protected function intermediaryNow(): CarbonImmutable
	{
		return CarbonImmutable::now(self::TIMEZONE)->addSeconds($this->paymentClockSeconds);
	}

	/**
	 * The moment an answer given now is given at, by the intermediary's clock; none while the tax authority has not
	 * answered.
	 */
	protected function answeredAt(?FiscalizationStatus $answer): ?CarbonImmutable
	{
		return $answer === null || $answer === FiscalizationStatus::WAITING ? null : $this->intermediaryNow();
	}

	/**
	 * How many payments of the document were reported through the fake.
	 */
	protected function reportsOf(string $electronicId): int
	{
		return count(array_filter($this->payments, fn (array $payment) => $payment['electronicId'] === $electronicId));
	}

	/**
	 * A document's own number: its first cbc:ID outside the extensions and before any aggregate, where UBL puts it.
	 */
	protected function numberOf(string $xml): ?string
	{
		return preg_match('#<cbc:ID>([^<]*)</cbc:ID>#', $this->headOf($xml), $match) ? html_entity_decode($match[1], ENT_XML1) : null;
	}

	/**
	 * A document's own day of issue, from the same place (not a billing reference's).
	 */
	protected function issueDateOf(string $xml): ?string
	{
		return preg_match('#<cbc:IssueDate>([^<]*)</cbc:IssueDate>#', $this->headOf($xml), $match) ? $match[1] : null;
	}

	/**
	 * What a document says of itself before its first aggregate, the extensions left out.
	 */
	protected function headOf(string $xml): string
	{
		return explode('<cac:', (string) preg_replace('#<ext:UBLExtensions>.*?</ext:UBLExtensions>#s', '', $xml), 2)[0];
	}

	/**
	 * Whether the intermediary the fake stands in for now holds the document: any when it stands in for none (a test
	 * asking it directly) or for the document a test only set a standing for; else only one sent through that
	 * intermediary, on that service when both are known.
	 */
	protected function holds(string $electronicId): bool
	{
		$through = $this->sentThrough[$electronicId] ?? null;

		if ($this->intermediary === null || $through === null) {
			return true;
		}

		return $through['intermediary'] === $this->intermediary
			&& ($through['environment'] === null || $this->environment === null || $through['environment'] === $this->environment);
	}

	/**
	 * Refuse a document sent through another intermediary or service, as the real one does with an identifier it never
	 * gave out.
	 */
	protected function knowOrRefuse(string $electronicId): void
	{
		// Neither sent nor given a standing by the test, as the real one with an identifier it never gave out
		if (!isset($this->statuses[$electronicId]) || !$this->holds($electronicId)) {
			throw new RuntimeException('The intermediary does not know the document ' . $electronicId . '.');
		}
	}

	protected function record(string $method, ?string $electronicId): void
	{
		$this->calls[] = ['method' => $method, 'electronicId' => $electronicId, 'intermediary' => $this->intermediary, 'environment' => $this->environment];
	}

	/**
	 * Fail the call as a test told it to: the first failure waiting that this call can meet (a refusal of the document
	 * only a send, the service down only a connection test, any other failure any call), the others left waiting.
	 */
	protected function refuseIfAsked(string $method): void
	{
		// Without an account (ready false) every call is refused, as the real client refuses it
		if (!$this->ready) {
			throw new RuntimeException('The intermediary account is not set up.');
		}

		foreach ($this->failures as $index => $failure) {
			if ($failure['methods'] === null || in_array($method, $failure['methods'], true)) {
				array_splice($this->failures, $index, 1);

				throw $failure['exception'];
			}
		}
	}
}
