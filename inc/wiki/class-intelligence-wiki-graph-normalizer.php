<?php
/**
 * Pure wiki graph normalization helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralizes graph identifier, label, timestamp, and alias normalization.
 */
class Intelligence_Wiki_Graph_Normalizer {

	/**
	 * Normalize root and require it to be a registered wiki root.
	 *
	 * @param string $root Root slug.
	 */
	public static function root( string $root ): string {
		$root = sanitize_title( trim( $root, "/ \t\n\r\0\x0B" ) );
		if ( '' === $root ) {
			return '';
		}

		if ( class_exists( 'Intelligence_Wiki_Roots' ) && null === Intelligence_Wiki_Roots::get( $root ) ) {
			return '';
		}

		return $root;
	}

	/**
	 * Normalize an entity identifier.
	 *
	 * @param string $id Candidate ID.
	 */
	public static function id( string $id ): string {
		$id = strtolower( trim( $id ) );
		$id = preg_replace( '/[^a-z0-9._:-]+/', '-', $id );
		return trim( (string) $id, '-' );
	}

	/**
	 * Normalize entity type.
	 *
	 * @param string $type Candidate type.
	 */
	public static function type( string $type ): string {
		$type = self::id( $type );
		return '' === $type ? 'concept' : $type;
	}

	/**
	 * Normalize relation predicate.
	 *
	 * @param string $predicate Candidate predicate.
	 */
	public static function predicate( string $predicate ): string {
		$predicate = strtolower( trim( $predicate ) );
		$predicate = preg_replace( '/[^a-z0-9._:-]+/', '_', $predicate );
		return trim( (string) $predicate, '_' );
	}

	/**
	 * Normalize labels/aliases for exact write-time merge checks.
	 */
	public static function label_key( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = str_replace( array( '_', '.', ':' ), '-', $value );
		$value = preg_replace( '/[^a-z0-9-]+/', '-', $value );
		$value = preg_replace( '/-+/', '-', (string) $value );
		return trim( (string) $value, '-' );
	}

	/**
	 * Normalize entity slug separators and known synonyms.
	 */
	public static function canonicalize_entity_slug( string $slug ): string {
		$slug = self::id( $slug );
		$slug = str_replace( array( '_', '.', ':' ), '-', $slug );
		$slug = preg_replace( '/-+/', '-', $slug );
		$slug = trim( (string) $slug, '-' );

		$synonyms = self::entity_slug_synonyms();
		return (string) ( $synonyms[ $slug ] ?? $slug );
	}

	/**
	 * Merge aliases case-insensitively while preserving first spelling.
	 *
	 * @param array $existing Existing aliases.
	 * @param array $incoming Incoming aliases.
	 * @param array $labels Labels to include as aliases.
	 * @return array<int,string>
	 */
	public static function merge_aliases( array $existing, array $incoming, array $labels ): array {
		$out = array();
		foreach ( array_merge( $existing, $incoming, $labels ) as $alias ) {
			$alias = trim( (string) $alias );
			if ( '' === $alias ) {
				continue;
			}
			$key = strtolower( $alias );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $alias;
			}
		}
		return array_values( $out );
	}

	/**
	 * Normalize per-page entity contributions.
	 *
	 * Each contribution records the label and aliases one source page wrote for
	 * an entity, ordered oldest to most recent writer. Page ID 0 holds values
	 * without a known source page.
	 *
	 * @param array $contributions Raw contribution list.
	 * @return array<int,array{page_id:int,label:string,aliases:array<int,string>}>
	 */
	public static function contributions( array $contributions ): array {
		$out = array();
		foreach ( $contributions as $contribution ) {
			if ( ! is_array( $contribution ) ) {
				continue;
			}
			$out = self::add_contribution(
				$out,
				(int) ( $contribution['page_id'] ?? 0 ),
				(string) ( $contribution['label'] ?? '' ),
				(array) ( $contribution['aliases'] ?? array() )
			);
		}

		return $out;
	}

	/**
	 * Contributions for an entity row stored before per-page tracking.
	 *
	 * The row label belongs to the recorded page. Merged aliases cannot be
	 * attributed to a page, so they are recorded without one.
	 *
	 * @param int    $page_id Recorded page ID.
	 * @param string $label   Recorded label.
	 * @param array  $aliases Merged aliases.
	 * @return array<int,array{page_id:int,label:string,aliases:array<int,string>}>
	 */
	public static function legacy_contributions( int $page_id, string $label, array $aliases ): array {
		$out = self::add_contribution( array(), 0, '', $aliases );
		return self::add_contribution( $out, $page_id, $label, array( $label ) );
	}

	/**
	 * Record one page's label and aliases, making it the most recent writer.
	 *
	 * @param array  $contributions Normalized contributions.
	 * @param int    $page_id       Source page ID.
	 * @param string $label         Label written by the page.
	 * @param array  $aliases       Aliases written by the page.
	 * @return array<int,array{page_id:int,label:string,aliases:array<int,string>}>
	 */
	public static function add_contribution( array $contributions, int $page_id, string $label, array $aliases ): array {
		$page_id  = max( 0, $page_id );
		$label    = trim( $label );
		$existing = array();
		$out      = array();
		foreach ( $contributions as $contribution ) {
			if ( (int) $contribution['page_id'] === $page_id ) {
				$existing = $contribution;
				continue;
			}
			$out[] = $contribution;
		}

		$aliases = self::merge_aliases( (array) ( $existing['aliases'] ?? array() ), array_map( 'strval', $aliases ), array() );
		$label   = '' !== $label ? $label : (string) ( $existing['label'] ?? '' );
		if ( '' === $label && empty( $aliases ) ) {
			return $out;
		}

		$out[] = array(
			'page_id' => $page_id,
			'label'   => $label,
			'aliases' => $aliases,
		);

		return $out;
	}

	/**
	 * Union of the labels and aliases recorded by a set of contributions.
	 *
	 * @param array $contributions Normalized contributions.
	 * @return array<int,string>
	 */
	public static function contribution_aliases( array $contributions ): array {
		$values = array();
		foreach ( $contributions as $contribution ) {
			$values = array_merge( $values, (array) $contribution['aliases'], array( (string) $contribution['label'] ) );
		}

		return self::merge_aliases( $values, array(), array() );
	}

	/**
	 * Current DB timestamp.
	 */
	public static function now(): string {
		return function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Parse a DB timestamp as UTC-ish epoch seconds for relative analytics.
	 *
	 * @param string $value Timestamp value.
	 */
	public static function timestamp( string $value ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}

		$timestamp = strtotime( $value . ' UTC' );
		return false === $timestamp ? 0 : (int) $timestamp;
	}

	/**
	 * Known product/brand synonym spellings that should collapse pre-insert.
	 *
	 * @return array<string,string>
	 */
	private static function entity_slug_synonyms(): array {
		return array(
			'woocommerce-payments'             => 'woopayments',
			'woocommercepayments'              => 'woopayments',
			'woocommerce-woopayments'          => 'woopayments',
			'woo-payments'                     => 'woopayments',
			'woo-commerce-payments'            => 'woopayments',
			'woocommerce-payments-woopayments' => 'woopayments',
			'jetpack-backup'                   => 'jetpack-backup',
			'jetpack-backup-plugin'            => 'jetpack-backup',
			'jetpack-social-plugin'            => 'jetpack-social',
			'jetpack-crm-plugin'               => 'jetpack-crm',
		);
	}
}
