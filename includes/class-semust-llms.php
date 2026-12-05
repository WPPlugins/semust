<?php
/**
 * llms.txt Generator
 *
 * /llms.txt     — Homepage summary: crawl homepage, extract description + links
 * /llms-full.txt — Full site index: DB query + crawl for all URLs with title + description
 */
class SEMUST_Llms {

    private $defaults = [
        'llms_enabled'            => false,
        'llms_post_types'         => ['post', 'page'],
        'llms_exclude_categories' => [],
        'llms_exclude_tags'       => [],
        'llms_max_entries'        => 500,
        'llms_schedule'           => 3,
    ];

    public function __construct() {
        add_action('template_redirect', [$this, 'serve_llms_txt']);
        add_action('semust_llms_scheduled_regenerate', [$this, 'cron_regenerate']);
        add_filter('cron_schedules', [$this, 'add_cron_schedule']);

        add_action('wp_ajax_semust_llms_discover', [$this, 'ajax_discover']);
        add_action('wp_ajax_semust_llms_process_batch', [$this, 'ajax_process_batch']);
        add_action('wp_ajax_semust_llms_finalize', [$this, 'ajax_finalize']);
        add_action('wp_ajax_semust_llms_cancel', [$this, 'ajax_cancel']);
        add_action('wp_ajax_semust_llms_status', [$this, 'ajax_status']);
    }

    // =========================================================================
    // Settings
    // =========================================================================

    public function is_enabled() {
        return !empty($this->get_settings()['llms_enabled']);
    }

    public function get_settings() {
        return wp_parse_args(get_option('semust_settings', []), $this->defaults);
    }

    private function get_cron_interval() {
        $days = absint($this->get_settings()['llms_schedule']);
        if (!in_array($days, [1, 3, 7], true)) $days = 3;
        return $days * DAY_IN_SECONDS;
    }

    public function add_cron_schedule($schedules) {
        $interval = $this->get_cron_interval();
        $schedules['semust_llms_interval'] = [
            'interval' => $interval,
            'display'  => sprintf('Every %d day(s) (SEMUST llms.txt)', $interval / DAY_IN_SECONDS),
        ];
        return $schedules;
    }

    // =========================================================================
    // File serving
    // =========================================================================

