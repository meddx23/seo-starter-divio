<?php
/**
 * Plugin Name: SEO Starter Divio
 * Description: 2026-2027 SEO Audit Engine: Sitemap-Only Crawler, Elementor & Full-Page Paragraph Reader, Step-by-Step Checklists, B&W PDF, Content Decay, Hero LCP, PageSpeed API, Internal Link Finder, IndexNow & AI Bot Log.
 * Version: 1.9.5
 * Author: Divio
 * Text Domain: seo-starter-divio
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIVIO_SEO_VERSION', '1.9.5' );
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
		} else {
			add_action( 'template_redirect', array( __CLASS__, 'handle_virtual_routes' ), 1 );
			add_action( 'template_redirect', array( __CLASS__, 'track_frontend_signals' ) );
		}
		add_action( 'transition_post_status', array( __CLASS__, 'ping_indexnow' ), 10, 3 );
		add_filter( 'wp_robots', array( __CLASS__, 'enforce_noindex' ), 99 );
		add_filter( 'the_content', array( __CLASS__, 'enforce_sponsored' ), 99 );
		add_action( 'wp_head', array( 'Divio_Technical_SEO', 'output_schema' ), 20 );
	}

	public static function activate() {
		Divio_DB::create_tables();
		Divio_DB::purge_non_sitemap_audits();
		update_option( 'divio_db_version', DIVIO_SEO_VERSION );
		Divio_Cron::schedule();
		if ( ! get_option( 'divio_indexnow_key' ) ) { update_option( 'divio_indexnow_key', wp_generate_password( 32, false, false ) ); }
		if ( false === get_option( 'divio_seo_settings' ) ) {
			update_option( 'divio_seo_settings', array(
				'auto_sponsored' => 0, 'auto_noindex_thin' => 0, 'auto_schema' => 1, 'auto_backlink_catch' => 1, 'auto_llms_txt' => 0, 'auto_indexnow' => 1,
				'thin_word_limit' => 250, 'affiliate_patterns' => '/go/,/out/,/ref/,?aff=,amzn.to,bit.ly', 'psi_api_key' => '', 'brand_voice' => '', 'update_manifest_url' => '',
			) );
		}
	}

	public static function deactivate() { Divio_Cron::unschedule(); }
	public static function slen( $s ): int { $s = (string) $s; return function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s ); }
	public static function ssub( $s, int $start, int $len ): string { $s = (string) $s; return function_exists( 'mb_substr' ) ? mb_substr( $s, $start, $len ) : substr( $s, $start, $len ); }
	public static function norm_url( string $u ): string { return untrailingslashit( strtolower( (string) preg_replace( '#^https?://(www\.)?#i', '', trim( $u ) ) ) ); }
	public static function term_names( string $tax, int $num = 8, bool $hide_empty = true ): array {
		$t = get_terms( array( 'taxonomy' => $tax, 'number' => $num, 'orderby' => 'count', 'order' => 'DESC', 'hide_empty' => $hide_empty ) );
		return ( is_array( $t ) && ! is_wp_error( $t ) ) ? wp_list_pluck( $t, 'name' ) : array();
	}
	public static function term_count( string $tax, bool $hide_empty ): int {
		$c = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => $hide_empty, 'fields' => 'count' ) );
		return is_numeric( $c ) ? (int) $c : 0;
	}

	public static function get_indexnow_key(): string {
		$k = (string) get_option( 'divio_indexnow_key', '' );
		if ( ! $k ) { $k = wp_generate_password( 32, false, false ); update_option( 'divio_indexnow_key', $k ); }
		return $k;
	}

	public static function handle_virtual_routes() {
		$path = trim( (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), PHP_URL_PATH ), '/' );
		$key  = self::get_indexnow_key();
		if ( $path === $key . '.txt' ) { header( 'Content-Type: text/plain; charset=utf-8' ); echo esc_html( $key ); exit; }
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_llms_txt'] ) && 'llms.txt' === $path ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo '# ' . get_bloginfo( 'name' ) . "\n\n> " . get_bloginfo( 'description' ) . "\n\n## Key Pages\n";
			foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 25 ) ) as $p ) { echo '- [' . $p->post_title . '](' . get_permalink( $p->ID ) . ")\n"; }
			exit;
		}
	}

	public static function ping_indexnow( $new, $old, $post ) {
		if ( 'publish' !== $new || ! is_object( $post ) || wp_is_post_revision( $post->ID ) ) { return; }
		$s = get_option( 'divio_seo_settings', array() );
		if ( isset( $s['auto_indexnow'] ) && empty( $s['auto_indexnow'] ) ) { return; }
		if ( ! in_array( $post->post_type, Divio_Auditors::public_post_types(), true ) ) { return; }
		$key = self::get_indexnow_key(); $host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		wp_remote_post( 'https://api.indexnow.org/indexnow', array(
			'blocking' => false, 'timeout' => 3, 'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body' => wp_json_encode( array( 'host' => $host, 'key' => $key, 'keyLocation' => home_url( '/' . $key . '.txt' ), 'urlList' => array( get_permalink( $post->ID ) ) ) ),
		) );
	}

	public static function track_frontend_signals() {
		$ua  = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) );
		$ref = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) );
		$cur = home_url( add_query_arg( array() ) );

		$bot_hit = '';
		foreach ( array( 'OAI-SearchBot', 'GPTBot', 'PerplexityBot', 'Claude-SearchBot', 'Googlebot' ) as $b ) {
			if ( false !== strpos( $ua, strtolower( $b ) ) ) { $bot_hit = $b; break; }
		}
		$ai_ref = '';
		if ( $ref ) {
			$rh = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
			foreach ( array( 'chatgpt.com', 'perplexity.ai', 'claude.ai', 'gemini.google.com', 'copilot.microsoft.com' ) as $ar ) {
				if ( false !== strpos( $rh, $ar ) ) { $ai_ref = $ar; break; }
			}
		}
		if ( $bot_hit || $ai_ref ) {
			$log = get_option( 'divio_ai_log', array( 'bots' => array(), 'refs' => array(), 'pages' => array() ) );
			if ( ! is_array( $log ) ) { $log = array( 'bots' => array(), 'refs' => array(), 'pages' => array() ); }
			if ( $bot_hit ) { $log['bots'][ $bot_hit ] = ( $log['bots'][ $bot_hit ] ?? 0 ) + 1; }
			if ( $ai_ref )  { $log['refs'][ $ai_ref ]  = ( $log['refs'][ $ai_ref ] ?? 0 ) + 1; }
			$log['pages'][ $cur ] = ( $log['pages'][ $cur ] ?? 0 ) + 1;
			if ( count( $log['pages'] ) > 35 ) { arsort( $log['pages'] ); $log['pages'] = array_slice( $log['pages'], 0, 35, true ); }
			update_option( 'divio_ai_log', $log, false );
		}

		if ( ! $ref ) { return; }
		$s = get_option( 'divio_seo_settings', array() );
		if ( isset( $s['auto_backlink_catch'] ) && empty( $s['auto_backlink_catch'] ) ) { return; }
		$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) ); $own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( ! $host || $host === $own ) { return; }
		foreach ( array( 'google.', 'bing.com', 'yahoo.com', 'duckduckgo.', 'baidu.', 'yandex.', 't.co', 'l.facebook.', 'l.instagram.' ) as $sk ) {
			if ( false !== strpos( $host, $sk ) ) { return; }
		}
		$q = get_option( 'divio_pending_referrers', array() ); if ( ! is_array( $q ) ) { $q = array(); }
		if ( count( $q ) < 30 && ! isset( $q[ $ref ] ) ) { $q[ $ref ] = $cur; update_option( 'divio_pending_referrers', $q, false ); }
	}

	public static function enforce_noindex( $robots ) {
		if ( ! is_array( $robots ) ) { $robots = array(); }
		if ( ! is_singular() || ! ( $pid = get_queried_object_id() ) ) { return $robots; }
		if ( '1' === get_post_meta( $pid, '_divio_noindex', true ) ) { $robots['noindex'] = true; $robots['follow'] = true; unset( $robots['index'] ); return $robots; }
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_noindex_thin'] ) && ( $p = get_post( $pid ) ) ) {
			$wc = str_word_count( wp_strip_all_tags( $p->post_content ) ); $lm = ! empty( $s['thin_word_limit'] ) ? absint( $s['thin_word_limit'] ) : 250;
			if ( $wc > 0 && $wc < $lm ) { $robots['noindex'] = true; $robots['follow'] = true; unset( $robots['index'] ); }
		}
		return $robots;
	}

	public static function enforce_sponsored( $content ) {
		if ( is_admin() || ! is_string( $content ) || empty( $content ) ) { return $content; }
		$s = get_option( 'divio_seo_settings', array() );
		return ! empty( $s['auto_sponsored'] ) ? Divio_Auditors::enforce_sponsored_links( $content, (string) ( $s['affiliate_patterns'] ?? '' ) ) : $content;
	}
}
add_action( 'plugins_loaded', array( 'Divio_SEO_Plugin', 'init' ) );

class Divio_DB {
	public static function table_links(): string { global $wpdb; return $wpdb->prefix . 'divio_links'; }
	public static function table_audits(): string { global $wpdb; return $wpdb->prefix . 'divio_audits'; }
	public static function maybe_upgrade() {
		if ( DIVIO_SEO_VERSION !== get_option( 'divio_db_version' ) ) {
			self::create_tables();
			self::purge_non_sitemap_audits();
			update_option( 'divio_db_version', DIVIO_SEO_VERSION );
		}
	}
	public static function create_tables() {
		global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cc = $wpdb->get_charset_collate(); $lt = self::table_links(); $at = self::table_audits();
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
			seo_title varchar(255) NOT NULL DEFAULT '',
			meta_desc varchar(320) NOT NULL DEFAULT '',
			incoming_links int(11) NOT NULL DEFAULT 0,
			outgoing_internal int(11) NOT NULL DEFAULT 0,
			spam_flags longtext NOT NULL,
			content_flags longtext NOT NULL,
			paragraph_edits longtext NOT NULL,
			recommendations longtext NOT NULL,
			audited_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY post_id (post_id),
			KEY spam_risk_score (spam_risk_score)
		) {$cc};" );
	}
	public static function purge_non_sitemap_audits( array $sitemap_urls = array() ) {
		global $wpdb; $t = self::table_audits(); $allowed = Divio_Auditors::public_post_types();
		foreach ( ( $wpdb->get_results( "SELECT id, post_id FROM {$t}" ) ?: array() ) as $r ) {
			$p = get_post( (int) $r->post_id );
			$bad = ! $p || 'publish' !== $p->post_status || ! in_array( $p->post_type, $allowed, true ) || Divio_Auditors::is_post_noindex( (int) $r->post_id );
			if ( ! $bad && ! empty( $sitemap_urls ) && empty( $sitemap_urls[ Divio_SEO_Plugin::norm_url( (string) get_permalink( (int) $r->post_id ) ) ] ) ) { $bad = true; }
			if ( $bad ) { $wpdb->delete( $t, array( 'id' => (int) $r->id ), array( '%d' ) ); }
		}
	}
	public static function link_exists( string $src ): bool { global $wpdb; return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_links() . ' WHERE source_url = %s LIMIT 1', esc_url_raw( $src ) ) ); }
	public static function insert_link( string $src, string $tgt, string $type ): int {
		global $wpdb; $src = esc_url_raw( $src ); if ( ! $src || self::link_exists( $src ) ) { return 0; }
		$allowed = array( 'web20', 'web30', 'guest_post', 'parasite', 'other' );
		$wpdb->insert( self::table_links(), array( 'source_url' => $src, 'target_url' => esc_url_raw( $tgt ), 'link_type' => in_array( $type, $allowed, true ) ? $type : 'other', 'created_at' => current_time( 'mysql' ) ), array( '%s', '%s', '%s', '%s' ) );
		return (int) $wpdb->insert_id;
	}
	public static function get_links(): array { global $wpdb; return $wpdb->get_results( 'SELECT * FROM ' . self::table_links() . ' ORDER BY id DESC' ) ?: array(); }
	public static function update_link_check( int $id, int $status, int $found, string $rel, string $anchor ) {
		global $wpdb; $wpdb->update( self::table_links(), array( 'last_status' => $status, 'link_found' => $found, 'rel_type' => sanitize_text_field( $rel ), 'anchor_text' => sanitize_text_field( Divio_SEO_Plugin::ssub( $anchor, 0, 250 ) ), 'last_checked' => current_time( 'mysql' ) ), array( 'id' => $id ), array( '%d', '%d', '%s', '%s', '%s' ), array( '%d' ) );
	}
	public static function save_audit( int $pid, int $spam, int $content, int $ai, string $title, string $desc, int $out_int, array $sf, array $cf, array $pe, array $recs ) {
		global $wpdb;
		$wpdb->replace( self::table_audits(), array(
			'post_id' => $pid, 'spam_risk_score' => max( 0, min( 100, $spam ) ), 'content_score' => max( 0, min( 100, $content ) ),
			'ai_citation_score' => max( 0, min( 100, $ai ) ), 'seo_title' => Divio_SEO_Plugin::ssub( $title, 0, 250 ), 'meta_desc' => Divio_SEO_Plugin::ssub( $desc, 0, 315 ),
			'outgoing_internal' => $out_int, 'spam_flags' => wp_json_encode( $sf ), 'content_flags' => wp_json_encode( $cf ),
			'paragraph_edits' => wp_json_encode( $pe ), 'recommendations' => wp_json_encode( $recs ), 'audited_at' => current_time( 'mysql' ),
		), array( '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ) );
	}
	public static function get_audits( int $limit = 1000, int $pid = 0 ): array {
		global $wpdb; $t = self::table_audits();
		$res = $pid > 0 ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE post_id = %d", $pid ) ) : $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY spam_risk_score DESC, content_score ASC LIMIT %d", $limit ) );
		return is_array( $res ) ? $res : array();
	}
	public static function update_incoming_counts( array $counts ) {
		global $wpdb; $t = self::table_audits(); $wpdb->query( "UPDATE {$t} SET incoming_links = 0" );
		foreach ( $counts as $pid => $cnt ) { $wpdb->update( $t, array( 'incoming_links' => (int) $cnt ), array( 'post_id' => (int) $pid ), array( '%d' ), array( '%d' ) ); }
	}
	public static function get_summary(): array {
		global $wpdb; $a = self::table_audits(); $l = self::table_links();
		$aud = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a}" ); $hs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a} WHERE spam_risk_score >= 50" );
		$ac = round( (float) $wpdb->get_var( "SELECT AVG(content_score) FROM {$a}" ), 1 ); $aa = round( (float) $wpdb->get_var( "SELECT AVG(ai_citation_score) FROM {$a}" ), 1 );
		$orp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$a} WHERE incoming_links = 0" );
		$health = $aud ? max( 0, min( 100, round( ( $ac * 0.55 ) + ( ( 100 - ( $hs / max( 1, $aud ) * 100 ) ) * 0.30 ) + ( $aa * 0.15 ) ) ) ) : 0;
		return array( 'audited' => $aud, 'high_spam' => $hs, 'avg_content' => $ac, 'avg_ai' => $aa, 'orphans' => $orp, 'health' => $health, 'total_links' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l}" ) );
	}
}

class Divio_Site_Kit {
	public static function is_active(): bool { return defined( 'GOOGLESITEKIT_VERSION' ) || class_exists( 'Google\\Site_Kit\\Plugin' ); }
	public static function status(): array {
		if ( ! self::is_active() || ! function_exists( 'rest_do_request' ) ) { return array( 'installed' => false, 'sc' => false, 'ga' => false, 'msg' => 'Google Site Kit not active.' ); }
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
	public static function clear_cache() { delete_transient( 'divio_sk_sc_query' ); delete_transient( 'divio_sk_sc_page' ); delete_transient( 'divio_sk_ga_channels' ); delete_transient( 'divio_sk_decay' ); }
	public static function sc_range( string $dim, string $start, string $end, int $limit = 100 ): array {
		if ( ! self::is_active() || ! function_exists( 'rest_do_request' ) ) { return array( 'error' => 'Site Kit not active.', 'rows' => array() ); }
		$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/search-console/data/searchanalytics' );
		$req->set_query_params( array( 'startDate' => $start, 'endDate' => $end, 'dimensions' => $dim, 'limit' => $limit ) );
		$res = rest_do_request( $req ); if ( $res->is_error() ) { return array( 'error' => $res->as_error()->get_error_message(), 'rows' => array() ); }
		$rows = array();
		foreach ( ( json_decode( wp_json_encode( $res->get_data() ), true ) ?: array() ) as $r ) { $rows[] = array( 'key' => $r['keys'][0] ?? '', 'clicks' => (int) ( $r['clicks'] ?? 0 ), 'impressions' => (int) ( $r['impressions'] ?? 0 ), 'ctr' => round( ( (float) ( $r['ctr'] ?? 0 ) ) * 100, 2 ), 'position' => round( (float) ( $r['position'] ?? 0 ), 1 ) ); }
		return array( 'error' => '', 'rows' => $rows );
	}
	public static function sc_data( string $dim = 'query', int $days = 28, int $limit = 100 ): array {
		$ck = 'divio_sk_sc_' . $dim; if ( is_array( $c = get_transient( $ck ) ) ) { return $c; }
		$out = self::sc_range( $dim, gmdate( 'Y-m-d', strtotime( '-' . ( $days + 2 ) . ' days' ) ), gmdate( 'Y-m-d', strtotime( '-2 days' ) ), $limit );
		set_transient( $ck, $out, 15 * MINUTE_IN_SECONDS ); return $out;
	}
	public static function content_decay(): array {
		if ( is_array( $c = get_transient( 'divio_sk_decay' ) ) ) { return $c; }
		if ( ! self::is_active() ) { return array(); }
		$cur = self::sc_range( 'page', gmdate( 'Y-m-d', strtotime( '-30 days' ) ), gmdate( 'Y-m-d', strtotime( '-2 days' ) ), 200 )['rows'] ?? array();
		$prev = self::sc_range( 'page', gmdate( 'Y-m-d', strtotime( '-59 days' ) ), gmdate( 'Y-m-d', strtotime( '-31 days' ) ), 200 )['rows'] ?? array();
		$cmap = array(); foreach ( $cur as $r ) { $cmap[ $r['key'] ] = $r; }
		$decay = array();
		foreach ( $prev as $p ) {
			$u = $p['key']; $nc = $cmap[ $u ]['clicks'] ?? 0; $np = $cmap[ $u ]['position'] ?? 99;
			$dc = $nc - $p['clicks']; $dp = round( $np - $p['position'], 1 );
			if ( ( $p['clicks'] >= 8 && $dc <= -3 && ( $dc / $p['clicks'] ) <= -0.20 ) || ( $p['impressions'] >= 50 && $dp >= 2.0 ) ) {
				$decay[] = array( 'url' => $u, 'prev_clicks' => $p['clicks'], 'cur_clicks' => $nc, 'click_diff' => $dc, 'pos_shift' => $dp );
			}
		}
		usort( $decay, function ( $a, $b ) { return $a['click_diff'] <=> $b['click_diff']; } );
		$decay = array_slice( $decay, 0, 25 ); set_transient( 'divio_sk_decay', $decay, 30 * MINUTE_IN_SECONDS ); return $decay;
	}
	public static function ga_channels( int $days = 28 ): array {
		if ( is_array( $c = get_transient( 'divio_sk_ga_channels' ) ) ) { return $c; }
		if ( ! self::is_active() || ! function_exists( 'rest_do_request' ) ) { return array( 'error' => 'Site Kit not active.', 'rows' => array() ); }
		$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/analytics-4/data/report' );
		$req->set_query_params( array( 'startDate' => gmdate( 'Y-m-d', strtotime( '-' . $days . ' days' ) ), 'endDate' => gmdate( 'Y-m-d', strtotime( '-1 day' ) ), 'metrics' => array( array( 'name' => 'sessions' ), array( 'name' => 'totalUsers' ), array( 'name' => 'screenPageViews' ) ), 'dimensions' => array( array( 'name' => 'sessionDefaultChannelGroup' ) ) ) );
		$res = rest_do_request( $req ); if ( $res->is_error() ) { return array( 'error' => $res->as_error()->get_error_message(), 'rows' => array() ); }
		$raw = json_decode( wp_json_encode( $res->get_data() ), true ) ?: array(); $rows = array();
		foreach ( $raw['rows'] ?? array() as $r ) { $rows[] = array( 'channel' => $r['dimensionValues'][0]['value'] ?? 'Unknown', 'sessions' => (int) ( $r['metricValues'][0]['value'] ?? 0 ), 'users' => (int) ( $r['metricValues'][1]['value'] ?? 0 ), 'views' => (int) ( $r['metricValues'][2]['value'] ?? 0 ) ); }
		$out = array( 'error' => '', 'rows' => $rows ); set_transient( 'divio_sk_ga_channels', $out, 15 * MINUTE_IN_SECONDS ); return $out;
	}
}

class Divio_Technical_SEO {
	public static function run_psi_mobile(): array {
		$s = get_option( 'divio_seo_settings', array() ); $key = trim( (string) ( $s['psi_api_key'] ?? '' ) );
		$url = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?url=' . rawurlencode( home_url( '/' ) ) . '&strategy=mobile&category=performance' . ( $key ? '&key=' . rawurlencode( $key ) : '' );
		$res = wp_remote_get( $url, array( 'timeout' => 30 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { return array( 'error' => is_wp_error( $res ) ? $res->get_error_message() : 'PageSpeed API rate-limited (add free PSI Key in Settings).' ); }
		$lh = json_decode( (string) wp_remote_retrieve_body( $res ), true )['lighthouseResult'] ?? array();
		$out = array( 'error' => '', 'score' => round( ( (float) ( $lh['categories']['performance']['score'] ?? 0 ) ) * 100 ), 'lcp' => $lh['audits']['largest-contentful-paint']['displayValue'] ?? '-', 'cls' => $lh['audits']['cumulative-layout-shift']['displayValue'] ?? '-', 'tbt' => $lh['audits']['total-blocking-time']['displayValue'] ?? '-', 'checked' => current_time( 'Y-m-d H:i' ) );
		set_transient( 'divio_psi_mobile', $out, 12 * HOUR_IN_SECONDS ); return $out;
	}

	public static function run(): array {
		$checks = array();
		$pub = ( '1' === (string) get_option( 'blog_public' ) );
		$checks[] = array( 'sev' => $pub ? 'PASS' : 'CRITICAL', 'label' => '1. Search Engine Visibility', 'detail' => $pub ? 'Allowed' : 'Blocked in Settings -> Reading!', 'how' => $pub ? 'OK.' : 'Step: Settings -> Reading -> Uncheck Discourage search engines.' );
		$ssl = ( 0 === strpos( home_url(), 'https://' ) && 0 === strpos( site_url(), 'https://' ) );
		$checks[] = array( 'sev' => $ssl ? 'PASS' : 'CRITICAL', 'label' => '2. HTTPS / SSL URLs', 'detail' => home_url(), 'how' => $ssl ? 'OK.' : 'Step: Settings -> General -> Set both URLs to https://.' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST ); $alt = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : 'www.' . $host;
		$ares = wp_remote_head( 'https://' . $alt . '/', array( 'timeout' => 5, 'redirection' => 0 ) ); $ac = is_wp_error( $ares ) ? 0 : (int) wp_remote_retrieve_response_code( $ares );
		$wok = ( $ac >= 301 && $ac <= 308 ) || 0 === $ac;
		$checks[] = array( 'sev' => $wok ? 'PASS' : 'HIGH', 'label' => '3. WWW vs Non-WWW Redirect', 'detail' => "https://{$alt}/ -> HTTP {$ac}", 'how' => $wok ? 'OK.' : "Step: Add 301 redirect from {$alt} to {$host}." );
		$perm = (string) get_option( 'permalink_structure' );
		$checks[] = array( 'sev' => $perm ? 'PASS' : 'CRITICAL', 'label' => '4. Permalink Structure', 'detail' => $perm ?: 'Plain ?p=123', 'how' => $perm ? 'OK.' : 'Step: Settings -> Permalinks -> Post name.' );

		$rr = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 8 ) ); $rc = is_wp_error( $rr ) ? 0 : (int) wp_remote_retrieve_response_code( $rr ); $rb = is_wp_error( $rr ) ? '' : (string) wp_remote_retrieve_body( $rr );
		$dis = (bool) preg_match( '/Disallow:\s*\/\s*$/mi', $rb ); $blk = (bool) preg_match( '/Disallow:\s*\/wp-(content|includes)/i', $rb ); $hsm = ( false !== stripos( $rb, 'sitemap:' ) );
		$checks[] = array( 'sev' => ( 200 === $rc && ! $dis && ! $blk ) ? ( $hsm ? 'PASS' : 'MED' ) : 'CRITICAL', 'label' => '5. robots.txt & Asset Crawlability', 'detail' => "HTTP {$rc}" . ( $dis ? ' | BLOCKS ROOT!' : '' ) . ( $blk ? ' | Blocks CSS/JS!' : '' ), 'how' => $dis ? 'Step: Remove Disallow: /.' : ( $hsm ? 'OK.' : 'Step: Add Sitemap: ' . home_url( '/wp-sitemap.xml' ) ) );

		$blocked_ai = array();
		foreach ( array( 'Googlebot', 'OAI-SearchBot', 'PerplexityBot', 'Claude-SearchBot', 'GPTBot' ) as $bot ) {
			if ( preg_match( '/User-agent:\s*' . preg_quote( $bot, '/' ) . '\s*[\r\n]+Disallow:\s*\/\s*$/mi', $rb ) ) { $blocked_ai[] = $bot; }
		}
		$checks[] = array( 'sev' => empty( $blocked_ai ) ? 'PASS' : 'HIGH', 'label' => '6. AI Retrieval Bots in robots.txt', 'detail' => empty( $blocked_ai ) ? 'OAI-SearchBot, PerplexityBot, Claude-SearchBot & Googlebot allowed' : 'Blocked: ' . implode( ', ', $blocked_ai ), 'how' => empty( $blocked_ai ) ? 'OK.' : 'Step: Allow AI search bots in robots.txt.' );

		$s = get_option( 'divio_seo_settings', array() );
		$checks[] = array( 'sev' => ! isset( $s['auto_indexnow'] ) || ! empty( $s['auto_indexnow'] ) ? 'PASS' : 'MED', 'label' => '7. IndexNow (Bing & ChatGPT Ping)', 'detail' => 'Key: /' . Divio_SEO_Plugin::get_indexnow_key() . '.txt', 'how' => 'Active: Auto-pings api.indexnow.org on publish.' );
		$lr = wp_remote_get( home_url( '/llms.txt' ), array( 'timeout' => 5 ) ); $lc = is_wp_error( $lr ) ? 0 : (int) wp_remote_retrieve_response_code( $lr );
		$checks[] = array( 'sev' => 200 === $lc ? 'PASS' : 'MED', 'label' => '8. /llms.txt AI Agent Map', 'detail' => 200 === $lc ? 'Live' : 'Not enabled', 'how' => 200 === $lc ? 'OK.' : 'Step: Optional — enable Auto /llms.txt in Settings.' );

		$sm_ok = false; $sm_u = ''; $sm_cnt = 0;
		foreach ( array( '/sitemap_index.xml', '/wp-sitemap.xml', '/sitemap.xml' ) as $cand ) {
			$sr = wp_remote_get( home_url( $cand ), array( 'timeout' => 8 ) );
			if ( ! is_wp_error( $sr ) && 200 === (int) wp_remote_retrieve_response_code( $sr ) ) { $sb = (string) wp_remote_retrieve_body( $sr ); if ( false !== strpos( $sb, '<urlset' ) || false !== strpos( $sb, '<sitemap' ) ) { $sm_ok = true; $sm_u = home_url( $cand ); $sm_cnt = substr_count( $sb, '<loc>' ); break; } }
		}
		$checks[] = array( 'sev' => $sm_ok ? 'PASS' : 'CRITICAL', 'label' => '9. XML Sitemap', 'detail' => $sm_ok ? "{$sm_u} ({$sm_cnt} entries)" : 'Missing', 'how' => $sm_ok ? 'Submit in Search Console.' : 'Step: Settings -> Permalinks -> Save.' );

		$trust = array( 'about' => false, 'contact' => false, 'privacy' => false );
		foreach ( ( get_pages( array( 'post_status' => 'publish' ) ) ?: array() ) as $pg ) {
			$st = strtolower( $pg->post_name . ' ' . $pg->post_title );
			if ( false !== strpos( $st, 'about' ) ) { $trust['about'] = true; }
			if ( false !== strpos( $st, 'contact' ) ) { $trust['contact'] = true; }
			if ( false !== strpos( $st, 'privacy' ) ) { $trust['privacy'] = true; }
		}
		$miss_tr = array_keys( array_filter( $trust, function ( $v ) { return ! $v; } ) );
		$checks[] = array( 'sev' => empty( $miss_tr ) ? 'PASS' : 'HIGH', 'label' => '10. E-E-A-T Trust Pages', 'detail' => empty( $miss_tr ) ? 'About, Contact & Privacy live' : 'Missing: ' . implode( ', ', $miss_tr ), 'how' => empty( $miss_tr ) ? 'OK.' : 'Step: Publish About Us, Contact & Privacy Policy pages.' );

		$total_tags = Divio_SEO_Plugin::term_count( 'post_tag', false );
		$empty_tags = max( 0, $total_tags - Divio_SEO_Plugin::term_count( 'post_tag', true ) );
		$checks[] = array( 'sev' => $total_tags > 40 ? 'MED' : 'PASS', 'label' => '11. WordPress Tag Archive Bloat', 'detail' => "{$total_tags} tags ({$empty_tags} empty)", 'how' => $total_tags > 40 ? 'Step: Delete 1-post tags & noindex /tag/ archives.' : 'Clean.' );

		$t0 = microtime( true ); $hr = wp_remote_get( home_url( '/' ), array( 'timeout' => 10 ) ); $ms = round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! is_wp_error( $hr ) && 200 === (int) wp_remote_retrieve_response_code( $hr ) ) {
			$html = (string) wp_remote_retrieve_body( $hr ); $hdrs = wp_remote_retrieve_headers( $hr ); $kb = round( strlen( $html ) / 1024, 1 );
			$enc = $hdrs['content-encoding'] ?? ''; $cch = ( $hdrs['x-litespeed-cache'] ?? '' ) . ( $hdrs['cf-cache-status'] ?? '' ) . ( $hdrs['cache-control'] ?? '' );
			$checks[] = array( 'sev' => $ms < 600 ? 'PASS' : ( $ms < 1400 ? 'MED' : 'HIGH' ), 'label' => '12. Server TTFB & HTML Size', 'detail' => "{$ms} ms | {$kb} KB", 'how' => $ms < 600 ? 'Fast.' : 'Step: Enable page caching + Cloudflare CDN.' );
			$checks[] = array( 'sev' => $enc ? 'PASS' : 'MED', 'label' => '13. Gzip / Brotli Compression', 'detail' => $enc ?: 'Not detected', 'how' => $enc ? 'OK.' : 'Step: Enable Gzip/Brotli.' );
			$checks[] = array( 'sev' => ( false !== stripos( $cch, 'hit' ) || false !== stripos( $cch, 'max-age' ) ) ? 'PASS' : 'MED', 'label' => '14. Cache Headers', 'detail' => $cch ?: 'None', 'how' => 'Step: Set page & browser cache headers.' );
			$mixed = preg_match_all( '#(src|href)=["\']http://[^"\']+#i', $html );
			$checks[] = array( 'sev' => 0 === $mixed ? 'PASS' : 'HIGH', 'label' => '15. Mixed Content (http://)', 'detail' => $mixed ? "{$mixed} insecure URLs" : 'Clean', 'how' => $mixed ? 'Step: Replace http:// with https://.' : 'OK.' );
			$vp = (bool) preg_match( '/<meta[^>]+name=["\']viewport["\']/i', $html );
			$checks[] = array( 'sev' => $vp ? 'PASS' : 'CRITICAL', 'label' => '16. Mobile Viewport Tag', 'detail' => $vp ? 'Present' : 'Missing!', 'how' => $vp ? 'OK.' : 'Step: Add viewport meta tag.' );
			$can = (bool) preg_match( '/<link[^>]+rel=["\']canonical["\']/i', $html ); $noind = (bool) preg_match( '/<meta[^>]+name=["\']robots["\'][^>]+noindex/i', $html );
			$checks[] = array( 'sev' => ( $can && ! $noind ) ? 'PASS' : 'CRITICAL', 'label' => '17. Canonical & Robots Meta', 'detail' => 'Canonical: ' . ( $can ? 'Yes' : 'No' ) . ' | Noindex: ' . ( $noind ? 'YES' : 'No' ), 'how' => $noind ? 'Step: Remove noindex!' : 'OK.' );
			$h1c = preg_match_all( '/<h1\b/i', $html );
			$checks[] = array( 'sev' => 1 === $h1c ? 'PASS' : 'HIGH', 'label' => '18. Homepage H1 Count', 'detail' => "{$h1c} <h1> tag(s)", 'how' => 1 === $h1c ? 'OK.' : 'Step: Ensure homepage has 1 <h1>.' );
			$hero_lazy = (bool) preg_match( '/<img\b[^>]*loading=["\']lazy["\']/i', substr( $html, 0, 25000 ) );
			$checks[] = array( 'sev' => $hero_lazy ? 'HIGH' : 'PASS', 'label' => '19. Hero Image LCP Trap (loading="lazy")', 'detail' => $hero_lazy ? 'First image has loading="lazy"' : 'Clear', 'how' => $hero_lazy ? 'Step: Remove loading="lazy" from top hero image & add fetchpriority="high".' : 'OK.' );
			$og = (bool) preg_match( '/property=["\']og:title["\']/i', $html ) && (bool) preg_match( '/property=["\']og:image["\']/i', $html );
			$checks[] = array( 'sev' => $og ? 'PASS' : 'MED', 'label' => '20. OpenGraph & JSON-LD Schema', 'detail' => 'OG: ' . ( $og ? 'Yes' : 'No' ) . ' | Schema: ' . ( false !== stripos( $html, 'application/ld+json' ) ? 'Yes' : 'No' ), 'how' => 'Step: Check Auto-Schema & set Featured Images.' );
		}
		$dbg = defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY && defined( 'WP_DEBUG' ) && WP_DEBUG;
		$checks[] = array( 'sev' => $dbg ? 'HIGH' : 'PASS', 'label' => '21. WP_DEBUG_DISPLAY', 'detail' => $dbg ? 'ON' : 'Off', 'how' => $dbg ? 'Step: Set WP_DEBUG_DISPLAY false.' : 'OK.' );
		return $checks;
	}

	public static function output_schema() {
		$s = get_option( 'divio_seo_settings', array() );
		if ( ! empty( $s['auto_schema'] ) && ( is_front_page() || is_home() ) ) {
			echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => array( array( '@type' => 'WebSite', 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ) ), array( '@type' => 'Organization', 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ) ) ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
		}
		if ( is_singular() && ! empty( $s['auto_schema'] ) && ( $p = get_post( get_queried_object_id() ) ) ) {
			$au = get_userdata( (int) $p->post_author );
			echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'Article', 'headline' => $p->post_title, 'datePublished' => get_the_date( 'c', $p ), 'dateModified' => get_the_modified_date( 'c', $p ), 'author' => array( '@type' => 'Person', 'name' => $au ? $au->display_name : get_bloginfo( 'name' ) ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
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
		$custom_seed = trim( sanitize_text_field( $custom_seed ) ); $ck = 'divio_auto_q_' . md5( strtolower( $custom_seed ) );
		if ( ! $force && is_array( $c = get_transient( $ck ) ) ) { return $c; }
		$seeds = array();
		if ( $custom_seed ) { $seeds[] = $custom_seed; }
		else {
			$seeds[] = Divio_Gemini::primary_niche();
			foreach ( Divio_SEO_Plugin::term_names( 'category', 3, true ) as $cat ) { if ( 'uncategorized' !== strtolower( $cat ) && ! in_array( $cat, $seeds, true ) ) { $seeds[] = $cat; } }
			if ( Divio_Site_Kit::is_active() ) { foreach ( array_slice( Divio_Site_Kit::sc_data( 'query', 28, 10 )['rows'] ?? array(), 0, 2 ) as $sr ) { if ( ! empty( $sr['key'] ) && ! in_array( $sr['key'], $seeds, true ) ) { $seeds[] = (string) $sr['key']; } } }
		}
		$seeds = array_slice( array_values( array_unique( array_filter( $seeds ) ) ), 0, 3 ); $suggest = array();
		foreach ( $seeds as $sd ) {
			foreach ( array( 'how ', 'what ', 'why ', 'best ', 'vs ', 'can ' ) as $p ) {
				$res = wp_remote_get( 'https://suggestqueries.google.com/complete/search?client=firefox&q=' . rawurlencode( $p . $sd ), array( 'timeout' => 5 ) );
				if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) { $j = json_decode( (string) wp_remote_retrieve_body( $res ), true ); foreach ( array_slice( $j[1] ?? array(), 0, 5 ) as $sug ) { $suggest[ strtolower( trim( (string) $sug ) ) ] = trim( (string) $sug ); } }
			}
		}
		$reddit_q = array(); $main_q = $seeds[0] ?? get_bloginfo( 'name' );
		$red = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $main_q ) . '&sort=relevance&limit=20', array( 'timeout' => 7, 'user-agent' => 'WordPress/SEODivio-1.9 (+' . home_url() . ')' ) );
		if ( ! is_wp_error( $red ) && 200 === (int) wp_remote_retrieve_response_code( $red ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $red ), true )['data']['children'] ?? array() ) as $ch ) {
				$t = trim( (string) ( $ch['data']['title'] ?? '' ) ); if ( $t && preg_match( '/\?$|^(how|what|why|when|where|which|can|does|is|should|best)\b/i', $t ) ) { $reddit_q[] = array( 'q' => $t, 'sub' => 'r/' . ( $ch['data']['subreddit'] ?? '' ), 'url' => 'https://www.reddit.com' . ( $ch['data']['permalink'] ?? '' ) ); }
			}
		}
		$sc_ext = self::extract( Divio_Site_Kit::sc_data( 'query', 28, 80 )['rows'] ?? array() );
		$out = array( 'seeds' => $seeds, 'sc' => $sc_ext['questions'], 'wins' => $sc_ext['quick_wins'], 'suggest' => array_slice( array_values( $suggest ), 0, 30 ), 'reddit' => array_slice( $reddit_q, 0, 12 ) );
		set_transient( $ck, $out, 6 * HOUR_IN_SECONDS ); return $out;
	}
	public static function readiness( WP_Post $post, string $html ): array {
		$score = 0; $notes = array(); $txt = strtolower( wp_strip_all_tags( $html ) );
		if ( preg_match( '/<h[23][^>]*>[^<]*(\?|^(how|what|why|when|best|which)\b)/im', $html ) ) { $score += 20; } else { $notes[] = 'AI CITATION: Rewrite main H2/H3 subheadings as clear user questions.'; }
		$concise = false;
		if ( preg_match_all( '/<p[^>]*>(.*?)<\/p>/is', $html, $pm ) ) { foreach ( $pm[1] as $pt ) { $wc = str_word_count( wp_strip_all_tags( $pt ) ); if ( $wc >= 28 && $wc <= 75 ) { $concise = true; break; } } }
		if ( $concise ) { $score += 20; } else { $notes[] = 'AI CITATION: Add a 35-65 word direct answer paragraph under your first heading.'; }
		if ( preg_match( '/<(ul|ol|table)\b/i', $html ) ) { $score += 20; } else { $notes[] = 'AI CITATION: Add a bulleted summary list or comparison table.'; }
		$fan = 0; foreach ( array( '/\b(cost|price|pricing|fee|free)\b/', '/\b(pros|cons|advantage|limitation)\b/', '/\b(step|how to|setup|install)\b/', '/\b(vs|versus|compare|alternative)\b/' ) as $pat ) { if ( preg_match( $pat, $txt ) ) { ++$fan; } }
		if ( $fan >= 2 ) { $score += 20; } else { $notes[] = 'QUERY FAN-OUT: Add sections for pricing/cost, pros & cons, steps, or comparisons.'; }
		$faqs = get_post_meta( $post->ID, '_divio_faq_items', true );
		if ( ( is_array( $faqs ) && $faqs ) || false !== strpos( $html, 'application/ld+json' ) ) { $score += 10; } else { $notes[] = 'SCHEMA: Add an FAQ block at the bottom of the page.'; }
		if ( floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS ) <= 180 ) { $score += 10; } else { $notes[] = 'FRESHNESS: Update facts, screenshots & examples (>180 days old).'; }
		return array( 'score' => min( 100, $score ), 'notes' => $notes );
	}
}

class Divio_Gemini {
	public static function primary_niche(): string {
		$cats = array_filter( Divio_SEO_Plugin::term_names( 'category', 3, true ), function ( $c ) { return 'uncategorized' !== strtolower( $c ); } );
		if ( $cats ) { return reset( $cats ); }
		if ( Divio_Site_Kit::is_active() && ! empty( ( $sc = Divio_Site_Kit::sc_data( 'query', 28, 5 ) )['rows'][0]['key'] ) ) { return (string) $sc['rows'][0]['key']; }
		return get_bloginfo( 'name' );
	}
	public static function auto_brand_prompt(): string {
		$p = array( 'Brand: ' . get_bloginfo( 'name' ) . ' (' . home_url() . ').' );
		if ( $d = get_bloginfo( 'description' ) ) { $p[] = "Mission: {$d}."; }
		if ( $c = Divio_SEO_Plugin::term_names( 'category', 8, false ) ) { $p[] = 'Topics: ' . implode( ', ', $c ) . '.'; }
		if ( $ps = wp_list_pluck( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 8 ) ), 'post_title' ) ) { $p[] = 'Pillars: ' . implode( ' | ', $ps ) . '.'; }
		return implode( "\n", $p );
	}
}

class Divio_Auditors {
	public static function public_post_types(): array {
		$pts  = get_post_types( array( 'public' => true ), 'names' );
		$skip = array(
			'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset',
			'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation',
			'elementor_library', 'elementor-hf', 'elementor_snippet', 'elementor_font', 'elementor_icons', 'e-floating-buttons',
			'et_pb_layout', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout',
			'fl-builder-template', 'fl-theme-layout', 'bricks_template', 'kadence_element', 'ct_template', 'gp_elements',
			'generateblocks_reusable_block', 'popup', 'popup_theme', 'tcb_lightbox', 'wpcf7_contact_form', 'acf-field-group', 'acf-field',
		);
		$yoast = get_option( 'wpseo_titles', array() ); $rm = get_option( 'rank-math-options-titles', array() ); $out = array();
		foreach ( $pts as $pt ) {
			if ( in_array( $pt, $skip, true ) ) { continue; }
			if ( is_array( $yoast ) && ! empty( $yoast[ 'noindex-' . $pt ] ) ) { continue; }
			if ( is_array( $rm ) && ! empty( $rm[ 'pt_' . $pt . '_robots' ] ) && in_array( 'noindex', (array) $rm[ 'pt_' . $pt . '_robots' ], true ) ) { continue; }
			$out[] = $pt;
		}
		return $out ?: array( 'post', 'page' );
	}

	public static function is_post_noindex( int $pid ): bool {
		if ( '1' === get_post_meta( $pid, '_divio_noindex', true ) ) { return true; }
		if ( '1' === (string) get_post_meta( $pid, '_yoast_wpseo_meta-robots-noindex', true ) ) { return true; }
		$rm = get_post_meta( $pid, 'rank_math_robots', true ); if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) { return true; }
		return '1' === (string) get_post_meta( $pid, '_aioseo_robots_noindex', true );
	}

	private static function extract_elementor_nodes( array $elements ): string {
		$html = '';
		foreach ( $elements as $el ) {
			$w = $el['widgetType'] ?? ''; $s = $el['settings'] ?? array();
			if ( 'heading' === $w && ! empty( $s['title'] ) ) { $t = in_array( $s['header_size'] ?? '', array( 'h1','h2','h3','h4','h5','h6' ), true ) ? $s['header_size'] : 'h2'; $html .= "<{$t}>" . $s['title'] . "</{$t}>\n"; }
			elseif ( 'text-editor' === $w && ! empty( $s['editor'] ) ) { $html .= ( false === strpos( $s['editor'], '<p' ) ? wpautop( $s['editor'] ) : $s['editor'] ) . "\n"; }
			elseif ( in_array( $w, array( 'icon-box', 'image-box' ), true ) ) { if ( ! empty( $s['title_text'] ) ) { $html .= '<h3>' . $s['title_text'] . '</h3>'; } if ( ! empty( $s['description_text'] ) ) { $html .= '<p>' . $s['description_text'] . '</p>'; } }
			elseif ( in_array( $w, array( 'accordion', 'toggle', 'tabs' ), true ) && ! empty( $s['tabs'] ) && is_array( $s['tabs'] ) ) {
				foreach ( $s['tabs'] as $tb ) { if ( ! empty( $tb['tab_title'] ) ) { $html .= '<h3>' . $tb['tab_title'] . '</h3>'; } if ( ! empty( $tb['tab_content'] ) ) { $html .= wpautop( $tb['tab_content'] ); } }
			} elseif ( 'image' === $w && ! empty( $s['image']['url'] ) ) { $html .= '<img src="' . esc_url( $s['image']['url'] ) . '" alt="' . esc_attr( $s['image']['alt'] ?? '' ) . '">'; }
			elseif ( 'button' === $w && ! empty( $s['link']['url'] ) ) { $html .= '<a href="' . esc_url( $s['link']['url'] ) . '">' . esc_html( $s['text'] ?? 'link' ) . '</a>'; }
			elseif ( 'html' === $w && ! empty( $s['html'] ) ) { $html .= $s['html'] . "\n"; }
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) { $html .= self::extract_elementor_nodes( $el['elements'] ); }
		}
		return $html;
	}

	/**
	 * Extracts the REAL full page HTML (Elementor JSON -> Blocks/Shortcodes/wpautop -> Live Rendered Page Fallback).
	 */
	public static function get_real_html( WP_Post $post ): string {
		$el_raw = get_post_meta( $post->ID, '_elementor_data', true );
		$html   = '';
		if ( is_string( $el_raw ) && '' !== $el_raw ) {
			$el_arr = json_decode( $el_raw, true );
			if ( is_array( $el_arr ) && $el_arr ) { $html = self::extract_elementor_nodes( $el_arr ); }
		}
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			$raw  = function_exists( 'do_blocks' ) ? do_blocks( (string) $post->post_content ) : (string) $post->post_content;
			$raw  = do_shortcode( $raw );
			$html = ( false === strpos( $raw, '<p' ) ) ? wpautop( $raw ) : $raw;
		}
		if ( str_word_count( wp_strip_all_tags( $html ) ) < 60 ) {
			$res = wp_remote_get( get_permalink( $post->ID ), array( 'timeout' => 6 ) );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$body = (string) wp_remote_retrieve_body( $res );
				if ( preg_match( '/<(main|article)[^>]*>(.*?)<\/\1>/is', $body, $m ) ) { $body = $m[2]; }
				elseif ( preg_match( '/<body[^>]*>(.*?)<\/body>/is', $body, $m ) ) { $body = $m[1]; }
				$body = preg_replace( '#<(header|footer|nav|aside|script|style|noscript)[^>]*>.*?</\1>#is', '', $body );
				if ( str_word_count( wp_strip_all_tags( $body ) ) > str_word_count( wp_strip_all_tags( $html ) ) ) { $html = $body; }
			}
		}
		return $html;
	}

	public static function fetch_sitemap_urls(): array {
		if ( ! function_exists( 'simplexml_load_string' ) ) { return array(); }
		$urls = array();
		foreach ( array( '/sitemap_index.xml', '/wp-sitemap.xml', '/sitemap.xml' ) as $cand ) {
			$res = wp_remote_get( home_url( $cand ), array( 'timeout' => 8 ) );
			if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { continue; }
			libxml_use_internal_errors( true ); $xml = simplexml_load_string( (string) wp_remote_retrieve_body( $res ) ); libxml_clear_errors();
			if ( ! $xml ) { continue; }
			if ( isset( $xml->sitemap ) ) {
				$cnt = 0;
				foreach ( $xml->sitemap as $sm ) {
					if ( ++$cnt > 12 ) { break; }
					$su = (string) $sm->loc; if ( preg_match( '/(author|category|post_tag|taxonomy|elementor)/i', $su ) ) { continue; }
					$sr = wp_remote_get( $su, array( 'timeout' => 8 ) );
					if ( ! is_wp_error( $sr ) && 200 === (int) wp_remote_retrieve_response_code( $sr ) ) {
						libxml_use_internal_errors( true ); $sxml = simplexml_load_string( (string) wp_remote_retrieve_body( $sr ) ); libxml_clear_errors();
						if ( $sxml && isset( $sxml->url ) ) { foreach ( $sxml->url as $u ) { $urls[ Divio_SEO_Plugin::norm_url( (string) $u->loc ) ] = true; } }
					}
				}
			} elseif ( isset( $xml->url ) ) {
				foreach ( $xml->url as $u ) { $urls[ Divio_SEO_Plugin::norm_url( (string) $u->loc ) ] = true; }
			}
			if ( ! empty( $urls ) ) { break; }
		}
		return $urls;
	}

	public static function run_batch( int $offset = 0, int $batch_size = 10 ): array {
		$pts = self::public_post_types();
		$query = new WP_Query( array( 'post_type' => $pts, 'post_status' => 'publish', 'posts_per_page' => $batch_size, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC' ) );
		$total = (int) $query->found_posts; $posts = $query->posts;
		if ( 0 === $offset ) {
			delete_option( 'divio_crawl_incoming' );
			$sm_urls = self::fetch_sitemap_urls(); set_transient( 'divio_sitemap_urls', $sm_urls, 25 * MINUTE_IN_SECONDS );
			Divio_DB::purge_non_sitemap_audits( $sm_urls );
			$bank = array();
			foreach ( get_posts( array( 'post_type' => $pts, 'post_status' => 'publish', 'posts_per_page' => 60 ) ) as $rp ) {
				$w = str_word_count( strtolower( wp_strip_all_tags( self::get_real_html( $rp ) ) ), 1 ); $s = array();
				for ( $i = 0, $n = min( count( $w ) - 2, 200 ); $i < $n; $i++ ) { $s[ $w[ $i ] . ' ' . $w[ $i + 1 ] . ' ' . $w[ $i + 2 ] ] = true; }
				$bank[ $rp->ID ] = $s;
			}
			set_transient( 'divio_shingle_bank', $bank, 20 * MINUTE_IN_SECONDS );
		}
		$sm_urls = get_transient( 'divio_sitemap_urls' ); if ( ! is_array( $sm_urls ) ) { $sm_urls = array(); }
		$bank = get_transient( 'divio_shingle_bank' ) ?: array(); $set = get_option( 'divio_seo_settings', array() );
		$incoming = get_option( 'divio_crawl_incoming', array() ); if ( ! is_array( $incoming ) ) { $incoming = array(); }

		foreach ( $posts as $p ) {
			if ( self::is_post_noindex( (int) $p->ID ) ) { continue; }
			if ( ! empty( $sm_urls ) && empty( $sm_urls[ Divio_SEO_Plugin::norm_url( (string) get_permalink( $p->ID ) ) ] ) ) { continue; }
			$html = self::get_real_html( $p );
			$cn   = self::content_and_onpage( $p, $html, $incoming );
			$sp   = self::spam_post( $p, $html, $bank, $set, $cn['ext_citations'] );
			$pe   = self::paragraph_audit( $html );
			$ai   = Divio_AI_Questions::readiness( $p, $html );
			Divio_DB::save_audit( (int) $p->ID, $sp['risk'], max( 0, $cn['score'] - $pe['penalty'] ), $ai['score'], $cn['seo_title'], $cn['meta_desc'], $cn['out_int'], $sp['flags'], array_merge( $cn['flags'], $pe['summary'] ), $pe['edits'], array_unique( array_merge( $sp['recs'], $cn['recs'], $pe['recs'], $ai['notes'] ) ) );
		}
		wp_reset_postdata();
		update_option( 'divio_crawl_incoming', $incoming, false ); $done = $offset + count( $posts );
		if ( $done >= $total || empty( $posts ) ) {
			self::finalize_site_architecture( $incoming ); update_option( 'divio_last_audit_time', current_time( 'mysql' ) ); delete_transient( 'divio_shingle_bank' );
			return array( 'done' => $done, 'total' => $total, 'finished' => true );
		}
		return array( 'done' => $done, 'total' => $total, 'finished' => false, 'next_offset' => $done );
	}

	public static function finalize_site_architecture( array $incoming ) {
		Divio_DB::update_incoming_counts( $incoming );
		$audits = Divio_DB::get_audits( 2000 );
		$titles = array(); $metas = array(); $topic_buckets = array(); $orphans = array();
		$stop   = array( 'best', 'guide', 'how', 'what', 'why', 'with', 'for', 'the', 'and', '2025', '2026', '2027', 'your', 'from' );
		foreach ( $audits as $a ) {
			$tk = strtolower( trim( $a->seo_title ) ); $mk = strtolower( trim( $a->meta_desc ) );
			if ( $tk ) { $titles[ $tk ][] = (int) $a->post_id; }
			if ( $mk ) { $metas[ $mk ][]  = (int) $a->post_id; }
			if ( (int) $a->incoming_links < 2 ) { $orphans[] = (int) $a->post_id; }
			$tw = array_values( array_diff( str_word_count( $tk, 1 ), $stop ) );
			if ( count( $tw ) >= 3 ) { sort( $tw ); $topic_buckets[ implode( ' ', array_slice( $tw, 0, 3 ) ) ][] = (int) $a->post_id; }
		}
		$link_opps = array();
		if ( $orphans ) {
			$pool = get_posts( array( 'post_type' => self::public_post_types(), 'post_status' => 'publish', 'posts_per_page' => 50 ) );
			foreach ( array_slice( $orphans, 0, 20 ) as $tid ) {
				$tpost = get_post( $tid ); if ( ! $tpost ) { continue; }
				$turl  = get_permalink( $tid ); $words = array_values( array_diff( str_word_count( strtolower( $tpost->post_title ), 1 ), $stop ) );
				if ( count( $words ) < 2 ) { continue; }
				$phrase = implode( ' ', array_slice( $words, 0, 2 ) );
				foreach ( $pool as $src ) {
					if ( (int) $src->ID === $tid ) { continue; }
					$sh = self::get_real_html( $src );
					if ( false !== strpos( $sh, $turl ) ) { continue; }
					if ( false !== stripos( wp_strip_all_tags( $sh ), $phrase ) ) {
						$link_opps[] = array( 'source_id' => (int) $src->ID, 'target_id' => $tid, 'phrase' => $phrase, 'target_url' => $turl );
						if ( count( $link_opps ) >= 30 ) { break 2; } break;
					}
				}
			}
		}
		$dead = array();
		if ( Divio_Site_Kit::is_active() && ( $scp = Divio_Site_Kit::sc_data( 'page', 28, 500 )['rows'] ?? array() ) ) {
			$seen = array(); foreach ( $scp as $sp ) { if ( ( $sp['impressions'] ?? 0 ) > 0 ) { $seen[ Divio_SEO_Plugin::norm_url( (string) $sp['key'] ) ] = true; } }
			foreach ( $audits as $a ) { $u = Divio_SEO_Plugin::norm_url( (string) get_permalink( $a->post_id ) ); if ( $u && empty( $seen[ $u ] ) ) { $dead[] = (int) $a->post_id; } }
		}
		update_option( 'divio_site_architecture', array(
			'dup_titles'      => array_filter( $titles, function ( $x ) { return count( $x ) > 1; } ),
			'dup_metas'       => array_filter( $metas, function ( $x ) { return count( $x ) > 1; } ),
			'cannibalization' => array_filter( $topic_buckets, function ( $x ) { return count( $x ) > 1; } ),
			'link_opps'       => $link_opps,
			'dead_pages'      => array_slice( $dead, 0, 100 ),
		), false );
	}

	/**
	 * Reads ALL paragraphs on the page (up to 35) and outputs a clear verdict/edit for every single one.
	 */
	public static function paragraph_audit( string $html ): array {
		$edits = array(); $summary = array(); $recs = array(); $penalty = 0;
		if ( ! $html || ! class_exists( 'DOMDocument' ) || ! class_exists( 'DOMXPath' ) ) { return array( 'penalty' => 0, 'edits' => array(), 'summary' => array(), 'recs' => array() ); }
		$dom = new DOMDocument(); libxml_use_internal_errors( true );
		$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
		$nodes = ( new DOMXPath( $dom ) )->query( '//h1|//h2|//h3|//h4|//p' );
		$p_idx = 0; $words_since_h = 0; $long_p = 0; $long_s = 0;
		$fluff = array( 'in order to', 'it is important to note', 'at the end of the day', 'in today\'s digital world', 'needless to say', 'delve into', 'ever-evolving landscape', 'it\'s worth noting' );

		if ( $nodes ) {
			foreach ( $nodes as $n ) {
				if ( in_array( strtolower( $n->nodeName ), array( 'h1', 'h2', 'h3', 'h4' ), true ) ) { $words_since_h = 0; continue; }
				$txt = trim( preg_replace( '/\s+/', ' ', $n->textContent ) ); $wc = str_word_count( $txt ); if ( $wc < 4 ) { continue; }
				++$p_idx; if ( $p_idx > 35 ) { break; }
				$words_since_h += $wc;
				$snip = esc_html( Divio_SEO_Plugin::ssub( $txt, 0, 95 ) ) . ( Divio_SEO_Plugin::slen( $txt ) > 95 ? '...' : '' );
				$sents = array_filter( preg_split( '/[.!?]+/', $txt ), function ( $x ) { return str_word_count( trim( $x ) ) > 0; } );
				$scnt = max( 1, count( $sents ) ); $avg = round( $wc / $scnt );
				$issues = array();

				if ( 1 === $p_idx && ( $wc < 20 || $wc > 80 ) ) { $issues[] = 'Rewrite opening into a 35-65w direct answer'; $penalty += 5; }
				if ( $wc > 85 ) { ++$long_p; $penalty += 5; $issues[] = 'Wall of text -> Split into 2-3 short paragraphs (30-55w)'; }
				elseif ( $wc < 15 && $p_idx > 1 ) { $issues[] = 'Very short fragment -> Merge with adjacent paragraph or add supporting detail'; }
				if ( $avg > 22 ) { ++$long_s; $penalty += 4; $issues[] = "Long sentences (avg {$avg}w) -> Shorten below 18w"; }
				foreach ( $fluff as $fl ) { if ( false !== stripos( $txt, $fl ) ) { $issues[] = "Remove generic phrase \"{$fl}\" & use real facts"; $penalty += 2; break; } }
				if ( $words_since_h > 260 ) { $issues[] = 'Insert an H2/H3 heading before this paragraph (>260w gap)'; $words_since_h = 0; $penalty += 5; }

				$status = $issues ? 'EDIT: ' . implode( '; ', $issues ) : 'OK (Clean & readable)';
				$edits[] = "Para #{$p_idx} ({$wc}w, avg {$avg}w/sent): \"{$snip}\" -> {$status}";
			}
		}
		if ( 0 === $p_idx ) { $edits[] = 'NO PARAGRAPHS FOUND: Add structured <p> paragraphs (35-65 words each) with H2 headings.'; $penalty += 15; }
		if ( $long_p ) { $summary[] = "{$long_p} dense paragraph(s) >85w"; $recs[] = 'PARAGRAPHS: Split flagged walls of text into 2-3 short sentences.'; }
		if ( $long_s ) { $summary[] = "{$long_s} complex sentence paragraph(s)"; $recs[] = 'READABILITY: Shorten sentences under 18 words.'; }
		return array( 'penalty' => min( 25, $penalty ), 'edits' => $edits, 'summary' => $summary, 'recs' => $recs );
	}

	public static function content_and_onpage( WP_Post $post, string $html, array &$incoming ): array {
		$score = 100; $flags = array(); $recs = array();
		$plain = wp_strip_all_tags( $html ); $wc = str_word_count( $plain );
		$days  = (int) floor( ( time() - strtotime( $post->post_modified_gmt ) ) / DAY_IN_SECONDS );
		if ( $days > 365 ) { $score -= 15; $flags[] = "Stale ({$days}d old)"; $recs[] = 'REAL FRESHNESS: Update outdated statistics, tools & screenshots.'; }
		elseif ( $days > 180 ) { $score -= 8; $flags[] = "Aging ({$days}d old)"; }
		if ( preg_match_all( '/\b(2020|2021|2022|2023|2024|2025)\b/', $post->post_title . ' ' . $plain, $ym ) ) {
			$yrs = implode( ', ', array_unique( $ym[1] ) ); $flags[] = "Outdated year ({$yrs})"; $recs[] = "FRESHNESS: Check mentions of {$yrs} and update facts for 2026/2027.";
		}
		if ( $wc < 300 ) { $score -= 20; $flags[] = "Thin ({$wc}w)"; $recs[] = 'DEPTH: Expand from ' . $wc . ' words to 600+ helpful words.'; }

		$yt = get_post_meta( $post->ID, '_yoast_wpseo_title', true ); $rmt = get_post_meta( $post->ID, 'rank_math_title', true );
		$yd = get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ); $rmd = get_post_meta( $post->ID, 'rank_math_description', true );
		$seo_title = ( is_string( $yt ) && $yt ) ? $yt : ( ( is_string( $rmt ) && $rmt ) ? $rmt : (string) $post->post_title );
		$meta_desc = ( is_string( $yd ) && $yd ) ? $yd : ( ( is_string( $rmd ) && $rmd ) ? $rmd : (string) $post->post_excerpt );
		$tlen = Divio_SEO_Plugin::slen( trim( $seo_title ) ); $dlen = Divio_SEO_Plugin::slen( trim( $meta_desc ) );
		if ( $tlen < 25 || $tlen > 65 ) { $score -= 8; $flags[] = "Title ({$tlen}c)"; $recs[] = "SEO TITLE: Current title is {$tlen} chars. Rewrite to 35-60 chars."; }
		if ( 0 === $dlen ) { $score -= 10; $flags[] = 'Missing Meta Desc'; $recs[] = 'META DESCRIPTION: Write a 125-155 char summary.'; }
		elseif ( $dlen < 100 || $dlen > 165 ) { $score -= 5; $flags[] = "Meta Desc ({$dlen}c)"; $recs[] = "META DESCRIPTION: Current length is {$dlen} chars. Adjust to 125-155 chars."; }

		$slug = (string) $post->post_name;
		if ( strlen( $slug ) > 65 || false !== strpos( $slug, '_' ) || preg_match( '/[A-Z]/', $slug ) ) { $score -= 5; $flags[] = "Slug (/{$slug}/)"; $recs[] = 'URL SLUG: Shorten (<60 chars, lowercase, hyphens) & 301-redirect old URL.'; }
		if ( preg_match( '/<h1\b/i', $html ) ) { $score -= 8; $flags[] = 'Extra <h1> in body'; $recs[] = 'HEADINGS: Change extra body <h1> tags to <h2>.'; }
		if ( ! preg_match( '/<h2\b/i', $html ) && $wc > 300 ) { $score -= 10; $flags[] = 'No <h2> subheadings'; $recs[] = 'HEADINGS: Break text into <h2> sections every 200-250 words.'; }
		if ( preg_match( '/<h4\b/i', $html ) && ! preg_match( '/<h3\b/i', $html ) ) { $score -= 5; $flags[] = 'Heading skip (H4 without H3)'; $recs[] = 'HEADINGS: Use H2 -> H3 -> H4 without skipping levels.'; }

		$au = get_userdata( (int) $post->post_author );
		if ( $au && ( in_array( strtolower( $au->user_login ), array( 'admin', 'administrator', 'user', 'editor' ), true ) || empty( trim( (string) get_user_meta( $au->ID, 'description', true ) ) ) ) ) {
			$score -= 8; $flags[] = 'Weak E-E-A-T Author (' . $au->user_login . ')'; $recs[] = 'E-E-A-T AUTHOR: Switch author from "' . $au->user_login . '" to a named author + Biographical Info.';
		}
		if ( $wc > 350 && ! preg_match( '/(\d+%|\$\d+|tested|benchmark|screenshot|case study|our experience|step 1)/i', $plain ) ) {
			$flags[] = 'Low Experience signals'; $recs[] = 'E-E-A-T EXPERIENCE: Add real test numbers, screenshots, or first-hand observations.';
		}

		$miss_alt = 0; $non_webp = 0; $lazy_first = false; $int_cnt = 0; $broken_int = 0; $ext_cit = 0; $host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true );
			$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
			$img_i = 0;
			foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
				++$img_i;
				if ( 1 === $img_i && 'lazy' === strtolower( $img->getAttribute( 'loading' ) ) ) { $lazy_first = true; }
				if ( '' === trim( $img->getAttribute( 'alt' ) ) ) { ++$miss_alt; }
				if ( preg_match( '/\.(jpe?g|png)(\?|$)/i', $img->getAttribute( 'src' ) ) ) { ++$non_webp; }
			}
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$h = trim( $a->getAttribute( 'href' ) ); if ( ! $h || 0 === strpos( $h, '#' ) || 0 === strpos( $h, 'mailto:' ) ) { continue; }
				$lh = wp_parse_url( $h, PHP_URL_HOST );
				if ( ( ! $lh && 0 === strpos( $h, '/' ) ) || $lh === $host ) {
					++$int_cnt; $tid = url_to_postid( ( ! $lh ) ? home_url( $h ) : $h );
					if ( $tid > 0 && $tid !== $post->ID ) { $incoming[ $tid ] = ( $incoming[ $tid ] ?? 0 ) + 1; if ( 'publish' !== get_post_status( $tid ) ) { ++$broken_int; } }
				} elseif ( $lh && false === strpos( strtolower( $a->getAttribute( 'rel' ) ), 'sponsored' ) ) { ++$ext_cit; }
			}
		}
		if ( $lazy_first ) { $score -= 5; $flags[] = 'First image has loading="lazy"'; $recs[] = 'LCP SPEED: Remove loading="lazy" from top image & add fetchpriority="high".'; }
		if ( $miss_alt ) { $score -= min( 15, $miss_alt * 4 ); $flags[] = "{$miss_alt} img missing ALT"; $recs[] = "IMAGES: Add descriptive ALT text to {$miss_alt} image(s)."; }
		if ( $non_webp ) { $score -= 5; $flags[] = "{$non_webp} non-WebP img"; $recs[] = "SPEED: Convert {$non_webp} JPG/PNG image(s) to WebP/AVIF."; }
		if ( $broken_int ) { $score -= 15; $flags[] = "{$broken_int} broken internal link(s)"; $recs[] = "BROKEN LINKS: Fix {$broken_int} link(s) to unpublished/deleted pages."; }
		if ( 0 === $int_cnt ) { $score -= 10; $flags[] = 'Zero internal links'; $recs[] = 'INTERNAL LINKS: Add 2-4 contextual internal links.'; }
		if ( 0 === $ext_cit && $wc > 400 ) { $flags[] = 'Zero external citations'; $recs[] = 'E-E-A-T CITATIONS: Cite 1-3 authoritative primary sources.'; }

		return array( 'score' => max( 0, $score ), 'flags' => $flags, 'recs' => $recs, 'seo_title' => $seo_title, 'meta_desc' => $meta_desc, 'out_int' => $int_cnt, 'ext_citations' => $ext_cit );
	}

	public static function spam_post( WP_Post $post, string $html, array $shingles, array $set, int $ext_cit = 0 ): array {
		$risk = 0; $flags = array(); $recs = array();
		$txt  = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ); $wc = str_word_count( $txt );
		$thin = ! empty( $set['thin_word_limit'] ) ? absint( $set['thin_word_limit'] ) : 250;
		if ( $wc < $thin ) { $risk += 25; $flags[] = "Thin/Scaled ({$wc}w)"; $recs[] = 'SPAM GUARD: Expand beyond ' . $thin . ' words with unique value, or set noindex.'; }

		$ai_cliches = array( 'delve into', 'tapestry', 'ever-evolving landscape', 'in today\'s fast-paced', 'testament to', 'navigate the complexities', 'unlock the power', 'game-changer', 'it is worth noting', 'comprehensive guide', 'in conclusion,', 'moreover,', 'furthermore,', 'crucial to note', 'in the realm of' );
		$ai_hits = 0; $found_ai = array();
		foreach ( $ai_cliches as $cl ) { if ( false !== stripos( $txt, $cl ) ) { ++$ai_hits; $found_ai[] = $cl; } }
		$au = get_userdata( (int) $post->post_author );
		$weak_author = $au && ( in_array( strtolower( $au->user_login ), array( 'admin', 'administrator', 'user' ), true ) || empty( trim( (string) get_user_meta( $au->ID, 'description', true ) ) ) );
		if ( $ai_hits >= 3 || ( $ai_hits >= 1 && 0 === $ext_cit && $weak_author && $wc > 300 ) ) {
			$risk += ( $ai_hits >= 3 ? 30 : 20 ); $flags[] = 'Generic Unreviewed AI-Text (' . implode( ', ', array_slice( $found_ai, 0, 3 ) ) . ')';
			$recs[] = 'HUMAN REVIEW: Rewrite AI clichés (' . implode( ', ', array_slice( $found_ai, 0, 3 ) ) . '), add testing/screenshots, cite sources & set named Author Bio.';
		}

		$my = $shingles[ $post->ID ] ?? array();
		if ( count( $my ) > 20 ) {
			$max = 0.0; $mid = 0;
			foreach ( $shingles as $oid => $os ) {
				if ( (int) $oid === (int) $post->ID || count( $os ) < 20 ) { continue; }
				$in = count( array_intersect_key( $my, $os ) ); $un = count( $my ) + count( $os ) - $in; $sim = $un > 0 ? $in / $un : 0;
				if ( $sim > $max ) { $max = $sim; $mid = (int) $oid; }
			}
			if ( $max >= 0.65 ) { $risk += 40; $flags[] = 'Doorway Overlap (' . round( $max * 100 ) . "% like #{$mid})"; $recs[] = "DOORWAY FIX: Merge into Post #{$mid} (301) or rewrite 70%+ uniquely."; }
		}
		if ( $wc >= 40 ) {
			$stop = array( 'the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'have', 'are', 'you', 'not', 'but', 'was', 'can', 'will', 'all', 'has', 'our' );
			foreach ( array_count_values( str_word_count( strtolower( $txt ), 1 ) ) as $tk => $c ) {
				if ( strlen( $tk ) >= 4 && ! in_array( $tk, $stop, true ) && $c >= 8 && ( $c / $wc ) * 100 > 3.8 ) { $risk += 20; $flags[] = "Keyword Stuffing ({$tk})"; $recs[] = "KEYWORD STUFFING: Reduce '{$tk}' ({$c}x) to natural synonyms."; break; }
			}
		}
		if ( preg_match( '/([A-Z][a-zA-Z]+,\s*){5,}[A-Z][a-zA-Z]+/', $txt ) ) { $risk += 20; $flags[] = 'City/Keyword list spam'; $recs[] = 'SPAM FIX: Replace city/keyword lists with natural prose.'; }
		if ( preg_match( '/(display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b|font-size\s*:\s*0)/i', $html ) ) { $risk += 35; $flags[] = 'Hidden CSS text'; $recs[] = 'CRITICAL SPAM FIX: Delete hidden CSS elements (display:none/font-size:0).'; }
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
		if ( $unm > 0 ) { $risk += 25; $flags[] = "{$unm} affiliate link(s) missing rel=sponsored"; $recs[] = "LINK SPAM: Add rel=\"sponsored\" to {$unm} affiliate link(s)."; }
		if ( preg_match( '#/(sponsored|partner|advertorial|guest|promo|casino|betting)/#i', (string) get_permalink( $post->ID ) ) && $ext >= 3 ) { $risk += 30; $flags[] = 'Site Reputation Abuse subfolder'; $recs[] = 'SITE REPUTATION: Add first-party review or set section to noindex.'; }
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
		if ( ! $chg || ! ( $wrap = $dom->getElementById( 'divio-w' ) ) ) { return $content; }
		$out = ''; foreach ( $wrap->childNodes as $c ) { $out .= $dom->saveHTML( $c ); } return $out;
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
		$res = wp_remote_get( $src, array( 'timeout' => 10, 'user-agent' => 'Mozilla/5.0 (compatible; SEODivio/1.9; +' . home_url() . ')' ) );
		if ( is_wp_error( $res ) ) { return array( 'code' => 0, 'found' => 0, 'rel' => 'error', 'anchor' => $res->get_error_message() ); }
		$code = (int) wp_remote_retrieve_response_code( $res ); $body = (string) wp_remote_retrieve_body( $res );
		$tnorm = Divio_SEO_Plugin::norm_url( $target ); $found = 0; $rtype = 'none'; $anc = '';
		if ( $code >= 200 && $code < 400 && $body && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true ); $dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $body ); libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$hn = Divio_SEO_Plugin::norm_url( trim( $a->getAttribute( 'href' ) ) );
				if ( $tnorm && false !== strpos( $hn, $tnorm ) ) { $found = 1; $rel = strtolower( $a->getAttribute( 'rel' ) ); $anc = trim( preg_replace( '/\s+/', ' ', $a->textContent ) ); $rtype = false !== strpos( $rel, 'sponsored' ) ? 'sponsored' : ( false !== strpos( $rel, 'ugc' ) ? 'ugc' : ( false !== strpos( $rel, 'nofollow' ) ? 'nofollow' : 'dofollow' ) ); break; }
			}
		}
		return array( 'code' => $code, 'found' => $found, 'rel' => $rtype, 'anchor' => $anc );
	}
	public static function check_batch( int $limit = 10 ) {
		global $wpdb;
		foreach ( ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Divio_DB::table_links() . ' ORDER BY last_checked IS NOT NULL ASC, last_checked ASC LIMIT %d', $limit ) ) ?: array() ) as $r ) {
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
		$niche = trim( sanitize_text_field( $niche ) ) ?: Divio_Gemini::primary_niche(); $ck = 'divio_places_' . md5( strtolower( $niche ) );
		if ( is_array( $c = get_transient( $ck ) ) ) { return $c; }
		$out = array( 'niche' => $niche, 'guest_posts' => array(), 'reddit' => array(), 'tech_web20' => array() );
		$rss = wp_remote_get( 'https://www.bing.com/search?format=rss&q=' . rawurlencode( "\"{$niche}\" (\"write for us\" OR \"guest post\" OR \"contribute\")" ), array( 'timeout' => 8 ) );
		if ( ! is_wp_error( $rss ) && 200 === (int) wp_remote_retrieve_response_code( $rss ) && function_exists( 'simplexml_load_string' ) ) {
			libxml_use_internal_errors( true ); $xml = simplexml_load_string( (string) wp_remote_retrieve_body( $rss ) ); libxml_clear_errors();
			if ( $xml && ! empty( $xml->channel->item ) ) { foreach ( $xml->channel->item as $it ) { $out['guest_posts'][] = array( 'title' => (string) $it->title, 'url' => esc_url_raw( (string) $it->link ) ); if ( count( $out['guest_posts'] ) >= 10 ) { break; } } }
		}
		$red = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $niche ) . '&sort=new&limit=10', array( 'timeout' => 8, 'user-agent' => 'WordPress/SEODivio-1.9 (+' . home_url() . ')' ) );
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
		add_action( 'divio_weekly_spam_audit', function () { Divio_Auditors::run_batch( 0, 20 ); Divio_AI_Questions::auto_find_all( '', true ); } );
	}
	public static function schedule() {
		if ( ! wp_next_scheduled( 'divio_daily_link_check' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'divio_daily_link_check' ); }
		if ( ! wp_next_scheduled( 'divio_weekly_spam_audit' ) ) { wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'divio_weekly_spam_audit' ); }
	}
	public static function unschedule() { wp_clear_scheduled_hook( 'divio_daily_link_check' ); wp_clear_scheduled_hook( 'divio_weekly_spam_audit' ); }
}

