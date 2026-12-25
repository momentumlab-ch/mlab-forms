<?php
/**
 * Gehashte IP-Adressen.
 *
 * @package MLab_Forms
 */

namespace MLab_Forms\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * IP-Adressen werden nie im Klartext gespeichert, sondern nur als HMAC mit dem Salt der Website.
 */
final class IpHasher {

	/**
	 * IP-Adresse der Anfrage.
	 *
	 * Standard ist REMOTE_ADDR, weil Proxy-Header gefälscht werden können. Cloudflare wird erkannt;
	 * für andere Proxys lässt sich die echte Adresse über den Filter «mlab_forms_client_ip» liefern.
	 */
	public static function client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$header = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : '';
		$ip     = Cloudflare::visitor_ip( $remote, $header );

		/**
		 * IP-Adresse des Absenders.
		 *
		 * @param string $ip IP aus REMOTE_ADDR, hinter Cloudflare die des Besuchers.
		 */
		return (string) apply_filters( 'mlab_forms_client_ip', $ip );
	}

	/**
	 * HMAC der IP-Adresse. Bei IPv6 zählt das /64-Netz: ein Anschluss hat Milliarden Adressen
	 * und könnte das Limit pro Absender sonst beliebig umgehen.
	 *
	 * @param string $ip IP-Adresse.
	 */
	public static function hash( string $ip ): string {
		return '' === $ip ? '' : hash_hmac( 'sha256', self::network( $ip ), wp_salt( 'auth' ) . 'mlab-forms' );
	}

	/**
	 * IPv6 auf das /64-Netz gekürzt; IPv4 (auch in IPv6-Schreibweise) unverändert.
	 *
	 * @param string $ip IP-Adresse.
	 */
	private static function network( string $ip ): string {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) || str_contains( $ip, '.' ) ) {
			return $ip;
		}

		return bin2hex( substr( (string) inet_pton( $ip ), 0, 8 ) );
	}
}