    public function serve_llms_txt() {
        if (!isset($_SERVER['REQUEST_URI'])) return;

        $raw_path = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']));
        $request_path = trim(wp_parse_url($raw_path, PHP_URL_PATH), '/');

        // Subdirectory install fix
        $home_path = trim(wp_parse_url(home_url(), PHP_URL_PATH) ?: '', '/');
        if (!empty($home_path) && strpos($request_path, $home_path . '/') === 0) {
            $request_path = substr($request_path, strlen($home_path) + 1);
        }

        if ($request_path !== 'llms.txt' && $request_path !== 'llms-full.txt') return;
        if (file_exists(ABSPATH . $request_path)) return;
        if (!$this->is_enabled()) { status_header(404); exit; }

        $is_full = ($request_path === 'llms-full.txt');
        $option_key = $is_full ? 'semust_llms_full_content' : 'semust_llms_content';
        $content = get_option($option_key, '');

        if (empty($content)) {
            // Saving a post clears the file; until 1.9 it then answered 404 until the next scheduled
            // run, up to 7 days later. The same when Sera has just switched it on.
            $content = $this->quick_llms_txt();
            update_option($option_key, $content, false);
            if (!wp_next_scheduled('semust_llms_scheduled_regenerate')) {
                wp_schedule_event(time() + 60, 'semust_llms_interval', 'semust_llms_scheduled_regenerate');
            }
        }

        // ETag / 304
        $etag = '"' . md5($content) . '"';
        $if_none_match = isset($_SERVER['HTTP_IF_NONE_MATCH'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_IF_NONE_MATCH'])) : '';
        if ($if_none_match === $etag) { status_header(304); exit; }

        // WordPress found no post for this address and has set 404 by now. Until 1.9 the file went out
        // with it, so a reader that looks at the status (most do) saw no llms.txt at all.
        status_header(200);
        $max_age = min($this->get_cron_interval(), 86400);
        $last_generated = get_option('semust_llms_last_generated', '');

        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        header('Cache-Control: public, max-age=' . $max_age);
        header('ETag: ' . $etag);
        if ($last_generated) {
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', strtotime($last_generated)) . ' GMT');
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo $content;
        exit;
    }

    // =========================================================================
    // Homepage crawl — for /llms.txt
    // =========================================================================

    /**
     * Crawl the homepage and extract description + all internal links
     */
    public function crawl_homepage() {
        $home_url = home_url('/');
        $response = wp_remote_get($home_url, ['timeout' => 15, 'sslverify' => false]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return [
                'description' => get_bloginfo('description'),
                'links'       => $this->get_fallback_homepage_links(),
                'fallback'    => true,
            ];
        }

        $html = wp_remote_retrieve_body($response);
        $base_domain = wp_parse_url($home_url, PHP_URL_HOST);

        // Extract meta description
        $description = '';
        if (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']*)["\'][^>]*>/si', $html, $m)) {
            $description = trim($m[1]);
        }
        if (empty($description) && preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]+name=["\']description["\'][^>]*>/si', $html, $m)) {
            $description = trim($m[1]);
        }
        if (empty($description)) {
            // Fallback: first <p> with meaningful text
            if (preg_match('/<p[^>]*>(.{20,}?)<\/p>/si', $html, $m)) {
                $description = wp_strip_all_tags(trim($m[1]));
                if (mb_strlen($description) > 300) {
                    $description = mb_substr($description, 0, 300) . '...';
                }
            }
        }
        if (empty($description)) {
            $description = get_bloginfo('description');
        }

        // Extract all internal links
        $links = [];
        $seen = [$home_url => true];

        if (preg_match_all('/<a[^>]+href=["\']([^"\'#]*)["\'][^>]*>(.*?)<\/a>/si', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $href = trim($match[1]);
                $anchor = trim(wp_strip_all_tags($match[2]));

                if (empty($href) || empty($anchor)) continue;
                if (mb_strlen($anchor) < 2 || mb_strlen($anchor) > 200) continue;

                // Skip special protocols
                if (preg_match('/^(tel:|mailto:|javascript:|#|\/cdn-cgi\/)/i', $href)) continue;

                // Resolve relative URLs
                $abs_url = $this->resolve_url($href, $home_url);
                if (empty($abs_url)) continue;

                // Strip fragments and query params
                $clean_url = strtok($abs_url, '#');
                $clean_url = strtok($clean_url, '?');

                // Only internal links
                $link_host = wp_parse_url($clean_url, PHP_URL_HOST);
                if ($link_host !== $base_domain) continue;

                if (isset($seen[$clean_url])) continue;
                $seen[$clean_url] = true;

                $links[] = [
                    'url'   => $clean_url,
                    'title' => $anchor,
                ];
            }
        }

        $fallback = false;
        if (empty($links)) {
            $links = $this->get_fallback_homepage_links();
            $fallback = true;
        }

        return ['description' => $description, 'links' => $links, 'fallback' => $fallback];
    }

    /**
     * Fallback: get homepage links from database when HTTP crawl fails or returns no links
     */
    private function get_fallback_homepage_links() {
        $settings = $this->get_settings();
        $post_types = $settings['llms_post_types'];
        $links = [];

        $args = [
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'has_password'   => false,
            'posts_per_page' => 30,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => true,
            'fields'         => 'ids',
        ];

        $exclude_cats = $settings['llms_exclude_categories'];
        if (!empty($exclude_cats)) {
            $args['category__not_in'] = array_map('absint', $exclude_cats);
        }
        $exclude_tags = $settings['llms_exclude_tags'];
        if (!empty($exclude_tags)) {
            $args['tag__not_in'] = array_map('absint', $exclude_tags);
        }

        $query = new \WP_Query($args);
        if (!is_wp_error($query) && isset($query->posts) && is_array($query->posts)) {
            foreach ($query->posts as $post_id) {
                $url = get_permalink($post_id);
                if (!$url) continue;
                $links[] = [
                    'url'   => $url,
                    'title' => get_the_title($post_id),
                ];
            }
        }
        wp_reset_postdata();

        return $links;
    }

    // =========================================================================
    // Full site discovery — DB query + homepage link extraction (NO HTTP crawling)
    // HTTP crawling happens in batch processing step
    // =========================================================================

    /**
     * Discover all URLs: DB query + homepage links (lightweight, no BFS crawling)
     * Crawl entries are marked needs_fetch=true and fetched during batch processing
     */
    public function discover_full_site($homepage_data = null) {
        $settings = $this->get_settings();
        $max_entries = min(absint($settings['llms_max_entries']), 5000);
        $post_types = $settings['llms_post_types'];
        $urls = [];
        $seen_urls = [];

        // Phase 1: Database (fast, no HTTP)
        foreach ($post_types as $post_type) {
            $type_obj = get_post_type_object($post_type);
            if (!$type_obj || !$type_obj->public) continue;

            $type_label = $type_obj->labels->name ?? $type_obj->name ?? 'Other';

            $args = [
                'post_type'      => $post_type,
                'post_status'    => 'publish',
                'has_password'   => false,
                'posts_per_page' => $max_entries,
                'orderby'        => 'modified',
                'order'          => 'DESC',
                'no_found_rows'  => true,
                'fields'         => 'ids',
            ];

            $exclude_cats = $settings['llms_exclude_categories'];
            if (!empty($exclude_cats) && is_object_in_taxonomy($post_type, 'category')) {
                $args['category__not_in'] = array_map('absint', $exclude_cats);
            }
            $exclude_tags = $settings['llms_exclude_tags'];
            if (!empty($exclude_tags) && is_object_in_taxonomy($post_type, 'post_tag')) {
                $args['tag__not_in'] = array_map('absint', $exclude_tags);
            }

            $query = new WP_Query($args);
            if (is_wp_error($query) || !isset($query->posts) || !is_array($query->posts)) continue;

            foreach ($query->posts as $post_id) {
                $url = get_permalink($post_id);
                if (!$url || isset($seen_urls[$url])) continue;
                $seen_urls[$url] = true;
                $urls[] = [
                    'post_id'     => $post_id,
                    'url'         => $url,
                    'title'       => get_the_title($post_id),
                    'type'        => $type_label,
                    'source'      => 'database',
                    'needs_fetch' => false,
                ];
            }
            wp_reset_postdata();
        }

        // Phase 2: Add homepage links not found in DB (marked for HTTP fetch in batch step)
        if ($homepage_data && !empty($homepage_data['links'])) {
            $max_crawl = min(50, $max_entries - count($urls));
            $added = 0;
            foreach ($homepage_data['links'] as $link) {
                if ($added >= $max_crawl) break;
                if (isset($seen_urls[$link['url']])) continue;
                $seen_urls[$link['url']] = true;
                $urls[] = [
                    'post_id'     => 0,
                    'url'         => $link['url'],
                    'title'       => $link['title'],
                    'type'        => 'Crawled',
                    'source'      => 'crawl',
                    'needs_fetch' => true, // Will be fetched via HTTP in batch step
                ];
                $added++;
            }
        }

        return $urls;
    }

    /**
     * Crawl a single page — extract title, description, internal links
     */
    public function crawl_page($url) {
        $response = wp_remote_get($url, ['timeout' => 10, 'sslverify' => false]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $html = wp_remote_retrieve_body($response);
        $base_domain = wp_parse_url(home_url(), PHP_URL_HOST);

        // Extract title
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/si', $html, $m)) {
            $title = trim(wp_strip_all_tags($m[1]));
        }
        if (empty($title)) {
            $path = trim(wp_parse_url($url, PHP_URL_PATH) ?: '', '/');
            $title = ucwords(str_replace(['-', '_', '/'], ' ', basename($path))) ?: $url;
        }

        // Extract description
        $description = '';
        if (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']*)["\'][^>]*>/si', $html, $m)) {
            $description = trim($m[1]);
        }
        if (empty($description) && preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]+name=["\']description["\'][^>]*>/si', $html, $m)) {
            $description = trim($m[1]);
        }
        if (empty($description)) {
            if (preg_match('/<p[^>]*>(.{20,}?)<\/p>/si', $html, $m)) {
                $description = wp_strip_all_tags(trim($m[1]));
                if (mb_strlen($description) > 160) {
                    $description = mb_substr($description, 0, 160) . '...';
                }
            }
        }

