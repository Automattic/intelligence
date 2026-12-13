<?php
/**
 * Conversation search/read round trip against the pinned Agents API abilities.
 * Uses the real ability callbacks with a legacy-style in-memory store and WP stubs.
 *
 * @package Intelligence\Tests
 */

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Searchable_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

$agents_api = getenv( 'AGENTS_API_PATH' );
if ( ! $agents_api ) {
	$roots      = json_decode( (string) getenv( 'HOMEBOY_WORDPRESS_DEPENDENCY_ROOTS_JSON' ), true );
	$agents_api = $roots['agents-api'] ?? '';
}
if ( ! is_file( $agents_api . '/bootstrap/classmap.php' ) ) {
	throw new RuntimeException( 'Set AGENTS_API_PATH to the pinned Agents API checkout.' );
}
require_once $agents_api . '/tests/agents-api-smoke-helpers.php';
$classmap = require $agents_api . '/bootstrap/classmap.php';
spl_autoload_register(
	static function ( string $class ) use ( $agents_api, $classmap ): void {
		$class = strtolower( $class );
		if ( isset( $classmap[ $class ] ) ) {
			require_once $agents_api . '/' . $classmap[ $class ];
		}
	}
);

class WP_Error {
	public function __construct( private string $code, private string $message = '', private mixed $data = null ) {}
	public function get_error_message(): string { return $this->message; }
}
class WP_Ability {
	public function __construct( private array $definition ) {}
	public function check_permissions( array $input ): bool {
		return ( $this->definition['permission_callback'] )( $input );
	}
	public function execute( array $input ): array|WP_Error {
		return $this->check_permissions( $input ) ? ( $this->definition['execute_callback'] )( $input ) : new WP_Error( 'forbidden', 'Permission denied.' );
	}
}
class WP_CLI {
	public static string $output = '';
	public static function log( string $line ): void { self::$output = $line; }
}
class Intelligence_Sources {
	public static function configured_subscriptions( string $agent = '' ): array { return array(); }
}
class Intelligence_Context_Client {
	public static function all_server_configs( string $agent ): array { return array(); }
}

function get_current_user_id(): int { return $GLOBALS['conversation_user']; }
function get_current_blog_id(): int { return $GLOBALS['conversation_blog']; }
function current_user_can( string $cap ): bool { return in_array( $cap, array( 'read', 'manage_options' ), true ); }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['conversation_abilities'][ $name ] ); }
function wp_get_ability( string $name ): ?WP_Ability { return $GLOBALS['conversation_abilities'][ $name ] ?? null; }
function wp_get_abilities(): array { return $GLOBALS['conversation_abilities']; }
function wp_register_ability( string $name, array $definition ): void { $GLOBALS['conversation_abilities'][ $name ] = new WP_Ability( $definition ); }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }

function conversation_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

class Conversation_Smoke_Store implements WP_Agent_Conversation_Store {
	public array $reads = array();

	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		conversation_assert( ! $include_messages, 'Authorization lookup must not load the transcript.' );
		return 'session-17' === $session_id ? array(
			'session_id'     => $session_id,
			'workspace_type' => 'site',
			'workspace_id'   => '7',
			'user_id'        => 17,
			'title'          => 'Planning notes',
			'agent_slug'     => 'planner',
		) : null;
	}
	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|WP_Error|null {
		$this->reads[] = array( $cursor, $limit );
		$messages      = array_map( static fn( int $n ): array => array( 'content' => 'Message ' . $n ), range( 1, 20 ) );
		return array( 'messages' => array_slice( $messages, $cursor, $limit ) );
	}
	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string { return ''; }
	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array { return array(); }
	public function append_messages( string $session_id, array $messages ): bool { return false; }
	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool { return false; }
	public function delete_session( string $session_id ): bool { return false; }
	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array { return null; }
	public function update_title( string $session_id, string $title ): bool { return false; }
}

class Conversation_Smoke_Searchable_Store extends Conversation_Smoke_Store implements WP_Agent_Searchable_Conversation_Store {
	public array $search_args = array();

	public function search_messages( WP_Agent_Workspace_Scope $workspace, int $user_id, string $query, array $args = array() ): array {
		$this->search_args = $args;
		return 17 === $user_id && 'site:7' === $workspace->key() && 'planning' === $query ? array(
			array(
				'session_id'  => 'session-17',
				'sequence'    => 10,
				'title'       => 'Planning notes',
				'agent_slug'  => 'planner',
				'context'     => 'chat',
				'role'        => 'user',
				'item_id'     => 'item-10',
				'created_gmt' => '2026-01-03 12:00:00',
				'snippet'     => '<b>Planning</b> notes',
				'score'       => 0.5,
			),
		) : array();
	}
}

require_once $agents_api . '/src/Transcripts/register-agents-conversation-session-abilities.php';
$root = dirname( __DIR__, 2 ) . '/inc/';
require_once $root . 'ability/class-intelligence-ability-invoker.php';
require_once $root . 'search/class-intelligence-search-result.php';
require_once $root . 'search/class-intelligence-search-abilities.php';
require_once $root . 'search/class-intelligence-search-operator-translator.php';
require_once $root . 'search/class-intelligence-search-window.php';
require_once $root . 'search/class-intelligence-search.php';
require_once $root . 'read/class-intelligence-read-envelope.php';
require_once $root . 'read/class-intelligence-read-ref-parser.php';
require_once $root . 'read/class-intelligence-read.php';
require_once $root . 'cli/class-intelligence-command.php';

