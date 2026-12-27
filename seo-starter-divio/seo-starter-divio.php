<?php
/**
 * Plugin Name: SEO Starter Divio
 * Description: Full-Site Technical SEO, Unlimited Batched Site Crawler, Architecture (Orphans/Duplicates/404s), Paragraph Edit Advisor, Auto-Questions, Auto-Backlinks, Spam Guard & Complete B&W PDF Reports.
 * Version: 1.7.0
 * Author: Divio
 * Text Domain: seo-starter-divio
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIVIO_SEO_VERSION', '1.7.0' );
define( 'DIVIO_SEO_FILE', __FILE__ );
define( 'DIVIO_SEO_BASENAME', plugin_basename( __FILE__ ) );

register_activation_hook( __FILE__, array( 'Divio_SEO_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Divio_SEO_Plugin', 'deactivate' ) );

final class Divio_SEO_Plugin {
	public static function init() {
		Divio_Cron::init();
		Divio_Updater::init();
		if ( is_admin() ) {
			Divio_DB::maybe_upgrade();
			Divio_Admin::init();
		} else {
			add_action( 'template_redirect', array( __CLASS__, 'capture_referrer' ) );
		}
		add_filter( 'wp_robots', array( __CLASS__, 'enforce_noindex' ), 99 );
		add_filter( 'the_content', array( __CLASS__, 'enforce_sponsored' ), 99 );
		add_action( 'wp_head', array( 'Divio_Technical_SEO', 'output_schema' ), 20 );
	}

	public static function activate() {
		Divio_DB::create_tables();
		update_option( 'divio_db_version', DIVIO_SEO_VERSION );
		Divio_Cron::schedule();
		if ( false === get_option( 'divio_seo_settings' ) ) {
			update_option( 'divio_seo_settings', array(
				'auto_sponsored' => 0, 'auto_noindex_thin' => 0, 'auto_schema' => 1, 'auto_backlink_catch' => 1,
				'thin_word_limit' => 250, 'affiliate_patterns' => '/go/,/out/,/ref/,?aff=,amzn.to,bit.ly',
				'target_domain' => '', 'gemini_api_key' => '', 'gemini_model' => 'gemini-3.8-flash',
				'brand_voice' => '', 'saas_proxy_url' => '', 'update_manifest_url' => '',
			) );
		}
	}

	public static function deactivate() { Divio_Cron::unschedule(); }

	public static function capture_referrer() {
		if ( empty( $_SERVER['HTTP_REFERER'] ) ) { return; }
		$s = get_option( 'divio_seo_settings', array() );
		if ( isset( $s['auto_backlink_catch'] ) && empty( $s['auto_backlink_catch'] ) ) { return; }
		$ref = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
		$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
		$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( ! $host || $host === $own ) { return; }
		foreach ( array( 'google.', 'bing.com', 'yahoo.com', 'duckduckgo.', 'baidu.', 'yandex.', 't.co', 'l.facebook.', 'l.instagram.' ) as $sk ) {
			if ( false !== strpos( $host, $sk ) ) { return; }
		}
		$q = get_option( 'divio_pending_referrers', array() );
		if ( ! is_array( $q ) ) { $q = array(); }
		if ( count( $q ) < 30 && ! isset( $q[ $ref ] ) ) { $q[ $ref ] = home_url( add_query_arg( array() ) ); update_option( 'divio_pending_referrers', $q, false ); }
	}

	public static function enforce_noindex( array $robots ): array {
		if ( ! is_singular() || ! ( $pid = get_queried_object_id() ) ) { return $robots; }
		if ( '1' === get_post_meta( $pid, '_divio_noindex', true ) ) { $robots['noindex'] = true; $robots['follow'] = true; unset( $robots['index'] ); return $robots; }
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_noindex_thin'] ) && ( $p = get_post( $pid ) ) ) {
			$wc = str_word_count( wp_strip_all_tags( $p->post_content ) ); $lm = ! empty( $s['thin_word_limit'] ) ? absint( $s['thin_word_limit'] ) : 250;
			if ( $wc > 0 && $wc < $lm ) { $robots['noindex'] = true; $robots['follow'] = true; unset( $robots['index'] ); }
		}
		return $robots;
	}

	public static function enforce_sponsored( string $content ): string {
		if ( is_admin() || empty( $content ) ) { return $content; }
		$s = get_option( 'divio_seo_settings', array() );
		return ! empty( $s['auto_sponsored'] ) ? Divio_Auditors::enforce_sponsored_links( $content, $s['affiliate_patterns'] ?? '' ) : $content;
	}
}
add_action( 'plugins_loaded', array( 'Divio_SEO_Plugin', 'init' ) );

class Divio_DB {
	public static function table_links(): string { global $wpdb; return $wpdb->prefix . 'divio_links'; }
	public static function table_audits(): string { global $wpdb; return $wpdb->prefix . 'divio_audits'; }

	public static function maybe_upgrade() {
		if ( DIVIO_SEO_VERSION !== get_option( 'divio_db_version' ) ) { self::create_tables(); update_option( 'divio_db_version', DIVIO_SEO_VERSION ); }
	}

	public static function create_tables() {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cc = $wpdb->get_charset_collate(); $lt = self::table_links(); $at = self::table_audits();
		dbDelta( "CREATE TABLE {$lt} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT, source_url varchar(500) NOT NULL, target_url varchar(500) NOT NULL,
			link_type varchar(50) NOT NULL DEFAULT 'guest_post', last_status int(11) NOT NULL DEFAULT 0, link_found tinyint(1) NOT NULL DEFAULT 0,
			rel_type varchar(100) NOT NULL DEFAULT '', anchor_text varchar(255) NOT NULL DEFAULT '', last_checked datetime DEFAULT NULL, created_at datetime NOT NULL,
			PRIMARY KEY  (id), KEY link_type (link_type), KEY last_checked (last_checked)
		) {$cc};" );
		dbDelta( "CREATE TABLE {$at} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT, post_id bigint(20) unsigned NOT NULL,
			spam_risk_score int(11) NOT NULL DEFAULT 0, content_score int(11) NOT NULL DEFAULT 100, ai_citation_score int(11) NOT NULL DEFAULT 0,
			seo_title varchar(255) NOT NULL DEFAULT '', meta_desc varchar(320) NOT NULL DEFAULT '',
			incoming_links int(11) NOT NULL DEFAULT 0, outgoing_internal int(11) NOT NULL DEFAULT 0,
			spam_flags longtext NOT NULL, content_flags longtext NOT NULL, paragraph_edits longtext NOT NULL, recommendations longtext NOT NULL,
			audited_at datetime NOT NULL, PRIMARY KEY  (id), UNIQUE KEY post_id (post_id), KEY spam_risk_score (spam_risk_score)
		) {$cc};" );
	}

	public static function link_exists( string $src ): bool {
		global $wpdb; return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_links() . ' WHERE source_url = %s LIMIT 1', esc_url_raw( $src ) ) );
	}

	public static function insert_link( string $src, string $tgt, string $type ): int {
		global $wpdb; $src = esc_url_raw( $src ); if ( ! $src || self::link_exists( $src ) ) { return 0; }
		$allowed = array( 'web20', 'web30', 'guest_post', 'parasite', 'other' );
		$wpdb->insert( self::table_links(), array( 'source_url' => $src, 'target_url' => esc_url_raw( $tgt ), 'link_type' => in_array( $type, $allowed, true ) ? $type : 'other', 'created_at' => current_time( 'mysql' ) ), array( '%s', '%s', '%s', '%s' ) );
		return (int) $wpdb->insert_id;
	}

	public static function get_links(): array { global $wpdb; return $wpdb->get_results( 'SELECT * FROM ' . self::table_links() . ' ORDER BY id DESC' ); }
	public static function update_link_check( int $id, int $status, int $found, string $rel, string $anchor ) {
		global $wpdb;
		$wpdb->update( self::table_links(), array( 'last_status' => $status, 'link_found' => $found, 'rel_type' => sanitize_text_field( $rel ), 'anchor_text' => sanitize_text_field( mb_substr( $anchor, 0, 250 ) ), 'last_checked' => current_time( 'mysql' ) ), array( 'id' => $id ), array( '%d', '%d', '%s', '%s', '%s' ), array( '%d' ) );
	}

	public static function save_audit( int $pid, int $spam, int $content, int $ai, string $title, string $desc, int $out_int, array $sf, array $cf, array $pe, array $recs ) {
		global $wpdb;
		$wpdb->replace( self::table_audits(), array(
			'post_id' => $pid, 'spam_risk_score' => max( 0, min( 100, $spam ) ), 'content_score' => max( 0, min( 100, $content ) ),
			'ai_citation_score' => max( 0, min( 100, $ai ) ), 'seo_title' => mb_substr( $title, 0, 250 ), 'meta_desc' => mb_substr( $desc, 0, 315 ),
			'outgoing_internal' => $out_int, 'spam_flags' => wp_json_encode( $sf ), 'content_flags' => wp_json_encode( $cf ),
			'paragraph_edits' => wp_json_encode( $pe ), 'recommendations' => wp_json_encode( $recs ), 'audited_at' => current_time( 'mysql' ),
		), array( '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ) );
	}

	public static function get_audits( int $limit = 1000, int $pid = 0 ): array {
		global $wpdb; $t = self::table_audits();
		return $pid > 0
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE post_id = %d", $pid ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY spam_risk_score DESC, content_score ASC LIMIT %d", $limit ) );
	}

	public static function update_incoming_counts( array $counts ) {
		global $wpdb; $t = self::table_audits();
		$wpdb->query( "UPDATE {$t} SET incoming_links = 0" );
		foreach ( $counts as $pid => $cnt ) {
			$wpdb->update( $t, array( 'incoming_links' => (int) $cnt ), array( 'post_id' => (int) $pid ), array( '%d' ), array( '%d' ) );
		}
	}

	public static function get_summary(): array {
		global $wpdb; $a = self::table_audits(); $l = self::table_links();
		$aud = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a}" );
		$hs  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a} WHERE spam_risk_score >= 50" );
		$ac  = round( (float) $wpdb->get_var( "SELECT AVG(content_score) FROM {$a}" ), 1 );
		$aa  = round( (float) $wpdb->get_var( "SELECT AVG(ai_citation_score) FROM {$a}" ), 1 );
		$orp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a} WHERE incoming_links = 0" );
		$health = $aud ? max( 0, min( 100, round( ( $ac * 0.55 ) + ( ( 100 - ( $hs / max( 1, $aud ) * 100 ) ) * 0.30 ) + ( $aa * 0.15 ) ) ) ) : 0;
		return array( 'audited' => $aud, 'high_spam' => $hs, 'avg_content' => $ac, 'avg_ai' => $aa, 'orphans' => $orp, 'health' => $health, 'total_links' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l}" ) );
	}
}

class Divio_Site_Kit {
	public static function is_active(): bool { return defined( 'GOOGLESITEKIT_VERSION' ) || class_exists( 'Google\\Site_Kit\\Plugin' ); }
	public static function status(): array {
		if ( ! self::is_active() ) { return array( 'installed' => false, 'sc' => false, 'ga' => false, 'msg' => 'Google Site Kit not active.' ); }
		$res = rest_do_request( new WP_REST_Request( 'GET', '/google-site-kit/v1/core/modules/data/list' ) );
		if ( $res->is_error() ) { return array( 'installed' => true, 'sc' => false, 'ga' => false, 'msg' => 'Unable to read Site Kit modules.' ); }
		$sc = false; $ga = false;
		foreach ( ( json_decode( wp_json_encode( $res->get_data() ), true ) ?: array() ) as $m ) {
			$ok = ! empty( $m['active'] ) && ! empty( $m['connected'] );
			if ( 'search-console' === ( $m['slug'] ?? '' ) && $ok ) { $sc = true; }
			if ( 'analytics-4' === ( $m['slug'] ?? '' ) && $ok ) { $ga = true; }
		}
		return array( 'installed' => true, 'sc' => $sc, 'ga' => $ga, 'msg' => ( $sc || $ga ) ? 'Connected to Site Kit.' : 'Connect Search Console & GA4 in Site Kit.' );
	}
	public static function clear_cache() { delete_transient( 'divio_sk_sc_query' ); delete_transient( 'divio_sk_sc_page' ); delete_transient( 'divio_sk_ga_channels' ); }
	public static function sc_data( string $dim = 'query', int $days = 28, int $limit = 100 ): array {
		$ck = 'divio_sk_sc_' . $dim; if ( is_array( $c = get_transient( $ck ) ) ) { return $c; }
		if ( ! self::is_active() ) { return array( 'error' => 'Site Kit not active.', 'rows' => array() ); }
		$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/search-console/data/searchanalytics' );
		$req->set_query_params( array( 'startDate' => gmdate( 'Y-m-d', strtotime( '-' . ( $days + 2 ) . ' days' ) ), 'endDate' => gmdate( 'Y-m-d', strtotime( '-2 days' ) ), 'dimensions' => $dim, 'limit' => $limit ) );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) { return array( 'error' => $res->as_error()->get_error_message(), 'rows' => array() ); }
		$rows = array();
		foreach ( ( json_decode( wp_json_encode( $res->get_data() ), true ) ?: array() ) as $r ) {
			$rows[] = array( 'key' => $r['keys'][0] ?? '', 'clicks' => (int) ( $r['clicks'] ?? 0 ), 'impressions' => (int) ( $r['impressions'] ?? 0 ), 'ctr' => round( ( (float) ( $r['ctr'] ?? 0 ) ) * 100, 2 ), 'position' => round( (float) ( $r['position'] ?? 0 ), 1 ) );
		}
		$out = array( 'error' => '', 'rows' => $rows ); set_transient( $ck, $out, 15 * MINUTE_IN_SECONDS ); return $out;
	}
	public static function ga_channels( int $days = 28 ): array {
		if ( is_array( $c = get_transient( 'divio_sk_ga_channels' ) ) ) { return $c; }
		if ( ! self::is_active() ) { return array( 'error' => 'Site Kit not active.', 'rows' => array() ); }
		$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/analytics-4/data/report' );
		$req->set_query_params( array( 'startDate' => gmdate( 'Y-m-d', strtotime( '-' . $days . ' days' ) ), 'endDate' => gmdate( 'Y-m-d', strtotime( '-1 day' ) ), 'metrics' => array( array( 'name' => 'sessions' ), array( 'name' => 'totalUsers' ), array( 'name' => 'screenPageViews' ) ), 'dimensions' => array( array( 'name' => 'sessionDefaultChannelGroup' ) ) ) );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) { return array( 'error' => $res->as_error()->get_error_message(), 'rows' => array() ); }
		$raw = json_decode( wp_json_encode( $res->get_data() ), true ) ?: array(); $rows = array();
		foreach ( $raw['rows'] ?? array() as $r ) { $rows[] = array( 'channel' => $r['dimensionValues'][0]['value'] ?? 'Unknown', 'sessions' => (int) ( $r['metricValues'][0]['value'] ?? 0 ), 'users' => (int) ( $r['metricValues'][1]['value'] ?? 0 ), 'views' => (int) ( $r['metricValues'][2]['value'] ?? 0 ) ); }
		$out = array( 'error' => '', 'rows' => $rows ); set_transient( 'divio_sk_ga_channels', $out, 15 * MINUTE_IN_SECONDS ); return $out;
	}
}

class Divio_Technical_SEO {
	/**
	 * 16-Point Semrush-Grade Site Technical, Server, Crawl & Security Diagnostics.
	 */
	public static function run(): array {
		$checks = array();
		$pub = ( '1' === (string) get_option( 'blog_public' ) );
		$checks[] = array( 'sev' => $pub ? 'PASS' : 'CRITICAL', 'label' => '1. Search Engine Visibility', 'detail' => $pub ? 'Indexing enabled' : 'WordPress is blocking all search engines!', 'how' => $pub ? 'No change needed.' : 'WP Admin -> Settings -> Reading -> Uncheck "Discourage search engines from indexing this site" -> Save.' );

		$ssl = ( 0 === strpos( home_url(), 'https://' ) && 0 === strpos( site_url(), 'https://' ) );
		$checks[] = array( 'sev' => $ssl ? 'PASS' : 'CRITICAL', 'label' => '2. HTTPS / SSL Configuration', 'detail' => home_url(), 'how' => $ssl ? 'No change needed.' : 'WP Admin -> Settings -> General -> Change both WordPress Address & Site Address to https:// and enable Force HTTPS.' );

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$alt_host = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : 'www.' . $host;
		$alt_res = wp_remote_head( 'https://' . $alt_host . '/', array( 'timeout' => 5, 'redirection' => 0 ) );
		$alt_code = is_wp_error( $alt_res ) ? 0 : (int) wp_remote_retrieve_response_code( $alt_res );
		$www_ok = ( $alt_code >= 301 && $alt_code <= 308 ) || 0 === $alt_code;
		$checks[] = array( 'sev' => $www_ok ? 'PASS' : 'HIGH', 'label' => '3. WWW vs Non-WWW Canonical Redirect', 'detail' => "Alternate host https://{$alt_host}/ returned HTTP {$alt_code}", 'how' => $www_ok ? 'Properly redirecting or single host.' : "Add a 301 redirect rule in .htaccess/Cloudflare from {$alt_host} to {$host} to prevent duplicate-site indexing." );

		$perm = (string) get_option( 'permalink_structure' );
		$checks[] = array( 'sev' => $perm ? 'PASS' : 'CRITICAL', 'label' => '4. SEO Permalink Structure', 'detail' => $perm ?: 'Plain ?p=123 URLs', 'how' => $perm ? 'Clean URLs active.' : 'WP Admin -> Settings -> Permalinks -> Select "Post name" (/%postname%/) and Save.' );

		$rr = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 8 ) );
		$rc = is_wp_error( $rr ) ? 0 : (int) wp_remote_retrieve_response_code( $rr );
		$rb = is_wp_error( $rr ) ? '' : (string) wp_remote_retrieve_body( $rr );
		$dis = (bool) preg_match( '/Disallow:\s*\/\s*$/mi', $rb );
		$blk_res = (bool) preg_match( '/Disallow:\s*\/wp-(content|includes)/i', $rb );
		$has_sm  = ( false !== stripos( $rb, 'sitemap:' ) );
		$checks[] = array( 'sev' => ( 200 === $rc && ! $dis && ! $blk_res ) ? ( $has_sm ? 'PASS' : 'MED' ) : 'CRITICAL', 'label' => '5. robots.txt Rules & Crawl Access', 'detail' => "HTTP {$rc}" . ( $dis ? ' | BLOCKS ROOT!' : '' ) . ( $blk_res ? ' | Blocks CSS/JS!' : '' ) . ( $has_sm ? ' | Sitemap OK' : ' | Missing Sitemap line' ), 'how' => $dis ? 'Edit robots.txt and remove "Disallow: /".' : ( $blk_res ? 'Remove Disallow: /wp-content/ so Googlebot can render CSS/JS.' : ( $has_sm ? 'Good.' : 'Add "Sitemap: ' . home_url( '/wp-sitemap.xml' ) . '" at bottom of robots.txt.' ) ) );

		$sm_ok = false; $sm_u = ''; $sm_cnt = 0;
		foreach ( array( '/sitemap_index.xml', '/wp-sitemap.xml' ) as $cand ) {
			$sr = wp_remote_get( home_url( $cand ), array( 'timeout' => 8 ) );
			if ( ! is_wp_error( $sr ) && 200 === (int) wp_remote_retrieve_response_code( $sr ) ) {
				$sb = (string) wp_remote_retrieve_body( $sr );
				if ( false !== strpos( $sb, '<urlset' ) || false !== strpos( $sb, '<sitemap' ) ) {
					$sm_ok = true; $sm_u = home_url( $cand ); $sm_cnt = substr_count( $sb, '<loc>' ); break;
				}
			}
		}
		$checks[] = array( 'sev' => $sm_ok ? 'PASS' : 'CRITICAL', 'label' => '6. XML Sitemap Health', 'detail' => $sm_ok ? "Live at {$sm_u} ({$sm_cnt} entries)" : 'No valid XML sitemap found', 'how' => $sm_ok ? 'Ensure this exact URL is submitted in Google Search Console -> Sitemaps.' : 'Go to Settings -> Permalinks -> Click Save Changes to flush rewrite rules, or enable XML sitemaps.' );

		$t0 = microtime( true ); $hr = wp_remote_get( home_url( '/' ), array( 'timeout' => 10 ) ); $ms = round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! is_wp_error( $hr ) && 200 === (int) wp_remote_retrieve_response_code( $hr ) ) {
			$html = (string) wp_remote_retrieve_body( $hr );
			$hdrs = wp_remote_retrieve_headers( $hr );
			$kb   = round( strlen( $html ) / 1024, 1 );
			$enc  = $hdrs['content-encoding'] ?? '';
			$cch  = ( $hdrs['x-litespeed-cache'] ?? '' ) . ( $hdrs['cf-cache-status'] ?? '' ) . ( $hdrs['x-cache'] ?? '' ) . ( $hdrs['cache-control'] ?? '' );

			$checks[] = array( 'sev' => $ms < 600 ? 'PASS' : ( $ms < 1400 ? 'MED' : 'HIGH' ), 'label' => '7. Server TTFB Speed', 'detail' => "{$ms} ms | HTML Size: {$kb} KB", 'how' => $ms < 600 ? 'Fast response.' : 'Install page caching (LiteSpeed Cache / WP Super Cache) and Cloudflare CDN to drop TTFB below 500ms.' );
			$checks[] = array( 'sev' => ! empty( $enc ) ? 'PASS' : 'MED', 'label' => '8. Gzip / Brotli Compression', 'detail' => $enc ? "Enabled ({$enc})" : 'Not detected in headers', 'how' => $enc ? 'Active.' : 'Enable Gzip/Brotli compression in cPanel / Hosting / Cloudflare Speed settings.' );
			$checks[] = array( 'sev' => ( false !== stripos( $cch, 'hit' ) || false !== stripos( $cch, 'max-age' ) ) ? 'PASS' : 'MED', 'label' => '9. Browser / Page Cache Headers', 'detail' => $cch ?: 'No cache header detected', 'how' => 'Configure full-page caching and browser asset expiry (>=30 days for CSS/JS/images).' );

			$mixed = preg_match_all( '#(src|href)=["\']http://[^"\']+#i', $html );
			$checks[] = array( 'sev' => 0 === $mixed ? 'PASS' : 'HIGH', 'label' => '10. Mixed Content (HTTP Assets on HTTPS)', 'detail' => $mixed ? "{$mixed} insecure http:// link/script/image tags found on homepage" : 'Zero mixed content', 'how' => $mixed ? 'Update hardcoded http:// URLs in theme/widgets/database to https:// (e.g. Better Search Replace).' : 'Clean.' );

			$vp = (bool) preg_match( '/<meta[^>]+name=["\']viewport["\']/i', $html );
			$checks[] = array( 'sev' => $vp ? 'PASS' : 'CRITICAL', 'label' => '11. Mobile Viewport Tag', 'detail' => $vp ? 'Present' : 'Missing mobile viewport meta tag!', 'how' => $vp ? 'Mobile-ready.' : 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> to theme header.php.' );

			$can = (bool) preg_match( '/<link[^>]+rel=["\']canonical["\']/i', $html );
			$noind = (bool) preg_match( '/<meta[^>]+name=["\']robots["\'][^>]+noindex/i', $html );
			$checks[] = array( 'sev' => ( $can && ! $noind ) ? 'PASS' : 'CRITICAL', 'label' => '12. Homepage Canonical & Robots Meta', 'detail' => 'Canonical: ' . ( $can ? 'Yes' : 'Missing' ) . ' | Noindex: ' . ( $noind ? 'YES (BLOCKED)' : 'No' ), 'how' => $noind ? 'Remove noindex from homepage immediately!' : ( $can ? 'OK.' : 'Add rel="canonical" in <head>.' ) );

			$h1c = preg_match_all( '/<h1\b/i', $html );
			$checks[] = array( 'sev' => 1 === $h1c ? 'PASS' : 'HIGH', 'label' => '13. Homepage H1 Tag Count', 'detail' => "Found {$h1c} <h1> tag(s)", 'how' => 1 === $h1c ? 'Optimal (exactly 1 H1).' : 'Edit your homepage template/theme so there is exactly ONE descriptive <h1> tag.' );

			$og = (bool) preg_match( '/property=["\']og:title["\']/i', $html ) && (bool) preg_match( '/property=["\']og:image["\']/i', $html );
			$checks[] = array( 'sev' => $og ? 'PASS' : 'MED', 'label' => '14. OpenGraph / Social Meta Tags', 'detail' => $og ? 'og:title & og:image present' : 'Missing og:title or og:image', 'how' => $og ? 'Ready for sharing.' : 'Add OpenGraph meta tags (og:title, og:description, og:image) for social/AI previews.' );

			$ld = ( false !== stripos( $html, 'application/ld+json' ) );
			$checks[] = array( 'sev' => $ld ? 'PASS' : 'HIGH', 'label' => '15. JSON-LD Structured Data', 'detail' => $ld ? 'JSON-LD schema active' : 'Missing structured data', 'how' => $ld ? 'Validate in Google Rich Results Test.' : 'Enable Auto-Schema in Settings or add Organization/WebSite JSON-LD.' );
		}

		$dbg = defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY && defined( 'WP_DEBUG' ) && WP_DEBUG;
		$checks[] = array( 'sev' => $dbg ? 'HIGH' : 'PASS', 'label' => '16. WordPress Debug Exposure', 'detail' => $dbg ? 'WP_DEBUG_DISPLAY is ON (can leak PHP paths to Google!)' : 'Debug display off', 'how' => $dbg ? 'Set WP_DEBUG_DISPLAY to false in wp-config.php.' : 'Secure.' );
		return $checks;
	}

	public static function output_schema() {
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_schema'] ) && ( is_front_page() || is_home() ) ) {
			echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
		}
		if ( is_singular() && is_array( $faqs = get_post_meta( get_queried_object_id(), '_divio_faq_items', true ) ) && $faqs ) {
			$ent = array();
			foreach ( $faqs as $f ) { if ( ! empty( $f['q'] ) && ! empty( $f['a'] ) ) { $ent[] = array( '@type' => 'Question', 'name' => wp_strip_all_tags( $f['q'] ), 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => wp_strip_all_tags( $f['a'] ) ) ); } }
			if ( $ent ) { echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $ent ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n"; }
		}
	}
}