class Divio_Updater {
	const CK = 'divio_update_manifest_cache';
	public static function init() { add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) ); add_filter( 'plugins_api', array( __CLASS__, 'info' ), 20, 3 ); add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ) ); }
	public static function clear_cache() { delete_transient( self::CK ); }
	private static function fetch() {
		$s = get_option( 'divio_seo_settings', array() ); $url = trim( (string) ( $s['update_manifest_url'] ?? '' ) );
		if ( ! $url ) { return false; } if ( false !== ( $c = get_transient( self::CK ) ) ) { return $c; }
		$res = wp_remote_get( $url, array( 'timeout' => 10, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { return false; }
		$d = json_decode( (string) wp_remote_retrieve_body( $res ) ); if ( ! is_object( $d ) || empty( $d->version ) || empty( $d->download_url ) ) { return false; }
		set_transient( self::CK, $d, 6 * HOUR_IN_SECONDS ); return $d;
	}
	public static function check( $tr ) {
		if ( ! is_object( $tr ) || empty( $tr->checked ) ) { return $tr; }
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
		add_action( 'admin_init', array( 'Divio_DB', 'maybe_upgrade' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'actions' ) );
		add_action( 'admin_post_divio_bw_pdf', array( __CLASS__, 'render_bw_pdf' ) );
	}
	private static function go( string $tab, array $ex = array() ) { wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'seo-starter-divio', 'tab' => $tab ), $ex ), admin_url( 'admin.php' ) ) ); exit; }

	public static function build_page_steps( object $row, array $arch, array $decay_map ): array {
		$steps = array(); $pid = (int) $row->post_id; $url = Divio_SEO_Plugin::norm_url( (string) get_permalink( $pid ) );
		if ( ! empty( $decay_map[ $url ] ) ) {
			$dc = $decay_map[ $url ];
			$steps[] = "URGENT TRAFFIC DECAY: Clicks dropped {$dc['prev_clicks']} -> {$dc['cur_clicks']} (Pos +{$dc['pos_shift']}). Refresh data, add Query Fan-Out sub-sections, and re-publish.";
		}
		foreach ( ( $arch['cannibalization'] ?? array() ) as $sig => $ids ) {
			if ( in_array( $pid, $ids, true ) ) { $steps[] = 'CANNIBALIZATION FIX: Competes on "' . $sig . '" with Post IDs ' . implode( ', ', array_diff( $ids, array( $pid ) ) ) . '. Merge into strongest page (301 redirect) or differentiate intent.'; }
		}
		foreach ( ( $arch['dup_titles'] ?? array() ) as $ids ) { if ( in_array( $pid, $ids, true ) ) { $steps[] = 'DUPLICATE TITLE FIX: Shares SEO title with Post IDs ' . implode( ', ', array_diff( $ids, array( $pid ) ) ) . '. Write a unique 35-60 char title.'; break; } }
		foreach ( ( $arch['dup_metas'] ?? array() ) as $ids ) { if ( in_array( $pid, $ids, true ) ) { $steps[] = 'DUPLICATE META FIX: Shares meta description with another URL. Write a unique 125-155 char summary.'; break; } }
		if ( in_array( $pid, $arch['dead_pages'] ?? array(), true ) ) { $steps[] = '0-IMPRESSION PAGE (Search Console): Getting 0 impressions. Improve title/depth, add internal links below, or merge/noindex.'; }
		foreach ( ( $arch['link_opps'] ?? array() ) as $lo ) {
			if ( (int) $lo['target_id'] === $pid ) { $steps[] = 'ADD INCOMING LINK: Open "' . get_the_title( $lo['source_id'] ) . '" -> highlight "' . $lo['phrase'] . '" -> link to ' . $lo['target_url'] . '.'; }
			if ( (int) $lo['source_id'] === $pid ) { $steps[] = 'ADD OUTGOING LINK: Inside this page, link "' . $lo['phrase'] . '" to orphan page ' . $lo['target_url'] . '.'; }
		}
		if ( 0 === (int) $row->incoming_links ) { $steps[] = 'ORPHAN PAGE FIX: 0 incoming links. Add contextual links pointing here from 2+ related posts or your category hub.'; }
		foreach ( ( json_decode( (string) $row->recommendations, true ) ?: array() ) as $r ) { $steps[] = $r; }
		foreach ( ( json_decode( (string) $row->paragraph_edits, true ) ?: array() ) as $e ) { $steps[] = $e; }
		if ( ! empty( $steps ) ) { $steps[] = 'FINAL PUBLISH & RE-INDEX: Click Update in WordPress (IndexNow pings Bing/ChatGPT automatically) -> Request Indexing in Google Search Console if major edits were made.'; }
		return array_values( array_unique( $steps ) );
	}

	public static function render_bw_pdf() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); } check_admin_referer( 'divio_bw_pdf' );
		$pid = absint( $_GET['pid'] ?? 0 ); $audits = Divio_DB::get_audits( 1000, $pid );
		if ( empty( $audits ) ) { Divio_Auditors::run_batch( 0, 10 ); $audits = Divio_DB::get_audits( 1000, $pid ); }
		$sum = Divio_DB::get_summary(); $tech = Divio_Technical_SEO::run(); $arch = get_option( 'divio_site_architecture', array() );
		if ( ! is_array( $arch ) ) { $arch = array(); }
		$psi = get_transient( 'divio_psi_mobile' ); $ailog = get_option( 'divio_ai_log', array() );
		$decay = Divio_Site_Kit::content_decay(); $decay_map = array();
		foreach ( $decay as $d ) { $decay_map[ Divio_SEO_Plugin::norm_url( (string) $d['url'] ) ] = $d; }
		$auto_q = Divio_AI_Questions::auto_find_all(); $places = Divio_Link_Monitor::find_where_to_post( '' );
		?><!doctype html><html><head><meta charset="utf-8"><title>SEO Starter Divio — Step-by-Step Sitemap Report</title>
		<style>@page{size:A4;margin:12mm}*{color:#000!important;background:#fff!important;box-sizing:border-box}body{font-family:Arial,sans-serif;font-size:11px;line-height:1.42;margin:0;padding:14px}h1{font-size:18px;border-bottom:2px solid #000;padding-bottom:5px;margin:0 0 8px}h2{font-size:13.5px;border-bottom:1.5px solid #000;padding-bottom:3px;margin:14px 0 7px}.no-print{margin-bottom:12px;padding:10px;border:1px solid #000}.btn{padding:6px 12px;border:1px solid #000;font-weight:bold;cursor:pointer}table{width:100%;border-collapse:collapse;margin-bottom:10px}th,td{border:1px solid #000;padding:4px 6px;text-align:left;vertical-align:top}.page-card{border:1.5px solid #000;padding:9px 11px;margin-bottom:12px;page-break-inside:avoid}.page-head{font-weight:bold;font-size:12.5px;border-bottom:1px solid #000;padding-bottom:4px;margin-bottom:5px}.snap{border:1px solid #000;padding:5px 7px;margin:5px 0 7px;font-size:10.5px}ul{margin:4px 0 6px;padding-left:16px}li{margin-bottom:3px}@media print{.no-print{display:none}body{padding:0}}</style>
		</head><body><div class="no-print"><button class="btn" onclick="window.print()">Print / Save as Black &amp; White PDF</button></div>
		<h1>SEO STARTER DIVIO — COMPLETE STEP-BY-STEP SITEMAP REPORT</h1>
		<p><strong>Site:</strong> <?php echo esc_html( home_url() ); ?> | <strong>Health:</strong> <?php echo esc_html( $sum['health'] ); ?>/100 | <strong>Sitemap Pages:</strong> <?php echo esc_html( $sum['audited'] ); ?> | <strong>Orphans:</strong> <?php echo esc_html( $sum['orphans'] ); ?> | <strong>High Spam:</strong> <?php echo esc_html( $sum['high_spam'] ); ?> | <strong>Date:</strong> <?php echo esc_html( current_time( 'Y-m-d H:i' ) ); ?></p>
		<?php if ( ! $pid ) : ?>
			<?php if ( is_array( $psi ) && empty( $psi['error'] ) ) : ?><p><strong>Mobile PageSpeed Lab:</strong> <?php echo esc_html( $psi['score'] ); ?>/100 | LCP: <?php echo esc_html( $psi['lcp'] ); ?> | TBT: <?php echo esc_html( $psi['tbt'] ); ?> | CLS: <?php echo esc_html( $psi['cls'] ); ?></p><?php endif; ?>
			<h2>1. Site-Wide Technical SEO &amp; Server Steps (21 Checks)</h2><table><thead><tr><th>Check</th><th>Severity</th><th>Status</th><th>Step-by-Step How to Fix</th></tr></thead><tbody>
			<?php foreach ( $tech as $c ) : ?><tr><td><?php echo esc_html( $c['label'] ); ?></td><td><strong>[<?php echo esc_html( $c['sev'] ); ?>]</strong></td><td><?php echo esc_html( $c['detail'] ); ?></td><td><?php echo esc_html( $c['how'] ); ?></td></tr><?php endforeach; ?></tbody></table>
			<h2>2. Site-Wide AI Signals, Auto-Questions &amp; Where to Post</h2><ul>
			<li><strong>AI Bot Visits:</strong> <?php echo esc_html( wp_json_encode( $ailog['bots'] ?? array() ) ); ?> | <strong>AI Referrals:</strong> <?php echo esc_html( wp_json_encode( $ailog['refs'] ?? array() ) ); ?></li>
			<?php foreach ( array_slice( array_merge( array_column( $auto_q['sc'], 'key' ), $auto_q['suggest'], array_column( $auto_q['reddit'], 'q' ) ), 0, 10 ) as $aq ) { echo '<li>[New Question to Answer] ' . esc_html( $aq ) . '</li>'; }
			foreach ( array_slice( $places['guest_posts'], 0, 4 ) as $gp ) { echo '<li>[Where to Post] ' . esc_html( $gp['title'] . ' — ' . $gp['url'] ) . '</li>'; } ?></ul>
		<?php endif; ?>
		<h2><?php echo $pid ? 'Step-by-Step Page Fix Checklist' : '3. Every Sitemap Page — Step-by-Step Fix &amp; Paragraph Checklists'; ?></h2>
		<?php foreach ( $audits as $row ) :
			$p = get_post( $row->post_id ); $wc = $p ? str_word_count( wp_strip_all_tags( Divio_Auditors::get_real_html( $p ) ) ) : 0;
			$days = $p ? (int) floor( ( time() - strtotime( $p->post_modified_gmt ) ) / DAY_IN_SECONDS ) : 0;
			$au = $p ? get_userdata( (int) $p->post_author ) : null;
			$steps = self::build_page_steps( $row, $arch, $decay_map );
			?>
		<div class="page-card"><div class="page-head"><?php echo esc_html( get_the_title( $row->post_id ) ?: '(No title)' ); ?> (ID #<?php echo esc_html( $row->post_id ); ?>) — Content: <?php echo esc_html( $row->content_score ); ?>/100 | Spam Risk: <?php echo esc_html( $row->spam_risk_score ); ?>/100 | AI Citation: <?php echo esc_html( $row->ai_citation_score ); ?>/100</div>
		<div class="snap">
			<strong>URL:</strong> <?php echo esc_html( get_permalink( $row->post_id ) ); ?> | <strong>Words:</strong> <?php echo esc_html( $wc ); ?> | <strong>Updated:</strong> <?php echo esc_html( $days ); ?>d ago | <strong>Author:</strong> <?php echo esc_html( $au ? $au->user_login : '-' ); ?> | <strong>Links (In/Out):</strong> <?php echo esc_html( $row->incoming_links . '/' . $row->outgoing_internal ); ?><br>
			<strong>Current Title (<?php echo esc_html( Divio_SEO_Plugin::slen( $row->seo_title ) ); ?>c):</strong> <?php echo esc_html( $row->seo_title ); ?><br>
			<strong>Current Meta (<?php echo esc_html( Divio_SEO_Plugin::slen( $row->meta_desc ) ); ?>c):</strong> <?php echo esc_html( $row->meta_desc ?: '(EMPTY)' ); ?>
		</div>
		<strong>Exact Steps &amp; All Paragraphs Audited:</strong>
		<?php if ( empty( $steps ) ) : ?><p><strong>[PASS]</strong> Nothing urgent to change on this page.</p><?php else : ?>
		<ul><?php $n = 1; foreach ( $steps as $st ) { echo '<li>[ ] <strong>Step ' . esc_html( $n++ ) . ':</strong> ' . esc_html( $st ) . '</li>'; } ?></ul>
		<?php endif; ?></div><?php endforeach; ?><script>window.onload=function(){setTimeout(function(){window.print();},250);};</script></body></html><?php exit;
	}

	public static function actions() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		if ( isset( $_POST['divio_run_audit'] ) ) { check_admin_referer( 'divio_audit' ); self::go( 'reports', array( 'crawl_offset' => 0, '_wpnonce' => wp_create_nonce( 'divio_crawl' ) ) ); }
		if ( isset( $_POST['divio_run_psi'] ) ) { check_admin_referer( 'divio_psi' ); $r = Divio_Technical_SEO::run_psi_mobile(); set_transient( 'divio_notice', array( empty( $r['error'] ) ? 'success' : 'error', empty( $r['error'] ) ? "Mobile PageSpeed: {$r['score']}/100 (LCP {$r['lcp']}, CLS {$r['cls']})" : $r['error'] ), 60 ); self::go( 'technical-seo' ); }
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
		if ( isset( $_POST['divio_auto_brand'] ) ) { check_admin_referer( 'divio_auto_brand_action' ); $s = get_option( 'divio_seo_settings', array() ); $s['brand_voice'] = Divio_Gemini::auto_brand_prompt(); update_option( 'divio_seo_settings', $s ); set_transient( 'divio_notice', array( 'success', 'Brand Prompt built!' ), 30 ); self::go( 'settings' ); }
		if ( isset( $_POST['divio_discover_links'] ) ) { check_admin_referer( 'divio_disc' ); $c = Divio_Link_Monitor::auto_discover(); set_transient( 'divio_notice', array( 'success', "Discovered {$c} backlink(s)." ), 40 ); self::go( 'where-to-post' ); }
		if ( isset( $_POST['divio_refresh_questions'] ) ) { check_admin_referer( 'divio_rq' ); Divio_AI_Questions::auto_find_all( '', true ); set_transient( 'divio_notice', array( 'success', 'Auto-Questions refreshed!' ), 30 ); self::go( 'ai-citations' ); }
		if ( isset( $_POST['divio_refresh_sk'] ) ) { check_admin_referer( 'divio_sk' ); Divio_Site_Kit::clear_cache(); self::go( 'site-kit' ); }
		if ( isset( $_GET['divio_noindex'], $_GET['pid'] ) ) { $pid = absint( $_GET['pid'] ); check_admin_referer( 'divio_ni_' . $pid ); update_post_meta( $pid, '_divio_noindex', '1' === get_post_meta( $pid, '_divio_noindex', true ) ? '0' : '1' ); self::go( 'spam-audit' ); }
		if ( isset( $_POST['divio_save_settings'] ) ) {
			check_admin_referer( 'divio_set' ); $bv = sanitize_textarea_field( wp_unslash( $_POST['brand_voice'] ?? '' ) );
			update_option( 'divio_seo_settings', array(
				'auto_sponsored' => isset( $_POST['auto_sponsored'] ) ? 1 : 0, 'auto_noindex_thin' => isset( $_POST['auto_noindex_thin'] ) ? 1 : 0,
				'auto_schema' => isset( $_POST['auto_schema'] ) ? 1 : 0, 'auto_backlink_catch' => isset( $_POST['auto_backlink_catch'] ) ? 1 : 0,
				'auto_llms_txt' => isset( $_POST['auto_llms_txt'] ) ? 1 : 0, 'auto_indexnow' => isset( $_POST['auto_indexnow'] ) ? 1 : 0,
				'thin_word_limit' => max( 50, absint( $_POST['thin_word_limit'] ?? 250 ) ), 'affiliate_patterns' => sanitize_text_field( wp_unslash( $_POST['affiliate_patterns'] ?? '' ) ),
				'psi_api_key' => sanitize_text_field( wp_unslash( $_POST['psi_api_key'] ?? '' ) ), 'brand_voice' => $bv ?: Divio_Gemini::auto_brand_prompt(),
				'update_manifest_url' => esc_url_raw( wp_unslash( $_POST['update_manifest_url'] ?? '' ) ),
			) );
			Divio_Updater::clear_cache(); set_transient( 'divio_notice', array( 'success', 'Settings saved.' ), 30 ); self::go( 'settings' );
		}
	}

	private static function pill( string $txt, string $cls ): string { return '<span class="divio-pill ' . esc_attr( $cls ) . '">' . esc_html( $txt ) . '</span>'; }

	public static function render() {
		if ( isset( $_GET['crawl_offset'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'divio_crawl' ) ) {
			$res = Divio_Auditors::run_batch( absint( $_GET['crawl_offset'] ), 10 );
			if ( empty( $res['finished'] ) ) {
				$next = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&tab=reports&crawl_offset=' . $res['next_offset'] ), 'divio_crawl' );
				echo '<div class="wrap"><div class="notice notice-info"><p><strong>Crawling Sitemap Pages &amp; Reading All Paragraphs...</strong> Checked <strong>' . esc_html( $res['done'] ) . ' / ' . esc_html( $res['total'] ) . '</strong> items...</p></div></div><meta http-equiv="refresh" content="0;url=' . esc_url( $next ) . '">';
				return;
			}
			set_transient( 'divio_notice', array( 'success', 'Sitemap Crawl Complete! All pages & paragraphs audited (Elementor templates excluded).' ), 60 );
		}
		$tab  = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$tabs = array( 'dashboard' => 'Dashboard', 'reports' => 'Step-by-Step Reports & PDF', 'technical-seo' => 'Technical SEO & PSI', 'architecture' => 'Orphans, Decay & Links', 'ai-citations' => 'Auto-Questions & AI Log', 'where-to-post' => 'Where to Post & Backlinks', 'site-kit' => 'Site Kit', 'spam-audit' => 'Spam & AI-Slop', 'settings' => 'Settings & Export' );
		$not  = get_transient( 'divio_notice' ); if ( $not ) { delete_transient( 'divio_notice' ); }
		$pdf_all = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf' ), 'divio_bw_pdf' );
		?>
		<style>.divio-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin:16px 0}.divio-card,.divio-box{background:#fff;border:1px solid #dcdcde;padding:16px;border-radius:4px;margin-bottom:16px}.divio-card{border-left:4px solid #2271b1}.divio-warn{border-left-color:#d63638}.divio-ok{border-left-color:#00a32a}.divio-num{font-size:24px;font-weight:700;margin:4px 0}.divio-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;color:#fff}.pill-red{background:#d63638}.pill-yellow{background:#dba617;color:#1d2327}.pill-green{background:#00a32a}.divio-list{margin:0;padding-left:16px}</style>
		<div class="wrap">
			<h1>SEO Starter Divio <small>v<?php echo esc_html( DIVIO_SEO_VERSION ); ?></small></h1>
			<?php if ( $not ) : ?><div class="notice notice-<?php echo esc_attr( $not[0] ); ?>"><p><?php echo esc_html( $not[1] ); ?></p></div><?php endif; ?>
			<nav class="nav-tab-wrapper"><?php foreach ( $tabs as $k => $lbl ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-starter-divio&tab=' . $k ) ); ?>" class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $lbl ); ?></a><?php endforeach; ?></nav>
			<div style="margin-top:16px;">
				<?php
				if ( 'reports' === $tab ) {
					$arch = get_option( 'divio_site_architecture', array() ); if ( ! is_array( $arch ) ) { $arch = array(); }
					$decay_map = array(); foreach ( Divio_Site_Kit::content_decay() as $d ) { $decay_map[ Divio_SEO_Plugin::norm_url( (string) $d['url'] ) ] = $d; }
					echo '<div class="divio-box" style="display:flex;gap:10px;flex-wrap:wrap"><form method="post">'; wp_nonce_field( 'divio_audit' );
					echo '<button name="divio_run_audit" class="button button-primary">Crawl All Sitemap Pages</button></form><a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary">Save Full Step-by-Step Black &amp; White PDF</a></div>';
					echo '<table class="widefat striped"><thead><tr><th>Page</th><th>Scores</th><th>Step-by-Step Fix Checklist (All Paragraphs Included)</th><th>PDF</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits( 1000 ) as $r ) {
						$steps = self::build_page_steps( $r, $arch, $decay_map );
						$pdf_one = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf&pid=' . $r->post_id ), 'divio_bw_pdf' );
						echo '<tr><td><strong><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></strong><br><small>' . esc_html( get_post_type( $r->post_id ) ) . '</small></td>';
						echo '<td>Content: ' . esc_html( $r->content_score ) . '<br>Spam: ' . esc_html( $r->spam_risk_score ) . '<br>AI: ' . esc_html( $r->ai_citation_score ) . '<br>In-Links: ' . esc_html( $r->incoming_links ) . '</td><td>';
						if ( empty( $steps ) ) { echo '<span style="color:#00a32a">PASS</span>'; } else { echo '<ol style="margin:0;padding-left:18px">'; foreach ( $steps as $st ) { echo '<li>' . esc_html( $st ) . '</li>'; } echo '</ol>'; }
						echo '</td><td><a href="' . esc_url( $pdf_one ) . '" target="_blank" class="button button-small">B&amp;W PDF</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'technical-seo' === $tab ) {
					$psi = get_transient( 'divio_psi_mobile' );
					echo '<div class="divio-box"><h2>Mobile PageSpeed Insights</h2><form method="post" style="margin-bottom:8px">'; wp_nonce_field( 'divio_psi' ); echo '<button name="divio_run_psi" class="button button-primary">Run Mobile PageSpeed Check Now</button></form>';
					if ( is_array( $psi ) && empty( $psi['error'] ) ) { echo '<p><strong>Score:</strong> ' . esc_html( $psi['score'] ) . '/100 | <strong>LCP:</strong> ' . esc_html( $psi['lcp'] ) . ' | <strong>TBT:</strong> ' . esc_html( $psi['tbt'] ) . ' | <strong>CLS:</strong> ' . esc_html( $psi['cls'] ) . '</p>'; }
					echo '</div><div class="divio-box"><h2>21-Point Technical SEO &amp; Trust Audit</h2><table class="widefat striped"><thead><tr><th>Check</th><th>Severity</th><th>Status</th><th>Step-by-Step How to Fix</th></tr></thead><tbody>';
					foreach ( Divio_Technical_SEO::run() as $c ) { $cls = 'PASS' === $c['sev'] ? 'pill-green' : ( 'MED' === $c['sev'] ? 'pill-yellow' : 'pill-red' ); echo '<tr><td><strong>' . esc_html( $c['label'] ) . '</strong></td><td>' . self::pill( $c['sev'], $cls ) . '</td><td>' . esc_html( $c['detail'] ) . '</td><td>' . esc_html( $c['how'] ) . '</td></tr>'; }
					echo '</tbody></table></div>';
				} elseif ( 'architecture' === $tab ) {
					$arch = get_option( 'divio_site_architecture', array() ); if ( ! is_array( $arch ) ) { $arch = array(); }
					$auds = Divio_DB::get_audits( 1000 ); $decay = Divio_Site_Kit::content_decay();
					echo '<div class="divio-box"><h2>Content Decay (Last 28d vs Prior 28d)</h2>';
					if ( empty( $decay ) ) { echo '<p>No decaying pages detected.</p>'; }
					else { echo '<table class="widefat striped"><thead><tr><th>URL</th><th>Prev Clicks</th><th>Now</th><th>Diff</th><th>Pos Shift</th></tr></thead><tbody>'; foreach ( $decay as $d ) { echo '<tr><td>' . esc_html( $d['url'] ) . '</td><td>' . esc_html( $d['prev_clicks'] ) . '</td><td>' . esc_html( $d['cur_clicks'] ) . '</td><td>' . esc_html( $d['click_diff'] ) . '</td><td>+' . esc_html( $d['pos_shift'] ) . '</td></tr>'; } echo '</tbody></table>'; }
					echo '</div><div class="divio-box"><h2>Internal Link Opportunities</h2><ul class="divio-list">';
					foreach ( ( $arch['link_opps'] ?? array() ) as $lo ) { echo '<li>On <strong><a href="' . esc_url( get_edit_post_link( $lo['source_id'] ) ) . '">' . esc_html( get_the_title( $lo['source_id'] ) ) . '</a></strong> -> link <code>' . esc_html( $lo['phrase'] ) . '</code> to ' . esc_html( $lo['target_url'] ) . '</li>'; }
					echo '</ul></div><div class="divio-box"><h2>Orphan Pages &amp; Cannibalization</h2><ul class="divio-list">';
					foreach ( $auds as $a ) { if ( 0 === (int) $a->incoming_links ) { echo '<li>[Orphan] <a href="' . esc_url( get_edit_post_link( $a->post_id ) ) . '">' . esc_html( get_the_title( $a->post_id ) ) . '</a></li>'; } }
					foreach ( ( $arch['cannibalization'] ?? array() ) as $sig => $ids ) { echo '<li>[Cannibalization: "' . esc_html( $sig ) . '"] IDs ' . esc_html( implode( ', ', $ids ) ) . '</li>'; }
					echo '</ul></div>';
				} elseif ( 'ai-citations' === $tab ) {
					$seed = sanitize_text_field( wp_unslash( $_GET['seed'] ?? '' ) ); $auto = Divio_AI_Questions::auto_find_all( $seed ); $log = get_option( 'divio_ai_log', array() );
					echo '<div class="divio-box"><h2>AI Crawler Hits &amp; Referral Traffic</h2><p><strong>Bots:</strong> ' . esc_html( ! empty( $log['bots'] ) ? wp_json_encode( $log['bots'] ) : 'None yet' ) . '<br><strong>Referrals:</strong> ' . esc_html( ! empty( $log['refs'] ) ? wp_json_encode( $log['refs'] ) : 'None yet' ) . '</p></div>';
					echo '<div class="divio-box"><h2>Auto-Discovered Questions (' . esc_html( implode( ', ', $auto['seeds'] ) ) . ')</h2><form method="post" style="margin-bottom:10px">'; wp_nonce_field( 'divio_rq' ); echo '<button name="divio_refresh_questions" class="button button-primary">Refresh Auto-Questions</button></form>';
					echo '<ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $auto['suggest'] ) ) . '</li></ul>';
					if ( $auto['reddit'] ) { echo '<h3>Live Reddit Questions</h3><ul class="divio-list">'; foreach ( $auto['reddit'] as $rq ) { echo '<li><a href="' . esc_url( $rq['url'] ) . '" target="_blank">' . esc_html( $rq['q'] ) . '</a> (' . esc_html( $rq['sub'] ) . ')</li>'; } echo '</ul>'; }
					echo '</div>';
				} elseif ( 'where-to-post' === $tab ) {
					$niche = sanitize_text_field( wp_unslash( $_GET['niche'] ?? '' ) ); $places = Divio_Link_Monitor::find_where_to_post( $niche );
					echo '<div class="divio-box"><h2>Where to Post (' . esc_html( $places['niche'] ) . ')</h2><form method="get"><input type="hidden" name="page" value="seo-starter-divio"><input type="hidden" name="tab" value="where-to-post"><input type="text" name="niche" class="regular-text" value="' . esc_attr( $niche ) . '"> <button class="button">Find Places</button></form>';
					echo '<h3>Guest Posts</h3><ul class="divio-list">'; foreach ( $places['guest_posts'] as $gp ) { echo '<li><a href="' . esc_url( $gp['url'] ) . '" target="_blank">' . esc_html( $gp['title'] ) . '</a></li>'; } echo '</ul>';
					echo '<h3>Reddit</h3><ul class="divio-list">'; foreach ( $places['reddit'] as $rd ) { echo '<li><a href="' . esc_url( $rd['url'] ) . '" target="_blank">' . esc_html( $rd['title'] ) . '</a> (' . esc_html( $rd['sub'] ) . ')</li>'; } echo '</ul>';
					echo '<h3>Web 2.0 / 3.0</h3><ul class="divio-list">'; foreach ( $places['tech_web20'] as $tw ) { echo '<li><strong>' . esc_html( $tw['platform'] ) . ':</strong> <a href="' . esc_url( $tw['url'] ) . '" target="_blank">' . esc_html( $tw['title'] ) . '</a></li>'; } echo '</ul></div>';
					echo '<div class="divio-box"><h2>Auto-Discovered Backlinks</h2><form method="post" style="margin-bottom:8px">'; wp_nonce_field( 'divio_disc' ); echo '<button name="divio_discover_links" class="button button-primary">Scan New Backlinks</button></form><ul class="divio-list">';
					foreach ( Divio_DB::get_links() as $l ) { echo '<li>[' . esc_html( strtoupper( $l->link_type ) ) . '] ' . esc_html( $l->source_url ) . ' (' . esc_html( $l->rel_type ) . ')</li>'; }
					echo '</ul></div>';
				} elseif ( 'site-kit' === $tab ) {
					$st = Divio_Site_Kit::status(); echo '<div class="divio-box"><h2>Google Site Kit</h2><p>' . esc_html( $st['msg'] ) . '</p>';
					if ( $st['sc'] || $st['ga'] ) { echo '<form method="post">'; wp_nonce_field( 'divio_sk' ); echo '<button name="divio_refresh_sk" class="button">Refresh Stats</button></form>'; } echo '</div>';
					if ( $st['sc'] ) { echo '<div class="divio-box"><h3>Search Console Top Queries</h3><table class="widefat striped"><thead><tr><th>Query</th><th>Clicks</th><th>Impr</th><th>CTR</th><th>Pos</th></tr></thead><tbody>'; foreach ( ( Divio_Site_Kit::sc_data( 'query', 28, 30 )['rows'] ?? array() ) as $r ) { echo '<tr><td>' . esc_html( $r['key'] ) . '</td><td>' . esc_html( $r['clicks'] ) . '</td><td>' . esc_html( $r['impressions'] ) . '</td><td>' . esc_html( $r['ctr'] ) . '%</td><td>' . esc_html( $r['position'] ) . '</td></tr>'; } echo '</tbody></table></div>'; }
					if ( $st['ga'] ) { echo '<div class="divio-box"><h3>GA4 Channels</h3><table class="widefat striped"><thead><tr><th>Channel</th><th>Sessions</th><th>Users</th><th>Views</th></tr></thead><tbody>'; foreach ( ( Divio_Site_Kit::ga_channels( 28 )['rows'] ?? array() ) as $r ) { echo '<tr><td>' . esc_html( $r['channel'] ) . '</td><td>' . esc_html( $r['sessions'] ) . '</td><td>' . esc_html( $r['users'] ) . '</td><td>' . esc_html( $r['views'] ) . '</td></tr>'; } echo '</tbody></table></div>'; }
				} elseif ( 'spam-audit' === $tab ) {
					echo '<table class="widefat striped"><thead><tr><th>Post</th><th>Spam Risk</th><th>Spam &amp; Unreviewed AI Flags</th><th>How to Fix</th><th>Noindex</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits( 1000 ) as $r ) {
						$fl = json_decode( (string) $r->spam_flags, true ) ?: array(); $rc = json_decode( (string) $r->recommendations, true ) ?: array();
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
					echo '<tr><th>Auto-Schema (Org/Article/FAQ)</th><td><input type="checkbox" name="auto_schema" value="1" ' . checked( ! empty( $s['auto_schema'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto IndexNow (Bing/ChatGPT)</th><td><input type="checkbox" name="auto_indexnow" value="1" ' . checked( ! isset( $s['auto_indexnow'] ) || ! empty( $s['auto_indexnow'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto Serve /llms.txt</th><td><input type="checkbox" name="auto_llms_txt" value="1" ' . checked( ! empty( $s['auto_llms_txt'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Auto-Catch Backlinks</th><td><input type="checkbox" name="auto_backlink_catch" value="1" ' . checked( ! isset( $s['auto_backlink_catch'] ) || ! empty( $s['auto_backlink_catch'] ), true, false ) . '></td></tr>';
					echo '<tr><th>Thin Word Limit</th><td><input type="number" name="thin_word_limit" value="' . esc_attr( $s['thin_word_limit'] ?? 250 ) . '"></td></tr>';
					echo '<tr><th>Affiliate Patterns</th><td><input type="text" name="affiliate_patterns" class="large-text" value="' . esc_attr( $s['affiliate_patterns'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>PageSpeed API Key (Optional)</th><td><input type="password" name="psi_api_key" class="regular-text" value="' . esc_attr( $s['psi_api_key'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Brand Prompt (Auto)</th><td><textarea name="brand_voice" rows="4" class="large-text">' . esc_textarea( $bv ) . '</textarea></td></tr>';
					echo '<tr><th>Update Manifest JSON</th><td><input type="url" name="update_manifest_url" class="large-text" value="' . esc_attr( $s['update_manifest_url'] ?? '' ) . '"></td></tr>';
					echo '</table><button name="divio_save_settings" class="button button-primary">Save Settings</button></form>';
				} else {
					$st = Divio_DB::get_summary(); $sk = Divio_Site_Kit::status(); $log = get_option( 'divio_ai_log', array() );
					echo '<div class="divio-cards">';
					echo '<div class="divio-card ' . ( $st['health'] >= 75 ? 'divio-ok' : 'divio-warn' ) . '"><h3>Site Health Score</h3><p class="divio-num">' . esc_html( $st['health'] ) . '/100</p><small>Sitemap pages: ' . esc_html( $st['audited'] ) . '</small></div>';
					echo '<div class="divio-card ' . ( $st['orphans'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>Orphan Pages</h3><p class="divio-num">' . esc_html( $st['orphans'] ) . '</p><small>0 incoming links</small></div>';
					echo '<div class="divio-card ' . ( $st['high_spam'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>Spam / Unreviewed AI</h3><p class="divio-num">' . esc_html( $st['high_spam'] ) . '</p><small>Content: ' . esc_html( $st['avg_content'] ) . ' | AI: ' . esc_html( $st['avg_ai'] ) . '</small></div>';
					echo '<div class="divio-card"><h3>AI Bots &amp; Refs</h3><p class="divio-num">' . esc_html( array_sum( $log['bots'] ?? array() ) ) . ' / ' . esc_html( array_sum( $log['refs'] ?? array() ) ) . '</p><small>' . esc_html( $sk['msg'] ) . '</small></div>';
					echo '</div><div class="divio-box"><h2>Crawl All Sitemap Pages &amp; Export Step-by-Step Report</h2><form method="post" style="display:inline-block;margin-right:10px">'; wp_nonce_field( 'divio_audit' ); echo '<button name="divio_run_audit" class="button button-primary button-hero">Crawl All Sitemap Pages</button></form>';
					echo '<a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary button-hero">Save Step-by-Step Black &amp; White PDF</a></div>';
				}
				?>
			</div>
		</div>
		<?php
	}
}
