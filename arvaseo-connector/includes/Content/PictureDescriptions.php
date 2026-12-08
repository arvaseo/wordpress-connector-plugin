<?php
/**
 * Picture descriptions (alt text) from Arva SEO.
 *
 * @package ArvaSEO\Connector
 */

namespace ArvaSEO\Connector\Content;

use ArvaSEO\Connector\Api\ApiClient;
use ArvaSEO\Connector\Auth\TokenStore;
use ArvaSEO\Connector\Logging\AuditLogger;
use ArvaSEO\Connector\Settings;
use ArvaSEO\Connector\Support\Ids;

defined( 'ABSPATH' ) || exit;

/**
 * Off until an administrator ticks "Picture descriptions" in Settings (2.20.0). Arva SEO sends the
 * descriptions a person approved (up to 20 pictures a request), and this class puts them in two places:
 *
 * 1. A picture in the Media Library (found by its address, resized copies included) gets its
 *    "Alternative Text" (the _wp_attachment_image_alt field), and the earlier value is kept so an
 *    undo can put it back. A value someone else wrote since Arva SEO looked is never overwritten.
 * 2. Every picture, in the Library or not, gets an entry in a stored list (picture address without
 *    its size and extension, then the description). While the page is built, the filters below
 *    set the alt on a matching picture tag, so descriptions written straight into a post, a block
 *    or a builder's text are covered too, and nothing in the post's own content is rewritten.
 *
 * A filter only changes a tag whose alt is missing, or is still the poor description Arva SEO
 * looked at (it is sent along as "current"). A description anyone wrote after that stays. An empty
 * description means the picture is only decoration: alt="". An undo takes the entries off again and
 * puts earlier Library values back, except where they were changed since. Undo works even when the
 * switch has been turned off; new descriptions don't.
 */
final class PictureDescriptions {

	public const OPTION = 'arvaseo_connector_picture_descriptions';

	public const REQUESTS = 'arvaseo_connector_picture_requests';

	/** Most pictures in one request. */
	public const MAX_PICTURES = 20;

	/** Most pictures kept in the list. */
	public const MAX_ENTRIES = 2000;

	/** Longest description kept. */
	public const MAX_DESCRIPTION = 200;

	/** Request results remembered, so a request that is sent again gets the same answer. */
	public const REMEMBER = 40;

	/**
	 * The list, once per request.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $entries = null;

	/**
	 * Hooks. The filters do nothing until there is something in the list.
	 */
	public static function init(): void {
		add_filter( 'wp_get_attachment_image_attributes', array( self::class, 'attachment_attributes' ), 20, 1 );
		add_filter( 'wp_content_img_tag', array( self::class, 'content_tag' ), 20, 1 );
		add_filter( 'render_block', array( self::class, 'block' ), 20, 2 );
	}

	/**
	 * Forget the list held in memory (tests, and after a change).
	 */
	public static function reset(): void {
		self::$entries = null;
	}

	/**
	 * Whether an administrator allows new descriptions from Arva SEO.
	 */
	public static function allowed(): bool {
		return (bool) Settings::get( 'picture_updates' );
	}

	// ---------------------------------------------------------------- Requests from Arva SEO.

	/**
	 * Collect the requests waiting in Arva SEO and do them. Returns how many were handled.
	 */
	public static function poll(): int {
		$client  = ApiClient::instance();
		$pending = $client->site( 'GET', '/picture-requests/pending' );
		if ( ! $pending->ok() ) {
			return 0;
		}
		$count = 0;
		foreach ( array_slice( $pending->data(), 0, 5 ) as $request ) {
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
			ApiClient::instance()->site( 'POST', '/picture-requests/' . rawurlencode( $id ) . '/result', $result );
		}
		return $result;
	}

