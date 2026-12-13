<?php
/**
 * Agents API conversation source shared by search, read, and inventory.
 *
 * @package Intelligence
 */

use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Searchable_Conversation_Store;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_principal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Intelligence_Conversation_Source {
	public const SLUG           = 'conversations';
	public const LABEL          = 'Conversations';
	public const SEARCH_ABILITY = 'agents/search-conversation-sessions';
	public const READ_ABILITY   = 'agents/get-conversation-session';

	/** Get a registered ability without requiring Agents API to be active. */
	public static function ability( string $id ): ?WP_Ability {
		return function_exists( 'wp_has_ability' ) && wp_has_ability( $id ) ? wp_get_ability( $id ) : null;
	}

	/** Capability check, not an authorization check: doctor can run without a user. */
	public static function is_searchable(): bool {
		if ( ! self::ability( self::SEARCH_ABILITY ) || ! class_exists( WP_Agent_Conversation_Sessions::class ) ) {
			return false;
		}
		$principal = function_exists( 'AgentsAPI\\Core\\Database\\Chat\\agents_conversation_sessions_principal' ) ? agents_conversation_sessions_principal( array() ) : null;
		$store     = WP_Agent_Conversation_Sessions::get_store( null === $principal ? array() : array( 'principal' => $principal ) );
		// The principal-aware search interface extends the base search interface.
		return $store instanceof WP_Agent_Searchable_Conversation_Store;
	}

	/** Parse the opaque session identifier and one-based sequence within it. */
	public static function parse_id( string $id ): ?array {
		if ( ! preg_match( '/^([^#\x00-\x1f\x7f]+)#([1-9][0-9]*)$/D', $id, $matches ) ) {
			return null;
		}
		$sequence = filter_var( $matches[2], FILTER_VALIDATE_INT );
		return false === $sequence ? null : array(
			'session_id' => $matches[1],
			'sequence'   => $sequence,
		);
	}
}
