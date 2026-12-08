<?php
/**
 * Links between pages, put inside page text after a person approved them in Arva SEO.
 *
 * @package ArvaSEO\Connector
 */

namespace ArvaSEO\Connector\Content;

use ArvaSEO\Connector\Api\ApiClient;
use ArvaSEO\Connector\Logging\AuditLogger;
use ArvaSEO\Connector\Settings;
use ArvaSEO\Connector\Support\Ids;

defined( 'ABSPATH' ) || exit;

/**
 * Off until an administrator ticks "Links between pages" in Settings (2.20.0). Arva SEO sends up to
 * five approved links: the page they go on, the sentence, the words to link and the page they point
 * to. For each one this:
 *
 * - finds the page (published posts, pages and the types allowed in Settings), and refuses a page
 *   built with a page builder, a password-protected page, or one someone is editing right now;
 * - finds the sentence in the page text word for word (spacing, entities and curly or straight
 *   quotes don't matter), inside one text run of a paragraph, heading, list, quote, table or classic
 *   text, never inside a link, script, style, code, button or shortcode, and never in a block it
 *   can't safely edit;
 * - puts `<a href="...">` around the first match of the words inside that sentence, and nothing else
 *   in the content changes;
 * - keeps a revision, and stores what an undo needs.
 *
 * Undo takes out only a link it added, and only where the text around it is still exactly as it was
 * left. Undo works even when the switch has been turned off; new links don't.
 */
final class PageLinks {

	public const OPTION = 'arvaseo_connector_page_links';

	public const REQUESTS = 'arvaseo_connector_link_requests';

	public const MAX_LINKS = 5;

	public const REMEMBER = 40;

	/** Characters of the text before and after a link that are kept to recognise it on undo. */
	private const CONTEXT = 48;

	/** Blocks whose text can take a link without breaking the block. */
	private const EDITABLE_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/list-item', 'core/list', 'core/quote', 'core/pullquote', 'core/table', 'core/details', 'core/freeform' );

	/** Elements whose text never gets a link. */
	private const NO_LINK_ELEMENTS = array( 'a', 'script', 'style', 'textarea', 'button', 'select', 'option', 'code', 'pre', 'noscript', 'svg', 'iframe', 'label' );

	/**
	 * Whether an administrator allows new links from Arva SEO.
	 */
	public static function allowed(): bool {
		return (bool) Settings::get( 'link_updates' );
	}

	// ---------------------------------------------------------------- Requests from Arva SEO.

	/**
	 * Collect the requests waiting in Arva SEO and do them. Returns how many were handled.
	 */
	public static function poll(): int {
		$pending = ApiClient::instance()->site( 'GET', '/link-requests/pending' );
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
			ApiClient::instance()->site( 'POST', '/link-requests/' . rawurlencode( $id ) . '/result', $result );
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
		if ( ! preg_match( '/^[0-9A-Za-z]{26}$/', $id ) || ! in_array( $action, array( 'apply', 'undo' ), true ) || ! isset( $request['links'] ) || ! is_array( $request['links'] ) ) {
			return self::result( $id, is_string( $action ) ? $action : 'apply', 'refused', 'invalid', array() );
		}
		$done = get_option( self::REQUESTS, array() );
		$done = is_array( $done ) ? $done : array();
		if ( isset( $done[ $id ] ) && is_array( $done[ $id ] ) ) {
			return $done[ $id ];
		}
		if ( 'apply' === $action && ! self::allowed() ) {
			return self::result( $id, 'apply', 'refused', 'link_updates_not_allowed', array() );
		}
		$result = 'undo' === $action ? self::undo( $id, $request ) : self::apply( $id, $request );
		if ( 'applied' === $result['outcome'] ) {
			$done[ $id ] = $result;
			update_option( self::REQUESTS, array_slice( $done, -self::REMEMBER, null, true ), false );
		}
		return $result;
	}

