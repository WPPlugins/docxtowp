<?php
/**
 * Handles capability and role checks for DocxToPost.
 *
 * @package DocxToPost
 */

defined( 'ABSPATH' ) || exit;

class DTPost_Permissions {

	/**
	 * Checks if the current user is allowed to use the plugin.
	 */
	public function current_user_can_use(): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$allowed_roles = (array) get_option( 'dtpost_allowed_roles', array( 'administrator', 'editor' ) );
		$user          = wp_get_current_user();

		foreach ( $user->roles as $role ) {
			if ( in_array( $role, $allowed_roles, true ) ) {
				return current_user_can( 'upload_files' );
			}
		}

		return false;
	}

	/**
	 * Returns all registered WordPress roles as an array.
	 *
	 * @return array<string, string> role_slug => display_name
	 */
	public function get_all_roles(): array {
		global $wp_roles;
		$roles  = array();
		foreach ( $wp_roles->roles as $slug => $data ) {
			$roles[ $slug ] = translate_user_role( $data['name'] );
		}
		return $roles;
	}
}

