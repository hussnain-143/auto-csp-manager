<?php
/**
 * The decision behind the dashboard's cache warning.
 *
 * ACSP_Delivery::evaluate() is pure, so every branch is exercised here rather
 * than by standing up a cache and reproducing a situation by hand. The two
 * failure modes that matter are symmetrical and both are tested: claiming a
 * policy is delivered when it is not, and crying wolf at a site whose cache
 * replays the header perfectly well.
 *
 * @package AutoCSPManager
 */

use PHPUnit\Framework\TestCase;

/**
 * Delivery state decisions.
 */
class DeliveryStateTest extends TestCase {

	const NOW = 1700000000;

	/**
	 * A probe result, with only the interesting parts overridden.
	 *
	 * @param array $over Overrides.
	 * @return array
	 */
	protected function probe( array $over = array() ) {
		return array_merge(
			array(
				'time'                 => self::NOW,
				'mode'                 => 'enforce',
				'checked'              => true,
				'header_present'       => true,
				'header_without_cache' => false,
				'wp_ran'               => true,
				'wp_ran_fresh'         => true,
				'code'                 => 200,
				'error'                => '',
			),
			$over
		);
	}

	/**
	 * The header name follows the mode, because a report-only policy that
	 * arrives as an enforcing header is not this plugin's policy arriving.
	 */
	public function test_expected_header_per_mode() {
		$this->assertSame( 'content-security-policy', ACSP_Delivery::expected_header( 'enforce' ) );
		$this->assertSame( 'content-security-policy-report-only', ACSP_Delivery::expected_header( 'report' ) );
		$this->assertSame( '', ACSP_Delivery::expected_header( 'off' ) );
	}

	/**
	 * Nothing is being sent, so nothing can fail to arrive. Warning here would
	 * be noise about a policy the owner has switched off deliberately.
	 */
	public function test_disabled_policy_is_not_a_delivery_problem() {
		$state = ACSP_Delivery::evaluate( 'off', array( 'WP Rocket is active' ), $this->probe(), self::NOW );

		$this->assertSame( ACSP_Delivery::STATE_NA, $state['state'] );
		$this->assertSame( 'policy-off', $state['reason'] );
	}

	/**
	 * No cache, no evidence of trouble: say nothing. Every site without a
	 * cache getting a warning it cannot act on would train owners to ignore
	 * the one that matters.
	 */
	public function test_no_cache_and_no_probe_says_nothing() {
		$state = ACSP_Delivery::evaluate( 'enforce', array(), null, self::NOW );

		$this->assertSame( ACSP_Delivery::STATE_OK, $state['state'] );
		$this->assertSame( 'no-signals', $state['reason'] );
	}

	/**
	 * A cache is present and nothing has confirmed what it does with the
	 * header. That is genuinely unknown and is reported as unknown.
	 */
	public function test_cache_detected_without_a_probe_is_unverified() {
		$state = ACSP_Delivery::evaluate( 'report', array( 'WP Super Cache is active' ), null, self::NOW );

		$this->assertSame( ACSP_Delivery::STATE_UNVERIFIED, $state['state'] );
		$this->assertSame( 'not-checked', $state['reason'] );
		$this->assertSame( array( 'WP Super Cache is active' ), $state['signals'] );
	}

