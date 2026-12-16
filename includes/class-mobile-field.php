<?php

namespace ElinWeb\GF_Kavenegar;

defined( 'ABSPATH' ) || exit;

final class Mobile_Field extends \GF_Field {
	public $type = Plugin::FIELD_TYPE;
	public $isRequired = true;
	public $duplicatable = false;
	public $elingfkButtonColor = 'default';
	public $elingfkPhoneSource = '';
	public $elingfkNameSource = '';

	public function get_form_editor_field_title() {
		return 'کد تأیید کاوه‌نگار';
	}

	public function get_form_editor_button() {
		return array( 'group' => 'advanced_fields', 'text' => $this->get_form_editor_field_title() );
	}

	public function get_form_editor_field_settings() {
		return array( 'label_setting', 'description_setting', 'admin_label_setting', 'css_class_setting', 'elingfk_button_color_setting', 'elingfk_sources_setting' );
	}

	public static function editor_defaults(): void {
		?>
		case 'elingfk_mobile':
			field.label = 'کد تأیید کاوه‌نگار';
			field.elingfkPhoneSource = 'auto';
			field.elingfkNameSource = 'auto';
			break;
		<?php
	}

	public static function editor_sources_setting( $position ): void {
		if ( 25 !== (int) $position ) {
			return;
		}
		?>
		<li class="elingfk_sources_setting field_setting">
			<label for="elingfk-phone-source" class="section_label">فیلد شماره تماس</label>
			<select id="elingfk-phone-source"></select>
			<label for="elingfk-name-source" class="section_label">فیلد نام و نام خانوادگی</label>
			<select id="elingfk-name-source"></select>
			<p class="description">فیلدهای نام و شماره تماس را از همین مرحلهٔ فرم انتخاب کنید.</p>
		</li>
		<?php
	}

	public static function editor_color_setting( $position ): void {
		if ( 50 !== (int) $position ) {
			return;
		}
		?>
		<li class="elingfk_button_color_setting field_setting">
			<label for="elingfk-button-color" class="section_label">رنگ دکمه در مرحلهٔ پیامکی</label>
			<input id="elingfk-button-color" type="color" value="#204ce5" aria-describedby="elingfk-button-color-help">
			<button id="elingfk-reset-button-color" type="button" class="button">رنگ قالب</button>
			<p id="elingfk-button-color-help" class="description">رنگ دکمهٔ اصلی فرم تا زمان تأیید شماره.</p>
		</li>
		<?php
	}

