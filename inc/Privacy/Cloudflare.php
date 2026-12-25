<?php
/**
 * Echte Besucher-Adresse hinter Cloudflare.
 *
 * @package MLab_Forms
 */

namespace MLab_Forms\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Der Header CF-Connecting-IP lässt sich fälschen. Er zählt deshalb nur, wenn die Verbindung
 * selbst aus dem Netz von Cloudflare kommt. Ohne diese Prüfung teilen sich hinter Cloudflare
 * viele Besucher eine Adresse und damit auch das Limit pro Stunde.
 */
final class Cloudflare {

	/**
	 * Netze von Cloudflare, veröffentlicht unter https://www.cloudflare.com/ips/.
	 */
	private const NETWORKS = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Adresse des Besuchers: der Header, wenn die Anfrage von Cloudflare kommt, sonst die Adresse der Verbindung.
	 *
	 * @param string $remote Adresse der Verbindung (REMOTE_ADDR).
	 * @param string $header Wert von CF-Connecting-IP.
	 */
	public static function visitor_ip( string $remote, string $header ): string {
		return false !== filter_var( $header, FILTER_VALIDATE_IP ) && self::is_edge( $remote ) ? $header : $remote;
	}

	/**
	 * Gehört die Adresse zum Netz von Cloudflare?
	 *
	 * @param string $ip IP-Adresse.
	 */
	private static function is_edge( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		foreach ( self::NETWORKS as $network ) {
			[ $base, $bits ] = explode( '/', $network );
			if ( str_contains( $base, ':' ) === str_contains( $ip, ':' ) && self::prefix( $ip, (int) $bits ) === self::prefix( $base, (int) $bits ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Die ersten Bits einer gültigen Adresse als Folge von 0 und 1.
	 *
	 * @param string $ip   IP-Adresse.
	 * @param int    $bits Anzahl Bits.
	 */
	private static function prefix( string $ip, int $bits ): string {
		$binary = '';
		foreach ( str_split( (string) inet_pton( $ip ) ) as $byte ) {
			$binary .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}

		return substr( $binary, 0, $bits );
	}
}
