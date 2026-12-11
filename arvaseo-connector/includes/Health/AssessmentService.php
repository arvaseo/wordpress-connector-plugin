<?php
/**
 * Arva SEO's assessment, shown read-only in WordPress.
 *
 * @package ArvaSEO\Connector
 */

namespace ArvaSEO\Connector\Health;

use ArvaSEO\Connector\Api\ApiClient;
use ArvaSEO\Connector\Auth\TokenStore;
use ArvaSEO\Connector\Logging\AuditLogger;
use ArvaSEO\Connector\Sync\SyncState;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches the assessment and keeps a sanitized copy. Everything in it is display data: plain
 * text only (no markup is kept), only known fields, enums checked, links only into the Arva SEO
 * app. Nothing in a finding or its guidance is ever run or changes this site. After a disconnect,
 * or when the evidence it rests on is old, it is shown as stale, never as current.
 */
final class AssessmentService {

	private const OPTION = 'arvaseo_connector_assessment';

	private const ENUMS = array(
		'category'          => array( 'core', 'extensions', 'runtime', 'security', 'reliability', 'performance', 'seo' ),
		'finding_status'    => array( 'open', 'needs_verification', 'in_progress', 'snoozed', 'dismissed', 'accepted_risk', 'resolved' ),
		'freshness_status'  => array( 'current', 'stale', 'expired', 'superseded' ),
		'assessed_severity' => array( 'critical', 'high', 'medium', 'low', 'informational' ),
		'confidence'        => array( 'high', 'medium', 'low' ),
		'workflow_priority' => array( 'urgent', 'high', 'normal', 'low', 'none' ),
	);

	/**
	 * Fetch the latest assessment.
	 */
	public static function refresh(): bool {
		if ( ! TokenStore::is_connected() || ! TokenStore::has_scope( 'health-assessment:read' ) ) {
			return false;
		}
		$response = ApiClient::instance()->site( 'GET', '/assessment' );
		if ( ! $response->ok() ) {
			SyncState::failure( 'assessment', $response );
			return false;
		}
		$data = $response->data();
		if ( ( $data['schema_version'] ?? '' ) !== '1.0' || ( $data['site_registration_id'] ?? '' ) !== TokenStore::site_id() ) {
			AuditLogger::warning( 'assessment.rejected', __( 'Ignored an assessment that didn’t match this site or schema.', 'arvaseo-connector' ) );
			return false;
		}
		$findings = array();
		foreach ( array_slice( (array) ( $data['findings'] ?? array() ), 0, 200 ) as $finding ) {
			$clean = is_array( $finding ) ? self::finding( $finding ) : null;
			if ( null !== $clean ) {
				$findings[] = $clean;
			}
		}
		update_option(
			self::OPTION,
			array(
				'fetched_at'         => time(),
				'snapshot_id'        => is_string( $data['snapshot_id'] ?? null ) ? sanitize_text_field( $data['snapshot_id'] ) : null,
				'rules_version'      => is_string( $data['rules_version'] ?? null ) ? sanitize_text_field( $data['rules_version'] ) : null,
				'assessed_at'        => is_string( $data['assessed_at'] ?? null ) ? sanitize_text_field( $data['assessed_at'] ) : null,
				'generated_at'       => is_string( $data['generated_at'] ?? null ) ? sanitize_text_field( $data['generated_at'] ) : null,
				'data_freshness'     => in_array( $data['data_freshness'] ?? '', array( 'current', 'stale', 'expired', 'none' ), true ) ? $data['data_freshness'] : 'none',
				'assessment_pending' => ! empty( $data['assessment_pending'] ),
				'vulnerability'      => self::text( $data['vulnerability_assessment']['reason'] ?? '', 300 ),
				'findings'           => $findings,
				'app_url'            => ApiClient::app_link( $data['app_url'] ?? null ),
				// The homepage's latest phone test, for the PageSpeed fixes page (1.3.0+).
				'pagespeed'          => self::clean_pagespeed( $data['pagespeed'] ?? null ),
				// Every tested page's main image, for Show the main image first (2.7.0+).
				'main_images'        => self::clean_main_images( $data['main_images'] ?? null ),
				'stale'              => false,
			),
			false
		);
		SyncState::success( 'assessment', array( 'count' => count( $findings ) ) );
		return true;
	}

