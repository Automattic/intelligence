<?php
/**
 * Smoke: wikilink render + link-graph extraction scan in linear time.
 *
 * Checks that `Intelligence_Wiki_Wikilink_Render::render()` and
 * `Intelligence_Wiki_Linkgraph::extract_edges()`:
 *   - produce exactly what the reference `COMBINED_REGEX` produces on
 *     fixtures and on a randomized corpus of small inputs;
 *   - return quickly on large inputs made of unterminated `[[` and
 *     unclosed `<a>` / `<code>` / `<pre>` tags.
 *
 *   php tests/wiki/wikilink-scan-smoke.php
 *
 * @package Intelligence\Tests\Wiki
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

$GLOBALS['__wls_failures'] = 0;

/**
 * @param string $label  Assertion label.
 * @param bool   $ok     Assertion result.
 * @param string $detail Failure detail.
 */
function wls_assert( string $label, bool $ok, string $detail = '' ): void {
	if ( $ok ) {
		echo "  [PASS] {$label}\n";
		return;
	}
	echo "  [FAIL] {$label}\n";
	if ( '' !== $detail ) {
		echo '         ' . $detail . "\n";
	}
	++$GLOBALS['__wls_failures'];
}

class WP_Post {
	public int $ID;
	public string $post_type  = 'wiki';
	public string $post_title = '';
	public string $post_name  = '';

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

$GLOBALS['__wls_posts'] = array(
	1 => new WP_Post( array( 'ID' => 1, 'post_title' => 'Current', 'post_name' => 'current' ) ),
	2 => new WP_Post( array( 'ID' => 2, 'post_title' => 'Jane Doe', 'post_name' => 'jane-doe' ) ),
	3 => new WP_Post( array( 'ID' => 3, 'post_title' => 'Strategy', 'post_name' => 'strategy' ) ),
);
$GLOBALS['__wls_current'] = 1;

function add_filter( ...$args ): bool {
	unset( $args );
	return true;
}
function __( string $text, string $domain = '' ): string {
	unset( $domain );
	return $text;
}
function esc_attr( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ): string {
	return (string) $url;
}
function get_post( $post = null ) {
	if ( null === $post ) {
		return $GLOBALS['__wls_posts'][ $GLOBALS['__wls_current'] ] ?? null;
	}
	$id = $post instanceof WP_Post ? $post->ID : (int) $post;
	return $GLOBALS['__wls_posts'][ $id ] ?? null;
}
function get_permalink( $post ): string {
	return 'https://example.test/wiki/' . $post->post_name . '/';
}
function get_page_by_path( string $path, $output = OBJECT, string $post_type = 'page' ) {
	unset( $output, $post_type );
	return 'projects/strategy' === $path ? $GLOBALS['__wls_posts'][3] : null;
}
function get_posts( array $args ): array {
	foreach ( $GLOBALS['__wls_posts'] as $post ) {
		if ( $post->post_name === ( $args['name'] ?? '' ) ) {
			return array( $post );
		}
	}
	return array();
}

if ( ! class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) ) {
	// Scanner equivalence only: every resolved target is readable here.
	class Intelligence_Wiki_Public_Read_Policy { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
		public static function can_read_wiki_result( $post_id, $status = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
			return true;
		}
	}
}
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-wikilink-render.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-linkgraph.php';

// Reference grammar, copied verbatim from the original implementation.
const WLS_REFERENCE_REGEX = '#(<(a|code|pre)\b[^>]*>[\s\S]*?</\2>)|(\[\[([^\]\|]+?)(?:\|([^\]]+?))?\]\])#';

$wls_replace = new ReflectionMethod( 'Intelligence_Wiki_Wikilink_Render', 'replace_match' );
if ( PHP_VERSION_ID < 80100 ) {
	$wls_replace->setAccessible( true );
}

/**
 * Render through the reference regex.
 */
function wls_reference_render( string $content ): string {
	global $wls_replace;
	if ( false === strpos( $content, '[[' ) ) {
		return $content;
	}
	$out = preg_replace_callback(
		WLS_REFERENCE_REGEX,
		static fn( array $m ): string => $wls_replace->invoke( null, $m ),
		$content
	);
	return null === $out ? $content : $out;
}

/**
 * Match through the reference regex.
 */
function wls_reference_matches( string $content ): array {
	$matches = array();
	preg_match_all( WLS_REFERENCE_REGEX, $content, $matches, PREG_SET_ORDER );
	return $matches;
}

echo "=== wikilink-scan-smoke ===\n";

