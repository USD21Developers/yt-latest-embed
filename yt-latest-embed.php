<?php
/*
Plugin Name: Latest YouTube Video Embedder (RSS Version)
Description: Displays the latest YouTube video from a channel or playlist using public RSS feeds with a public-page fallback—no API key required.
Version: 1.4.1
Author: Jeremy + Echo
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
*/

add_shortcode('latest_youtube_video', 'lyv_display_latest_video');

function lyv_normalize_youtube_id($value) {
    $value = trim((string) $value);

    if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
        return '';
    }

    return $value;
}

function lyv_log_error($message) {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('[Latest YouTube Video Embedder] ' . $message);
    }
}

function lyv_http_get($url, $accept = '*/*') {
    return wp_remote_get($url, [
        'timeout'     => 10,
        'redirection' => 3,
        'user-agent'  => 'Mozilla/5.0 (compatible; LatestYouTubeVideoEmbedder/1.4.1; +' . home_url('/') . ')',
        'headers'     => [
            'Accept'          => $accept,
            'Accept-Language' => 'en-US,en;q=0.9',
        ],
    ]);
}

function lyv_get_video_id_from_feed($rss_url) {
    $response = lyv_http_get(
        $rss_url,
        'application/atom+xml, application/xml, text/xml;q=0.9, */*;q=0.8'
    );

    if (is_wp_error($response)) {
        lyv_log_error('RSS request failed: ' . $response->get_error_message());
        return new WP_Error('lyv_rss_request_failed', 'Could not retrieve video.');
    }

    $status_code = wp_remote_retrieve_response_code($response);
    if ($status_code < 200 || $status_code >= 300) {
        lyv_log_error('RSS request returned HTTP ' . $status_code . '.');
        return new WP_Error('lyv_rss_http_error', 'Could not retrieve video.');
    }

    $body = wp_remote_retrieve_body($response);
    if (trim($body) === '') {
        lyv_log_error('RSS request returned an empty response body.');
        return new WP_Error('lyv_rss_empty_body', 'Could not retrieve video.');
    }

    if (!function_exists('simplexml_load_string')) {
        lyv_log_error('The PHP SimpleXML extension is not available.');
        return new WP_Error('lyv_simplexml_missing', 'Could not retrieve video.');
    }

    $previous = libxml_use_internal_errors(true);
    $rss = simplexml_load_string($body);
    $xml_errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if (!$rss) {
        if (!empty($xml_errors)) {
            lyv_log_error('Could not parse RSS XML: ' . trim($xml_errors[0]->message));
        } else {
            lyv_log_error('Could not parse RSS XML.');
        }
        return new WP_Error('lyv_rss_parse_error', 'Could not retrieve video.');
    }

    $atom = $rss->children('http://www.w3.org/2005/Atom');
    if (empty($atom->entry[0])) {
        lyv_log_error('RSS feed did not contain any video entries.');
        return new WP_Error('lyv_rss_no_entries', 'No video found in feed.');
    }

    $entry = $atom->entry[0];
    $video_id = '';

    $yt_namespace = $entry->children('http://www.youtube.com/xml/schemas/2015');
    if (isset($yt_namespace->videoId)) {
        $video_id = lyv_normalize_youtube_id((string) $yt_namespace->videoId);
    }

    if ($video_id === '' && isset($entry->id)) {
        $yt_id_string = (string) $entry->id;
        if (preg_match('#video:([A-Za-z0-9_-]+)$#', $yt_id_string, $matches)) {
            $video_id = lyv_normalize_youtube_id($matches[1]);
        }
    }

    if ($video_id === '') {
        lyv_log_error('RSS feed entry did not contain a valid YouTube video ID.');
        return new WP_Error('lyv_rss_no_video_id', 'No video found in feed.');
    }

    return $video_id;
}

