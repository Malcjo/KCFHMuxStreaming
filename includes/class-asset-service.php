<?php
namespace KCFH\Streaming;

if (!defined('ABSPATH')) exit;

//all MUX access is done in this file so far
class Asset_Service {
    const API_BASE = 'https://api.mux.com/video/v1';

    public static function init() {
        // Reserved for future (e.g., cron to warm cache, etc.)
    }

    /**
     * Fetch assets from Mux (server-side).
     *
     * @param array $args ['limit'=>int,'page'=>string|null,'order'=>string,'direction'=>string,'status'=>string|null]
     * @param int $cache_ttl seconds to cache transient
     * @return array|WP_Error  normalized asset array
     */


     //builds a qery for /assets with
     //limit, order, direciton, status and pagination cursor
    public static function fetch_assets(array $args = [], $cache_ttl = 60) {
        $defaults = [
            'limit'     => 12,
            'page'      => null,                 // pagination cursor
            'order'     => 'created_at',         // created_at, updated_at, etc.
            'direction' => 'desc',               // asc|desc
            'status'    => null,                 // 'ready', 'errored', etc.
            'passthrough' => null,
        ];
        $args = wp_parse_args($args, $defaults);

        $token_id     = Streaming_Settings::get_mux_token_id();
        $token_secret = Streaming_Settings::get_mux_token_secret();



        if (!$token_id || !$token_secret) {
            return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
        }

        // Allow external code to adjust args safely
        $args = apply_filters('kcfh_streaming_assets_args', $args);

        $qs = [
            'limit'     => max(1, (int) $args['limit']),
            'order'     => sanitize_text_field($args['order']),
            'direction' => (strtolower($args['direction']) === 'asc' ? 'asc' : 'desc'),
        ];
        if (!empty($args['page']))   { $qs['page'] = sanitize_text_field($args['page']); }
        if (!empty($args['status'])) { $qs['status'] = sanitize_text_field($args['status']); }
        if (!empty($args['passthrough'])) { $qs['passthrough'] = sanitize_text_field($args['passthrough']); }

        $url = add_query_arg($qs, self::API_BASE . '/assets');

        $cache_version = (int) get_option('kcfh_streaming_cache_version', 1);
        $cache_key = KCFH_STREAMING_CACHE_PREFIX . 'assets_' . $cache_version . '_' . md5(wp_json_encode($qs));
        if ($cache_ttl > 0) {
            $cached = get_transient($cache_key);
            if ($cached !== false) return $cached;
        }


        //Checking credentials
        //Credentials are sent using HTTP Basic
        $resp = wp_remote_get($url, [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
                'Accept'        => 'application/json',
            ],
            'timeout' => 20,
        ]);

        if (is_wp_error($resp)) return $resp;

