<?php

namespace ElinWeb\GF_Kavenegar;

defined( 'ABSPATH' ) || exit;

final class Settings {
	public const OPTION = 'elingfk_settings';
	public const SEND_ERROR = 'elingfk_last_send_error';
	private const GROUP = 'elingfk_settings_group';
	private const PAGE = 'elin-gf-kavenegar';

	public static function menu(): void {
		add_options_page(
			'تأیید موبایل کاوه‌نگار', 'تأیید موبایل کاوه‌نگار',
			'manage_options', self::PAGE, array( self::class, 'render' )
		);
	}

	public static function register(): void {
		register_setting( self::GROUP, self::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array( self::class, 'sanitize' ),
			'default'           => array(),
		) );
	}

	public static function template_valid( string $name ): bool {
		return (bool) preg_match( '/\A[a-zA-Z0-9_-]{1,100}\z/', $name );
	}

	private static function key_valid( string $key ): bool {
		return (bool) preg_match( '/\A[a-zA-Z0-9_+=\/-]{16,256}\z/', $key );
	}

	private static function saved(): array {
		return (array) get_option( self::OPTION, array() );
	}

	public static function credentials(): array {
		$settings = self::saved();
		$key = defined( 'ELINGFK_KAVENEGAR_API_KEY' ) ? trim( (string) ELINGFK_KAVENEGAR_API_KEY ) : (string) ( $settings['key'] ?? '' );
		$template = (string) ( $settings['template'] ?? '' );
		return self::key_valid( $key ) && self::template_valid( $template )
			? array( $key, $template )
			: array();
	}

	public static function sanitize( $input ): array {
		$old = self::saved();
		$template = is_string( $input['template'] ?? null ) ? trim( $input['template'] ) : '';
		$key = is_string( $input['key'] ?? null ) ? trim( $input['key'] ) : '';

		if ( '' !== $template && ! self::template_valid( $template ) ) {
			add_settings_error( self::OPTION, 'template', 'نام الگو را با حروف انگلیسی، عدد، خط تیره یا زیرخط و بدون فاصله وارد کنید.' );
			return $old;
		}
		if ( ! defined( 'ELINGFK_KAVENEGAR_API_KEY' ) && '' !== $key && ! self::key_valid( $key ) ) {
			add_settings_error( self::OPTION, 'key', 'قالب کلید API معتبر نیست. کلید را دوباره از پنل کاوه‌نگار کپی کنید.' );
			return $old;
		}
		if ( defined( 'ELINGFK_KAVENEGAR_API_KEY' ) || ! empty( $input['remove_key'] ) ) {
			$key = '';
		} elseif ( '' === $key ) {
			$key = (string) ( $old['key'] ?? '' );
		}
		return array( 'key' => $key, 'template' => $template );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$saved = self::saved();
		?>
		<div class="wrap" dir="rtl">
			<h1>تأیید موبایل کاوه‌نگار</h1>
			<p>در پنل کاوه‌نگار یک الگوی اعتبارسنجی پیامکی با متغیر <code dir="ltr">%token</code> بسازید و نام الگوی تأییدشده را وارد کنید.</p>
			<p>نمونهٔ متن الگو <code>کد تأیید شماره موبایل: <bdi dir="ltr">%token</bdi></code></p>
			<?php settings_errors( self::OPTION ); ?>
			<?php $error = get_transient( self::SEND_ERROR ); ?>
			<?php if ( false !== $error ) : ?>
				<?php
				$error_status = is_array( $error ) ? (int) ( $error['status'] ?? 0 ) : (int) $error;
				$error_message = is_array( $error ) && is_string( $error['message'] ?? null ) ? $error['message'] : '';
				?>
				<div class="notice notice-warning inline"><p><?php
				echo $error_status
					? 'آخرین درخواست ناموفق پیامک، کد پاسخ ' . esc_html( (string) $error_status ) . ' داشت.'
					: 'آخرین درخواست پیامک به کاوه‌نگار پاسخ HTTP قابل خواندن نداشت.';
				if ( '' !== $error_message ) {
					echo ' <code dir="ltr">' . esc_html( $error_message ) . '</code>';
				}
				?></p></div>
			<?php endif; ?>
			<form action="options.php" method="post">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="elingfk-key">کلید API کاوه‌نگار</label></th>
						<td>
							<?php if ( defined( 'ELINGFK_KAVENEGAR_API_KEY' ) ) : ?>
								<p>کلید از تنظیمات سرور خوانده می‌شود.</p>
							<?php else : ?>
								<input id="elingfk-key" type="password" dir="ltr" name="elingfk_settings[key]" class="regular-text" autocomplete="new-password" maxlength="256" aria-describedby="elingfk-key-help">
								<p class="description" id="elingfk-key-help"><?php echo empty( $saved['key'] ) ? 'کلید را از پنل کاوه‌نگار کپی کنید.' : 'کلید ذخیره شده است. برای نگه داشتن آن، این فیلد را خالی بگذارید.'; ?></p>
								<?php if ( ! empty( $saved['key'] ) ) : ?>
									<label><input name="elingfk_settings[remove_key]" type="checkbox" value="1"> حذف کلید ذخیره‌شده</label>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="elingfk-template">نام الگوی اعتبارسنجی</label></th>
						<td><input id="elingfk-template" name="elingfk_settings[template]" type="text" dir="ltr" class="regular-text" value="<?php echo esc_attr( $saved['template'] ?? '' ); ?>" maxlength="100" placeholder="site-verify"></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<p>در ویرایش فرم، از فیلدهای پیشرفته «کد تأیید کاوه‌نگار» را اضافه کنید. فیلدهای نام و شماره را در تنظیمات همان فیلد انتخاب کنید. دکمهٔ اصلی فرم هم کد می‌فرستد و هم پس از تأیید، فرم را ثبت می‌کند.</p>
		</div>
		<?php
	}
}
