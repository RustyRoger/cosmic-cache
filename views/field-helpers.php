<?php
/**
 * Field helpers shared by settings views.
 *
 * Every control gets a unique id, a programmatic label in the row header and
 * an aria-describedby link to its help text so screen readers announce the
 * short label first and the description on demand (UI-H1).
 *
 * @package cosmic-cache
 */

if ( ! function_exists( 'cosmic_field_checkbox' ) ) :

	/**
	 * Stable id for a settings control derived from its option key.
	 *
	 * @param string $key
	 * @return string
	 */
	function cosmic_field_id( string $key ): string {
		return 'cosmic-cache-' . str_replace( '_', '-', $key );
	}

	/**
	 * Render the label cell of a settings row.
	 *
	 * @param string $key
	 * @param string $label
	 * @return string
	 */
	function cosmic_field_th( string $key, string $label ): string {
		$id = cosmic_field_id( $key );
		return '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">'
			. esc_html( $label ) . '</label></th><td>';
	}

	/**
	 * Render the description paragraph linked via aria-describedby.
	 *
	 * @param string $key
	 * @param string $description
	 * @return string Empty when no description is given.
	 */
	function cosmic_field_description( string $key, string $description ): string {
		if ( '' === $description ) {
			return '';
		}
		$id = cosmic_field_id( $key ) . '-description';
		return '<p class="description" id="' . esc_attr( $id ) . '">'
			. esc_html( $description ) . '</p>';
	}

	/**
	 * aria-describedby attribute pointing at the description paragraph.
	 *
	 * @param string $key
	 * @param string $description
	 * @return string
	 */
	function cosmic_field_describedby( string $key, string $description ): string {
		if ( '' === $description ) {
			return '';
		}
		return ' aria-describedby="' . esc_attr( cosmic_field_id( $key ) . '-description' ) . '"';
	}

	/**
	 * Open a native fieldset + legend wrapping a group of related rows,
	 * followed by its own table (UI-L4).
	 *
	 * @param string $legend Already-localized group label.
	 * @return void
	 */
	function cosmic_field_group_start( string $legend ): void {
		echo '<fieldset class="cosmic-field-group"><legend class="cosmic-field-group-legend">'
			. esc_html( $legend ) . '</legend><table class="form-table" role="presentation">';
	}

	/**
	 * Close the fieldset opened by cosmic_field_group_start().
	 *
	 * @return void
	 */
	function cosmic_field_group_end(): void {
		echo '</table></fieldset>';
	}

	/**
	 * @param string $key
	 * @param string $label
	 * @param string $description
	 * @param array<string,mixed> $settings
	 * @return void
	 */
	function cosmic_field_checkbox( string $key, string $label, string $description, array $settings ): void {
		$id      = cosmic_field_id( $key );
		$checked = ! empty( $settings[ $key ] ) ? 'checked="checked"' : '';
		echo cosmic_field_th( $key, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '<input type="hidden" name="cosmic_cache_settings[' . esc_attr( $key ) . ']" value="0" />';
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="cosmic_cache_settings[' . esc_attr( $key ) . ']" value="1" ' . $checked
			. cosmic_field_describedby( $key, $description ) . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		if ( '' !== $description ) {
			echo '<p class="description" id="' . esc_attr( $id . '-description' ) . '">'
				. esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * @param string $key
	 * @param string $label
	 * @param string $description
	 * @param string $type
	 * @param array<string,mixed> $settings
	 * @param array<string,string> $attrs Extra input attributes (e.g. min, max, step).
	 * @return void
	 */
	function cosmic_field_text( string $key, string $label, string $description, array $settings, string $type = 'text', array $attrs = array() ): void {
		$id    = cosmic_field_id( $key );
		$value = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
		$extra = '';
		foreach ( $attrs as $name => $attr_value ) {
			$extra .= ' ' . esc_attr( $name ) . '="' . esc_attr( (string) $attr_value ) . '"';
		}
		echo cosmic_field_th( $key, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="cosmic_cache_settings[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" class="regular-text"'
			. cosmic_field_describedby( $key, $description ) . $extra . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo cosmic_field_description( $key, $description ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '</td></tr>';
	}

	/**
	 * Read-only password status. Secrets are never stored in settings/config.php
	 * and no fake password input is rendered: the UI states whether the
	 * wp-config.php constant/environment variable is configured (UI-L2).
	 *
	 * @param string $key
	 * @param string $label
	 * @param string $description
	 * @param bool   $configured
	 * @return void
	 */
	function cosmic_field_password( string $key, string $label, string $description, bool $configured ): void {
		$constant = 'COSMIC_CACHE_REDIS_PASSWORD';
		if ( $configured ) {
			$status = sprintf(
				/* translators: %s: configuration constant name. */
				__( 'Configured — the password is read from %s in wp-config.php or the environment and is never displayed.', 'cosmic-cache' ),
				$constant
			);
		} else {
			$status = sprintf(
				/* translators: %s: configuration constant name. */
				__( 'Not configured — define %s in wp-config.php or the environment to authenticate Redis.', 'cosmic-cache' ),
				$constant
			);
		}
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		echo '<p class="cosmic-secret-status" id="' . esc_attr( cosmic_field_id( $key ) . '-status' ) . '">'
			. esc_html( $status ) . '</p>';
		if ( '' !== $description ) {
			echo '<p class="description" id="' . esc_attr( cosmic_field_id( $key ) . '-description' ) . '">'
				. esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

/**
	 * List field stored as an array (comma-separated input).
	 *
	 * @param string $key
	 * @param string $label
	 * @param string $description
	 * @param array<string,mixed> $settings
	 * @return void
	 */
	function cosmic_field_list( string $key, string $label, string $description, array $settings ): void {
		$id    = cosmic_field_id( $key );
		$value = isset( $settings[ $key ] ) && is_array( $settings[ $key ] ) ? implode( ', ', $settings[ $key ] ) : '';
		echo cosmic_field_th( $key, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="cosmic_cache_settings[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" class="regular-text"'
			. cosmic_field_describedby( $key, $description ) . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo cosmic_field_description( $key, $description ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '</td></tr>';
	}

	/**
	 * Textarea field stored as an array (one item per line).
	 *
	 * @param string $key
	 * @param string $label
	 * @param string $description
	 * @param array<string,mixed> $settings
	 * @return void
	 */
	function cosmic_field_textarea_list( string $key, string $label, string $description, array $settings ): void {
		$id    = cosmic_field_id( $key );
		$value = isset( $settings[ $key ] ) && is_array( $settings[ $key ] ) ? implode( "\n", $settings[ $key ] ) : '';
		echo cosmic_field_th( $key, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '<textarea id="' . esc_attr( $id ) . '" name="cosmic_cache_settings[' . esc_attr( $key ) . ']" rows="5" class="large-text"'
			. cosmic_field_describedby( $key, $description ) . '>' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo cosmic_field_description( $key, $description ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '</td></tr>';
	}

	/**
	 * Textarea field stored as a plain string (e.g. pasted critical CSS).
	 *
	 * @param string $key
	 * @param string $label
	 * @param string $description
	 * @param array<string,mixed> $settings
	 * @return void
	 */
	function cosmic_field_textarea( string $key, string $label, string $description, array $settings ): void {
		$id    = cosmic_field_id( $key );
		$value = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
		echo cosmic_field_th( $key, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '<textarea id="' . esc_attr( $id ) . '" name="cosmic_cache_settings[' . esc_attr( $key ) . ']" rows="8" class="large-text code"'
			. cosmic_field_describedby( $key, $description ) . '>' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo cosmic_field_description( $key, $description ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '</td></tr>';
	}

	/**
	 * Select field.
	 *
	 * @param string $key
	 * @param string $label
	 * @param string $description
	 * @param array<string,string> $options
	 * @param array<string,mixed> $settings
	 * @return void
	 */
	function cosmic_field_select( string $key, string $label, string $description, array $options, array $settings ): void {
		$id      = cosmic_field_id( $key );
		$current = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
		echo cosmic_field_th( $key, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '<select id="' . esc_attr( $id ) . '" name="cosmic_cache_settings[' . esc_attr( $key ) . ']"'
			. cosmic_field_describedby( $key, $description ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		foreach ( $options as $value => $text ) {
			$selected = ( $current === $value ) ? 'selected="selected"' : '';
			echo '<option value="' . esc_attr( $value ) . '" ' . $selected . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select>';
		echo cosmic_field_description( $key, $description ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
		echo '</td></tr>';
	}

endif;
