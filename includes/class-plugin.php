<?php

namespace ElinWeb\GF_Kavenegar;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public const FIELD_TYPE = 'elingfk_mobile';
	public const PROOF_NAME = 'elingfk_mobile_proof';
	private const HANDLE = 'elin-gf-kavenegar';
	private const VERSION = '1.0.10';
	private const MIN_GF = '2.9';
	private const VERIFY_FIRST = 'پیش از ثبت فرم، شماره موبایل خود را با کد پیامکی تأیید کنید.';
	private static array $accepted = array();

	public static function register(): void {
		if ( ! self::has_gravity_forms() ) {
			return;
		}
		require_once __DIR__ . '/class-mobile-field.php';
		\GF_Fields::register( new Mobile_Field() );

		add_action( 'gform_editor_js_set_default_values', array( Mobile_Field::class, 'editor_defaults' ) );
		add_action( 'gform_field_standard_settings', array( Mobile_Field::class, 'editor_sources_setting' ) );
		add_action( 'gform_field_appearance_settings', array( Mobile_Field::class, 'editor_color_setting' ) );
		add_action( 'gform_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'gform_print_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'gform_form_tag', array( self::class, 'carry_proof' ), 10, 2 );
		add_filter( 'gform_validation', array( self::class, 'validate' ), 20 );
		add_action( 'gform_pre_submission', array( self::class, 'consume' ), PHP_INT_MAX );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'rocket_rucss_external_exclusions' ) );
		add_filter( 'rocket_rucss_safelist', array( self::class, 'rocket_rucss_safelist' ) );
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'rocket_delay_js_exclusions' ) );
		add_action( 'wp_ajax_elingfk_send', array( self::class, 'send' ) );
		add_action( 'wp_ajax_nopriv_elingfk_send', array( self::class, 'send' ) );
		add_action( 'wp_ajax_elingfk_verify', array( self::class, 'verify' ) );
		add_action( 'wp_ajax_nopriv_elingfk_verify', array( self::class, 'verify' ) );
		add_action( 'wp_ajax_elingfk_nonce', array( self::class, 'nonce' ) );
		add_action( 'wp_ajax_nopriv_elingfk_nonce', array( self::class, 'nonce' ) );
	}

	private static function has_gravity_forms(): bool {
		return class_exists( '\GF_Fields' ) && class_exists( '\GFForms' )
			&& version_compare( \GFForms::$version, self::MIN_GF, '>=' );
	}

	public static function dependency_notice(): void {
		if ( current_user_can( 'activate_plugins' ) && ! self::has_gravity_forms() ) {
			echo '<div class="notice notice-warning"><p>افزونهٔ تأیید موبایل کاوه‌نگار به گرویتی‌فرمز نسخهٔ ۲٫۹ یا بالاتر نیاز دارد.</p></div>';
		}
	}

	public static function rocket_rucss_external_exclusions( $exclusions ): array {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		$exclusions[] = self::HANDLE . '-css';
		return array_values( array_unique( $exclusions ) );
	}

	public static function rocket_rucss_safelist( $safelist ): array {
		$safelist = is_array( $safelist ) ? $safelist : array();
		$safelist[] = '(.*)elingfk(.*)';
		return array_values( array_unique( $safelist ) );
	}

	public static function rocket_delay_js_exclusions( $exclusions ): array {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		$exclusions[] = self::HANDLE . '-js';
		return array_values( array_unique( $exclusions ) );
	}

	public static function enqueue( array $form ): void {
		if ( ! self::fields( $form ) ) {
			return;
		}
		$file = defined( __NAMESPACE__ . '\PLUGIN_FILE' ) ? PLUGIN_FILE : dirname( __DIR__ ) . '/elin-gf-kavenegar.php';
		$base = plugin_dir_url( $file );
		wp_enqueue_style( self::HANDLE, $base . 'assets/field.css', array(), self::VERSION );
		$deps = array();
		foreach ( array( 'gform_gravityforms_theme', 'gform_gravityforms_utils', 'gform_gravityforms' ) as $dep ) {
			if ( wp_script_is( $dep, 'registered' ) || wp_script_is( $dep, 'enqueued' ) ) {
				$deps[] = $dep;
				break;
			}
		}
		wp_enqueue_script( self::HANDLE, $base . 'assets/field.js', $deps, self::VERSION, true );
	}

	private static function fields( array $form ): array {
		return array_values( array_filter( $form['fields'] ?? array(), static function ( $field ): bool {
			return ( $field->type ?? '' ) === self::FIELD_TYPE;
		} ) );
	}

	public static function post( string $name, int $max_bytes = 512 ): string {
		$value = $_POST[ $name ] ?? '';
		return is_string( $value ) && strlen( $value ) <= $max_bytes ? wp_unslash( $value ) : '';
	}

	private static function ascii_digits( string $value ): string {
		return strtr( $value, array(
			'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
			'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
			'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
			'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
		) );
	}

	public static function phone( $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 512 ) {
			return '';
		}
		$value = trim( $value );
		if ( '' !== $value && '{' === $value[0] ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				// Gravity Forms 3.2+ formatted phone fields store a JSON object.
				foreach ( array( 'e164', 'formatted', 'national' ) as $part ) {
					if ( isset( $decoded[ $part ] ) && is_string( $decoded[ $part ] ) ) {
						$phone = self::phone( $decoded[ $part ] );
						if ( '' !== $phone ) {
							return $phone;
						}
					}
				}
			}
			return '';
		}
		if ( strlen( $value ) > 64 ) {
			return '';
		}
		$value = preg_replace( '/[\s\x{00A0}\x{200C}\x{200E}\x{200F}\x{202F}()\-]+/u', '', self::ascii_digits( $value ) );
		if ( ! is_string( $value ) || ! preg_match( '/\A(?:0|\+98|0098|98)?(9[0-9]{9})\z/', $value, $match ) ) {
			return '';
		}
		return '0' . $match[1];
	}

	private static function is_hidden( array $form, Mobile_Field $field ): bool {
		if ( ! method_exists( '\GFFormsModel', 'is_field_hidden' ) ) {
			return false;
		}
		if ( \GFFormsModel::is_field_hidden( $form, $field, array() ) ) {
			return true;
		}
		if ( $field->links_existing_fields() ) {
			foreach ( $field->source_fields( $form ) as $source_field ) {
				if ( \GFFormsModel::is_field_hidden( $form, $source_field, array() ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function verified( array $form, Mobile_Field $field ): bool {
		$phone = $field->submitted_phone( $form );
		return '' !== $phone && Store::has_proof(
			Store::scope( (int) $form['id'], (int) $field->id, $phone ), self::post( self::PROOF_NAME )
		);
	}

	public static function carry_proof( string $tag, array $form ): string {
		$fields = self::fields( $form );
		if ( 1 !== count( $fields ) ) {
			return $tag;
		}
		$matches_form = (string) $form['id'] === self::post( 'gform_submit' );
		$token = $matches_form && self::verified( $form, $fields[0] )
			? self::post( self::PROOF_NAME )
			: '';
		return $tag . sprintf( '<input type="hidden" name="%s" value="%s" autocomplete="off">',
			esc_attr( self::PROOF_NAME ), esc_attr( $token )
		);
	}

	public static function validate( array $result ): array {
		$form = $result['form'];
		$fields = self::fields( $form );
		if ( ! $fields || '1' === self::post( 'gform_save', 16 ) ) {
			return $result;
		}
		$form_id = (int) $form['id'];
		$field = $fields[0];
		$page = max( 1, (int) $field->pageNumber );
		$source = \GFFormDisplay::get_source_page( $form_id );
		$target = \GFFormDisplay::get_target_page( $form, $source, \RGForms::post( 'gform_field_values' ) );

		if ( 0 !== $target && ( $target < $source || $source !== $page ) ) {
			return $result;
		}
		if ( 1 === count( $fields ) && ( self::verified( $form, $field ) || self::is_hidden( $form, $field ) ) ) {
			return $result;
		}

		$other_error = ! $result['is_valid'];
		$field->failed_validation = true;
		$field->validation_message = count( $fields ) > 1 || ( $field->links_existing_fields() && ! $field->sources( $form ) )
			? 'تنظیمات تأیید موبایل این فرم کامل نیست. با مدیر سایت تماس بگیرید.'
			: self::VERIFY_FIRST;
		$result['is_valid'] = false;
		// If another field has already failed on an earlier page, keep that page visible.
		$previous_failure = (int) ( $result['failed_validation_page'] ?? 0 );
		$result['failed_validation_page'] = $other_error && $previous_failure > 0 ? min( $previous_failure, $page ) : $page;
		return $result;
	}

	public static function consume( array $form ): void {
		$fields = self::fields( $form );
		if ( ! $fields ) {
			return;
		}
		$form_id = (int) $form['id'];
		$field = $fields[0];
		if ( 1 === count( $fields ) && self::is_hidden( $form, $field ) ) {
			unset( $_POST[ self::PROOF_NAME ] );
			return;
		}
		$field_id = (int) $field->id;
		$phone = $field->submitted_phone( $form );
		if ( 1 !== count( $fields ) || '' === $phone || ! Store::consume(
			Store::scope( $form_id, $field_id, $phone ), self::post( self::PROOF_NAME )
		) ) {
			if ( isset( $_POST['gform_ajax'] ) && method_exists( '\GFFormDisplay', 'get_ajax_postback_html' ) ) {
				echo \GFFormDisplay::get_ajax_postback_html(
					'<div class="gform_validation_errors"><p>' . esc_html( self::VERIFY_FIRST ) . '</p></div>'
				);
				exit;
			}
			if ( wp_doing_ajax() ) {
				wp_send_json_error( array( 'message' => self::VERIFY_FIRST ) );
			}
			wp_die( esc_html( self::VERIFY_FIRST ), '', array( 'response' => 409, 'back_link' => true ) );
		}
		if ( ! $field->links_existing_fields() ) {
			self::$accepted[ $form_id ][ $field_id ] = $phone;
			$_POST[ 'input_' . $field_id ] = $phone;
		}
		unset( $_POST[ self::PROOF_NAME ] );
	}

	public static function canonical_value( int $form_id, int $field_id, $value ): string {
		return self::$accepted[ $form_id ][ $field_id ] ?? self::phone( $value );
	}

	public static function nonce_action( int $form_id, int $field_id ): string {
		return 'elingfk_' . $form_id . '_' . $field_id;
	}

	private static function form_field( int $form_id, int $field_id ): array {
		$form = \GFAPI::get_form( $form_id );
		$fields = $form ? self::fields( $form ) : array();
		if ( 1 !== count( $fields ) || (int) $fields[0]->id !== $field_id
			|| empty( $form['is_active'] ) || ! empty( $form['is_trash'] )
			|| ( \GFCommon::form_requires_login( $form ) && ! is_user_logged_in() )
			|| ( $fields[0]->links_existing_fields() && ! $fields[0]->sources( $form ) ) ) {
			return array();
		}
		return array( $form, $fields[0] );
	}

	/**
	 * Issue a fresh nonce. The form page can be cached, so the nonce rendered
	 * in its HTML may be older than the WordPress nonce lifetime.
	 */
	public static function nonce(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::error( 'درخواست معتبر نیست.', 405 );
		}
		$form_id = (int) self::post( 'form_id' );
		$field_id = (int) self::post( 'field_id' );
		if ( $form_id < 1 || $field_id < 1 || ! self::form_field( $form_id, $field_id ) ) {
			self::error( 'تأیید پیامکی برای این فرم در دسترس نیست.', 403 );
		}
		nocache_headers();
		wp_send_json_success( array(
			'nonce' => wp_create_nonce( self::nonce_action( $form_id, $field_id ) ),
		) );
	}

	private static function ajax_context(): array {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::error( 'درخواست معتبر نیست.', 405 );
		}
		$form_id = (int) self::post( 'form_id' );
		$field_id = (int) self::post( 'field_id' );
		if ( $form_id < 1 || $field_id < 1 || ! wp_verify_nonce(
			self::post( 'nonce' ), self::nonce_action( $form_id, $field_id )
		) ) {
			self::error( 'صفحه را تازه‌سازی کنید و دوباره تلاش کنید.', 403, 0, 'invalid_nonce' );
		}
		if ( ! self::form_field( $form_id, $field_id ) ) {
			self::error( 'تأیید پیامکی برای این فرم در دسترس نیست.', 403 );
		}
		$phone = self::phone( self::post( 'phone' ) );
		if ( '' === $phone ) {
			self::error( 'شماره موبایل ایران را وارد کنید.', 422 );
		}
		return array( $phone, Store::scope( $form_id, $field_id, $phone ) );
	}

	private static function error( string $message, int $status, int $retry = 0, string $code = '' ): void {
		if ( $retry > 0 ) {
			header( 'Retry-After: ' . $retry, true );
		}
		$data = array( 'message' => $message, 'retry' => $retry );
		if ( '' !== $code ) {
			$data['code'] = $code;
		}
		wp_send_json_error( $data, $status );
	}

	private static function client_ip(): string {
		$remote = filter_var( $_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP ) ?: '';
		$ip = $remote;
		$is_private_proxy = '' !== $remote && ! filter_var(
			$remote,
			FILTER_VALIDATE_IP,
			FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
		);
		$trust_proxy = $is_private_proxy || ( defined( 'ELINGFK_TRUST_PROXY_HEADERS' ) && ELINGFK_TRUST_PROXY_HEADERS );

		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && ( $trust_proxy || ! empty( $_SERVER['HTTP_CF_RAY'] ) ) ) {
			$candidate = filter_var( trim( (string) $_SERVER['HTTP_CF_CONNECTING_IP'] ), FILTER_VALIDATE_IP );
			if ( $candidate ) {
				$ip = $candidate;
			}
		} elseif ( ! empty( $_SERVER['HTTP_AR_REAL_IP'] ) && ( $trust_proxy || ! empty( $_SERVER['HTTP_AR_SID'] ) || ! empty( $_SERVER['HTTP_AR_ASNUMBER'] ) ) ) {
			$candidate = filter_var( trim( (string) $_SERVER['HTTP_AR_REAL_IP'] ), FILTER_VALIDATE_IP );
			if ( $candidate ) {
				$ip = $candidate;
			}
		} elseif ( $trust_proxy ) {
			foreach ( array( 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $header ) {
				if ( empty( $_SERVER[ $header ] ) ) {
					continue;
				}
				foreach ( explode( ',', (string) $_SERVER[ $header ] ) as $part ) {
					$candidate = filter_var( trim( $part ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
					if ( $candidate ) {
						$ip = $candidate;
						break 2;
					}
				}
			}
		}

		$filtered = apply_filters( 'elingfk_client_ip', $ip );
		return is_string( $filtered ) && filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : ( $ip ?: '0.0.0.0' );
	}

	public static function send(): void {
		list( $phone, $scope ) = self::ajax_context();
		$credentials = Settings::credentials();
		if ( ! $credentials ) {
			self::error( 'ارسال پیامک فعلاً در دسترس نیست. با مدیر سایت تماس بگیرید.', 200 );
		}
		$address = inet_pton( self::client_ip() );
		$network = bin2hex( is_string( $address ) && strlen( $address ) === 16 ? substr( $address, 0, 8 ) : ( is_string( $address ) ? $address : "\0\0\0\0" ) );
		$buckets = array(
			array( 'resend:' . $phone, 1, MINUTE_IN_SECONDS ),
			array( 'phone:' . $phone, 3, HOUR_IN_SECONDS ),
			array( 'ip:' . $network, 10, HOUR_IN_SECONDS ),
			array( 'site', 100, HOUR_IN_SECONDS ),
		);
		foreach ( $buckets as $bucket ) {
			$wait = Store::wait_time( $bucket[0], $bucket[1] );
			if ( $wait < 0 ) {
				self::error( 'آماده‌سازی کد ممکن نشد. کمی بعد دوباره تلاش کنید.', 200 );
			}
			if ( $wait > 0 ) {
				self::error( 'به محدودیت ارسال پیامک رسیده‌اید. کمی صبر کنید و دوباره تلاش کنید.', 429, $wait );
			}
		}
		$reserved = array();
		foreach ( $buckets as $bucket ) {
			$retry = Store::reserve( ...$bucket );
			if ( $retry < 0 ) {
				foreach ( $reserved as $key ) {
					Store::release( $key );
				}
				self::error( 'آماده‌سازی کد ممکن نشد. کمی بعد دوباره تلاش کنید.', 200 );
			}
			if ( $retry > 0 ) {
				foreach ( $reserved as $key ) {
					Store::release( $key );
				}
				self::error( 'به محدودیت ارسال پیامک رسیده‌اید. کمی صبر کنید و دوباره تلاش کنید.', 429, $retry );
			}
			$reserved[] = $bucket[0];
		}

		$code = (string) random_int( 100000, 999999 );
		$token = Store::create( $scope, $code );
		if ( '' === $token ) {
			foreach ( $reserved as $key ) {
				Store::release( $key );
			}
			self::error( 'آماده‌سازی کد ممکن نشد. کمی بعد دوباره تلاش کنید.', 200 );
		}

		list( $api_key, $template ) = $credentials;
		$response = wp_safe_remote_post(
			'https://api.kavenegar.com/v1/' . rawurlencode( $api_key ) . '/verify/lookup.json',
			array(
				'timeout'             => 12,
				'redirection'         => 0,
				'limit_response_size' => 16384,
				'headers'             => array( 'Accept' => 'application/json' ),
				'body'                => array( 'receptor' => $phone, 'template' => $template, 'token' => $code, 'type' => 'sms' ),
			)
		);
		$payload = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$http_status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$provider_status = (int) ( $payload['return']['status'] ?? 0 );
		if ( 200 !== $http_status || 200 !== $provider_status ) {
			Store::discard( $scope, $token );
			// Release hourly quotas so temporary gateway outages do not lock out visitors; keep resend cooldown.
			foreach ( $reserved as $key ) {
				if ( 0 !== strpos( $key, 'resend:' ) ) {
					Store::release( $key );
				}
			}
			$error_status = $provider_status ?: $http_status;
			$error_message = is_wp_error( $response )
				? $response->get_error_message()
				: ( is_string( $payload['return']['message'] ?? null ) ? $payload['return']['message'] : '' );
			set_transient(
				Settings::SEND_ERROR,
				array(
					'status'  => 200 === $error_status ? 0 : $error_status,
					'message' => sanitize_text_field( substr( $error_message, 0, 200 ) ),
					'time'    => time(),
				),
				DAY_IN_SECONDS
			);
			self::error( 'ارسال کد ممکن نشد. یک دقیقه دیگر دوباره تلاش کنید.', 200, MINUTE_IN_SECONDS );
		}
		delete_transient( Settings::SEND_ERROR );
		Store::discard( $scope, self::post( 'challenge' ) );
		wp_send_json_success( array(
			'challenge' => $token,
			'message'   => 'کد پیامک شد. کد شش‌رقمی را وارد کنید.',
			'retry'     => MINUTE_IN_SECONDS,
		) );
	}

	public static function verify(): void {
		list( , $scope ) = self::ajax_context();
		$token = self::post( 'challenge' );
		$code = trim( self::ascii_digits( self::post( 'code' ) ) );
		if ( ! Store::valid_token( $token ) || ! preg_match( '/\A[0-9]{6}\z/', $code ) ) {
			self::error( 'کد شش‌رقمی پیامک را وارد کنید.', 422 );
		}
		if ( ! Store::confirm( $scope, $token, $code ) ) {
			self::error( 'کد معتبر نیست، منقضی شده یا تعداد تلاش‌ها به سقف رسیده است. در صورت نیاز کد جدید بگیرید.', 422 );
		}
		wp_send_json_success( array( 'message' => 'شماره موبایل تأیید شد.' ) );
	}
}
