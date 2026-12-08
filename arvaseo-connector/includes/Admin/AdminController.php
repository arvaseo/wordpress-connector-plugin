<?php
/**
 * The wp-admin screens and actions.
 *
 * @package ArvaSEO\Connector
 */

namespace ArvaSEO\Connector\Admin;

use ArvaSEO\Connector\Api\ApiClient;
use ArvaSEO\Connector\Auth\AuthService;
use ArvaSEO\Connector\Auth\TokenStore;
use ArvaSEO\Connector\Config;
use ArvaSEO\Connector\Cron\CronManager;
use ArvaSEO\Connector\Cron\PollingService;
use ArvaSEO\Connector\Diagnostics\DiagnosticsService;
use ArvaSEO\Connector\Health\AssessmentService;
use ArvaSEO\Connector\Health\HealthSnapshotService;
use ArvaSEO\Connector\Install\Capabilities;
use ArvaSEO\Connector\Inventory\PluginInventoryService;
use ArvaSEO\Connector\Logging\AuditLogger;
use ArvaSEO\Connector\Privacy\PrivacyService;
use ArvaSEO\Connector\Settings;
use ArvaSEO\Connector\Speed\Changes;
use ArvaSEO\Connector\Speed\Cloudflare;
use ArvaSEO\Connector\Speed\Fixes;
use ArvaSEO\Connector\Speed\OtherPlugins;
use ArvaSEO\Connector\Site\SiteRegistrationService;

defined( 'ABSPATH' ) || exit;

/**
 * Native admin pages under "Arva SEO". Every action is a POST through admin-post.php with a nonce
 * and a capability check (the connection callback is a GET that is protected by the pairing state
 * instead). Viewing guidance never changes the site.
 */
final class AdminController {

	/**
	 * Slug => [name, capability, view, tab]. The tab is the one shown as current. Five tabs (2.16.0):
	 * Home (Overview and Content), Speed, SEO (Checklist and Redirects), Health, and Settings (Settings,
	 * Activity, the plugin list and diagnostics). Every page keeps its own address.
	 */
	public const PAGES = array(
		'arvaseo-connector'   => array( 'Overview', Capabilities::VIEW_HEALTH, 'connection', 'arvaseo-connector' ),
		'arvaseo-speed'       => array( 'Speed', Capabilities::MANAGE, 'speed', 'arvaseo-speed' ),
		'arvaseo-content'     => array( 'Content', Capabilities::PUBLISH_CONTENT, 'content', 'arvaseo-connector' ),
		'arvaseo-health'      => array( 'Health', Capabilities::VIEW_HEALTH, 'health', 'arvaseo-health' ),
		'arvaseo-seo'         => array( 'SEO', Capabilities::MANAGE, 'seo', 'arvaseo-seo' ),
		'arvaseo-redirects'   => array( 'Redirects', Capabilities::MANAGE, 'redirects', 'arvaseo-seo' ),
		'arvaseo-activity'    => array( 'Activity', Capabilities::MANAGE, 'activity', 'arvaseo-settings' ),
		'arvaseo-settings'    => array( 'Settings', Capabilities::MANAGE, 'settings', 'arvaseo-settings' ),
		'arvaseo-inventory'   => array( 'Plugin list', Capabilities::SYNC_INVENTORY, 'inventory', 'arvaseo-settings' ),
		'arvaseo-diagnostics' => array( 'Diagnostics and data sharing', Capabilities::MANAGE, 'diagnostics', 'arvaseo-settings' ),
	);

