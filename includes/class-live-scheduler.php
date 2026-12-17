<?php
namespace KCFH\Streaming;

if (!defined('ABSPATH')) exit;

final class Live_Scheduler {
    const HOOK_START = 'kcfh_set_live_at';
    const HOOK_ARM = 'kcfh_arm_scheduled_stream';
    const LEAD_SECONDS = 1800;
    const HOOK_END = 'kcfh_unset_live_at';
    const HOOK_TICK = 'kcfh_live_tick';
    const OPT_TIMEOUT_MINUTES = 'kcfh_live_timeout_minutes';
    const DEFAULT_TIMEOUT_MINUTES = 180;
    const MAX_TIMEOUT_MINUTES = 720;
    private const OPT_TIMEOUT_LOCKOUT = 'kcfh_live_timeout_lockout';
    private const OPT_OPERATOR_PAUSE = 'kcfh_live_operator_pause';
    private const OPT_PREPARED_CLIENT = 'kcfh_prepared_live_client_id';
    private const SUPPRESSED = '_kcfh_live_manually_unset_window';

    public static function bootstrap(): void {
        add_action(self::HOOK_START, [self::class, 'handle_start']);
        add_action(self::HOOK_ARM, [self::class, 'handle_arm']);
        add_action(self::HOOK_END, [self::class, 'handle_end']);
        add_action(self::HOOK_TICK, [self::class, 'handle_tick']);
        add_filter('cron_schedules', static function ($schedules) {
            $schedules['five_minutes'] = ['interval' => 300, 'display' => 'Every five minutes'];
            return $schedules;
        });
        if (!wp_next_scheduled(self::HOOK_TICK)) {
            wp_schedule_event(time() + 120, 'five_minutes', self::HOOK_TICK);
        }
    }

    public static function reschedule_for_client($post_id, $startUtc, $endUtc): void {
        $post_id = (int) $post_id;
        wp_clear_scheduled_hook(self::HOOK_START, [$post_id]);
        wp_clear_scheduled_hook(self::HOOK_ARM, [$post_id]);
        wp_clear_scheduled_hook(self::HOOK_END, [$post_id]);
        $now = time();
        if ($startUtc > $now) self::defer_live_selection($post_id);
        if ($endUtc && $endUtc <= $now) {
            self::handle_end($post_id);
            return;
        }
        if ($startUtc > $now) wp_schedule_single_event($startUtc, self::HOOK_START, [$post_id]);
        if ($endUtc > $now) wp_schedule_single_event($endUtc, self::HOOK_END, [$post_id]);
        if ($startUtc > $now + self::LEAD_SECONDS) {
            wp_schedule_single_event($startUtc - self::LEAD_SECONDS, self::HOOK_ARM, [$post_id]);
        } elseif ($startUtc > $now) {
            self::handle_arm($post_id);
        }
        if ($startUtc && $startUtc <= $now) self::handle_start($post_id);
    }

    private static function window(int $id): array {
        return [
            (int) get_post_meta($id, CPT_Client::META_START_AT, true),
            (int) get_post_meta($id, CPT_Client::META_END_AT, true),
        ];
    }

    public static function has_ended(int $id): bool {
        $end = (int) get_post_meta($id, CPT_Client::META_END_AT, true);
        return $end > 0 && $end <= time();
    }

    /** Admin display only; an expired broadcast can still own the slot while its stop is retried. */
    public static function displayed_live_client(): int {
        $id = (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0);
        return $id > 0 && !self::has_ended($id) &&
            !self::timeout_requires_restart(Streaming_Settings::get_live_stream_id()) ? $id : 0;
    }

    /** Check the one shared channel. Back-to-back windows do not overlap. */
    public static function booking_conflict(int $id, int $start, int $end): array {
        if (!$start || ($end && $end <= time())) return [];
        $warning = [];
        foreach (self::client_ids() as $other) {
            $other = (int) $other;
            if ($other === $id || get_post_status($other) !== 'publish') continue;
            [$other_start, $other_end] = self::window($other);
            if (!$other_start || ($other_end && $other_end <= time())) continue;
            if (($end && $other_start >= $end) || ($other_end && $other_end <= $start)) continue;
            if (($end && $other_end) || $start === $other_start ||
                ($other_end && $other_start <= $start) || ($end && $start <= $other_start)) {
                return ['client' => $other, 'blocking' => true];
            }
            // An earlier open-ended booking has no guaranteed handover. Ignore
            // old open-ended records unless they still own the shared channel.
            $earlier = min($start, $other_start);
            if (!$warning && ($earlier >= time() || self::owns_broadcast($other) ||
                wp_date('Y-m-d', $start) === wp_date('Y-m-d', $other_start))) {
                $warning = ['client' => $other, 'blocking' => false];
            }
        }
        return $warning;
    }

