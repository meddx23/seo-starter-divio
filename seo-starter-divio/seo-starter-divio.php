<?php
/**
 * Plugin Name: SEO Starter Divio
 * Description: All-in-one SEO: Auto Question Finder, Detailed Paragraph Edit Recommendations, Full B&W PDF Reports, Live Where-to-Post, Auto Backlinks, Auto Brand Training, Site Kit, Technical SEO, Gemini AI & Spam Guard.
 * Version: 1.6.0
 * Author: Divio
 * Text Domain: seo-starter-divio
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIVIO_SEO_VERSION', '1.6.0' );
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
		$ref  = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
		$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
		$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( ! $host || $host === $own ) { return; }
		foreach ( array( 'google.', 'bing.com', 'yahoo.com', 'duckduckgo.', 'baidu.', 'yandex.', 't.co', 'l.facebook.', 'lm.facebook.', 'l.instagram.' ) as $skip ) {
			if ( false !== strpos( $host, $skip ) ) { return; }
		}
		$q = get_option( 'divio_pending_referrers', array() );
		if ( ! is_array( $q ) ) { $q = array(); }
		if ( count( $q ) < 30 && ! isset( $q[ $ref ] ) ) {
			$q[ $ref ] = home_url( add_query_arg( array() ) );
			update_option( 'divio_pending_referrers', $q, false );
		}
	}

	public static function enforce_noindex( array $robots ): array {
		if ( ! is_singular() || ! ( $pid = get_queried_object_id() ) ) { return $robots; }
		if ( '1' === get_post_meta( $pid, '_divio_noindex', true ) ) {
			$robots['noindex'] = true; $robots['follow'] = true; unset( $robots['index'] ); return $robots;
		}
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_noindex_thin'] ) && ( $p = get_post( $pid ) ) ) {
			$wc = str_word_count( wp_strip_all_tags( $p->post_content ) );
			$lm = ! empty( $s['thin_word_limit'] ) ? absint( $s['thin_word_limit'] ) : 250;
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
		if ( DIVIO_SEO_VERSION !== get_option( 'divio_db_version' ) ) {
			self::create_tables(); update_option( 'divio_db_version', DIVIO_SEO_VERSION );
		}
	}

	public static function create_tables() {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cc = $wpdb->get_charset_collate(); $lt = self::table_links(); $at = self::table_audits();
		dbDelta( "CREATE TABLE {$lt} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source_url varchar(500) NOT NULL, target_url varchar(500) NOT NULL,
			link_type varchar(50) NOT NULL DEFAULT 'guest_post', last_status int(11) NOT NULL DEFAULT 0,
			link_found tinyint(1) NOT NULL DEFAULT 0, rel_type varchar(100) NOT NULL DEFAULT '',
			anchor_text varchar(255) NOT NULL DEFAULT '', last_checked datetime DEFAULT NULL, created_at datetime NOT NULL,
			PRIMARY KEY  (id), KEY link_type (link_type), KEY last_checked (last_checked)
		) {$cc};" );
		dbDelta( "CREATE TABLE {$at} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL, spam_risk_score int(11) NOT NULL DEFAULT 0,
			content_score int(11) NOT NULL DEFAULT 100, ai_citation_score int(11) NOT NULL DEFAULT 0,
			spam_flags longtext NOT NULL, content_flags longtext NOT NULL, paragraph_edits longtext NOT NULL,
			recommendations longtext NOT NULL, audited_at datetime NOT NULL,
			PRIMARY KEY  (id), UNIQUE KEY post_id (post_id), KEY spam_risk_score (spam_risk_score)
		) {$cc};" );
	}

	public static function link_exists( string $src ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_links() . ' WHERE source_url = %s LIMIT 1', esc_url_raw( $src ) ) );
	}

	public static function insert_link( string $src, string $tgt, string $type ): int {
		global $wpdb; $src = esc_url_raw( $src );
		if ( ! $src || self::link_exists( $src ) ) { return 0; }
		$allowed = array( 'web20', 'web30', 'guest_post', 'parasite', 'other' );
		$wpdb->insert( self::table_links(), array(
			'source_url' => $src, 'target_url' => esc_url_raw( $tgt ),
			'link_type' => in_array( $type, $allowed, true ) ? $type : 'other', 'created_at' => current_time( 'mysql' ),
		), array( '%s', '%s', '%s', '%s' ) );
		return (int) $wpdb->insert_id;
	}

	public static function get_links(): array { global $wpdb; return $wpdb->get_results( 'SELECT * FROM ' . self::table_links() . ' ORDER BY id DESC' ); }
	public static function update_link_check( int $id, int $status, int $found, string $rel, string $anchor ) {
		global $wpdb;
		$wpdb->update( self::table_links(), array(
			'last_status' => $status, 'link_found' => $found, 'rel_type' => sanitize_text_field( $rel ),
			'anchor_text' => sanitize_text_field( mb_substr( $anchor, 0, 250 ) ), 'last_checked' => current_time( 'mysql' ),
		), array( 'id' => $id ), array( '%d', '%d', '%s', '%s', '%s' ), array( '%d' ) );
	}

	public static function save_audit( int $pid, int $spam, int $content, int $ai, array $sf, array $cf, array $pe, array $recs ) {
		global $wpdb;
		$wpdb->replace( self::table_audits(), array(
			'post_id' => $pid, 'spam_risk_score' => max( 0, min( 100, $spam ) ), 'content_score' => max( 0, min( 100, $content ) ),
			'ai_citation_score' => max( 0, min( 100, $ai ) ), 'spam_flags' => wp_json_encode( $sf ), 'content_flags' => wp_json_encode( $cf ),
			'paragraph_edits' => wp_json_encode( $pe ), 'recommendations' => wp_json_encode( $recs ), 'audited_at' => current_time( 'mysql' ),
		), array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ) );
	}

	public static function get_audits( int $limit = 100, int $pid = 0 ): array {
		global $wpdb; $t = self::table_audits();
		return $pid > 0
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE post_id = %d", $pid ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY spam_risk_score DESC, content_score ASC LIMIT %d", $limit ) );
	}

	public static function get_summary(): array {
		global $wpdb; $a = self::table_audits(); $l = self::table_links();
		return array(
			'audited' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a}" ),
			'high_spam' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a} WHERE spam_risk_score >= 50" ),
			'avg_content' => round( (float) $wpdb->get_var( "SELECT AVG(content_score) FROM {$a}" ), 1 ),
			'avg_ai' => round( (float) $wpdb->get_var( "SELECT AVG(ai_citation_score) FROM {$a}" ), 1 ),
			'total_links' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l}" ),
		);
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
	public static function clear_cache() { delete_transient( 'divio_sk_sc_query' ); delete_transient( 'divio_sk_ga_channels' ); }
	public static function sc_data( string $dim = 'query', int $days = 28, int $limit = 80 ): array {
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
	public static function run(): array {
		$checks = array();
		$pub = ( '1' === (string) get_option( 'blog_public' ) );
		$checks[] = array( 'label' => 'Search Engine Indexing', 'status' => $pub ? 'pass' : 'fail', 'detail' => $pub ? 'Allowed' : 'Blocked in Settings -> Reading!', 'fix' => $pub ? 'None' : 'Uncheck Discourage search engines.' );
		$ssl = ( 0 === strpos( home_url(), 'https://' ) && 0 === strpos( site_url(), 'https://' ) );
		$checks[] = array( 'label' => 'HTTPS / SSL URLs', 'status' => $ssl ? 'pass' : 'warn', 'detail' => home_url(), 'fix' => $ssl ? 'None' : 'Force HTTPS.' );
		$perm = (string) get_option( 'permalink_structure' );
		$checks[] = array( 'label' => 'Permalinks', 'status' => $perm ? 'pass' : 'fail', 'detail' => $perm ?: 'Plain ?p=123', 'fix' => $perm ? 'None' : 'Switch to /%postname%/.' );
		$rr = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 8 ) );
		$rc = is_wp_error( $rr ) ? 0 : (int) wp_remote_retrieve_response_code( $rr );
		$dis = (bool) preg_match( '/Disallow:\s*\/\s*$/mi', is_wp_error( $rr ) ? '' : (string) wp_remote_retrieve_body( $rr ) );
		$checks[] = array( 'label' => 'robots.txt', 'status' => ( 200 === $rc && ! $dis ) ? 'pass' : 'fail', 'detail' => "HTTP {$rc}" . ( $dis ? ' (Blocks root!)' : '' ), 'fix' => $dis ? 'Remove Disallow: /' : 'Ensure Sitemap: exists.' );
		$sm_ok = false; $sm_u = '';
		foreach ( array( '/sitemap_index.xml', '/wp-sitemap.xml' ) as $cand ) {
			$sr = wp_remote_get( home_url( $cand ), array( 'timeout' => 8 ) );
			if ( ! is_wp_error( $sr ) && 200 === (int) wp_remote_retrieve_response_code( $sr ) && ( false !== strpos( wp_remote_retrieve_body( $sr ), '<urlset' ) || false !== strpos( wp_remote_retrieve_body( $sr ), '<sitemap' ) ) ) { $sm_ok = true; $sm_u = home_url( $cand ); break; }
		}
		$checks[] = array( 'label' => 'XML Sitemap', 'status' => $sm_ok ? 'pass' : 'fail', 'detail' => $sm_ok ? $sm_u : 'Missing', 'fix' => $sm_ok ? 'Submit in GSC' : 'Flush permalinks.' );
		$t0 = microtime( true ); $hr = wp_remote_get( home_url( '/' ), array( 'timeout' => 10 ) ); $ms = round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! is_wp_error( $hr ) && 200 === (int) wp_remote_retrieve_response_code( $hr ) ) {
			$html = (string) wp_remote_retrieve_body( $hr );
			$checks[] = array( 'label' => 'Homepage TTFB', 'status' => $ms < 800 ? 'pass' : ( $ms < 1800 ? 'warn' : 'fail' ), 'detail' => "{$ms} ms", 'fix' => $ms < 800 ? 'Fast' : 'Enable page cache.' );
			$can = (bool) preg_match( '/<link[^>]+rel=["\']canonical["\']/i', $html ); $ld = ( false !== stripos( $html, 'application/ld+json' ) );
			$checks[] = array( 'label' => 'Canonical & Schema', 'status' => ( $can && $ld ) ? 'pass' : 'warn', 'detail' => 'Canonical: ' . ( $can ? 'Yes' : 'No' ) . ' | Schema: ' . ( $ld ? 'Yes' : 'No' ), 'fix' => $ld ? 'None' : 'Enable Auto-Schema.' );
		}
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

	/**
	 * Automatically discovers real user questions across site topics, Search Console, Google Suggest & Reddit.
	 */
	public static function auto_find_all( string $custom_seed = '', bool $force = false ): array {
		$custom_seed = trim( sanitize_text_field( $custom_seed ) );
		$ck          = 'divio_auto_q_' . md5( strtolower( $custom_seed ) );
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

		$reddit_q = array();
		$main_q   = $seeds[0] ?? get_bloginfo( 'name' );
		$red      = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $main_q ) . '&sort=relevance&limit=20', array( 'timeout' => 7, 'user-agent' => 'WordPress/SEODivio-1.6 (+' . home_url() . ')' ) );
		if ( ! is_wp_error( $red ) && 200 === (int) wp_remote_retrieve_response_code( $red ) ) {
			$rj = json_decode( (string) wp_remote_retrieve_body( $red ), true );
			foreach ( $rj['data']['children'] ?? array() as $ch ) {
				$t = trim( (string) ( $ch['data']['title'] ?? '' ) );
				if ( $t && preg_match( '/\?$|^(how|what|why|when|where|which|can|does|is|should|best)\b/i', $t ) ) {
					$reddit_q[] = array( 'q' => $t, 'sub' => 'r/' . ( $ch['data']['subreddit'] ?? '' ), 'url' => 'https://www.reddit.com' . ( $ch['data']['permalink'] ?? '' ) );
				}
			}
		}

		$sc_ext = self::extract( Divio_Site_Kit::sc_data( 'query', 28, 80 )['rows'] ?? array() );
		$out    = array(
			'seeds'   => $seeds,
			'sc'      => $sc_ext['questions'],
			'wins'    => $sc_ext['quick_wins'],
			'suggest' => array_slice( array_values( $suggest ), 0, 30 ),
			'reddit'  => array_slice( $reddit_q, 0, 12 ),
		);
		set_transient( $ck, $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	public static function readiness( WP_Post $post ): array {
		$score = 0; $notes = array(); $html = (string) $post->post_content;
		if ( preg_match( '/<h[23][^>]*>[^<]*(\?|^(how|what|why|when|best|which)\b)/im', $html ) ) { $score += 25; } else { $notes[] = 'Add question H2/H3 headings.'; }
		$concise = false;
		if ( preg_match_all( '/<p[^>]*>(.*?)<\/p>/is', $html, $pm ) ) { foreach ( $pm[1] as $pt ) { $wc = str_word_count( wp_strip_all_tags( $pt ) ); if ( $wc >= 28 && $wc <= 75 ) { $concise = true; break; } } }
		if ( $concise ) { $score += 25; } else { $notes[] = 'Add 35-65w direct answer paragraph.'; }
		if ( preg_match( '/<(ul|ol|table)\b/i', $html ) ) { $score += 20; } else { $notes[] = 'Add lists or tables.'; }
		$faqs = get_post_meta( $post->ID, '_divio_faq_items', true );
		if ( ( is_array( $faqs ) && $faqs ) || false !== strpos( $html, 'application/ld+json' ) ) { $score += 15; } else { $notes[] = 'Attach FAQPage schema.'; }
		if ( floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS ) <= 180 ) { $score += 15; } else { $notes[] = 'Refresh within 180 days.'; }
		return array( 'score' => min( 100, $score ), 'notes' => $notes );
	}

	public static function create_draft( string $q, string $ans = '' ): int {
		$title = ucfirst( rtrim( sanitize_text_field( $q ), '?' ) ) . '?';
		$body  = "<!-- wp:heading -->\n<h2>" . esc_html( $title ) . "</h2>\n<!-- /wp:heading -->\n<!-- wp:paragraph -->\n<p><strong>Direct Answer:</strong> " . ( $ans ? wp_kses_post( $ans ) : 'Write a concise 40-60w factual answer here.' ) . "</p>\n<!-- /wp:paragraph -->\n";
		$pid   = wp_insert_post( array( 'post_title' => $title, 'post_content' => $body, 'post_status' => 'draft', 'post_type' => 'post' ) );
		return is_wp_error( $pid ) ? 0 : (int) $pid;
	}

	public static function attach_faq( int $pid, string $q, string $a, bool $append = true ) {
		if ( ! ( $p = get_post( $pid ) ) ) { return; }
		$faqs = get_post_meta( $pid, '_divio_faq_items', true ); $faqs = is_array( $faqs ) ? $faqs : array();
		$faqs[] = array( 'q' => sanitize_text_field( $q ), 'a' => wp_strip_all_tags( wp_kses_post( $a ) ) );
		update_post_meta( $pid, '_divio_faq_items', $faqs );
		if ( $append ) { wp_update_post( array( 'ID' => $pid, 'post_content' => $p->post_content . "\n<!-- wp:heading {\"level\":3} -->\n<h3>" . esc_html( $q ) . "</h3>\n<!-- /wp:heading -->\n<!-- wp:paragraph -->\n<p>" . wp_kses_post( $a ) . "</p>\n<!-- /wp:paragraph -->\n" ) ); }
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
		$p[] = 'Style: Clear, short paragraphs (30-60w), factual, zero fluff, optimized for AI citations & human readers.';
		return implode( "\n", $p );
	}
	private static function call_api( string $sys, string $usr ): array {
		$s = get_option( 'divio_seo_settings', array() );
		$key = trim( (string) ( $s['gemini_api_key'] ?? '' ) ); $proxy = trim( (string) ( $s['saas_proxy_url'] ?? '' ) );
		$model = sanitize_text_field( $s['gemini_model'] ?? 'gemini-3.8-flash' );
		if ( ! $key && ! $proxy ) { return array( 'error' => 'Add your free Google AI Studio API Key in Settings first.' ); }
		$url = $proxy ?: 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
		$hdr = array( 'Content-Type' => 'application/json' ); $hdr[ $proxy ? 'Authorization' : 'x-goog-api-key' ] = $proxy ? 'Bearer ' . $key : $key;
		$res = wp_remote_post( $url, array( 'timeout' => 30, 'headers' => $hdr, 'body' => wp_json_encode( array(
			'system_instruction' => array( 'parts' => array( array( 'text' => $sys ) ) ),
			'contents' => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $usr ) ) ) ),
			'generationConfig' => array( 'temperature' => 0.35, 'responseMimeType' => 'application/json' ),
		) ) ) );
		if ( is_wp_error( $res ) ) { return array( 'error' => $res->get_error_message() ); }
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( wp_remote_retrieve_response_code( $res ) >= 400 || empty( $body['candidates'][0]['content']['parts'][0]['text'] ) ) { return array( 'error' => $body['error']['message'] ?? 'Gemini request failed.' ); }
		$data = json_decode( trim( (string) $body['candidates'][0]['content']['parts'][0]['text'] ), true );
		return is_array( $data ) ? array( 'error' => '', 'data' => $data ) : array( 'error' => 'Invalid JSON from Gemini.' );
	}
	public static function generate_answer( string $q ): array {
		$s = get_option( 'divio_seo_settings', array() ); $b = ! empty( $s['brand_voice'] ) ? $s['brand_voice'] : self::auto_brand_prompt();
		return self::call_api( 'Return ONLY JSON with keys: "direct_answer" (40-65w), "bullet_points" (array 3-5 items), "faq_question", "faq_answer" (35-55w).', "Question: {$q}\nBrand Context:\n{$b}" );
	}
	public static function rewrite_post_paragraphs( WP_Post $post, array $edits ): array {
		$s = get_option( 'divio_seo_settings', array() ); $b = ! empty( $s['brand_voice'] ) ? $s['brand_voice'] : self::auto_brand_prompt();
		return self::call_api( 'Break long walls of text into 30-55w paragraphs with H2/H3 headings. Return ONLY JSON with keys: "improved_title", "improved_html".', "Title: {$post->post_title}\nBrand:\n{$b}\nIssues:\n" . implode( "\n", $edits ) . "\nText:\n" . mb_substr( wp_strip_all_tags( $post->post_content ), 0, 5000 ) );
	}
	public static function generate_offpage_post( string $channel, string $topic, string $target_url ): array {
		$s = get_option( 'divio_seo_settings', array() ); $b = ! empty( $s['brand_voice'] ) ? $s['brand_voice'] : self::auto_brand_prompt();
		return self::call_api( 'Write genuine, non-spammy helpful content or outreach tailored to the platform. Return ONLY JSON with keys: "title", "body_markdown" (300-450w with ONE natural contextual link to target URL), "recommended_anchor", "where_and_how_note".', "Platform: {$channel}\nTopic: {$topic}\nTarget URL: {$target_url}\nBrand:\n{$b}" );
	}
}

