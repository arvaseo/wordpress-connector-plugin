<?php
/**
 * Business details for Google (LocalBusiness and Service structured data) from Arva SEO.
 *
 * @package ArvaSEO\Connector
 */

namespace ArvaSEO\Connector\Seo;

use ArvaSEO\Connector\Api\ApiClient;
use ArvaSEO\Connector\Logging\AuditLogger;
use ArvaSEO\Connector\Settings;
use ArvaSEO\Connector\Support\Ids;

defined( 'ABSPATH' ) || exit;

/**
 * Off until an administrator ticks "Business details for Google" in Settings (2.20.0). Arva SEO
 * sends the finished markup a person approved (built from what the business told Arva SEO, the same
 * way for a website Arva SEO hosts). This checks its shape, keeps it in one option that isn't loaded
 * on every request, and prints one JSON-LD script in the page head.
 *
 * It prints nothing, and says why, when Yoast Local SEO, Rank Math's Local SEO, All in One SEO's
 * local business or SEOPress's local business already adds a LocalBusiness, unless the administrator
 * ticked "Add them even if my SEO plugin does". Undo removes the option, so nothing is printed.
 * Nothing in any post changes.
 */
final class BusinessMarkup {

	public const OPTION = 'arvaseo_connector_business_markup';

	public const REQUESTS = 'arvaseo_connector_markup_requests';

	/** Largest markup kept, in bytes of JSON. */
	public const MAX_BYTES = 20000;

	public const REMEMBER = 20;

