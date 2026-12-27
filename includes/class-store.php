<?php

namespace ElinWeb\GF_Kavenegar;

defined( 'ABSPATH' ) || exit;

final class Store {
	public const CLEANUP_HOOK = 'elingfk_cleanup';
	public const DB_VERSION_OPTION = 'elingfk_db_version';
	private const DB_VERSION = '1';
	public const CODE_TTL = 300;
	public const PROOF_TTL = 1800;
	public const ATTEMPTS = 5;
	private static bool $ensured = false;
	private static bool $verified_tables = false;

	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install();
				restore_current_blog();
			}
			return;
		}
		self::install();
	}

	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
			return;
		}
		self::$ensured = true;
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
		}
	}

	public static function ensure_tables(): void {
		if ( self::$ensured ) {
			return;
		}
		self::$ensured = true;
		self::$verified_tables = true;
		global $wpdb;
		$challenges = self::table( 'challenges' );
		$limits = self::table( 'limits' );
		$has_challenges = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $challenges ) ) === $challenges;
		$has_limits = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $limits ) ) === $limits;
		if ( ! $has_challenges || ! $has_limits ) {
			self::install();
		}
	}

	private static function recover_tables(): bool {
		if ( self::$verified_tables ) {
			return false;
		}
		self::$ensured = false;
		self::ensure_tables();
		return true;
	}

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

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		self::$ensured = true;
		self::$verified_tables = true;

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

	/** Check whether a bucket is currently exhausted without mutating it. Returns 0 if available, >0 wait seconds if limited, or -1 on DB error. */
	public static function wait_time( string $bucket, int $maximum ): int {
		global $wpdb;
		self::ensure_tables();
		$table = self::table( 'limits' );
		$key = self::digest( 'rate', $bucket );
		$now = time();

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT expires_at, hits FROM $table WHERE limit_key = %s",
			$key
		) );
		if ( null === $row && '' !== $wpdb->last_error ) {
			if ( self::recover_tables() ) {
				return self::wait_time( $bucket, $maximum );
			}
			return -1;
		}
		if ( ! $row || (int) $row->expires_at <= $now || (int) $row->hits < $maximum ) {
			return 0;
		}
		return max( 1, (int) $row->expires_at - $now );
	}

	/** Reserve a slot atomically. Returns 0 on success, >0 wait time when limited, or -1 on DB error. */
	public static function reserve( string $bucket, int $maximum, int $duration ): int {
		global $wpdb;
		self::ensure_tables();
		$table = self::table( 'limits' );
		$key = self::digest( 'rate', $bucket );
		$now = time();
		$expires = $now + $duration;

		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO $table (limit_key, expires_at, hits) VALUES (%s, %d, 1)",
			$key, $expires
		) );
		if ( false === $inserted ) {
			if ( self::recover_tables() ) {
				return self::reserve( $bucket, $maximum, $duration );
			}
			return -1;
		}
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
		if ( false === $updated ) {
			if ( self::recover_tables() ) {
				return self::reserve( $bucket, $maximum, $duration );
			}
			return -1;
		}
		if ( 1 === $updated ) {
			return 0;
		}
		$until = $wpdb->get_var( $wpdb->prepare( "SELECT expires_at FROM $table WHERE limit_key = %s", $key ) );
		if ( null === $until && '' !== $wpdb->last_error ) {
			if ( self::recover_tables() ) {
				return self::reserve( $bucket, $maximum, $duration );
			}
			return -1;
		}
		return $until ? max( 1, (int) $until - $now ) : 60;
	}

	/** Release one reserved slot (e.g. when a later bucket or upstream gateway fails). */
	public static function release( string $bucket ): void {
		global $wpdb;
		$table = self::table( 'limits' );
		$key = self::digest( 'rate', $bucket );
		$wpdb->query( $wpdb->prepare(
			"UPDATE $table SET hits = hits - 1 WHERE limit_key = %s AND hits > 0",
			$key
		) );
	}

	public static function create( string $scope, string $code ): string {
		global $wpdb;
		self::ensure_tables();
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
		if ( 1 !== $inserted && ( false === $inserted || '' !== $wpdb->last_error ) && self::recover_tables() ) {
			return self::create( $scope, $code );
		}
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