class Divio_Auditors {
	public static function run_site( int $limit = 50 ): int {
		$posts = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => $limit, 'orderby' => 'modified', 'order' => 'DESC' ) );
		if ( ! $posts ) { return 0; }
		$shingles = array();
		foreach ( $posts as $p ) {
			$w = str_word_count( strtolower( wp_strip_all_tags( $p->post_content ) ), 1 ); $s = array();
			for ( $i = 0, $n = min( count( $w ) - 2, 350 ); $i < $n; $i++ ) { $s[ $w[ $i ] . ' ' . $w[ $i + 1 ] . ' ' . $w[ $i + 2 ] ] = true; }
			$shingles[ $p->ID ] = $s;
		}
		$set = get_option( 'divio_seo_settings', array() );
		foreach ( $posts as $p ) {
			$sp = self::spam_post( $p, $shingles, $set ); $cn = self::content_post( $p ); $pe = self::paragraph_audit( (string) $p->post_content ); $ai = Divio_AI_Questions::readiness( $p );
			Divio_DB::save_audit( (int) $p->ID, $sp['risk'], max( 0, $cn['score'] - $pe['penalty'] ), $ai['score'], $sp['flags'], array_merge( $cn['flags'], $pe['summary'] ), $pe['edits'], array_unique( array_merge( $sp['recs'], $cn['recs'], $pe['recs'], $ai['notes'] ) ) );
		}
		update_option( 'divio_last_audit_time', current_time( 'mysql' ) ); return count( $posts );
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
			$snip = esc_html( mb_substr( $txt, 0, 105 ) ) . ( mb_strlen( $txt ) > 105 ? '...' : '' );

			if ( 1 === $p_idx && ( $wc < 20 || $wc > 80 ) ) {
				$edits[] = "Para #1 ({$wc}w): \"{$snip}\" -> EDIT: Rewrite opening into a crisp 35-65w direct answer so readers & AI Overviews quote it immediately."; $penalty += 5;
			}
			if ( $wc > 85 ) {
				++$long_p; $penalty += 5;
				$edits[] = "Para #{$p_idx} ({$wc}w): \"{$snip}\" -> EDIT: Too dense. Split into 2-3 shorter paragraphs (30-55w each) with 1 clear point per paragraph.";
			}
			$sents = array_filter( preg_split( '/[.!?]+/', $txt ), function ( $x ) { return str_word_count( trim( $x ) ) > 0; } );
			if ( count( $sents ) > 0 && ( $wc / count( $sents ) ) > 22 ) {
				++$long_s; $penalty += 4;
				$edits[] = "Para #{$p_idx}: \"{$snip}\" -> EDIT: Average sentence is " . round( $wc / count( $sents ) ) . " words. Cut long sentences at commas/conjunctions below 18 words.";
			}
			foreach ( $fluff as $fl ) {
				if ( false !== stripos( $txt, $fl ) ) {
					$edits[] = "Para #{$p_idx}: Contains filler phrase \"{$fl}\" -> EDIT: Remove generic filler and lead with concrete facts, steps, or numbers."; $penalty += 2; break;
				}
			}
			if ( $words_since_h > 260 ) {
				$edits[] = "Before Para #{$p_idx}: \"{$snip}\" -> EDIT: Over 260 words since last heading. Insert a question-style H2/H3 subheading to improve scannability.";
				$words_since_h = 0; $penalty += 5;
			}
		}
		if ( $p_idx > 0 && empty( $edits ) ) {
			$avg_p   = round( $total_wc / $p_idx );
			$edits[] = "Paragraph Health PASS: {$p_idx} paragraphs averaging {$avg_p} words each. Consider adding a bulleted takeaway box if not already present.";
		}
		if ( $long_p ) { $summary[] = "{$long_p} wall-of-text paragraph(s) >85w"; $recs[] = 'Split long paragraphs into 2-3 sentences.'; }
		if ( $long_s ) { $summary[] = "{$long_s} long-sentence paragraph(s) >22w avg"; $recs[] = 'Shorten sentences under 18 words.'; }
		return array( 'penalty' => min( 25, $penalty ), 'edits' => $edits, 'summary' => $summary, 'recs' => $recs );
	}

	public static function spam_post( WP_Post $post, array $shingles, array $set ): array {
		$risk = 0; $flags = array(); $recs = array(); $html = (string) $post->post_content;
		$txt  = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ); $wc = str_word_count( $txt );
		$thin = ! empty( $set['thin_word_limit'] ) ? absint( $set['thin_word_limit'] ) : 250;
		if ( $wc < $thin ) { $risk += 25; $flags[] = "Thin/Scaled ({$wc}w)"; $recs[] = 'Expand or Set Noindex.'; }
		$my = $shingles[ $post->ID ] ?? array();
		if ( count( $my ) > 20 ) {
			$max = 0.0; $mid = 0;
			foreach ( $shingles as $oid => $os ) {
				if ( (int) $oid === (int) $post->ID || count( $os ) < 20 ) { continue; }
				$in = count( array_intersect_key( $my, $os ) ); $un = count( $my ) + count( $os ) - $in; $sim = $un > 0 ? $in / $un : 0;
				if ( $sim > $max ) { $max = $sim; $mid = (int) $oid; }
			}
			if ( $max >= 0.65 ) { $risk += 40; $flags[] = 'Doorway Overlap (' . round( $max * 100 ) . "% like #{$mid})"; $recs[] = "Merge/rewrite vs #{$mid}."; }
		}
		if ( $wc >= 40 ) {
			$stop = array( 'the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'have', 'are', 'you', 'not', 'but', 'was', 'can', 'will', 'all', 'has', 'our' );
			foreach ( array_count_values( str_word_count( strtolower( $txt ), 1 ) ) as $tk => $c ) {
				if ( strlen( $tk ) >= 4 && ! in_array( $tk, $stop, true ) && $c >= 8 && ( $c / $wc ) * 100 > 3.8 ) { $risk += 20; $flags[] = "Keyword Stuffing ({$tk})"; break; }
			}
		}
		if ( preg_match( '/([A-Z][a-zA-Z]+,\s*){5,}[A-Z][a-zA-Z]+/', $txt ) ) { $risk += 20; $flags[] = 'City/Keyword list spam'; }
		if ( preg_match( '/(display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b|font-size\s*:\s*0)/i', $html ) ) { $risk += 35; $flags[] = 'Hidden CSS text'; $recs[] = 'Remove hidden CSS.'; }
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
		if ( $unm > 0 ) { $risk += 25; $flags[] = "{$unm} affiliate link(s) missing rel=sponsored"; $recs[] = 'Enable Auto-Sponsored.'; }
		if ( $ext > 15 && $wc < 600 ) { $risk += 20; $flags[] = "Excessive outbound links ({$ext})"; }
		if ( preg_match( '#/(sponsored|partner|advertorial|guest|promo|casino|betting)/#i', (string) get_permalink( $post->ID ) ) && $ext >= 3 ) { $risk += 30; $flags[] = 'Site Reputation Abuse subfolder'; }
		return array( 'risk' => min( 100, $risk ), 'flags' => $flags, 'recs' => $recs );
	}

	public static function content_post( WP_Post $post ): array {
		$score = 100; $flags = array(); $recs = array(); $html = (string) $post->post_content;
		$wc = str_word_count( wp_strip_all_tags( $html ) ); $days = (int) floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS );
		if ( $days > 365 ) { $score -= 20; $flags[] = "Stale ({$days}d old)"; $recs[] = 'Update stats & date.'; } elseif ( $days > 180 ) { $score -= 10; $flags[] = "Aging ({$days}d old)"; }
		if ( $wc < 300 ) { $score -= 25; $flags[] = "Low words ({$wc})"; } elseif ( $wc < 600 ) { $score -= 10; $flags[] = "Moderate words ({$wc})"; }
		if ( ! preg_match( '/<h2\b/i', $html ) && $wc > 300 ) { $score -= 10; $flags[] = 'Missing H2 headings'; }
		$miss_alt = 0; $int_cnt = 0; $host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'img' ) as $img ) { if ( '' === trim( $img->getAttribute( 'alt' ) ) ) { ++$miss_alt; } }
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) { $h = $a->getAttribute( 'href' ); $lh = wp_parse_url( $h, PHP_URL_HOST ); if ( ( ! $lh && 0 === strpos( $h, '/' ) ) || $lh === $host ) { ++$int_cnt; } }
		}
		if ( $miss_alt ) { $score -= min( 15, $miss_alt * 5 ); $flags[] = "{$miss_alt} img missing ALT"; }
		if ( 0 === $int_cnt ) { $score -= 10; $flags[] = 'Zero internal links'; $recs[] = 'Add internal links.'; }
		return array( 'score' => max( 0, $score ), 'flags' => $flags, 'recs' => $recs );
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
		if ( preg_match( '/(medium\.com|substack\.com|wordpress\.com|blogspot\.com|dev\.to|hashnode\.|notion\.site)/', $u ) ) { return 'web20'; }
		if ( preg_match( '/(paragraph\.com|paragraph\.xyz|mirror\.xyz)/', $u ) ) { return 'web30'; }
		if ( preg_match( '/(reddit\.com|quora\.com|youtube\.com|linkedin\.com|github\.com)/', $u ) ) { return 'parasite'; }
		return 'guest_post';
	}
	public static function probe_url( string $src, string $target ): array {
		$res = wp_remote_get( $src, array( 'timeout' => 10, 'user-agent' => 'Mozilla/5.0 (compatible; SEODivio/1.6; +' . home_url() . ')' ) );
		if ( is_wp_error( $res ) ) { return array( 'code' => 0, 'found' => 0, 'rel' => 'error', 'anchor' => $res->get_error_message() ); }
		$code = (int) wp_remote_retrieve_response_code( $res ); $body = (string) wp_remote_retrieve_body( $res );
		$tnorm = untrailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', $target ) ) );
		$found = 0; $rtype = 'none'; $anc = '';
		if ( $code >= 200 && $code < 400 && $body && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $body ); libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$hn = untrailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', trim( $a->getAttribute( 'href' ) ) ) ) );
				if ( $tnorm && false !== strpos( $hn, $tnorm ) ) {
					$found = 1; $rel = strtolower( $a->getAttribute( 'rel' ) ); $anc = trim( preg_replace( '/\s+/', ' ', $a->textContent ) );
					$rtype = false !== strpos( $rel, 'sponsored' ) ? 'sponsored' : ( false !== strpos( $rel, 'ugc' ) ? 'ugc' : ( false !== strpos( $rel, 'nofollow' ) ? 'nofollow' : 'dofollow' ) );
					break;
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
		$ck    = 'divio_places_' . md5( strtolower( $niche ) );
		if ( is_array( $c = get_transient( $ck ) ) ) { return $c; }
		$out = array( 'niche' => $niche, 'guest_posts' => array(), 'reddit' => array(), 'tech_web20' => array() );
		$rss = wp_remote_get( 'https://www.bing.com/search?format=rss&q=' . rawurlencode( "\"{$niche}\" (\"write for us\" OR \"guest post\" OR \"contribute\")" ), array( 'timeout' => 8 ) );
		if ( ! is_wp_error( $rss ) && 200 === (int) wp_remote_retrieve_response_code( $rss ) && function_exists( 'simplexml_load_string' ) ) {
			libxml_use_internal_errors( true ); $xml = simplexml_load_string( (string) wp_remote_retrieve_body( $rss ) ); libxml_clear_errors();
			if ( $xml && ! empty( $xml->channel->item ) ) {
				foreach ( $xml->channel->item as $it ) { $out['guest_posts'][] = array( 'title' => (string) $it->title, 'url' => esc_url_raw( (string) $it->link ) ); if ( count( $out['guest_posts'] ) >= 10 ) { break; } }
			}
		}
		$red = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $niche ) . '&sort=new&limit=10', array( 'timeout' => 8, 'user-agent' => 'WordPress/SEODivio-1.6 (+' . home_url() . ')' ) );
		if ( ! is_wp_error( $red ) && 200 === (int) wp_remote_retrieve_response_code( $red ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $red ), true )['data']['children'] ?? array() ) as $ch ) {
				$d = $ch['data'] ?? array(); if ( empty( $d['permalink'] ) ) { continue; }
				$out['reddit'][] = array( 'title' => (string) ( $d['title'] ?? '' ), 'sub' => 'r/' . ( $d['subreddit'] ?? '' ), 'url' => 'https://www.reddit.com' . $d['permalink'], 'comments' => (int) ( $d['num_comments'] ?? 0 ) );
			}
		}
		$tag = preg_replace( '/[^a-z0-9]/', '', strtolower( explode( ' ', $niche )[0] ?? 'seo' ) );
		$dev = wp_remote_get( 'https://dev.to/api/articles?per_page=4&tag=' . rawurlencode( $tag ?: 'seo' ), array( 'timeout' => 6 ) );
		if ( ! is_wp_error( $dev ) && 200 === (int) wp_remote_retrieve_response_code( $dev ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $dev ), true ) ?: array() ) as $a ) { $out['tech_web20'][] = array( 'title' => (string) ( $a['title'] ?? '' ), 'platform' => 'Dev.to', 'url' => esc_url_raw( $a['url'] ?? 'https://dev.to/' ) ); }
		}
		$out['tech_web20'][] = array( 'title' => 'Publish original deep-dive on Medium', 'platform' => 'Medium (Web 2.0)', 'url' => 'https://medium.com/new-story' );
		$out['tech_web20'][] = array( 'title' => 'Publish newsletter on Substack', 'platform' => 'Substack (Web 2.0)', 'url' => 'https://substack.com/' );
		$out['tech_web20'][] = array( 'title' => 'Publish Web 3.0 post on Paragraph', 'platform' => 'Paragraph.com (Web 3.0)', 'url' => 'https://paragraph.com/' );
		set_transient( $ck, $out, 30 * MINUTE_IN_SECONDS ); return $out;
	}
}