	/**
	 * The false-alarm case. A caching layer is installed, but a request that
	 * a cache was free to answer came back carrying the header, so the cache
	 * is replaying it correctly and there is nothing to warn about.
	 */
	public function test_cache_detected_but_header_verified_is_not_a_warning() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array( 'WP Super Cache is active' ),
			$this->probe( array( 'header_present' => true ) ),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_OK, $state['state'] );
		$this->assertSame( 'verified', $state['reason'] );
	}

	/**
	 * The case this whole class exists for: the ordinary request lost the
	 * header and a no-cache retry got it back, which points squarely at a
	 * cached response being served without it.
	 */
	public function test_header_missing_but_present_without_cache_blames_the_cache() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array( 'WP Super Cache is active' ),
			$this->probe(
				array(
					'header_present'       => false,
					'header_without_cache' => true,
				)
			),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_FAILING, $state['state'] );
		$this->assertSame( 'cache-strips', $state['reason'] );
	}

	/**
	 * Missing either way is a confirmed failure when the reply carried the
	 * probe echo: this plugin's header code ran and the policy still did not
	 * arrive. It is not the cache's fault and the advice differs, so the
	 * reason is distinct.
	 */
	public function test_header_missing_even_without_cache_is_failing_for_another_reason() {
		$state = ACSP_Delivery::evaluate(
			'report',
			array(),
			$this->probe(
				array(
					'mode'                 => 'report',
					'header_present'       => false,
					'header_without_cache' => false,
				)
			),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_FAILING, $state['state'] );
		$this->assertSame( 'absent', $state['reason'] );
	}

	/**
	 * A confirmed miss is reported whether or not a cache was detected: a
	 * reverse proxy can strip the header with nothing installed in WordPress
	 * to show for it.
	 */
	public function test_failing_is_reported_without_any_cache_signal() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array(),
			$this->probe( array( 'header_present' => false ) ),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_FAILING, $state['state'] );
	}

	/**
	 * The reply had neither the policy nor the probe echo, so it did not
	 * come through this plugin at all — a proxy, a static copy, or a
	 * development stack whose loopback bypasses the normal request path.
	 * That is unknown, not failing: reporting it as a missing policy is the
	 * false alarm that made a healthy site show a red banner.
	 */
	public function test_reply_that_did_not_come_through_wordpress_is_unconfirmed() {
		$state = ACSP_Delivery::evaluate(
			'report',
			array(),
			$this->probe(
				array(
					'mode'                 => 'report',
					'header_present'       => false,
					'header_without_cache' => false,
					'wp_ran'               => false,
					'wp_ran_fresh'         => false,
				)
			),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_UNVERIFIED, $state['state'] );
		$this->assertSame( 'unconfirmed', $state['reason'] );
	}

	/**
	 * Probe results stored by 1.2.0 have no echo flags. They must not turn
	 * into a confirmed failure on upgrade.
	 */
	public function test_probe_without_echo_flags_is_not_failing() {
		$probe = $this->probe( array( 'header_present' => false ) );
		unset( $probe['wp_ran'], $probe['wp_ran_fresh'] );

		$state = ACSP_Delivery::evaluate( 'enforce', array(), $probe, self::NOW );

		$this->assertSame( ACSP_Delivery::STATE_UNVERIFIED, $state['state'] );
		$this->assertSame( 'unconfirmed', $state['reason'] );
	}

	/**
	 * Only a successful page is evidence. A redirect the fetch refused to
	 * follow, a bot wall or a server error says nothing about the header.
	 */
	public function test_classify_counts_only_successful_pages() {
		$classify = new ReflectionMethod( 'ACSP_Delivery', 'classify' );
		$classify->setAccessible( true );
		$token = 'abcdefghijklmnopqrstuvwx';

		$response = static function ( $code, array $headers = array() ) {
			return array(
				'response' => array( 'code' => $code ),
				'headers'  => $headers,
			);
		};

		$ok = $classify->invoke( null, $response( 200, array( 'content-security-policy' => "default-src 'self'", 'x-acsp-probe' => $token ) ), 'content-security-policy', $token );
		$this->assertTrue( $ok['usable'] );
		$this->assertTrue( $ok['header'] );
		$this->assertTrue( $ok['ran'] );

		$stripped = $classify->invoke( null, $response( 200, array( 'x-acsp-probe' => $token ) ), 'content-security-policy', $token );
		$this->assertTrue( $stripped['usable'] );
		$this->assertFalse( $stripped['header'] );
		$this->assertTrue( $stripped['ran'], 'The echo proves WordPress ran even though the policy is gone.' );

		$foreign = $classify->invoke( null, $response( 200, array() ), 'content-security-policy', $token );
		$this->assertTrue( $foreign['usable'] );
		$this->assertFalse( $foreign['ran'] );

		$wrong_token = $classify->invoke( null, $response( 200, array( 'x-acsp-probe' => 'somebody-elses-token-value' ) ), 'content-security-policy', $token );
		$this->assertFalse( $wrong_token['ran'] );

		foreach ( array( 301, 302, 403, 404, 500, 503 ) as $code ) {
			$bad = $classify->invoke( null, $response( $code, array( 'location' => 'https://elsewhere.test/' ) ), 'content-security-policy', $token );
			$this->assertFalse( $bad['usable'], "HTTP {$code} is not a page from this site." );
			$this->assertNotSame( '', $bad['error'] );
		}

		// A header that appears twice comes back as an array from the HTTP
		// API; it still counts as present.
		$double = $classify->invoke( null, $response( 200, array( 'content-security-policy' => array( "default-src 'self'", "img-src *" ) ) ), 'content-security-policy', $token );
		$this->assertTrue( $double['header'] );
	}

	/**
	 * A probe taken while the site was in another mode was looking for a
	 * different header, so it cannot vouch for the one being sent now.
	 */
	public function test_probe_from_a_different_mode_is_not_reused() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array( 'WP Rocket is active' ),
			$this->probe( array( 'mode' => 'report' ) ),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_UNVERIFIED, $state['state'] );
	}

	/**
	 * A fortnight-old pass describes a site that may since have gained a
	 * cache or a CDN.
	 */
	public function test_stale_probe_is_not_trusted() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array( 'WP Super Cache is active' ),
			$this->probe( array( 'time' => self::NOW - ACSP_Delivery::STALE_AFTER - 1 ) ),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_UNVERIFIED, $state['state'] );
		$this->assertSame( 'stale', $state['reason'] );
	}

	/**
	 * A probe just inside the window is still good.
	 */
	public function test_probe_within_the_window_still_counts() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array( 'WP Super Cache is active' ),
			$this->probe( array( 'time' => self::NOW - ACSP_Delivery::STALE_AFTER + 60 ) ),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_OK, $state['state'] );
	}

	/**
	 * The site could not be reached, so the result is unknown rather than
	 * bad. Reporting a loopback failure as a missing policy would send owners
	 * looking for a problem that is not there.
	 */
	public function test_unreachable_site_is_unknown_not_failing() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array( 'LiteSpeed Cache is active' ),
			$this->probe(
				array(
					'checked' => false,
					'error'   => 'cURL error 7',
				)
			),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_UNVERIFIED, $state['state'] );
		$this->assertSame( 'probe-failed', $state['reason'] );
	}

	/**
	 * A failed probe on a site with no cache signals is not worth a warning:
	 * there is nothing to act on and no reason to suspect a problem.
	 */
	public function test_failed_probe_without_signals_stays_quiet() {
		$state = ACSP_Delivery::evaluate(
			'enforce',
			array(),
			$this->probe( array( 'checked' => false ) ),
			self::NOW
		);

		$this->assertSame( ACSP_Delivery::STATE_OK, $state['state'] );
	}

	/**
	 * Origins are compared by scheme, host and port together.
	 *
	 * This is what keeps the probe on this site. A redirect that changes any
	 * of the three leads somewhere whose response headers are not this
	 * plugin's doing, and treating them as evidence would let another server
	 * decide what the dashboard reports.
	 */
	public function test_origin_comparison_is_scheme_host_and_port() {
		$origin = new ReflectionMethod( 'ACSP_Delivery', 'origin' );
		$origin->setAccessible( true );
		$of = static function ( $url ) use ( $origin ) {
			return $origin->invoke( null, $url );
		};

		// The same origin, written differently.
		$this->assertSame( $of( 'https://example.com/' ), $of( 'https://example.com/some/path?q=1' ) );
		$this->assertSame( $of( 'https://EXAMPLE.com/' ), $of( 'https://example.com/' ), 'Host comparison is case-insensitive.' );

		// Each of the three parts changing makes it a different origin.
		$this->assertNotSame( $of( 'https://example.com/' ), $of( 'http://example.com/' ), 'Scheme matters.' );
		$this->assertNotSame( $of( 'https://example.com/' ), $of( 'https://evil.test/' ), 'Host matters.' );
		$this->assertNotSame( $of( 'https://example.com/' ), $of( 'https://example.com:8443/' ), 'Port matters.' );

		// A near-miss that must not be mistaken for the real host.
		$this->assertNotSame( $of( 'https://example.com/' ), $of( 'https://example.com.evil.test/' ) );

		// Something that is not a URL has no origin, so it can never match.
		$this->assertSame( '', $of( 'not-a-url' ) );
		$this->assertSame( '', $of( '/just/a/path' ) );
	}

	/**
	 * The probe timestamp is passed through so the screen can say how old the
	 * evidence is instead of implying it is current.
	 */
	public function test_probe_time_is_reported() {
		$state = ACSP_Delivery::evaluate( 'enforce', array(), $this->probe(), self::NOW );

		$this->assertSame( self::NOW, $state['probe_time'] );
	}
}
