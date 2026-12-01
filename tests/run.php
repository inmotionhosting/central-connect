<?php
/**
 * PHP CLI runner for Central Connect REST CORS tests.
 *
 * Usage (from the repository root):
 *   php tests/run.php
 *
 * @package Central_Connect
 */

$central_connect_tests_dir = __DIR__;

require_once $central_connect_tests_dir . '/bootstrap.php';

$test     = new RestCorsTest();
$methods  = get_class_methods( $test );
$passed   = 0;
$failed   = 0;
$failures = array();

foreach ( $methods as $method ) {
	if ( 0 !== strpos( $method, 'test' ) ) {
		continue;
	}

	try {
		$test->setUp();
		$test->$method();
		$test->tearDown();
		echo 'PASS  ' . esc_html( $method ) . PHP_EOL;
		++$passed;
	} catch ( Exception $e ) {
		$test->tearDown();
		echo 'FAIL  ' . esc_html( $method ) . ': ' . esc_html( $e->getMessage() ) . PHP_EOL;
		++$failed;
		$failures[] = $method . ': ' . $e->getMessage();
	}
}

echo PHP_EOL . esc_html( (string) $passed ) . ' passed, ' . esc_html( (string) $failed ) . ' failed' . PHP_EOL;

if ( $failed > 0 ) {
	echo PHP_EOL . 'Failures:' . PHP_EOL;
	foreach ( $failures as $failure ) {
		echo ' - ' . esc_html( $failure ) . PHP_EOL;
	}
	exit( 1 );
}

exit( 0 );