class Divio_AI_Questions {
	public static function extract( array $rows ): array {
		$q = array(); $w = array();
		foreach ( $rows as $r ) {
			$k = trim( (string) ( $r['key'] ?? '' ) );
			if ( preg_match( '/^(who|what|when|where|why|how|can|does|do|is|are|should|will|which|best|vs)\b|\?$/i', $k ) ) { $q[] = $r; }
			if ( ( $r['impressions'] ?? 0 ) >= 30 && ( $r['position'] ?? 99 ) >= 4 && ( $r['position'] ?? 99 ) <= 25 && ( $r['ctr'] ?? 0 ) < 5 ) { $w[] = $r; }
		}
		return array( 'questions' => $q, 'quick_wins' => $w );
	}

	public static function auto_find_all( string $custom_seed = '', bool $force = false ): array {
		$custom_seed = trim( sanitize_text_field( $custom_seed ) );
		$ck = 'divio_auto_q_' . md5( strtolower( $custom_seed ) );
		if ( ! $force && is_array( $c = get_transient( $ck ) ) ) { return $c; }
		$seeds = array();
		if ( $custom_seed ) { $seeds[] = $custom_seed; }
		else {
			$seeds[] = Divio_Gemini::primary_niche();
			foreach ( wp_list_pluck( get_terms( array( 'taxonomy' => 'category', 'number' => 3, 'orderby' => 'count', 'order' => 'DESC', 'hide_empty' => true ) ), 'name' ) as $cat ) {
				if ( 'uncategorized' !== strtolower( $cat ) && ! in_array( $cat, $seeds, true ) ) { $seeds[] = $cat; }
			}
			if ( Divio_Site_Kit::is_active() ) {
				foreach ( array_slice( Divio_Site_Kit::sc_data( 'query', 28, 10 )['rows'] ?? array(), 0, 2 ) as $sr ) {
					if ( ! empty( $sr['key'] ) && ! in_array( $sr['key'], $seeds, true ) ) { $seeds[] = (string) $sr['key']; }
				}
			}
		}
		$seeds = array_slice( array_values( array_unique( array_filter( $seeds ) ) ), 0, 3 );
		$suggest = array();
		foreach ( $seeds as $sd ) {
			foreach ( array( 'how ', 'what ', 'why ', 'best ', 'vs ', 'can ' ) as $p ) {
				$res = wp_remote_get( 'https://suggestqueries.google.com/complete/search?client=firefox&q=' . rawurlencode( $p . $sd ), array( 'timeout' => 5 ) );
				if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
					$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
					foreach ( array_slice( $j[1] ?? array(), 0, 5 ) as $sug ) { $suggest[ strtolower( trim( (string) $sug ) ) ] = trim( (string) $sug ); }
				}
			}
		}
		$reddit_q = array(); $main_q = $seeds[0] ?? get_bloginfo( 'name' );
		$red = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $main_q ) . '&sort=relevance&limit=20', array( 'timeout' => 7, 'user-agent' => 'WordPress/SEODivio-1.7 (+' . home_url() . ')' ) );
		if ( ! is_wp_error( $red ) && 200 === (int) wp_remote_retrieve_response_code( $red ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $red ), true )['data']['children'] ?? array() ) as $ch ) {
				$t = trim( (string) ( $ch['data']['title'] ?? '' ) );
				if ( $t && preg_match( '/\?$|^(how|what|why|when|where|which|can|does|is|should|best)\b/i', $t ) ) {
					$reddit_q[] = array( 'q' => $t, 'sub' => 'r/' . ( $ch['data']['subreddit'] ?? '' ), 'url' => 'https://www.reddit.com' . ( $ch['data']['permalink'] ?? '' ) );
				}
			}
		}
		$sc_ext = self::extract( Divio_Site_Kit::sc_data( 'query', 28, 80 )['rows'] ?? array() );
		$out = array( 'seeds' => $seeds, 'sc' => $sc_ext['questions'], 'wins' => $sc_ext['quick_wins'], 'suggest' => array_slice( array_values( $suggest ), 0, 30 ), 'reddit' => array_slice( $reddit_q, 0, 12 ) );
		set_transient( $ck, $out, 6 * HOUR_IN_SECONDS ); return $out;
	}

	public static function readiness( WP_Post $post ): array {
		$score = 0; $notes = array(); $html = (string) $post->post_content;
		if ( preg_match( '/<h[23][^>]*>[^<]*(\?|^(how|what|why|when|best|which)\b)/im', $html ) ) { $score += 25; } else { $notes[] = 'AI CITATION: Rephrase main H2/H3 headings as user questions.'; }
		$concise = false;
		if ( preg_match_all( '/<p[^>]*>(.*?)<\/p>/is', $html, $pm ) ) { foreach ( $pm[1] as $pt ) { $wc = str_word_count( wp_strip_all_tags( $pt ) ); if ( $wc >= 28 && $wc <= 75 ) { $concise = true; break; } } }
		if ( $concise ) { $score += 25; } else { $notes[] = 'AI CITATION: Add a 35-65 word direct answer paragraph under your first heading.'; }
		if ( preg_match( '/<(ul|ol|table)\b/i', $html ) ) { $score += 20; } else { $notes[] = 'AI CITATION: Add a bullet list or comparison table.'; }
		$faqs = get_post_meta( $post->ID, '_divio_faq_items', true );
		if ( ( is_array( $faqs ) && $faqs ) || false !== strpos( $html, 'application/ld+json' ) ) { $score += 15; } else { $notes[] = 'AI CITATION: Add FAQPage JSON-LD schema.'; }
		if ( floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS ) <= 180 ) { $score += 15; } else { $notes[] = 'FRESHNESS: Update content & stats (older than 180 days).'; }
		return array( 'score' => min( 100, $score ), 'notes' => $notes );
	}
}

