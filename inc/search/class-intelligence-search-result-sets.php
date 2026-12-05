<?php
/**
 * Durable, agent/user-scoped research search result sets.
 *
 * Each scoped collection is replaced with one option write. This prevents
 * partially-written records, but WordPress options do not provide compare and
 * swap semantics; concurrent writers can still have last-write-wins behavior.
 *
 * @package Intelligence\Search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Intelligence_Search_Result_Sets {
	private const OPTION_PREFIX = 'intelligence_search_result_sets_';

	/** Save or replace a named set in one scoped option write. */
	public static function save( string $name, array $payload, string $agent_slug = '' ): array {
		$name = self::normalize_name( $name );
		if ( '' === $name ) {
			return array(
				'success' => false,
				'error'   => 'Result-set names must be lowercase slugs (1-64 characters).',
			);
		}

		$sets                = self::sets( $agent_slug );
		$set                 = array_merge(
			$payload,
			array(
				'name'     => $name,
				'saved_at' => gmdate( 'c' ),
				'results'  => self::dedupe( (array) ( $payload['results'] ?? array() ) ),
			)
		);
		$set['result_count'] = count( $set['results'] );
		$sets[ $name ]       = $set;

		$option_key = self::option_key( $agent_slug );
		$previous   = self::sets( $agent_slug );
		$updated    = update_option( $option_key, $sets, false );
		if ( ! $updated && $previous !== $sets ) {
			return array(
				'success' => false,
				'error'   => 'Could not save result set.',
			);
		}

		return array(
			'success' => true,
			'set'     => $set,
		);
	}

	/** Get one saved set. */
	public static function get( string $name, string $agent_slug = '' ): array {
		$name = self::normalize_name( $name );
		$sets = self::sets( $agent_slug );
		$set  = $sets[ $name ] ?? null;

		if ( ! is_array( $set ) ) {
			return array(
				'success' => false,
				'error'   => 'Result set not found.',
			);
		}

		return array(
			'success' => true,
			'set'     => $set,
		);
	}

	/** List saved-set summaries. */
	public static function all( string $agent_slug = '' ): array {
		$rows = array();
		foreach ( self::sets( $agent_slug ) as $set ) {
			$rows[] = array(
				'name'         => (string) ( $set['name'] ?? '' ),
				'result_count' => (int) ( $set['result_count'] ?? 0 ),
				'saved_at'     => (string) ( $set['saved_at'] ?? '' ),
				'query'        => (string) ( $set['query'] ?? '' ),
			);
		}
		return $rows;
	}

	/** Delete a named set. */
	public static function delete( string $name, string $agent_slug = '' ): bool {
		$name = self::normalize_name( $name );
		$sets = self::sets( $agent_slug );
		if ( '' === $name || ! isset( $sets[ $name ] ) ) {
			return false;
		}

		$previous = $sets;
		unset( $sets[ $name ] );
		$updated = update_option( self::option_key( $agent_slug ), $sets, false );
		return $updated || $previous === $sets;
	}

	/** Compose named sets and report every missing requested name. */
	public static function union( array $names, string $agent_slug = '', array $meta_keys = array() ): array {
		$results = array();
		$sets    = array();
		$missing = array();

		foreach ( $names as $name ) {
			$found = self::get( (string) $name, $agent_slug );
			if ( empty( $found['success'] ) ) {
				$missing[] = (string) $name;
				continue;
			}
			$sets[]  = (string) $found['set']['name'];
			$results = array_merge( $results, (array) ( $found['set']['results'] ?? array() ) );
		}

		return array(
			'success' => empty( $missing ),
			'sets'    => $sets,
			'missing' => $missing,
			'results' => self::dedupe( $results, $meta_keys ),
		);
	}

	/** Build source, date, and scalar metadata facets. */
	public static function facets( array $results, array $meta_keys = array() ): array {
		$facets = array(
			'source' => array(),
			'year'   => array(),
			'month'  => array(),
			'meta'   => array(),
		);
		foreach ( $meta_keys as $key ) {
			$facets['meta'][ $key ] = array();
		}

		foreach ( $results as $result ) {
			self::increment( $facets['source'], (string) ( $result['source_type'] ?? '' ) );
			$timestamp = strtotime( (string) ( $result['timestamp'] ?? '' ) );
			if ( false !== $timestamp ) {
				self::increment( $facets['year'], gmdate( 'Y', $timestamp ) );
				self::increment( $facets['month'], gmdate( 'Y-m', $timestamp ) );
			}
			$meta = is_array( $result['meta'] ?? null ) ? $result['meta'] : array();
			foreach ( $meta_keys as $key ) {
				if ( isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) ) {
					self::increment( $facets['meta'][ $key ], (string) $meta[ $key ] );
				}
			}
		}

		return $facets;
	}

	/** Deduplicate with optional metadata identity taking explicit precedence. */
	public static function dedupe( array $results, array $meta_keys = array() ): array {
		$seen = array();
		$out  = array();
		foreach ( $results as $result ) {
			$key = self::dedupe_key( $result, $meta_keys );
			if ( '' !== $key && isset( $seen[ $key ] ) ) {
				continue;
			}
			if ( '' !== $key ) {
				$seen[ $key ] = true;
			}
			$out[] = $result;
		}
		return $out;
	}

	/** Explicit metadata identities win; otherwise URL, then source + id/read ref. */
	private static function dedupe_key( array $result, array $meta_keys ): string {
		$meta = is_array( $result['meta'] ?? null ) ? $result['meta'] : array();
		foreach ( $meta_keys as $meta_key ) {
			if ( isset( $meta[ $meta_key ] ) && is_scalar( $meta[ $meta_key ] ) && '' !== trim( (string) $meta[ $meta_key ] ) ) {
				return 'meta:' . $meta_key . ':' . (string) $meta[ $meta_key ];
			}
		}
		$permalink = trim( (string) ( $result['permalink'] ?? '' ) );
		if ( '' !== $permalink ) {
			return 'url:' . $permalink;
		}
		$id = trim( (string) ( $result['id'] ?? '' ) );
		if ( '' === $id ) {
			$id = trim( (string) ( $result['read_ref'] ?? '' ) );
		}
		return '' !== $id ? 'id:' . (string) ( $result['source_type'] ?? '' ) . ':' . $id : '';
	}

	private static function sets( string $agent_slug ): array {
		$sets = get_option( self::option_key( $agent_slug ), array() );
		return is_array( $sets ) ? $sets : array();
	}

	private static function option_key( string $agent_slug ): string {
		$agent = class_exists( 'Intelligence_Config' ) ? Intelligence_Config::resolve_slug( $agent_slug ) : $agent_slug;
		$user  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return self::OPTION_PREFIX . ( '' !== $agent ? sanitize_key( $agent ) : 'default' ) . '_' . $user;
	}

	private static function normalize_name( string $name ): string {
		$name = strtolower( trim( $name ) );
		return preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $name ) ? $name : '';
	}

	private static function increment( array &$facet, string $value ): void {
		if ( '' !== $value ) {
			$facet[ $value ] = (int) ( $facet[ $value ] ?? 0 ) + 1;
		}
	}
}
