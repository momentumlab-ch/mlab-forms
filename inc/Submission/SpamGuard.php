<?php
/**
 * Spam-Schutz: eingebaute Prüfungen und optionale Dienste.
 *
 * @package MLab_Forms
 */

namespace MLab_Forms\Submission;

use MLab_Forms\Forms\Form;
use MLab_Forms\Settings;
use MLab_Forms\Spam\Akismet;
use MLab_Forms\Spam\Captcha;
use MLab_Forms\Spam\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Honeypot, Zeitfalle und Rate-Limit pro gehashter IP, dazu optional ein Captcha-Dienst
 * und Akismet.
 *
 * Die Dienste werden erst nach der Feldprüfung gefragt (check_services): ein Captcha-Token
 * gilt nur einmal und soll bei Tippfehlern nicht verbraucht sein.
 *
 * Die Zeitfalle nutzt ein signiertes Zeitstempel-Token statt eines Nonce. Es funktioniert
 * auch mit Seiten-Cache: ein altes Token ist nur «älter», also nie zu schnell. Damit ein Bot
 * ein einmal erhaltenes Token nicht endlos wiederverwenden kann, gilt es höchstens 7 Tage
 * (Filter «mlab_forms_token_max_age»). Das ist bewusst grosszügig: Seiten-Caches erneuern
 * ihr HTML in der Regel viel früher. Bei einem älteren oder nach einem Wechsel der Salts ungültigen
 * Token gibt es keine stille Erfolgsmeldung, sonst gingen echte Anfragen von gecachten Seiten
 * verloren: die Antwort enthält ein neues Token, form.js sendet damit einmal nochmals.
 *
 * Absendungen, die ein Dienst (Captcha, Akismet) ablehnt oder nicht prüfen kann, zählen im
 * Rate-Limit mit. So löst ein Bot mit einem wiederverwendeten Token nicht beliebig viele
 * Dienst-Aufrufe aus.
 */
final class SpamGuard {

	public const HONEYPOT_FIELD = 'mlab_hp';
	public const TOKEN_FIELD    = 'mlab_ts';

	public const OK           = 'ok';
	public const SPAM         = 'spam';
	public const EXPIRED      = 'expired';
	public const RATE_LIMITED = 'rate_limited';
	public const BLOCKED      = 'blocked';
	public const UNAVAILABLE  = 'unavailable';

	/**
	 * Signiertes Token mit dem aktuellen Zeitpunkt.
	 *
	 * @param int      $form_id Formular.
	 * @param int|null $time    Zeitpunkt, Standard jetzt.
	 */
	public static function token( int $form_id, ?int $time = null ): string {
		$time ??= time();

		return $time . ':' . self::sign( $form_id, $time );
	}

	/**
	 * Prüft eine Absendung.
	 *
	 * @param Form                 $form    Formular.
	 * @param array<string, mixed> $request Rohdaten (Honeypot und Token).
	 * @param string               $ip_hash Gehashte IP.
	 * @return string OK, SPAM, RATE_LIMITED oder EXPIRED.
	 */
	public static function check( Form $form, array $request, string $ip_hash ): string {
		$spam  = (array) $form->setting( 'spam' );
		$token = is_string( $request[ self::TOKEN_FIELD ] ?? null ) ? $request[ self::TOKEN_FIELD ] : '';
		$token = self::token_verdict( $form->id, $token, self::min_seconds( $form ) );

		if ( ! empty( $spam['honeypot'] ) && ! empty( $request[ self::HONEYPOT_FIELD ] ) ) {
			return self::SPAM;
		}
		if ( self::SPAM === $token ) {
			return self::SPAM;
		}
		if ( self::rate_limited( $ip_hash ) ) {
			return self::RATE_LIMITED;
		}

		return $token;
	}

	/**
	 * Neues Token als Ersatz für ein abgelaufenes. Die Mindestzeit gilt als erfüllt: das Formular war schon offen.
	 *
	 * @param Form $form Formular.
	 */
	public static function renewed_token( Form $form ): string {
		return self::token( $form->id, time() - self::min_seconds( $form ) );
	}

	/**
	 * Der Captcha-Anbieter dieses Formulars: höchstens einer, und nur mit hinterlegten Schlüsseln.
	 *
	 * @param Form $form Formular.
	 * @return string turnstile, recaptcha, hcaptcha oder leer.
	 */
	public static function provider( Form $form ): string {
		$provider = Services::normalize( ( (array) $form->setting( 'spam' ) )['provider'] ?? '' );

		return '' !== $provider && Services::configured( $provider ) ? $provider : '';
	}

	/**
	 * Fragt die eingeschalteten Dienste (Captcha, Akismet) nach einer geprüften Absendung.
	 *
	 * @param Form                 $form    Formular.
	 * @param array<string, mixed> $request Rohdaten (Token des Anbieters).
	 * @param array<string, mixed> $values  Bereinigte Werte.
	 * @param string               $ip_hash Gehashte IP; eine Ablehnung zählt im Rate-Limit mit.
	 * @return string OK, BLOCKED oder UNAVAILABLE (Dienst nicht erreichbar: nie durchlassen).
	 */
	public static function check_services( Form $form, array $request, array $values, string $ip_hash = '' ): string {
		$verdict = self::ask_services( $form, $request, $values );
		if ( self::OK !== $verdict ) {
			self::count( $ip_hash );
		}

		return $verdict;
	}