class Divio_Gemini {
	public static function is_configured(): bool { $s = get_option( 'divio_seo_settings', array() ); return ! empty( $s['gemini_api_key'] ) || ! empty( $s['saas_proxy_url'] ); }
	public static function primary_niche(): string {
		$cats = array_filter( wp_list_pluck( get_terms( array( 'taxonomy' => 'category', 'number' => 3, 'orderby' => 'count', 'order' => 'DESC', 'hide_empty' => true ) ), 'name' ), function ( $c ) { return 'uncategorized' !== strtolower( $c ); } );
		if ( $cats ) { return reset( $cats ); }
		if ( Divio_Site_Kit::is_active() && ! empty( ( $sc = Divio_Site_Kit::sc_data( 'query', 28, 5 ) )['rows'][0]['key'] ) ) { return (string) $sc['rows'][0]['key']; }
		return get_bloginfo( 'name' );
	}
	public static function auto_brand_prompt(): string {
		$name = get_bloginfo( 'name' ); $desc = get_bloginfo( 'description' );
		$cats = wp_list_pluck( get_terms( array( 'taxonomy' => 'category', 'number' => 8, 'orderby' => 'count', 'order' => 'DESC', 'hide_empty' => false ) ), 'name' );
		$tags = wp_list_pluck( get_terms( array( 'taxonomy' => 'post_tag', 'number' => 8, 'orderby' => 'count', 'order' => 'DESC', 'hide_empty' => false ) ), 'name' );
		$posts = wp_list_pluck( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 8 ) ), 'post_title' );
		$sc_terms = array();
		if ( Divio_Site_Kit::is_active() && ! empty( ( $sc = Divio_Site_Kit::sc_data( 'query', 28, 15 ) )['rows'] ) ) { $sc_terms = array_column( array_slice( $sc['rows'], 0, 8 ), 'key' ); }
		$p = array( "Brand: {$name} (" . home_url() . ').' );
		if ( $desc ) { $p[] = "Mission: {$desc}."; }
		if ( $cats ) { $p[] = 'Topics: ' . implode( ', ', $cats ) . '.'; }
		if ( $tags ) { $p[] = 'Keywords: ' . implode( ', ', $tags ) . '.'; }
		if ( $posts ) { $p[] = 'Pillars: ' . implode( ' | ', $posts ) . '.'; }
		if ( $sc_terms ) { $p[] = 'Search Demand: ' . implode( ', ', $sc_terms ) . '.'; }
		return implode( "\n", $p );
	}
}

class Divio_Auditors {
	public static function public_post_types(): array {
		$pts = get_post_types( array( 'public' => true ), 'names' );
		unset( $pts['attachment'] );
		return array_values( $pts );
	}

