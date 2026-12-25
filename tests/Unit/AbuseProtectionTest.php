<?php
/**
 * Tests gegen Missbrauch: gefälschte Absender-IP, Mail-Flut an Dritte, übergrosse Eingaben, abgelaufene Tokens.
 *
 * @package MLab_Forms
 */

namespace MLab_Forms\Tests\Unit;

use MLab_Forms\Fields\FieldTypes;
use MLab_Forms\Forms\Form;
use MLab_Forms\Frontend\Renderer;
use MLab_Forms\Mail\Notifier;
use MLab_Forms\Privacy\IpHasher;
use MLab_Forms\Submission\Submission;
use MLab_Forms\Submission\SubmissionHandler;
use PHPUnit\Framework\TestCase;

final class AbuseProtectionTest extends TestCase {

	protected function setUp(): void {
		mlab_test_reset();
		$GLOBALS['mlab_mails'] = array();
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
	}

	/**
	 * @dataProvider client_ips
	 */
	public function test_cloudflare_header_zaehlt_nur_von_cloudflare( string $remote, string $header, string $expected ): void {
		$_SERVER['REMOTE_ADDR']           = $remote;
		$_SERVER['HTTP_CF_CONNECTING_IP'] = $header;

		$this->assertSame( $expected, IpHasher::client_ip() );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function client_ips(): array {
		return array(
			'Cloudflare IPv4'          => array( '104.16.0.1', '203.0.113.5', '203.0.113.5' ),
			'Letzte Adresse im Bereich' => array( '104.23.255.255', '203.0.113.5', '203.0.113.5' ),
			'Cloudflare IPv6'          => array( '2606:4700::1', '2001:db8::5', '2001:db8::5' ),
			'Gefälschter Header'       => array( '198.51.100.7', '203.0.113.5', '198.51.100.7' ),
			'Knapp ausserhalb'         => array( '104.32.0.0', '203.0.113.5', '104.32.0.0' ),
			'Ungültiger Header'        => array( '104.16.0.1', 'x, 1.2.3.4', '104.16.0.1' ),
		);
	}

	public function test_ipv6_zaehlt_pro_netz_und_ipv4_pro_adresse(): void {
		$this->assertSame( IpHasher::hash( '2001:db8:1:2::1' ), IpHasher::hash( '2001:db8:1:2:ffff::9' ) );
		$this->assertNotSame( IpHasher::hash( '2001:db8:1:2::1' ), IpHasher::hash( '2001:db8:1:3::1' ) );
		$this->assertNotSame( IpHasher::hash( '203.0.113.5' ), IpHasher::hash( '203.0.113.6' ) );
		$this->assertNotSame( IpHasher::hash( '::ffff:203.0.113.5' ), IpHasher::hash( '::ffff:203.0.113.6' ) );
		$this->assertSame( '', IpHasher::hash( '' ) );
	}

	public function test_bestaetigung_an_dieselbe_adresse_ist_begrenzt(): void {
		$this->send_times( 5, '{field:email}', 'opfer@example.com' );
		$this->assertCount( 3, $GLOBALS['mlab_mails'] );

		$this->send_times( 1, '{field:email}', 'OPFER@example.com' );
		$this->assertCount( 3, $GLOBALS['mlab_mails'] );

		$this->send_times( 1, '{field:email}', 'andere@example.com' );
		$this->assertCount( 4, $GLOBALS['mlab_mails'] );
	}

	public function test_feste_empfaenger_sind_nie_begrenzt(): void {
		$this->send_times( 5, 'partner@example.net, {field:email}', 'opfer@example.com' );

		$this->assertCount( 5, $GLOBALS['mlab_mails'] );
		$this->assertSame( array( 'partner@example.net', 'opfer@example.com' ), $GLOBALS['mlab_mails'][2]['to'] );
		$this->assertSame( array( 'partner@example.net' ), $GLOBALS['mlab_mails'][3]['to'] );
	}

	public function test_auswahl_mit_vorauswahl_kuerzt_uebergrosse_werte(): void {
		$field = array( 'type' => 'checkbox_group', 'prefill' => array( 'param' => 'x' ) );
		$value = FieldTypes::get( 'checkbox_group' )->sanitize( array_fill( 0, 5000, str_repeat( 'a', 9000 ) ), $field );

		$this->assertCount( 100, $value );
		$this->assertSame( 500, strlen( $value[0] ) );
		$this->assertSame( 500, strlen( FieldTypes::get( 'select' )->sanitize( str_repeat( 'a', 9000 ), $field ) ) );
	}

	public function test_abgelaufenes_token_ergibt_fehler_mit_neuem_token(): void {
		$this->store_form();
		$request = array(
			'mlab_ts' => ( time() - 30 * DAY_IN_SECONDS ) . ':' . str_repeat( 'a', 64 ),
			'mlab'    => array( 'email' => 'gast@example.com' ),
		);

		$result = SubmissionHandler::handle( 7, $request, array() );
		$this->assertSame( 'blocked', $result->status );
		$this->assertSame( 'gast@example.com', $result->values['email'] );

		$request['mlab_ts'] = $result->to_array()['token'];
		$this->assertSame( 'success', SubmissionHandler::handle( 7, $request, array() )->status );
		$this->assertCount( 1, $GLOBALS['mlab_mails'] );
	}

	public function test_ohne_token_bleibt_die_absendung_stiller_spam(): void {
		$this->store_form();
		$result = SubmissionHandler::handle( 7, array( 'mlab' => array( 'email' => 'gast@example.com' ) ), array() );

		$this->assertSame( 'success', $result->status );
		$this->assertArrayNotHasKey( 'token', $result->to_array() );
		$this->assertCount( 0, $GLOBALS['mlab_mails'] );
	}

	public function test_honeypot_ist_ohne_stylesheet_unsichtbar(): void {
		$html = ( new \ReflectionMethod( Renderer::class, 'honeypot' ) )->invoke( null );

		$this->assertStringContainsString( 'style="position:absolute;left:-9999px"', $html );
	}

	private function send_times( int $times, string $to, string $email ): void {
		$form = new Form( 7, 'Test', self::schema( $to ) );
		for ( $i = 0; $i < $times; $i++ ) {
			Notifier::send_all( new Submission( $form, array( 'email' => $email ) ) );
		}
	}

	private function store_form(): void {
		$GLOBALS['mlab_test']['posts'][7]     = (object) array( 'ID' => 7, 'post_type' => 'mlab_form', 'post_status' => 'publish', 'post_title' => 'Test' );
		$GLOBALS['mlab_test']['post_meta'][7] = array( '_mlab_form_schema' => json_encode( self::schema( 'info@example.org' ) ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function schema( string $to ): array {
		return array(
			'schema_version' => 1,
			'settings'       => array(
				'store_entries' => false,
				'notifications' => array( array( 'id' => 'a', 'to' => $to, 'subject' => 'S', 'body' => 'B' ) ),
			),
			'fields'         => array( array( 'id' => 'email', 'type' => 'email', 'label' => 'E-Mail', 'required' => true ) ),
		);
	}
}
