<?php
/**
 * Resolve a conversation hit to an owner-scoped window of transcript messages.
 *
 * @package Intelligence\Read
 */

use AgentsAPI\Core\Database\Chat\WP_Agent_Principal_Conversation_Session_Reader;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_context;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_workspace;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_session_matches_owner;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_session_matches_workspace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Intelligence_Read_Conversation {
	private const BEFORE = 3;
	private const AFTER  = 5;

	/** Hydrate only the messages at and immediately around the matched sequence. */
	public static function read( array $parsed ): array {
		$ref    = $parsed['ref'];
		$target = Intelligence_Conversation_Source::parse_id( $parsed['id'] );
		$tool   = Intelligence_Conversation_Source::READ_ABILITY;
		$source = Intelligence_Conversation_Source::SLUG;
		$error  = static fn( string $message ): array => Intelligence_Read_Envelope::error(
			$ref,
			$message,
			array(
				'source' => $source,
				'tool'   => $tool,
				'via'    => Intelligence_Read_Envelope::VIA_LOCAL,
			)
		);
		if ( null === $target ) {
			return $error( 'Expected conversation:<session_id>#<positive sequence>.' );
		}

		$ability = Intelligence_Conversation_Source::ability( $tool );
		if ( ! $ability || ! function_exists( 'AgentsAPI\\Core\\Database\\Chat\\agents_conversation_sessions_context' ) ) {
			return $error( 'Conversation reads are not configured.' );
		}

		$sequence = $target['sequence'];
		$cursor   = max( 0, $sequence - 1 - self::BEFORE );
		$limit    = $sequence - $cursor + self::AFTER;
		$input    = array(
			'session_id' => $target['session_id'],
			'cursor'     => $cursor,
			'limit'      => $limit,
		);
		$missing  = 'Conversation message not found or not accessible.';

		try {
			if ( true !== $ability->check_permissions( $input ) ) {
				return $error( $missing );
			}
			$context   = agents_conversation_sessions_context( $input );
			$workspace = agents_conversation_sessions_workspace( $input );
			if ( is_wp_error( $context ) || is_wp_error( $workspace ) ) {
				return $error( $missing );
			}

			// The upstream get ability lets administrators bypass legacy-store
			// ownership checks. Intelligence refs are owner-only, even for admins.
			$store = $context['store'];
			if ( $store instanceof WP_Agent_Principal_Conversation_Session_Reader ) {
				$session = $store->get_session_for_owner( $workspace, $context['owner'], $target['session_id'] );
			} else {
				$session = $store->get_session( $target['session_id'], false );
				if ( is_array( $session ) && ( ! agents_conversation_sessions_session_matches_owner( $session, $context['owner'] ) || ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) ) ) {
					$session = null;
				}
			}
			if ( ! is_array( $session ) ) {
				return $error( $missing );
			}

			$page = $store->read_messages( $target['session_id'], $cursor, $limit );
		} catch ( Throwable $e ) {
			return $error( 'Could not read the conversation window.' );
		}

		$messages = is_array( $page ) && is_array( $page['messages'] ?? null ) ? array_slice( $page['messages'], 0, $limit ) : array();
		if ( ! array_key_exists( $sequence - $cursor - 1, $messages ) ) {
			return $error( $missing );
		}

		return Intelligence_Read_Envelope::build(
			array(
				'ref'          => $ref,
				'source'       => $source,
				'source_label' => Intelligence_Conversation_Source::LABEL,
				'id'           => $parsed['id'],
				'tool'         => $tool,
				'via'          => Intelligence_Read_Envelope::VIA_LOCAL,
				'title'        => (string) ( $session['title'] ?? '' ),
				'author'       => (string) ( $session['agent_slug'] ?? '' ),
				'body'         => (string) wp_json_encode( $messages ),
				'body_format'  => Intelligence_Read_Envelope::FORMAT_JSON,
				'access'       => array( 'source_visibility' => 'source-restricted' ),
				'metadata'     => $target + array( 'first_sequence' => $cursor + 1 ),
			)
		);
	}
}