	/**
	 * Unlimited Batched Full-Site Crawler (processes 20 pages per batch across ALL public post types).
	 */
	public static function run_batch( int $offset = 0, int $batch_size = 20 ): array {
		$pts   = self::public_post_types();
		$query = new WP_Query( array(
			'post_type'      => $pts,
			'post_status'    => 'publish',
			'posts_per_page' => $batch_size,
			'offset'         => $offset,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => false,
		) );

		$total = (int) $query->found_posts;
		$posts = $query->posts;

		// Build compact shingle bank for duplicate/doorway detection across up to 80 recent posts.
		if ( 0 === $offset ) {
			delete_option( 'divio_crawl_incoming' );
			$recent = get_posts( array( 'post_type' => $pts, 'post_status' => 'publish', 'posts_per_page' => 80, 'fields' => 'ids' ) );
			$bank   = array();
			foreach ( $recent as $rid ) {
				$w = str_word_count( strtolower( wp_strip_all_tags( get_post_field( 'post_content', $rid ) ) ), 1 );
				$s = array();
				for ( $i = 0, $n = min( count( $w ) - 2, 220 ); $i < $n; $i++ ) { $s[ $w[ $i ] . ' ' . $w[ $i + 1 ] . ' ' . $w[ $i + 2 ] ] = true; }
				$bank[ $rid ] = $s;
			}
			set_transient( 'divio_shingle_bank', $bank, 20 * MINUTE_IN_SECONDS );
		}

		$bank     = get_transient( 'divio_shingle_bank' ) ?: array();
		$set      = get_option( 'divio_seo_settings', array() );
		$incoming = get_option( 'divio_crawl_incoming', array() );
		if ( ! is_array( $incoming ) ) { $incoming = array(); }

		foreach ( $posts as $p ) {
			$sp = self::spam_post( $p, $bank, $set );
			$cn = self::content_and_onpage( $p, $incoming );
			$pe = self::paragraph_audit( (string) $p->post_content );
			$ai = Divio_AI_Questions::readiness( $p );

			$c_score = max( 0, $cn['score'] - $pe['penalty'] );
			$recs    = array_unique( array_merge( $sp['recs'], $cn['recs'], $pe['recs'], $ai['notes'] ) );

			Divio_DB::save_audit( (int) $p->ID, $sp['risk'], $c_score, $ai['score'], $cn['seo_title'], $cn['meta_desc'], $cn['out_int'], $sp['flags'], array_merge( $cn['flags'], $pe['summary'] ), $pe['edits'], $recs );
		}

		update_option( 'divio_crawl_incoming', $incoming, false );
		$done = $offset + count( $posts );

		if ( $done >= $total || empty( $posts ) ) {
			self::finalize_site_architecture( $incoming );
			update_option( 'divio_last_audit_time', current_time( 'mysql' ) );
			delete_transient( 'divio_shingle_bank' );
			return array( 'done' => $done, 'total' => $total, 'finished' => true );
		}

		return array( 'done' => $done, 'total' => $total, 'finished' => false, 'next_offset' => $done );
	}

	/**
	 * Cross-page Site Architecture Diagnostics: Orphan Pages, Duplicate Titles/Metas & 0-Impression Pages.
	 */
	public static function finalize_site_architecture( array $incoming ) {
		Divio_DB::update_incoming_counts( $incoming );
		$audits = Divio_DB::get_audits( 2000 );

		$titles = array(); $metas = array();
		foreach ( $audits as $a ) {
			$tk = strtolower( trim( $a->seo_title ) );
			$mk = strtolower( trim( $a->meta_desc ) );
			if ( $tk ) { $titles[ $tk ][] = (int) $a->post_id; }
			if ( $mk ) { $metas[ $mk ][]  = (int) $a->post_id; }
		}

		$dup_titles = array_filter( $titles, function ( $ids ) { return count( $ids ) > 1; } );
		$dup_metas  = array_filter( $metas, function ( $ids ) { return count( $ids ) > 1; } );

		$dead_pages = array();
		if ( Divio_Site_Kit::is_active() ) {
			$sc_pages = Divio_Site_Kit::sc_data( 'page', 28, 500 )['rows'] ?? array();
			if ( $sc_pages ) {
				$seen = array();
				foreach ( $sc_pages as $sp ) { if ( ( $sp['impressions'] ?? 0 ) > 0 ) { $seen[ untrailingslashit( strtolower( $sp['key'] ) ) ] = true; } }
				foreach ( $audits as $a ) {
					$url = untrailingslashit( strtolower( (string) get_permalink( $a->post_id ) ) );
					if ( $url && empty( $seen[ $url ] ) ) { $dead_pages[] = (int) $a->post_id; }
				}
			}
		}

		update_option( 'divio_site_architecture', array(
			'dup_titles' => $dup_titles,
			'dup_metas'  => $dup_metas,
			'dead_pages' => array_slice( $dead_pages, 0, 100 ),
		), false );
	}

	public static function paragraph_audit( string $html ): array {
		$edits = array(); $summary = array(); $recs = array(); $penalty = 0;
		if ( ! $html || ! class_exists( 'DOMDocument' ) ) { return array( 'penalty' => 0, 'edits' => array(), 'summary' => array(), 'recs' => array() ); }
		$dom = new DOMDocument(); libxml_use_internal_errors( true );
		$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
		$p_idx = 0; $words_since_h = 0; $long_p = 0; $long_s = 0; $total_wc = 0;
		$fluff = array( 'in order to', 'it is important to note', 'at the end of the day', 'in today\'s digital world', 'needless to say' );

		foreach ( ( new DOMXPath( $dom ) )->query( '//h1|//h2|//h3|//h4|//p' ) as $n ) {
			if ( in_array( strtolower( $n->nodeName ), array( 'h1', 'h2', 'h3', 'h4' ), true ) ) { $words_since_h = 0; continue; }
			$txt = trim( preg_replace( '/\s+/', ' ', $n->textContent ) ); $wc = str_word_count( $txt );
			if ( 0 === $wc ) { continue; }
			++$p_idx; $words_since_h += $wc; $total_wc += $wc;
			$snip = esc_html( mb_substr( $txt, 0, 100 ) ) . ( mb_strlen( $txt ) > 100 ? '...' : '' );

			if ( 1 === $p_idx && ( $wc < 20 || $wc > 80 ) ) {
				$edits[] = "Para #1 ({$wc}w): \"{$snip}\" -> WHAT TO CHANGE: Opening hook length. HOW TO CHANGE: Rewrite into a crisp 35-65 word direct answer."; $penalty += 5;
			}
			if ( $wc > 85 ) {
				++$long_p; $penalty += 5;
				$edits[] = "Para #{$p_idx} ({$wc}w): \"{$snip}\" -> WHAT TO CHANGE: Wall of text. HOW TO CHANGE: Split into 2-3 shorter paragraphs (30-55 words each).";
			}
			$sents = array_filter( preg_split( '/[.!?]+/', $txt ), function ( $x ) { return str_word_count( trim( $x ) ) > 0; } );
			if ( count( $sents ) > 0 && ( $wc / count( $sents ) ) > 22 ) {
				++$long_s; $penalty += 4;
				$edits[] = "Para #{$p_idx}: \"{$snip}\" -> WHAT TO CHANGE: Avg " . round( $wc / count( $sents ) ) . " words/sentence. HOW TO CHANGE: Split long sentences at commas below 18 words.";
			}
			foreach ( $fluff as $fl ) {
				if ( false !== stripos( $txt, $fl ) ) { $edits[] = "Para #{$p_idx}: Filler phrase \"{$fl}\" -> HOW TO CHANGE: Replace with concrete facts, steps, or numbers."; $penalty += 2; break; }
			}
			if ( $words_since_h > 260 ) {
				$edits[] = "Before Para #{$p_idx}: \"{$snip}\" -> WHAT TO CHANGE: >260w without a heading. HOW TO CHANGE: Insert a question-style H2/H3 subheading.";
				$words_since_h = 0; $penalty += 5;
			}
		}
		if ( $p_idx > 0 && empty( $edits ) ) { $edits[] = "PASS: {$p_idx} paragraphs averaging " . round( $total_wc / $p_idx ) . ' words each (strong readability).'; }
		if ( $long_p ) { $summary[] = "{$long_p} dense paragraph(s) >85w"; $recs[] = 'Split long paragraphs into 2-3 short sentences.'; }
		if ( $long_s ) { $summary[] = "{$long_s} complex sentence paragraph(s)"; $recs[] = 'Shorten sentences under 18 words.'; }
		return array( 'penalty' => min( 25, $penalty ), 'edits' => $edits, 'summary' => $summary, 'recs' => $recs );
	}

	public static function content_and_onpage( WP_Post $post, array &$incoming ): array {
		$score = 100; $flags = array(); $recs = array(); $html = (string) $post->post_content;
		$wc = str_word_count( wp_strip_all_tags( $html ) ); $days = (int) floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS );

		if ( $days > 365 ) { $score -= 15; $flags[] = "Stale ({$days}d old)"; $recs[] = 'FRESHNESS: Update statistics, examples & publish date.'; }
		elseif ( $days > 180 ) { $score -= 8; $flags[] = "Aging ({$days}d old)"; }
		if ( $wc < 300 ) { $score -= 20; $flags[] = "Thin Content ({$wc}w)"; $recs[] = 'DEPTH: Expand to 600+ useful words with unique insights.'; }

