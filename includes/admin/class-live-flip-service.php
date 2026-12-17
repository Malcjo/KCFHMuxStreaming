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

    public static function begin(int $client_id, string $stream_id, string $tag, int $started, ?array $previous_asset_ids = null): bool {
        $session = ['stream_id' => $stream_id, 'tag' => $tag, 'started' => $started, 'state' => 'pending'];
        if ($previous_asset_ids !== null) $session['previous_asset_ids'] = $previous_asset_ids;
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

    /** Legacy sessions recorded one observed ID; keep it when upgrading. */
    public static function observed_ids(array $session): array {
        return array_values(array_unique(array_filter(array_merge(
            (array) ($session['observed_asset_ids'] ?? []),
            [(string) ($session['observed_asset_id'] ?? '')]
        ))));
    }

    public static function matches_asset(array $asset, array $session): bool {
        if (empty($asset['id']) || empty($session['tag']) ||
            ($asset['live_stream_id'] ?? '') !== ($session['stream_id'] ?? '') ||
            (int) ($asset['created_at'] ?? 0) < (int) $session['started'] - 5) return false;
        return in_array($asset['id'], self::observed_ids($session), true) ||
            ($asset['passthrough'] ?? '') === $session['tag'];
    }

    private static function remember_asset(int $client_id, array $session, array $asset): array {
        $updated = $session;
        $updated['observed_asset_ids'] = array_values(array_unique(array_merge(self::observed_ids($session), [$asset['id']])));
        $created = (int) $asset['created_at'];
        $updated['first_asset_started'] = min((int) ($session['first_asset_started'] ?? $created), $created);
        if ($updated !== $session) update_post_meta($client_id, self::META_SESSION, $updated, $session);
        return self::session($client_id);
    }

    public static function observe_active_asset(int $client_id, array $session, array $stream, array $asset): array {
        if (($session['state'] ?? '') !== 'pending' ||
            empty($session['tag']) || ($stream['status'] ?? '') !== 'active' ||
            ($stream['passthrough'] ?? '') !== $session['tag'] || empty($asset['id']) ||
            ($stream['active_asset_id'] ?? '') !== $asset['id'] ||
            ($asset['live_stream_id'] ?? '') !== ($session['stream_id'] ?? '') ||
            (int) ($asset['created_at'] ?? 0) < (int) $session['started'] - 5) return $session;
        return self::remember_asset($client_id, $session, $asset);
    }

    /** Record newly created Mux IDs while the channel still carries our session marker.
     * The IDs are candidates, not verified recordings, until their asset details are checked.
     */
    public static function capture_recent_assets(int $client_id, array $session, array $stream): array {
        if (($session['state'] ?? '') !== 'pending' || !isset($session['previous_asset_ids']) ||
            empty($session['tag']) || ($stream['passthrough'] ?? '') !== $session['tag'] ||
            !Live_Scheduler::owns_broadcast($client_id)) return $session;
        $recent = array_filter((array) ($stream['recent_asset_ids'] ?? []), 'is_string');
        $new_ids = array_diff($recent, $session['previous_asset_ids']);
        $updated = $session;
        $updated['candidate_asset_ids'] = array_values(array_unique(array_merge(
            (array) ($session['candidate_asset_ids'] ?? []), $new_ids
        )));
        if ($updated !== $session) update_post_meta($client_id, self::META_SESSION, $updated, $session);
        return self::session($client_id);
    }

    /** Return null on an unresolved candidate; never publish only part of a service. */
    private static function resolve_recent_assets(int $client_id, array $session): ?array {
        foreach (array_diff((array) ($session['candidate_asset_ids'] ?? []), self::observed_ids($session)) as $id) {
            if (in_array($id, (array) ($session['ignored_candidate_ids'] ?? []), true)) continue;
            $asset = Asset_Service::get_asset_raw($id);
            if (is_wp_error($asset) || ($asset['id'] ?? '') !== $id ||
                ($asset['live_stream_id'] ?? '') !== ($session['stream_id'] ?? '') ||
                empty($asset['created_at'])) return null;
            if ((int) $asset['created_at'] < (int) $session['started']) {
                // A historical recording is not part of this newly prepared service.
                $updated = $session;
                $updated['ignored_candidate_ids'] = array_values(array_unique(array_merge(
                    (array) ($session['ignored_candidate_ids'] ?? []), [$id]
                )));
                update_post_meta($client_id, self::META_SESSION, $updated, $session);
                $next = self::session($client_id);
            } else {
                $next = self::remember_asset($client_id, $session, $asset);
            }
            if (($next['tag'] ?? '') !== ($session['tag'] ?? '') || ($next['state'] ?? '') !== 'pending') return null;
            $session = $next;
        }
        // If another request added candidates while we were reading, retry next time.
        $unresolved = array_diff((array) ($session['candidate_asset_ids'] ?? []), self::observed_ids($session),
            (array) ($session['ignored_candidate_ids'] ?? []));
        return $unresolved ? null : $session;
    }

    public static function check_recording(int $client_id, string $tag, int $attempt): void {
        $session = self::session($client_id);
        if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
        if (get_post_type($client_id) !== CPT_Client::POST_TYPE || get_post_status($client_id) !== 'publish') {
            self::finish($client_id, $session, 'review');
            return;
        }
        // Queue the next check before network calls so a failed request doesn't strand the replay.
        if ($attempt >= self::MAX_CHECKS && Live_Scheduler::owns_broadcast($client_id)) $attempt = 0;
        if ($attempt >= self::MAX_CHECKS || !self::schedule($client_id, $tag, $attempt + 1, 180)) {
            if (!Live_Scheduler::owns_broadcast($client_id)) self::finish($client_id, $session, 'review');
            return;
        }

        if (Live_Scheduler::owns_broadcast($client_id)) {
            $stream = Live_Service::get_live_stream($session['stream_id']);
            if (!is_wp_error($stream)) {
                $session = self::capture_recent_assets($client_id, $session, $stream);
                if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
            }
            if (!is_wp_error($stream) && ($stream['status'] ?? '') === 'active' &&
                ($stream['passthrough'] ?? '') === $tag && !empty($stream['active_asset_id'])) {
                $active = Asset_Service::get_asset_raw((string) $stream['active_asset_id']);
                if (!is_wp_error($active)) {
                    $session = self::observe_active_asset($client_id, $session, $stream, $active);
                    if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
                }
            }
        }

        $session = self::resolve_recent_assets($client_id, $session);
        if ($session === null || ($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;

        $scan_key = 'kcfh_replay_scan_' . md5($tag);
        $service_open = Live_Scheduler::owns_broadcast($client_id);
        $scan = get_transient($scan_key);
        // Restart a scan begun during the service: new parts may have appeared
        // ahead of its cursor before the scheduler released the channel.
        if (is_array($scan) && ($scan['service_open'] ?? true) !== $service_open) $scan = false;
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
                if (!self::matches_asset($asset, $session)) continue;
                $matches[$asset['id']] = $asset;
            }
            $cursor = (string) ($result['next_cursor'] ?? '');
            if ($cursor === '') break;
        }
        if ($cursor !== '') {
            set_transient($scan_key, ['cursor' => $cursor, 'matches' => $matches, 'service_open' => $service_open], 3600);
            return;
        }
        delete_transient($scan_key);
        // Keep every verified part, even when Mux finalises one during a disconnect.
        foreach ($matches as $asset) {
            $session = self::remember_asset($client_id, $session, $asset);
            if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
        }
        // The scheduler, not Mux asset readiness, decides when a service ends.
        if ($service_open || Live_Scheduler::owns_broadcast($client_id)) return;
        $ids = self::observed_ids($session);
        if (count($ids) > 1) {
            self::finish($client_id, $session, 'review');
            return;
        }
        if ($ids) self::complete_recording($client_id, $session, $ids[0]);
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
        if (is_wp_error($saved) && !in_array($saved->get_error_code(), ['kcfh_replay_busy', 'kcfh_replay_stale', 'kcfh_service_open'], true)) {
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
