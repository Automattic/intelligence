<?php
/** Run with: php tests/search/optional-workflow-recorder-smoke.php */

define( 'ABSPATH', __DIR__ . '/' );

function apply_filters( $hook, $value ) { return $value; }

$root = dirname( __DIR__, 2 );
$bootstrap = file_get_contents( $root . '/intelligence.php' );
if ( str_contains( $bootstrap, "require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-workflow-recorder.php'" ) ) {
	throw new RuntimeException( 'Bootstrap must not eagerly declare the optional recorder.' );
}

require_once $root . '/inc/search/class-intelligence-search-remote-workflow.php';
Intelligence_Search_Remote_Workflow::register();

$recorder = new ReflectionMethod( Intelligence_Search_Remote_Workflow::class, 'recorder' );
$recorder->setAccessible( true );
$controller = new ReflectionMethod( Intelligence_Search_Remote_Workflow::class, 'controller' );
$controller->setAccessible( true );
if ( Intelligence_Search_Remote_Workflow::available()
	|| null !== $recorder->invoke( null )
	|| null !== $controller->invoke( null )
	|| class_exists( 'Intelligence_Search_Workflow_Recorder', false )
) {
	throw new RuntimeException( 'Missing Agents API must leave the workflow unavailable without declaring the recorder.' );
}

// Introduce the optional contract after an earlier unavailable probe.
interface Test_Workflow_Recorder {
	public function start( \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $result );
	public function update( \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $result );
	public function find( string $run_id ): ?\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result;
	public function recent( array $args = array() ): array;
}
class_alias( Test_Workflow_Recorder::class, 'AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Run_Recorder' );
foreach ( array( 1, 2 ) as $attempt ) {
	if ( ! $recorder->invoke( null ) instanceof Test_Workflow_Recorder ) {
		throw new RuntimeException( 'Available interface must resolve the real recorder on repeated calls.' );
	}
}

echo "Optional workflow recorder smoke passed.\n";