        $code = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        if ($code < 200 || $code >= 300) {
            return new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body);
        }

        $json = json_decode($body, true);
        if (!is_array($json) || !isset($json['data'])) {
            return new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.');
        }


        //if credentials are correct, return the $array

        // sanitize
        // Normalize minimal fields for rendering
        $assets = array_map(function ($a) {
            $meta = isset($a['meta']) && is_array($a['meta']) ? $a['meta'] : [];
            $title = '';
            if (!empty($meta['title'])) {
                $title = sanitize_text_field($meta['title']);
            } elseif (!empty($a['title'])) {
                // Just in case a top-level `title` appears from older/newer responses
                $title = sanitize_text_field($a['title']);
            } elseif (!empty($a['passthrough'])) {
                // Last-ditch fallback if you used passthrough as the “title”
                $title = sanitize_text_field($a['passthrough']);
            }


            return [
                'id'           => isset($a['id']) ? sanitize_text_field($a['id']) : '',
                'status'       => isset($a['status']) ? sanitize_text_field($a['status']) : '',
                'created_at'   => isset($a['created_at']) ? sanitize_text_field($a['created_at']) : '',
                'duration'     => isset($a['duration']) ? (float) $a['duration'] : 0,
                'playback_ids' => isset($a['playback_ids']) && is_array($a['playback_ids']) ? $a['playback_ids'] : [],

                'title'        => !empty($meta['title']) ? sanitize_text_field($meta['title'])
                                : (!empty($a['title']) ? sanitize_text_field($a['title']) : ''),
                'creator_id'   => !empty($meta['creator_id'])  ? sanitize_text_field($meta['creator_id'])  : '',
                'external_id'  => !empty($meta['external_id']) ? sanitize_text_field($meta['external_id']) : '',
                'passthrough'  => isset($a['passthrough']) ? sanitize_text_field($a['passthrough']) : '',
                'source_asset_id' => isset($a['source_asset_id']) ? sanitize_text_field($a['source_asset_id']) : '',
                'video_quality' => isset($a['video_quality']) ? sanitize_text_field($a['video_quality']) : '',
            ];
        }, $json['data']);

        //The result is cached under a key that includes the query parameters.
        //Default cache_ttl is 60 seconds but can be changed per shortcode.
        //This reduces the number of calls to Mux when your page gets traffic.

        // Include pagination cursor if present
        $result = [
            'assets' => $assets,
            'next'   => isset($json['next']) ? sanitize_text_field($json['next']) : null,
        ];

        if ($cache_ttl > 0) {
            set_transient($cache_key, $result, $cache_ttl);
        }

        return $result;

    }

    /**
     * Get first public playback ID from a normalized asset.
     */
    public static function first_public_playback_id(array $asset) {
        if (empty($asset['playback_ids'])) return null;
        foreach ($asset['playback_ids'] as $p) {
            $policy = isset($p['policy']) ? strtolower(sanitize_text_field($p['policy'])) : 'public';
            if ($policy === 'public' && !empty($p['id'])) return sanitize_text_field($p['id']);
        }
        // fallback to first if policy missing
        return !empty($asset['playback_ids'][0]['id']) ? sanitize_text_field($asset['playback_ids'][0]['id']) : null;
    }

    public static function fetch_asset($asset_id, $cache_ttl = 300) {
    $token_id     = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();
    if (!$token_id || !$token_secret) {
        return new \WP_Error('kcfh_mux_creds', 'Mux credentials not configured.');
    }

    $url = self::API_BASE . '/assets/' . rawurlencode($asset_id);
    $cache_key = KCFH_STREAMING_CACHE_PREFIX . 'asset_' . md5($asset_id);
    if ($cache_ttl > 0 && ($cached = get_transient($cache_key)) !== false) return $cached;

    $resp = wp_remote_get($url, [
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
            'Accept'        => 'application/json',
        ],
        'timeout' => 20,
    ]);
    if (is_wp_error($resp)) return $resp;

    $code = wp_remote_retrieve_response_code($resp);
    $body = wp_remote_retrieve_body($resp);
    if ($code < 200 || $code >= 300) {
        return new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body);
    }
    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['data'])) {
        return new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.');
    }

    // Reuse the same normalizer (single item)
    $a = $json['data'];
    $meta = isset($a['meta']) && is_array($a['meta']) ? $a['meta'] : [];
    $asset = [
        'id'           => isset($a['id']) ? sanitize_text_field($a['id']) : '',
        'status'       => isset($a['status']) ? sanitize_text_field($a['status']) : '',
        'created_at'   => isset($a['created_at']) ? sanitize_text_field($a['created_at']) : '',
        'playback_ids' => isset($a['playback_ids']) && is_array($a['playback_ids']) ? $a['playback_ids'] : [],
        'title'        => !empty($meta['title']) ? sanitize_text_field($meta['title'])
                        : (!empty($a['title']) ? sanitize_text_field($a['title']) : ''),
        'creator_id'   => !empty($meta['creator_id'])  ? sanitize_text_field($meta['creator_id'])  : '',
        'external_id'  => !empty($meta['external_id']) ? sanitize_text_field($meta['external_id']) : '',
        'passthrough'  => isset($a['passthrough']) ? sanitize_text_field($a['passthrough']) : '',
    ];

    if ($cache_ttl > 0) set_transient($cache_key, $asset, $cache_ttl);
    return $asset;
}