	/**
	 * Do one request (apply or undo). The same request sent again returns what it returned the
	 * first time, so nothing is done twice.
	 *
	 * @param array<string, mixed> $request Request.
	 * @return array<string, mixed> The result.
	 */
	public static function process( array $request ): array {
		$id     = isset( $request['request_id'] ) && is_string( $request['request_id'] ) ? $request['request_id'] : '';
		$action = $request['action'] ?? '';
		if ( ! preg_match( '/^[0-9A-Za-z]{26}$/', $id ) || ! in_array( $action, array( 'apply', 'undo' ), true ) || ! isset( $request['pictures'] ) || ! is_array( $request['pictures'] ) ) {
			return self::result( $id, is_string( $action ) ? $action : 'apply', 'refused', 'invalid', array() );
		}
		$done = get_option( self::REQUESTS, array() );
		$done = is_array( $done ) ? $done : array();
		if ( isset( $done[ $id ] ) && is_array( $done[ $id ] ) ) {
			return $done[ $id ];
		}
		$result = 'undo' === $action ? self::undo( $id, $request ) : self::apply( $id, $request );
		// Refusals aren't remembered: the same request may be sent again once the cause is gone.
		if ( 'applied' === $result['outcome'] ) {
			$done[ $id ] = $result;
			update_option( self::REQUESTS, array_slice( $done, -self::REMEMBER, null, true ), false );
		}
		return $result;
	}