		// Title & Meta Description (Yoast, RankMath, AIOSEO, fallback).
		$seo_title = get_post_meta( $post->ID, '_yoast_wpseo_title', true ) ?: ( get_post_meta( $post->ID, 'rank_math_title', true ) ?: $post->post_title );
		$meta_desc = get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ) ?: ( get_post_meta( $post->ID, 'rank_math_description', true ) ?: $post->post_excerpt );
		$tlen = mb_strlen( trim( (string) $seo_title ) );
		$dlen = mb_strlen( trim( (string) $meta_desc ) );

		if ( $tlen < 25 || $tlen > 65 ) { $score -= 8; $flags[] = "Title length ({$tlen} chars)"; $recs[] = 'TITLE: Edit SEO Title to 35-60 characters with primary topic near front.'; }
		if ( 0 === $dlen ) { $score -= 10; $flags[] = 'Missing Meta Description'; $recs[] = 'META DESC: Write a 125-155 char meta description summarizing page value.'; }
		elseif ( $dlen < 100 || $dlen > 165 ) { $score -= 5; $flags[] = "Meta Desc length ({$dlen} chars)"; $recs[] = 'META DESC: Adjust length to 125-155 chars so Google does not truncate.'; }

		// URL Slug Hygiene.
		$slug = (string) $post->post_name;
		if ( strlen( $slug ) > 65 || false !== strpos( $slug, '_' ) || preg_match( '/[A-Z]/', $slug ) ) {
			$score -= 5; $flags[] = "Suboptimal URL slug (/{$slug}/)"; $recs[] = 'URL SLUG: Keep slugs short (<60 chars), lowercase, hyphenated; add a 301 redirect if changing live URLs.';
		}

		// Heading Hierarchy (H1 in body, H2 presence, H2 -> H4 skip).
		if ( preg_match( '/<h1\b/i', $html ) ) { $score -= 8; $flags[] = 'Extra <h1> inside content body'; $recs[] = 'HEADINGS: Change extra body <h1> tags to <h2> (keep 1 H1 for post title only).'; }
		if ( ! preg_match( '/<h2\b/i', $html ) && $wc > 300 ) { $score -= 10; $flags[] = 'No <h2> subheadings'; $recs[] = 'HEADINGS: Break content into clear <h2> sections.'; }
		if ( preg_match( '/<h4\b/i', $html ) && ! preg_match( '/<h3\b/i', $html ) ) { $score -= 5; $flags[] = 'Heading hierarchy skipped (H4 without H3)'; $recs[] = 'HEADINGS: Do not skip heading levels (use H2 -> H3 -> H4).'; }

		// Images (missing ALT, missing CLS width/height, non-WebP), Internal Links & Broken Internal Links.
		$miss_alt = 0; $non_webp = 0; $int_cnt = 0; $broken_int = 0; $host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
				if ( '' === trim( $img->getAttribute( 'alt' ) ) ) { ++$miss_alt; }
				if ( preg_match( '/\.(jpe?g|png)(\?|$)/i', $img->getAttribute( 'src' ) ) ) { ++$non_webp; }
			}
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$h = trim( $a->getAttribute( 'href' ) );
				if ( ! $h || 0 === strpos( $h, '#' ) || 0 === strpos( $h, 'mailto:' ) ) { continue; }
				$lh = wp_parse_url( $h, PHP_URL_HOST );
				if ( ( ! $lh && 0 === strpos( $h, '/' ) ) || $lh === $host ) {
					++$int_cnt;
					$full = ( ! $lh ) ? home_url( $h ) : $h;
					$tid  = url_to_postid( $full );
					if ( $tid > 0 && $tid !== $post->ID ) {
						$incoming[ $tid ] = ( $incoming[ $tid ] ?? 0 ) + 1;
						if ( 'publish' !== get_post_status( $tid ) ) { ++$broken_int; }
					}
				}
			}
		}
		if ( $miss_alt ) { $score -= min( 15, $miss_alt * 4 ); $flags[] = "{$miss_alt} image(s) missing ALT"; $recs[] = 'IMAGES: Add descriptive ALT text to every image.'; }
		if ( $non_webp ) { $score -= 5; $flags[] = "{$non_webp} non-WebP/AVIF image(s)"; $recs[] = 'SPEED: Convert heavy JPG/PNG images to WebP/AVIF.'; }
		if ( $broken_int ) { $score -= 15; $flags[] = "{$broken_int} broken internal link(s) to unpublished posts"; $recs[] = 'LINKS: Replace or remove broken internal links immediately.'; }
		if ( 0 === $int_cnt ) { $score -= 10; $flags[] = 'Zero outgoing internal links'; $recs[] = 'INTERNAL LINKS: Add 2-4 contextual internal links to related pages.'; }

		return array( 'score' => max( 0, $score ), 'flags' => $flags, 'recs' => $recs, 'seo_title' => (string) $seo_title, 'meta_desc' => (string) $meta_desc, 'out_int' => $int_cnt );
	}

	public static function spam_post( WP_Post $post, array $shingles, array $set ): array {
		$risk = 0; $flags = array(); $recs = array(); $html = (string) $post->post_content;
		$txt = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ); $wc = str_word_count( $txt );
		$thin = ! empty( $set['thin_word_limit'] ) ? absint( $set['thin_word_limit'] ) : 250;
		if ( $wc < $thin ) { $risk += 25; $flags[] = "Thin/Scaled ({$wc}w)"; $recs[] = 'SPAM GUARD: Expand page or set noindex until rewritten.'; }
		$my = $shingles[ $post->ID ] ?? array();
		if ( count( $my ) > 20 ) {
			$max = 0.0; $mid = 0;
			foreach ( $shingles as $oid => $os ) {
				if ( (int) $oid === (int) $post->ID || count( $os ) < 20 ) { continue; }
				$in = count( array_intersect_key( $my, $os ) ); $un = count( $my ) + count( $os ) - $in; $sim = $un > 0 ? $in / $un : 0;
				if ( $sim > $max ) { $max = $sim; $mid = (int) $oid; }
			}
			if ( $max >= 0.65 ) { $risk += 40; $flags[] = 'Doorway Overlap (' . round( $max * 100 ) . "% like #{$mid})"; $recs[] = "SPAM GUARD: Merge/301-redirect or rewrite vs #{$mid}."; }
		}
		if ( $wc >= 40 ) {
			$stop = array( 'the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'have', 'are', 'you', 'not', 'but', 'was', 'can', 'will', 'all', 'has', 'our' );
			foreach ( array_count_values( str_word_count( strtolower( $txt ), 1 ) ) as $tk => $c ) {
				if ( strlen( $tk ) >= 4 && ! in_array( $tk, $stop, true ) && $c >= 8 && ( $c / $wc ) * 100 > 3.8 ) { $risk += 20; $flags[] = "Keyword Stuffing ({$tk})"; $recs[] = "SPAM GUARD: Reduce unnatural repetition of '{$tk}'."; break; }
			}
		}
		if ( preg_match( '/([A-Z][a-zA-Z]+,\s*){5,}[A-Z][a-zA-Z]+/', $txt ) ) { $risk += 20; $flags[] = 'City/Keyword list spam'; $recs[] = 'SPAM GUARD: Remove comma-separated city/keyword dumps.'; }
		if ( preg_match( '/(display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b|font-size\s*:\s*0)/i', $html ) ) { $risk += 35; $flags[] = 'Hidden CSS text'; $recs[] = 'SPAM GUARD: Delete hidden CSS text blocks immediately.'; }
		$pats = array_filter( array_map( 'trim', explode( ',', strtolower( $set['affiliate_patterns'] ?? '/go/,/out/,/ref/,?aff=,amzn.to,bit.ly' ) ) ) );
		$host = wp_parse_url( home_url(), PHP_URL_HOST ); $ext = 0; $unm = 0;
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$h = trim( $a->getAttribute( 'href' ) ); $lh = wp_parse_url( $h, PHP_URL_HOST );
				if ( $lh && $lh !== $host ) { ++$ext; $rel = strtolower( $a->getAttribute( 'rel' ) ); foreach ( $pats as $pt ) { if ( false !== strpos( strtolower( $h ), $pt ) && false === strpos( $rel, 'sponsored' ) && false === strpos( $rel, 'nofollow' ) ) { ++$unm; break; } } }
			}
		}
		if ( $unm > 0 ) { $risk += 25; $flags[] = "{$unm} affiliate link(s) missing rel=sponsored"; $recs[] = 'LINK SPAM: Add rel="sponsored" to paid/affiliate links.'; }
		if ( preg_match( '#/(sponsored|partner|advertorial|guest|promo|casino|betting)/#i', (string) get_permalink( $post->ID ) ) && $ext >= 3 ) { $risk += 30; $flags[] = 'Site Reputation Abuse subfolder'; }
		return array( 'risk' => min( 100, $risk ), 'flags' => $flags, 'recs' => $recs );
	}

	public static function enforce_sponsored_links( string $content, string $pats_csv ): string {
		$pats = array_filter( array_map( 'trim', explode( ',', strtolower( $pats_csv ) ) ) ); if ( ! $pats || ! class_exists( 'DOMDocument' ) ) { return $content; }
		$host = wp_parse_url( home_url(), PHP_URL_HOST ); $dom = new DOMDocument(); libxml_use_internal_errors( true );
		$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8"><div id="divio-w">' . $content . '</div>' ); libxml_clear_errors();
		$chg = false;
		foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
			$h = $a->getAttribute( 'href' ); $lh = wp_parse_url( $h, PHP_URL_HOST ); if ( ! $lh || $lh === $host ) { continue; }
			foreach ( $pats as $p ) { if ( false !== strpos( strtolower( $h ), $p ) ) { $rel = array_unique( array_merge( preg_split( '/\s+/', strtolower( trim( $a->getAttribute( 'rel' ) ) ), -1, PREG_SPLIT_NO_EMPTY ), array( 'sponsored', 'nofollow', 'noopener' ) ) ); $a->setAttribute( 'rel', implode( ' ', $rel ) ); $chg = true; break; } }
		}
		if ( ! $chg ) { return $content; }
		$out = ''; foreach ( $dom->getElementById( 'divio-w' )->childNodes as $c ) { $out .= $dom->saveHTML( $c ); } return $out;
	}

	public static function emd_profile(): array {
		$s = get_option( 'divio_seo_settings', array() );
		$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( ! empty( $s['target_domain'] ) ? $s['target_domain'] : home_url(), PHP_URL_HOST ) ) );
		$sld = explode( '.', $host )[0] ?? $host; $hyp = substr_count( $sld, '-' );
		$risk = $hyp >= 2 ? 'High' : ( ( 1 === $hyp || strlen( $sld ) > 18 ) ? 'Medium' : 'Low' ); $sig = array();
		if ( $hyp >= 2 ) { $sig[] = "{$hyp} hyphens in domain (strong EMD footprint)."; }
		$dw = array_filter( preg_split( '/[-_]/', $sld ), function ( $w ) { return strlen( $w ) >= 4; } );
		if ( count( $dw ) >= 2 ) { $sig[] = 'Multi-keyword domain (' . implode( ', ', $dw ) . '): keep anchors 60%+ branded.'; if ( 'Low' === $risk ) { $risk = 'Medium'; } }
		if ( ! $sig ) { $sig[] = 'Domain looks clean/brandable.'; }
		$auth = count( get_users( array( 'role__in' => array( 'contributor', 'author' ), 'fields' => array( 'ID' ) ) ) );
		return array( 'host' => $host, 'risk' => $risk, 'signals' => $sig, 'parasite' => array( "{$auth} Contributor/Author accounts.", 'Site Reputation Abuse: Manual actions outside EEA; isolated ranking inside EEA.', 'Expired Domain Policy: Keep 100% topical coherence.' ) );
	}
}

class Divio_Link_Monitor {
	public static function classify_url( string $url ): string {
		$u = strtolower( $url );
		if ( preg_match( '/(medium\.com|substack\.com|wordpress\.com|blogspot\.com|dev\.to|hashnode\.)/', $u ) ) { return 'web20'; }
		if ( preg_match( '/(paragraph\.com|paragraph\.xyz|mirror\.xyz)/', $u ) ) { return 'web30'; }
		if ( preg_match( '/(reddit\.com|quora\.com|youtube\.com|linkedin\.com|github\.com)/', $u ) ) { return 'parasite'; }
		return 'guest_post';
	}
	public static function probe_url( string $src, string $target ): array {
		$res = wp_remote_get( $src, array( 'timeout' => 10, 'user-agent' => 'Mozilla/5.0 (compatible; SEODivio/1.7; +' . home_url() . ')' ) );
		if ( is_wp_error( $res ) ) { return array( 'code' => 0, 'found' => 0, 'rel' => 'error', 'anchor' => $res->get_error_message() ); }
		$code = (int) wp_remote_retrieve_response_code( $res ); $body = (string) wp_remote_retrieve_body( $res );
		$tnorm = untrailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', $target ) ) ); $found = 0; $rtype = 'none'; $anc = '';
		if ( $code >= 200 && $code < 400 && $body && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $body ); libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$hn = untrailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', trim( $a->getAttribute( 'href' ) ) ) ) );
				if ( $tnorm && false !== strpos( $hn, $tnorm ) ) {
					$found = 1; $rel = strtolower( $a->getAttribute( 'rel' ) ); $anc = trim( preg_replace( '/\s+/', ' ', $a->textContent ) );
					$rtype = false !== strpos( $rel, 'sponsored' ) ? 'sponsored' : ( false !== strpos( $rel, 'ugc' ) ? 'ugc' : ( false !== strpos( $rel, 'nofollow' ) ? 'nofollow' : 'dofollow' ) ); break;
				}
			}
		}
		return array( 'code' => $code, 'found' => $found, 'rel' => $rtype, 'anchor' => $anc );
	}
	public static function check_batch( int $limit = 10 ) {
		global $wpdb;
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Divio_DB::table_links() . ' ORDER BY last_checked IS NOT NULL ASC, last_checked ASC LIMIT %d', $limit ) ) as $r ) {
			$p = self::probe_url( $r->source_url, $r->target_url ); Divio_DB::update_link_check( (int) $r->id, $p['code'], $p['found'], $p['rel'], $p['anchor'] );
		}
	}
	public static function auto_discover(): int {
		$added = 0; $home = home_url(); $q = get_option( 'divio_pending_referrers', array() );
		if ( is_array( $q ) && $q ) {
			foreach ( array_slice( $q, 0, 8, true ) as $src => $tgt ) {
				unset( $q[ $src ] ); if ( Divio_DB::link_exists( $src ) ) { continue; }
				$p = self::probe_url( $src, $home );
				if ( $p['found'] && ( $id = Divio_DB::insert_link( $src, $tgt ?: $home, self::classify_url( $src ) ) ) ) { Divio_DB::update_link_check( $id, $p['code'], 1, $p['rel'], $p['anchor'] ); ++$added; }
			}
			update_option( 'divio_pending_referrers', $q, false );
		}
		$host = preg_replace( '/^www\./', '', (string) wp_parse_url( $home, PHP_URL_HOST ) );
		if ( $host ) {
			$rss = wp_remote_get( 'https://www.bing.com/search?format=rss&q=' . rawurlencode( "\"{$host}\" -site:{$host}" ), array( 'timeout' => 8 ) );
			if ( ! is_wp_error( $rss ) && 200 === (int) wp_remote_retrieve_response_code( $rss ) && function_exists( 'simplexml_load_string' ) ) {
				libxml_use_internal_errors( true ); $xml = simplexml_load_string( (string) wp_remote_retrieve_body( $rss ) ); libxml_clear_errors();
				if ( $xml && ! empty( $xml->channel->item ) ) {
					$cnt = 0;
					foreach ( $xml->channel->item as $item ) {
						if ( ++$cnt > 8 ) { break; }
						$u = esc_url_raw( (string) $item->link ); if ( ! $u || Divio_DB::link_exists( $u ) ) { continue; }
						$p = self::probe_url( $u, $home );
						if ( $p['found'] && ( $id = Divio_DB::insert_link( $u, $home, self::classify_url( $u ) ) ) ) { Divio_DB::update_link_check( $id, $p['code'], 1, $p['rel'], $p['anchor'] ); ++$added; }
					}
				}
			}
		}
		return $added;
	}
	public static function find_where_to_post( string $niche ): array {
		$niche = trim( sanitize_text_field( $niche ) ) ?: Divio_Gemini::primary_niche();
		$ck = 'divio_places_' . md5( strtolower( $niche ) ); if ( is_array( $c = get_transient( $ck ) ) ) { return $c; }
		$out = array( 'niche' => $niche, 'guest_posts' => array(), 'reddit' => array(), 'tech_web20' => array() );
		$rss = wp_remote_get( 'https://www.bing.com/search?format=rss&q=' . rawurlencode( "\"{$niche}\" (\"write for us\" OR \"guest post\" OR \"contribute\")" ), array( 'timeout' => 8 ) );
		if ( ! is_wp_error( $rss ) && 200 === (int) wp_remote_retrieve_response_code( $rss ) && function_exists( 'simplexml_load_string' ) ) {
			libxml_use_internal_errors( true ); $xml = simplexml_load_string( (string) wp_remote_retrieve_body( $rss ) ); libxml_clear_errors();
			if ( $xml && ! empty( $xml->channel->item ) ) { foreach ( $xml->channel->item as $it ) { $out['guest_posts'][] = array( 'title' => (string) $it->title, 'url' => esc_url_raw( (string) $it->link ) ); if ( count( $out['guest_posts'] ) >= 10 ) { break; } } }
		}
		$red = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $niche ) . '&sort=new&limit=10', array( 'timeout' => 8, 'user-agent' => 'WordPress/SEODivio-1.7 (+' . home_url() . ')' ) );
		if ( ! is_wp_error( $red ) && 200 === (int) wp_remote_retrieve_response_code( $red ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $red ), true )['data']['children'] ?? array() ) as $ch ) {
				$d = $ch['data'] ?? array(); if ( ! empty( $d['permalink'] ) ) { $out['reddit'][] = array( 'title' => (string) ( $d['title'] ?? '' ), 'sub' => 'r/' . ( $d['subreddit'] ?? '' ), 'url' => 'https://www.reddit.com' . $d['permalink'] ); }
			}
		}
		$out['tech_web20'][] = array( 'platform' => 'Medium (Web 2.0)', 'url' => 'https://medium.com/new-story', 'title' => 'Publish original article' );
		$out['tech_web20'][] = array( 'platform' => 'Substack (Web 2.0)', 'url' => 'https://substack.com/', 'title' => 'Publish newsletter / post' );
		$out['tech_web20'][] = array( 'platform' => 'Paragraph.com (Web 3.0)', 'url' => 'https://paragraph.com/', 'title' => 'Publish Web 3.0 article' );
		$out['tech_web20'][] = array( 'platform' => 'Dev.to / Hashnode', 'url' => 'https://dev.to/', 'title' => 'Publish tech / SaaS guide' );
		set_transient( $ck, $out, 30 * MINUTE_IN_SECONDS ); return $out;
	}
}

