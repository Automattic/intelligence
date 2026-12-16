<?php
/**
 * Smoke: wiki content stored before write-time sanitising is brought under
 * the same content allowlist.
 *
 * Covers:
 *   - `Intelligence_Wiki_Content_Backfill` over content, titles, and
 *     excerpts: dry run, batching with a resumable
 *     cursor, idempotency, revisions of wiki pages, untouched non-wiki rows,
 *     `post_modified` left as-is, compare-and-set writes, and the
 *     version-gated background schedule;
 *   - read paths that return stored content (wiki read ability, plain-text
 *     snippets, bundle export, REST edit context) applying the allowlist to
 *     rows that have not been backfilled yet.
 *
 * `wp_kses_post()` is a small allowlist double here; the production code
 * calls the core function.
 *
 *   php tests/wiki/content-backfill-smoke.php
 *
 * @package Intelligence\Tests\Wiki
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

$GLOBALS['__cbf_failures'] = 0;

/**
 * @param string $label  Assertion label.
 * @param bool   $ok     Assertion result.
 * @param string $detail Failure detail.
 */
function cbf_assert( string $label, bool $ok, string $detail = '' ): void {
	if ( $ok ) {
		echo "  [PASS] {$label}\n";
		return;
	}
	echo "  [FAIL] {$label}\n";
	if ( '' !== $detail ) {
		echo '         ' . $detail . "\n";
	}
	++$GLOBALS['__cbf_failures'];
}

class WP_Error {}