    private static function eligible(int $id): bool {
        [$start, $end] = self::window($id);
        $now = time();
        return $start && $start <= $now && (!$end || $end > $now)
            && get_post_meta($id, self::SUPPRESSED, true) !== "$start:$end";
    }

    public static function handle_start($post_id): void {
        $result = self::select_live_client((int) $post_id, false);
        if (is_wp_error($result)) error_log('[KCFH] Scheduled start: ' . $result->get_error_code());
    }

    public static function handle_arm($post_id): void {
        if (self::broadcast_owner()) return;
        $candidates = array_values(array_filter(self::client_ids(), [self::class, 'within_lead_window']));
        if (!$candidates) return;
        usort($candidates, static function ($a, $b) { return self::window((int) $a)[0] <=> self::window((int) $b)[0]; });
        $next = (int) $candidates[0];
        if (isset($candidates[1]) && self::window($next)[0] === self::window((int) $candidates[1])[0]) return;
        if ($next !== (int) $post_id) return;
        $result = self::select_live_client($next, false, true);
        if (is_wp_error($result)) error_log('[KCFH] Scheduled stream setup: ' . $result->get_error_code());
    }

    private static function within_lead_window(int $id): bool {
        [$start, $end] = self::window($id);
        $now = time();
        return $start > $now && $start <= $now + self::LEAD_SECONDS && (!$end || $end > $now) &&
            get_post_meta($id, self::SUPPRESSED, true) !== "$start:$end";
    }

    private static function client_ids(): array {
        return get_posts([
            'post_type' => CPT_Client::POST_TYPE, 'post_status' => 'publish',
            'fields' => 'ids', 'posts_per_page' => -1, 'no_found_rows' => true,
        ]);
    }

    public static function timeout_minutes(): int {
        $minutes = (int) get_option(self::OPT_TIMEOUT_MINUTES, self::DEFAULT_TIMEOUT_MINUTES);
        return $minutes >= 1 && $minutes <= self::MAX_TIMEOUT_MINUTES ? $minutes : self::DEFAULT_TIMEOUT_MINUTES;
    }

    public static function timeout_requires_restart(string $stream_id): bool {
        return $stream_id !== '' && get_option(self::OPT_TIMEOUT_LOCKOUT, '') === $stream_id;
    }

    public static function manually_disabled(string $stream_id): bool {
        return $stream_id !== '' && get_option(self::OPT_OPERATOR_PAUSE, '') === $stream_id;
    }

