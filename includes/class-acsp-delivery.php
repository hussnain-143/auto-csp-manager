<?php
/**
 * Does the policy actually reach a visitor?
 *
 * @package AutoCSPManager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks whether the header this plugin adds survives the trip to a visitor.
 *
 * A Content-Security-Policy is added by PHP while WordPress builds a page. A
 * full-page cache serves a stored copy of that page without running WordPress
 * at all, so the header only arrives if the cache captured it and replays it,
 * and not every cache does. The result is the worst failure a security plugin
 * can have: a dashboard reporting that a policy is enforced while the people
 * visiting the site receive no policy at all.
 *
 * Guessing from an installed plugin list is not good enough. A site can run a
 * cache that replays headers perfectly, and warning that owner would be a
 * false alarm; a site can lose the header to a reverse proxy with no caching
 * plugin installed at all. So this class separates two different things:
 *
 *   - signals()  — a caching layer appears to be present. Cheap, local, and
 *                  proves only that something could be caching pages.
 *   - probe()    — the site was actually asked for a page over HTTP and the
 *                  response was examined. Evidence, not inference.
 *
 * evaluate() turns those into one of four states and is deliberately pure, so
 * every branch can be tested without a network or a database.
 *
 * What this cannot see: the probe is a loopback request and reaches the
 * origin. A CDN sitting in front of the site is a separate hop that the origin
 * cannot observe, so a pass here is not a statement about a CDN edge. The
 * dashboard copy says so rather than implying a guarantee.
 */
class ACSP_Delivery {

	/**
	 * Where the last probe result is stored.
	 */
	const PROBE_OPTION = 'acsp_delivery_probe';

	/**
	 * A probe older than this no longer describes the current site.
	 */
	const STALE_AFTER = 1209600; // 14 days.

	/**
	 * No policy is being sent, so there is nothing to deliver.
	 */
	const STATE_NA = 'na';

	/**
	 * Nothing suggests a problem: either the header was seen arriving, or no
	 * caching layer is apparent and there is no reason to cry wolf.
	 */
	const STATE_OK = 'ok';

	/**
	 * Something could be caching pages and delivery has not been confirmed.
	 */
	const STATE_UNVERIFIED = 'unverified';

	/**
	 * A request for a real page came back without the header.
	 */
	const STATE_FAILING = 'failing';

	/**
	 * The header name this mode is supposed to produce.
	 *
	 * Checking the name rather than any policy header matters: a site in
	 * report-only mode that somehow emits an enforcing header from elsewhere
	 * has not had this plugin's policy delivered, and counting that as a pass
	 * would hide exactly the problem this class exists to find.
	 *
	 * @param string $mode off | report | enforce.
	 * @return string Lower-case header name, or '' when nothing is sent.
	 */
	public static function expected_header( $mode ) {
		if ( 'enforce' === $mode ) {
			return 'content-security-policy';
		}
		if ( 'report' === $mode ) {
			return 'content-security-policy-report-only';
		}
		return '';
	}

	/**
	 * Signs that something on this site may be serving cached pages.
	 *
	 * Deliberately conservative, and only things that are true by inspection:
	 * a cache drop-in that WordPress itself loads, the constant that enables
	 * it, and a short list of caches that announce themselves with a constant
	 * or class. No guessing from directory names, and no network calls.
	 *
	 * @return array Human-readable labels for whatever was found.
	 */
	public static function signals() {
		$found = array();

		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			$found[] = __( 'the WP_CACHE setting is switched on', 'auto-csp-manager' );
		}

