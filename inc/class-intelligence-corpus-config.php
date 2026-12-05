<?php
/**
 * Intelligence Corpus Configuration Model.
 *
 * Storage-backed corpus definitions for retrievable source/index layers. A
 * corpus describes scope, freshness, permissions, retrieval policy, and
 * citation metadata without assuming a specific indexing runtime or retrieval
 * engine.
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Corpus_Config {

	private const CONFIG_KEY = 'corpora';

	/**
	 * List configured corpora for an agent.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array<string, array>
	 */
	public static function all( string $agent_slug = '' ): array {
		$config  = Intelligence_Config::get( $agent_slug );
		$corpora = isset( $config[ self::CONFIG_KEY ] ) && is_array( $config[ self::CONFIG_KEY ] ) ? $config[ self::CONFIG_KEY ] : array();
		$result  = array();

		foreach ( $corpora as $slug => $definition ) {
			$normalized = self::normalize( is_array( $definition ) ? $definition : array(), (string) $slug );
			if ( '' !== $normalized['slug'] ) {
				$result[ $normalized['slug'] ] = $normalized;
			}
		}

		ksort( $result );
		return $result;
	}

	/**
	 * Get one configured corpus.
	 *
	 * @param string $slug       Corpus slug.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array|null
	 */
	public static function get( string $slug, string $agent_slug = '' ): ?array {
		$slug    = self::sanitize_slug( $slug );
		$corpora = self::all( $agent_slug );

		return $corpora[ $slug ] ?? null;
	}

	/**
	 * Persist a corpus definition.
	 *
	 * @param array  $definition Corpus definition.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array Result envelope.
	 */
	public static function upsert( array $definition, string $agent_slug = '' ): array {
		$normalized = self::normalize( $definition );

		if ( '' === $normalized['slug'] ) {
			return array(
				'success' => false,
				'message' => 'Corpus slug is required.',
			);
		}

		$corpora                        = self::all( $agent_slug );
		$corpora[ $normalized['slug'] ] = $normalized;
		$updated                        = Intelligence_Config::update( array( self::CONFIG_KEY => $corpora ), $agent_slug );

		return array(
			'success' => $updated,
			'corpus'  => $normalized,
			'message' => $updated ? 'Corpus saved.' : 'Corpus could not be saved.',
		);
	}

	/**
	 * Delete a corpus definition.
	 *
	 * @param string $slug       Corpus slug.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return bool True when a corpus was removed.
	 */
	public static function delete( string $slug, string $agent_slug = '' ): bool {
		$slug    = self::sanitize_slug( $slug );
		$corpora = self::all( $agent_slug );

		if ( ! isset( $corpora[ $slug ] ) ) {
			return false;
		}

		unset( $corpora[ $slug ] );
		return Intelligence_Config::update( array( self::CONFIG_KEY => $corpora ), $agent_slug );
	}

	/**
	 * Normalize one corpus definition to the stable public shape.
	 *
	 * @param array  $definition Corpus definition.
	 * @param string $fallback_slug Slug from storage key.
	 * @return array
	 */
	public static function normalize( array $definition, string $fallback_slug = '' ): array {
		$slug = self::sanitize_slug( (string) ( $definition['slug'] ?? $fallback_slug ) );

		$corpus = array(
			'slug'             => $slug,
			'label'            => self::sanitize_text( (string) ( $definition['label'] ?? self::label_from_slug( $slug ) ) ),
			'description'      => self::sanitize_textarea( (string) ( $definition['description'] ?? '' ) ),
			'source_scope'     => self::sanitize_map( isset( $definition['source_scope'] ) && is_array( $definition['source_scope'] ) ? $definition['source_scope'] : array() ),
			'freshness_policy' => self::sanitize_map( isset( $definition['freshness_policy'] ) && is_array( $definition['freshness_policy'] ) ? $definition['freshness_policy'] : array() ),
			'permissions'      => self::sanitize_map( isset( $definition['permissions'] ) && is_array( $definition['permissions'] ) ? $definition['permissions'] : array() ),
			'retrieval_policy' => self::sanitize_map( isset( $definition['retrieval_policy'] ) && is_array( $definition['retrieval_policy'] ) ? $definition['retrieval_policy'] : array() ),
			'citations'        => self::sanitize_map( isset( $definition['citations'] ) && is_array( $definition['citations'] ) ? $definition['citations'] : array() ),
		);

		return $corpus;
	}

	private static function sanitize_slug( string $slug ): string {
		if ( function_exists( 'sanitize_key' ) ) {
			return sanitize_key( $slug );
		}

		return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', $slug ) ?? '' );
	}

	private static function label_from_slug( string $slug ): string {
		if ( '' === $slug ) {
			return '';
		}

		return ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
	}

	private static function sanitize_text( string $value ): string {
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $value ) : self::strip_html_fallback( $value );
	}

	private static function sanitize_textarea( string $value ): string {
		return function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( $value ) : self::strip_html_fallback( $value );
	}

	private static function strip_html_fallback( string $value ): string {
		return trim( preg_replace( '/<[^>]*>/', '', $value ) ?? '' );
	}

	private static function sanitize_map( array $value ): array {
		$sanitized = array();

		foreach ( $value as $key => $item ) {
			$key = is_int( $key ) ? $key : self::sanitize_key_fragment( (string) $key );

			if ( is_array( $item ) ) {
				$sanitized[ $key ] = self::sanitize_map( $item );
			} elseif ( is_bool( $item ) || is_int( $item ) || is_float( $item ) || null === $item ) {
				$sanitized[ $key ] = $item;
			} else {
				$sanitized[ $key ] = self::sanitize_text( (string) $item );
			}
		}

		return $sanitized;
	}

	private static function sanitize_key_fragment( string $key ): string {
		$key = strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '_', $key ) ?? '' );
		return trim( $key, '_' );
	}
}