    public static function set_mux_ingest(string $stream_id, bool $enable, bool $confirm_active_stop = false) {
        if (!VOD_Assignment::acquire_lock()) return new \WP_Error('kcfh_live_busy', 'Another stream update is in progress. Try again shortly.');
        try {
            if ($stream_id === '' || $stream_id !== Streaming_Settings::get_live_stream_id()) {
                return new \WP_Error('kcfh_stream_changed', 'The configured Mux stream changed. Reload the Dashboard and try again.');
            }
            $stream = Live_Service::get_live_stream($stream_id);
            $status = is_array($stream) ? ($stream['status'] ?? '') : '';
            if (!in_array($status, ['disabled', 'idle', 'active'], true)) {
                return new \WP_Error('kcfh_mux_status', 'Could not verify the Mux stream status. No change was sent.');
            }
            $owner = self::broadcast_owner();
            $session = $owner ? Live_Flip_Service::session($owner) : [];
            $owns_stream = $owner && ($session['stream_id'] ?? '') === $stream_id;
            if ($enable) {
                if ($status !== 'disabled' && !($status === 'idle' && self::manually_disabled($stream_id))) {
                    return new \WP_Error('kcfh_mux_enable', 'Mux is already enabled, or has not confirmed the previous stop yet.');
                }
                if ($status === 'disabled') {
                    $result = Live_Service::enable_live_stream($stream_id);
                    if (is_wp_error($result)) return new \WP_Error('kcfh_mux_enable', 'Mux did not confirm that the stream was enabled. Check the status and retry.');
                }
                if ($owns_stream && ($status === 'disabled' || self::manually_disabled($stream_id))) {
                    self::release_selection($owner);
                }
                if (self::manually_disabled($stream_id)) delete_option(self::OPT_OPERATOR_PAUSE);
                if (self::timeout_requires_restart($stream_id)) delete_option(self::OPT_TIMEOUT_LOCKOUT);
                return true;
            }

            if (in_array($status, ['idle', 'active'], true) && !$confirm_active_stop) {
                return new \WP_Error('kcfh_mux_confirm', 'Confirm that disabling the stream ends any active broadcast.');
            }
            update_option(self::OPT_OPERATOR_PAUSE, $stream_id, false);
            if (!self::manually_disabled($stream_id)) {
                return new \WP_Error('kcfh_mux_pause', 'Could not save the manual pause. No change was sent.');
            }
            if ($owns_stream) $session = Live_Flip_Service::capture_recent_assets($owner, $session, $stream);
            if ($owns_stream && $status === 'active' && !empty($stream['active_asset_id'])) {
                $asset = Asset_Service::get_asset_raw((string) $stream['active_asset_id']);
                if (!is_wp_error($asset)) Live_Flip_Service::observe_active_asset($owner, $session, $stream, $asset);
            }
            if ($status !== 'disabled' && is_wp_error(Live_Service::disable_live_stream($stream_id))) {
                return new \WP_Error('kcfh_mux_disable', 'Mux did not confirm that the stream stopped. Automatic starts are paused; check the status and retry.');
            }
            if ($owns_stream) self::release_selection($owner);
            return true;
        } finally {
            VOD_Assignment::release_lock();
        }
    }

    /** Serialise configuration changes with service preparation and shutdown. */
    public static function configure_reconnect_window(string $stream_id, int $seconds) {
        if (!VOD_Assignment::acquire_lock()) return new \WP_Error('kcfh_live_busy', 'Another stream update is in progress. Try again shortly.');
        try {
            if ($stream_id === '' || $stream_id !== Streaming_Settings::get_live_stream_id()) {
                return new \WP_Error('kcfh_stream_changed', 'The configured Mux channel is missing or changed. Reload Live Settings.');
            }
            if (!Streaming_Settings::save_reconnect_window($seconds)) {
                return new \WP_Error('kcfh_reconnect_save', 'Could not save the requested reconnect window.');
            }
            if (self::broadcast_owner()) {
                return new \WP_Error('kcfh_reconnect_deferred', 'Desired setting saved. Mux was not changed because a service is reserved. The setting will be applied during the next new service preparation.');
            }
            return Live_Service::synchronise_reconnect_window($stream_id, $seconds);
        } finally {
            VOD_Assignment::release_lock();
        }
    }

    public static function prepared_client(): int {
        return (int) get_option(self::OPT_PREPARED_CLIENT, 0);
    }

    public static function is_waiting_for_scheduled_start(int $id): bool {
        return self::prepared_client() === $id && self::eligible($id)
            && !self::timeout_requires_restart(Streaming_Settings::get_live_stream_id());
    }

