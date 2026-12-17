<?php
/**
 * Private host authentication for signed peer requests.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exchange WP Engine's host cookie without exposing it to dashboard or transfer data.
 */
final class CSM_Host_Auth {
	/**
	 * Validate the single cookie value returned by the host API.
	 *
	 * @param mixed $value Host cookie value, never a complete Cookie header.
	 * @return bool Whether the value is bounded and cannot inject additional cookies or headers.
	 */
	private static function valid( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9._~-]{16,512}$/D', $value );
	}

	/**
	 * Return host authentication only inside an authenticated HTTPS write-capable RPC.
	 *
	 * @param bool $requested Whether the controller explicitly opted into private host authentication.
	 * @return array Private protocol metadata; ordinary manifests never call this method.
	 */
	public static function discovery( bool $requested = false ): array {
		if ( ! $requested || empty( $GLOBALS['_csm_credential']['write'] ) || ! is_ssl() || ! is_callable( array( 'WpeCommon', 'get_wpe_auth_cookie_value' ) ) ) {
			return array(); }
		try {
			$value = WpeCommon::get_wpe_auth_cookie_value();
		} catch ( Throwable $error ) {
			// Host API failure must not expose its exception or turn a read-only handshake into a fatal.
			return array();
		}
		if ( ! self::valid( $value ) ) {
			return array(); }
		CSM_Log::secret( $value );
		return array(
			'platform_auth' => array(
				'provider' => 'wpengine',
				'cookie'   => $value,
			),
		);
	}

	/**
	 * Bind private storage to the exact HTTPS installation and connection credential.
	 *
	 * @param array $peer Private peer URL and HMAC key.
	 * @return string Private option name, or empty for insecure transports.
	 */
	private static function key( array $peer ): string {
		$url = CSM_Transport::url( $peer['url'] );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return ''; }
		return '_csm_host_auth_' . substr( hash( 'sha256', $url . "\n" . $peer['key'] ), 0, 32 );
	}

	/**
	 * Consume private handshake metadata before a response reaches UI, jobs or diagnostics.
	 *
	 * @param array  $peer Private peer URL and HMAC key.
	 * @param string $action Successfully completed peer action.
	 * @param array  &$data Decoded response, stripped of host authentication even on unrelated actions.
	 */
	public static function consume( array $peer, string $action, array &$data ): void {
		$auth = $data['platform_auth'] ?? null;
		unset( $data['platform_auth'] );
		if ( ! in_array( $action, array( 'manifest', 'version' ), true ) ) {
			return; }
		$key = self::key( $peer );
		if ( '' === $key ) {
			return; }
		if ( ! is_array( $auth ) || ( $auth['provider'] ?? '' ) !== 'wpengine' || ! self::valid( $auth['cookie'] ?? null ) ) {
			// A fresh handshake also clears a cookie withdrawn by the host or connection scope.
			if ( get_option( $key ) ) {
				delete_option( $key ); }
			return;
		}
		CSM_Log::secret( $auth['cookie'] );
		update_option(
			$key,
			array(
				'cookie'  => $auth['cookie'],
				'expires' => time() + 300,
			),
			false
		);
	}

	/**
	 * Refresh a previously discovered host credential before sending further work.
	 *
	 * @param array $peer Private peer URL and HMAC key.
	 * @return bool Whether a fresh signed version handshake is needed.
	 */
	public static function refresh_needed( array $peer ): bool {
		$key  = self::key( $peer );
		$auth = '' !== $key ? get_option( $key, array() ) : array();
		return self::valid( $auth['cookie'] ?? null ) && ( $auth['expires'] ?? 0 ) <= time();
	}

	/**
	 * Supply one private cookie to native cURL; redirects remain disabled by the transport.
	 *
	 * @param array $peer Private peer URL and HMAC key.
	 * @return array Native cURL cookie option, or empty for other peers and expired credentials.
	 */
	public static function options( array $peer ): array {
		$key  = self::key( $peer );
		$auth = '' !== $key ? get_option( $key, array() ) : array();
		if ( ! self::valid( $auth['cookie'] ?? null ) || ( $auth['expires'] ?? 0 ) <= time() ) {
			return array(); }
		CSM_Log::secret( $auth['cookie'] );
		return array( CURLOPT_COOKIE => 'wpe-auth=' . $auth['cookie'] );
	}
}
