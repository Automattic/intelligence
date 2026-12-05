<?php
/**
 * Pure wiki graph entity search scoring helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scores formatted graph entities against lightweight search queries.
 */
class Intelligence_Wiki_Graph_Search {

	/**
	 * Whether a search result is strong enough for automatic related expansion.
	 *
	 * @param array  $entity Entity output.
	 * @param string $query Search phrase.
	 */
	public static function is_strong_entity_match( array $entity, string $query ): bool {
		return self::entity_score( $entity, $query ) >= 45;
	}

	/**
	 * Score an entity against a query for search ranking.
	 *
	 * @param array  $entity Entity output.
	 * @param string $query Search phrase.
	 */
	public static function entity_score( array $entity, string $query ): int {
		$query = self::normalize_text( $query );
		if ( '' === $query ) {
			return 0;
		}

		$canonical = self::normalize_text( (string) ( $entity['canonical_id'] ?? '' ) );
		$label     = self::normalize_text( (string) ( $entity['label'] ?? '' ) );
		$type      = self::normalize_text( (string) ( $entity['type'] ?? '' ) );
		$aliases   = array_map( array( __CLASS__, 'normalize_text' ), (array) ( $entity['aliases'] ?? array() ) );
		$haystack  = trim( implode( ' ', array_merge( array( $canonical, $label, $type ), $aliases ) ) );

		if ( '' === $haystack ) {
			return 0;
		}

		$score = 0;
		if ( $query === $canonical || $query === $label || in_array( $query, $aliases, true ) ) {
			$score += 100;
		} elseif ( str_contains( $label, $query ) ) {
			$score += 80;
		} elseif ( str_contains( $canonical, $query ) ) {
			$score += 70;
		} elseif ( array_filter( $aliases, static fn( string $alias ): bool => str_contains( $alias, $query ) ) ) {
			$score += 65;
		} elseif ( str_contains( $type, $query ) ) {
			$score += 20;
		}

		$terms = self::terms( $query );
		if ( empty( $terms ) ) {
			return $score;
		}

		$matched = 0;
		foreach ( $terms as $term ) {
			if ( str_contains( $haystack, $term ) ) {
				++$matched;
			}
		}

		if ( 0 === $matched ) {
			return $score;
		}

		$coverage = $matched / count( $terms );
		$score   += (int) round( 40 * $coverage );
		if ( count( $terms ) > 2 && $coverage < 1 && $score < 45 ) {
			return 0;
		}

		if ( count( $terms ) > 1 && $coverage < 0.5 && $score < 45 ) {
			return 0;
		}

		return $score;
	}

	/**
	 * Normalize search text for lightweight read-side matching.
	 */
	private static function normalize_text( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = preg_replace( '/[^a-z0-9]+/', ' ', $value );
		return trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) );
	}

	/**
	 * Return meaningful search terms for broad-query coverage scoring.
	 *
	 * @return array<int,string>
	 */
	private static function terms( string $query ): array {
		$stopwords   = array_flip( array( 'a', 'an', 'and', 'are', 'about', 'be', 'been', 'by', 'did', 'do', 'does', 'for', 'from', 'how', 'in', 'is', 'of', 'on', 'or', 'our', 'the', 'to', 'was', 'we', 'were', 'what', 'when', 'where', 'which', 'who', 'why', 'with' ) );
		$terms       = array();
		$split_terms = preg_split( '/\s+/', self::normalize_text( $query ) );
		foreach ( false === $split_terms ? array() : $split_terms as $term ) {
			if ( strlen( $term ) < 2 || isset( $stopwords[ $term ] ) ) {
				continue;
			}
			$terms[ $term ] = true;
		}

		return array_keys( $terms );
	}
}