public static function get_asset($asset_id, $cache_ttl = 300) {
    $asset_id = sanitize_text_field($asset_id);
    if (!$asset_id) {
        return new \WP_Error('kcfh_mux_assetid', 'Missing Mux Asset ID.');
    }

    $token_id     = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();
    if (!$token_id || !$token_secret) {
        return new \WP_Error('kcfh_mux_creds', 'Mux credentials not configured.');
    }

    $cache_key = KCFH_STREAMING_CACHE_PREFIX . 'asset_' . $asset_id;
    if ($cache_ttl > 0) {
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached;
    }

    $url  = self::API_BASE . '/assets/' . rawurlencode($asset_id);
    $resp = wp_remote_get($url, [
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
            'Accept'        => 'application/json',
        ],
        'timeout' => 20,
    ]);

    if (is_wp_error($resp)) return $resp;

    $code = wp_remote_retrieve_response_code($resp);
    $body = wp_remote_retrieve_body($resp);
    if ($code < 200 || $code >= 300) {
        return new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body);
    }

    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['data'])) {
        return new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.');
    }

    // Normalize minimal fields we use elsewhere
    $a = $json['data'];
    $normalized = [
        'id'           => isset($a['id']) ? sanitize_text_field($a['id']) : '',
        'status'       => isset($a['status']) ? sanitize_text_field($a['status']) : '',
        'created_at'   => isset($a['created_at']) ? sanitize_text_field($a['created_at']) : '',
        'title'        => isset($a['title']) ? sanitize_text_field($a['title']) : '',
        'passthrough'  => isset($a['passthrough']) ? sanitize_text_field($a['passthrough']) : '',
        'external_id'  => isset($a['external_id']) ? sanitize_text_field($a['external_id']) : '',
        'playback_ids' => (isset($a['playback_ids']) && is_array($a['playback_ids'])) ? $a['playback_ids'] : [],
    ];

    if ($cache_ttl > 0) {
        set_transient($cache_key, $normalized, $cache_ttl);
    }

    return $normalized;
}

/** ---- STATIC MP4: helpers (ADD THESE) ----------------------------------- */

/** Create a static rendition for this asset: 'highest' | '1080p' | '720p' | 'audio-only' */
public static function create_static_rendition(string $asset_id, string $resolution = 'highest') {
    $token_id     = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();
    if (!$token_id || !$token_secret) {
        return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
    }
    $url  = self::API_BASE . '/assets/' . rawurlencode($asset_id) . '/static-renditions';
    $resp = wp_remote_post($url, [
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ],
        'timeout' => 25,
        'body'    => wp_json_encode(['resolution' => $resolution]),
    ]);
    if (is_wp_error($resp)) return $resp;
    $code = wp_remote_retrieve_response_code($resp);
    $body = json_decode(wp_remote_retrieve_body($resp), true);
    return ($code >= 200 && $code < 300) ? $body : new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code, $body);
}

/** Fetch the RAW asset (full Mux shape). Returns the array under 'data'. */
public static function get_asset_raw(string $asset_id) {
    $token_id     = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();
    if (!$token_id || !$token_secret) {
        return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
    }
    $url  = self::API_BASE . '/assets/' . rawurlencode($asset_id);
    $resp = wp_remote_get($url, [
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
            'Accept'        => 'application/json',
        ],
        'timeout' => 20,
    ]);
    if (is_wp_error($resp)) return $resp;
    $code = wp_remote_retrieve_response_code($resp);
    $body = json_decode(wp_remote_retrieve_body($resp), true);
    if ($code < 200 || $code >= 300 || !is_array($body) || empty($body['data'])) {
        return new \WP_Error('kcfh_mux_http', 'Mux asset fetch failed', ['status'=>$code, 'body'=>$body]);
    }
    return $body['data'];
}

/** List raw recordings from one live stream, without relying on undocumented filters. */
public static function list_recording_page(string $live_stream_id, string $cursor = '') {
    if (!Streaming_Settings::has_mux_credentials()) {
        return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
    }
    $query = ['limit' => 100, 'live_stream_id' => $live_stream_id];
    if ($cursor !== '') $query['cursor'] = $cursor;
    $response = wp_remote_get(add_query_arg($query, self::API_BASE . '/assets'), [
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode(
                Streaming_Settings::get_mux_token_id() . ':' . Streaming_Settings::get_mux_token_secret()
            ),
            'Accept' => 'application/json',
        ],
        'timeout' => 12,
    ]);
    if (is_wp_error($response)) return $response;
    $status = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if ($status < 200 || $status >= 300 || !isset($body['data']) || !is_array($body['data'])) {
        return new \WP_Error('kcfh_replay_list', 'Could not read Mux recordings.');
    }
    return $body;
}

