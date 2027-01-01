<?php
/**
 * Issuing of the NF-e of an order.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use RuntimeException;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\Cipher;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Order\OrderState;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use Stackin\WooCommerce\Vendor\Stackin\Invoice;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Takes the NF-e of an order one step further. The caller holds the lock of the order.
 *
 * A request leaves with a key that belongs to one attempt, and is kept until its outcome is known, so repeating it never issues twice.
 * Another attempt starts only after Stackin says that the order has no live NF-e.
 */
final class Issuer {

	public const UNREACHABLE  = 'stackin_unreachable';
	public const NOT_ANSWERED = 'needs_support';
	public const DENIED       = 'denied';

	private const SEND_TIMEOUT = 45;
	private const DELAYS       = array( 15, 30, 60, 120, 240 );
	private const OPEN         = array( InvoiceState::ISSUING, InvoiceState::NEEDS_SUPPORT );
	private const LOOKS        = 8;
	private const LOOK_DELAY   = 10;
	private const FIRST_LOOK   = 30;
	private const SOON         = 1;
	private const ABSENT_AFTER = 15;
	private const SIMPLES      = array( '1', '2', '4' );
	private const LIVE         = array( 'issued', 'authorized' );
	private const DEAD         = array( 'rejected', 'denied' );
	private const NOT_FOUND    = '217';
	private const AUTHORIZED   = array( '100', '150' );
	private const REFUSED      = array( '110', '301', '302', '303' );
	private const BLOCKED      = array( 'cancelled', 'failed', 'trash' );
	private const MESSAGE      = 600;
	private const TAX_IDS      = '/\d{3}\.\d{3}\.\d{3}-\d{2}|\w{2}\.\w{3}\.\w{3}\/\w{4}-\d{2}/';

	/**
	 * Whether Stackin asked for a pause in the last call.
	 *
	 * @var bool
	 */
	private bool $is_limited = false;

	/**
	 * Takes its collaborators.
	 *
	 * @param Api          $api      Calls to the API.
	 * @param AccountStore $accounts Identity of the store.
	 * @param Cipher       $cipher   Encrypts the request that is kept.
	 * @param Catalog      $catalog  Items of the products.
	 * @param OrderReader  $reader   Reads the orders.
	 */
	public function __construct(
		private readonly Api $api,
		private readonly AccountStore $accounts,
		private readonly Cipher $cipher,
		private readonly Catalog $catalog,
		private readonly OrderReader $reader
	) {}

	/**
	 * Issues, or goes on with what is in progress.
	 *
	 * @param WC_Order   $order      Order.
	 * @param Connection $connection Connection in force.
	 * @param bool       $is_manual  Whether the merchant asked for it.
	 * @return bool Whether Stackin takes more requests now.
	 */
	public function issue( WC_Order $order, Connection $connection, bool $is_manual = false ): bool {
		$this->is_limited = false;
		$this->advance( $order, $connection, $is_manual );

		return ! $this->is_limited;
	}

	/**
	 * Whether the merchant can ask for the NF-e of an order.
	 *
	 * @param WC_Order   $order      Order.
	 * @param Connection $connection Connection in force.
	 */
	public function accepts( WC_Order $order, Connection $connection ): bool {
		$state = InvoiceState::of( $order );

		if ( null !== $state && self::is_kept_elsewhere( $state, $connection ) ) {
			return false;
		}

		$state = null !== $state && $state->belongs_to( $connection ) ? $state : $this->first_state( $order, $connection );

		return in_array( $state->status, self::OPEN, true ) || $this->may_start( $order, $state, true );
	}

	/**
	 * Takes the NF-e of an order one step further.
	 *
	 * @param WC_Order   $order      Order.
	 * @param Connection $connection Connection in force.
	 * @param bool       $is_manual  Whether the merchant asked for it.
	 */
	private function advance( WC_Order $order, Connection $connection, bool $is_manual ): void {
		$state = InvoiceState::of( $order ) ?? $this->first_state( $order, $connection );

		if ( ! $state->belongs_to( $connection ) ) {
			if ( ! $is_manual || self::is_kept_elsewhere( $state, $connection ) ) {
				return;
			}

			$state = new InvoiceState( $connection->company_id, $connection->environment, $state->reference, attempt: $state->attempt + 1 );
		}

		$state = $is_manual ? $state->asked( $order ) : $state;

		if ( in_array( $state->status, self::OPEN, true ) ) {
			if ( $is_manual || $state->next_attempt_at <= time() ) {
				$this->resume( $order, $state );
			}
		} elseif ( $this->may_start( $order, $state, $is_manual ) ) {
			$this->start( $order, $state, $connection );
		} elseif ( $state->next_attempt_at > 0 ) {
			$state->with( array( 'next_attempt_at' => 0 ) )->save( $order );
		}
	}

