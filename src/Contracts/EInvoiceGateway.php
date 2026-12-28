<?php

namespace GTCrais\HrEInvoicing\Contracts;

use DateTimeInterface;
use GTCrais\HrEInvoicing\DocumentStatus;
use GTCrais\HrEInvoicing\FiscalizationStatus;

/**
 * The issuer's line to its information intermediary, which delivers e-invoices to businesses, reports them to the tax
 * authority and takes the payment reports. MojEracun\MojEracunClient talks to Moj-eRačun, EPoslovanje\EPoslovanjeClient
 * to ePoslovanje, and Testing\FakeEInvoiceGateway answers at once in a test suite; GatewayManager hands out the one
 * asked for by name, and for one service when a document is followed up where it went. Every answer speaks the
 * package's own DocumentStatus and FiscalizationStatus, whatever the intermediary's codes. Every method throws a
 * RuntimeException with the reason when the intermediary refuses or cannot be reached; send() throws an
 * EInvoiceRefusedException when the intermediary refused the document itself (its rules broken, or a document of its
 * number it holds already for the year), which no new try of the same document changes.
 */
interface EInvoiceGateway
{
	/**
	 * Whether the issuer's account with the intermediary is in place.
	 */
	public function ready(): bool;

	/**
	 * Send one e-invoice and return the intermediary's identifier of it and its first standing.
	 *
	 * @return array{electronicId: string, status: DocumentStatus}
	 */
	public function send(string $xml): array;

	/**
	 * The document of this number the intermediary holds from a send since the given moment, its identifier and
	 * standing, for a try whose answer was lost on the way back; null when it holds none. Numbers start again every
	 * year, so given the document's day of issue (its cbc:IssueDate, Y-m-d) only one issued that day is taken; one the
	 * intermediary names no day of issue for is taken on its number alone.
	 *
	 * @return array{electronicId: string, status: DocumentStatus}|null
	 */
	public function sentDocument(string $number, DateTimeInterface $since, ?string $issueDate = null): ?array;

	/**
	 * Where a sent e-invoice stands with the intermediary and with the tax authority (null while the intermediary has
	 * said nothing about its fiscalization), with the reason when either refused it; and the tax authority's answer to
	 * the latest report of its payment (payment: null while the intermediary knows of no report of it; waiting while
	 * one it took is unanswered), with the reason when it refused it, and how many reports of its payment the
	 * intermediary holds (paymentReports: every one it took, those the tax authority refused included), which tells a
	 * caller that reports more than one payment of a document (a payment taken back with a negative one, then reported
	 * again) whether a report whose answer was lost reached it. The reasons are null where the intermediary gave none.
	 * The reason in error is the one to keep for the standing: for a document the buyer rejected (REJECTED), the buyer's
	 * note when the intermediary passes it on (rejectionReason), for one whose delivery failed, given up (UNDELIVERED)
	 * or still tried again (SENT with deliveryRetriesUntil), the reason the intermediary gives for the failed delivery,
	 * else the tax authority's about its fiscalization, which fiscalizationError holds whatever the standing (for a
	 * REFUSED or an UNDELIVERED document, the intermediary's reason instead, and fiscalizationError null, as the tax
	 * authority never saw it). A document being delivered again after a failed delivery is SENT, with
	 * deliveryRetriesUntil the moment (ISO 8601) until which the intermediary keeps trying, null otherwise. accepted
	 * says the buyer approved or paid it, after which no rejection comes; false while the buyer has said neither, or the
	 * intermediary cannot tell. When the standing is known but the tax authority's answers could not be read,
	 * answersError says why, and fiscalization, payment, their reasons and paymentReports are then unknown rather than
	 * none: a caller never takes a null payment for a report never made unless answersError is null.
	 *
	 * paymentReportList gives the payment reports themselves, so a caller that made more than one can tell which of them
	 * an answer belongs to: the oldest first by the moment each names, to the microsecond, those that name none last, and
	 * those of one moment in the order the intermediary lists them. Of each: at, the moment (Y-m-d\TH:i:s.uP, with the
	 * offset the date carries, else in Croatian time; null when the intermediary gives none that can be read); status, the
	 * tax authority's answer to that one report, taken, refused or still waited for; error, its reason for a refusal, null
	 * where it gave none; reference, the intermediary's identifier of the report, null when blank or of zeros alone
	 * (whether Moj-eRačun's is the one its reportPayment() returned is not known yet, so a caller must do without a match);
	 * and amount, null where the intermediary gives none (never 0.0 for an amount unknown). An identifier is the
	 * intermediary's own and is not promised to be unique, so a caller takes it for a report's only where one listed report
	 * alone carries it. The last report listed is not always the one payment speaks for: one without a moment is listed
	 * last wherever it stands, and MojEracunClient finds the latest answer by the whole second. A date before the year
	 * 2000 (.NET's empty 0001-01-01T00:00:00) is read as a blank one, for payment and fiscalization too, but not in the
	 * dates of the document itself, which are read as they are written: ePoslovanje's insertedOn, which
	 * deliveryRetriesUntil is counted from, and the day of issue sentDocument() looks by.
	 * The list is empty while the intermediary holds no payment report, and null when it is unknown: always with
	 * answersError, and from an implementation that gives no list. paymentReportTimesAreReceipt says what the moments are:
	 * true where at is the moment the intermediary took the report, false where it may be the tax authority's, given
	 * later than the report was made, or blank while there is no answer.
	 *
	 * @return array{status: DocumentStatus, fiscalization: ?FiscalizationStatus, error: ?string, payment: ?FiscalizationStatus, paymentError: ?string, paymentReports: ?int, answersError: ?string, rejectionReason: ?string, fiscalizationError: ?string, deliveryRetriesUntil: ?string, accepted: bool, paymentReportList: ?list<array{at: ?string, status: FiscalizationStatus, error: ?string, reference: ?string, amount: ?float}>, paymentReportTimesAreReceipt: bool}
	 */
	public function status(string $electronicId): array;

	/**
	 * Report to the tax authority, through the intermediary, that the e-invoice was paid by bank transfer on the given
	 * day (Y-m-d). An intermediary that queues the report (ePoslovanje) returns once it has taken it, and the tax
	 * authority's answer comes later in status()'s payment; one that answers at once (Moj-eRačun) throws its refusal.
	 * Returns the intermediary's identifier of the report where its answer gives one (Moj-eRačun), null where it gives none
	 * (ePoslovanje).
	 */
	public function reportPayment(string $electronicId, string $paidOn, float $amount): ?string;

	/**
	 * Reach the intermediary with the account in place; an EInvoiceUnavailableException when the service itself is
	 * down and the account could not be tried.
	 */
	public function ping(): void;
}
