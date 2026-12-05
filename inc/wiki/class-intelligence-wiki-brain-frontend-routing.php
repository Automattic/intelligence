<?php
/**
 * Generic wiki-brain frontend chat routing.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes configured wiki-brain agents into the core wiki-brain mode.
 *
 * The substrate stays generic: `agents-api`'s REST adapter exposes
 * `agents_frontend_chat_rest_input` for callers to shape canonical
 * `agents/chat` input, and Intelligence supplies wiki-brain context only for
 * agents registered in the generic brain registry — never a specific chat
 * client.
 */
final class Intelligence_Wiki_Brain_Frontend_Routing {

	/**
	 * Register generic frontend routing hooks.
	 *
	 * There is no generic session-list seam yet — `agents-api` ships only
	 * `/chat` and the JSON-RPC chat route, with no sessions REST adapter to
	 * filter. See https://github.com/Automattic/agents-api/issues/558. Wiki-
	 * brain session-list scoping is dropped rather than re-pointed at another
	 * client-owned hook; the Intelligence-owned filter contract below
	 * (`intelligence_wiki_brain_frontend_session_list_input`) is what a
	 * future `route_session_list_input()` will apply once that seam exists.
	 *
	 * `default_agent_slug()` also has no hook to register: which agent a
	 * wiki surface preselects is a property of the surface rendering it, not
	 * of the agent runtime, so the generic contract expects the client to
	 * send `agent` explicitly. The `/wiki/brains` and `/wiki/brains/{root}`
	 * REST responses (Intelligence_Rest_Wiki_Controller::list_brains(),
	 * ::get_brain()) already expose each brain's `agent`, so that mapping is
	 * already available to any client without a new accessor here. The
	 * resolver stays public for direct use by wiki-context renderers.
	 */
	public static function register(): void {
		add_filter( 'agents_frontend_chat_rest_input', array( __CLASS__, 'route_chat_input' ), 10, 2 );
	}

	/**
	 * Resolve the brain agent that owns the current wiki root, if any.
	 *
	 * Not hooked into any filter — callers that render or describe a wiki
	 * root (blocks, templates, REST responses) call this directly and send
	 * `agent` explicitly in the generic chat contract.
	 *
	 * @param string $default_slug Fallback agent slug when no brain owns the current wiki root.
	 * @return string
	 */
	public static function default_agent_slug( string $default_slug = '' ): string {
		$root = self::current_wiki_root_slug();
		if ( '' === $root || ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
			return $default_slug;
		}

		$brain = Intelligence_Wiki_Brains::get( $root );
		if ( ! is_array( $brain ) ) {
			return $default_slug;
		}

		$agent_slug = sanitize_title( (string) ( $brain['agent'] ?? '' ) );
		if ( '' === $agent_slug || ! in_array( $agent_slug, self::wiki_brain_agents(), true ) ) {
			return $default_slug;
		}

		return $agent_slug;
	}

	/**
	 * Route configured wiki-brain agents through the generic wiki-brain mode.
	 *
	 * Applied to `agents-api`'s `agents_frontend_chat_rest_input` filter,
	 * which carries the agent slug on the input itself rather than as a
	 * separate parameter.
	 *
	 * @param array  $chat_input Canonical agents/chat input.
	 * @param object $request    REST request.
	 * @return array
	 */
	public static function route_chat_input( array $chat_input, object $request ): array {
		unset( $request );

		$agent_slug = sanitize_title( (string) ( $chat_input['agent'] ?? '' ) );
		if ( ! self::is_wiki_brain_agent( $agent_slug ) ) {
			return $chat_input;
		}

		$chat_input['modes']                         = array( Intelligence_Wiki_Brain_Mode::MODE );
		$chat_input['client_context']                = is_array( $chat_input['client_context'] ?? null ) ? $chat_input['client_context'] : array();
		$chat_input['client_context']['agent_modes'] = array( Intelligence_Wiki_Brain_Mode::MODE );
		$chat_input['client_context']['agent_mode']  = Intelligence_Wiki_Brain_Mode::MODE;
		$chat_input['client_context']['wiki_brain']  = true;

		/**
		 * Filters generic wiki-brain chat input after core routing.
		 *
		 * @param array  $chat_input Routed chat input.
		 * @param string $agent_slug Wiki-brain agent slug.
		 */
		return (array) apply_filters( 'intelligence_wiki_brain_frontend_chat_input', $chat_input, $agent_slug );
	}

	/**
	 * Whether the agent slug is registered as a wiki-brain agent.
	 */
	private static function is_wiki_brain_agent( string $agent_slug ): bool {
		return '' !== $agent_slug && in_array( sanitize_title( $agent_slug ), self::wiki_brain_agents(), true );
	}

	/**
	 * Return registered wiki-brain agent slugs.
	 *
	 * @return string[]
	 */
	private static function wiki_brain_agents(): array {
		$agents = array();
		if ( ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
			return $agents;
		}

		foreach ( Intelligence_Wiki_Brains::all() as $brain ) {
			$agent = sanitize_title( (string) ( $brain['agent'] ?? '' ) );
			if ( '' !== $agent ) {
				$agents[] = $agent;
			}
		}

		return array_values( array_unique( $agents ) );
	}

	/**
	 * Resolve the top-level wiki root slug for the current singular wiki page.
	 */
	private static function current_wiki_root_slug(): string {
		if ( ! function_exists( 'is_singular' ) || ! is_singular( 'wiki' ) || ! function_exists( 'get_queried_object' ) ) {
			return '';
		}

		$post = get_queried_object();
		if ( ! is_object( $post ) || ! isset( $post->post_type ) || 'wiki' !== (string) $post->post_type ) {
			return '';
		}

		$root_post = $post;
		if ( function_exists( 'get_post_ancestors' ) && function_exists( 'get_post' ) ) {
			$ancestors = get_post_ancestors( (int) ( $post->ID ?? 0 ) );
			if ( ! empty( $ancestors ) ) {
				$ancestor_post = get_post( (int) end( $ancestors ) );
				if ( is_object( $ancestor_post ) && 'wiki' === (string) $ancestor_post->post_type ) {
					$root_post = $ancestor_post;
				}
			}
		}

		return sanitize_title( isset( $root_post->post_name ) ? (string) $root_post->post_name : '' );
	}
}
