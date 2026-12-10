<?php
namespace KCFH\Streaming;

if (!defined('ABSPATH')) exit;

final class Live_Flip_Service {
    const CRON_HOOK = 'kcfh_replay_check_session';
    const AJAX_CHECK = 'kcfh_check_vod';
    const AJAX_LIVE = 'kcfh_check_live_player';
    const META_SESSION = '_kcfh_replay_session';
    const MAX_CHECKS = 480; // About 24 hours, plus any scheduler delay.

    public static function boot(): void {
        add_action(self::CRON_HOOK, [self::class, 'check_recording'], 10, 3);
        add_action('wp_ajax_' . self::AJAX_CHECK, [self::class, 'ajax_check_vod']);
        add_action('wp_ajax_nopriv_' . self::AJAX_CHECK, [self::class, 'ajax_check_vod']);
        add_action('wp_ajax_' . self::AJAX_LIVE, [self::class, 'ajax_check_live_player']);
        add_action('wp_ajax_nopriv_' . self::AJAX_LIVE, [self::class, 'ajax_check_live_player']);
        add_action('template_redirect', [self::class, 'prevent_client_page_cache']);
    }

    public static function prevent_client_page_cache(): void {
        if (isset($_GET['kcfh_client'])) nocache_headers();
    }

    public static function session(int $client_id): array {
        $session = get_post_meta($client_id, self::META_SESSION, true);
        return is_array($session) ? $session : [];
    }

    public static function begin(int $client_id, string $stream_id, string $tag, int $started): bool {
        $session = ['stream_id' => $stream_id, 'tag' => $tag, 'started' => $started, 'state' => 'pending'];
        if (!update_post_meta($client_id, self::META_SESSION, $session)) return false;
        if (!self::schedule($client_id, $tag, 0, 30)) {
            self::finish($client_id, $session, 'review');
            return false;
        }
        return true;
    }

    private static function schedule(int $client_id, string $tag, int $attempt, int $delay): bool {
        $args = [$client_id, $tag, $attempt];
        if (wp_next_scheduled(self::CRON_HOOK, $args)) return true;
        return (bool) wp_schedule_single_event(time() + $delay, self::CRON_HOOK, $args);
    }

    private static function finish(int $client_id, array $session, string $state): void {
        $next = $session;
        $next['state'] = $state;
        update_post_meta($client_id, self::META_SESSION, $next, $session);
    }

    public static function matches_asset(array $asset, array $session): bool {
        if (empty($asset['id']) || empty($session['tag']) ||
            ($asset['live_stream_id'] ?? '') !== ($session['stream_id'] ?? '') ||
            (int) ($asset['created_at'] ?? 0) < (int) $session['started'] - 5) return false;
        return !empty($session['observed_asset_id'])
            ? $asset['id'] === $session['observed_asset_id']
            : ($asset['passthrough'] ?? '') === $session['tag'];
    }

    public static function observe_active_asset(int $client_id, array $session, array $stream, array $asset): array {
        if (($session['state'] ?? '') !== 'pending' || !empty($session['observed_asset_id']) ||
            empty($session['tag']) || ($stream['status'] ?? '') !== 'active' ||
            ($stream['passthrough'] ?? '') !== $session['tag'] || empty($asset['id']) ||
            ($stream['active_asset_id'] ?? '') !== $asset['id'] ||
            ($asset['live_stream_id'] ?? '') !== ($session['stream_id'] ?? '') ||
            (int) ($asset['created_at'] ?? 0) < (int) $session['started'] - 5) return $session;
        $updated = $session;
        $updated['observed_asset_id'] = $asset['id'];
        update_post_meta($client_id, self::META_SESSION, $updated, $session);
        return self::session($client_id);
    }