function lyv_get_video_id_from_public_page($source, $source_id) {
    if ($source === 'channel') {
        $page_url = 'https://www.youtube.com/channel/' . rawurlencode($source_id) . '/videos';
    } elseif ($source === 'playlist') {
        $page_url = add_query_arg('list', $source_id, 'https://www.youtube.com/playlist');
    } else {
        return new WP_Error('lyv_html_invalid_source', 'Could not retrieve video.');
    }

    $response = lyv_http_get(
        $page_url,
        'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'
    );

    if (is_wp_error($response)) {
        lyv_log_error('Public page request failed: ' . $response->get_error_message());
        return new WP_Error('lyv_html_request_failed', 'Could not retrieve video.');
    }

    $status_code = wp_remote_retrieve_response_code($response);
    if ($status_code < 200 || $status_code >= 300) {
        lyv_log_error('Public page request returned HTTP ' . $status_code . '.');
        return new WP_Error('lyv_html_http_error', 'Could not retrieve video.');
    }

    $body = wp_remote_retrieve_body($response);
    if (trim($body) === '') {
        lyv_log_error('Public page request returned an empty response body.');
        return new WP_Error('lyv_html_empty_body', 'Could not retrieve video.');
    }

    // Current YouTube channel/playlist pages expose playable items through
    // watchEndpoint.videoId even when legacy *VideoRenderer names are absent.
    // Collect these navigation targets in document order, de-duplicate them,
    // and use the first valid video on the requested /videos or playlist page.
    if (preg_match_all(
        '/"watchEndpoint"\s*:\s*\{\s*"videoId"\s*:\s*"([A-Za-z0-9_-]{11})"/',
        $body,
        $matches
    )) {
        $seen = [];

        foreach ($matches[1] as $candidate) {
            $video_id = lyv_normalize_youtube_id($candidate);

            if ($video_id === '' || isset($seen[$video_id])) {
                continue;
            }

            $seen[$video_id] = true;
            lyv_log_error('RSS unavailable; public YouTube page watchEndpoint fallback succeeded.');
            return $video_id;
        }
    }

    // Backward-compatible fallbacks for older YouTube page structures.
    $patterns = [
        '/"videoRenderer"\s*:\s*\{[^{}]{0,2000}?"videoId"\s*:\s*"([A-Za-z0-9_-]{11})"/s',
        '/"gridVideoRenderer"\s*:\s*\{[^{}]{0,2000}?"videoId"\s*:\s*"([A-Za-z0-9_-]{11})"/s',
        '/"playlistVideoRenderer"\s*:\s*\{[^{}]{0,2000}?"videoId"\s*:\s*"([A-Za-z0-9_-]{11})"/s',
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $body, $matches)) {
            $video_id = lyv_normalize_youtube_id($matches[1]);
            if ($video_id !== '') {
                lyv_log_error('RSS unavailable; legacy public YouTube page fallback succeeded.');
                return $video_id;
            }
        }
    }

    lyv_log_error('Public YouTube page did not contain a recognized latest-video target.');
    return new WP_Error('lyv_html_no_video_id', 'No video found in feed.');
}

function lyv_get_last_good_video_id($cache_identity) {
    return lyv_normalize_youtube_id(
        get_option('lyv_last_good_' . md5($cache_identity), '')
    );
}

function lyv_store_last_good_video_id($cache_identity, $video_id) {
    update_option(
        'lyv_last_good_' . md5($cache_identity),
        lyv_normalize_youtube_id($video_id),
        false
    );
}

