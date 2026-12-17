<?php
namespace KCFH\Streaming;

if (!defined('ABSPATH')) exit;

final class VOD_Assignment {
    private static function lock_name(): string {
        global $wpdb;
        return 'kcfh_replay_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->options), 0, 40);
    }

    /** Serialise live selection and replay writes. Connection-scoped: no stale lock after a crashed request. */
    public static function acquire_lock(): bool {
        global $wpdb;
        $sql = $wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::lock_name());
        return (string) $wpdb->get_var($sql) === '1';
    }

    public static function release_lock(): void {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock_name()));
    }

    public static function set_client_vod(int $client_id, string $asset_id) {
        if (get_post_type($client_id) !== CPT_Client::POST_TYPE) {
            return new \WP_Error('kcfh_bad_client', 'Invalid client.');
        }
        if ($asset_id === '') return self::unassign($client_id, '');
        $asset = Asset_Service::get_asset_raw($asset_id);
        if (is_wp_error($asset) || ($asset['id'] ?? '') !== $asset_id) {
            return new \WP_Error('kcfh_mux_fetch', 'Could not verify this recording in Mux. No assignment was changed.');
        }
        return self::assign_verified($client_id, $asset);
    }

    private static function assigned_clients(string $asset_id): array {
        // Include non-public records so the same asset cannot be silently reused.
        return get_posts([
            'post_type' => CPT_Client::POST_TYPE,
            'post_status' => array_values(get_post_stati()),
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_key' => '_kcfh_asset_id',
            'meta_value' => $asset_id,
        ]);
    }

    public static function rename_recording(string $asset_id, string $title) {
        if (!self::acquire_lock()) return new \WP_Error('kcfh_replay_busy', 'Another recording update is running. Try again shortly.');
        try {
            $result = Asset_Service::update_asset_title($asset_id, $title);
            if (is_wp_error($result)) return new \WP_Error('kcfh_rename_failed', 'Mux could not save the title. Check the connection and try again.');
            foreach (self::assigned_clients($asset_id) as $client_id) {
                update_post_meta((int) $client_id, '_kcfh_vod_title', wp_slash($title));
            }
            return true;
        } finally {
            self::release_lock();
        }
    }

    private static function deleted_asset_key(string $asset_id): string {
        return 'kcfh_deleted_vod_' . md5($asset_id);
    }

    public static function delete_unassigned_recording(string $asset_id) {
        if (!self::acquire_lock()) return new \WP_Error('kcfh_replay_busy', 'Another recording update is running. Try again shortly.');
        try {
            if (self::assigned_clients($asset_id)) return new \WP_Error('kcfh_vod_assigned', 'This video is linked to a client. Unassign it before deleting.');
            $asset = Asset_Service::get_asset_raw($asset_id);
            if (is_wp_error($asset) || ($asset['id'] ?? '') !== $asset_id) {
                return new \WP_Error('kcfh_vod_lookup', 'Could not verify the video in Mux. No deletion was requested.');
            }
            if (!empty($asset['is_live']) || !in_array($asset['status'] ?? '', ['ready', 'errored'], true)) {
                return new \WP_Error('kcfh_vod_busy', 'A live or processing video cannot be deleted.');
            }
            $live_stream_id = $asset['live_stream_id'] ?? '';
            if ($live_stream_id !== '') {
                $stream = Live_Service::get_live_stream($live_stream_id);
                if (is_wp_error($stream) || ($stream['active_asset_id'] ?? '') === $asset_id ||
                    (($stream['status'] ?? '') === 'active' && empty($stream['active_asset_id']))) {
                    return new \WP_Error('kcfh_vod_busy', 'Cannot rule out an active broadcast. No deletion was requested.');
                }
                $client_ids = get_posts([
                    'post_type' => CPT_Client::POST_TYPE, 'post_status' => array_values(get_post_stati()),
                    'numberposts' => -1, 'fields' => 'ids', 'meta_key' => Live_Flip_Service::META_SESSION,
                ]);
                foreach ($client_ids as $client_id) {
                    $session = Live_Flip_Service::session((int) $client_id);
                    if (($session['state'] ?? '') !== 'pending') continue;
                    $could_match_unobserved = ($session['stream_id'] ?? '') === $live_stream_id &&
                        (int) ($asset['created_at'] ?? 0) >= (int) ($session['started'] ?? 0) - 5;
                    if ($could_match_unobserved || Live_Flip_Service::matches_asset($asset, $session)) {
                        return new \WP_Error('kcfh_vod_pending', 'This video is still being linked to a client. Wait for replay processing before deleting.');
                    }
                }
            }
            // Block assignment from an older asset response fetched before this lock was acquired.
            $key = self::deleted_asset_key($asset_id);
            if (!set_transient($key, '1', 3600) && !get_transient($key)) {
                return new \WP_Error('kcfh_vod_guard', 'Could not reserve the video for deletion. Try again shortly.');
            }
            $result = Asset_Service::delete_asset($asset_id);
            return is_wp_error($result) ? new \WP_Error('kcfh_vod_delete', 'Mux did not confirm deletion. Refresh VOD Manager before retrying.') : true;
        } finally {
            self::release_lock();
        }
    }

    public static function assign_verified(int $client_id, array $asset, ?array $session = null) {
        $playback = '';
        foreach (($asset['playback_ids'] ?? []) as $entry) {
            if (($entry['policy'] ?? '') === 'public' && !empty($entry['id'])) {
                $playback = sanitize_text_field($entry['id']);
                break;
            }
        }
        $asset_id = sanitize_text_field($asset['id'] ?? '');
        if (!$asset_id || !$playback || ($asset['status'] ?? '') !== 'ready' || !empty($asset['is_live'])) {
            return new \WP_Error('kcfh_not_ready', 'Select a finished recording with public playback. No assignment was changed.');
        }
        if (!self::acquire_lock()) {
            return new \WP_Error('kcfh_replay_busy', 'Another replay update is running. Please retry.');
        }
        try {
            if (get_transient(self::deleted_asset_key($asset_id))) {
                return new \WP_Error('kcfh_vod_deleted', 'This recording was deleted or is awaiting deletion confirmation.');
            }
            if (get_post_type($client_id) !== CPT_Client::POST_TYPE ||
                ($session !== null && Live_Flip_Service::session($client_id) !== $session)) {
                return new \WP_Error('kcfh_replay_stale', 'The client or broadcast has changed. No assignment was changed.');
            }
            // Recheck ownership under the same lock used by the scheduler.
            if ($session !== null && Live_Scheduler::owns_broadcast($client_id)) {
                return new \WP_Error('kcfh_service_open', 'The service is still open. Replay assignment will retry after it ends.');
            }
            foreach (self::assigned_clients($asset_id) as $owner) {
                if ((int) $owner !== $client_id) {
                    return new \WP_Error('kcfh_replay_in_use', 'This recording belongs to another client. Unassign it before moving it.');
                }
            }
            $title = sanitize_text_field($asset['meta']['title'] ?? $asset['title'] ?? '');
            $external_id = sanitize_text_field($asset['meta']['external_id'] ?? '');
            self::write_meta($client_id, '_kcfh_asset_id', $asset_id);
            self::write_meta($client_id, '_kcfh_playback_id', $playback);
            self::write_meta($client_id, '_kcfh_vod_title', $title);
            self::write_meta($client_id, '_kcfh_external_id', $external_id);
            if ($session === null) {
                self::cancel_pending($client_id);
            } else {
                $session['state'] = 'ready';
                $session['asset_id'] = $asset_id;
                $session['playback_id'] = $playback;
                self::write_meta($client_id, Live_Flip_Service::META_SESSION, $session);
                Live_Scheduler::close_replayed_selection($client_id);
            }
            return compact('client_id', 'asset_id', 'playback', 'title', 'external_id');
        } catch (\RuntimeException $error) {
            return new \WP_Error('kcfh_replay_write', 'WordPress could not save the recording. Check the assignment before sharing.');
        } finally {
            self::release_lock();
        }
    }

    public static function unassign(int $client_id, string $asset_id) {
        if (!self::acquire_lock()) {
            return new \WP_Error('kcfh_replay_busy', 'Another replay update is running. Please retry.');
        }
        try {
            $clients = $asset_id !== '' ? self::assigned_clients($asset_id) : [$client_id];
            foreach ($clients as $id) {
                foreach (['_kcfh_playback_id', '_kcfh_asset_id', '_kcfh_vod_title', '_kcfh_external_id'] as $key) {
                    delete_post_meta($id, $key);
                    if (metadata_exists('post', $id, $key)) throw new \RuntimeException('Could not remove replay metadata.');
                }
                self::cancel_pending($id);
            }
            return true;
        } catch (\RuntimeException $error) {
            return new \WP_Error('kcfh_replay_write', 'WordPress could not remove the recording assignment.');
        } finally {
            self::release_lock();
        }
    }

    private static function cancel_pending(int $client_id): void {
        $session = Live_Flip_Service::session($client_id);
        if (!$session) return;
        $session['state'] = 'manual';
        unset($session['asset_id'], $session['playback_id']);
        self::write_meta($client_id, Live_Flip_Service::META_SESSION, $session);
    }

    private static function write_meta(int $client_id, string $key, $value): void {
        if (update_post_meta($client_id, $key, $value) === false && get_post_meta($client_id, $key, true) !== $value) {
            throw new \RuntimeException('Could not save replay metadata.');
        }
    }
}