    public static function check_recording(int $client_id, string $tag, int $attempt): void {
        $session = self::session($client_id);
        if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
        if (get_post_type($client_id) !== CPT_Client::POST_TYPE || get_post_status($client_id) !== 'publish') {
            self::finish($client_id, $session, 'review');
            return;
        }
        // Queue the next check before network calls so a failed request doesn't strand the replay.
        if ($attempt >= self::MAX_CHECKS || !self::schedule($client_id, $tag, $attempt + 1, 180)) {
            self::finish($client_id, $session, 'review');
            return;
        }

        if (empty($session['observed_asset_id']) && Live_Scheduler::owns_broadcast($client_id)) {
            $stream = Live_Service::get_live_stream($session['stream_id']);
            if (!is_wp_error($stream) && ($stream['status'] ?? '') === 'active' &&
                ($stream['passthrough'] ?? '') === $tag && !empty($stream['active_asset_id'])) {
                $active = Asset_Service::get_asset_raw((string) $stream['active_asset_id']);
                if (!is_wp_error($active)) {
                    $session = self::observe_active_asset($client_id, $session, $stream, $active);
                    if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
                }
            }
        }
        if (!empty($session['observed_asset_id'])) {
            self::complete_recording($client_id, $session, $session['observed_asset_id']);
            return;
        }

        $scan_key = 'kcfh_replay_scan_' . md5($tag);
        $scan = get_transient($scan_key);
        $cursor = is_array($scan) ? (string) $scan['cursor'] : '';
        $matches = is_array($scan) ? $scan['matches'] : [];
        for ($page = 0; $page < 3; ++$page) {
            $result = Asset_Service::list_recording_page($session['stream_id'], $cursor);
            if (is_wp_error($result)) {
                // A saved cursor can expire. Start a fresh scan on the next check.
                delete_transient($scan_key);
                return;
            }
            foreach ($result['data'] as $asset) {
                if (($asset['passthrough'] ?? '') !== $tag) continue;
                if (empty($asset['id']) || (int) ($asset['created_at'] ?? 0) < $session['started'] - 5) {
                    self::finish($client_id, $session, 'review');
                    return;
                }
                $matches[$asset['id']] = $asset;
            }
            $cursor = (string) ($result['next_cursor'] ?? '');
            if ($cursor === '') break;
        }
        if (count($matches) > 1) {
            delete_transient($scan_key);
            self::finish($client_id, $session, 'review');
            return;
        }
        if ($cursor !== '') {
            set_transient($scan_key, ['cursor' => $cursor, 'matches' => $matches], 3600);
            return;
        }
        delete_transient($scan_key);
        if (!$matches) return;

        $candidate = reset($matches);
        self::complete_recording($client_id, $session, $candidate['id']);
    }

    private static function complete_recording(int $client_id, array $session, string $asset_id): void {
        $asset = Asset_Service::get_asset_raw($asset_id);
        if (is_wp_error($asset)) return;
        if (($asset['id'] ?? '') !== $asset_id || !self::matches_asset($asset, $session)) {
            self::finish($client_id, $session, 'review');
            return;
        }
        if (($asset['status'] ?? '') === 'errored') {
            self::finish($client_id, $session, 'review');
            return;
        }
        if (($asset['status'] ?? '') !== 'ready' || !empty($asset['is_live'])) return;

        // A live asset can become "ready" before its broadcast has actually finished.
        $stream = Live_Service::get_live_stream($session['stream_id']);
        if (is_wp_error($stream) || !in_array($stream['status'] ?? '', ['idle', 'disabled', 'active'], true)) return;
        if (($stream['active_asset_id'] ?? '') === $asset['id'] ||
            ($stream['status'] === 'active' && empty($stream['active_asset_id']))) return;

        $saved = VOD_Assignment::assign_verified($client_id, $asset, $session);
        if (is_wp_error($saved) && !in_array($saved->get_error_code(), ['kcfh_replay_busy', 'kcfh_replay_stale'], true)) {
            self::finish($client_id, $session, 'review');
        }
    }

    /** Public status is read-only. No Mux request, rename or assignment is performed. */
    public static function ajax_check_vod(): void {
        nocache_headers();
        $client_id = isset($_GET['client_id']) && is_scalar($_GET['client_id']) ? (int) $_GET['client_id'] : 0;
        $client = $client_id > 0 ? get_post($client_id) : null;
        wp_send_json_success(\KCFH\Streaming\Gallery_Utils::public_player_state($client));
    }

    public static function ajax_check_live_player(): void {
        nocache_headers();
        wp_send_json_success(Gallery_Utils::public_live_only_state());
    }
}
