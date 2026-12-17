<?php
// includes/class-live-service.php
namespace KCFH\Streaming;

if (!defined('ABSPATH')) exit;

class Live_Service {
  private static function auth_headers() {
    $token_id = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();

    return [
      'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
      'Content-Type'  => 'application/json',
      'Accept'        => 'application/json',
    ];
  }

  private static function validate_configuration() {
    if (!Streaming_Settings::has_mux_credentials()) {
      return new \WP_Error('mux_credentials', 'Mux credentials are not configured.');
    }

    return true;
  }

    public static function get_live_stream($live_stream_id) {
    $configuration = self::validate_configuration();
    if (is_wp_error($configuration)) return $configuration;

    $url = "https://api.mux.com/video/v1/live-streams/" . rawurlencode($live_stream_id);
    $res = wp_remote_get($url, [
      'headers' => self::auth_headers(),
      'timeout' => 20,
    ]);
    if (is_wp_error($res)) return $res;
    $code = wp_remote_retrieve_response_code($res);
    if ($code < 200 || $code >= 300) {
      return new \WP_Error('mux_http', 'Mux GET live stream failed ('.$code.'): '. wp_remote_retrieve_body($res));
    }
    $body = json_decode(wp_remote_retrieve_body($res), true);
    return $body['data'] ?? [];
  }


  public static function update_live_stream($live_stream_id, array $fields) {
    $configuration = self::validate_configuration();
    if (is_wp_error($configuration)) return $configuration;

    $url = "https://api.mux.com/video/v1/live-streams/" . rawurlencode($live_stream_id);
    $res = wp_remote_request($url, [
      'method'  => 'PATCH',
      'headers' => self::auth_headers(),
      'body'    => wp_json_encode($fields),
      'timeout' => 30,
    ]);
    if (is_wp_error($res)) return $res;
    $code = wp_remote_retrieve_response_code($res);
    if ($code < 200 || $code >= 300) {
      return new \WP_Error('mux_http', 'Mux PATCH live stream failed ('.$code.'): '. wp_remote_retrieve_body($res));
    }
    return json_decode(wp_remote_retrieve_body($res), true);
  }

  /** Update only an idle/disabled channel; never interrupt an existing recording. */
  public static function synchronise_reconnect_window(string $stream_id, int $seconds, array $fields = []) {
    if ($seconds < 0 || $seconds > Streaming_Settings::MAX_RECONNECT_WINDOW || $stream_id === '') {
      return new \WP_Error('kcfh_reconnect_invalid', 'Invalid reconnect window or missing Mux stream ID.');
    }
    $stream = self::get_live_stream($stream_id);
    if (is_wp_error($stream)) return $stream;
    if (!in_array($stream['status'] ?? '', ['idle', 'disabled'], true) || !empty($stream['active_asset_id'])) {
      return new \WP_Error('kcfh_mux_stream_busy', 'Mux is busy or its status is unknown. No configuration change was sent.');
    }
    $fields['reconnect_window'] = $seconds;
    if (count($fields) !== 1 || !isset($stream['reconnect_window']) || (int)$stream['reconnect_window'] !== $seconds) {
      $result = self::update_live_stream($stream_id, $fields);
      if (is_wp_error($result)) return $result;
    }
    $verified = self::get_live_stream($stream_id);
    if (is_wp_error($verified)) return $verified;
    if (!isset($verified['reconnect_window']) || (int)$verified['reconnect_window'] !== $seconds ||
        !in_array($verified['status'] ?? '', ['idle', 'disabled'], true) || !empty($verified['active_asset_id']) ||
        (isset($fields['passthrough']) && ($verified['passthrough'] ?? '') !== $fields['passthrough'])) {
      return new \WP_Error('kcfh_reconnect_unverified', 'Mux did not confirm the requested configuration on an inactive channel. Check Live Settings and retry.');
    }
    return $verified;
  }

  /** Enable a Mux live stream so Larix/RTMP connections are accepted. */
  public static function enable_live_stream($live_stream_id) {
    return self::set_live_stream_enabled_state($live_stream_id, 'enable');
  }