function lyv_display_latest_video($atts) {
    $options = get_option('lyv_plugin_settings');

    $atts = shortcode_atts([
        'source'   => '',
        'channel'  => '',
        'playlist' => '',
    ], $atts);

    $video_id = '';
    $source = sanitize_key($atts['source']);
    $channel_id = lyv_normalize_youtube_id($atts['channel']);
    $playlist_id = lyv_normalize_youtube_id($atts['playlist']);

    if (!empty($channel_id)) {
        $source = 'channel';
    } elseif (!empty($playlist_id)) {
        $source = 'playlist';
    } elseif (empty($source)) {
        $source = 'channel';
    }

    if ($source === 'channel' && empty($channel_id)) {
        $channel_id = lyv_normalize_youtube_id($options['channel_id'] ?? '');
    } elseif ($source === 'playlist' && empty($playlist_id)) {
        $playlist_id = lyv_normalize_youtube_id($options['playlist_id'] ?? '');
    }

    if ($source === 'channel' && !empty($channel_id)) {
        $source_id = $channel_id;
        $rss_url = add_query_arg('channel_id', $channel_id, 'https://www.youtube.com/feeds/videos.xml');
    } elseif ($source === 'playlist' && !empty($playlist_id)) {
        $source_id = $playlist_id;
        $rss_url = add_query_arg('playlist_id', $playlist_id, 'https://www.youtube.com/feeds/videos.xml');
    } else {
        return 'No valid channel or playlist ID provided.';
    }

    $cache_identity = $source . ':' . $source_id;
    $transient_key = 'lyv_latest_' . md5($cache_identity);
    $video_id = lyv_normalize_youtube_id(get_transient($transient_key));

    if (!$video_id) {
        $video_id = lyv_get_video_id_from_feed($rss_url);

        if (is_wp_error($video_id)) {
            lyv_log_error('RSS lookup failed; trying public YouTube page fallback.');
            $video_id = lyv_get_video_id_from_public_page($source, $source_id);
        }

        if (is_wp_error($video_id)) {
            $last_good_video_id = lyv_get_last_good_video_id($cache_identity);

            if ($last_good_video_id !== '') {
                lyv_log_error('Live retrieval failed; serving last known good video ID.');
                $video_id = $last_good_video_id;
            } else {
                return esc_html($video_id->get_error_message());
            }
        } else {
            lyv_store_last_good_video_id($cache_identity, $video_id);
        }

        set_transient($transient_key, $video_id, HOUR_IN_SECONDS);
    }

    return '<iframe width="560" height="315" src="https://www.youtube.com/embed/' . esc_attr($video_id) . '" frameborder="0" allowfullscreen></iframe>';
}

add_action('admin_menu', 'lyv_admin_menu');
function lyv_admin_menu() {
    add_options_page('Latest YouTube Video Settings', 'Latest YouTube Video', 'manage_options', 'lyv-settings', 'lyv_settings_page');
}

function lyv_settings_page() {
    ?>
    <div class="wrap">
        <h1>Latest YouTube Video Settings (RSS + Public Page Fallback)</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('lyv_plugin_settings_group');
            do_settings_sections('lyv-settings');
            submit_button();
            ?>
        </form>
        <p><strong>Shortcode Examples:</strong></p>
        <code>[latest_youtube_video]</code><br>
        <code>[latest_youtube_video source="channel"]</code><br>
        <code>[latest_youtube_video source="playlist"]</code><br>
        <code>[latest_youtube_video channel="UCabc123XYZ"]</code><br>
        <code>[latest_youtube_video playlist="PLxyz456ABC"]</code><br>
    </div>
    <?php
}

add_action('admin_init', 'lyv_admin_init');
function lyv_admin_init() {
    register_setting('lyv_plugin_settings_group', 'lyv_plugin_settings', function($input) {
        $output = [];
        $output['channel_id'] = lyv_normalize_youtube_id($input['channel_id'] ?? '');
        $output['playlist_id'] = lyv_normalize_youtube_id($input['playlist_id'] ?? '');
        return $output;
    });

    add_settings_section('lyv_main_section', 'Default YouTube IDs (for fallback)', null, 'lyv-settings');

    add_settings_field('channel_id', 'Default Channel ID', 'lyv_channel_id_callback', 'lyv-settings', 'lyv_main_section');
    add_settings_field('playlist_id', 'Default Playlist ID', 'lyv_playlist_id_callback', 'lyv-settings', 'lyv_main_section');
}

function lyv_channel_id_callback() {
    $options = get_option('lyv_plugin_settings');
    echo '<input type="text" name="lyv_plugin_settings[channel_id]" value="' . esc_attr($options['channel_id'] ?? '') . '" size="50">';
}

function lyv_playlist_id_callback() {
    $options = get_option('lyv_plugin_settings');
    echo '<input type="text" name="lyv_plugin_settings[playlist_id]" value="' . esc_attr($options['playlist_id'] ?? '') . '" size="50">';
}