	/**
	 * Put the descriptions in.
	 *
	 * @param string               $id      Request ID.
	 * @param array<string, mixed> $request Request.
	 * @return array<string, mixed>
	 */
	private static function apply( string $id, array $request ): array {
		if ( ! self::allowed() ) {
			return self::result( $id, 'apply', 'refused', 'picture_updates_not_allowed', array() );
		}
		$by       = self::name( $request['requested_by'] ?? null );
		$entries  = self::entries();
		$report   = array();
		$changed  = 0;
		$pictures = array_slice( array_values( $request['pictures'] ), 0, self::MAX_PICTURES );
		foreach ( $pictures as $picture ) {
			$one = self::apply_one( $id, $picture, $entries );
			if ( null === $one ) {
				continue;
			}
			$report[] = $one['report'];
			if ( 'skipped' !== $one['report']['status'] ) {
				++$changed;
			}
		}
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, -self::MAX_ENTRIES, null, true );
		}
		self::save( $entries );
		if ( $changed > 0 ) {
			AuditLogger::info(
				'pictures.described',
				sprintf(
					/* translators: 1: number of pictures, 2: person's name. */
					_n( 'Picture description set for %1$d picture, asked for in Arva SEO by %2$s.', 'Picture descriptions set for %1$d pictures, asked for in Arva SEO by %2$s.', $changed, 'arvaseo-connector' ),
					$changed,
					$by
				),
				array(
					'request_id' => $id,
					'pictures'   => $changed,
				)
			);
			self::pages_changed();
		}
		return self::result( $id, 'apply', 'applied', null, $report );
	}

	/**
	 * One picture of an apply request.
	 *
	 * @param string                              $id      Request ID.
	 * @param mixed                               $picture The picture as sent.
	 * @param array<string, array<string, mixed>> $entries The list, changed in place.
	 * @return array{report: array<string, mixed>}|null
	 */
	private static function apply_one( string $id, $picture, array &$entries ): ?array {
		if ( ! is_array( $picture ) || ! isset( $picture['key'], $picture['src'] ) || ! is_string( $picture['key'] ) || ! is_string( $picture['src'] ) ) {
			return null;
		}
		$key = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $picture['key'] ), 0, 64 );
		$say = static fn ( string $status, string $media = 'none' ): array => array(
			'report' => array(
				'key'    => $key,
				'status' => $status,
				'media'  => $media,
			),
		);
		if ( '' === $key || strlen( $picture['src'] ) > 2048 || ! self::on_this_site( $picture['src'] ) || ! is_string( $picture['description'] ?? null ) ) {
			return $say( 'skipped' );
		}
		$stem = self::stem( $picture['src'] );
		if ( '' === $stem ) {
			return $say( 'skipped' );
		}
		$description = mb_substr( trim( sanitize_text_field( $picture['description'] ) ), 0, self::MAX_DESCRIPTION );
		$current     = is_string( $picture['current'] ?? null ) ? mb_substr( trim( sanitize_text_field( $picture['current'] ) ), 0, self::MAX_DESCRIPTION ) : null;
		$entry       = array(
			'd' => $description,
			'c' => $current,
			'r' => $id,
			't' => time(),
		);

		// The Media Library's own field, when the picture is in it.
		$media      = 'not_in_library';
		$attachment = self::attachment_id( $picture['src'] );
		if ( $attachment > 0 ) {
			$had    = metadata_exists( 'post', $attachment, '_wp_attachment_image_alt' );
			$before = (string) get_post_meta( $attachment, '_wp_attachment_image_alt', true );
			// Only when it still says what Arva SEO looked at (or nothing): never over someone's newer words.
			if ( '' === $before || ( null !== $current && self::same( $before, $current ) ) ) {
				if ( $before === $description ) {
					$media = 'already';
				} else {
					update_post_meta( $attachment, '_wp_attachment_image_alt', wp_slash( $description ) );
					$entry['a'] = $attachment;
					$entry['b'] = $had ? $before : null;
					$entry['s'] = $description;
					$media      = 'set';
				}
			} else {
				$media = 'changed_since';
			}
		}
		$entries[ $stem ] = $entry;
		return $say( 'set', $media );
	}

	/**
	 * Take the descriptions of an earlier request off again.
	 *
	 * @param string               $id      Request ID.
	 * @param array<string, mixed> $request Request (the pictures to undo, as they were sent).
	 * @return array<string, mixed>
	 */
	private static function undo( string $id, array $request ): array {
		$entries  = self::entries();
		$of       = isset( $request['undoes'] ) && is_string( $request['undoes'] ) && preg_match( '/^[0-9A-Za-z]{26}$/', $request['undoes'] ) ? $request['undoes'] : '';
		$report   = array();
		$restored = 0;
		foreach ( array_slice( array_values( $request['pictures'] ), 0, self::MAX_PICTURES ) as $picture ) {
			if ( ! is_array( $picture ) || ! is_string( $picture['key'] ?? null ) || ! is_string( $picture['src'] ?? null ) ) {
				continue;
			}
			$key   = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $picture['key'] ), 0, 64 );
			$stem  = self::stem( $picture['src'] );
			$entry = $entries[ $stem ] ?? null;
			if ( ! is_array( $entry ) || ( '' !== $of && ( $entry['r'] ?? '' ) !== $of ) ) {
				$report[] = array(
					'key'    => $key,
					'status' => 'skipped',
					'media'  => 'none',
				);
				continue;
			}
			$media = 'none';
			if ( ! empty( $entry['a'] ) && array_key_exists( 's', $entry ) ) {
				$attachment = (int) $entry['a'];
				$now        = (string) get_post_meta( $attachment, '_wp_attachment_image_alt', true );
				if ( $now === (string) $entry['s'] ) {
					if ( null === ( $entry['b'] ?? null ) ) {
						delete_post_meta( $attachment, '_wp_attachment_image_alt' );
					} else {
						update_post_meta( $attachment, '_wp_attachment_image_alt', wp_slash( (string) $entry['b'] ) );
					}
					$media = 'restored';
					++$restored;
				} else {
					$media = 'changed_since';
				}
			}
			unset( $entries[ $stem ] );
			$report[] = array(
				'key'    => $key,
				'status' => 'removed',
				'media'  => $media,
			);
		}
		self::save( $entries );
		AuditLogger::info(
			'pictures.undone',
			__( 'Picture descriptions from Arva SEO were taken off again.', 'arvaseo-connector' ),
			array(
				'request_id' => $id,
				'restored'   => $restored,
			)
		);
		self::pages_changed();
		return self::result( $id, 'undo', 'applied', null, $report );
	}

	/**
	 * What Arva SEO is told.
	 *
	 * @param string                           $id       Request ID.
	 * @param string                           $action   apply or undo.
	 * @param string                           $outcome  applied or refused.
	 * @param string|null                      $code     Why it was refused.
	 * @param array<int, array<string, mixed>> $pictures What happened to each picture.
	 * @return array<string, mixed>
	 */
	private static function result( string $id, string $action, string $outcome, ?string $code, array $pictures ): array {
		return array(
			'schema_version' => '1.0',
			'request_id'     => $id,
			'action'         => in_array( $action, array( 'apply', 'undo' ), true ) ? $action : 'apply',
			'outcome'        => $outcome,
			'code'           => $code,
			'pictures'       => $pictures,
			'processed_at'   => Ids::iso(),
		);
	}

	// ---------------------------------------------------------------- The filters.

	/**
	 * A picture printed through WordPress's attachment functions (featured images, galleries,
	 * theme code).
	 *
	 * @param mixed $attr Attributes (src, alt and so on).
	 * @return mixed
	 */
	public static function attachment_attributes( $attr ) {
		if ( ! is_array( $attr ) || is_admin() || ! isset( $attr['src'] ) || ! is_string( $attr['src'] ) ) {
			return $attr;
		}
		$entry = self::entry_for( $attr['src'] );
		if ( null === $entry ) {
			return $attr;
		}
		$alt = isset( $attr['alt'] ) && is_string( $attr['alt'] ) ? $attr['alt'] : null;
		$new = self::new_alt( $alt, $entry, true );
		if ( null !== $new ) {
			$attr['alt'] = $new;
		}
		return $attr;
	}

	/**
	 * A picture tag in post content (WordPress 6.0 and later runs every tag in the content through this).
	 *
	 * @param mixed $html The tag.
	 * @return mixed
	 */
	public static function content_tag( $html ) {
		return is_string( $html ) ? self::tags( $html ) : $html;
	}

	/**
	 * A picture block, wherever it is printed (also in block templates and widgets).
	 *
	 * @param mixed $html  The block's HTML.
	 * @param mixed $block The block.
	 * @return mixed
	 */
	public static function block( $html, $block = null ) {
		if ( ! is_string( $html ) || ! is_array( $block ) || ! in_array( $block['blockName'] ?? '', array( 'core/image', 'core/post-featured-image' ), true ) ) {
			return $html;
		}
		return self::tags( $html );
	}

	/**
	 * Set the alt on every matching picture tag in a piece of HTML.
	 *
	 * @param string $html HTML.
	 */
	public static function tags( string $html ): string {
		if ( is_admin() || false === stripos( $html, '<img' ) || array() === self::entries() ) {
			return $html;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$src = '';
			foreach ( array( 'src', 'data-src', 'data-lazy-src', 'data-orig-src' ) as $name ) {
				$value = $processor->get_attribute( $name );
				if ( is_string( $value ) && '' !== $value && 0 !== strpos( $value, 'data:' ) ) {
					$src = $value;
					break;
				}
			}
			$entry = '' === $src ? null : self::entry_for( $src );
			if ( null === $entry ) {
				continue;
			}
			$alt = $processor->get_attribute( 'alt' );
			$new = self::new_alt( is_string( $alt ) ? $alt : ( true === $alt ? '' : null ), $entry, false );
			if ( null !== $new ) {
				$processor->set_attribute( 'alt', $new );
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * The alt a picture should have, or null to leave it as it is.
	 *
	 * @param string|null          $alt     The alt it has now (null: no alt at all).
	 * @param array<string, mixed> $entry   What Arva SEO set for it.
	 * @param bool                 $library Printed from the Media Library's field, which is "" when it has none.
	 */
	public static function new_alt( ?string $alt, array $entry, bool $library ): ?string {
		if ( ! self::allowed() ) {
			return null;
		}
		$description = (string) ( $entry['d'] ?? '' );
		if ( null !== $alt && self::same( $alt, $description ) ) {
			return null;
		}
		$current = $entry['c'] ?? null;
		if ( null === $current ) {
			// Arva SEO saw no alt at all. A Library picture with no words reads as "" here, and is its own to set.
			return ( null === $alt || ( $library && '' === $alt ) ) ? $description : null;
		}
		return null !== $alt && self::same( $alt, (string) $current ) ? $description : null;
	}

	// ---------------------------------------------------------------- Finding pictures.

	/**
	 * What is stored for a picture address, if anything.
	 *
	 * @param string $src Picture address.
	 * @return array<string, mixed>|null
	 */
	private static function entry_for( string $src ): ?array {
		$entries = self::entries();
		if ( array() === $entries ) {
			return null;
		}
		$stem = self::stem( $src );
		return '' !== $stem && isset( $entries[ $stem ] ) && is_array( $entries[ $stem ] ) ? $entries[ $stem ] : null;
	}

	/**
	 * The stored list.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function entries(): array {
		if ( null === self::$entries ) {
			$stored        = get_option( self::OPTION, array() );
			self::$entries = is_array( $stored ) ? $stored : array();
		}
		return self::$entries;
	}

	/**
	 * Keep the list.
	 *
	 * @param array<string, array<string, mixed>> $entries The list.
	 */
	private static function save( array $entries ): void {
		self::$entries = $entries;
		if ( array() === $entries ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $entries, false );
	}

	/**
	 * A picture's address without its host, query, size ("-300x200", "-scaled", "-e1700000000000"),
	 * extension and a WebP or AVIF copy's extra extension, lower case: the same for every copy of it.
	 *
	 * @param string $src Picture address.
	 */
	public static function stem( string $src ): string {
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		$path = strtolower( rawurldecode( $path ) );
		$path = (string) preg_replace( '#^.*?/wp-content/#', '', $path );
		$path = trim( $path, '/' );
		$path = (string) preg_replace( '/\.(webp|avif)$/', '', $path );
		$path = (string) preg_replace( '/\.[a-z0-9]{2,5}$/', '', $path );
		$path = (string) preg_replace( '/-(\d+x\d+|scaled|e\d{10,13})$/', '', $path );
		$path = (string) preg_replace( '/-(\d+x\d+|scaled)$/', '', $path );
		return strlen( $path ) > 255 ? '' : $path;
	}

	/**
	 * The Media Library picture at an address (a resized copy finds the original), or 0.
	 *
	 * @param string $src Picture address.
	 */
	private static function attachment_id( string $src ): int {
		$id = (int) attachment_url_to_postid( $src );
		if ( $id > 0 ) {
			return $id;
		}
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		$base = (string) preg_replace( '/-(\d+x\d+|scaled|e\d{10,13})(\.[a-z0-9]{2,5})$/i', '$2', $path );
		$base = (string) preg_replace( '/\.(webp|avif)$/i', '', $base );
		if ( $base === $path ) {
			return 0;
		}
		$parts = wp_parse_url( $src );
		$url   = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . $base;
		return (int) attachment_url_to_postid( $url );
	}

	/**
	 * Whether an address is on this site (the same host, with or without www).
	 *
	 * @param string $src Address.
	 */
	private static function on_this_site( string $src ): bool {
		$host = static fn ( string $h ): string => (string) preg_replace( '/^www\./', '', strtolower( $h ) );
		$mine = $host( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$them = $host( (string) wp_parse_url( $src, PHP_URL_HOST ) );
		return '' !== $them && ( $them === $mine || $them === $host( (string) wp_parse_url( site_url( '/' ), PHP_URL_HOST ) ) );
	}

	/**
	 * Two descriptions are the same when only their spacing, case or entities differ.
	 *
	 * @param string $a One.
	 * @param string $b The other.
	 */
	private static function same( string $a, string $b ): bool {
		$clean = static fn ( string $v ): string => mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
		$a     = $clean( $a );
		$b     = $clean( $b );
		return $a === $b || ( mb_strlen( $b ) >= self::MAX_DESCRIPTION && 0 === strpos( $a, $b ) );
	}

	/**
	 * Visitors get new alt text: page caches clear their copies.
	 */
	private static function pages_changed(): void {
		\ArvaSEO\Connector\Speed\Fixes::pages_changed( 'site' );
		/**
		 * After Arva SEO set or took off picture descriptions.
		 */
		do_action( 'arvaseo_connector_picture_descriptions_changed' );
	}

	/**
	 * A person's name from Arva SEO, as plain text.
	 *
	 * @param mixed $name Name.
	 */
	private static function name( $name ): string {
		$name = is_string( $name ) ? trim( wp_strip_all_tags( $name ) ) : '';
		return '' !== $name ? mb_substr( $name, 0, 80 ) : __( 'someone on your team', 'arvaseo-connector' );
	}
}
