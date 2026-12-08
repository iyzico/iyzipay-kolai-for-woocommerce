<?php
/**
 * Focused regression checks for financial and replay-protection invariants.
 *
 * Run with: php tests/regression.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error {}
class Kolai_Logger {
	public static function __callStatic( $name, $arguments ) {}
}
class Kolai_Invalid_Product_List_Exception extends Exception {}
class Kolai_Product_Not_Found_Exception extends Exception {}
class Kolai_No_Shipping_Options_Exception extends Exception {}
class Kolai_Meta_Keys {
	public static function get( $key ) {
		return $key;
	}
}

class Kolai_Test_Wpdb {
	public $prefix            = 'wp_';
	public $queries           = array();
	public $next_query_result = 1;

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
	}

	public function query( $query ) {
		$this->queries[] = $query;
		return $this->next_query_result;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		return '1';
	}

	public function get_charset_collate() {
		return '';
	}
}

$wpdb = new Kolai_Test_Wpdb();

function current_time() {
	return '2026-06-30 12:00:00';
}
function wp_using_ext_object_cache() {
	return true;
}
function wp_cache_add() {
	throw new RuntimeException( 'Write-request replay protection must not use cache storage.' );
}
function get_transient() {
	return false;
}
function set_transient() {}

function kolai_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require_once dirname( __DIR__ ) . '/includes/class-kolai-auth.php';
require_once dirname( __DIR__ ) . '/includes/payment/class-kolai-refund-service.php';

// Business rule: a write nonce is accepted once and persisted atomically.
$consume_nonce = new ReflectionMethod( 'Kolai_Auth', 'consume_nonce' );
if ( PHP_VERSION_ID < 80100 ) {
	$consume_nonce->setAccessible( true );
}
kolai_assert( true === $consume_nonce->invoke( null, 'client|salt', true ), 'First write nonce should be accepted.' );
kolai_assert(
	false !== strpos( end( $wpdb->queries ), 'INSERT IGNORE INTO wp_kolai_auth_nonces' ),
	'Write nonce must use the durable table.'
);
$wpdb->next_query_result = 0;
kolai_assert( false === $consume_nonce->invoke( null, 'client|salt', true ), 'A replayed write nonce must be rejected.' );

// Business rule: financial operations use a connection-owned DB lock, never an expiring cache lock.
$service      = new Kolai_Refund_Service( new stdClass() );
$acquire_lock = new ReflectionMethod( 'Kolai_Refund_Service', 'acquire_lock' );
if ( PHP_VERSION_ID < 80100 ) {
	$acquire_lock->setAccessible( true );
}
kolai_assert( 'db' === $acquire_lock->invoke( $service, 123 ), 'Refund lock should be database-owned.' );
kolai_assert(
	false !== strpos( end( $wpdb->queries ), "GET_LOCK('kolai_payment_lock_123', 0)" ),
	'Refund and cancellation operations must share the order payment lock.'
);

echo "Kolai regression checks passed.\n";
