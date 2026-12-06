<?php

namespace ElinWeb\GF_Kavenegar;

defined( 'ABSPATH' ) || exit;

final class Store {
	public const CLEANUP_HOOK = 'elingfk_cleanup';
	public const CODE_TTL = 300;
	public const PROOF_TTL = 1800;
	public const ATTEMPTS = 5;

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		add_option( Settings::OPTION, array(), '', false );
		$charset = $wpdb->get_charset_collate();
		$challenges = self::table( 'challenges' );
		$limits = self::table( 'limits' );

		dbDelta( "CREATE TABLE $challenges (
			challenge_key char(64) NOT NULL,
			scope_key char(64) NOT NULL,
			otp_hash char(64) NOT NULL,
			expires_at bigint unsigned NOT NULL,
			attempts tinyint unsigned NOT NULL DEFAULT 0,
			verified tinyint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (challenge_key),
			KEY expires_at (expires_at)
		) $charset;" );
		dbDelta( "CREATE TABLE $limits (
			limit_key char(64) NOT NULL,
			expires_at bigint unsigned NOT NULL,
			hits smallint unsigned NOT NULL,
			PRIMARY KEY  (limit_key),
			KEY expires_at (expires_at)
		) $charset;" );

		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
		}
	}

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'elingfk_' . $name;
	}

	public static function cleanup(): void {
		global $wpdb;
		foreach ( array( 'challenges', 'limits' ) as $name ) {
			$table = self::table( $name );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE expires_at <= %d", time() ) );
		}
	}

	private static function digest( string $purpose, string $value ): string {
		return hash_hmac( 'sha256', $purpose . '|' . $value, wp_salt( 'secure_auth' ) );
	}

	public static function scope( int $form_id, int $field_id, string $phone ): string {
		return self::digest( 'scope', "$form_id:$field_id:$phone" );
	}

	/** Reserve a slot atomically. Returns 0 on success and a wait time when limited. */
	public static function reserve( string $bucket, int $maximum, int $duration ): int {
		global $wpdb;
		$table = self::table( 'limits' );
		$key = self::digest( 'rate', $bucket );
		$now = time();
		$expires = $now + $duration;

		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO $table (limit_key, expires_at, hits) VALUES (%s, %d, 1)",
			$key, $expires
		) );
		if ( 1 === $inserted ) {
			return 0;
		}
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE $table
			SET hits = IF(expires_at <= %d, 1, hits + 1),
				expires_at = IF(expires_at <= %d, %d, expires_at)
			WHERE limit_key = %s AND (expires_at <= %d OR hits < %d)",
			$now, $now, $expires, $key, $now, $maximum
		) );
		if ( 1 === $updated ) {
			return 0;
		}
		$until = $wpdb->get_var( $wpdb->prepare( "SELECT expires_at FROM $table WHERE limit_key = %s", $key ) );
		return $until ? max( 1, (int) $until - $now ) : 60;
	}

	public static function create( string $scope, string $code ): string {
		global $wpdb;
		$token = bin2hex( random_bytes( 32 ) );
		$inserted = $wpdb->insert(
			self::table( 'challenges' ),
			array(
				'challenge_key' => self::digest( 'challenge', $token ),
				'scope_key'     => $scope,
				'otp_hash'      => self::digest( 'otp', "$token:$code" ),
				'expires_at'    => time() + self::CODE_TTL,
			),
			array( '%s', '%s', '%s', '%d' )
		);
		return 1 === $inserted ? $token : '';
	}

	public static function valid_token( string $token ): bool {
		return (bool) preg_match( '/\A[a-f0-9]{64}\z/', $token );
	}

	/** Repeating a correct verification after a network error returns the existing proof. */
	public static function confirm( string $scope, string $token, string $code ): bool {
		global $wpdb;
		$table = self::table( 'challenges' );
		$key = self::digest( 'challenge', $token );
		$hash = self::digest( 'otp', "$token:$code" );
		$now = time();

		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE $table SET attempts = attempts + 1,
				expires_at = IF(otp_hash = %s, %d, expires_at),
				verified = IF(otp_hash = %s, 1, 0)
			WHERE challenge_key = %s AND scope_key = %s AND expires_at > %d
				AND verified = 0 AND attempts < %d",
			$hash, $now + self::PROOF_TTL, $hash, $key, $scope, $now, self::ATTEMPTS
		) );
		if ( false === $updated ) {
			return false;
		}
		$verified_hash = $wpdb->get_var( $wpdb->prepare(
			"SELECT otp_hash FROM $table WHERE challenge_key = %s AND scope_key = %s
				AND expires_at > %d AND verified = 1",
			$key, $scope, $now
		) );
		return is_string( $verified_hash ) && hash_equals( $verified_hash, $hash );
	}

	public static function has_proof( string $scope, string $token ): bool {
		global $wpdb;
		if ( ! self::valid_token( $token ) ) {
			return false;
		}
		$table = self::table( 'challenges' );
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM $table WHERE challenge_key = %s AND scope_key = %s
				AND verified = 1 AND expires_at > %d",
			self::digest( 'challenge', $token ), $scope, time()
		) );
	}

	public static function consume( string $scope, string $token ): bool {
		global $wpdb;
		if ( ! self::valid_token( $token ) ) {
			return false;
		}
		$table = self::table( 'challenges' );
		return 1 === $wpdb->query( $wpdb->prepare(
			"DELETE FROM $table WHERE challenge_key = %s AND scope_key = %s
				AND verified = 1 AND expires_at > %d",
			self::digest( 'challenge', $token ), $scope, time()
		) );
	}

	public static function discard( string $scope, string $token ): void {
		global $wpdb;
		if ( self::valid_token( $token ) ) {
			$wpdb->delete( self::table( 'challenges' ), array(
				'challenge_key' => self::digest( 'challenge', $token ),
				'scope_key'     => $scope,
			) );
		}
	}
}
