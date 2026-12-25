<?php
/**
 * Zähler pro Stunde.
 *
 * @package MLab_Forms
 */

namespace MLab_Forms\Submission;

defined( 'ABSPATH' ) || exit;

/**
 * Gemeinsamer Zähler für das Limit pro Absender und das Limit der Bestätigungsmails.
 * Schlüssel sind immer Hashes: weder IP noch E-Mail-Adresse stehen lesbar in der Datenbank.
 */
final class HourlyCounter {

	/**
	 * Zählerstand.
	 *
	 * @param string $key Schlüssel, höchstens 172 Zeichen.
	 */
	public static function hits( string $key ): int {
		return (int) get_transient( $key );
	}

	/**
	 * Zählt eins dazu.
	 *
	 * @param string $key Schlüssel.
	 */
	public static function hit( string $key ): void {
		set_transient( $key, self::hits( $key ) + 1, HOUR_IN_SECONDS );
	}
}
