<?php
/**
 * Wiki attribution: which person, and which bot, made each change.
 *
 * WordPress already records the person: `post_author` for the creator and each
 * revision's author for later edits. This class adds the bot. The bot comes
 * only from the authenticated Agents API principal and is stored as revisioned
 * post meta, so WordPress copies it to the revision of the same save.
 *
 * Everything hangs off the hooks fired inside wp_insert_post(), so every write
 * path (abilities, imports, Data Machine, REST, the editor) is covered.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records and reads wiki change attribution.
 */
final class Intelligence_Wiki_Attribution {

	/**
	 * Revisioned post meta holding the acting bot: `slug` and `label`.
	 */
	public const META_BOT = '_intelligence_wiki_bot';

	/**
	 * Newest history entries returned by one read.
	 */
	public const HISTORY_LIMIT = 100;

	/**
	 * Agent IDs that Agents API assigns when no agent is acting: an ordinary
	 * signed-in person, and an anonymous visitor.
	 */
	private const NO_AGENT_IDS = array( '__wordpress_user__', 'audience:public' );

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		// After the wiki post type, which must support revisions first.
		add_action( 'init', array( __CLASS__, 'register_meta' ), 11 );

		add_action( 'pre_post_update', array( __CLASS__, 'save_baseline_revision' ) );
		add_action( 'future_to_publish', array( __CLASS__, 'save_baseline_revision' ) );

		add_action( 'save_post_' . Intelligence_Wiki_Post_Type::POST_TYPE, array( __CLASS__, 'record_create' ), 1, 3 );
		add_action( 'post_updated', array( __CLASS__, 'record_update' ), 1 );
		// Core restores revisioned meta at priority 10, including the old bot.
		add_action( 'wp_restore_post_revision', array( __CLASS__, 'record_update' ), 11 );

