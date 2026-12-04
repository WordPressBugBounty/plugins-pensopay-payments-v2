<?php

defined( 'ABSPATH' ) || exit;

abstract class Pensopay_Payments_V2_Methods_Abstract extends WC_Payment_Gateway {
	//Used if we need to regenerate the payment link
	protected $_orderSuffix = '';

	protected static $instances;

	/** @var array<string,string> Gateway verdicts already resolved for the callback in flight. */
	private static array $callback_outcomes = array();

	public static function get_instance() {
		$class = static::class;

		if ( ! isset( self::$instances[ $class ] ) ) {
			self::$instances[ $class ] = new $class;
		}

		return self::$instances[ $class ];
	}

	protected static function is_checkout_context(): bool {
		return is_checkout() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/**
	 * Init hooks
	 */
	protected function init_hooks() {
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array(
			$this,
			'process_admin_options'
		) );

		add_action( 'woocommerce_order_status_completed', array(
			$this,
			'capture_payment_on_order_completion'
		), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_payment_on_order_cancelled' ), 10, 2 );
		add_action( 'woocommerce_subscription_status_cancelled', array( $this, 'cancel_subscription_on_gateway' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'fetch_cardfee_thankyou' ) );

		add_filter( 'wcs_renewal_order_created', array(
			'Pensopay_Payments_V2_Helpers_Subscription',
			'strip_renewal_order_payment_meta'
		), 10, 2 );

		add_filter( 'woocommerce_gateway_icon', array( $this, 'apply_gateway_icons' ), 2, 3 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'maybe_disable_by_account_methods' ) );

		if ( $this->supports( 'subscriptions' ) ) {
			add_filter( 'woocommerce_subscription_payment_meta', array( $this, 'add_subscription_payment_meta' ), 10, 2 );
			add_action( 'woocommerce_subscription_validate_payment_meta', array( $this, 'validate_subscription_payment_meta' ), 10, 3 );
		}
	}