        // Extract internal links
        $internal_links = [];
        if (preg_match_all('/<a[^>]+href=["\']([^"\'#]*)["\'][^>]*>/si', $html, $matches)) {
            foreach ($matches[1] as $href) {
                if (preg_match('/^(tel:|mailto:|javascript:|#|\/cdn-cgi\/)/i', $href)) continue;
                $abs = $this->resolve_url(trim($href), $url);
                if (empty($abs)) continue;
                $clean = strtok(strtok($abs, '#'), '?');
                $host = wp_parse_url($clean, PHP_URL_HOST);
                if ($host === $base_domain) {
                    $internal_links[] = $clean;
                }
            }
        }

        return [
            'title'          => $title,
            'description'    => $description,
            'internal_links' => array_unique($internal_links),
        ];
    }

    /**
     * Resolve a relative URL to absolute
     */
    private function resolve_url($href, $base_url) {
        if (empty($href)) return '';
        if (preg_match('/^https?:\/\//i', $href)) return $href;

        $parsed = wp_parse_url($base_url);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) return '';

        $base = $parsed['scheme'] . '://' . $parsed['host'];

        if (strpos($href, '//') === 0) return $parsed['scheme'] . ':' . $href;
        if (strpos($href, '/') === 0) return $base . $href;

        $dir = isset($parsed['path']) ? dirname($parsed['path']) : '/';
        return $base . rtrim($dir, '/') . '/' . ltrim($href, '/');
    }

    // =========================================================================
    // Description extraction (for DB entries)
    // =========================================================================

    public function get_description($entry) {
        // Crawled entries already have description
        if (!empty($entry['description']) && ($entry['source'] ?? '') === 'crawl') {
            return ['description' => $entry['description'], 'desc_source' => 'crawl'];
        }

        $post_id = absint($entry['post_id'] ?? 0);
        if (!$post_id) $post_id = url_to_postid($entry['url'] ?? '');

        if ($post_id) {
            $post = get_post($post_id);
            if (!$post) return ['description' => '', 'desc_source' => 'none'];

            // SEO plugins
            if (class_exists('RankMath')) {
                $desc = get_post_meta($post_id, 'rank_math_description', true);
                if (!empty($desc)) return ['description' => wp_strip_all_tags($desc), 'desc_source' => 'RankMath'];
            }
            if (defined('WPSEO_VERSION')) {
                $desc = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
                if (!empty($desc)) return ['description' => wp_strip_all_tags($desc), 'desc_source' => 'Yoast'];
            }
            if (class_exists('AIOSEO\\Plugin\\AIOSEO')) {
                $desc = get_post_meta($post_id, '_aioseo_description', true);
                if (!empty($desc)) return ['description' => wp_strip_all_tags($desc), 'desc_source' => 'AIOSEO'];
            }
            if (defined('SEOPRESS_VERSION')) {
                $desc = get_post_meta($post_id, '_seopress_titles_desc', true);
                if (!empty($desc)) return ['description' => wp_strip_all_tags($desc), 'desc_source' => 'SEOPress'];
            }
            if (defined('THE_SEO_FRAMEWORK_PRESENT')) {
                $desc = get_post_meta($post_id, '_genesis_description', true);
                if (!empty($desc)) return ['description' => wp_strip_all_tags($desc), 'desc_source' => 'TSF'];
            }
            if (defined('SLIM_SEO_VER')) {
                $slim_data = get_post_meta($post_id, 'slim_seo', true);
                if (is_array($slim_data) && !empty($slim_data['description'])) {
                    return ['description' => wp_strip_all_tags($slim_data['description']), 'desc_source' => 'SlimSEO'];
                }
            }
            if (class_exists('SmartCrawl\\SmartCrawl')) {
                $desc = get_post_meta($post_id, '_wds_metadesc', true);
                if (!empty($desc)) return ['description' => wp_strip_all_tags($desc), 'desc_source' => 'SmartCrawl'];
            }

            if (!empty($post->post_excerpt)) {
                return ['description' => wp_strip_all_tags($post->post_excerpt), 'desc_source' => 'Excerpt'];
            }

            $content = wp_strip_all_tags($post->post_content);
            if (!empty($content)) {
                $desc = mb_substr($content, 0, 160);
                $last_space = mb_strrpos($desc, ' ');
                if (mb_strlen($content) > 160 && $last_space !== false) {
                    $desc = mb_substr($desc, 0, $last_space) . '...';
                }
                return ['description' => $desc, 'desc_source' => 'Content'];
            }
        }

        return ['description' => '', 'desc_source' => 'none'];
    }

    // =========================================================================
    // AJAX Batch Processing
    // =========================================================================

    public function ajax_discover() {
        check_ajax_referer('semust_llms_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);

        if (get_transient('semust_llms_generating')) {
            wp_send_json_error([
                'code'    => 'semust_llms_in_progress',
                'message' => __('An llms.txt generation is already running. It will finish shortly; you can start a new one in a few minutes.', 'semust'),
            ]);
        }
        set_transient('semust_llms_generating', true, 3 * MINUTE_IN_SECONDS);

        try {
            // Step 1: Crawl homepage only (1 HTTP request)
            $homepage = $this->crawl_homepage();
            update_option('semust_llms_homepage_data', $homepage, false);

            // Step 2: DB query + merge homepage links (NO HTTP crawling here)
            $urls = $this->discover_full_site($homepage);
        } catch (\Exception $e) {
            $this->cleanup_working_data();
            wp_send_json_error(['message' => 'Discovery failed: ' . $e->getMessage()]);
        }

        update_option('semust_llms_working_urls', $urls, false);
        delete_option('semust_llms_working_processed');

        $db_count = count(array_filter($urls, function($u) { return ($u['source'] ?? '') === 'database'; }));
        $crawl_count = count($urls) - $db_count;

        $response = [
            'total'      => count($urls),
            'batch_size' => 20, // Smaller batches since crawl entries need HTTP
            'message'    => sprintf('Discovered %d URLs (%d from database, %d to crawl)', count($urls), $db_count, $crawl_count),
        ];

        if (!empty($homepage['fallback'])) {
            $response['warning'] = 'Homepage HTTP crawl failed — using database entries for llms.txt links.';
        }

        wp_send_json_success($response);
    }

    public function ajax_process_batch() {
        check_ajax_referer('semust_llms_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);

        $offset = absint($_POST['offset'] ?? 0);
        $batch_size = min(absint($_POST['batch_size'] ?? 20), 50);

        $urls = get_option('semust_llms_working_urls', null);
        if (!is_array($urls)) {
            $this->cleanup_working_data();
            wp_send_json_error(['message' => 'URL list not found. Please start over.']);
        }

        $total = count($urls);
        $batch = array_slice($urls, $offset, $batch_size);
        $log = [];

        $processed = get_option('semust_llms_working_processed', []);
        if (!is_array($processed)) $processed = [];

        foreach ($batch as $entry) {
            if (!empty($entry['needs_fetch']) && ($entry['source'] ?? '') === 'crawl') {
                // Crawl entry — fetch the page via HTTP to get title + description
                $page_data = $this->crawl_page($entry['url']);
                if ($page_data) {
                    $entry['title'] = $page_data['title'];
                    $entry['description'] = $page_data['description'];
                    $entry['desc_source'] = 'crawl';
                    $entry['status'] = !empty($page_data['description']) ? 'ok' : 'no_description';
                } else {
                    $entry['description'] = '';
                    $entry['desc_source'] = 'none';
                    $entry['status'] = 'no_description';
                }
                $entry['needs_fetch'] = false;
            } else {
                // DB entry — get description from SEO meta/excerpt/content (no HTTP)
                $desc_data = $this->get_description($entry);
                $entry['description'] = $desc_data['description'];
                $entry['desc_source'] = $desc_data['desc_source'];
                $entry['status'] = !empty($desc_data['description']) ? 'ok' : 'no_description';
            }

            $processed[] = $entry;
            $log[] = [
                'url'         => $entry['url'],
                'title'       => $entry['title'] ?? '',
                'description' => mb_substr($entry['description'] ?? '', 0, 80),
                'desc_source' => $entry['desc_source'] ?? 'none',
                'status'      => $entry['status'] ?? 'ok',
            ];
        }

        update_option('semust_llms_working_processed', $processed, false);
        // Refresh lock
        set_transient('semust_llms_generating', true, 3 * MINUTE_IN_SECONDS);

        $new_offset = $offset + $batch_size;
        wp_send_json_success([
            'processed' => count($processed),
            'total'     => $total,
            'offset'    => $new_offset,
            'done'      => $new_offset >= $total,
            'log'       => $log,
        ]);
    }

    public function ajax_finalize() {
        check_ajax_referer('semust_llms_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);

        $processed = get_option('semust_llms_working_processed', []);
        if (!is_array($processed) || empty($processed)) {
            $this->cleanup_working_data();
            wp_send_json_error(['message' => 'No processed data found. Please start over.']);
        }

        $homepage = get_option('semust_llms_homepage_data', []);

        // Build llms.txt (homepage summary)
        $llms_content = $this->build_llms_txt($homepage);
        update_option('semust_llms_content', $llms_content, false);

        // Build llms-full.txt (full site index)
        $full_content = $this->build_llms_full_txt($processed, $homepage['description'] ?? '');
        update_option('semust_llms_full_content', $full_content, false);

        // Save log
        $log_entries = array_map(function($e) {
            return [
                'url' => $e['url'] ?? '', 'title' => $e['title'] ?? '',
                'description' => $e['description'] ?? '', 'desc_source' => $e['desc_source'] ?? 'none',
                'type' => $e['type'] ?? '', 'source' => $e['source'] ?? '', 'status' => $e['status'] ?? 'ok',
            ];
        }, $processed);
        update_option('semust_llms_log', $log_entries, false);

        $generated_at = current_time('mysql');
        update_option('semust_llms_last_generated', $generated_at, false);

        $stats = $this->calculate_stats($processed);
        $this->cleanup_working_data();

        wp_send_json_success([
            'content'      => $llms_content,
            'generated_at' => $generated_at,
            'stats'        => $stats,
        ]);
    }

    /**
     * Cancel generation — clears lock and working data
     */
    public function ajax_cancel() {
        check_ajax_referer('semust_llms_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);
        $this->cleanup_working_data();
        wp_send_json_success(['message' => 'Generation cancelled.']);
    }

    /**
     * Check generation status — for page load
     */
    public function ajax_status() {
        check_ajax_referer('semust_llms_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);
        wp_send_json_success([
            'generating' => (bool) get_transient('semust_llms_generating'),
        ]);
    }

    private function cleanup_working_data() {
        delete_option('semust_llms_working_urls');
        delete_option('semust_llms_working_processed');
        delete_option('semust_llms_homepage_data');
        delete_transient('semust_llms_generating');
    }

    // =========================================================================
    // Content builders
    // =========================================================================

    /**
     * Build /llms.txt — homepage summary with crawled links
     */
    private function build_llms_txt($homepage_data) {
        $site_name = get_bloginfo('name');
        $description = $homepage_data['description'] ?? get_bloginfo('description');
        $links = $homepage_data['links'] ?? [];

        $output = '# ' . esc_html($site_name) . "\n\n";
        if (!empty($description)) {
            $output .= '> ' . esc_html($description) . "\n\n";
        }
        $output .= "---\n\n";

        if (!empty($links)) {
            foreach ($links as $link) {
                $output .= '- [' . esc_html($link['title']) . '](' . esc_url($link['url']) . ")\n";
            }
        }

        return trim($output) . "\n";
    }

    /** From the database alone, in one short request: the site, its pages and its newest posts. */
    public function quick_llms_txt() {
        $entries = [];
        foreach ($this->discover_full_site() as $e) {
            if (count($entries) >= 100) {
                break;
            }
            $robots = SEMUST_Fields::get('robots_index');
            $r = $robots && $robots->supported() ? $robots->read(['type' => 'post', 'id' => (int) $e['post_id']], []) : null;
            if (is_array($r) && $r['value'] === 'noindex') {
                continue; // a page closed to search engines isn't offered to AI ones
            }
            $d = $this->get_description($e);
            $e['description'] = $d['description'];
            $entries[] = $e;
        }
        return $this->build_llms_full_txt($entries);
    }

    /**
     * Build /llms-full.txt — full site index with sections
     */
    private function build_llms_full_txt($entries, $description = '') {
        $site_name = get_bloginfo('name');
        if (empty($description)) $description = get_bloginfo('description');

        $output = '# ' . esc_html($site_name) . "\n\n";
        if (!empty($description)) {
            $output .= '> ' . esc_html($description) . "\n\n";
        }
        $output .= "---\n\n";

        // Group by type
        $grouped = [];
        foreach ($entries as $entry) {
            $type = $entry['type'] ?? 'Other';
            $grouped[$type][] = $entry;
        }

        foreach ($grouped as $type => $type_entries) {
            $output .= '## ' . esc_html($type) . "\n\n";
            foreach ($type_entries as $entry) {
                $line = '- [' . esc_html($entry['title'] ?? '') . '](' . esc_url($entry['url'] ?? '') . ')';
                if (!empty($entry['description'])) {
                    $line .= ': ' . esc_html($entry['description']);
                }
                $output .= $line . "\n";
            }
            $output .= "\n";
        }

        return trim($output) . "\n";
    }

    // =========================================================================
    // Stats
    // =========================================================================

    private function calculate_stats($entries) {
        $stats = [
            'total' => count($entries), 'with_description' => 0,
            'from_seo' => 0, 'from_excerpt' => 0, 'from_content' => 0,
            'from_crawl' => 0, 'no_description' => 0,
            'from_database' => 0, 'from_crawl_source' => 0,
        ];
        foreach ($entries as $entry) {
            $src = $entry['desc_source'] ?? 'none';
            if (in_array($src, ['RankMath', 'Yoast', 'AIOSEO'], true)) { $stats['with_description']++; $stats['from_seo']++; }
            elseif ($src === 'Excerpt') { $stats['with_description']++; $stats['from_excerpt']++; }
            elseif ($src === 'Content') { $stats['with_description']++; $stats['from_content']++; }
            elseif ($src === 'crawl') { $stats['with_description']++; $stats['from_crawl']++; }
            else { $stats['no_description']++; }

            if (($entry['source'] ?? '') === 'crawl') $stats['from_crawl_source']++;
            else $stats['from_database']++;
        }
        return $stats;
    }

    // =========================================================================
    // Cron regeneration
    // =========================================================================

    public function cron_regenerate() {
        if (!$this->is_enabled()) return;
        if (get_transient('semust_llms_generating')) return;
        set_transient('semust_llms_generating', true, 5 * MINUTE_IN_SECONDS);

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        @set_time_limit(300);
        wp_raise_memory_limit('admin');

        try {
            // Homepage llms.txt
            $homepage = $this->crawl_homepage();
            $llms_content = $this->build_llms_txt($homepage);
            update_option('semust_llms_content', $llms_content, false);

            // Full site llms-full.txt (cron can do HTTP crawling since it has long time limit)
            $urls = $this->discover_full_site($homepage);
            $processed = [];

            $chunks = array_chunk($urls, 50);
            foreach ($chunks as $chunk) {
                foreach ($chunk as $entry) {
                    if (!empty($entry['needs_fetch']) && ($entry['source'] ?? '') === 'crawl') {
                        $page = $this->crawl_page($entry['url']);
                        if ($page) {
                            $entry['title'] = $page['title'];
                            $entry['description'] = $page['description'];
                            $entry['desc_source'] = 'crawl';
                        } else {
                            $entry['description'] = '';
                            $entry['desc_source'] = 'none';
                        }
                    } else {
                        $desc = $this->get_description($entry);
                        $entry['description'] = $desc['description'];
                        $entry['desc_source'] = $desc['desc_source'];
                    }
                    $entry['status'] = !empty($entry['description']) ? 'ok' : 'no_description';
                    $entry['needs_fetch'] = false;
                    $processed[] = $entry;
                }
                wp_cache_flush();
            }

            $full_content = $this->build_llms_full_txt($processed, $homepage['description'] ?? '');
            update_option('semust_llms_full_content', $full_content, false);

            $log = array_map(function($e) {
                return [
                    'url' => $e['url'] ?? '', 'title' => $e['title'] ?? '',
                    'description' => $e['description'] ?? '', 'desc_source' => $e['desc_source'] ?? 'none',
                    'type' => $e['type'] ?? '', 'source' => $e['source'] ?? '', 'status' => $e['status'] ?? 'ok',
                ];
            }, $processed);
            update_option('semust_llms_log', $log, false);
            update_option('semust_llms_last_generated', current_time('mysql'), false);

            update_option('semust_llms_cron_status', [
                'status' => 'success', 'message' => sprintf('Generated %d URLs', count($processed)),
                'time' => current_time('mysql'),
            ], false);

        } catch (\Exception $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('SEMUST llms.txt cron error: ' . $e->getMessage());
            update_option('semust_llms_cron_status', [
                'status' => 'error', 'message' => $e->getMessage(), 'time' => current_time('mysql'),
            ], false);
        }

        delete_transient('semust_llms_generating');
    }

    // =========================================================================
    // Cache invalidation
    // =========================================================================

    public function invalidate_cache() {
        delete_option('semust_llms_content');
        delete_option('semust_llms_full_content');
    }
}