/** From RAW asset, pick a ready static mp4 file name. Prefers 1080p.mp4 > highest.mp4 > any ready .mp4 */
public static function pick_ready_static_name_from_raw(array $raw): ?string {
    $files = [];
    if (isset($raw['static_renditions']['files']) && is_array($raw['static_renditions']['files'])) {
        $files = $raw['static_renditions']['files'];
    } elseif (isset($raw['static_renditions']) && is_array($raw['static_renditions'])) {
        $files = $raw['static_renditions']; // some examples show flat array
    }
    if (!$files) return null;

    $ready = [];
    foreach ($files as $r) {
        $name = $r['name'] ?? '';
        if (($r['status'] ?? $raw['static_renditions']['status'] ?? '') === 'ready' && $name) $ready[$name] = true;
    }
    if (isset($ready['1080p.mp4'])) return '1080p.mp4';
    if (isset($ready['highest.mp4'])) return 'highest.mp4';
    foreach (array_keys($ready) as $name) {
        if (substr($name, -4) === '.mp4') return $name;
    }
    return null;
}

public static function static_download_is_preparing(array $raw): bool {
    if (in_array($raw['static_renditions']['status'] ?? '', ['preparing', 'queued'], true)) return true;
    $files = $raw['static_renditions']['files'] ?? $raw['static_renditions'] ?? [];
    foreach (is_array($files) ? $files : [] as $file) {
        if (is_array($file) && in_array($file['status'] ?? '', ['preparing', 'queued'], true) &&
            ($file['resolution'] ?? '') !== 'audio-only') return true;
    }
    return false;
}

/** From RAW asset, get the first public playback id. */
public static function first_public_playback_id_from_raw(array $raw): ?string {
    $pbs = $raw['playback_ids'] ?? [];
    foreach ($pbs as $pb) {
        $policy = strtolower($pb['policy'] ?? 'public');
        if ($policy === 'public' && !empty($pb['id'])) return $pb['id'];
    }
    return null;
}

/** Build a direct download URL for a static MP4 file. */
public static function build_static_download_url(string $playback_id, string $static_name, string $save_as): string {
    return 'https://stream.mux.com/' . rawurlencode($playback_id) . '/' . rawurlencode($static_name)
        . '?download=' . rawurlencode($save_as);
}

/** Suggest a friendly filename from RAW asset (title|external_id|passthrough + created date). */
public static function suggest_filename_from_raw(array $raw): string {
    $base = 'video';
    // try meta.title or name/title, external_id, passthrough
    $metaTitle = isset($raw['meta']['title']) ? sanitize_title($raw['meta']['title']) : '';
    $name      = isset($raw['name']) ? sanitize_title($raw['name']) : '';
    $title     = isset($raw['title']) ? sanitize_title($raw['title']) : '';
    $external  = isset($raw['external_id']) ? sanitize_title($raw['external_id']) : '';
    $pass      = isset($raw['passthrough']) ? sanitize_title($raw['passthrough']) : '';
    foreach ([$metaTitle, $title, $name, $external, $pass] as $try) {
        if ($try) { $base = $try; break; }
    }
    if (!empty($raw['created_at'])) {
        $ts = is_numeric($raw['created_at']) ? (int)$raw['created_at'] : strtotime($raw['created_at']);
        if ($ts) $base .= '_' . date_i18n('Y-m-d', $ts);
    }
    return $base . '.mp4';
}

