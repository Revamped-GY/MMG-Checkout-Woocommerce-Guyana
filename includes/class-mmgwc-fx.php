<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Currency conversion helper.
 *
 * MMG settles in GYD. If the store/order currency is not GYD, we can convert
 * using a free public JSON rate feed (no API key) and cache the result.
 *
 * Rates are validated against a plausibility window so a compromised or
 * misconfigured feed cannot push a near-zero or absurdly large conversion.
 */
final class MMGWC_FX {
	private const TRANSIENT_PREFIX = 'mmgwc_fx_';

	/**
	 * Plausibility bounds for 1 unit of a major currency → GYD.
	 * GYD is ~208-215 per USD at time of writing. We allow a generous window
	 * so natural volatility doesn't trigger false rejections, but still blocks
	 * obviously broken rates.
	 */
	private const MIN_RATE_PER_UNIT = 0.01;    // A fraction of a GYD per unit of foreign currency would be nonsensical.
	private const MAX_RATE_PER_UNIT = 100000.0; // 100,000 GYD per unit is far beyond any real currency.

	/**
	 * The last accepted rate per currency. New rates are compared with it, and it
	 * keeps checkout working for a few days when the feed cannot be used.
	 */
	private const LAST_GOOD_OPTION = 'mmgwc_fx_last_good';
	private const FAILED_OPTION = 'mmgwc_fx_failed';
	private const MAX_CHANGE = 0.15;
	private const COMPARE_DAYS = 30;
	private const FALLBACK_DAYS = 7;

	/**
	 * Validate that a currency code looks like ISO-4217 (3 uppercase letters).
	 */
	public static function is_valid_currency_code( string $code ): bool {
		return (bool) preg_match( '/^[A-Za-z]{3}$/', trim( $code ) );
	}

