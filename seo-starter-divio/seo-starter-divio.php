<?php
/**
 * Plugin Name: SEO Starter Divio
 * Description: 100% Read-Only 2026-2027 SEO Command Center: Zero-Traffic Rescue Blueprint, Keyword Planner + Gemini Strategy, GSC+GA4 Cross-Analysis, 23-Point Tech SEO, Elementor Reader, Run History, .MD Export & B&W PDF.
 * Version: 2.3.0
 * Author: Divio
 * Text Domain: seo-starter-divio
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DIVIO_SEO_VERSION', '2.3.0' );
define( 'DIVIO_SEO_FILE', __FILE__ );
define( 'DIVIO_SEO_BASENAME', plugin_basename( __FILE__ ) );

register_activation_hook( __FILE__, array( 'Divio_SEO_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Divio_SEO_Plugin', 'deactivate' ) );
register_uninstall_hook( __FILE__, array( 'Divio_SEO_Plugin', 'uninstall' ) );

final class Divio_SEO_Plugin {
	public static function init() {
		Divio_Cron::init();
		Divio_Updater::init();
		if ( is_admin() ) {
			Divio_Admin::init();
		} else {
			add_action( 'template_redirect', array( __CLASS__, 'track_frontend_signals' ) );
		}
	}

	public static function activate() {
		Divio_DB::create_tables();
		update_option( 'divio_db_version', DIVIO_SEO_VERSION );
		Divio_Cron::schedule();
		if ( false === get_option( 'divio_seo_settings' ) ) {
			update_option( 'divio_seo_settings', array(
				'auto_backlink_catch' => 0, 'thin_word_limit' => 250,
				'affiliate_patterns' => '/go/,/out/,/ref/,?aff=,amzn.to,bit.ly',
				'psi_api_key' => '', 'gemini_api_key' => '', 'gemini_model' => 'gemini-3.8-flash', 'update_manifest_url' => '',
			) );
		}
	}

	public static function deactivate() { Divio_Cron::unschedule(); }

	public static function uninstall() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) && ! current_user_can( 'delete_plugins' ) ) { return; }
		global $wpdb;
		Divio_Cron::unschedule();
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Divio_DB::table_links() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Divio_DB::table_audits() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Divio_DB::stage() );
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'divio_' ) . '%', $wpdb->esc_like( '_transient_divio_' ) . '%', $wpdb->esc_like( '_transient_timeout_divio_' ) . '%'
		) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_divio_' ) . '%' ) );
	}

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

	public static function track_frontend_signals() {
		$s = get_option( 'divio_seo_settings', array() );
		if ( empty( $s['auto_backlink_catch'] ) ) { return; }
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
			$log = get_option( 'divio_ai_log', array( 'bots' => array(), 'refs' => array(), 'monthly' => array(), 'ref_pages' => array() ) );
			if ( ! is_array( $log ) ) { $log = array( 'bots' => array(), 'refs' => array(), 'monthly' => array(), 'ref_pages' => array() ); }
			if ( $bot_hit ) { $log['bots'][ $bot_hit ] = ( $log['bots'][ $bot_hit ] ?? 0 ) + 1; }
			if ( $ai_ref ) {
				$ym = gmdate( 'Y-m' );
				$log['refs'][ $ai_ref ] = ( $log['refs'][ $ai_ref ] ?? 0 ) + 1;
				$log['monthly'][ $ym ]  = ( $log['monthly'][ $ym ] ?? 0 ) + 1;
				$log['ref_pages'][ $cur ] = ( $log['ref_pages'][ $cur ] ?? 0 ) + 1;
				if ( count( $log['ref_pages'] ) > 30 ) { arsort( $log['ref_pages'] ); $log['ref_pages'] = array_slice( $log['ref_pages'], 0, 30, true ); }
			}
			update_option( 'divio_ai_log', $log, false );
		}
		if ( ! $ref ) { return; }
		$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) ); $own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( ! $host || $host === $own ) { return; }
		foreach ( array( 'google.', 'bing.com', 'yahoo.com', 'duckduckgo.', 'baidu.', 'yandex.', 't.co', 'l.facebook.', 'l.instagram.' ) as $sk ) {
			if ( false !== strpos( $host, $sk ) ) { return; }
		}
		$q = get_option( 'divio_pending_referrers', array() ); if ( ! is_array( $q ) ) { $q = array(); }
		if ( count( $q ) < 30 && ! isset( $q[ $ref ] ) ) { $q[ $ref ] = $cur; update_option( 'divio_pending_referrers', $q, false ); }
	}
}
add_action( 'plugins_loaded', array( 'Divio_SEO_Plugin', 'init' ) );

class Divio_DB {
	public static function table_links(): string { global $wpdb; return $wpdb->prefix . 'divio_links'; }
	public static function table_audits(): string { global $wpdb; return $wpdb->prefix . 'divio_audits'; }
	public static function stage(): string { global $wpdb; return $wpdb->prefix . 'divio_audit_stage'; }
	public static function maybe_upgrade() {
		if ( DIVIO_SEO_VERSION !== get_option( 'divio_db_version' ) ) { self::create_tables(); Divio_Cron::schedule(); update_option( 'divio_db_version', DIVIO_SEO_VERSION ); }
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
		foreach ( array( $at, self::stage() ) as $table ) {
			dbDelta( "CREATE TABLE {$table} (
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
	}
	public static function publish( int $expected ): bool {
		global $wpdb; $live = self::table_audits(); $work = self::stage();
		if ( $expected < 1 || (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$work}" ) !== $expected ) { return false; }
		$cols = 'post_id,spam_risk_score,content_score,ai_citation_score,seo_title,meta_desc,incoming_links,outgoing_internal,spam_flags,content_flags,paragraph_edits,recommendations,audited_at';
		$st = ( ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE ) ? $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $live ) ) : null;
		$tx = $st && 'innodb' === strtolower( (string) $st->Engine );
		if ( $tx && false === $wpdb->query( 'START TRANSACTION' ) ) { $tx = false; }
		$ok = false;
		try {
			if ( false === $wpdb->query( "DELETE FROM {$live}" ) ) { return false; }
			if ( false === $wpdb->query( "INSERT INTO {$live} ({$cols}) SELECT {$cols} FROM {$work}" ) ) { return false; }
			if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$live}" ) !== $expected ) { return false; }
			$ok = $tx ? ( false !== $wpdb->query( 'COMMIT' ) ) : true; return $ok;
		} finally { if ( $tx && ! $ok ) { $wpdb->query( 'ROLLBACK' ); } }
	}
	public static function link_exists( string $src ): bool { global $wpdb; return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_links() . ' WHERE source_url = %s LIMIT 1', esc_url_raw( $src ) ) ); }
	public static function insert_link( string $src, string $tgt, string $type ): int {
		global $wpdb; $src = esc_url_raw( $src ); if ( ! $src || self::link_exists( $src ) ) { return 0; }
		$allowed = array( 'web20', 'web30', 'guest_post', 'parasite', 'directory', 'other' );
		$wpdb->insert( self::table_links(), array( 'source_url' => $src, 'target_url' => esc_url_raw( $tgt ), 'link_type' => in_array( $type, $allowed, true ) ? $type : 'other', 'created_at' => current_time( 'mysql' ) ), array( '%s', '%s', '%s', '%s' ) );
		return (int) $wpdb->insert_id;
	}
	public static function delete_link( int $id ) { global $wpdb; $wpdb->delete( self::table_links(), array( 'id' => $id ), array( '%d' ) ); }
	public static function get_links(): array { global $wpdb; return $wpdb->get_results( 'SELECT * FROM ' . self::table_links() . ' ORDER BY id DESC' ) ?: array(); }
	public static function update_link_check( int $id, int $status, int $found, string $rel, string $anchor ) {
		global $wpdb; $wpdb->update( self::table_links(), array( 'last_status' => $status, 'link_found' => $found, 'rel_type' => sanitize_text_field( $rel ), 'anchor_text' => sanitize_text_field( Divio_SEO_Plugin::ssub( $anchor, 0, 250 ) ), 'last_checked' => current_time( 'mysql' ) ), array( 'id' => $id ), array( '%d', '%d', '%s', '%s', '%s' ), array( '%d' ) );
	}
	public static function save_audit( int $pid, int $spam, int $content, int $ai, string $title, string $desc, int $out_int, array $sf, array $cf, array $pe, array $recs ) {
		global $wpdb;
		return false !== $wpdb->replace( self::stage(), array(
			'post_id' => $pid, 'spam_risk_score' => max( 0, min( 100, $spam ) ), 'content_score' => max( 0, min( 100, $content ) ),
			'ai_citation_score' => max( 0, min( 100, $ai ) ), 'seo_title' => Divio_SEO_Plugin::ssub( $title, 0, 250 ), 'meta_desc' => Divio_SEO_Plugin::ssub( $desc, 0, 315 ),
			'outgoing_internal' => $out_int, 'spam_flags' => wp_json_encode( $sf ), 'content_flags' => wp_json_encode( $cf ),
			'paragraph_edits' => wp_json_encode( $pe ), 'recommendations' => wp_json_encode( $recs ), 'audited_at' => current_time( 'mysql' ),
		), array( '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ) );
	}
	public static function get_audits( int $limit = 1000, int $pid = 0, bool $staged = false ): array {
		global $wpdb; $t = $staged ? self::stage() : self::table_audits();
		$res = $pid > 0 ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE post_id = %d", $pid ) ) : $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY spam_risk_score DESC, content_score ASC LIMIT %d", $limit ) );
		return is_array( $res ) ? $res : array();
	}
	public static function update_incoming_counts( array $counts ): bool {
		global $wpdb;
		foreach ( $counts as $pid => $cnt ) { if ( false === $wpdb->update( self::stage(), array( 'incoming_links' => (int) $cnt ), array( 'post_id' => (int) $pid ), array( '%d' ), array( '%d' ) ) ) { return false; } }
		return true;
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
	public static function clear_cache() { delete_transient( 'divio_sk_sc_query' ); delete_transient( 'divio_sk_sc_page' ); delete_transient( 'divio_sk_ga_channels' ); delete_transient( 'divio_sk_ga_bounce' ); delete_transient( 'divio_sk_decay' ); }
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
			$u = $p['key']; $nc = $cmap[ $u ]['clicks'] ?? 0; $np = $cmap[ $u ]['position'] ?? 99; $dc = $nc - $p['clicks']; $dp = round( $np - $p['position'], 1 );
			if ( ( $p['clicks'] >= 8 && $dc <= -3 && ( $dc / $p['clicks'] ) <= -0.20 ) || ( $p['impressions'] >= 50 && $dp >= 2.0 ) ) {
				$decay[] = array( 'url' => $u, 'prev_clicks' => $p['clicks'], 'cur_clicks' => $nc, 'click_diff' => $dc, 'pos_shift' => $dp );
			}
		}
		usort( $decay, function ( $a, $b ) { return $a['click_diff'] <=> $b['click_diff']; } );
		$decay = array_slice( $decay, 0, 25 ); set_transient( 'divio_sk_decay', $decay, 30 * MINUTE_IN_SECONDS ); return $decay;
	}
	public static function cross_analysis(): array {
		$q_rows = self::sc_data( 'query', 28, 120 )['rows'] ?? array();
		$p_rows = self::sc_data( 'page', 28, 120 )['rows'] ?? array();
		$tot_imp = 0; $tot_clk = 0; $strike = array(); $low_ctr = array();
		foreach ( $q_rows as $q ) {
			$tot_imp += $q['impressions']; $tot_clk += $q['clicks'];
			if ( $q['position'] >= 4 && $q['position'] <= 15 && $q['impressions'] >= 20 ) { $strike[] = $q; }
		}
		foreach ( $p_rows as $p ) { if ( $p['impressions'] >= 80 && $p['ctr'] < 2.0 ) { $low_ctr[] = $p; } }
		$high_bounce = array();
		if ( self::is_active() && function_exists( 'rest_do_request' ) ) {
			if ( ! is_array( $ga = get_transient( 'divio_sk_ga_bounce' ) ) ) {
				$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/analytics-4/data/report' );
				$req->set_query_params( array( 'startDate' => gmdate( 'Y-m-d', strtotime( '-28 days' ) ), 'endDate' => gmdate( 'Y-m-d', strtotime( '-1 day' ) ), 'metrics' => array( array( 'name' => 'sessions' ), array( 'name' => 'bounceRate' ) ), 'dimensions' => array( array( 'name' => 'pagePath' ) ), 'limit' => 50 ) );
				$res = rest_do_request( $req ); $ga = array();
				if ( ! $res->is_error() ) {
					foreach ( ( json_decode( wp_json_encode( $res->get_data() ), true )['rows'] ?? array() ) as $r ) {
						$ses = (int) ( $r['metricValues'][0]['value'] ?? 0 ); $br = round( ( (float) ( $r['metricValues'][1]['value'] ?? 0 ) ) * 100, 1 );
						if ( $ses >= 10 && $br >= 65 ) { $ga[] = array( 'path' => $r['dimensionValues'][0]['value'] ?? '/', 'sessions' => $ses, 'bounce' => $br ); }
					}
				}
				set_transient( 'divio_sk_ga_bounce', $ga, 20 * MINUTE_IN_SECONDS );
			}
			$high_bounce = $ga;
		}
		return array( 'zero_traffic' => ( 0 === $tot_imp || 0 === $tot_clk ), 'impressions' => $tot_imp, 'clicks' => $tot_clk, 'striking' => array_slice( $strike, 0, 15 ), 'low_ctr' => array_slice( $low_ctr, 0, 15 ), 'high_bounce' => array_slice( $high_bounce, 0, 15 ) );
	}
}

final class Divio_Schema {
	const ARTICLES = array( 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle' );
	const PAGE_TYPES = array( 'FAQPage', 'Service', 'Product', 'Event', 'HowTo', 'Recipe', 'AboutPage', 'ContactPage', 'CollectionPage', 'ProfilePage', 'MedicalWebPage' );
	const OTHER_TYPES = array( 'WebPage', 'WebSite', 'Organization', 'Person', 'LocalBusiness', 'Corporation', 'Store', 'Restaurant', 'ProfessionalService', 'OnlineStore', 'VideoObject', 'Course', 'SoftwareApplication', 'ItemList', 'QAPage', 'Review', 'Blog' );
	public static function text( $s ): string {
		if ( ! is_string( $s ) ) { return ''; }
		return trim( (string) preg_replace( '/[\s\p{Z}]+/u', ' ', html_entity_decode( wp_strip_all_tags( preg_replace( '~<(?:br|/?(?:p|div|li|h[1-6]|summary|details|tr|td))\b[^>]*>~i', ' ', $s ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
	private static function types( array $n ): array {
		$out = array(); foreach ( (array) ( $n['@type'] ?? array() ) as $t ) { if ( is_string( $t ) && preg_match( '~^(?:https?://schema\.org/)?([A-Za-z][A-Za-z0-9]*)$~D', $t, $m ) ) { $out[] = $m[1]; } }
		return array_unique( $out );
	}
	private static function read_tags( string $html, array &$og, array &$scripts ): bool {
		if ( '' === trim( $html ) ) { return false; }
		if ( method_exists( 'WP_HTML_Tag_Processor', 'get_modifiable_text' ) ) {
			$tags = new WP_HTML_Tag_Processor( $html ); $skip = 0;
			while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
				$tag = $tags->get_tag();
				if ( 'TEMPLATE' === $tag || 'NOSCRIPT' === $tag ) { $skip = max( 0, $skip + ( $tags->is_tag_closer() ? -1 : 1 ) ); continue; }
				if ( $skip || $tags->is_tag_closer() ) { continue; }
				if ( 'SCRIPT' === $tag && is_string( $tp = $tags->get_attribute( 'type' ) ) && 'application/ld+json' === strtolower( trim( explode( ';', $tp, 2 )[0] ) ) ) { $scripts[] = $tags->get_modifiable_text(); }
				elseif ( 'META' === $tag && '' !== trim( (string) $tags->get_attribute( 'content' ) ) ) { $og[ strtolower( (string) $tags->get_attribute( 'property' ) ) ] = true; }
			}
			return ! $tags->paused_at_incomplete_token();
		}
		if ( ! class_exists( 'DOMDocument' ) || ! class_exists( 'DOMXPath' ) ) { return false; }
		$dom = new DOMDocument(); if ( ! $dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) { return false; }
		if ( $res = ( new DOMXPath( $dom ) )->query( '//*[self::meta or self::script][not(ancestor::template or ancestor::noscript)]' ) ) {
			foreach ( $res as $tag ) {
				if ( 'script' === $tag->tagName && 'application/ld+json' === strtolower( trim( explode( ';', $tag->getAttribute( 'type' ), 2 )[0] ) ) ) { $scripts[] = $tag->textContent; }
				elseif ( 'meta' === $tag->tagName && '' !== trim( $tag->getAttribute( 'content' ) ) ) { $og[ strtolower( $tag->getAttribute( 'property' ) ) ] = true; }
			}
		}
		return true;
	}
	private static function context( $c ): bool {
		if ( is_string( $c ) ) { return (bool) preg_match( '~^https?://(?:www\.)?schema\.org/?$~iD', $c ); }
		if ( is_object( $c ) ) { return self::context( $c->{'@vocab'} ?? null ); }
		if ( is_array( $c ) ) { foreach ( $c as $i ) { if ( self::context( $i ) ) { return true; } } }
		return false;
	}
	private static function nodes( $data, bool $ctx, array &$nodes, array &$issues, int $depth = 0 ) {
		if ( $depth > 15 ) { return; }
		if ( is_array( $data ) && $data ) { foreach ( $data as $i ) { self::nodes( $i, $ctx, $nodes, $issues, $depth + 1 ); } return; }
		if ( ! is_object( $data ) ) { $issues[] = 'Empty or non-object JSON-LD'; return; }
		$n = (array) $data; if ( array_key_exists( '@context', $n ) ) { $ctx = self::context( $n['@context'] ); }
		if ( isset( $n['@graph'] ) ) { self::nodes( $n['@graph'], $ctx, $nodes, $issues, $depth + 1 ); }
		if ( isset( $n['@type'] ) && ! is_object( $n['@type'] ) && $ctx && self::types( $n ) ) { $nodes[] = $n; }
		elseif ( ! isset( $n['@graph'] ) && ! ( $ctx && isset( $n['@id'] ) && 1 === count( $n ) ) ) { $issues[] = 'Missing Schema.org context or type'; }
	}
	public static function inspect( string $html ): array {
		$og = $scripts = $issues = $nodes = $types = array(); $read = self::read_tags( $html, $og, $scripts );
		foreach ( $scripts as $code ) {
			$doc = json_decode( trim( $code ), false, 64 );
			if ( JSON_ERROR_NONE !== json_last_error() ) { $issues[] = 'Malformed JSON-LD'; continue; }
			self::nodes( $doc, false, $nodes, $issues );
		}
		$faqs = 0;
		foreach ( $nodes as $n ) {
			foreach ( self::types( $n ) as $type ) {
				if ( 'FAQPage' === $type ) { ++$faqs; }
				elseif ( in_array( $type, self::ARTICLES, true ) && '' === self::text( $n['headline'] ?? '' ) ) { $issues[] = 'Article without headline'; continue; }
				elseif ( ! in_array( $type, self::OTHER_TYPES, true ) && ! in_array( $type, self::PAGE_TYPES, true ) && ! in_array( $type, self::ARTICLES, true ) ) { continue; }
				$types[ $type ] = true;
			}
		}
		if ( $faqs > 1 ) { $issues[] = 'Multiple FAQPage nodes'; }
		if ( ! $read ) { $issues[] = 'HTML unavailable or incomplete'; }
		return array( 'read' => $read, 'og' => isset( $og['og:title'], $og['og:image'] ), 'types' => array_keys( $types ), 'has_faq' => $faqs > 0, 'issues' => array_unique( $issues ), 'scripts' => count( $scripts ) );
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

	public static function run( bool $force = false ): array {
		if ( ! $force && is_array( $cached = get_transient( 'divio_tech_cache' ) ) ) { return $cached; }
		$checks = array();
		$pub = ( '1' === (string) get_option( 'blog_public' ) );
		$checks[] = array( 'sev' => $pub ? 'PASS' : 'CRITICAL', 'label' => '1. Search Engine Visibility', 'detail' => $pub ? 'Allowed' : 'Blocked in Settings -> Reading!', 'how' => $pub ? 'OK.' : 'Step: Settings -> Reading -> Uncheck Discourage search engines.' );
		$ssl = ( 0 === strpos( home_url(), 'https://' ) && 0 === strpos( site_url(), 'https://' ) );
		$checks[] = array( 'sev' => $ssl ? 'PASS' : 'CRITICAL', 'label' => '2. HTTPS / SSL URLs', 'detail' => home_url(), 'how' => $ssl ? 'OK.' : 'Step: Settings -> General -> Set both URLs to https://.' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST ); $alt = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : 'www.' . $host;
		$ares = wp_remote_head( 'https://' . $alt . '/', array( 'timeout' => 2, 'redirection' => 0 ) ); $ac = is_wp_error( $ares ) ? 0 : (int) wp_remote_retrieve_response_code( $ares );
		$wok = ( $ac >= 301 && $ac <= 308 ) || 0 === $ac;
		$checks[] = array( 'sev' => $wok ? 'PASS' : 'HIGH', 'label' => '3. WWW vs Non-WWW Redirect', 'detail' => "https://{$alt}/ -> HTTP {$ac}", 'how' => $wok ? 'OK.' : "Step: Add 301 redirect from {$alt} to {$host}." );
		$perm = (string) get_option( 'permalink_structure' );
		$checks[] = array( 'sev' => $perm ? 'PASS' : 'CRITICAL', 'label' => '4. Permalink Structure', 'detail' => $perm ?: 'Plain ?p=123', 'how' => $perm ? 'OK.' : 'Step: Settings -> Permalinks -> Post name.' );
		$rr = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 4 ) ); $rc = is_wp_error( $rr ) ? 0 : (int) wp_remote_retrieve_response_code( $rr ); $rb = is_wp_error( $rr ) ? '' : (string) wp_remote_retrieve_body( $rr );
		$dis = (bool) preg_match( '/Disallow:\s*\/\s*$/mi', $rb ); $blk = (bool) preg_match( '/Disallow:\s*\/wp-(content|includes)/i', $rb ); $hsm = ( false !== stripos( $rb, 'sitemap:' ) );
		$checks[] = array( 'sev' => ( 200 === $rc && ! $dis && ! $blk ) ? ( $hsm ? 'PASS' : 'MED' ) : 'CRITICAL', 'label' => '5. robots.txt & Asset Crawlability', 'detail' => "HTTP {$rc}" . ( $dis ? ' | BLOCKS ROOT!' : '' ) . ( $blk ? ' | Blocks CSS/JS!' : '' ), 'how' => $dis ? 'Step: Remove Disallow: / in Yoast/RankMath.' : ( $hsm ? 'OK.' : 'Step: Add Sitemap: ' . home_url( '/sitemap_index.xml' ) ) );
		$blocked_ai = array();
		foreach ( array( 'Googlebot', 'OAI-SearchBot', 'PerplexityBot', 'Claude-SearchBot', 'GPTBot' ) as $bot ) { if ( preg_match( '/User-agent:\s*' . preg_quote( $bot, '/' ) . '\s*[\r\n]+Disallow:\s*\/\s*$/mi', $rb ) ) { $blocked_ai[] = $bot; } }
		$checks[] = array( 'sev' => empty( $blocked_ai ) ? 'PASS' : 'HIGH', 'label' => '6. AI Retrieval Bots in robots.txt', 'detail' => empty( $blocked_ai ) ? 'OAI-SearchBot, PerplexityBot, Claude-SearchBot & Googlebot allowed' : 'Blocked: ' . implode( ', ', $blocked_ai ), 'how' => empty( $blocked_ai ) ? 'OK.' : 'Step: Allow AI search bots in robots.txt.' );
		$lr = wp_remote_get( home_url( '/llms.txt' ), array( 'timeout' => 3 ) ); $lc = is_wp_error( $lr ) ? 0 : (int) wp_remote_retrieve_response_code( $lr );
		$checks[] = array( 'sev' => 'PASS', 'label' => '7. /llms.txt Status (Low Priority)', 'detail' => 200 === $lc ? 'Present (Google & major LLMs ignore it)' : 'Not present (not required)', 'how' => 'Focus on homepage clarity, footer signals & visible FAQs instead.' );
		$sm_ok = false; $sm_u = ''; $sm_cnt = 0;
		foreach ( array( '/sitemap_index.xml', '/wp-sitemap.xml', '/sitemap.xml' ) as $cand ) {
			$sr = wp_remote_get( home_url( $cand ), array( 'timeout' => 5 ) );
			if ( ! is_wp_error( $sr ) && 200 === (int) wp_remote_retrieve_response_code( $sr ) ) { $sb = (string) wp_remote_retrieve_body( $sr ); if ( false !== strpos( $sb, '<urlset' ) || false !== strpos( $sb, '<sitemap' ) ) { $sm_ok = true; $sm_u = home_url( $cand ); $sm_cnt = substr_count( $sb, '<loc>' ); break; } }
		}
		$checks[] = array( 'sev' => $sm_ok ? 'PASS' : 'CRITICAL', 'label' => '8. XML Sitemap', 'detail' => $sm_ok ? "{$sm_u} ({$sm_cnt} entries)" : 'Missing', 'how' => $sm_ok ? 'Verify submitted in Search Console.' : 'Step: Enable XML Sitemaps in Yoast/RankMath.' );
		$trust = array( 'about' => false, 'contact' => false, 'privacy' => false );
		foreach ( ( get_pages( array( 'post_status' => 'publish' ) ) ?: array() ) as $pg ) {
			$st = strtolower( $pg->post_name . ' ' . $pg->post_title );
			if ( false !== strpos( $st, 'about' ) ) { $trust['about'] = true; }
			if ( false !== strpos( $st, 'contact' ) ) { $trust['contact'] = true; }
			if ( false !== strpos( $st, 'privacy' ) ) { $trust['privacy'] = true; }
		}
		$miss_tr = array_keys( array_filter( $trust, function ( $v ) { return ! $v; } ) );
		$checks[] = array( 'sev' => empty( $miss_tr ) ? 'PASS' : 'HIGH', 'label' => '9. E-E-A-T Trust Pages', 'detail' => empty( $miss_tr ) ? 'About, Contact & Privacy live' : 'Missing: ' . implode( ', ', $miss_tr ), 'how' => empty( $miss_tr ) ? 'OK.' : 'Step: Publish About Us, Contact & Privacy Policy pages.' );
		$total_tags = Divio_SEO_Plugin::term_count( 'post_tag', false );
		$checks[] = array( 'sev' => $total_tags > 40 ? 'MED' : 'PASS', 'label' => '10. WordPress Tag Archive Bloat', 'detail' => "{$total_tags} tags", 'how' => $total_tags > 40 ? 'Step: Delete 1-post tags & noindex /tag/ archives.' : 'Clean.' );
		$t0 = microtime( true ); $hr = wp_remote_get( home_url( '/' ), array( 'timeout' => 6 ) ); $ms = round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! is_wp_error( $hr ) && 200 === (int) wp_remote_retrieve_response_code( $hr ) ) {
			$html = (string) wp_remote_retrieve_body( $hr ); $hdrs = wp_remote_retrieve_headers( $hr ); $kb = round( strlen( $html ) / 1024, 1 );
			$enc = $hdrs['content-encoding'] ?? ''; $cch = ( $hdrs['x-litespeed-cache'] ?? '' ) . ( $hdrs['cf-cache-status'] ?? '' ) . ( $hdrs['cache-control'] ?? '' );
			$checks[] = array( 'sev' => $ms < 600 ? 'PASS' : ( $ms < 1400 ? 'MED' : 'HIGH' ), 'label' => '11. Server TTFB & HTML Size', 'detail' => "{$ms} ms | {$kb} KB", 'how' => $ms < 600 ? 'Fast.' : 'Step: Enable page caching + Cloudflare CDN.' );
			$checks[] = array( 'sev' => $enc ? 'PASS' : 'MED', 'label' => '12. Gzip / Brotli Compression', 'detail' => $enc ?: 'Not detected', 'how' => $enc ? 'OK.' : 'Step: Enable Gzip/Brotli.' );
			$checks[] = array( 'sev' => ( false !== stripos( $cch, 'hit' ) || false !== stripos( $cch, 'max-age' ) ) ? 'PASS' : 'MED', 'label' => '13. Cache Headers', 'detail' => $cch ?: 'None', 'how' => 'Step: Set page & browser cache headers.' );
			$mixed = preg_match_all( '#(src|href)=["\']http://[^"\']+#i', $html );
			$checks[] = array( 'sev' => 0 === $mixed ? 'PASS' : 'HIGH', 'label' => '14. Mixed Content (http://)', 'detail' => $mixed ? "{$mixed} insecure URLs" : 'Clean', 'how' => $mixed ? 'Step: Replace http:// with https://.' : 'OK.' );
			$vp = (bool) preg_match( '/<meta[^>]+name=["\']viewport["\']/i', $html );
			$checks[] = array( 'sev' => $vp ? 'PASS' : 'CRITICAL', 'label' => '15. Mobile Viewport Tag', 'detail' => $vp ? 'Present' : 'Missing!', 'how' => $vp ? 'OK.' : 'Step: Add viewport meta tag.' );
			$can = (bool) preg_match( '/<link[^>]+rel=["\']canonical["\']/i', $html ); $noind = (bool) preg_match( '/<meta[^>]+name=["\']robots["\'][^>]+noindex/i', $html );
			$checks[] = array( 'sev' => ( $can && ! $noind ) ? 'PASS' : 'CRITICAL', 'label' => '16. Canonical & Robots Meta', 'detail' => 'Canonical: ' . ( $can ? 'Yes' : 'No' ) . ' | Noindex: ' . ( $noind ? 'YES' : 'No' ), 'how' => $noind ? 'Step: Remove noindex in Yoast/RankMath!' : 'OK.' );
			$h1c = preg_match_all( '/<h1\b/i', $html );
			$checks[] = array( 'sev' => 1 === $h1c ? 'PASS' : 'HIGH', 'label' => '17. Homepage H1 Count', 'detail' => "{$h1c} <h1> tag(s)", 'how' => 1 === $h1c ? 'OK.' : 'Step: Edit homepage so exactly 1 <h1> exists.' );
			$hero_lazy = (bool) preg_match( '/<img\b[^>]*loading=["\']lazy["\']/i', substr( $html, 0, 25000 ) );
			$checks[] = array( 'sev' => $hero_lazy ? 'HIGH' : 'PASS', 'label' => '18. Hero Image LCP Trap', 'detail' => $hero_lazy ? 'First image has loading="lazy"' : 'Clear', 'how' => $hero_lazy ? 'Step: Disable lazy-load on top hero image & add fetchpriority="high".' : 'OK.' );
			$r = Divio_Schema::inspect( $html );
			$checks[] = array( 'sev' => $r['og'] ? 'PASS' : 'MED', 'label' => '19. Open Graph Tags', 'detail' => $r['og'] ? 'Title & image present' : 'Missing og:title/image', 'how' => $r['og'] ? 'OK.' : 'Step: Set Featured Image & Social OG in Yoast/RankMath.' );
			$checks[] = array( 'sev' => ( $r['types'] && ! $r['issues'] ) ? 'PASS' : 'MED', 'label' => '20. JSON-LD Schema (Read-Only)', 'detail' => $r['types'] ? implode( ', ', $r['types'] ) : 'None detected', 'how' => ( $r['types'] && ! $r['issues'] ) ? 'OK.' : 'Step: Configure Organization/WebSite schema in Yoast/RankMath.' );
			$body_clean = preg_replace( '#<(header|footer|nav|script|style)[^>]*>.*?</\1>#is', ' ', $html );
			$home_wc    = str_word_count( wp_strip_all_tags( $body_clean ) );
			$checks[] = array( 'sev' => $home_wc >= 80 ? 'PASS' : 'HIGH', 'label' => '21. LLM Homepage Clarity (Body Copy)', 'detail' => "{$home_wc} body words outside nav/footer", 'how' => $home_wc >= 80 ? 'OK.' : 'Step: Write clear body copy on homepage explaining WHO you serve & WHAT you do.' );
			preg_match( '#<footer\b[^>]*>(.*?)</footer>#is', $html, $fm );
			$fwc = ! empty( $fm[1] ) ? str_word_count( wp_strip_all_tags( $fm[1] ) ) : 0;
			$checks[] = array( 'sev' => $fwc >= 20 ? 'PASS' : 'MED', 'label' => '22. Footer Brand & Service Signals (LLMs)', 'detail' => "{$fwc} words in <footer>", 'how' => $fwc >= 20 ? 'OK.' : 'Step: Add short brand summary, services & contact details in your footer.' );
		} else {
			$checks[] = array( 'sev' => 'MED', 'label' => '11-22. Homepage HTML Checks', 'detail' => 'Loopback HTML fetch blocked/timed out', 'how' => 'Run Google Rich Results Test & PageSpeed Insights externally.' );
		}
		$dbg = defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY && defined( 'WP_DEBUG' ) && WP_DEBUG;
		$checks[] = array( 'sev' => $dbg ? 'HIGH' : 'PASS', 'label' => '23. WP_DEBUG_DISPLAY', 'detail' => $dbg ? 'ON' : 'Off', 'how' => $dbg ? 'Step: Set WP_DEBUG_DISPLAY false in wp-config.php.' : 'OK.' );
		set_transient( 'divio_tech_cache', $checks, 10 * MINUTE_IN_SECONDS );
		return $checks;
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
			foreach ( Divio_SEO_Plugin::term_names( 'category', 2, true ) as $cat ) { if ( 'uncategorized' !== strtolower( $cat ) && ! in_array( $cat, $seeds, true ) ) { $seeds[] = $cat; } }
		}
		$seeds = array_slice( array_values( array_unique( array_filter( $seeds ) ) ), 0, 2 ); $main_q = $seeds[0] ?? get_bloginfo( 'name' );
		$suggest = array();
		foreach ( array( 'how ', 'what ', 'why ', 'best ' ) as $p ) {
			$res = wp_remote_get( 'https://suggestqueries.google.com/complete/search?client=firefox&q=' . rawurlencode( $p . $main_q ), array( 'timeout' => 3 ) );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
				foreach ( array_slice( $j[1] ?? array(), 0, 6 ) as $sug ) { $suggest[ strtolower( trim( (string) $sug ) ) ] = trim( (string) $sug ); }
			}
		}
		$reddit_q = array();
		$red = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $main_q ) . '&sort=relevance&limit=15', array( 'timeout' => 4, 'user-agent' => 'WordPress/SEODivio-2.3 (+' . home_url() . ')' ) );
		if ( ! is_wp_error( $red ) && 200 === (int) wp_remote_retrieve_response_code( $red ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $red ), true )['data']['children'] ?? array() ) as $ch ) {
				$t = trim( (string) ( $ch['data']['title'] ?? '' ) ); if ( $t && preg_match( '/\?$|^(how|what|why|when|where|which|can|does|is|should|best)\b/i', $t ) ) { $reddit_q[] = array( 'q' => $t, 'sub' => 'r/' . ( $ch['data']['subreddit'] ?? '' ), 'url' => 'https://www.reddit.com' . ( $ch['data']['permalink'] ?? '' ) ); }
			}
		}
		$sc_ext = self::extract( Divio_Site_Kit::sc_data( 'query', 28, 80 )['rows'] ?? array() );
		$out = array( 'seeds' => $seeds, 'sc' => $sc_ext['questions'], 'wins' => $sc_ext['quick_wins'], 'suggest' => array_slice( array_values( $suggest ), 0, 25 ), 'reddit' => array_slice( $reddit_q, 0, 10 ) );
		set_transient( $ck, $out, 6 * HOUR_IN_SECONDS ); return $out;
	}
	public static function readiness( WP_Post $post, string $html, ?array $schema = null ): array {
		$score = 0; $notes = array(); $txt = strtolower( wp_strip_all_tags( $html ) );
		if ( preg_match( '/<h[23][^>]*>[^<]*(\?|^(how|what|why|when|best|which)\b)/im', $html ) ) { $score += 15; } else { $notes[] = 'AI CITATION: Rewrite main H2/H3 subheadings as clear user questions.'; }
		$concise = false;
		if ( preg_match_all( '/<p[^>]*>(.*?)<\/p>/is', $html, $pm ) ) { foreach ( $pm[1] as $pt ) { $wc = str_word_count( wp_strip_all_tags( $pt ) ); if ( $wc >= 28 && $wc <= 75 ) { $concise = true; break; } } }
		if ( $concise ) { $score += 20; } else { $notes[] = 'AI CITATION: Add a 35-65 word direct answer / TL;DR under your first heading.'; }
		if ( preg_match( '/<(ul|ol|table)\b/i', $html ) ) { $score += 15; } else { $notes[] = 'AI CITATION: Add a bulleted summary list or comparison table.'; }
		$fan = 0; foreach ( array( '/\b(cost|price|pricing|fee|free)\b/', '/\b(pros|cons|advantage|limitation)\b/', '/\b(step|how to|setup|install)\b/', '/\b(vs|versus|compare|alternative)\b/' ) as $pat ) { if ( preg_match( $pat, $txt ) ) { ++$fan; } }
		if ( $fan >= 2 ) { $score += 20; } else { $notes[] = 'QUERY FAN-OUT: Add sections for pricing/cost, pros & cons, steps, or comparisons.'; }
		if ( preg_match( '/(youtube\.com\/embed|youtu\.be|youtube\.com\/watch)/i', $html ) ) { $score += 10; }
		elseif ( str_word_count( $txt ) > 450 ) { $notes[] = 'MULTIMODAL (29.5% AI Overview Boost): Embed a relevant YouTube video + key takeaways.'; }
		if ( $schema && empty( $schema['read'] ) ) { $notes[] = 'SCHEMA CHECK: Loopback unavailable; verify JSON-LD in Rich Results Test.'; }
		elseif ( $schema && ! empty( $schema['issues'] ) ) { $notes[] = 'SCHEMA FIX (Yoast/RankMath): ' . implode( ' | ', $schema['issues'] ); }
		elseif ( $schema && ! empty( $schema['types'] ) ) { $score += 10; }
		else { $notes[] = 'SCHEMA FIX (Yoast/RankMath): Enable Article/FAQPage schema matching visible content.'; }
		$ts = strtotime( $post->post_modified_gmt );
		if ( $ts && $ts > 0 && floor( ( time() - $ts ) / DAY_IN_SECONDS ) <= 180 ) { $score += 10; } else { $notes[] = 'FRESHNESS: Update facts, screenshots & examples (>180 days old).'; }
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

	public static function parse_keyword_csv( string $raw ): array {
		if ( '' === trim( $raw ) ) { return array(); }
		if ( 0 === strncmp( $raw, "\xFF\xFE", 2 ) || 0 === strncmp( $raw, "\xFE\xFF", 2 ) ) {
			if ( function_exists( 'mb_convert_encoding' ) ) { $raw = mb_convert_encoding( substr( $raw, 2 ), 'UTF-8', 'UTF-16LE' ); }
			elseif ( function_exists( 'iconv' ) ) { $raw = (string) iconv( 'UTF-16', 'UTF-8//IGNORE', $raw ); }
		}
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw ); $out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line ); if ( ! $line ) { continue; }
			$cols = str_getcsv( $line, ( false !== strpos( $line, "\t" ) ) ? "\t" : ',' );
			$kw   = trim( (string) ( $cols[0] ?? '' ) );
			if ( ! $kw || preg_match( '/^(keyword|currency|avg\.|campaign|ad group)/i', $kw ) ) { continue; }
			$vol  = isset( $cols[2] ) && is_numeric( str_replace( ',', '', $cols[2] ) ) ? trim( $cols[2] ) : ( $cols[1] ?? '' );
			$out[] = array( 'kw' => sanitize_text_field( $kw ), 'vol' => sanitize_text_field( (string) $vol ), 'comp' => sanitize_text_field( (string) ( $cols[3] ?? ( $cols[2] ?? '' ) ) ) );
			if ( count( $out ) >= 60 ) { break; }
		}
		return $out;
	}

	/**
	 * Works with Keyword Planner CSV OR Zero-Traffic Automatic Mode (no CSV needed).
	 */
	public static function analyze_keywords( array $keywords = array(), bool $zero_traffic_auto = false ): array {
		$s = get_option( 'divio_seo_settings', array() ); $key = trim( (string) ( $s['gemini_api_key'] ?? '' ) );
		$model = sanitize_text_field( $s['gemini_model'] ?? 'gemini-3.8-flash' );
		if ( ! $key ) { return array( 'error' => 'Add your free Google AI Studio Gemini API Key in Settings first.' ); }
		if ( ! $zero_traffic_auto && ! $keywords ) { return array( 'error' => 'Upload a Keyword Planner CSV, paste keywords, or click Auto-Generate for 0-Traffic Site.' ); }

		$existing = array();
		foreach ( Divio_DB::get_audits( 60 ) as $a ) { $existing[] = '#' . $a->post_id . ': ' . $a->seo_title . ' (' . get_permalink( $a->post_id ) . ')'; }
		if ( ! $existing ) {
			foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 30 ) ) as $p ) { $existing[] = '#' . $p->ID . ': ' . $p->post_title; }
		}
		$cross = Divio_Site_Kit::cross_analysis();
		$kw_lines = array();
		foreach ( $keywords as $k ) { $kw_lines[] = $k['kw'] . ( $k['vol'] ? " [Vol: {$k['vol']}, Comp: {$k['comp']}]" : '' ); }

		$sys = 'You are a senior 2026-2027 SEO Strategist following Google Spam, Helpful Content, E-E-A-T, Query Fan-Out & AI Citation rules. '
			. 'Return ONLY JSON with keys: '
			. '"what_to_write" (array of 8-15 objects: {keyword, title, intent, must_include, link_to_money_page}), '
			. '"what_not_to_write" (array of objects: {keyword, reason}), '
			. '"existing_pages_to_fix" (array of objects: {page, fix_action}).';

		$usr = 'Site: ' . get_bloginfo( 'name' ) . ' (' . home_url() . ")\n"
			. 'Description: ' . get_bloginfo( 'description' ) . "\n"
			. 'Categories: ' . implode( ', ', Divio_SEO_Plugin::term_names( 'category', 8, false ) ) . "\n"
			. 'Traffic Status: ' . ( $cross['zero_traffic'] ? 'ZERO VISITORS / ZERO CLICKS (Must target low-competition, specific long-tail questions & AI-Overview opportunities first, NOT impossible high-DR head terms!)' : "Active ({$cross['clicks']} clicks / {$cross['impressions']} impr)" ) . "\n"
			. "Existing Pages:\n" . implode( "\n", array_slice( $existing, 0, 40 ) ) . "\n\n"
			. ( $zero_traffic_auto ? 'TASK: Generate 15 easy long-tail starter keywords to get first Google & AI Overview traffic, plus 5 head-term traps NOT to write yet.' : "Google Keyword Planner List:\n" . implode( "\n", $kw_lines ) );

		$res = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent', array(
			'timeout' => 35, 'headers' => array( 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ),
			'body' => wp_json_encode( array(
				'system_instruction' => array( 'parts' => array( array( 'text' => $sys ) ) ),
				'contents' => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $usr ) ) ) ),
				'generationConfig' => array( 'temperature' => 0.3, 'responseMimeType' => 'application/json' ),
			) ),
		) );
		if ( is_wp_error( $res ) ) { return array( 'error' => $res->get_error_message() ); }
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( wp_remote_retrieve_response_code( $res ) >= 400 || empty( $body['candidates'][0]['content']['parts'][0]['text'] ) ) { return array( 'error' => $body['error']['message'] ?? 'Gemini request failed.' ); }
		$data = json_decode( trim( (string) $body['candidates'][0]['content']['parts'][0]['text'] ), true );
		if ( ! is_array( $data ) ) { return array( 'error' => 'Invalid JSON returned by Gemini.' ); }
		$data['analyzed_at'] = current_time( 'Y-m-d H:i' );
		update_option( 'divio_kw_strategy', $data, false );
		return array( 'error' => '', 'data' => $data );
	}
}