public static function update_asset_title(string $asset_id, string $title) {
    $asset_id = trim($asset_id);
    $title    = trim($title);

    if (!$asset_id || $title === '') {
        return new \WP_Error('kcfh_mux_no_asset', 'Missing asset_id or title for update.');
    }
    $existing = self::get_asset_raw($asset_id);
    if (is_wp_error($existing)) return $existing;
    if (($existing['id'] ?? '') !== $asset_id) return new \WP_Error('kcfh_mux_asset', 'Could not verify the video.');
    $metadata = ['title' => $title];
    foreach (['creator_id', 'external_id'] as $field) {
        if (isset($existing['meta'][$field]) && is_string($existing['meta'][$field])) {
            $metadata[$field] = $existing['meta'][$field];
        }
    }

    $token_id     = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();

    if (!$token_id || !$token_secret) {
        return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
    }

    $url  = self::API_BASE . '/assets/' . rawurlencode($asset_id);

    $args = [
        'method'  => 'PATCH',
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ],
        'body'    => wp_json_encode(['meta' => $metadata]),
        'timeout' => 30,
    ];

    $res = wp_remote_request($url, $args);
    if (is_wp_error($res)) {
        return $res;
    }

    $code = wp_remote_retrieve_response_code($res);
    $body = wp_remote_retrieve_body($res);

    if ($code < 200 || $code >= 300) {
        return new \WP_Error(
            'kcfh_mux_http',
            'Mux API HTTP ' . $code . ': ' . $body
        );
    }

    // Clear any cached copy of this asset (optional but helpful)
    $cache_key = KCFH_STREAMING_CACHE_PREFIX . 'asset_' . md5($asset_id);
    delete_transient($cache_key);
    delete_transient(KCFH_STREAMING_CACHE_PREFIX . 'asset_' . $asset_id);
    self::bust_cache();

    return json_decode($body, true);
}

public static function delete_asset(string $asset_id) {
    $token_id = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();
    if (!$token_id || !$token_secret) return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');

    $response = wp_remote_request(self::API_BASE . '/assets/' . rawurlencode($asset_id), [
        'method' => 'DELETE',
        'headers' => ['Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret)],
        'timeout' => 30,
    ]);
    if (is_wp_error($response)) return $response;
    $status = wp_remote_retrieve_response_code($response);
    if ($status < 200 || $status >= 300) {
        return new \WP_Error('kcfh_mux_delete', 'Mux did not confirm deletion. Refresh VOD Manager before retrying.');
    }
    delete_transient(KCFH_STREAMING_CACHE_PREFIX . 'asset_' . md5($asset_id));
    delete_transient(KCFH_STREAMING_CACHE_PREFIX . 'asset_' . $asset_id);
    self::bust_cache();
    return true;
}

/**
 * Create a new frame-accurate asset clip from an existing Mux asset.
 * Mux assets are immutable, so trimming always creates a separate asset.
 */
public static function create_asset_clip(
    string $source_asset_id,
    float $start_time,
    float $end_time,
    string $title,
    string $video_quality = 'basic'
) {
    $source_asset_id = trim($source_asset_id);
    $title = trim($title);

    if ($source_asset_id === '' || $start_time < 0 || $end_time <= $start_time) {
        return new \WP_Error('kcfh_mux_invalid_clip', 'The clip start and end times are invalid.');
    }

    $token_id     = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();
    if (!$token_id || !$token_secret) {
        return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
    }

    $allowed_quality = ['basic', 'plus'];
    if (!in_array($video_quality, $allowed_quality, true)) {
        $video_quality = 'basic';
    }

    $payload = [
        'inputs' => [[
            'url'        => 'mux://assets/' . $source_asset_id,
            'start_time' => round($start_time, 3),
            'end_time'   => round($end_time, 3),
        ]],
        'playback_policies' => ['public'],
        'video_quality'     => $video_quality,
        'meta' => [
            'title'       => $title !== '' ? $title : 'Trimmed video',
            'creator_id'  => 'kcfh-streaming',
            'external_id' => 'trim-' . substr($source_asset_id, 0, 80) . '-' . time(),
        ],
    ];

    $response = wp_remote_post(self::API_BASE . '/assets', [
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ],
        'body'    => wp_json_encode($payload),
        'timeout' => 30,
    ]);

    if (is_wp_error($response)) {
        return $response;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $response_body = wp_remote_retrieve_body($response);
    $decoded_body = json_decode($response_body, true);

    if ($status_code < 200 || $status_code >= 300 || empty($decoded_body['data'])) {
        return new \WP_Error(
            'kcfh_mux_http',
            'Mux clip creation failed (' . $status_code . '): ' . $response_body
        );
    }

    self::bust_cache();
    return $decoded_body['data'];
}

/** Make subsequent Mux list requests skip older cached results. */
public static function bust_cache(): void {
    $current_version = (int) get_option('kcfh_streaming_cache_version', 1);
    update_option('kcfh_streaming_cache_version', $current_version + 1, false);
}




}