	/**
	 * Expose the pensopay subscription id as an editable field under "Payment method"
	 * in the Billing section of the WC Subscriptions admin edit screen (parity with v1).
	 * WCS shows it only while this gateway is selected and saves it as subscription meta.
	 *
	 * @param array    $payment_meta
	 * @param WC_Order $subscription A WC_Subscription (WC_Order subclass).
	 *
	 * @return array
	 */
	public function add_subscription_payment_meta( $payment_meta, $subscription ) {
		$payment_meta[ $this->id ] = array(
			'post_meta' => array(
				'_pensopay_payment_subscription_id' => array(
					'value' => $subscription instanceof WC_Order ? Pensopay_Payments_V2_Helpers_Subscription::get_subscription_id( $subscription, false ) : '',
					'label' => __( 'PensoPay Subscription ID', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
				),
			),
		);

		return $payment_meta;
	}

	/**
	 * Validate the admin-entered subscription id before WCS saves it. When the id changes,
	 * the stored mandate belongs to the old subscription, so it is cleared; renewals then
	 * post without a mandate_id and the gateway uses the new subscription's mandate.
	 * Unpaid renewal orders get the same treatment so a retry charges the new subscription.
	 *
	 * @param string        $payment_method_id
	 * @param array         $payment_meta
	 * @param WC_Order|null $subscription A WC_Subscription (WC_Order subclass).
	 *
	 * @throws Exception When the id is empty; WCS shows the message as an admin notice.
	 */
	public function validate_subscription_payment_meta( $payment_method_id, $payment_meta, $subscription = null ) {
		if ( $payment_method_id !== $this->id ) {
			return;
		}

		$new_id = trim( (string) ( $payment_meta['post_meta']['_pensopay_payment_subscription_id']['value'] ?? '' ) );

		if ( $new_id === '' ) {
			throw new Exception( __( 'A "PensoPay Subscription ID" value is required.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ) );
		}

		$old_id = $subscription instanceof WC_Order ? trim( (string) $subscription->get_meta( '_pensopay_payment_subscription_id' ) ) : '';

		if ( $old_id === $new_id ) {
			return;
		}

		self::assert_gateway_subscription_exists( $new_id );

		if ( $subscription instanceof WC_Order ) {
			// WCS saves this same object after validation, so the delete is persisted with it.
			$subscription->delete_meta_data( '_pensopay_payment_mandate_id' );

			$note = sprintf(
				/* translators: 1: previous pensopay subscription id, 2: new pensopay subscription id */
				__( 'PensoPay Subscription ID changed from %1$s to %2$s. The stored mandate was cleared.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
				$old_id !== '' ? $old_id : '-',
				$new_id
			);

			$repointed = self::repoint_unpaid_renewal_orders( $subscription, $old_id, $new_id );
			if ( ! empty( $repointed ) ) {
				$note .= ' ' . sprintf(
					/* translators: %s: comma-separated list of order numbers, e.g. "#123, #124" */
					__( 'Unpaid renewal orders updated: %s.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					implode( ', ', $repointed )
				);
			}

			$subscription->add_order_note( $note );
		}
	}

	/**
	 * Renewal orders carry their own copy of the subscription id and mandate (WCS copies the
	 * meta on creation), and the renewal charge reads the order's copy first. Without this,
	 * retrying a pending or failed renewal would charge the old pensopay subscription. Paid
	 * and cancelled orders are left alone: they record what was actually charged.
	 *
	 * @param WC_Order $subscription A WC_Subscription (WC_Order subclass).
	 * @param string   $old_id
	 * @param string   $new_id
	 *
	 * @return string[] Order numbers ("#123") of the orders that were updated.
	 */
	protected static function repoint_unpaid_renewal_orders( $subscription, string $old_id, string $new_id ): array {
		if ( ! method_exists( $subscription, 'get_related_orders' ) ) {
			return array();
		}

		$repointed = array();

		foreach ( (array) $subscription->get_related_orders( 'all', 'renewal' ) as $order ) {
			if ( ! $order instanceof WC_Order || ! $order->needs_payment() ) {
				continue;
			}

			// These are separate objects from the subscription, so they must be saved here.
			$order->update_meta_data( '_pensopay_payment_subscription_id', $new_id );
			$order->delete_meta_data( '_pensopay_payment_mandate_id' );
			$order->add_order_note(
				sprintf(
					/* translators: 1: previous pensopay subscription id, 2: new pensopay subscription id */
					__( 'PensoPay Subscription ID changed from %1$s to %2$s on the subscription. This order now uses the new ID and its stored mandate was cleared.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					$old_id !== '' ? $old_id : '-',
					$new_id
				)
			);
			$order->save();

			$repointed[] = '#' . $order->get_order_number();
		}

		return $repointed;
	}

	/**
	 * Reject an admin-entered subscription id the pensopay account doesn't know (typos,
	 * another account's id). Any failed lookup blocks the save, including a gateway
	 * outage: the admin can retry, whereas a wrong id would silently break renewals.
	 *
	 * @param string $subscription_id
	 *
	 * @throws Exception
	 */
	protected static function assert_gateway_subscription_exists( string $subscription_id ): void {
		try {
			// A failed lookup here must not mark the API as unavailable for the rest of the request.
			$response = Pensopay_Api::without_availability_kill_switch(
				static function () use ( $subscription_id ) {
					return Pensopay_Api::get( 'subscriptions/' . rawurlencode( $subscription_id ) );
				}
			);
		} catch ( \Throwable $e ) {
			throw new Exception(
				sprintf(
					/* translators: 1: pensopay subscription id entered by the admin, 2: gateway error message */
					__( 'PensoPay Subscription ID %1$s could not be verified on your pensopay account: %2$s', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					esc_html( $subscription_id ),
					esc_html( $e->getMessage() )
				)
			);
		}

		if ( ! is_object( $response ) || empty( $response->id ) ) {
			throw new Exception(
				sprintf(
					/* translators: %s: pensopay subscription id entered by the admin */
					__( 'No subscription with PensoPay Subscription ID %s was found on your pensopay account.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					esc_html( $subscription_id )
				)
			);
		}
	}

	protected function get_gateway_method_identifier() {
		if ( method_exists( $this, 'set_method' ) ) {
			$methods = $this->set_method();
			return is_array( $methods ) && ! empty( $methods ) ? $methods[0] : null;
		}
		return null;
	}

	public function maybe_disable_by_account_methods( $gateways ) {
		if ( ! isset( $gateways[ $this->id ] ) ) {
			return $gateways;
		}

		$method_id = $this->get_gateway_method_identifier();
		if ( $method_id === null ) {
			return $gateways;
		}

		$account_methods = Pensopay_Api::get_account_methods();
		if ( $account_methods === null ) {
			return $gateways;
		}

		if ( ! in_array( $method_id, $account_methods, true ) ) {
			unset( $gateways[ $this->id ] );
		}

		return $gateways;
	}

	/**
	 * Create payment
	 *
	 * @param int $order_id
	 *
	 * @return array
	 * @throws Exception
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		$redirect            = $this->get_payment_link( $order );
		$redirectFacilitator = $this->get_payment_link_facilitator( $order );
		$facilitator         = $this->get_facilitator( $order );

		$needsChangedLink = ( $redirectFacilitator !== $facilitator && ! empty( $redirectFacilitator ) );

		//Changed options, re-run it
		if ( ! $redirect || $needsChangedLink ) {
			$response = new stdClass();

			$this->_orderSuffix = $this->needs_order_suffix( $order, $needsChangedLink )
				? '-' . wp_rand( 10000, 99999 )
				: '';

			$transaction = Pensopay_Api_Transaction::from_order( $order );
			$params      = Pensopay_Payments_V2_Helpers_Subscription::treat_order_as_subscription( $order ) ? $this->get_subscription_params( $order ) : $this->get_payment_params( $order );
			$response    = $transaction->create( $params );

			// Always store the order ID sent to pensopay so lookups never see a stale suffix from an earlier attempt.
			// Persisted by the save in save_all_order_meta() below.
			$gateway_order_id = $this->get_order_id( $order );
			$order->update_meta_data( '_pensopay_gateway_order_id', $gateway_order_id );

			Pensopay_Payments_V2_Helpers_Order::save_all_order_meta( $order, $response );

			if ( '' !== $this->_orderSuffix ) {
				$order->add_order_note( sprintf(
					/* translators: %s: order id sent to pensopay */
					__( 'pensopay payment created with order ID %s (payment method changed or a previous payment exists).', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					$gateway_order_id
				) );
			}

			if ( ! Pensopay_Payments_V2_Helper_Utility::is_url( $response->link ) ) {
				/* translators: %s: order id */
				throw new \Exception( sprintf( esc_attr__( 'Invalid payment link received from API for order -parent- #%1$s', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ), esc_attr( $order->get_id() ) ) );
			}

			$this->set_payment_link_facilitator( $order, $facilitator );

			$redirect = $response->link;
			$response = json_decode( wp_json_encode( $response ), true );
		}

		return [
			'result'   => 'success',
			'redirect' => $redirect,
			'response' => isset( $response ) ? $response : [],
		];
	}

	/**
	 * Handle refunds
	 *
	 * @param int $order_id
	 * @param null $amount
	 * @param string $reason
	 *
	 * @return bool
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		try {
			$order          = wc_get_order( $order_id );
			$transaction    = Pensopay_Api_Transaction::from_order( $order );
			$transaction    = $transaction->isSubscription() ? $transaction->getPayment() : $transaction;
			$transaction_id = $transaction->get_transaction_id();

			if ( ! $transaction_id ) {
				/* translators: %s: order id */
				throw new \Exception( sprintf( __( 'No transaction ID found for order: %s', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ), $order_id ) );
			}

			if ( $transaction->can( 'refund' ) ) {
				if ( $amount === null ) {
					// No custom amount set. Default to the order total
					$amount = $order->get_total();
				}
				$transaction->refund( Pensopay_Payments_V2_Helpers_Price::multiply_price( $amount, $order->get_currency() ) );
				/* translators: %s: refunded amount */
				$order->add_order_note( sprintf( __( 'Order refunded successfully. Refunded amount: %s', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ), wc_price( $amount, [ 'currency' => $order->get_currency() ] ) ) );
				return true;
			} else {
				throw new \Exception( __( 'Order is in invalid state for refund.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ) );
			}
		} catch ( \Exception $e ) {
			if ( $transaction->state !== 'refunded' || ( $transaction->amount - $transaction->captured ) > 0 ) {
				$order->add_order_note( sprintf( '%s: %s', __( 'Refund failed' ), $e->getMessage() ) );
				error_log( $e->getMessage() );

				return false;
			}
		}

		return false;
	}

	/**
	 * Validate and handle callback
	 */
	public function handle_callback() {
		$body = file_get_contents( 'php://input' );

		if ( ! $this->is_valid_callback( $body ) ) {
			Pensopay_Payments_V2_Logger::log( 'Invalid callback received' . print_r( $body, true ) );
			status_header( 401 );
			exit;
		}

		$callback_data = json_decode( $body );
		$event         = $callback_data->event;
		$callback      = $callback_data->resource;
		$variables     = $callback->variables;

		if ( ! isset( $variables, $variables->real_order_id ) ) {
			return;
		}

		$order = wc_get_order( $variables->real_order_id );
		if ( ! $order ) {
			return;
		}

		$this->run_callback( $order, $event, $callback );
	}

	/**
	 * @param WC_Order $order
	 * @param string   $event
	 * @param object   $callback
	 */
	private function run_callback( $order, $event, $callback ): void {
		$order_id = $order->get_id();

		self::$callback_outcomes = array();
		if ( self::callback_consults_gateway( $order, $event, $callback ) ) {
			self::gateway_outcome( $callback->id ?? '' );
		}

		// Acquire database-level lock (atomic) to prevent concurrent callback processing
		// If locked, return 503 with Retry-After so gateway will retry
		$lock_name = Pensopay_Payments_V2_Helpers_Order::get_order_lock_name( $order_id );
		if ( ! $this->acquire_callback_lock( $lock_name ) ) {
			Pensopay_Payments_V2_Logger::log( sprintf( 'Callback locked, returning 503: order #%d, event: %s', $order_id, $event ) );
			status_header( 503 );
			header( 'Retry-After: 60' );
			exit;
		}

		$transactionIdentifier = false;

		try {
			// Reload order after acquiring lock to get fresh state
			// (order may have changed while waiting for lock)
			$order = Pensopay_Payments_V2_Helpers_Order::get_fresh_order( $order_id );

			$transactionIdentifier = $this->process_callback_event( $order, $event, $callback );
		} finally {
			$this->release_callback_lock( $lock_name );
		}

		if ( $transactionIdentifier ) {
			$transaction = Pensopay_Api_Transaction::from_order( $order, true );
			$transaction->cache_transaction();
		}
	}

	/**
	 * @param WC_Order $order
	 * @param string   $event
	 * @param object   $callback
	 */
	private static function callback_consults_gateway( $order, $event, $callback ): bool {
		if ( in_array( $event, array( 'payment.capture_failed', 'recurring.capture_failed', 'mandate.capture_failed' ), true ) ) {
			return false;
		}

		// The capture handlers gate unconditionally, whatever state the order is in.
		if ( in_array( $event, array( 'payment.captured', 'recurring.captured' ), true ) ) {
			return true;
		}

		if ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			return false;
		}

		if ( Pensopay_Payments_V2_Helpers_Subscription::treat_order_as_subscription( $order ) ) {
			return true;
		}

		return in_array( $event, array( 'payment.authorized', 'mandate.authorized', 'recurring.authorized' ), true )
			&& ! $order->is_paid()
			&& (string) $order->get_transaction_id() !== (string) ( $callback->id ?? '' );
	}

	/**
	 * Acquire a database-level lock (atomic)
	 *
	 * @param string $lock_name
	 * @return bool
	 */
	private function acquire_callback_lock( $lock_name ) {
		global $wpdb;

		// Wait up to 5 seconds for lock before giving up
		$result = $wpdb->get_var( $wpdb->prepare(
			"SELECT GET_LOCK(%s, 5)",
			$lock_name
		) );

		return $result === '1';
	}

	/**
	 * Release database-level lock
	 *
	 * @param string $lock_name
	 */
	private function release_callback_lock( $lock_name ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare(
			"SELECT RELEASE_LOCK(%s)",
			$lock_name
		) );
	}

	/**
	 * Process callback event by type
	 *
	 * @param WC_Order $order
	 * @param string $event
	 * @param object $callback
	 * @return string|false Transaction identifier or false
	 */
	private function process_callback_event( $order, $event, $callback ) {
		switch ( $event ) {
			case 'payment.authorized':
				$result = $this->handle_payment_authorized( $order, $callback );
				break;

			case 'payment.captured':
				$result = $this->handle_payment_captured( $order, $callback );
				break;

			case 'mandate.authorized':
				$result = $this->handle_mandate_authorized( $order, $callback );
				break;

			case 'recurring.authorized':
				$result = $this->handle_recurring_authorized( $order, $callback );
				break;

			case 'recurring.captured':
				$result = $this->handle_recurring_captured( $order, $callback );
				break;

			case 'payment.capture_failed':
			case 'recurring.capture_failed':
			case 'mandate.capture_failed':
				$result = $this->handle_capture_failed( $order, $event, $callback );
				break;

			default:
				// pensopay documents exactly three event names — authorized, captured and
				// capture_failed — across the payment|recurring|mandate types, and every
				// one of them is handled above. Anything reaching here is new or
				// undocumented: record it so it is discoverable, but never guess at its
				// meaning by mutating order status.
				Pensopay_Payments_V2_Logger::log( sprintf(
					'Unhandled pensopay callback event for order #%d: %s',
					$order->get_id(),
					$event
				) );
				$result = $callback->id ?? false;
				break;
		}

		if ( Pensopay_Payments_V2_Helpers_Subscription::treat_order_as_subscription( $order )
			&& ! $order->has_status( array( 'failed', 'cancelled' ) )
			&& self::gateway_confirms_payment( $callback->id ?? '' ) ) {
			Pensopay_Payments_V2_Helpers_Subscription::on_payment_authorized( $order );
		}

		return $result;
	}

	/**
	 * Handle a *.capture_failed callback: the gateway authorized the payment but the
	 * subsequent capture did not succeed. Without this, a renewal that authorize()
	 * already optimistically marked 'processing' is never corrected — observed live
	 * as renewals declined for insufficient funds sitting silently "Processing"
	 * indefinitely.
	 *
	 * capture_failed is one of exactly three event names pensopay documents
	 * (authorized, captured, capture_failed), each prefixed by the resource type
	 * payment|recurring|mandate — see https://docs.pensopay.com/reference/callback.md.
	 * Confirmed live against the test gateway with the documented fail-on-capture
	 * test card (PAN ending 1113): the event delivered is `payment.capture_failed`
	 * with message "40412: Rejected by test PAN".
	 *
	 * Note there is deliberately no handling for cancellation or expiry: those are
	 * payment *states*, not callback events, so no callback carries them.
	 *
	 * @param WC_Order $order
	 * @param string   $event
	 * @param object   $callback
	 * @return string|false
	 */
	private function handle_capture_failed( $order, $event, $callback ) {
		if ( ! $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			$order->update_status( 'failed', sprintf(
				/* translators: %s: gateway callback event name */
				__( 'pensopay reported a failed/declined payment event (%s) for this order.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
				$event
			) );
			Pensopay_Payments_V2_Logger::error( sprintf( 'Order #%d marked failed due to gateway event: %s', $order->get_id(), $event ) );
		}

		return $callback->id ?? false;
	}

	/**
	 * Ensure order is marked as paid (idempotent)
	 * Called by both authorize and capture - whoever arrives first does the work
	 *
	 * @param WC_Order $order
	 * @param object $callback
	 * @return bool True if we processed payment, false if already done
	 */
	private function ensure_order_authorized( $order, $callback ) {
		// Already paid with same transaction - nothing to do
		if ( $order->get_transaction_id() === (string) $callback->id ) {
			return false;
		}

		// Already paid with different transaction - skip
		if ( $order->is_paid() ) {
			return false;
		}

		// A decline already failed this order — never revive it.
		//
		// A declined card produces TWO callbacks in the same instant: the authorization
		// genuinely succeeded, then the capture was rejected. GET_LOCK serialises them but
		// does not order them, so roughly half the time capture_failed is processed first
		// and this authorization arrives afterwards. Without this guard payment_complete()
		// below puts the order back to 'processing', and a payment the gateway rejected
		// ends up looking paid. Observed live on order #2935 (gateway payment 40477044).
		//
		// The authorized payload cannot be used to detect this: its resource reports
		// state 'authorized' and an empty message, identical to a successful
		// authorization — the failure exists only in the capture_failed event. So the
		// order's own status is the single source of truth, and it wins.
		if ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			Pensopay_Payments_V2_Logger::log( sprintf(
				'Ignoring %s authorization for order #%d: order is already %s.',
				$callback->id ?? 'unknown',
				$order->get_id(),
				$order->get_status()
			) );
			return false;
		}

		if ( ! self::gateway_permits_payment( $order, $callback ) ) {
			Pensopay_Payments_V2_Logger::log( sprintf(
				'Ignoring %s authorization for order #%d: the gateway does not confirm that payment.',
				$callback->id ?? 'unknown',
				$order->get_id()
			) );

			return false;
		}

		// Process authorization
		do_action( 'pensopay_payments_accepted_callback_before_processing', $order, $callback );

		// Add card fee if present in callback
		if ( ! empty( $callback->card_fee ) ) {
			Pensopay_Payments_V2_Helpers_Order::add_order_item_card_fee( $order, (int) $callback->card_fee );
		}

		$order->payment_complete( $callback->id );
		Pensopay_Payments_V2_Helpers_Order::save_all_order_meta( $order, $callback );

		// The hosted checkout link this callback confirms is now consumed — clear it so a
		// LATER process_payment() call on this same order/subscription (e.g. a second
		// "Change payment method" attempt) creates a fresh transaction instead of reusing
		// this now-dead link. Confirmed live: a second attempt reused the first attempt's
		// already-consumed link and the customer landed on "payment no longer pending
		// authorization." Only cleared here, once confirmed consumed — a legitimate
		// double-submit BEFORE this callback arrives still correctly reuses the
		// still-valid, not-yet-consumed link rather than creating a duplicate transaction.
		$order->delete_meta_data( '_pensopay_payment_link' );
		$order->delete_meta_data( '_pensopay_payment_facilitator' );

		// Add authorization note
		$order->add_order_note( sprintf(
			/* translators: %s: transaction id */
			__( 'Payment authorized. Transaction ID: %s', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
			$callback->id
		) );

		$order->save();

		return true;
	}

	/**
	 * @param string|int $payment_id
	 */
	private static function gateway_confirms_payment( $payment_id ): bool {
		return Pensopay_Api_Payment::OUTCOME_SUCCESS === self::gateway_outcome( $payment_id );
	}

	/**
	 * @param WC_Order $order
	 * @param object $callback
	 */
	private static function gateway_permits_payment( $order, $callback ): bool {
		if ( Pensopay_Payments_V2_Helpers_Subscription::treat_order_as_subscription( $order ) ) {
			return self::gateway_confirms_payment( $callback->id ?? '' );
		}

		$outcome = self::gateway_outcome( $callback->id ?? '' );

		if ( Pensopay_Api_Payment::OUTCOME_UNDECIDED === $outcome ) {
			return ! Pensopay_Api_Transaction::is_terminal_negative_state( $callback->state ?? '' );
		}

		return Pensopay_Api_Payment::OUTCOME_SUCCESS === $outcome;
	}

	/**
	 * @param string|int $payment_id
	 */
	private static function gateway_outcome( $payment_id ): string {
		$key = (string) $payment_id;

		if ( ! isset( self::$callback_outcomes[ $key ] ) ) {
			self::$callback_outcomes[ $key ] = self::resolve_gateway_outcome( $payment_id );
		}

		return self::$callback_outcomes[ $key ];
	}

	/**
	 * @param string|int $payment_id
	 */
	private static function resolve_gateway_outcome( $payment_id ): string {
		if ( ! $payment_id ) {
			return Pensopay_Api_Payment::OUTCOME_UNDECIDED;
		}

		try {
			$payment = new Pensopay_Api_Payment( $payment_id, true );
			$data    = $payment->get_data();
			$outcome = $payment->get_outcome( ! empty( $data->autocapture ) );
		} catch ( \Throwable $e ) {
			Pensopay_Payments_V2_Logger::error( sprintf(
				'Could not confirm payment %s with the gateway: %s',
				$payment_id,
				$e->getMessage()
			) );

			return Pensopay_Api_Payment::OUTCOME_UNDECIDED;
		}

		return $outcome['outcome'];
	}

	/**
	 * Handle payment.authorized callback
	 */
	private function handle_payment_authorized( $order, $callback ) {
		$this->ensure_order_authorized( $order, $callback );
		return $callback->id;
	}

	/**
	 * Handle payment.captured callback
	 * If capture arrives before authorize, it handles authorization too
	 */
	private function handle_payment_captured( $order, $callback ) {
		// Ensure order is authorized first (handles race condition)
		$this->ensure_order_authorized( $order, $callback );

		if ( ! self::gateway_permits_payment( $order, $callback ) ) {
			return $callback->id;
		}

		// Add capture note
		if ( Pensopay_Payments_V2_Helper_Utility::is_option_enabled( $this->get_autocapture_setting( $order ) ) ) {
			$order->add_order_note( $this->get_capture_note( $callback ) );
		}

		// Complete order if setting enabled
		$complete_on_capture = Pensopay_Payments_V2_Helper_Utility::get_setting( 'complete_on_capture' );
		if ( Pensopay_Payments_V2_Helper_Utility::is_option_enabled( $complete_on_capture ) && ! $order->has_status( 'completed' ) ) {
			$order->update_status( 'completed', __( 'Payment completed.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ) );
		}

		return $callback->id;
	}

	/**
	 * @param object $callback
	 */
	private function get_capture_note( $callback ): string {
		$currency = $callback->currency ?? '';

		return sprintf(
			/* translators: %1$s: captured amount, %2$s: transaction id */
			__( 'Payment captured. Amount: %1$s. Transaction ID: %2$s', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
			wc_price(
				Pensopay_Payments_V2_Helpers_Price::divide_price( $callback->captured ?? 0, $currency ),
				array( 'currency' => $currency )
			),
			$callback->id
		);
	}

	/**
	 * Handle mandate.authorized callback
	 */
	private function handle_mandate_authorized( $order, $callback ) {
		// $order is whatever the callback's real_order_id pointed to, which for a mandate
		// fixed via "Change payment method" on the subscription itself is the subscription,
		// not the actual overdue renewal order awaiting payment. Resolve BEFORE marking
		// anything authorized: WC_Subscription::payment_complete() cascades and marks its
		// latest related order paid with whatever transaction id it's given, so calling
		// ensure_order_authorized() on the subscription would falsely complete the renewal
		// with the mandate's (wrong, nominal-amount) id before we ever get to authorize()
		// the real charge. Routing to the resolved target directly (a plain WC_Order, with
		// no such cascade) avoids that, and authorize() overwrites it with the real payment
		// moments later regardless.
		$target = Pensopay_Payments_V2_Helpers_Subscription::resolve_order_needing_payment( $order );

		if ( $this->ensure_order_authorized( $target, $callback ) ) {
			$amount = (int) Pensopay_Payments_V2_Helpers_Price::multiply_price( $target->get_total(), $target->get_currency() );

			// Nothing due now (e.g. a free-trial signup without a sign-up fee): the gateway
			// rejects 0-amount payments, and a rejected authorize() fails the order and throws.
			// The mandate and subscription ids were already stored by ensure_order_authorized()
			// above, so the first real charge happens through scheduled_subscription_payment().
			if ( $amount <= 0 ) {
				Pensopay_Payments_V2_Logger::log( sprintf(
					'Skipping initial authorization for order #%d: no payment due (mandate %s stored).',
					$target->get_id(),
					$callback->id ?? 'unknown'
				) );
				$target->add_order_note(
					__( 'No initial payment due (free trial). The payment mandate is stored and the first charge will be made at the next renewal.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN )
				);
				$target->save();

				return $callback->subscription_id;
			}

			$transaction = Pensopay_Api_Transaction::from_order( $target );
			$transaction->authorize(
				$target->get_id(),
				$amount,
				Pensopay_Payments_V2_Helper_Utility::is_option_enabled( $this->get_autocapture_setting( $target ) )
			);
			$target->save();
		}

		return $callback->subscription_id;
	}

	/**
	 * Handle recurring.authorized callback
	 */
	private function handle_recurring_authorized( $order, $callback ) {
		$this->ensure_order_authorized( $order, $callback );
		return $callback->subscription_id;
	}

	/**
	 * Handle recurring.captured callback
	 */
	private function handle_recurring_captured( $order, $callback ) {
		$this->ensure_order_authorized( $order, $callback );

		if ( ! self::gateway_confirms_payment( $callback->id ?? '' ) ) {
			return $callback->subscription_id;
		}

		$subscriptions = Pensopay_Payments_V2_Helpers_Subscription::get_subscriptions_for_renewal_order( $order );

		foreach ( $subscriptions as $subscription ) {
			$subscriptionId = Pensopay_Payments_V2_Helpers_Subscription::get_subscription_id( $subscription );

			if ( $subscriptionId == $callback->subscription_id ) {
				$subscription->update_status( 'active' );
				$subscription->add_order_note( $this->get_capture_note( $callback ) );
				break;
			}
		}

		// Add capture note to the renewal order
		$order->add_order_note( $this->get_capture_note( $callback ) );

		// Complete renewal order if setting enabled (mirrors handle_payment_captured behavior)
		$complete_on_capture = Pensopay_Payments_V2_Helper_Utility::get_setting( 'complete_on_capture' );
		if ( Pensopay_Payments_V2_Helper_Utility::is_option_enabled( $complete_on_capture ) && ! $order->has_status( 'completed' ) ) {
			$order->update_status( 'completed', __( 'Payment completed.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ) );
		}

		return $callback->subscription_id;
	}

	public function get_payment_params( $order ) {
		$facilitator = $this->get_facilitator( $order );

		$params = array(
			'order_id'     => $this->get_order_id( $order ),
			'amount'       => (int) Pensopay_Payments_V2_Helpers_Price::multiply_price( $order->get_total(), $order->get_currency() ),
			'currency'     => $this->get_currency( $order ),
			'order'        => $this->get_order_params( $order ),
			'testmode'     => Pensopay_Payments_V2_Helper_Utility::is_testmode(),
			'success_url'  => $this->get_continue_url( $order ),
			'cancel_url'   => $this->get_cancellation_url( $order ),
			'callback_url' => Pensopay_Payments_V2_Gateway::get_callback_url(),
			'autocapture'  => Pensopay_Payments_V2_Helper_Utility::is_option_enabled( $this->get_autocapture_setting( $order ) ),
			'locale'       => $this->get_language(),
			'variables'    => self::get_variables( $order ),
		);

		$methods = $this->get_methods( $facilitator );
		if ( ! empty( $methods ) ) {
			$params['methods'] = $methods;
		}

		$text_on_statement = Pensopay_Payments_V2_Helper_Utility::get_setting( 'text_on_statement' );
		if ( ! empty( $text_on_statement ) ) {
			$params['text_on_statement'] = substr( $text_on_statement, 0, 22 );
		}

		return apply_filters(
			'pensopay_payments_payment_params',
			$params
		);
	}

	public function get_subscription_params( $order ) {
		// A free-trial signup totals 0 now; create the gateway subscription with the amount that will recur.
		$total = $order->get_total() > 0 ? $order->get_total() : Pensopay_Payments_V2_Helpers_Subscription::get_recurring_total( $order );

		$params = array(
			'reference'    => $this->get_order_id( $order ),
			'amount'       => (int) Pensopay_Payments_V2_Helpers_Price::multiply_price( $total, $order->get_currency() ),
			'currency'     => $this->get_currency( $order ),
			'description'  => $this->get_order_id( $order ),
			'testmode'     => Pensopay_Payments_V2_Helper_Utility::is_testmode(),
			'callback_url' => Pensopay_Payments_V2_Gateway::get_callback_url(),
			'success_url'  => $this->get_continue_url( $order ),
			'cancel_url'   => $this->get_cancellation_url( $order ),
			'locale'       => $this->get_language(),
			'variables'    => self::get_variables( $order ),
		);

		// Never create a gateway subscription for 0: fall back to a nominal 1 minor unit, as a
		// payment-method change on a WC_Subscription always has (the recurring total can still
		// be 0, e.g. a fully discounted subscription).
		$params['amount'] = $params['amount'] ?: 1;

		return apply_filters(
			'pensopay_payments_subscription_params',
			$params
		);
	}

	public function get_mandate_params( $order ) {
		$options     = Pensopay_Payments_V2_Helper_Utility::get_settings();
		$facilitator = $this->get_facilitator( $order );

		$params = array(
			'mandate_id'   => (int) $this->get_order_id( $order ),
			'facilitator'  => $facilitator,
			'success_url'  => $this->get_continue_url( $order ),
			'cancel_url'   => $this->get_cancellation_url( $order ),
			'callback_url' => Pensopay_Payments_V2_Gateway::get_callback_url(),
			'variables'    => self::get_variables( $order ),
		);

		return apply_filters(
			'pensopay_payments_mandate_params',
			$params
		);
	}

	/**
	 * Get order number for gateway
	 *
	 * @param WC_Order $order
	 *
	 * @return mixed|void
	 */
	private function get_order_id( $order ) {
		return apply_filters( 'pensopay_payments_order_id', $order->get_order_number() . $this->_orderSuffix );
	}

	/**
	 * Get basket parameters for API call
	 *
	 * @param WC_Order $order
	 *
	 * @return mixed|void
	 */
	private function get_basket_params( $order ) {
		$basket = array();

		foreach ( $order->get_items() as $item ) {
			$basket[] = $this->get_transaction_basket_params_line_helper( $item );
		}

		return apply_filters( 'pensopay_payments_basket_params', $basket, $order );
	}

	/**
	 * @param $item
	 *
	 * @return array
	 */
	private function get_transaction_basket_params_line_helper( $item ) {
		/**
		 * @var WC_Order_Item_Product $item
		 */
		$taxes = WC_Tax::get_rates( $item->get_tax_class() );

		//Get rates of the product
		$rates = array_shift( $taxes );

		//Take only the item rate and round it.
		$vat_rate = ! empty( $rates ) ? round( array_shift( $rates ) ) : 0;

		$data = array(
			'qty'      => $item->get_quantity(),
			'sku'      => $item->get_product_id(),
			'name'     => $item->get_name(),
			'price'    => (int) wc_get_price_including_tax( $item->get_product() ),
			'vat_rate' => $vat_rate,
		);

		return array(
			'qty'      => $data['qty'],
			'sku'      => (string) $data['sku'],
			//
			'name'     => esc_attr( $data['name'] ),
			'price'    => (int) Pensopay_Payments_V2_Helpers_Price::multiply_price( $data['price'], $item->get_order()->get_currency() ),
			'vat_rate' => $data['vat_rate'] > 0 ? $data['vat_rate'] / 100 : 1
			// Basket item VAT rate (ex. 0.25 for 25%) //TODO 1 -> 0
		);
	}

	/**
	 * Get basket parameters for API call
	 *
	 * @param WC_Order $order
	 *
	 * @return mixed|void
	 */
	public function get_shipping_address_params( $order ) {
		if ( version_compare( WC_VERSION, '3.0', '<' ) ) {
			$params = array(
				'name'          => sprintf( '%s %s', $order->shipping_first_name, $order->shipping_last_name ),
				'address'       => $order->shipping_address_1,
				'city'          => $order->shipping_city,
				'zipcode'       => $order->shipping_postcode,
				'country'       => $order->shipping_country,
				'phone_number'  => $order->billing_phone,
				'mobile_number' => $order->billing_phone,
				'email'         => $order->billing_email,
			);
		} else {
			$params = array(
				'name'          => $order->get_formatted_shipping_full_name(),
				'address'       => $order->get_shipping_address_1(),
				'city'          => $order->get_shipping_city(),
				'zipcode'       => $order->get_shipping_postcode(),
				'country'       => $order->get_shipping_country(),
				'phone_number'  => $order->get_billing_phone(),
				'mobile_number' => $order->get_billing_phone(),
				'email'         => $order->get_billing_email(),
			);
		}

//		$params = array(
//			'street'          => $order->get_shipping_street_name(),
//			'house_number'    => $order->get_shipping_house_number(),
//			'house_extension' => $order->get_shipping_house_extension(),
//		);

		return apply_filters( 'pensopay_payments_shipping_params', $params );
	}

	private function get_billing_address_params( WC_Order $order ) {
		if ( version_compare( WC_VERSION, '3.0', '<' ) ) {
			$params = array(
				'name'          => sprintf( '%s %s', $this->billing_first_name, $this->billing_last_name ),
				'address'       => $order->billing_address_1,
				'city'          => $order->billing_city,
				'zipcode'       => $order->billing_postcode,
				'country'       => $order->billing_country,
				'phone_number'  => $order->billing_phone,
				'mobile_number' => $order->billing_phone,
				'email'         => $order->billing_email,
			);
		} else {
			$params = array(
				'name'          => $order->get_formatted_billing_full_name(),
				'address'       => $order->get_billing_address_1(),
				'city'          => $order->get_billing_city(),
				'zipcode'       => $order->get_billing_postcode(),
				'country'       => $order->get_billing_country(),
				'phone_number'  => $order->get_billing_phone(),
				'mobile_number' => $order->get_billing_phone(),
				'email'         => $order->get_billing_email(),
			);
		}

		return apply_filters( 'pensopay_payments_billing_params', $params, $order );
	}

	private function get_shipping_params( $order ) {
		$shipping_tax   = $order->get_shipping_tax();
		$shipping_total = version_compare( WC_VERSION, '3.0', '<' ) ? $order->get_total_shipping() : $order->get_shipping_total();

		$shipping_incl_vat = $shipping_total;
		$shipping_vat_rate = 0;

		if ( $shipping_tax && $shipping_total ) {
			$shipping_incl_vat += $shipping_tax;
			$shipping_vat_rate = $shipping_tax / $shipping_total; // Basket item VAT rate (ex. 0.25 for 25%)
		}

		return apply_filters( 'pensopay_payments_params_shipping_params_row', array(
			'method'   => 'own_delivery',
			'company'  => $order->get_shipping_method(),
			'price'    => (int) Pensopay_Payments_V2_Helpers_Price::multiply_price( $shipping_incl_vat, $order->get_currency() ),
			'vat_rate' => $shipping_vat_rate,
		), $order );
	}

	/**
	 * Get saved payment link from order meta
	 *
	 * @param WC_Order $order
	 *
	 * @return mixed
	 */
	public function get_payment_link( $order ) {
		return $order->get_meta( '_pensopay_payment_link' );
	}

	public function get_payment_link_facilitator( $order ) {
		return $order->get_meta( '_pensopay_payment_facilitator', true );
	}

	public function set_payment_link_facilitator( $order, $facilitator ) {
		$order->update_meta_data( '_pensopay_payment_facilitator', $facilitator );
		$order->save();
	}

	/**
	 * A suffix is only needed when pensopay already has (or may have) a payment
	 * using this order number: the customer switched payment method after a link
	 * was created, or the order already has a gateway payment from an earlier attempt.
	 *
	 * @param WC_Order $order
	 * @param bool     $needs_changed_link
	 *
	 * @return bool
	 */
	private function needs_order_suffix( $order, bool $needs_changed_link ): bool {
		if ( $needs_changed_link ) {
			return true;
		}

		return (bool) ( $order->get_transaction_id() ?: $order->get_meta( '_pensopay_payment_id' ) );
	}

	/**
	 * The URL where the customer gets sent after succesful payment
	 *
	 * @param WC_Order $order
	 *
	 * @return string
	 */
	private function get_continue_url( $order ) {
		if ( method_exists( $order, 'get_checkout_order_received_url' ) ) {
			return $order->get_checkout_order_received_url();
		}

		return add_query_arg( 'key', $order->get_order_key(), add_query_arg( 'order', $order->get_id(), get_permalink( get_option( 'woocommerce_thanks_page_id' ) ) ) );
	}

	/**
	 * The URL where the customer is redirected to if they cancel
	 *
	 * @param WC_Order $order
	 *
	 * @return string|string[]
	 */
	private function get_cancellation_url( $order ) {
		if ( method_exists( $order, 'get_cancel_order_url' ) ) {
			return str_replace( '&amp;', '&', $order->get_cancel_order_url() );
		}

		return add_query_arg( 'key', $order->get_order_key(), add_query_arg( array(
			'order'                => $order->get_id(),
			'payment_cancellation' => 'yes',
		), get_permalink( get_option( 'woocommerce_cart_page_id' ) ) ) );
	}

	/**
	 * Get currency
	 *
	 * @param WC_Order $order
	 *
	 * @return mixed|void
	 */
	private function get_currency( $order ) {
		$currency = $order->get_currency();

		return apply_filters( 'pensopay_payments_currency', $currency, $order );
	}

	/**
	 * Validate incoming callback
	 *
	 * @param $headers
	 * @param $body
	 *
	 * @return false
	 */
	private function is_valid_callback( $body ) {
		if ( $body === null ) {
			return false;
		}

		if ( ! isset( $_SERVER['HTTP_PENSOPAY_SIGNATURE'] ) ) {
			return false;
		}

		$signature = $_SERVER['HTTP_PENSOPAY_SIGNATURE'];

		if ( empty( $signature ) ) {
			return false;
		}

		$options = Pensopay_Payments_V2_Helper_Utility::get_settings();

		if ( ! empty( $options['private_key'] ) ) {
			return self::verify_callback_signature( (string) $body, (string) $signature, (string) $options['private_key'] );
		}

		return false;
	}

	/**
	 * Timing-safe HMAC-SHA256 verification of a callback body against its
	 * signature header. Pure (no WP/settings access) so it can be unit-tested
	 * directly — see tests/phpunit/HmacCallbackTest.php. Keep this the single
	 * source of truth for the callback crypto contract.
	 *
	 * @param string $body        Raw request body.
	 * @param string $signature   Value of the PENSOPAY-SIGNATURE header.
	 * @param string $private_key Gateway private key.
	 *
	 * @return bool
	 */
	public static function verify_callback_signature( string $body, string $signature, string $private_key ): bool {
		if ( '' === $private_key || '' === $signature ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $body, $private_key );

		return hash_equals( $expected, $signature );
	}

	/**
	 * Capture payment when order status is set to completed
	 *
	 * @param $post_id
	 * @param $order
	 */
	public function capture_payment_on_order_completion( $post_id, $order ) {
		if ( ! Pensopay_Payments_V2_Helpers_Order::is_order_using_pensopay( $order ) || $order->get_payment_method() !== $this->id ) {
			return;
		}

		$options = Pensopay_Payments_V2_Helper_Utility::get_settings();

		if ( ! apply_filters( 'pensopay_payments_capture_on_order_completion', Pensopay_Payments_V2_Helper_Utility::is_option_enabled( $options['capture_on_complete'] ) ) ) {
			return;
		}

		try {
			$transaction = Pensopay_Api_Transaction::from_order( $order );

			// For a subscription the capturable resource is the recurring payment.
			$payment = $transaction->isSubscription() ? $transaction->getPayment() : $transaction;

			// A broken renewal has no payment id — note it and stop (don't fetch an empty id).
			if ( empty( $payment->get_transaction_id() ) ) {
				$note = sprintf(
					/* translators: %s: order number */
					__( 'pensopay: order %s has no linked pensopay payment to capture (the renewal was never charged). No action taken.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					$order->get_order_number()
				);
				$order->add_order_note( $note );
				Pensopay_Payments_V2_Logger::warning( $note );
				return;
			}

			if ( $payment->can( 'capture' ) ) {
				$card_fee  = (int) ( $payment->card_fee ?? 0 );
				$remaining = ( (int) $payment->amount + $card_fee ) - (int) $payment->captured;

				if ( $remaining > 0 ) {
					$response = $payment->capture( $remaining );
					Pensopay_Payments_V2_Helpers_Order::save_all_order_meta( $order, $response );
					/* translators: %s: captured amount */
					$order->add_order_note( sprintf( __( 'Payment captured automatically. Captured amount: %s', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ), wc_price( $remaining / 100, [ 'currency' => $order->get_currency() ] ) ) );
				}
			} else {
				$card_fee = (int) ( $payment->card_fee ?? 0 );
				if ( $payment->state === 'authorized' || ( ( (int) $payment->amount + $card_fee ) - (int) $payment->captured ) > 0 ) {
					throw new \Exception( sprintf(
						/* translators: 1: order number, 2: payment state */
						__( 'Action: "capture", is not allowed for order #%1$s, with state "%2$s"', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
						$order->get_order_number(),
						$payment->state
					) );
				}
			}
		} catch ( \Exception $e ) {
			$order->add_order_note( sprintf( '%s: %s', __( 'Capture failed', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ), $e->getMessage() ) );
			Pensopay_Payments_V2_Logger::error( sprintf( 'Capture failed for order #%d: %s', $order->get_id(), $e->getMessage() ) );
		}
	}

	public function cancel_payment_on_order_cancelled( $post_id, $order ) {
		if ( Pensopay_Payments_V2_Helpers_Order::is_order_using_pensopay( $order ) && $order->get_payment_method() === $this->id ) {
			try {
				$transaction = Pensopay_Api_Transaction::from_order( $order );

				if ( $transaction->can( 'cancel' ) ) {
					$transaction->cancel();
				} else {
					throw new \Exception( sprintf( 'Action: "cancel", is not allowed for order #%d, with state "%s"', $order->get_order_number(), $transaction->state ) );
				}

			} catch ( \Exception $e ) {
				$order->add_order_note( sprintf( '%s: %s', __( 'Cancel failed' ), $e->getMessage() ) );
				error_log( $e->getMessage() );
			}
		}
	}

	/**
	 * Cancel subscription on the gateway when sub changes to cancelled
	 *
	 * @param WC_Subscription $subscription
	 */
	public function cancel_subscription_on_gateway( $subscription ) {
		if ( $subscription->get_payment_method() !== $this->id ) {
			return;
		}

		$subscription_id = $subscription->get_meta( '_pensopay_payment_subscription_id' );

		if ( empty( $subscription_id ) ) {
			return;
		}

		try {
			$api_subscription = new Pensopay_Api_Subscription( $subscription_id, true );

			if ( $api_subscription->can( 'cancel' ) ) {
				$api_subscription->cancel();
				$subscription->add_order_note( __( 'pensopay: Subscription cancelled on gateway.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ) );
			}
		} catch ( \Exception $e ) {
			$subscription->add_order_note( sprintf( '%s: %s', __( 'Cancel failed' ), $e->getMessage() ) );
			error_log( $e->getMessage() );
		}
	}

	/**
	 * Fetch card fee on order success page as it is yet unknown.
	 * @param int $order_id
	 */
	public function fetch_cardfee_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! Pensopay_Payments_V2_Helpers_Order::is_order_using_pensopay( $order ) ) {
			return;
		}

		if ( ! empty( $order->get_fees() ) ) {
			return;
		}

		try {
			$transaction = Pensopay_Api_Transaction::from_order( $order, true );

			if ( $transaction instanceof Pensopay_Api_Subscription ) {
				$card_fee = $transaction->get_latest_payment_card_fee();
			} else {
				$card_fee = (int) ( $transaction->card_fee ?? 0 );
			}

			if ( $card_fee > 0 ) {
				Pensopay_Payments_V2_Helpers_Order::add_order_item_card_fee( $order, $card_fee );
			}
		} catch ( \Exception $e ) {
			// API not reachable or payment not yet created — callback will handle it later
		}
	}

	/**
	 * @param WC_Order $order
	 *
	 * @return mixed
	 */
	protected function get_autocapture_setting( $order ) {
		$options = Pensopay_Payments_V2_Helper_Utility::get_settings();

		$autocapture_default = $options['autocapture'];
		$autocapture_virtual = $options['autocapture_virtual'];

		$has_virtual_products  = false;
		$has_physical_products = false;

		// If the two options are the same, return immediately.
		if ( $autocapture_default === $autocapture_virtual ) {
			return $autocapture_default;
		}

		foreach ( $order->get_items() as $order_item ) {
			$product = $order_item->get_product();

			// Downloadable products are digital goods too, even when not flagged as virtual,
			// so they follow the virtual autocapture setting.
			if ( $product instanceof WC_Product && ( $product->is_virtual() || $product->is_downloadable() ) ) {
				$has_virtual_products = true;
			} else {
				$has_physical_products = true;
			}
		}

		// If the order contains both physical and virtual products we use the default

		if ( $has_virtual_products && $has_physical_products ) {
			return $autocapture_default;
		} elseif ( $has_virtual_products ) {
			return $autocapture_virtual;
		} else {
			return $autocapture_default;
		}
	}

	/**
	 * Get language for gateway
	 *
	 * @return mixed|void
	 */
	protected function get_language() {
		$options = Pensopay_Payments_V2_Helper_Utility::get_settings();

		//Get store locale
		$lang_iso = $this->get_wp_locale();

		//Check if language should be hardcoded
		if ( array_key_exists( 'language', $options ) && is_string( $options['language'] ) ) {
			if ( $options['language'] !== 'calc' ) {
				$lang_iso = $options['language'];
			}
		}

		return apply_filters( 'pensopay_payments_language', $lang_iso );
	}

	protected function get_wp_locale() {
		$lang_iso = get_locale();

		// WordPress returns a bare 2-letter code for some languages, but the payment API
		// validates `locale` as exactly 5 characters (da_DK, en_US, nb_NO, ...) and rejects
		// the entire request with a validation error otherwise. Expand the ones we support.
		$short_locales = array(
			'fo' => 'fo_FO', // Faroese.
			'fi' => 'fi_FI', // Finnish.
		);

		if ( isset( $short_locales[ $lang_iso ] ) ) {
			$lang_iso = $short_locales[ $lang_iso ];
		}

		return $lang_iso;
	}

	/**
	 * Get order information for gateway
	 *
	 * @param $order
	 *
	 * @return array
	 */
	protected function get_order_params( $order ) {
		$options = Pensopay_Payments_V2_Helper_Utility::get_settings();

		$order_params = array(
//			'basket'   => $this->get_basket_params( $order ),
			'shipping' => $this->get_shipping_params( $order ),
		);

		$order_params['shipping_address'] = $this->get_shipping_address_params( $order );
		$order_params['billing_address']  = $this->get_billing_address_params( $order );

		return $order_params;
	}

	/**
	 * Get facilitator
	 *
	 * @param $order
	 */
	private function get_facilitator( $order ) {
		$payment_method = strtolower( version_compare( WC_VERSION, '3.0', '<' ) ? $order->payment_method : $order->get_payment_method() );

		$facilitator = apply_filters( 'pensopay_payments_facilitator_' . $payment_method, $payment_method );

		return apply_filters( 'pensopay_payments_facilitator_' . $payment_method, $payment_method );
	}

	/**
	 * Get available payment methods for facilitator
	 *
	 * @param $facilitator
	 *
	 * @return mixed|void
	 */
	private function get_methods( $facilitator ) {
		$options = Pensopay_Payments_V2_Helper_Utility::get_settings();

		$methods = $options['methods'];

		if ( $methods === 'specified' ) {
			$methods = $options['methods_specified'];
		}

		return apply_filters( 'pensopay_payments_' . $facilitator . '_methods', $methods, $facilitator );
	}

	/**
	 * Payment variables
	 */
	public static function get_variables( $order ) {
		$variables = apply_filters( 'pensopay_payments_payment_params_variables', array(
			'real_order_id' => (string) $order->get_id(),
		) );

		//Sort by key
		ksort( $variables );

		return $variables;
	}

	/**
	 * Fallback
	 *
	 * @param $payment_method
	 *
	 * @return string
	 */
	public function set_default_facilitator( $payment_method ) {
		return 'pensopay_gateway';
	}

	public function set_default_method( $methods ) {
		if ( empty( $methods ) || $methods === 'all' ) {
			return [];
//            return ['card', 'mobilepay', 'applepay', 'anyday', 'viabill', 'swish', 'klarna'];
		}

		return [ 'card' ];
	}

	/**
	 * Add icons to checkout
	 *
	 * @param $icon
	 * @param $id
	 *
	 * @return string
	 */
	public function apply_gateway_icons( $icon, $id ) {
		if ( $id === $this->id ) {
			$options = Pensopay_Payments_V2_Helper_Utility::get_settings();

			$icons = $options['icons'];

			if ( ! empty( $icons ) ) {
				foreach ( $icons as $key => $item ) {
					$icon .= $this->create_gateway_icon( $item );
				}
			}
		}

		return $icon;
	}

	/**
	 * Helper to create image tag for gateway icon
	 *
	 * @param $icon
	 *
	 * @return string
	 */
	protected function create_gateway_icon( $icon ) {
		$options   = Pensopay_Payments_V2_Helper_Utility::get_settings();
		$maxheight = isset( $options['pensopay_icons_maxheight'] ) ? $options['pensopay_icons_maxheight'] : '20px';

		if ( file_exists( plugin_dir_path( PENSOPAY_PAYMENTS_V2_PLUGIN_FILE ) . '/assets/images/cards/' . $icon . '.svg' ) ) {
			$icon_url = WC_HTTPS::force_https_url( plugin_dir_url( PENSOPAY_PAYMENTS_V2_PLUGIN_FILE ) . 'assets/images/cards/' . $icon . '.svg' );
		} else {
			$icon_url = WC_HTTPS::force_https_url( plugin_dir_url( PENSOPAY_PAYMENTS_V2_PLUGIN_FILE ) . 'assets/images/cards/' . $icon . '.png' );
		}

		$icon_url = apply_filters( 'pensopay_payments_checkout_gateway_icon_url', $icon_url, $icon );

		return sprintf( '<img src="%s" alt="%s" style="max-height:%spx"/>', $icon_url, esc_attr( $this->get_title() ), esc_attr( $maxheight ) );
	}

	public function s( $key, $default = null ) {
		if ( isset( $this->settings[ $key ] ) ) {
			return $this->settings[ $key ];
		}

		return apply_filters( 'pensopay_payments_v2_get_setting' . $key, ! is_null( $default ) ? $default : '', $this );
	}
}
