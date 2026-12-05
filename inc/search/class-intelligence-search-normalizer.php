<?php
/**
 * Generic search result normalizer.
 *
 * Takes arbitrary JSON from any MCP search tool response and extracts
 * a list of normalized results. Knows nothing about specific providers
 * or servers — works by walking structure and matching common field
 * names by heuristic.
 *
 * Design principle: stay generic. When this fails for a specific
 * provider, the right fix is upstream (context server normalizes
 * before emitting, or MCP spec defines SearchResultSet) — NOT adding
 * provider-specific branches here.
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generic, provider-agnostic JSON normalizer for search results.
 *
 * @since 1.0.0
 */
class Intelligence_Search_Normalizer {

	/**
	 * Common field name candidates, in priority order.
	 *
	 * These are generic conventions that appear across many JSON APIs.
	 * Not provider-specific — just "what are websites usually called
	 * 'title' or 'url' etc." across the broad set of HTTP APIs.
	 *
	 * @var array<string, string[]>
	 */
	private const FIELD_CANDIDATES = array(
		'title'     => array(
			// Human-friendly names win first.
			'title',
			'subject',
			'name',
			'display_name',
			'full_name',
			// Domain-specific names (blog name, repo name, etc.).
			'blogname',
			'site_name',
			'display_title',
			'heading',
			'summary',
			// Path-shaped fallbacks (code search, file listings). Kept last
			// so tools that have a real name *and* a path still show the name.
			'path',
			'file',
			'slug',
		),
		'snippet'   => array(
			'snippet',
			'excerpt',
			'description',
			'body',
			'text',
			'content',
			'message',
			'plain_body',
			'bio',
			'matching_content',
			'hits',
		),
		'permalink' => array(
			'permalink',
			'url',
			'html_url',
			'link',
			'web_url',
			'href',
			'uri',
			'site_url',
		),
		'read_ref'  => array(
			'read_ref',
			'read_url',
		),
		'timestamp' => array(
			'updated_at',
			'modified',
			'created_at',
			'timestamp',
			'date',
			'ts',
			'created',
			'updated',
		),
		'id'        => array(
			'id',
			'key',
			'number',
			'uid',
			'identifier',
			'ticket_id',
			'issue_id',
			'blog_id',
			'post_id',
		),
	);

	/**
	 * Meta keys that can be composed into a fallback title when no natural
	 * title field exists. "Who said something where" shape — works for
	 * chat messages, emails, comments, issue replies, etc.
	 *
	 * Ordered: location/container first, then actor/author. The rendered
	 * title joins whichever are present (channel + username, from + subject,
	 * repo + author, etc.).
	 *
	 * @var string[]
	 */
	private const TITLE_FALLBACK_CONTAINERS = array(
		'channel',
		'room',
		'repo',
		'repository',
		'project',
		'conversation',
		'thread',
		'list',
		'queue',
		'team',
		'parent_post_title',
		'parent_title',
	);

	/**
	 * Meta key patterns preferred when scanning for fallback URLs.
	 *
	 * find_url_like_meta() walks meta keys and returns the first value
	 * that's a plausible HTTP URL. These prefixes bias us toward keys
	 * that name the item itself (profile URL, parent URL) rather than
	 * tangential ones (avatar URL). Generic — no provider names.
	 *
	 * @var string[]
	 */
	private const URL_META_PRIORITY_PREFIXES = array(
		'profile',
		'parent',
		'page',
		'item',
		'source',
		'home',
	);

	/**
	 * Meta keys to skip entirely when scanning for fallback URLs.
	 *
	 * These name tangential resources (avatars, thumbnails, API endpoints)
	 * rather than the item itself.
	 *
	 * @var string[]
	 */
	private const URL_META_EXCLUDE_PREFIXES = array(
		'avatar',
		'gravatar',
		'thumbnail',
		'icon',
		'image',
		'api',
		'raw',
		'archive',
		'edit',
	);