	/**
	 * The stored assessment with its display freshness.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get(): ?array {
		$value = get_option( self::OPTION );
		if ( ! is_array( $value ) ) {
			return null;
		}
		$latest_upload              = SyncState::get( 'health' )['id'] ?? null;
		$value['display_freshness'] = match ( true ) {
			! empty( $value['stale'] ) || ! TokenStore::is_connected() => 'stale',
			null !== $latest_upload && null !== $value['snapshot_id'] && $latest_upload !== $value['snapshot_id'] => 'superseded',
			(int) $value['fetched_at'] < time() - 2 * DAY_IN_SECONDS => 'stale',
			default => (string) $value['data_freshness'],
		};
		return $value;
	}

	/**
	 * The homepage's latest phone PageSpeed test, as Arva SEO last reported it (lcp_image is
	 * missing from tests stored before 1.5.0, lcp_element before 2.7.0).
	 *
	 * @return array{tested_at: string|null, performance_score: int|null, lcp_image?: string|null, lcp_element?: string|null, audits: array<int, array{id: string, title: string, savings_ms: int|null}>}|null
	 */
	public static function pagespeed_result(): ?array {
		$value = self::get();
		return is_array( $value['pagespeed'] ?? null ) ? $value['pagespeed'] : null;
	}

	/**
	 * Each tested page's main image and how it's drawn (img or background), keyed by the page's
	 * path (Exclusions::path_key); null when Arva SEO didn't send them (before 2026-10-23).
	 * A background that computers draw from another file has that file as `computer`.
	 *
	 * @return array<string, array{image: string, element: string, computer?: string}>|null
	 */
	public static function main_images(): ?array {
		$value = get_option( self::OPTION );
		return is_array( $value ) && is_array( $value['main_images'] ?? null ) ? $value['main_images'] : null;
	}

