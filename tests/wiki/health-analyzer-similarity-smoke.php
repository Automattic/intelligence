<?php
/**
 * Smoke tests for wiki health analyzer title-similarity bucketing.
 *
 * Runs via:
 *
 *   php tests/wiki/health-analyzer-similarity-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Similarity {

	class SimilarityEngine {
		public static int $comparisons = 0;

		public static function titlesMatch( string $title1, string $title2 ): object {
			self::$comparisons++;

			$core1 = self::normalizeBasic( $title1 );
			$core2 = self::normalizeBasic( $title2 );

			if ( $core1 === $core2 ) {
				return (object) array( 'match' => true, 'score' => 1.0, 'strategy' => 'exact' );
			}

			$shorter = strlen( $core1 ) <= strlen( $core2 ) ? $core1 : $core2;
			$longer  = strlen( $core1 ) <= strlen( $core2 ) ? $core2 : $core1;
			if ( strlen( $shorter ) >= 5 && str_starts_with( $longer, $shorter ) ) {
				return (object) array( 'match' => true, 'score' => strlen( $shorter ) / strlen( $longer ), 'strategy' => 'prefix' );
			}

			if ( strlen( $core1 ) >= 15 && strlen( $core2 ) >= 15 ) {
				$max_len  = max( strlen( $core1 ), strlen( $core2 ) );
				$distance = levenshtein( $core1, $core2 );
				if ( $distance <= (int) ( $max_len * 0.15 ) ) {
					return (object) array( 'match' => true, 'score' => 1.0 - ( $distance / $max_len ), 'strategy' => 'edit' );
				}
			}

			return (object) array( 'match' => false, 'score' => 0.0, 'strategy' => 'none' );
		}

		public static function normalizeBasic( string $text ): string {
			$text = strtolower( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$text = trim( preg_replace( '/\s+/', ' ', $text ) );
			return (string) preg_replace( '/^(the|a|an)\s+/i', '', $text );
		}

		public static function tokenize( string $text ): array {
			preg_match_all( '/[a-z0-9]+/', strtolower( $text ), $matches );
			$stop  = array( 'the', 'a', 'an', 'and', 'or', 'of', 'for', 'to', 'in', 'on' );
			$words = array();
			foreach ( $matches[0] as $word ) {
				if ( strlen( $word ) >= 2 && ! in_array( $word, $stop, true ) ) {
					$words[ $word ] = true;
				}
			}
			return array_keys( $words );
		}
	}
}

namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	class Intelligence_Wiki_Helpers {
		public const META_OBSERVATION_FLAG = '_intelligence_wiki_observation';
		public const META_CALENDAR_PARENT  = '_intelligence_wiki_calendar_parent';
	}

	class WP_Query {
		public array $posts = array();

		public function __construct( array $args ) {
			unset( $args );
			$this->posts = array_keys( $GLOBALS['intel_posts'] ?? array() );
		}
	}

	function get_post( int $post_id ) {
		return $GLOBALS['intel_posts'][ $post_id ] ?? null;
	}

	function get_post_meta( int $post_id, string $key, bool $single = false ) {
		unset( $post_id, $key, $single );
		return '';
	}

	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-health-analyzer.php';

	function intel_assert( bool $cond, string $message ): void {
		if ( $cond ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	function intel_post( int $id, string $title ): object {
		return (object) array(
			'ID'          => $id,
			'post_type'   => 'wiki',
			'post_status' => 'publish',
			'post_name'   => strtolower( str_replace( ' ', '-', $title ) ),
			'post_title'  => $title,
			'post_parent' => 0,
		);
	}

	echo "=== health-analyzer-similarity-smoke ===\n";

	$GLOBALS['intel_posts'] = array();
	for ( $i = 1; $i <= 600; $i++ ) {
		$GLOBALS['intel_posts'][ $i ] = intel_post( $i, sprintf( 'Unique%d Reference', $i ) );
	}
	$GLOBALS['intel_posts'][701] = intel_post( 701, 'WooCommerce Subscriptions' );
	$GLOBALS['intel_posts'][702] = intel_post( 702, 'WooCommerce Subscription' );
	$GLOBALS['intel_posts'][703] = intel_post( 703, 'High Performance Order Storage' );
	$GLOBALS['intel_posts'][704] = intel_post( 704, 'High Performance Order Storage Guide' );

	\DataMachine\Core\Similarity\SimilarityEngine::$comparisons = 0;
	$pairs = Intelligence_Wiki_Health_Analyzer::find_similar_titles( 0.70 );
	$comparisons = \DataMachine\Core\Similarity\SimilarityEngine::$comparisons;

	intel_assert( $comparisons < 10, 'bucketed scan avoids O(N²) comparisons on 604 articles' );
	intel_assert( 2 === count( $pairs ), 'two similar-title pairs found' );
	intel_assert( $pairs[0]['similarity'] >= $pairs[1]['similarity'], 'pairs sorted by similarity descending' );

	$titles = array();
	foreach ( $pairs as $pair ) {
		$titles[] = array( $pair['a']['title'], $pair['b']['title'] );
	}
	$flat = json_encode( $titles );
	intel_assert( str_contains( $flat, 'WooCommerce Subscriptions' ), 'singular/plural pair preserved by first-word bucket' );
	intel_assert( str_contains( $flat, 'High Performance Order Storage' ), 'prefix pair preserved by first-word bucket' );

	echo "\nAll health analyzer similarity smoke tests passed.\n";
}