class Divio_Cron {
	public static function init() {
		add_action( 'divio_daily_link_check', function () { Divio_Link_Monitor::auto_discover(); Divio_Link_Monitor::check_batch( 15 ); } );
		add_action( 'divio_weekly_spam_audit', function () { Divio_Auditors::run_batch( 0, 50 ); Divio_AI_Questions::auto_find_all( '', true ); } );
	}
	public static function schedule() {
		if ( ! wp_next_scheduled( 'divio_daily_link_check' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'divio_daily_link_check' ); }
		if ( ! wp_next_scheduled( 'divio_weekly_spam_audit' ) ) { wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'divio_weekly_spam_audit' ); }
	}
	public static function unschedule() { wp_clear_scheduled_hook( 'divio_daily_link_check' ); wp_clear_scheduled_hook( 'divio_weekly_spam_audit' ); }
}

class Divio_Updater {
	const CK = 'divio_update_manifest_cache';
	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 20, 3 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ) );
	}
	public static function clear_cache() { delete_transient( self::CK ); }
	private static function fetch() {
		$s = get_option( 'divio_seo_settings', array() ); $url = trim( (string) ( $s['update_manifest_url'] ?? '' ) );
		if ( ! $url ) { return false; } if ( false !== ( $c = get_transient( self::CK ) ) ) { return $c; }
		$res = wp_remote_get( $url, array( 'timeout' => 10, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { return false; }
		$d = json_decode( (string) wp_remote_retrieve_body( $res ) );
		if ( ! is_object( $d ) || empty( $d->version ) || empty( $d->download_url ) ) { return false; }
		set_transient( self::CK, $d, 6 * HOUR_IN_SECONDS ); return $d;
	}
	public static function check( $tr ) {
		if ( empty( $tr->checked ) ) { return $tr; }
		if ( ( $r = self::fetch() ) && version_compare( DIVIO_SEO_VERSION, $r->version, '<' ) ) {
			$tr->response[ DIVIO_SEO_BASENAME ] = (object) array( 'id' => DIVIO_SEO_BASENAME, 'slug' => 'seo-starter-divio', 'plugin' => DIVIO_SEO_BASENAME, 'new_version' => sanitize_text_field( $r->version ), 'package' => esc_url_raw( $r->download_url ), 'tested' => sanitize_text_field( $r->tested ?? '6.7' ) );
		}
		return $tr;
	}
	public static function info( $res, $act, $args ) {
		if ( 'plugin_information' !== $act || 'seo-starter-divio' !== ( $args->slug ?? '' ) ) { return $res; }
		return ( $r = self::fetch() ) ? (object) array( 'name' => 'SEO Starter Divio', 'slug' => 'seo-starter-divio', 'version' => sanitize_text_field( $r->version ), 'download_link' => esc_url_raw( $r->download_url ), 'sections' => array( 'changelog' => wp_kses_post( $r->changelog ?? '' ) ) ) : $res;
	}
}

class Divio_Admin {
	public static function init() {
		add_action( 'admin_menu', function () { add_menu_page( 'SEO Starter Divio', 'SEO Starter Divio', 'manage_options', 'seo-starter-divio', array( __CLASS__, 'render' ), 'dashicons-shield-alt', 58 ); } );
		add_action( 'admin_init', array( __CLASS__, 'actions' ) );
		add_action( 'admin_post_divio_bw_pdf', array( __CLASS__, 'render_bw_pdf' ) );
	}
	private static function go( string $tab, array $ex = array() ) { wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'seo-starter-divio', 'tab' => $tab ), $ex ), admin_url( 'admin.php' ) ) ); exit; }

	public static function render_bw_pdf() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); } check_admin_referer( 'divio_bw_pdf' );
		$pid = absint( $_GET['pid'] ?? 0 ); $audits = Divio_DB::get_audits( 1000, $pid );
		if ( empty( $audits ) ) { Divio_Auditors::run_batch( 0, 25 ); $audits = Divio_DB::get_audits( 1000, $pid ); }
		$sum = Divio_DB::get_summary(); $tech = Divio_Technical_SEO::run(); $arch = get_option( 'divio_site_architecture', array() );
		$auto_q = Divio_AI_Questions::auto_find_all(); $places = Divio_Link_Monitor::find_where_to_post( '' );
		?><!doctype html><html><head><meta charset="utf-8"><title>SEO Starter Divio — Master Report</title>
		<style>@page{size:A4;margin:13mm}*{color:#000!important;background:#fff!important;box-sizing:border-box}body{font-family:Arial,sans-serif;font-size:11px;line-height:1.4;margin:0;padding:16px}h1{font-size:18px;border-bottom:2px solid #000;padding-bottom:5px;margin:0 0 8px}h2{font-size:13.5px;border-bottom:1.5px solid #000;padding-bottom:3px;margin:14px 0 7px}.no-print{margin-bottom:12px;padding:10px;border:1px solid #000}.btn{padding:6px 12px;border:1px solid #000;font-weight:bold;cursor:pointer}table{width:100%;border-collapse:collapse;margin-bottom:10px}th,td{border:1px solid #000;padding:4px 6px;text-align:left;vertical-align:top}.page-card{border:1px solid #000;padding:8px 10px;margin-bottom:10px;page-break-inside:avoid}.page-head{font-weight:bold;font-size:12px;border-bottom:1px solid #000;padding-bottom:3px;margin-bottom:5px}ul{margin:3px 0 6px;padding-left:16px}li{margin-bottom:2px}@media print{.no-print{display:none}body{padding:0}}</style>
		</head><body><div class="no-print"><button class="btn" onclick="window.print()">Print / Save as Black &amp; White PDF</button></div>
		<h1>SEO STARTER DIVIO — COMPLETE TECHNICAL, ARCHITECTURE &amp; CONTENT REPORT</h1>
		<p><strong>Site:</strong> <?php echo esc_html( home_url() ); ?> | <strong>Site Health:</strong> <?php echo esc_html( $sum['health'] ); ?>/100 | <strong>Pages Audited:</strong> <?php echo esc_html( $sum['audited'] ); ?> | <strong>Orphan Pages:</strong> <?php echo esc_html( $sum['orphans'] ); ?> | <strong>High Spam Risk:</strong> <?php echo esc_html( $sum['high_spam'] ); ?> | <strong>Date:</strong> <?php echo esc_html( current_time( 'Y-m-d H:i' ) ); ?></p>
		<?php if ( ! $pid ) : ?>
			<h2>1. Site-Wide Technical SEO &amp; Server Diagnostics (What &amp; How to Change)</h2>
			<table><thead><tr><th>Check</th><th>Severity</th><th>Status / Detail</th><th>How to Fix</th></tr></thead><tbody>
			<?php foreach ( $tech as $c ) : ?><tr><td><?php echo esc_html( $c['label'] ); ?></td><td><strong>[<?php echo esc_html( $c['sev'] ); ?>]</strong></td><td><?php echo esc_html( $c['detail'] ); ?></td><td><?php echo esc_html( $c['how'] ); ?></td></tr><?php endforeach; ?></tbody></table>
			<h2>2. Site Architecture Errors (Orphans, Duplicates &amp; 0-Impression Pages)</h2>
			<ul>
				<li><strong>Orphan Pages (0 incoming internal links):</strong> <?php echo esc_html( $sum['orphans'] ); ?> page(s). Fix: Link to them from related articles or main category hubs.</li>
				<li><strong>Duplicate SEO Titles:</strong> <?php echo esc_html( count( $arch['dup_titles'] ?? array() ) ); ?> group(s). Fix: Give every page a unique title.</li>
				<li><strong>Duplicate Meta Descriptions:</strong> <?php echo esc_html( count( $arch['dup_metas'] ?? array() ) ); ?> group(s). Fix: Write unique meta descriptions per URL.</li>
				<li><strong>0-Impression Pages (Search Console):</strong> <?php echo esc_html( count( $arch['dead_pages'] ?? array() ) ); ?> page(s). Fix: Refresh content, add internal links, or merge/301-redirect.</li>
			</ul>
			<h2>3. Auto-Discovered Questions &amp; Where to Post</h2>
			<ul><?php foreach ( array_slice( array_merge( array_column( $auto_q['sc'], 'key' ), $auto_q['suggest'], array_column( $auto_q['reddit'], 'q' ) ), 0, 12 ) as $aq ) { echo '<li>[Question] ' . esc_html( $aq ) . '</li>'; }
			foreach ( array_slice( $places['guest_posts'], 0, 5 ) as $gp ) { echo '<li>[Guest Post] ' . esc_html( $gp['title'] . ' — ' . $gp['url'] ) . '</li>'; } ?></ul>
		<?php endif; ?>
		<h2><?php echo $pid ? 'Full Page Fix &amp; Paragraph Recommendations' : '4. Every Page on Website: What to Change &amp; How to Change'; ?></h2>
		<?php foreach ( $audits as $row ) : $sf = json_decode( $row->spam_flags, true ) ?: array(); $cf = json_decode( $row->content_flags, true ) ?: array(); $pe = json_decode( $row->paragraph_edits, true ) ?: array(); $rc = json_decode( $row->recommendations, true ) ?: array(); ?>
		<div class="page-card"><div class="page-head"><?php echo esc_html( get_the_title( $row->post_id ) ?: '(No title)' ); ?> — Content: <?php echo esc_html( $row->content_score ); ?>/100 | Spam Risk: <?php echo esc_html( $row->spam_risk_score ); ?>/100 | AI: <?php echo esc_html( $row->ai_citation_score ); ?>/100 | Incoming Links: <?php echo esc_html( $row->incoming_links ); ?></div>
		<div><strong>URL:</strong> <?php echo esc_html( get_permalink( $row->post_id ) ); ?></div>
		<?php if ( $pe ) : ?><strong>Paragraph Edits (What &amp; How to Edit):</strong><ul><?php foreach ( $pe as $e ) { echo '<li>[ ] ' . esc_html( $e ) . '</li>'; } ?></ul><?php endif; ?>
		<?php if ( $sf || $cf ) : ?><strong>Technical / On-Page / Spam Issues:</strong><ul><?php foreach ( array_merge( $sf, $cf ) as $i ) { echo '<li>[ ] ' . esc_html( $i ) . '</li>'; } ?></ul><?php endif; ?>
		<?php if ( $rc ) : ?><strong>Exact How-to-Fix Plan:</strong><ul><?php foreach ( $rc as $r ) { echo '<li>[ ] ' . esc_html( $r ) . '</li>'; } ?></ul><?php endif; ?>
		</div><?php endforeach; ?><script>window.onload=function(){setTimeout(function(){window.print();},250);};</script></body></html><?php exit;
	}

	public static function actions() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		if ( isset( $_POST['divio_run_audit'] ) ) { check_admin_referer( 'divio_audit' ); self::go( 'reports', array( 'crawl_offset' => 0, '_wpnonce' => wp_create_nonce( 'divio_crawl' ) ) ); }
		if ( isset( $_POST['divio_export_zip'] ) ) {
			check_admin_referer( 'divio_export_zip_action' );
			if ( class_exists( 'ZipArchive' ) ) {
				$tmp = wp_tempnam( 'seo-starter-divio.zip' ); $zip = new ZipArchive();
				if ( true === $zip->open( $tmp, ZipArchive::OVERWRITE ) ) {
					$zip->addFile( DIVIO_SEO_FILE, 'seo-starter-divio/seo-starter-divio.php' ); $zip->close();
					header( 'Content-Type: application/zip' ); header( 'Content-Disposition: attachment; filename="seo-starter-divio-' . DIVIO_SEO_VERSION . '.zip"' );
					header( 'Content-Length: ' . filesize( $tmp ) ); readfile( $tmp ); @unlink( $tmp ); exit;
				}
			}
			set_transient( 'divio_notice', array( 'error', 'ZipArchive not enabled on host.' ), 30 ); self::go( 'settings' );
		}
		if ( isset( $_POST['divio_auto_brand'] ) ) { check_admin_referer( 'divio_auto_brand_action' ); $s = get_option( 'divio_seo_settings', array() ); $s['brand_voice'] = Divio_Gemini::auto_brand_prompt(); update_option( 'divio_seo_settings', $s ); set_transient( 'divio_notice', array( 'success', 'Brand Prompt auto-built!' ), 30 ); self::go( 'settings' ); }
		if ( isset( $_POST['divio_discover_links'] ) ) { check_admin_referer( 'divio_disc' ); $c = Divio_Link_Monitor::auto_discover(); set_transient( 'divio_notice', array( 'success', "Discovered {$c} backlink(s)." ), 40 ); self::go( 'where-to-post' ); }
		if ( isset( $_POST['divio_refresh_questions'] ) ) { check_admin_referer( 'divio_rq' ); Divio_AI_Questions::auto_find_all( '', true ); set_transient( 'divio_notice', array( 'success', 'Auto-Questions refreshed!' ), 30 ); self::go( 'ai-citations' ); }
		if ( isset( $_POST['divio_refresh_sk'] ) ) { check_admin_referer( 'divio_sk' ); Divio_Site_Kit::clear_cache(); self::go( 'site-kit' ); }
		if ( isset( $_POST['divio_check_batch'] ) ) { check_admin_referer( 'divio_cb' ); Divio_Link_Monitor::check_batch( 10 ); self::go( 'where-to-post' ); }
		if ( isset( $_GET['divio_noindex'], $_GET['pid'] ) ) { $pid = absint( $_GET['pid'] ); check_admin_referer( 'divio_ni_' . $pid ); update_post_meta( $pid, '_divio_noindex', '1' === get_post_meta( $pid, '_divio_noindex', true ) ? '0' : '1' ); self::go( 'spam-audit' ); }
		if ( isset( $_POST['divio_save_settings'] ) ) {
			check_admin_referer( 'divio_set' ); $bv = sanitize_textarea_field( wp_unslash( $_POST['brand_voice'] ?? '' ) );
			update_option( 'divio_seo_settings', array(
				'auto_sponsored' => isset( $_POST['auto_sponsored'] ) ? 1 : 0, 'auto_noindex_thin' => isset( $_POST['auto_noindex_thin'] ) ? 1 : 0,
				'auto_schema' => isset( $_POST['auto_schema'] ) ? 1 : 0, 'auto_backlink_catch' => isset( $_POST['auto_backlink_catch'] ) ? 1 : 0,
				'thin_word_limit' => max( 50, absint( $_POST['thin_word_limit'] ?? 250 ) ), 'affiliate_patterns' => sanitize_text_field( wp_unslash( $_POST['affiliate_patterns'] ?? '' ) ),
				'target_domain' => esc_url_raw( wp_unslash( $_POST['target_domain'] ?? '' ) ), 'gemini_api_key' => sanitize_text_field( wp_unslash( $_POST['gemini_api_key'] ?? '' ) ),
				'gemini_model' => sanitize_text_field( wp_unslash( $_POST['gemini_model'] ?? 'gemini-3.8-flash' ) ), 'brand_voice' => $bv ?: Divio_Gemini::auto_brand_prompt(),
				'saas_proxy_url' => esc_url_raw( wp_unslash( $_POST['saas_proxy_url'] ?? '' ) ), 'update_manifest_url' => esc_url_raw( wp_unslash( $_POST['update_manifest_url'] ?? '' ) ),
			) );
			Divio_Updater::clear_cache(); set_transient( 'divio_notice', array( 'success', 'Settings saved.' ), 30 ); self::go( 'settings' );
		}
	}

	private static function pill( string $txt, string $cls ): string { return '<span class="divio-pill ' . esc_attr( $cls ) . '">' . esc_html( $txt ) . '</span>'; }

	public static function render() {
		// Handle auto-continuing full-site batch crawl!
		if ( isset( $_GET['crawl_offset'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'divio_crawl' ) ) {
			$res = Divio_Auditors::run_batch( absint( $_GET['crawl_offset'] ), 20 );
			if ( empty( $res['finished'] ) ) {
				$next = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&tab=reports&crawl_offset=' . $res['next_offset'] ), 'divio_crawl' );
				echo '<div class="wrap"><div class="notice notice-info"><p><strong>Crawling Entire Website...</strong> Audited <strong>' . esc_html( $res['done'] ) . ' / ' . esc_html( $res['total'] ) . '</strong> pages. Continuing automatically...</p></div></div>';
				echo '<meta http-equiv="refresh" content="0;url=' . esc_url( $next ) . '">';
				return;
			}
			set_transient( 'divio_notice', array( 'success', "Full-Site Crawl Complete! Audited all {$res['total']} pages across all post types." ), 60 );
		}

		$tab  = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$tabs = array(
			'dashboard' => 'Dashboard', 'reports' => 'All Pages & B&W PDF', 'technical-seo' => 'Technical SEO (16)',
			'architecture' => 'Architecture & Orphans', 'ai-citations' => 'Auto-Questions', 'where-to-post' => 'Where to Post & Backlinks',
			'site-kit' => 'Site Kit', 'spam-audit' => 'Spam Audit', 'settings' => 'Settings & Export',
		);
		$not = get_transient( 'divio_notice' ); if ( $not ) { delete_transient( 'divio_notice' ); }
		$pdf_all = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf' ), 'divio_bw_pdf' );
		?>
		<style>
			.divio-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin:16px 0}
			.divio-card,.divio-box{background:#fff;border:1px solid #dcdcde;padding:16px;border-radius:4px;margin-bottom:16px}
			.divio-card{border-left:4px solid #2271b1}.divio-warn{border-left-color:#d63638}.divio-ok{border-left-color:#00a32a}
			.divio-num{font-size:24px;font-weight:700;margin:4px 0}.divio-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;color:#fff}
			.pill-red{background:#d63638}.pill-yellow{background:#dba617;color:#1d2327}.pill-green{background:#00a32a}.divio-list{margin:0;padding-left:16px}
		</style>
		<div class="wrap">
			<h1>SEO Starter Divio <small>v<?php echo esc_html( DIVIO_SEO_VERSION ); ?></small></h1>
			<?php if ( $not ) : ?><div class="notice notice-<?php echo esc_attr( $not[0] ); ?>"><p><?php echo esc_html( $not[1] ); ?></p></div><?php endif; ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $lbl ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-starter-divio&tab=' . $k ) ); ?>" class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $lbl ); ?></a><?php endforeach; ?>
			</nav>
			<div style="margin-top:16px;">
				<?php
				if ( 'reports' === $tab ) {
					echo '<div class="divio-box" style="display:flex;gap:10px;flex-wrap:wrap"><form method="post">'; wp_nonce_field( 'divio_audit' );
					echo '<button name="divio_run_audit" class="button button-primary">Crawl &amp; Audit 100% of Website</button></form><a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary">Save Full Black &amp; White PDF</a></div>';
					echo '<table class="widefat striped"><thead><tr><th>Page</th><th>Scores &amp; Links</th><th>Paragraph Recommendations</th><th>What &amp; How to Fix</th><th>PDF</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits( 1000 ) as $r ) {
						$pe = json_decode( $r->paragraph_edits, true ) ?: array(); $rc = json_decode( $r->recommendations, true ) ?: array();
						$pdf_one = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf&pid=' . $r->post_id ), 'divio_bw_pdf' );
						echo '<tr><td><strong><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></strong><br><small>' . esc_html( get_post_type( $r->post_id ) ) . '</small></td>';
						echo '<td>Content: ' . esc_html( $r->content_score ) . '<br>Spam: ' . esc_html( $r->spam_risk_score ) . '<br>AI: ' . esc_html( $r->ai_citation_score ) . '<br>In-Links: ' . esc_html( $r->incoming_links ) . '</td>';
						echo '<td><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $pe ) ) . '</li></ul></td>';
						echo '<td>' . ( $rc ? '<ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $rc ) ) . '</li></ul>' : 'PASS' ) . '</td>';
						echo '<td><a href="' . esc_url( $pdf_one ) . '" target="_blank" class="button button-small">B&amp;W PDF</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'technical-seo' === $tab ) {
					echo '<div class="divio-box"><h2>16-Point Technical SEO &amp; Server Audit</h2><table class="widefat striped"><thead><tr><th>Check</th><th>Severity</th><th>Current Status</th><th>How to Fix</th></tr></thead><tbody>';
					foreach ( Divio_Technical_SEO::run() as $c ) {
						$cls = 'PASS' === $c['sev'] ? 'pill-green' : ( 'MED' === $c['sev'] ? 'pill-yellow' : 'pill-red' );
						echo '<tr><td><strong>' . esc_html( $c['label'] ) . '</strong></td><td>' . self::pill( $c['sev'], $cls ) . '</td><td>' . esc_html( $c['detail'] ) . '</td><td>' . esc_html( $c['how'] ) . '</td></tr>';
					}
					echo '</tbody></table></div>';
				} elseif ( 'architecture' === $tab ) {
					$arch = get_option( 'divio_site_architecture', array() ); $auds = Divio_DB::get_audits( 1000 );
					echo '<div class="divio-box"><h2>True Orphan Pages (0 Incoming Internal Links)</h2><ul class="divio-list">';
					foreach ( $auds as $a ) { if ( 0 === (int) $a->incoming_links ) { echo '<li><a href="' . esc_url( get_edit_post_link( $a->post_id ) ) . '">' . esc_html( get_the_title( $a->post_id ) ) . '</a> — <em>Fix: Add internal links pointing here from related pages.</em></li>'; } }
					echo '</ul></div><div class="divio-box"><h2>Duplicate Titles &amp; Meta Descriptions</h2>';
					foreach ( ( $arch['dup_titles'] ?? array() ) as $t => $ids ) { echo '<p><strong>Dup Title:</strong> "' . esc_html( $t ) . '" on Post IDs: ' . esc_html( implode( ', ', $ids ) ) . '</p>'; }
					foreach ( ( $arch['dup_metas'] ?? array() ) as $m => $ids ) { echo '<p><strong>Dup Meta:</strong> "' . esc_html( mb_substr( $m, 0, 70 ) ) . '" on Post IDs: ' . esc_html( implode( ', ', $ids ) ) . '</p>'; }
					if ( empty( $arch['dup_titles'] ) && empty( $arch['dup_metas'] ) ) { echo '<p>No duplicate titles or metas detected.</p>'; }
					echo '</div><div class="divio-box"><h2>Zero-Impression Pages (Search Console Cross-Check)</h2><ul class="divio-list">';
					foreach ( ( $arch['dead_pages'] ?? array() ) as $dp ) { echo '<li>' . esc_html( get_the_title( $dp ) . ' (' . get_permalink( $dp ) . ')' ) . '</li>'; }
					if ( empty( $arch['dead_pages'] ) ) { echo '<li>Connect Site Kit Search Console &amp; run a full crawl to identify 0-impression pages.</li>'; }
					echo '</ul></div>';
				} elseif ( 'ai-citations' === $tab ) {
					$seed = sanitize_text_field( wp_unslash( $_GET['seed'] ?? '' ) ); $auto = Divio_AI_Questions::auto_find_all( $seed );
					echo '<div class="divio-box"><h2>Auto-Discovered Questions (Topics: ' . esc_html( implode( ', ', $auto['seeds'] ) ) . ')</h2>';
					echo '<form method="post" style="margin-bottom:10px">'; wp_nonce_field( 'divio_rq' ); echo '<button name="divio_refresh_questions" class="button button-primary">Refresh Auto-Questions</button></form>';
					echo '<h3>Google Suggest Questions</h3><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $auto['suggest'] ) ) . '</li></ul>';
					if ( $auto['reddit'] ) { echo '<h3>Live Reddit Questions</h3><ul class="divio-list">'; foreach ( $auto['reddit'] as $rq ) { echo '<li><a href="' . esc_url( $rq['url'] ) . '" target="_blank">' . esc_html( $rq['q'] ) . '</a> (' . esc_html( $rq['sub'] ) . ')</li>'; } echo '</ul>'; }
					echo '</div>';
				} elseif ( 'where-to-post' === $tab ) {
					$niche = sanitize_text_field( wp_unslash( $_GET['niche'] ?? '' ) ); $places = Divio_Link_Monitor::find_where_to_post( $niche );
					echo '<div class="divio-box"><h2>Live "Where to Post" Finder (Niche: ' . esc_html( $places['niche'] ) . ')</h2><form method="get"><input type="hidden" name="page" value="seo-starter-divio"><input type="hidden" name="tab" value="where-to-post"><input type="text" name="niche" class="regular-text" value="' . esc_attr( $niche ) . '"> <button class="button">Find Places</button></form>';
					echo '<h3>Guest Post Sites</h3><ul class="divio-list">'; foreach ( $places['guest_posts'] as $gp ) { echo '<li><a href="' . esc_url( $gp['url'] ) . '" target="_blank">' . esc_html( $gp['title'] ) . '</a></li>'; } echo '</ul>';
					echo '<h3>Live Reddit Threads</h3><ul class="divio-list">'; foreach ( $places['reddit'] as $rd ) { echo '<li><a href="' . esc_url( $rd['url'] ) . '" target="_blank">' . esc_html( $rd['title'] ) . '</a> (' . esc_html( $rd['sub'] ) . ')</li>'; } echo '</ul>';
					echo '<h3>Web 2.0 / 3.0 Hubs</h3><ul class="divio-list">'; foreach ( $places['tech_web20'] as $tw ) { echo '<li><strong>' . esc_html( $tw['platform'] ) . ':</strong> <a href="' . esc_url( $tw['url'] ) . '" target="_blank">' . esc_html( $tw['title'] ) . '</a></li>'; } echo '</ul></div>';
					echo '<div class="divio-box"><h2>Auto-Discovered Backlinks</h2><form method="post" style="margin-bottom:8px">'; wp_nonce_field( 'divio_disc' ); echo '<button name="divio_discover_links" class="button button-primary">Scan New Backlinks</button></form><ul class="divio-list">';
					foreach ( Divio_DB::get_links() as $l ) { echo '<li>[' . esc_html( strtoupper( $l->link_type ) ) . '] ' . esc_html( $l->source_url ) . ' (' . esc_html( $l->rel_type ) . ')</li>'; }
					echo '</ul></div>';
				} elseif ( 'site-kit' === $tab ) {
					$st = Divio_Site_Kit::status(); echo '<div class="divio-box"><h2>Google Site Kit</h2><p>' . esc_html( $st['msg'] ) . '</p>';
					if ( $st['sc'] || $st['ga'] ) { echo '<form method="post">'; wp_nonce_field( 'divio_sk' ); echo '<button name="divio_refresh_sk" class="button">Refresh Stats</button></form>'; } echo '</div>';
					if ( $st['sc'] ) { echo '<div class="divio-box"><h3>Search Console Top Queries</h3><table class="widefat striped"><thead><tr><th>Query</th><th>Clicks</th><th>Impr</th><th>CTR</th><th>Pos</th></tr></thead><tbody>'; foreach ( ( Divio_Site_Kit::sc_data( 'query', 28, 30 )['rows'] ?? array() ) as $r ) { echo '<tr><td>' . esc_html( $r['key'] ) . '</td><td>' . esc_html( $r['clicks'] ) . '</td><td>' . esc_html( $r['impressions'] ) . '</td><td>' . esc_html( $r['ctr'] ) . '%</td><td>' . esc_html( $r['position'] ) . '</td></tr>'; } echo '</tbody></table></div>'; }
					if ( $st['ga'] ) { echo '<div class="divio-box"><h3>GA4 Channels</h3><table class="widefat striped"><thead><tr><th>Channel</th><th>Sessions</th><th>Users</th><th>Views</th></tr></thead><tbody>'; foreach ( ( Divio_Site_Kit::ga_channels( 28 )['rows'] ?? array() ) as $r ) { echo '<tr><td>' . esc_html( $r['channel'] ) . '</td><td>' . esc_html( $r['sessions'] ) . '</td><td>' . esc_html( $r['users'] ) . '</td><td>' . esc_html( $r['views'] ) . '</td></tr>'; } echo '</tbody></table></div>'; }
				} elseif ( 'spam-audit' === $tab ) {
					echo '<table class="widefat striped"><thead><tr><th>Post</th><th>Spam Risk</th><th>Flags</th><th>How to Fix</th><th>Noindex</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits( 1000 ) as $r ) {
						$fl = json_decode( $r->spam_flags, true ) ?: array(); $rc = json_decode( $r->recommendations, true ) ?: array();
						$ni = '1' === get_post_meta( $r->post_id, '_divio_noindex', true ); $nu = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_noindex=1&pid=' . $r->post_id ), 'divio_ni_' . $r->post_id );
						echo '<tr><td><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></td><td>' . self::pill( $r->spam_risk_score . '/100', $r->spam_risk_score >= 50 ? 'pill-red' : 'pill-green' ) . '</td><td>' . ( $fl ? implode( '<br>', array_map( 'esc_html', $fl ) ) : 'Clean' ) . '</td><td>' . implode( '<br>', array_map( 'esc_html', array_slice( $rc, 0, 3 ) ) ) . '</td><td><a href="' . esc_url( $nu ) . '" class="button button-small">' . ( $ni ? 'ON' : 'Set' ) . '</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'settings' === $tab ) {
					$s = get_option( 'divio_seo_settings', array() ); $bv = ! empty( $s['brand_voice'] ) ? $s['brand_voice'] : Divio_Gemini::auto_brand_prompt();
					echo '<div class="divio-box"><h2>Export ZIP &amp; Auto-Brand</h2><div style="display:flex;gap:10px"><form method="post">'; wp_nonce_field( 'divio_export_zip_action' ); echo '<button name="divio_export_zip" class="button">Download .zip</button></form><form method="post">'; wp_nonce_field( 'divio_auto_brand_action' ); echo '<button name="divio_auto_brand" class="button button-primary">Auto-Build Brand Prompt</button></form></div></div>';
					echo '<form method="post" class="divio-box">'; wp_nonce_field( 'divio_set' ); echo '<table class="form-table">';
					echo '<tr><th>Auto rel="sponsored"</th><td><input type="checkbox" name="auto_sponsored" value="1" ' . checked( ! empty( $s['auto_sponsored'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Noindex Thin</th><td><input type="checkbox" name="auto_noindex_thin" value="1" ' . checked( ! empty( $s['auto_noindex_thin'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Schema JSON-LD</th><td><input type="checkbox" name="auto_schema" value="1" ' . checked( ! empty( $s['auto_schema'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Catch Backlinks</th><td><input type="checkbox" name="auto_backlink_catch" value="1" ' . checked( ! isset( $s['auto_backlink_catch'] ) || ! empty( $s['auto_backlink_catch'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Thin Word Limit</th><td><input type="number" name="thin_word_limit" value="' . esc_attr( $s['thin_word_limit'] ?? 250 ) . '"></td></tr>';
					echo '<tr><th>Affiliate Patterns</th><td><input type="text" name="affiliate_patterns" class="large-text" value="' . esc_attr( $s['affiliate_patterns'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Brand Prompt (Auto)</th><td><textarea name="brand_voice" rows="4" class="large-text">' . esc_textarea( $bv ) . '</textarea></td></tr>';
					echo '<tr><th>Update Manifest JSON</th><td><input type="url" name="update_manifest_url" class="large-text" value="' . esc_attr( $s['update_manifest_url'] ?? '' ) . '"></td></tr>';
					echo '</table><button name="divio_save_settings" class="button button-primary">Save Settings</button></form>';
				} else {
					$st = Divio_DB::get_summary(); $sk = Divio_Site_Kit::status();
					echo '<div class="divio-cards">';
					echo '<div class="divio-card ' . ( $st['health'] >= 75 ? 'divio-ok' : 'divio-warn' ) . '"><h3>Site Health Score</h3><p class="divio-num">' . esc_html( $st['health'] ) . '/100</p><small>Audited: ' . esc_html( $st['audited'] ) . ' pages</small></div>';
					echo '<div class="divio-card ' . ( $st['orphans'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>Orphan Pages</h3><p class="divio-num">' . esc_html( $st['orphans'] ) . '</p><small>0 incoming internal links</small></div>';
					echo '<div class="divio-card ' . ( $st['high_spam'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>High Spam Risk</h3><p class="divio-num">' . esc_html( $st['high_spam'] ) . '</p><small>Content avg: ' . esc_html( $st['avg_content'] ) . '/100</small></div>';
					echo '<div class="divio-card"><h3>Site Kit &amp; Links</h3><p class="divio-num">' . ( $sk['sc'] ? 'SC Live' : 'Setup' ) . ' | ' . esc_html( $st['total_links'] ) . '</p><small>' . esc_html( $sk['msg'] ) . '</small></div>';
					echo '</div><div class="divio-box"><h2>Crawl 100% of Website &amp; Export Master Report</h2><form method="post" style="display:inline-block;margin-right:10px">'; wp_nonce_field( 'divio_audit' ); echo '<button name="divio_run_audit" class="button button-primary button-hero">Crawl ALL Pages (Unlimited Batched)</button></form>';
					echo '<a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary button-hero">Save Complete Black &amp; White PDF</a></div>';
				}
				?>
			</div>
		</div>
		<?php
	}
}