class WP_Post {
	public int $ID;
	public string $post_type     = 'wiki';
	public string $post_title    = '';
	public string $post_name     = '';
	public string $post_status   = 'publish';
	public int $post_parent      = 0;
	public string $post_content  = '';
	public string $post_excerpt  = '';
	public string $post_modified = '2020-01-01 00:00:00';

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

class WP_REST_Response {
	private array $data;
	public function __construct( array $data ) {
		$this->data = $data;
	}
	public function get_data(): array {
		return $this->data;
	}
	public function set_data( array $data ): void {
		$this->data = $data;
	}
}

class WP_REST_Request {
	private string $context;
	public function __construct( string $context ) {
		$this->context = $context;
	}
	public function get_param( string $key ) {
		return 'context' === $key ? $this->context : null;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_slash( $value ) {
	return is_string( $value ) ? addslashes( $value ) : $value;
}
function wp_strip_all_tags( $text ): string {
	return trim( strip_tags( (string) $text ) );
}
function get_post( $id = null ) {
	return null === $id ? ( $GLOBALS['__cbf_rest_post'] ?? null ) : ( $GLOBALS['wpdb']->rows[ (int) $id ] ?? null );
}
function add_filter( ...$args ): bool {
	unset( $args );
	return true;
}
function add_action( $hook, $callback ): bool {
	$GLOBALS['__cbf_actions'][ $hook ][] = $callback;
	return true;
}
function parse_blocks( string $content ): array {
	return str_contains( $content, '<!-- /wp:' )
		? array( array( 'blockName' => 'core/paragraph' ) )
		: array( array( 'blockName' => null ) );
}
function wp_allowed_protocols(): array {
	return array( 'http', 'https', 'mailto', 'ftp' );
}
function get_option( $key, $default_value = false ) {
	return $GLOBALS['__cbf_options'][ $key ] ?? $default_value;
}
function update_option( $key, $value, $_autoload = null ): bool {
	$GLOBALS['__cbf_options'][ $key ] = $value;
	return true;
}
function delete_option( $key ): bool {
	unset( $GLOBALS['__cbf_options'][ $key ] );
	return true;
}
function get_transient( $key ) {
	return $GLOBALS['__cbf_transients'][ $key ] ?? false;
}
function set_transient( $key, $value, $_ttl = 0 ): bool {
	$GLOBALS['__cbf_transients'][ $key ] = $value;
	return true;
}
function delete_transient( $key ): bool {
	unset( $GLOBALS['__cbf_transients'][ $key ] );
	return true;
}
function wp_next_scheduled( $hook ) {
	return $GLOBALS['__cbf_events'][ $hook ] ?? false;
}
function wp_schedule_single_event( $timestamp, $hook ): bool {
	$GLOBALS['__cbf_events'][ $hook ] = $timestamp;
	return true;
}
function wp_clear_scheduled_hook( $hook ): int {
	unset( $GLOBALS['__cbf_events'][ $hook ] );
	return 1;
}
function clean_post_cache( $id ): void {
	$GLOBALS['__cbf_cleaned'][] = (int) $id;
}

/**
 * Allowlist double for wp_kses_post(): drops elements and attributes
 * outside a small post allowlist and strips `javascript:` URLs.
 */
function wp_kses_post( $data ): string {
	return (string) preg_replace_callback(
		'/<(\/?)([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>/',
		static function ( array $m ): string {
			$allowed = array( 'p', 'a', 'img', 'h1', 'h2', 'h3', 'pre', 'code', 'strong', 'em' );
			$name    = strtolower( $m[2] );
			if ( ! in_array( $name, $allowed, true ) ) {
				return '';
			}
			if ( '' !== $m[1] ) {
				return "</{$name}>";
			}
			preg_match_all( '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/', $m[3], $attrs, PREG_SET_ORDER );
			$out = '';
			foreach ( $attrs as $attr ) {
				$attr_name = strtolower( $attr[1] );
				if ( ! in_array( $attr_name, array( 'href', 'src', 'class', 'title', 'alt' ), true ) ) {
					continue;
				}
				$value = (string) preg_replace( '/^\s*javascript:/i', '', trim( $attr[2], '"\'' ) );
				$out  .= ' ' . $attr_name . '="' . $value . '"';
			}
			return "<{$name}{$out}>";
		},
		(string) $data
	);
}

/**
 * In-memory wp_posts double covering the backfill's two queries.
 */
class Cbf_WPDB {
	public string $posts = 'wp_posts';
	/** @var array<int,WP_Post> */
	public array $rows = array();
	public int $updates = 0;
	/** @var callable|null Runs before each UPDATE (simulates a concurrent edit). */
	public $before_update = null;

	public function prepare( string $query, ...$args ): array {
		return array( $query, $args );
	}

	public function get_results( array $prepared ): array {
		list( $after_id, $type, , $limit ) = $prepared[1];
		$out = array();
		foreach ( $this->rows as $id => $row ) {
			if ( $id <= $after_id ) {
				continue;
			}
			$parent  = $this->rows[ $row->post_parent ] ?? null;
			$matches = $type === $row->post_type || ( 'revision' === $row->post_type && $parent && $type === $parent->post_type );
			if ( $matches ) {
				$out[] = (object) array(
					'ID'           => $id,
					'post_content' => $row->post_content,
					'post_title'   => $row->post_title,
					'post_excerpt' => $row->post_excerpt,
				);
			}
		}
		return array_slice( $out, 0, $limit );
	}

	public function query( array $prepared ): int {
		list( $content, $title, $excerpt, $id, $expected, $expected_title, $expected_excerpt ) = $prepared[1];
		if ( is_callable( $this->before_update ) ) {
			( $this->before_update )( $id );
		}
		$row = $this->rows[ $id ] ?? null;
		if ( ! $row || $row->post_content !== $expected || $row->post_title !== $expected_title || $row->post_excerpt !== $expected_excerpt ) {
			return 0;
		}
		$row->post_content = $content;
		$row->post_title   = $title;
		$row->post_excerpt = $excerpt;
		++$this->updates;
		return 1;
	}
}

/**
 * Whether `$text` still carries active markup.
 */
function cbf_is_active( string $text ): bool {
	return (bool) preg_match( '/<script|onerror|onload|onclick|javascript:/i', $text );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/inc/wiki/class-intelligence-wiki-format.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-content-backfill.php';

$active = "Notes\n\n<img src=x onerror=alert(1)>\n\n<script>alert(1)</script>\n\n`<b>code</b>` and a < b";
$clean  = "Plain markdown with `<b>code</b>` and <strong>bold</strong>.";

$fixture = static function () use ( $active, $clean ): Cbf_WPDB {
	$db       = new Cbf_WPDB();
	$db->rows = array(
		1 => new WP_Post( array( 'ID' => 1, 'post_content' => $clean ) ),
		2 => new WP_Post( array( 'ID' => 2, 'post_content' => $active ) ),
		3 => new WP_Post( array( 'ID' => 3, 'post_type' => 'post', 'post_content' => $active ) ),
		4 => new WP_Post( array( 'ID' => 4, 'post_type' => 'revision', 'post_parent' => 2, 'post_content' => $active ) ),
		5 => new WP_Post( array( 'ID' => 5, 'post_type' => 'revision', 'post_parent' => 3, 'post_content' => $active ) ),
		6 => new WP_Post( array( 'ID' => 6, 'post_content' => $active ) ),
		7 => new WP_Post( array( 'ID' => 7, 'post_content' => $active ) ),
	);
	return $db;
};

echo "=== content-backfill-smoke ===\n";

echo "\n[dry run reports without writing]\n";
$GLOBALS['wpdb']          = $fixture();
$GLOBALS['__cbf_options'] = array();
$report                   = Intelligence_Wiki_Content_Backfill::run_all( 100, true );
cbf_assert( 'dry run scans wiki pages and wiki revisions only', 5 === $report['scanned'], (string) $report['scanned'] );
cbf_assert( 'dry run lists the rows that would change', array( 2, 4, 6, 7 ) === $report['changed_ids'], json_encode( $report['changed_ids'] ) );
cbf_assert( 'dry run writes nothing', 0 === $GLOBALS['wpdb']->updates && $active === $GLOBALS['wpdb']->rows[2]->post_content );
cbf_assert( 'dry run does not mark the backfill complete', ! Intelligence_Wiki_Content_Backfill::is_complete() );

echo "\n[batched run with a resumable cursor]\n";
$GLOBALS['__cbf_cleaned'] = array();
$first                    = Intelligence_Wiki_Content_Backfill::run_batch( 2, 0, false );
cbf_assert( 'first batch stops at the batch size', 2 === $first['scanned'] && 2 === $first['last_id'] && ! $first['done'] );
$second = Intelligence_Wiki_Content_Backfill::run_batch( 2, $first['last_id'], false );
cbf_assert( 'second batch resumes after the cursor', 2 === $second['scanned'] && 6 === $second['last_id'] && ! $second['done'], json_encode( $second ) );
$third = Intelligence_Wiki_Content_Backfill::run_batch( 2, $second['last_id'], false );
cbf_assert( 'last batch reports done', 1 === $third['scanned'] && $third['done'] );

$rows = $GLOBALS['wpdb']->rows;
cbf_assert( 'stored wiki page is restricted', ! cbf_is_active( $rows[2]->post_content ), $rows[2]->post_content );
cbf_assert( 'stored wiki revision is restricted', ! cbf_is_active( $rows[4]->post_content ), $rows[4]->post_content );
cbf_assert( 'markdown code span and comparison survive', str_contains( $rows[2]->post_content, '`<b>code</b>`' ) && str_contains( $rows[2]->post_content, 'a < b' ), $rows[2]->post_content );
cbf_assert( 'allowlisted page is byte-for-byte unchanged', $clean === $rows[1]->post_content );
cbf_assert( 'non-wiki post and its revision are untouched', $active === $rows[3]->post_content && $active === $rows[5]->post_content );
cbf_assert( 'modified date is untouched', '2020-01-01 00:00:00' === $rows[2]->post_modified );
cbf_assert( 'post cache is cleared for each changed row', array( 2, 4, 6, 7 ) === $GLOBALS['__cbf_cleaned'], json_encode( $GLOBALS['__cbf_cleaned'] ) );

echo "\n[idempotent]\n";
$GLOBALS['wpdb']->updates = 0;
$again                    = Intelligence_Wiki_Content_Backfill::run_all( 100, false );
cbf_assert( 'second full pass changes nothing', 0 === $again['changed'] && 0 === $GLOBALS['wpdb']->updates );
cbf_assert( 'full pass marks the backfill complete', Intelligence_Wiki_Content_Backfill::is_complete() );

echo "\n[concurrent edit is not overwritten]\n";
$GLOBALS['wpdb']                = $fixture();
$GLOBALS['wpdb']->before_update = static function ( int $id ): void {
	if ( 2 === $id ) {
		$GLOBALS['wpdb']->rows[2]->post_content = 'Edited meanwhile.';
	}
};
$report = Intelligence_Wiki_Content_Backfill::run_batch( 100, 0, false );
cbf_assert( 'row edited during the pass keeps the newer content', 'Edited meanwhile.' === $GLOBALS['wpdb']->rows[2]->post_content );
cbf_assert( 'other changed rows are still written', 3 === $report['updated'] && 4 === $report['changed'], json_encode( $report ) );

echo "\n[titles and excerpts are restricted too]\n";
$GLOBALS['wpdb']       = new Cbf_WPDB();
$GLOBALS['wpdb']->rows = array(
	1 => new WP_Post( array( 'ID' => 1, 'post_title' => 'Release notes <img src=x onerror=alert(1)>', 'post_content' => $clean ) ),
	2 => new WP_Post( array( 'ID' => 2, 'post_title' => 'Plain', 'post_excerpt' => 'Short <script>alert(1)</script><strong>bold</strong>', 'post_content' => $clean ) ),
	3 => new WP_Post( array( 'ID' => 3, 'post_title' => 'a < b and c', 'post_content' => $clean ) ),
	4 => new WP_Post( array( 'ID' => 4, 'post_type' => 'post', 'post_title' => 'Other <img src=x onerror=alert(1)>', 'post_content' => $clean ) ),
	5 => new WP_Post( array( 'ID' => 5, 'post_type' => 'revision', 'post_parent' => 1, 'post_title' => 'Release notes <img src=x onerror=alert(1)>', 'post_content' => $clean ) ),
);
$report = Intelligence_Wiki_Content_Backfill::run_batch( 100, 0, false );
$rows   = $GLOBALS['wpdb']->rows;
cbf_assert( 'rows with tagged titles or excerpts are reported', array( 1, 2, 5 ) === $report['changed_ids'], json_encode( $report['changed_ids'] ) );
cbf_assert( 'wiki title is reduced to plain text', 'Release notes' === $rows[1]->post_title, $rows[1]->post_title );
cbf_assert( 'wiki revision title is reduced to plain text', ! str_contains( $rows[5]->post_title, '<' ), $rows[5]->post_title );
cbf_assert( 'wiki excerpt keeps allowed markup only', ! cbf_is_active( $rows[2]->post_excerpt ) && str_contains( $rows[2]->post_excerpt, '<strong>bold</strong>' ), $rows[2]->post_excerpt );
cbf_assert( 'title without tags is unchanged', 'a < b and c' === $rows[3]->post_title );
cbf_assert( 'non-wiki title is untouched', str_contains( $rows[4]->post_title, 'onerror' ) );
cbf_assert( 'content is unchanged when only the title changed', $clean === $rows[1]->post_content );
cbf_assert( 'backfill version covers titles and excerpts', version_compare( Intelligence_Wiki_Content_Backfill::VERSION, '2', '>=' ) );

echo "\n[version-gated background schedule]\n";
$GLOBALS['wpdb']             = $fixture();
$GLOBALS['__cbf_options']    = array();
$GLOBALS['__cbf_events']     = array();
$GLOBALS['__cbf_transients'] = array();
$GLOBALS['__cbf_actions']    = array();
Intelligence_Wiki_Content_Backfill::register();
cbf_assert( 'register hooks the batch handler and scheduler', isset( $GLOBALS['__cbf_actions'][ Intelligence_Wiki_Content_Backfill::HOOK ], $GLOBALS['__cbf_actions']['init'] ) );
Intelligence_Wiki_Content_Backfill::maybe_schedule();
cbf_assert( 'pending backfill schedules a batch', false !== wp_next_scheduled( Intelligence_Wiki_Content_Backfill::HOOK ) );

$batches = 0;
do {
	unset( $GLOBALS['__cbf_events'][ Intelligence_Wiki_Content_Backfill::HOOK ] );
	Intelligence_Wiki_Content_Backfill::run_scheduled_batch();
	++$batches;
} while ( false !== wp_next_scheduled( Intelligence_Wiki_Content_Backfill::HOOK ) && $batches < 20 );
cbf_assert( 'scheduled batches run to completion', Intelligence_Wiki_Content_Backfill::is_complete() && ! cbf_is_active( $GLOBALS['wpdb']->rows[7]->post_content ) );
cbf_assert( 'cursor and lock are cleared when complete', ! isset( $GLOBALS['__cbf_options'][ Intelligence_Wiki_Content_Backfill::CURSOR_OPTION ] ) && array() === $GLOBALS['__cbf_transients'] );
Intelligence_Wiki_Content_Backfill::maybe_schedule();
cbf_assert( 'completed backfill does not reschedule', false === wp_next_scheduled( Intelligence_Wiki_Content_Backfill::HOOK ) );

$GLOBALS['__cbf_options'][ Intelligence_Wiki_Content_Backfill::VERSION_OPTION ] = '0';
Intelligence_Wiki_Content_Backfill::maybe_schedule();
cbf_assert( 'older recorded version schedules a new pass', false !== wp_next_scheduled( Intelligence_Wiki_Content_Backfill::HOOK ) );

echo "\n[read paths restrict rows not yet backfilled]\n";
require_once $root . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once $root . '/inc/wiki/register-bundle-extras-import.php';

$stored = Intelligence_Wiki_Helpers::stored_content( $active );
cbf_assert( 'stored content helper applies the allowlist', ! cbf_is_active( $stored ) && str_contains( $stored, 'a < b' ), $stored );

$plain = Intelligence_Wiki_Helpers::to_plain_text( "Intro &lt;img src=x onerror=alert(1)&gt; text" );
cbf_assert( 'plain-text snippet does not decode back into active markup', ! cbf_is_active( $plain ) && str_contains( $plain, 'Intro' ), $plain );

$export = intelligence_format_wiki_export_markdown( new WP_Post( array( 'ID' => 9, 'post_title' => 'T', 'post_name' => 't', 'post_content' => $active ) ), 't' );
cbf_assert( 'bundle export applies the allowlist', ! cbf_is_active( $export ) && str_contains( $export, '`<b>code</b>`' ), $export );

$GLOBALS['__cbf_rest_post'] = (object) array( 'ID' => 9, 'post_type' => 'wiki' );
$response                   = new WP_REST_Response(
	array(
		'content' => array(
			'raw'      => $active,
			'rendered' => '',
		),
	)
);
$data = Intelligence_Wiki_Format::render_wiki_rest_response( $response, $GLOBALS['__cbf_rest_post'], new WP_REST_Request( 'edit' ) )->get_data();
cbf_assert( 'REST edit raw is restricted without the converter', ! cbf_is_active( (string) $data['content']['raw'] ), (string) $data['content']['raw'] );

$read_source = (string) file_get_contents( $root . '/inc/abilities/wiki/class-wiki-read-ability.php' );
cbf_assert( 'wiki read ability returns content through the allowlist', str_contains( $read_source, "\$article['content']   = Intelligence_Wiki_Helpers::stored_content(" ) );

if ( $GLOBALS['__cbf_failures'] > 0 ) {
	echo "\n{$GLOBALS['__cbf_failures']} failure(s).\n";
	exit( 1 );
}
echo "\nAll content backfill smoke tests passed.\n";