	/**
	 * Get conversion rate from a currency to GYD.
	 *
	 * @return array{rate:float,date:string,source:string,fetched_at:int,cached:bool}
	 * @throws RuntimeException When no valid rate is available.
	 */
	public static function get_rate_to_gyd( string $from_currency, bool $force_refresh = false ): array {
		$from = strtolower( trim( $from_currency ) );
		if ( $from === '' || ! self::is_valid_currency_code( $from ) ) {
			throw new RuntimeException( 'Invalid currency code' );
		}
		if ( $from === 'gyd' ) {
			return array(
				'rate'       => 1.0,
				'date'       => gmdate( 'Y-m-d' ),
				'source'     => 'local',
				'fetched_at' => time(),
				'cached'     => true,
			);
		}

		$cache_key = self::TRANSIENT_PREFIX . $from . '_gyd';
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['rate'] ) && is_numeric( $cached['rate'] ) ) {
				$cached['cached'] = true;
				return $cached;
			}
			if ( is_array( $cached ) && isset( $cached['failed'] ) ) {
				throw new RuntimeException( (string) $cached['failed'] );
			}
		}

		$ttl_hours = (int) MMGWC_Settings::get( 'fx_cache_hours', '12' );
		if ( $ttl_hours <= 0 ) {
			$ttl_hours = 12;
		}
		$ttl = $ttl_hours * HOUR_IN_SECONDS;

		$urls = array(
			'https://latest.currency-api.pages.dev/v1/currencies/' . rawurlencode( $from ) . '.json',
			'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/' . rawurlencode( $from ) . '.json',
		);

		$last_error = '';
		foreach ( $urls as $url ) {
			$res = wp_safe_remote_get(
				$url,
				array(
					'timeout'     => 10,
					'redirection' => 2,
					'headers'     => array( 'Accept' => 'application/json' ),
				)
			);

			if ( is_wp_error( $res ) ) {
				$last_error = $res->get_error_message();
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $res );
			$body = (string) wp_remote_retrieve_body( $res );
			if ( $code < 200 || $code >= 300 || $body === '' ) {
				$last_error = 'HTTP ' . $code;
				continue;
			}
			// Guard against absurdly large responses.
			if ( strlen( $body ) > 512 * 1024 ) {
				$last_error = 'Rate feed response too large';
				continue;
			}

			$data = json_decode( $body, true );
			if ( ! is_array( $data ) ) {
				$last_error = 'Invalid JSON';
				continue;
			}

			$date = isset( $data['date'] ) && is_string( $data['date'] ) ? $data['date'] : '';
			$rates = $data[ $from ] ?? null;
			if ( ! is_array( $rates ) || ! isset( $rates['gyd'] ) || ! is_numeric( $rates['gyd'] ) ) {
				$last_error = 'Rate not found';
				continue;
			}

			$rate = (float) $rates['gyd'];
			if ( ! self::is_plausible_rate( $from, $rate, $force_refresh ) ) {
				$last_error = 'The new rate is too far from the expected range';
				MMGWC_Logger::warning( 'Rejected an exchange rate that is too far from the expected range', array(
					'currency' => strtoupper( $from ),
					'rate'     => $rate,
					'feed'     => $url,
				) );
				continue;
			}

			$payload = array(
				'rate'       => $rate,
				'date'       => $date !== '' ? $date : gmdate( 'Y-m-d' ),
				'source'     => $url,
				'fetched_at' => time(),
				'cached'     => false,
			);

			set_transient( $cache_key, $payload, $ttl );
			$saved          = get_option( self::LAST_GOOD_OPTION, array() );
			$saved          = is_array( $saved ) ? $saved : array();
			$saved[ $from ] = $payload;
			update_option( self::LAST_GOOD_OPTION, $saved, false );
			self::mark_failed( $from, false );
			return $payload;
		}

		self::mark_failed( $from, true );
		$last_good = self::last_good_rate( $from );
		if ( $last_good !== null && ( time() - (int) $last_good['fetched_at'] ) <= self::FALLBACK_DAYS * DAY_IN_SECONDS ) {
			$last_good['cached'] = true;
			// Try the feed again soon, but not on every checkout.
			set_transient( $cache_key, $last_good, 15 * MINUTE_IN_SECONDS );
			return $last_good;
		}

		$message = 'Could not fetch exchange rate for ' . strtoupper( $from ) . ' to GYD. ' . $last_error;
		if ( ! $force_refresh ) {
			// The next customers get the answer at once instead of waiting for the feed. Nobody can pay, so ask again soon.
			set_transient( $cache_key, array( 'failed' => $message ), 2 * MINUTE_IN_SECONDS );
		}
		throw new RuntimeException( $message );
	}

	/** Without this, a store without customers would keep showing the warning after the feed works again. */
	public static function retry_failed( string $currency ): void {
		$failed = get_option( self::FAILED_OPTION, array() );
		if ( is_array( $failed ) && isset( $failed[ strtolower( trim( $currency ) ) ] ) ) {
			try {
				self::get_rate_to_gyd( $currency );
			} catch ( RuntimeException $exception ) {
				MMGWC_Logger::warning( 'The exchange rate could not be updated', array( 'reason' => $exception->getMessage() ) );
			}
		}
	}

	private static function mark_failed( string $from, bool $failed ): void {
		$list = get_option( self::FAILED_OPTION, array() );
		$list = is_array( $list ) ? $list : array();
		if ( $failed === isset( $list[ $from ] ) ) {
			return;
		}
		if ( $failed ) {
			$list[ $from ] = time();
		} else {
			unset( $list[ $from ] );
		}
		update_option( self::FAILED_OPTION, $list, false );
	}

	/**
	 * What the store must know while the last try to update the rate failed: that MMG uses an old rate, or that
	 * customers cannot pay. A rate of less than a day old is not reported, because a short fault passes by itself.
	 *
	 * @return array{blocked:bool,text:string}|null
	 */
	public static function problem( string $currency ): ?array {
		$from = strtolower( trim( $currency ) );
		$failed = get_option( self::FAILED_OPTION, array() );
		if ( $from === 'gyd' || ! is_array( $failed ) || ! isset( $failed[ $from ] ) ) {
			return null;
		}
		$advice = ' Open Diagnostics and press "Refresh exchange rate". That also accepts a rate that moved more than 15%.';
		$last = self::last_good_rate( $from );
		$until = $last === null ? 0 : (int) $last['fetched_at'] + self::FALLBACK_DAYS * DAY_IN_SECONDS;
		if ( $until < time() ) {
			return array( 'blocked' => true, 'text' => 'There is no recent exchange rate for ' . strtoupper( $from ) . '.' . $advice );
		}
		if ( time() - (int) $last['fetched_at'] < DAY_IN_SECONDS ) {
			return null;
		}
		return array(
			'blocked' => false,
			'text'    => sprintf( 'The exchange rate for %1$s could not be updated since %2$s. Customers can pay with MMG until %3$s.', strtoupper( $from ), wp_date( 'j M Y', (int) $last['fetched_at'] ), wp_date( 'j M Y, g:i a', $until ) ) . $advice,
		);
	}

	private static function last_good_rate( string $from ): ?array {
		$saved = get_option( self::LAST_GOOD_OPTION, array() );
		$last  = is_array( $saved ) ? ( $saved[ $from ] ?? null ) : null;
		return is_array( $last ) && isset( $last['rate'], $last['fetched_at'] ) && is_numeric( $last['rate'] ) && (float) $last['rate'] > 0 ? $last : null;
	}

	/**
	 * A store administrator can accept a large move with "Refresh rate". The fixed
	 * limits always apply.
	 */
	private static function is_plausible_rate( string $from, float $rate, bool $accept_large_move ): bool {
		if ( $rate < self::MIN_RATE_PER_UNIT || $rate > self::MAX_RATE_PER_UNIT ) {
			return false;
		}
		if ( $from === 'usd' ) {
			/** Filter the accepted range of GYD for one US dollar. */
			$range = (array) apply_filters( 'mmgwc_fx_usd_range', array( 150.0, 300.0 ) );
			if ( count( $range ) === 2 && ( $rate < (float) reset( $range ) || $rate > (float) end( $range ) ) ) {
				return false;
			}
		}
		$last = self::last_good_rate( $from );
		if ( $accept_large_move || $last === null || ( time() - (int) $last['fetched_at'] ) > self::COMPARE_DAYS * DAY_IN_SECONDS ) {
			return true;
		}
		return abs( $rate - (float) $last['rate'] ) <= self::MAX_CHANGE * (float) $last['rate'];
	}

	/**
	 * Convert amount to GYD and round to nearest increment.
	 *
	 * @return array{raw:float,rounded:float,delta:float}
	 */
	public static function convert_and_round_to_gyd( float $amount, float $rate, int $round_to = 100 ): array {
		$raw = $amount * $rate;
		if ( $round_to <= 0 ) {
			$round_to = 100;
		}
		$rounded = round( $raw / $round_to ) * $round_to;
		$delta   = $rounded - $raw;
		return array(
			'raw'     => $raw,
			'rounded' => $rounded,
			'delta'   => $delta,
		);
	}
}
