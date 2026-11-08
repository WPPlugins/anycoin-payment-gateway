<?php
/**
 * Shared security checks for payment access and remote requests.
 *
 * @package AnyCoin_Payment_Gateway
 */

defined( 'ABSPATH' ) || exit;

final class AnyCoin_Security {

	/** Authorize staff, the actual customer, or a holder of the order's secret key. */
	public static function can_access_order( $order, $order_key = '' ) {
		if ( ! $order || 'anycoin_payment' !== $order->get_payment_method() ) {
			return false;
		}
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 && (int) $order->get_customer_id() === (int) $user_id ) {
			return true;
		}
		$expected_key = (string) $order->get_order_key();
		return is_string( $order_key ) && '' !== $order_key && '' !== $expected_key
			&& hash_equals( $expected_key, $order_key );
	}

	/** Read a scalar request value without accepting PHP array parameters. */
	public static function request_string( array $request, $key ) {
		return isset( $request[ $key ] ) && is_string( $request[ $key ] )
			? sanitize_text_field( wp_unslash( $request[ $key ] ) ) : '';
	}

	/** Require an HTTPS endpoint without embedded credentials or URL parameters. */
	public static function is_https_endpoint( $url ) {
		return self::is_endpoint( $url, [ 'https' ] );
	}

	/** Validate a configured node; plaintext HTTP requires explicit opt-in. */
	public static function is_node_endpoint( $url, $allow_http = false ) {
		if ( ! self::is_endpoint( $url, true === $allow_http ? [ 'https', 'http' ] : [ 'https' ] ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! preg_match( '~/json_rpc\z~', $parts['path'] ?? '' ) ) {
			return false;
		}
		// Do not treat literal metadata, multicast or reserved IPs as node hosts.
		if ( filter_var( $parts['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
			&& ! self::is_private_node_host( $parts['host'] )
			&& ! filter_var( $parts['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		return true;
	}

	/** Validate endpoint syntax without fetching or resolving it. */
	private static function is_endpoint( $url, array $schemes ) {
		if ( ! is_string( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && in_array( strtolower( $parts['scheme'] ?? '' ), $schemes, true )
			&& ! empty( $parts['host'] )
			&& ( ! isset( $parts['port'] ) || ( $parts['port'] > 0 && $parts['port'] <= 65535 ) )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& ! isset( $parts['query'] ) && ! isset( $parts['fragment'] );
	}

	/** Allow only the configured node's RPC and height endpoints, including its port. */
	public static function node_request( $endpoint, array $args = [], $allow_http = false, $path = 'json_rpc' ) {
		if ( ! self::is_node_endpoint( $endpoint, $allow_http ) || ! in_array( $path, [ 'json_rpc', 'getheight' ], true ) ) {
			return new WP_Error( 'invalid_node_endpoint', 'Configure a trusted node URL ending in /json_rpc. HTTP nodes require Allow HTTP node in gateway settings.' );
		}
		$url   = substr( $endpoint, 0, -strlen( 'json_rpc' ) ) . $path;
		$parts = wp_parse_url( $url );
		$port  = $parts['port'] ?? ( 'https' === strtolower( $parts['scheme'] ) ? 443 : 80 );

		// WordPress normally rejects private hosts and nonstandard ports. These
		// exceptions apply to this exact administrator-configured URL only, and
		// are removed even if the transport throws. Redirects remain disabled.
		$allow_host = static function ( $external, $host, $requested_url ) use ( $url ) {
			return $requested_url === $url && self::is_private_node_host( $host ) ? true : $external;
		};
		$allow_port = static function ( $ports, $host, $requested_url ) use ( $url, $port ) {
			if ( $requested_url === $url && is_array( $ports ) && ! in_array( $port, $ports, true ) ) {
				$ports[] = $port;
			}
			return $ports;
		};
		add_filter( 'http_request_host_is_external', $allow_host, 10, 3 );
		add_filter( 'http_allowed_safe_ports', $allow_port, 10, 3 );
		try {
			return self::perform_request( $url, $args );
		} finally {
			remove_filter( 'http_request_host_is_external', $allow_host, 10 );
			remove_filter( 'http_allowed_safe_ports', $allow_port, 10 );
		}
	}

	/** Recognize loopback, private LAN and shared VPN IPv4 addresses, not link-local metadata. */
	private static function is_private_node_host( $host ) {
		$ip = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? $host : gethostbyname( $host );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return false;
		}
		$parts = array_map( 'intval', explode( '.', $ip ) );
		return 127 === $parts[0] || 10 === $parts[0]
			|| ( 172 === $parts[0] && $parts[1] >= 16 && $parts[1] <= 31 )
			|| ( 192 === $parts[0] && 168 === $parts[1] )
			|| ( 100 === $parts[0] && $parts[1] >= 64 && $parts[1] <= 127 );
	}

	/** Use WordPress SSRF protection, verified TLS, and no credential forwarding. */
	public static function remote_request( $url, array $args = [] ) {
		// Fixed price feeds may have a query; configured endpoints are checked separately.
		$parts = is_string( $url ) ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return new WP_Error( 'insecure_endpoint', 'Configure a trusted HTTPS API endpoint with a valid certificate.' );
		}
		return self::perform_request( $url, $args );
	}

	/** Common transport protections for both HTTPS services and the configured node. */
	private static function perform_request( $url, array $args ) {
		$args['sslverify']           = true;
		$args['redirection']         = 0;
		$args['reject_unsafe_urls']  = true;
		$args['limit_response_size'] = 2 * 1024 * 1024;
		try {
			$response = wp_safe_remote_request( $url, $args );
		} catch ( Exception $error ) {
			return new WP_Error( 'api_connection_failed', 'API connection failed.' );
		}
		if ( is_wp_error( $response ) ) {
			// Transport errors can contain request details. Never propagate credentials.
			return new WP_Error( 'api_connection_failed', 'API connection failed.' );
		}
		return $response;
	}

	/** A mempool or unknown transaction has no confirmations. */
	public static function confirmations( $block_height, $chain_height ) {
		if ( ! is_numeric( $block_height ) || ! is_numeric( $chain_height ) ) {
			return 0;
		}
		$block_height = (int) $block_height;
		$chain_height = (int) $chain_height;
		return $block_height > 0 && $chain_height >= $block_height
			? $chain_height - $block_height : 0;
	}

	/** Preserve the configured 2% tolerance, but never accept missing/invalid amounts. */
	public static function amount_matches( $received, $expected ) {
		return is_numeric( $received ) && is_numeric( $expected )
			&& is_finite( (float) $received ) && is_finite( (float) $expected )
			&& $received > 0 && $expected > 0
			&& abs( $received - $expected ) <= $expected * 0.02;
	}
}