	/**
	 * Fragt Captcha und Akismet der Reihe nach.
	 *
	 * @param Form                 $form    Formular.
	 * @param array<string, mixed> $request Rohdaten (Token des Anbieters).
	 * @param array<string, mixed> $values  Bereinigte Werte.
	 */
	private static function ask_services( Form $form, array $request, array $values ): string {
		$provider = self::provider( $form );
		if ( '' !== $provider ) {
			$field   = Services::captchas()[ $provider ]['field'];
			$verdict = Captcha::verify( $provider, is_string( $request[ $field ] ?? null ) ? $request[ $field ] : '' );
			if ( Captcha::VALID !== $verdict ) {
				return Captcha::UNAVAILABLE === $verdict ? self::UNAVAILABLE : self::BLOCKED;
			}
		}

		return self::akismet_enabled( $form ) ? self::check_akismet( $form, $request, $values ) : self::OK;
	}

	/**
	 * Zählt eine angenommene Absendung für das Rate-Limit.
	 *
	 * @param string $ip_hash Gehashte IP.
	 */
	public static function count( string $ip_hash ): void {
		if ( '' === $ip_hash || self::limit() < 1 ) {
			return;
		}

		HourlyCounter::hit( self::rate_key( $ip_hash ) );
	}

	/**
	 * Ist Akismet für das Formular eingeschaltet und ein Schlüssel vorhanden?
	 *
	 * @param Form $form Formular.
	 */
	private static function akismet_enabled( Form $form ): bool {
		return ! empty( ( (array) $form->setting( 'spam' ) )['akismet'] ) && '' !== Services::akismet_key();
	}

	/**
	 * Befragt Akismet.
	 *
	 * @param Form                 $form    Formular.
	 * @param array<string, mixed> $request Rohdaten.
	 * @param array<string, mixed> $values  Bereinigte Werte.
	 */
	private static function check_akismet( Form $form, array $request, array $values ): string {
		$verdict = Akismet::check( $form, $values, $request );
		if ( Akismet::UNAVAILABLE === $verdict ) {
			return self::UNAVAILABLE;
		}

		return Akismet::SPAM === $verdict ? self::BLOCKED : self::OK;
	}

	/**
	 * Ist das Token echt, alt genug und nicht zu alt?
	 *
	 * @param int    $form_id     Formular.
	 * @param string $token       Token aus der Anfrage.
	 * @param int    $min_seconds Mindestzeit.
	 */
	public static function token_ok( int $form_id, string $token, int $min_seconds ): bool {
		return self::OK === self::token_verdict( $form_id, $token, $min_seconds );
	}

	/**
	 * Urteil über das Token: SPAM ohne brauchbares Token oder wenn zu schnell gesendet wurde,
	 * EXPIRED, wenn es zu alt oder mit früheren Salts signiert ist, sonst OK.
	 *
	 * @param int    $form_id     Formular.
	 * @param string $token       Token aus der Anfrage.
	 * @param int    $min_seconds Mindestzeit.
	 */
	private static function token_verdict( int $form_id, string $token, int $min_seconds ): string {
		if ( ! preg_match( '/^\d{10}:[a-f0-9]{64}$/D', $token ) ) {
			return self::SPAM;
		}

		[ $time, $signature ] = explode( ':', $token );
		$age                  = time() - (int) $time;
		if ( $age > self::max_age() || ! hash_equals( self::sign( $form_id, (int) $time ), $signature ) ) {
			return self::EXPIRED;
		}

		return $age >= $min_seconds ? self::OK : self::SPAM;
	}

	/**
	 * Mindestzeit zum Ausfüllen in Sekunden.
	 *
	 * @param Form $form Formular.
	 */
	private static function min_seconds( Form $form ): int {
		return (int) ( ( (array) $form->setting( 'spam' ) )['min_seconds'] ?? 0 );
	}

	/**
	 * Höchstalter eines Tokens in Sekunden (Standard 7 Tage).
	 */
	private static function max_age(): int {
		/**
		 * Höchstalter des Zeitfallen-Tokens in Sekunden. Ältere Token werden durch ein neues ersetzt.
		 * Bei sehr lange gecachten Seiten kann der Wert erhöht werden.
		 *
		 * @param int $seconds Standard 604800 (7 Tage).
		 */
		return max( 1, (int) apply_filters( 'mlab_forms_token_max_age', WEEK_IN_SECONDS ) );
	}

	/**
	 * Wurde das Limit erreicht?
	 *
	 * @param string $ip_hash Gehashte IP.
	 */
	private static function rate_limited( string $ip_hash ): bool {
		$limit = self::limit();

		return '' !== $ip_hash && $limit > 0 && HourlyCounter::hits( self::rate_key( $ip_hash ) ) >= $limit;
	}

	/**
	 * Erlaubte Absendungen pro Stunde, 0 für unbegrenzt.
	 */
	private static function limit(): int {
		return (int) Settings::get( 'spam_rate_limit' );
	}

	/**
	 * Transient-Schlüssel (max. 172 Zeichen).
	 *
	 * @param string $ip_hash Gehashte IP.
	 */
	private static function rate_key( string $ip_hash ): string {
		return 'mlab_forms_rl_' . substr( $ip_hash, 0, 40 );
	}

	/**
	 * HMAC über Formular und Zeit.
	 *
	 * @param int $form_id Formular.
	 * @param int $time    Zeitpunkt.
	 */
	private static function sign( int $form_id, int $time ): string {
		return hash_hmac( 'sha256', $form_id . '|' . $time, wp_salt( 'nonce' ) );
	}
}
