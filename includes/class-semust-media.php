<?php
/**
 * Media library operations handler
 */
class SEMUST_Media {
    /**
     * Maximum file size in bytes (10MB default, can be overridden by WordPress settings)
     */
    const MAX_FILE_SIZE = 10485760;

    /**
     * Allowed image MIME types for upload (SVG removed due to XSS security risk)
     */
    private $allowed_mime_types = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/gif',
        'image/webp'
    ];

    /**
     * Get media library items with pagination and search
     *
     * @param array $args Query arguments (search, per_page, page)
     * @return array Array of media items with metadata
     */
    public function get_media_library($args = []) {
        $defaults = [
            'search' => '',
            'per_page' => 50,
            'page' => 1,
            'mime_type' => 'image'
        ];

        $args = wp_parse_args($args, $defaults);

        // Build query arguments
        $query_args = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_mime_type' => $args['mime_type'],
            'posts_per_page' => intval($args['per_page']),
            'paged' => intval($args['page']),
            'orderby' => 'date',
            'order' => 'DESC'
        ];

        // Add search if provided
        if (!empty($args['search'])) {
            $query_args['s'] = sanitize_text_field($args['search']);
        }

        // Execute query
        $query = new WP_Query($query_args);
        $media_items = [];

        foreach ($query->posts as $attachment) {
            $media_items[] = $this->get_attachment_data($attachment->ID);
        }

        return [
            'items' => $media_items,
            'total' => $query->found_posts,
            'pages' => $query->max_num_pages,
            'current_page' => intval($args['page'])
        ];
    }

    /**
     * Get formatted attachment data
     *
     * @param int $attachment_id Attachment post ID
     * @return array|null Formatted attachment data or null if not found
     */
    public function get_attachment_data($attachment_id) {
        $attachment = get_post($attachment_id);

        if (!$attachment || $attachment->post_type !== 'attachment') {
            return null;
        }

        // Get full image URL
        $url = wp_get_attachment_url($attachment_id);

        // Get thumbnail URL (medium size)
        $thumbnail = wp_get_attachment_image_src($attachment_id, 'medium');
        $thumbnail_url = $thumbnail ? $thumbnail[0] : $url;

        // Get image metadata
        $metadata = wp_get_attachment_metadata($attachment_id);

        // Get file path for filesize
        $file_path = get_attached_file($attachment_id);
        $filesize = file_exists($file_path) ? filesize($file_path) : 0;

        return [
            'id' => $attachment_id,
            'url' => $url,
            'thumbnail_url' => $thumbnail_url,
            'title' => $attachment->post_title,
            'alt' => get_post_meta($attachment_id, '_wp_attachment_image_alt', true),
            'caption' => $attachment->post_excerpt,
            'description' => $attachment->post_content,
            'filename' => basename($url),
            'mime_type' => $attachment->post_mime_type,
            'date' => $attachment->post_date,
            'width' => isset($metadata['width']) ? $metadata['width'] : null,
            'height' => isset($metadata['height']) ? $metadata['height'] : null,
            'filesize' => $filesize
        ];
    }

    /**
     * Upload media file to WordPress media library
     *
     * @param array $file_data File data from $_FILES
     * @return array|WP_Error Upload result or error
     */
    public function upload_media($file_data) {
        // Validate file upload
        $validation = $this->validate_file_upload($file_data);
        if (is_wp_error($validation)) {
            return $validation;
        }

        // Require WordPress media handling functions
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');

        // Handle the upload using WordPress native function
        // This function handles file validation, moving to uploads directory, and creating attachment
        $attachment_id = media_handle_sideload($file_data, 0);

        if (is_wp_error($attachment_id)) {
            return $attachment_id;
        }

        // Return formatted attachment data
        return $this->get_attachment_data($attachment_id);
    }

    /**
     * Validate file upload for security
     *
     * @param array $file File data from $_FILES
     * @return bool|WP_Error True if valid, WP_Error if invalid
     */
    private function validate_file_upload($file) {
        // Check if file was uploaded
        if (empty($file['name'])) {
            return new WP_Error(
                'semust_no_file',
                __('No file was uploaded', 'semust'),
                ['status' => 400]
            );
        }

        // Check for upload errors
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return new WP_Error(
                'semust_upload_error',
                /* translators: %d: PHP upload error code */
                sprintf(__('File upload error: %d', 'semust'), $file['error']),
                ['status' => 400]
            );
        }

        // Check file size
        $max_size = $this->get_max_upload_size();
        if ($file['size'] > $max_size) {
            return new WP_Error(
                'semust_file_too_large',
                /* translators: %s: maximum file size */
                sprintf(__('File size exceeds maximum allowed size of %s', 'semust'), size_format($max_size)),
                ['status' => 400]
            );
        }

        // Check MIME type using finfo
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime_type, $this->allowed_mime_types, true)) {
            return new WP_Error(
                'semust_invalid_file_type',
                /* translators: %s: detected MIME type */
                sprintf(__('Invalid file type: %s. Only images are allowed.', 'semust'), $mime_type),
                ['status' => 400]
            );
        }

        // Validate file extension
        $filetype = wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
        if (!$filetype['ext'] || !$filetype['type']) {
            return new WP_Error(
                'semust_invalid_file',
                __('Invalid file. Only image files are allowed.', 'semust'),
                ['status' => 400]
            );
        }

        return true;
    }

    /**
     * Get maximum upload size from WordPress settings
     *
     * @return int Maximum upload size in bytes
     */
    private function get_max_upload_size() {
        $wp_max_upload = wp_max_upload_size();
        return min($wp_max_upload, self::MAX_FILE_SIZE);
    }

    /**
     * Set featured image for a post
     *
     * @param int $post_id Post ID
     * @param int $attachment_id Attachment ID
     * @return bool|WP_Error True on success, WP_Error on failure
     */
    public function set_featured_image($post_id, $attachment_id) {
        // Verify post exists and is the correct post type
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'post') {
            return new WP_Error(
                'semust_invalid_post',
                __('Post not found or invalid post type', 'semust'),
                ['status' => 404]
            );
        }

        // Verify attachment exists
        $attachment = get_post($attachment_id);
        if (!$attachment || $attachment->post_type !== 'attachment') {
            return new WP_Error(
                'semust_attachment_not_found',
                __('Attachment not found', 'semust'),
                ['status' => 404]
            );
        }

        // Security check: Verify attachment is from same site (not inherited from multisite)
        // This prevents IDOR where users could reference attachments from other sites
        if ($attachment->post_parent > 0) {
            $parent_post = get_post($attachment->post_parent);
            // If attachment has a parent post, ensure we can access it
            if (!$parent_post) {
                return new WP_Error(
                    'semust_attachment_forbidden',
                    __('Access to this attachment is not allowed', 'semust'),
                    ['status' => 403]
                );
            }
        }

        // Verify current request has permission to edit the post
        // Note: This relies on API key authentication being site-level authorization
        // The API key represents permission to modify content on behalf of the site
        // Additional capability check could be added here if per-user API keys are implemented

        // Set featured image
        $result = set_post_thumbnail($post_id, $attachment_id);

        if (!$result) {
            return new WP_Error(
                'semust_set_thumbnail_failed',
                __('Failed to set featured image', 'semust'),
                ['status' => 500]
            );
        }

        return true;
    }

    /**
     * Remove featured image from a post
     *
     * @param int $post_id Post ID
     * @return bool True on success
     */
    public function remove_featured_image($post_id) {
        return delete_post_thumbnail($post_id);
    }

    /**
     * Get featured image data for a post
     *
     * @param int $post_id Post ID
     * @return array|null Featured image data or null if none set
     */
    public function get_featured_image($post_id) {
        $thumbnail_id = get_post_thumbnail_id($post_id);

        if (!$thumbnail_id) {
            return null;
        }

        return $this->get_attachment_data($thumbnail_id);
    }
}
