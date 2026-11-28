<?php
/**
 * Global transient and dbDelta() stubs for SchemaRetryTest, which runs in its own process.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

/**
 * Recorded calls.
 */
final class Cawp_Schema_Stubs {

	/** @var array<string, array{0: mixed, 1: int}> */
	public static array $transients = array();

	public static int $deltas = 0;
}

function get_transient( string $name ): mixed {
	return isset( Cawp_Schema_Stubs::$transients[ $name ] ) ? Cawp_Schema_Stubs::$transients[ $name ][0] : false;
}

function set_transient( string $name, mixed $value, int $ttl = 0 ): bool {
	Cawp_Schema_Stubs::$transients[ $name ] = array( $value, $ttl );
	return true;
}

function dbDelta( string $sql ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	++Cawp_Schema_Stubs::$deltas;
	return array();
}
