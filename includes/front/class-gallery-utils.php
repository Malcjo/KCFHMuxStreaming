<?php
namespace KCFH\STREAMING;

if (!defined('ABSPATH')) { exit; }

/**
 * Small shared helpers used by gallery classes.
 */
class Gallery_Utils
{
    public static function is_public_client($client): bool
    {
        return $client instanceof \WP_Post
            && $client->post_type === \KCFH\Streaming\CPT_Client::POST_TYPE
            && $client->post_status === 'publish'
            && $client->post_password === ''
            && in_array(get_post_meta($client->ID, '_kcfh_show_in_gallery', true), ['1', 'on', 'true'], true);
    }

    public static function public_player_state($client): array
    {
        $unavailable = ['state' => 'unavailable', 'ready' => false];
        if (!self::is_public_client($client)) return $unavailable;
        $client_id = (int) $client->ID;
        $session = Live_Flip_Service::session($client_id);
        $state = $session['state'] ?? '';
        $start = (int) get_post_meta($client_id, CPT_Client::META_START_AT, true);
        $end = (int) get_post_meta($client_id, CPT_Client::META_END_AT, true);
        $live_id = (int) get_option('kcfh_live_client_id', 0);
        if ($start && $start > time()) {
            return ['state' => 'upcoming', 'ready' => false];
        }
        $live_playback = trim((string) get_option('kcfh_live_playback_id', ''));
        $timed_out = Live_Scheduler::timeout_requires_restart((string) ($session['stream_id'] ?? ''));
        if (!$timed_out && $state !== 'ready' && $live_id === $client_id && $live_playback !== '' && (!$end || $end > time())) {
            return ['state' => 'live', 'ready' => false, 'playback_id' => $live_playback];
        }
        if ($state === 'pending') {
            // A prepared session is also pending before WordPress opens the live player.
            $waiting = $live_id !== $client_id && Live_Scheduler::is_waiting_for_scheduled_start($client_id);
            return ['state' => $waiting ? 'upcoming' : 'processing', 'ready' => false];
        }
        if ($state === 'review') return $unavailable;
        $replay = (string) get_post_meta($client_id, '_kcfh_playback_id', true);
        if ($state === 'ready' && ($replay !== ($session['playback_id'] ?? '') ||
            get_post_meta($client_id, '_kcfh_asset_id', true) !== ($session['asset_id'] ?? ''))) {
            return $unavailable;
        }
        if ($replay !== '') return ['state' => 'ready', 'ready' => true, 'playback_id' => $replay];
        return $unavailable;
    }

    public static function public_live_only_state(): array
    {
        $client_id = (int) get_option('kcfh_live_client_id', 0);
        if ($client_id > 0) {
            $state = self::public_player_state(get_post($client_id));
            if ($state['state'] === 'live') return $state;
        }
        // Never advertise a recorded playback ID through the live-only shortcode.
        return ['state' => 'unavailable', 'ready' => false];
    }
    /**
     * Works on most setups; keeps existing query minus kcfh_client.
     */
    public static function current_page_url(): string
    {
        $scheme = is_ssl() ? 'https://' : 'http://';
        $host   = $_SERVER['HTTP_HOST'] ?? '';
        $uri    = $_SERVER['REQUEST_URI'] ?? '';

        $url = $scheme . $host . $uri;

        return remove_query_arg('kcfh_client', $url);
    }

    /**
     * Decide playback for a client:
     * - If this is the live client and global live playback exists, use live.
     * - Else use VOD playback from client meta.
     *
     * @return array|null ['playback_id' => string, 'is_live' => bool] or null
     */
    public static function determine_playback_for_client(int $client_id): ?array
    {
        $state = self::public_player_state(get_post($client_id));
        return isset($state['playback_id'])
            ? ['playback_id' => $state['playback_id'], 'is_live' => $state['state'] === 'live']
            : null;
    }
}