	/**
	 * @var string[]
	 */
	private const TITLE_FALLBACK_ACTORS = array(
		'username',
		'user',
		'author',
		'from',
		'sender',
		'by',
		'speaker',
	);

	/**
	 * Wrapper keys to look inside for the array of items.
	 *
	 * When a search response is `{"tickets": [...]}` or `{"results": [...]}`,
	 * we peek these keys in order before falling back to "biggest array of
	 * objects at the top level."
	 *
	 * @var string[]
	 */
	private const ITEM_WRAPPER_KEYS = array(
		'results',
		'result', // Singular variant used by some MCP servers (GitHub MCP: { result: { items: [] } }).
		'items',
		'data',
		'records',
		'entries',
		'hits',
		'matches',
		'tickets',
		'messages',
		'issues',
		'posts',
		'threads',
		'comments',
		'channels',
		'users',
		'articles',
		'sites',
		'files',
		'repositories',
	);

	/**
	 * Normalize a raw response into an array of Intelligence_Search_Result arrays.
	 *
	 * Accepts a JSON string or an already-decoded array. If the input can't be
	 * parsed or contains no usable items, returns an empty array.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $raw          JSON string or decoded array/object.
	 * @param string $source_type  Source slug to stamp on every result (e.g. 'zendesk').
	 * @param string $source_label Human-readable label for display.
	 * @return array[] List of normalized result arrays.
	 */
	public static function normalize( $raw, string $source_type = '', string $source_label = '' ): array {
		$diagnostic = self::normalize_with_diagnostics( $raw, $source_type, $source_label );

		return $diagnostic['results'];
	}

	/**
	 * Normalize a raw response and return diagnostic counters for debug output.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $raw          JSON string or decoded array/object.
	 * @param string $source_type  Source slug to stamp on every result (e.g. 'zendesk').
	 * @param string $source_label Human-readable label for display.
	 * @return array{results: array[], diagnostics: array}
	 */
	public static function normalize_with_diagnostics( $raw, string $source_type = '', string $source_label = '' ): array {
		$data        = self::decode( $raw );
		$diagnostics = array(
			'items_seen'       => 0,
			'normalized_count' => 0,
			'dropped_count'    => 0,
			'drop_reasons'     => array(),
			'wrapper_key'      => '',
		);

		if ( ! is_array( $data ) ) {
			return array(
				'results'     => array(),
				'diagnostics' => $diagnostics,
			);
		}

		$found                      = self::find_items_with_wrapper( $data );
		$items                      = $found['items'];
		$diagnostics['wrapper_key'] = $found['wrapper_key'];
		$diagnostics['items_seen']  = count( $items );

		if ( empty( $items ) ) {
			return array(
				'results'     => array(),
				'diagnostics' => $diagnostics,
			);
		}

		$results = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( self::is_diagnostic_item( $item ) ) {
				++$diagnostics['dropped_count'];
				$diagnostics['drop_reasons']['diagnostic_item'] = (int) ( $diagnostics['drop_reasons']['diagnostic_item'] ?? 0 ) + 1;
				continue;
			}

			$normalized = self::normalize_item( $item, $source_type, $source_label );

			// Drop items with no title AND no snippet — nothing to display.
			if ( '' === $normalized['title'] && '' === $normalized['snippet'] ) {
				++$diagnostics['dropped_count'];
				$diagnostics['drop_reasons']['missing_display_fields'] = (int) ( $diagnostics['drop_reasons']['missing_display_fields'] ?? 0 ) + 1;
				continue;
			}

			$results[] = $normalized;
		}

		$diagnostics['normalized_count'] = count( $results );