  /**
   * Immediately close the encoder connection and reject reconnections.
   * The same live stream must be enabled again before the next service.
   */
  public static function disable_live_stream($live_stream_id) {
    return self::set_live_stream_enabled_state($live_stream_id, 'disable');
  }

  private static function set_live_stream_enabled_state($live_stream_id, $action) {
    $configuration = self::validate_configuration();
    if (is_wp_error($configuration)) return $configuration;

    $live_stream_id = trim((string) $live_stream_id);
    if ($live_stream_id === '') {
      return new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.');
    }

    if (!in_array($action, ['enable', 'disable'], true)) {
      return new \WP_Error('mux_live_action', 'Unsupported Mux live stream action.');
    }

    $url = 'https://api.mux.com/video/v1/live-streams/'
      . rawurlencode($live_stream_id)
      . '/'
      . $action;

    $response = wp_remote_request($url, [
      'method'  => 'PUT',
      'headers' => self::auth_headers(),
      'timeout' => 30,
    ]);

    if (is_wp_error($response)) return $response;

    $status_code = wp_remote_retrieve_response_code($response);
    $response_body = wp_remote_retrieve_body($response);
    if ($status_code < 200 || $status_code >= 300) {
      return new \WP_Error(
        'mux_http',
        'Mux ' . $action . ' live stream failed (' . $status_code . '): ' . $response_body
      );
    }

    $decoded_body = json_decode($response_body, true);
    return is_array($decoded_body) ? $decoded_body : [];
  }

  /** Enable the shared camera and label the next Mux recording for a client. */
  public static function refresh_for_client($client_id, string $session_tag) {
    $live_stream_id = Streaming_Settings::get_live_stream_id();
    if ($live_stream_id === '') {
      return new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.');
    }

    $stream = self::get_live_stream($live_stream_id);
    if (is_wp_error($stream)) return $stream;
    if (!in_array($stream['status'] ?? '', ['idle', 'disabled'], true) || !empty($stream['active_asset_id'])) {
      return new \WP_Error('kcfh_mux_stream_busy', 'The shared Mux stream is still active or its state is unknown. Stop the encoder and wait for Mux to finish before starting another service.');
    }
    $client_id = (int) $client_id;
    // Mux permits stream-level passthrough on PATCH, not asset-level tagging.
    // WordPress associates the asset it observes while this stream marker is set.
    $updated = self::synchronise_reconnect_window($live_stream_id, Streaming_Settings::reconnect_window(), [
      'passthrough' => $session_tag,
    ]);

    if (is_wp_error($updated)) return $updated;

    if ($stream['status'] === 'disabled') {
      $enabled = self::enable_live_stream($live_stream_id);
      if (is_wp_error($enabled)) return $enabled;
    }

    // Snapshot recordings that existed before the session marker was changed.
    // Mux's stream passthrough does not guarantee an identical asset passthrough.
    $updated['kcfh_previous_asset_ids'] = array_values(array_filter((array) ($stream['recent_asset_ids'] ?? []), 'is_string'));
    return $updated;
  }

  /** Hard-stop the configured shared camera. */
  public static function force_stop_configured_stream() {
    $live_stream_id = Streaming_Settings::get_live_stream_id();
    if ($live_stream_id === '') {
      return new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.');
    }

    return self::disable_live_stream($live_stream_id);
  }

  public static function patch_asset_passthrough($asset_id, $passthrough) {
    $configuration = self::validate_configuration();
    if (is_wp_error($configuration)) return $configuration;

    $url = "https://api.mux.com/video/v1/assets/" . rawurlencode($asset_id);
    $res = wp_remote_request($url, [
      'method'  => 'PATCH',
      'headers' => self::auth_headers(),
      'body'    => wp_json_encode(['passthrough' => (string)$passthrough]),
      'timeout' => 30,
    ]);
    if (is_wp_error($res)) return $res;
    $code = wp_remote_retrieve_response_code($res);
    if ($code < 200 || $code >= 300) {
      return new \WP_Error('mux_http', 'Mux PATCH asset failed ('.$code.'): '. wp_remote_retrieve_body($res));
    }
    return json_decode(wp_remote_retrieve_body($res), true);
  }
}
