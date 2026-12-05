<?php
/**
 * Wiki mutation outcome adapter.
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalizes the result of a WordPress post mutation for wiki callers.
 *
 * Storage adapters may attach an `outcome`, `retry_safe`, and `error_code`
 * payload to a WP_Error. This intentionally accepts that small generic shape
 * so the MDI durable-outcome contract can compose here without a hard
 * dependency or another intelligence release.
 */
class Intelligence_Wiki_Mutation_Outcome {

	/**
	 * Turn a persistence result into the caller-visible mutation contract.
	 *
	 * @param mixed $result             Persistence result.
	 * @param bool  $default_retry_safe Whether repeating this operation is safe
	 *                                  when storage did not provide a value.
	 * @return array{success:bool,outcome:string,retry_safe:bool,error_code?:string,message?:string}
	 */
	public static function from_update_result( $result, bool $default_retry_safe = false ): array {
		if ( ! is_wp_error( $result ) && false !== $result && 0 !== $result && null !== $result ) {
			return array(
				'success'    => true,
				'outcome'    => 'committed',
				'retry_safe' => $default_retry_safe,
			);
		}

		if ( ! is_wp_error( $result ) ) {
			return array(
				'success'    => false,
				'outcome'    => 'unknown',
				'retry_safe' => false,
				'error_code' => 'intelligence_wiki_mutation_unknown',
			);
		}

		$code    = (string) $result->get_error_code();
		$data    = $result->get_error_data( $code );
		$data    = is_array( $data ) ? $data : array();
		$state   = is_array( $data['mutation_outcome'] ?? null ) ? $data['mutation_outcome'] : $data;
		$outcome = (string) ( $state['outcome'] ?? 'unknown' );

		if ( ! in_array( $outcome, array( 'rejected', 'committed', 'unknown' ), true ) ) {
			$outcome = 'unknown';
		}

		$response   = array_merge( $state, array(
			'success'    => 'committed' === $outcome,
			'outcome'    => $outcome,
			'retry_safe' => 'unknown' !== $outcome && (bool) ( $state['retry_safe'] ?? $default_retry_safe ),
			'message'    => $result->get_error_message(),
		) );
		$error_code = (string) ( $state['error_code'] ?? $code );

		if ( '' === $error_code ) {
			$error_code = 'intelligence_wiki_mutation_unknown';
		}
		$response['error_code'] = $error_code;

		return $response;
	}

	/**
	 * Normalize the result returned by a delegated persistence ability.
	 *
	 * @param mixed $result Delegated ability result.
	 * @param bool  $default_retry_safe Default repeat safety for this operation.
	 * @return array{success:bool,outcome:string,retry_safe:bool,error_code?:string,message?:string}
	 */
	public static function from_delegated_result( $result, bool $default_retry_safe = false ): array {
		if ( is_wp_error( $result ) ) {
			return self::from_update_result( $result, $default_retry_safe );
		}
		if ( ! is_array( $result ) ) {
			return array(
				'success'    => false,
				'outcome'    => 'unknown',
				'retry_safe' => false,
				'error_code' => 'intelligence_wiki_mutation_unknown',
			);
		}

		$state   = is_array( $result['mutation_outcome'] ?? null ) ? $result['mutation_outcome'] : $result;
		$outcome = (string) ( $state['outcome'] ?? ( ! empty( $result['success'] ) ? 'committed' : 'unknown' ) );
		if ( ! in_array( $outcome, array( 'rejected', 'committed', 'unknown' ), true ) ) {
			$outcome = 'unknown';
		}

		$state['success']    = 'committed' === $outcome;
		$state['outcome']    = $outcome;
		$state['retry_safe'] = 'unknown' !== $outcome && (bool) ( $state['retry_safe'] ?? $default_retry_safe );
		if ( ! $state['success'] && empty( $state['error_code'] ) ) {
			$state['error_code'] = 'intelligence_wiki_mutation_unknown';
		}

		return $state;
	}
}