	/**
	 * Addresses only, for pages of this site.
	 *
	 * @param mixed $raw The assessment's main_images section.
	 * @return array<string, array{image: string, element: string, computer?: string}>|null
	 */
	private static function clean_main_images( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$host   = static fn( string $url ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		$home   = $host( home_url( '/' ) );
		$images = array();
		foreach ( array_slice( $raw, 0, 100 ) as $item ) {
			$url   = is_array( $item ) && is_string( $item['url'] ?? null ) ? $item['url'] : '';
			$image = is_array( $item ) && is_string( $item['image'] ?? null ) && strlen( $item['image'] ) <= 2048 ? esc_url_raw( $item['image'], array( 'http', 'https' ) ) : '';
			if ( '' === $url || '' === $image || $host( $url ) !== $home ) {
				continue;
			}
			$key = \ArvaSEO\Connector\Speed\Exclusions::path_key( (string) wp_parse_url( $url, PHP_URL_PATH ) );
			if ( ! isset( $images[ $key ] ) ) {
				$images[ $key ] = array(
					'image'   => $image,
					'element' => 'background' === ( $item['element'] ?? '' ) ? 'background' : 'img',
				);
				// The file computers draw the same background from, when it's another one (a page
				// builder's phone-sized banner): each is then preloaded on its own screen size.
				$wide = is_string( $item['computer_image'] ?? null ) && strlen( $item['computer_image'] ) <= 2048 ? esc_url_raw( $item['computer_image'], array( 'http', 'https' ) ) : '';
				if ( 'background' === $images[ $key ]['element'] && '' !== $wide && $wide !== $image ) {
					$images[ $key ]['computer'] = $wide;
				}
			}
		}
		return $images;
	}

	/**
	 * Only Lighthouse audit IDs, plain-text titles and whole milliseconds.
	 *
	 * @param mixed $raw The assessment's pagespeed section.
	 * @return array{tested_at: string|null, performance_score: int|null, lcp_image: string|null, lcp_element: string|null, audits: array<int, array{id: string, title: string, savings_ms: int|null}>}|null
	 */
	private static function clean_pagespeed( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$audits = array();
		foreach ( array_slice( (array) ( $raw['audits'] ?? array() ), 0, 40 ) as $audit ) {
			$id = is_array( $audit ) && is_string( $audit['id'] ?? null ) ? $audit['id'] : '';
			if ( ! preg_match( '/^[a-z0-9-]{1,80}$/', $id ) ) {
				continue;
			}
			$audits[] = array(
				'id'         => $id,
				'title'      => self::text( $audit['title'] ?? $id, 200 ),
				'savings_ms' => is_int( $audit['savings_ms'] ?? null ) && $audit['savings_ms'] >= 0 ? $audit['savings_ms'] : null,
			);
		}
		$score = $raw['performance_score'] ?? null;
		// The image that was the homepage's largest content (Arva SEO 2026-10-19 on): an address only.
		$image = is_string( $raw['lcp_image'] ?? null ) && strlen( $raw['lcp_image'] ) <= 2048 ? esc_url_raw( $raw['lcp_image'], array( 'http', 'https' ) ) : '';
		return array(
			'tested_at'         => is_string( $raw['tested_at'] ?? null ) ? sanitize_text_field( $raw['tested_at'] ) : null,
			'performance_score' => is_int( $score ) && $score >= 0 && $score <= 100 ? $score : null,
			'lcp_image'         => '' !== $image ? $image : null,
			'lcp_element'       => '' === $image ? null : ( 'background' === ( $raw['lcp_element'] ?? '' ) ? 'background' : 'img' ),
			'audits'            => $audits,
		);
	}

	/**
	 * After a disconnect: keep for reference, never show as current.
	 */
	public static function mark_stale(): void {
		$value = get_option( self::OPTION );
		if ( is_array( $value ) ) {
			$value['stale'] = true;
			update_option( self::OPTION, $value, false );
		}
	}

	/**
	 * Remove it.
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Keep only known fields, as plain text.
	 *
	 * @param array<string, mixed> $f Finding from the API.
	 * @return array<string, mixed>|null
	 */
	private static function finding( array $f ): ?array {
		foreach ( self::ENUMS as $key => $allowed ) {
			if ( ! in_array( $f[ $key ] ?? null, $allowed, true ) ) {
				return null;
			}
		}
		$fix      = is_array( $f['fix'] ?? null ) ? $f['fix'] : array();
		$evidence = array();
		foreach ( array_slice( (array) ( $f['evidence'] ?? array() ), 0, 10 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$evidence[] = array(
				'check_id'        => self::text( $item['check_id'] ?? '', 80 ),
				'subject'         => self::text( $item['subject'] ?? '', 200 ),
				'check_status'    => in_array( $item['check_status'] ?? '', array( 'good', 'recommended', 'critical', 'unknown' ), true ) ? $item['check_status'] : null,
				'observed_value'  => self::text( wp_json_encode( $item['observed_value'] ?? null ), 600 ),
				'evidence_source' => self::text( $item['evidence_source'] ?? '', 40 ),
				'observed_at'     => self::text( $item['observed_at'] ?? '', 40 ),
			);
		}
		$source = is_array( $f['source'] ?? null ) ? $f['source'] : array();
		return array(
			'issue_id'          => self::text( $f['issue_id'] ?? '', 40 ),
			'rule_id'           => self::text( $f['rule_id'] ?? '', 60 ),
			'category'          => $f['category'],
			'finding_status'    => $f['finding_status'],
			'freshness_status'  => $f['freshness_status'],
			'assessed_severity' => $f['assessed_severity'],
			'confidence'        => $f['confidence'],
			'workflow_priority' => $f['workflow_priority'],
			'title'             => self::text( $f['title'] ?? '', 200 ),
			'what_is_wrong'     => self::text( $f['what_is_wrong'] ?? '', 2000 ),
			'why_it_matters'    => self::text( $f['why_it_matters'] ?? '', 2000 ),
			'what_to_fix'       => self::text( $f['what_to_fix'] ?? '', 2000 ),
			'steps'             => self::texts( $fix['steps'] ?? array() ),
			'responsible_party' => in_array( $fix['responsible_party'] ?? '', array( 'site_admin', 'developer', 'host', 'arvaseo_specialist' ), true ) ? $fix['responsible_party'] : null,
			'prerequisites'     => self::texts( $fix['prerequisites'] ?? array() ),
			'risk_level'        => in_array( $fix['risk_level'] ?? '', array( 'low', 'medium', 'high' ), true ) ? $fix['risk_level'] : null,
			'backup_required'   => ! empty( $fix['backup_required'] ),
			'verification'      => self::texts( $fix['verification_steps'] ?? array() ),
			'rollback'          => self::texts( $fix['rollback_steps'] ?? array() ),
			'evidence'          => $evidence,
			'source_type'       => in_array( $source['type'] ?? '', array( 'wordpress_fact', 'arvaseo_rule', 'arvaseo_remote_audit', 'authoritative_advisory' ), true ) ? $source['type'] : null,
			'source_reference'  => self::text( $source['reference'] ?? '', 200 ),
			'rules_version'     => self::text( $source['rules_version'] ?? '', 40 ),
			// Known vulnerabilities (2.0.0): where the data comes from, as its licence asks to show it.
			'attribution'       => self::attribution( $source['attribution'] ?? null ),
			'edited'            => ! empty( $f['edited'] ),
			'client_notes'      => self::text( $f['client_notes'] ?? '', 2000 ),
			'last_detected_at'  => self::text( $f['last_detected_at'] ?? '', 40 ),
			'assessed_at'       => self::text( $f['assessed_at'] ?? '', 40 ),
		);
	}

	/**
	 * A known vulnerability's attribution: the record's link and each copyright notice.
	 *
	 * @param mixed $raw From the API.
	 * @return array{provider: string, record_url: string, notices: array<int, array{notice: string, license: string, license_url: string}>}|null
	 */
	private static function attribution( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$notices = array();
		foreach ( array_slice( (array) ( $raw['notices'] ?? array() ), 0, 3 ) as $notice ) {
			if ( is_array( $notice ) && '' !== self::text( $notice['notice'] ?? '', 200 ) ) {
				$notices[] = array(
					'notice'      => self::text( $notice['notice'], 200 ),
					'license'     => self::text( $notice['license'] ?? '', 2000 ),
					'license_url' => self::https( $notice['license_url'] ?? null ),
				);
			}
		}
		return array(
			'provider'   => self::text( $raw['provider'] ?? '', 60 ),
			'record_url' => self::https( $raw['record_url'] ?? null ),
			'notices'    => $notices,
		);
	}

	/**
	 * An https link, or "".
	 *
	 * @param mixed $url URL.
	 */
	private static function https( $url ): string {
		return is_string( $url ) && str_starts_with( $url, 'https://' ) ? esc_url_raw( $url, array( 'https' ) ) : '';
	}

	/**
	 * Plain text, bounded.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Length.
	 */
	private static function text( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return mb_substr( sanitize_textarea_field( wp_strip_all_tags( (string) $value ) ), 0, $max );
	}

	/**
	 * A list of plain texts.
	 *
	 * @param mixed $values Values.
	 * @return string[]
	 */
	private static function texts( $values ): array {
		$out = array();
		foreach ( array_slice( (array) $values, 0, 15 ) as $value ) {
			$text = self::text( $value, 500 );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return $out;
	}
}
