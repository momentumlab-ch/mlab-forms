<?php
/**
 * Limit für Mails an Adressen, die Besucher eingeben.
 *
 * @package MLab_Forms
 */

namespace MLab_Forms\Mail;

use MLab_Forms\Submission\HourlyCounter;

defined( 'ABSPATH' ) || exit;

/**
 * Wer ein Formular mit Bestätigungsmail ausfüllt, kann eine fremde Adresse eintragen. Damit
 * niemand so mit Mails überflutet wird, erhält jede eingegebene Adresse nur wenige pro Stunde.
 */
final class VisitorLimit {

	private const PER_HOUR = 3;

	/**
	 * Entfernt Adressen über dem Limit und zählt die übrigen.
	 *
	 * @param list<string> $to    Alle Empfänger.
	 * @param list<string> $fixed Im Formular fest eingetragene Empfänger, nie begrenzt.
	 * @return list<string>
	 */
	public static function filter( array $to, array $fixed ): array {
		/**
		 * Höchstzahl Mails pro Stunde an eine vom Besucher eingegebene Adresse. 0 schaltet das Limit aus.
		 *
		 * @param int $limit Standard 3.
		 */
		$limit = (int) apply_filters( 'mlab_forms_visitor_mail_limit', self::PER_HOUR );
		if ( $limit < 1 ) {
			return $to;
		}

		$allowed = array();
		foreach ( $to as $email ) {
			if ( ! in_array( $email, $fixed, true ) ) {
				$key = 'mlab_forms_vm_' . substr( hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'auth' ) ), 0, 40 );
				if ( HourlyCounter::hits( $key ) >= $limit ) {
					continue;
				}
				HourlyCounter::hit( $key );
			}
			$allowed[] = $email;
		}

		return $allowed;
	}
}