		if ( defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ) ) {
			$found[] = __( 'an advanced-cache.php drop-in is installed', 'auto-csp-manager' );
		}

		// Caches that can be identified without guessing. Each entry is a
		// constant or class the plugin defines once it is loaded.
		$known = array(
			'WPCACHEHOME'            => 'WP Super Cache',
			'W3TC'                   => 'W3 Total Cache',
			'WP_ROCKET_VERSION'      => 'WP Rocket',
			'LSCWP_V'                => 'LiteSpeed Cache',
			'CACHE_ENABLER_VERSION'  => 'Cache Enabler',
			'WPFC_WP_CONTENT_BASENAME' => 'WP Fastest Cache',
			'BREEZE_VERSION'         => 'Breeze',
			'WPHB_VERSION'           => 'Hummingbird',
			'SURGE_VERSION'          => 'Surge',
		);
		foreach ( $known as $constant => $label ) {
			if ( defined( $constant ) ) {
				/* translators: %s: name of a caching plugin */
				$found[] = sprintf( __( '%s is active', 'auto-csp-manager' ), $label );
			}
		}

		/**
		 * Filter the caching signals found on this site.
		 *
		 * A host that serves cached pages from its own stack, with nothing
		 * installed inside WordPress to show for it, can add a label here so
		 * the dashboard reports it honestly.
		 *
		 * @param array $found Human-readable labels.
		 */
		$found = (array) apply_filters( 'acsp_cache_signals', $found );

		return array_values( array_unique( array_filter( array_map( 'strval', $found ) ) ) );
	}

	/**
	 * Decide what to tell the owner.
	 *
	 * Pure on purpose: no network, no options, no clock of its own. Everything
	 * it needs is passed in, so each branch is a test rather than a situation
	 * somebody has to reproduce.
	 *
	 * @param string     $mode    off | report | enforce.
	 * @param array      $signals Labels from signals().
	 * @param array|null $probe   Stored probe result, or null when none.
	 * @param int        $now     Current timestamp.
	 * @return array { state, reason, signals, probe_time }
	 */
	public static function evaluate( $mode, array $signals, $probe, $now ) {
		$out = array(
			'state'      => self::STATE_OK,
			'reason'     => 'no-signals',
			'signals'    => $signals,
			'probe_time' => 0,
		);

		// Nothing is being sent, so nothing can fail to arrive.
		if ( '' === self::expected_header( $mode ) ) {
			$out['state']  = self::STATE_NA;
			$out['reason'] = 'policy-off';
			return $out;
		}

		$usable = is_array( $probe ) && ! empty( $probe['time'] );
		if ( $usable ) {
			$out['probe_time'] = (int) $probe['time'];
		}

		// A probe taken under a different mode was looking for a different
		// header, so it says nothing about the policy being sent now.
		if ( $usable && isset( $probe['mode'] ) && $probe['mode'] !== $mode ) {
			$usable = false;
		}

		// A result from a fortnight ago describes a site that may since have
		// gained a cache, a CDN or a new host.
		if ( $usable && ( $now - (int) $probe['time'] ) > self::STALE_AFTER ) {
			$usable = false;
			$out['reason'] = 'stale';
		}

		if ( $usable && ! empty( $probe['checked'] ) ) {
			if ( ! empty( $probe['header_present'] ) ) {
				// Seen arriving on a request that was not asking for a fresh
				// copy. That is the one case where a caching layer is present
				// and warning about it anyway would be a false alarm.
				$out['state']  = self::STATE_OK;
				$out['reason'] = 'verified';
				return $out;
			}

			// The header did not arrive. Whether a no-cache retry got it
			// decides what to blame, but not whether to warn.
			$out['state']  = self::STATE_FAILING;
			$out['reason'] = ! empty( $probe['header_without_cache'] ) ? 'cache-strips' : 'absent';
			return $out;
		}

		// No usable evidence. Only say something when there is a reason to
		// suspect one, otherwise every site without a cache gets a warning it
		// cannot act on.
		if ( $signals ) {
			$out['state'] = self::STATE_UNVERIFIED;
			if ( 'stale' !== $out['reason'] ) {
				$out['reason'] = ( $usable && empty( $probe['checked'] ) ) ? 'probe-failed' : 'not-checked';
			}
			return $out;
		}

		$out['state']  = self::STATE_OK;
		$out['reason'] = 'no-signals';
		return $out;
	}

	/**
	 * The stored probe result, if there is one.
	 *
	 * @return array|null
	 */
	public static function last_probe() {
		$probe = get_option( self::PROBE_OPTION, null );
		return is_array( $probe ) ? $probe : null;
	}

	/**
	 * Current delivery state.
	 *
	 * @param string|null $mode Mode, or null to read the setting.
	 * @return array See evaluate().
	 */
	public static function state( $mode = null ) {
		$mode = ( null === $mode ) ? ACSP_Settings::get( 'mode' ) : $mode;
		return self::evaluate( $mode, self::signals(), self::last_probe(), time() );
	}

	/**
	 * Ask this site for a page and see whether the header comes back.
	 *
	 * The first request is deliberately ordinary: no cache-busting header, no
	 * cookies, so a full-page cache is free to answer it the way it would
	 * answer a visitor. Only when the header is missing does a second request
	 * ask for a fresh copy, which separates "a cache is dropping it" from "it
	 * is not being sent at all" — two problems with different fixes.
	 *
	 * @param string|null $mode Mode, or null to read the setting.
	 * @return array The stored result.
	 */
	public static function probe( $mode = null ) {
		$mode     = ( null === $mode ) ? ACSP_Settings::get( 'mode' ) : $mode;
		$expected = self::expected_header( $mode );

		$result = array(
			'time'                 => time(),
			'mode'                 => $mode,
			'checked'              => false,
			'header_present'       => false,
			'header_without_cache' => false,
			'code'                 => 0,
			'error'                => '',
		);

		if ( '' === $expected ) {
			update_option( self::PROBE_OPTION, $result, false );
			return $result;
		}

		$url  = home_url( '/' );
		$args = array(
			'timeout'             => 8,
			// Redirects are followed by hand below so every hop can be
			// checked. Letting the HTTP API follow them would let a redirect
			// off this site decide the result, and the headers of somebody
			// else's server would be reported as this site's.
			'redirection'         => 0,
			'cookies'             => array(),
			'limit_response_size' => 262144, // The headers are the point; the body is not read.
			'sslverify'           => true,
			'user-agent'          => 'Mozilla/5.0 (compatible; AutoCSPManager/' . ACSP_VERSION . '; delivery check)',
		);

		$response = self::fetch( $url, $args );

		if ( is_wp_error( $response ) ) {
			$result['error'] = $response->get_error_message();
			update_option( self::PROBE_OPTION, $result, false );
			return $result;
		}

		$result['checked']        = true;
		$result['code']           = (int) wp_remote_retrieve_response_code( $response );
		$result['header_present'] = '' !== trim( (string) wp_remote_retrieve_header( $response, $expected ) );

		if ( ! $result['header_present'] ) {
			// Ask again in a way a cache cannot answer from store. A request
			// header is not enough: WP Super Cache, measured, serves its
			// cached copy regardless of Cache-Control, because the header is
			// a client preference and the cache is not obliged to honour it.
			// A one-off query string is different — caches key on the whole
			// URL, so an address never seen before has nothing stored against
			// it and WordPress runs. The headers are still sent for caches
			// that do honour them.
			$args['headers'] = array(
				'Cache-Control' => 'no-cache',
				'Pragma'        => 'no-cache',
			);
			$fresh = self::fetch(
				add_query_arg( 'acsp-delivery-check', (string) wp_rand( 100000, 999999 ), $url ),
				$args
			);
			if ( ! is_wp_error( $fresh ) ) {
				$result['header_without_cache'] = '' !== trim( (string) wp_remote_retrieve_header( $fresh, $expected ) );
			}
		}

		update_option( self::PROBE_OPTION, $result, false );
		return $result;
	}

	/**
	 * Fetch a URL, following redirects only while they stay on this site.
	 *
	 * A site whose home URL redirects — http to https, or a trailing slash
	 * being added — is ordinary, so refusing to follow at all would report
	 * "could not check" for a great many perfectly healthy installs. Following
	 * blindly is the other failure: one hop off this site and the headers
	 * being inspected belong to somebody else's server. So each hop is
	 * checked, and a redirect that leaves the site ends the attempt.
	 *
	 * @param string $url  URL on this site.
	 * @param array  $args wp_remote_get() arguments, with redirection at 0.
	 * @return array|WP_Error
	 */
	protected static function fetch( $url, array $args ) {
		$origin = self::origin( home_url( '/' ) );

		for ( $hop = 0; $hop <= 2; $hop++ ) {
			$response = wp_remote_get( $url, $args );

			if ( is_wp_error( $response ) && ! empty( $args['sslverify'] ) ) {
				// A self-signed or mismatched certificate is common on staging
				// and must not be reported as a missing policy. Retried once
				// without verification, exactly as the scanner does.
				$args['sslverify'] = false;
				$response          = wp_remote_get( $url, $args );
			}

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}

			$location = trim( (string) wp_remote_retrieve_header( $response, 'location' ) );
			if ( '' === $location ) {
				return $response;
			}

			$next = $location;
			if ( ! preg_match( '#^https?://#i', $next ) ) {
				// A scheme-relative or path-only Location resolves against the
				// site, which keeps it here by construction.
				$next = ( 0 === strpos( $next, '//' ) )
					? ( wp_parse_url( $url, PHP_URL_SCHEME ) . ':' . $next )
					: home_url( '/' === substr( $next, 0, 1 ) ? $next : '/' . $next );
			}

			if ( self::origin( $next ) !== $origin ) {
				// Off this site: stop and report the redirect itself, rather
				// than inspecting a response this plugin did not produce.
				return $response;
			}

			$url = $next;
		}

		return $response;
	}

	/**
	 * Scheme, host and port of a URL, for comparing two of them.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	protected static function origin( $url ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( $parts['scheme'] . '://' . $parts['host'] )
			. ( empty( $parts['port'] ) ? '' : ':' . (int) $parts['port'] );
	}
}
