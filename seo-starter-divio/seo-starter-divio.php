<?php
/**
 * Plugin Name: SEO Starter Divio
 * Description: All-in-one SEO Suite: Google Site Kit (SC & GA4), Technical SEO, Question Finder & Gemini AI Citations, Google Spam Update Guard, Content Freshness, Backlink Monitor & Self-Updater.
 * Version: 1.2.0
 * Author: Divio
 * Text Domain: seo-starter-divio
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIVIO_SEO_VERSION', '1.2.0' );
define( 'DIVIO_SEO_FILE', __FILE__ );
define( 'DIVIO_SEO_BASENAME', plugin_basename( __FILE__ ) );

register_activation_hook( __FILE__, array( 'Divio_SEO_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Divio_SEO_Plugin', 'deactivate' ) );

final class Divio_SEO_Plugin {
	public static function init() {
		Divio_Cron::init();
		Divio_Updater::init();
		if ( is_admin() ) {
			Divio_Admin::init();
		}
		add_filter( 'wp_robots', array( __CLASS__, 'enforce_noindex' ), 99 );
		add_filter( 'the_content', array( __CLASS__, 'enforce_sponsored' ), 99 );
		add_action( 'wp_head', array( 'Divio_Technical_SEO', 'output_schema' ), 20 );
	}

	public static function activate() {
		Divio_DB::create_tables();
		Divio_Cron::schedule();
		if ( false === get_option( 'divio_seo_settings' ) ) {
			update_option( 'divio_seo_settings', array(
				'auto_sponsored'      => 0,
				'auto_noindex_thin'   => 0,
				'auto_schema'         => 1,
				'thin_word_limit'     => 250,
				'affiliate_patterns'  => '/go/,/out/,/ref/,?aff=,amzn.to,bit.ly',
				'target_domain'       => '',
				'gemini_api_key'      => '',
				'gemini_model'        => 'gemini-3.8-flash',
				'brand_voice'         => '',
				'saas_proxy_url'      => '',
				'update_manifest_url' => '',
			) );
		}
	}

	public static function deactivate() {
		Divio_Cron::unschedule();
	}

	public static function enforce_noindex( array $robots ): array {
		if ( ! is_singular() ) {
			return $robots;
		}
		$pid = get_queried_object_id();
		if ( ! $pid ) {
			return $robots;
		}
		if ( '1' === get_post_meta( $pid, '_divio_noindex', true ) ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'] );
			return $robots;
		}
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_noindex_thin'] ) ) {
			$p = get_post( $pid );
			if ( $p ) {
				$wc    = str_word_count( wp_strip_all_tags( $p->post_content ) );
				$limit = ! empty( $s['thin_word_limit'] ) ? absint( $s['thin_word_limit'] ) : 250;
				if ( $wc > 0 && $wc < $limit ) {
					$robots['noindex'] = true;
					$robots['follow']  = true;
					unset( $robots['index'] );
				}
			}
		}
		return $robots;
	}

	public static function enforce_sponsored( string $content ): string {
		if ( is_admin() || empty( $content ) ) {
			return $content;
		}
		$s = get_option( 'divio_seo_settings', array() );
		return ! empty( $s['auto_sponsored'] )
			? Divio_Auditors::enforce_sponsored_links( $content, $s['affiliate_patterns'] ?? '' )
			: $content;
	}
}
add_action( 'plugins_loaded', array( 'Divio_SEO_Plugin', 'init' ) );

class Divio_DB {
	public static function table_links(): string { global $wpdb; return $wpdb->prefix . 'divio_links'; }
	public static function table_audits(): string { global $wpdb; return $wpdb->prefix . 'divio_audits'; }

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cc = $wpdb->get_charset_collate();
		$lt = self::table_links();
		$at = self::table_audits();

		dbDelta( "CREATE TABLE {$lt} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source_url varchar(500) NOT NULL,
			target_url varchar(500) NOT NULL,
			link_type varchar(50) NOT NULL DEFAULT 'guest_post',
			last_status int(11) NOT NULL DEFAULT 0,
			link_found tinyint(1) NOT NULL DEFAULT 0,
			rel_type varchar(100) NOT NULL DEFAULT '',
			anchor_text varchar(255) NOT NULL DEFAULT '',
			last_checked datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY link_type (link_type),
			KEY last_checked (last_checked)
		) {$cc};" );

		dbDelta( "CREATE TABLE {$at} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL,
			spam_risk_score int(11) NOT NULL DEFAULT 0,
			content_score int(11) NOT NULL DEFAULT 100,
			ai_citation_score int(11) NOT NULL DEFAULT 0,
			spam_flags longtext NOT NULL,
			content_flags longtext NOT NULL,
			recommendations longtext NOT NULL,
			audited_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY post_id (post_id),
			KEY spam_risk_score (spam_risk_score)
		) {$cc};" );
	}

	public static function insert_link( string $src, string $tgt, string $type ): int {
		global $wpdb;
		$allowed = array( 'web20', 'web30', 'guest_post', 'parasite', 'other' );
		$wpdb->insert( self::table_links(), array(
			'source_url' => esc_url_raw( $src ),
			'target_url' => esc_url_raw( $tgt ),
			'link_type'  => in_array( $type, $allowed, true ) ? $type : 'other',
			'created_at' => current_time( 'mysql' ),
		), array( '%s', '%s', '%s', '%s' ) );
		return (int) $wpdb->insert_id;
	}

	public static function get_links(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::table_links() . ' ORDER BY id DESC' );
	}

	public static function get_link( int $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table_links() . ' WHERE id = %d', $id ) );
	}

	public static function update_link_check( int $id, int $status, int $found, string $rel, string $anchor ) {
		global $wpdb;
		$wpdb->update( self::table_links(), array(
			'last_status'  => $status,
			'link_found'   => $found,
			'rel_type'     => sanitize_text_field( $rel ),
			'anchor_text'  => sanitize_text_field( mb_substr( $anchor, 0, 250 ) ),
			'last_checked' => current_time( 'mysql' ),
		), array( 'id' => $id ), array( '%d', '%d', '%s', '%s', '%s' ), array( '%d' ) );
	}

	public static function delete_link( int $id ) {
		global $wpdb;
		$wpdb->delete( self::table_links(), array( 'id' => $id ), array( '%d' ) );
	}

	public static function save_audit( int $pid, int $spam, int $content, int $ai, array $sf, array $cf, array $recs ) {
		global $wpdb;
		$wpdb->replace( self::table_audits(), array(
			'post_id'           => $pid,
			'spam_risk_score'   => max( 0, min( 100, $spam ) ),
			'content_score'     => max( 0, min( 100, $content ) ),
			'ai_citation_score' => max( 0, min( 100, $ai ) ),
			'spam_flags'        => wp_json_encode( $sf ),
			'content_flags'     => wp_json_encode( $cf ),
			'recommendations'   => wp_json_encode( $recs ),
			'audited_at'        => current_time( 'mysql' ),
		), array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ) );
	}

	public static function get_audits( int $limit = 100 ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table_audits() . ' ORDER BY spam_risk_score DESC, content_score ASC LIMIT %d', $limit ) );
	}

	public static function get_summary(): array {
		global $wpdb;
		$a = self::table_audits();
		$l = self::table_links();
		return array(
			'audited'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a}" ),
			'high_spam'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a} WHERE spam_risk_score >= 50" ),
			'avg_content'  => round( (float) $wpdb->get_var( "SELECT AVG(content_score) FROM {$a}" ), 1 ),
			'avg_ai'       => round( (float) $wpdb->get_var( "SELECT AVG(ai_citation_score) FROM {$a}" ), 1 ),
			'total_links'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l}" ),
			'broken_links' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l} WHERE last_checked IS NOT NULL AND (link_found = 0 OR last_status >= 400 OR last_status = 0)" ),
		);
	}
}

class Divio_Site_Kit {
	public static function is_active(): bool {
		return defined( 'GOOGLESITEKIT_VERSION' ) || class_exists( 'Google\\Site_Kit\\Plugin' );
	}

	public static function status(): array {
		if ( ! self::is_active() ) {
			return array( 'installed' => false, 'sc' => false, 'ga' => false, 'msg' => 'Google Site Kit not active.' );
		}
		$res = rest_do_request( new WP_REST_Request( 'GET', '/google-site-kit/v1/core/modules/data/list' ) );
		if ( $res->is_error() ) {
			return array( 'installed' => true, 'sc' => false, 'ga' => false, 'msg' => 'Unable to read Site Kit modules.' );
		}
		$sc = false;
		$ga = false;
		foreach ( ( json_decode( wp_json_encode( $res->get_data() ), true ) ?: array() ) as $m ) {
			$ok = ! empty( $m['active'] ) && ! empty( $m['connected'] );
			if ( 'search-console' === ( $m['slug'] ?? '' ) && $ok ) { $sc = true; }
			if ( 'analytics-4' === ( $m['slug'] ?? '' ) && $ok ) { $ga = true; }
		}
		return array( 'installed' => true, 'sc' => $sc, 'ga' => $ga, 'msg' => ( $sc || $ga ) ? 'Connected to Site Kit.' : 'Connect Search Console & GA4 inside Site Kit.' );
	}

	public static function clear_cache() {
		delete_transient( 'divio_sk_sc_query' );
		delete_transient( 'divio_sk_sc_page' );
		delete_transient( 'divio_sk_ga_channels' );
	}

	public static function sc_data( string $dim = 'query', int $days = 28, int $limit = 80 ): array {
		$ck = 'divio_sk_sc_' . $dim;
		$c  = get_transient( $ck );
		if ( is_array( $c ) ) { return $c; }
		if ( ! self::is_active() ) { return array( 'error' => 'Site Kit not active.', 'rows' => array() ); }

		$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/search-console/data/searchanalytics' );
		$req->set_query_params( array(
			'startDate'  => gmdate( 'Y-m-d', strtotime( '-' . ( $days + 2 ) . ' days' ) ),
			'endDate'    => gmdate( 'Y-m-d', strtotime( '-2 days' ) ),
			'dimensions' => $dim,
			'limit'      => $limit,
		) );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return array( 'error' => $res->as_error()->get_error_message(), 'rows' => array() );
		}
		$rows = array();
		foreach ( ( json_decode( wp_json_encode( $res->get_data() ), true ) ?: array() ) as $r ) {
			$rows[] = array(
				'key'         => $r['keys'][0] ?? '',
				'clicks'      => (int) ( $r['clicks'] ?? 0 ),
				'impressions' => (int) ( $r['impressions'] ?? 0 ),
				'ctr'         => round( ( (float) ( $r['ctr'] ?? 0 ) ) * 100, 2 ),
				'position'    => round( (float) ( $r['position'] ?? 0 ), 1 ),
			);
		}
		$out = array( 'error' => '', 'rows' => $rows );
		set_transient( $ck, $out, 15 * MINUTE_IN_SECONDS );
		return $out;
	}

	public static function ga_channels( int $days = 28 ): array {
		$c = get_transient( 'divio_sk_ga_channels' );
		if ( is_array( $c ) ) { return $c; }
		if ( ! self::is_active() ) { return array( 'error' => 'Site Kit not active.', 'rows' => array() ); }

		$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/analytics-4/data/report' );
		$req->set_query_params( array(
			'startDate'  => gmdate( 'Y-m-d', strtotime( '-' . $days . ' days' ) ),
			'endDate'    => gmdate( 'Y-m-d', strtotime( '-1 day' ) ),
			'metrics'    => array( array( 'name' => 'sessions' ), array( 'name' => 'totalUsers' ), array( 'name' => 'screenPageViews' ) ),
			'dimensions' => array( array( 'name' => 'sessionDefaultChannelGroup' ) ),
		) );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return array( 'error' => $res->as_error()->get_error_message(), 'rows' => array() );
		}
		$raw  = json_decode( wp_json_encode( $res->get_data() ), true ) ?: array();
		$rows = array();
		foreach ( $raw['rows'] ?? array() as $r ) {
			$rows[] = array(
				'channel'  => $r['dimensionValues'][0]['value'] ?? 'Unknown',
				'sessions' => (int) ( $r['metricValues'][0]['value'] ?? 0 ),
				'users'    => (int) ( $r['metricValues'][1]['value'] ?? 0 ),
				'views'    => (int) ( $r['metricValues'][2]['value'] ?? 0 ),
			);
		}
		$out = array( 'error' => '', 'rows' => $rows );
		set_transient( 'divio_sk_ga_channels', $out, 15 * MINUTE_IN_SECONDS );
		return $out;
	}
}

class Divio_Technical_SEO {
	public static function run(): array {
		$checks = array();
		$pub    = ( '1' === (string) get_option( 'blog_public' ) );
		$checks[] = array( 'label' => 'Search Engine Indexing', 'status' => $pub ? 'pass' : 'fail', 'detail' => $pub ? 'Allowed' : 'Blocked in Settings -> Reading!', 'fix' => $pub ? 'None' : 'Uncheck Discourage search engines.' );

		$ssl = ( 0 === strpos( home_url(), 'https://' ) && 0 === strpos( site_url(), 'https://' ) );
		$checks[] = array( 'label' => 'HTTPS / SSL URLs', 'status' => $ssl ? 'pass' : 'warn', 'detail' => home_url(), 'fix' => $ssl ? 'None' : 'Force HTTPS in WordPress URLs.' );

		$perm = (string) get_option( 'permalink_structure' );
		$checks[] = array( 'label' => 'Permalinks', 'status' => $perm ? 'pass' : 'fail', 'detail' => $perm ?: 'Plain ?p=123', 'fix' => $perm ? 'None' : 'Switch to /%postname%/.' );

		$rr   = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 8 ) );
		$rc   = is_wp_error( $rr ) ? 0 : (int) wp_remote_retrieve_response_code( $rr );
		$rb   = is_wp_error( $rr ) ? '' : (string) wp_remote_retrieve_body( $rr );
		$dis  = (bool) preg_match( '/Disallow:\s*\/\s*$/mi', $rb );
		$checks[] = array( 'label' => 'robots.txt', 'status' => ( 200 === $rc && ! $dis ) ? 'pass' : 'fail', 'detail' => "HTTP {$rc}" . ( $dis ? ' (Blocks root!)' : '' ), 'fix' => $dis ? 'Remove Disallow: /' : 'Ensure Sitemap: directive exists.' );

		$sm_ok = false;
		$sm_u  = '';
		foreach ( array( '/sitemap_index.xml', '/wp-sitemap.xml' ) as $cand ) {
			$sr = wp_remote_get( home_url( $cand ), array( 'timeout' => 8 ) );
			if ( ! is_wp_error( $sr ) && 200 === (int) wp_remote_retrieve_response_code( $sr ) && ( false !== strpos( wp_remote_retrieve_body( $sr ), '<urlset' ) || false !== strpos( wp_remote_retrieve_body( $sr ), '<sitemap' ) ) ) {
				$sm_ok = true;
				$sm_u  = home_url( $cand );
				break;
			}
		}
		$checks[] = array( 'label' => 'XML Sitemap', 'status' => $sm_ok ? 'pass' : 'fail', 'detail' => $sm_ok ? $sm_u : 'No valid sitemap found', 'fix' => $sm_ok ? 'Submit in Search Console' : 'Flush permalinks.' );

		$t0 = microtime( true );
		$hr = wp_remote_get( home_url( '/' ), array( 'timeout' => 10 ) );
		$ms = round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! is_wp_error( $hr ) && 200 === (int) wp_remote_retrieve_response_code( $hr ) ) {
			$html = (string) wp_remote_retrieve_body( $hr );
			$checks[] = array( 'label' => 'Homepage TTFB', 'status' => $ms < 800 ? 'pass' : ( $ms < 1800 ? 'warn' : 'fail' ), 'detail' => "{$ms} ms", 'fix' => $ms < 800 ? 'Fast' : 'Enable page cache.' );
			$can = (bool) preg_match( '/<link[^>]+rel=["\']canonical["\']/i', $html );
			$ld  = ( false !== stripos( $html, 'application/ld+json' ) );
			$checks[] = array( 'label' => 'Canonical & JSON-LD Schema', 'status' => ( $can && $ld ) ? 'pass' : 'warn', 'detail' => 'Canonical: ' . ( $can ? 'Yes' : 'No' ) . ' | Schema: ' . ( $ld ? 'Yes' : 'No' ), 'fix' => $ld ? 'None' : 'Enable Auto-Schema in Settings.' );
		}

		$missing_cls = 0;
		foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 15 ) ) as $rp ) {
			if ( preg_match_all( '/<img\b[^>]*>/i', $rp->post_content, $m ) ) {
				foreach ( $m[0] as $tag ) {
					if ( false === stripos( $tag, 'width=' ) || false === stripos( $tag, 'height=' ) ) { ++$missing_cls; }
				}
			}
		}
		$checks[] = array( 'label' => 'Image CLS (width/height)', 'status' => 0 === $missing_cls ? 'pass' : 'warn', 'detail' => 0 === $missing_cls ? 'All images sized' : "{$missing_cls} images missing width/height", 'fix' => $missing_cls ? 'Use Media Library blocks.' : 'None' );

		return $checks;
	}

	public static function output_schema() {
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_schema'] ) && ( is_front_page() || is_home() ) ) {
			echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
		}
		if ( is_singular() ) {
			$faqs = get_post_meta( get_queried_object_id(), '_divio_faq_items', true );
			if ( is_array( $faqs ) && ! empty( $faqs ) ) {
				$ent = array();
				foreach ( $faqs as $f ) {
					if ( ! empty( $f['q'] ) && ! empty( $f['a'] ) ) {
						$ent[] = array( '@type' => 'Question', 'name' => wp_strip_all_tags( $f['q'] ), 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => wp_strip_all_tags( $f['a'] ) ) );
					}
				}
				if ( $ent ) {
					echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $ent ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
				}
			}
		}
	}
}

class Divio_AI_Questions {
	public static function extract( array $rows ): array {
		$q = array();
		$w = array();
		foreach ( $rows as $r ) {
			$k = trim( (string) ( $r['key'] ?? '' ) );
			if ( preg_match( '/^(who|what|when|where|why|how|can|does|do|is|are|should|will|which|best|vs)\b|\?$/i', $k ) ) { $q[] = $r; }
			if ( ( $r['impressions'] ?? 0 ) >= 30 && ( $r['position'] ?? 99 ) >= 4 && ( $r['position'] ?? 99 ) <= 25 && ( $r['ctr'] ?? 0 ) < 5 ) { $w[] = $r; }
		}
		return array( 'questions' => $q, 'quick_wins' => $w );
	}

	public static function discover( string $seed ): array {
		$seed = trim( sanitize_text_field( $seed ) );
		if ( ! $seed ) { return array(); }
		$out = array();
		foreach ( array( '', 'how ', 'what ', 'why ', 'best ', 'vs ', 'can ' ) as $p ) {
			$res = wp_remote_get( 'https://suggestqueries.google.com/complete/search?client=firefox&q=' . rawurlencode( $p . $seed ), array( 'timeout' => 5 ) );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
				foreach ( ( $j[1] ?? array() ) as $sug ) {
					$out[ strtolower( trim( (string) $sug ) ) ] = trim( (string) $sug );
				}
			}
		}
		return array_slice( array_values( $out ), 0, 35 );
	}

	public static function readiness( WP_Post $post ): array {
		$score = 0;
		$notes = array();
		$html  = (string) $post->post_content;
		if ( preg_match( '/<h[23][^>]*>[^<]*(\?|^(how|what|why|when|best|which)\b)/im', $html ) ) { $score += 25; } else { $notes[] = 'Add question-phrased H2/H3 headings.'; }
		$concise = false;
		if ( preg_match_all( '/<p[^>]*>(.*?)<\/p>/is', $html, $pm ) ) {
			foreach ( $pm[1] as $pt ) {
				$wc = str_word_count( wp_strip_all_tags( $pt ) );
				if ( $wc >= 28 && $wc <= 75 ) { $concise = true; break; }
			}
		}
		if ( $concise ) { $score += 25; } else { $notes[] = 'Add a 35-65 word direct answer paragraph under your main heading.'; }
		if ( preg_match( '/<(ul|ol|table)\b/i', $html ) ) { $score += 20; } else { $notes[] = 'Include bullet lists or tables for AI extraction.'; }
		$faqs = get_post_meta( $post->ID, '_divio_faq_items', true );
		if ( ( is_array( $faqs ) && $faqs ) || false !== strpos( $html, 'application/ld+json' ) ) { $score += 15; } else { $notes[] = 'Attach FAQPage schema.'; }
		if ( floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS ) <= 180 ) { $score += 15; } else { $notes[] = 'Refresh post within 180 days.'; }
		return array( 'score' => min( 100, $score ), 'notes' => $notes );
	}

	public static function create_draft( string $q, string $ans = '' ): int {
		$title = ucfirst( rtrim( sanitize_text_field( $q ), '?' ) ) . '?';
		$body  = "<!-- wp:heading -->\n<h2>" . esc_html( $title ) . "</h2>\n<!-- /wp:heading -->\n<!-- wp:paragraph -->\n<p><strong>Direct Answer:</strong> " . ( $ans ? wp_kses_post( $ans ) : 'Write a concise 40-60 word answer here.' ) . "</p>\n<!-- /wp:paragraph -->\n";
		$pid   = wp_insert_post( array( 'post_title' => $title, 'post_content' => $body, 'post_status' => 'draft', 'post_type' => 'post' ) );
		return is_wp_error( $pid ) ? 0 : (int) $pid;
	}

	public static function attach_faq( int $pid, string $q, string $a, bool $append = true ) {
		$p = get_post( $pid );
		if ( ! $p ) { return; }
		$faqs   = get_post_meta( $pid, '_divio_faq_items', true );
		$faqs   = is_array( $faqs ) ? $faqs : array();
		$faqs[] = array( 'q' => sanitize_text_field( $q ), 'a' => wp_strip_all_tags( wp_kses_post( $a ) ) );
		update_post_meta( $pid, '_divio_faq_items', $faqs );
		if ( $append ) {
			$blk = "\n<!-- wp:heading {\"level\":3} -->\n<h3>" . esc_html( $q ) . "</h3>\n<!-- /wp:heading -->\n<!-- wp:paragraph -->\n<p>" . wp_kses_post( $a ) . "</p>\n<!-- /wp:paragraph -->\n";
			wp_update_post( array( 'ID' => $pid, 'post_content' => $p->post_content . $blk ) );
		}
	}
}

class Divio_Gemini {
	public static function is_configured(): bool {
		$s = get_option( 'divio_seo_settings', array() );
		return ! empty( $s['gemini_api_key'] ) || ! empty( $s['saas_proxy_url'] );
	}

	public static function generate_answer( string $question ): array {
		$s     = get_option( 'divio_seo_settings', array() );
		$key   = trim( (string) ( $s['gemini_api_key'] ?? '' ) );
		$proxy = trim( (string) ( $s['saas_proxy_url'] ?? '' ) );
		$model = sanitize_text_field( $s['gemini_model'] ?? 'gemini-3.8-flash' );
		if ( ! $key && ! $proxy ) { return array( 'error' => 'Add your free Google AI Studio API Key in Settings first.' ); }

		$sc_ctx = '';
		if ( Divio_Site_Kit::is_active() ) {
			$sc = Divio_Site_Kit::sc_data( 'query', 28, 15 );
			if ( ! empty( $sc['rows'] ) ) {
				$sc_ctx = 'Site Search Console queries: ' . implode( ', ', array_column( array_slice( $sc['rows'], 0, 10 ), 'key' ) );
			}
		}

		$sys = 'You are an SEO & AI-Citation specialist for "' . get_bloginfo( 'name' ) . '". Follow Google Spam Policies (no fluff, no stuffing, no invented stats). Return ONLY JSON with keys: "direct_answer" (40-65 words), "bullet_points" (array of 3-5 steps/facts), "faq_question", "faq_answer" (35-55 words).';
		$usr = "Question: {$question}\n" . ( ! empty( $s['brand_voice'] ) ? 'Brand Context: ' . $s['brand_voice'] . "\n" : '' ) . $sc_ctx;

		$url = $proxy ?: 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
		$hdr = array( 'Content-Type' => 'application/json' );
		$hdr[ $proxy ? 'Authorization' : 'x-goog-api-key' ] = $proxy ? 'Bearer ' . $key : $key;

		$res = wp_remote_post( $url, array(
			'timeout' => 30,
			'headers' => $hdr,
			'body'    => wp_json_encode( array(
				'system_instruction' => array( 'parts' => array( array( 'text' => $sys ) ) ),
				'contents'           => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $usr ) ) ) ),
				'generationConfig'   => array( 'temperature' => 0.35, 'responseMimeType' => 'application/json' ),
			) ),
		) );
		if ( is_wp_error( $res ) ) { return array( 'error' => $res->get_error_message() ); }
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( wp_remote_retrieve_response_code( $res ) >= 400 || empty( $body['candidates'][0]['content']['parts'][0]['text'] ) ) {
			return array( 'error' => $body['error']['message'] ?? 'Gemini request failed.' );
		}
		$data = json_decode( trim( (string) $body['candidates'][0]['content']['parts'][0]['text'] ), true );
		return is_array( $data ) ? array( 'error' => '', 'data' => $data ) : array( 'error' => 'Invalid JSON from Gemini.' );
	}
}

class Divio_Auditors {
	public static function run_site( int $limit = 50 ): int {
		$posts = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => $limit, 'orderby' => 'modified', 'order' => 'DESC' ) );
		if ( ! $posts ) { return 0; }
		$shingles = array();
		foreach ( $posts as $p ) {
			$w = str_word_count( strtolower( wp_strip_all_tags( $p->post_content ) ), 1 );
			$s = array();
			for ( $i = 0, $n = min( count( $w ) - 2, 350 ); $i < $n; $i++ ) {
				$s[ $w[ $i ] . ' ' . $w[ $i + 1 ] . ' ' . $w[ $i + 2 ] ] = true;
			}
			$shingles[ $p->ID ] = $s;
		}
		$set = get_option( 'divio_seo_settings', array() );
		foreach ( $posts as $p ) {
			$sp = self::spam_post( $p, $shingles, $set );
			$cn = self::content_post( $p );
			$ai = Divio_AI_Questions::readiness( $p );
			Divio_DB::save_audit( (int) $p->ID, $sp['risk'], $cn['score'], $ai['score'], $sp['flags'], $cn['flags'], array_unique( array_merge( $sp['recs'], $cn['recs'], $ai['notes'] ) ) );
		}
		update_option( 'divio_last_audit_time', current_time( 'mysql' ) );
		return count( $posts );
	}

	public static function spam_post( WP_Post $post, array $shingles, array $set ): array {
		$risk  = 0;
		$flags = array();
		$recs  = array();
		$html  = (string) $post->post_content;
		$txt   = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) );
		$wc    = str_word_count( $txt );

		$thin = ! empty( $set['thin_word_limit'] ) ? absint( $set['thin_word_limit'] ) : 250;
		if ( $wc < $thin ) { $risk += 25; $flags[] = "Thin/Scaled Content ({$wc} words)"; $recs[] = 'Expand with original value or Set Noindex.'; }

		$my = $shingles[ $post->ID ] ?? array();
		if ( count( $my ) > 20 ) {
			$max = 0.0;
			$mid = 0;
			foreach ( $shingles as $oid => $os ) {
				if ( (int) $oid === (int) $post->ID || count( $os ) < 20 ) { continue; }
				$in  = count( array_intersect_key( $my, $os ) );
				$un  = count( $my ) + count( $os ) - $in;
				$sim = $un > 0 ? $in / $un : 0;
				if ( $sim > $max ) { $max = $sim; $mid = (int) $oid; }
			}
			if ( $max >= 0.65 ) { $risk += 40; $flags[] = 'Doorway/Scaled Overlap (' . round( $max * 100 ) . "% like #{$mid})"; $recs[] = "Merge or rewrite against #{$mid}."; }
		}

		if ( $wc >= 40 ) {
			$stop = array( 'the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'have', 'are', 'you', 'not', 'but', 'was', 'can', 'will', 'all', 'has', 'our' );
			foreach ( array_count_values( str_word_count( strtolower( $txt ), 1 ) ) as $tk => $c ) {
				if ( strlen( $tk ) >= 4 && ! in_array( $tk, $stop, true ) && $c >= 8 && ( $c / $wc ) * 100 > 3.8 ) {
					$risk += 20; $flags[] = "Keyword Stuffing Risk ({$tk})"; $recs[] = "Reduce repetition of {$tk}."; break;
				}
			}
		}

		if ( preg_match( '/([A-Z][a-zA-Z]+,\s*){5,}[A-Z][a-zA-Z]+/', $txt ) ) { $risk += 20; $flags[] = 'City/Keyword comma list spam'; }
		if ( preg_match( '/(display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b|font-size\s*:\s*0)/i', $html ) ) { $risk += 35; $flags[] = 'Hidden CSS text detected'; $recs[] = 'Remove hidden CSS immediately.'; }

		$pats = array_filter( array_map( 'trim', explode( ',', strtolower( $set['affiliate_patterns'] ?? '/go/,/out/,/ref/,?aff=,amzn.to,bit.ly' ) ) ) );
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$ext  = 0;
		$unm  = 0;
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument();
			libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html );
			libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$h  = trim( $a->getAttribute( 'href' ) );
				$lh = wp_parse_url( $h, PHP_URL_HOST );
				if ( $lh && $lh !== $host ) {
					++$ext;
					$rel = strtolower( $a->getAttribute( 'rel' ) );
					foreach ( $pats as $pt ) {
						if ( false !== strpos( strtolower( $h ), $pt ) && false === strpos( $rel, 'sponsored' ) && false === strpos( $rel, 'nofollow' ) ) { ++$unm; break; }
					}
				}
			}
		}
		if ( $unm > 0 ) { $risk += 25; $flags[] = "{$unm} affiliate link(s) missing rel=sponsored"; $recs[] = 'Enable Auto-Sponsored in Settings.'; }
		if ( $ext > 15 && $wc < 600 ) { $risk += 20; $flags[] = "Excessive outbound links ({$ext})"; }
		if ( preg_match( '#/(sponsored|partner|advertorial|guest|promo|casino|betting)/#i', (string) get_permalink( $post->ID ) ) && $ext >= 3 ) { $risk += 30; $flags[] = 'Site Reputation Abuse Risk subfolder'; }

		return array( 'risk' => min( 100, $risk ), 'flags' => $flags, 'recs' => $recs );
	}

	public static function content_post( WP_Post $post ): array {
		$score = 100;
		$flags = array();
		$recs  = array();
		$html  = (string) $post->post_content;
		$wc    = str_word_count( wp_strip_all_tags( $html ) );
		$days  = (int) floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS );

		if ( $days > 365 ) { $score -= 20; $flags[] = "Stale ({$days}d old)"; $recs[] = 'Refresh content & stats.'; }
		elseif ( $days > 180 ) { $score -= 10; $flags[] = "Aging ({$days}d old)"; }
		if ( $wc < 300 ) { $score -= 25; $flags[] = "Low words ({$wc})"; }
		elseif ( $wc < 600 ) { $score -= 10; $flags[] = "Moderate words ({$wc})"; }
		if ( ! preg_match( '/<h2\b/i', $html ) && $wc > 300 ) { $score -= 10; $flags[] = 'Missing H2 headings'; }

		$miss_alt = 0;
		$int_cnt  = 0;
		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument();
			libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html );
			libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'img' ) as $img ) { if ( '' === trim( $img->getAttribute( 'alt' ) ) ) { ++$miss_alt; } }
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$h = $a->getAttribute( 'href' );
				$lh = wp_parse_url( $h, PHP_URL_HOST );
				if ( ( ! $lh && 0 === strpos( $h, '/' ) ) || $lh === $host ) { ++$int_cnt; }
			}
		}
		if ( $miss_alt ) { $score -= min( 15, $miss_alt * 5 ); $flags[] = "{$miss_alt} img missing ALT"; }
		if ( 0 === $int_cnt ) { $score -= 10; $flags[] = 'Zero internal links'; $recs[] = 'Add 2-4 internal links.'; }
		return array( 'score' => max( 0, $score ), 'flags' => $flags, 'recs' => $recs );
	}

	public static function enforce_sponsored_links( string $content, string $pats_csv ): string {
		$pats = array_filter( array_map( 'trim', explode( ',', strtolower( $pats_csv ) ) ) );
		if ( ! $pats || ! class_exists( 'DOMDocument' ) ) { return $content; }
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$dom  = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8"><div id="divio-w">' . $content . '</div>' );
		libxml_clear_errors();
		$chg = false;
		foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
			$h  = $a->getAttribute( 'href' );
			$lh = wp_parse_url( $h, PHP_URL_HOST );
			if ( ! $lh || $lh === $host ) { continue; }
			foreach ( $pats as $p ) {
				if ( false !== strpos( strtolower( $h ), $p ) ) {
					$rel = array_unique( array_merge( preg_split( '/\s+/', strtolower( trim( $a->getAttribute( 'rel' ) ) ), -1, PREG_SPLIT_NO_EMPTY ), array( 'sponsored', 'nofollow', 'noopener' ) ) );
					$a->setAttribute( 'rel', implode( ' ', $rel ) );
					$chg = true;
					break;
				}
			}
		}
		if ( ! $chg ) { return $content; }
		$out = '';
		foreach ( $dom->getElementById( 'divio-w' )->childNodes as $c ) { $out .= $dom->saveHTML( $c ); }
		return $out;
	}

	public static function emd_profile(): array {
		$s    = get_option( 'divio_seo_settings', array() );
		$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( ! empty( $s['target_domain'] ) ? $s['target_domain'] : home_url(), PHP_URL_HOST ) ) );
		$sld  = explode( '.', $host )[0] ?? $host;
		$hyp  = substr_count( $sld, '-' );
		$risk = $hyp >= 2 ? 'High' : ( ( 1 === $hyp || strlen( $sld ) > 18 ) ? 'Medium' : 'Low' );
		$sig  = array();
		if ( $hyp >= 2 ) { $sig[] = "{$hyp} hyphens in domain (strong EMD footprint)."; }
		$dw = array_filter( preg_split( '/[-_]/', $sld ), function ( $w ) { return strlen( $w ) >= 4; } );
		if ( count( $dw ) >= 2 ) { $sig[] = 'Multi-keyword domain (' . implode( ', ', $dw ) . '): keep anchors 60%+ branded.'; if ( 'Low' === $risk ) { $risk = 'Medium'; } }
		if ( ! $sig ) { $sig[] = 'Domain looks clean/brandable.'; }
		$auth = count( get_users( array( 'role__in' => array( 'contributor', 'author' ), 'fields' => array( 'ID' ) ) ) );
		return array(
			'host'     => $host,
			'risk'     => $risk,
			'signals'  => $sig,
			'parasite' => array(
				"{$auth} Contributor/Author accounts on site (keep editorial oversight strict).",
				'Site Reputation Abuse: Manual actions hit outside EEA; inside EEA Google isolates sections to rank on their own.',
				'Expired Domain Policy: Keep 100% topical coherence with prior site history.',
			),
		);
	}
}

class Divio_Link_Monitor {
	public static function check_one( object $link ) {
		$res = wp_remote_get( $link->source_url, array( 'timeout' => 12, 'user-agent' => 'Mozilla/5.0 (compatible; SEODivio/1.2; +' . home_url() . ')' ) );
		if ( is_wp_error( $res ) ) {
			Divio_DB::update_link_check( (int) $link->id, 0, 0, 'error', $res->get_error_message() );
			return;
		}
		$code  = (int) wp_remote_retrieve_response_code( $res );
		$body  = (string) wp_remote_retrieve_body( $res );
		$tnorm = untrailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', $link->target_url ) ) );
		$found = 0;
		$rtype = 'none';
		$anc   = '';
		if ( $code >= 200 && $code < 400 && $body && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument();
			libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $body );
			libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$hn = untrailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', trim( $a->getAttribute( 'href' ) ) ) ) );
				if ( $tnorm && false !== strpos( $hn, $tnorm ) ) {
					$found = 1;
					$rel   = strtolower( $a->getAttribute( 'rel' ) );
					$anc   = trim( preg_replace( '/\s+/', ' ', $a->textContent ) );
					$rtype = false !== strpos( $rel, 'sponsored' ) ? 'sponsored' : ( false !== strpos( $rel, 'ugc' ) ? 'ugc' : ( false !== strpos( $rel, 'nofollow' ) ? 'nofollow' : 'dofollow' ) );
					break;
				}
			}
		}
		Divio_DB::update_link_check( (int) $link->id, $code, $found, $rtype, $anc );
	}

	public static function check_batch( int $limit = 10 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Divio_DB::table_links() . ' ORDER BY last_checked IS NOT NULL ASC, last_checked ASC LIMIT %d', $limit ) );
		foreach ( $rows as $r ) { self::check_one( $r ); }
	}
}

class Divio_Cron {
	public static function init() {
		add_action( 'divio_daily_link_check', function () { Divio_Link_Monitor::check_batch( 15 ); } );
		add_action( 'divio_weekly_spam_audit', function () { Divio_Auditors::run_site( 50 ); } );
	}
	public static function schedule() {
		if ( ! wp_next_scheduled( 'divio_daily_link_check' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'divio_daily_link_check' ); }
		if ( ! wp_next_scheduled( 'divio_weekly_spam_audit' ) ) { wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'divio_weekly_spam_audit' ); }
	}
	public static function unschedule() {
		wp_clear_scheduled_hook( 'divio_daily_link_check' );
		wp_clear_scheduled_hook( 'divio_weekly_spam_audit' );
	}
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
		$s   = get_option( 'divio_seo_settings', array() );
		$url = trim( (string) ( $s['update_manifest_url'] ?? '' ) );
		if ( ! $url ) { return false; }
		$c = get_transient( self::CK );
		if ( false !== $c ) { return $c; }
		$res = wp_remote_get( $url, array( 'timeout' => 10, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { return false; }
		$d = json_decode( (string) wp_remote_retrieve_body( $res ) );
		if ( ! is_object( $d ) || empty( $d->version ) || empty( $d->download_url ) ) { return false; }
		set_transient( self::CK, $d, 6 * HOUR_IN_SECONDS );
		return $d;
	}
	public static function check( $tr ) {
		if ( empty( $tr->checked ) ) { return $tr; }
		$r = self::fetch();
		if ( $r && version_compare( DIVIO_SEO_VERSION, $r->version, '<' ) ) {
			$tr->response[ DIVIO_SEO_BASENAME ] = (object) array( 'id' => DIVIO_SEO_BASENAME, 'slug' => 'seo-starter-divio', 'plugin' => DIVIO_SEO_BASENAME, 'new_version' => sanitize_text_field( $r->version ), 'package' => esc_url_raw( $r->download_url ), 'tested' => sanitize_text_field( $r->tested ?? '6.7' ) );
		}
		return $tr;
	}
	public static function info( $res, $act, $args ) {
		if ( 'plugin_information' !== $act || 'seo-starter-divio' !== ( $args->slug ?? '' ) ) { return $res; }
		$r = self::fetch();
		return $r ? (object) array( 'name' => 'SEO Starter Divio', 'slug' => 'seo-starter-divio', 'version' => sanitize_text_field( $r->version ), 'download_link' => esc_url_raw( $r->download_url ), 'sections' => array( 'changelog' => wp_kses_post( $r->changelog ?? '' ) ) ) : $res;
	}
}

class Divio_Admin {
	public static function init() {
		add_action( 'admin_menu', function () {
			add_menu_page( 'SEO Starter Divio', 'SEO Starter Divio', 'manage_options', 'seo-starter-divio', array( __CLASS__, 'render' ), 'dashicons-shield-alt', 58 );
		} );
		add_action( 'admin_init', array( __CLASS__, 'actions' ) );
	}

	private static function go( string $tab, array $extra = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'seo-starter-divio', 'tab' => $tab ), $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function actions() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }

		if ( isset( $_POST['divio_export_zip'] ) ) {
			check_admin_referer( 'divio_export_zip_action' );
			if ( class_exists( 'ZipArchive' ) ) {
				$tmp = wp_tempnam( 'seo-starter-divio.zip' );
				$zip = new ZipArchive();
				if ( true === $zip->open( $tmp, ZipArchive::OVERWRITE ) ) {
					$zip->addFile( DIVIO_SEO_FILE, 'seo-starter-divio/seo-starter-divio.php' );
					$zip->close();
					header( 'Content-Type: application/zip' );
					header( 'Content-Disposition: attachment; filename="seo-starter-divio-' . DIVIO_SEO_VERSION . '.zip"' );
					header( 'Content-Length: ' . filesize( $tmp ) );
					readfile( $tmp );
					@unlink( $tmp );
					exit;
				}
			}
			set_transient( 'divio_notice', array( 'error', 'PHP ZipArchive extension is not enabled on this server.' ), 30 );
			self::go( 'settings' );
		}

		if ( isset( $_POST['divio_run_audit'] ) ) {
			check_admin_referer( 'divio_audit' );
			Divio_Auditors::run_site( 50 );
			self::go( 'spam-audit' );
		}
		if ( isset( $_POST['divio_refresh_sk'] ) ) {
			check_admin_referer( 'divio_sk' );
			Divio_Site_Kit::clear_cache();
			self::go( 'site-kit' );
		}
		if ( isset( $_POST['divio_gemini_draft'] ) ) {
			check_admin_referer( 'divio_gem' );
			$q = sanitize_text_field( wp_unslash( $_POST['gemini_question'] ?? '' ) );
			$g = Divio_Gemini::generate_answer( $q );
			if ( ! empty( $g['error'] ) ) {
				set_transient( 'divio_notice', array( 'error', $g['error'] ), 60 );
			} else {
				$d   = $g['data'];
				$bul = ! empty( $d['bullet_points'] ) && is_array( $d['bullet_points'] ) ? '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $d['bullet_points'] ) ) . '</li></ul>' : '';
				$pid = Divio_AI_Questions::create_draft( $q, ( $d['direct_answer'] ?? '' ) . $bul );
				if ( $pid && ! empty( $d['faq_question'] ) && ! empty( $d['faq_answer'] ) ) {
					Divio_AI_Questions::attach_faq( $pid, (string) $d['faq_question'], (string) $d['faq_answer'], false );
				}
				set_transient( 'divio_notice', array( 'success', "Gemini created AI-Citable Draft #{$pid} with FAQPage schema!" ), 60 );
			}
			self::go( 'ai-citations' );
		}
		if ( isset( $_POST['divio_attach_faq'] ) ) {
			check_admin_referer( 'divio_faq' );
			Divio_AI_Questions::attach_faq( absint( $_POST['target_post_id'] ?? 0 ), sanitize_text_field( wp_unslash( $_POST['faq_question'] ?? '' ) ), wp_kses_post( wp_unslash( $_POST['faq_answer'] ?? '' ) ), isset( $_POST['append_body'] ) );
			set_transient( 'divio_notice', array( 'success', 'FAQ + JSON-LD Schema attached.' ), 60 );
			self::go( 'ai-citations' );
		}
		if ( isset( $_GET['divio_noindex'], $_GET['pid'] ) ) {
			$pid = absint( $_GET['pid'] );
			check_admin_referer( 'divio_ni_' . $pid );
			update_post_meta( $pid, '_divio_noindex', '1' === get_post_meta( $pid, '_divio_noindex', true ) ? '0' : '1' );
			self::go( 'spam-audit' );
		}
		if ( isset( $_POST['divio_add_links'] ) ) {
			check_admin_referer( 'divio_links' );
			$t = esc_url_raw( wp_unslash( $_POST['target_url'] ?? home_url() ) );
			$y = sanitize_key( $_POST['link_type'] ?? 'guest_post' );
			foreach ( array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['source_urls'] ?? '' ) ) ) ) ) as $u ) {
				if ( filter_var( $u, FILTER_VALIDATE_URL ) ) { Divio_DB::insert_link( $u, $t, $y ); }
			}
			self::go( 'link-monitor' );
		}
		if ( isset( $_GET['divio_check_link'], $_GET['lid'] ) ) {
			$id = absint( $_GET['lid'] );
			check_admin_referer( 'divio_cl_' . $id );
			$r = Divio_DB::get_link( $id );
			if ( $r ) { Divio_Link_Monitor::check_one( $r ); }
			self::go( 'link-monitor' );
		}
		if ( isset( $_POST['divio_check_batch'] ) ) {
			check_admin_referer( 'divio_cb' );
			Divio_Link_Monitor::check_batch( 10 );
			self::go( 'link-monitor' );
		}
		if ( isset( $_GET['divio_del_link'], $_GET['lid'] ) ) {
			$id = absint( $_GET['lid'] );
			check_admin_referer( 'divio_dl_' . $id );
			Divio_DB::delete_link( $id );
			self::go( 'link-monitor' );
		}
		if ( isset( $_POST['divio_save_settings'] ) ) {
			check_admin_referer( 'divio_set' );
			update_option( 'divio_seo_settings', array(
				'auto_sponsored'      => isset( $_POST['auto_sponsored'] ) ? 1 : 0,
				'auto_noindex_thin'   => isset( $_POST['auto_noindex_thin'] ) ? 1 : 0,
				'auto_schema'         => isset( $_POST['auto_schema'] ) ? 1 : 0,
				'thin_word_limit'     => max( 50, absint( $_POST['thin_word_limit'] ?? 250 ) ),
				'affiliate_patterns'  => sanitize_text_field( wp_unslash( $_POST['affiliate_patterns'] ?? '' ) ),
				'target_domain'       => esc_url_raw( wp_unslash( $_POST['target_domain'] ?? '' ) ),
				'gemini_api_key'      => sanitize_text_field( wp_unslash( $_POST['gemini_api_key'] ?? '' ) ),
				'gemini_model'        => sanitize_text_field( wp_unslash( $_POST['gemini_model'] ?? 'gemini-3.8-flash' ) ),
				'brand_voice'         => sanitize_textarea_field( wp_unslash( $_POST['brand_voice'] ?? '' ) ),
				'saas_proxy_url'      => esc_url_raw( wp_unslash( $_POST['saas_proxy_url'] ?? '' ) ),
				'update_manifest_url' => esc_url_raw( wp_unslash( $_POST['update_manifest_url'] ?? '' ) ),
			) );
			Divio_Updater::clear_cache();
			set_transient( 'divio_notice', array( 'success', 'Settings saved.' ), 30 );
			self::go( 'settings' );
		}
	}

	private static function pill( string $txt, string $cls ): string {
		return '<span class="divio-pill ' . esc_attr( $cls ) . '">' . esc_html( $txt ) . '</span>';
	}

	public static function render() {
		$tab  = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$tabs = array(
			'dashboard'     => 'Dashboard',
			'site-kit'      => 'Site Kit',
			'technical-seo' => 'Technical SEO',
			'ai-citations'  => 'Questions & AI',
			'spam-audit'    => 'Spam Audit',
			'content-audit' => 'Content',
			'link-monitor'  => 'Backlinks',
			'emd-parasite'  => 'EMD & Parasite',
			'settings'      => 'Settings & Export',
		);
		$not = get_transient( 'divio_notice' );
		if ( $not ) { delete_transient( 'divio_notice' ); }
		?>
		<style>
			.divio-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin:16px 0}
			.divio-card,.divio-box{background:#fff;border:1px solid #dcdcde;padding:16px;border-radius:4px;margin-bottom:16px}
			.divio-card{border-left:4px solid #2271b1}.divio-warn{border-left-color:#d63638}.divio-ok{border-left-color:#00a32a}
			.divio-num{font-size:24px;font-weight:700;margin:4px 0}
			.divio-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;color:#fff}
			.pill-red{background:#d63638}.pill-yellow{background:#dba617;color:#1d2327}.pill-green{background:#00a32a}
			.divio-list{margin:0;padding-left:16px}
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
				if ( 'site-kit' === $tab ) {
					$st = Divio_Site_Kit::status();
					echo '<div class="divio-box"><h2>Google Site Kit</h2><p>' . esc_html( $st['msg'] ) . '</p>';
					if ( $st['sc'] || $st['ga'] ) {
						echo '<form method="post">'; wp_nonce_field( 'divio_sk' ); echo '<button name="divio_refresh_sk" class="button">Refresh Stats</button></form>';
					}
					echo '</div>';
					if ( $st['sc'] ) {
						$sc = Divio_Site_Kit::sc_data( 'query', 28, 30 );
						echo '<div class="divio-box"><h3>Search Console Top Queries</h3><table class="widefat striped"><thead><tr><th>Query</th><th>Clicks</th><th>Impr</th><th>CTR</th><th>Pos</th></tr></thead><tbody>';
						foreach ( $sc['rows'] ?? array() as $r ) { echo '<tr><td>' . esc_html( $r['key'] ) . '</td><td>' . esc_html( $r['clicks'] ) . '</td><td>' . esc_html( $r['impressions'] ) . '</td><td>' . esc_html( $r['ctr'] ) . '%</td><td>' . esc_html( $r['position'] ) . '</td></tr>'; }
						echo '</tbody></table></div>';
					}
					if ( $st['ga'] ) {
						$ga = Divio_Site_Kit::ga_channels( 28 );
						echo '<div class="divio-box"><h3>GA4 Traffic Channels</h3><table class="widefat striped"><thead><tr><th>Channel</th><th>Sessions</th><th>Users</th><th>Views</th></tr></thead><tbody>';
						foreach ( $ga['rows'] ?? array() as $r ) { echo '<tr><td>' . esc_html( $r['channel'] ) . '</td><td>' . esc_html( $r['sessions'] ) . '</td><td>' . esc_html( $r['users'] ) . '</td><td>' . esc_html( $r['views'] ) . '</td></tr>'; }
						echo '</tbody></table></div>';
					}
				} elseif ( 'technical-seo' === $tab ) {
					echo '<div class="divio-box"><h2>Technical SEO Diagnostics</h2><table class="widefat striped"><thead><tr><th>Check</th><th>Status</th><th>Detail</th><th>Fix</th></tr></thead><tbody>';
					foreach ( Divio_Technical_SEO::run() as $c ) {
						$cls = 'pass' === $c['status'] ? 'pill-green' : ( 'warn' === $c['status'] ? 'pill-yellow' : 'pill-red' );
						echo '<tr><td><strong>' . esc_html( $c['label'] ) . '</strong></td><td>' . self::pill( strtoupper( $c['status'] ), $cls ) . '</td><td>' . esc_html( $c['detail'] ) . '</td><td>' . esc_html( $c['fix'] ) . '</td></tr>';
					}
					echo '</tbody></table></div>';
				} elseif ( 'ai-citations' === $tab ) {
					$seed = sanitize_text_field( wp_unslash( $_GET['seed'] ?? '' ) );
					$disc = $seed ? Divio_AI_Questions::discover( $seed ) : array();
					$ext  = Divio_AI_Questions::extract( Divio_Site_Kit::sc_data( 'query', 28, 80 )['rows'] ?? array() );
					echo '<div class="divio-box"><h2>Question Finder</h2><form method="get"><input type="hidden" name="page" value="seo-starter-divio"><input type="hidden" name="tab" value="ai-citations"><input type="text" name="seed" class="regular-text" value="' . esc_attr( $seed ) . '" placeholder="Seed keyword..."><button class="button button-primary">Find Questions</button></form>';
					if ( $disc ) { echo '<ul class="divio-list" style="margin-top:10px"><li>' . implode( '</li><li>', array_map( 'esc_html', $disc ) ) . '</li></ul>'; }
					echo '</div><div class="divio-box"><h2>Generate AI-Citable Answer Draft (Gemini)</h2><form method="post">'; wp_nonce_field( 'divio_gem' );
					echo '<input type="text" name="gemini_question" class="large-text" placeholder="Question to answer..." required><p><button name="divio_gemini_draft" class="button button-primary">Generate Answer + FAQ Schema Draft</button></p></form></div>';
					if ( ! empty( $ext['questions'] ) || ! empty( $ext['quick_wins'] ) ) {
						echo '<div class="divio-box"><h3>Search Console Questions &amp; Quick Wins</h3><table class="widefat striped"><thead><tr><th>Query</th><th>Impr</th><th>Pos</th></tr></thead><tbody>';
						foreach ( array_slice( array_merge( $ext['questions'], $ext['quick_wins'] ), 0, 20 ) as $q ) { echo '<tr><td>' . esc_html( $q['key'] ) . '</td><td>' . esc_html( $q['impressions'] ) . '</td><td>' . esc_html( $q['position'] ) . '</td></tr>'; }
						echo '</tbody></table></div>';
					}
					$plist = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 50 ) );
					echo '<div class="divio-box"><h3>Attach FAQPage Schema to Post</h3><form method="post">'; wp_nonce_field( 'divio_faq' );
					echo '<p><select name="target_post_id">';
					foreach ( $plist as $p ) { echo '<option value="' . esc_attr( $p->ID ) . '">' . esc_html( $p->post_title ) . '</option>'; }
					echo '</select></p><p><input type="text" name="faq_question" class="large-text" placeholder="Question" required></p><p><textarea name="faq_answer" rows="3" class="large-text" placeholder="Concise 35-65 word answer" required></textarea></p><p><label><input type="checkbox" name="append_body" value="1" checked> Append to post body</label></p><button name="divio_attach_faq" class="button">Attach FAQ</button></form></div>';
				} elseif ( 'spam-audit' === $tab ) {
					echo '<div style="margin-bottom:10px"><form method="post">'; wp_nonce_field( 'divio_audit' ); echo '<button name="divio_run_audit" class="button button-primary">Re-Scan Site</button></form></div>';
					echo '<table class="widefat striped"><thead><tr><th>Post</th><th>Spam Risk</th><th>Flags</th><th>Recommendations</th><th>Action</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits() as $r ) {
						$fl = json_decode( $r->spam_flags, true ) ?: array();
						$rc = json_decode( $r->recommendations, true ) ?: array();
						$ni = '1' === get_post_meta( $r->post_id, '_divio_noindex', true );
						$nu = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_noindex=1&pid=' . $r->post_id ), 'divio_ni_' . $r->post_id );
						$cl = $r->spam_risk_score >= 50 ? 'pill-red' : ( $r->spam_risk_score >= 25 ? 'pill-yellow' : 'pill-green' );
						echo '<tr><td><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></td><td>' . self::pill( $r->spam_risk_score . '/100', $cl ) . '</td><td>' . ( $fl ? '<ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $fl ) ) . '</li></ul>' : 'Clean' ) . '</td><td><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', array_slice( $rc, 0, 3 ) ) ) . '</li></ul></td><td><a href="' . esc_url( $nu ) . '" class="button button-small">' . ( $ni ? 'Noindex ON' : 'Set Noindex' ) . '</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'content-audit' === $tab ) {
					echo '<table class="widefat striped"><thead><tr><th>Post</th><th>Content</th><th>AI Citation</th><th>Flags</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits() as $r ) {
						$fl = json_decode( $r->content_flags, true ) ?: array();
						$c1 = $r->content_score >= 80 ? 'pill-green' : ( $r->content_score >= 55 ? 'pill-yellow' : 'pill-red' );
						$c2 = $r->ai_citation_score >= 70 ? 'pill-green' : ( $r->ai_citation_score >= 40 ? 'pill-yellow' : 'pill-red' );
						echo '<tr><td><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></td><td>' . self::pill( $r->content_score . '/100', $c1 ) . '</td><td>' . self::pill( $r->ai_citation_score . '/100', $c2 ) . '</td><td>' . ( $fl ? '<ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $fl ) ) . '</li></ul>' : 'Strong' ) . '</td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'link-monitor' === $tab ) {
					echo '<div class="divio-box"><h2>Add Backlinks (Web 2.0 / 3.0 / Guest Posts / Parasite)</h2><form method="post">'; wp_nonce_field( 'divio_links' );
					echo '<p><textarea name="source_urls" rows="3" class="large-text" placeholder="One source URL per line"></textarea></p><p><input type="url" name="target_url" class="regular-text" value="' . esc_attr( home_url() ) . '" required> <select name="link_type"><option value="guest_post">Guest Post</option><option value="web20">Web 2.0</option><option value="web30">Web 3.0</option><option value="parasite">Parasite</option></select> <button name="divio_add_links" class="button button-primary">Add Links</button></p></form><form method="post" style="margin-top:8px">'; wp_nonce_field( 'divio_cb' ); echo '<button name="divio_check_batch" class="button">Check Next 10 Links</button></form></div>';
					echo '<table class="widefat striped"><thead><tr><th>Type</th><th>Source</th><th>HTTP</th><th>Live</th><th>Rel</th><th>Anchor</th><th>Actions</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_links() as $l ) {
						$cu = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_check_link=1&lid=' . $l->id ), 'divio_cl_' . $l->id );
						$du = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_del_link=1&lid=' . $l->id ), 'divio_dl_' . $l->id );
						echo '<tr><td>' . esc_html( strtoupper( $l->link_type ) ) . '</td><td><a href="' . esc_url( $l->source_url ) . '" target="_blank">' . esc_html( $l->source_url ) . '</a></td><td>' . esc_html( $l->last_status ?: '-' ) . '</td><td>' . ( $l->last_checked ? self::pill( $l->link_found ? 'LIVE' : 'MISSING', $l->link_found ? 'pill-green' : 'pill-red' ) : 'Pending' ) . '</td><td>' . esc_html( $l->rel_type ?: '-' ) . '</td><td>' . esc_html( $l->anchor_text ?: '-' ) . '</td><td><a href="' . esc_url( $cu ) . '" class="button button-small">Check</a> <a href="' . esc_url( $du ) . '" class="button button-small">Delete</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'emd-parasite' === $tab ) {
					$e = Divio_Auditors::emd_profile();
					echo '<div class="divio-box"><h2>EMD Risk: ' . esc_html( $e['host'] ) . ' (' . esc_html( $e['risk'] ) . ')</h2><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $e['signals'] ) ) . '</li></ul></div>';
					echo '<div class="divio-box"><h2>Parasite &amp; Expired Domain Guard</h2><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $e['parasite'] ) ) . '</li></ul></div>';
				} elseif ( 'settings' === $tab ) {
					$s = get_option( 'divio_seo_settings', array() );
					echo '<div class="divio-box"><h2>Export Installable Plugin ZIP</h2><p>Download this active plugin as a ready-to-install <code>.zip</code> for any other WordPress site.</p><form method="post">'; wp_nonce_field( 'divio_export_zip_action' ); echo '<button name="divio_export_zip" class="button button-secondary">Download seo-starter-divio.zip</button></form></div>';
					echo '<form method="post" class="divio-box">'; wp_nonce_field( 'divio_set' );
					echo '<h2>Settings, Gemini Free API &amp; Self-Updater</h2><table class="form-table">';
					echo '<tr><th>Auto rel="sponsored"</th><td><input type="checkbox" name="auto_sponsored" value="1" ' . checked( ! empty( $s['auto_sponsored'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Noindex Thin</th><td><input type="checkbox" name="auto_noindex_thin" value="1" ' . checked( ! empty( $s['auto_noindex_thin'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Schema JSON-LD</th><td><input type="checkbox" name="auto_schema" value="1" ' . checked( ! empty( $s['auto_schema'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Thin Word Limit</th><td><input type="number" name="thin_word_limit" value="' . esc_attr( $s['thin_word_limit'] ?? 250 ) . '"></td></tr>';
					echo '<tr><th>Affiliate Patterns</th><td><input type="text" name="affiliate_patterns" class="large-text" value="' . esc_attr( $s['affiliate_patterns'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>EMD Domain Override</th><td><input type="url" name="target_domain" class="regular-text" value="' . esc_attr( $s['target_domain'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Gemini API Key (Free)</th><td><input type="password" name="gemini_api_key" class="regular-text" value="' . esc_attr( $s['gemini_api_key'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Gemini Model</th><td><select name="gemini_model"><option value="gemini-3.8-flash" ' . selected( $s['gemini_model'] ?? 'gemini-3.8-flash', 'gemini-3.8-flash', false ) . '>gemini-3.8-flash</option><option value="gemini-4-hydrogen" ' . selected( $s['gemini_model'] ?? '', 'gemini-4-hydrogen', false ) . '>gemini-4-hydrogen</option></select></td></tr>';
					echo '<tr><th>Brand Training Prompt</th><td><textarea name="brand_voice" rows="3" class="large-text">' . esc_textarea( $s['brand_voice'] ?? '' ) . '</textarea></td></tr>';
					echo '<tr><th>SaaS Proxy URL</th><td><input type="url" name="saas_proxy_url" class="large-text" value="' . esc_attr( $s['saas_proxy_url'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Update Manifest JSON URL</th><td><input type="url" name="update_manifest_url" class="large-text" value="' . esc_attr( $s['update_manifest_url'] ?? '' ) . '" placeholder="https://raw.githubusercontent.com/USER/REPO/main/update.json"></td></tr>';
					echo '</table><button name="divio_save_settings" class="button button-primary">Save Settings</button></form>';
				} else {
					$st = Divio_DB::get_summary();
					$sk = Divio_Site_Kit::status();
					echo '<div class="divio-cards">';
					echo '<div class="divio-card"><h3>Audited Posts</h3><p class="divio-num">' . esc_html( $st['audited'] ) . '</p><small>Last: ' . esc_html( get_option( 'divio_last_audit_time', 'Never' ) ) . '</small></div>';
					echo '<div class="divio-card ' . ( $st['high_spam'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>High Spam Risk</h3><p class="divio-num">' . esc_html( $st['high_spam'] ) . '</p><small>Google Spam score &ge; 50</small></div>';
					echo '<div class="divio-card"><h3>Content / AI Avg</h3><p class="divio-num">' . esc_html( $st['avg_content'] ) . ' / ' . esc_html( $st['avg_ai'] ) . '</p><small>Quality &amp; AI Citations</small></div>';
					echo '<div class="divio-card ' . ( $sk['sc'] ? 'divio-ok' : 'divio-warn' ) . '"><h3>Site Kit &amp; Gemini</h3><p class="divio-num">' . ( $sk['sc'] ? 'SC Live' : 'Setup' ) . ' | ' . ( Divio_Gemini::is_configured() ? 'AI Ready' : 'No Key' ) . '</p><small>' . esc_html( $sk['msg'] ) . '</small></div>';
					echo '</div><div class="divio-box"><h2>Run Full SEO, AI &amp; Spam Audit</h2><form method="post">'; wp_nonce_field( 'divio_audit' ); echo '<button name="divio_run_audit" class="button button-primary button-hero">Run Full Site Audit Now</button></form></div>';
				}
				?>
			</div>
		</div>
		<?php
	}
}