	/**
	 * Add the links.
	 *
	 * @param string               $id      Request ID.
	 * @param array<string, mixed> $request Request.
	 * @return array<string, mixed>
	 */
	private static function apply( string $id, array $request ): array {
		$entries = self::entries();
		$report  = array();
		$added   = 0;
		foreach ( array_slice( array_values( $request['links'] ), 0, self::MAX_LINKS ) as $link ) {
			if ( ! is_array( $link ) || ! is_string( $link['key'] ?? null ) ) {
				continue;
			}
			$key = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $link['key'] ), 0, 64 );
			if ( '' === $key ) {
				continue;
			}
			$one = self::add_one( $id, $link );
			if ( isset( $one['entry'] ) ) {
				$entries[ $id . ':' . $key ] = $one['entry'];
				++$added;
			}
			$report[] = array(
				'key'    => $key,
				'status' => $one['status'],
				'why'    => $one['why'],
			);
		}
		self::save( array_slice( $entries, -200, null, true ) );
		if ( $added > 0 ) {
			AuditLogger::info(
				'links.added',
				sprintf(
					/* translators: 1: number of links, 2: person's name. */
					_n( 'Link added inside page text, asked for in Arva SEO by %2$s (%1$d).', 'Links added inside page text, asked for in Arva SEO by %2$s (%1$d).', $added, 'arvaseo-connector' ),
					$added,
					self::name( $request['requested_by'] ?? null )
				),
				array(
					'request_id' => $id,
					'links'      => $added,
				)
			);
		}
		return self::result( $id, 'apply', 'applied', null, $report );
	}

	/**
	 * One link of an apply request.
	 *
	 * @param string               $id   Request ID.
	 * @param array<string, mixed> $link The link as sent.
	 * @return array{status: string, why: string, entry?: array<string, mixed>}
	 */
	private static function add_one( string $id, array $link ): array {
		$skip = static fn ( string $why ): array => array(
			'status' => 'skipped',
			'why'    => $why,
		);
		$from = is_string( $link['from_url'] ?? null ) ? $link['from_url'] : '';
		$to   = is_string( $link['to_url'] ?? null ) ? $link['to_url'] : '';
		$text = is_string( $link['text'] ?? null ) ? trim( $link['text'] ) : '';
		$sent = is_string( $link['sentence'] ?? null ) ? trim( $link['sentence'] ) : '';
		if ( '' === $from || '' === $text || '' === $sent || strlen( $from ) > 2048 || strlen( $to ) > 2048 || mb_strlen( $text ) > 200 || mb_strlen( $sent ) > 500
			|| ! self::on_this_site( $from ) || ! self::on_this_site( $to ) || ! in_array( strtolower( (string) wp_parse_url( $to, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			return $skip( 'invalid_link' );
		}
		$post_id = (int) url_to_postid( $from );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return $skip( 'post_not_found' );
		}
		$types = array_unique( array_merge( array( 'post', 'page' ), (array) Settings::get( 'allowed_post_types' ) ) );
		if ( 'publish' !== $post->post_status || '' !== $post->post_password || ! in_array( $post->post_type, $types, true ) ) {
			return $skip( 'not_published' );
		}
		if ( self::is_builder_page( $post ) ) {
			return $skip( 'page_builder' );
		}
		if ( self::locked( $post->ID ) ) {
			return $skip( 'locked' );
		}
		$found = self::insert( (string) $post->post_content, $text, $sent, $to );
		if ( isset( $found['why'] ) ) {
			return $skip( $found['why'] );
		}
		// A revision of the page as it is now, so the earlier text is always one click away.
		if ( function_exists( 'wp_revisions_enabled' ) && wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $post->ID );
		}
		if ( ! self::save_content( $post->ID, $found['content'] ) ) {
			return $skip( 'failed' );
		}
		return array(
			'status' => 'added',
			'why'    => 'added',
			'entry'  => array(
				'p' => $post->ID,
				'r' => $id,
				'b' => $found['before'],
				'o' => $found['original'],
				'a' => $found['after'],
				'f' => $found['following'],
				'l' => $found['link'],
				't' => time(),
			),
		);
	}

	/**
	 * Put the link into the content. Pure: no WordPress state, so it can be tested on its own.
	 *
	 * @param string $content Post content (block markup or classic).
	 * @param string $text    The words to link.
	 * @param string $sentence The sentence they sit in.
	 * @param string $url     Where the link goes.
	 * @return array{content: string, before: string, original: string, after: string, following: string, link: string}|array{why: string}
	 */
	public static function insert( string $content, string $text, string $sentence, string $url ): array {
		$tokens = self::tokenise( $content );
		$want   = self::fold( $sentence )['text'];
		$words  = self::fold( $text )['text'];
		if ( '' === $want || '' === $words ) {
			return array( 'why' => 'sentence_not_found' );
		}
		$saw_linked = false;
		$saw_block  = false;
		$blocks     = array();
		$stack      = array();
		foreach ( $tokens as $token ) {
			$raw = $token['raw'];
			if ( 'comment' === $token['type'] ) {
				if ( preg_match( '#^<!--\s*(/)?wp:([a-z0-9_-]+(?:/[a-z0-9_-]+)?)#', $raw, $m ) ) {
					$name = false === strpos( $m[2], '/' ) ? 'core/' . $m[2] : $m[2];
					if ( '/' === $m[1] ) {
						array_pop( $blocks );
					} elseif ( '/-->' !== substr( $raw, -4 ) ) {
						$blocks[] = $name;
					}
				}
			} elseif ( 'tag' === $token['type'] ) {
				if ( preg_match( '#^<(/?)([a-zA-Z][a-zA-Z0-9]*)#', $raw, $m ) ) {
					$tag = strtolower( $m[2] );
					if ( in_array( $tag, self::NO_LINK_ELEMENTS, true ) ) {
						if ( '' === $m[1] && '/>' !== substr( $raw, -2 ) ) {
							$stack[] = $tag;
						} elseif ( '/' === $m[1] ) {
							$at = array_search( $tag, array_reverse( $stack, true ), true );
							if ( false !== $at ) {
								$stack = array_slice( $stack, 0, (int) $at );
							}
						}
					}
				}
			} elseif ( 'text' === $token['type'] && '' !== trim( $raw ) ) {
				$folded = self::fold( $raw );
				$at     = mb_strpos( $folded['text'], $want );
				if ( false !== $at ) {
					if ( array() !== $stack ) {
						$saw_linked = $saw_linked || in_array( 'a', $stack, true );
						if ( ! in_array( 'a', $stack, true ) ) {
							$saw_block = true;
						}
						continue;
					}
					if ( array() !== $blocks && ! in_array( end( $blocks ), self::EDITABLE_BLOCKS, true ) ) {
						$saw_block = true;
						continue;
					}
					$inside = mb_strpos( mb_substr( $folded['text'], $at, mb_strlen( $want ) ), $words );
					if ( false === $inside ) {
						continue;
					}
					$start = $at + $inside;
					$end   = $start + mb_strlen( $words );
					// Whole words only.
					$prev = $start > 0 ? mb_substr( $folded['text'], $start - 1, 1 ) : '';
					$next = mb_substr( $folded['text'], $end, 1 );
					if ( ( '' !== $prev && preg_match( '/[\p{L}\p{N}]/u', $prev ) ) || ( '' !== $next && preg_match( '/[\p{L}\p{N}]/u', $next ) ) ) {
						continue;
					}
					$raw_start = $folded['start'][ $start ];
					$raw_end   = $folded['end'][ $end - 1 ];
					$piece     = substr( $raw, $raw_start, $raw_end - $raw_start );
					if ( false !== strpbrk( $piece, '[]' ) ) {
						$saw_block = true;
						continue;
					}
					$link      = '<a href="' . esc_url( $url ) . '">' . $piece . '</a>';
					$abs_start = $token['offset'] + $raw_start;
					$new       = substr( $content, 0, $abs_start ) . $link . substr( $content, $token['offset'] + $raw_end );
					return array(
						'content'   => $new,
						'before'    => substr( $content, max( 0, $abs_start - self::CONTEXT ), min( self::CONTEXT, $abs_start ) ),
						'original'  => $piece,
						'after'     => $link,
						'following' => substr( $content, $token['offset'] + $raw_end, self::CONTEXT ),
						'link'      => $link,
					);
				}
			}
		}
		if ( $saw_linked || self::words_in_a_link( $tokens, $want, $words ) ) {
			return array( 'why' => 'already_linked' );
		}
		return array( 'why' => $saw_block ? 'block_not_editable' : 'sentence_not_found' );
	}

	/**
	 * Whether the sentence is on the page across inline tags (bold, a link...) with the words inside a link.
	 *
	 * @param array<int, array{type: string, raw: string, offset: int}> $tokens   Content tokens.
	 * @param string                                                    $sentence Folded sentence.
	 * @param string                                                    $words    Folded words.
	 */
	private static function words_in_a_link( array $tokens, string $sentence, string $words ): bool {
		$text  = '';
		$links = array();
		$depth = 0;
		foreach ( $tokens as $token ) {
			if ( 'tag' === $token['type'] && preg_match( '#^<(/?)([a-zA-Z][a-zA-Z0-9]*)#', $token['raw'], $m ) ) {
				$tag = strtolower( $m[2] );
				if ( 'a' === $tag ) {
					$depth = max( 0, $depth + ( '/' === $m[1] ? -1 : 1 ) );
				} elseif ( ! in_array( $tag, array( 'strong', 'em', 'b', 'i', 'span', 'u', 'mark', 'small', 'sub', 'sup' ), true ) ) {
					$text   .= ' ';
					$links[] = false;
				}
			} elseif ( 'text' === $token['type'] ) {
				$folded = self::fold( $token['raw'] )['text'];
				$text  .= $folded;
				foreach ( preg_split( '//u', $folded, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $unused ) {
					$links[] = $depth > 0;
				}
			}
		}
		// The two arrays line up one character each, except where a block boundary added a space.
		$at = mb_strpos( $text, $sentence );
		if ( false === $at ) {
			return false;
		}
		$in = mb_strpos( mb_substr( $text, $at, mb_strlen( $sentence ) ), $words );
		if ( false === $in ) {
			return false;
		}
		$last = $at + $in + mb_strlen( $words );
		for ( $i = $at + $in; $i < $last; $i++ ) {
			if ( ! empty( $links[ $i ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Take the links of an earlier request out again.
	 *
	 * @param string               $id      Request ID.
	 * @param array<string, mixed> $request Request (the links to take out, as they were sent).
	 * @return array<string, mixed>
	 */
	private static function undo( string $id, array $request ): array {
		$entries = self::entries();
		$of      = isset( $request['undoes'] ) && is_string( $request['undoes'] ) && preg_match( '/^[0-9A-Za-z]{26}$/', $request['undoes'] ) ? $request['undoes'] : '';
		$report  = array();
		$removed = 0;
		foreach ( array_slice( array_values( $request['links'] ), 0, self::MAX_LINKS ) as $link ) {
			if ( ! is_array( $link ) || ! is_string( $link['key'] ?? null ) ) {
				continue;
			}
			$key   = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $link['key'] ), 0, 64 );
			$slot  = $of . ':' . $key;
			$entry = '' !== $of ? ( $entries[ $slot ] ?? null ) : null;
			if ( ! is_array( $entry ) ) {
				$report[] = array(
					'key'    => $key,
					'status' => 'skipped',
					'why'    => 'not_ours',
				);
				continue;
			}
			$post = get_post( (int) $entry['p'] );
			$why  = 'changed_since';
			if ( $post instanceof \WP_Post ) {
				$needle = (string) $entry['b'] . (string) $entry['a'] . (string) $entry['f'];
				$body   = (string) $post->post_content;
				if ( 1 === substr_count( $body, $needle ) ) {
					$fixed = str_replace( $needle, (string) $entry['b'] . (string) $entry['o'] . (string) $entry['f'], $body );
					if ( self::save_content( $post->ID, $fixed ) ) {
						$why = 'removed';
						++$removed;
					} else {
						$why = 'changed_since';
					}
				}
			}
			unset( $entries[ $slot ] );
			$report[] = array(
				'key'    => $key,
				'status' => 'removed' === $why ? 'removed' : 'skipped',
				'why'    => $why,
			);
		}
		self::save( $entries );
		AuditLogger::info(
			'links.undone',
			__( 'Links Arva SEO added inside page text were taken out again.', 'arvaseo-connector' ),
			array(
				'request_id' => $id,
				'removed'    => $removed,
			)
		);
		return self::result( $id, 'undo', 'applied', null, $report );
	}

	// ---------------------------------------------------------------- Reading the content.

	/**
	 * Split content into comments, tags and text, keeping every byte.
	 *
	 * @param string $content Content.
	 * @return array<int, array{type: string, raw: string, offset: int}>
	 */
	private static function tokenise( string $content ): array {
		$parts  = preg_split( '/(<!--.*?-->|<[a-zA-Z\/][^>]*>)/s', $content, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$parts  = false === $parts ? array() : $parts;
		$out    = array();
		$offset = 0;
		foreach ( $parts as $part ) {
			if ( 0 === strpos( $part, '<!--' ) ) {
				$type = 'comment';
			} elseif ( '<' === $part[0] && isset( $part[1] ) && preg_match( '/[a-zA-Z\/]/', $part[1] ) && '>' === substr( $part, -1 ) ) {
				$type = 'tag';
			} else {
				$type = 'text';
			}
			$out[]   = array(
				'type'   => $type,
				'raw'    => $part,
				'offset' => $offset,
			);
			$offset += strlen( $part );
		}
		return $out;
	}

	/**
	 * A text run as plain characters: entities decoded, curly quotes, dashes and spaces made
	 * straight, runs of white space made one space. Each character remembers where it came from.
	 *
	 * @param string $raw Text as written in the content.
	 * @return array{text: string, start: array<int, int>, end: array<int, int>}
	 */
	public static function fold( string $raw ): array {
		$map   = array(
			"\u{2018}" => "'",
			"\u{2019}" => "'",
			"\u{201A}" => "'",
			"\u{201B}" => "'",
			"\u{201C}" => '"',
			"\u{201D}" => '"',
			"\u{201E}" => '"',
			"\u{2013}" => '-',
			"\u{2014}" => '-',
			"\u{2212}" => '-',
			"\u{00A0}" => ' ',
			"\u{2009}" => ' ',
			"\u{202F}" => ' ',
			"\u{2026}" => '...',
		);
		$text  = '';
		$start = array();
		$end   = array();
		$space = false;
		preg_match_all( '/&(?:#\d+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]+);|\s+|./su', $raw, $m, PREG_OFFSET_CAPTURE );
		foreach ( $m[0] as $hit ) {
			list( $token, $at ) = $hit;
			$to                 = $at + strlen( $token );
			$char               = '&' === $token[0] && strlen( $token ) > 1 ? html_entity_decode( $token, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $token;
			$char               = $map[ $char ] ?? $char;
			if ( '' !== $char && preg_match( '/^\s+$/u', $char ) ) {
				if ( $space ) {
					$end[ count( $end ) - 1 ] = $to;
					continue;
				}
				$space = true;
				$char  = ' ';
			} else {
				$space = false;
			}
			foreach ( preg_split( '//u', $char, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $one ) {
				$text   .= $one;
				$start[] = $at;
				$end[]   = $to;
			}
		}
		return array(
			'text'  => $text,
			'start' => $start,
			'end'   => $end,
		);
	}

	/**
	 * Whether a page is built with a page builder, whose own data (not post_content) is what shows.
	 *
	 * @param \WP_Post $post The page.
	 */
	private static function is_builder_page( \WP_Post $post ): bool {
		$meta = array( '_elementor_data', '_elementor_edit_mode', '_fl_builder_data', 'ct_builder_json', 'ct_builder_shortcodes', '_bricks_page_content_2', 'breakdance_data', '_brizy_post_hash', '_wpb_vc_js_status' );
		foreach ( $meta as $key ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( '' !== $value && false !== $value && null !== $value && 'false' !== $value ) {
				return true;
			}
		}
		if ( 'on' === get_post_meta( $post->ID, '_et_pb_use_builder', true ) ) {
			return true;
		}
		$builder = (bool) preg_match( '/\[(et_pb_|vc_row|fusion_builder|cs_|us_|vc_column|av_section)/', $post->post_content );
		return (bool) apply_filters( 'arvaseo_connector_links_page_builder', $builder, $post );
	}

	/**
	 * Whether someone has the page open in the editor (WordPress's edit lock, 150 seconds).
	 *
	 * @param int $post_id Post ID.
	 */
	private static function locked( int $post_id ): bool {
		$lock = get_post_meta( $post_id, '_edit_lock', true );
		if ( ! is_string( $lock ) || false === strpos( $lock, ':' ) ) {
			return false;
		}
		list( $time ) = explode( ':', $lock );
		return (int) $time > time() - 150;
	}

	/**
	 * Save the content, without WordPress's content filters stripping things the page already had
	 * (this runs with no signed-in user).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content New content.
	 */
	private static function save_content( int $post_id, string $content ): bool {
		$had_kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $had_kses ) {
			kses_remove_filters();
		}
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => $content,
				)
			),
			true
		);
		if ( $had_kses ) {
			kses_init_filters();
		}
		if ( is_wp_error( $result ) || 0 === $result ) {
			return false;
		}
		\ArvaSEO\Connector\Speed\Fixes::pages_changed( 'site' );
		/**
		 * After Arva SEO added or took out a link inside a page's text.
		 *
		 * @param int $post_id Post ID.
		 */
		do_action( 'arvaseo_connector_page_links_changed', $post_id );
		return true;
	}

	// ---------------------------------------------------------------- Stored list.

	/**
	 * What was added, for undo.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function entries(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Keep the list.
	 *
	 * @param array<string, array<string, mixed>> $entries The list.
	 */
	private static function save( array $entries ): void {
		if ( array() === $entries ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $entries, false );
	}

	/**
	 * What Arva SEO is told.
	 *
	 * @param string                           $id      Request ID.
	 * @param string                           $action  apply or undo.
	 * @param string                           $outcome applied or refused.
	 * @param string|null                      $code    Why it was refused.
	 * @param array<int, array<string, mixed>> $links   What happened to each link.
	 * @return array<string, mixed>
	 */
	private static function result( string $id, string $action, string $outcome, ?string $code, array $links ): array {
		return array(
			'schema_version' => '1.0',
			'request_id'     => $id,
			'action'         => in_array( $action, array( 'apply', 'undo' ), true ) ? $action : 'apply',
			'outcome'        => $outcome,
			'code'           => $code,
			'links'          => $links,
			'processed_at'   => Ids::iso(),
		);
	}

	/**
	 * Whether an address is on this site (the same host, with or without www).
	 *
	 * @param string $url Address.
	 */
	private static function on_this_site( string $url ): bool {
		$host = static fn ( string $h ): string => (string) preg_replace( '/^www\./', '', strtolower( $h ) );
		$mine = $host( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$them = $host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' !== $them && $them === $mine;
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