class Divio_Auditors {
	const JOB = 'divio_audit_run'; const LOCK = 'divio_audit_worker'; const EXPIRY = 2 * HOUR_IN_SECONDS;

	public static function public_post_types(): array {
		$pts  = get_post_types( array( 'public' => true ), 'names' );
		$skip = array( 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'elementor_library', 'elementor-hf', 'elementor_snippet', 'elementor_font', 'elementor_icons', 'e-floating-buttons', 'et_pb_layout', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'fl-builder-template', 'fl-theme-layout', 'bricks_template', 'kadence_element', 'ct_template', 'gp_elements', 'generateblocks_reusable_block', 'popup', 'popup_theme', 'tcb_lightbox', 'wpcf7_contact_form', 'acf-field-group', 'acf-field' );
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
		if ( '1' === (string) get_post_meta( $pid, '_yoast_wpseo_meta-robots-noindex', true ) ) { return true; }
		$rm = get_post_meta( $pid, 'rank_math_robots', true ); if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) { return true; }
		return '1' === (string) get_post_meta( $pid, '_aioseo_robots_noindex', true );
	}

	private static function extract_elementor_nodes( array $elements, int $depth = 0 ): string {
		if ( $depth > 20 ) { return ''; }
		$html = '';
		foreach ( $elements as $el ) {
			$w = $el['widgetType'] ?? ''; $s = $el['settings'] ?? array();
			if ( 'heading' === $w && ! empty( $s['title'] ) ) { $t = in_array( $s['header_size'] ?? '', array( 'h1','h2','h3','h4','h5','h6' ), true ) ? $s['header_size'] : 'h2'; $html .= "<{$t}>" . $s['title'] . "</{$t}>\n"; }
			elseif ( 'text-editor' === $w && ! empty( $s['editor'] ) ) { $html .= ( false === strpos( $s['editor'], '<p' ) ? wpautop( $s['editor'] ) : $s['editor'] ) . "\n"; }
			elseif ( in_array( $w, array( 'icon-box', 'image-box', 'call-to-action' ), true ) ) {
				foreach ( array( 'title_text', 'title' ) as $tk ) { if ( ! empty( $s[ $tk ] ) ) { $html .= '<h3>' . $s[ $tk ] . '</h3>'; } }
				foreach ( array( 'description_text', 'description' ) as $dk ) { if ( ! empty( $s[ $dk ] ) ) { $html .= wpautop( $s[ $dk ] ); } }
			} elseif ( 'testimonial' === $w && ! empty( $s['testimonial_content'] ) ) { $html .= wpautop( $s['testimonial_content'] ); }
			elseif ( 'blockquote' === $w && ! empty( $s['blockquote_content'] ) ) { $html .= wpautop( $s['blockquote_content'] ); }
			elseif ( in_array( $w, array( 'accordion', 'toggle', 'tabs' ), true ) && ! empty( $s['tabs'] ) && is_array( $s['tabs'] ) ) {
				$html .= '<div class="divio-hidden-faq" data-hidden="1">';
				foreach ( $s['tabs'] as $tb ) { if ( ! empty( $tb['tab_title'] ) ) { $html .= '<h3>' . $tb['tab_title'] . '</h3>'; } if ( ! empty( $tb['tab_content'] ) ) { $html .= wpautop( $tb['tab_content'] ); } }
				$html .= '</div>';
			} elseif ( 'image' === $w && ! empty( $s['image']['url'] ) ) { $html .= '<img src="' . esc_url( $s['image']['url'] ) . '" alt="' . esc_attr( $s['image']['alt'] ?? '' ) . '">'; }
			elseif ( 'button' === $w && ! empty( $s['link']['url'] ) ) { $html .= '<a href="' . esc_url( $s['link']['url'] ) . '">' . esc_html( $s['text'] ?? 'link' ) . '</a>'; }
			elseif ( 'video' === $w && ! empty( $s['youtube_url'] ) ) { $html .= '<iframe src="' . esc_url( $s['youtube_url'] ) . '"></iframe>'; }
			elseif ( 'html' === $w && ! empty( $s['html'] ) ) { $html .= $s['html'] . "\n"; }
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) { $html .= self::extract_elementor_nodes( $el['elements'], $depth + 1 ); }
		}
		return $html;
	}

	private static function rendered_html( WP_Post $post ): string {
		$url = get_permalink( $post );
		if ( ! $url || wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) { return ''; }
		$res = wp_remote_get( $url, array( 'timeout' => 4, 'redirection' => 2, 'limit_response_size' => 2 * MB_IN_BYTES ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { return ''; }
		$body = (string) wp_remote_retrieve_body( $res ); $mime = (string) wp_remote_retrieve_header( $res, 'content-type' );
		return ( $mime && ! preg_match( '~^(text/html|application/xhtml\+xml)\b~i', $mime ) ) ? '' : $body;
	}

	public static function get_real_html( WP_Post $post, ?array &$schema = null, bool $allow_http = true ): string {
		static $cache = array(); $key = get_current_blog_id() . ':' . $post->ID . ':' . ( $allow_http ? '1' : '0' );
		if ( isset( $cache[ $key ] ) ) { $schema = $cache[ $key ][1]; return $cache[ $key ][0]; }
		$el_raw = get_post_meta( $post->ID, '_elementor_data', true ); $html = '';
		if ( is_string( $el_raw ) && '' !== $el_raw && is_array( $el_arr = json_decode( $el_raw, true ) ) && $el_arr ) { $html = self::extract_elementor_nodes( $el_arr ); }
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			$raw  = function_exists( 'do_blocks' ) ? do_blocks( (string) $post->post_content ) : (string) $post->post_content;
			$html = ( false === strpos( $raw, '<p' ) ) ? wpautop( $raw ) : $raw;
		}
		$short = str_word_count( wp_strip_all_tags( $html ) ) < 60; $body = '';
		if ( $allow_http ) {
			$body = self::rendered_html( $post );
			$schema = $body ? Divio_Schema::inspect( $body ) : array( 'read' => false, 'og' => false, 'types' => array(), 'has_faq' => false, 'issues' => array(), 'scripts' => 0 );
		}
		if ( $short && '' !== $body ) {
			if ( preg_match( '/<(main|article)[^>]*>(.*?)<\/\1>/is', $body, $m ) ) { $body = $m[2]; }
			elseif ( preg_match( '/<body[^>]*>(.*?)<\/body>/is', $body, $m ) ) { $body = $m[1]; }
			$body = preg_replace( '#<(header|footer|nav|aside|script|style|noscript)[^>]*>.*?</\1>#is', '', $body );
			if ( str_word_count( wp_strip_all_tags( $body ) ) > str_word_count( wp_strip_all_tags( $html ) ) ) { $html = $body; }
		}
		if ( count( $cache ) < 40 ) { $cache[ $key ] = array( $html, $schema ); }
		return $html;
	}

	private static function lock(): bool { $u = (int) get_option( self::LOCK, 0 ); if ( $u > time() ) { return false; } if ( $u ) { delete_option( self::LOCK ); } return add_option( self::LOCK, time() + 15 * MINUTE_IN_SECONDS, '', false ); }
	private static function discard(): bool {
		global $wpdb; $job = get_option( self::JOB, array() );
		if ( isset( $job['token'], $job['offset'] ) ) { wp_clear_scheduled_hook( 'divio_continue_audit', array( $job['token'], $job['offset'] ) ); }
		delete_option( self::JOB ); return false !== $wpdb->query( 'DELETE FROM ' . Divio_DB::stage() );
	}
	public static function cleanup( string $token = '', bool $expired_only = true ): bool {
		if ( ! self::lock() ) { return false; }
		try { $job = get_option( self::JOB, array() ); if ( $expired_only && $job && ( $job['expires'] ?? 0 ) > time() ) { return false; } if ( ! $expired_only && ( ! $token || $token !== ( $job['token'] ?? '' ) ) ) { return false; } return self::discard(); }
		finally { delete_option( self::LOCK ); }
	}
	public static function reset_traffic(): bool { return delete_option( 'divio_ai_log' ) || false === get_option( 'divio_ai_log', false ); }
	private static function stop( string $msg, bool $discard = true ): array { if ( $discard ) { self::discard(); } return array( 'finished' => true, 'error' => $msg ); }

	private static function sitemap_xml( string $url ) {
		if ( ! function_exists( 'simplexml_load_string' ) || wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) { return false; }
		$res = wp_remote_get( $url, array( 'timeout' => 6, 'redirection' => 2 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { return false; }
		$xml = simplexml_load_string( wp_remote_retrieve_body( $res ), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		return false === $xml ? false : $xml;
	}
	public static function fetch_sitemap_urls(): array {
		foreach ( array( '/sitemap_index.xml', '/wp-sitemap.xml', '/sitemap.xml' ) as $path ) {
			$root = self::sitemap_xml( home_url( $path ) );
			if ( false === $root || ! in_array( $root->getName(), array( 'sitemapindex', 'urlset' ), true ) ) { continue; }
			$urls = array(); $children = array();
			if ( 'sitemapindex' === $root->getName() ) {
				foreach ( $root->sitemap as $sm ) { $url = trim( (string) $sm->loc ); if ( $url && ! preg_match( '~(?:^|/)(?:author|category|post_tag|wp-sitemap-(?:taxonomies|users)|elementor)[-_.]~i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) { $children[] = $url; } }
			} else { $children[] = null; }
			foreach ( array_slice( $children, 0, 15 ) as $child ) {
				$map = null === $child ? $root : self::sitemap_xml( $child );
				if ( false === $map || 'urlset' !== $map->getName() || empty( $map->url ) ) { continue; }
				foreach ( $map->url as $u ) { $loc = trim( (string) $u->loc ); if ( wp_parse_url( $loc, PHP_URL_HOST ) ) { $urls[ Divio_SEO_Plugin::norm_url( $loc ) ] = true; } }
			}
			if ( $urls ) { return $urls; }
		}
		return array();
	}

	public static function run_batch( int $offset = 0, int $batch_size = 8, string $token = '' ): array {
		if ( ! self::lock() ) { return self::stop( 'An audit batch is already running.', false ); }
		try { return self::work( $offset, max( 1, $batch_size ), $token ); } finally { delete_option( self::LOCK ); }
	}

	private static function work( int $offset, int $size, string $token ): array {
		global $wpdb; $job = get_option( self::JOB, array() ); $t_start = microtime( true );
		if ( 0 === $offset ) {
			self::discard();
			$sm_urls = self::fetch_sitemap_urls(); $pts = self::public_post_types();
			$ids = get_posts( array( 'post_type' => $pts, 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
			if ( $wpdb->last_error || ! $ids ) { return self::stop( 'No published pages found.' ); }
			$bank = array();
			foreach ( array_slice( $ids, -40 ) as $id ) {
				if ( ! ( $rp = get_post( $id ) ) ) { continue; }
				$s_tmp = null; $w = str_word_count( strtolower( wp_strip_all_tags( self::get_real_html( $rp, $s_tmp, false ) ) ), 1 ); $s = array();
				for ( $i = 0, $n = min( count( $w ) - 2, 140 ); $i < $n; $i++ ) { $s[ $w[ $i ] . ' ' . $w[ $i + 1 ] . ' ' . $w[ $i + 2 ] ] = true; }
				$bank[ $id ] = $s;
			}
			$job = array( 'token' => wp_generate_uuid4(), 'ids' => $ids, 'offset' => 0, 'count' => 0, 'incoming' => array(), 'urls' => $sm_urls, 'bank' => $bank );
		} elseif ( ! $token || $token !== ( $job['token'] ?? '' ) || $offset !== ( $job['offset'] ?? -1 ) ) {
			return self::stop( 'This audit link is out of date.', false );
		} elseif ( ( $job['expires'] ?? 0 ) <= time() ) {
			return self::stop( 'Unfinished audit expired. Please start a new crawl.' );
		}
		$total = count( $job['ids'] ); $set = get_option( 'divio_seo_settings', array() ); $incoming = $job['incoming']; $scanned = 0;
		foreach ( array_slice( $job['ids'], $offset, $size ) as $id ) {
			if ( $scanned > 0 && ( microtime( true ) - $t_start ) > 14 ) { break; }
			++$scanned;
			$p = get_post( $id ); if ( ! $p || 'publish' !== $p->post_status || self::is_post_noindex( (int) $id ) ) { continue; }
			if ( ! empty( $job['urls'] ) && empty( $job['urls'][ Divio_SEO_Plugin::norm_url( (string) get_permalink( $p ) ) ] ) ) { continue; }
			$schema = null; $html = self::get_real_html( $p, $schema, true );
			$cn = self::content_and_onpage( $p, $html, $incoming );
			$sp = self::spam_post( $p, $html, $job['bank'], $set, $cn['ext_citations'] );
			$pe = self::paragraph_audit( $html );
			$ai = Divio_AI_Questions::readiness( $p, $html, $schema );
			if ( ! Divio_DB::save_audit( (int) $p->ID, $sp['risk'], max( 0, $cn['score'] - $pe['penalty'] ), $ai['score'], $cn['seo_title'], $cn['meta_desc'], $cn['out_int'], $sp['flags'], array_merge( $cn['flags'], $pe['summary'] ), $pe['edits'], array_unique( array_merge( $sp['recs'], $cn['recs'], $pe['recs'], $ai['notes'] ) ) ) ) {
				return self::stop( 'Could not save audit row to database.' );
			}
			++$job['count'];
		}
		wp_reset_postdata(); $done = min( $offset + max( 1, $scanned ), $total );
		if ( $done < $total ) {
			$job['offset'] = $done; $job['incoming'] = $incoming; $job['expires'] = time() + self::EXPIRY;
			update_option( self::JOB, $job, false );
			return array( 'done' => $done, 'total' => $total, 'finished' => false, 'next_offset' => $done, 'token' => $job['token'] );
		}
		if ( ! $job['count'] ) { return self::stop( 'No eligible sitemap pages were found.' ); }
		Divio_DB::update_incoming_counts( $incoming );
		$arch = self::finalize_site_architecture();
		if ( ! Divio_DB::publish( $job['count'] ) ) { return self::stop( 'Database error publishing report.' ); }
		update_option( 'divio_site_architecture', $arch, false ); update_option( 'divio_last_audit_time', current_time( 'mysql' ), false );
		$sum  = Divio_DB::get_summary();
		$hist = get_option( 'divio_run_history', array() ); if ( ! is_array( $hist ) ) { $hist = array(); }
		array_unshift( $hist, array( 'date' => current_time( 'Y-m-d H:i' ), 'pages' => $sum['audited'], 'health' => $sum['health'], 'high_spam' => $sum['high_spam'], 'orphans' => $sum['orphans'] ) );
		update_option( 'divio_run_history', array_slice( $hist, 0, 12 ), false );
		$clean = self::discard();
		if ( get_option( 'divio_reset_ai_after_audit', false ) ) { $clean = self::reset_traffic() && $clean; }
		return array( 'done' => $done, 'total' => $total, 'audited' => $job['count'], 'finished' => true, 'clean' => $clean );
	}

	private static function finalize_site_architecture(): array {
		$audits = Divio_DB::get_audits( 2000, 0, true ); if ( ! $audits ) { return array(); }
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
				$turl = get_permalink( $tid ); $words = array_values( array_diff( str_word_count( strtolower( $tpost->post_title ), 1 ), $stop ) );
				if ( count( $words ) < 2 ) { continue; }
				$phrase = implode( ' ', array_slice( $words, 0, 2 ) );
				foreach ( $pool as $src ) {
					if ( (int) $src->ID === $tid ) { continue; }
					$s_tmp = null; $sh = self::get_real_html( $src, $s_tmp, false );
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
		return array( 'dup_titles' => array_filter( $titles, function ( $x ) { return count( $x ) > 1; } ), 'dup_metas' => array_filter( $metas, function ( $x ) { return count( $x ) > 1; } ), 'cannibalization' => array_filter( $topic_buckets, function ( $x ) { return count( $x ) > 1; } ), 'link_opps' => $link_opps, 'dead_pages' => array_slice( $dead, 0, 100 ) );
	}

	public static function paragraph_audit( string $html ): array {
		$edits = array(); $summary = array(); $recs = array(); $penalty = 0;
		if ( ! $html || ! class_exists( 'DOMDocument' ) || ! class_exists( 'DOMXPath' ) ) { return array( 'penalty' => 0, 'edits' => array(), 'summary' => array(), 'recs' => array() ); }
		$dom = new DOMDocument(); libxml_use_internal_errors( true ); $dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
		$xp = new DOMXPath( $dom ); $nodes = $xp->query( '//h1|//h2|//h3|//h4|//p' ); $p_count = 0;
		if ( $nodes ) { foreach ( $nodes as $n ) { if ( 'p' === strtolower( $n->nodeName ) && str_word_count( $n->textContent ) >= 4 ) { ++$p_count; } } }
		if ( $p_count < 2 ) { $nodes = $xp->query( '//h1|//h2|//h3|//h4|//p|//li|//div[contains(@class,"elementor-widget-container") and not(.//p) and not(.//div)]' ); }
		$p_idx = 0; $words_since_h = 0; $long_p = 0; $long_s = 0;
		$fluff = array( 'in order to', 'it is important to note', 'at the end of the day', 'in today\'s digital world', 'needless to say', 'delve into', 'ever-evolving landscape', 'it\'s worth noting' );
		if ( $nodes ) {
			foreach ( $nodes as $n ) {
				if ( in_array( strtolower( $n->nodeName ), array( 'h1', 'h2', 'h3', 'h4' ), true ) ) { $words_since_h = 0; continue; }
				$txt = trim( preg_replace( '/\s+/', ' ', $n->textContent ) ); $wc = str_word_count( $txt ); if ( $wc < 5 ) { continue; }
				++$p_idx; if ( $p_idx > 35 ) { break; }
				$words_since_h += $wc;
				$snip = esc_html( Divio_SEO_Plugin::ssub( $txt, 0, 95 ) ) . ( Divio_SEO_Plugin::slen( $txt ) > 95 ? '...' : '' );
				$sents = array_filter( preg_split( '/[.!?]+/', $txt ), function ( $x ) { return str_word_count( trim( $x ) ) > 0; } );
				$avg = round( $wc / max( 1, count( $sents ) ) ); $issues = array();
				if ( 1 === $p_idx && ( $wc < 20 || $wc > 80 ) ) { $issues[] = 'Rewrite opening into a 35-65w direct answer'; $penalty += 5; }
				if ( $wc > 85 ) { ++$long_p; $penalty += 5; $issues[] = 'Wall of text -> Split into 2-3 short paragraphs (30-55w)'; }
				elseif ( $wc < 15 && $p_idx > 1 ) { $issues[] = 'Short fragment -> Merge or expand with supporting detail'; }
				if ( $avg > 22 ) { ++$long_s; $penalty += 4; $issues[] = "Long sentences (avg {$avg}w) -> Shorten below 18w"; }
				foreach ( $fluff as $fl ) { if ( false !== stripos( $txt, $fl ) ) { $issues[] = "Remove generic phrase \"{$fl}\" & use real facts"; $penalty += 2; break; } }
				if ( $words_since_h > 260 ) { $issues[] = 'Insert an H2/H3 heading before this paragraph (>260w gap)'; $words_since_h = 0; $penalty += 5; }
				$edits[] = "Para #{$p_idx} ({$wc}w, avg {$avg}w/sent): \"{$snip}\" -> " . ( $issues ? 'EDIT: ' . implode( '; ', $issues ) : 'OK (Clean & readable)' );
			}
		}
		if ( 0 === $p_idx ) { $edits[] = 'NO PARAGRAPHS FOUND: Add structured <p> paragraphs (35-65w) with H2 headings.'; $penalty += 15; }
		if ( $long_p ) { $summary[] = "{$long_p} dense paragraph(s) >85w"; $recs[] = 'PARAGRAPHS: Split flagged walls of text into 2-3 short sentences.'; }
		if ( $long_s ) { $summary[] = "{$long_s} complex sentence paragraph(s)"; $recs[] = 'READABILITY: Shorten sentences under 18 words.'; }
		return array( 'penalty' => min( 25, $penalty ), 'edits' => $edits, 'summary' => $summary, 'recs' => $recs );
	}

	public static function content_and_onpage( WP_Post $post, string $html, array &$incoming ): array {
		$score = 100; $flags = array(); $recs = array(); $plain = wp_strip_all_tags( $html ); $wc = str_word_count( $plain );
		$ts = strtotime( $post->post_modified_gmt ); $days = ( $ts && $ts > 0 ) ? (int) floor( ( time() - $ts ) / DAY_IN_SECONDS ) : 0;
		if ( $days > 365 ) { $score -= 15; $flags[] = "Stale ({$days}d old)"; $recs[] = 'REAL FRESHNESS: Update outdated statistics, tools & screenshots.'; }
		elseif ( $days > 180 ) { $score -= 8; $flags[] = "Aging ({$days}d old)"; }
		if ( preg_match_all( '/\b(2020|2021|2022|2023|2024|2025)\b/', $post->post_title . ' ' . $plain, $ym ) ) { $yrs = implode( ', ', array_unique( $ym[1] ) ); $flags[] = "Outdated year ({$yrs})"; $recs[] = "FRESHNESS: Update facts mentioning {$yrs} for 2026/2027."; }
		if ( $wc < 300 ) { $score -= 20; $flags[] = "Thin ({$wc}w)"; $recs[] = "DEPTH: Expand from {$wc} words to 600+ helpful words (or set noindex in Yoast/RankMath)."; }
		if ( false !== strpos( $html, 'divio-hidden-faq' ) || preg_match( '/<details\b|elementor-accordion|elementor-toggle/i', $html ) ) {
			$flags[] = 'FAQs inside closed accordion/toggle'; $recs[] = 'VISIBLE FAQS: Move top 6-10 FAQs out of closed accordions into visible text so LLMs cite them.';
		}
		$yt = get_post_meta( $post->ID, '_yoast_wpseo_title', true ); $rmt = get_post_meta( $post->ID, 'rank_math_title', true );
		$yd = get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ); $rmd = get_post_meta( $post->ID, 'rank_math_description', true );
		$seo_title = ( is_string( $yt ) && $yt ) ? $yt : ( ( is_string( $rmt ) && $rmt ) ? $rmt : (string) $post->post_title );
		$meta_desc = ( is_string( $yd ) && $yd ) ? $yd : ( ( is_string( $rmd ) && $rmd ) ? $rmd : (string) $post->post_excerpt );
		$tlen = Divio_SEO_Plugin::slen( trim( $seo_title ) ); $dlen = Divio_SEO_Plugin::slen( trim( $meta_desc ) );
		if ( $tlen < 25 || $tlen > 65 ) { $score -= 8; $flags[] = "Title ({$tlen}c)"; $recs[] = "SEO TITLE (Yoast/RankMath): Rewrite {$tlen}-char title to 35-60 chars."; }
		if ( 0 === $dlen ) { $score -= 10; $flags[] = 'Missing Meta Desc'; $recs[] = 'META DESCRIPTION (Yoast/RankMath): Write a 125-155 char summary.'; }
		elseif ( $dlen < 100 || $dlen > 165 ) { $score -= 5; $flags[] = "Meta Desc ({$dlen}c)"; $recs[] = "META DESCRIPTION (Yoast/RankMath): Adjust {$dlen}-char meta to 125-155 chars."; }
		$slug = (string) $post->post_name;
		if ( strlen( $slug ) > 65 || false !== strpos( $slug, '_' ) || preg_match( '/[A-Z]/', $slug ) ) { $score -= 5; $flags[] = "Slug (/{$slug}/)"; $recs[] = 'URL SLUG: Keep short (<60c), lowercase, hyphenated.'; }
		if ( preg_match( '/<h1\b/i', $html ) ) { $score -= 8; $flags[] = 'Extra <h1> in body'; $recs[] = 'HEADINGS: Change extra body <h1> tags to <h2>.'; }
		if ( ! preg_match( '/<h2\b/i', $html ) && $wc > 300 ) { $score -= 10; $flags[] = 'No <h2> subheadings'; $recs[] = 'HEADINGS: Break text into <h2> sections every 200-250 words.'; }
		if ( preg_match( '/<h4\b/i', $html ) && ! preg_match( '/<h3\b/i', $html ) ) { $score -= 5; $flags[] = 'Heading skip (H4 without H3)'; $recs[] = 'HEADINGS: Use H2 -> H3 -> H4 without skipping.'; }
		$au = get_userdata( (int) $post->post_author );
		if ( $au && ( in_array( strtolower( $au->user_login ), array( 'admin', 'administrator', 'user', 'editor' ), true ) || empty( trim( (string) get_user_meta( $au->ID, 'description', true ) ) ) ) ) {
			$score -= 8; $flags[] = 'Weak E-E-A-T Author (' . $au->user_login . ')'; $recs[] = 'E-E-A-T AUTHOR: Switch author from "' . $au->user_login . '" to a named author + Biographical Info.';
		}
		if ( $wc > 350 && ! preg_match( '/(\d+%|\$\d+|tested|benchmark|screenshot|case study|our experience|step 1)/i', $plain ) ) { $flags[] = 'Low Experience signals'; $recs[] = 'E-E-A-T EXPERIENCE: Add test numbers, screenshots, or first-hand observations.'; }
		$miss_alt = 0; $non_webp = 0; $lazy_first = false; $int_cnt = 0; $broken_int = 0; $ext_cit = 0; $money_link = false; $host = wp_parse_url( home_url(), PHP_URL_HOST );
		$is_money_page = (bool) preg_match( '#/(pricing|services|product|shop|contact|demo|quote|book)#i', (string) get_permalink( $post->ID ) );
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true ); $dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
			$img_i = 0;
			foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
				++$img_i; if ( 1 === $img_i && 'lazy' === strtolower( $img->getAttribute( 'loading' ) ) ) { $lazy_first = true; }
				if ( '' === trim( $img->getAttribute( 'alt' ) ) ) { ++$miss_alt; }
				if ( preg_match( '/\.(jpe?g|png)(\?|$)/i', $img->getAttribute( 'src' ) ) ) { ++$non_webp; }
			}
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$h = trim( $a->getAttribute( 'href' ) ); if ( ! $h || 0 === strpos( $h, '#' ) || 0 === strpos( $h, 'mailto:' ) ) { continue; }
				$lh = wp_parse_url( $h, PHP_URL_HOST );
				if ( ( ! $lh && 0 === strpos( $h, '/' ) ) || $lh === $host ) {
					++$int_cnt; $tid = url_to_postid( ( ! $lh ) ? home_url( $h ) : $h );
					if ( preg_match( '#/(pricing|services|product|shop|contact|demo|quote|book)#i', $h ) ) { $money_link = true; }
					if ( $tid > 0 && $tid !== $post->ID ) { $incoming[ $tid ] = ( $incoming[ $tid ] ?? 0 ) + 1; if ( 'publish' !== get_post_status( $tid ) ) { ++$broken_int; } }
				} elseif ( $lh && false === strpos( strtolower( $a->getAttribute( 'rel' ) ), 'sponsored' ) ) { ++$ext_cit; }
			}
		}
		if ( ! $is_money_page && ! $money_link && $wc > 350 ) { $flags[] = 'No Money-Page funnel link'; $recs[] = 'MONEY FUNNEL: Add 1-2 contextual internal links from this post to your pricing, service, product, or contact page.'; }
		if ( $lazy_first ) { $score -= 5; $flags[] = 'First image has loading="lazy"'; $recs[] = 'LCP SPEED: Remove loading="lazy" from top image & add fetchpriority="high".'; }
		if ( $miss_alt ) { $score -= min( 15, $miss_alt * 4 ); $flags[] = "{$miss_alt} img missing ALT"; $recs[] = "IMAGES: Add ALT text to {$miss_alt} image(s) in Media Library."; }
		if ( $non_webp ) { $score -= 5; $flags[] = "{$non_webp} non-WebP img"; $recs[] = "SPEED: Convert {$non_webp} JPG/PNG image(s) to WebP/AVIF."; }
		if ( $broken_int ) { $score -= 15; $flags[] = "{$broken_int} broken internal link(s)"; $recs[] = "BROKEN LINKS: Fix {$broken_int} dead internal link(s)."; }
		if ( 0 === $int_cnt ) { $score -= 10; $flags[] = 'Zero internal links'; $recs[] = 'INTERNAL LINKS: Add 2-4 contextual internal links.'; }
		if ( 0 === $ext_cit && $wc > 400 ) { $flags[] = 'Zero external citations'; $recs[] = 'E-E-A-T CITATIONS: Cite 1-3 authoritative primary sources.'; }
		return array( 'score' => max( 0, $score ), 'flags' => $flags, 'recs' => $recs, 'seo_title' => $seo_title, 'meta_desc' => $meta_desc, 'out_int' => $int_cnt, 'ext_citations' => $ext_cit );
	}

	public static function spam_post( WP_Post $post, string $html, array $shingles, array $set, int $ext_cit = 0 ): array {
		$risk = 0; $flags = array(); $recs = array(); $txt = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ); $wc = str_word_count( $txt );
		$thin = ! empty( $set['thin_word_limit'] ) ? absint( $set['thin_word_limit'] ) : 250;
		if ( $wc < $thin ) { $risk += 25; $flags[] = "Thin/Scaled ({$wc}w)"; $recs[] = "SPAM GUARD: Expand beyond {$thin}w or set noindex inside Yoast/RankMath."; }
		$ai_cliches = array( 'delve into', 'tapestry', 'ever-evolving landscape', 'in today\'s fast-paced', 'testament to', 'navigate the complexities', 'unlock the power', 'game-changer', 'it is worth noting', 'comprehensive guide', 'in conclusion,', 'moreover,', 'furthermore,', 'crucial to note', 'in the realm of' );
		$ai_hits = 0; $found_ai = array(); foreach ( $ai_cliches as $cl ) { if ( false !== stripos( $txt, $cl ) ) { ++$ai_hits; $found_ai[] = $cl; } }
		$au = get_userdata( (int) $post->post_author );
		$weak = $au && ( in_array( strtolower( $au->user_login ), array( 'admin', 'administrator', 'user' ), true ) || empty( trim( (string) get_user_meta( $au->ID, 'description', true ) ) ) );
		if ( $ai_hits >= 3 || ( $ai_hits >= 1 && 0 === $ext_cit && $weak && $wc > 300 ) ) {
			$risk += ( $ai_hits >= 3 ? 30 : 20 ); $flags[] = 'Generic Unreviewed AI-Text (' . implode( ', ', array_slice( $found_ai, 0, 3 ) ) . ')';
			$recs[] = 'HUMAN REVIEW: Rewrite AI clichés, add testing/screenshots, cite sources & set named Author Bio.';
			$pub_ts = strtotime( $post->post_date_gmt );
			if ( $pub_ts && ( time() - $pub_ts ) < ( 180 * DAY_IN_SECONDS ) ) {
				$flags[] = 'Month-3 Collapse Risk'; $recs[] = 'MONTH-3 COLLAPSE PREVENTION: New AI-style pages collapse in months 3-6 without external citations, internal links & real author bio.';
			}
		}
		$my = $shingles[ $post->ID ] ?? array();
		if ( count( $my ) > 20 ) {
			$max = 0.0; $mid = 0;
			foreach ( $shingles as $oid => $os ) {
				if ( (int) $oid === (int) $post->ID || count( $os ) < 20 ) { continue; }
				$in = count( array_intersect_key( $my, $os ) ); $un = count( $my ) + count( $os ) - $in; $sim = $un > 0 ? $in / $un : 0;
				if ( $sim > $max ) { $max = $sim; $mid = (int) $oid; }
			}
			if ( $max >= 0.65 ) { $risk += 40; $flags[] = 'Doorway Overlap (' . round( $max * 100 ) . "% like #{$mid})"; $recs[] = "DOORWAY FIX: Merge into Post #{$mid} (301 in Yoast/RankMath) or rewrite 70%+ uniquely."; }
		}
		if ( $wc >= 40 ) {
			$stop = array( 'the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'have', 'are', 'you', 'not', 'but', 'was', 'can', 'will', 'all', 'has', 'our' );
			foreach ( array_count_values( str_word_count( strtolower( $txt ), 1 ) ) as $tk => $c ) {
				if ( strlen( $tk ) >= 4 && ! in_array( $tk, $stop, true ) && $c >= 8 && ( $c / $wc ) * 100 > 3.8 ) { $risk += 20; $flags[] = "Keyword Stuffing ({$tk})"; $recs[] = "KEYWORD STUFFING: Reduce '{$tk}' ({$c}x) to natural synonyms."; break; }
			}
		}
		if ( preg_match( '/([A-Z][a-zA-Z]+,\s*){5,}[A-Z][a-zA-Z]+/', $txt ) ) { $risk += 20; $flags[] = 'City/Keyword list spam'; $recs[] = 'SPAM FIX: Replace city/keyword lists with prose.'; }
		if ( preg_match( '/(display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b|font-size\s*:\s*0)/i', $html ) ) { $risk += 35; $flags[] = 'Hidden CSS text'; $recs[] = 'CRITICAL SPAM FIX: Delete hidden CSS elements.'; }
		$pats = array_filter( array_map( 'trim', explode( ',', strtolower( $set['affiliate_patterns'] ?? '/go/,/out/,/ref/,?aff=,amzn.to,bit.ly' ) ) ) );
		$host = wp_parse_url( home_url(), PHP_URL_HOST ); $ext = 0; $unm = 0;
		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument(); libxml_use_internal_errors( true ); $dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html ); libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$h = trim( $a->getAttribute( 'href' ) ); $lh = wp_parse_url( $h, PHP_URL_HOST );
				if ( $lh && $lh !== $host ) { ++$ext; $rel = strtolower( $a->getAttribute( 'rel' ) ); foreach ( $pats as $pt ) { if ( false !== strpos( strtolower( $h ), $pt ) && false === strpos( $rel, 'sponsored' ) && false === strpos( $rel, 'nofollow' ) ) { ++$unm; break; } } }
			}
		}
		if ( $unm > 0 ) { $risk += 25; $flags[] = "{$unm} affiliate link(s) missing rel=sponsored"; $recs[] = "LINK SPAM: Manually add rel=\"sponsored\" to {$unm} affiliate link(s)."; }
		if ( preg_match( '#/(sponsored|partner|advertorial|guest|promo|casino|betting)/#i', (string) get_permalink( $post->ID ) ) && $ext >= 3 ) { $risk += 30; $flags[] = 'Site Reputation Abuse subfolder'; $recs[] = 'SITE REPUTATION: Set section to noindex in Yoast/RankMath.'; }
		return array( 'risk' => min( 100, $risk ), 'flags' => $flags, 'recs' => $recs );
	}
}

class Divio_Link_Monitor {
	public static function classify_url( string $url ): string {
		$u = strtolower( $url );
		if ( preg_match( '/(medium\.com|substack\.com|wordpress\.com|blogspot\.com|dev\.to|hashnode\.|telegra\.ph|tumblr\.com|sites\.google|notion\.site)/', $u ) ) { return 'web20'; }
		if ( preg_match( '/(paragraph\.com|paragraph\.xyz|mirror\.xyz)/', $u ) ) { return 'web30'; }
		if ( preg_match( '/(producthunt|g2\.com|capterra|trustpilot|alternativeto|saashub|sourceforge|crunchbase|f6s\.com|indiehackers|betalist)/', $u ) ) { return 'directory'; }
		if ( preg_match( '/(reddit\.com|quora\.com|youtube\.com|linkedin\.com|github\.com|news\.ycombinator)/', $u ) ) { return 'parasite'; }
		return 'guest_post';
	}
	public static function high_da_free_platforms(): array {
		return array(
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Medium', 'da' => 95, 'rel' => 'Nofollow + AI Citation', 'url' => 'https://medium.com/new-story', 'how' => 'Publish a 600w+ guide with 1 contextual link back.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'LinkedIn Pulse Articles', 'da' => 99, 'rel' => 'Nofollow + Brand Entity', 'url' => 'https://www.linkedin.com/article/new/', 'how' => 'Publish a full LinkedIn Article (indexes fast in LLMs).' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Substack', 'da' => 92, 'rel' => 'Newsletter Link', 'url' => 'https://substack.com/', 'how' => 'Publish insights in a free newsletter with source link.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Dev.to', 'da' => 86, 'rel' => 'Dofollow Canonical', 'url' => 'https://dev.to/new', 'how' => 'Publish tutorial with canonical_url or reference link.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Hashnode', 'da' => 82, 'rel' => 'Dofollow Canonical', 'url' => 'https://hashnode.com/', 'how' => 'Publish technical guides & link your site.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'WordPress.com', 'da' => 94, 'rel' => 'Contextual Link', 'url' => 'https://wordpress.com/start/', 'how' => 'Create a free niche micro-blog linking naturally.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Blogger (Blogspot)', 'da' => 99, 'rel' => 'Contextual Link', 'url' => 'https://www.blogger.com/', 'how' => 'Publish niche articles on a free Blogger site.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Google Sites', 'da' => 97, 'rel' => 'Resource Hub Link', 'url' => 'https://sites.google.com/', 'how' => 'Build a 1-page brand/resource hub linking to your site.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'GitHub / Gist / Pages', 'da' => 96, 'rel' => 'Profile + Repo Links', 'url' => 'https://github.com/new', 'how' => 'Add URL to profile & create helpful docs/READMEs.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Notion Public Pages', 'da' => 93, 'rel' => 'Resource Link', 'url' => 'https://www.notion.so/', 'how' => 'Publish a free Notion checklist linking to your guide.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Paragraph.com (Web 3.0)', 'da' => 75, 'rel' => 'Web 3.0 Article Link', 'url' => 'https://paragraph.com/', 'how' => 'Publish Web 3.0 essays with contextual links.' ),
			array( 'cat' => 'Articles / Web 2.0', 'name' => 'Telegra.ph / Tumblr', 'da' => 98, 'rel' => 'Quick Post Link', 'url' => 'https://telegra.ph/', 'how' => 'Instant free publishing (zero signup on Telegra.ph).' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'Product Hunt', 'da' => 91, 'rel' => 'Dofollow / High Authority', 'url' => 'https://www.producthunt.com/posts/new', 'how' => 'Launch your SaaS, plugin, or free tool for a DA 91 link.' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'AlternativeTo', 'da' => 82, 'rel' => 'High-Trust Citation', 'url' => 'https://alternativeto.net/manage-app/', 'how' => 'List your software as an alternative to major tools.' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'SaaSHub', 'da' => 77, 'rel' => 'Dofollow Directory', 'url' => 'https://www.saashub.com/submit', 'how' => 'Free SaaS listing with direct website link.' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'SourceForge', 'da' => 94, 'rel' => 'High-DA Listing', 'url' => 'https://sourceforge.net/create/', 'how' => 'Submit your plugin/SaaS project for a DA 94 listing.' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'Crunchbase', 'da' => 91, 'rel' => 'Brand Entity Link', 'url' => 'https://www.crunchbase.com/', 'how' => 'Create free company profile for Google Knowledge Graph.' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'G2 / Capterra / Trustpilot', 'da' => 93, 'rel' => 'Brand & AI Citation Signal', 'url' => 'https://www.g2.com/products/new', 'how' => 'Claim free product profile; AI assistants cite reviews heavily.' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'F6S / BetaList / IndieHackers', 'da' => 83, 'rel' => 'Startup Profile Link', 'url' => 'https://www.f6s.com/', 'how' => 'Create free startup profile & share launch story.' ),
			array( 'cat' => 'SaaS & Business Directories', 'name' => 'WordPress.org Plugins', 'da' => 95, 'rel' => 'Dofollow Plugin Link', 'url' => 'https://wordpress.org/plugins/developers/add/', 'how' => 'Publish a free plugin for a DA 95 WordPress.org link.' ),
			array( 'cat' => 'PDF & Media Decks', 'name' => 'SlideShare / Issuu / SpeakerDeck', 'da' => 93, 'rel' => 'Document Link', 'url' => 'https://www.slideshare.net/upload', 'how' => 'Upload PDF checklist/deck with clickable links.' ),
			array( 'cat' => 'PDF & Media Decks', 'name' => 'YouTube Description', 'da' => 99, 'rel' => 'Video + 29.5% AI Overview', 'url' => 'https://studio.youtube.com/', 'how' => 'Record a 2-min walkthrough & embed it on your post!' ),
			array( 'cat' => 'Q&A & Communities', 'name' => 'Reddit (Niche Subreddits)', 'da' => 97, 'rel' => 'UGC + Top AI Citations', 'url' => 'https://www.reddit.com/', 'how' => 'Give a full helpful answer first; mention your guide naturally.' ),
			array( 'cat' => 'Q&A & Communities', 'name' => 'Quora', 'da' => 93, 'rel' => 'Q&A + AI Citations', 'url' => 'https://www.quora.com/', 'how' => 'Answer real niche questions with 200+ words & source link.' ),
		);
	}
	public static function probe_url( string $src, string $target ): array {
		$res = wp_remote_get( $src, array( 'timeout' => 10, 'user-agent' => 'Mozilla/5.0 (compatible; SEODivio/2.3; +' . home_url() . ')' ) );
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
		return $added;
	}
	public static function find_live_opportunities( string $niche, bool $force = false ): array {
		$niche = trim( sanitize_text_field( $niche ) ) ?: Divio_Gemini::primary_niche(); $ck = 'divio_opps_live_' . md5( strtolower( $niche ) );
		if ( ! $force && is_array( $c = get_transient( $ck ) ) ) { return $c; }
		$out = array( 'niche' => $niche, 'reddit' => array(), 'hn' => array(), 'devto' => array(), 'searches' => array() );
		$sort = array( 'new', 'relevance', 'comments' )[ wp_rand( 0, 2 ) ];
		$red = wp_remote_get( 'https://www.reddit.com/search.json?q=' . rawurlencode( $niche ) . '&sort=' . $sort . '&limit=12', array( 'timeout' => 5, 'user-agent' => 'WordPress/SEODivio-2.3 (+' . home_url() . ')' ) );
		if ( ! is_wp_error( $red ) && 200 === (int) wp_remote_retrieve_response_code( $red ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $red ), true )['data']['children'] ?? array() ) as $ch ) {
				$d = $ch['data'] ?? array(); if ( ! empty( $d['permalink'] ) ) { $out['reddit'][] = array( 'title' => (string) ( $d['title'] ?? '' ), 'sub' => 'r/' . ( $d['subreddit'] ?? '' ), 'comments' => (int) ( $d['num_comments'] ?? 0 ), 'url' => 'https://www.reddit.com' . $d['permalink'] ); }
			}
		}
		$hn = wp_remote_get( 'https://hn.algolia.com/api/v1/search_by_date?query=' . rawurlencode( $niche ) . '&tags=story&hitsPerPage=8', array( 'timeout' => 5 ) );
		if ( ! is_wp_error( $hn ) && 200 === (int) wp_remote_retrieve_response_code( $hn ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $hn ), true )['hits'] ?? array() ) as $h ) {
				if ( ! empty( $h['objectID'] ) && ! empty( $h['title'] ) ) { $out['hn'][] = array( 'title' => (string) $h['title'], 'comments' => (int) ( $h['num_comments'] ?? 0 ), 'url' => 'https://news.ycombinator.com/item?id=' . $h['objectID'] ); }
			}
		}
		$tag = preg_replace( '/[^a-z0-9]/', '', strtolower( explode( ' ', $niche )[0] ?? 'seo' ) );
		$dev = wp_remote_get( 'https://dev.to/api/articles?per_page=6&tag=' . rawurlencode( $tag ?: 'seo' ), array( 'timeout' => 5 ) );
		if ( ! is_wp_error( $dev ) && 200 === (int) wp_remote_retrieve_response_code( $dev ) ) {
			foreach ( ( json_decode( (string) wp_remote_retrieve_body( $dev ), true ) ?: array() ) as $a ) { if ( ! empty( $a['url'] ) ) { $out['devto'][] = array( 'title' => (string) ( $a['title'] ?? '' ), 'url' => esc_url_raw( $a['url'] ) ); } }
		}
		$out['searches'] = array(
			'Individual Niche Blogs Accepting Guest Posts' => 'https://www.google.com/search?q=' . rawurlencode( "\"{$niche}\" (\"write for us\" OR \"submit a guest post\") -inurl:list -\"best guest post sites\" -\"100\"" ),
			'Resource Pages ("useful links" in your niche)' => 'https://www.google.com/search?q=' . rawurlencode( "\"{$niche}\" (\"useful resources\" OR \"helpful links\" OR \"recommended tools\") -youtube" ),
			'Niche Forums & Communities' => 'https://www.google.com/search?q=' . rawurlencode( "\"{$niche}\" (inurl:forum OR inurl:community OR site:quora.com)" ),
		);
		set_transient( $ck, $out, 15 * MINUTE_IN_SECONDS ); return $out;
	}
}

