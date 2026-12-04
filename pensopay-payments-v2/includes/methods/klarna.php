<?php

defined( 'ABSPATH' ) || exit;

class Pensopay_Payments_V2_Methods_Klarna extends Pensopay_Payments_V2_Methods_Abstract {
	public function __construct() {
		$this->id = 'pensopay_gateway_klarna';

		$this->supports = array(
			'products',
			'refunds'
		);

		$this->method_title = __( 'Klarna', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN );

		$this->init_form_fields();
		$this->init_settings();
		$this->init_hooks();

		$this->title              = $this->get_option( 'title' );
		$this->description        = $this->get_option( 'description' );
		$this->method_description = __( 'Accept Klarna payments through pensopay', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN );

		add_filter( 'pensopay_payments_facilitator_' . $this->id, array( $this, 'set_facilitator' ) );
		add_filter( 'pensopay_payments_' . $this->id . '_methods', array( $this, 'set_method' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'should_disable_gateway' ) );
	}

	public function init_form_fields() {
		$this->form_fields = apply_filters(
			'pensopay_payments_klarna_settings',
			array(
				'enabled'     => array(
					'title'   => __( 'Enable/Disable', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'label'   => __( 'Enable Klarna', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'type'    => 'checkbox',
					'default' => 'no',
				),
				'title'       => array(
					'title'       => __( 'Title', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'type'        => 'text',
					'description' => __( 'This controls the title which the user sees during checkout.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'default'     => __( 'Klarna', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'desc_tip'    => true,
				),
				'description' => array(
					'title'       => __( 'Description', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'type'        => 'text',
					'description' => __( 'This controls the description which the user sees during checkout.', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'default'     => __( 'Pay with Klarna', Pensopay_Payments_V2_Gateway::TEXT_DOMAIN ),
					'desc_tip'    => true,
				)
			)
		);
	}

	/**
	 * Set facilitator
	 *
	 * @param $payment_method
	 *
	 * @return string
	 */
	public function set_facilitator( $payment_method ) {
		return $this->id;
	}

	/**
	 * Set payment method
	 *
	 * @return array
	 */
	public function set_method() {
		$account_methods = Pensopay_Api::get_account_methods();

		if ( is_array( $account_methods ) ) {
			// Direct Klarna (merchant's own agreement) takes precedence over Klarna via Stripe.
			if ( in_array( 'klarna', $account_methods, true ) ) {
				return array( 'klarna' );
			}
			if ( in_array( 'stripe_klarna', $account_methods, true ) ) {
				return array( 'stripe_klarna' );
			}
		}

		// No cached account methods yet: keep the legacy Stripe routing so existing merchants are unaffected.
		return array( 'stripe_klarna' );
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
			$icon = $this->create_gateway_icon( 'klarna-payments' );
		}

		return $icon;
	}


	/**
	 * Determine if gateway should be disabled
	 *
	 * @param $gateways
	 *
	 * @return array
	 */
	public function should_disable_gateway( $gateways ) {
		if ( isset( $gateways[ $this->id ] ) && self::is_checkout_context() && WC()->cart ) {
			$currency        = strtoupper( get_woocommerce_currency() );
			$billing_country = WC()->customer ? strtoupper( (string) WC()->customer->get_billing_country() ) : '';

			if ( ! self::is_market_supported( $this->set_method()[0], $currency, $billing_country ) ) {
				unset( $gateways[ $this->id ] );
				return $gateways;
			}

			if ( Pensopay_Payments_V2_Helpers_Subscription::cart_has_subscription() ) {
				unset( $gateways[ $this->id ] );
				return $gateways;
			}
		}

		return $gateways;
	}

	/**
	 * Whether the given Klarna integration accepts this store currency and billing country.
	 *
	 * @param string $method          'klarna' (direct) or 'stripe_klarna'.
	 * @param string $currency        ISO 4217 store currency.
	 * @param string $billing_country ISO 3166-1 alpha-2 billing country.
	 *
	 * @return bool
	 */
	public static function is_market_supported( $method, $currency, $billing_country ) {
		if ( 'klarna' === $method ) {
			// Direct Klarna only accepts each country's local currency.
			return isset( self::DIRECT_MARKETS[ $billing_country ] )
				&& self::DIRECT_MARKETS[ $billing_country ] === $currency;
		}

		return in_array( $currency, self::STRIPE_CURRENCIES, true )
			&& in_array( $billing_country, self::STRIPE_COUNTRIES, true );
	}

	/**
	 * Direct Klarna markets: billing country => required currency.
	 *
	 * @see https://docs.klarna.com/payments/web-payments/before-you-start/data-requirements/puchase-countries-currencies-locales/
	 */
	const DIRECT_MARKETS = array(
		'AU' => 'AUD',
		'AT' => 'EUR',
		'BE' => 'EUR',
		'CA' => 'CAD',
		'CZ' => 'CZK',
		'DK' => 'DKK',
		'FI' => 'EUR',
		'FR' => 'EUR',
		'DE' => 'EUR',
		'GR' => 'EUR',
		'HU' => 'HUF',
		'IE' => 'EUR',
		'IT' => 'EUR',
		'MX' => 'MXN',
		'NL' => 'EUR',
		'NZ' => 'NZD',
		'NO' => 'NOK',
		'PL' => 'PLN',
		'PT' => 'EUR',
		'RO' => 'RON',
		'SK' => 'EUR',
		'ES' => 'EUR',
		'SE' => 'SEK',
		'CH' => 'CHF',
		'GB' => 'GBP',
		'US' => 'USD',
	);

	/**
	 * Klarna via Stripe: supported store currencies.
	 */
	const STRIPE_CURRENCIES = array(
		'AUD',
		'CAD',
		'CHF',
		'CZK',
		'DKK',
		'EUR',
		'GBP',
		'NOK',
		'NZD',
		'PLN',
		'RON',
		'SEK',
		'USD',
	);

	/**
	 * Klarna via Stripe: supported billing countries.
	 */
	const STRIPE_COUNTRIES = array(
		'AU',
		'AT',
		'BE',
		'CA',
		'CZ',
		'DK',
		'FI',
		'FR',
		'GR',
		'DE',
		'IE',
		'IT',
		'NL',
		'NZ',
		'NO',
		'PL',
		'PT',
		'RO',
		'ES',
		'SE',
		'CH',
		'GB',
		'US',
	);
}
