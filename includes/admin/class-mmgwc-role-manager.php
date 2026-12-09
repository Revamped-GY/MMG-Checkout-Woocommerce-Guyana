<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Role_Manager {
	private const CAP = 'mmgwc_manage_roles';

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_post_mmgwc_save_role_access', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Render a matrix of MMG Checkout parts against user roles.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		MMGWC_Features::ensure_admin_caps();
		$roles_obj = wp_roles();
		$roles = ( $roles_obj && isset( $roles_obj->roles ) ) ? (array) $roles_obj->roles : array();

		$registry = MMGWC_Features::registry();
		// Features we want to expose in the access UI.
		$feature_slugs = array();
		foreach ( $registry as $slug => $def ) {
			if ( in_array( $slug, array( 'gateway' ), true ) ) {
				continue;
			}
			$feature_slugs[] = $slug;
		}

		$can_grant_restricted = current_user_can( 'manage_options' );
		$role_rows = array();
		foreach ( $roles as $role_key => $role_def ) {
			$role = get_role( (string) $role_key );
			if ( $role ) {
				$role_rows[ (string) $role_key ] = array(
					'name' => translate_user_role( (string) ( $role_def['name'] ?? $role_key ) ),
					'role' => $role,
				);
			}
		}

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Staff access', array(
			'lead' => 'Choose which staff roles can open each part of MMG Checkout. Customers and checkout are not affected.',
		) );

		if ( isset( $_GET['updated'] ) && $_GET['updated'] === '1' ) {
			echo '<div class="notice notice-success"><p>Staff access saved.</p></div>';
		}

		$action = admin_url( 'admin-post.php' );
		echo '<form method="post" action="' . esc_url( $action ) . '">';
		echo '<input type="hidden" name="action" value="mmgwc_save_role_access">';
		wp_nonce_field( 'mmgwc_save_role_access', 'mmgwc_nonce' );

		echo '<section class="mmgwc-card is-flush">';
		echo '<div class="mmgwc-card-head is-padded"><div><h2>Access by role</h2><p>Administrators always have full access. Parts marked with a lock can only be given by an administrator' . ( $can_grant_restricted ? '.' : ', so you cannot change them here.' ) . ' A dash means only administrators can use that part. A role that can open any part also sees the MMG Checkout menu.</p><p class="mmgwc-matrix-hint">Swipe the table sideways to see every role.</p></div></div>';
		echo '<div class="mmgwc-table-scroll"><table class="mmgwc-table mmgwc-matrix"><thead><tr><th scope="col">Part</th>';
		foreach ( $role_rows as $role_key => $row ) {
			echo '<th scope="col">' . esc_html( $row['name'] ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		// Menu row.
		echo '<tr><th scope="row"><strong>MMG Checkout menu</strong><span class="mmgwc-sub">Shows the menu even without any part below.</span></th>';
		foreach ( $role_rows as $role_key => $row ) {
			$field = 'roles[' . $role_key . '][menu]';
			if ( $role_key === 'administrator' ) {
				echo '<td>' . self::locked_cell( 'MMG Checkout menu for ' . $row['name'] ) . '<input type="hidden" name="' . esc_attr( $field ) . '" value="1"></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in locked_cell.
			} else {
				echo '<td>' . self::checkbox_cell( $field, $row['role']->has_cap( MMGWC_Features::CAP_MENU ), false, 'MMG Checkout menu for ' . $row['name'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in checkbox_cell.
			}
		}
		echo '</tr>';

		foreach ( $feature_slugs as $slug ) {
			$def = $registry[ $slug ] ?? array();
			$cap = MMGWC_Features::cap_for( $slug );
			$label = (string) ( $def['label'] ?? $slug );
			$restricted = MMGWC_Features::is_restricted_cap( $cap );

			echo '<tr><th scope="row"><strong>' . esc_html( $label );
			if ( $restricted ) {
				echo ' <span class="dashicons dashicons-lock mmgwc-lock" aria-hidden="true"></span><span class="screen-reader-text">(administrators only can give this)</span>';
			}
			echo '</strong><span class="mmgwc-sub">' . esc_html( (string) ( $def['desc'] ?? '' ) ) . '</span></th>';

			foreach ( $role_rows as $role_key => $row ) {
				$field = 'roles[' . $role_key . '][caps][' . $cap . ']';
				$name = $label . ' for ' . $row['name'];
				if ( $role_key === 'administrator' ) {
					echo '<td>' . self::locked_cell( $name ) . '<input type="hidden" name="' . esc_attr( $field ) . '" value="1"></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in locked_cell.
				} elseif ( MMGWC_Features::is_admin_only_cap( $cap ) ) {
					echo '<td>' . self::admin_only_cell( $name ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in admin_only_cell.
				} else {
					// Only an administrator changes restricted access. The save handler checks it too.
					echo '<td>' . self::checkbox_cell( $field, $row['role']->has_cap( $cap ), $restricted && ! $can_grant_restricted, $name ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in checkbox_cell.
				}
			}
			echo '</tr>';
		}

		echo '</tbody></table></div></section>';
		echo '<div class="mmgwc-form-actions"><button type="submit" class="button button-primary">Save staff access</button></div>';
		echo '</form>';
		echo '</div>';
	}

	private static function checkbox_cell( string $field, bool $checked, bool $disabled, string $name ): string {
		return '<label><input type="checkbox" name="' . esc_attr( $field ) . '" value="1"' . checked( $checked, true, false ) . ( $disabled ? ' disabled' : '' ) . '><span class="screen-reader-text">' . esc_html( $name ) . '</span></label>';
	}

	private static function locked_cell( string $name ): string {
		return '<span class="dashicons dashicons-yes mmgwc-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $name ) . ': always on</span>';
	}

	private static function admin_only_cell( string $name ): string {
		return '<span class="dashicons dashicons-minus mmgwc-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $name ) . ': administrators only</span>';
	}

	public static function handle_save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mmg-checkout-woocommerce' ) );
		}
		// Only administrators can grant the more powerful caps (importer, logs, feature/role managers).
		$can_grant_restricted = current_user_can( 'manage_options' );
		check_admin_referer( 'mmgwc_save_role_access', 'mmgwc_nonce' );

		$roles_in = isset( $_POST['roles'] ) ? (array) wp_unslash( $_POST['roles'] ) : array();
		$all_caps = MMGWC_Features::all_caps();
		$roles_obj = wp_roles();
		$roles = ( $roles_obj && isset( $roles_obj->roles ) ) ? (array) $roles_obj->roles : array();

		foreach ( $roles as $role_key => $role_def ) {
			$role_key = (string) $role_key;
			if ( $role_key === 'administrator' ) {
				continue; // Always keep admin intact.
			}
			$role = get_role( $role_key );
			if ( ! $role ) {
				continue;
			}

			$posted = isset( $roles_in[ $role_key ] ) ? (array) $roles_in[ $role_key ] : array();
			$posted_caps = isset( $posted['caps'] ) ? (array) $posted['caps'] : array();
			$posted_menu = ! empty( $posted['menu'] );

			// Apply caps.
			$has_any_feature_cap = false;
			foreach ( $all_caps as $cap ) {
				$cap = (string) $cap;
				if ( $cap === 'manage_options' ) {
					continue;
				}
				if ( $cap === MMGWC_Features::CAP_MENU ) {
					continue;
				}
				$want = ! empty( $posted_caps[ $cap ] ) && ! MMGWC_Features::is_admin_only_cap( $cap );

				// Privilege-escalation guard: restricted caps require manage_options.
				// Without it, existing access stays exactly as an administrator set it.
				if ( MMGWC_Features::is_restricted_cap( $cap ) && ! $can_grant_restricted ) {
					$want = $role->has_cap( $cap );
				}

				if ( $want ) {
					$has_any_feature_cap = true;
					if ( ! $role->has_cap( $cap ) ) {
						$role->add_cap( $cap );
					}
				} else {
					if ( $role->has_cap( $cap ) ) {
						$role->remove_cap( $cap );
					}
				}
			}

			// Menu cap: auto enable if any feature cap is selected.
			$want_menu = $posted_menu || $has_any_feature_cap;
			if ( $want_menu ) {
				if ( ! $role->has_cap( MMGWC_Features::CAP_MENU ) ) {
					$role->add_cap( MMGWC_Features::CAP_MENU );
				}
			} else {
				if ( $role->has_cap( MMGWC_Features::CAP_MENU ) ) {
					$role->remove_cap( MMGWC_Features::CAP_MENU );
				}
			}
		}

		// Always re-ensure admin has everything.
		MMGWC_Features::ensure_admin_caps();

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-roles&updated=1' ) );
		exit;
	}
}
