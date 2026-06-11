<?php
/**
 * Plugin Name:       DocxToPost – Convert DOCX Files to WP Posts, Pages & Custom Post Types
 * Plugin URI:        https://docxtowp.com
 * Description:       Convert .docx files into WordPress posts with preserved formatting. Upload, preview, and publish — no copy-paste needed.
 * Version:           1.0.0
 * Author:            Nagaraj
 * Author URI:        https://twitter.com/Nagaraj_Dev143
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       docxtowp
 * Domain Path:       /languages
 * Requires PHP:      8.0
 * Requires at least: 6.0
 * Tested up to:      7.0
 */

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

// ── Conflict Check: Ensure only one version of DocxToPost is active ────────────
if (defined('DTPOST_VERSION')) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error is-dismissible"><p><strong>DocxToPost Conflict:</strong> Another version of DocxToPost (likely the Pro version) is already active. Please deactivate it before activating the Free version to avoid conflicts.</p></div>';
		}
	);
	return;
}

define('DTPOST_VERSION', '1.0.0');
define('DTPOST_PLUGIN_FILE', __FILE__);
define('DTPOST_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('DTPOST_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * Get the plugin's temp directory path using wp_upload_dir().
 *
 * @return string Absolute path to the dtpost-temp directory.
 */
function dtpost_get_temp_dir(): string
{
	$upload_dir = wp_upload_dir();
	return trailingslashit($upload_dir['basedir']) . 'dtpost-temp/';
}

/**
 * Get the plugin's temp directory URL using wp_upload_dir().
 *
 * @return string URL to the dtpost-temp directory.
 */
function dtpost_get_temp_url(): string
{
	$upload_dir = wp_upload_dir();
	return trailingslashit($upload_dir['baseurl']) . 'dtpost-temp/';
}

// Autoload Composer dependencies.
if (file_exists(DTPOST_PLUGIN_DIR . 'vendor/autoload.php')) {
	require_once DTPOST_PLUGIN_DIR . 'vendor/autoload.php';
}

// Core includes.
require_once DTPOST_PLUGIN_DIR . 'includes/class-dtpost-permissions.php';
require_once DTPOST_PLUGIN_DIR . 'includes/class-dtpost-image.php';
require_once DTPOST_PLUGIN_DIR . 'includes/class-dtpost-parser.php';
require_once DTPOST_PLUGIN_DIR . 'includes/class-dtpost-publisher.php';

// Activation / deactivation / uninstall.
register_activation_hook(DTPOST_PLUGIN_FILE, 'dtpost_activate');
register_deactivation_hook(DTPOST_PLUGIN_FILE, 'dtpost_deactivate');

/**
 * Plugin activation: create temp dir and default options.
 */
function dtpost_activate(): void
{
	$temp_dir = dtpost_get_temp_dir();

	if (!file_exists($temp_dir)) {
		wp_mkdir_p($temp_dir);
		// Protect the temp directory from direct access.
		file_put_contents($temp_dir . '.htaccess', 'deny from all'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents($temp_dir . 'index.php', '<?php // Silence is golden.'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	$defaults = array(
		'dtpost_default_post_type' => 'post',
		'dtpost_default_category' => 1,
		'dtpost_default_status' => 'draft',
		'dtpost_max_upload_mb' => 10,
		'dtpost_allowed_roles' => array('administrator', 'editor'),
	);

	foreach ($defaults as $key => $value) {
		if (false === get_option($key)) {
			add_option($key, $value);
		}
	}

	flush_rewrite_rules();
}

/**
 * Plugin deactivation: clean up temp files.
 */
function dtpost_deactivate(): void
{
	dtpost_clean_temp_dir();
}

/**
 * Remove all files older than 24 hours from temp dir.
 */
function dtpost_clean_temp_dir(): void
{
	$temp_dir = dtpost_get_temp_dir();
	if (!is_dir($temp_dir)) {
		return;
	}
	$files = glob($temp_dir . '*');
	if (!$files) {
		return;
	}
	$cutoff = time() - DAY_IN_SECONDS;
	foreach ($files as $file) {
		if (is_file($file) && filemtime($file) < $cutoff) {
			wp_delete_file($file);
		}
	}
}

// Bootstrap admin.
add_action('plugins_loaded', 'dtpost_load_textdomain');
add_action('admin_menu', 'dtpost_register_admin_menu');
add_action('admin_enqueue_scripts', 'dtpost_enqueue_admin_assets');

/**
 * Load plugin text domain.
 */
function dtpost_load_textdomain(): void
{
	load_plugin_textdomain('docxtowp', false, dirname(plugin_basename(DTPOST_PLUGIN_FILE)) . '/languages');
}

// AJAX handlers.
add_action('wp_ajax_dtpost_upload_docx', 'dtpost_ajax_upload_docx');
add_action('wp_ajax_dtpost_publish_post', 'dtpost_ajax_publish_post');
add_action('wp_ajax_dtpost_tag_search', 'dtpost_ajax_tag_search');
add_action('wp_ajax_dtpost_clear_temp', 'dtpost_ajax_clear_temp');

// Daily cron to clean temp dir.
add_action('dtpost_cleanup_cron', 'dtpost_clean_temp_dir');
if (!wp_next_scheduled('dtpost_cleanup_cron')) {
	wp_schedule_event(time(), 'daily', 'dtpost_cleanup_cron');
}

/**
 * Register admin menu pages.
 */
function dtpost_register_admin_menu(): void
{
	$permissions = new DTPost_Permissions();
	if (!$permissions->current_user_can_use()) {
		return;
	}

	add_menu_page(
		__('DocxToPost', 'docxtowp'),
		__('DocxToPost', 'docxtowp'),
		'upload_files',
		'docxtowp',
		'dtpost_render_upload_page',
		'dashicons-media-document',
		30
	);

	add_submenu_page(
		'docxtowp',
		__('Upload Document', 'docxtowp'),
		__('Upload Document', 'docxtowp'),
		'upload_files',
		'docxtowp',
		'dtpost_render_upload_page'
	);

	add_submenu_page(
		'docxtowp',
		__('Preview', 'docxtowp'),
		__('Preview', 'docxtowp'),
		'upload_files',
		'dtpost-preview',
		'dtpost_render_preview_page'
	);

	add_submenu_page(
		'docxtowp',
		__('Settings', 'docxtowp'),
		__('Settings', 'docxtowp'),
		'manage_options',
		'dtpost-settings',
		'dtpost_render_settings_page'
	);
}

/**
 * Enqueue admin CSS and JS only on DocxToPost pages.
 */
function dtpost_enqueue_admin_assets(string $hook): void
{
	$page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	// Only load on our plugin pages.
	if ('docxtowp' !== $page && strpos($page, 'dtpost-') !== 0) {
		return;
	}

	wp_enqueue_style(
		'dtpost-admin',
		DTPOST_PLUGIN_URL . 'assets/admin.css',
		array(),
		DTPOST_VERSION
	);

	wp_enqueue_script(
		'dtpost-admin',
		DTPOST_PLUGIN_URL . 'assets/admin-v2.js',
		array(),
		DTPOST_VERSION,
		true
	);

	// Build a list of public post types for the publish UI.
	$post_types_raw = get_post_types(array('public' => true), 'objects');
	$post_types = array();
	foreach ($post_types_raw as $slug => $obj) {
		$post_types[$slug] = $obj->labels->singular_name;
	}

	wp_localize_script(
		'dtpost-admin',
		'DTPOST',
		array(
			'ajax_url' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('dtpost_nonce'),
			'max_mb' => (int) get_option('dtpost_max_upload_mb', 10),
			'post_types' => $post_types,
			'strings' => array(
				'uploading' => __('Uploading…', 'docxtowp'),
				'parsing' => __('Parsing document…', 'docxtowp'),
				'publishing' => __('Publishing…', 'docxtowp'),
				'confirm_publish' => __('Are you sure you want to publish this post?', 'docxtowp'),
				'file_too_large' => __('File exceeds maximum allowed size.', 'docxtowp'),
				'invalid_type' => __('Only .docx files are allowed.', 'docxtowp'),
				'error' => __('An error occurred. Please try again.', 'docxtowp'),
				'btn_publish' => __('Publish', 'docxtowp'),
				'btn_draft' => __('Save as Draft', 'docxtowp'),
			),
		)
	);
}

// Page render callbacks — delegate to admin include files.
/**
 * Render the upload page.
 */
function dtpost_render_upload_page(): void
{
	require DTPOST_PLUGIN_DIR . 'admin/upload-page.php';
}

/**
 * Render the preview page.
 */
function dtpost_render_preview_page(): void
{
	require DTPOST_PLUGIN_DIR . 'admin/preview-page.php';
}

/**
 * Render the settings page.
 */
function dtpost_render_settings_page(): void
{
	require DTPOST_PLUGIN_DIR . 'admin/settings-page.php';
}

// ---------------------------------------------------------------------------
// AJAX handlers
// ---------------------------------------------------------------------------

/**
 * AJAX: upload and parse a .docx file.
 */
function dtpost_ajax_upload_docx(): void
{
	try {
		check_ajax_referer('dtpost_nonce', 'nonce');

		$permissions = new DTPost_Permissions();
		if (!$permissions->current_user_can_use()) {
			wp_send_json_error(array('message' => __('Permission denied.', 'docxtowp')));
		}

		// Validate file was actually uploaded.
		if (empty($_FILES['docx_file']) || !isset($_FILES['docx_file']['tmp_name'])) {
			wp_send_json_error(array('message' => __('No file uploaded.', 'docxtowp')));
		}

		// Sanitize each $_FILES field individually before use.
		$file = array(
			'name'     => sanitize_file_name(wp_unslash($_FILES['docx_file']['name'])),
			'type'     => sanitize_mime_type(wp_unslash($_FILES['docx_file']['type'])),
			'tmp_name' => $_FILES['docx_file']['tmp_name'], // tmp_name is a server-generated path, not user input.
			'error'    => absint($_FILES['docx_file']['error']),
			'size'     => absint($_FILES['docx_file']['size']),
		);

		if (UPLOAD_ERR_OK !== $file['error']) {
			wp_send_json_error(array('message' => __('File upload error.', 'docxtowp')));
		}

		$max_size = (int) get_option('dtpost_max_upload_mb', 10) * 1024 * 1024;

		// Validate size.
		if ($file['size'] > $max_size) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %d: max file size in MB */
						__('File exceeds maximum allowed size (%dMB).', 'docxtowp'),
						$max_size / 1024 / 1024
					),
				)
			);
		}

		// Validate that this is a real uploaded file (prevents path traversal).
		if (!is_uploaded_file($file['tmp_name'])) {
			wp_send_json_error(array('message' => __('Invalid file upload.', 'docxtowp')));
		}

		// Detect MIME type server-side; never trust the browser-supplied type.
		$mime = '';
		if (function_exists('finfo_open') && defined('FILEINFO_MIME_TYPE')) {
			$finfo = finfo_open(FILEINFO_MIME_TYPE);
			if ($finfo) {
				$detected = finfo_file($finfo, $file['tmp_name']);
				$mime     = $detected ? sanitize_mime_type($detected) : '';
				finfo_close($finfo);
			}
		}
		if (empty($mime) && function_exists('mime_content_type')) {
			$detected = mime_content_type($file['tmp_name']);
			$mime     = $detected ? sanitize_mime_type($detected) : '';
		}
		if (empty($mime)) {
			$mime = $file['type'];
		}

		$allowed_mimes = array(
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'application/zip', // Some systems report .docx as zip.
			'application/octet-stream', // Some servers misidentify docx as binary.
		);

		$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
		if ('docx' !== $ext || !in_array($mime, $allowed_mimes, true)) {
			wp_send_json_error(array('message' => __('Invalid file type. Only .docx files are allowed.', 'docxtowp')));
		}

		// Save to temp dir using wp_handle_upload pattern.
		$temp_dir = dtpost_get_temp_dir();
		if (!file_exists($temp_dir)) {
			wp_mkdir_p($temp_dir);
		}

		$uid = wp_generate_uuid4();
		$temp_file = $temp_dir . $uid . '.docx';

		if (!function_exists('wp_handle_upload')) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// Temporarily filter upload dir to point to our temp folder.
		$custom_upload_filter = function ($arr) {
			$arr['path'] = trailingslashit($arr['basedir']) . 'dtpost-temp';
			$arr['url'] = trailingslashit($arr['baseurl']) . 'dtpost-temp';
			$arr['subdir'] = '/dtpost-temp';
			return $arr;
		};
		add_filter('upload_dir', $custom_upload_filter);

		$upload_overrides = array(
			'test_form' => false,
			'mimes' => array('docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
			'unique_filename_callback' => function ($dir, $name, $ext) use ($uid) {
				return $uid . '.docx';
			},
		);

		$movefile = wp_handle_upload($file, $upload_overrides);

		remove_filter('upload_dir', $custom_upload_filter);

		if ($movefile && !isset($movefile['error'])) {
			$temp_file = $movefile['file'];
		} else {
			wp_send_json_error(array('message' => $movefile['error'] ?? __('Failed to handle uploaded file.', 'docxtowp')));
		}

		// Verify the file was written and is readable.
		if (!file_exists($temp_file) || !is_readable($temp_file)) {
			wp_send_json_error(array('message' => __('Failed to verify uploaded file.', 'docxtowp')));
		}

		// Parse document — pass original name so title fallback is clean.
		$original_name = sanitize_file_name($file['name']);
		$parser = new DTPost_Parser();
		$result = $parser->parse($temp_file, $original_name);

		if (is_wp_error($result)) {
			wp_delete_file($temp_file);
			wp_send_json_error(array('message' => $result->get_error_message()));
		}

		// Handle featured image — sanitize each field before passing to the handler.
		$featured_image_id = 0;
		if (
			!empty($_FILES['featured_image'])
			&& isset($_FILES['featured_image']['error'])
			&& UPLOAD_ERR_OK === (int) $_FILES['featured_image']['error']
			&& is_uploaded_file($_FILES['featured_image']['tmp_name'])
		) {
			$featured_image_file = array(
				'name'     => sanitize_file_name(wp_unslash($_FILES['featured_image']['name'])),
				'type'     => sanitize_mime_type(wp_unslash($_FILES['featured_image']['type'])),
				'tmp_name' => $_FILES['featured_image']['tmp_name'],
				'error'    => absint($_FILES['featured_image']['error']),
				'size'     => absint($_FILES['featured_image']['size']),
			);
			$image_handler     = new DTPost_Image();
			$featured_image_id = $image_handler->upload_featured_image($featured_image_file);
		}

		// Store session data.
		$session_key = 'dtpost_session_' . get_current_user_id();
		set_transient(
			$session_key,
			array(
				'uid' => $uid,
				'temp_file' => $temp_file,
				'original_name' => $original_name,
				'title' => $result['title'],
				'content' => $result['content'],
				'featured_image_id' => $featured_image_id,
			),
			2 * HOUR_IN_SECONDS
		);

		wp_send_json_success(
			array(
				'redirect' => admin_url('admin.php?page=dtpost-preview'),
			)
		);
	} catch (\Throwable $e) {
		wp_send_json_error(array('message' => 'PHP Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()));
	}
}

/**
 * AJAX: publish the post.
 */
function dtpost_ajax_publish_post(): void
{
	try {
		check_ajax_referer('dtpost_nonce', 'nonce');

		$permissions = new DTPost_Permissions();
		if (!$permissions->current_user_can_use()) {
			wp_send_json_error(array('message' => __('Permission denied.', 'docxtowp')));
		}

		$session_key = 'dtpost_session_' . get_current_user_id();
		$session = get_transient($session_key);

		if (!$session) {
			wp_send_json_error(array('message' => __('Session expired. Please re-upload your document.', 'docxtowp')));
		}

		// Validate post type — allow any registered public post type.
		$requested_type = sanitize_key($_POST['post_type'] ?? 'post'); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$public_types = array_keys(get_post_types(array('public' => true)));
		$post_type = in_array($requested_type, $public_types, true) ? $requested_type : 'post';

		// Validate status.
		$allowed_statuses = array('publish', 'draft', 'private', 'pending');
		$raw_status = sanitize_key($_POST['post_status'] ?? 'draft'); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$status = in_array($raw_status, $allowed_statuses, true) ? $raw_status : 'draft';

		$raw_author = isset($_POST['post_author']) ? absint($_POST['post_author']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$data = array(
			'post_type' => $post_type,
			'title' => sanitize_text_field(wp_unslash($_POST['post_title'] ?? '')), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'content' => wp_kses_post(wp_unslash($_POST['post_content'] ?? $session['content'])), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'excerpt' => sanitize_textarea_field(wp_unslash($_POST['post_excerpt'] ?? '')), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'category' => array_map('absint', (array) ($_POST['post_category'] ?? array(get_option('default_category', 1)))), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'tags' => sanitize_text_field(wp_unslash($_POST['post_tags'] ?? '')), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'author' => $raw_author > 0 ? $raw_author : get_current_user_id(),
			'status' => $status,
			'slug' => sanitize_title(wp_unslash($_POST['post_slug'] ?? '')), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'featured_image_id' => absint($session['featured_image_id']),
		);

		$publisher = new DTPost_Publisher();
		$post_id = $publisher->publish($data);

		if (is_wp_error($post_id)) {
			wp_send_json_error(array('message' => $post_id->get_error_message()));
		}

		// Clear session.
		delete_transient($session_key);

		wp_send_json_success(
			array(
				'post_id' => $post_id,
				'permalink' => get_permalink($post_id),
				'title' => get_the_title($post_id),
				'redirect' => admin_url('admin.php?page=dtpost-preview&dtpost_success=1&post_id=' . $post_id),
			)
		);
	} catch (\Throwable $e) {
		wp_send_json_error(array('message' => 'PHP Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()));
	}
}

/**
 * AJAX: search existing tags.
 */
function dtpost_ajax_tag_search(): void
{
	check_ajax_referer('dtpost_nonce', 'nonce');

	$search = sanitize_text_field(wp_unslash($_GET['q'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$tags = get_tags(
		array(
			'search' => $search,
			'number' => 20,
			'hide_empty' => false,
		)
	);

	$results = array();
	foreach ((array) $tags as $tag) {
		$results[] = array(
			'id' => $tag->term_id,
			'name' => $tag->name,
		);
	}

	wp_send_json_success($results);
}

/**
 * AJAX: clear temp upload directory.
 */
function dtpost_ajax_clear_temp(): void
{
	check_ajax_referer('dtpost_nonce', 'nonce');

	if (!current_user_can('manage_options')) {
		wp_send_json_error(array('message' => __('Permission denied.', 'docxtowp')));
	}

	$temp_dir = dtpost_get_temp_dir();

	if (!is_dir($temp_dir)) {
		wp_send_json_success(array('cleared' => 0));
	}

	$files = glob($temp_dir . '*') ?: array();
	$cleared = 0;

	foreach ($files as $file) {
		if (is_file($file) && basename($file) !== '.htaccess' && basename($file) !== 'index.php') {
			wp_delete_file($file);
			$cleared++;
		}
	}

	wp_send_json_success(array('cleared' => $cleared));
}