    private static function defer_live_selection(int $id): void {
        if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id || !VOD_Assignment::acquire_lock()) return;
        try {
            if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id || self::window($id)[0] <= time()) return;
            // Keep the broadcast and its stop/replay tracking intact, without suppressing the new start.
            if (!self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $id, false);
            update_option(Admin_UI::OPT_LIVE_CLIENT, 0);
        } finally {
            VOD_Assignment::release_lock();
        }
    }

    public static function unset_live_client(int $expected_client = 0) {
        if (!VOD_Assignment::acquire_lock()) {
            return new \WP_Error('kcfh_live_busy', 'Another live selection is running. Try again shortly.');
        }
        try {
            $current = (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0);
            if (!$current || ($expected_client && $current !== $expected_client)) return true;
            if (!self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $current, false);
            if (self::window($current)[0] > time()) {
                update_option(Admin_UI::OPT_LIVE_CLIENT, 0);
            } else {
                self::hide_selection_for_window($current);
            }
            if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) === $current) {
                return new \WP_Error('kcfh_live_write', 'WordPress could not clear the live selection. Try again.');
            }
            return true;
        } finally {
            VOD_Assignment::release_lock();
        }
    }

    public static function select_live_client(int $id, bool $manual = true, bool $prepare_only = false) {
        if ($id === 0 && $manual) return self::unset_live_client();
        if (!VOD_Assignment::acquire_lock()) {
            return new \WP_Error('kcfh_live_busy', 'Another live selection is running. Try again shortly.');
        }
        try {
            $current = (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0);
            $prepared = self::prepared_client();
            if ($id < 1 || get_post_type($id) !== CPT_Client::POST_TYPE || get_post_status($id) !== 'publish') {
                return new \WP_Error('kcfh_live_client', 'Select a published streaming client.');
            }
            [$start, $end] = self::window($id);
            if ($end && $end <= time()) {
                return $manual ? new \WP_Error('kcfh_live_window', 'This service has already passed its scheduled end. Change or remove the end time before going live.') : true;
            }
            $stream_id = Streaming_Settings::get_live_stream_id();
            if (self::manually_disabled($stream_id)) {
                return $manual ? new \WP_Error('kcfh_mux_paused', 'The Mux stream is manually disabled. Use Enable Live on the Dashboard first.') : true;
            }
            $needs_restart = self::timeout_requires_restart($stream_id);
            if (!$manual && ($prepare_only ? !self::within_lead_window($id) : ($needs_restart || !self::eligible($id)))) return true;
            if ($prepared && $prepared !== $id) {
                return $manual ? new \WP_Error('kcfh_live_reserved', 'The shared stream is prepared for another client. Finish that broadcast or cancel its preparation first.') : true;
            }
            if ($current && $current !== $id) {
                return $manual ? new \WP_Error('kcfh_live_reserved', 'The shared stream is live for another client.') : true;
            }

            $session = Live_Flip_Service::session($id);
            if ($needs_restart && ($session['state'] ?? '') === 'pending') {
                return new \WP_Error('kcfh_replay_pending', 'Wait for this client’s recording to finish processing before preparing another broadcast for the same client.');
            }
            $already_prepared = !$needs_restart && ($prepared === $id || $current === $id) &&
                ($session['state'] ?? '') === 'pending' && ($session['stream_id'] ?? '') === $stream_id;
            if (!$already_prepared) {
                $started = time();
                $tag = 'kcfh-' . $id . '-' . wp_generate_uuid4();
                $configured = Live_Service::refresh_for_client($id, $tag);
                if (is_wp_error($configured)) return $configured;
                if (!Live_Flip_Service::begin($id, $stream_id, $tag, $started, $configured['kcfh_previous_asset_ids'] ?? null)) {
                    return new \WP_Error('kcfh_live_schedule', 'Mux was configured, but WordPress could not queue the replay check. Do not start the encoder; retry first.');
                }
                update_option(self::OPT_PREPARED_CLIENT, $id, false);
                if (self::prepared_client() !== $id) {
                    return new \WP_Error('kcfh_live_write', 'WordPress could not save the stream preparation. Do not start the encoder; retry first.');
                }
            }
            delete_post_meta($id, self::SUPPRESSED);
            if ($needs_restart) delete_option(self::OPT_TIMEOUT_LOCKOUT);
            if ($prepare_only || ($start && $start > time())) return true;
            if ($already_prepared && $current !== $id) {
                $stream = Live_Service::get_live_stream($stream_id);
                if (is_wp_error($stream)) return $stream;
                $asset_id = $stream['active_asset_id'] ?? '';
                if (($stream['status'] ?? '') === 'active' && is_string($asset_id) && $asset_id !== '') {
                    $asset = Asset_Service::get_asset_raw($asset_id);
                    if (is_wp_error($asset)) return $asset;
                    $tag = $session['tag'] ?? '';
                    $session = Live_Flip_Service::observe_active_asset($id, $session, $stream, $asset);
                    $verified = ($session['tag'] ?? '') === $tag && ($session['state'] ?? '') === 'pending'
                        && ($asset['id'] ?? '') === $asset_id && Live_Flip_Service::matches_asset($asset, $session);
                } else {
                    $verified = ($stream['status'] ?? '') === 'idle' && $asset_id === '' &&
                        !empty($session['tag']) && ($stream['passthrough'] ?? '') === $session['tag'];
                }
                if (!$verified) {
                    return new \WP_Error('kcfh_live_unverified', 'Mux has not confirmed the prepared broadcast for this client yet. Check the encoder and Mux stream status.');
                }
            }
            // Checking Mux can take time; do not open a window that ended in the meantime.
            if (self::has_ended($id)) {
                return $manual ? new \WP_Error('kcfh_live_window', 'This service ended before it could go live. Change or remove the end time first.') : true;
            }
            update_option(Admin_UI::OPT_LIVE_CLIENT, $id);
            if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id) {
                return new \WP_Error('kcfh_live_write', 'WordPress could not save the live selection.');
            }
            return true;
        } finally {
            VOD_Assignment::release_lock();
        }
    }

    public static function handle_end($post_id): void {
        $id = (int) $post_id;
        if ($id > 0 && $id === self::broadcast_owner()) self::check_broadcast_stop(false);
    }

    /** Called only after verified replay assignment, while the live/replay lock is held. */
    public static function close_replayed_selection(int $id): void {
        if (self::broadcast_owner() === $id) self::release_selection($id);
    }

    private static function hide_selection_for_window(int $id): void {
        [$start, $end] = self::window($id);
        update_post_meta($id, self::SUPPRESSED, "$start:$end");
        if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) === $id) update_option(Admin_UI::OPT_LIVE_CLIENT, 0);
    }

    private static function release_selection(int $id): void {
        self::hide_selection_for_window($id);
        if (self::prepared_client() === $id) delete_option(self::OPT_PREPARED_CLIENT);
    }

    private static function broadcast_owner(): int {
        return self::prepared_client() ?: (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0);
    }

    public static function owns_broadcast(int $id): bool {
        return $id > 0 && self::broadcast_owner() === $id;
    }

    public static function cancel_preparation(int $id) {
        if (!VOD_Assignment::acquire_lock()) return new \WP_Error('kcfh_live_busy', 'Try again shortly.');
        try {
            if ($id !== self::prepared_client() || (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0)) return true;
            $stream = Live_Service::get_live_stream(Streaming_Settings::get_live_stream_id());
            if (is_wp_error($stream)) return $stream;
            if (!in_array($stream['status'] ?? '', ['idle', 'disabled'], true) || !empty($stream['active_asset_id'])) {
                return new \WP_Error('kcfh_live_active', 'Stop the encoder and wait for Mux to finish before cancelling preparation.');
            }
            self::release_selection($id);
            return true;
        } finally {
            VOD_Assignment::release_lock();
        }
    }

    private static function explicitly_unset(int $id): bool {
        [$start, $end] = self::window($id);
        return (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id &&
            get_post_meta($id, self::SUPPRESSED, true) === "$start:$end";
    }

    private static function check_broadcast_stop(bool $allow_fallback): void {
        $owner = self::broadcast_owner();
        if (!$owner) return;
        [, $end] = self::window($owner);
        if (($end && $end > time() && !self::explicitly_unset($owner)) || (!$end && !$allow_fallback)) return;
        if (!VOD_Assignment::acquire_lock()) return;
        try {
            if ($owner !== self::broadcast_owner()) return;
            [, $end] = self::window($owner);
            if (($end && $end > time() && !self::explicitly_unset($owner)) || (!$end && !$allow_fallback)) return;
            $before_end = $end && $end > time();
            if ($end && !$before_end && !self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $owner, false);
            if ($end && !$before_end && self::prepared_client() === $owner) self::hide_selection_for_window($owner);
            if (!Streaming_Settings::has_mux_credentials()) return;
            $stream_id = Streaming_Settings::get_live_stream_id();
            $session = Live_Flip_Service::session($owner);
            $tag = $session['tag'] ?? '';
            if ($stream_id === '' || $tag === '' || ($session['stream_id'] ?? '') !== $stream_id) return;
            $stream = Live_Service::get_live_stream($stream_id);
            if (is_wp_error($stream)) return;
            $session = Live_Flip_Service::capture_recent_assets($owner, $session, $stream);
            if (($session['tag'] ?? '') !== $tag) return;
            if (($stream['status'] ?? '') === 'disabled' && empty($stream['active_asset_id'])) {
                self::release_selection($owner);
                return;
            }
            $asset_id = $stream['active_asset_id'] ?? '';
            // The existing Unset Live action hides public viewing immediately.
            // Once Mux is idle, permit replay without waiting for a future end.
            if ($before_end) {
                if (($stream['status'] ?? '') === 'idle' && empty($asset_id) &&
                    ($stream['passthrough'] ?? '') === $tag && self::explicitly_unset($owner)) {
                    self::release_selection($owner);
                }
                return;
            }
            // An open-ended service keeps its original timeout across recording parts.
            $first_started = (int) ($session['first_asset_started'] ?? 0);
            if (!$end && ($stream['status'] ?? '') === 'idle' && empty($asset_id) &&
                ($stream['passthrough'] ?? '') === $tag) {
                if (self::explicitly_unset($owner) || ($first_started && time() - $first_started >= self::timeout_minutes() * 60)) {
                    self::release_selection($owner);
                }
                return;
            }
            if (!is_string($asset_id) || $asset_id === '' || ($stream['status'] ?? '') !== 'active') {
                if ($end && ($stream['status'] ?? '') === 'idle' && empty($stream['active_asset_id']) &&
                    ($stream['passthrough'] ?? '') === $tag) {
                    // Even if no encoder started, close this prepared stream at the scheduled end.
                    if (!is_wp_error(Live_Service::disable_live_stream($stream_id))) self::release_selection($owner);
                }
                return;
            }
            $asset = Asset_Service::get_asset_raw($asset_id);
            if (is_wp_error($asset) || ($asset['id'] ?? '') !== $asset_id) return;
            $session = Live_Flip_Service::observe_active_asset($owner, $session, $stream, $asset);
            if (($session['tag'] ?? '') !== $tag || !Live_Flip_Service::matches_asset($asset, $session)) return;
            if (!$end) {
                $created_at = filter_var($session['first_asset_started'] ?? $asset['created_at'] ?? null, FILTER_VALIDATE_INT);
                if (!$created_at || $created_at < 0 || time() - $created_at < self::timeout_minutes() * 60) return;
            }
            $latest = Live_Service::get_live_stream($stream_id);
            if (is_wp_error($latest) || ($latest['status'] ?? '') !== 'active' ||
                ($latest['active_asset_id'] ?? '') !== $asset_id) return;

            if (!$end) {
                // Persist the lockout before sending the stop, in case the response is lost.
                update_option(self::OPT_TIMEOUT_LOCKOUT, $stream_id, false);
                if (!self::timeout_requires_restart($stream_id)) return;
                // Close public playback at the verified deadline, even if Mux's response
                // is delayed or lost. Keep the owner reserved so the next tick can retry.
                if (!self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $owner, false);
                if (self::prepared_client() === $owner) self::hide_selection_for_window($owner);
            }
            $stopped = Live_Service::disable_live_stream($stream_id);
            if (is_wp_error($stopped)) {
                error_log('[KCFH] Broadcast stop: Mux stop not confirmed; will retry on the next tick.');
                return;
            }
            // Keep the replay session pending so the existing verifier can assign the recording.
            self::release_selection($owner);
        } finally {
            VOD_Assignment::release_lock();
        }
    }

    public static function handle_tick(): void {
        $stream_id = Streaming_Settings::get_live_stream_id();
        $live_client = (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0);
        if ($live_client && self::window($live_client)[0] > time()) self::defer_live_selection($live_client);
        self::check_broadcast_stop(true);
        if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0)) return;
        $prepared = self::prepared_client();
        if ($prepared) {
            if (self::eligible($prepared)) self::handle_start($prepared);
            return;
        }
        $ids = self::client_ids();
        $eligible = array_values(array_filter($ids, [self::class, 'eligible']));
        if (count($eligible) === 1 && !self::timeout_requires_restart($stream_id)) {
            self::handle_start($eligible[0]);
            return;
        }
        if ($eligible && !self::timeout_requires_restart($stream_id)) return;
        $upcoming = array_values(array_filter($ids, [self::class, 'within_lead_window']));
        if ($upcoming) {
            usort($upcoming, static function ($a, $b) { return self::window((int) $a)[0] <=> self::window((int) $b)[0]; });
            self::handle_arm($upcoming[0]);
        }
    }
}