		return array(
			'results'     => $results,
			'diagnostics' => $diagnostics,
		);
	}

	/**
	 * Decode JSON string to array, or pass through if already array.
	 *
	 * @param mixed $raw Raw input.
	 * @return array|null
	 */
	private static function decode( $raw ): ?array {
		$data = class_exists( 'Intelligence_MCP_Response' )
			? Intelligence_MCP_Response::decode( $raw )
			: ( is_array( $raw ) ? $raw : array() );

		return ! empty( $data ) ? $data : null;
	}

	/**
	 * Locate the array of items and report the wrapper key that exposed it.
	 *
	 * Strategy:
	 *   1. If input IS a list of objects, use it directly.
	 *   2. Try each well-known wrapper key.
	 *   3. Fall back to the largest array-of-objects anywhere at top level.
	 *
	 * @param array $data Decoded response.
	 * @return array{items: array, wrapper_key: string}
	 */
	private static function find_items_with_wrapper( array $data ): array {
		// Case 1: already a list of objects.
		if ( self::is_list_of_objects( $data ) ) {
			return array(
				'items'       => $data,
				'wrapper_key' => '$',
			);
		}

		// Case 2: known wrapper keys at top level.
		foreach ( self::ITEM_WRAPPER_KEYS as $key ) {
			if ( isset( $data[ $key ] ) && self::is_list_of_objects( $data[ $key ] ) ) {
				return array(
					'items'       => $data[ $key ],
					'wrapper_key' => $key,
				);
			}
		}

		// Case 3: nested envelope — a wrapper-shaped key whose *value* is
		// another object containing the list. GitHub MCP returns
		// `{"result": {"items": [...]}}`; some REST APIs return
		// `{"data": {"results": [...]}}`. Recurse one level into any
		// wrapper key that holds an associative array.
		foreach ( self::ITEM_WRAPPER_KEYS as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
				continue;
			}
			$nested = $data[ $key ];
			if ( self::is_list_of_objects( $nested ) ) {
				continue; // Already handled in Case 2.
			}
			foreach ( self::ITEM_WRAPPER_KEYS as $inner_key ) {
				if ( isset( $nested[ $inner_key ] ) && self::is_list_of_objects( $nested[ $inner_key ] ) ) {
					return array(
						'items'       => $nested[ $inner_key ],
						'wrapper_key' => $key . '.' . $inner_key,
					);
				}
			}
			// Also check for biggest list-of-objects one level down.
			$best      = array();
			$best_size = 0;
			$best_key  = '';
			foreach ( $nested as $nested_key => $value ) {
				if ( self::is_list_of_objects( $value ) && count( $value ) > $best_size ) {
					$best      = $value;
					$best_size = count( $value );
					$best_key  = is_string( $nested_key ) ? $nested_key : '';
				}
			}
			if ( ! empty( $best ) ) {
				return array(
					'items'       => $best,
					'wrapper_key' => '' !== $best_key ? $key . '.' . $best_key : $key,
				);
			}
		}

		// Case 4: biggest list-of-objects anywhere at top level.
		$best      = array();
		$best_size = 0;
		$best_key  = '';
		foreach ( $data as $key => $value ) {
			if ( self::is_list_of_objects( $value ) && count( $value ) > $best_size ) {
				$best      = $value;
				$best_size = count( $value );
				$best_key  = is_string( $key ) ? $key : '';
			}
		}

		return array(
			'items'       => $best,
			'wrapper_key' => $best_key,
		);
	}

	/**
	 * True if value is a zero-indexed list of associative arrays.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private static function is_list_of_objects( $value ): bool {
		if ( ! is_array( $value ) || empty( $value ) ) {
			return false;
		}

		// Must be zero-indexed (array_is_list on PHP 8.1+, manual check below for 7.4+).
		$i = 0;
		foreach ( $value as $k => $v ) {
			if ( $k !== $i ) {
				return false;
			}
			if ( ! is_array( $v ) ) {
				return false;
			}
			++$i;
		}

		return true;
	}

	/**
	 * Whether an item is a diagnostic/status object, not a search result.
	 *
	 * Provider diagnostics often have a displayable `message`, so without this
	 * guard they can be normalized as snippet-only results when a provider returns
	 * diagnostics in the same structural shape as items.
	 *
	 * @param array $item Raw item.
	 * @return bool
	 */
	private static function is_diagnostic_item( array $item ): bool {
		$has_code_or_severity = isset( $item['code'] ) || isset( $item['severity'] );
		if ( ! $has_code_or_severity || ! isset( $item['message'] ) ) {
			return false;
		}

		foreach ( array( 'title', 'subject', 'name', 'display_title', 'permalink', 'url', 'html_url', 'link', 'web_url', 'href' ) as $result_key ) {
			if ( isset( $item[ $result_key ] ) && is_scalar( $item[ $result_key ] ) && '' !== trim( (string) $item[ $result_key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize a single item into the unified result shape.
	 *
	 * Performs field extraction via FIELD_CANDIDATES, preserving everything
	 * else as meta. Score defaults to 0.5 (neutral) — ranking happens in
	 * the orchestrator with recency + source weighting.
	 *
	 * @param array  $item         Raw item.
	 * @param string $source_type  Source slug.
	 * @param string $source_label Source label.
	 * @return array Normalized result.
	 */
	private static function normalize_item( array $item, string $source_type, string $source_label ): array {
		$fields = array(
			'source_type'  => $source_type,
			'source_label' => $source_label,
			'access'       => self::access_from_item( $item ),
			'meta'         => array(),
		);

		// Extract each target field from the first matching candidate key.
		foreach ( self::FIELD_CANDIDATES as $target => $candidates ) {
			$value = self::first_scalar( $item, $candidates );
			if ( '' !== $value ) {
				$fields[ $target ] = $value;
			}
		}

		// Remaining keys (not consumed as primary fields) become meta.
		$consumed = array();
		foreach ( self::FIELD_CANDIDATES as $candidates ) {
			foreach ( $candidates as $c ) {
				$consumed[ $c ] = true;
			}
		}

		foreach ( $item as $key => $value ) {
			if ( isset( $consumed[ $key ] ) ) {
				// The winning candidate is the one already in $fields; skip all others
				// from the same group to avoid noise in meta.
				continue;
			}
			$fields['meta'][ $key ] = $value;
		}

		// Synthesize a fallback title from "who said it where" meta when
		// no natural title field was present. Keeps chat messages, comment
		// replies, etc. from rendering as blank-titled rows.
		if ( empty( $fields['title'] ) ) {
			$fallback = self::synthesize_title( $item );
			if ( '' !== $fallback ) {
				$fields['title'] = $fallback;
			}
		}

		// Fallback permalink: if no natural url/link field matched, look for
		// any *_url key whose value is a plausible HTTP URL. Prefer keys
		// that name the item itself (profile, parent_post, and a URL whose
		// prefix matches the source type — directory.directory_url
		// wins over directory.slack_url) over loosely-related ones
		// (avatar, gravatar, api). Generic — no provider names hardcoded.
		if ( empty( $fields['permalink'] ) ) {
			$fallback_url = self::find_url_like_meta( $item, $source_type );
			if ( '' !== $fallback_url ) {
				$fields['permalink'] = $fallback_url;
			}
		}

		// Provider-reported relevance, if present, beats neutral default.
		$relevance = self::first_scalar( $item, array( 'score', 'relevance', 'rank' ) );
		if ( '' !== $relevance && is_numeric( $relevance ) ) {
			$fields['score'] = (float) $relevance;
		}

		return Intelligence_Search_Result::build( $fields );
	}

	/**
	 * Extract provider-neutral access/provenance metadata from conventional keys.
	 *
	 * @param array $item Raw item.
	 * @return array
	 */
	private static function access_from_item( array $item ): array {
		$access = is_array( $item['access'] ?? null ) ? $item['access'] : array();

		foreach ( array( 'source_visibility', 'visibility' ) as $key ) {
			if ( isset( $item[ $key ] ) && ! isset( $access['source_visibility'] ) ) {
				$access['source_visibility'] = $item[ $key ];
			}
		}

		foreach ( array( 'principal', 'fetched_by', 'auth_context' ) as $key ) {
			if ( isset( $item[ $key ] ) && ! isset( $access['principal'] ) ) {
				$access['principal'] = is_array( $item[ $key ] ) ? $item[ $key ] : array( 'id' => $item[ $key ] );
			}
		}

		foreach ( array( 'provenance', 'sources', 'source' ) as $key ) {
			if ( isset( $item[ $key ] ) && ! isset( $access['provenance'] ) ) {
				$access['provenance'] = $item[ $key ];
			}
		}

		return $access;
	}

	/**
	 * Build a fallback title from container + actor meta fields.
	 *
	 * Generic "who said something where" synthesis — works for any
	 * provider whose results have channel/user or repo/author style
	 * metadata. Prefixes containers with '#' and actors with '@' as a
	 * lightweight visual cue (matches Slack/GitHub common conventions
	 * well enough without encoding provider specifics).
	 *
	 * Returns empty string when no suitable fields are present.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item Raw item.
	 * @return string
	 */
	private static function synthesize_title( array $item ): string {
		$container = self::first_scalar( $item, self::TITLE_FALLBACK_CONTAINERS );
		$actor     = self::first_scalar( $item, self::TITLE_FALLBACK_ACTORS );

		$parts = array();

		if ( '' !== $container ) {
			// Container values that look like opaque IDs (all caps + digits,
			// no lowercase vowels — e.g. Slack DM channel IDs like U012ABCDEF3)
			// aren't useful to users, so we drop them.
			if ( ! self::looks_like_opaque_id( $container ) ) {
				$parts[] = '#' . $container;
			}
		}

		if ( '' !== $actor && ! self::looks_like_opaque_id( $actor ) ) {
			$parts[] = '@' . $actor;
		}

		if ( empty( $parts ) ) {
			return '';
		}

		return implode( ' — ', $parts );
	}

	/**
	 * Scan an item for a meta key whose value is a plausible HTTP URL,
	 * biased toward keys that identify the item itself.
	 *
	 * Strategy (in order):
	 *   1. A "_url" key whose prefix matches source_type wins immediately
	 *      (source=profiles + profiles_url beats chat_url).
	 *   2. Keys in PRIORITY_PREFIXES (profile_url, parent_post_url, etc.).
	 *   3. Any *_url key whose prefix isn't in EXCLUDE_PREFIXES
	 *      (skips avatar_url, api_url, thumbnail_url, etc.).
	 *   4. Values must start with http(s):// — no relative paths or partials.
	 *
	 * Generic by design: no provider names hardcoded. Any provider whose
	 * results include a conventional URL meta field will get a usable
	 * permalink without Intelligence needing to know about the provider.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $item        Raw item.
	 * @param string $source_type Source slug (e.g. 'profiles').
	 * @return string URL string or ''.
	 */
	private static function find_url_like_meta( array $item, string $source_type = '' ): string {
		$source_match = '';
		$priority     = '';
		$fallback     = '';

		$source_lc = strtolower( str_replace( '-', '_', $source_type ) );

		foreach ( $item as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) ) {
				continue;
			}
			if ( 0 !== strpos( $value, 'http://' ) && 0 !== strpos( $value, 'https://' ) ) {
				continue;
			}

			$lc = strtolower( $key );
			if ( ! str_ends_with( $lc, '_url' ) && '_url' !== $lc ) {
				continue;
			}

			// Split off the _url suffix to inspect the meaningful prefix.
			$prefix = substr( $lc, 0, -4 );
			$prefix = rtrim( $prefix, '_' );

			// Skip tangential URLs (avatars, thumbnails, API endpoints).
			foreach ( self::URL_META_EXCLUDE_PREFIXES as $exclude ) {
				if ( str_starts_with( $prefix, $exclude ) ) {
					continue 2;
				}
			}

			// Source-match wins absolutely.
			if ( '' !== $source_lc && $prefix === $source_lc ) {
				if ( '' === $source_match ) {
					$source_match = $value;
				}
				continue;
			}

			// Priority keys next.
			foreach ( self::URL_META_PRIORITY_PREFIXES as $pref ) {
				if ( str_starts_with( $prefix, $pref ) ) {
					if ( '' === $priority ) {
						$priority = $value;
					}
					continue 2;
				}
			}

			// Otherwise keep as general fallback.
			if ( '' === $fallback ) {
				$fallback = $value;
			}
		}

		if ( '' !== $source_match ) {
			return $source_match;
		}
		if ( '' !== $priority ) {
			return $priority;
		}
		return $fallback;
	}

	/**
	 * Heuristic: does a scalar value look like an opaque provider-internal
	 * identifier rather than a human-readable name?
	 *
	 * Catches things like Slack user IDs ("U012ABCDEF3") while letting
	 * normal usernames, channel names, and display names through.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Candidate value.
	 * @return bool
	 */
	private static function looks_like_opaque_id( string $value ): bool {
		$len = strlen( $value );
		if ( $len < 8 ) {
			return false;
		}

		// All-uppercase alphanumeric tokens with digits that don't contain
		// any lowercase vowels — classic opaque ID signature.
		if ( ! preg_match( '/^[A-Z0-9_-]+$/', $value ) ) {
			return false;
		}
		if ( ! preg_match( '/[0-9]/', $value ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Return the first scalar value from $item matching any candidate key.
	 *
	 * Only strings/numbers/bools count as scalar — objects/arrays are skipped.
	 * Keys are matched case-insensitively.
	 *
	 * @param array    $item       Source item.
	 * @param string[] $candidates Keys to try, in priority order.
	 * @return string Found value as string, or empty string.
	 */
	private static function first_scalar( array $item, array $candidates ): string {
		// Build a case-insensitive map of keys in $item.
		$lookup = array();
		foreach ( $item as $k => $v ) {
			if ( is_string( $k ) ) {
				$lookup[ strtolower( $k ) ] = $v;
			}
		}

		foreach ( $candidates as $candidate ) {
			$lc = strtolower( $candidate );
			if ( ! array_key_exists( $lc, $lookup ) ) {
				continue;
			}
			$value = $lookup[ $lc ];

			if ( is_string( $value ) || is_numeric( $value ) || is_bool( $value ) ) {
				$str = (string) $value;
				if ( '' !== trim( $str ) ) {
					return $str;
				}
			}

			// Arrays of scalars: join the first few entries. Matches search
			// APIs that return "matching_content": ["...", "...", "..."] or
			// "hits": [{...}, ...]. Keeps us provider-agnostic.
			if ( is_array( $value ) && ! empty( $value ) ) {
				$joined = self::join_array_as_text( $value, 3 );
				if ( '' !== $joined ) {
					return $joined;
				}
			}
		}

		return '';
	}

	/**
	 * Join the first N entries of an array into a single string.
	 *
	 * Handles arrays of strings (joined with " … ") and arrays of objects
	 * with a common scalar key (e.g. "hits": [{"line": "..."}] — picks
	 * whichever scalar value is present). Returns '' if nothing renders.
	 *
	 * @since 1.0.0
	 *
	 * @param array $values Raw array.
	 * @param int   $max    Max entries to join.
	 * @return string
	 */
	private static function join_array_as_text( array $values, int $max ): string {
		$parts = array();
		$i     = 0;
		foreach ( $values as $value ) {
			if ( $i >= $max ) {
				break;
			}
			if ( is_string( $value ) ) {
				$parts[] = $value;
				++$i;
				continue;
			}
			if ( is_array( $value ) ) {
				// Pick the first plausible scalar field inside the object.
				foreach ( array( 'line', 'text', 'content', 'snippet', 'excerpt', 'body' ) as $inner ) {
					if ( isset( $value[ $inner ] ) && is_string( $value[ $inner ] ) ) {
						$parts[] = $value[ $inner ];
						++$i;
						break;
					}
				}
			}
		}
		return implode( ' … ', $parts );
	}
}