class Divio_Cron {
	public static function init() {
		add_action( 'divio_daily_link_check', function () { Divio_Link_Monitor::auto_discover(); Divio_Link_Monitor::check_batch( 15 ); } );
		add_action( 'divio_weekly_spam_audit', array( __CLASS__, 'weekly' ) );
		add_action( 'divio_continue_audit', array( __CLASS__, 'weekly' ), 10, 2 );
		add_action( 'divio_expire_work', array( 'Divio_Auditors', 'cleanup' ) );
	}
	public static function weekly( string $token = '', int $offset = 0 ) {
		Divio_DB::maybe_upgrade(); $result = Divio_Auditors::run_batch( $offset, 8, $token );
		if ( ! empty( $result['error'] ) ) { set_transient( 'divio_notice', array( 'warning', $result['error'] ), DAY_IN_SECONDS ); return; }
		if ( ! $result['finished'] ) { wp_schedule_single_event( time() + 15, 'divio_continue_audit', array( $result['token'], $result['next_offset'] ) ); return; }
		Divio_AI_Questions::auto_find_all( '', true );
	}
	public static function schedule() {
		if ( ! wp_next_scheduled( 'divio_expire_work' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'divio_expire_work' ); }
		if ( ! wp_next_scheduled( 'divio_daily_link_check' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'divio_daily_link_check' ); }
		if ( ! wp_next_scheduled( 'divio_weekly_spam_audit' ) ) { wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'divio_weekly_spam_audit' ); }
	}
	public static function unschedule() { wp_clear_scheduled_hook( 'divio_expire_work' ); wp_unschedule_hook( 'divio_continue_audit' ); wp_clear_scheduled_hook( 'divio_daily_link_check' ); wp_clear_scheduled_hook( 'divio_weekly_spam_audit' ); }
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
	private static $batch_progress = null;

	public static function init() {
		add_action( 'admin_menu', function () { add_menu_page( 'SEO Starter Divio', 'SEO Starter Divio', 'manage_options', 'seo-starter-divio', array( __CLASS__, 'render' ), 'dashicons-shield-alt', 58 ); } );
		add_action( 'admin_init', array( 'Divio_DB', 'maybe_upgrade' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'actions' ) );
		add_action( 'admin_post_divio_bw_pdf', array( __CLASS__, 'render_bw_pdf' ) );
		add_action( 'admin_post_divio_export_md', array( __CLASS__, 'export_evidence_md' ) );
	}
	private static function go( string $tab, array $ex = array() ) { wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'seo-starter-divio', 'tab' => $tab ), $ex ), admin_url( 'admin.php' ) ) ); exit; }

	/**
	 * Dynamic diagnosis + 4-week blueprint specifically for sites with ZERO visitors / 0 clicks.
	 */
	public static function zero_traffic_plan( array $tech, array $sum ): array {
		$why = array();
		foreach ( $tech as $c ) { if ( in_array( $c['sev'], array( 'CRITICAL', 'HIGH' ), true ) ) { $why[] = "{$c['label']}: {$c['detail']} -> {$c['how']}"; } }
		if ( $sum['audited'] < 8 ) { $why[] = "Low Indexable Page Count ({$sum['audited']} pages): Google & LLMs need 8-15+ focused pages to recognize topical authority."; }
		if ( $sum['audited'] > 0 && $sum['avg_content'] < 75 ) { $why[] = "Average Content Quality is {$sum['avg_content']}/100: Thin/weak pages do not pass initial Google quality thresholds."; }
		$posted = get_option( 'divio_posted_platforms', array() ); $pcnt = is_array( $posted ) ? count( $posted ) : 0;
		if ( 0 === $pcnt && 0 === $sum['total_links'] ) { $why[] = 'Zero External Authority (0 High-DA links/mentions): New sites with 0 external signals stay invisible in search & AI answers.'; }

		$weeks = array(
			'Week 1 — Fix Indexing & Trust' => 'Fix any CRITICAL/HIGH technical checks above, verify XML Sitemap in Google Search Console, and publish About/Contact/Privacy pages.',
			'Week 2 — Publish 5-10 Easy Long-Tail Guides' => 'Go to Keyword Planner + Gemini -> click "Generate 15 Easy Long-Tail Keywords" (no CSV needed) -> publish 5-10 Answer-First guides with visible FAQs & 1 YouTube embed.',
			'Week 3 — Build Initial DA & AI Citations' => 'Go to Free High-DA Backlinks -> post on LinkedIn Pulse, Medium, Dev.to, Product Hunt/AlternativeTo, YouTube & answer 3 live Reddit threads.',
			'Week 4 — Interlink & Push First Impressions' => 'Fix all Orphan pages in Orphans & Links, link every blog post to your money pages (/pricing, /services, /contact), and track first GSC impressions.',
		);
		return array( 'why' => $why ?: array( 'No critical technical blocker found — your main bottleneck is building topical authority & initial High-DA external citations.' ), 'weeks' => $weeks );
	}

	public static function top_priorities( array $tech, array $cross, array $sum ): array {
		$top = array();
		foreach ( $tech as $c ) { if ( 'CRITICAL' === $c['sev'] ) { $top[] = "[CRITICAL TECH] {$c['label']}: {$c['how']}"; } }
		if ( ! empty( $cross['zero_traffic'] ) ) { $top[] = '[0 VISITORS / 0 CLICKS] Open the "0-Traffic Rescue Plan" tab -> fix blockers + generate 15 easy starter keywords + post on 5 Free High-DA sites.'; }
		if ( ! empty( $cross['high_bounce'][0] ) ) { $hb = $cross['high_bounce'][0]; $top[] = "[HIGH BOUNCE] {$hb['path']} has {$hb['bounce']}% bounce -> Rewrite opening paragraph to match intent."; }
		if ( ! empty( $cross['striking'][0] ) ) { $st = $cross['striking'][0]; $top[] = "[PAGE-1 PUSH #4-15] \"{$st['key']}\" ranks #{$st['position']} -> Add dedicated H2 + 50w answer + 2 internal links."; }
		if ( $sum['orphans'] > 0 ) { $top[] = "[ORPHANS] {$sum['orphans']} page(s) have 0 incoming links -> Add internal links."; }
		if ( $sum['high_spam'] > 0 ) { $top[] = "[SPAM / COLLAPSE RISK] {$sum['high_spam']} page(s) flagged -> Humanize copy & cite primary sources."; }
		return array_slice( array_values( array_unique( $top ) ), 0, 5 );
	}

	public static function build_page_steps( object $row, array $arch, array $decay_map ): array {
		$steps = array(); $pid = (int) $row->post_id; $url = Divio_SEO_Plugin::norm_url( (string) get_permalink( $pid ) );
		if ( ! empty( $decay_map[ $url ] ) ) { $dc = $decay_map[ $url ]; $steps[] = "URGENT TRAFFIC DECAY: Clicks dropped {$dc['prev_clicks']} -> {$dc['cur_clicks']} (Pos +{$dc['pos_shift']}). Refresh stats & Query Fan-Out sections."; }
		foreach ( ( $arch['cannibalization'] ?? array() ) as $sig => $ids ) { if ( in_array( $pid, $ids, true ) ) { $steps[] = 'CANNIBALIZATION FIX: Competes on "' . $sig . '" with IDs ' . implode( ', ', array_diff( $ids, array( $pid ) ) ) . '. Merge (301 in Yoast/RankMath) or differentiate intent.'; } }
		foreach ( ( $arch['dup_titles'] ?? array() ) as $ids ) { if ( in_array( $pid, $ids, true ) ) { $steps[] = 'DUPLICATE TITLE FIX (Yoast/RankMath): Write a unique 35-60 char title.'; break; } }
		foreach ( ( $arch['dup_metas'] ?? array() ) as $ids ) { if ( in_array( $pid, $ids, true ) ) { $steps[] = 'DUPLICATE META FIX (Yoast/RankMath): Write a unique 125-155 char summary.'; break; } }
		if ( in_array( $pid, $arch['dead_pages'] ?? array(), true ) ) { $steps[] = '0-IMPRESSION PAGE (Search Console): Improve title/depth, add internal links, or merge/noindex in Yoast/RankMath.'; }
		foreach ( ( $arch['link_opps'] ?? array() ) as $lo ) {
			if ( (int) $lo['target_id'] === $pid ) { $steps[] = 'ADD INCOMING LINK: Open "' . get_the_title( $lo['source_id'] ) . '" -> link "' . $lo['phrase'] . '" to ' . $lo['target_url']; }
			if ( (int) $lo['source_id'] === $pid ) { $steps[] = 'ADD OUTGOING LINK: Link "' . $lo['phrase'] . '" to orphan ' . $lo['target_url']; }
		}
		if ( 0 === (int) $row->incoming_links ) { $steps[] = 'ORPHAN PAGE FIX: 0 incoming links. Link here from 2+ related posts or category hub.'; }
		foreach ( ( json_decode( (string) $row->recommendations, true ) ?: array() ) as $r ) { $steps[] = $r; }
		foreach ( ( json_decode( (string) $row->paragraph_edits, true ) ?: array() ) as $e ) { $steps[] = $e; }
		if ( $steps ) { $steps[] = 'FINAL STEP: Click Update in WordPress after edits, then Request Indexing in Google Search Console.'; }
		return array_values( array_unique( $steps ) );
	}

	public static function export_evidence_md() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); } check_admin_referer( 'divio_export_md' );
		$sum = Divio_DB::get_summary(); $tech = Divio_Technical_SEO::run(); $cross = Divio_Site_Kit::cross_analysis();
		$arch = get_option( 'divio_site_architecture', array() ); if ( ! is_array( $arch ) ) { $arch = array(); }
		$decay = Divio_Site_Kit::content_decay(); $decay_map = array(); foreach ( $decay as $d ) { $decay_map[ Divio_SEO_Plugin::norm_url( (string) $d['url'] ) ] = $d; }
		$kw_strat = get_option( 'divio_kw_strategy', array() );
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="seo-divio-evidence-pack-' . gmdate( 'Y-m-d' ) . '.md"' );
		echo '# SEO Starter Divio Evidence Pack — ' . home_url() . "\n";
		echo 'Generated: ' . current_time( 'Y-m-d H:i' ) . " | Health: {$sum['health']}/100 | Pages: {$sum['audited']} | Orphans: {$sum['orphans']}\n\n";
		if ( $cross['zero_traffic'] ) {
			$zp = self::zero_traffic_plan( $tech, $sum );
			echo "## Zero-Traffic Root Causes\n"; foreach ( $zp['why'] as $w ) { echo "- {$w}\n"; }
			echo "\n## 4-Week Launch Plan\n"; foreach ( $zp['weeks'] as $wk => $act ) { echo "- **{$wk}:** {$act}\n"; } echo "\n";
		}
		echo "## Top 5 Priorities\n"; foreach ( self::top_priorities( $tech, $cross, $sum ) as $tp ) { echo "- {$tp}\n"; }
		echo "\n## Technical SEO (23 Checks)\n"; foreach ( $tech as $c ) { echo "- [{$c['sev']}] {$c['label']}: {$c['detail']} -> {$c['how']}\n"; }
		if ( ! empty( $kw_strat['what_to_write'] ) ) {
			echo "\n## Gemini Keyword Strategy\n### What to Write\n"; foreach ( $kw_strat['what_to_write'] as $w ) { echo "- **{$w['keyword']}** -> Title: {$w['title']} | Include: {$w['must_include']}\n"; }
			echo "### What NOT to Write\n"; foreach ( $kw_strat['what_not_to_write'] ?? array() as $nw ) { echo "- **{$nw['keyword']}**: {$nw['reason']}\n"; }
		}
		echo "\n## Every Page Fix Checklist\n";
		foreach ( Divio_DB::get_audits( 500 ) as $row ) {
			echo '### ' . get_the_title( $row->post_id ) . ' (' . get_permalink( $row->post_id ) . ")\n";
			foreach ( self::build_page_steps( $row, $arch, $decay_map ) as $i => $st ) { echo ( $i + 1 ) . ". {$st}\n"; }
			echo "\n";
		}
		exit;
	}

	public static function render_bw_pdf() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); } check_admin_referer( 'divio_bw_pdf' );
		$pid = absint( $_GET['pid'] ?? 0 ); $audits = Divio_DB::get_audits( 1000, $pid );
		if ( empty( $audits ) ) { wp_die( 'No completed audit is available yet. Run Crawl All Sitemap Pages first.' ); }
		$sum = Divio_DB::get_summary(); $tech = Divio_Technical_SEO::run(); $cross = Divio_Site_Kit::cross_analysis();
		$arch = get_option( 'divio_site_architecture', array() ); if ( ! is_array( $arch ) ) { $arch = array(); }
		$psi = get_transient( 'divio_psi_mobile' ); $ailog = get_option( 'divio_ai_log', array() );
		$decay = Divio_Site_Kit::content_decay(); $decay_map = array(); foreach ( $decay as $d ) { $decay_map[ Divio_SEO_Plugin::norm_url( (string) $d['url'] ) ] = $d; }
		$kw_strat = get_option( 'divio_kw_strategy', array() );
		?><!doctype html><html><head><meta charset="utf-8"><title>SEO Starter Divio — Master Report</title>
		<style>@page{size:A4;margin:12mm}*{color:#000!important;background:#fff!important;box-sizing:border-box}body{font-family:Arial,sans-serif;font-size:11px;line-height:1.42;margin:0;padding:14px}h1{font-size:18px;border-bottom:2px solid #000;padding-bottom:5px;margin:0 0 8px}h2{font-size:13.5px;border-bottom:1.5px solid #000;padding-bottom:3px;margin:14px 0 7px}.no-print{margin-bottom:12px;padding:10px;border:1px solid #000}.btn{padding:6px 12px;border:1px solid #000;font-weight:bold;cursor:pointer}table{width:100%;border-collapse:collapse;margin-bottom:10px}th,td{border:1px solid #000;padding:4px 6px;text-align:left;vertical-align:top}.page-card{border:1.5px solid #000;padding:9px 11px;margin-bottom:12px;page-break-inside:avoid}.page-head{font-weight:bold;font-size:12.5px;border-bottom:1px solid #000;padding-bottom:4px;margin-bottom:5px}.snap{border:1px solid #000;padding:5px 7px;margin:5px 0 7px;font-size:10.5px}ul{margin:4px 0 6px;padding-left:16px}li{margin-bottom:3px}@media print{.no-print{display:none}body{padding:0}}</style>
		</head><body><div class="no-print"><button class="btn" onclick="window.print()">Print / Save as Black &amp; White PDF</button></div>
		<h1>SEO STARTER DIVIO — 2026/2027 STEP-BY-STEP AUDIT REPORT</h1>
		<p><strong>Site:</strong> <?php echo esc_html( home_url() ); ?> | <strong>Health:</strong> <?php echo esc_html( $sum['health'] ); ?>/100 | <strong>Sitemap Pages:</strong> <?php echo esc_html( $sum['audited'] ); ?> | <strong>Orphans:</strong> <?php echo esc_html( $sum['orphans'] ); ?> | <strong>Date:</strong> <?php echo esc_html( current_time( 'Y-m-d H:i' ) ); ?></p>
		<?php if ( ! $pid ) : ?>
			<?php if ( $cross['zero_traffic'] ) : $zp = self::zero_traffic_plan( $tech, $sum ); ?>
				<h2>0. Zero-Visitors Rescue Diagnosis &amp; 4-Week Launch Plan</h2><ul>
				<?php foreach ( $zp['why'] as $w ) { echo '<li>[WHY 0 TRAFFIC] ' . esc_html( $w ) . '</li>'; }
				foreach ( $zp['weeks'] as $wk => $act ) { echo '<li>[ ] <strong>' . esc_html( $wk ) . ':</strong> ' . esc_html( $act ) . '</li>'; } ?></ul>
			<?php endif; ?>
			<h2>1. This Week's Top 5 Priorities</h2><ul>
			<?php foreach ( self::top_priorities( $tech, $cross, $sum ) as $tp ) { echo '<li>[ ] ' . esc_html( $tp ) . '</li>'; } ?></ul>
			<?php if ( is_array( $psi ) && empty( $psi['error'] ) ) : ?><p><strong>Mobile PageSpeed Lab:</strong> <?php echo esc_html( $psi['score'] ); ?>/100 | LCP: <?php echo esc_html( $psi['lcp'] ); ?> | TBT: <?php echo esc_html( $psi['tbt'] ); ?> | CLS: <?php echo esc_html( $psi['cls'] ); ?></p><?php endif; ?>
			<h2>2. Site-Wide Technical SEO &amp; LLM Checks (23 Checks)</h2><table><thead><tr><th>Check</th><th>Severity</th><th>Status</th><th>How to Fix</th></tr></thead><tbody>
			<?php foreach ( $tech as $c ) : ?><tr><td><?php echo esc_html( $c['label'] ); ?></td><td><strong>[<?php echo esc_html( $c['sev'] ); ?>]</strong></td><td><?php echo esc_html( $c['detail'] ); ?></td><td><?php echo esc_html( $c['how'] ); ?></td></tr><?php endforeach; ?></tbody></table>
			<?php if ( ! empty( $kw_strat['what_to_write'] ) ) : ?>
				<h2>3. Keyword Planner + Gemini Strategy (What to Write vs What NOT to Write)</h2><ul>
				<?php foreach ( $kw_strat['what_to_write'] as $w ) { echo '<li>[WRITE] <strong>' . esc_html( $w['keyword'] ?? '' ) . '</strong> -> "' . esc_html( $w['title'] ?? '' ) . '" (' . esc_html( $w['must_include'] ?? '' ) . ')</li>'; }
				foreach ( $kw_strat['what_not_to_write'] ?? array() as $nw ) { echo '<li>[DO NOT WRITE] <strong>' . esc_html( $nw['keyword'] ?? '' ) . '</strong> — ' . esc_html( $nw['reason'] ?? '' ) . '</li>'; } ?></ul>
			<?php endif; ?>
			<h2>4. AI Signals &amp; LLM Referral Velocity</h2><p><strong>AI Bots:</strong> <?php echo esc_html( wp_json_encode( $ailog['bots'] ?? array() ) ); ?> | <strong>Monthly LLM Referrals:</strong> <?php echo esc_html( wp_json_encode( $ailog['monthly'] ?? array() ) ); ?></p>
		<?php endif; ?>
		<h2><?php echo $pid ? 'Step-by-Step Page Fix Checklist' : '5. Every Sitemap Page — Step-by-Step Checklists'; ?></h2>
		<?php foreach ( $audits as $row ) :
			$p = get_post( $row->post_id ); $s_tmp = null; $wc = $p ? str_word_count( wp_strip_all_tags( Divio_Auditors::get_real_html( $p, $s_tmp, false ) ) ) : 0;
			$ts = $p ? strtotime( $p->post_modified_gmt ) : 0; $days = ( $ts && $ts > 0 ) ? (int) floor( ( time() - $ts ) / DAY_IN_SECONDS ) : 0;
			$au = $p ? get_userdata( (int) $p->post_author ) : null; $steps = self::build_page_steps( $row, $arch, $decay_map );
			?>
		<div class="page-card"><div class="page-head"><?php echo esc_html( get_the_title( $row->post_id ) ?: '(No title)' ); ?> (#<?php echo esc_html( $row->post_id ); ?>) — Content: <?php echo esc_html( $row->content_score ); ?>/100 | Spam: <?php echo esc_html( $row->spam_risk_score ); ?>/100 | AI: <?php echo esc_html( $row->ai_citation_score ); ?>/100</div>
		<div class="snap"><strong>URL:</strong> <?php echo esc_html( get_permalink( $row->post_id ) ); ?> | <strong>Words:</strong> <?php echo esc_html( $wc ); ?> | <strong>Updated:</strong> <?php echo esc_html( $days ); ?>d ago | <strong>Author:</strong> <?php echo esc_html( $au ? $au->user_login : '-' ); ?> | <strong>Links:</strong> <?php echo esc_html( $row->incoming_links . '/' . $row->outgoing_internal ); ?><br>
		<strong>Title (<?php echo esc_html( Divio_SEO_Plugin::slen( $row->seo_title ) ); ?>c):</strong> <?php echo esc_html( $row->seo_title ); ?><br>
		<strong>Meta (<?php echo esc_html( Divio_SEO_Plugin::slen( $row->meta_desc ) ); ?>c):</strong> <?php echo esc_html( $row->meta_desc ?: '(EMPTY)' ); ?></div>
		<?php if ( empty( $steps ) ) : ?><p><strong>[PASS]</strong> Clean.</p><?php else : ?>
		<ul><?php $n = 1; foreach ( $steps as $st ) { echo '<li>[ ] <strong>Step ' . esc_html( $n++ ) . ':</strong> ' . esc_html( $st ) . '</li>'; } ?></ul>
		<?php endif; ?></div><?php endforeach; ?><script>window.onload=function(){setTimeout(function(){window.print();},250);};</script></body></html><?php exit;
	}

	private static function cleanup_panel() {
		global $wpdb; $job = get_option( Divio_Auditors::JOB, array() ); $log = get_option( 'divio_ai_log', array() ); $when = get_option( 'divio_last_audit_time', '' );
		$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Divio_DB::table_audits() ); $staged = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Divio_DB::stage() );
		echo '<div class="divio-box"><h2>Audit Storage</h2><p>Latest report: ' . esc_html( $when ?: 'None yet' ) . ' · ' . esc_html( $rows ) . ' pages · Temporary rows: ' . esc_html( $staged ) . '</p>';
		if ( ! empty( $job['token'] ) ) {
			echo '<p>In progress: ' . esc_html( $job['offset'] . ' / ' . count( $job['ids'] ) ) . ' <a class="button button-primary" href="' . esc_url( self::crawl_link( $job['offset'], $job['token'] ) ) . '">Resume</a></p>';
			self::cleanup_form( 'discard', 'Discard unfinished audit', 'Delete temporary rows only.', $job['token'] );
		}
		echo '</div><div class="divio-box"><h2>AI Traffic Log</h2><p>Bots: ' . esc_html( array_sum( (array) ( $log['bots'] ?? array() ) ) ) . ' | Referrals: ' . esc_html( array_sum( (array) ( $log['refs'] ?? array() ) ) ) . '</p>';
		echo '<form method="post" style="margin:10px 0">'; wp_nonce_field( 'divio_retention' );
		echo '<label><input type="checkbox" name="reset_ai" value="1" ' . checked( (bool) get_option( 'divio_reset_ai_after_audit', false ), true, false ) . '> Reset AI traffic log after each audit</label> <button class="button" name="divio_retention" value="1">Save</button></form>';
		self::cleanup_form( 'traffic', 'Clear AI traffic log', 'Reset AI bot & referral counters.' );
		echo '</div>';
	}
	private static function cleanup_form( string $action, string $label, string $warning, string $token = '' ) {
		echo '<form method="post">'; wp_nonce_field( 'divio_cleanup_' . $action . $token );
		echo '<input type="hidden" name="divio_token" value="' . esc_attr( $token ) . '"><label><input type="checkbox" required name="divio_confirm" value="1"> ' . esc_html( $warning ) . '</label> <button class="button" name="divio_cleanup" value="' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button></form>';
	}
	private static function crawl_link( int $offset, string $token ): string {
		return add_query_arg( array( 'page' => 'seo-starter-divio', 'tab' => 'reports', 'crawl_offset' => $offset, 'divio_run' => $token, '_wpnonce' => wp_create_nonce( 'divio_crawl_' . $token . '_' . $offset ) ), admin_url( 'admin.php' ) );
	}

	public static function actions() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		if ( isset( $_GET['page'], $_GET['crawl_offset'] ) && 'seo-starter-divio' === $_GET['page'] ) {
			$offset = absint( $_GET['crawl_offset'] ); $token = sanitize_key( wp_unslash( $_GET['divio_run'] ?? '' ) );
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'divio_crawl_' . $token . '_' . $offset ) ) {
				$res = Divio_Auditors::run_batch( $offset, 8, $token );
				if ( empty( $res['finished'] ) ) { self::$batch_progress = $res; return; }
				$msg = ! empty( $res['error'] ) ? array( 'error', $res['error'] ) : array( 'success', 'Crawl complete! Audited ' . ( $res['audited'] ?? 0 ) . ' sitemap pages.' );
				set_transient( 'divio_notice', $msg, 60 ); self::go( 'reports' );
			}
		}
		if ( isset( $_POST['divio_zero_kw'] ) ) {
			check_admin_referer( 'divio_zero_kw_action' );
			$res = Divio_Gemini::analyze_keywords( array(), true );
			set_transient( 'divio_notice', array( empty( $res['error'] ) ? 'success' : 'error', empty( $res['error'] ) ? 'Gemini generated 15 starter long-tail keywords for your 0-traffic site!' : $res['error'] ), 60 );
			self::go( 'keywords' );
		}
		if ( isset( $_POST['divio_analyze_kw'] ) ) {
			check_admin_referer( 'divio_kw_action' );
			$raw = '';
			if ( ! empty( $_FILES['kw_csv']['tmp_name'] ) && is_uploaded_file( $_FILES['kw_csv']['tmp_name'] ) ) { $raw = (string) file_get_contents( $_FILES['kw_csv']['tmp_name'] ); }
			$paste = sanitize_textarea_field( wp_unslash( $_POST['kw_paste'] ?? '' ) );
			$kws = Divio_Gemini::parse_keyword_csv( $raw ?: $paste );
			$res = Divio_Gemini::analyze_keywords( $kws, false );
			set_transient( 'divio_notice', array( empty( $res['error'] ) ? 'success' : 'error', empty( $res['error'] ) ? 'Gemini analyzed ' . count( $kws ) . ' keywords!' : $res['error'] ), 60 );
			self::go( 'keywords' );
		}
		if ( isset( $_POST['divio_retention'] ) ) { check_admin_referer( 'divio_retention' ); update_option( 'divio_reset_ai_after_audit', '1' === ( $_POST['reset_ai'] ?? '' ) ? 1 : 0, false ); set_transient( 'divio_notice', array( 'success', 'Preference saved.' ), 60 ); self::go( 'cleanup' ); }
		if ( isset( $_POST['divio_cleanup'] ) ) {
			$action = sanitize_key( wp_unslash( $_POST['divio_cleanup'] ) ); $token = sanitize_key( wp_unslash( $_POST['divio_token'] ?? '' ) ); check_admin_referer( 'divio_cleanup_' . $action . $token );
			if ( 'traffic' === $action ) { Divio_Auditors::reset_traffic(); set_transient( 'divio_notice', array( 'success', 'Traffic log cleared.' ), 60 ); }
			elseif ( 'discard' === $action ) { Divio_Auditors::cleanup( $token, false ); set_transient( 'divio_notice', array( 'success', 'Temporary audit discarded.' ), 60 ); }
			self::go( 'cleanup' );
		}
		if ( isset( $_POST['divio_mark_posted'] ) ) {
			check_admin_referer( 'divio_posted' ); $pname = sanitize_text_field( wp_unslash( $_POST['plat_name'] ?? '' ) ); $purl = esc_url_raw( wp_unslash( $_POST['posted_url'] ?? '' ) );
			$done = get_option( 'divio_posted_platforms', array() ); if ( ! is_array( $done ) ) { $done = array(); }
			if ( $pname ) { $done[ $pname ] = current_time( 'Y-m-d' ); update_option( 'divio_posted_platforms', $done, false ); }
			if ( $purl ) { Divio_DB::insert_link( $purl, home_url(), Divio_Link_Monitor::classify_url( $purl ) ); }
			set_transient( 'divio_notice', array( 'success', "Marked '{$pname}' as posted!" ), 40 ); self::go( 'where-to-post' );
		}
		if ( isset( $_GET['divio_unpost'] ) ) {
			$pname = sanitize_text_field( wp_unslash( $_GET['divio_unpost'] ) ); check_admin_referer( 'divio_unpost_' . md5( $pname ) );
			$done = get_option( 'divio_posted_platforms', array() ); if ( is_array( $done ) && isset( $done[ $pname ] ) ) { unset( $done[ $pname ] ); update_option( 'divio_posted_platforms', $done, false ); }
			self::go( 'where-to-post' );
		}
		if ( isset( $_GET['divio_del_link'] ) ) { $lid = absint( $_GET['divio_del_link'] ); check_admin_referer( 'divio_dl_' . $lid ); Divio_DB::delete_link( $lid ); self::go( 'where-to-post' ); }
		if ( isset( $_POST['divio_refresh_opps'] ) ) { check_admin_referer( 'divio_ro' ); $n = sanitize_text_field( wp_unslash( $_POST['niche'] ?? '' ) ); Divio_Link_Monitor::find_live_opportunities( $n, true ); self::go( 'where-to-post', $n ? array( 'niche' => $n ) : array() ); }
		if ( isset( $_POST['divio_run_audit'] ) ) { check_admin_referer( 'divio_audit' ); wp_safe_redirect( self::crawl_link( 0, '' ) ); exit; }
		if ( isset( $_POST['divio_refresh_tech'] ) ) { check_admin_referer( 'divio_rt' ); Divio_Technical_SEO::run( true ); self::go( 'technical-seo' ); }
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
			set_transient( 'divio_notice', array( 'error', 'ZipArchive not enabled.' ), 30 ); self::go( 'settings' );
		}
		if ( isset( $_POST['divio_discover_links'] ) ) { check_admin_referer( 'divio_disc' ); $c = Divio_Link_Monitor::auto_discover(); set_transient( 'divio_notice', array( 'success', "Discovered {$c} referrer backlink(s)." ), 40 ); self::go( 'where-to-post' ); }
		if ( isset( $_POST['divio_check_batch'] ) ) { check_admin_referer( 'divio_cb' ); Divio_Link_Monitor::check_batch( 10 ); self::go( 'where-to-post' ); }
		if ( isset( $_POST['divio_refresh_questions'] ) ) { check_admin_referer( 'divio_rq' ); Divio_AI_Questions::auto_find_all( '', true ); self::go( 'ai-citations' ); }
		if ( isset( $_POST['divio_refresh_sk'] ) ) { check_admin_referer( 'divio_sk' ); Divio_Site_Kit::clear_cache(); self::go( 'site-kit' ); }
		if ( isset( $_POST['divio_save_settings'] ) ) {
			check_admin_referer( 'divio_set' );
			update_option( 'divio_seo_settings', array(
				'auto_backlink_catch' => isset( $_POST['auto_backlink_catch'] ) ? 1 : 0,
				'thin_word_limit' => max( 50, absint( $_POST['thin_word_limit'] ?? 250 ) ),
				'affiliate_patterns' => sanitize_text_field( wp_unslash( $_POST['affiliate_patterns'] ?? '' ) ),
				'psi_api_key' => sanitize_text_field( wp_unslash( $_POST['psi_api_key'] ?? '' ) ),
				'gemini_api_key' => sanitize_text_field( wp_unslash( $_POST['gemini_api_key'] ?? '' ) ),
				'gemini_model' => sanitize_text_field( wp_unslash( $_POST['gemini_model'] ?? 'gemini-3.8-flash' ) ),
				'update_manifest_url' => esc_url_raw( wp_unslash( $_POST['update_manifest_url'] ?? '' ) ),
			) );
			Divio_Updater::clear_cache(); set_transient( 'divio_notice', array( 'success', 'Settings saved.' ), 30 ); self::go( 'settings' );
		}
	}

	private static function pill( string $txt, string $cls ): string { return '<span class="divio-pill ' . esc_attr( $cls ) . '">' . esc_html( $txt ) . '</span>'; }

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		if ( is_array( self::$batch_progress ) ) {
			$res = self::$batch_progress; $next = self::crawl_link( $res['next_offset'], $res['token'] );
			echo '<div class="wrap"><div class="notice notice-info"><p><strong>Crawling Sitemap Pages &amp; Reading All Paragraphs...</strong> Checked <strong>' . esc_html( $res['done'] ) . ' / ' . esc_html( $res['total'] ) . '</strong> items...</p></div></div><meta http-equiv="refresh" content="0;url=' . esc_url( $next ) . '">';
			return;
		}
		$tab  = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$tabs = array( 'dashboard' => 'Dashboard', 'zero-traffic' => '0-Traffic Rescue Plan', 'reports' => 'Reports & PDF', 'keywords' => 'Keyword Planner + Gemini', 'where-to-post' => 'Free High-DA Backlinks', 'technical-seo' => 'Technical SEO (23)', 'architecture' => 'Orphans, Decay & Links', 'ai-citations' => 'Questions & AI Log', 'site-kit' => 'Site Kit (GSC+GA4)', 'spam-audit' => 'Spam & Collapse Risk', 'cleanup' => 'Logs & Cleanup', 'settings' => 'Settings & Export' );
		$not  = get_transient( 'divio_notice' ); if ( $not ) { delete_transient( 'divio_notice' ); }
		$pdf_all = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf' ), 'divio_bw_pdf' );
		$md_pack = wp_nonce_url( admin_url( 'admin-post.php?action=divio_export_md' ), 'divio_export_md' );
		?>
		<style>.divio-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin:16px 0}.divio-card,.divio-box{background:#fff;border:1px solid #dcdcde;padding:16px;border-radius:4px;margin-bottom:16px}.divio-card{border-left:4px solid #2271b1}.divio-warn{border-left-color:#d63638}.divio-ok{border-left-color:#00a32a}.divio-num{font-size:24px;font-weight:700;margin:4px 0}.divio-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;color:#fff}.pill-red{background:#d63638}.pill-yellow{background:#dba617;color:#1d2327}.pill-green{background:#00a32a}.divio-list{margin:0;padding-left:16px}</style>
		<div class="wrap">
			<h1>SEO Starter Divio <small>v<?php echo esc_html( DIVIO_SEO_VERSION ); ?> (Read-Only)</small></h1>
			<?php if ( $not ) : ?><div class="notice notice-<?php echo esc_attr( $not[0] ); ?>"><p><?php echo esc_html( $not[1] ); ?></p></div><?php endif; ?>
			<nav class="nav-tab-wrapper"><?php foreach ( $tabs as $k => $lbl ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-starter-divio&tab=' . $k ) ); ?>" class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $lbl ); ?></a><?php endforeach; ?></nav>
			<div style="margin-top:16px;">
				<?php
				if ( 'zero-traffic' === $tab ) {
					$tech = Divio_Technical_SEO::run(); $sum = Divio_DB::get_summary(); $zp = self::zero_traffic_plan( $tech, $sum );
					echo '<div class="divio-box" style="border-left:4px solid #d63638"><h2>Why This Website Has 0 Visitors (Root-Cause Diagnosis)</h2><ul class="divio-list">';
					foreach ( $zp['why'] as $w ) { echo '<li>' . esc_html( $w ) . '</li>'; }
					echo '</ul></div><div class="divio-box"><h2>4-Week "0-to-1,000 Visitors" Action Blueprint</h2><table class="widefat striped"><thead><tr><th>Phase</th><th>Exact Steps to Execute</th></tr></thead><tbody>';
					foreach ( $zp['weeks'] as $wk => $act ) { echo '<tr><td><strong>' . esc_html( $wk ) . '</strong></td><td>' . esc_html( $act ) . '</td></tr>'; }
					echo '</tbody></table><p style="margin-top:12px"><form method="post">'; wp_nonce_field( 'divio_zero_kw_action' );
					echo '<button name="divio_zero_kw" class="button button-primary button-hero">Ask Gemini: Give Me 15 Easy Long-Tail Keywords (No CSV Needed)</button></form></p></div>';
				} elseif ( 'keywords' === $tab ) {
					$strat = get_option( 'divio_kw_strategy', array() );
					echo '<div class="divio-box"><h2>Google Keyword Planner + Gemini Strategy (What to Write vs What NOT to Write)</h2>';
					echo '<p>Upload a <strong>Google Keyword Planner CSV</strong>, paste keywords below, OR click the 0-Traffic button if you have no CSV yet.</p>';
					echo '<form method="post" style="margin-bottom:14px">'; wp_nonce_field( 'divio_zero_kw_action' ); echo '<button name="divio_zero_kw" class="button button-secondary">Auto-Generate 15 Easy Starter Keywords for 0-Traffic Site (No CSV Needed)</button></form><hr>';
					echo '<form method="post" enctype="multipart/form-data">'; wp_nonce_field( 'divio_kw_action' );
					echo '<p><input type="file" name="kw_csv" accept=".csv,.tsv,.txt"></p>';
					echo '<p><textarea name="kw_paste" rows="5" class="large-text" placeholder="Or paste keywords (one per line, or keyword, volume, competition)..."></textarea></p>';
					echo '<button name="divio_analyze_kw" class="button button-primary">Analyze Keywords with Gemini</button></form></div>';
					if ( ! empty( $strat['what_to_write'] ) || ! empty( $strat['what_not_to_write'] ) ) {
						echo '<div class="divio-box"><h3>What to Write (New High-ROI Pages) <small>analyzed ' . esc_html( $strat['analyzed_at'] ?? '' ) . '</small></h3><table class="widefat striped"><thead><tr><th>Keyword</th><th>Suggested Title</th><th>Intent</th><th>Must Include (Fan-Out / Proof)</th><th>Link To</th></tr></thead><tbody>';
						foreach ( $strat['what_to_write'] ?? array() as $w ) { echo '<tr><td><strong>' . esc_html( $w['keyword'] ?? '' ) . '</strong></td><td>' . esc_html( $w['title'] ?? '' ) . '</td><td>' . esc_html( $w['intent'] ?? '' ) . '</td><td>' . esc_html( $w['must_include'] ?? '' ) . '</td><td>' . esc_html( $w['link_to_money_page'] ?? '' ) . '</td></tr>'; }
						echo '</tbody></table><h3 style="margin-top:16px">What NOT to Write (Cannibalization / Spam Risk)</h3><ul class="divio-list">';
						foreach ( $strat['what_not_to_write'] ?? array() as $nw ) { echo '<li><strong>' . esc_html( $nw['keyword'] ?? '' ) . ':</strong> ' . esc_html( $nw['reason'] ?? '' ) . '</li>'; }
						echo '</ul><h3 style="margin-top:16px">Existing Pages to Fix</h3><ul class="divio-list">';
						foreach ( $strat['existing_pages_to_fix'] ?? array() as $ef ) { echo '<li><strong>' . esc_html( $ef['page'] ?? '' ) . ':</strong> ' . esc_html( $ef['fix_action'] ?? '' ) . '</li>'; }
						echo '</ul></div>';
					}
				} elseif ( 'reports' === $tab ) {
					$arch = get_option( 'divio_site_architecture', array() ); if ( ! is_array( $arch ) ) { $arch = array(); }
					$decay_map = array(); foreach ( Divio_Site_Kit::content_decay() as $d ) { $decay_map[ Divio_SEO_Plugin::norm_url( (string) $d['url'] ) ] = $d; }
					echo '<div class="divio-box" style="display:flex;gap:10px;flex-wrap:wrap"><form method="post">'; wp_nonce_field( 'divio_audit' );
					echo '<button name="divio_run_audit" class="button button-primary">Crawl All Sitemap Pages</button></form><a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary">Save Step-by-Step Black &amp; White PDF</a><a href="' . esc_url( $md_pack ) . '" class="button">Export Evidence Pack (.md)</a></div>';
					echo '<table class="widefat striped"><thead><tr><th>Page</th><th>Scores</th><th>Step-by-Step Fix Checklist</th><th>PDF</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits( 1000 ) as $r ) {
						$steps = self::build_page_steps( $r, $arch, $decay_map );
						$pdf_one = wp_nonce_url( admin_url( 'admin-post.php?action=divio_bw_pdf&pid=' . $r->post_id ), 'divio_bw_pdf' );
						echo '<tr><td><strong><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></strong><br><small>' . esc_html( get_post_type( $r->post_id ) ) . '</small></td>';
						echo '<td>Content: ' . esc_html( $r->content_score ) . '<br>Spam: ' . esc_html( $r->spam_risk_score ) . '<br>AI: ' . esc_html( $r->ai_citation_score ) . '<br>In-Links: ' . esc_html( $r->incoming_links ) . '</td><td>';
						if ( empty( $steps ) ) { echo '<span style="color:#00a32a">PASS</span>'; } else { echo '<ol style="margin:0;padding-left:18px">'; foreach ( $steps as $st ) { echo '<li>' . esc_html( $st ) . '</li>'; } echo '</ol>'; }
						echo '</td><td><a href="' . esc_url( $pdf_one ) . '" target="_blank" class="button button-small">B&amp;W PDF</a></td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'where-to-post' === $tab ) {
					$niche = sanitize_text_field( wp_unslash( $_GET['niche'] ?? '' ) ); $cat_f = sanitize_text_field( wp_unslash( $_GET['cat'] ?? 'all' ) );
					$opps = Divio_Link_Monitor::find_live_opportunities( $niche ); $vault = Divio_Link_Monitor::high_da_free_platforms();
					$posted = get_option( 'divio_posted_platforms', array() ); if ( ! is_array( $posted ) ) { $posted = array(); }
					echo '<div class="divio-box"><h2>1. 24 Verified Free High-DA Places You Can Post &amp; Submit Today</h2><p>Filter: <a href="' . esc_url( admin_url( 'admin.php?page=seo-starter-divio&tab=where-to-post&cat=all' ) ) . '" class="button button-small">All (24)</a> ';
					foreach ( array( 'Articles / Web 2.0', 'SaaS & Business Directories', 'PDF & Media Decks', 'Q&A & Communities' ) as $cf ) { echo '<a href="' . esc_url( add_query_arg( array( 'page' => 'seo-starter-divio', 'tab' => 'where-to-post', 'cat' => $cf ), admin_url( 'admin.php' ) ) ) . '" class="button button-small">' . esc_html( $cf ) . '</a> '; }
					echo '</p><table class="widefat striped"><thead><tr><th>Platform</th><th>DA</th><th>Link Type</th><th>How to Post</th><th>Track / Add Live URL</th></tr></thead><tbody>';
					foreach ( $vault as $v ) {
						if ( 'all' !== $cat_f && $v['cat'] !== $cat_f ) { continue; }
						$is_done = ! empty( $posted[ $v['name'] ] );
						echo '<tr><td><a href="' . esc_url( $v['url'] ) . '" target="_blank"><strong>' . esc_html( $v['name'] ) . '</strong></a><br><small>' . esc_html( $v['cat'] ) . '</small></td>';
						echo '<td>' . self::pill( 'DA ' . $v['da'], 'pill-green' ) . '</td><td>' . esc_html( $v['rel'] ) . '</td><td>' . esc_html( $v['how'] ) . '</td><td>';
						if ( $is_done ) {
							$undo_u = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_unpost=' . rawurlencode( $v['name'] ) ), 'divio_unpost_' . md5( $v['name'] ) );
							echo '<span style="color:#00a32a"><strong>Posted (' . esc_html( $posted[ $v['name'] ] ) . ')</strong></span> <a href="' . esc_url( $undo_u ) . '" class="button button-small">Undo</a>';
						} else {
							echo '<form method="post">'; wp_nonce_field( 'divio_posted' ); echo '<input type="hidden" name="plat_name" value="' . esc_attr( $v['name'] ) . '"><input type="url" name="posted_url" placeholder="Paste live URL (optional)" style="width:180px"> <button name="divio_mark_posted" class="button button-small button-primary">Mark Posted</button></form>';
						}
						echo '</td></tr>';
					}
					echo '</tbody></table></div>';
					echo '<div class="divio-box"><h2>2. Live Threads &amp; Niche Guest Post Search (Topic: <em>' . esc_html( $opps['niche'] ) . '</em>)</h2><div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:10px"><form method="get"><input type="hidden" name="page" value="seo-starter-divio"><input type="hidden" name="tab" value="where-to-post"><input type="text" name="niche" class="regular-text" value="' . esc_attr( $niche ) . '" placeholder="Change topic..."> <button class="button">Search</button></form><form method="post">'; wp_nonce_field( 'divio_ro' ); echo '<input type="hidden" name="niche" value="' . esc_attr( $opps['niche'] ) . '"><button name="divio_refresh_opps" class="button button-primary">Shuffle / Refresh</button></form></div>';
					echo '<h3>Live Reddit Threads</h3><ul class="divio-list">'; foreach ( $opps['reddit'] as $rd ) { echo '<li><a href="' . esc_url( $rd['url'] ) . '" target="_blank">' . esc_html( $rd['title'] ) . '</a> (' . esc_html( $rd['sub'] . ', ' . $rd['comments'] . ' comments' ) . ')</li>'; } echo '</ul>';
					echo '<h3>Live Hacker News Threads (DA 91)</h3><ul class="divio-list">'; foreach ( $opps['hn'] as $hn ) { echo '<li><a href="' . esc_url( $hn['url'] ) . '" target="_blank">' . esc_html( $hn['title'] ) . '</a> (' . esc_html( $hn['comments'] ) . ' comments)</li>'; } echo '</ul>';
					echo '<h3>Live Dev.to Discussions (DA 86)</h3><ul class="divio-list">'; foreach ( $opps['devto'] as $dv ) { echo '<li><a href="' . esc_url( $dv['url'] ) . '" target="_blank">' . esc_html( $dv['title'] ) . '</a></li>'; } echo '</ul>';
					echo '<h3>Clean Guest Post Searches</h3><ul class="divio-list">'; foreach ( $opps['searches'] as $lbl => $su ) { echo '<li><a href="' . esc_url( $su ) . '" target="_blank"><strong>' . esc_html( $lbl ) . '</strong></a></li>'; } echo '</ul></div>';
					echo '<div class="divio-box"><h2>3. Tracked Backlinks</h2><div style="display:flex;gap:10px;margin-bottom:8px"><form method="post">'; wp_nonce_field( 'divio_disc' ); echo '<button name="divio_discover_links" class="button button-primary">Check Incoming Referrers</button></form><form method="post">'; wp_nonce_field( 'divio_cb' ); echo '<button name="divio_check_batch" class="button">Verify Next 10</button></form></div><table class="widefat striped"><thead><tr><th>Type</th><th>URL</th><th>HTTP</th><th>Status</th><th>Rel</th><th>Anchor</th><th>Del</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_links() as $l ) { $du = wp_nonce_url( admin_url( 'admin.php?page=seo-starter-divio&divio_del_link=' . $l->id ), 'divio_dl_' . $l->id ); echo '<tr><td>' . esc_html( strtoupper( $l->link_type ) ) . '</td><td><a href="' . esc_url( $l->source_url ) . '" target="_blank">' . esc_html( $l->source_url ) . '</a></td><td>' . esc_html( $l->last_status ?: '-' ) . '</td><td>' . ( $l->last_checked ? self::pill( $l->link_found ? 'LIVE' : 'MISSING', $l->link_found ? 'pill-green' : 'pill-red' ) : 'Pending' ) . '</td><td>' . esc_html( $l->rel_type ?: '-' ) . '</td><td>' . esc_html( $l->anchor_text ?: '-' ) . '</td><td><a href="' . esc_url( $du ) . '" class="button button-small">Delete</a></td></tr>'; }
					echo '</tbody></table></div>';
				} elseif ( 'technical-seo' === $tab ) {
					$psi = get_transient( 'divio_psi_mobile' );
					echo '<div class="divio-box"><h2>Mobile PageSpeed Insights</h2><div style="display:flex;gap:10px;flex-wrap:wrap"><form method="post">'; wp_nonce_field( 'divio_psi' ); echo '<button name="divio_run_psi" class="button button-primary">Run Mobile PageSpeed Check</button></form><form method="post">'; wp_nonce_field( 'divio_rt' ); echo '<button name="divio_refresh_tech" class="button">Re-Run 23 Technical Checks</button></form></div>';
					if ( is_array( $psi ) && empty( $psi['error'] ) ) { echo '<p style="margin-top:10px"><strong>Score:</strong> ' . esc_html( $psi['score'] ) . '/100 | <strong>LCP:</strong> ' . esc_html( $psi['lcp'] ) . ' | <strong>TBT:</strong> ' . esc_html( $psi['tbt'] ) . ' | <strong>CLS:</strong> ' . esc_html( $psi['cls'] ) . '</p>'; }
					echo '</div><div class="divio-box"><h2>23-Point Read-Only Technical SEO &amp; LLM Visibility Audit</h2><table class="widefat striped"><thead><tr><th>Check</th><th>Severity</th><th>Status</th><th>How to Fix</th></tr></thead><tbody>';
					foreach ( Divio_Technical_SEO::run() as $c ) { $cls = 'PASS' === $c['sev'] ? 'pill-green' : ( 'MED' === $c['sev'] ? 'pill-yellow' : 'pill-red' ); echo '<tr><td><strong>' . esc_html( $c['label'] ) . '</strong></td><td>' . self::pill( $c['sev'], $cls ) . '</td><td>' . esc_html( $c['detail'] ) . '</td><td>' . esc_html( $c['how'] ) . '</td></tr>'; }
					echo '</tbody></table></div>';
				} elseif ( 'architecture' === $tab ) {
					$arch = get_option( 'divio_site_architecture', array() ); if ( ! is_array( $arch ) ) { $arch = array(); }
					$auds = Divio_DB::get_audits( 1000 ); $decay = Divio_Site_Kit::content_decay();
					echo '<div class="divio-box"><h2>Content Decay (Last 28d vs Prior 28d)</h2>';
					if ( empty( $decay ) ) { echo '<p>No decaying pages detected.</p>'; } else { echo '<table class="widefat striped"><thead><tr><th>URL</th><th>Prev</th><th>Now</th><th>Diff</th><th>Pos</th></tr></thead><tbody>'; foreach ( $decay as $d ) { echo '<tr><td>' . esc_html( $d['url'] ) . '</td><td>' . esc_html( $d['prev_clicks'] ) . '</td><td>' . esc_html( $d['cur_clicks'] ) . '</td><td>' . esc_html( $d['click_diff'] ) . '</td><td>+' . esc_html( $d['pos_shift'] ) . '</td></tr>'; } echo '</tbody></table>'; }
					echo '</div><div class="divio-box"><h2>Internal Link Opportunities</h2><ul class="divio-list">'; foreach ( ( $arch['link_opps'] ?? array() ) as $lo ) { echo '<li>On <strong><a href="' . esc_url( get_edit_post_link( $lo['source_id'] ) ) . '">' . esc_html( get_the_title( $lo['source_id'] ) ) . '</a></strong> -> link <code>' . esc_html( $lo['phrase'] ) . '</code> to ' . esc_html( $lo['target_url'] ) . '</li>'; }
					echo '</ul></div><div class="divio-box"><h2>Orphans &amp; Cannibalization</h2><ul class="divio-list">';
					foreach ( $auds as $a ) { if ( 0 === (int) $a->incoming_links ) { echo '<li>[Orphan] <a href="' . esc_url( get_edit_post_link( $a->post_id ) ) . '">' . esc_html( get_the_title( $a->post_id ) ) . '</a></li>'; } }
					foreach ( ( $arch['cannibalization'] ?? array() ) as $sig => $ids ) { echo '<li>[Cannibalization: "' . esc_html( $sig ) . '"] IDs ' . esc_html( implode( ', ', $ids ) ) . '</li>'; }
					echo '</ul></div>';
				} elseif ( 'ai-citations' === $tab ) {
					$seed = sanitize_text_field( wp_unslash( $_GET['seed'] ?? '' ) ); $auto = Divio_AI_Questions::auto_find_all( $seed ); $log = get_option( 'divio_ai_log', array() );
					echo '<div class="divio-box"><h2>LLM Referral Velocity &amp; Top AI Landing Pages</h2><p><strong>AI Bots:</strong> ' . esc_html( ! empty( $log['bots'] ) ? wp_json_encode( $log['bots'] ) : 'Enable tracking in Settings' ) . '<br><strong>Monthly LLM Clicks:</strong> ' . esc_html( ! empty( $log['monthly'] ) ? wp_json_encode( $log['monthly'] ) : 'None yet' ) . '<br><strong>Top AI Landing Pages:</strong> ' . esc_html( ! empty( $log['ref_pages'] ) ? wp_json_encode( array_slice( $log['ref_pages'], 0, 5, true ) ) : 'None yet' ) . '</p></div>';
					echo '<div class="divio-box"><h2>Auto-Discovered Questions (' . esc_html( implode( ', ', $auto['seeds'] ) ) . ')</h2><form method="post" style="margin-bottom:10px">'; wp_nonce_field( 'divio_rq' ); echo '<button name="divio_refresh_questions" class="button button-primary">Refresh Auto-Questions</button></form><ul class="divio-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $auto['suggest'] ) ) . '</li></ul>';
					if ( $auto['reddit'] ) { echo '<h3>Live Reddit Questions</h3><ul class="divio-list">'; foreach ( $auto['reddit'] as $rq ) { echo '<li><a href="' . esc_url( $rq['url'] ) . '" target="_blank">' . esc_html( $rq['q'] ) . '</a> (' . esc_html( $rq['sub'] ) . ')</li>'; } echo '</ul>'; }
					echo '</div>';
				} elseif ( 'site-kit' === $tab ) {
					$st = Divio_Site_Kit::status(); $cross = Divio_Site_Kit::cross_analysis();
					echo '<div class="divio-box"><h2>Google Site Kit (GSC + GA4 Cross-Analysis)</h2><p>' . esc_html( $st['msg'] ) . '</p>';
					if ( $st['sc'] || $st['ga'] ) { echo '<form method="post">'; wp_nonce_field( 'divio_sk' ); echo '<button name="divio_refresh_sk" class="button">Refresh Stats</button></form>'; }
					echo '</div>';
					if ( $cross['zero_traffic'] ) {
						echo '<div class="divio-box" style="border-left:4px solid #d63638"><h2>0 Clicks / 0 Impressions Detected</h2><p>Go to the <a href="' . esc_url( admin_url( 'admin.php?page=seo-starter-divio&tab=zero-traffic' ) ) . '"><strong>0-Traffic Rescue Plan</strong></a> tab for your site-specific root causes and 4-week launch checklist.</p></div>';
					} else {
						if ( $cross['striking'] ) { echo '<div class="divio-box"><h3>Positions 4-15 Striking-Distance Queries</h3><table class="widefat striped"><thead><tr><th>Query</th><th>Impr</th><th>Clicks</th><th>Pos</th></tr></thead><tbody>'; foreach ( $cross['striking'] as $r ) { echo '<tr><td>' . esc_html( $r['key'] ) . '</td><td>' . esc_html( $r['impressions'] ) . '</td><td>' . esc_html( $r['clicks'] ) . '</td><td>' . esc_html( $r['position'] ) . '</td></tr>'; } echo '</tbody></table></div>'; }
						if ( $cross['low_ctr'] ) { echo '<div class="divio-box"><h3>High Impressions, Low CTR (&lt;2%) — Fix Titles &amp; Metas</h3><table class="widefat striped"><thead><tr><th>Page</th><th>Impr</th><th>CTR</th><th>Pos</th></tr></thead><tbody>'; foreach ( $cross['low_ctr'] as $r ) { echo '<tr><td>' . esc_html( $r['key'] ) . '</td><td>' . esc_html( $r['impressions'] ) . '</td><td>' . esc_html( $r['ctr'] ) . '%</td><td>' . esc_html( $r['position'] ) . '</td></tr>'; } echo '</tbody></table></div>'; }
						if ( $cross['high_bounce'] ) { echo '<div class="divio-box"><h3>High GA4 Bounce Rate (&ge;65%) — Fix Intro &amp; Intent</h3><table class="widefat striped"><thead><tr><th>Path</th><th>Sessions</th><th>Bounce Rate</th></tr></thead><tbody>'; foreach ( $cross['high_bounce'] as $r ) { echo '<tr><td>' . esc_html( $r['path'] ) . '</td><td>' . esc_html( $r['sessions'] ) . '</td><td>' . esc_html( $r['bounce'] ) . '%</td></tr>'; } echo '</tbody></table></div>'; }
					}
				} elseif ( 'spam-audit' === $tab ) {
					echo '<table class="widefat striped"><thead><tr><th>Post</th><th>Spam Risk</th><th>Spam, AI-Slop &amp; Collapse Flags</th><th>Where &amp; How to Fix</th></tr></thead><tbody>';
					foreach ( Divio_DB::get_audits( 1000 ) as $r ) {
						$fl = json_decode( (string) $r->spam_flags, true ) ?: array(); $rc = json_decode( (string) $r->recommendations, true ) ?: array();
						echo '<tr><td><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a></td><td>' . self::pill( $r->spam_risk_score . '/100', $r->spam_risk_score >= 50 ? 'pill-red' : 'pill-green' ) . '</td><td>' . ( $fl ? implode( '<br>', array_map( 'esc_html', $fl ) ) : 'Clean' ) . '</td><td>' . implode( '<br>', array_map( 'esc_html', array_slice( $rc, 0, 4 ) ) ) . '</td></tr>';
					}
					echo '</tbody></table>';
				} elseif ( 'cleanup' === $tab ) {
					self::cleanup_panel();
				} elseif ( 'settings' === $tab ) {
					$s = get_option( 'divio_seo_settings', array() );
					echo '<div class="divio-box"><h2>Read-Only Mode + Export</h2><p>Zero frontend edits. Uninstalling removes all tables, options, transients &amp; postmeta.</p><form method="post">'; wp_nonce_field( 'divio_export_zip_action' ); echo '<button name="divio_export_zip" class="button">Download .zip</button></form></div>';
					echo '<form method="post" class="divio-box">'; wp_nonce_field( 'divio_set' ); echo '<table class="form-table">';
					echo '<tr><th>Log AI Bots &amp; Referrers</th><td><label><input type="checkbox" name="auto_backlink_catch" value="1" ' . checked( ! empty( $s['auto_backlink_catch'] ), true, false ) . '> Read-only tracking of AI crawlers &amp; referrals</label></td></tr>';
					echo '<tr><th>Thin Word Threshold</th><td><input type="number" name="thin_word_limit" value="' . esc_attr( $s['thin_word_limit'] ?? 250 ) . '"></td></tr>';
					echo '<tr><th>Affiliate URL Patterns</th><td><input type="text" name="affiliate_patterns" class="large-text" value="' . esc_attr( $s['affiliate_patterns'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>PageSpeed API Key</th><td><input type="password" name="psi_api_key" class="regular-text" value="' . esc_attr( $s['psi_api_key'] ?? '' ) . '"></td></tr>';
					echo '<tr><th>Gemini API Key (Free)</th><td><input type="password" name="gemini_api_key" class="regular-text" value="' . esc_attr( $s['gemini_api_key'] ?? '' ) . '" placeholder="AIza... (from aistudio.google.com)"></td></tr>';
					echo '<tr><th>Gemini Model</th><td><select name="gemini_model"><option value="gemini-3.8-flash" ' . selected( $s['gemini_model'] ?? 'gemini-3.8-flash', 'gemini-3.8-flash', false ) . '>gemini-3.8-flash</option><option value="gemini-4-hydrogen" ' . selected( $s['gemini_model'] ?? '', 'gemini-4-hydrogen', false ) . '>gemini-4-hydrogen</option></select></td></tr>';
					echo '<tr><th>Update Manifest JSON</th><td><input type="url" name="update_manifest_url" class="large-text" value="' . esc_attr( $s['update_manifest_url'] ?? '' ) . '"></td></tr>';
					echo '</table><button name="divio_save_settings" class="button button-primary">Save Settings</button></form>';
				} else {
					$st = Divio_DB::get_summary(); $sk = Divio_Site_Kit::status(); $log = get_option( 'divio_ai_log', array() );
					$tech = Divio_Technical_SEO::run(); $cross = Divio_Site_Kit::cross_analysis(); $hist = get_option( 'divio_run_history', array() );
					echo '<div class="divio-cards">';
					echo '<div class="divio-card ' . ( $st['health'] >= 75 ? 'divio-ok' : 'divio-warn' ) . '"><h3>Site Health Score</h3><p class="divio-num">' . esc_html( $st['health'] ) . '/100</p><small>Sitemap pages: ' . esc_html( $st['audited'] ) . '</small></div>';
					echo '<div class="divio-card ' . ( $st['orphans'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>Orphan Pages</h3><p class="divio-num">' . esc_html( $st['orphans'] ) . '</p><small>0 incoming links</small></div>';
					echo '<div class="divio-card ' . ( $st['high_spam'] ? 'divio-warn' : 'divio-ok' ) . '"><h3>Spam / Collapse Risk</h3><p class="divio-num">' . esc_html( $st['high_spam'] ) . '</p><small>Content: ' . esc_html( $st['avg_content'] ) . ' | AI: ' . esc_html( $st['avg_ai'] ) . '</small></div>';
					echo '<div class="divio-card"><h3>GSC Clicks / AI Refs</h3><p class="divio-num">' . esc_html( $cross['clicks'] ) . ' / ' . esc_html( array_sum( $log['refs'] ?? array() ) ) . '</p><small>' . esc_html( $sk['msg'] ) . '</small></div></div>';
					if ( $cross['zero_traffic'] ) {
						$zp = self::zero_traffic_plan( $tech, $st );
						echo '<div class="divio-box" style="border-left:4px solid #d63638"><h2>0-Visitor Rescue Diagnosis</h2><ul class="divio-list">';
						foreach ( $zp['why'] as $w ) { echo '<li>' . esc_html( $w ) . '</li>'; }
						echo '</ul><p style="margin-top:8px"><a href="' . esc_url( admin_url( 'admin.php?page=seo-starter-divio&tab=zero-traffic' ) ) . '" class="button button-primary">Open 4-Week 0-Traffic Launch Plan</a></p></div>';
					}
					echo '<div class="divio-box"><h2>This Week\'s Top 5 Priorities (120-Min Action Plan)</h2><ul class="divio-list">';
					foreach ( self::top_priorities( $tech, $cross, $st ) as $tp ) { echo '<li>' . esc_html( $tp ) . '</li>'; }
					echo '</ul></div><div class="divio-box"><form method="post" style="display:inline-block;margin-right:10px">'; wp_nonce_field( 'divio_audit' ); echo '<button name="divio_run_audit" class="button button-primary button-hero">Crawl All Sitemap Pages</button></form>';
					echo '<a href="' . esc_url( $pdf_all ) . '" target="_blank" class="button button-secondary button-hero" style="margin-right:10px">Save Step-by-Step B&amp;W PDF</a>';
					echo '<a href="' . esc_url( $md_pack ) . '" class="button button-hero">Export Evidence Pack (.md)</a></div>';
					if ( is_array( $hist ) && $hist ) {
						echo '<div class="divio-box"><h3>Audit Run History</h3><table class="widefat striped"><thead><tr><th>Date</th><th>Pages</th><th>Health</th><th>High Spam</th><th>Orphans</th></tr></thead><tbody>';
						foreach ( $hist as $h ) { echo '<tr><td>' . esc_html( $h['date'] ) . '</td><td>' . esc_html( $h['pages'] ) . '</td><td>' . esc_html( $h['health'] ) . '/100</td><td>' . esc_html( $h['high_spam'] ) . '</td><td>' . esc_html( $h['orphans'] ) . '</td></tr>'; }
						echo '</tbody></table></div>';
					}
				}
				?>
			</div>
		</div>
		<?php
	}
}