	/** The connected website's PageSpeed page, using the same app origin and project. */
	public static function pagespeed_url(): string {
		$connection = TokenStore::connection();
		$url        = (string) ( $connection['app_url'] ?? '' );
		$path       = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '~^/w/[^/]+/projects/[^/]+/wordpress/?$~', $path ) ) {
			return substr( $url, 0, strpos( $url, $path ) ) . preg_replace( '~/wordpress/?$~', '/performance', $path );
		}
		$workspace = (string) ( $connection['workspace']['id'] ?? '' );
		$project   = (string) ( $connection['project']['id'] ?? '' );
		return '' !== $workspace && '' !== $project
			? rtrim( Config::app_url(), '/' ) . '/w/' . rawurlencode( $workspace ) . '/projects/' . rawurlencode( $project ) . '/performance'
			: '';
	}

	/** Which set of fixes the dismissed "updates to check" notice was about (updates_key()). */
	public const UPDATES_DISMISSED = 'arvaseo_connector_speed_updates_dismissed';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'option_page_capability_arvaseo_connector', static fn () => Capabilities::MANAGE );
		add_filter( 'plugin_action_links_' . plugin_basename( ARVASEO_CONNECTOR_FILE ), array( self::class, 'action_links' ) );

		add_action( 'admin_post_arvaseo_connector_connect', array( self::class, 'connect' ) );
		add_action( 'admin_post_arvaseo_connector_callback', array( self::class, 'callback' ) );
		add_action( 'admin_post_arvaseo_connector_disconnect', array( self::class, 'disconnect' ) );
		add_action( 'admin_post_arvaseo_connector_test', array( self::class, 'test' ) );
		add_action( 'admin_post_arvaseo_connector_sync_inventory', array( self::class, 'sync_inventory' ) );
		add_action( 'admin_post_arvaseo_connector_recheck', array( self::class, 'recheck' ) );
		add_action( 'admin_post_arvaseo_connector_poll_now', array( self::class, 'poll_now' ) );
		add_action( 'admin_post_arvaseo_connector_consent', array( self::class, 'consent' ) );
		add_action( 'admin_post_arvaseo_connector_consent_security', array( self::class, 'consent_security' ) );
		add_action( 'admin_post_arvaseo_connector_diagnostics', array( self::class, 'download_diagnostics' ) );
		add_action( 'admin_post_arvaseo_connector_speed', array( self::class, 'speed' ) );
		add_action( 'admin_post_arvaseo_connector_asset_trial', array( self::class, 'asset_trial' ) );
		add_action( 'admin_post_arvaseo_connector_speed_options', array( self::class, 'speed_options' ) );
		add_action( 'admin_post_arvaseo_connector_webp', array( self::class, 'webp' ) );
		add_action( 'admin_post_arvaseo_connector_compress', array( self::class, 'compress' ) );
		add_action( 'admin_post_arvaseo_connector_css', array( self::class, 'css' ) );
		add_action( 'admin_post_arvaseo_connector_css_quota', array( self::class, 'css_quota' ) );
		add_action( 'admin_post_arvaseo_connector_css_page', array( self::class, 'css_page' ) );
		add_action( 'admin_post_arvaseo_connector_database', array( self::class, 'database' ) );
		add_action( 'admin_post_arvaseo_connector_pagespeed', array( self::class, 'pagespeed' ) );
		add_action( 'admin_post_arvaseo_connector_cloudflare', array( self::class, 'cloudflare' ) );
		add_action( 'admin_post_arvaseo_connector_page_cache', array( self::class, 'page_cache' ) );
		add_action( 'admin_post_arvaseo_connector_other_caches', array( self::class, 'other_caches' ) );
		add_action( 'admin_post_arvaseo_connector_public_delivery', array( self::class, 'public_delivery' ) );
		add_action( 'admin_post_arvaseo_connector_security_scan', array( self::class, 'security_scan' ) );
		add_action( 'admin_post_arvaseo_connector_security_stop', array( self::class, 'security_stop' ) );
		add_action( 'admin_post_arvaseo_connector_security_ignore', array( self::class, 'security_ignore' ) );
		add_action( 'admin_post_arvaseo_connector_consent_deep_scan', array( self::class, 'consent_deep_scan' ) );
		add_action( 'admin_post_arvaseo_connector_deep_scan', array( self::class, 'deep_scan' ) );
		add_action( 'admin_post_arvaseo_connector_deep_scan_stop', array( self::class, 'deep_scan_stop' ) );
		add_action( 'admin_post_arvaseo_connector_security_repair', array( self::class, 'security_repair' ) );
		add_action( 'admin_post_arvaseo_connector_security_undo', array( self::class, 'security_undo' ) );
		add_action( 'wp_ajax_arvaseo_connector_security_progress', array( self::class, 'security_progress' ) );
		add_action( 'wp_ajax_arvaseo_connector_deferred_scripts', array( self::class, 'deferred_scripts' ) );
		add_action( 'wp_ajax_arvaseo_connector_css_progress', array( self::class, 'css_progress' ) );
		add_action( 'admin_post_arvaseo_connector_deactivate_other', array( self::class, 'deactivate_other' ) );
		add_action( 'admin_post_arvaseo_connector_keep_others', array( self::class, 'keep_others' ) );
		add_action( 'admin_post_arvaseo_connector_dismiss_updates', array( self::class, 'dismiss_updates' ) );
		add_action( 'admin_notices', array( self::class, 'defer_notice' ) );
		add_action( 'admin_notices', array( self::class, 'updates_notice' ) );
		add_action( 'admin_notices', array( self::class, 'other_plugins_notice' ) );
		add_action( 'admin_notices', array( \ArvaSEO\Connector\Speed\SafeAssetTrials::class, 'notice' ) );
		\ArvaSEO\Connector\Seo\Actions::init();
		ReviewPrompt::init();
		add_action( 'in_admin_header', array( self::class, 'quiet_notices' ), PHP_INT_MAX );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ) );
	}

	/**
	 * Other plugins' and themes' notices stay off the plugin's pages: they still show everywhere
	 * else in the dashboard. Kept: the plugin's own, and WordPress's way out of recovery mode.
	 * (admin.css hides the few that are printed or added by script outside these hooks.)
	 */
	public static function quiet_notices(): void {
		if ( '' === self::current_page() ) {
			return;
		}
		foreach ( array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' ) as $hook ) {
			remove_all_actions( $hook );
		}
		add_action( 'admin_notices', array( self::class, 'recovery_notice' ), 1 );
		add_action( 'admin_notices', array( self::class, 'defer_notice' ) );
		add_action( 'admin_notices', array( self::class, 'updates_notice' ) );
		add_action( 'admin_notices', array( self::class, 'other_plugins_notice' ) );
		add_action( 'admin_notices', array( \ArvaSEO\Connector\Speed\SafeAssetTrials::class, 'notice' ) );
		add_action( 'admin_notices', array( ReviewPrompt::class, 'notice' ) );
	}

	/**
	 * WordPress's recovery mode notice, marked as one that stays (admin.css).
	 */
	public static function recovery_notice(): void {
		if ( ! function_exists( 'wp_recovery_mode_nag' ) ) {
			return;
		}
		$mark = static function ( array $args ): array {
			$args['additional_classes'] = array_merge( (array) ( $args['additional_classes'] ?? array() ), array( 'arvaseo-own' ) );
			return $args;
		};
		add_filter( 'wp_admin_notice_args', $mark );
		wp_recovery_mode_nag();
		remove_filter( 'wp_admin_notice_args', $mark );
	}

	/**
	 * The current Arva SEO page, or '' on other admin screens.
	 */
	private static function current_page(): string {
		$slug = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page routing only.
		return isset( self::PAGES[ $slug ] ) ? $slug : '';
	}

	/**
	 * The app's ground on the plugin's pages.
	 *
	 * @param string $classes Body classes.
	 */
	public static function body_class( $classes ): string {
		return '' === self::current_page() ? (string) $classes : $classes . ' arvaseo-admin';
	}

	/**
	 * The plugin list and diagnostics highlight Settings in the menu.
	 *
	 * @param string|null $file Submenu file.
	 * @return string|null
	 */
	public static function submenu_file( $file ) {
		$page = self::current_page();
		return '' !== $page && self::PAGES[ $page ][3] !== $page ? self::PAGES[ $page ][3] : $file;
	}

	/**
	 * The menu.
	 */
	public static function menu(): void {
		add_menu_page(
			__( 'Arva SEO', 'arvaseo-connector' ),
			__( 'Arva SEO', 'arvaseo-connector' ),
			Capabilities::VIEW_HEALTH,
			'arvaseo-connector',
			array( self::class, 'render' ),
			self::menu_icon(),
			81
		);
		foreach ( self::PAGES as $slug => list( $title, $cap, $view, $tab ) ) {
			add_submenu_page( 'arvaseo-connector', self::title( $slug ), self::title( $slug ), $cap, $slug, array( self::class, 'render' ) );
		}
		add_filter( 'parent_file', static fn ( $file ) => '' !== self::current_page() ? 'arvaseo-connector' : $file );
		add_action( 'admin_head', array( self::class, 'hide_settings_pages' ) );
	}

	/**
	 * The plugin list and diagnostics have no menu item of their own: Settings links to them.
	 * They stay registered under Arva SEO until the page title is worked out (a page with no
	 * parent gets no title or open menu), and leave the menu before it's drawn.
	 */
	public static function hide_settings_pages(): void {
		foreach ( self::PAGES as $slug => $page ) {
			if ( $page[3] !== $slug ) {
				remove_submenu_page( 'arvaseo-connector', $slug );
			}
		}
	}

	/**
	 * Translated page titles.
	 *
	 * @param string $slug Page slug.
	 */
	public static function title( string $slug ): string {
		$titles = array(
			'arvaseo-connector'   => TokenStore::is_connected() ? __( 'Overview', 'arvaseo-connector' ) : __( 'Get started', 'arvaseo-connector' ),
			'arvaseo-speed'       => __( 'Speed', 'arvaseo-connector' ),
			'arvaseo-content'     => __( 'Content', 'arvaseo-connector' ),
			'arvaseo-health'      => __( 'Health', 'arvaseo-connector' ),
			'arvaseo-seo'         => __( 'SEO', 'arvaseo-connector' ),
			'arvaseo-redirects'   => __( 'Redirects', 'arvaseo-connector' ),
			'arvaseo-activity'    => __( 'Activity', 'arvaseo-connector' ),
			'arvaseo-settings'    => __( 'Settings', 'arvaseo-connector' ),
			'arvaseo-inventory'   => __( 'Plugin list', 'arvaseo-connector' ),
			'arvaseo-diagnostics' => __( 'Diagnostics and data sharing', 'arvaseo-connector' ),
		);
		return $titles[ $slug ] ?? '';
	}

	/**
	 * Render the current page.
	 */
	public static function render(): void {
		$slug = '' !== self::current_page() ? self::current_page() : 'arvaseo-connector';
		if ( ! current_user_can( self::PAGES[ $slug ][1] ) ) {
			wp_die( esc_html__( 'You don’t have permission to view this page.', 'arvaseo-connector' ), 403 );
		}
		$view = self::PAGES[ $slug ][2];
		echo '<div class="wrap arvaseo-wrap"><div class="arvaseo-app">';
		self::header( $slug );
		// WordPress puts other plugins' notices here, under the header.
		echo '<hr class="wp-header-end" hidden />';
		echo '<div class="arvaseo-page">';
		self::notice();
		self::page_head( $slug );
		include ARVASEO_CONNECTOR_DIR . '/includes/Admin/views/' . $view . '.php';
		echo '</div></div></div>';
	}

	/**
	 * The brand bar and the tabs.
	 *
	 * @param string $current Current page.
	 */
	private static function header( string $current ): void {
		$connection = TokenStore::connection();
		$connected  = TokenStore::is_connected();
		$app_url    = ! empty( $connection['app_url'] ) ? (string) $connection['app_url'] : Config::app_url();
		echo '<div class="arvaseo-top">';
		printf( '<img src="%s" alt="" width="28" height="28" />', esc_url( plugins_url( 'assets/arvaseo-icon.svg', ARVASEO_CONNECTOR_FILE ) ) );
		echo '<span class="arvaseo-brand">' . esc_html__( 'Arva SEO', 'arvaseo-connector' ) . '</span>';
		echo '<span class="arvaseo-prod">' . esc_html__( 'Speed Booster & Security Scanner', 'arvaseo-connector' ) . '</span>';
		echo '<span class="arvaseo-grow"></span>';
		if ( TokenStore::unreadable() || 'reauth_required' === ( $connection['status'] ?? '' ) ) {
			echo self::badge( 'bad', __( 'Reconnect needed', 'arvaseo-connector' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
		} elseif ( $connected ) {
			echo '<span class="arvaseo-chip arvaseo-chip--good"><span class="arvaseo-dot"></span>' . esc_html__( 'Connected to Arva SEO', 'arvaseo-connector' ) . '</span>';
		} else {
			echo self::badge( 'neutral', __( 'Not connected', 'arvaseo-connector' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
		}
		if ( $connected ) {
			printf(
				'<a class="arvaseo-btn arvaseo-btn--sm" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s %3$s<span class="screen-reader-text"> %4$s</span></a>',
				esc_url( $app_url ),
				esc_html__( 'Open Arva SEO', 'arvaseo-connector' ),
				self::icon( 'external', 14 ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
				esc_html__( '(opens in a new tab)', 'arvaseo-connector' )
			);
		} elseif ( current_user_can( Capabilities::MANAGE ) && 'arvaseo-connector' !== $current ) {
			printf( '<a class="arvaseo-btn arvaseo-btn--sm arvaseo-btn--pri" href="%1$s">%2$s</a>', esc_url( admin_url( 'admin.php?page=arvaseo-connector#arvaseo-connect' ) ), esc_html__( 'Connect to Arva SEO', 'arvaseo-connector' ) );
		}
		echo '</div>';

		$tab   = self::PAGES[ $current ][3];
		$needs = count( self::needs() );
		echo '<nav class="arvaseo-tabs" aria-label="' . esc_attr__( 'Arva SEO sections', 'arvaseo-connector' ) . '">';
		foreach ( self::PAGES as $slug => $page ) {
			// The tabs: each section once. Pages inside a tab are in the second row.
			if ( $page[3] !== $slug || ! current_user_can( $page[1] ) ) {
				continue;
			}
			printf(
				'<a href="%1$s"%2$s>%3$s%4$s</a>',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$slug === $tab ? ' aria-current="page"' : '',
				esc_html( 'arvaseo-connector' === $slug && $connected ? __( 'Home', 'arvaseo-connector' ) : self::title( $slug ) ),
				'arvaseo-connector' === $slug && $connected && $needs > 0
					/* translators: %d: number of things that need the administrator. */
					? ' <span class="arvaseo-badge-count" aria-label="' . esc_attr( sprintf( _n( '%d thing needs you', '%d things need you', $needs, 'arvaseo-connector' ), $needs ) ) . '">' . (int) $needs . '</span>'
					: ''
			);
		}
		echo '</nav>';
		self::subnav( $current, $tab, $connected );
	}

	/**
	 * The pages inside a tab, as a second row of links: Overview and Content under Home, Checklist and
	 * Redirects under SEO, Settings and Activity under Settings. Nothing is drawn for a tab with one page.
	 *
	 * @param string $current   Current page.
	 * @param string $tab       The current page's tab.
	 * @param bool   $connected Whether the site is connected.
	 */
	private static function subnav( string $current, string $tab, bool $connected ): void {
		$labels = array(
			'arvaseo-connector' => $connected ? __( 'Overview', 'arvaseo-connector' ) : __( 'Get started', 'arvaseo-connector' ),
			'arvaseo-content'   => __( 'Content from Arva SEO', 'arvaseo-connector' ),
			'arvaseo-seo'       => __( 'Checklist', 'arvaseo-connector' ),
			'arvaseo-redirects' => __( 'Redirects', 'arvaseo-connector' ),
			'arvaseo-settings'  => __( 'Settings', 'arvaseo-connector' ),
			'arvaseo-activity'  => __( 'Activity', 'arvaseo-connector' ),
		);
		$items  = array();
		foreach ( $labels as $slug => $label ) {
			$page = self::PAGES[ $slug ];
			if ( $page[3] !== $tab || ! current_user_can( $page[1] ) || ( 'arvaseo-content' === $slug && ! $connected ) ) {
				continue;
			}
			$items[ $slug ] = $label;
		}
		if ( count( $items ) < 2 ) {
			return;
		}
		// The plugin list and diagnostics belong to Settings: keep its link current there.
		$active = isset( $items[ $current ] ) ? $current : $tab;
		echo '<nav class="arvaseo-subtabs" aria-label="' . esc_attr__( 'In this section', 'arvaseo-connector' ) . '">';
		foreach ( $items as $slug => $label ) {
			printf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$slug === $active ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * The page's icon, name and what it's for.
	 *
	 * @param string $slug Page slug.
	 */
	private static function page_head( string $slug ): void {
		if ( 'arvaseo-connector' === $slug && ! TokenStore::is_connected() && current_user_can( Capabilities::MANAGE ) ) {
			return; // Get started has its own welcome.
		}
		$heads = array(
			'arvaseo-connector'   => array( 'overview', __( 'How this website is doing, and what needs you. Nothing here changes your site until you choose to.', 'arvaseo-connector' ) ),
			'arvaseo-speed'       => array( 'gauge', __( 'Fix what Google’s PageSpeed test finds, one switch at a time. Every fix is off until you turn it on, most can be tried first where only you see them, and turning one off puts your pages back as they were. Your theme files and content are never changed; the few fixes that add files say so.', 'arvaseo-connector' ) ),
			'arvaseo-content'     => array( 'file', __( 'Posts sent from Arva SEO arrive here, and the SEO titles your team approves are written to your SEO plugin, only as far as you allow.', 'arvaseo-connector' ) ),
			'arvaseo-health'      => array( 'shield', __( 'What the security scan and the daily check found on this website, and how to fix it. Nothing changes on your site unless you choose a repair, which can be undone; snoozing, assigning or accepting a finding happens in Arva SEO.', 'arvaseo-connector' ) ),
			'arvaseo-seo'         => array( 'search', __( 'Ten basic checks of how your site looks to search engines, made on this site, with no account. Nothing here changes your site unless you turn on SEO titles and descriptions.', 'arvaseo-connector' ) ),
			'arvaseo-redirects'   => array( 'arrow', __( 'See which missing pages visitors ask for, and send them somewhere useful. Both are off until you turn them on, and the log keeps no visitor details.', 'arvaseo-connector' ) ),
			'arvaseo-activity'    => array( 'list', __( 'Everything the plugin did, and who asked. No keys, codes, content or personal data are kept.', 'arvaseo-connector' ) ),
			'arvaseo-settings'    => array( 'sliders', __( 'You decide how far Arva SEO may go on this website. Every setting starts at the safest choice.', 'arvaseo-connector' ) ),
			'arvaseo-inventory'   => array( 'list', __( 'The plugins and themes on this site, and exactly what is shared about them with Arva SEO.', 'arvaseo-connector' ) ),
			'arvaseo-diagnostics' => array( 'shield', __( 'What to share with support if something isn’t working, and what this site shares with Arva SEO.', 'arvaseo-connector' ) ),
		);
		if ( self::PAGES[ $slug ][3] !== $slug && ! in_array( $slug, array( 'arvaseo-content', 'arvaseo-redirects', 'arvaseo-activity' ), true ) ) {
			// The plugin list and diagnostics, pages of Settings with no link in the second row: the way back.
			printf( '<a class="arvaseo-back" href="%1$s">← %2$s</a>', esc_url( admin_url( 'admin.php?page=arvaseo-settings#arvaseo-settings-privacy' ) ), esc_html__( 'Settings', 'arvaseo-connector' ) );
		}
		printf(
			'<div class="arvaseo-head"><span class="arvaseo-tile" aria-hidden="true">%1$s</span><div><h1 class="arvaseo-h1">%2$s</h1><p class="arvaseo-lede">%3$s</p></div></div>',
			self::icon( $heads[ $slug ][0], 22 ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
			esc_html( self::title( $slug ) ),
			esc_html( $heads[ $slug ][1] )
		);
	}

	/**
	 * What needs the administrator, most urgent first: [tone, icon, title, text, url, link label].
	 *
	 * @return array<int, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
	 */
	public static function needs(): array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return array();
		}
		$needs    = array();
		$security = \ArvaSEO\Connector\Security\Findings::counts();
		foreach ( (array) ( AssessmentService::get()['findings'] ?? array() ) as $finding ) {
			// Known vulnerabilities from Arva SEO count with the scan's own results.
			if ( 'known_vulnerability' === ( $finding['rule_id'] ?? '' ) && 'resolved' !== $finding['finding_status'] && isset( $security[ $finding['assessed_severity'] ] ) ) {
				++$security[ $finding['assessed_severity'] ];
			}
		}
		if ( $security['critical'] > 0 || $security['high'] > 0 ) {
			$serious = $security['critical'] + $security['high'];
			$needs[] = array(
				$security['critical'] > 0 ? 'bad' : 'warn',
				'shield',
				$security['critical'] > 0
					/* translators: %d: number of security problems. */
					? sprintf( _n( '%d serious security problem', '%d serious security problems', $serious, 'arvaseo-connector' ), $serious )
					/* translators: %d: number of security problems. */
					: sprintf( _n( '%d security problem to look at', '%d security problems to look at', $serious, 'arvaseo-connector' ), $serious ),
				__( 'See what it found, why it matters and how to fix it.', 'arvaseo-connector' ),
				admin_url( 'admin.php?page=arvaseo-health#arvaseo-security' ),
				__( 'Open the results', 'arvaseo-connector' ),
			);
		}
		$connection = TokenStore::connection();
		if ( TokenStore::unreadable() || 'reauth_required' === ( $connection['status'] ?? '' ) ) {
			$needs[] = array( 'bad', 'alert', __( 'Reconnect to Arva SEO', 'arvaseo-connector' ), __( 'The connection stopped working, so nothing is sent or received until you connect again.', 'arvaseo-connector' ), admin_url( 'admin.php?page=arvaseo-connector#arvaseo-connect' ), __( 'Reconnect', 'arvaseo-connector' ) );
		}
		$cloudflare = Cloudflare::details();
		if ( Cloudflare::connected() && $cloudflare['refused'] ) {
			$needs[] = array( 'bad', 'cloud', __( 'Cloudflare refused the saved token', 'arvaseo-connector' ), __( 'Its copy of your pages isn’t cleared any more, so visitors may get old pages after a change. Connect it again with a working token.', 'arvaseo-connector' ), admin_url( 'admin.php?page=arvaseo-speed#arvaseo-cloudflare' ), __( 'Fix Cloudflare', 'arvaseo-connector' ) );
		} elseif ( Cloudflare::rocket_loader_clash() ) {
			$needs[] = array( 'warn', 'cloud', __( 'Rocket Loader is on in Cloudflare', 'arvaseo-connector' ), __( 'It changes how scripts load, as Defer scripts and Delay chat widgets do here. Use one or the other, or menus and forms may stop working.', 'arvaseo-connector' ), admin_url( 'admin.php?page=arvaseo-speed#arvaseo-cloudflare' ), __( 'Open Speed', 'arvaseo-connector' ) );
		} elseif ( Cloudflare::seen() && ! Cloudflare::connected() ) {
			$needs[] = array( 'acc', 'cloud', __( 'This website is behind Cloudflare', 'arvaseo-connector' ), __( 'Connect Cloudflare, so visitors and your next PageSpeed test get a fix as soon as you turn it on.', 'arvaseo-connector' ), admin_url( 'admin.php?page=arvaseo-speed#arvaseo-cloudflare' ), __( 'Connect Cloudflare', 'arvaseo-connector' ) );
		}
		$others = OtherPlugins::active();
		if ( array() !== $others && ! OtherPlugins::kept() ) {
			$needs[] = array(
				'warn',
				'gauge',
				/* translators: %s: plugin names. */
				sprintf( _n( '%s does some of the same speed fixes', '%s do some of the same speed fixes', count( $others ), 'arvaseo-connector' ), OtherPlugins::names( array_column( $others, 'name' ) ) ),
				__( 'Two plugins changing how the same things load can break pages. Choose which one does each job.', 'arvaseo-connector' ),
				admin_url( 'admin.php?page=arvaseo-speed#arvaseo-other-plugins' ),
				__( 'Review on Speed', 'arvaseo-connector' ),
			);
		}
		if ( ! TokenStore::is_connected() ) {
			return $needs;
		}
		if ( Settings::all()['default_author_id'] <= 0 ) {
			$needs[] = array( 'warn', 'alert', __( 'Choose who posts content from Arva SEO', 'arvaseo-connector' ), __( 'Drafts sent from Arva SEO can’t be saved until you pick the WordPress user they’re created as.', 'arvaseo-connector' ), admin_url( 'admin.php?page=arvaseo-settings#arvaseo-settings-publishing' ), __( 'Choose an author', 'arvaseo-connector' ) );
		}
		$trying = array_filter( array_keys( Fixes::all() ), static fn ( string $id ): bool => 'trying' === Fixes::state( $id ) );
		if ( array() !== $trying ) {
			$needs[] = array( 'warn', 'eye', _n( 'You’re trying a speed fix', 'You’re trying speed fixes', count( $trying ), 'arvaseo-connector' ), implode( ', ', array_map( static fn ( string $id ): string => Fixes::all()[ $id ]['title'], $trying ) ) . '. ' . __( 'Only you see it. Check your pages, then turn it on for everyone or stop trying.', 'arvaseo-connector' ), admin_url( 'admin.php?page=arvaseo-speed' ), __( 'Open Speed', 'arvaseo-connector' ) );
		}
		$asked = self::asked_fixes();
		if ( array() !== $asked ) {
			$needs[] = array(
				'acc',
				'zap',
				/* translators: %d: number of speed fixes. */
				sprintf( _n( 'Your latest PageSpeed test asks for %d fix', 'Your latest PageSpeed test asks for %d fixes', count( $asked ), 'arvaseo-connector' ), count( $asked ) ),
				implode( ', ', array_map( static fn ( string $id ): string => Fixes::all()[ $id ]['title'], $asked ) ) . '.',
				admin_url( 'admin.php?page=arvaseo-speed#' . Fixes::anchor( $asked[0] ) ),
				_n( 'Review the fix', 'Review the fixes', count( $asked ), 'arvaseo-connector' ),
			);
		}
		$summary = HealthSnapshotService::latest()['summary'] ?? array();
		if ( (int) ( $summary['critical'] ?? 0 ) > 0 ) {
			$needs[] = array(
				'bad',
				'shield',
				/* translators: %d: number of critical Website Health results. */
				sprintf( _n( '%d critical Website Health result', '%d critical Website Health results', (int) $summary['critical'], 'arvaseo-connector' ), (int) $summary['critical'] ),
				__( 'See what’s wrong and how to fix it.', 'arvaseo-connector' ),
				admin_url( 'admin.php?page=arvaseo-health' ),
				__( 'Open Health', 'arvaseo-connector' ),
			);
		}
		return $needs;
	}

	/**
	 * The fixes the latest PageSpeed test asks for that are still off, in the test's order.
	 *
	 * @return string[]
	 */
	public static function asked_fixes(): array {
		$test  = AssessmentService::pagespeed_result();
		$asked = array();
		foreach ( (array) ( $test['audits'] ?? array() ) as $audit ) {
			foreach ( Fixes::for_audit( (string) ( $audit['id'] ?? '' ) ) as $id ) {
				if ( 'off' === Fixes::state( $id ) && ! in_array( $id, $asked, true ) ) {
					$asked[] = $id;
				}
			}
		}
		return $asked;
	}

	/**
	 * One of the interface's icons (stroke SVG, decorative).
	 *
	 * @param string $name Icon name.
	 * @param int    $size Pixels.
	 */
	public static function icon( string $name, int $size = 20 ): string {
		$paths = array(
			'overview' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
			'gauge'    => '<path d="m12 14 4-4"/><path d="M3.34 19a10 10 0 1 1 17.32 0"/>',
			'file'     => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
			'shield'   => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>',
			'list'     => '<path d="M3 12h.01"/><path d="M3 18h.01"/><path d="M3 6h.01"/><path d="M8 12h13"/><path d="M8 18h13"/><path d="M8 6h13"/>',
			'sliders'  => '<path d="M21 4h-7"/><path d="M10 4H3"/><path d="M21 12h-9"/><path d="M8 12H3"/><path d="M21 20h-5"/><path d="M12 20H3"/><path d="M14 2v4"/><path d="M8 10v4"/><path d="M16 18v4"/>',
			'external' => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
			'alert'    => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 2-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
			'zap'      => '<path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"/>',
			'eye'      => '<path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0"/><circle cx="12" cy="12" r="3"/>',
			'check'    => '<path d="M20 6 9 17l-5-5"/>',
			'arrow'    => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
			'cloud'    => '<path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>',
			'search'   => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
			'pencil'   => '<path d="M12 20h9"/><path d="M16.38 3.62a1 1 0 0 1 3 3L7.37 18.64a2 2 0 0 1-.85.5l-2.87.84a.5.5 0 0 1-.62-.62l.84-2.87a2 2 0 0 1 .5-.85z"/>',
		);
		return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . ( $size <= 16 ? '2.25' : '1.85' ) . '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( $paths[ $name ] ?? '' ) . '</svg>';
	}

	/**
	 * A PageSpeed score ring (decorative; the score is also in the text beside it).
	 *
	 * @param int  $score 0–100.
	 * @param bool $small The smaller ring.
	 */
	public static function ring( int $score, bool $small = false ): string {
		$size  = $small ? 76 : 84;
		$r     = $small ? 32 : 35;
		$width = $small ? 8 : 9;
		$c     = 2 * M_PI * $r;
		$fill  = $c * max( 0, min( 100, $score ) ) / 100;
		$color = $score >= 90 ? '#5e7f23' : ( $score >= 50 ? '#c78b00' : '#b42318' );
		return sprintf(
			'<span class="arvaseo-ring%1$s"><svg width="%2$d" height="%2$d" viewBox="0 0 %2$d %2$d" aria-hidden="true" focusable="false"><circle cx="%3$d" cy="%3$d" r="%4$d" fill="none" stroke="#efece3" stroke-width="%5$d"/><circle cx="%3$d" cy="%3$d" r="%4$d" fill="none" stroke="%6$s" stroke-width="%5$d" stroke-linecap="round" stroke-dasharray="%7$.1f %8$.1f" transform="rotate(-90 %3$d %3$d)"/></svg><b>%9$d</b></span>',
			$small ? ' arvaseo-ring--sm' : '',
			$size,
			$size / 2,
			$r,
			$width,
			$color,
			$fill,
			$c,
			$score
		);
	}

	/**
	 * The optimized CSS buttons' results, shown under the buttons instead of at the top of the page
	 * (codes only in the URL, never data).
	 *
	 * @return string|null
	 */
	public static function css_notice(): ?string {
		$code    = isset( $_GET['arvaseo_notice'] ) ? sanitize_key( wp_unslash( $_GET['arvaseo_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$notices = array(
			'database_saved'       => __( 'Database maintenance updated. Check its saved progress in the Database card.', 'arvaseo-connector' ),
			'database_check'       => __( 'Database maintenance could not start. Check your counts, acknowledge the cleanup notice and try again.', 'arvaseo-connector' ),
			'speed_css_queued'     => __( 'Sent to Arva SEO: your homepage, your main page types and any that failed before. Optimized CSS is usually ready within a few minutes; this page checks by itself while it’s open.', 'arvaseo-connector' ),
			'speed_css_regenerate' => __( 'CSS refresh is queued and existing matching files stay available. Unchanged per-file results can be regenerated free once a week; other new renders may use a page optimization. Old-format bulk results are downloaded again without a new render.', 'arvaseo-connector' ),
			'speed_css_ready'      => __( 'New optimized CSS is ready.', 'arvaseo-connector' ),
			'speed_css_waiting'    => __( 'Nothing new yet. Arva SEO is still working on it; this page checks by itself while it’s open.', 'arvaseo-connector' ),
		);
		return $notices[ $code ] ?? null;
	}

	/**
	 * Result notices after actions (codes only in the URL, never data).
	 */
	private static function notice(): void {
		$code = isset( $_GET['arvaseo_notice'] ) ? sanitize_key( wp_unslash( $_GET['arvaseo_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$map  = array(
			'connected'                      => array( 'success', __( 'Connected to Arva SEO. The first plugin inventory and health check are queued and will run in the background.', 'arvaseo-connector' ) ),
			'connected_registration_pending' => array( 'warning', __( 'Connected to Arva SEO, but the site’s details couldn’t be sent yet. They will be retried automatically.', 'arvaseo-connector' ) ),
			'cancelled'                      => array( 'info', __( 'Connecting was cancelled. Nothing was changed.', 'arvaseo-connector' ) ),
			'state_mismatch'                 => array( 'error', __( 'That connection reply didn’t match a connection started from this site by you, or it expired after 10 minutes. Start again.', 'arvaseo-connector' ) ),
			'invalid_code'                   => array( 'error', __( 'Arva SEO returned an invalid connection code. Start again.', 'arvaseo-connector' ) ),
			'exchange_failed'                => array( 'error', __( 'Arva SEO didn’t accept the connection (the code may have expired or been used). Start again; if it keeps happening, Activity shows what went wrong.', 'arvaseo-connector' ) ),
			'unreachable_dns'                => array( 'error', \ArvaSEO\Connector\Api\ApiClient::network_message( 'dns' ) ),
			'unreachable_timeout'            => array( 'error', \ArvaSEO\Connector\Api\ApiClient::network_message( 'timeout' ) ),
			'unreachable_tls'                => array( 'error', \ArvaSEO\Connector\Api\ApiClient::network_message( 'tls' ) ),
			'unreachable_other'              => array( 'error', \ArvaSEO\Connector\Api\ApiClient::network_message( 'other' ) ),
			'disconnected'                   => array( 'success', __( 'Disconnected. The credentials were removed from this site and revoked at Arva SEO, and synchronisation stopped.', 'arvaseo-connector' ) ),
			'test_ok'                        => array( 'success', __( 'The connection works.', 'arvaseo-connector' ) ),
			'test_failed'                    => array( 'error', __( 'The connection test failed. Activity shows what went wrong.', 'arvaseo-connector' ) ),
			'inventory_queued'               => array( 'success', __( 'Plugin inventory sync finished. See the result below.', 'arvaseo-connector' ) ),
			'recheck_queued'                 => array( 'success', __( 'Website recheck queued. Checks run in the background and can take a minute; refresh this page to see the results.', 'arvaseo-connector' ) ),
			'poll_done'                      => array( 'success', __( 'Checked Arva SEO for content.', 'arvaseo-connector' ) ),
			'consent_saved'                  => array( 'success', __( 'Your data-sharing choice was saved.', 'arvaseo-connector' ) ),
			'consent_required'               => array( 'error', __( 'Tick the box to agree to share this data, or connect without it.', 'arvaseo-connector' ) ),
			'speed_trying'                   => array( 'success', __( 'Trying it: only you see the change while you’re signed in. Open your website to check it, then turn it on.', 'arvaseo-connector' ) ),
			'speed_on'                       => array( 'success', __( 'Turned on for every visitor. Run a new PageSpeed test in Arva SEO to see the change. If you use a page cache, clear it.', 'arvaseo-connector' ) ),
			'speed_off'                      => array( 'success', __( 'Turned off. Your pages are back to how they were. If you use a page cache, clear it.', 'arvaseo-connector' ) ),
			'speed_options_saved'            => array( 'success', __( 'Your choices were saved.', 'arvaseo-connector' ) ),
			'speed_invalid'                  => array( 'error', __( 'That fix or setting doesn’t exist.', 'arvaseo-connector' ) ),
			'speed_handled'                  => array( 'error', __( 'Another speed plugin already does this. Use its setting instead.', 'arvaseo-connector' ) ),
			'speed_unavailable'              => array( 'error', __( 'This fix isn’t available on this server.', 'arvaseo-connector' ) ),
			'speed_try_first'                => array( 'error', __( 'Try Defer scripts first, check your important pages, then turn it on.', 'arvaseo-connector' ) ),
			'speed_check_pages'              => array( 'error', __( 'Tick each page you checked while trying Defer scripts before you turn it on.', 'arvaseo-connector' ) ),
			'speed_use_update'               => array( 'success', __( 'Your visitors now get the updated version. Pages that were saved are cleared and saved again as visitors open them; other caches are cleared at most every 15 minutes, so give them a little time. Run a new PageSpeed test in Arva SEO to see the change.', 'arvaseo-connector' ) ),
			'speed_keep_previous'            => array( 'success', __( 'Kept. Your visitors, and you while you’re signed in, keep the version you checked. You can use the update whenever you’re ready, until the day the earlier version is retired.', 'arvaseo-connector' ) ),
			'speed_no_update'                => array( 'info', __( 'There is no update waiting for that fix.', 'arvaseo-connector' ) ),
			'speed_webp_started'             => array( 'success', __( 'Converting your existing images in the background. You can leave this page; come back to see how far it got.', 'arvaseo-connector' ) ),
			'speed_webp_stopped'             => array( 'success', __( 'Stopped. Images converted so far keep their WebP copies; Continue picks up where it stopped.', 'arvaseo-connector' ) ),
			'speed_webp_undone'              => array( 'success', __( 'The WebP copies of your existing images were removed. Pages show the originals again.', 'arvaseo-connector' ) ),
			'speed_webp_off'                 => array( 'error', __( 'Turn on New uploads as WebP first.', 'arvaseo-connector' ) ),
			'speed_not_written'              => array( 'error', __( 'WordPress couldn’t write to your .htaccess file, so nothing changed. Ask your host to make it writable.', 'arvaseo-connector' ) ),
			'speed_unchecked'                => array( 'error', __( 'Your site couldn’t be checked from your server (some hosts block this), so the rules were taken out again to be safe. Nothing changed. Your host can add them for you: they’re listed on the card.', 'arvaseo-connector' ) ),
			'speed_server_error'             => array( 'error', __( 'Your server answered with an error once the rules were in, so they were taken out straight away. Your site is as before. Your host can say which rule it doesn’t allow.', 'arvaseo-connector' ) ),
			'speed_page_cache_on'            => array( 'success', __( 'Page caching is on: your homepage came from the cache when checked. Other pages are saved as visitors open them, and refilled in the background. Run a new PageSpeed test in Arva SEO to see the change.', 'arvaseo-connector' ) ),
			'speed_page_cache_off'           => array( 'success', __( 'Page caching is off. The saved pages, advanced-cache.php and Arva SEO’s line in wp-config.php were removed.', 'arvaseo-connector' ) ),
			'speed_page_cache_cleared'       => array( 'success', __( 'Every saved page was cleared. Pages are saved again as visitors open them, and refilled in the background.', 'arvaseo-connector' ) ),
			'speed_caches_cleared'           => array( 'success', __( 'Every cache Arva SEO can reach was cleared. The ones listed as yours to clear are waiting for you: clear them, then press “I’ve cleared it”.', 'arvaseo-connector' ) ),
			'speed_cache_handled'            => array( 'success', __( 'Noted. Old files that were kept because of that cache are deleted within an hour, after Arva SEO clears the caches it can reach once more.', 'arvaseo-connector' ) ),
			'speed_page_cache_ours'          => array( 'success', __( 'You can use Arva SEO’s page cache now. Turn off your host’s cache as it says below, then turn Page caching on.', 'arvaseo-connector' ) ),
			'speed_page_cache_host'          => array( 'success', __( 'Page caching is left to your host’s cache again.', 'arvaseo-connector' ) ),
			'speed_dropin_not_written'       => array( 'error', __( 'WordPress couldn’t write the page cache’s files (advanced-cache.php in wp-content, and WP_CACHE in wp-config.php), so nothing changed. Ask your host to make them writable.', 'arvaseo-connector' ) ),
			'speed_cache_unchecked'          => array( 'error', __( 'Your homepage couldn’t be checked from your server (some hosts block this), so page caching was taken out again to be safe. Your site is as before.', 'arvaseo-connector' ) ),
			'speed_cache_server_error'       => array( 'error', __( 'Your server answered with an error once page caching was set up, so everything was taken out straight away. Your site is as before.', 'arvaseo-connector' ) ),
			'speed_cache_not_saved_status'   => array( 'error', __( 'Your homepage didn’t answer normally when checked from your server (it redirects or shows an error), so it can’t be cached. Page caching was taken out again.', 'arvaseo-connector' ) ),
			'speed_cache_not_saved_cookie'   => array( 'error', __( 'Your homepage sets a cookie for every visitor, so it can’t be cached: visitors would share it. A plugin or your theme sets it. Page caching was taken out again.', 'arvaseo-connector' ) ),
			'speed_cache_not_saved_header'   => array( 'error', __( 'Your homepage asks not to be cached (a plugin or your host sends a no-cache header), so page caching was taken out again.', 'arvaseo-connector' ) ),
			'speed_cache_not_saved'          => array( 'error', __( 'Your homepage wasn’t served from the cache when checked, so page caching was taken out again. Your site is as before.', 'arvaseo-connector' ) ),
			'speed_cache_not_loaded'         => array( 'error', __( 'WordPress didn’t load the page cache when checked: another line in wp-config.php may turn WP_CACHE off, or your host loads its own. Page caching was taken out again.', 'arvaseo-connector' ) ),
			'speed_cache_host_first'         => array( 'error', __( 'Your host’s own page cache answered before Arva SEO’s could, so it couldn’t be checked. Turn off the host’s cache first, as Page caching says, then try again.', 'arvaseo-connector' ) ),
			'cloudflare_connected'           => array( 'success', __( 'Cloudflare is connected. From now on its copy of your pages is cleared whenever a change here affects what visitors get.', 'arvaseo-connector' ) ),
			'cloudflare_token_format'        => array( 'error', __( 'That doesn’t look like a Cloudflare API token. Copy the token Cloudflare showed when you created it (not the Global API Key).', 'arvaseo-connector' ) ),
			'cloudflare_token_refused'       => array( 'error', __( 'Cloudflare didn’t accept that token. Check that it’s active and has Zone: Read and Cache Purge for this website’s domain.', 'arvaseo-connector' ) ),
			'cloudflare_zone_missing'        => array( 'error', __( 'The token works, but it can’t see this website’s domain. Give it access to the zone (Zone Resources) for this domain, or check that the domain is on Cloudflare.', 'arvaseo-connector' ) ),
			'cloudflare_unreachable'         => array( 'error', __( 'Cloudflare couldn’t be reached from your server. Try again in a minute; if it keeps happening, your host may block outgoing connections.', 'arvaseo-connector' ) ),
			'cloudflare_cleared'             => array( 'success', __( 'Cloudflare’s copy of every page was cleared. Visitors get the current pages from now on.', 'arvaseo-connector' ) ),
			'cloudflare_clear_failed'        => array( 'error', __( 'Cloudflare didn’t clear its copy. The card below says what it answered.', 'arvaseo-connector' ) ),
			'cloudflare_checked'             => array( 'success', __( 'Checked with Cloudflare.', 'arvaseo-connector' ) ),
			'cloudflare_saved'               => array( 'success', __( 'Your Cloudflare choice was saved.', 'arvaseo-connector' ) ),
			'cloudflare_disconnected'        => array( 'success', __( 'Cloudflare is disconnected and its token was removed from this site. Nothing is cleared from now on.', 'arvaseo-connector' ) ),
			'security_started'               => array( 'success', __( 'The security scan started. It runs in the background in small batches; you can leave this page and come back.', 'arvaseo-connector' ) ),
			'security_running'               => array( 'info', __( 'A security scan is already running.', 'arvaseo-connector' ) ),
			'security_stopped'               => array( 'success', __( 'The security scan stopped. The results of the previous scan are still shown.', 'arvaseo-connector' ) ),
			'security_ignored'               => array( 'success', __( 'Marked as expected. It’s hidden from now on, unless the file changes.', 'arvaseo-connector' ) ),
			'security_unignored'             => array( 'success', __( 'It’s shown again.', 'arvaseo-connector' ) ),
			'deep_scan_started'              => array( 'success', __( 'The deep scan started. It sends the files in the background; you can leave this page and come back.', 'arvaseo-connector' ) ),
			'deep_scan_unavailable'          => array( 'info', __( 'A deep scan is already running, or deep scans aren’t allowed here yet.', 'arvaseo-connector' ) ),
			'deep_scan_stopped'              => array( 'success', __( 'The deep scan stopped. Nothing more is sent.', 'arvaseo-connector' ) ),
			'deep_scan_needs_results'        => array( 'error', __( 'Deep scans send their results the same way as the security scan: share the scan’s results first.', 'arvaseo-connector' ) ),
			'repair_done'                    => array( 'success', __( 'Done. It can be undone for 30 days under Changes made here.', 'arvaseo-connector' ) ),
			'repair_failed'                  => array( 'error', __( 'Nothing was changed.', 'arvaseo-connector' ) ),
			'compress_started'               => array( 'success', __( 'Compressing your media library started. It runs in the background, a few images at a time; you can leave this page.', 'arvaseo-connector' ) ),
			'compress_stopped'               => array( 'success', __( 'Stopped. Images already compressed stay that way; Continue carries on from here.', 'arvaseo-connector' ) ),
			'compress_restoring'             => array( 'success', __( 'Putting the original images back in the background. Files changed since they were compressed stay as they are.', 'arvaseo-connector' ) ),
			'compress_off'                   => array( 'error', __( 'Turn on Compress images first.', 'arvaseo-connector' ) ),
			'other_deactivated'              => array( 'success', __( 'The plugin was deactivated.', 'arvaseo-connector' ) ),
			'other_not_deactivated'          => array( 'error', __( 'Nothing was changed.', 'arvaseo-connector' ) ),
			'seo_checked'                    => array( 'success', __( 'Checked your home page again.', 'arvaseo-connector' ) ),
			'seo_saved'                      => array( 'success', __( 'Saved. Clear your page cache if you use one, so visitors see the change.', 'arvaseo-connector' ) ),
			'redirect_settings_saved'        => array( 'success', __( 'Saved.', 'arvaseo-connector' ) ),
			'redirect_added'                 => array( 'success', __( 'Redirect added. It runs only while “Use redirects” is on.', 'arvaseo-connector' ) ),
			'redirect_deleted'               => array( 'success', __( 'Redirect deleted.', 'arvaseo-connector' ) ),
			'redirect_failed'                => array( 'error', __( 'The redirect wasn’t saved.', 'arvaseo-connector' ) ),
			'missing_removed'                => array( 'success', __( 'Removed from the list.', 'arvaseo-connector' ) ),
			'missing_cleared'                => array( 'success', __( 'The list is empty.', 'arvaseo-connector' ) ),
			'others_kept'                    => array( 'success', __( 'Kept. Arva SEO leaves those fixes to them, and asks again if another speed plugin is activated.', 'arvaseo-connector' ) ),
		);
		foreach ( array( 'invalid_from', 'protected_from', 'invalid_target', 'bad_code', 'self', 'duplicate', 'too_many', 'loop', 'chain' ) as $arvaseo_redirect_error ) {
			$map[ 'redirect_' . $arvaseo_redirect_error ] = array( 'error', \ArvaSEO\Connector\Seo\Redirects::error_text( $arvaseo_redirect_error ) );
		}
		if ( in_array( $code, array( 'repair_done', 'repair_failed', 'other_deactivated', 'other_not_deactivated' ), true ) ) {
			// What the repair did, kept a minute for this administrator (the address has only the code).
			$said = get_transient( 'arvaseo_connector_repair_notice_' . get_current_user_id() );
			delete_transient( 'arvaseo_connector_repair_notice_' . get_current_user_id() );
			if ( is_string( $said ) && '' !== $said ) {
				$map[ $code ][1] = $said;
			}
		}
		if ( isset( $map[ $code ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible arvaseo-own"><p>%2$s</p></div>', esc_attr( $map[ $code ][0] ), esc_html( $map[ $code ][1] ) );
		}
		if ( in_array( $code, array( 'speed_on', 'speed_off', 'speed_options_saved', 'speed_css_ready', 'speed_css_regenerate', 'speed_webp_undone', 'speed_page_cache_cleared', 'speed_caches_cleared', 'speed_page_cache_on', 'speed_page_cache_off' ), true ) ) {
			self::cloudflare_notice();
		}
		if ( TokenStore::unreadable() ) {
			echo '<div class="notice notice-error arvaseo-own"><p>' . esc_html__( 'The saved Arva SEO credentials can’t be read (the site’s security keys or ARVASEO_CONNECTOR_ENCRYPTION_KEY changed). Disconnect and connect again.', 'arvaseo-connector' ) . '</p></div>';
		}
	}

	// ----- Actions ------------------------------------------------------------------------

	/**
	 * Start connecting.
	 */
	public static function connect(): void {
		self::guard( 'arvaseo_connector_connect', Capabilities::MANAGE );
		$share   = ! empty( $_POST['share_health'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$agree   = ! empty( $_POST['consent'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$content = ! empty( $_POST['allow_content'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$secure  = ! empty( $_POST['share_security'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( ( $share || $secure ) && ! $agree ) {
			self::back( 'arvaseo-connector', 'consent_required' );
		}
		wp_redirect( AuthService::start( $share, $content, $secure ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the fixed Arva SEO app address from Config.
		exit;
	}

	/**
	 * Back from Arva SEO.
	 */
	public static function callback(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You don’t have permission to connect this site.', 'arvaseo-connector' ), 403 );
		}
		// The pairing state (single-use, bound to this administrator) protects this request.
		$query = array();
		foreach ( array( 'code', 'state', 'error' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- protected by the pairing state.
				$query[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- protected by the pairing state.
			}
		}
		$result = AuthService::callback( $query );
		self::back( 'arvaseo-connector', $result['notice'] );
	}

	/**
	 * Disconnect.
	 */
	public static function disconnect(): void {
		self::guard( 'arvaseo_connector_disconnect', Capabilities::MANAGE );
		AuthService::disconnect();
		self::back( 'arvaseo-connector', 'disconnected' );
	}

	/**
	 * Test the connection.
	 */
	public static function test(): void {
		self::guard( 'arvaseo_connector_test', Capabilities::MANAGE );
		$response = ApiClient::instance()->site( 'GET', '' );
		if ( $response->ok() ) {
			SiteRegistrationService::register();
		}
		AuditLogger::info(
			'connection.tested',
			__( 'Connection tested.', 'arvaseo-connector' ),
			array(
				'http_status' => $response->status,
				'code'        => $response->error_code,
			)
		);
		self::back( 'arvaseo-connector', $response->ok() ? 'test_ok' : 'test_failed' );
	}

	/**
	 * Sync the inventory now.
	 */
	public static function sync_inventory(): void {
		self::guard( 'arvaseo_connector_sync_inventory', Capabilities::SYNC_INVENTORY );
		PluginInventoryService::sync( true );
		self::back( 'arvaseo-inventory', 'inventory_queued' );
	}

	/**
	 * Start a security scan.
	 */
	public static function security_scan(): void {
		self::guard( 'arvaseo_connector_security_scan', Capabilities::MANAGE );
		self::back( 'arvaseo-health', \ArvaSEO\Connector\Security\Scanner::start( 'manual' ) ? 'security_started' : 'security_running' );
	}

	/**
	 * Stop the security scan.
	 */
	public static function security_stop(): void {
		self::guard( 'arvaseo_connector_security_stop', Capabilities::MANAGE );
		\ArvaSEO\Connector\Security\Scanner::stop();
		self::back( 'arvaseo-health', 'security_stopped' );
	}

	/**
	 * Mark a security finding as expected, or show it again.
	 */
	public static function security_ignore(): void {
		self::guard( 'arvaseo_connector_security_ignore', Capabilities::MANAGE );
		$key    = isset( $_POST['finding'] ) ? sanitize_key( wp_unslash( $_POST['finding'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$ignore = empty( $_POST['show'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		\ArvaSEO\Connector\Security\Findings::ignore( $key, $ignore );
		\ArvaSEO\Connector\Security\Report::send();
		AuditLogger::info( $ignore ? 'security.finding_ignored' : 'security.finding_shown', $ignore ? __( 'A security finding was marked as expected.', 'arvaseo-connector' ) : __( 'A security finding is shown again.', 'arvaseo-connector' ) );
		self::back( 'arvaseo-health', $ignore ? 'security_ignored' : 'security_unignored' );
	}

	/**
	 * Allow (or stop allowing) deep scans: files sent to Arva SEO when an administrator starts one.
	 */
	public static function consent_deep_scan(): void {
		self::guard( 'arvaseo_connector_consent_deep_scan', Capabilities::MANAGE );
		$give = ! empty( $_POST['consent'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$back = isset( $_POST['back'] ) && 'health' === $_POST['back'] ? 'arvaseo-health' : 'arvaseo-diagnostics'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( $give && null === PrivacyService::security_consent() ) {
			self::back( $back, 'deep_scan_needs_results' );
		}
		PrivacyService::consent_deep_scan( $give );
		if ( ! $give ) {
			\ArvaSEO\Connector\Security\DeepScan::stop();
		}
		AuditLogger::info( $give ? 'consent.deep_scan_given' : 'consent.deep_scan_withdrawn', $give ? __( 'Deep scans allowed.', 'arvaseo-connector' ) : __( 'Deep scans no longer allowed.', 'arvaseo-connector' ) );
		SiteRegistrationService::register();
		self::back( $back, 'consent_saved' );
	}

	/**
	 * Start a deep scan.
	 */
	public static function deep_scan(): void {
		self::guard( 'arvaseo_connector_deep_scan', Capabilities::MANAGE );
		self::back( 'arvaseo-health', \ArvaSEO\Connector\Security\DeepScan::start() ? 'deep_scan_started' : 'deep_scan_unavailable' );
	}

	/**
	 * Stop the deep scan.
	 */
	public static function deep_scan_stop(): void {
		self::guard( 'arvaseo_connector_deep_scan_stop', Capabilities::MANAGE );
		\ArvaSEO\Connector\Security\DeepScan::stop();
		self::back( 'arvaseo-health', 'deep_scan_stopped' );
	}

	/**
	 * Restore a file's official copy, or move a file to quarantine.
	 */
	public static function security_repair(): void {
		self::guard( 'arvaseo_connector_security_repair', Capabilities::MANAGE );
		$key    = isset( $_POST['finding'] ) ? sanitize_key( wp_unslash( $_POST['finding'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$do     = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$result = match ( $do ) {
			'restore'     => \ArvaSEO\Connector\Security\Repairs::restore( $key ),
			'file_editor' => \ArvaSEO\Connector\Security\Repairs::file_editor( $key ),
			default       => \ArvaSEO\Connector\Security\Repairs::quarantine( $key ),
		};
		self::repair_notice( $result );
	}

	/**
	 * Undo a repair.
	 */
	public static function security_undo(): void {
		self::guard( 'arvaseo_connector_security_undo', Capabilities::MANAGE );
		$id = isset( $_POST['repair'] ) ? sanitize_text_field( wp_unslash( $_POST['repair'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		self::repair_notice( \ArvaSEO\Connector\Security\Repairs::undo( $id ) );
	}

	/**
	 * Deactivate another speed plugin the Speed page lists, when an administrator clicks for it.
	 */
	public static function deactivate_other(): void {
		self::guard( 'arvaseo_connector_deactivate_other', Capabilities::MANAGE );
		$slug   = isset( $_POST['plugin'] ) ? sanitize_key( wp_unslash( $_POST['plugin'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$result = OtherPlugins::deactivate( $slug );
		set_transient( 'arvaseo_connector_repair_notice_' . get_current_user_id(), $result['message'], MINUTE_IN_SECONDS );
		// No jump to the card: what happened shows at the top of the page.
		self::back( 'arvaseo-speed', $result['ok'] ? 'other_deactivated' : 'other_not_deactivated' );
	}

	/**
	 * Keep the other speed plugins (Speed shows one line), or show the choice again.
	 */
	public static function keep_others(): void {
		self::guard( 'arvaseo_connector_keep_others', Capabilities::MANAGE );
		$keep = isset( $_POST['keep'] ) && '1' === sanitize_key( wp_unslash( $_POST['keep'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		OtherPlugins::keep( $keep );
		if ( $keep ) {
			self::back( 'arvaseo-speed', 'others_kept' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=arvaseo-speed' ) . '#arvaseo-other-plugins' );
		exit;
	}

	/**
	 * Once, after the plugin is activated: name the other speed plugins doing some of the fixes.
	 */
	public static function other_plugins_notice(): void {
		if ( ! get_option( OtherPlugins::AFTER_ACTIVATION ) || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		delete_option( OtherPlugins::AFTER_ACTIVATION );
		$others = OtherPlugins::active();
		if ( array() === $others || 'arvaseo-speed' === self::current_page() ) {
			return; // Nothing to say, or the Speed page shows them itself.
		}
		printf(
			'<div class="notice notice-warning is-dismissible arvaseo-own"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: plugin names. */
					_n( 'Arva SEO: %s does some of the same speed fixes. Two plugins changing how the same things load can break pages, so choose which one does each job.', 'Arva SEO: %s do some of the same speed fixes. Two plugins changing how the same things load can break pages, so choose which one does each job.', count( $others ), 'arvaseo-connector' ),
					OtherPlugins::names( array_column( $others, 'name' ) )
				)
			),
			esc_url( admin_url( 'admin.php?page=arvaseo-speed#arvaseo-other-plugins' ) ),
			esc_html__( 'Review on Speed', 'arvaseo-connector' )
		);
	}

	/**
	 * Back to Health with what a repair did (the text waits a minute for this administrator).
	 *
	 * @param array{ok: bool, message: string} $result Result.
	 */
	private static function repair_notice( array $result ): void {
		set_transient( 'arvaseo_connector_repair_notice_' . get_current_user_id(), $result['message'], MINUTE_IN_SECONDS );
		self::back( 'arvaseo-health', $result['ok'] ? 'repair_done' : 'repair_failed' );
	}

	/**
	 * The scan's progress for the Health page (it also runs a batch when WP-Cron is slow).
	 */
	public static function security_progress(): void {
		check_ajax_referer( 'arvaseo_connector_security_progress' );
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( null, 403 );
		}
		\ArvaSEO\Connector\Security\Scanner::tick();
		\ArvaSEO\Connector\Security\DeepScan::tick();
		$progress = \ArvaSEO\Connector\Security\Scanner::progress();
		$deep     = \ArvaSEO\Connector\Security\DeepScan::state();
		wp_send_json_success(
			array(
				'running'   => 'running' === ( $progress['status'] ?? '' ),
				'files'     => (int) ( $progress['files'] ?? 0 ),
				'step'      => \ArvaSEO\Connector\Security\Scanner::step_label( (string) ( $progress['step'] ?? '' ) ),
				'deep'      => \ArvaSEO\Connector\Security\DeepScan::running(),
				'deep_step' => \ArvaSEO\Connector\Security\DeepScan::step_label( (string) ( $deep['step'] ?? '' ) ),
				'deep_now'  => \ArvaSEO\Connector\Security\DeepScan::progress(),
				'scan_now'  => \ArvaSEO\Connector\Security\Scanner::now(),
			)
		);
	}

	/**
	 * The Speed page's optimized CSS, while page types are waiting: fetches what's ready (at most
	 * every 15 seconds, however many tabs are open) and says how many are ready, waiting and failed.
	 */
	public static function css_progress(): void {
		check_ajax_referer( 'arvaseo_connector_css_progress' );
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( null, 403 );
		}
		if ( false === get_transient( 'arvaseo_connector_css_polled' ) ) {
			set_transient( 'arvaseo_connector_css_polled', 1, 15 );
			\ArvaSEO\Connector\Speed\CssOptimizer::sync();
		}
		wp_send_json_success( \ArvaSEO\Connector\Speed\CssOptimizer::counts() );
	}

	/**
	 * Refresh the preview's script list without replacing unsaved exclusion choices.
	 */
	public static function deferred_scripts(): void {
		check_ajax_referer( 'arvaseo_connector_deferred_scripts' );
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( null, 403 );
		}
		ob_start();
		require __DIR__ . '/views/deferred-scripts.php';
		wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
	}

	/**
	 * Recheck the website (runs in the background).
	 */
	public static function recheck(): void {
		self::guard( 'arvaseo_connector_recheck', Capabilities::SYNC_HEALTH );
		CronManager::run_soon( 'arvaseo_connector_health', 0 );
		AuditLogger::info( 'health.recheck_requested', __( 'Website recheck requested.', 'arvaseo-connector' ) );
		self::back( 'arvaseo-health', 'recheck_queued' );
	}

	/**
	 * Check for content now.
	 */
	public static function poll_now(): void {
		self::guard( 'arvaseo_connector_poll_now', Capabilities::PUBLISH_CONTENT );
		PollingService::poll();
		self::back( 'arvaseo-content', 'poll_done' );
	}

	/**
	 * Give or withdraw consent.
	 */
	public static function consent(): void {
		self::guard( 'arvaseo_connector_consent', Capabilities::MANAGE );
		$give = ! empty( $_POST['consent'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( $give ) {
			PrivacyService::consent( array( 'inventory', 'health' ) );
			AuditLogger::info( 'consent.given', __( 'Consent to share plugin inventory and Website Health given.', 'arvaseo-connector' ) );
		} else {
			PrivacyService::withdraw();
			AuditLogger::info( 'consent.withdrawn', __( 'Consent withdrawn: no inventory or health data will be sent.', 'arvaseo-connector' ) );
		}
		SiteRegistrationService::register();
		self::back( 'arvaseo-diagnostics', 'consent_saved' );
	}

	/**
	 * Agree (or stop agreeing) to share the security scan's results.
	 */
	public static function consent_security(): void {
		self::guard( 'arvaseo_connector_consent_security', Capabilities::MANAGE );
		$give = ! empty( $_POST['consent'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$back = isset( $_POST['back'] ) && 'health' === $_POST['back'] ? 'arvaseo-health' : 'arvaseo-diagnostics'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( $give && null === PrivacyService::current() ) {
			self::back( $back, 'consent_required' );
		}
		PrivacyService::consent_security( $give );
		AuditLogger::info( $give ? 'consent.security_given' : 'consent.security_withdrawn', $give ? __( 'Consent to share the security scan’s results given.', 'arvaseo-connector' ) : __( 'Consent to share the security scan’s results withdrawn.', 'arvaseo-connector' ) );
		SiteRegistrationService::register();
		if ( $give ) {
			\ArvaSEO\Connector\Security\Report::send();
			\ArvaSEO\Connector\Security\FileEdits::flush();
		}
		self::back( $back, 'consent_saved' );
	}

	/**
	 * Download diagnostics.
	 */
	public static function download_diagnostics(): void {
		self::guard( 'arvaseo_connector_diagnostics', Capabilities::MANAGE );
		AuditLogger::info( 'diagnostics.exported', __( 'Diagnostics downloaded.', 'arvaseo-connector' ) );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="arvaseo-connector-diagnostics-' . gmdate( 'Ymd-His' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo DiagnosticsService::json(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, built from an allowlist.
		exit;
	}

	// ----- PageSpeed fixes -------------------------------------------------------------------

	/**
	 * Try, turn on or turn off a PageSpeed fix.
	 */
	public static function speed(): void {
		self::guard( 'arvaseo_connector_speed', Capabilities::MANAGE );
		$fix     = isset( $_POST['fix'] ) ? sanitize_key( wp_unslash( $_POST['fix'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$to      = isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$pages   = isset( $_POST['checked'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['checked'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$checked = array() === array_diff( array( 'home', 'forms', 'menus' ), $pages );
		if ( 'use_update' === $to ) {
			// An update that waited for the administrator's check goes live for visitors.
			$error = Fixes::accept_update( $fix, $checked );
			self::back_to_fix( $fix, null === $error ? 'speed_use_update' : 'speed_' . $error );
		}
		if ( 'keep_previous' === $to ) {
			$error = Fixes::keep_previous( $fix );
			self::back_to_fix( $fix, null === $error ? 'speed_keep_previous' : 'speed_' . $error );
		}
		$error = Fixes::set( $fix, $to, $checked );
		if ( null === $error && 'page_cache' === $fix ) {
			self::back_to_fix( $fix, 'speed_page_cache_' . ( 'on' === $to ? 'on' : 'off' ) );
		}
		self::back_to_fix( $fix, null === $error ? 'speed_' . $to : 'speed_' . $error );
	}

	/** Save a reviewed asset trial; each request needs the plugin capability and a nonce. */
	public static function asset_trial(): void {
		self::guard( 'arvaseo_connector_asset_trial', Capabilities::MANAGE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard checked capability and nonce.
		$feature  = isset( $_POST['feature'] ) ? sanitize_key( wp_unslash( $_POST['feature'] ) ) : '';
		$action   = isset( $_POST['trial_action'] ) ? sanitize_key( wp_unslash( $_POST['trial_action'] ) ) : '';
		$selected = isset( $_POST['assets'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['assets'] ) ) : array();
		$result   = \ArvaSEO\Connector\Speed\SafeAssetTrials::change( $feature, $action, $selected, ! empty( $_POST['checked'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		set_transient( 'arvaseo_connector_asset_trial_notice_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=arvaseo-speed#arvaseo-asset-trials' ) );
		exit;
	}

	/**
	 * Save a card's choices: the extras to remove, what Defer scripts leaves alone, or the
	 * pages, images and frames every fix leaves alone.
	 */
	public static function speed_options(): void {
		self::guard( 'arvaseo_connector_speed_options', Capabilities::MANAGE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$fix  = isset( $_POST['fix'] ) ? sanitize_key( wp_unslash( $_POST['fix'] ) ) : 'wp_extras';
		$list = static fn ( string $key ): array => isset( $_POST[ $key ] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST[ $key ] ) ) : array();
		$text = static fn ( string $key ): string => isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
		if ( 'defer_scripts' === $fix ) {
			$exclude = $text( 'defer_exclude' );
			if ( isset( $_POST['leave_alone'] ) ) {
				// "Leave alone" next to a script it deferred: that one is added to the list.
				$exclude .= "\n" . sanitize_key( wp_unslash( $_POST['leave_alone'] ) );
			}
			$choices = array(
				'defer_exclude' => $exclude,
				'defer_plugins' => $list( 'defer_plugins' ),
			);
			if ( isset( $_POST['js_loading_mode'] ) ) {
				$choices['js_loading_mode'] = sanitize_key( wp_unslash( $_POST['js_loading_mode'] ) );
			}
			if ( isset( $_POST['move_jquery_shown'] ) ) {
				$choices['move_jquery'] = ! empty( $_POST['move_jquery'] );
			}
		} elseif ( 'css_delivery' === $fix ) {
			$fix     = 'critical_css';
			$choices = array(
				'ucss_inline'      => ! empty( $_POST['ucss_inline'] ),
				'ccss_per_url'     => ! empty( $_POST['ccss_per_url'] ),
				'css_async_inline' => ! empty( $_POST['css_async_inline'] ),
				'late_icons'       => ! empty( $_POST['late_icons'] ),
			);
		} elseif ( in_array( $fix, array( 'combine_inline_css', 'combine_inline_js' ), true ) ) {
			$field   = $fix . '_ids';
			$choices = array( $field => isset( $_POST[ $field ] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ $field ] ) ) : array() );
		} elseif ( in_array( $fix, array( 'combine_external_css', 'combine_external_js' ), true ) ) {
			$choices = array( 'external_asset_urls' => $text( 'external_asset_urls' ) );
		} elseif ( 'remote' === $fix ) {
			$choices = array( 'remote' => ! empty( $_POST['remote'] ) );
		} elseif ( in_array( $fix, array( 'critical_css', 'unused_css', 'minify_css', 'combine_css' ), true ) ) {
			$choices = array( 'css_exclude' => $text( 'css_exclude' ) );
		} elseif ( in_array( $fix, array( 'minify_js', 'combine_js' ), true ) ) {
			if ( isset( $_POST['optimization_policy_shown'] ) ) {
				$choices = array(
					$fix . '_separate' => ! empty( $_POST['optimization_separate'] ),
					$fix . '_exclude'  => $text( 'optimization_exclude' ),
				);
			} else {
				// Forms opened before this update retain their original shared-list behavior.
				$choices = array( 'defer_exclude' => $text( 'defer_exclude' ) );
			}
		} elseif ( 'dns_prefetch' === $fix ) {
			$choices = array( 'dns_prefetch_origins' => $text( 'dns_prefetch_origins' ) );
		} elseif ( 'preconnect' === $fix ) {
			$choices = array(
				'preconnect_origins'   => $text( 'preconnect_origins' ),
				'preconnect_anonymous' => ! empty( $_POST['preconnect_anonymous'] ),
			);
		} elseif ( 'delay_scripts' === $fix ) {
			$choices = array( 'delay_scripts' => $text( 'delay_scripts' ) );
		} elseif ( 'google_fonts' === $fix ) {
			$choices = array( 'fonts_local' => ! empty( $_POST['fonts_local'] ) );
		} elseif ( 'minify_html' === $fix ) {
			$choices = array( 'html_keep_comments' => $text( 'html_keep_comments' ) );
		} elseif ( 'exclusions' === $fix ) {
			$choices = array(
				'exclude_pages'    => $text( 'exclude_pages' ),
				'exclude_elements' => $text( 'exclude_elements' ),
				'eager_images'     => isset( $_POST['eager_images'] ) ? absint( $_POST['eager_images'] ) : Fixes::EAGER_IMAGES,
			);
			if ( isset( $_POST['html_keep_comments'] ) ) {
				$choices['html_keep_comments'] = $text( 'html_keep_comments' );
			}
			if ( isset( $_POST['shop_pages_shown'] ) ) {
				$choices['shop_pages'] = ! empty( $_POST['shop_pages'] );
			}
		} else {
			$fix     = 'wp_extras';
			$choices = array( 'extras' => array_fill_keys( $list( 'extras' ), true ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		Fixes::save_choices( $choices );
		self::back_to_fix( $fix, 'speed_options_saved' );
	}

	/** Database maintenance stays in WordPress, behind an administrator form and nonce. */
	public static function database(): void {
		self::guard( 'arvaseo_connector_database', Capabilities::MANAGE );
		if ( ! current_user_can( 'delete_others_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to clean up the database.', 'arvaseo-connector' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard verifies nonce and capability above.
		$do  = sanitize_key( wp_unslash( $_POST['database_action'] ?? '' ) );
		$ack = ! empty( $_POST['acknowledged'] );
		$ok  = false;
		if ( 'count' === $do ) {
			$ok = ! \ArvaSEO\Connector\Maintenance\DatabaseCleanup::counts( true )['error'];
		} elseif ( 'start' === $do ) {
			$counts = \ArvaSEO\Connector\Maintenance\DatabaseCleanup::counts();
			$ok     = $counts['at'] > 0 && ! $counts['error'] && \ArvaSEO\Connector\Maintenance\DatabaseCleanup::start( $ack );
		} elseif ( 'cancel' === $do ) {
			\ArvaSEO\Connector\Maintenance\DatabaseCleanup::cancel();
			$ok = true;
		} elseif ( 'weekly' === $do ) {
			$enabled = ! empty( $_POST['weekly'] );
			$ok      = ( ! $enabled || $ack ) && \ArvaSEO\Connector\Maintenance\DatabaseCleanup::set_weekly( $enabled );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		self::back( 'arvaseo-health', $ok ? 'database_saved' : 'database_check' );
	}

	/** Run or refresh PageSpeed only after an explicit administrator form submission. */
	public static function pagespeed(): void {
		self::guard( 'arvaseo_connector_pagespeed', Capabilities::MANAGE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard verifies this form nonce and capability above.
		$result = \ArvaSEO\Connector\Speed\PageSpeed::request(
			sanitize_key( wp_unslash( $_POST['test_action'] ?? '' ) ),
			is_string( $_POST['test_url'] ?? null ) ? esc_url_raw( wp_unslash( $_POST['test_url'] ) ) : '',
			array_map( 'sanitize_key', array_filter( (array) wp_unslash( $_POST['devices'] ?? array() ), 'is_string' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every string is sanitized by sanitize_key; nested values are discarded.
			absint( wp_unslash( $_POST['runs'] ?? 3 ) ),
			sanitize_text_field( wp_unslash( $_POST['request_id'] ?? '' ) )
		);
		set_transient( 'arvaseo_pagespeed_notice_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=arvaseo-speed#arvaseo-pagespeed-tests' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		exit;
	}

	/** Recover a single known page; regeneration requires its own acknowledgement. */
	public static function css_page(): void {
		self::guard( 'arvaseo_connector_css_page', Capabilities::MANAGE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard verifies this form nonce and capability.
		$result = \ArvaSEO\Connector\Speed\CssOptimizer::page_action(
			sanitize_text_field( wp_unslash( $_POST['signature'] ?? '' ) ),
			'regenerate' === sanitize_key( wp_unslash( $_POST['page_action'] ?? '' ) ),
			isset( $_POST['checked'] ) && '1' === $_POST['checked'],
			sanitize_text_field( wp_unslash( $_POST['request_id'] ?? '' ) )
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		set_transient( 'arvaseo_css_page_notice_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=arvaseo-speed#arvaseo-css-quota' ) );
		exit;
	}

	/** Read the CSS balance without queuing, regenerating or changing any optimization. */
	public static function css_quota(): void {
		self::guard( 'arvaseo_connector_css_quota', Capabilities::MANAGE );
		$result = \ArvaSEO\Connector\Speed\CssAllowance::refresh();
		set_transient( 'arvaseo_connector_css_quota_notice_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=arvaseo-speed#arvaseo-css-quota' ) );
		exit;
	}

	/**
	 * Optimized CSS: work out the main page types now, regenerate every one, or check for results.
	 */
	public static function css(): void {
		self::guard( 'arvaseo_connector_css', Capabilities::MANAGE );
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$fix = isset( $_POST['fix'] ) ? sanitize_key( wp_unslash( $_POST['fix'] ) ) : 'unused_css'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( 'regenerate' === $do ) {
			\ArvaSEO\Connector\Speed\CssOptimizer::forget_all();
			\ArvaSEO\Connector\Speed\CssOptimizer::queue_samples();
			$notice = 'speed_css_regenerate';
		} elseif ( 'check' === $do ) {
			$ready  = \ArvaSEO\Connector\Speed\CssOptimizer::sync()['ready'];
			$notice = $ready > 0 ? 'speed_css_ready' : 'speed_css_waiting';
		} else {
			\ArvaSEO\Connector\Speed\CssOptimizer::retry_failed();
			\ArvaSEO\Connector\Speed\CssOptimizer::queue_samples();
			\ArvaSEO\Connector\Speed\CssOptimizer::sync();
			$notice = 'speed_css_queued';
		}
		self::back_to_fix( $fix, $notice );
	}

	/**
	 * Convert existing images to WebP: start or continue, stop, or undo.
	 */
	public static function webp(): void {
		self::guard( 'arvaseo_connector_webp', Capabilities::MANAGE );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( 'stop' === $do ) {
			\ArvaSEO\Connector\Speed\WebpLibrary::stop();
			$notice = 'speed_webp_stopped';
		} elseif ( 'undo' === $do ) {
			\ArvaSEO\Connector\Speed\WebpLibrary::undo();
			$notice = 'speed_webp_undone';
		} else {
			$notice = \ArvaSEO\Connector\Speed\WebpLibrary::start() ? 'speed_webp_started' : 'speed_webp_off';
		}
		self::back_to_fix( 'webp_uploads', $notice );
	}

	/**
	 * Compress images: the library (start, stop, put the originals back) and the choices.
	 */
	public static function compress(): void {
		self::guard( 'arvaseo_connector_compress', Capabilities::MANAGE );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( 'stop' === $do ) {
			\ArvaSEO\Connector\Speed\ImageCompression::stop();
			$notice = 'compress_stopped';
		} elseif ( 'restore' === $do ) {
			\ArvaSEO\Connector\Speed\ImageCompression::restore_all();
			$notice = 'compress_restoring';
		} elseif ( 'options' === $do ) {
			\ArvaSEO\Connector\Speed\ImageCompression::keep_originals( ! empty( $_POST['keep_originals'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			$cloud = ! empty( $_POST['cloud'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			if ( TokenStore::is_connected() && null !== PrivacyService::current() && PrivacyService::allows( 'image_compression' ) !== $cloud ) {
				PrivacyService::consent_images( $cloud );
				AuditLogger::info( $cloud ? 'consent.images_given' : 'consent.images_withdrawn', $cloud ? __( 'Arva SEO’s servers may compress images.', 'arvaseo-connector' ) : __( 'Arva SEO’s servers no longer compress images.', 'arvaseo-connector' ) );
				SiteRegistrationService::register();
			}
			$notice = 'speed_options_saved';
		} else {
			$notice = \ArvaSEO\Connector\Speed\ImageCompression::start() ? 'compress_started' : 'compress_off';
		}
		self::back_to_fix( 'compress_images', $notice );
	}

	/**
	 * Cloudflare: connect with a token, clear its copy, check again, choose, disconnect.
	 */
	public static function cloudflare(): void {
		self::guard( 'arvaseo_connector_cloudflare', Capabilities::MANAGE );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( 'connect' === $do ) {
			$token  = isset( $_POST['cloudflare_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cloudflare_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			$error  = Cloudflare::connect( $token );
			$notice = null === $error ? 'cloudflare_connected' : 'cloudflare_' . $error;
		} elseif ( 'purge' === $do ) {
			$notice = Cloudflare::purge_everything( 'manual' ) ? 'cloudflare_cleared' : 'cloudflare_clear_failed';
		} elseif ( 'check' === $do ) {
			Cloudflare::check();
			$notice = 'cloudflare_checked';
		} elseif ( 'options' === $do ) {
			Cloudflare::set_posts( ! empty( $_POST['clear_posts'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			$notice = 'cloudflare_saved';
		} elseif ( 'disconnect' === $do ) {
			Cloudflare::disconnect();
			$notice = 'cloudflare_disconnected';
		} else {
			$notice = 'speed_invalid';
		}
		wp_safe_redirect( add_query_arg( 'arvaseo_notice', $notice, admin_url( 'admin.php?page=arvaseo-speed' ) ) . '#arvaseo-cloudflare' );
		exit;
	}

	/**
	 * Page caching: clear it (from the Speed page or the toolbar), save its choices, choose between
	 * the host's cache and Arva SEO's, or download the .htaccess backup.
	 */
	public static function page_cache(): void {
		self::guard( 'arvaseo_connector_page_cache', Capabilities::MANAGE );
		// phpcs:disable WordPress.Security.NonceVerification -- checked in guard().
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		if ( 'clear' === $do ) {
			Fixes::pages_changed( 'cleared' );
			AuditLogger::info( 'speed.page_cache_clear', __( 'Page caching: cleared by hand.', 'arvaseo-connector' ) );
			$back = wp_get_referer();
			if ( is_string( $back ) && ! str_contains( $back, 'page=arvaseo-speed' ) ) {
				// From the toolbar on one of the site's pages: back to it.
				wp_safe_redirect( $back );
				exit;
			}
			self::back_to_fix( 'page_cache', 'speed_page_cache_cleared' );
		}
		if ( 'options' === $do ) {
			\ArvaSEO\Connector\Speed\PageCache::save_choices( ! empty( $_POST['phones'] ), ! empty( $_POST['preload'] ) );
			self::back_to_fix( 'page_cache', 'speed_options_saved' );
		}
		if ( 'ours' === $do || 'host' === $do ) {
			\ArvaSEO\Connector\Speed\PageCache::use_over_host( 'ours' === $do );
			self::back_to_fix( 'page_cache', 'ours' === $do ? 'speed_page_cache_ours' : 'speed_page_cache_host' );
		}
		if ( 'backup' === $do ) {
			$which  = isset( $_REQUEST['which'] ) && 'latest' === $_REQUEST['which'] ? 'latest' : 'original';
			$backup = \ArvaSEO\Connector\Speed\ServerRules::backups()[ $which ] ?? null;
			if ( null === $backup ) {
				self::back_to_fix( 'page_cache', 'speed_invalid' );
			}
			AuditLogger::info( 'speed.htaccess_backup_downloaded', __( 'The .htaccess backup was downloaded.', 'arvaseo-connector' ), array( 'which' => $which ) );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="htaccess-backup-' . gmdate( 'Ymd-His', (int) strtotime( $backup['at'] ) ) . '.txt"' );
			header( 'X-Content-Type-Options: nosniff' );
			echo $backup['contents']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a plain-text download of the site's own file.
			exit;
		}
		// phpcs:enable WordPress.Security.NonceVerification
		self::back_to_fix( 'page_cache', 'speed_invalid' );
	}

	/** Verify only the anonymous homepage after an explicit protected administrator request. */
	public static function public_delivery(): void {
		self::guard( 'arvaseo_connector_public_delivery', Capabilities::MANAGE );
		\ArvaSEO\Connector\Speed\PublicDelivery::verify();
		wp_safe_redirect( admin_url( 'admin.php?page=arvaseo-speed#arvaseo-public-delivery' ) );
		exit;
	}

	/**
	 * Other caches on this site: clear every cache now (from the card or the toolbar), or say a
	 * cache Arva SEO can't reach was cleared by hand.
	 */
	public static function other_caches(): void {
		self::guard( 'arvaseo_connector_other_caches', Capabilities::MANAGE );
		// phpcs:disable WordPress.Security.NonceVerification -- checked in guard().
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		if ( 'clear' === $do ) {
			// Arva SEO's own page cache, Cloudflare and every other cache found, at once.
			Fixes::pages_changed( 'cleared' );
			$back = wp_get_referer();
			if ( is_string( $back ) && ! str_contains( $back, 'page=arvaseo-speed' ) ) {
				// From the toolbar on one of the site's pages: back to it.
				wp_safe_redirect( $back );
				exit;
			}
			wp_safe_redirect( add_query_arg( 'arvaseo_notice', 'speed_caches_cleared', admin_url( 'admin.php?page=arvaseo-speed' ) ) . '#arvaseo-other-caches' );
			exit;
		}
		if ( 'handled' === $do ) {
			$cache  = isset( $_POST['cache'] ) ? sanitize_key( wp_unslash( $_POST['cache'] ) ) : '';
			$notice = \ArvaSEO\Connector\Speed\OtherCaches::mark_handled( $cache ) ? 'speed_cache_handled' : 'speed_invalid';
			wp_safe_redirect( add_query_arg( 'arvaseo_notice', $notice, admin_url( 'admin.php?page=arvaseo-speed' ) ) . '#arvaseo-other-caches' );
			exit;
		}
		// phpcs:enable WordPress.Security.NonceVerification
		self::back( 'arvaseo-speed', 'speed_invalid' );
	}

	/**
	 * After a change on Speed: what Cloudflare did with its copy of the pages.
	 */
	private static function cloudflare_notice(): void {
		if ( ! Cloudflare::connected() ) {
			return;
		}
		$details = Cloudflare::details();
		$last    = $details['last'];
		if ( $details['everything'] ) {
			$message = array( 'info', __( 'Cloudflare’s copy of your pages is cleared within a minute.', 'arvaseo-connector' ) );
		} elseif ( null !== $last && 'everything' === $last['what'] && strtotime( $last['at'] ) > time() - 2 * MINUTE_IN_SECONDS ) {
			$message = $last['ok']
				? array( 'success', __( 'Cloudflare’s copy of your pages was cleared too, so visitors get the change straight away.', 'arvaseo-connector' ) )
				: array( 'error', __( 'Cloudflare’s copy of your pages couldn’t be cleared. The Cloudflare card below says why; you can clear it there.', 'arvaseo-connector' ) );
		} else {
			return;
		}
		printf( '<div class="notice notice-%1$s is-dismissible arvaseo-own"><p>%2$s</p></div>', esc_attr( $message[0] ), esc_html( $message[1] ) );
	}

	/**
	 * For a week after Defer scripts goes on: where to turn it off if something stopped working.
	 */
	public static function defer_notice(): void {
		$on_at = Fixes::stored()['defer_on_at'];
		if ( ! current_user_can( Capabilities::MANAGE ) || 'on' !== Fixes::state( 'defer_scripts' ) || null === $on_at || $on_at < time() - WEEK_IN_SECONDS ) {
			return;
		}
		printf(
			'<div class="notice notice-warning arvaseo-own"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Arva SEO: Defer scripts is on. If something stopped working on your site, such as a menu, slider, form or checkout, turn it off or leave that script alone.', 'arvaseo-connector' ),
			esc_url( admin_url( 'admin.php?page=arvaseo-speed#' . Fixes::anchor( 'defer_scripts' ) ) ),
			esc_html__( 'Speed', 'arvaseo-connector' )
		);
	}

	/**
	 * One notice per release, on the Plugins screen and on Arva SEO's Home (the other screens stay
	 * clear; Speed shows its own): fixes whose update waits for the administrator's check. Dismissing
	 * it hides it until a different set of fixes waits.
	 */
	public static function updates_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$waiting = Changes::waiting_fixes();
		if ( array() === $waiting || get_option( self::UPDATES_DISMISSED ) === self::updates_key( $waiting ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$page   = self::current_page();
		if ( ( '' !== $page && 'arvaseo-connector' !== $page ) || ( '' === $page && ( null === $screen || 'plugins' !== $screen->id ) ) ) {
			return;
		}
		$count   = count( $waiting );
		$version = '';
		foreach ( $waiting as $entries ) {
			foreach ( $entries as $entry ) {
				$version = Changes::announced_in( $entry['id'] );
			}
		}
		$dismiss = wp_nonce_url( add_query_arg( 'action', 'arvaseo_connector_dismiss_updates', admin_url( 'admin-post.php' ) ), 'arvaseo_connector_dismiss_updates' );
		printf(
			'<div class="notice notice-warning arvaseo-own"><p>%1$s <a href="%2$s">%3$s</a> <a href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: plugin version, 2: number of fixes. */
					_n( 'Arva SEO %1$s changed %2$d fix you use. Your visitors keep what you checked until you say so. Check it.', 'Arva SEO %1$s changed %2$d fixes you use. Your visitors keep what you checked until you say so. Check them.', $count, 'arvaseo-connector' ),
					$version,
					$count
				)
			),
			esc_url( admin_url( 'admin.php?page=arvaseo-speed#' . Fixes::anchor( (string) array_key_first( $waiting ) ) ) ),
			esc_html__( 'Check on Speed', 'arvaseo-connector' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'arvaseo-connector' )
		);
	}

	/**
	 * A short key for the fixes that wait, so the dismissed notice comes back when others do.
	 *
	 * @param array<string, mixed> $waiting Changes::waiting_fixes().
	 */
	public static function updates_key( array $waiting ): string {
		$keys = array();
		foreach ( $waiting as $fix => $entries ) {
			$keys[] = $fix . ':' . implode( ',', array_column( (array) $entries, 'id' ) );
		}
		sort( $keys );
		return substr( md5( implode( '|', $keys ) ), 0, 12 );
	}

	/**
	 * Hide the notice about updates to check, until different fixes wait.
	 */
	public static function dismiss_updates(): void {
		self::guard( 'arvaseo_connector_dismiss_updates', Capabilities::MANAGE );
		update_option( self::UPDATES_DISMISSED, self::updates_key( Changes::waiting_fixes() ), false );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=arvaseo-speed' ) );
		exit;
	}

	/**
	 * Back to a fix's card with a notice code.
	 *
	 * @param string $fix    Fix ID.
	 * @param string $notice Notice code.
	 */
	private static function back_to_fix( string $fix, string $notice ): void {
		$anchor = isset( Fixes::all()[ $fix ] ) ? '#' . Fixes::anchor( $fix ) : ( 'exclusions' === $fix ? '#arvaseo-speed-exclusions' : ( 'remote' === $fix ? '#arvaseo-speed-remote' : '' ) );
		wp_safe_redirect( add_query_arg( 'arvaseo_notice', $notice, admin_url( 'admin.php?page=arvaseo-speed' ) ) . $anchor );
		exit;
	}

	// ----- Settings -----------------------------------------------------------------------

	/**
	 * Settings API registration.
	 */
	public static function register_settings(): void {
		register_setting(
			'arvaseo_connector',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Styles and the small script (only on our pages).
	 *
	 * @param string $hook Screen hook.
	 */
	public static function assets( string $hook ): void {
		if ( ! str_contains( $hook, 'arvaseo' ) ) {
			return;
		}
		wp_enqueue_style( 'arvaseo-connector-admin', plugins_url( 'assets/admin.css', ARVASEO_CONNECTOR_FILE ), array(), ARVASEO_CONNECTOR_VERSION . '-1' );
		wp_enqueue_script( 'arvaseo-connector-admin', plugins_url( 'assets/admin.js', ARVASEO_CONNECTOR_FILE ), array(), ARVASEO_CONNECTOR_VERSION, true );
		wp_enqueue_script( 'arvaseo-connector-speed-navigation', plugins_url( 'assets/admin-speed-navigation.js', ARVASEO_CONNECTOR_FILE ), array( 'arvaseo-connector-admin' ), ARVASEO_CONNECTOR_VERSION, true );
		wp_localize_script(
			'arvaseo-connector-admin',
			'arvaseoConnector',
			array(
				'copied'                 => __( 'Copied.', 'arvaseo-connector' ),
				'confirmRestore'         => __( 'Replace this file with WordPress.org’s official copy? The current file is kept for 30 days, so you can undo it.', 'arvaseo-connector' ),
				'confirmDeactivate'      => __( 'Deactivate this plugin? Its settings stay, so you can activate it again from the Plugins page. Clear any page cache afterwards.', 'arvaseo-connector' ),
				'confirmCompressRestore' => __( 'Put the original images back? Files changed since they were compressed stay as they are.', 'arvaseo-connector' ),
				'confirmQuarantine'      => __( 'Move this file to quarantine, where it can’t run? It’s kept for 30 days, so you can undo it. If you’re not sure what it does, back up your site first.', 'arvaseo-connector' ),
				'confirmDisconnect'      => __( 'Disconnect this site from Arva SEO? Credentials are removed and revoked, and nothing more is sent or received until you connect again.', 'arvaseo-connector' ),
				'confirmFull'            => __( 'Full publishing lets Arva SEO users publish posts on this site immediately, within the default author’s permissions. Continue?', 'arvaseo-connector' ),
				'confirmOverwrite'       => __( 'With this on, content sent again from Arva SEO replaces edits made here in WordPress (a revision is kept). Continue?', 'arvaseo-connector' ),
				'confirmSeoUpdates'      => __( 'With this on, Arva SEO users can change the SEO title and meta description of published posts, pages and products on this site. Each change can be undone from Arva SEO. Continue?', 'arvaseo-connector' ),
				'confirmLinkUpdates'     => __( 'With this on, Arva SEO users can add links between your pages inside page text, after approving each one in Arva SEO. A link is only added around the exact words shown, never inside an existing link, and each change can be undone from Arva SEO. WordPress keeps the earlier version of the page in its revisions. Continue?', 'arvaseo-connector' ),
				'confirmBusinessMarkup'  => __( 'With this on, Arva SEO users can add your business details (name, services, area, phone, address, hours) to your pages for Google, after approving them in Arva SEO. It can be undone from Arva SEO. Continue?', 'arvaseo-connector' ),
				'confirmPictureUpdates'  => __( 'With this on, Arva SEO users can set the descriptions (alt text) of the pictures on this site, after approving them in Arva SEO. A description anyone wrote since is never replaced, and each change can be undone from Arva SEO. Continue?', 'arvaseo-connector' ),
				'confirmDefer'           => __( 'Turn on Defer scripts for every visitor? It changes how scripts load, and some menus, sliders, forms, chat widgets or checkouts may stop working. If anything does, turn it off on this page or leave that script alone. Continue?', 'arvaseo-connector' ),
				'confirmRisky'           => __( 'This changes how parts of your pages load for every visitor. Check your important pages afterwards, and turn it off here if anything looks wrong. Continue?', 'arvaseo-connector' ),
				'confirmCssRegenerate'   => __( 'Refresh optimized CSS while keeping existing files? Unchanged per-file results can be regenerated free once a week; other new renders may use one page optimization each. Old-format bulk results are downloaded again without a new render.', 'arvaseo-connector' ),
				'confirmWebpUndo'        => __( 'Remove the WebP copies of your existing images? Pages show the originals again; you can convert them again later.', 'arvaseo-connector' ),
				'confirmRedirectDelete'  => __( 'Delete this redirect? Visitors who use the old address will see the missing page again.', 'arvaseo-connector' ),
				'confirmClearMissing'    => __( 'Empty the list of broken addresses? Redirects you made stay.', 'arvaseo-connector' ),
				'confirmCloudflareOff'   => __( 'Disconnect Cloudflare? Its token is removed from this site, and its copy of your pages is no longer cleared when something changes here.', 'arvaseo-connector' ),
				'ajaxUrl'                => admin_url( 'admin-ajax.php' ),
				'securityNonce'          => wp_create_nonce( 'arvaseo_connector_security_progress' ),
				'deferredNonce'          => wp_create_nonce( 'arvaseo_connector_deferred_scripts' ),
				'cssNonce'               => wp_create_nonce( 'arvaseo_connector_css_progress' ),
				/* translators: 1: what the scan is checking, 2: number of files. */
			)
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		if ( current_user_can( Capabilities::MANAGE ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=arvaseo-speed' ) ) . '">' . esc_html__( 'Speed', 'arvaseo-connector' ) . '</a>' );
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=arvaseo-connector' ) ) . '">' . esc_html( self::title( 'arvaseo-connector' ) ) . '</a>' );
		}
		return $links;
	}

	// ----- Helpers ------------------------------------------------------------------------

	/**
	 * A nonce'd POST form button.
	 *
	 * @param string $action  admin-post action.
	 * @param string $label   Button label.
	 * @param string $css_class Button classes.
	 * @param string $confirm data-confirm key.
	 */
	public static function button( string $action, string $label, string $css_class = 'arvaseo-btn arvaseo-btn--sm', string $confirm = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="arvaseo-inline-form"' . ( '' !== $confirm ? ' data-arvaseo-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( $action );
		echo '<button type="submit" class="' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * A status label (text, not colour alone).
	 *
	 * @param string $tone  good|warn|bad|neutral|acc.
	 * @param string $label Text.
	 */
	public static function badge( string $tone, string $label ): string {
		$tone = in_array( $tone, array( 'good', 'warn', 'bad', 'neutral', 'acc', 'lime' ), true ) ? $tone : 'neutral';
		return '<span class="arvaseo-chip arvaseo-chip--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Date and time in the site's time zone.
	 *
	 * @param int|string|null $time Unix time or ISO string.
	 */
	public static function when( $time ): string {
		if ( null === $time || '' === $time || 0 === $time ) {
			return __( 'Never', 'arvaseo-connector' );
		}
		$ts = is_numeric( $time ) ? (int) $time : strtotime( (string) $time );
		if ( ! $ts ) {
			return __( 'Unknown', 'arvaseo-connector' );
		}
		/* translators: 1: date and time, 2: relative time such as "5 mins". */
		return sprintf( __( '%1$s (%2$s ago)', 'arvaseo-connector' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ), human_time_diff( $ts ) );
	}

	/**
	 * Nonce and capability.
	 *
	 * @param string $action Nonce action.
	 * @param string $cap    Capability.
	 */
	private static function guard( string $action, string $cap ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You don’t have permission to do that.', 'arvaseo-connector' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirect back to a page with a notice code.
	 *
	 * @param string $page   Page slug.
	 * @param string $notice Notice code.
	 */
	private static function back( string $page, string $notice ): void {
		wp_safe_redirect( add_query_arg( 'arvaseo_notice', $notice, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	/**
	 * Menu icon (the Arva SEO mark, single colour so WordPress can tint it).
	 */
	private static function menu_icon(): string {
		// The brand's single-colour mark (brand/arvaseo-icon-mono-black.svg), tinted by WordPress.
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><path d="M8 0H24A8 8 0 0 1 32 8V24A8 8 0 0 1 24 32H8A8 8 0 0 1 0 24V8A8 8 0 0 1 8 0ZM9 22.5 15.2 9h1.6L23 22.5h-3.1l-1.2-2.8h-5.4l-1.2 2.8H9Zm5.1-5.3h3.8L16 12.6l-1.9 4.6ZM21 9.5a2.5 2.5 0 1 0 5 0a2.5 2.5 0 1 0-5 0Z" fill="black" fill-rule="evenodd"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- data URI for the menu icon.
	}
}