class Divio_Cron {
	public static function init() {
		add_action( 'divio_daily_link_check', function () { Divio_Link_Monitor::auto_discover(); Divio_Link_Monitor::check_batch( 15 ); } );
		add_action( 'divio_weekly_spam_audit', function () { Divio_Auditors::run_site( 50 ); Divio_AI_Questions::auto_find_all( '', true ); } );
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
		add_action( 'admin_menu', function () {
			add_menu_page( 'SEO Starter Divio', 'SEO Starter Divio', 'manage_options', 'seo-starter-divio', array( __CLASS__, 'render' ), 'dashicons-shield-alt', 58 );
		} );
		add_action( 'admin_init', array( __CLASS__, 'actions' ) );
		add_action( 'admin_post_divio_bw_pdf', array( __CLASS__, 'render_bw_pdf' ) );
	}
	private static function go( string $tab ) { wp_safe_redirect( add_query_arg( array( 'page' => 'seo-starter-divio', 'tab' => $tab ), admin_url( 'admin.php' ) ) ); exit; }

	public static function render_bw_pdf() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); } check_admin_referer( 'divio_bw_pdf' );
		$pid = absint( $_GET['pid'] ?? 0 );
		$audits = Divio_DB::get_audits( 100, $pid );
		if ( empty( $audits ) ) { Divio_Auditors::run_site( 50 ); $audits = Divio_DB::get_audits( 100, $pid ); }
		$sum    = Divio_DB::get_summary();
		$tech   = Divio_Technical_SEO::run();
		$auto_q = Divio_AI_Questions::auto_find_all();
		$places = Divio_Link_Monitor::find_where_to_post( '' );
		$links  = Divio_DB::get_links();
		$s      = get_option( 'divio_seo_settings', array() );
		$brand  = ! empty( $s['brand_voice'] ) ? $s['brand_voice'] : Divio_Gemini::auto_brand_prompt();
		?><!doctype html><html><head><meta charset="utf-8"><title>SEO Starter Divio — Full Black &amp; White Report</title>
		<style>@page{size:A4;margin:14mm}*{color:#000!important;background:#fff!important;box-sizing:border-box}body{font-family:Arial,sans-serif;font-size:11.5px;line-height:1.45;margin:0;padding:18px}h1{font-size:19px;border-bottom:2px solid #000;padding-bottom:6px;margin:0 0 8px}h2{font-size:14px;border-bottom:1.5px solid #000;padding-bottom:3px;margin:16px 0 8px}.no-print{margin-bottom:14px;padding:10px;border:1px solid #000}.btn{padding:7px 14px;border:1px solid #000;font-weight:bold;cursor:pointer}table{width:100%;border-collapse:collapse;margin-bottom:12px}th,td{border:1px solid #000;padding:5px 7px;text-align:left;vertical-align:top}.page-card{border:1px solid #000;padding:10px;margin-bottom:12px;page-break-inside:avoid}.page-head{font-weight:bold;font-size:12.5px;border-bottom:1px solid #000;padding-bottom:4px;margin-bottom:6px}ul{margin:4px 0 7px;padding-left:18px}li{margin-bottom:3px}pre{white-space:pre-wrap;font-family:Arial,sans-serif;border:1px solid #000;padding:7px;margin:6px 0}@media print{.no-print{display:none}body{padding:0}}</style>
		</head><body><div class="no-print"><button class="btn" onclick="window.print()">Print / Save as Black &amp; White PDF</button></div>
		<h1>SEO STARTER DIVIO — COMPLETE AUDIT &amp; PARAGRAPH EDIT REPORT</h1>
		<p><strong>Site:</strong> <?php echo esc_html( home_url() ); ?> | <strong>Generated:</strong> <?php echo esc_html( current_time( 'Y-m-d H:i' ) ); ?> | <strong>Audited Pages:</strong> <?php echo esc_html( $sum['audited'] ); ?> | <strong>Avg Content:</strong> <?php echo esc_html( $sum['avg_content'] ); ?>/100 | <strong>Avg AI Citation:</strong> <?php echo esc_html( $sum['avg_ai'] ); ?>/100 | <strong>High Spam Risk:</strong> <?php echo esc_html( $sum['high_spam'] ); ?></p>
		<?php if ( ! $pid ) : ?>
			<h2>1. Auto-Detected Brand Profile</h2><pre><?php echo esc_html( $brand ); ?></pre>
			<h2>2. Technical SEO Diagnostics</h2><table><thead><tr><th>Check</th><th>Status</th><th>Detail / Action</th></tr></thead><tbody>
			<?php foreach ( $tech as $c ) : ?><tr><td><?php echo esc_html( $c['label'] ); ?></td><td><strong>[<?php echo esc_html( strtoupper( $c['status'] ) ); ?>]</strong></td><td><?php echo esc_html( $c['detail'] . ' — Fix: ' . $c['fix'] ); ?></td></tr><?php endforeach; ?></tbody></table>
			<h2>3. Auto-Discovered Questions to Answer (For Traffic &amp; AI Citations)</h2>
			<ul><?php foreach ( array_slice( array_merge( array_column( $auto_q['sc'], 'key' ), $auto_q['suggest'], array_column( $auto_q['reddit'], 'q' ) ), 0, 18 ) as $aq ) { echo '<li>[ ] ' . esc_html( $aq ) . '</li>'; } ?></ul>
			<h2>4. Where to Post &amp; Auto-Discovered Backlinks (<?php echo esc_html( count( $links ) ); ?> Found)</h2>
			<ul><?php foreach ( array_slice( $places['guest_posts'], 0, 6 ) as $gp ) { echo '<li>[Guest Post] ' . esc_html( $gp['title'] . ' — ' . $gp['url'] ) . '</li>'; } foreach ( array_slice( $places['reddit'], 0, 5 ) as $rd ) { echo '<li>[' . esc_html( $rd['sub'] ) . '] ' . esc_html( $rd['title'] . ' — ' . $rd['url'] ) . '</li>'; } ?></ul>
		<?php endif; ?>
		<h2><?php echo $pid ? 'Detailed Page Fix &amp; Paragraph Recommendations' : '5. Every Page: Paragraph Recommendations, Spam &amp; Content Fixes'; ?></h2>
		<?php foreach ( $audits as $row ) : $sf = json_decode( $row->spam_flags, true ) ?: array(); $cf = json_decode( $row->content_flags, true ) ?: array(); $pe = json_decode( $row->paragraph_edits, true ) ?: array(); $rc = json_decode( $row->recommendations, true ) ?: array(); ?>
		<div class="page-card"><div class="page-head"><?php echo esc_html( get_the_title( $row->post_id ) ?: '(No title)' ); ?> — Spam Risk: <?php echo esc_html( $row->spam_risk_score ); ?>/100 | Content: <?php echo esc_html( $row->content_score ); ?>/100 | AI Citation: <?php echo esc_html( $row->ai_citation_score ); ?>/100</div>
		<div><strong>URL:</strong> <?php echo esc_html( get_permalink( $row->post_id ) ); ?></div>
		<?php if ( $pe ) : ?><strong>Paragraph-by-Paragraph Recommendations (What to Edit):</strong><ul><?php foreach ( $pe as $e ) { echo '<li>[ ] ' . esc_html( $e ) . '</li>'; } ?></ul><?php endif; ?>
		<?php if ( $sf ) : ?><strong>Google Spam Policy Flags:</strong><ul><?php foreach ( $sf as $i ) { echo '<li>[ ] ' . esc_html( $i ) . '</li>'; } ?></ul><?php endif; ?>
		<?php if ( $cf ) : ?><strong>Content &amp; Freshness Flags:</strong><ul><?php foreach ( $cf as $i ) { echo '<li>[ ] ' . esc_html( $i ) . '</li>'; } ?></ul><?php endif; ?>
		<?php if ( $rc ) : ?><strong>Overall Action Checklist:</strong><ul><?php foreach ( $rc as $r ) { echo '<li>[ ] ' . esc_html( $r ) . '</li>'; } ?></ul><?php endif; ?>
		</div><?php endforeach; ?><script>window.onload=function(){setTimeout(function(){window.print();},250);};</script></body></html><?php exit;
	}

	public static function actions() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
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
		if ( isset( $_POST['divio_auto_brand'] ) ) {
			check_admin_referer( 'divio_auto_brand_action' ); $s = get_option( 'divio_seo_settings', array() ); $s['brand_voice'] = Divio_Gemini::auto_brand_prompt();
			update_option( 'divio_seo_settings', $s ); set_transient( 'divio_notice', array( 'success', 'Brand Training Prompt auto-generated!' ), 40 ); self::go( 'settings' );
		}
		if ( isset( $_GET['divio_rewrite_post'], $_GET['pid'] ) ) {
			$pid = absint( $_GET['pid'] ); check_admin_referer( 'divio_rw_' . $pid );
			if ( $p = get_post( $pid ) ) {
				$au = Divio_DB::get_audits( 1, $pid ); $pe = ! empty( $au[0] ) ? ( json_decode( $au[0]->paragraph_edits, true ) ?: array() ) : array();
				$g  = Divio_Gemini::rewrite_post_paragraphs( $p, $pe );
				if ( ! empty( $g['error'] ) ) { set_transient( 'divio_notice', array( 'error', $g['error'] ), 60 ); }
				else { $did = wp_insert_post( array( 'post_title' => sanitize_text_field( $g['data']['improved_title'] ?? $p->post_title ), 'post_content' => wp_kses_post( $g['data']['improved_html'] ?? '' ), 'post_status' => 'draft', 'post_type' => $p->post_type ) ); set_transient( 'divio_notice', array( 'success', "Created readable draft #{$did}!" ), 60 ); }
			}
			self::go( 'reports' );
		}
		if ( isset( $_POST['divio_discover_links'] ) ) { check_admin_referer( 'divio_disc' ); $cnt = Divio_Link_Monitor::auto_discover(); set_transient( 'divio_notice', array( 'success', "Auto-discovered {$cnt} verified backlink(s)." ), 45 ); self::go( 'where-to-post' ); }
		if ( isset( $_POST['divio_refresh_questions'] ) ) { check_admin_referer( 'divio_rq' ); Divio_AI_Questions::auto_find_all( '', true ); set_transient( 'divio_notice', array( 'success', 'Questions refreshed automatically!' ), 30 ); self::go( 'ai-citations' ); }
		if ( isset( $_POST['divio_gen_offpage'] ) ) {
			check_admin_referer( 'divio_off' );
			$g = Divio_Gemini::generate_offpage_post( sanitize_text_field( wp_unslash( $_POST['off_channel'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['off_topic'] ?? '' ) ), esc_url_raw( wp_unslash( $_POST['off_target'] ?? home_url() ) ) );
			if ( ! empty( $g['error'] ) ) { set_transient( 'divio_notice', array( 'error', $g['error'] ), 60 ); } else { set_transient( 'divio_offpage_draft', $g['data'], 300 ); }
			self::go( 'where-to-post' );
		}
		if ( isset( $_POST['divio_run_audit'] ) ) { check_admin_referer( 'divio_audit' ); Divio_Auditors::run_site( 50 ); self::go( 'reports' ); }
		if ( isset( $_POST['divio_refresh_sk'] ) ) { check_admin_referer( 'divio_sk' ); Divio_Site_Kit::clear_cache(); self::go( 'site-kit' ); }
		if ( isset( $_POST['divio_check_batch'] ) ) { check_admin_referer( 'divio_cb' ); Divio_Link_Monitor::check_batch( 10 ); self::go( 'where-to-post' ); }
		if ( isset( $_GET['divio_noindex'], $_GET['pid'] ) ) { $pid = absint( $_GET['pid'] ); check_admin_referer( 'divio_ni_' . $pid ); update_post_meta( $pid, '_divio_noindex', '1' === get_post_meta( $pid, '_divio_noindex', true ) ? '0' : '1' ); self::go( 'spam-audit' ); }
		if ( isset( $_POST['divio_gemini_draft'] ) ) {
			check_admin_referer( 'divio_gem' ); $q = sanitize_text_field( wp_unslash( $_POST['gemini_question'] ?? '' ) );
			if ( Divio_Gemini::is_configured() ) {
				$g = Divio_Gemini::generate_answer( $q );
				if ( ! empty( $g['error'] ) ) { set_transient( 'divio_notice', array( 'error', $g['error'] ), 60 ); }
				else {
					$d = $g['data']; $bul = ! empty( $d['bullet_points'] ) && is_array( $d['bullet_points'] ) ? '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $d['bullet_points'] ) ) . '</li></ul>' : '';
					$pid = Divio_AI_Questions::create_draft( $q, ( $d['direct_answer'] ?? '' ) . $bul );
					if ( $pid && ! empty( $d['faq_question'] ) && ! empty( $d['faq_answer'] ) ) { Divio_AI_Questions::attach_faq( $pid, (string) $d['faq_question'], (string) $d['faq_answer'], false ); }
					set_transient( 'divio_notice', array( 'success', "Gemini created AI-Citation Draft #{$pid}!" ), 60 );
				}
			} else {
				$pid = Divio_AI_Questions::create_draft( $q );
				set_transient( 'divio_notice', array( 'success', "Created structured Answer Draft #{$pid} (add Gemini Key in Settings for AI auto-writing)." ), 60 );
			}
			self::go( 'ai-citations' );
		}
		if ( isset( $_POST['divio_attach_faq'] ) ) {
			check_admin_referer( 'divio_faq' ); Divio_AI_Questions::attach_faq( absint( $_POST['target_post_id'] ?? 0 ), sanitize_text_field( wp_unslash( $_POST['faq_question'] ?? '' ) ), wp_kses_post( wp_unslash( $_POST['faq_answer'] ?? '' ) ), isset( $_POST['append_body'] ) );
			set_transient( 'divio_notice', array( 'success', 'FAQ + Schema attached.' ), 60 ); self::go( 'ai-citations' );
		}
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
		$tab  = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$tabs = array(
			'dashboard' => 'Dashboard', 'ai-citations' => 'Auto-Questions & AI', 'reports' => 'Page Reports & B&W PDF',
			'where-to-post' => 'Where to Post & Backlinks', 'site-kit' => 'Site Kit', 'technical-seo' => 'Technical SEO',
			'spam-audit' => 'Spam Audit', 'emd-parasite' => 'EMD & Parasite', 'settings' => 'Settings & Export',
		);
		$not = get_transient( 'divio_notice' ); if ( $not ) { delete_transient( 'divio_notice' ); }
		$pdf_all = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf' ), 'divio_bw_pdf' );
		?>
		<style>
			.divio-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin:16px 0}
			.divio-card,.divio-box{background:#fff;border:1px solid #dcdcde;padding:16px;border-radius:4px;margin-bottom:16px}
			.divio-card{border-left:4px solid #2271b1}.divio-warn{border-left-color:#d63638}.divio-ok{border-left-color:#00a32a}
			.divio-num{font-size:24px;font-weight:700;margin:4px 0}.divio-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;color:#fff}
			.pill-red{background:#d63638}.pill-yellow{background:#dba617;color:#1d2327}.pill-green{background:#00a32a}.divio-list{margin:0;padding-left:16px}
		</style>
		<div class="wrap">
			<h1>SEO Starter Divio <small>v<?php echo esc_html( DIVIO_SEO_VERSION ); ?></small></h1>
			<?php if ( $not ) : ?><div class="notice notice-<?php echo esc_attr( $not[0] ); ?>"><p><?php echo esc_html( $not[1] ); ?></p></div><?php endif; ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $lbl ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-starter-divio&tab=' . $k ) ); ?>" class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $lbl ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div style="margin-top:16px;">
				<?php
				if ( 'ai-citations' === $tab ) {
					$seed = sanitize_text_field( wp_unslash( $_GET['seed'] ?? '' ) );
					$auto = Divio_AI_Questions::auto_find_all( $seed );
					echo '<div class="divio-box"><h2>1. Automatically Discovered Questions (Topics: <em>' . esc_html( implode( ', ', $auto['seeds'] ) ) . '</em>)</h2>';
					echo '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px"><form method="get"><input type="hidden" name="page" value="seo-starter-divio"><input type="hidden" name="tab" value="ai-citations"><input type="text" name="seed" class="regular-text" value="' . esc_attr( $seed ) . '" placeholder="Optional custom topic..."> <button class="button">Filter Topic</button></form>';
					echo '<form method="post">'; wp_nonce_field( 'divio_rq' ); echo '<button name="divio_refresh_questions" class="button button-primary">Refresh Auto-Questions</button></form></div>';

					if ( $auto['sc'] || $auto['wins'] ) {
						echo '<h3>Search Console Questions &amp; Quick Wins</h3><table class="widefat striped"><thead><tr><th>Query</th><th>Impr</th><th>Pos</th><th>Action</th></tr></thead><tbody>';
						foreach ( array_slice( array_merge( $auto['sc'], $auto['wins'] ), 0, 12 ) as $q ) {
							echo '<tr><td><strong>' . esc_html( $q['key'] ) . '</strong></td><td>' . esc_html( $q['impressions'] ) . '</td><td>' . esc_html( $q['position'] ) . '</td><td><form method="post">'; wp_nonce_field( 'divio_gem' ); echo '<input type="hidden" name="gemini_question" value="' . esc_attr( $q['key'] ) . '"><button name="divio_gemini_draft" class="button button-small button-primary">Create Answer Draft</button></form></td></tr>';
						}
						echo '</tbody></table>';
					}

					echo '<h3 style="margin-top:14px">Auto-Found Google Suggest Questions</h3><table class="widefat striped"><thead><tr><th>Question</th><th>Action</th></tr></thead><tbody>';
					foreach ( $auto['suggest'] as $sq ) {
						echo '<tr><td><strong>' . esc_html( $sq ) . '</strong></td><td><form method="post">'; wp_nonce_field( 'divio_gem' ); echo '<input type="hidden" name="gemini_question" value="' . esc_attr( $sq ) . '"><button name="divio_gemini_draft" class="button button-small button-primary">Create Answer Draft</button></form></td></tr>';
					}
					echo '</tbody></table>';

					if ( $auto['reddit'] ) {
						echo '<h3 style="margin-top:14px">Live Reddit Questions People Are Asking</h3><table class="widefat striped"><thead><tr><th>Question</th><th>Subreddit</th><th>Action</th></tr></thead><tbody>';
						foreach ( $auto['reddit'] as $rq ) {
							echo '<tr><td><a href="' . esc_url( $rq['url'] ) . '" target="_blank"><strong>' . esc_html( $rq['q'] ) . '</strong></a></td><td>' . esc_html( $rq['sub'] ) . '</td><td><form method="post">'; wp_nonce_field( 'divio_gem' ); echo '<input type="hidden" name="gemini_question" value="' . esc_attr( $rq['q'] ) . '"><button name="divio_gemini_draft" class="button button-small">Create Answer Draft</button></form></td></tr>';
						}
						echo '</tbody></table>';
					}
					echo '</div>';

					$plist = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 50 ) );
					echo '<div class="divio-box"><h3>Attach FAQPage Schema to Existing Post</h3><form method="post">'; wp_nonce_field( 'divio_faq' );
					echo '<p><select name="target_post_id">'; foreach ( $plist as $p ) { echo '<option value="' . esc_attr( $p->ID ) . '">' . esc_html( $p->post_title ) . '</option>'; }
					echo '</select></p><p><input type="text" name="faq_question" class="large-text" placeholder="Question" required></p><p><textarea name="faq_answer" rows="3" class="large-text" placeholder="Concise 35-65w answer" required></textarea></p><p><label><input type="checkbox" name="append_body" value="1" checked> Append to post body</label></p><button name="divio_attach_faq" class="button">Attach FAQ</button></form></div>';
				} elseif ( 'where-to-post' === $tab ) {
					$niche  = sanitize_text_field( wp_unslash( $_GET['niche'] ?? '' ) );
					$places = Divio_Link_Monitor::find_where_to_post( $niche );
					$draft  = get_transient( 'divio_offpage_draft' ); if ( $draft ) { delete_transient( 'divio_offpage_draft' ); }
					echo '<div class="divio-box"><h2>1. Live "Where to Post" Finder (Auto-Niche: <em>' . esc_html( $places['niche'] ) . '</em>)</h2>';
					echo '<form method="get"><input type="hidden" name="page" value="seo-starter-divio"><input type="hidden" name="tab" value="where-to-post"><input type="text" name="niche" class="regular-text" value="' . esc_attr( $niche ) . '" placeholder="Change topic / niche..."> <button class="button button-primary">Find Places to Post</button></form>';
					echo '<h3 style="margin-top:14px">Live Guest Post Sites</h3><table class="widefat striped"><thead><tr><th>Site / Page</th><th>Quick Writer</th></tr></thead><tbody>';
					foreach ( $places['guest_posts'] as $gp ) {
						echo '<tr><td><a href="' . esc_url( $gp['url'] ) . '" target="_blank"><strong>' . esc_html( $gp['title'] ) . '</strong></a><br><small>' . esc_html( $gp['url'] ) . '</small></td><td><form method="post">'; wp_nonce_field( 'divio_off' ); echo '<input type="hidden" name="off_channel" value="Guest Post Pitch &amp; Article"><input type="hidden" name="off_topic" value="' . esc_attr( $gp['title'] ) . '"><input type="hidden" name="off_target" value="' . esc_attr( home_url() ) . '"><button name="divio_gen_offpage" class="button button-small button-primary">Write Pitch/Post</button></form></td></tr>';
					}
					echo '</tbody></table><h3 style="margin-top:14px">Live Reddit Threads</h3><table class="widefat striped"><thead><tr><th>Thread</th><th>Subreddit</th><th>Quick Writer</th></tr></thead><tbody>';
					foreach ( $places['reddit'] as $rd ) {
						echo '<tr><td><a href="' . esc_url( $rd['url'] ) . '" target="_blank"><strong>' . esc_html( $rd['title'] ) . '</strong></a> (' . esc_html( $rd['comments'] ) . ' comments)</td><td>' . esc_html( $rd['sub'] ) . '</td><td><form method="post">'; wp_nonce_field( 'divio_off' ); echo '<input type="hidden" name="off_channel" value="Helpful Reddit Answer"><input type="hidden" name="off_topic" value="' . esc_attr( $rd['title'] ) . '"><input type="hidden" name="off_target" value="' . esc_attr( home_url() ) . '"><button name="divio_gen_offpage" class="button button-small">Write Answer</button></form></td></tr>';
					}
					echo '</tbody></table><h3 style="margin-top:14px">Web 2.0, Web 3.0 &amp; SaaS Hubs</h3><table class="widefat striped"><thead><tr><th>Platform</th><th>Opportunity</th><th>Quick Writer</th></tr></thead><tbody>';
					foreach ( $places['tech_web20'] as $tw ) {
						echo '<tr><td><strong>' . esc_html( $tw['platform'] ) . '</strong></td><td><a href="' . esc_url( $tw['url'] ) . '" target="_blank">' . esc_html( $tw['title'] ) . '</a></td><td><form method="post">'; wp_nonce_field( 'divio_off' ); echo '<input type="hidden" name="off_channel" value="' . esc_attr( $tw['platform'] ) . '"><input type="hidden" name="off_topic" value="' . esc_attr( $places['niche'] . ': ' . $tw['title'] ) . '"><input type="hidden" name="off_target" value="' . esc_attr( home_url() ) . '"><button name="divio_gen_offpage" class="button button-small">Write Article</button></form></td></tr>';
					}
					echo '</tbody></table></div>';
					if ( $draft ) { echo '<div class="divio-box" style="border-left:4px solid #00a32a"><h2>Ready-to-Post Draft</h2><p><strong>Title:</strong> ' . esc_html( $draft['title'] ?? '' ) . '<br><strong>Safe Anchor:</strong> <code>' . esc_html( $draft['recommended_anchor'] ?? '' ) . '</code><br><strong>Tip:</strong> ' . esc_html( $draft['where_and_how_note'] ?? '' ) . '</p><textarea rows="9" class="large-text">' . esc_textarea( $draft['body_markdown'] ?? '' ) . '</textarea></div>'; }
					echo '<div class="divio-box"><h2>2. Auto-Discovered Backlinks</h2><div style="display:flex;gap:10px;margin-bottom:10px"><form method="post">'; wp_nonce_field( 'divio_disc' ); echo '<button name="divio_discover_links" class="button button-primary">Scan New Backlinks</button></form><form method="post">'; wp_nonce_field( 'divio_cb' ); echo '<button name="divio_check_batch" class="button">Re-Check Next 10</button></form></div><table class="widefat striped"><thead><tr><th>Type</th><th>Found On</th><th>HTTP</th><th>Live</th><th>Rel</th><th>Anchor</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_links() as $l ) { echo '<tr><td>' . esc_html( strtoupper( $l->link_type ) ) . '</td><td><a href="' . esc_url( $l->source_url ) . '" target="_blank">' . esc_html( $l->source_url ) . '</a></td><td>' . esc_html( $l->last_status ?: '-' ) . '</td><td>' . self::pill( $l->link_found ? 'LIVE' : 'MISSING', $l->link_found ? 'pill-green' : 'pill-red' ) . '</td><td>' . esc_html( $l->rel_type ?: '-' ) . '</td><td>' . esc_html( $l->anchor_text ?: '-' ) . '</td></tr>'; }
					echo '</tbody></table></div>';
				} elseif ( 'reports' === $tab ) {
					echo '<div class="divio-box" style="display:flex;gap:10px;flex-wrap:wrap"><form method="post">'; wp_nonce_field( 'divio_audit' );
					echo '<button name="divio_run_audit" class="button button-primary">Re-Scan All Pages</button></form><a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary">Save Complete Black &amp; White PDF</a></div>';
					echo '<table class="widefat striped"><thead><tr><th>Page</th><th>Scores</th><th>Paragraph Recommendations (What to Edit)</th><th>All Fixes</th><th>Actions</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits() as $r ) {
						$pe = json_decode( $r->paragraph_edits, true ) ?: array(); $sf = json_decode( $r->spam_flags, true ) ?: array(); $cf = json_decode( $r->content_flags, true ) ?: array();
						$pdf_one = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf&pid=' . $r->post_id ), 'divio_bw_pdf' );
						$rw_url  = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_rewrite_post=1&pid=' . $r->post_id ), 'divio_rw_' . $r->post_id );
						echo '<tr><td><strong><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></strong></td><td>Spam: ' . esc_html( $r->spam_risk_score ) . '<br>Content: ' . esc_html( $r->content_score ) . '<br>AI: ' . esc_html( $r->ai_citation_score ) . '</td>';
						echo '<td><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $pe ) ) . '</li></ul></td>';
						echo '<td>' . ( ( $sf || $cf ) ? '<ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', array_merge( $sf, $cf ) ) ) . '</li></ul>' : 'Clean' ) . '</td>';
						echo '<td><a href="' . esc_url( $pdf_one ) . '" target="_blank" class="button button-small">B&amp;W PDF</a><br><br><a href="' . esc_url( $rw_url ) . '" class="button button-small">Gemini Rewrite</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'site-kit' === $tab ) {
					$st = Divio_Site_Kit::status();
					echo '<div class="divio-box"><h2>Google Site Kit</h2><p>' . esc_html( $st['msg'] ) . '</p>';
					if ( $st['sc'] || $st['ga'] ) { echo '<form method="post">'; wp_nonce_field( 'divio_sk' ); echo '<button name="divio_refresh_sk" class="button">Refresh Stats</button></form>'; }
					echo '</div>';
					if ( $st['sc'] ) {
						echo '<div class="divio-box"><h3>Search Console Top Queries</h3><table class="widefat striped"><thead><tr><th>Query</th><th>Clicks</th><th>Impr</th><th>CTR</th><th>Pos</th></tr></thead><tbody>';
						foreach ( ( Divio_Site_Kit::sc_data( 'query', 28, 30 )['rows'] ?? array() ) as $r ) { echo '<tr><td>' . esc_html( $r['key'] ) . '</td><td>' . esc_html( $r['clicks'] ) . '</td><td>' . esc_html( $r['impressions'] ) . '</td><td>' . esc_html( $r['ctr'] ) . '%</td><td>' . esc_html( $r['position'] ) . '</td></tr>'; }
						echo '</tbody></table></div>';
					}
					if ( $st['ga'] ) {
						echo '<div class="divio-box"><h3>GA4 Traffic Channels</h3><table class="widefat striped"><thead><tr><th>Channel</th><th>Sessions</th><th>Users</th><th>Views</th></tr></thead><tbody>';
						foreach ( ( Divio_Site_Kit::ga_channels( 28 )['rows'] ?? array() ) as $r ) { echo '<tr><td>' . esc_html( $r['channel'] ) . '</td><td>' . esc_html( $r['sessions'] ) . '</td><td>' . esc_html( $r['users'] ) . '</td><td>' . esc_html( $r['views'] ) . '</td></tr>'; }
						echo '</tbody></table></div>';
					}
				} elseif ( 'technical-seo' === $tab ) {
					echo '<div class="divio-box"><h2>Technical SEO Diagnostics</h2><table class="widefat striped"><thead><tr><th>Check</th><th>Status</th><th>Detail</th><th>Fix</th></tr></thead><tbody>';
					foreach ( Divio_Technical_SEO::run() as $c ) { $cls = 'pass' === $c['status'] ? 'pill-green' : ( 'warn' === $c['status'] ? 'pill-yellow' : 'pill-red' ); echo '<tr><td><strong>' . esc_html( $c['label'] ) . '</strong></td><td>' . self::pill( strtoupper( $c['status'] ), $cls ) . '</td><td>' . esc_html( $c['detail'] ) . '</td><td>' . esc_html( $c['fix'] ) . '</td></tr>'; }
					echo '</tbody></table></div>';
				} elseif ( 'spam-audit' === $tab ) {
					echo '<div style="margin-bottom:10px"><form method="post">'; wp_nonce_field( 'divio_audit' ); echo '<button name="divio_run_audit" class="button button-primary">Re-Scan Site</button></form></div>';
					echo '<table class="widefat striped"><thead><tr><th>Post</th><th>Spam Risk</th><th>Flags</th><th>Recommendations</th><th>Protection</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits() as $r ) {
						$fl = json_decode( $r->spam_flags, true ) ?: array(); $rc = json_decode( $r->recommendations, true ) ?: array();
						$ni = '1' === get_post_meta( $r->post_id, '_divio_noindex', true ); $nu = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_noindex=1&pid=' . $r->post_id ), 'divio_ni_' . $r->post_id );
						$cl = $r->spam_risk_score >= 50 ? 'pill-red' : ( $r->spam_risk_score >= 25 ? 'pill-yellow' : 'pill-green' );
						echo '<tr><td><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></td><td>' . self::pill( $r->spam_risk_score . '/100', $cl ) . '</td><td>' . ( $fl ? '<ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $fl ) ) . '</li></ul>' : 'Clean' ) . '</td><td><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', array_slice( $rc, 0, 3 ) ) ) . '</li></ul></td><td><a href="' . esc_url( $nu ) . '" class="button button-small">' . ( $ni ? 'Noindex ON' : 'Set Noindex' ) . '</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'emd-parasite' === $tab ) {
					$e = Divio_Auditors::emd_profile();
					echo '<div class="divio-box"><h2>EMD Risk: ' . esc_html( $e['host'] ) . ' (' . esc_html( $e['risk'] ) . ')</h2><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $e['signals'] ) ) . '</li></ul></div>';
					echo '<div class="divio-box"><h2>Parasite &amp; Expired Domain Guard</h2><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $e['parasite'] ) ) . '</li></ul></div>';
				} elseif ( 'settings' === $tab ) {
					$s = get_option( 'divio_seo_settings', array() ); $bv_val = ! empty( $s['brand_voice'] ) ? $s['brand_voice'] : Divio_Gemini::auto_brand_prompt();
					echo '<div class="divio-box"><h2>Export ZIP &amp; Auto-Brand Prompt</h2><div style="display:flex;gap:10px;flex-wrap:wrap"><form method="post">'; wp_nonce_field( 'divio_export_zip_action' ); echo '<button name="divio_export_zip" class="button button-secondary">Download seo-starter-divio.zip</button></form>';
					echo '<form method="post">'; wp_nonce_field( 'divio_auto_brand_action' ); echo '<button name="divio_auto_brand" class="button button-primary">Auto-Detect Brand Prompt Now</button></form></div></div>';
					echo '<form method="post" class="divio-box">'; wp_nonce_field( 'divio_set' ); echo '<h2>Settings, Gemini Free API &amp; Self-Updater</h2><table class="form-table">';
					echo '<tr><th>Auto rel="sponsored"</th><td><input type="checkbox" name="auto_sponsored" value="1" ' . checked( ! empty( $s['auto_sponsored'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Noindex Thin</th><td><input type="checkbox" name="auto_noindex_thin" value="1" ' . checked( ! empty( $s['auto_noindex_thin'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Schema JSON-LD</th><td><input type="checkbox" name="auto_schema" value="1" ' . checked( ! empty( $s['auto_schema'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Catch Backlinks</th><td><input type="checkbox" name="auto_backlink_catch" value="1" ' . checked( ! isset( $s['auto_backlink_catch'] ) || ! empty( $s['auto_backlink_catch'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Thin Word Limit</th><td><input type="number" name="thin_word_limit" value="' . esc_attr( $s['thin_word_limit'] ?? 250 ) . '"></td></tr>';
					echo '<tr><th>Affiliate Patterns</th><td><input type="text" name="affiliate_patterns" class="large-text" value="' . esc_attr( $s['affiliate_patterns'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>EMD Domain Override</th><td><input type="url" name="target_domain" class="regular-text" value="' . esc_attr( $s['target_domain'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Gemini API Key (Free)</th><td><input type="password" name="gemini_api_key" class="regular-text" value="' . esc_attr( $s['gemini_api_key'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Gemini Model</th><td><select name="gemini_model"><option value="gemini-3.8-flash" ' . selected( $s['gemini_model'] ?? 'gemini-3.8-flash', 'gemini-3.8-flash', false ) . '>gemini-3.8-flash</option><option value="gemini-4-hydrogen" ' . selected( $s['gemini_model'] ?? '', 'gemini-4-hydrogen', false ) . '>gemini-4-hydrogen</option></select></td></tr>';
					echo '<tr><th>Brand Training Prompt (Auto)</th><td><textarea name="brand_voice" rows="5" class="large-text">' . esc_textarea( $bv_val ) . '</textarea></td></tr>';
					echo '<tr><th>SaaS Proxy URL</th><td><input type="url" name="saas_proxy_url" class="large-text" value="' . esc_attr( $s['saas_proxy_url'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Update Manifest JSON URL</th><td><input type="url" name="update_manifest_url" class="large-text" value="' . esc_attr( $s['update_manifest_url'] ?? '' ) . '"></td></tr>';
					echo '</table><button name="divio_save_settings" class="button button-primary">Save Settings</button></form>';
				} else {
					$st = Divio_DB::get_summary(); $sk = Divio_Site_Kit::status();
					echo '<div class="divio-cards">';
					echo '<div class="divio-card"><h3>Audited Pages</h3><p class="divio-num">' . esc_html( $st['audited'] ) . '</p><small>Last: ' . esc_html( get_option( 'divio_last_audit_time', 'Never' ) ) . '</small></div>';
					echo '<div class="divio-card ' . ( $st['high_spam'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>High Spam Risk</h3><p class="divio-num">' . esc_html( $st['high_spam'] ) . '</p><small>Google Spam score &ge; 50</small></div>';
					echo '<div class="divio-card"><h3>Content / AI Avg</h3><p class="divio-num">' . esc_html( $st['avg_content'] ) . ' / ' . esc_html( $st['avg_ai'] ) . '</p><small>Paragraphs &amp; AI Citations</small></div>';
					echo '<div class="divio-card ' . ( $sk['sc'] ? 'divio-ok' : 'divio-warn' ) . '"><h3>Auto-Backlinks &amp; AI</h3><p class="divio-num">' . esc_html( $st['total_links'] ) . ' | ' . ( Divio_Gemini::is_configured() ? 'AI Ready' : 'No Key' ) . '</p><small>' . esc_html( $sk['msg'] ) . '</small></div>';
					echo '</div><div class="divio-box"><h2>Run Full SEO, Auto-Questions, Paragraph &amp; Spam Audit</h2><form method="post" style="display:inline-block;margin-right:10px">'; wp_nonce_field( 'divio_audit' ); echo '<button name="divio_run_audit" class="button button-primary button-hero">Run Full Site Audit Now</button></form>';
					echo '<a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary button-hero">Save Complete Black &amp; White PDF</a></div>';
				}
				?>
			</div>
		</div>
		<?php
	}
}
