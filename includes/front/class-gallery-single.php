<?php
namespace KCFH\Streaming;

if (!defined('ABSPATH')) exit;

final class Gallery_Single {
    public static function render_single_view(string $slug): string {
        $client = get_page_by_path(sanitize_title($slug), OBJECT, CPT_Client::POST_TYPE);
        if (!Gallery_Utils::is_public_client($client)) {
            return '<p class="kcfh-empty">Video unavailable for this client.</p>';
        }
        $state = Gallery_Utils::public_player_state($client);
        $client_id = (int) $client->ID;
        $dob = get_post_meta($client_id, '_kcfh_dob', true);
        $dod = get_post_meta($client_id, '_kcfh_dod', true);
        ob_start();
        ?>
        <div class="kcfh-single">
            <a class="kcfh-back" href="<?php echo esc_url(remove_query_arg('kcfh_client')); ?>">&larr; Back</a>
            <h2 class="kcfh-single-title"><?php echo esc_html(get_the_title($client)); ?></h2>
            <?php if ($dob || $dod): ?>
                <p class="kcfh-single-dates"><?php echo esc_html(trim("$dob – $dod", " – ")); ?></p>
            <?php endif; ?>
            <?php echo self::render_player($state, Live_Flip_Service::AJAX_CHECK, $client_id); ?>
        </div>
        <?php
        return ob_get_clean();
    }

    public static function render_player(array $state, string $ajax_action, int $client_id, string $unavailable_message = 'Video is not available.'): string {
        $messages = [
            'upcoming' => 'Stream starting soon',
            'processing' => 'Preparing replay…',
            'live' => 'Connecting to the live stream…',
            'ready' => 'Loading replay…',
            'unavailable' => $unavailable_message,
        ];
        $message = $messages[$state['state']] ?? $messages['unavailable'];
        ob_start();
        ?>
            <script type="module" src="https://cdn.jsdelivr.net/npm/@mux/mux-player"></script>
            <div class="kcfh-player-stage"
                 data-initial-status="<?php echo esc_attr(wp_json_encode($state)); ?>"
                 data-messages="<?php echo esc_attr(wp_json_encode($messages)); ?>"
                 data-client-id="<?php echo esc_attr((string) $client_id); ?>"
                 data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
                 data-ajax-action="<?php echo esc_attr($ajax_action); ?>">
                <p class="kcfh-player-message" data-kcfh-status role="status"><?php echo esc_html($message); ?></p>
            </div>
        <script>
        (() => {
            const wrapper = document.currentScript?.previousElementSibling;
            if (!wrapper?.matches('.kcfh-player-stage')) return;
            const statusMessage = wrapper.querySelector('[data-kcfh-status]');
            const messages = JSON.parse(wrapper.dataset.messages);
            const pollUrl = new URL(wrapper.dataset.ajaxUrl);
            pollUrl.searchParams.set('action', wrapper.dataset.ajaxAction);
            if (wrapper.dataset.clientId !== '0') pollUrl.searchParams.set('client_id', wrapper.dataset.clientId);
            let requestRunning = false;
            let currentState = '';
            let lastPoll = 0;

            function showMessage(message) {
                if (statusMessage.textContent !== message) statusMessage.textContent = message;
                statusMessage.hidden = false;
            }

            function render(status) {
                const player = wrapper.querySelector('mux-player');
                currentState = status.state;
                const playback = typeof status.playback_id === 'string' ? status.playback_id : '';
                if (!playback || !['live', 'ready'].includes(status.state)) {
                    if (player) player.remove();
                    showMessage(messages[status.state] || messages.unavailable);
                    return;
                }
                const streamType = status.state === 'live' ? 'live' : 'on-demand';
                if (!player || player.getAttribute('stream-type') !== streamType ||
                    player.getAttribute('playback-id') !== playback) {
                    const next = document.createElement('mux-player');
                    next.setAttribute('stream-type', streamType);
                    next.setAttribute('playback-id', playback);
                    next.setAttribute('playsinline', '');
                    next.setAttribute('crossorigin', '');
                    next.setAttribute('default-hidden-captions', '');
                    next.setAttribute('thumbnail-time', '2');
                    next.className = 'kcfh-stage-player kcfh-stage-player-loading';
                    showMessage(messages[status.state]);
                    const reveal = () => {
                        if (wrapper.querySelector('mux-player') !== next) return;
                        next.classList.remove('kcfh-stage-player-loading');
                        statusMessage.hidden = true;
                    };
                    next.addEventListener('loadedmetadata', reveal, {once: true});
                    next.addEventListener('canplay', reveal, {once: true});
                    if (status.state === 'live') next.addEventListener('ended', poll);
                    if (player) player.replaceWith(next);
                    else wrapper.append(next);
                }
            }

            async function poll() {
                if (requestRunning || document.hidden) return;
                requestRunning = true;
                lastPoll = Date.now();
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 8000);
                try {
                    const response = await fetch(pollUrl, {credentials: 'same-origin', cache: 'no-store', signal: controller.signal});
                    if (!response.ok) throw new Error('Status unavailable');
                    const result = await response.json();
                    if (result.success && result.data && typeof result.data.state === 'string') render(result.data);
                } catch (error) {
                    // A network failure is not proof that the broadcast ended.
                } finally {
                    clearTimeout(timeout);
                    requestRunning = false;
                }
            }
            document.addEventListener('visibilitychange', poll);
            setInterval(() => {
                const interval = currentState === 'ready' || (currentState === 'unavailable' && wrapper.dataset.clientId !== '0')
                    ? 30000 : 5000;
                if (Date.now() - lastPoll >= interval) poll();
            }, 5000);
            render(JSON.parse(wrapper.dataset.initialStatus));
            poll();
        })();
        </script>
        <?php
        return ob_get_clean();
    }
}