echo "\n[1] fixtures match the reference grammar\n";
$fixtures = array(
	'resolved'              => '<p>See [[jane doe]] and [[strategy|the plan]].</p>',
	'path'                  => '<p>[[projects/strategy]]</p>',
	'unresolved'            => '<p>[[missing-page]] and [[Missing Page|Label]]</p>',
	'inside anchor'         => '<p><a href="/x">[[jane-doe]]</a> then [[jane-doe]]</p>',
	'inside code'           => '<p><code>[[jane-doe]]</code></p><pre class="x"><code>[[strategy]]</code></pre>[[strategy]]',
	'empty slug'            => '<p>[[ ]] [[|x]] [[a|]] [[]]</p>',
	'nested brackets'       => '<p>[[[jane-doe]] [[a [[strategy]]</p>',
	'uppercase tags'        => '<p><A href="#">[[jane-doe]]</A><CODE>[[strategy]]</CODE></p>',
	'abbr is not protected' => '<p><abbr>[[jane-doe]]</abbr><a-b>[[strategy]]</a></p>',
	'unclosed protected'    => '<p><code>[[jane-doe]] <a href="#">x</p>',
	'multiline'             => "<p>[[jane\ndoe]] [[strategy|multi\nline]]</p>",
	'display with pipe'     => '<p>[[strategy|a|b]] [[strategy|x[y]]</p>',
	'no links'              => '<p>Plain <code>text</code></p>',
	'single bracket'        => '<p>[jane-doe] [[jane-doe] ]]</p>',
);
foreach ( $fixtures as $label => $fixture ) {
	$expected = wls_reference_render( $fixture );
	$actual   = Intelligence_Wiki_Wikilink_Render::render( $fixture );
	wls_assert( "render: {$label}", $expected === $actual, 'expected ' . $expected . ' got ' . $actual );
	wls_assert(
		"match_all: {$label}",
		method_exists( 'Intelligence_Wiki_Wikilink_Render', 'match_all' )
			&& wls_reference_matches( $fixture ) === Intelligence_Wiki_Wikilink_Render::match_all( $fixture )
	);
}

$edges = Intelligence_Wiki_Linkgraph::extract_edges(
	"See [[Jane Doe]], [[jane-doe|again]], [[strategy|Plan]] and `<code>[[hidden]]</code>`.",
	array( 'post_type' => 'wiki' )
);
wls_assert(
	'extract_edges returns de-duplicated edges outside protected regions',
	array(
		array( 'target_hint' => 'jane-doe', 'edge_type' => 'wikilink', 'location' => 'body' ),
		array( 'target_hint' => 'strategy', 'edge_type' => 'wikilink', 'location' => 'body', 'display' => 'Plan' ),
	) === $edges,
	var_export( $edges, true )
);

echo "\n[2] randomized corpus matches the reference grammar\n";
mt_srand( 20260514 );
$alphabet   = array( '[[', ']]', '[', ']', '|', '<a>', '<a href="#">', '</a>', '<code>', '</code>', '<pre x>', '</pre>', '<abbr>', '<A>', '<', '>', 'jane-doe', 'strategy', 'x', ' ', "\n" );
$mismatches = 0;
$first      = '';
for ( $i = 0; $i < 4000; $i++ ) {
	$input = '';
	$parts = mt_rand( 1, 24 );
	for ( $j = 0; $j < $parts; $j++ ) {
		$input .= $alphabet[ mt_rand( 0, count( $alphabet ) - 1 ) ];
	}
	if ( ! method_exists( 'Intelligence_Wiki_Wikilink_Render', 'match_all' )
		|| wls_reference_matches( $input ) !== Intelligence_Wiki_Wikilink_Render::match_all( $input )
		|| wls_reference_render( $input ) !== Intelligence_Wiki_Wikilink_Render::render( $input ) ) {
		++$mismatches;
		if ( '' === $first ) {
			$first = var_export( $input, true );
		}
	}
}
wls_assert( '4000 random inputs produce identical matches and output', 0 === $mismatches, "{$mismatches} mismatches, first: {$first}" );

echo "\n[3] large unterminated inputs finish quickly\n";
$size        = 500 * 1024;
$adversarial = array(
	'unterminated [['     => str_repeat( '[[a ', (int) ( $size / 4 ) ),
	'unclosed <code>'     => str_repeat( '<code>x', (int) ( $size / 7 ) ) . '[[strategy]]',
	'unclosed <a>'        => str_repeat( '<a href="#">x', (int) ( $size / 13 ) ) . '[[strategy]]',
	'unclosed <pre>'      => str_repeat( '<pre>[[x', (int) ( $size / 8 ) ) . ']]',
	'open tags without >' => str_repeat( '<a <code <pre ', (int) ( $size / 14 ) ) . '[[strategy]]',
	'pipes without ]]'    => str_repeat( '[[a|b ', (int) ( $size / 6 ) ) . ']',
);
foreach ( $adversarial as $label => $input ) {
	$start    = microtime( true );
	$rendered = Intelligence_Wiki_Wikilink_Render::render( $input );
	$edges    = Intelligence_Wiki_Linkgraph::extract_edges( $input, array( 'post_type' => 'wiki' ) );
	$elapsed  = microtime( true ) - $start;
	wls_assert( sprintf( '%s: render + extract_edges in %.3fs', $label, $elapsed ), $elapsed < 1.0 );
	if ( str_ends_with( $input, '[[strategy]]' ) ) {
		wls_assert( "{$label}: trailing wikilink still renders", str_ends_with( $rendered, '<a class="wiki-wikilink" href="https://example.test/wiki/strategy/">Strategy</a>' ) );
		wls_assert( "{$label}: trailing wikilink still yields an edge", array( 'strategy' ) === array_column( $edges, 'target_hint' ) );
	}
}

if ( 0 === $GLOBALS['__wls_failures'] ) {
	echo "\n=== wikilink-scan-smoke: ALL PASS ===\n";
	exit( 0 );
}
echo "\n=== wikilink-scan-smoke: {$GLOBALS['__wls_failures']} failure(s) ===\n";
exit( 1 );