	private const TYPES = array( 'LocalBusiness', 'PostalAddress', 'Place', 'OpeningHoursSpecification', 'OfferCatalog', 'Offer', 'Service' );

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'wp_head', array( self::class, 'print_markup' ), 20 );
	}

	/**
	 * Whether an administrator allows new business details from Arva SEO.
	 */
	public static function allowed(): bool {
		return (bool) Settings::get( 'business_markup' );
	}

	// ---------------------------------------------------------------- Output.

	/**
	 * Print the script (front end only, never on a missing page, a search or a feed).
	 */
	public static function print_markup(): void {
		if ( is_admin() || is_404() || is_search() || is_feed() ) {
			return;
		}
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['markup'] ) || ! is_array( $stored['markup'] ) ) {
			return;
		}
		if ( null !== self::other_plugin() && ! Settings::get( 'business_markup_force' ) ) {
			return;
		}
		$json = self::encode( $stored['markup'] );
		if ( '' === $json ) {
			return;
		}
		// The JSON is escaped so no value can close the script tag: < > & ' " are written as \u codes.
		echo '<script type="application/ld+json" class="arvaseo-business">' . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON encoded with JSON_HEX_TAG, JSON_HEX_AMP, JSON_HEX_APOS and JSON_HEX_QUOT.
	}

	/**
	 * Markup as safe JSON for a script tag.
	 *
	 * @param array<string, mixed> $markup Markup.
	 */
	public static function encode( array $markup ): string {
		$json = wp_json_encode( $markup, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		return is_string( $json ) ? $json : '';
	}

	/**
	 * The name of an active SEO plugin that already adds a LocalBusiness, or null.
	 */
	public static function other_plugin(): ?string {
		$found = null;
		if ( defined( 'WPSEO_LOCAL_VERSION' ) || class_exists( 'WPSEO_Local_Core' ) ) {
			$found = 'Yoast Local SEO';
		} elseif ( defined( 'RANK_MATH_VERSION' ) && self::rank_math_local() ) {
			$found = 'Rank Math';
		} elseif ( self::aioseo_local_addon() || ( defined( 'AIOSEO_VERSION' ) && self::aioseo_local() ) ) {
			$found = 'All in One SEO';
		} elseif ( defined( 'SEOPRESS_VERSION' ) && defined( 'SEOPRESS_PRO_VERSION' ) && self::seopress_local() ) {
			$found = 'SEOPress';
		}
		/**
		 * The SEO plugin that already adds this site's LocalBusiness, if any.
		 *
		 * @param string|null $found Plugin name, or null.
		 */
		$found = apply_filters( 'arvaseo_connector_other_business_markup', $found );
		return is_string( $found ) && '' !== $found ? $found : null;
	}

	/**
	 * Rank Math's Local SEO module is on.
	 */
	private static function rank_math_local(): bool {
		$modules = get_option( 'rank_math_modules', array() );
		return is_array( $modules ) && in_array( 'local-seo', $modules, true );
	}

	/**
	 * All in One SEO has a local business filled in.
	 */
	private static function aioseo_local(): bool {
		$options = get_option( 'aioseo_options', '' );
		$options = is_string( $options ) ? json_decode( $options, true ) : $options;
		return is_array( $options ) && ! empty( $options['localBusiness']['locations']['business']['name'] );
	}

	/**
	 * All in One SEO's Local Business add-on is active. With several locations it keeps each business in its own
	 * Locations post, not in aioseo_options, so the add-on being active is the signal that it adds a LocalBusiness.
	 */
	private static function aioseo_local_addon(): bool {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $plugins as $plugin ) {
			if ( is_string( $plugin ) && ( 0 === strpos( $plugin, 'aioseo-local-business/' ) || 'aioseo-local-business.php' === basename( $plugin ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * SEOPress PRO's local business feature is on.
	 */
	private static function seopress_local(): bool {
		$toggle = get_option( 'seopress_toggle', array() );
		return is_array( $toggle ) && ! empty( $toggle['toggle-local-business'] );
	}

	// ---------------------------------------------------------------- Requests from Arva SEO.

	/**
	 * Collect the requests waiting in Arva SEO and do them. Returns how many were handled.
	 */
	public static function poll(): int {
		$pending = ApiClient::instance()->site( 'GET', '/markup-requests/pending' );
		if ( ! $pending->ok() ) {
			return 0;
		}
		$count = 0;
		foreach ( array_slice( $pending->data(), 0, 3 ) as $request ) {
			if ( is_array( $request ) ) {
				self::handle( $request );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Do one request and tell Arva SEO what happened.
	 *
	 * @param array<string, mixed> $request Request from Arva SEO.
	 * @return array<string, mixed>
	 */
	public static function handle( array $request ): array {
		$result = self::process( $request );
		$id     = isset( $request['request_id'] ) && is_string( $request['request_id'] ) ? $request['request_id'] : '';
		if ( preg_match( '/^[0-9A-Za-z]{26}$/', $id ) ) {
			ApiClient::instance()->site( 'POST', '/markup-requests/' . rawurlencode( $id ) . '/result', $result );
		}
		return $result;
	}

	/**
	 * Do one request (apply or undo). The same request sent again returns what it returned the first
	 * time, so nothing is done twice.
	 *
	 * @param array<string, mixed> $request Request.
	 * @return array<string, mixed>
	 */
	public static function process( array $request ): array {
		$id     = isset( $request['request_id'] ) && is_string( $request['request_id'] ) ? $request['request_id'] : '';
		$action = $request['action'] ?? '';
		if ( ! preg_match( '/^[0-9A-Za-z]{26}$/', $id ) || ! in_array( $action, array( 'apply', 'undo' ), true ) ) {
			return self::result( $id, is_string( $action ) ? $action : 'apply', 'refused', 'invalid' );
		}
		$done = get_option( self::REQUESTS, array() );
		$done = is_array( $done ) ? $done : array();
		if ( isset( $done[ $id ] ) && is_array( $done[ $id ] ) ) {
			return $done[ $id ];
		}
		if ( 'undo' === $action ) {
			$stored = get_option( self::OPTION, null );
			$of     = isset( $request['undoes'] ) && is_string( $request['undoes'] ) ? $request['undoes'] : '';
			if ( is_array( $stored ) && '' !== $of && ( $stored['request_id'] ?? '' ) === $of ) {
				delete_option( self::OPTION );
				AuditLogger::info( 'markup.undone', __( 'The business details Arva SEO added for Google were taken off.', 'arvaseo-connector' ), array( 'request_id' => $id ) );
				$result = self::result( $id, 'undo', 'applied', null, 'removed', 'removed' );
			} else {
				$result = self::result( $id, 'undo', 'applied', null, 'skipped', 'not_ours' );
			}
		} else {
			$result = self::apply( $id, $request );
		}
		if ( 'applied' === $result['outcome'] ) {
			$done[ $id ] = $result;
			update_option( self::REQUESTS, array_slice( $done, -self::REMEMBER, null, true ), false );
		}
		return $result;
	}

	/**
	 * Keep the markup.
	 *
	 * @param string               $id      Request ID.
	 * @param array<string, mixed> $request Request.
	 * @return array<string, mixed>
	 */
	private static function apply( string $id, array $request ): array {
		if ( ! self::allowed() ) {
			return self::result( $id, 'apply', 'refused', 'business_markup_not_allowed' );
		}
		$markup = self::clean( $request['markup'] ?? null );
		if ( null === $markup ) {
			return self::result( $id, 'apply', 'applied', null, 'skipped', 'invalid_markup' );
		}
		$other = self::other_plugin();
		if ( null !== $other && ! Settings::get( 'business_markup_force' ) ) {
			AuditLogger::info(
				'markup.skipped',
				/* translators: %s: SEO plugin name. */
				sprintf( __( 'Business details from Arva SEO were not added: %s already adds them.', 'arvaseo-connector' ), $other ),
				array( 'request_id' => $id )
			);
			return self::result( $id, 'apply', 'applied', null, 'skipped', 'other_plugin_has_markup', $other );
		}
		update_option(
			self::OPTION,
			array(
				'request_id' => $id,
				'markup'     => $markup,
				'time'       => time(),
			),
			false
		);
		AuditLogger::info( 'markup.added', __( 'Business details for Google were added to your pages, asked for in Arva SEO.', 'arvaseo-connector' ), array( 'request_id' => $id ) );
		\ArvaSEO\Connector\Speed\Fixes::pages_changed( 'site' );
		return self::result( $id, 'apply', 'applied', null, 'set', 'added' );
	}

	// ---------------------------------------------------------------- Checking the shape.

	/**
	 * The markup if it is what Arva SEO sends, with every text as plain text; otherwise null.
	 *
	 * @param mixed $markup As received.
	 * @return array<string, mixed>|null
	 */
	public static function clean( $markup ): ?array {
		if ( ! is_array( $markup ) || 'https://schema.org' !== ( $markup['@context'] ?? null ) || 'LocalBusiness' !== ( $markup['@type'] ?? null ) ) {
			return null;
		}
		$host = static fn ( string $h ): string => (string) preg_replace( '/^www\./', '', strtolower( $h ) );
		$url  = isset( $markup['url'] ) && is_string( $markup['url'] ) ? $markup['url'] : '';
		if ( '' === $url || $host( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) {
			return null;
		}
		if ( empty( $markup['name'] ) || ! is_string( $markup['name'] ) ) {
			return null;
		}
		$clean = self::clean_value( $markup, 0 );
		if ( ! is_array( $clean ) ) {
			return null;
		}
		$json = self::encode( $clean );
		return '' !== $json && strlen( $json ) <= self::MAX_BYTES ? $clean : null;
	}

	/**
	 * One value, cleaned, or null when it isn't acceptable (the whole markup is then refused).
	 *
	 * @param mixed $value Value.
	 * @param int   $depth How deep it is.
	 * @return mixed
	 */
	private static function clean_value( $value, int $depth ) {
		if ( $depth > 6 ) {
			return null;
		}
		if ( is_string( $value ) ) {
			return mb_substr( trim( wp_strip_all_tags( $value ) ), 0, 1000 );
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( ! is_array( $value ) || count( $value ) > 60 ) {
			return null;
		}
		$out  = array();
		$list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		foreach ( $value as $key => $item ) {
			if ( ! $list && ( ! is_string( $key ) || ! preg_match( '/^(@context|@type|[A-Za-z]{1,40})$/', $key ) ) ) {
				return null;
			}
			if ( '@type' === $key && ( ! is_string( $item ) || ! in_array( $item, self::TYPES, true ) ) ) {
				return null;
			}
			if ( '@context' === $key && 'https://schema.org' !== $item ) {
				return null;
			}
			$clean = self::clean_value( $item, $depth + 1 );
			if ( null === $clean ) {
				return null;
			}
			if ( $list ) {
				$out[] = $clean;
			} else {
				$out[ $key ] = $clean;
			}
		}
		return $out;
	}

	/**
	 * What Arva SEO is told.
	 *
	 * @param string      $id      Request ID.
	 * @param string      $action  apply or undo.
	 * @param string      $outcome applied or refused.
	 * @param string|null $code    Why it was refused.
	 * @param string      $status  set, removed or skipped.
	 * @param string      $why     Why.
	 * @param string|null $other   The SEO plugin that already adds them.
	 * @return array<string, mixed>
	 */
	private static function result( string $id, string $action, string $outcome, ?string $code = null, string $status = 'skipped', string $why = 'invalid_markup', ?string $other = null ): array {
		$result = array(
			'schema_version' => '1.0',
			'request_id'     => $id,
			'action'         => in_array( $action, array( 'apply', 'undo' ), true ) ? $action : 'apply',
			'outcome'        => $outcome,
			'code'           => $code,
			'processed_at'   => Ids::iso(),
		);
		if ( 'applied' === $outcome ) {
			$result['status'] = $status;
			$result['why']    = $why;
			if ( null !== $other ) {
				$result['other_plugin'] = $other;
			}
		}
		return $result;
	}
}