$GLOBALS['conversation_abilities'] = array();
$GLOBALS['conversation_user']      = 17;
$GLOBALS['conversation_blog']      = 7;
$store = new Conversation_Smoke_Searchable_Store();
add_filter( 'wp_agent_conversation_store', static function () use ( &$store ) { return $store; } );

$check_inventory = static function ( bool $available ): void {
	$opts      = array( 'provider' => 'conversations' );
	$inventory = Intelligence_Source_Inventory::get( '', $opts );
	( new Intelligence_Command() )->sources( array( 'doctor' ), $opts + array( 'format' => 'json' ) );
	$doctor = json_decode( WP_CLI::$output, true );
	foreach ( array( $inventory['rows'], $doctor['rows'] ) as $rows ) {
		$rows = array_column( $rows, null, 'id' );
		$row  = $rows['ability/conversations'] ?? array();
		conversation_assert( ( $available ? 'available' : 'not-configured' ) === ( $row['status'] ?? '' ), 'Inventory and doctor agree on conversation availability.' );
		conversation_assert( $available === $row['search'] && $available === $row['read'], 'Conversation search/read capability flags.' );
	}
};
$check_inventory( false ); // No abilities registered.
do_action( 'wp_abilities_api_init' );
$check_inventory( true );

$opts   = array( 'sources' => array( 'conversations' ), 'per_source' => 150, 'after' => '2026-01-03T02:00:00-05:00', 'debug_plan' => true );
$result = Intelligence_Search::run( 'planning', $opts );
$hit    = $result['results'][0] ?? array();
conversation_assert( 'conversations' === ( $hit['source_type'] ?? '' ) && 'Conversations' === $hit['source_label'], 'Friendly source slug and label.' );
conversation_assert( 'Planning notes' === $hit['title'] && 'Planning notes' === $hit['snippet'] && 'planner' === $hit['meta']['agent_slug'], 'Title, snippet, and agent normalized.' );
conversation_assert( '2026-01-03T12:00:00+00:00' === $hit['timestamp'] && 0.5 === $hit['meta']['ranking_reasons']['base_score'], 'GMT timestamp and upstream score preserved.' );
conversation_assert( 100 === $store->search_args['limit'] && '2026-01-03 07:00:00' === $store->search_args['since'], 'Search bounds translated to Agents API contract.' );
$ref = $hit['read_ref'];
conversation_assert( 'session-17#10' === Intelligence_Read_Ref_Parser::parse( $ref, 'conversations' )['id'], 'Explicit source accepts the canonical conversation ref.' );
conversation_assert( 'conversation:session-17#10' === $ref && 'session-17#10' === Intelligence_Read_Ref_Parser::parse( $ref )['id'], 'Read ref round-trips through the parser.' );
$read = Intelligence_Read::run( array( 'ref' => $ref ) );
conversation_assert( $read['success'] && 7 === $read['metadata']['first_sequence'] && 10 === $read['metadata']['sequence'], 'Read resolves the matching transcript window.' );
$messages = json_decode( $read['body'], true );
conversation_assert( array( array( 6, 9 ) ) === $store->reads && 9 === count( $messages ) && 'Message 10' === $messages[3]['content'], 'Read includes the matched message without returning the whole transcript.' );
conversation_assert( ! Intelligence_Read::run( array( 'ref' => 'conversation:session-17#0' ) )['success'], 'Invalid sequence rejected.' );

foreach ( array( array( 18, 7 ), array( 17, 8 ) ) as list( $user, $blog ) ) {
	$GLOBALS['conversation_user'] = $user;
	$GLOBALS['conversation_blog'] = $blog;
	conversation_assert( array() === Intelligence_Search::run( 'planning', $opts )['results'], 'Search cannot cross owners or workspaces.' );
	$read = Intelligence_Read::run( array( 'ref' => $ref ) );
	conversation_assert( ! $read['success'] && ! isset( $read['body'] ) && 1 === count( $store->reads ), 'Other-user/workspace ref denied before paging, even for an administrator.' );
}

$GLOBALS['conversation_blog'] = 7;
$principal = WP_Agent_Execution_Principal::user_session( 18, 'planner' );
add_filter( 'agents_api_execution_principal', static function ( $resolved ) use ( &$principal ) { return $principal ?? $resolved; } );
conversation_assert( array() === Intelligence_Search::run( 'planning', $opts )['results'], 'Search uses the resolved principal instead of the WordPress user.' );
conversation_assert( ! Intelligence_Read::run( array( 'ref' => $ref ) )['success'] && 1 === count( $store->reads ), 'Read uses the resolved principal instead of the WordPress user.' );
$principal = null;
add_filter( 'agents_conversation_sessions_permission', static fn(): bool => false );
conversation_assert( array() === Intelligence_Search::run( 'planning', $opts )['results'], 'Search honors ability permission callback.' );
conversation_assert( ! Intelligence_Read::run( array( 'ref' => $ref ) )['success'] && 1 === count( $store->reads ), 'Read honors ability permission callback.' );

$store = new Conversation_Smoke_Store();
$check_inventory( false ); // Abilities registered, but the store cannot search.
conversation_assert( array() === Intelligence_Search::run( 'planning', $opts )['results'], 'Unavailable conversation search stays off the remote lane.' );
echo "Conversation source smoke passed.\n";