	public function get_form_editor_inline_script_on_page_render() {
		return <<<'JS'
		gform.addFilter('gform_form_editor_can_field_be_added', function (allowed, type) {
			if (type === 'elingfk_mobile' && GetFieldsByType(['elingfk_mobile']).length) {
				window.alert('در هر فرم فقط یک فیلد تأیید موبایل کاوه‌نگار اضافه کنید.');
				return false;
			}
			return allowed;
		});
		jQuery(document).on('gform_load_field_settings.elingfk', function (event, field, form) {
			if (field.type === 'elingfk_mobile') {
				const color = field.elingfkButtonColor;
				jQuery('#elingfk-button-color').val(/^#[0-9a-f]{6}$/i.test(color) ? color : '#204ce5');
				const label = (field.label || '').replace(/[\s\u200c\u200e\u200f]+/g, '')
					.replace(/أ/g, 'ا').replace(/[يئ]/g, 'ی').replace(/ك/g, 'ک');
				const codeLabel = /^کدتایید(?:پیامکی|کاوهنگار)?$/.test(label);
				const page = Number(field.pageNumber) || 1;
				const options = (types) => form.fields.filter(candidate =>
					types.includes(candidate.type) && (Number(candidate.pageNumber) || 1) === page &&
					(!candidate.visibility || candidate.visibility === 'visible')
				);
				const populate = (id, fields, value, legacy) => {
					const select = document.getElementById(id);
					select.replaceChildren(new Option('تشخیص خودکار', 'auto'));
					if (legacy) {
						select.add(new Option('ورودی داخل فیلد افزونه (نسخهٔ قبلی)', 'internal'));
					}
					fields.forEach(candidate => select.add(new Option(candidate.label || '#' + candidate.id, candidate.id)));
					if (![...select.options].some(option => option.value === String(value))) {
						select.add(new Option('فیلد انتخاب‌شده در این مرحله در دسترس نیست', value));
					}
					select.value = value;
				};
				const phone = field.elingfkPhoneSource || (codeLabel || field.elingfkNameSource ? 'auto' : 'internal');
				populate('elingfk-phone-source', options(['phone', 'text']), phone, true);
				populate('elingfk-name-source', options(['name', 'text']), field.elingfkNameSource || 'auto', false);
				jQuery('#elingfk-name-source').prop('disabled', phone === 'internal');
			}
		});
		jQuery(function ($) {
			const picker = $('#elingfk-button-color');
			picker.on('change.elingfk', function () {
				SetFieldProperty('elingfkButtonColor', this.value);
			});
			$('#elingfk-reset-button-color').on('click.elingfk', function (event) {
				event.preventDefault();
				picker.val('#204ce5');
				SetFieldProperty('elingfkButtonColor', 'default');
			});
			$('#elingfk-phone-source').on('change.elingfk', function () {
				SetFieldProperty('elingfkPhoneSource', this.value);
				$('#elingfk-name-source').prop('disabled', this.value === 'internal');
			});
			$('#elingfk-name-source').on('change.elingfk', function () {
				SetFieldProperty('elingfkNameSource', this.value);
			});
		});
		JS;
	}

	private static function label_key( $label ): string {
		$label = strtr( (string) $label, array( 'ك' => 'ک', 'ي' => 'ی', 'أ' => 'ا', 'ئ' => 'ی' ) );
		return (string) preg_replace( '/[\s\x{200c}\x{200e}\x{200f}]+/u', '', $label );
	}

	public function links_existing_fields(): bool {
		return 'internal' !== $this->elingfkPhoneSource && (
			! empty( $this->elingfkPhoneSource ) || ! empty( $this->elingfkNameSource ) ||
			in_array( self::label_key( $this->label ), array( 'کدتایید', 'کدتاییدپیامکی', 'کدتاییدکاوهنگار' ), true )
		);
	}

	private function source_field( array $form, $selection, string $type, array $aliases ) {
		$candidates = array();
		$page = max( 1, (int) $this->pageNumber );
		$selected_id = is_scalar( $selection ) ? (int) $selection : 0;
		foreach ( $form['fields'] ?? array() as $field ) {
			if ( ! in_array( $field->type, array( $type, 'text' ), true ) || max( 1, (int) $field->pageNumber ) !== $page ||
				! in_array( $field->visibility, array( null, '', 'visible' ), true ) ) {
				continue;
			}
			if ( $selected_id ) {
				if ( $selected_id === (int) $field->id ) {
					return $field;
				}
			} elseif ( $type === $field->type || in_array( self::label_key( $field->label ), $aliases, true ) ) {
				$candidates[] = $field;
			}
		}
		return 1 === count( $candidates ) ? $candidates[0] : null;
	}

	public function source_fields( array $form ): array {
		$phone = $this->source_field( $form, $this->elingfkPhoneSource, 'phone', array( 'شمارهتماس', 'شمارههمراه', 'شمارهموبایل', 'تلفنهمراه', 'موبایل' ) );
		$name = $this->source_field( $form, $this->elingfkNameSource, 'name', array( 'نامونامخانوادگی', 'نامکامل', 'ناموفامیل' ) );
		if ( ! $phone || ! $name || (int) $phone->id === (int) $name->id ) {
			return array();
		}
		return array( 'phone' => $phone, 'name' => $name );
	}

	public function sources( array $form ): array {
		$resolved = $this->source_fields( $form );
		if ( ! $resolved ) {
			return array();
		}
		$phone = $resolved['phone'];
		$name = $resolved['name'];
		$name_inputs = array( 'input_' . $name->id );
		if ( 'name' === $name->type && 'simple' !== $name->nameFormat ) {
			$name_inputs = array();
			foreach ( (array) $name->get_entry_inputs() as $input ) {
				if ( empty( $input['isHidden'] ) && preg_match( '/\.(?:3|6)\z/', (string) $input['id'] ) ) {
					$name_inputs[] = 'input_' . str_replace( '.', '_', (string) $input['id'] );
				}
			}
		}
		return $name_inputs ? array( 'phone' => 'input_' . $phone->id, 'name' => $name_inputs ) : array();
	}

	public function submitted_phone( array $form ): string {
		if ( ! $this->links_existing_fields() ) {
			return Plugin::phone( Plugin::post( 'input_' . $this->id ) );
		}
		$sources = $this->sources( $form );
		if ( ! $sources ) {
			return '';
		}
		foreach ( $sources['name'] as $name_input ) {
			if ( '' === trim( Plugin::post( $name_input ) ) ) {
				return '';
			}
		}
		return Plugin::phone( Plugin::post( $sources['phone'] ) );
	}

	public function is_value_submission_empty( $form_id ) {
		return ! $this->links_existing_fields() && parent::is_value_submission_empty( $form_id );
	}

	public function get_field_content( $value, $force_frontend_label, $form ) {
		if ( ! $this->links_existing_fields() || $this->is_form_editor() || $this->is_entry_detail() ) {
			return parent::get_field_content( $value, $force_frontend_label, $form );
		}
		if ( ! $this->failed_validation || empty( $this->validation_message ) ) {
			return '{FIELD}';
		}
		return '{FIELD}' . sprintf(
			'<div id="validation_message_%d_%d" class="gfield_description validation_message gfield_validation_message">%s</div>',
			(int) $form['id'], (int) $this->id, esc_html( $this->validation_message )
		);
	}

	private function button_style(): string {
		$color = is_string( $this->elingfkButtonColor ) ? sanitize_hex_color( $this->elingfkButtonColor ) : '';
		if ( ! $color || strlen( $color ) !== 7 ) {
			return '';
		}
		$channels = array_map( static function ( $channel ): float {
			$value = $channel / 255;
			return $value <= 0.04045 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
		}, sscanf( $color, '#%2x%2x%2x' ) );
		$luminance = $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722;
		$text = $luminance >= 0.179 ? '#000000' : '#ffffff';
		return '--elingfk-button-background:' . $color . ';--elingfk-button-text:' . $text;
	}

	public function get_field_input( $form, $value = '', $entry = null ) {
		$form_id = (int) $form['id'];
		$field_id = (int) $this->id;
		$input_id = "input_{$form_id}_{$field_id}";
		$value = is_string( $value ) ? $value : '';

		if ( $this->is_entry_detail() ) {
			return sprintf(
				'<bdi dir="ltr">%s</bdi><input type="hidden" name="input_%d" value="%s">',
				esc_html( $value ), $field_id, esc_attr( $value )
			);
		}
		if ( $this->is_form_editor() ) {
			if ( $this->links_existing_fields() ) {
				$note = $this->sources( $form )
					? ''
					: '<p class="description">برای فعال‌شدن، فیلدهای نام و شماره تماس را در تنظیمات همین فیلد مشخص کنید.</p>';
				return '<div class="ginput_container"><input type="text" inputmode="numeric" placeholder="کد شش‌رقمی پیامک" disabled>' . $note . '</div>';
			}
			return '<div class="ginput_container"><input type="tel" placeholder="09123456789" dir="ltr" disabled></div>';
		}
		$linked = $this->links_existing_fields();
		$sources = $linked ? $this->sources( $form ) : array();
		if ( $linked && ! $sources ) {
			return '';
		}
		$verified = (string) $form_id === Plugin::post( 'gform_submit', 32 ) && Plugin::verified( $form, $this );
		$instance = isset( $form['page_instance'] ) ? (int) $form['page_instance'] : 0;
		$suffix = $instance > 0 ? '_' . $instance : '';
		$status_id = $input_id . '_otp_status' . $suffix;
		$code_id = $input_id . '_otp_code' . $suffix;
		$description_id = empty( $this->description ) ? '' : " gfield_description_{$form_id}_{$field_id}";
		$validation_id = $this->failed_validation ? " validation_message_{$form_id}_{$field_id}" : '';
		$button_style = $this->button_style();
		ob_start();
		?>
		<div class="ginput_container elingfk<?php echo $button_style ? ' elingfk--custom-color' : ''; ?>" dir="rtl"
			<?php if ( $linked ) : ?>
				<?php echo $verified ? '' : 'hidden '; ?>data-phone-input="<?php echo esc_attr( $sources['phone'] ); ?>"
				data-name-inputs="<?php echo esc_attr( implode( ',', $sources['name'] ) ); ?>"
			<?php endif; ?>
			<?php if ( $button_style ) : ?>
				style="<?php echo esc_attr( $button_style ); ?>"
			<?php endif; ?>
			data-elingfk-form="<?php echo esc_attr( $form_id ); ?>"
			data-field="<?php echo esc_attr( $field_id ); ?>"
			data-status-id="<?php echo esc_attr( $status_id ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( Plugin::nonce_action( $form_id, $field_id ) ) ); ?>"
			data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-verified="<?php echo $verified ? '1' : '0'; ?>">
			<?php if ( ! $linked ) : ?>
				<div class="elingfk__row">
					<input type="tel" dir="ltr" inputmode="tel" autocomplete="tel" id="<?php echo esc_attr( $input_id ); ?>"
						name="input_<?php echo esc_attr( $field_id ); ?>" value="<?php echo esc_attr( $value ); ?>" maxlength="24"
						aria-required="true" aria-invalid="<?php echo $this->failed_validation ? 'true' : 'false'; ?>"
						aria-describedby="<?php echo esc_attr( $status_id . $description_id . $validation_id ); ?>">
				</div>
			<?php endif; ?>
			<template class="elingfk__code-template">
				<div class="elingfk__code">
					<label for="<?php echo esc_attr( $code_id ); ?>">کد شش‌رقمی پیامک</label>
					<div class="elingfk__row">
						<input type="text" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="6"
							id="<?php echo esc_attr( $code_id ); ?>" aria-describedby="<?php echo esc_attr( $status_id ); ?>">
					</div>
				</div>
			</template>
			<div id="<?php echo esc_attr( $status_id ); ?>" class="elingfk__status<?php echo $verified ? ' elingfk__status--visible' : ''; ?>" role="status" aria-live="polite" tabindex="-1"><?php echo $verified ? 'شماره موبایل تأیید شد.' : ''; ?></div>
			<noscript>برای دریافت و تأیید کد پیامکی، جاوااسکریپت مرورگر را فعال کنید.</noscript>
		</div>
		<?php
		return ob_get_clean();
	}

	public function get_value_save_entry( $value, $form, $input_name, $lead_id, $lead ) {
		if ( $this->links_existing_fields() && ! $this->is_entry_detail() ) {
			return '';
		}
		return Plugin::canonical_value( (int) $form['id'], (int) $this->id, $value );
	}
}