	/**
	 * Whether the order has, or may have, an NF-e with fiscal value that this connection cannot see.
	 *
	 * @param InvoiceState $state      State of its NF-e.
	 * @param Connection   $connection Connection in force.
	 */
	private static function is_kept_elsewhere( InvoiceState $state, Connection $connection ): bool {
		return ! $state->belongs_to( $connection )
			&& Connection::PRODUCTION === $state->environment
			&& in_array( $state->status, array( InvoiceState::AUTHORIZED, ...self::OPEN ), true );
	}

	/**
	 * State of an order that nothing was done about.
	 *
	 * @param WC_Order   $order      Order.
	 * @param Connection $connection Connection in force.
	 */
	public function first_state( WC_Order $order, Connection $connection ): InvoiceState {
		return new InvoiceState( $connection->company_id, $connection->environment, OrderReader::reference( $this->accounts->get()['id'], $order->get_id() ) );
	}

	/**
	 * Reads at Stackin what became of an NF-e that was sent.
	 *
	 * @param WC_Order   $order      Order.
	 * @param Connection $connection Connection in force.
	 * @return bool Whether Stackin answered.
	 */
	public function check( WC_Order $order, Connection $connection ): bool {
		$state = InvoiceState::of( $order );

		if ( null === $state || ! $state->is_sent || ! $state->belongs_to( $connection ) || InvoiceState::CANCELLED === $state->status ) {
			return true;
		}

		try {
			$this->look_up( $order, $state );
		} catch ( ApiError | ConnectionError | ConnectionFailedError | RuntimeException ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a new request may leave. A click is good until the order is paid or refunded, also in a store that does not issue by itself.
	 *
	 * @param WC_Order     $order     Order.
	 * @param InvoiceState $state     State of its NF-e.
	 * @param bool         $is_manual Whether the merchant asked for it.
	 */
	private function may_start( WC_Order $order, InvoiceState $state, bool $is_manual ): bool {
		if ( ! OrderState::is_reported( $order ) || $order->has_status( self::BLOCKED ) || in_array( $state->status, array( InvoiceState::AUTHORIZED, InvoiceState::CANCELLED ), true ) ) {
			return false;
		}

		if ( $is_manual ) {
			return true;
		}

		if ( in_array( $state->status, array( InvoiceState::REJECTED, InvoiceState::FAILED ), true ) && ! $state->waits_for_fix() ) {
			return false;
		}

		return $state->is_asked( $order ) || ( IssueSettings::is_automatic() && $order->is_paid() );
	}

	/**
	 * Prepares the request and sends it, or records why the order waits.
	 *
	 * @param WC_Order     $order      Order.
	 * @param InvoiceState $state      State of its NF-e.
	 * @param Connection   $connection Connection in force.
	 */
	private function start( WC_Order $order, InvoiceState $state, Connection $connection ): void {
		try {
			if ( $this->look_up( $order, $state ) ) {
				return;
			}

			$this->check_company();

			$account = $this->accounts->get()['id'];
			$sale    = $this->reader->read( $order, $account );
			$items   = $this->catalog->items( $sale->lines, $account, $connection );
			$mapper  = new OrderMapper( IssueSettings::address_source(), IssueSettings::series() );
			$body    = array( 'external_reference' => $state->reference ) + $mapper->body( $sale, $items, $state->is_asked( $order ) );
		} catch ( HeldOrder $held ) {
			$parts = array(
				'reason'        => $held->reason,
				'details'       => $held->details,
				'fix_url'       => $held->fix_url,
				'pending_items' => $held->pending_items,
				'tries'         => 0,
			);
			$this->move( $order, self::look_later( $order, $state->to( $held->status, $parts ) ) );

			return;
		} catch ( ApiError $error ) {
			$this->postpone( $order, $state, $error );

			return;
		} catch ( ConnectionError | ConnectionFailedError | RuntimeException ) {
			$this->postpone( $order, $state );

			return;
		}

		$state = $state->is_sent ? $state->next_attempt() : $state;
		$state = $state->to(
			InvoiceState::ISSUING,
			array(
				'is_sent' => true,
				'tries'   => 0,
				'body'    => $this->cipher->encrypt( (string) wp_json_encode( $body ) ),
			)
		);

		$this->send( $order, $state );
	}

	/**
	 * Goes on with an NF-e whose outcome is not known. An order that was closed meanwhile is only looked up, never sent again.
	 *
	 * @param WC_Order     $order Order.
	 * @param InvoiceState $state State of its NF-e.
	 */
	private function resume( WC_Order $order, InvoiceState $state ): void {
		try {
			if ( $this->look_up( $order, $state ) ) {
				return;
			}

			if ( '' !== $state->document_id ) {
				$this->consult( $order, $state );

				return;
			}
		} catch ( ApiError | ConnectionError | ConnectionFailedError | RuntimeException ) {
			$this->wait( $order, self::unanswered( $state )->with( array( 'tries' => $state->tries + 1 ) ) );

			return;
		}

		if ( InvoiceState::NEEDS_SUPPORT === $state->status ) {
			return;
		}

		$is_closed = $order->has_status( self::BLOCKED ) || ( $order->has_status( 'refunded' ) && ! $state->is_asked( $order ) );

		if ( '' !== $state->invoice_id || '' === $state->body || $is_closed ) {
			$this->wait( $order, $state->with( array( 'tries' => $state->tries + 1 ) ) );

			return;
		}

		$this->send( $order, $state );
	}

	/**
	 * Sends the kept request with the key of its attempt. The next look is stored first, so a process that dies here loses nothing.
	 *
	 * @param WC_Order     $order Order.
	 * @param InvoiceState $state State of its NF-e.
	 */
	private function send( WC_Order $order, InvoiceState $state ): void {
		$body = json_decode( (string) $this->cipher->decrypt( $state->body ), true );
		$key  = "{$state->reference}:{$state->attempt}";

		if ( ! is_array( $body ) ) {
			$this->move( $order, $state->to( InvoiceState::NEEDS_SUPPORT, array( 'reason' => self::NOT_ANSWERED ) ) );

			return;
		}

		$state = $state->with(
			array(
				'sent_at'         => time(),
				'tries'           => $state->tries + 1,
				'next_attempt_at' => time() + self::DELAYS[ min( $state->tries, count( self::DELAYS ) - 1 ) ] * MINUTE_IN_SECONDS,
			)
		);
		$this->move( $order, $state );

		try {
			$answer = $this->api->call( InvoiceClient::class, static fn ( InvoiceClient $client ): array => $client->issue( $body, $key ), self::SEND_TIMEOUT );
		} catch ( ApiError $error ) {
			$this->is_limited = 429 === $error->statusCode;
			$this->read_refusal( $order, $state, ApiOutcome::of( $error ) );

			return;
		} catch ( ConnectionError | ConnectionFailedError | RuntimeException ) {
			$this->wait( $order, self::unanswered( $state ) );

			return;
		}

		$minutes = '' === $this->accounts->get()['webhook_id'] ? self::SOON : self::FIRST_LOOK;
		$this->move(
			$order,
			$state->with(
				array(
					'invoice_id'      => is_string( $answer['id'] ?? null ) ? $answer['id'] : '',
					'document_id'     => is_string( $answer['access_key'] ?? null ) ? $answer['access_key'] : '',
					'reason'          => '',
					'message'         => '',
					'body'            => '',
					'tries'           => 0,
					'next_attempt_at' => time() + $minutes * MINUTE_IN_SECONDS,
				)
			)
		);
	}

	/**
	 * Records what a refused request means.
	 *
	 * @param WC_Order     $order   Order.
	 * @param InvoiceState $state   State of its NF-e.
	 * @param ApiOutcome   $outcome Meaning of the answer.
	 */
	private function read_refusal( WC_Order $order, InvoiceState $state, ApiOutcome $outcome ): void {
		$found = array_filter(
			array(
				'invoice_id'  => $outcome->invoice_id,
				'document_id' => $outcome->document_id,
			)
		);
		$parts = $found + array(
			'reason'  => $outcome->reason,
			'message' => $this->without_buyer( $outcome->message, $order ),
		);

		if ( $outcome->is_unknown ) {
			$this->wait( $order, $state->with( $parts ) );

			return;
		}

		if ( InvoiceState::REJECTED === $outcome->status && '' !== $outcome->invoice_id ) {
			$explained        = $this->explain( $outcome->invoice_id, $order );
			$parts['message'] = '' === $explained ? $parts['message'] : $explained;
		}

		$this->move( $order, self::look_later( $order, $state->to( $outcome->status, $parts + array( 'body' => '' ) ) ) );
	}

	/**
	 * Why the SEFAZ rejected an NF-e and what to do, or empty when Stackin does not say. An explanation about another NF-e names its buyer, and is left out.
	 *
	 * @param string   $invoice_id Id of the invoice.
	 * @param WC_Order $order      Order.
	 */
	private function explain( string $invoice_id, WC_Order $order ): string {
		try {
			$found = $this->api->call( Invoice::class, static fn ( Invoice $client ): array => $client->rejection( $invoice_id ) );
		} catch ( ApiError | ConnectionError | ConnectionFailedError | RuntimeException ) {
			return '';
		}

		$text  = static fn ( string $key ): string => is_string( $found[ $key ] ?? null ) ? trim( $found[ $key ] ) : '';
		$steps = is_array( $found['steps'] ?? null ) ? array_filter( $found['steps'], 'is_string' ) : array();
		$about = isset( $found['related'] ) ? '' : $text( 'explanation' );
		$parts = array_filter( array( trim( "{$text( 'code' )} {$text( 'message' )}" ), $about, ...array_values( $steps ) ) );

		return $this->without_buyer( implode( ' ', $parts ), $order );
	}

	/**
	 * Whether an order issues only when the merchant asks.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function needs_click( WC_Order $order ): bool {
		return ! $order->is_paid() || $order->get_total_refunded() > 0;
	}

	/**
	 * The state with the time of the next look at what the merchant has to correct, each one after twice the wait of the last.
	 * An order that issues only by a click gets no look.
	 *
	 * @param WC_Order     $order Order.
	 * @param InvoiceState $state New state.
	 */
	private static function look_later( WC_Order $order, InvoiceState $state ): InvoiceState {
		if ( ! $state->waits_for_fix() ) {
			return $state->with( array( 'looks' => 0 ) );
		}

		$is_last = $state->looks >= self::LOOKS || self::needs_click( $order );

		return $state->with(
			array(
				'looks'           => $is_last ? $state->looks : $state->looks + 1,
				'next_attempt_at' => $is_last ? 0 : time() + self::LOOK_DELAY * 2 ** $state->looks * MINUTE_IN_SECONDS,
			)
		);
	}

	/**
	 * Finds the NF-e of an order at Stackin and records its state.
	 *
	 * @param WC_Order     $order Order.
	 * @param InvoiceState $state State known here.
	 * @return bool Whether the state of the NF-e is known now.
	 */
	private function look_up( WC_Order $order, InvoiceState $state ): bool {
		$reference = $state->reference;
		$rows      = $this->api->call( InvoiceClient::class, static fn ( InvoiceClient $client ): array => $client->by_reference( $reference ) );
		$is_open   = InvoiceState::ISSUING === $state->status || InvoiceState::NEEDS_SUPPORT === $state->status;

		foreach ( $rows as $row ) {
			if ( in_array( $row['status'] ?? null, self::LIVE, true ) ) {
				$this->settle( $order, $state, InvoiceState::AUTHORIZED, $row );

				return true;
			}
		}

		foreach ( $rows as $row ) {
			$id      = (string) ( $row['id'] ?? '' );
			$is_ours = '' === $state->invoice_id ? $is_open && ! in_array( $id, $state->past_ids, true ) : $id === $state->invoice_id;

			if ( ! $is_ours || ( ! $is_open && InvoiceState::AUTHORIZED !== $state->status ) ) {
				continue;
			}

			if ( 'cancelled' === ( $row['status'] ?? null ) ) {
				$this->settle( $order, $state, InvoiceState::CANCELLED, $row );

				return true;
			}

			if ( $is_open && in_array( $row['status'] ?? null, self::DEAD, true ) ) {
				$this->settle( $order, $state, InvoiceState::REJECTED, $row );

				return true;
			}
		}

		return false;
	}

	/**
	 * Asks the SEFAZ about an NF-e that Stackin could not confirm.
	 *
	 * @param WC_Order     $order Order.
	 * @param InvoiceState $state State of its NF-e.
	 */
	private function consult( WC_Order $order, InvoiceState $state ): void {
		$access_key = $state->document_id;
		$found      = $this->api->call( InvoiceClient::class, static fn ( InvoiceClient $client ): array => $client->consult( $access_key ) );
		$code       = (string) ( $found['status_code'] ?? '' );
		$row        = array( 'access_key' => $access_key );

		if ( ! empty( $found['cancelled'] ) ) {
			$this->settle( $order, $state, InvoiceState::CANCELLED, $row );
		} elseif ( in_array( $code, self::AUTHORIZED, true ) && ! empty( $found['protocol'] ) ) {
			$this->settle( $order, $state, InvoiceState::AUTHORIZED, $row );
		} elseif ( in_array( $code, self::REFUSED, true ) ) {
			$this->settle( $order, $state, InvoiceState::REJECTED, $row + array( 'status' => self::DENIED ) );
		} elseif ( self::NOT_FOUND === $code && time() >= $state->sent_at + self::ABSENT_AFTER * MINUTE_IN_SECONDS ) {
			$this->move( $order, $state->next_attempt()->with( array( 'next_attempt_at' => time() ) ) );
		} else {
			$this->wait( $order, $state->with( array( 'tries' => $state->tries + 1 ) ) );
		}
	}

	/**
	 * Records the final state of an NF-e.
	 *
	 * @param WC_Order                $order  Order.
	 * @param InvoiceState            $state  State known here.
	 * @param string                  $status New status.
	 * @param array<array-key, mixed> $row    Invoice as Stackin sends it.
	 */
	private function settle( WC_Order $order, InvoiceState $state, string $status, array $row ): void {
		$text   = static fn ( string $key, string $known ): string => is_string( $row[ $key ] ?? null ) && '' !== $row[ $key ] ? $row[ $key ] : $known;
		$reason = '';

		if ( InvoiceState::REJECTED === $status ) {
			$reason = self::DENIED === ( $row['status'] ?? null ) ? self::DENIED : ApiOutcome::SEFAZ_REJECTED;
		}

		$invoice_id = $text( 'id', $state->invoice_id );

		$this->move(
			$order,
			$state->to(
				$status,
				array(
					'is_sent'     => true,
					'invoice_id'  => $invoice_id,
					'access_key'  => $text( 'access_key', $state->access_key ),
					'document_id' => '',
					'body'        => '',
					'tries'       => 0,
					'reason'      => $reason,
					'message'     => ApiOutcome::SEFAZ_REJECTED === $reason && '' !== $invoice_id ? $this->explain( $invoice_id, $order ) : '',
					'looks'       => 0,
				)
			)
		);
	}

	/**
	 * Holds an order whose company cannot issue.
	 *
	 * @throws HeldOrder When something is missing at Stackin, or the tax regime is not supported.
	 */
	private function check_company(): void {
		$company = $this->api->call( Invoice::class, static fn ( Invoice $client ): array => $client->readiness() );
		$fix_url = is_string( $company['fix_url'] ?? null ) ? $company['fix_url'] : '';

		if ( true !== ( $company['by_document_type']['nfe']['ready'] ?? null ) ) {
			$held = new HeldOrder( HeldOrder::FAILED, HeldOrder::COMPANY_NOT_READY, array(), $fix_url );

			throw $held;
		}

		if ( ! in_array( (string) ( $company['tax_regime'] ?? '' ), self::SIMPLES, true ) ) {
			$held = new HeldOrder( HeldOrder::FAILED, HeldOrder::TAX_REGIME_UNSUPPORTED );

			throw $held;
		}
	}

	/**
	 * Tries again later an order that was not sent, or gives up when Stackin refuses or stays silent.
	 *
	 * @param WC_Order      $order     Order.
	 * @param InvoiceState  $state     State of its NF-e.
	 * @param ApiError|null $error     Answer of Stackin, null without one.
	 */
	private function postpone( WC_Order $order, InvoiceState $state, ?ApiError $error = null ): void {
		$this->is_limited = 429 === $error?->statusCode;

		$is_brief = null === $error || $error->statusCode >= 500 || in_array( $error->statusCode, array( 402, 408, 409, 429 ), true );

		if ( ! $is_brief ) {
			$parts = array(
				'reason'  => ApiOutcome::REFUSED,
				'message' => Text::line( ApiOutcome::readable( $error ), self::MESSAGE ),
				'tries'   => 0,
			);
			$this->move( $order, $state->to( InvoiceState::FAILED, $parts ) );

			return;
		}

		if ( $state->waits_for_fix() && $state->looks > 0 ) {
			$this->move( $order, self::look_later( $order, $state ) );

			return;
		}

		$delay = self::DELAYS[ $state->tries ] ?? null;
		$parts = array( 'reason' => self::UNREACHABLE );

		if ( null === $delay ) {
			$this->move( $order, $state->to( InvoiceState::FAILED, $parts + array( 'tries' => 0 ) ) );

			return;
		}

		$parts += array(
			'tries'           => $state->tries + 1,
			'next_attempt_at' => time() + $delay * MINUTE_IN_SECONDS,
		);
		$this->move( $order, $state->to( InvoiceState::RECEIVED, $parts ) );
	}

	/**
	 * Waits for the outcome of a request that left, or hands it to the support after the last try.
	 *
	 * @param WC_Order     $order Order.
	 * @param InvoiceState $state State of its NF-e, with this try counted.
	 */
	private function wait( WC_Order $order, InvoiceState $state ): void {
		$reason = '' === $state->reason ? ApiOutcome::NO_ANSWER : $state->reason;
		$delay  = self::DELAYS[ max( 0, $state->tries - 1 ) ] ?? null;

		if ( null === $delay || InvoiceState::NEEDS_SUPPORT === $state->status ) {
			$has_no_plan = ApiOutcome::PLAN_LIMIT === $state->reason;
			$parts       = array(
				'reason'  => $has_no_plan ? ApiOutcome::PLAN_LIMIT : self::NOT_ANSWERED,
				'message' => $has_no_plan ? $state->message : '',
				'tries'   => 0,
			);
			$this->move( $order, $state->to( $has_no_plan ? InvoiceState::FAILED : InvoiceState::NEEDS_SUPPORT, $parts ) );

			return;
		}

		$this->move(
			$order,
			$state->with(
				array(
					'reason'          => $reason,
					'next_attempt_at' => time() + $delay * MINUTE_IN_SECONDS,
				)
			)
		);
	}

	/**
	 * Keeps a new state, tells it in the notes of the order and schedules the next step.
	 *
	 * @param WC_Order     $order Order.
	 * @param InvoiceState $state New state.
	 */
	private function move( WC_Order $order, InvoiceState $state ): void {
		$last = InvoiceState::of( $order );
		$state->save( $order );

		$has_stopped = $state->waits_for_fix() && 0 === $state->next_attempt_at && 0 !== $last?->next_attempt_at;

		if ( null === $last || $has_stopped || $last->status !== $state->status || $last->reason !== $state->reason || $last->attempt !== $state->attempt ) {
			$note = ReasonText::note( $state );

			if ( '' !== $note ) {
				$order->add_order_note( $note );
			}
		}

		InvoiceJob::schedule( $order->get_id(), $state->waits_for_fix() ? 0 : $state->next_attempt_at );

		if ( $state->waits_for_fix() && $state->next_attempt_at > 0 ) {
			SecondLook::schedule( $state->next_attempt_at );
		}
	}

	/**
	 * The state after a silence, which replaces what the last answer said.
	 *
	 * @param InvoiceState $state State of its NF-e.
	 */
	private static function unanswered( InvoiceState $state ): InvoiceState {
		return $state->with(
			array(
				'reason'  => ApiOutcome::NO_ANSWER,
				'message' => '',
			)
		);
	}

	/**
	 * Text of Stackin without the data of the buyer.
	 *
	 * @param string   $message Text of Stackin.
	 * @param WC_Order $order   Order.
	 */
	private function without_buyer( string $message, WC_Order $order ): string {
		$sale   = $this->reader->read( $order, '' );
		$values = array( $sale->email, $sale->phone, $sale->buyer->tax_id, $sale->buyer->state_registration );

		foreach ( array( $sale->billing, $sale->shipping ) as $party ) {
			array_push( $values, $party->full_name(), $party->first_name, $party->last_name, $party->company, $party->street, $party->complement, $party->neighborhood, $party->zip_code );
		}

		$private  = array_filter( $values, static fn ( string $value ): bool => mb_strlen( $value ) > 3 );
		$patterns = array_map( static fn ( string $value ): string => '/' . preg_quote( $value, '/' ) . '/iu', $private );
		$text     = (string) preg_replace( array( ...array_values( $patterns ), self::TAX_IDS ), '***', $message );

		return Text::line( $text, self::MESSAGE );
	}
}