		add_filter( 'wp_save_post_revision_post_has_changed', array( __CLASS__, 'editor_has_changed' ), 11, 3 );
	}

	/**
	 * Register the bot meta: revisioned, absent from REST, and not user-editable.
	 */
	public static function register_meta(): void {
		register_post_meta(
			Intelligence_Wiki_Post_Type::POST_TYPE,
			self::META_BOT,
			array(
				'type'              => 'object',
				'description'       => 'Bot that made the latest change to the article.',
				'single'            => true,
				'show_in_rest'      => false,
				'auth_callback'     => '__return_false',
				'revisions_enabled' => true,
			)
		);
	}

	/**
	 * Credit a new article to the acting bot.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 * @param bool    $update  Whether an existing post was saved.
	 */
	public static function record_create( int $post_id, WP_Post $post, bool $update ): void {
		if ( ! $update ) {
			self::store_bot( $post_id );
		}
	}

	/**
	 * Credit an edit to the current person and the acting bot, if any.
	 *
	 * Runs on `post_updated` rather than `save_post` because WordPress also
	 * fires `save_post` when it publishes a scheduled post, which is no edit.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function record_update( int $post_id ): void {
		if ( Intelligence_Wiki_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}

		self::store_bot( $post_id );
		update_post_meta( $post_id, '_edit_last', get_current_user_id() );
	}

	/**
	 * Keep the original version of an article that has no revisions yet.
	 *
	 * WordPress stores no revision when a post is created, so without this the
	 * creator's bot and content would be lost on the first edit.
	 *
	 * @param int|WP_Post $post Post about to change.
	 */
	public static function save_baseline_revision( $post ): void {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post
			|| Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type
			|| 'auto-draft' === $post->post_status
			|| ! wp_revisions_enabled( $post )
			|| array() !== self::revisions( (int) $post->ID, 1 )
		) {
			return;
		}

		$credit_creator = static function ( array $data ) use ( $post ): array {
			$data['post_author'] = (int) $post->post_author;
			return $data;
		};

		add_filter( 'wp_insert_post_data', $credit_creator, PHP_INT_MAX );
		_wp_put_post_revision( $post );
		remove_filter( 'wp_insert_post_data', $credit_creator, PHP_INT_MAX );
	}

	/**
	 * Save a revision when a different person made the change, even if the
	 * content is the same (a move, for example). A different bot already
	 * counts as a change because the bot meta is revisioned.
	 *
	 * @param bool    $changed  Whether WordPress found a change.
	 * @param WP_Post $revision Latest revision.
	 * @param WP_Post $post     Saved post.
	 */
	public static function editor_has_changed( $changed, WP_Post $revision, WP_Post $post ): bool {
		if ( $changed || Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type ) {
			return (bool) $changed;
		}

		return self::stored_editor_id( $post ) !== (int) $revision->post_author;
	}

	/**
	 * Last editor of an article, for read results.
	 *
	 * @param WP_Post $post Wiki post the caller may read.
	 * @return array{person:array{id:int,name:string}|null,bot?:array{slug:string,label:string}}
	 */
	public static function last_editor( WP_Post $post ): array {
		$revisions = self::revisions( (int) $post->ID, 1 );
		$person_id = empty( $revisions ) ? self::stored_editor_id( $post ) : (int) $revisions[0]->post_author;

		return self::credit( $person_id, (int) $post->ID );
	}

	/**
	 * Who made each change, newest first. Callers check read access to the article.
	 *
	 * @param WP_Post $post Wiki post the caller may read.
	 * @return array<int,array<string,mixed>>
	 */
	public static function history( WP_Post $post ): array {
		$revisions = self::revisions( (int) $post->ID, self::HISTORY_LIMIT );
		if ( empty( $revisions ) ) {
			return array(
				array_merge(
					array(
						'revision_id' => 0,
						'date'        => $post->post_modified,
					),
					self::last_editor( $post )
				),
			);
		}

		update_meta_cache( 'post', array_map( static fn( object $revision ): int => (int) $revision->ID, $revisions ) );

		return array_map(
			static fn( object $revision ): array => array_merge(
				array(
					'revision_id' => (int) $revision->ID,
					'date'        => (string) $revision->post_date,
				),
				self::credit( (int) $revision->post_author, (int) $revision->ID )
			),
			$revisions
		);
	}

	/**
	 * One-line credit for human output, for example "Ada (via Research Bot)".
	 *
	 * @param array $credit Result of last_editor() or one history() entry.
	 */
	public static function describe( array $credit ): string {
		$person = (string) ( $credit['person']['name'] ?? '' );
		$bot    = (string) ( $credit['bot']['label'] ?? '' );
		if ( '' === $bot ) {
			return '' === $person ? 'Unknown' : $person;
		}

		return '' === $person ? $bot : "{$person} (via {$bot})";
	}

	/**
	 * Replace the stored bot with the one acting now, or clear it.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function store_bot( int $post_id ): void {
		$bot = self::acting_bot();
		if ( null === $bot ) {
			delete_post_meta( $post_id, self::META_BOT );
			return;
		}

		update_post_meta( $post_id, self::META_BOT, wp_slash( $bot ) );
	}

	/**
	 * Resolve the acting bot from the authenticated Agents API context.
	 *
	 * @return array{slug:string,label:string}|null Null when no bot is acting.
	 */
	private static function acting_bot(): ?array {
		$principal  = null;
		$dispatcher = array( 'AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher', 'current_model_principal' );

		try {
			// Older Agents API releases have no model principal.
			if ( is_callable( $dispatcher ) ) {
				$principal = call_user_func( $dispatcher );
			}
			if ( null === $principal && is_callable( array( 'WP_Agent_Access', 'get_current_principal' ) ) ) {
				$principal = call_user_func( array( 'WP_Agent_Access', 'get_current_principal' ) );
			}
		} catch ( \InvalidArgumentException $e ) {
			// A host resolver returned a malformed principal: nothing is proven.
			return null;
		}

		$slug = is_object( $principal ) ? trim( (string) ( $principal->effective_agent_id ?? '' ) ) : '';
		if ( '' === $slug || in_array( $slug, self::NO_AGENT_IDS, true ) ) {
			return null;
		}

		$label = '';
		if ( function_exists( 'wp_has_agent' ) && function_exists( 'wp_get_agent' ) && wp_has_agent( $slug ) ) {
			$agent = wp_get_agent( $slug );
			$label = is_object( $agent ) ? sanitize_text_field( (string) $agent->get_label() ) : '';
		}

		return array(
			'slug'  => $slug,
			'label' => '' === $label ? $slug : $label,
		);
	}

	/**
	 * Person recorded on the article itself: the last editor, else the creator.
	 *
	 * @param WP_Post $post Wiki post.
	 */
	private static function stored_editor_id( WP_Post $post ): int {
		return metadata_exists( 'post', $post->ID, '_edit_last' )
			? (int) get_post_meta( $post->ID, '_edit_last', true )
			: (int) $post->post_author;
	}

	/**
	 * Newest saved revisions, without autosaves or their content.
	 *
	 * Ordered by ID: the first version of a scheduled article carries its future date.
	 *
	 * @param int $post_id Post ID.
	 * @param int $limit   Maximum rows.
	 * @return array<int,object> Rows with ID, post_author, and post_date.
	 */
	private static function revisions( int $post_id, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wp_get_post_revisions() loads every revision's content and mixes in autosaves.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_author, post_date FROM {$wpdb->posts}
				WHERE post_parent = %d AND post_type = 'revision' AND post_name LIKE %s
				ORDER BY ID DESC
				LIMIT %d",
				$post_id,
				$wpdb->esc_like( "{$post_id}-revision" ) . '%',
				$limit
			)
		);
	}

	/**
	 * Build the public credit for a person and the bot stored on a post or revision.
	 *
	 * @param int $user_id User ID, or 0 for a system change.
	 * @param int $meta_id Post or revision ID holding the bot meta.
	 * @return array{person:array{id:int,name:string}|null,bot?:array{slug:string,label:string}}
	 */
	private static function credit( int $user_id, int $meta_id ): array {
		$user   = $user_id > 0 ? get_userdata( $user_id ) : false;
		$credit = array(
			'person' => $user instanceof WP_User ? array(
				'id'   => (int) $user->ID,
				'name' => self::person_name( $user ),
			) : null,
		);

		$bot = get_post_meta( $meta_id, self::META_BOT, true );
		if ( is_array( $bot ) && '' !== (string) ( $bot['slug'] ?? '' ) ) {
			$credit['bot'] = array(
				'slug'  => (string) $bot['slug'],
				'label' => (string) ( $bot['label'] ?? $bot['slug'] ),
			);
		}

		return $credit;
	}

	/**
	 * Display name, unless it would reveal a login or email to a public reader.
	 *
	 * WordPress uses the login as the default display name.
	 *
	 * @param WP_User $user User.
	 */
	private static function person_name( WP_User $user ): string {
		$name = trim( (string) $user->display_name );
		if ( Intelligence_Wiki_Public_Read_Policy::can_read_non_public_statuses() ) {
			return $name;
		}

		$private = '' === $name || false !== strpos( $name, '@' ) || 0 === strcasecmp( $name, (string) $user->user_login );

		return $private ? __( 'Wiki contributor', 'intelligence' ) : $name;
	}
}
