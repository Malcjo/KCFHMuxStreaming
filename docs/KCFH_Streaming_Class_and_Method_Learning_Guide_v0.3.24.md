# KCFH Streaming — Class and method learning guide (expanded)

**Source baseline:** v0.3.24 full plugin ZIP · 16 December 2026  
**Audience:** Josh and developers learning the plugin  
**Companion:** `KCFH_Streaming_Architecture_v0.3.24.md`

This guide explains the existing PHP classes, what they own, how they communicate, and where to start reading the source. Diagrams use Mermaid; GitHub and Mermaid-compatible Markdown previews can render them. This is a learning guide, not a proposed rewrite.


## How to use this expanded edition

Each class now includes its methods in source order, with an explanation, exact PHP signature, source line range, calls to other classes, and either a short implementation excerpt or selected source checkpoints. The method summaries describe the code as shipped in v0.3.24, not the planned shutdown redesign. A method declared `private` is an internal helper; `public` methods are callable from other classes. Follow the caller and callee names using VS Code **Go to Definition (F12)** and **Find All References (Shift+F12)**.

**Reading the flow:** a direct-call list is ordered by first textual appearance, not actual runtime order: conditions, early returns, loops and asynchronous WordPress callbacks can change the path. Source excerpts may omit branches; read the full method before making a change. The named-method inventory and static call references are generated from the ZIP, with individually authored purpose notes. Static references do not resolve dynamic callbacks, aliases or every indirect caller.

**A concrete example — changing reconnect settings:**

```mermaid
sequenceDiagram
    actor Staff
    participant UI as Admin Live
    participant S as Live Scheduler
    participant C as Streaming Settings
    participant L as Live Service
    participant M as Mux API
    Staff->>UI: Save reconnect seconds
    UI->>S: configure_reconnect_window
    S->>C: save_reconnect_window
    alt Channel reserved
        S-->>UI: Saved, deferred
    else No reservation
        S->>L: synchronise_reconnect_window
        L->>M: GET current stream
        opt Inactive and update required
            L->>M: PATCH reconnect_window
        end
        L->>M: GET to verify
        L-->>S: Verified data or error
        S-->>UI: Result
    end
    UI-->>Staff: Notice
```

## 1. Start with the mental model

The plugin is a WordPress control system for video hosted by Mux. WordPress manages funeral clients, schedules and recording associations. OBS/vMix sends video directly to Mux. Mux delivers the video to the viewer's browser. WordPress does not relay the video itself.

```mermaid
flowchart LR
    Staff[Staff] --> Admin[WordPress admin UI]
    Admin --> Logic[Service and recording logic]
    Logic --> DB[(WordPress database)]
    Logic --> API[Mux management API]
    Encoder[OBS / vMix] -->|Video ingest| Mux[Mux video infrastructure]
    API --> Mux
    Viewer[Viewer browser] --> Public[WordPress gallery and player page]
    Public --> DB
    Mux -->|Video playback| Viewer
```

Three identifiers are particularly important:

| Identifier | Meaning |
|---|---|
| WordPress client ID | Identifies a funeral client record. |
| Mux live stream ID | Identifies the reusable ingest channel. |
| Mux asset ID | Identifies one recorded video. |
| Mux playback ID | Identifies a live or recorded video for playback. |
| Stream key | Secret used by the encoder to send video to the channel; never expose publicly. |
| Session tag | Marker used by the plugin to associate recording activity with a particular service. |

The initial product supports one reusable live channel and one reserved service at a time. Two outputs from vMix do not demonstrate simultaneous multi-client support in the plugin.

## 2. PHP and WordPress concepts used here

| Concept | Plain-language meaning | Example in this plugin |
|---|---|---|
| Class | Groups related functions and constants. | `Live_Scheduler` |
| Static method | Function called on a class without creating an instance. | `Live_Scheduler::owns_broadcast($client_id)` |
| Namespace | Groups names to avoid collisions with other plugins. | `KCFH\Streaming` |
| Hook/action | WordPress calls a registered function at a particular event. | `add_action('init', ...)` |
| Filter | WordPress passes a value to a function to modify and return. | `login_redirect` |
| CPT | Custom post type, a WordPress record type. | `kcfh_client` |
| Post meta | Extra data belonging to one record. | `_kcfh_asset_id` |
| Option | Site-level setting or operational state. | `kcfh_live_client_id` |
| Transient | Temporary cached value with an expiry. | Mux asset response cache |
| AJAX | Browser requests data without reloading the entire page. | Player status polling |
| Cron | Scheduled background callbacks; WordPress cron depends on being triggered. | `kcfh_live_tick` |
| Nonce / capability | Request-intent and permission checks, respectively. Both matter. | Admin form handlers |
| WP_Error | WordPress object representing a failed operation. | Mux API error |
| Lock | Prevents competing operations from editing shared state at the same time. | Shared database lock in `VOD_Assignment` |

## 3. How the classes fit together

```mermaid
flowchart TD
    Boot[kcfhMuxStreaming.php] --> Menu[Admin_UI / Menu]
    Boot --> CPT[CPT_Client]
    Boot --> Scheduler[Live_Scheduler]
    Boot --> Flip[Live_Flip_Service]
    Boot --> Display[Gallery_Display]
    Menu --> AdminPages[Admin page classes]
    AdminPages --> Scheduler
    AdminPages --> Settings[Streaming_Settings]
    AdminPages --> VOD[VOD_Assignment]
    CPT --> Scheduler
    Scheduler --> Live[Live_Service]
    Scheduler --> Flip
    Flip --> Scheduler
    Flip --> VOD
    VOD --> Scheduler
    Flip --> Assets[Asset_Service]
    VOD --> Assets
    Live --> Settings
    Assets --> Settings
    Live --> Mux[Mux API]
    Assets --> Mux
    Display --> Grid[Gallery_Grid]
    Display --> Single[Gallery_Single]
    Grid --> Utils[Gallery_Utils]
    Single --> Utils
    Utils --> Scheduler
    Utils --> Flip
```

This is a simplified **current** dependency map, not an idealised architecture. Notice the two-way dependencies between the scheduler and recording modules. These are existing coupling points, not recommendations to add more circular calls. A class calling another class is normal; two classes independently deciding the same business rule is a maintenance risk.

## 4. Complete class reference

Paths below are relative to `KCFHMuxStreaming/`. The inventory includes every PHP class declaration in the v0.3.24 package, including the unloaded backup and legacy shortcode. The expanded reference below covers all 223 named PHP methods extracted from the packaged class files, including private helpers and legacy declarations. Constants-only classes are included. Anonymous callbacks and browser JavaScript are discussed where relevant but are not counted as PHP methods. Some classes currently mix responsibilities; the boundary notes explain the direction to aim for, not guarantees about current implementation.

### Core logic and integration

#### 4.1 `Streaming_Settings`

**File:** `includes/class-streaming-settings.php`

**What it does:** The configuration cupboard. It retrieves Mux credentials, live identifiers and encoder details; encrypts saved connection values and supports wp-config.php overrides. It also owns the desired reconnect preference.

**How it fits:** Live_Service and Asset_Service obtain credentials here; admin settings forms use it. The desired reconnect value is not proof of the actual Mux value.

**Responsibility boundary:** Store configuration, not scheduling decisions or HTML.


**Detailed method reference**

##### `reconnect_window()`

**Purpose:** Reads desired reconnect seconds from WordPress, validates bounds and returns the default when invalid.

**Source:** `includes/class-streaming-settings.php:20–25`.

```php
public static function reconnect_window(): int
```

**Read the implementation:**
```php
$value = filter_var(get_option(self::OPTION_RECONNECT_WINDOW, self::DEFAULT_RECONNECT_WINDOW), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => self::MAX_RECONNECT_WINDOW]]);
        return $value === false ? self::DEFAULT_RECONNECT_WINDOW : $value;
```

**Return examples:** `$value === false ? self::DEFAULT_RECONNECT_WINDOW : $value`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::save_reconnect_window()`, `Live_Service::refresh_for_client()`, `Live::render_settings()`.

---

##### `save_reconnect_window()`

**Purpose:** Rejects out-of-range seconds, stores preference and reads it back to verify persistence.

**Source:** `includes/class-streaming-settings.php:27–32`.

```php
public static function save_reconnect_window(int $seconds): bool
```

**Direct class calls (first appearance in source):** `Streaming_Settings::reconnect_window()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if ($seconds < 0 || $seconds > self::MAX_RECONNECT_WINDOW) return false;
        update_option(self::OPTION_RECONNECT_WINDOW, $seconds, false);
        return self::reconnect_window() === $seconds;
```

**Return examples:** `self::reconnect_window() === $seconds`. See signature and full source for other branches.

**Direct callers found:** `Live_Scheduler::configure_reconnect_window()`.

---

##### `get_mux_token_id()`

**Purpose:** Reads Mux token ID via constant override or encrypted database value.

**Source:** `includes/class-streaming-settings.php:46–49`.

```php
public static function get_mux_token_id(): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_value_with_override()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::get_value_with_override('MUX_TOKEN_ID', 'mux_token_id');
```

**Return examples:** `self::get_value_with_override('MUX_TOKEN_ID', 'mux_token_id')`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::has_mux_credentials()`, `Live_Service::auth_headers()`, `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_save()`, `Asset_Service::fetch_assets()`, `Asset_Service::fetch_asset()`, `Asset_Service::get_asset()`, `Asset_Service::create_static_rendition()`, `Asset_Service::get_asset_raw()`, `Asset_Service::list_recording_page()`, `Asset_Service::update_asset_title()`, `Asset_Service::delete_asset()`, `Asset_Service::create_asset_clip()`.

---

##### `get_mux_token_secret()`

**Purpose:** Reads Mux token secret via constant override or encrypted database value.

**Source:** `includes/class-streaming-settings.php:51–54`.

```php
public static function get_mux_token_secret(): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_value_with_override()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::get_value_with_override('MUX_TOKEN_SECRET', 'mux_token_secret');
```

**Return examples:** `self::get_value_with_override('MUX_TOKEN_SECRET', 'mux_token_secret')`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::has_mux_credentials()`, `Live_Service::auth_headers()`, `Connection_Settings_Page::handle_save()`, `Asset_Service::fetch_assets()`, `Asset_Service::fetch_asset()`, `Asset_Service::get_asset()`, `Asset_Service::create_static_rendition()`, `Asset_Service::get_asset_raw()`, `Asset_Service::list_recording_page()`, `Asset_Service::update_asset_title()`, `Asset_Service::delete_asset()`, `Asset_Service::create_asset_clip()`.

---

##### `get_live_stream_id()`

**Purpose:** Reads configured Mux live stream ID via override or encrypted setting.

**Source:** `includes/class-streaming-settings.php:56–59`.

```php
public static function get_live_stream_id(): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_value_with_override()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::get_value_with_override('KCFH_LIVE_STREAM_ID', 'live_stream_id');
```

**Return examples:** `self::get_value_with_override('KCFH_LIVE_STREAM_ID', 'live_stream_id')`. See signature and full source for other branches.

**Direct callers found:** `Live_Service::refresh_for_client()`, `Live_Service::force_stop_configured_stream()`, `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_save()`, `Connection_Settings_Page::handle_test()`, `AdminToolbar::render_mux_controls()`, `Dashboard::render()`, `Live::render_settings()`, `Live_Scheduler::displayed_live_client()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::configure_reconnect_window()`, `Live_Scheduler::is_waiting_for_scheduled_start()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::cancel_preparation()`, `Live_Scheduler::check_broadcast_stop()`, `Live_Scheduler::handle_tick()`, `Shortcode_KCFHGallery::render_shortcode()`.

---

##### `get_rtmp_url()`

**Purpose:** Reads configured RTMP URL via override or encrypted setting.

**Source:** `includes/class-streaming-settings.php:61–64`.

```php
public static function get_rtmp_url(): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_value_with_override()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::get_value_with_override('KCFH_LIVE_RTMP_URL', 'rtmp_url');
```

**Return examples:** `self::get_value_with_override('KCFH_LIVE_RTMP_URL', 'rtmp_url')`. See signature and full source for other branches.

**Direct callers found:** `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_save()`, `Live::render_settings()`.

---

##### `get_rtmp_stream_key()`

**Purpose:** Reads permanent stream key via override or encrypted setting.

**Source:** `includes/class-streaming-settings.php:66–69`.

```php
public static function get_rtmp_stream_key(): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_value_with_override()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::get_value_with_override('KCFH_LIVE_STREAM_KEY', 'rtmp_stream_key');
```

**Return examples:** `self::get_value_with_override('KCFH_LIVE_STREAM_KEY', 'rtmp_stream_key')`. See signature and full source for other branches.

**Direct callers found:** `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_save()`, `Live::render_settings()`.

---

##### `get_live_playback_id()`

**Purpose:** Reads and trims the live playback ID from its WordPress option.

**Source:** `includes/class-streaming-settings.php:71–74`.

```php
public static function get_live_playback_id(): string
```

**Read the implementation:**
```php
return trim((string) get_option('kcfh_live_playback_id', ''));
```

**Return examples:** `trim((string) get_option('kcfh_live_playback_id', ''))`. See signature and full source for other branches.

**Direct callers found:** `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_save()`.

---

##### `has_mux_credentials()`

**Purpose:** Checks both credential strings are nonempty; does not contact Mux.

**Source:** `includes/class-streaming-settings.php:76–79`.

```php
public static function has_mux_credentials(): bool
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::get_mux_token_id() !== '' && self::get_mux_token_secret() !== '';
```

**Return examples:** `self::get_mux_token_id() !== '' && self::get_mux_token_secret() !== ''`. See signature and full source for other branches.

**Direct callers found:** `Utility_Mux::ConnectMux()`, `Live_Service::validate_configuration()`, `Connection_Settings_Page::render_setup_notice()`, `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_test()`, `Live_Scheduler::check_broadcast_stop()`, `Asset_Service::list_recording_page()`.

---

##### `is_constant_override()`

**Purpose:** Checks a named configuration constant exists and contains a nonempty value.

**Source:** `includes/class-streaming-settings.php:81–84`.

```php
public static function is_constant_override(string $constant_name): bool
```

**Read the implementation:**
```php
return defined($constant_name) && trim((string) constant($constant_name)) !== '';
```

**Return examples:** `defined($constant_name) && trim((string) constant($constant_name)) !== ''`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::get_value_source()`, `Streaming_Settings::get_value_with_override()`, `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_save()`.

---

##### `get_value_source()`

**Purpose:** Reports whether a value comes from a constant, saved setting or neither, for the settings UI.

**Source:** `includes/class-streaming-settings.php:86–97`.

```php
public static function get_value_source(string $constant_name, string $database_field): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::is_constant_override()` → `Streaming_Settings::get_saved_value()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (self::is_constant_override($constant_name)) {
            return self::get_saved_value($database_field) !== ''
                ? 'wp-config.php override; encrypted fallback saved'
                : 'wp-config.php override';
        }

        return self::get_saved_value($database_field) !== ''
            ? 'encrypted plugin setting'
            : 'not configured';
```

**Direct callers found:** `Connection_Settings_Page::render()`, `Connection_Settings_Page::render_field_source()`, `Live::render_settings()`.

---

##### `get_saved_value()`

**Purpose:** Allows known fields only, reads encrypted settings option and decrypts the selected value.

**Source:** `includes/class-streaming-settings.php:103–115`.

```php
public static function get_saved_value(string $field): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::decrypt_value()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!in_array($field, self::DATABASE_FIELDS, true)) {
            return '';
        }

        $stored_settings = get_option(self::OPTION_CONNECTION_SETTINGS, []);
        if (!is_array($stored_settings) || empty($stored_settings[$field])) {
            return '';
        }

        return self::decrypt_value((string) $stored_settings[$field]);
```

**Return examples:** `''`; `self::decrypt_value((string) $stored_settings[$field])`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::get_value_source()`, `Streaming_Settings::get_value_with_override()`, `Connection_Settings_Page::render()`, `Connection_Settings_Page::handle_save()`.

---

##### `save_connection_values()`

**Purpose:** Encrypts submitted connection values, handles encryption errors and persists the settings option.

**Source:** `includes/class-streaming-settings.php:122–154`.

```php
public static function save_connection_values(array $values)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::encrypt_value()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
foreach (self::DATABASE_FIELDS as $field) {
if ($plain_value === '') {
if (is_wp_error($encrypted_value)) {
return $encrypted_value;
update_option(
return true;
```

**Return examples:** `$encrypted_value`; `true`. See signature and full source for other branches.

**Direct callers found:** `Connection_Settings_Page::handle_save()`.

---

##### `mask_value()`

**Purpose:** Produces a masked display value rather than exposing the full credential.

**Source:** `includes/class-streaming-settings.php:156–167`.

```php
public static function mask_value(string $value, int $visible_characters = 4): string
```

**Read the implementation:**
```php
$value = trim($value);
        if ($value === '') {
            return 'Not configured';
        }

        $visible_characters = max(2, min(8, $visible_characters));
        $suffix = substr($value, -$visible_characters);

        return str_repeat('•', 8) . $suffix;
```

**Return examples:** `'Not configured'`; `str_repeat('•', 8) . $suffix`. See signature and full source for other branches.

**Direct callers found:** `Connection_Settings_Page::render()`.

---

##### `get_value_with_override()`

**Purpose:** Prefers a nonempty wp-config constant, otherwise reads the saved value.

**Source:** `includes/class-streaming-settings.php:169–178`.

```php
private static function get_value_with_override( string $constant_name, string $database_field ): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::is_constant_override()` → `Streaming_Settings::get_saved_value()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (self::is_constant_override($constant_name)) {
            return trim((string) constant($constant_name));
        }

        return self::get_saved_value($database_field);
```

**Return examples:** `trim((string) constant($constant_name))`; `self::get_saved_value($database_field)`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::get_mux_token_id()`, `Streaming_Settings::get_mux_token_secret()`, `Streaming_Settings::get_live_stream_id()`, `Streaming_Settings::get_rtmp_url()`, `Streaming_Settings::get_rtmp_stream_key()`.

---

##### `encrypt_value()`

**Purpose:** Encrypts a plaintext setting using available authenticated encryption implementation and stores a format prefix.

**Source:** `includes/class-streaming-settings.php:183–236`.

```php
private static function encrypt_value(string $plain_value)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_encryption_key()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (
return self::SODIUM_PREFIX . base64_encode($nonce . $cipher_text);
if (function_exists('openssl_encrypt')) {
if ($cipher_text === false || strlen($authentication_tag) !== 16) {
return new \WP_Error(
return self::OPENSSL_PREFIX . base64_encode(
return new \WP_Error(
return new \WP_Error(
```

**Return examples:** `self::SODIUM_PREFIX . base64_encode($nonce . $cipher_text)`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::save_connection_values()`.

---

##### `decrypt_value()`

**Purpose:** Recognises the stored format prefix, decrypts and returns plaintext or empty on failure.

**Source:** `includes/class-streaming-settings.php:238–306`.

```php
private static function decrypt_value(string $encrypted_value): string
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_encryption_key()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (strpos($encrypted_value, self::SODIUM_PREFIX) === 0) {
if (!function_exists('sodium_crypto_secretbox_open')) {
return '';
if (
return '';
return $plain_value === false ? '' : (string) $plain_value;
if (strpos($encrypted_value, self::OPENSSL_PREFIX) === 0) {
// … other branches omitted …
if ($payload === false || strlen($payload) <= 28) {
return '';
return $plain_value === false ? '' : (string) $plain_value;
return '';
return '';
```

**Return examples:** `''`; `$plain_value === false ? '' : (string) $plain_value`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::get_saved_value()`.

---

##### `get_encryption_key()`

**Purpose:** Derives the encryption key from WordPress secret material and the plugin encryption context.

**Source:** `includes/class-streaming-settings.php:308–317`.

```php
private static function get_encryption_key(): string
```

**Read the implementation:**
```php
$key_material = wp_salt('auth')
            . '|'
            . wp_salt('secure_auth')
            . '|'
            . self::ENCRYPTION_CONTEXT;

        return hash('sha256', $key_material, true);
```

**Return examples:** `hash('sha256', $key_material, true)`. See signature and full source for other branches.

**Direct callers found:** `Streaming_Settings::encrypt_value()`, `Streaming_Settings::decrypt_value()`.

---

#### 4.2 `Live_Scheduler`

**File:** `includes/class-live-scheduler.php`

**What it does:** The service lifecycle coordinator. It schedules preparation/start/end callbacks, checks conflicts, tracks the prepared and selected client, enforces existing timeout and shutdown rules, and coordinates safe reconnect setting changes.

**How it fits:** Calls Live_Service for Mux actions and Live_Flip_Service for recording sessions. Uses a shared lock in VOD_Assignment.

**Responsibility boundary:** Own service timing and reservation decisions; avoid raw API calls and rendering.


**Detailed method reference**

##### `bootstrap()`

**Purpose:** Registers preparation/start/end/tick callbacks, adds a five-minute interval and creates recurring tick if missing.

**Source:** `includes/class-live-scheduler.php:20–32`.

```php
public static function bootstrap(): void
```

**Read the implementation:**
```php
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
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `reschedule_for_client()`

**Purpose:** Clears previous client cron events, hides premature selection, schedules future events and handles windows that already started/ended.

**Source:** `includes/class-live-scheduler.php:34–53`.

```php
public static function reschedule_for_client($post_id, $startUtc, $endUtc): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::defer_live_selection()` → `Live_Scheduler::handle_end()` → `Live_Scheduler::handle_arm()` → `Live_Scheduler::handle_start()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
wp_clear_scheduled_hook(self::HOOK_START, [$post_id]);
wp_clear_scheduled_hook(self::HOOK_ARM, [$post_id]);
wp_clear_scheduled_hook(self::HOOK_END, [$post_id]);
if ($startUtc > $now) self::defer_live_selection($post_id);
if ($endUtc && $endUtc <= $now) {
return;
if ($startUtc > $now) wp_schedule_single_event($startUtc, self::HOOK_START, [$post_id]);
if ($endUtc > $now) wp_schedule_single_event($endUtc, self::HOOK_END, [$post_id]);
if ($startUtc > $now + self::LEAD_SECONDS) {
wp_schedule_single_event($startUtc - self::LEAD_SECONDS, self::HOOK_ARM, [$post_id]);
} elseif ($startUtc > $now) {
if ($startUtc && $startUtc <= $now) self::handle_start($post_id);
```

**Direct callers found:** `CPT_Client::save_stream_window()`.

---

##### `window()`

**Purpose:** Reads the two saved UTC timestamps for a client.

**Source:** `includes/class-live-scheduler.php:55–60`.

```php
private static function window(int $id): array
```

**Read the implementation:**
```php
return [
            (int) get_post_meta($id, CPT_Client::META_START_AT, true),
            (int) get_post_meta($id, CPT_Client::META_END_AT, true),
        ];
```

**Direct callers found:** `Live_Scheduler::booking_conflict()`, `Live_Scheduler::eligible()`, `Live_Scheduler::handle_arm()`, `Live_Scheduler::within_lead_window()`, `Live_Scheduler::defer_live_selection()`, `Live_Scheduler::unset_live_client()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::hide_selection_for_window()`, `Live_Scheduler::explicitly_unset()`, `Live_Scheduler::check_broadcast_stop()`, `Live_Scheduler::handle_tick()`.

---

##### `has_ended()`

**Purpose:** Returns whether a nonzero end timestamp has passed.

**Source:** `includes/class-live-scheduler.php:62–65`.

```php
public static function has_ended(int $id): bool
```

**Read the implementation:**
```php
$end = (int) get_post_meta($id, CPT_Client::META_END_AT, true);
        return $end > 0 && $end <= time();
```

**Return examples:** `$end > 0 && $end <= time()`. See signature and full source for other branches.

**Direct callers found:** `All_Clients_Page::render()`, `Dashboard::render()`, `Live_Scheduler::displayed_live_client()`, `Live_Scheduler::select_live_client()`.

---

##### `displayed_live_client()`

**Purpose:** Returns selected live client only when the window has not ended and timeout lockout is absent.

**Source:** `includes/class-live-scheduler.php:68–72`.

```php
public static function displayed_live_client(): int
```

**Direct class calls (first appearance in source):** `Live_Scheduler::has_ended()` → `Live_Scheduler::timeout_requires_restart()` → `Streaming_Settings::get_live_stream_id()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$id = (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0);
        return $id > 0 && !self::has_ended($id) &&
            !self::timeout_requires_restart(Streaming_Settings::get_live_stream_id()) ? $id : 0;
```

**Direct callers found:** `All_Clients_Page::render()`, `Dashboard::render()`, `Live::render_settings()`.

---

##### `booking_conflict()`

**Purpose:** Compares proposed interval with other published clients, permits touching endpoints, returns blocking conflicts or open-ended warnings.

**Source:** `includes/class-live-scheduler.php:75–97`.

```php
public static function booking_conflict(int $id, int $start, int $end): array
```

**Direct class calls (first appearance in source):** `Live_Scheduler::client_ids()` → `Live_Scheduler::window()` → `Live_Scheduler::owns_broadcast()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$start || ($end && $end <= time())) return [];
foreach (self::client_ids() as $other) {
if ($other === $id || get_post_status($other) !== 'publish') continue;
if (!$other_start || ($other_end && $other_end <= time())) continue;
if (($end && $other_start >= $end) || ($other_end && $other_end <= $start)) continue;
if (($end && $other_end) || $start === $other_start ||
return ['client' => $other, 'blocking' => true];
if (!$warning && ($earlier >= time() || self::owns_broadcast($other) ||
return $warning;
```

**Return examples:** `['client' => $other, 'blocking' => true]`; `$warning`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::save_stream_window()`.

---

##### `eligible()`

**Purpose:** Checks start reached, end not reached and window not manually suppressed.

**Source:** `includes/class-live-scheduler.php:99–104`.

```php
private static function eligible(int $id): bool
```

**Direct class calls (first appearance in source):** `Live_Scheduler::window()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
[$start, $end] = self::window($id);
        $now = time();
        return $start && $start <= $now && (!$end || $end > $now)
            && get_post_meta($id, self::SUPPRESSED, true) !== "$start:$end";
```

**Direct callers found:** `Live_Scheduler::is_waiting_for_scheduled_start()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::handle_tick()`.

---

##### `handle_start()`

**Purpose:** Scheduled start callback delegates to select_live_client and logs errors.

**Source:** `includes/class-live-scheduler.php:106–109`.

```php
public static function handle_start($post_id): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::select_live_client()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$result = self::select_live_client((int) $post_id, false);
        if (is_wp_error($result)) error_log('[KCFH] Scheduled start: ' . $result->get_error_code());
```

**Direct callers found:** `Live_Scheduler::reschedule_for_client()`, `Live_Scheduler::handle_tick()`.

---

##### `handle_arm()`

**Purpose:** If channel unowned, finds earliest unique preparation candidate and delegates preparation.

**Source:** `includes/class-live-scheduler.php:111–121`.

```php
public static function handle_arm($post_id): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::broadcast_owner()` → `Live_Scheduler::client_ids()` → `Live_Scheduler::window()` → `Live_Scheduler::select_live_client()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (self::broadcast_owner()) return;
        $candidates = array_values(array_filter(self::client_ids(), [self::class, 'within_lead_window']));
        if (!$candidates) return;
        usort($candidates, static function ($a, $b) { return self::window((int) $a)[0] <=> self::window((int) $b)[0]; });
        $next = (int) $candidates[0];
        if (isset($candidates[1]) && self::window($next)[0] === self::window((int) $candidates[1])[0]) return;
        if ($next !== (int) $post_id) return;
        $result = self::select_live_client($next, false, true);
        if (is_wp_error($result)) error_log('[KCFH] Scheduled stream setup: ' . $result->get_error_code());
```

**Direct callers found:** `Live_Scheduler::reschedule_for_client()`, `Live_Scheduler::handle_tick()`.

---

##### `within_lead_window()`

**Purpose:** Checks whether client start is within future lead window and not suppressed or expired.

**Source:** `includes/class-live-scheduler.php:123–128`.

```php
private static function within_lead_window(int $id): bool
```

**Direct class calls (first appearance in source):** `Live_Scheduler::window()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
[$start, $end] = self::window($id);
        $now = time();
        return $start > $now && $start <= $now + self::LEAD_SECONDS && (!$end || $end > $now) &&
            get_post_meta($id, self::SUPPRESSED, true) !== "$start:$end";
```

**Direct callers found:** `Live_Scheduler::select_live_client()`.

---

##### `client_ids()`

**Purpose:** Queries published client IDs without pagination.

**Source:** `includes/class-live-scheduler.php:130–135`.

```php
private static function client_ids(): array
```

**Read the implementation:**
```php
return get_posts([
            'post_type' => CPT_Client::POST_TYPE, 'post_status' => 'publish',
            'fields' => 'ids', 'posts_per_page' => -1, 'no_found_rows' => true,
        ]);
```

**Direct callers found:** `Live_Scheduler::booking_conflict()`, `Live_Scheduler::handle_arm()`, `Live_Scheduler::handle_tick()`.

---

##### `timeout_minutes()`

**Purpose:** Reads saved timeout in minutes, validates bounds and falls back to 180.

**Source:** `includes/class-live-scheduler.php:137–140`.

```php
public static function timeout_minutes(): int
```

**Read the implementation:**
```php
$minutes = (int) get_option(self::OPT_TIMEOUT_MINUTES, self::DEFAULT_TIMEOUT_MINUTES);
        return $minutes >= 1 && $minutes <= self::MAX_TIMEOUT_MINUTES ? $minutes : self::DEFAULT_TIMEOUT_MINUTES;
```

**Return examples:** `$minutes >= 1 && $minutes <= self::MAX_TIMEOUT_MINUTES ? $minutes : self::DEFAULT_TIMEOUT_MINUTES`. See signature and full source for other branches.

**Direct callers found:** `Live::render_settings()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `timeout_requires_restart()`

**Purpose:** Checks whether this channel is marked as requiring restart after safety timeout.

**Source:** `includes/class-live-scheduler.php:142–144`.

```php
public static function timeout_requires_restart(string $stream_id): bool
```

**Read the implementation:**
```php
return $stream_id !== '' && get_option(self::OPT_TIMEOUT_LOCKOUT, '') === $stream_id;
```

**Return examples:** `$stream_id !== '' && get_option(self::OPT_TIMEOUT_LOCKOUT, '') === $stream_id`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Utils::public_player_state()`, `AdminToolbar::render_mux_controls()`, `Dashboard::render()`, `Live_Scheduler::displayed_live_client()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::is_waiting_for_scheduled_start()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::check_broadcast_stop()`, `Live_Scheduler::handle_tick()`.

---

##### `manually_disabled()`

**Purpose:** Checks whether this channel is explicitly paused by an operator.

**Source:** `includes/class-live-scheduler.php:146–148`.

```php
public static function manually_disabled(string $stream_id): bool
```

**Read the implementation:**
```php
return $stream_id !== '' && get_option(self::OPT_OPERATOR_PAUSE, '') === $stream_id;
```

**Return examples:** `$stream_id !== '' && get_option(self::OPT_OPERATOR_PAUSE, '') === $stream_id`. See signature and full source for other branches.

**Direct callers found:** `AdminToolbar::render_mux_controls()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::select_live_client()`.

---

##### `set_mux_ingest()`

**Purpose:** Serialises enable/disable under shared lock, verifies configured channel and status, records manual pause or clears lockout, captures recordings and releases selection when appropriate.

**Source:** `includes/class-live-scheduler.php:150–200`.

```php
public static function set_mux_ingest(string $stream_id, bool $enable, bool $confirm_active_stop = false)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `Streaming_Settings::get_live_stream_id()` → `Live_Service::get_live_stream()` → `Live_Scheduler::broadcast_owner()` → `Live_Flip_Service::session()` → `Live_Scheduler::manually_disabled()` → `Live_Service::enable_live_stream()` → `Live_Scheduler::release_selection()` → `Live_Scheduler::timeout_requires_restart()` → `Live_Flip_Service::capture_recent_assets()` → `Asset_Service::get_asset_raw()` → `Live_Flip_Service::observe_active_asset()` → `Live_Service::disable_live_stream()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!VOD_Assignment::acquire_lock()) return new \WP_Error('kcfh_live_busy', 'Another stream update is in progress. Try again shortly.');
if ($stream_id === '' || $stream_id !== Streaming_Settings::get_live_stream_id()) {
return new \WP_Error('kcfh_stream_changed', 'The configured Mux stream changed. Reload the Dashboard and try again.');
if (!in_array($status, ['disabled', 'idle', 'active'], true)) {
return new \WP_Error('kcfh_mux_status', 'Could not verify the Mux stream status. No change was sent.');
if ($enable) {
if ($status !== 'disabled' && !($status === 'idle' && self::manually_disabled($stream_id))) {
// … other branches omitted …
if ($status !== 'disabled' && is_wp_error(Live_Service::disable_live_stream($stream_id))) {
return new \WP_Error('kcfh_mux_disable', 'Mux did not confirm that the stream stopped. Automatic starts are paused; check the status and retry.');
if ($owns_stream) self::release_selection($owner);
return true;
} finally {
```

**Return examples:** `new \WP_Error('kcfh_stream_changed', 'The configured Mux stream changed. Reload the Dashboard and try again.')`; `new \WP_Error('kcfh_mux_status', 'Could not verify the Mux stream status. No change was sent.')`; `new \WP_Error('kcfh_mux_enable', 'Mux is already enabled, or has not confirmed the previous stop yet.')`; `true`; `new \WP_Error('kcfh_mux_confirm', 'Confirm that disabling the stream ends any active broadcast.')`. See signature and full source for other branches.

**Direct callers found:** `Live::handle_mux_ingest()`.

---

##### `configure_reconnect_window()`

**Purpose:** Locks, verifies configured stream ID, saves desired seconds, defers if any service owns channel, otherwise synchronises through Live_Service.

**Source:** `includes/class-live-scheduler.php:203–219`.

```php
public static function configure_reconnect_window(string $stream_id, int $seconds)
```

**Step-by-step flow:**

1. Acquire shared advisory lock; if unavailable, return busy error.
2. Confirm supplied stream ID matches the configured channel.
3. Persist desired seconds through Streaming_Settings; if reserved, return deferred error (preference remains saved).
4. Otherwise call Live_Service::synchronise_reconnect_window and return its verified result/error.
5. Release the shared lock even on an early return.

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `Streaming_Settings::get_live_stream_id()` → `Streaming_Settings::save_reconnect_window()` → `Live_Scheduler::broadcast_owner()` → `Live_Service::synchronise_reconnect_window()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!VOD_Assignment::acquire_lock()) return new \WP_Error('kcfh_live_busy', 'Another stream update is in progress. Try again shortly.');
if ($stream_id === '' || $stream_id !== Streaming_Settings::get_live_stream_id()) {
return new \WP_Error('kcfh_stream_changed', 'The configured Mux channel is missing or changed. Reload Live Settings.');
if (!Streaming_Settings::save_reconnect_window($seconds)) {
return new \WP_Error('kcfh_reconnect_save', 'Could not save the requested reconnect window.');
if (self::broadcast_owner()) {
return new \WP_Error('kcfh_reconnect_deferred', 'Desired setting saved. Mux was not changed because a service is reserved. The setting will be applied during the next new service preparation.');
return Live_Service::synchronise_reconnect_window($stream_id, $seconds);
} finally {
```

**Return examples:** `new \WP_Error('kcfh_stream_changed', 'The configured Mux channel is missing or changed. Reload Live Settings.')`; `new \WP_Error('kcfh_reconnect_save', 'Could not save the requested reconnect window.')`; `Live_Service::synchronise_reconnect_window($stream_id, $seconds)`. See signature and full source for other branches.

**Direct callers found:** `Live::handle_set_reconnect_window()`.

---

##### `prepared_client()`

**Purpose:** Reads prepared client ID option.

**Source:** `includes/class-live-scheduler.php:221–223`.

```php
public static function prepared_client(): int
```

**Read the implementation:**
```php
return (int) get_option(self::OPT_PREPARED_CLIENT, 0);
```

**Return examples:** `(int) get_option(self::OPT_PREPARED_CLIENT, 0)`. See signature and full source for other branches.

**Direct callers found:** `Dashboard::render()`, `Live_Scheduler::is_waiting_for_scheduled_start()`, `Live_Scheduler::defer_live_selection()`, `Live_Scheduler::unset_live_client()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::release_selection()`, `Live_Scheduler::broadcast_owner()`, `Live_Scheduler::cancel_preparation()`, `Live_Scheduler::check_broadcast_stop()`, `Live_Scheduler::handle_tick()`.

---

##### `is_waiting_for_scheduled_start()`

**Purpose:** Checks prepared ownership, eligible start and absence of timeout lockout.

**Source:** `includes/class-live-scheduler.php:225–228`.

```php
public static function is_waiting_for_scheduled_start(int $id): bool
```

**Direct class calls (first appearance in source):** `Live_Scheduler::prepared_client()` → `Live_Scheduler::eligible()` → `Live_Scheduler::timeout_requires_restart()` → `Streaming_Settings::get_live_stream_id()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::prepared_client() === $id && self::eligible($id)
            && !self::timeout_requires_restart(Streaming_Settings::get_live_stream_id());
```

**Direct callers found:** `Gallery_Utils::public_player_state()`.

---

##### `defer_live_selection()`

**Purpose:** Moves selected client back to prepared state when its start is moved into the future, under lock.

**Source:** `includes/class-live-scheduler.php:230–240`.

```php
private static function defer_live_selection(int $id): void
```

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `Live_Scheduler::window()` → `Live_Scheduler::prepared_client()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id || !VOD_Assignment::acquire_lock()) return;
        try {
            if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id || self::window($id)[0] <= time()) return;
            // Keep the broadcast and its stop/replay tracking intact, without suppressing the new start.
            if (!self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $id, false);
            update_option(Admin_UI::OPT_LIVE_CLIENT, 0);
        } finally {
            VOD_Assignment::release_lock();
        }
```

**Direct callers found:** `Live_Scheduler::reschedule_for_client()`, `Live_Scheduler::handle_tick()`.

---

##### `unset_live_client()`

**Purpose:** Clears public live selection under lock but preserves prepared ownership/stop tracking; does not itself disable Mux.

**Source:** `includes/class-live-scheduler.php:242–262`.

```php
public static function unset_live_client(int $expected_client = 0)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `Live_Scheduler::prepared_client()` → `Live_Scheduler::window()` → `Live_Scheduler::hide_selection_for_window()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!VOD_Assignment::acquire_lock()) {
return new \WP_Error('kcfh_live_busy', 'Another live selection is running. Try again shortly.');
if (!$current || ($expected_client && $current !== $expected_client)) return true;
if (!self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $current, false);
if (self::window($current)[0] > time()) {
update_option(Admin_UI::OPT_LIVE_CLIENT, 0);
if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) === $current) {
return new \WP_Error('kcfh_live_write', 'WordPress could not clear the live selection. Try again.');
return true;
} finally {
```

**Return examples:** `new \WP_Error('kcfh_live_busy', 'Another live selection is running. Try again shortly.')`; `new \WP_Error('kcfh_live_write', 'WordPress could not clear the live selection. Try again.')`; `true`. See signature and full source for other branches.

**Direct callers found:** `Live::handle_set_live()`, `Live_Scheduler::select_live_client()`.

---

##### `select_live_client()`

**Purpose:** Validates client, schedule, pause and reservations under lock; prepares new tagged session or reuses current one, verifies channel ownership and publishes live selection when permitted.

**Source:** `includes/class-live-scheduler.php:264–345`.

```php
public static function select_live_client(int $id, bool $manual = true, bool $prepare_only = false)
```

**Step-by-step flow:**

1. Manual ID 0 is routed to unset_live_client; other selections require the shared lock.
2. Reject invalid/nonpublished clients, ended schedules, manual pause or ownership conflicts. Automatic calls may return true without doing anything if not eligible.
3. Read pending recording session. Reuse it when the same client owns the channel and no restart is required; otherwise generate a unique tag, configure Mux and start a pending recording session.
4. Save prepared ownership and clear applicable suppression/lockout; if preparation-only or start is future, stop here without publishing.
5. For a previously prepared client, re-read Mux and verify its active asset or idle session tag. Recheck end time before setting the public live option.
6. Release lock in finally, including errors.

**Direct class calls (first appearance in source):** `Live_Scheduler::unset_live_client()` → `VOD_Assignment::acquire_lock()` → `Live_Scheduler::prepared_client()` → `Live_Scheduler::window()` → `Streaming_Settings::get_live_stream_id()` → `Live_Scheduler::manually_disabled()` → `Live_Scheduler::timeout_requires_restart()` → `Live_Scheduler::within_lead_window()` → `Live_Scheduler::eligible()` → `Live_Flip_Service::session()` → `Live_Service::refresh_for_client()` → `Live_Flip_Service::begin()` → `Live_Service::get_live_stream()` → `Asset_Service::get_asset_raw()` → `Live_Flip_Service::observe_active_asset()` → `Live_Flip_Service::matches_asset()` → `Live_Scheduler::has_ended()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($id === 0 && $manual) return self::unset_live_client();
if (!VOD_Assignment::acquire_lock()) {
return new \WP_Error('kcfh_live_busy', 'Another live selection is running. Try again shortly.');
if ($id < 1 || get_post_type($id) !== CPT_Client::POST_TYPE || get_post_status($id) !== 'publish') {
return new \WP_Error('kcfh_live_client', 'Select a published streaming client.');
if ($end && $end <= time()) {
return $manual ? new \WP_Error('kcfh_live_window', 'This service has already passed its scheduled end. Change or remove the end time before going live.') : true;
// … other branches omitted …
update_option(Admin_UI::OPT_LIVE_CLIENT, $id);
if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id) {
return new \WP_Error('kcfh_live_write', 'WordPress could not save the live selection.');
return true;
} finally {
```

**Return examples:** `new \WP_Error('kcfh_live_busy', 'Another live selection is running. Try again shortly.')`; `new \WP_Error('kcfh_live_client', 'Select a published streaming client.')`; `$manual ? new \WP_Error('kcfh_live_window', 'This service has already passed its scheduled end. Change or remove the end time before going live.') : true`; `$manual ? new \WP_Error('kcfh_mux_paused', 'The Mux stream is manually disabled. Use Enable Live on the Dashboard first.') : true`; `$manual ? new \WP_Error('kcfh_live_reserved', 'The shared stream is prepared for another client. Finish that broadcast or cancel its preparation first.') : true`. See signature and full source for other branches.

**Direct callers found:** `Live::handle_set_live()`, `Live_Scheduler::handle_start()`, `Live_Scheduler::handle_arm()`.

---

##### `handle_end()`

**Purpose:** At scheduled end, checks that this client still owns the channel and invokes stop logic.

**Source:** `includes/class-live-scheduler.php:347–350`.

```php
public static function handle_end($post_id): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::broadcast_owner()` → `Live_Scheduler::check_broadcast_stop()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$id = (int) $post_id;
        if ($id > 0 && $id === self::broadcast_owner()) self::check_broadcast_stop(false);
```

**Direct callers found:** `Live_Scheduler::reschedule_for_client()`.

---

##### `close_replayed_selection()`

**Purpose:** Releases selection if replayed client still owns the broadcast; automatic assignment is now guarded against open services.

**Source:** `includes/class-live-scheduler.php:353–355`.

```php
public static function close_replayed_selection(int $id): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::broadcast_owner()` → `Live_Scheduler::release_selection()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (self::broadcast_owner() === $id) self::release_selection($id);
```

**Direct callers found:** `VOD_Assignment::assign_verified()`.

---

##### `hide_selection_for_window()`

**Purpose:** Stores suppression for this exact schedule window and clears live selection for that client.

**Source:** `includes/class-live-scheduler.php:357–361`.

```php
private static function hide_selection_for_window(int $id): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::window()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
[$start, $end] = self::window($id);
        update_post_meta($id, self::SUPPRESSED, "$start:$end");
        if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) === $id) update_option(Admin_UI::OPT_LIVE_CLIENT, 0);
```

**Direct callers found:** `Live_Scheduler::unset_live_client()`, `Live_Scheduler::release_selection()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `release_selection()`

**Purpose:** Hides selection and clears prepared reservation for matching client.

**Source:** `includes/class-live-scheduler.php:363–366`.

```php
private static function release_selection(int $id): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::hide_selection_for_window()` → `Live_Scheduler::prepared_client()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
self::hide_selection_for_window($id);
        if (self::prepared_client() === $id) delete_option(self::OPT_PREPARED_CLIENT);
```

**Direct callers found:** `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::close_replayed_selection()`, `Live_Scheduler::cancel_preparation()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `broadcast_owner()`

**Purpose:** Returns prepared client if present, otherwise selected live client.

**Source:** `includes/class-live-scheduler.php:368–370`.

```php
private static function broadcast_owner(): int
```

**Direct class calls (first appearance in source):** `Live_Scheduler::prepared_client()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::prepared_client() ?: (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0);
```

**Return examples:** `self::prepared_client() ?: (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0)`. See signature and full source for other branches.

**Direct callers found:** `Live_Scheduler::handle_arm()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::configure_reconnect_window()`, `Live_Scheduler::handle_end()`, `Live_Scheduler::close_replayed_selection()`, `Live_Scheduler::owns_broadcast()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `owns_broadcast()`

**Purpose:** Tests whether given positive client ID matches broadcast owner.

**Source:** `includes/class-live-scheduler.php:372–374`.

```php
public static function owns_broadcast(int $id): bool
```

**Direct class calls (first appearance in source):** `Live_Scheduler::broadcast_owner()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return $id > 0 && self::broadcast_owner() === $id;
```

**Return examples:** `$id > 0 && self::broadcast_owner() === $id`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::assign_verified()`, `Live_Flip_Service::capture_recent_assets()`, `Live_Flip_Service::check_recording()`, `Live_Scheduler::booking_conflict()`.

---

##### `cancel_preparation()`

**Purpose:** Locks and verifies preparation belongs to client and channel is inactive before cancelling reservation/session.

**Source:** `includes/class-live-scheduler.php:376–390`.

```php
public static function cancel_preparation(int $id)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `Live_Scheduler::prepared_client()` → `Live_Service::get_live_stream()` → `Streaming_Settings::get_live_stream_id()` → `Live_Scheduler::release_selection()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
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
```

**Return examples:** `new \WP_Error('kcfh_live_active', 'Stop the encoder and wait for Mux to finish before cancelling preparation.')`; `true`. See signature and full source for other branches.

**Direct callers found:** `Live::handle_set_live()`.

---

##### `explicitly_unset()`

**Purpose:** Checks whether the client is not publicly selected and its exact start/end window is marked suppressed.

**Source:** `includes/class-live-scheduler.php:392–396`.

```php
private static function explicitly_unset(int $id): bool
```

**Direct class calls (first appearance in source):** `Live_Scheduler::window()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
[$start, $end] = self::window($id);
        return (int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0) !== $id &&
            get_post_meta($id, self::SUPPRESSED, true) === "$start:$end";
```

**Direct callers found:** `Live_Scheduler::check_broadcast_stop()`.

---

##### `check_broadcast_stop()`

**Purpose:** Checks ownership, session and Mux state under lock, evaluates end/timeout, captures asset evidence and requests/verifies shutdown before releasing ownership.

**Source:** `includes/class-live-scheduler.php:398–482`.

```php
private static function check_broadcast_stop(bool $allow_fallback): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::broadcast_owner()` → `Live_Scheduler::window()` → `Live_Scheduler::explicitly_unset()` → `VOD_Assignment::acquire_lock()` → `Live_Scheduler::prepared_client()` → `Live_Scheduler::hide_selection_for_window()` → `Streaming_Settings::has_mux_credentials()` → `Streaming_Settings::get_live_stream_id()` → `Live_Flip_Service::session()` → `Live_Service::get_live_stream()` → `Live_Flip_Service::capture_recent_assets()` → `Live_Scheduler::release_selection()` → `Live_Scheduler::timeout_minutes()` → `Live_Service::disable_live_stream()` → `Asset_Service::get_asset_raw()` → `Live_Flip_Service::observe_active_asset()` → `Live_Flip_Service::matches_asset()` → `Live_Scheduler::timeout_requires_restart()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$owner) return;
if (($end && $end > time() && !self::explicitly_unset($owner)) || (!$end && !$allow_fallback)) return;
if (!VOD_Assignment::acquire_lock()) return;
if ($owner !== self::broadcast_owner()) return;
if (($end && $end > time() && !self::explicitly_unset($owner)) || (!$end && !$allow_fallback)) return;
if ($end && !$before_end && !self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $owner, false);
if ($end && !$before_end && self::prepared_client() === $owner) self::hide_selection_for_window($owner);
// … other branches omitted …
if (!self::prepared_client()) update_option(self::OPT_PREPARED_CLIENT, $owner, false);
if (self::prepared_client() === $owner) self::hide_selection_for_window($owner);
if (is_wp_error($stopped)) {
return;
} finally {
```

**Direct callers found:** `Live_Scheduler::handle_end()`, `Live_Scheduler::handle_tick()`.

---

##### `handle_tick()`

**Purpose:** Recurring recovery tick checks stop conditions and looks for eligible current or upcoming service to prepare/select.

**Source:** `includes/class-live-scheduler.php:484–507`.

```php
public static function handle_tick(): void
```

**Step-by-step flow:**

1. Read configured channel and current public selection; defer if start moved into future.
2. Check safety shutdown and timeout first.
3. If a public selection exists, stop. Otherwise promote prepared eligible client if present.
4. If exactly one eligible current client and no timeout lockout, select it. Otherwise find earliest upcoming lead-window candidate and prepare it.

**Direct class calls (first appearance in source):** `Streaming_Settings::get_live_stream_id()` → `Live_Scheduler::window()` → `Live_Scheduler::defer_live_selection()` → `Live_Scheduler::check_broadcast_stop()` → `Live_Scheduler::prepared_client()` → `Live_Scheduler::eligible()` → `Live_Scheduler::handle_start()` → `Live_Scheduler::client_ids()` → `Live_Scheduler::timeout_requires_restart()` → `Live_Scheduler::handle_arm()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($live_client && self::window($live_client)[0] > time()) self::defer_live_selection($live_client);
if ((int) get_option(Admin_UI::OPT_LIVE_CLIENT, 0)) return;
if ($prepared) {
if (self::eligible($prepared)) self::handle_start($prepared);
return;
if (count($eligible) === 1 && !self::timeout_requires_restart($stream_id)) {
return;
if ($eligible && !self::timeout_requires_restart($stream_id)) return;
if ($upcoming) {
usort($upcoming, static function ($a, $b) { return self::window((int) $a)[0] <=> self::window((int) $b)[0]; });
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.3 `Live_Service`

**File:** `includes/class-live-service.php`

**What it does:** The Mux live-channel operator. Reads and updates the live channel, enables/disables ingest, applies session markers and reconnect preferences, and verifies configuration.

**How it fits:** Uses Streaming_Settings and is called by the scheduler and administrative/recording paths.

**Responsibility boundary:** Execute remote operations; the scheduler decides when to perform them.


**Detailed method reference**

##### `auth_headers()`

**Purpose:** Builds Basic authentication and JSON headers from configured Mux credentials.

**Source:** `includes/class-live-service.php:8–17`.

```php
private static function auth_headers()
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$token_id = Streaming_Settings::get_mux_token_id();
    $token_secret = Streaming_Settings::get_mux_token_secret();

    return [
      'Authorization' => 'Basic ' . base64_encode($token_id . ':' . $token_secret),
      'Content-Type'  => 'application/json',
      'Accept'        => 'application/json',
    ];
```

**Direct callers found:** `Live_Service::get_live_stream()`, `Live_Service::update_live_stream()`, `Live_Service::set_live_stream_enabled_state()`, `Live_Service::patch_asset_passthrough()`.

---

##### `validate_configuration()`

**Purpose:** Returns an error if credentials are missing, otherwise true.

**Source:** `includes/class-live-service.php:19–25`.

```php
private static function validate_configuration()
```

**Direct class calls (first appearance in source):** `Streaming_Settings::has_mux_credentials()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!Streaming_Settings::has_mux_credentials()) {
      return new \WP_Error('mux_credentials', 'Mux credentials are not configured.');
    }

    return true;
```

**Return examples:** `new \WP_Error('mux_credentials', 'Mux credentials are not configured.')`; `true`. See signature and full source for other branches.

**Direct callers found:** `Live_Service::get_live_stream()`, `Live_Service::update_live_stream()`, `Live_Service::set_live_stream_enabled_state()`, `Live_Service::patch_asset_passthrough()`.

---

##### `get_live_stream()`

**Purpose:** Validates credentials, GETs the live stream endpoint, checks HTTP status and returns the data object.

**Source:** `includes/class-live-service.php:27–43`.

```php
public static function get_live_stream($live_stream_id)
```

**Direct class calls (first appearance in source):** `Live_Service::validate_configuration()` → `Live_Service::auth_headers()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (is_wp_error($configuration)) return $configuration;
$res = wp_remote_get($url, [
if (is_wp_error($res)) return $res;
$code = wp_remote_retrieve_response_code($res);
if ($code < 200 || $code >= 300) {
return new \WP_Error('mux_http', 'Mux GET live stream failed ('.$code.'): '. wp_remote_retrieve_body($res));
$body = json_decode(wp_remote_retrieve_body($res), true);
return $body['data'] ?? [];
```

**Return examples:** `new \WP_Error('mux_http', 'Mux GET live stream failed ('.$code.'): '. wp_remote_retrieve_body($res))`; `$body['data'] ?? []`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::delete_unassigned_recording()`, `Live_Service::synchronise_reconnect_window()`, `Live_Service::refresh_for_client()`, `Connection_Settings_Page::handle_test()`, `Live_Flip_Service::check_recording()`, `Live_Flip_Service::complete_recording()`, `AdminToolbar::render_mux_controls()`, `Live::render_settings()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::cancel_preparation()`, `Live_Scheduler::check_broadcast_stop()`, `Admin_UI::render_live_settings() [backup]`.

---

##### `update_live_stream()`

**Purpose:** Validates credentials, PATCHes the supplied fields and returns decoded response or error.

**Source:** `includes/class-live-service.php:46–63`.

```php
public static function update_live_stream($live_stream_id, array $fields)
```

**Direct class calls (first appearance in source):** `Live_Service::validate_configuration()` → `Live_Service::auth_headers()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (is_wp_error($configuration)) return $configuration;
$res = wp_remote_request($url, [
if (is_wp_error($res)) return $res;
$code = wp_remote_retrieve_response_code($res);
if ($code < 200 || $code >= 300) {
return new \WP_Error('mux_http', 'Mux PATCH live stream failed ('.$code.'): '. wp_remote_retrieve_body($res));
return json_decode(wp_remote_retrieve_body($res), true);
```

**Return examples:** `new \WP_Error('mux_http', 'Mux PATCH live stream failed ('.$code.'): '. wp_remote_retrieve_body($res))`; `json_decode(wp_remote_retrieve_body($res), true)`. See signature and full source for other branches.

**Direct callers found:** `Live_Service::synchronise_reconnect_window()`, `Admin_UI::handle_set_live() [backup]`, `Admin_UI::handle_set_reconnect_window() [backup]`.

---

##### `synchronise_reconnect_window()`

**Purpose:** Validates range and channel ID, reads remote state, rejects busy channels, PATCHes if needed, then GETs again to verify window, marker and inactivity.

**Source:** `includes/class-live-service.php:66–88`.

```php
public static function synchronise_reconnect_window(string $stream_id, int $seconds, array $fields = [])
```

**Step-by-step flow:**

1. Check stream ID and range 0–1800.
2. GET stream; only idle/disabled with no active asset is safe to modify.
3. Add reconnect_window to the supplied fields; skip PATCH only when the window is the sole field and already matches.
4. GET again; verify seconds, inactive status, no active asset and optional passthrough marker. Return verified stream or WP_Error.

**Direct class calls (first appearance in source):** `Live_Service::get_live_stream()` → `Live_Service::update_live_stream()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($seconds < 0 || $seconds > Streaming_Settings::MAX_RECONNECT_WINDOW || $stream_id === '') {
return new \WP_Error('kcfh_reconnect_invalid', 'Invalid reconnect window or missing Mux stream ID.');
if (is_wp_error($stream)) return $stream;
if (!in_array($stream['status'] ?? '', ['idle', 'disabled'], true) || !empty($stream['active_asset_id'])) {
return new \WP_Error('kcfh_mux_stream_busy', 'Mux is busy or its status is unknown. No configuration change was sent.');
if (count($fields) !== 1 || !isset($stream['reconnect_window']) || (int)$stream['reconnect_window'] !== $seconds) {
if (is_wp_error($result)) return $result;
if (is_wp_error($verified)) return $verified;
if (!isset($verified['reconnect_window']) || (int)$verified['reconnect_window'] !== $seconds ||
return new \WP_Error('kcfh_reconnect_unverified', 'Mux did not confirm the requested configuration on an inactive channel. Check Live Settings and retry.');
return $verified;
```

**Return examples:** `new \WP_Error('kcfh_reconnect_invalid', 'Invalid reconnect window or missing Mux stream ID.')`; `new \WP_Error('kcfh_mux_stream_busy', 'Mux is busy or its status is unknown. No configuration change was sent.')`; `new \WP_Error('kcfh_reconnect_unverified', 'Mux did not confirm the requested configuration on an inactive channel. Check Live Settings and retry.')`; `$verified`. See signature and full source for other branches.

**Direct callers found:** `Live_Service::refresh_for_client()`, `Live_Scheduler::configure_reconnect_window()`.

---

##### `enable_live_stream()`

**Purpose:** Delegates the enable command to the shared state-changing method.

**Source:** `includes/class-live-service.php:91–93`.

```php
public static function enable_live_stream($live_stream_id)
```

**Direct class calls (first appearance in source):** `Live_Service::set_live_stream_enabled_state()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::set_live_stream_enabled_state($live_stream_id, 'enable');
```

**Return examples:** `self::set_live_stream_enabled_state($live_stream_id, 'enable')`. See signature and full source for other branches.

**Direct callers found:** `Live_Service::refresh_for_client()`, `Live_Scheduler::set_mux_ingest()`.

---

##### `disable_live_stream()`

**Purpose:** Delegates the disable command to the shared state-changing method.

**Source:** `includes/class-live-service.php:99–101`.

```php
public static function disable_live_stream($live_stream_id)
```

**Direct class calls (first appearance in source):** `Live_Service::set_live_stream_enabled_state()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return self::set_live_stream_enabled_state($live_stream_id, 'disable');
```

**Return examples:** `self::set_live_stream_enabled_state($live_stream_id, 'disable')`. See signature and full source for other branches.

**Direct callers found:** `Live_Service::force_stop_configured_stream()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `set_live_stream_enabled_state()`

**Purpose:** Validates configuration, ID and action; sends PUT enable/disable and checks HTTP response. It does not itself decide when to stop.

**Source:** `includes/class-live-service.php:103–140`.

```php
private static function set_live_stream_enabled_state($live_stream_id, $action)
```

**Direct class calls (first appearance in source):** `Live_Service::validate_configuration()` → `Live_Service::auth_headers()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (is_wp_error($configuration)) return $configuration;
if ($live_stream_id === '') {
return new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.');
if (!in_array($action, ['enable', 'disable'], true)) {
return new \WP_Error('mux_live_action', 'Unsupported Mux live stream action.');
$response = wp_remote_request($url, [
if (is_wp_error($response)) return $response;
$status_code = wp_remote_retrieve_response_code($response);
$response_body = wp_remote_retrieve_body($response);
if ($status_code < 200 || $status_code >= 300) {
return new \WP_Error(
return is_array($decoded_body) ? $decoded_body : [];
```

**Return examples:** `new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.')`; `new \WP_Error('mux_live_action', 'Unsupported Mux live stream action.')`; `is_array($decoded_body) ? $decoded_body : []`. See signature and full source for other branches.

**Direct callers found:** `Live_Service::enable_live_stream()`, `Live_Service::disable_live_stream()`.

---

##### `refresh_for_client()`

**Purpose:** Verifies inactive channel, synchronises desired reconnect seconds and session tag, enables if disabled, returns configuration plus previous asset IDs for exclusion.

**Source:** `includes/class-live-service.php:143–172`.

```php
public static function refresh_for_client($client_id, string $session_tag)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_live_stream_id()` → `Live_Service::get_live_stream()` → `Live_Service::synchronise_reconnect_window()` → `Streaming_Settings::reconnect_window()` → `Live_Service::enable_live_stream()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($live_stream_id === '') {
return new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.');
if (is_wp_error($stream)) return $stream;
if (!in_array($stream['status'] ?? '', ['idle', 'disabled'], true) || !empty($stream['active_asset_id'])) {
return new \WP_Error('kcfh_mux_stream_busy', 'The shared Mux stream is still active or its state is unknown. Stop the encoder and wait for Mux to finish before starting another service.');
if (is_wp_error($updated)) return $updated;
if ($stream['status'] === 'disabled') {
if (is_wp_error($enabled)) return $enabled;
return $updated;
```

**Return examples:** `new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.')`; `new \WP_Error('kcfh_mux_stream_busy', 'The shared Mux stream is still active or its state is unknown. Stop the encoder and wait for Mux to finish before starting another service.')`; `$updated`. See signature and full source for other branches.

**Direct callers found:** `Live_Scheduler::select_live_client()`.

---

##### `force_stop_configured_stream()`

**Purpose:** Reads configured channel ID and requests disable; errors if no ID.

**Source:** `includes/class-live-service.php:175–182`.

```php
public static function force_stop_configured_stream()
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_live_stream_id()` → `Live_Service::disable_live_stream()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$live_stream_id = Streaming_Settings::get_live_stream_id();
    if ($live_stream_id === '') {
      return new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.');
    }

    return self::disable_live_stream($live_stream_id);
```

**Return examples:** `new \WP_Error('mux_live_stream_id', 'Mux Live Stream ID is not configured.')`; `self::disable_live_stream($live_stream_id)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `patch_asset_passthrough()`

**Purpose:** PATCHes an asset passthrough value using credentials; separate from stream-level tagging.

**Source:** `includes/class-live-service.php:184–201`.

```php
public static function patch_asset_passthrough($asset_id, $passthrough)
```

**Direct class calls (first appearance in source):** `Live_Service::validate_configuration()` → `Live_Service::auth_headers()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (is_wp_error($configuration)) return $configuration;
$res = wp_remote_request($url, [
if (is_wp_error($res)) return $res;
$code = wp_remote_retrieve_response_code($res);
if ($code < 200 || $code >= 300) {
return new \WP_Error('mux_http', 'Mux PATCH asset failed ('.$code.'): '. wp_remote_retrieve_body($res));
return json_decode(wp_remote_retrieve_body($res), true);
```

**Return examples:** `new \WP_Error('mux_http', 'Mux PATCH asset failed ('.$code.'): '. wp_remote_retrieve_body($res))`; `json_decode(wp_remote_retrieve_body($res), true)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.4 `Asset_Service`

**File:** `includes/class-asset-service.php`

**What it does:** The recording API gateway. Lists and retrieves Mux assets, caches responses, creates clips and static MP4 renditions, and performs asset title/deletion operations.

**How it fits:** Provides recording data to VOD_Assignment, Live_Flip_Service, Core and VOD Manager.

**Responsibility boundary:** Handle remote asset operations, not client ownership decisions.


**Detailed method reference**

##### `init()`

**Purpose:** Reserved initialisation placeholder; currently performs no work.

**Source:** `includes/class-asset-service.php:10–12`.

```php
public static function init()
```

**Read the implementation:**
```php
// Reserved for future (e.g., cron to warm cache, etc.)
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `fetch_assets()`

**Purpose:** Builds authenticated asset list query, checks cache and remote response, normalises records and caches result.

**Source:** `includes/class-asset-service.php:25–142`.

```php
public static function fetch_assets(array $args = [], $cache_ttl = 60)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$token_id || !$token_secret) {
return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
if (!empty($args['page']))   { $qs['page'] = sanitize_text_field($args['page']); }
if (!empty($args['status'])) { $qs['status'] = sanitize_text_field($args['status']); }
if (!empty($args['passthrough'])) { $qs['passthrough'] = sanitize_text_field($args['passthrough']); }
if ($cache_ttl > 0) {
if ($cached !== false) return $cached;
// … other branches omitted …
} elseif (!empty($a['title'])) {
} elseif (!empty($a['passthrough'])) {
return [
if ($cache_ttl > 0) {
return $result;
```

**Return examples:** `new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.')`; `new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body)`; `new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.')`; `$result`. See signature and full source for other branches.

**Direct callers found:** `Connection_Settings_Page::handle_test()`, `Vod_Manager::render()`, `CPT_Client::render_asset_metabox()`, `Admin_UI::render_vod_manager() [backup]`, `Core::list_assets()`.

---

##### `first_public_playback_id()`

**Purpose:** Selects public playback ID if present, otherwise falls back to first ID; not a strict access-control check.

**Source:** `includes/class-asset-service.php:147–155`.

```php
public static function first_public_playback_id(array $asset)
```

**Read the implementation:**
```php
if (empty($asset['playback_ids'])) return null;
        foreach ($asset['playback_ids'] as $p) {
            $policy = isset($p['policy']) ? strtolower(sanitize_text_field($p['policy'])) : 'public';
            if ($policy === 'public' && !empty($p['id'])) return sanitize_text_field($p['id']);
        }
        // fallback to first if policy missing
        return !empty($asset['playback_ids'][0]['id']) ? sanitize_text_field($asset['playback_ids'][0]['id']) : null;
```

**Return examples:** `!empty($asset['playback_ids'][0]['id']) ? sanitize_text_field($asset['playback_ids'][0]['id']) : null`. See signature and full source for other branches.

**Direct callers found:** `Core::first_public_playback_id()`.

---

##### `fetch_asset()`

**Purpose:** Fetches one asset with authentication and transient cache handling.

**Source:** `includes/class-asset-service.php:157–204`.

```php
public static function fetch_asset($asset_id, $cache_ttl = 300)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$token_id || !$token_secret) {
return new \WP_Error('kcfh_mux_creds', 'Mux credentials not configured.');
if ($cache_ttl > 0 && ($cached = get_transient($cache_key)) !== false) return $cached;
$resp = wp_remote_get($url, [
if (is_wp_error($resp)) return $resp;
$code = wp_remote_retrieve_response_code($resp);
$body = wp_remote_retrieve_body($resp);
// … other branches omitted …
return new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body);
if (!is_array($json) || empty($json['data'])) {
return new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.');
if ($cache_ttl > 0) set_transient($cache_key, $asset, $cache_ttl);
return $asset;
```

**Return examples:** `new \WP_Error('kcfh_mux_creds', 'Mux credentials not configured.')`; `new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body)`; `new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.')`; `$asset`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `get_asset()`

**Purpose:** Fetches a single asset by ID, checks cache and response, normalises returned information.

**Source:** `includes/class-asset-service.php:206–263`.

```php
public static function get_asset($asset_id, $cache_ttl = 300)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$asset_id) {
return new \WP_Error('kcfh_mux_assetid', 'Missing Mux Asset ID.');
if (!$token_id || !$token_secret) {
return new \WP_Error('kcfh_mux_creds', 'Mux credentials not configured.');
if ($cache_ttl > 0) {
if ($cached !== false) return $cached;
$resp = wp_remote_get($url, [
// … other branches omitted …
return new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body);
if (!is_array($json) || empty($json['data'])) {
return new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.');
if ($cache_ttl > 0) {
return $normalized;
```

**Return examples:** `new \WP_Error('kcfh_mux_assetid', 'Missing Mux Asset ID.')`; `new \WP_Error('kcfh_mux_creds', 'Mux credentials not configured.')`; `new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code . ': ' . $body)`; `new \WP_Error('kcfh_mux_json', 'Unexpected Mux response.')`; `$normalized`. See signature and full source for other branches.

**Direct callers found:** `Core::get_asset()`.

---

##### `create_static_rendition()`

**Purpose:** POSTs static rendition request to asset endpoint and returns API outcome.

**Source:** `includes/class-asset-service.php:268–288`.

```php
public static function create_static_rendition(string $asset_id, string $resolution = 'highest')
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$token_id || !$token_secret) {
return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
$resp = wp_remote_post($url, [
if (is_wp_error($resp)) return $resp;
$code = wp_remote_retrieve_response_code($resp);
$body = json_decode(wp_remote_retrieve_body($resp), true);
return ($code >= 200 && $code < 300) ? $body : new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code, $body);
```

**Return examples:** `new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.')`; `($code >= 200 && $code < 300) ? $body : new \WP_Error('kcfh_mux_http', 'Mux API HTTP ' . $code, $body)`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_enable_mp4()`, `Vod_Manager::handle_download_mp4()`, `Admin_UI::handle_enable_mp4() [backup]`, `Admin_UI::handle_download_mp4() [backup]`.

---

##### `get_asset_raw()`

**Purpose:** GETs fresh raw asset data with HTTP checks; used for safety-sensitive verification.

**Source:** `includes/class-asset-service.php:291–312`.

```php
public static function get_asset_raw(string $asset_id)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$token_id || !$token_secret) {
return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
$resp = wp_remote_get($url, [
if (is_wp_error($resp)) return $resp;
$code = wp_remote_retrieve_response_code($resp);
$body = json_decode(wp_remote_retrieve_body($resp), true);
if ($code < 200 || $code >= 300 || !is_array($body) || empty($body['data'])) {
return new \WP_Error('kcfh_mux_http', 'Mux asset fetch failed', ['status'=>$code, 'body'=>$body]);
return $body['data'];
```

**Return examples:** `new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.')`; `new \WP_Error('kcfh_mux_http', 'Mux asset fetch failed', ['status'=>$code, 'body'=>$body])`; `$body['data']`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::set_client_vod()`, `VOD_Assignment::delete_unassigned_recording()`, `Vod_Manager::render_editor()`, `Vod_Manager::handle_download_mp4()`, `Vod_Manager::handle_create_clip()`, `Live_Flip_Service::resolve_recent_assets()`, `Live_Flip_Service::check_recording()`, `Live_Flip_Service::complete_recording()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::check_broadcast_stop()`, `Admin_UI::handle_download_mp4() [backup]`, `Asset_Service::update_asset_title()`.

---

##### `list_recording_page()`

**Purpose:** GETs a paginated asset list with optional cursor for recording discovery.

**Source:** `includes/class-asset-service.php:315–337`.

```php
public static function list_recording_page(string $live_stream_id, string $cursor = '')
```

**Direct class calls (first appearance in source):** `Streaming_Settings::has_mux_credentials()` → `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!Streaming_Settings::has_mux_credentials()) {
return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
if ($cursor !== '') $query['cursor'] = $cursor;
$response = wp_remote_get(add_query_arg($query, self::API_BASE . '/assets'), [
if (is_wp_error($response)) return $response;
$status = wp_remote_retrieve_response_code($response);
$body = json_decode(wp_remote_retrieve_body($response), true);
if ($status < 200 || $status >= 300 || !isset($body['data']) || !is_array($body['data'])) {
return new \WP_Error('kcfh_replay_list', 'Could not read Mux recordings.');
return $body;
```

**Return examples:** `new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.')`; `new \WP_Error('kcfh_replay_list', 'Could not read Mux recordings.')`; `$body`. See signature and full source for other branches.

**Direct callers found:** `Live_Flip_Service::check_recording()`.

---

##### `pick_ready_static_name_from_raw()`

**Purpose:** Examines ready static rendition files and chooses a preferred downloadable video filename.

**Source:** `includes/class-asset-service.php:340–360`.

```php
public static function pick_ready_static_name_from_raw(array $raw): ?string
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (isset($raw['static_renditions']['files']) && is_array($raw['static_renditions']['files'])) {
} elseif (isset($raw['static_renditions']) && is_array($raw['static_renditions'])) {
if (!$files) return null;
foreach ($files as $r) {
if (($r['status'] ?? $raw['static_renditions']['status'] ?? '') === 'ready' && $name) $ready[$name] = true;
if (isset($ready['1080p.mp4'])) return '1080p.mp4';
if (isset($ready['highest.mp4'])) return 'highest.mp4';
foreach (array_keys($ready) as $name) {
if (substr($name, -4) === '.mp4') return $name;
return null;
```

**Return examples:** `null`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_download_mp4()`, `Admin_UI::handle_download_mp4() [backup]`.

---

##### `static_download_is_preparing()`

**Purpose:** Checks static rendition status and video files for queued/preparing state.

**Source:** `includes/class-asset-service.php:362–370`.

```php
public static function static_download_is_preparing(array $raw): bool
```

**Read the implementation:**
```php
if (in_array($raw['static_renditions']['status'] ?? '', ['preparing', 'queued'], true)) return true;
    $files = $raw['static_renditions']['files'] ?? $raw['static_renditions'] ?? [];
    foreach (is_array($files) ? $files : [] as $file) {
        if (is_array($file) && in_array($file['status'] ?? '', ['preparing', 'queued'], true) &&
            ($file['resolution'] ?? '') !== 'audio-only') return true;
    }
    return false;
```

**Return examples:** `false`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_download_mp4()`.

---

##### `first_public_playback_id_from_raw()`

**Purpose:** Returns first explicitly public playback ID from raw data, otherwise null.

**Source:** `includes/class-asset-service.php:373–380`.

```php
public static function first_public_playback_id_from_raw(array $raw): ?string
```

**Read the implementation:**
```php
$pbs = $raw['playback_ids'] ?? [];
    foreach ($pbs as $pb) {
        $policy = strtolower($pb['policy'] ?? 'public');
        if ($policy === 'public' && !empty($pb['id'])) return $pb['id'];
    }
    return null;
```

**Return examples:** `null`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::render_editor()`, `Vod_Manager::handle_download_mp4()`, `Admin_UI::handle_download_mp4() [backup]`.

---

##### `build_static_download_url()`

**Purpose:** Constructs Mux static download URL from playback ID and rendition filename.

**Source:** `includes/class-asset-service.php:383–386`.

```php
public static function build_static_download_url(string $playback_id, string $static_name, string $save_as): string
```

**Read the implementation:**
```php
return 'https://stream.mux.com/' . rawurlencode($playback_id) . '/' . rawurlencode($static_name)
        . '?download=' . rawurlencode($save_as);
```

**Direct callers found:** `Vod_Manager::handle_download_mp4()`, `Admin_UI::handle_download_mp4() [backup]`.

---

##### `suggest_filename_from_raw()`

**Purpose:** Chooses filename from available metadata, adds date where available and appends MP4 extension.

**Source:** `includes/class-asset-service.php:389–405`.

```php
public static function suggest_filename_from_raw(array $raw): string
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
foreach ([$metaTitle, $title, $name, $external, $pass] as $try) {
if ($try) { $base = $try; break; }
if (!empty($raw['created_at'])) {
if ($ts) $base .= '_' . date_i18n('Y-m-d', $ts);
return $base . '.mp4';
```

**Return examples:** `$base . '.mp4'`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_download_mp4()`, `Admin_UI::handle_download_mp4() [backup]`.

---

##### `update_asset_title()`

**Purpose:** Verifies asset and preserves other metadata, PATCHes new title and invalidates related cache.

**Source:** `includes/class-asset-service.php:407–466`.

```php
public static function update_asset_title(string $asset_id, string $title)
```

**Direct class calls (first appearance in source):** `Asset_Service::get_asset_raw()` → `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()` → `Asset_Service::bust_cache()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$asset_id || $title === '') {
return new \WP_Error('kcfh_mux_no_asset', 'Missing asset_id or title for update.');
if (is_wp_error($existing)) return $existing;
if (($existing['id'] ?? '') !== $asset_id) return new \WP_Error('kcfh_mux_asset', 'Could not verify the video.');
foreach (['creator_id', 'external_id'] as $field) {
if (isset($existing['meta'][$field]) && is_string($existing['meta'][$field])) {
if (!$token_id || !$token_secret) {
// … other branches omitted …
$code = wp_remote_retrieve_response_code($res);
$body = wp_remote_retrieve_body($res);
if ($code < 200 || $code >= 300) {
return new \WP_Error(
return json_decode($body, true);
```

**Return examples:** `new \WP_Error('kcfh_mux_no_asset', 'Missing asset_id or title for update.')`; `new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.')`; `$res`; `json_decode($body, true)`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::rename_recording()`.

---

##### `delete_asset()`

**Purpose:** DELETEs remote asset, checks API result and invalidates cache.

**Source:** `includes/class-asset-service.php:468–487`.

```php
public static function delete_asset(string $asset_id)
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()` → `Asset_Service::bust_cache()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$token_id || !$token_secret) return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
$response = wp_remote_request(self::API_BASE . '/assets/' . rawurlencode($asset_id), [
if (is_wp_error($response)) return $response;
$status = wp_remote_retrieve_response_code($response);
if ($status < 200 || $status >= 300) {
return new \WP_Error('kcfh_mux_delete', 'Mux did not confirm deletion. Refresh VOD Manager before retrying.');
return true;
```

**Return examples:** `new \WP_Error('kcfh_mux_delete', 'Mux did not confirm deletion. Refresh VOD Manager before retrying.')`; `true`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::delete_unassigned_recording()`.

---

##### `create_asset_clip()`

**Purpose:** Validates source/time range, sends request to create separate clipped asset and returns result.

**Source:** `includes/class-asset-service.php:493–560`.

```php
public static function create_asset_clip( string $source_asset_id, float $start_time, float $end_time, string $title, string $video_quality = 'basic' )
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()` → `Asset_Service::bust_cache()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($source_asset_id === '' || $start_time < 0 || $end_time <= $start_time) {
return new \WP_Error('kcfh_mux_invalid_clip', 'The clip start and end times are invalid.');
if (!$token_id || !$token_secret) {
return new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.');
if (!in_array($video_quality, $allowed_quality, true)) {
$response = wp_remote_post(self::API_BASE . '/assets', [
if (is_wp_error($response)) {
// … other branches omitted …
$status_code = wp_remote_retrieve_response_code($response);
$response_body = wp_remote_retrieve_body($response);
if ($status_code < 200 || $status_code >= 300 || empty($decoded_body['data'])) {
return new \WP_Error(
return $decoded_body['data'];
```

**Return examples:** `new \WP_Error('kcfh_mux_invalid_clip', 'The clip start and end times are invalid.')`; `new \WP_Error('kcfh_mux_creds', 'Mux credentials are not configured.')`; `$response`; `$decoded_body['data']`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_create_clip()`.

---

##### `bust_cache()`

**Purpose:** Invalidates relevant asset/list transients to avoid stale data after changes.

**Source:** `includes/class-asset-service.php:563–566`.

```php
public static function bust_cache(): void
```

**Read the implementation:**
```php
$current_version = (int) get_option('kcfh_streaming_cache_version', 1);
    update_option('kcfh_streaming_cache_version', $current_version + 1, false);
```

**Direct callers found:** `Connection_Settings_Page::handle_save()`, `Asset_Service::update_asset_title()`, `Asset_Service::delete_asset()`, `Asset_Service::create_asset_clip()`.

---

#### 4.5 `Live_Flip_Service`

**File:** `includes/admin/class-live-flip-service.php`

**What it does:** The recording-session investigator. Starts a tracking session, collects and verifies candidate asset IDs, checks Mux for completed recordings and triggers replay assignment when allowed. Also serves public playback AJAX and cache headers.

**How it fits:** Uses Live_Service and Asset_Service for evidence; asks Live_Scheduler whether the service still owns the broadcast; delegates assignment to VOD_Assignment.

**Responsibility boundary:** Own discovery and matching, not service termination. Its current admin folder and public endpoints are a separation concern.


**Detailed method reference**

##### `boot()`

**Purpose:** Registers recording check cron and public player AJAX endpoints, including cache prevention hook.

**Source:** `includes/admin/class-live-flip-service.php:13–20`.

```php
public static function boot(): void
```

**Read the implementation:**
```php
add_action(self::CRON_HOOK, [self::class, 'check_recording'], 10, 3);
        add_action('wp_ajax_' . self::AJAX_CHECK, [self::class, 'ajax_check_vod']);
        add_action('wp_ajax_nopriv_' . self::AJAX_CHECK, [self::class, 'ajax_check_vod']);
        add_action('wp_ajax_' . self::AJAX_LIVE, [self::class, 'ajax_check_live_player']);
        add_action('wp_ajax_nopriv_' . self::AJAX_LIVE, [self::class, 'ajax_check_live_player']);
        add_action('template_redirect', [self::class, 'prevent_client_page_cache']);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `prevent_client_page_cache()`

**Purpose:** Sends cache-prevention headers on relevant client page requests.

**Source:** `includes/admin/class-live-flip-service.php:22–24`.

```php
public static function prevent_client_page_cache(): void
```

**Read the implementation:**
```php
if (isset($_GET['kcfh_client'])) nocache_headers();
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `session()`

**Purpose:** Reads a client's stored recording session, returning an array representation.

**Source:** `includes/admin/class-live-flip-service.php:26–29`.

```php
public static function session(int $client_id): array
```

**Read the implementation:**
```php
$session = get_post_meta($client_id, self::META_SESSION, true);
        return is_array($session) ? $session : [];
```

**Return examples:** `is_array($session) ? $session : []`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::delete_unassigned_recording()`, `VOD_Assignment::assign_verified()`, `VOD_Assignment::cancel_pending()`, `Gallery_Utils::public_player_state()`, `Live_Flip_Service::remember_asset()`, `Live_Flip_Service::capture_recent_assets()`, `Live_Flip_Service::resolve_recent_assets()`, `Live_Flip_Service::check_recording()`, `Dashboard::render()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `begin()`

**Purpose:** Creates a new pending session with channel, unique marker, start time and previous asset IDs, persists it and schedules discovery.

**Source:** `includes/admin/class-live-flip-service.php:31–40`.

```php
public static function begin(int $client_id, string $stream_id, string $tag, int $started, ?array $previous_asset_ids = null): bool
```

**Direct class calls (first appearance in source):** `Live_Flip_Service::schedule()` → `Live_Flip_Service::finish()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$session = ['stream_id' => $stream_id, 'tag' => $tag, 'started' => $started, 'state' => 'pending'];
        if ($previous_asset_ids !== null) $session['previous_asset_ids'] = $previous_asset_ids;
        if (!update_post_meta($client_id, self::META_SESSION, $session)) return false;
        if (!self::schedule($client_id, $tag, 0, 30)) {
            self::finish($client_id, $session, 'review');
            return false;
        }
        return true;
```

**Return examples:** `false`; `true`. See signature and full source for other branches.

**Direct callers found:** `Live_Scheduler::select_live_client()`.

---

##### `schedule()`

**Purpose:** Queues a recording check callback for the specified client/session tag.

**Source:** `includes/admin/class-live-flip-service.php:42–46`.

```php
private static function schedule(int $client_id, string $tag, int $attempt, int $delay): bool
```

**Read the implementation:**
```php
$args = [$client_id, $tag, $attempt];
        if (wp_next_scheduled(self::CRON_HOOK, $args)) return true;
        return (bool) wp_schedule_single_event(time() + $delay, self::CRON_HOOK, $args);
```

**Return examples:** `(bool) wp_schedule_single_event(time() + $delay, self::CRON_HOOK, $args)`. See signature and full source for other branches.

**Direct callers found:** `Live_Flip_Service::begin()`, `Live_Flip_Service::check_recording()`.

---

##### `finish()`

**Purpose:** Copies the supplied session, changes its state and writes the replacement only if the stored previous session matches; it does not itself cancel cron.

**Source:** `includes/admin/class-live-flip-service.php:48–52`.

```php
private static function finish(int $client_id, array $session, string $state): void
```

**Read the implementation:**
```php
$next = $session;
        $next['state'] = $state;
        update_post_meta($client_id, self::META_SESSION, $next, $session);
```

**Direct callers found:** `Live_Flip_Service::begin()`, `Live_Flip_Service::check_recording()`, `Live_Flip_Service::complete_recording()`.

---

##### `observed_ids()`

**Purpose:** Returns unique recording IDs already observed for the session.

**Source:** `includes/admin/class-live-flip-service.php:55–60`.

```php
public static function observed_ids(array $session): array
```

**Read the implementation:**
```php
return array_values(array_unique(array_filter(array_merge(
            (array) ($session['observed_asset_ids'] ?? []),
            [(string) ($session['observed_asset_id'] ?? '')]
        ))));
```

**Direct callers found:** `Live_Flip_Service::matches_asset()`, `Live_Flip_Service::remember_asset()`, `Live_Flip_Service::resolve_recent_assets()`, `Live_Flip_Service::check_recording()`.

---

##### `matches_asset()`

**Purpose:** Checks asset identity against the session's stream, tag, timestamps, prior IDs and observations to establish ownership.

**Source:** `includes/admin/class-live-flip-service.php:62–68`.

```php
public static function matches_asset(array $asset, array $session): bool
```

**Direct class calls (first appearance in source):** `Live_Flip_Service::observed_ids()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (empty($asset['id']) || empty($session['tag']) ||
            ($asset['live_stream_id'] ?? '') !== ($session['stream_id'] ?? '') ||
            (int) ($asset['created_at'] ?? 0) < (int) $session['started'] - 5) return false;
        return in_array($asset['id'], self::observed_ids($session), true) ||
            ($asset['passthrough'] ?? '') === $session['tag'];
```

**Direct callers found:** `VOD_Assignment::delete_unassigned_recording()`, `Live_Flip_Service::check_recording()`, `Live_Flip_Service::complete_recording()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `remember_asset()`

**Purpose:** Adds a verified asset ID to the current pending session, retaining prior parts and first recording time.

**Source:** `includes/admin/class-live-flip-service.php:70–77`.

```php
private static function remember_asset(int $client_id, array $session, array $asset): array
```

**Direct class calls (first appearance in source):** `Live_Flip_Service::observed_ids()` → `Live_Flip_Service::session()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$updated = $session;
        $updated['observed_asset_ids'] = array_values(array_unique(array_merge(self::observed_ids($session), [$asset['id']])));
        $created = (int) $asset['created_at'];
        $updated['first_asset_started'] = min((int) ($session['first_asset_started'] ?? $created), $created);
        if ($updated !== $session) update_post_meta($client_id, self::META_SESSION, $updated, $session);
        return self::session($client_id);
```

**Return examples:** `self::session($client_id)`. See signature and full source for other branches.

**Direct callers found:** `Live_Flip_Service::observe_active_asset()`, `Live_Flip_Service::resolve_recent_assets()`, `Live_Flip_Service::check_recording()`.

---

##### `observe_active_asset()`

**Purpose:** Uses the current channel's active asset and marker to establish recording ownership, then remembers it if verified.

**Source:** `includes/admin/class-live-flip-service.php:79–87`.

```php
public static function observe_active_asset(int $client_id, array $session, array $stream, array $asset): array
```

**Direct class calls (first appearance in source):** `Live_Flip_Service::remember_asset()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (($session['state'] ?? '') !== 'pending' ||
            empty($session['tag']) || ($stream['status'] ?? '') !== 'active' ||
            ($stream['passthrough'] ?? '') !== $session['tag'] || empty($asset['id']) ||
            ($stream['active_asset_id'] ?? '') !== $asset['id'] ||
            ($asset['live_stream_id'] ?? '') !== ($session['stream_id'] ?? '') ||
            (int) ($asset['created_at'] ?? 0) < (int) $session['started'] - 5) return $session;
        return self::remember_asset($client_id, $session, $asset);
```

**Return examples:** `self::remember_asset($client_id, $session, $asset)`. See signature and full source for other branches.

**Direct callers found:** `Live_Flip_Service::check_recording()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `capture_recent_assets()`

**Purpose:** Collects recent asset IDs from the channel while it still carries the session marker.

**Source:** `includes/admin/class-live-flip-service.php:92–104`.

```php
public static function capture_recent_assets(int $client_id, array $session, array $stream): array
```

**Direct class calls (first appearance in source):** `Live_Scheduler::owns_broadcast()` → `Live_Flip_Service::session()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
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
```

**Return examples:** `self::session($client_id)`. See signature and full source for other branches.

**Direct callers found:** `Live_Flip_Service::check_recording()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `resolve_recent_assets()`

**Purpose:** Fetches recent candidate IDs, verifies their details and records matches; preserves unresolved candidates for retry.

**Source:** `includes/admin/class-live-flip-service.php:107–132`.

```php
private static function resolve_recent_assets(int $client_id, array $session): ?array
```

**Direct class calls (first appearance in source):** `Live_Flip_Service::observed_ids()` → `Asset_Service::get_asset_raw()` → `Live_Flip_Service::session()` → `Live_Flip_Service::remember_asset()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
foreach (array_diff((array) ($session['candidate_asset_ids'] ?? []), self::observed_ids($session)) as $id) {
if (in_array($id, (array) ($session['ignored_candidate_ids'] ?? []), true)) continue;
if (is_wp_error($asset) || ($asset['id'] ?? '') !== $id ||
empty($asset['created_at'])) return null;
if ((int) $asset['created_at'] < (int) $session['started']) {
update_post_meta($client_id, self::META_SESSION, $updated, $session);
if (($next['tag'] ?? '') !== ($session['tag'] ?? '') || ($next['state'] ?? '') !== 'pending') return null;
return $unresolved ? null : $session;
```

**Return examples:** `$unresolved ? null : $session`. See signature and full source for other branches.

**Direct callers found:** `Live_Flip_Service::check_recording()`.

---

##### `check_recording()`

**Purpose:** Periodic discovery worker: checks session tag/state, observes active/recent recordings, scans candidates, waits while service is open and flags multiple parts for review instead of publishing one.

**Source:** `includes/admin/class-live-flip-service.php:134–207`.

```php
public static function check_recording(int $client_id, string $tag, int $attempt): void
```

**Step-by-step flow:**

1. Load pending session and reject a stale tag; schedule retry while processing remains possible.
2. Read channel and observe current asset/recent candidates where possible.
3. Verify candidate ownership and scan recording pages; retain partial scan progress across checks.
4. Remember all verified parts; do not complete replay if scheduler still owns the broadcast.
5. If multiple verified IDs exist, mark review; if exactly one, delegate complete_recording.

**Direct class calls (first appearance in source):** `Live_Flip_Service::session()` → `Live_Flip_Service::finish()` → `Live_Scheduler::owns_broadcast()` → `Live_Flip_Service::schedule()` → `Live_Service::get_live_stream()` → `Live_Flip_Service::capture_recent_assets()` → `Asset_Service::get_asset_raw()` → `Live_Flip_Service::observe_active_asset()` → `Live_Flip_Service::resolve_recent_assets()` → `Asset_Service::list_recording_page()` → `Live_Flip_Service::matches_asset()` → `Live_Flip_Service::remember_asset()` → `Live_Flip_Service::observed_ids()` → `Live_Flip_Service::complete_recording()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
if (get_post_type($client_id) !== CPT_Client::POST_TYPE || get_post_status($client_id) !== 'publish') {
return;
if ($attempt >= self::MAX_CHECKS && Live_Scheduler::owns_broadcast($client_id)) $attempt = 0;
if ($attempt >= self::MAX_CHECKS || !self::schedule($client_id, $tag, $attempt + 1, 180)) {
if (!Live_Scheduler::owns_broadcast($client_id)) self::finish($client_id, $session, 'review');
return;
// … other branches omitted …
if (($session['tag'] ?? '') !== $tag || ($session['state'] ?? '') !== 'pending') return;
if ($service_open || Live_Scheduler::owns_broadcast($client_id)) return;
if (count($ids) > 1) {
return;
if ($ids) self::complete_recording($client_id, $session, $ids[0]);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `complete_recording()`

**Purpose:** Fetches the candidate again, checks match/readiness and channel status, then delegates verified assignment or marks review on non-retryable failures.

**Source:** `includes/admin/class-live-flip-service.php:209–232`.

```php
private static function complete_recording(int $client_id, array $session, string $asset_id): void
```

**Step-by-step flow:**

1. Fetch raw candidate and verify ID/session match.
2. Mark review for mismatched or errored asset; otherwise wait until ready and not live.
3. Read channel again; do not assign active asset or ambiguous active channel.
4. Call VOD_Assignment::assign_verified; leave retryable busy/stale/open errors pending, mark other errors for review.

**Direct class calls (first appearance in source):** `Asset_Service::get_asset_raw()` → `Live_Flip_Service::matches_asset()` → `Live_Flip_Service::finish()` → `Live_Service::get_live_stream()` → `VOD_Assignment::assign_verified()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (is_wp_error($asset)) return;
if (($asset['id'] ?? '') !== $asset_id || !self::matches_asset($asset, $session)) {
return;
if (($asset['status'] ?? '') === 'errored') {
return;
if (($asset['status'] ?? '') !== 'ready' || !empty($asset['is_live'])) return;
if (is_wp_error($stream) || !in_array($stream['status'] ?? '', ['idle', 'disabled', 'active'], true)) return;
if (($stream['active_asset_id'] ?? '') === $asset['id'] ||
($stream['status'] === 'active' && empty($stream['active_asset_id']))) return;
if (is_wp_error($saved) && !in_array($saved->get_error_code(), ['kcfh_replay_busy', 'kcfh_replay_stale', 'kcfh_service_open'], true)) {
```

**Direct callers found:** `Live_Flip_Service::check_recording()`.

---

##### `ajax_check_vod()`

**Purpose:** Returns the public player state for a requested client as uncached JSON; does not itself perform recording assignment.

**Source:** `includes/admin/class-live-flip-service.php:235–240`.

```php
public static function ajax_check_vod(): void
```

**Direct class calls (first appearance in source):** `Gallery_Utils::public_player_state()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
nocache_headers();
        $client_id = isset($_GET['client_id']) && is_scalar($_GET['client_id']) ? (int) $_GET['client_id'] : 0;
        $client = $client_id > 0 ? get_post($client_id) : null;
        wp_send_json_success(\KCFH\Streaming\Gallery_Utils::public_player_state($client));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `ajax_check_live_player()`

**Purpose:** Returns the public live-only player state as uncached JSON.

**Source:** `includes/admin/class-live-flip-service.php:242–245`.

```php
public static function ajax_check_live_player(): void
```

**Direct class calls (first appearance in source):** `Gallery_Utils::public_live_only_state()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
nocache_headers();
        wp_send_json_success(Gallery_Utils::public_live_only_state());
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.6 `VOD_Assignment`

**File:** `includes/VOD_Assignment.php`

**What it does:** The recording ownership manager. Writes the client’s asset/playback metadata, enforces exclusive assignment, handles protected rename/deletion and guards automatic replay publication while a session owns the broadcast.

**How it fits:** Calls Asset_Service and checks session/scheduler state; also hosts the shared MySQL advisory lock. Manual and automatic assignment paths differ.

**Responsibility boundary:** Own recording associations. The current callback to close_replayed_selection and shared lock placement are coupling points to review later.


**Detailed method reference**

##### `lock_name()`

**Purpose:** Builds a database-specific advisory lock name from the database and options table, preventing unrelated sites sharing the same lock.

**Source:** `includes/VOD_Assignment.php:7–10`.

```php
private static function lock_name(): string
```

**Read the implementation:**
```php
global $wpdb;
        return 'kcfh_replay_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->options), 0, 40);
```

**Return examples:** `'kcfh_replay_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->options), 0, 40)`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::acquire_lock()`, `VOD_Assignment::release_lock()`.

---

##### `acquire_lock()`

**Purpose:** Requests the MySQL advisory lock without waiting; returns true only if acquired.

**Source:** `includes/VOD_Assignment.php:13–17`.

```php
public static function acquire_lock(): bool
```

**Direct class calls (first appearance in source):** `VOD_Assignment::lock_name()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
global $wpdb;
        $sql = $wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::lock_name());
        return (string) $wpdb->get_var($sql) === '1';
```

**Return examples:** `(string) $wpdb->get_var($sql) === '1'`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::rename_recording()`, `VOD_Assignment::delete_unassigned_recording()`, `VOD_Assignment::assign_verified()`, `VOD_Assignment::unassign()`, `CPT_Client::save_stream_window()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::configure_reconnect_window()`, `Live_Scheduler::defer_live_selection()`, `Live_Scheduler::unset_live_client()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::cancel_preparation()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `release_lock()`

**Purpose:** Releases the same advisory lock after the protected operation.

**Source:** `includes/VOD_Assignment.php:19–22`.

```php
public static function release_lock(): void
```

**Direct class calls (first appearance in source):** `VOD_Assignment::lock_name()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock_name()));
```

**Direct callers found:** `VOD_Assignment::rename_recording()`, `VOD_Assignment::delete_unassigned_recording()`, `VOD_Assignment::assign_verified()`, `VOD_Assignment::unassign()`, `CPT_Client::save_stream_window()`, `Live_Scheduler::set_mux_ingest()`, `Live_Scheduler::configure_reconnect_window()`, `Live_Scheduler::defer_live_selection()`, `Live_Scheduler::unset_live_client()`, `Live_Scheduler::select_live_client()`, `Live_Scheduler::cancel_preparation()`, `Live_Scheduler::check_broadcast_stop()`.

---

##### `set_client_vod()`

**Purpose:** Validates the client and asset ID; empty ID requests unassignment, otherwise fetches fresh Mux data and delegates verified assignment.

**Source:** `includes/VOD_Assignment.php:24–34`.

```php
public static function set_client_vod(int $client_id, string $asset_id)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::unassign()` → `Asset_Service::get_asset_raw()` → `VOD_Assignment::assign_verified()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (get_post_type($client_id) !== CPT_Client::POST_TYPE) {
            return new \WP_Error('kcfh_bad_client', 'Invalid client.');
        }
        if ($asset_id === '') return self::unassign($client_id, '');
        $asset = Asset_Service::get_asset_raw($asset_id);
        if (is_wp_error($asset) || ($asset['id'] ?? '') !== $asset_id) {
            return new \WP_Error('kcfh_mux_fetch', 'Could not verify this recording in Mux. No assignment was changed.');
        }
        return self::assign_verified($client_id, $asset);
```

**Return examples:** `new \WP_Error('kcfh_bad_client', 'Invalid client.')`; `new \WP_Error('kcfh_mux_fetch', 'Could not verify this recording in Mux. No assignment was changed.')`; `self::assign_verified($client_id, $asset)`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::save_meta()`, `Admin_Util::handle_assign_vod()`, `Core::assign_vod_to_client()`.

---

##### `assigned_clients()`

**Purpose:** Finds all clients linked to this asset, including non-public records, to detect duplicate ownership.

**Source:** `includes/VOD_Assignment.php:36–46`.

```php
private static function assigned_clients(string $asset_id): array
```

**Read the implementation:**
```php
// Include non-public records so the same asset cannot be silently reused.
        return get_posts([
            'post_type' => CPT_Client::POST_TYPE,
            'post_status' => array_values(get_post_stati()),
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_key' => '_kcfh_asset_id',
            'meta_value' => $asset_id,
        ]);
```

**Direct callers found:** `VOD_Assignment::rename_recording()`, `VOD_Assignment::delete_unassigned_recording()`, `VOD_Assignment::assign_verified()`, `VOD_Assignment::unassign()`.

---

##### `rename_recording()`

**Purpose:** Locks the operation, renames the remote asset, then updates cached titles for every assigned client.

**Source:** `includes/VOD_Assignment.php:48–60`.

```php
public static function rename_recording(string $asset_id, string $title)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `Asset_Service::update_asset_title()` → `VOD_Assignment::assigned_clients()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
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
```

**Return examples:** `true`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_manage_recording()`.

---

##### `deleted_asset_key()`

**Purpose:** Builds a transient key used to guard an asset against assignment during deletion.

**Source:** `includes/VOD_Assignment.php:62–64`.

```php
private static function deleted_asset_key(string $asset_id): string
```

**Read the implementation:**
```php
return 'kcfh_deleted_vod_' . md5($asset_id);
```

**Return examples:** `'kcfh_deleted_vod_' . md5($asset_id)`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::delete_unassigned_recording()`, `VOD_Assignment::assign_verified()`.

---

##### `delete_unassigned_recording()`

**Purpose:** Locks, rejects assigned/live/processing or potentially pending recordings, verifies the remote asset and channel, reserves the deletion transient, then requests deletion.

**Source:** `includes/VOD_Assignment.php:66–108`.

```php
public static function delete_unassigned_recording(string $asset_id)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `VOD_Assignment::assigned_clients()` → `Asset_Service::get_asset_raw()` → `Live_Service::get_live_stream()` → `Live_Flip_Service::session()` → `Live_Flip_Service::matches_asset()` → `VOD_Assignment::deleted_asset_key()` → `Asset_Service::delete_asset()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!self::acquire_lock()) return new \WP_Error('kcfh_replay_busy', 'Another recording update is running. Try again shortly.');
if (self::assigned_clients($asset_id)) return new \WP_Error('kcfh_vod_assigned', 'This video is linked to a client. Unassign it before deleting.');
if (is_wp_error($asset) || ($asset['id'] ?? '') !== $asset_id) {
return new \WP_Error('kcfh_vod_lookup', 'Could not verify the video in Mux. No deletion was requested.');
if (!empty($asset['is_live']) || !in_array($asset['status'] ?? '', ['ready', 'errored'], true)) {
return new \WP_Error('kcfh_vod_busy', 'A live or processing video cannot be deleted.');
if ($live_stream_id !== '') {
// … other branches omitted …
return new \WP_Error('kcfh_vod_pending', 'This video is still being linked to a client. Wait for replay processing before deleting.');
if (!set_transient($key, '1', 3600) && !get_transient($key)) {
return new \WP_Error('kcfh_vod_guard', 'Could not reserve the video for deletion. Try again shortly.');
return is_wp_error($result) ? new \WP_Error('kcfh_vod_delete', 'Mux did not confirm deletion. Refresh VOD Manager before retrying.') : true;
} finally {
```

**Return examples:** `new \WP_Error('kcfh_vod_lookup', 'Could not verify the video in Mux. No deletion was requested.')`; `new \WP_Error('kcfh_vod_busy', 'A live or processing video cannot be deleted.')`; `new \WP_Error('kcfh_vod_busy', 'Cannot rule out an active broadcast. No deletion was requested.')`; `new \WP_Error('kcfh_vod_pending', 'This video is still being linked to a client. Wait for replay processing before deleting.')`; `new \WP_Error('kcfh_vod_guard', 'Could not reserve the video for deletion. Try again shortly.')`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_manage_recording()`.

---

##### `assign_verified()`

**Purpose:** Finds public playback, checks readiness, locks and rechecks session/ownership/deletion state; writes replay metadata and marks automatic session ready. Manual assignment cancels pending automation.

**Source:** `includes/VOD_Assignment.php:110–163`.

```php
public static function assign_verified(int $client_id, array $asset, ?array $session = null)
```

**Step-by-step flow:**

1. Select a public playback ID and reject missing, live or non-ready assets.
2. Acquire shared lock, check deletion transient, client type and session freshness.
3. For automatic assignment, refuse while scheduler says this client still owns the channel.
4. Reject an asset already linked to a different client; write four replay meta fields.
5. Manual assignment marks session manual. Automatic assignment marks session ready, stores IDs and calls close_replayed_selection; this callback is a remaining dependency on scheduler.
6. Return assignment data or error; always release lock.

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `VOD_Assignment::deleted_asset_key()` → `Live_Flip_Service::session()` → `Live_Scheduler::owns_broadcast()` → `VOD_Assignment::assigned_clients()` → `VOD_Assignment::write_meta()` → `VOD_Assignment::cancel_pending()` → `Live_Scheduler::close_replayed_selection()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
foreach (($asset['playback_ids'] ?? []) as $entry) {
if (($entry['policy'] ?? '') === 'public' && !empty($entry['id'])) {
if (!$asset_id || !$playback || ($asset['status'] ?? '') !== 'ready' || !empty($asset['is_live'])) {
return new \WP_Error('kcfh_not_ready', 'Select a finished recording with public playback. No assignment was changed.');
if (!self::acquire_lock()) {
return new \WP_Error('kcfh_replay_busy', 'Another replay update is running. Please retry.');
if (get_transient(self::deleted_asset_key($asset_id))) {
// … other branches omitted …
return new \WP_Error('kcfh_replay_in_use', 'This recording belongs to another client. Unassign it before moving it.');
if ($session === null) {
return compact('client_id', 'asset_id', 'playback', 'title', 'external_id');
return new \WP_Error('kcfh_replay_write', 'WordPress could not save the recording. Check the assignment before sharing.');
} finally {
```

**Return examples:** `new \WP_Error('kcfh_not_ready', 'Select a finished recording with public playback. No assignment was changed.')`; `new \WP_Error('kcfh_replay_busy', 'Another replay update is running. Please retry.')`; `new \WP_Error('kcfh_vod_deleted', 'This recording was deleted or is awaiting deletion confirmation.')`; `new \WP_Error('kcfh_replay_stale', 'The client or broadcast has changed. No assignment was changed.')`; `new \WP_Error('kcfh_service_open', 'The service is still open. Replay assignment will retry after it ends.')`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::set_client_vod()`, `Live_Flip_Service::complete_recording()`.

---

##### `unassign()`

**Purpose:** Locks, locates affected clients, deletes their replay metadata, verifies removal and cancels pending automatic assignment.

**Source:** `includes/VOD_Assignment.php:165–184`.

```php
public static function unassign(int $client_id, string $asset_id)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::acquire_lock()` → `VOD_Assignment::assigned_clients()` → `VOD_Assignment::cancel_pending()` → `VOD_Assignment::release_lock()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!self::acquire_lock()) {
return new \WP_Error('kcfh_replay_busy', 'Another replay update is running. Please retry.');
foreach ($clients as $id) {
foreach (['_kcfh_playback_id', '_kcfh_asset_id', '_kcfh_vod_title', '_kcfh_external_id'] as $key) {
delete_post_meta($id, $key);
if (metadata_exists('post', $id, $key)) throw new \RuntimeException('Could not remove replay metadata.');
return true;
return new \WP_Error('kcfh_replay_write', 'WordPress could not remove the recording assignment.');
} finally {
```

**Return examples:** `new \WP_Error('kcfh_replay_busy', 'Another replay update is running. Please retry.')`; `true`; `new \WP_Error('kcfh_replay_write', 'WordPress could not remove the recording assignment.')`. See signature and full source for other branches.

**Direct callers found:** `VOD_Assignment::set_client_vod()`, `Admin_Util::handle_assign_vod()`.

---

##### `cancel_pending()`

**Purpose:** Changes existing session to manual and removes its asset/playback fields so automatic discovery cannot overwrite a manual decision.

**Source:** `includes/VOD_Assignment.php:186–192`.

```php
private static function cancel_pending(int $client_id): void
```

**Direct class calls (first appearance in source):** `Live_Flip_Service::session()` → `VOD_Assignment::write_meta()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$session = Live_Flip_Service::session($client_id);
        if (!$session) return;
        $session['state'] = 'manual';
        unset($session['asset_id'], $session['playback_id']);
        self::write_meta($client_id, Live_Flip_Service::META_SESSION, $session);
```

**Direct callers found:** `VOD_Assignment::assign_verified()`, `VOD_Assignment::unassign()`.

---

##### `write_meta()`

**Purpose:** Writes a client meta field and checks the persisted value if WordPress reports no update; throws on a genuine failure.

**Source:** `includes/VOD_Assignment.php:194–198`.

```php
private static function write_meta(int $client_id, string $key, $value): void
```

**Read the implementation:**
```php
if (update_post_meta($client_id, $key, $value) === false && get_post_meta($client_id, $key, true) !== $value) {
            throw new \RuntimeException('Could not save replay metadata.');
        }
```

**Direct callers found:** `VOD_Assignment::assign_verified()`, `VOD_Assignment::cancel_pending()`.

---

#### 4.7 `CPT_Client`

**File:** `includes/class-cpt-client.php`

**What it does:** The WordPress client record manager. Registers the custom post type, displays and saves meta boxes, handles portraits and schedule input, and converts local times to UTC.

**How it fits:** Uses WordPress posts/meta and calls scheduler validation/rescheduling.

**Responsibility boundary:** Currently combines persistence, editing UI and scheduling coordination; separate these gradually if needed.


**Detailed method reference**

##### `init()`

**Purpose:** Registers WordPress hooks for client type, meta boxes, saving, assets and notices.

**Source:** `includes/class-cpt-client.php:17–26`.

```php
public static function init()
```

**Read the implementation:**
```php
add_action('init', [__CLASS__, 'register']);
    add_action('add_meta_boxes', [__CLASS__, 'meta_boxes']);
    add_action('save_post_' . self::POST_TYPE, [__CLASS__, 'save_stream_window'], 5);
    add_action('transition_post_status', [__CLASS__, 'note_publication'], 10, 3);
    add_action('save_post_' . self::POST_TYPE, [__CLASS__, 'save_meta']);
    add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);
    add_action('admin_notices', [__CLASS__, 'show_replay_save_notice']);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `note_publication()`

**Purpose:** Records publication-related changes for client handling.

**Source:** `includes/class-cpt-client.php:28–32`.

```php
public static function note_publication($new_status, $old_status, $post): void
```

**Read the implementation:**
```php
if ($post->post_type === self::POST_TYPE && $new_status === 'publish' && $old_status !== 'publish') {
      self::$newly_published[(int) $post->ID] = true;
    }
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `show_replay_save_notice()`

**Purpose:** Displays replay-related feedback after saving the client editor.

**Source:** `includes/class-cpt-client.php:34–50`.

```php
public static function show_replay_save_notice(): void
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (isset($_GET['kcfh_replay_failed']) && $screen && $screen->post_type === self::POST_TYPE) {
if (isset($_GET['kcfh_schedule_invalid']) && $screen && $screen->post_type === self::POST_TYPE) {
if (isset($_GET['kcfh_schedule_booking']) && $screen && $screen->post_type === self::POST_TYPE) {
if (is_array($notice)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `booking_notice()`

**Purpose:** Displays a scheduling conflict/warning notice in the editor.

**Source:** `includes/class-cpt-client.php:52–57`.

```php
private static function booking_notice(string $message, bool $blocking): void
```

**Read the implementation:**
```php
set_transient('kcfh_schedule_booking_' . get_current_user_id(), ['message' => $message, 'blocking' => $blocking], 120);
    add_filter('redirect_post_location', static function ($url) {
      return add_query_arg('kcfh_schedule_booking', '1', $url);
    });
```

**Direct callers found:** `CPT_Client::save_stream_window()`.

---

##### `describe_booking()`

**Purpose:** Formats the conflicting client's name and schedule into a human-readable description.

**Source:** `includes/class-cpt-client.php:59–62`.

```php
private static function describe_booking(int $start, int $end): string
```

**Read the implementation:**
```php
$format = get_option('date_format') . ' ' . get_option('time_format');
    return wp_date($format, $start) . ' – ' . ($end ? wp_date($format, $end) : 'no end time');
```

**Return examples:** `wp_date($format, $start) . ' – ' . ($end ? wp_date($format, $end) : 'no end time')`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::save_stream_window()`.

---

##### `enqueue_admin_assets()`

**Purpose:** Loads client editor scripts/styles for scheduling and image tools.

**Source:** `includes/class-cpt-client.php:64–207`.

```php
public static function enqueue_admin_assets($hook_suffix)
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!in_array($hook_suffix, ['post.php', 'post-new.php'], true)) {
return;
if (!$screen || $screen->post_type !== self::POST_TYPE) {
return;
if (!match) return 0;
return Math.floor((hour * 60 + Number(match[2])) / 15);
if (active >= 0) options[active].setAttribute('aria-selected', 'false');
// … other branches omitted …
} else if (event.key === 'Escape' && !list.hidden) {
} else if (event.key === 'Enter' && !list.hidden) {
if (active >= 0) select(active);
if (event.target.closest('[role="option"]')) event.preventDefault();
if (option) select(Number(option.dataset.index));
```

**Return examples:** `Math.floor((hour * 60 + Number(match[2])) / 15)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `register()`

**Purpose:** Registers the custom post type and its WordPress configuration.

**Source:** `includes/class-cpt-client.php:219–235`.

```php
public static function register()
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `meta_boxes()`

**Purpose:** Registers client details, scheduling, asset and image-framing meta boxes.

**Source:** `includes/class-cpt-client.php:239–267`.

```php
public static function meta_boxes()
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_image_framing_metabox()`

**Purpose:** Renders portrait crop position and zoom controls.

**Source:** `includes/class-cpt-client.php:269–395`.

```php
public static function render_image_framing_metabox($post)
```

**Direct class calls (first appearance in source):** `CPT_Client::normalise_image_position()` → `CPT_Client::normalise_image_zoom()`. These are possible calls, not a guaranteed execution sequence.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `SetUpScheduleDebuger()`

**Purpose:** Displays stored UTC start/end, next scheduled cron events and current live client as a debugging panel.

**Source:** `includes/class-cpt-client.php:397–414`.

```php
public static function SetUpScheduleDebuger($post)
```

**Read the implementation:**
```php
$startUtc = (int) get_post_meta($post->ID, \KCFH\Streaming\CPT_Client::META_START_AT, true);
    $endUtc   = (int) get_post_meta($post->ID, \KCFH\Streaming\CPT_Client::META_END_AT, true);

    $nextStart = wp_next_scheduled(\KCFH\Streaming\Live_Scheduler::HOOK_START, [$post->ID]);
    $nextEnd   = wp_next_scheduled(\KCFH\Streaming\Live_Scheduler::HOOK_END,   [$post->ID]);

    echo '<p><strong>Stored UTC</strong><br>';
    echo 'Start: '.($startUtc ? date_i18n('Y-m-d H:i:s', $startUtc) : '—').' UTC<br>';
    echo 'End: '.($endUtc ? date_i18n('Y-m-d H:i:s', $endUtc) : '—').' UTC</p>';

    echo '<p><strong>Next scheduled</strong><br>';
    echo 'Start: '.($nextStart ? date_i18n('Y-m-d H:i:s', $nextStart) : '—').' (site time)<br>';
    echo 'End: '.($nextEnd ? date_i18n('Y-m-d H:i:s', $nextEnd) : '—').' (site time)</p>';

    $live = (int) get_option(\KCFH\Streaming\Admin_UI::OPT_LIVE_CLIENT, 0);
    echo '<p><strong>Current Live Client:</strong> '.($live ?: 'none').' </p>';
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_meta()`

**Purpose:** Renders client metadata form fields.

**Source:** `includes/class-cpt-client.php:416–439`.

```php
public static function render_meta($post)
```

**Direct class calls (first appearance in source):** `CPT_Client::render_client_details()` → `CPT_Client::render_stream_timeframe_metabox()` → `CPT_Client::render_asset_metabox()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
//creates the nonce
    //kcfh_client_save - the action
    //kcfh_client_nonce - the field name
    wp_nonce_field('kcfh_client_save', 'kcfh_client_nonce');
    //$asset_id = get_post_meta($post->ID, '_kcfh_asset_id', true);


    ?>
    <style>
      .kcfh-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;max-width:800px}
    </style>

    <div class="kcfh-grid">

      <?php
        self::render_client_details($post);
        self::render_stream_timeframe_metabox($post);
        self::render_asset_metabox($post);
      ?>

    </div>
      <?php
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_asset_metabox()`

**Purpose:** Renders the recording association controls in the client editor.

**Source:** `includes/class-cpt-client.php:452–494`.

```php
public static function render_asset_metabox($post)
```

**Direct class calls (first appearance in source):** `Asset_Service::fetch_assets()` → `CPT_Client::GetPostsWithAssetIDS()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
true // return a single value instead of an array
```

**Direct callers found:** `CPT_Client::render_meta()`.

---

##### `render_stream_timeframe_metabox()`

**Purpose:** Renders schedule start/end date and time controls.

**Source:** `includes/class-cpt-client.php:496–540`.

```php
public static function render_stream_timeframe_metabox($post)
```

**Direct callers found:** `CPT_Client::render_meta()`.

---

##### `render_client_details()`

**Purpose:** Renders client details UI such as life dates and visibility.

**Source:** `includes/class-cpt-client.php:543–574`.

```php
public static function render_client_details($post)
```

**Direct callers found:** `CPT_Client::render_meta()`.

---

##### `save_meta()`

**Purpose:** Validates client save context and permissions, sanitises fields, writes metadata and delegates schedule/recording changes.

**Source:** `includes/class-cpt-client.php:587–628`.

```php
public static function save_meta($post_id)
```

**Direct class calls (first appearance in source):** `CPT_Client::normalise_image_position()` → `CPT_Client::normalise_image_zoom()` → `VOD_Assignment::set_client_vod()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!isset($_POST['kcfh_client_nonce']) || !wp_verify_nonce($_POST['kcfh_client_nonce'], 'kcfh_client_save')) return;
if (!current_user_can('edit_post', $post_id)) return;
if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
update_post_meta($post_id, '_kcfh_dob', $dob);
update_post_meta($post_id, '_kcfh_dod', $dod);
update_post_meta($post_id, self::META_IMAGE_POSITION_X, $image_position_x);
update_post_meta($post_id, self::META_IMAGE_POSITION_Y, $image_position_y);
// … other branches omitted …
update_post_meta($post_id, '_kcfh_show_in_gallery', $show_gallery);
if (isset($_POST['kcfh_asset_id']) && is_string($_POST['kcfh_asset_id'])) {
if ($new_asset_id !== (string) get_post_meta($post_id, self::KCFH_ASSET_ID, true)) {
if (is_wp_error($assignment)) {
return add_query_arg('kcfh_replay_failed', '1', $url);
```

**Return examples:** `add_query_arg('kcfh_replay_failed', '1', $url)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `save_stream_window()`

**Purpose:** Parses submitted schedule values, checks conflicts, saves UTC timestamps and reschedules hooks through Live_Scheduler.

**Source:** `includes/class-cpt-client.php:631–695`.

```php
public static function save_stream_window($post_id): void
```

**Direct class calls (first appearance in source):** `CPT_Client::schedule_time_to_local_input()` → `CPT_Client::schedule_fields_to_local_input()` → `CPT_Client::local_input_to_utc_ts()` → `VOD_Assignment::acquire_lock()` → `CPT_Client::booking_notice()` → `Live_Scheduler::booking_conflict()` → `CPT_Client::describe_booking()` → `VOD_Assignment::release_lock()` → `Live_Scheduler::reschedule_for_client()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'kcfh_stream_window') ||
!current_user_can('edit_post', $post_id) || wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
if (isset($_POST['kcfh_live_start_time']) || isset($_POST['kcfh_live_end_time'])) {
} elseif (isset($_POST['kcfh_live_start_date']) || isset($_POST['kcfh_live_end_date'])) {
} elseif (isset($_POST['kcfh_live_start_local'], $_POST['kcfh_live_end_local'])) {
return;
if (($start_input !== '' && !$start_utc) || ($end_input !== '' && !$end_utc) ||
// … other branches omitted …
return;
update_post_meta($post_id, self::META_START_AT, $start_utc);
update_post_meta($post_id, self::META_END_AT, $end_utc);
} finally {
if (get_post_status($post_id) === 'publish') Live_Scheduler::reschedule_for_client($post_id, $start_utc, $end_utc);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `normalise_image_position()`

**Purpose:** Clamps image position to allowed range with default for invalid data.

**Source:** `includes/class-cpt-client.php:697–703`.

```php
private static function normalise_image_position($value): int
```

**Read the implementation:**
```php
if ($value === '' || !is_numeric($value)) {
      return 50;
    }

    return max(0, min(100, (int) round((float) $value)));
```

**Return examples:** `50`; `max(0, min(100, (int) round((float) $value)))`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::render_image_framing_metabox()`, `CPT_Client::save_meta()`.

---

##### `normalise_image_zoom()`

**Purpose:** Clamps image zoom to allowed range with default for invalid data.

**Source:** `includes/class-cpt-client.php:705–711`.

```php
private static function normalise_image_zoom($value): int
```

**Read the implementation:**
```php
if ($value === '' || !is_numeric($value)) {
      return 100;
    }

    return max(100, min(200, (int) round((float) $value)));
```

**Return examples:** `100`; `max(100, min(200, (int) round((float) $value)))`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::render_image_framing_metabox()`, `CPT_Client::save_meta()`.

---

##### `schedule_time_to_local_input()`

**Purpose:** Converts a stored UTC timestamp to a local input string.

**Source:** `includes/class-cpt-client.php:714–720`.

```php
private static function schedule_time_to_local_input($date, $time): ?string
```

**Direct class calls (first appearance in source):** `CPT_Client::schedule_fields_to_local_input()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!is_string($time)) return null;
    $time = trim(wp_unslash($time));
    if ($time === '') return self::schedule_fields_to_local_input($date, '', '', '');
    if (!preg_match('~\A(0?[1-9]|1[0-2]):([0-5][0-9])[ \t]*([ap]m)\z~i', $time, $parts)) return null;
    return self::schedule_fields_to_local_input($date, $parts[1], $parts[2], strtolower($parts[3]));
```

**Return examples:** `self::schedule_fields_to_local_input($date, $parts[1], $parts[2], strtolower($parts[3]))`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::save_stream_window()`.

---

##### `schedule_fields_to_local_input()`

**Purpose:** Produces local date and time fields from a saved schedule value.

**Source:** `includes/class-cpt-client.php:722–737`.

```php
private static function schedule_fields_to_local_input($date, $hour, $minute, $period): ?string
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!is_string($date) || !is_string($hour) || !is_string($minute)) return null;
if ($date === '' && $hour === '' && $minute === '') return '';
if (!in_array($period, ['am', 'pm'], true) ||
return null;
return sprintf('%04d-%02d-%02dT%02d:%02d', $date_parts[3], $date_parts[2], $date_parts[1], $hour_24, (int) $minute);
```

**Return examples:** `null`; `sprintf('%04d-%02d-%02dT%02d:%02d', $date_parts[3], $date_parts[2], $date_parts[1], $hour_24, (int) $minute)`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::save_stream_window()`, `CPT_Client::schedule_time_to_local_input()`.

---

##### `local_input_to_utc_ts()`

**Purpose:** Parses local input into a UTC timestamp using the WordPress timezone.

**Source:** `includes/class-cpt-client.php:740–754`.

```php
private static function local_input_to_utc_ts($input)
```

**Direct class calls (first appearance in source):** `DateTime::createFromFormat()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!$input) return 0;
    try {
        $tz    = wp_timezone(); // uses Settings → General timezone (e.g., Pacific/Auckland)
        $local = \DateTime::createFromFormat('!Y-m-d\TH:i', $input, $tz);
        if (!$local || $local->format('Y-m-d\TH:i') !== $input) return 0;

        // Move to UTC and return Unix timestamp
        $local->setTimezone(new \DateTimeZone('UTC'));
        return (int) $local->format('U');
    } catch (\Throwable $e) {
        error_log('[KCFH] local_input_to_utc_ts error: ' . $e->getMessage());
        return 0;
    }
```

**Return examples:** `(int) $local->format('U')`; `0`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::save_stream_window()`.

---

##### `GetPostsWithAssetIDS()`

**Purpose:** Queries clients with assigned recording asset IDs.

**Source:** `includes/class-cpt-client.php:756–777`.

```php
private static function GetPostsWithAssetIDS(): array
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
foreach ($assigned_posts as $cid) { // loops through each client
if ($aid) $assigned_ids[$aid] = (int)$cid;
return $assigned_posts;
```

**Return examples:** `$assigned_posts`. See signature and full source for other branches.

**Direct callers found:** `CPT_Client::render_asset_metabox()`.

---

#### 4.8 `Core`

**File:** `includes/class-core.php`

**What it does:** A convenience façade: gives callers short routes to asset queries, thumbnails, URLs and VOD operations.

**How it fits:** Delegates to Asset_Service and VOD_Assignment.

**Responsibility boundary:** Remain thin; do not turn into a second scheduler or API gateway.


**Detailed method reference**

##### `list_assets()`

**Purpose:** Delegates list operation to Asset_Service.

**Source:** `includes/class-core.php:14–16`.

```php
public static function list_assets(array $args = [], int $cache_ttl = 60)
```

**Direct class calls (first appearance in source):** `Asset_Service::fetch_assets()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return Asset_Service::fetch_assets($args, $cache_ttl);
```

**Return examples:** `Asset_Service::fetch_assets($args, $cache_ttl)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `get_asset()`

**Purpose:** Delegates single-asset retrieval to Asset_Service.

**Source:** `includes/class-core.php:19–21`.

```php
public static function get_asset(string $asset_id, int $cache_ttl = 300)
```

**Direct class calls (first appearance in source):** `Asset_Service::get_asset()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return Asset_Service::get_asset($asset_id, $cache_ttl);
```

**Return examples:** `Asset_Service::get_asset($asset_id, $cache_ttl)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `first_public_playback_id()`

**Purpose:** Delegates playback ID selection to Asset_Service.

**Source:** `includes/class-core.php:24–26`.

```php
public static function first_public_playback_id(array $asset)
```

**Direct class calls (first appearance in source):** `Asset_Service::first_public_playback_id()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return Asset_Service::first_public_playback_id($asset);
```

**Return examples:** `Asset_Service::first_public_playback_id($asset)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `thumbnail()`

**Purpose:** Builds Mux thumbnail URL from playback ID and sizing/time parameters.

**Source:** `includes/class-core.php:29–34`.

```php
public static function thumbnail(string $playback_id, int $w=640, int $h=360, int $sec=2): string
```

**Read the implementation:**
```php
$w = max(1, $w); $h = max(1, $h); $sec = max(0, $sec);
    $base = 'https://image.mux.com/' . rawurlencode($playback_id) . '/thumbnail.jpg';
    $qs   = ['width'=>$w,'height'=>$h,'time'=>$sec,'fit_mode'=>'smartcrop'];
    return add_query_arg($qs, $base);
```

**Return examples:** `add_query_arg($qs, $base)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `current_page_url()`

**Purpose:** Builds current page URL, using referrer for AJAX where available.

**Source:** `includes/class-core.php:37–44`.

```php
public static function current_page_url(): string
```

**Read the implementation:**
```php
if (defined('DOING_AJAX') && DOING_AJAX) {
      $ref = wp_get_referer();
      if ($ref) return $ref;
    }
    $req = sanitize_text_field($_SERVER['REQUEST_URI'] ?? '/');
    return home_url(add_query_arg([], $req));
```

**Return examples:** `home_url(add_query_arg([], $req))`. See signature and full source for other branches.

**Direct callers found:** `View::detail_link()`.

---

##### `assign_vod_to_client()`

**Purpose:** Delegates manual replay assignment to VOD_Assignment.

**Source:** `includes/class-core.php:49–51`.

```php
public static function assign_vod_to_client(int $client_id, string $asset_id)
```

**Direct class calls (first appearance in source):** `VOD_Assignment::set_client_vod()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
return VOD_Assignment::set_client_vod($client_id, $asset_id);
```

**Return examples:** `VOD_Assignment::set_client_vod($client_id, $asset_id)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `get_client_vod_meta()`

**Purpose:** Reads cached replay metadata from the client record.

**Source:** `includes/class-core.php:56–65`.

```php
public static function get_client_vod_meta(int $client_id): array
```

**Read the implementation:**
```php
return [
      'asset_id'    => get_post_meta($client_id, '_kcfh_asset_id', true),
      'playback_id' => get_post_meta($client_id, '_kcfh_playback_id', true),
      'vod_title'   => get_post_meta($client_id, '_kcfh_vod_title', true),
      'external_id' => get_post_meta($client_id, '_kcfh_external_id', true),
      'dob'         => get_post_meta($client_id, '_kcfh_dob', true),
      'dod'         => get_post_meta($client_id, '_kcfh_dod', true),
    ];
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

### Admin interface

#### 4.9 `Admin_UI`

**File:** `includes/class-admin.php`

**What it does:** The active admin bootstrap wrapper. Starts Menu and registers older AJAX hooks; also provides shared constants used by other classes.

**How it fits:** Loaded by the main plugin entry point.

**Responsibility boundary:** Only wiring. Some registered MP4 AJAX callbacks are not declared in the current Vod_Manager source; verify actual usage before cleanup.


**Detailed method reference**

##### `boot()`

**Purpose:** Bootstraps the current admin menu module rather than rendering every page itself.

**Source:** `includes/class-admin.php:13–47`.

```php
public static function boot()
```

**Direct class calls (first appearance in source):** `Menu::boot()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!is_admin()) return;
if (!class_exists(__NAMESPACE__ . '\\Asset_Service')) {
if (!class_exists(__NAMESPACE__ . '\\Live_Service')) {
if (!class_exists(__NAMESPACE__ . '\\Admin_Util')) {
add_action('wp_ajax_kcfh_prepare_mp4', [Vod_Manager::class, 'ajax_prepare_mp4']);
add_action('wp_ajax_kcfh_check_mp4_status', [Vod_Manager::class, 'ajax_check_mp4_status']);
return;
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.10 `Menu`

**File:** `includes/admin/class-menu.php`

**What it does:** The admin router. Registers WordPress menu pages and admin-post endpoints so a submitted action reaches the correct handler.

**How it fits:** Routes to Dashboard, Live, Vod_Manager, Connection_Settings_Page, All_Clients_Page and Admin_Util.

**Responsibility boundary:** Route requests; do not implement streaming policy.


**Detailed method reference**

##### `boot()`

**Purpose:** Registers admin menu, toolbar, assets, notices and administrative form handlers.

**Source:** `includes/admin/class-menu.php:9–29`.

```php
public static function boot(): void
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
add_action('admin_menu', [__CLASS__, 'register_menus']);
add_action('edit_form_top', [AdminToolbar::class, 'render_client_editor']);
add_action('admin_enqueue_scripts', [Live::class, 'enqueue_assets']);
add_action('admin_notices', [Connection_Settings_Page::class, 'render_setup_notice']);
add_action('admin_post_kcfh_set_live',             [Live::class, 'handle_set_live']);
add_action('admin_post_kcfh_set_mux_ingest',       [Live::class, 'handle_mux_ingest']);
add_action('admin_post_kcfh_save_live_settings',   [Live::class, 'handle_save_live_settings']);
// … other branches omitted …
add_action('admin_post_kcfh_enable_mp4',           [Vod_Manager::class, 'handle_enable_mp4']);
add_action('admin_post_kcfh_download_mp4',         [Vod_Manager::class, 'handle_download_mp4']);
add_action('admin_post_kcfh_manage_recording',    [Vod_Manager::class, 'handle_manage_recording']);
add_action('admin_post_kcfh_create_vod_clip',      [Vod_Manager::class, 'handle_create_clip']);
add_action('admin_post_kcfh_assign_vod', ['KCFH\\Streaming\\Admin_Util', 'handle_assign_vod']);
```

**Direct callers found:** `Admin_UI::boot()`, `Admin_UI::boot() [backup]`.

---

##### `register_menus()`

**Purpose:** Registers top-level and submenu pages with WordPress capability requirements.

**Source:** `includes/admin/class-menu.php:31–51`.

```php
public static function register_menus(): void
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.11 `Dashboard`

**File:** `includes/admin/class-dashboard.php`

**What it does:** The staff-facing operational overview. Renders client and live-stream information and available actions.

**How it fits:** Reads operational state and renders admin controls.

**Responsibility boundary:** Display facts and submit requests; do not duplicate lifecycle rules.


**Detailed method reference**

##### `render()`

**Purpose:** Checks access, reads current clients, schedules and channel status, then renders the staff dashboard and available actions.

**Source:** `includes/admin/class-dashboard.php:13–121`.

```php
public static function render(): void
```

**Direct class calls (first appearance in source):** `AdminToolbar::render()` → `Live_Scheduler::displayed_live_client()` → `Live_Scheduler::prepared_client()` → `Live_Scheduler::timeout_requires_restart()` → `Streaming_Settings::get_live_stream_id()` → `Live_Scheduler::has_ended()` → `Live_Flip_Service::session()` → `Admin_Util::DisplayIsLive()` → `Admin_Util::DownloadVODForClient()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
if (isset($_GET['kcfh_live_error'])) {
if ($error) echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
if ($has_ended) {
} elseif ($is_prepared && !$is_live) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.12 `Live`

**File:** `includes/admin/class-live.php`

**What it does:** The live settings controller. Displays connection state, embeds and timing settings; receives requests for live selection, ingest controls and reconnect configuration.

**How it fits:** Uses scheduler/service/settings classes for operational work.

**Responsibility boundary:** Validate permissions and input, delegate work, display results.


**Detailed method reference**

##### `enqueue_assets()`

**Purpose:** Enqueues administrative assets for relevant screens.

**Source:** `includes/admin/class-live.php:12–30`.

```php
public static function enqueue_assets($hook_suffix): void
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($page !== 'kcfh_live_settings') {
return;
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_settings()`

**Purpose:** Renders Live Settings with configured IDs, timeout, gallery image, actual Mux state and reconnect preferences.

**Source:** `includes/admin/class-live.php:32–176`.

```php
public static function render_settings(): void
```

**Direct class calls (first appearance in source):** `AdminToolbar::render()` → `Live_Scheduler::displayed_live_client()` → `Streaming_Settings::get_rtmp_url()` → `Streaming_Settings::get_rtmp_stream_key()` → `Streaming_Settings::get_live_stream_id()` → `Live_Scheduler::timeout_minutes()` → `Streaming_Settings::reconnect_window()` → `Streaming_Settings::get_value_source()` → `Live_Service::get_live_stream()` → `Live::render_embed_tools()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
if (!$rtmp_url || !$stream_key) {
if (!$stream_id) {
if (is_array($reconnect_notice)) {
echo '<p class="description">Default: 1800 seconds (30 minutes). Mux may keep the recording open for this long after the encoder disconnects. WordPress protects the service independently. Changes are deferred while a service is reserved.</p>';
if ($stream_key) {
if ($stream_id && class_exists(Live_Service::class)) {
// … other branches omitted …
if (!isset($ls['reconnect_window']) || $reconn !== $desired_window) {
if ($latency === 'standard' && $desired_window > 60 && empty($ls['use_slate_for_standard_latency'])) {
if (is_array($ls) && isset($ls['playback_ids']) && is_array($ls['playback_ids'])) {
foreach ($ls['playback_ids'] as $id) {
if (($id['id'] ?? '') === $live_playback && ($id['policy'] ?? '') === 'public') {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `mux_player_url()`

**Purpose:** Constructs a direct Mux player URL from playback ID.

**Source:** `includes/admin/class-live.php:178–182`.

```php
public static function mux_player_url(string $playback_id): string
```

**Read the implementation:**
```php
$playback_id = trim($playback_id);
        return preg_match('/^[A-Za-z0-9_-]+$/D', $playback_id)
            ? 'https://player.mux.com/' . rawurlencode($playback_id) : '';
```

**Direct callers found:** `Live::render_embed_tools()`.

---

##### `render_embed_tools()`

**Purpose:** Renders shortcode, iframe and direct-player examples with copy controls.

**Source:** `includes/admin/class-live.php:184–235`.

```php
private static function render_embed_tools(string $playback_id, ?bool $verified_public): void
```

**Direct class calls (first appearance in source):** `Live::mux_player_url()` → `Live::render_copy_field()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!button) return;
if (!field) return;
```

**Direct callers found:** `Live::render_settings()`.

---

##### `render_copy_field()`

**Purpose:** Renders a labelled copyable field and associated button.

**Source:** `includes/admin/class-live.php:237–246`.

```php
private static function render_copy_field(string $key, string $label, string $value): void
```

**Read the implementation:**
```php
$field_id = 'kcfh-embed-' . $key;
        ?>
        <p><label for="<?php echo esc_attr($field_id); ?>"><strong><?php echo esc_html($label); ?></strong></label></p>
        <textarea id="<?php echo esc_attr($field_id); ?>" rows="<?php echo $key === 'mux-iframe' ? '3' : '1'; ?>" readonly
                  class="large-text code" spellcheck="false"><?php echo esc_textarea($value); ?></textarea>
        <p><button type="button" class="button" data-kcfh-copy="<?php echo esc_attr($field_id); ?>"
                   aria-label="<?php echo esc_attr('Copy ' . $label); ?>">Copy</button></p>
        <?php
```

**Direct callers found:** `Live::render_embed_tools()`.

---

##### `handle_set_live()`

**Purpose:** Checks permission and nonce, passes selected client or unset action to the scheduler and redirects with result.

**Source:** `includes/admin/class-live.php:248–268`.

```php
public static function handle_set_live(): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::cancel_preparation()` → `Live_Scheduler::unset_live_client()` → `Live_Scheduler::select_live_client()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
check_admin_referer('kcfh_set_live_'.$client_id);
if ($mode === 'cancel' && $client_id > 0) {
} elseif ($mode === 'unset' && $client_id > 0) {
if (is_wp_error($result)) {
wp_safe_redirect($url);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_mux_ingest()`

**Purpose:** Validates the administrative enable/disable request, delegates to scheduler and redirects.

**Source:** `includes/admin/class-live.php:270–285`.

```php
public static function handle_mux_ingest(): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::set_mux_ingest()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options') || !current_user_can('kcfh_streaming_access')) wp_die('Nope');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('Use the Dashboard controls.');
check_admin_referer('kcfh_set_mux_ingest');
if (!in_array($action, ['enable', 'disable'], true) || ($_POST['confirm_change'] ?? '') !== '1') {
wp_safe_redirect(admin_url('admin.php?page=kcfh_streaming'));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_save_live_settings()`

**Purpose:** Checks capability/nonce, saves playback ID, timeout and gallery image settings.

**Source:** `includes/admin/class-live.php:287–314`.

```php
public static function handle_save_live_settings(): void
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
check_admin_referer('kcfh_save_live_settings');
update_option(Constants::OPT_LIVE_PLAYBACK, $playback);
if ($timeout_minutes !== false) {
update_option(Live_Scheduler::OPT_TIMEOUT_MINUTES, $timeout_minutes, false);
if ($default_image_id && wp_attachment_is_image($default_image_id)) {
update_option(Constants::OPT_DEFAULT_GALLERY_IMAGE, $default_image_id);
delete_option(Constants::OPT_DEFAULT_GALLERY_IMAGE);
wp_safe_redirect(admin_url('admin.php?page=kcfh_live_settings'));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_set_reconnect_window()`

**Purpose:** Validates submitted seconds and channel ID, invokes scheduler configuration method, then redirects with notice.

**Source:** `includes/admin/class-live.php:316–332`.

```php
public static function handle_set_reconnect_window(): void
```

**Direct class calls (first appearance in source):** `Live_Scheduler::configure_reconnect_window()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options') || !current_user_can('kcfh_streaming_access')) wp_die('Permission denied');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('Use the Live Settings form.');
check_admin_referer('kcfh_set_reconnect_window');
wp_safe_redirect(admin_url('admin.php?page=kcfh_live_settings'));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.13 `Connection_Settings_Page`

**File:** `includes/admin/class-connection-settings.php`

**What it does:** The connection setup screen. Displays fields and setup notices, handles saving/testing connections, and presents safe error messages.

**How it fits:** Uses Streaming_Settings, Live_Service and Asset_Service.

**Responsibility boundary:** Do not own encryption or raw Mux request implementation.


**Detailed method reference**

##### `render_setup_notice()`

**Purpose:** Shows missing-credentials setup notice only for eligible administrators outside the settings page.

**Source:** `includes/admin/class-connection-settings.php:15–31`.

```php
public static function render_setup_notice(): void
```

**Direct class calls (first appearance in source):** `Streaming_Settings::has_mux_credentials()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!current_user_can('manage_options') || Streaming_Settings::has_mux_credentials()) {
            return;
        }

        $current_page = isset($_GET['page'])
            ? sanitize_key(wp_unslash($_GET['page']))
            : '';
        if ($current_page === self::PAGE_SLUG) {
            return;
        }

        echo '<div class="notice notice-warning"><p><strong>KCFH Streaming setup is incomplete.</strong> '
            . '<a href="' . esc_url(menu_page_url(self::PAGE_SLUG, false)) . '">Connect this site to Mux</a>.'
            . '</p></div>';
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render()`

**Purpose:** Renders connection settings form, masked credentials, override sources and status/test controls.

**Source:** `includes/admin/class-connection-settings.php:33–310`.

```php
public static function render(): void
```

**Direct class calls (first appearance in source):** `AdminToolbar::render()` → `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_live_stream_id()` → `Streaming_Settings::get_live_playback_id()` → `Streaming_Settings::get_rtmp_url()` → `Streaming_Settings::get_rtmp_stream_key()` → `Streaming_Settings::is_constant_override()` → `Streaming_Settings::get_saved_value()` → `Connection_Settings_Page::render_status_card()` → `Streaming_Settings::has_mux_credentials()` → `Streaming_Settings::get_value_source()` → `Streaming_Settings::mask_value()` → `Connection_Settings_Page::render_field_source()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_save()`

**Purpose:** Checks permission and nonce, processes submitted connection fields, saves through Streaming_Settings and redirects with result.

**Source:** `includes/admin/class-connection-settings.php:312–429`.

```php
public static function handle_save(): void
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_saved_value()` → `Streaming_Settings::is_constant_override()` → `Streaming_Settings::get_mux_token_id()` → `Streaming_Settings::get_mux_token_secret()` → `Streaming_Settings::get_live_stream_id()` → `Streaming_Settings::get_rtmp_url()` → `Streaming_Settings::get_rtmp_stream_key()` → `Connection_Settings_Page::redirect_with_result()` → `Streaming_Settings::save_connection_values()` → `Streaming_Settings::get_live_playback_id()` → `Asset_Service::bust_cache()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) {
check_admin_referer('kcfh_save_connection_settings');
if (!empty($_POST['kcfh_import_wp_config_values'])) {
if ($token_id_override) {
if ($token_secret_override) {
if ($live_stream_id_override) {
if ($rtmp_url_override) {
// … other branches omitted …
if (
if (!$rtmp_stream_key_override && $new_stream_key !== '') {
if (is_wp_error($save_result)) {
update_option(Constants::OPT_LIVE_PLAYBACK, $live_playback_id, false);
if (method_exists(Asset_Service::class, 'bust_cache')) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_test()`

**Purpose:** Checks permission and nonce, queries Mux through integration services and redirects with connection-test feedback.

**Source:** `includes/admin/class-connection-settings.php:431–474`.

```php
public static function handle_test(): void
```

**Direct class calls (first appearance in source):** `Streaming_Settings::has_mux_credentials()` → `Connection_Settings_Page::redirect_with_result()` → `Asset_Service::fetch_assets()` → `Connection_Settings_Page::safe_error_message()` → `Streaming_Settings::get_live_stream_id()` → `Live_Service::get_live_stream()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) {
check_admin_referer('kcfh_test_mux_connection');
if (!Streaming_Settings::has_mux_credentials()) {
if (is_wp_error($assets_result)) {
if ($live_stream_id !== '') {
if (is_wp_error($live_stream_result)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_status_card()`

**Purpose:** Renders a status card for a particular connection check.

**Source:** `includes/admin/class-connection-settings.php:476–490`.

```php
private static function render_status_card( string $label, bool $is_connected, string $source ): void
```

**Read the implementation:**
```php
?>
        <div class="kcfh-status-card">
            <h2><?php echo esc_html($label); ?></h2>
            <div class="kcfh-status-indicator <?php echo $is_connected ? 'is-connected' : 'is-incomplete'; ?>">
                <?php echo $is_connected ? 'Connected' : 'Setup required'; ?>
            </div>
            <p class="kcfh-status-source"><?php echo esc_html($source); ?></p>
        </div>
        <?php
```

**Direct callers found:** `Connection_Settings_Page::render()`.

---

##### `render_field_source()`

**Purpose:** Renders the field source explanation for database or wp-config override.

**Source:** `includes/admin/class-connection-settings.php:492–501`.

```php
private static function render_field_source( string $constant_name, string $database_field ): void
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_value_source()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$source = Streaming_Settings::get_value_source(
            $constant_name,
            $database_field
        );
        echo '<span class="kcfh-field-source">Source: ' . esc_html($source) . '</span>';
```

**Direct callers found:** `Connection_Settings_Page::render()`.

---

##### `safe_error_message()`

**Purpose:** Converts an error into a safer display message.

**Source:** `includes/admin/class-connection-settings.php:503–511`.

```php
private static function safe_error_message(string $message): string
```

**Read the implementation:**
```php
$message = wp_strip_all_tags($message);
        if (function_exists('mb_substr')) {
            return mb_substr($message, 0, 300);
        }

        return substr($message, 0, 300);
```

**Return examples:** `mb_substr($message, 0, 300)`; `substr($message, 0, 300)`. See signature and full source for other branches.

**Direct callers found:** `Connection_Settings_Page::handle_test()`, `Connection_Settings_Page::redirect_with_result()`.

---

##### `redirect_with_result()`

**Purpose:** Builds and performs redirect back to connection settings with result.

**Source:** `includes/admin/class-connection-settings.php:513–528`.

```php
private static function redirect_with_result( string $result, string $message = '' ): void
```

**Direct class calls (first appearance in source):** `Connection_Settings_Page::safe_error_message()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$arguments = [
            'page'                   => self::PAGE_SLUG,
            'kcfh_connection_result' => sanitize_key($result),
        ];

        if ($message !== '') {
            $arguments['kcfh_connection_message'] = self::safe_error_message($message);
        }

        wp_safe_redirect(add_query_arg($arguments, admin_url('admin.php')));
        exit;
```

**Direct callers found:** `Connection_Settings_Page::handle_save()`, `Connection_Settings_Page::handle_test()`.

---

#### 4.14 `Vod_Manager`

**File:** `includes/admin/class-vod-manager.php`

**What it does:** The staff recording browser and editor. Displays recordings and manages rename/delete, clipping and MP4 requests/downloads through handlers.

**How it fits:** Uses Asset_Service, VOD_Assignment and Admin_Util.

**Responsibility boundary:** Keep recording ownership and API details in their respective service classes.


**Detailed method reference**

##### `render()`

**Purpose:** Checks streaming capability, loads assets/clients, renders list or selected recording editor and notices.

**Source:** `includes/admin/class-vod-manager.php:13–165`.

```php
public static function render(): void
```

**Direct class calls (first appearance in source):** `AdminToolbar::render()` → `Notices::show()` → `Vod_Manager::render_editor()` → `Asset_Service::fetch_assets()` → `Vod_Manager::format_timecode()` → `Vod_Manager::first_public_playback_id_local()` → `Vod_Manager::render_recording_form()` → `Admin_Util::DownloadVOD()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Permission denied');
if ($notice) Notices::show($notice, $msg);
if ($selected_asset_id !== '') {
return;
if (is_wp_error($res)) {
return;
foreach ($clients as $c) $client_vod_map[$c->ID] = get_post_meta($c->ID, '_kcfh_asset_id', true);
// … other branches omitted …
if ($is_ready) {
if ($is_ready && $pid) {
} elseif ($status === 'preparing') {
if ($current_client_id) {
} elseif (in_array($status, ['ready', 'errored'], true)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_editor()`

**Purpose:** Renders selected recording metadata, preview, assignment and editing controls.

**Source:** `includes/admin/class-vod-manager.php:167–333`.

```php
private static function render_editor(string $asset_id): void
```

**Direct class calls (first appearance in source):** `Asset_Service::get_asset_raw()` → `Asset_Service::first_public_playback_id_from_raw()` → `Vod_Manager::format_timecode()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (is_wp_error($asset)) {
return;
if ($status !== 'ready' || !$playback_id || $duration <= 0) {
return;
```

**Direct callers found:** `Vod_Manager::render()`.

---

##### `first_public_playback_id_local()`

**Purpose:** Finds a public playback ID in normalised asset data; includes a fallback in this helper.

**Source:** `includes/admin/class-vod-manager.php:336–343`.

```php
private static function first_public_playback_id_local(array $asset)
```

**Read the implementation:**
```php
if (empty($asset['playback_ids'])) return null;
        foreach ($asset['playback_ids'] as $p) {
            $policy = isset($p['policy']) ? strtolower($p['policy']) : 'public';
            if ($policy === 'public' && !empty($p['id'])) return $p['id'];
        }
        return null;
```

**Return examples:** `null`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::render()`.

---

##### `render_recording_form()`

**Purpose:** Renders a form for recording management actions.

**Source:** `includes/admin/class-vod-manager.php:346–366`.

```php
private static function render_recording_form(string $asset_id, string $operation, string $title = ''): void
```

**Direct callers found:** `Vod_Manager::render()`.

---

##### `handle_manage_recording()`

**Purpose:** Checks capability/nonce and dispatches recording rename, assignment or deletion operations to the ownership service.

**Source:** `includes/admin/class-vod-manager.php:368–389`.

```php
public static function handle_manage_recording(): void
```

**Direct class calls (first appearance in source):** `Notices::redirect_vod()` → `VOD_Assignment::rename_recording()` → `VOD_Assignment::delete_unassigned_recording()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options') || !current_user_can('kcfh_streaming_access')) wp_die('Permission denied');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('Use the VOD Manager controls.');
if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $asset_id) || !in_array($operation, ['rename', 'delete'], true)) wp_die('Invalid video action.');
check_admin_referer('kcfh_manage_recording_' . $operation . '_' . $asset_id);
if ($operation === 'rename') {
if ($title === '' || preg_match_all('/./us', $title) > 512) {
if (($_POST['confirm_delete'] ?? '') !== '1') Notices::redirect_vod('delete_unconfirmed', 'Confirm permanent deletion first.');
if (is_wp_error($result)) Notices::redirect_vod('mux_err', esc_html($result->get_error_message()));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_enable_mp4()`

**Purpose:** Checks permission and nonce, requests an MP4 rendition through Asset_Service and redirects with result.

**Source:** `includes/admin/class-vod-manager.php:391–404`.

```php
public static function handle_enable_mp4(): void
```

**Direct class calls (first appearance in source):** `Asset_Service::create_static_rendition()` → `Notices::redirect_vod()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
        check_admin_referer(Constants::NONCE_VOD_ACTIONS);

        $asset_id   = isset($_GET['asset_id']) ? sanitize_text_field($_GET['asset_id']) : '';
        $resolution = isset($_GET['res']) ? sanitize_text_field($_GET['res']) : 'highest';
        if (!$asset_id) wp_die('Missing asset_id');

        $res = Asset_Service::create_static_rendition($asset_id, $resolution);
        if (is_wp_error($res)) {
            Notices::redirect_vod('mux_err', 'Mux error: ' . esc_html($res->get_error_message()));
        }
        Notices::redirect_vod('mp4_req', sprintf('Requested %s MP4. It will appear once processing finishes.', esc_html($resolution)));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_download_mp4()`

**Purpose:** Checks permission and nonce, loads fresh asset information and redirects to an available MP4 download or displays a notice.

**Source:** `includes/admin/class-vod-manager.php:406–454`.

```php
public static function handle_download_mp4(): void
```

**Direct class calls (first appearance in source):** `Asset_Service::get_asset_raw()` → `Notices::redirect_vod()` → `Asset_Service::first_public_playback_id_from_raw()` → `Asset_Service::pick_ready_static_name_from_raw()` → `Asset_Service::suggest_filename_from_raw()` → `Asset_Service::build_static_download_url()` → `Asset_Service::static_download_is_preparing()` → `Asset_Service::create_static_rendition()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
check_admin_referer(Constants::NONCE_VOD_ACTIONS);
if (!$asset_id) wp_die('Missing asset_id');
if (is_wp_error($raw)) {
if (($raw['status'] ?? '') !== 'ready' || !empty($raw['is_live'])) {
if (!$playback_id) {
if ($ready_name) {
if (get_option('kcfh_mp4_preparing_asset') === $asset_id) {
delete_option('kcfh_mp4_preparing_asset');
if (Asset_Service::static_download_is_preparing($raw)) {
if (is_wp_error($req)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_create_clip()`

**Purpose:** Validates request and trim boundaries, asks Asset_Service to create a separate clip and redirects with result.

**Source:** `includes/admin/class-vod-manager.php:456–507`.

```php
public static function handle_create_clip(): void
```

**Direct class calls (first appearance in source):** `Vod_Manager::parse_timecode()` → `Vod_Manager::redirect_to_editor()` → `Asset_Service::get_asset_raw()` → `Asset_Service::create_asset_clip()` → `Notices::redirect_vod()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Permission denied');
if ($asset_id === '') wp_die('Missing asset_id');
check_admin_referer('kcfh_create_vod_clip_' . $asset_id);
if ($start_time === null || $end_time === null || $start_time < 0 || ($end_time - $start_time) < 0.5) {
if (is_wp_error($source_asset)) {
if ($source_duration <= 0 || $end_time > ($source_duration + 0.05)) {
if (is_wp_error($new_asset)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `parse_timecode()`

**Purpose:** Parses a timecode input into seconds, rejecting invalid forms.

**Source:** `includes/admin/class-vod-manager.php:509–535`.

```php
private static function parse_timecode(string $value): ?float
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($value === '') return null;
if (is_numeric($value)) {
return (float) $value;
if (count($parts) < 2 || count($parts) > 3) return null;
if (count($parts) === 2) {
if (!ctype_digit($hours) || !ctype_digit($minutes) || !is_numeric($seconds)) return null;
if ($minutes_number > 59 || $seconds_number < 0 || $seconds_number >= 60) return null;
return ((int) $hours * 3600) + ($minutes_number * 60) + $seconds_number;
```

**Return examples:** `(float) $value`; `((int) $hours * 3600) + ($minutes_number * 60) + $seconds_number`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::handle_create_clip()`.

---

##### `format_timecode()`

**Purpose:** Formats seconds as a human-readable timecode.

**Source:** `includes/admin/class-vod-manager.php:537–552`.

```php
private static function format_timecode(float $seconds): string
```

**Read the implementation:**
```php
$seconds = max(0, $seconds);
        $whole_seconds = (int) floor($seconds);
        $milliseconds = (int) round(($seconds - $whole_seconds) * 1000);

        if ($milliseconds === 1000) {
            $whole_seconds++;
            $milliseconds = 0;
        }

        $hours = intdiv($whole_seconds, 3600);
        $minutes = intdiv($whole_seconds % 3600, 60);
        $remaining_seconds = $whole_seconds % 60;

        return sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $remaining_seconds, $milliseconds);
```

**Return examples:** `sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $remaining_seconds, $milliseconds)`. See signature and full source for other branches.

**Direct callers found:** `Vod_Manager::render()`, `Vod_Manager::render_editor()`.

---

##### `redirect_to_editor()`

**Purpose:** Redirects back to the recording editor with an optional notice.

**Source:** `includes/admin/class-vod-manager.php:554–564`.

```php
private static function redirect_to_editor(string $asset_id, string $notice, string $message): void
```

**Read the implementation:**
```php
$url = add_query_arg([
            'page' => 'kcfh_vod_manager',
            'asset_id' => $asset_id,
            'kcfh_notice' => $notice,
            'kcfh_msg' => $message,
        ], admin_url('admin.php'));

        wp_safe_redirect($url);
        exit;
```

**Direct callers found:** `Vod_Manager::handle_create_clip()`.

---

#### 4.15 `All_Clients_Page`

**File:** `includes/admin/class-all-clients.php`

**What it does:** The list of funeral clients. Formats schedule times and renders the client administration table.

**How it fits:** Reads client records and scheduling data.

**Responsibility boundary:** Presentation, not client lifecycle ownership.


**Detailed method reference**

##### `format_schedule_time()`

**Purpose:** Formats a saved schedule timestamp for display in WordPress local time.

**Source:** `includes/admin/class-all-clients.php:14–17`.

```php
public static function format_schedule_time(int $timestamp): string
```

**Read the implementation:**
```php
if ($timestamp <= 0) return '—';
    return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp, wp_timezone());
```

**Return examples:** `wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp, wp_timezone())`. See signature and full source for other branches.

**Direct callers found:** `All_Clients_Page::render()`.

---

##### `render()`

**Purpose:** Renders the administrative client list with scheduling and playback information.

**Source:** `includes/admin/class-all-clients.php:19–231`.

```php
public static function render(): void
```

**Direct class calls (first appearance in source):** `AdminToolbar::render()` → `Live_Scheduler::displayed_live_client()` → `Live_Scheduler::has_ended()` → `All_Clients_Page::format_schedule_time()` → `Admin_Util::DisplayIsLive()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('kcfh_streaming_access')) wp_die('Nope');
if ($orderby === 'dob') {
} elseif ($orderby === 'dod') {
} elseif ($orderby === 'vod') {
} elseif ($orderby === 'live') {
if ($filter === 'vod') {
} elseif ($filter === 'empty') {
// … other branches omitted …
if ($posts) {
foreach ($posts as $p) {
$view_link  = admin_url('admin.php?page='.esc_attr(self::SLUG).'&view='.$p->ID); // or front-end link if desired
if ($q->max_num_pages > 1) {
if ($pagination) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.16 `AdminToolbar`

**File:** `includes/admin/class-admin-toolbar.php`

**What it does:** Shared navigation and operational control presentation across admin pages, including the client editor.

**How it fits:** Called by admin screens and WordPress hooks.

**Responsibility boundary:** Render controls; submit operations to registered handlers.


**Detailed method reference**

##### `render_client_editor()`

**Purpose:** Checks the current editor post type and displays shared plugin navigation in the client editor.

**Source:** `includes/admin/class-admin-toolbar.php:13–18`.

```php
public static function render_client_editor(\WP_Post $post): void
```

**Direct class calls (first appearance in source):** `AdminToolbar::render()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if ($post->post_type !== CPT_Client::POST_TYPE) return;

        global $pagenow;
        self::render($pagenow === 'post-new.php' ? 'add_client' : '');
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render()`

**Purpose:** Renders navigation links, active page styles and shared controls.

**Source:** `includes/admin/class-admin-toolbar.php:23–90`.

```php
public static function render(string $active = 'dashboard')
```

**Direct class calls (first appearance in source):** `AdminToolbar::render_mux_controls()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
foreach ($items as $key => $label)
```

**Direct callers found:** `Connection_Settings_Page::render()`, `All_Clients_Page::render()`, `Vod_Manager::render()`, `AdminToolbar::render_client_editor()`, `Dashboard::render()`, `Live::render_settings()`.

---

##### `render_mux_controls()`

**Purpose:** Renders Mux enable/disable controls and status based on the configured channel.

**Source:** `includes/admin/class-admin-toolbar.php:92–142`.

```php
private static function render_mux_controls(): void
```

**Direct class calls (first appearance in source):** `Streaming_Settings::get_live_stream_id()` → `Live_Service::get_live_stream()` → `Live_Scheduler::manually_disabled()` → `Live_Scheduler::timeout_requires_restart()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($stream_id === '') return;
if (is_array($notice)) delete_transient($notice_key);
```

**Direct callers found:** `AdminToolbar::render()`.

---

#### 4.17 `Constants`

**File:** `includes/admin/class-constants.php`

**What it does:** Shared option and nonce names, to avoid scattering literal strings.

**How it fits:** Referenced by admin and helper code.

**Responsibility boundary:** Keep names centralised; some overlap with Admin_UI constants remains.


**Detailed method reference**

This class declares no named methods in the packaged source. Its constants are shared identifiers rather than executable operations.

#### 4.18 `Notices`

**File:** `includes/admin/class-notices.php`

**What it does:** Shared feedback and redirect helpers for admin operations.

**How it fits:** Displays outcomes requested by admin controllers and helpers.

**Responsibility boundary:** No business decisions.


**Detailed method reference**

##### `show()`

**Purpose:** Maps a notice code to an administrative message and renders it.

**Source:** `includes/admin/class-notices.php:8–14`.

```php
public static function show(string $code = '', string $message = ''): void
```

**Read the implementation:**
```php
if (!$code && !$message) return;
        $success_codes = ['assigned','unassigned','mp4_req','mp4_wait','clip_created','title_saved','video_deleted'];
        $cls = in_array($code, $success_codes, true) ? 'success' : 'error';
        $text = $message ?: esc_html($code);
        echo '<div class="notice notice-' . esc_attr($cls) . '"><p>' . $text . '</p></div>';
```

**Direct callers found:** `Vod_Manager::render()`.

---

##### `redirect_vod()`

**Purpose:** Builds a VOD Manager redirect with notice parameters and terminates the request.

**Source:** `includes/admin/class-notices.php:17–25`.

```php
public static function redirect_vod(string $code, string $message): void
```

**Read the implementation:**
```php
$url = add_query_arg([
            'page'        => 'kcfh_vod_manager',
            'kcfh_notice' => $code,
            'kcfh_msg'    => $message,
        ], admin_url('admin.php'));
        wp_safe_redirect($url);
        exit;
```

**Direct callers found:** `Vod_Manager::handle_manage_recording()`, `Vod_Manager::handle_enable_mp4()`, `Vod_Manager::handle_download_mp4()`, `Vod_Manager::handle_create_clip()`, `Admin_Util::handle_assign_vod()`.

---

### Public interface

#### 4.19 `Gallery_Display`

**File:** `includes/front/class-gallery-display.php`

**What it does:** The public shortcode router. Registers the gallery and live-only shortcodes, enqueues frontend assets, routes page views, and serves search AJAX.

**How it fits:** Delegates grid and single-player rendering.

**Responsibility boundary:** Route and initialise public UI; do not control Mux ingest.


**Detailed method reference**

##### `bootstrap()`

**Purpose:** Registers gallery/live shortcodes, asset registration and logged-in/logged-out AJAX search endpoints.

**Source:** `includes/front/class-gallery-display.php:24–33`.

```php
public static function bootstrap(): void
```

**Read the implementation:**
```php
add_shortcode('KCFHGallery', [__CLASS__, 'render_shortcode']);
        add_shortcode('KCFHLive', [__CLASS__, 'render_live_shortcode']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);

        // AJAX endpoints (public + logged-in)
        add_action('wp_ajax_' . self::AJAX_ACTION,        [__CLASS__, 'ajax_search']);
        add_action('wp_ajax_nopriv_' . self::AJAX_ACTION, [__CLASS__, 'ajax_search']);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `register_assets()`

**Purpose:** Registers the scripts and styles needed for public gallery rendering.

**Source:** `includes/front/class-gallery-display.php:38–66`.

```php
public static function register_assets(): void
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_shortcode()`

**Purpose:** Reads shortcode attributes and client slug, enqueues assets and chooses either single-client or gallery output.

**Source:** `includes/front/class-gallery-display.php:75–99`.

```php
public static function render_shortcode($atts): string
```

**Direct class calls (first appearance in source):** `Gallery_Display::enqueue_and_localise_assets()` → `Gallery_Single::render_single_view()` → `Gallery_Grid::render_gallery_view()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($slug) {
return ob_get_clean();
```

**Return examples:** `ob_get_clean()`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `enqueue_and_localise_assets()`

**Purpose:** Enqueues gallery CSS/JS and supplies AJAX URL, action and nonce to JavaScript.

**Source:** `includes/front/class-gallery-display.php:104–121`.

```php
private static function enqueue_and_localise_assets(): void
```

**Read the implementation:**
```php
wp_enqueue_style(self::STYLE_HANDLE);
        wp_enqueue_script(self::SCRIPT_HANDLE);

        $nonce = wp_create_nonce(self::NONCE_ACTION);

        wp_localize_script(
            self::SCRIPT_HANDLE,
            'KCFH_Gallery',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'action'  => self::AJAX_ACTION,
                'nonce'   => $nonce,
                'queryParam' => 'kcfh_client',
            ]
        );
```

**Direct callers found:** `Gallery_Display::render_shortcode()`.

---

##### `render_live_shortcode()`

**Purpose:** Enqueues styles and renders the live-only player using the public live-only state and polling endpoint.

**Source:** `includes/front/class-gallery-display.php:123–132`.

```php
public static function render_live_shortcode(): string
```

**Direct class calls (first appearance in source):** `Gallery_Single::render_player()` → `Gallery_Utils::public_live_only_state()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
wp_enqueue_style(self::STYLE_HANDLE);
        return Gallery_Single::render_player(
            Gallery_Utils::public_live_only_state(),
            Live_Flip_Service::AJAX_LIVE,
            0,
            'No live stream at the moment.'
        );
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `ajax_search()`

**Purpose:** Checks nonce, sanitises search and base URL, queries matching clients and returns rendered results as JSON.

**Source:** `includes/front/class-gallery-display.php:137–157`.

```php
public static function ajax_search(): void
```

**Direct class calls (first appearance in source):** `Gallery_Utils::current_page_url()` → `Gallery_Grid::query_clients_for_gallery()` → `Gallery_Grid::render_client_cards_html()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
check_ajax_referer(self::NONCE_ACTION, 'nonce');
wp_send_json_success(array('html' => $html) );
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.20 `Gallery_Grid`

**File:** `includes/front/class-gallery-grid.php`

**What it does:** The public gallery list. Queries eligible clients and renders cards, images and pagination.

**How it fits:** Uses Search_Bar and Gallery_Utils.

**Responsibility boundary:** Present client results; do not assign recordings or choose service ownership.


**Detailed method reference**

##### `render_gallery_view()`

**Purpose:** Optionally renders search, queries a page of clients, renders cards and pagination, and returns the gallery markup.

**Source:** `includes/front/class-gallery-grid.php:19–50`.

```php
public static function render_gallery_view(bool $show_search = false): string
```

**Direct class calls (first appearance in source):** `Search_Bar::render()` → `Gallery_Grid::render_search_form()` → `Gallery_Grid::query_clients_for_gallery()` → `Gallery_Grid::render_client_cards_html_with_base()` → `Gallery_Utils::current_page_url()` → `Gallery_Grid::render_client_pagination()` → `Gallery_Grid::render_client_cards_html()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($show_search) {
return ob_get_clean();
```

**Return examples:** `ob_get_clean()`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Display::render_shortcode()`.

---

##### `query_clients_for_gallery()`

**Purpose:** Queries published clients, checks visibility and player states, excludes unusable entries, sorts and paginates the remaining cards.

**Source:** `includes/front/class-gallery-grid.php:59–201`.

```php
public static function query_clients_for_gallery(string $search = '', int $page = 1, int $per_page = 10): array
```

**Direct class calls (first appearance in source):** `Gallery_Utils::is_public_client()` → `Gallery_Utils::public_player_state()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$ids) {
return [
foreach ($ids as $id) {
if (!Gallery_Utils::is_public_client($client)) {
if (!$hasPlayback && !$isUpcoming && !$processing) {
if (empty($usable)) {
return [
// … other branches omitted …
return -1;
return $startB <=> $startA;
if ($max_pages < 1) {
if ($page > $max_pages) {
return [
```

**Return examples:** `($a['start_utc'] <=> $b['start_utc'])`; `0`; `1`; `-1`; `$startB <=> $startA`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Display::ajax_search()`, `Gallery_Grid::render_gallery_view()`.

---

##### `render_client_cards_html()`

**Purpose:** Renders client cards with current page links, portrait or fallback thumbnail, dates and status.

**Source:** `includes/front/class-gallery-grid.php:212–357`.

```php
public static function render_client_cards_html(array $items): string
```

**Direct class calls (first appearance in source):** `Gallery_Utils::current_page_url()` → `Gallery_Grid::normalise_image_position()` → `Gallery_Grid::normalise_image_zoom()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$items) {
return '<p class="kcfh-empty">No matching clients.</p>';
foreach ($items as $row) {
if(has_post_thumbnail($id )){
if (!empty($row['playback_id'])) {
if (has_post_thumbnail($id)) {
if (!$thumb) {
// … other branches omitted …
if ($thumb) {
if ($statusLine) {
if ($dateLine) {
if ($isScheduled && $startUtc) {
return $html;
```

**Return examples:** `'<p class="kcfh-empty">No matching clients.</p>'`; `$html`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Display::ajax_search()`, `Gallery_Grid::render_gallery_view()`.

---

##### `render_client_cards_html_with_base()`

**Purpose:** Renders cards with an explicit base URL, allowing gallery links to remain correct in different contexts.

**Source:** `includes/front/class-gallery-grid.php:359–493`.

```php
public static function render_client_cards_html_with_base(array $items, string $base_url): string
```

**Direct class calls (first appearance in source):** `Gallery_Grid::normalise_image_position()` → `Gallery_Grid::normalise_image_zoom()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$items) {
return '<p class="kcfh-empty">No matching clients.</p>';
foreach ($items as $row) {
if (!empty($row['playback_id'])) {
if ($isLive) {
} elseif ($isScheduled && $startUtc) {
} elseif (!empty($row['processing'])) {
// … other branches omitted …
if ($thumb) {
if ($statusLine) {
if ($dateLine) {
if ($isScheduled && $startUtc) {
return $html;
```

**Return examples:** `'<p class="kcfh-empty">No matching clients.</p>'`; `$html`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Grid::render_gallery_view()`.

---

##### `render_client_pagination()`

**Purpose:** Generates previous/next links and page indicator when multiple pages exist.

**Source:** `includes/front/class-gallery-grid.php:495–520`.

```php
private static function render_client_pagination(int $current, int $max)
```

**Direct class calls (first appearance in source):** `Gallery_Utils::current_page_url()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if($max <= 1){
return '';
if($current > 1){
if($current < $max){
return $html;
```

**Return examples:** `''`; `$html`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Grid::render_gallery_view()`.

---

##### `normalise_image_position()`

**Purpose:** Defaults invalid image position to 50 and clamps valid values between 0 and 100.

**Source:** `includes/front/class-gallery-grid.php:522–529`.

```php
private static function normalise_image_position($value): int
```

**Read the implementation:**
```php
if ($value === '' || !is_numeric($value)) {
            return 50;
        }

        return max(0, min(100, (int) round((float) $value)));
```

**Return examples:** `50`; `max(0, min(100, (int) round((float) $value)))`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Grid::render_client_cards_html()`, `Gallery_Grid::render_client_cards_html_with_base()`.

---

##### `normalise_image_zoom()`

**Purpose:** Defaults invalid image zoom to 100 and clamps valid values between 100 and 200.

**Source:** `includes/front/class-gallery-grid.php:531–538`.

```php
private static function normalise_image_zoom($value): int
```

**Read the implementation:**
```php
if ($value === '' || !is_numeric($value)) {
            return 100;
        }

        return max(100, min(200, (int) round((float) $value)));
```

**Return examples:** `100`; `max(100, min(200, (int) round((float) $value)))`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Grid::render_client_cards_html()`, `Gallery_Grid::render_client_cards_html_with_base()`.

---

#### 4.21 `Gallery_Single`

**File:** `includes/front/class-gallery-single.php`

**What it does:** The individual viewing screen. Renders the client details and player wrapper; inline browser JavaScript polls for playback state changes.

**How it fits:** Uses Gallery_Utils and public AJAX actions supplied by Live_Flip_Service.

**Responsibility boundary:** Render and update the player, not change the schedule.


**Detailed method reference**

##### `render_single_view()`

**Purpose:** Looks up a client by slug, rejects non-public records, reads dates and player state, and renders the single page with back link.

**Source:** `includes/front/class-gallery-single.php:7–28`.

```php
public static function render_single_view(string $slug): string
```

**Direct class calls (first appearance in source):** `Gallery_Utils::is_public_client()` → `Gallery_Utils::public_player_state()` → `Gallery_Single::render_player()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!Gallery_Utils::is_public_client($client)) {
return '<p class="kcfh-empty">Video unavailable for this client.</p>';
return ob_get_clean();
```

**Return examples:** `'<p class="kcfh-empty">Video unavailable for this client.</p>'`; `ob_get_clean()`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Display::render_shortcode()`.

---

##### `render_player()`

**Purpose:** Builds player/status HTML and browser polling script; replaces the player when playback state or ID changes and shows a message when unavailable.

**Source:** `includes/front/class-gallery-single.php:30–132`.

```php
public static function render_player(array $state, string $ajax_action, int $client_id, string $unavailable_message = 'Video is not available.'): string
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!wrapper?.matches('.kcfh-player-stage')) return;
if (wrapper.dataset.clientId !== '0') pollUrl.searchParams.set('client_id', wrapper.dataset.clientId);
if (statusMessage.textContent !== message) statusMessage.textContent = message;
if (!playback || !['live', 'ready'].includes(status.state)) {
if (player) player.remove();
return;
if (!player || player.getAttribute('stream-type') !== streamType ||
// … other branches omitted …
if (!response.ok) throw new Error('Status unavailable');
if (result.success && result.data && typeof result.data.state === 'string') render(result.data);
} finally {
if (Date.now() - lastPoll >= interval) poll();
return ob_get_clean();
```

**Return examples:** `ob_get_clean()`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Display::render_live_shortcode()`, `Gallery_Single::render_single_view()`.

---

#### 4.22 `Gallery_Utils`

**File:** `includes/front/class-gallery-utils.php`

**What it does:** The public visibility and playback-state interpreter. Determines whether a client is public and which playback state is suitable for the viewer.

**How it fits:** Reads client data, scheduler information and recording-session state.

**Responsibility boundary:** Translate authoritative state to presentation; do not mutate it.


**Detailed method reference**

##### `is_public_client()`

**Purpose:** Checks post type, publication, absence of password and explicit gallery visibility before allowing public access.

**Source:** `includes/front/class-gallery-utils.php:11–18`.

```php
public static function is_public_client($client): bool
```

**Read the implementation:**
```php
return $client instanceof \WP_Post
            && $client->post_type === \KCFH\Streaming\CPT_Client::POST_TYPE
            && $client->post_status === 'publish'
            && $client->post_password === ''
            && in_array(get_post_meta($client->ID, '_kcfh_show_in_gallery', true), ['1', 'on', 'true'], true);
```

**Direct callers found:** `Gallery_Single::render_single_view()`, `Gallery_Grid::query_clients_for_gallery()`, `Gallery_Utils::public_player_state()`.

---

##### `public_player_state()`

**Purpose:** Reads service/session metadata, time window and selected live client to decide upcoming, live, processing, ready or unavailable state.

**Source:** `includes/front/class-gallery-utils.php:20–51`.

```php
public static function public_player_state($client): array
```

**Direct class calls (first appearance in source):** `Gallery_Utils::is_public_client()` → `Live_Flip_Service::session()` → `Live_Scheduler::timeout_requires_restart()` → `Live_Scheduler::is_waiting_for_scheduled_start()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!self::is_public_client($client)) return $unavailable;
if ($start && $start > time()) {
return ['state' => 'upcoming', 'ready' => false];
if (!$timed_out && $state !== 'ready' && $live_id === $client_id && $live_playback !== '' && (!$end || $end > time())) {
return ['state' => 'live', 'ready' => false, 'playback_id' => $live_playback];
if ($state === 'pending') {
return ['state' => $waiting ? 'upcoming' : 'processing', 'ready' => false];
if ($state === 'review') return $unavailable;
if ($state === 'ready' && ($replay !== ($session['playback_id'] ?? '') ||
return $unavailable;
if ($replay !== '') return ['state' => 'ready', 'ready' => true, 'playback_id' => $replay];
return $unavailable;
```

**Return examples:** `['state' => 'upcoming', 'ready' => false]`; `['state' => 'live', 'ready' => false, 'playback_id' => $live_playback]`; `['state' => $waiting ? 'upcoming' : 'processing', 'ready' => false]`; `$unavailable`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Single::render_single_view()`, `Gallery_Grid::query_clients_for_gallery()`, `Gallery_Utils::public_live_only_state()`, `Gallery_Utils::determine_playback_for_client()`, `Live_Flip_Service::ajax_check_vod()`.

---

##### `public_live_only_state()`

**Purpose:** Returns the selected public live state only, otherwise an unavailable state; does not fall back to replay.

**Source:** `includes/front/class-gallery-utils.php:53–62`.

```php
public static function public_live_only_state(): array
```

**Direct class calls (first appearance in source):** `Gallery_Utils::public_player_state()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$client_id = (int) get_option('kcfh_live_client_id', 0);
        if ($client_id > 0) {
            $state = self::public_player_state(get_post($client_id));
            if ($state['state'] === 'live') return $state;
        }
        // Never advertise a recorded playback ID through the live-only shortcode.
        return ['state' => 'unavailable', 'ready' => false];
```

**Return examples:** `['state' => 'unavailable', 'ready' => false]`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Display::render_live_shortcode()`, `Live_Flip_Service::ajax_check_live_player()`.

---

##### `current_page_url()`

**Purpose:** Builds a page URL without the selected client query argument.

**Source:** `includes/front/class-gallery-utils.php:66–75`.

```php
public static function current_page_url(): string
```

**Read the implementation:**
```php
$scheme = is_ssl() ? 'https://' : 'http://';
        $host   = $_SERVER['HTTP_HOST'] ?? '';
        $uri    = $_SERVER['REQUEST_URI'] ?? '';

        $url = $scheme . $host . $uri;

        return remove_query_arg('kcfh_client', $url);
```

**Return examples:** `remove_query_arg('kcfh_client', $url)`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Display::ajax_search()`, `Gallery_Grid::render_gallery_view()`, `Gallery_Grid::render_client_cards_html()`, `Gallery_Grid::render_client_pagination()`.

---

##### `determine_playback_for_client()`

**Purpose:** Adapts the public player state into a playback ID/live flag when playable.

**Source:** `includes/front/class-gallery-utils.php:84–90`.

```php
public static function determine_playback_for_client(int $client_id): ?array
```

**Direct class calls (first appearance in source):** `Gallery_Utils::public_player_state()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$state = self::public_player_state(get_post($client_id));
        return isset($state['playback_id'])
            ? ['playback_id' => $state['playback_id'], 'is_live' => $state['state'] === 'live']
            : null;
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.23 `Search_Bar`

**File:** `includes/front/class-search-bar.php`

**What it does:** The public search form renderer.

**How it fits:** Used by Gallery_Grid; search results are handled elsewhere.

**Responsibility boundary:** Markup only.


**Detailed method reference**

##### `render()`

**Purpose:** Returns HTML for the search input, submit and clear buttons; does not execute the query itself.

**Source:** `includes/front/class-search-bar.php:12–27`.

```php
public static function render(): string
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
return ob_get_clean();
```

**Return examples:** `ob_get_clean()`. See signature and full source for other branches.

**Direct callers found:** `Gallery_Grid::render_gallery_view()`.

---

### Helpers and legacy code

#### 4.24 `View`

**File:** `includes/class-view.php`

**What it does:** Small presentation helpers for playback links and formatted life dates.

**How it fits:** Uses Core for the current page URL.

**Responsibility boundary:** Formatting and links only; check actual callers before editing.


**Detailed method reference**

##### `detail_link()`

**Purpose:** Builds a detail URL with the playback ID on a supplied or current base page.

**Source:** `includes/class-view.php:8–11`.

```php
public static function detail_link(string $playback_id, ?string $explicit_base = null): string
```

**Direct class calls (first appearance in source):** `Core::current_page_url()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
$base = $explicit_base ?: Core::current_page_url();
    return add_query_arg('kcfh_pb', rawurlencode($playback_id), $base);
```

**Return examples:** `add_query_arg('kcfh_pb', rawurlencode($playback_id), $base)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `life_dates()`

**Purpose:** Formats birth and death dates using WordPress date format and joins the available values.

**Source:** `includes/class-view.php:14–18`.

```php
public static function life_dates(?string $dob, ?string $dod): string
```

**Read the implementation:**
```php
$dob_str = $dob ? date_i18n(get_option('date_format'), strtotime($dob)) : '';
    $dod_str = $dod ? date_i18n(get_option('date_format'), strtotime($dod)) : '';
    return trim($dob_str . (($dob_str && $dod_str) ? ' – ' : '') . $dod_str);
```

**Return examples:** `trim($dob_str . (($dob_str && $dod_str) ? ' – ' : '') . $dod_str)`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.25 `Admin_Util`

**File:** `includes/class-utility-admin.php`

**What it does:** An existing admin helper that handles assignment form submissions and renders live controls and download helpers.

**How it fits:** Delegates assignment to VOD_Assignment; registered by Menu.

**Responsibility boundary:** Currently mixes controller and rendering duties. Do not assume it is unused.


**Detailed method reference**

##### `handle_assign_vod()`

**Purpose:** Checks login, capability and nonce; delegates manual assign/unassign to VOD_Assignment and redirects.

**Source:** `includes/class-utility-admin.php:11–50`.

```php
public static function handle_assign_vod()
```

**Direct class calls (first appearance in source):** `VOD_Assignment::unassign()` → `VOD_Assignment::set_client_vod()` → `Notices::redirect_vod()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ( ! is_user_logged_in() ) {
wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=login') );
if ( ! current_user_can('manage_options') ) {
wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=cap') );
if ( ! $asset_id ) {
wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=badreq') );
if ( ! isset($_POST['kcfh_nonce']) || ! wp_verify_nonce($_POST['kcfh_nonce'], 'kcfh_assign_vod_' . $asset_id) ) {
wp_safe_redirect( admin_url('admin.php?page=kcfh_vod_manager&kcfh_notice=nonce') );
if (is_wp_error($result)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `DisplayIsLive()`

**Purpose:** Renders legacy Set Live/Unset Live controls according to supplied state.

**Source:** `includes/class-utility-admin.php:52–63`.

```php
public static function DisplayIsLive( $is_live, $unset_url, $set_url)
```

**Read the implementation:**
```php
if($is_live){
      ?>
      <a href="<?php echo esc_url($unset_url); ?>">Unset Live</a>
      <?php
      }
      else{
        ?>
        <a href="<?php echo esc_url($set_url); ?>">Set Live</a>
        <?php
      }
```

**Direct callers found:** `All_Clients_Page::render()`, `Dashboard::render()`.

---

##### `DownloadVOD()`

**Purpose:** Renders recording download/rendition options and preparation status for an asset.

**Source:** `includes/class-utility-admin.php:66–124`.

```php
public static function DownloadVOD(array $a): void
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (empty($a['id'])) {
return; // nothing to render
if ($is_preparing) {
echo '<select onchange="if(this.value){window.location.href=this.value;}">';
```

**Direct callers found:** `Vod_Manager::render()`.

---

##### `DownloadVODForClient()`

**Purpose:** Reads client's assigned asset and renders available download controls.

**Source:** `includes/class-utility-admin.php:127–169`.

```php
public static function DownloadVODForClient($client): void
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$client_id) {
return;
if (!$asset_id) {
return;
if ($is_preparing) {
```

**Direct callers found:** `Dashboard::render()`.

---

#### 4.26 `Utility_Debug`

**File:** `includes/class-utility-debug.php`

**What it does:** A small browser console debugging helper.

**How it fits:** Loaded by the entry point.

**Responsibility boundary:** Diagnostics only; avoid exposing credentials or private data.


**Detailed method reference**

##### `ConsoleLog()`

**Purpose:** Outputs a browser console debugging message, handling array input separately; not part of streaming decisions.

**Source:** `includes/class-utility-debug.php:6–12`.

```php
public static function ConsoleLog($data)
```

**Read the implementation:**
```php
$output = $data;
        if (is_array($output))
            $output = implode(',', $output);

        echo "<script>console.log('$output' );</script>";
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.27 `Utility_Mux`

**File:** `includes/class-utility-mux.php`

**What it does:** An older credential diagnostic helper, not the real Mux API client.

**How it fits:** Loaded by the entry point; attached to a custom utilities_loaded hook via a callback.

**Responsibility boundary:** Review before use: init calls ConnectMux without self::; the hook also references an Admin_Util::init method not declared in that class. No runtime failure is established.


**Detailed method reference**

##### `init()`

**Purpose:** Legacy initialisation helper that calls ConnectMux; note the unqualified call rather than self::.

**Source:** `includes/class-utility-mux.php:7–9`.

```php
public static function init()
```

**Read the implementation:**
```php
ConnectMux();
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `ConnectMux()`

**Purpose:** Logs whether Mux credentials exist and emits a console message; does not actually verify a remote connection.

**Source:** `includes/class-utility-mux.php:11–18`.

```php
public static function ConnectMux()
```

**Direct class calls (first appearance in source):** `Streaming_Settings::has_mux_credentials()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!Streaming_Settings::has_mux_credentials()) {
        error_log('[KCFH] Mux credentials are not configured');
    } else {
        error_log('[KCFH] Mux credentials are configured');
    }
    echo "<script>console.log('Mux Connected'); </script>";
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

#### 4.28 `Shortcode_KCFHGallery`

**File:** `includes/class-shortcode-kcfhgallery.php`

**What it does:** The older gallery implementation with search, polling and playback selection.

**How it fits:** Its require and bootstrap calls are commented out in the main loader. Gallery_Display is the active replacement.

**Responsibility boundary:** Legacy reference, not the place for new gallery fixes.


**Detailed method reference**

##### `bootstrap()`

**Purpose:** Legacy shortcode bootstrap registering its gallery and search hooks.

**Source:** `includes/class-shortcode-kcfhgallery.php:13–21`.

```php
public static function bootstrap()
```

**Read the implementation:**
```php
add_shortcode('KCFHGallery', [__CLASS__, 'render_shortcode']);

        add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);

        // AJAX endpoints (public + logged-in)
        add_action('wp_ajax_' . self::AJAX_ACTION, [__CLASS__, 'ajax_search']);
        add_action('wp_ajax_nopriv_' . self::AJAX_ACTION, [__CLASS__, 'ajax_search']);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `register_assets()`

**Purpose:** Registers older gallery JS and stylesheet.

**Source:** `includes/class-shortcode-kcfhgallery.php:23–40`.

```php
public static function register_assets()
```

**Read the implementation:**
```php
// JS
        wp_register_script(
            self::SCRIPT_HANDLE,
            plugins_url('../assets/kcfh_gallery.js', __FILE__),
            ['jquery'],
            '1.0.0',
            true
        );

        // CSS (minimal; adjust as needed or move to theme)
        wp_register_style(
            self::STYLE_HANDLE,
            plugins_url('../assets/kcfh_gallery.css', __FILE__),
            [],
            '1.0.0'
        );
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_shortcode()`

**Purpose:** Renders older gallery or single playback route using its own selection helper.

**Source:** `includes/class-shortcode-kcfhgallery.php:42–241`.

```php
public static function render_shortcode($atts)
```

**Direct class calls (first appearance in source):** `Shortcode_KCFHGallery::determine_playback_for_client()` → `Streaming_Settings::get_live_stream_id()` → `Shortcode_KCFHGallery::render_client_cards_html()` → `Shortcode_KCFHGallery::query_clients_for_gallery()` → `Shortcode_KCFHGallery::current_page_url()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if ($slug) {
if ($client) {
if ($play) {
if(!wrap) return;
if (!p){
return;
return false;
// … other branches omitted …
const tryOnce = () => checkVOD().then(ok => { if (!ok) setTimeout(tryOnce, 15000);});
if(!endUtc || (Date.now()/1000)  >= endUtc){
return ob_get_clean();
if ($show_search) {
return ob_get_clean();
```

**Return examples:** `false`; `true`; `ob_get_clean()`. See signature and full source for other branches.

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `ajax_search()`

**Purpose:** Validates search nonce, queries clients and returns older card markup.

**Source:** `includes/class-shortcode-kcfhgallery.php:246–255`.

```php
public static function ajax_search()
```

**Direct class calls (first appearance in source):** `Shortcode_KCFHGallery::query_clients_for_gallery()` → `Shortcode_KCFHGallery::render_client_cards_html()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
check_ajax_referer(self::NONCE_ACTION, 'nonce');

        $q = isset($_POST['q']) ? sanitize_text_field(wp_unslash($_POST['q'])) : '';

        $clients = self::query_clients_for_gallery($q);
        $html    = self::render_client_cards_html($clients);

        wp_send_json_success(['html' => $html]);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `query_clients_for_gallery()`

**Purpose:** Queries clients and retains those with a playback result from the legacy helper.

**Source:** `includes/class-shortcode-kcfhgallery.php:261–286`.

```php
private static function query_clients_for_gallery($search = '')
```

**Direct class calls (first appearance in source):** `Shortcode_KCFHGallery::determine_playback_for_client()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
'posts_per_page' => 100, // adjust if needed
if (!$ids) return [];
foreach ($ids as $id) {
if ($play) {
return $results;
```

**Return examples:** `$results`. See signature and full source for other branches.

**Direct callers found:** `Shortcode_KCFHGallery::render_shortcode()`, `Shortcode_KCFHGallery::ajax_search()`.

---

##### `determine_playback_for_client()`

**Purpose:** Chooses selected live playback ID or saved replay directly, without current public state model.

**Source:** `includes/class-shortcode-kcfhgallery.php:292–306`.

```php
private static function determine_playback_for_client(int $client_id)
```

**Read the implementation:**
```php
$live_client_id    = (int) get_option('kcfh_live_client_id', 0);
        $live_playback_id  = trim((string) get_option('kcfh_live_playback_id', ''));

        if ($live_client_id && $live_playback_id && $live_client_id === $client_id) {
            return ['playback_id' => $live_playback_id, 'is_live' => true];
        }

        $vod_playback_id = (string) get_post_meta($client_id, '_kcfh_playback_id', true);
        if ($vod_playback_id) {
            return ['playback_id' => $vod_playback_id, 'is_live' => false];
        }

        return null;
```

**Return examples:** `['playback_id' => $live_playback_id, 'is_live' => true]`; `['playback_id' => $vod_playback_id, 'is_live' => false]`; `null`. See signature and full source for other branches.

**Direct callers found:** `Shortcode_KCFHGallery::render_shortcode()`, `Shortcode_KCFHGallery::query_clients_for_gallery()`.

---

##### `render_client_cards_html()`

**Purpose:** Renders older client card markup with thumbnail, dates and playback links.

**Source:** `includes/class-shortcode-kcfhgallery.php:311–362`.

```php
private static function render_client_cards_html(array $items)
```

**Direct class calls (first appearance in source):** `Shortcode_KCFHGallery::current_page_url()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!$items) {
return '<p class="kcfh-empty">No matching clients.</p>';
foreach ($items as $row) {
if (!empty($row['playback_id'])) {
if ($thumb) {
if ($dateLine) {
return $html;
```

**Return examples:** `'<p class="kcfh-empty">No matching clients.</p>'`; `$html`. See signature and full source for other branches.

**Direct callers found:** `Shortcode_KCFHGallery::render_shortcode()`, `Shortcode_KCFHGallery::ajax_search()`.

---

##### `current_page_url()`

**Purpose:** Builds current gallery URL without client selection argument.

**Source:** `includes/class-shortcode-kcfhgallery.php:364–368`.

```php
private static function current_page_url()
```

**Read the implementation:**
```php
// Works on most setups; keeps existing query minus kcfh_client
        $url = (is_ssl() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
        return remove_query_arg('kcfh_client', $url);
```

**Return examples:** `remove_query_arg('kcfh_client', $url)`. See signature and full source for other branches.

**Direct callers found:** `Shortcode_KCFHGallery::render_shortcode()`, `Shortcode_KCFHGallery::render_client_cards_html()`.

---

#### 4.29 `Admin_UI (backup declaration)`

**File:** `includes/class-admin copy.php`

**What it does:** An older monolithic admin implementation with the same class name as the active Admin_UI.

**How it fits:** Not loaded by the entry point. Loading both declarations could cause a duplicate-class error.

**Responsibility boundary:** Archive after checking dependencies; do not include it in normal runtime.


**Detailed method reference**

##### `boot()`

**Purpose:** Historical all-in-one admin boot method that registers older menu and action callbacks.

**Source:** `includes/class-admin copy.php:11–51`.

```php
public static function boot()
```

**Direct class calls (first appearance in source):** `Menu::boot()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!is_admin()) return;
if (!class_exists(__NAMESPACE__ . '\\Asset_Service')) {
if (!class_exists(__NAMESPACE__ . '\\Live_Service')) {
if (!class_exists(__NAMESPACE__ . '\\Admin_Util')) {
return;
add_action('admin_menu', [__CLASS__, 'register_menus']);
add_action('admin_post_kcfh_set_live',           [__CLASS__, 'handle_set_live']);
add_action('admin_post_kcfh_save_live_settings', [__CLASS__, 'handle_save_live_settings']);
add_action('admin_post_kcfh_assign_vod',         ['KCFH\Streaming\Admin_Util', 'handle_assign_vod']);
add_action('admin_post_kcfh_set_reconnect_window', [__CLASS__, 'handle_set_reconnect_window']);
add_action('admin_post_kcfh_enable_mp4',  [__CLASS__, 'handle_enable_mp4']);
add_action('admin_post_kcfh_download_mp4', [__CLASS__, 'handle_download_mp4']);
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `register_menus()`

**Purpose:** Registers legacy admin menus and pages.

**Source:** `includes/class-admin copy.php:52–113`.

```php
public static function register_menus()
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
'edit_posts', // or 'manage_options' if you want admin-only
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_dashboard()`

**Purpose:** Renders historical dashboard/client controls.

**Source:** `includes/class-admin copy.php:116–182`.

```php
public static function render_dashboard()
```

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) wp_die('Nope');
foreach ($clients as $p) {
if ($is_live) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_set_live()`

**Purpose:** Handles historical live selection directly; not the current scheduler path.

**Source:** `includes/class-admin copy.php:184–219`.

```php
public static function handle_set_live()
```

**Direct class calls (first appearance in source):** `Admin_UI::handle_set_live()` → `Live_Service::update_live_stream()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) wp_die('Nope');
check_admin_referer('kcfh_set_live_'.$client_id);
update_option(self::OPT_LIVE_CLIENT, $client_id);
if ($live_stream_id) {
if (is_wp_error($resp)) {
wp_safe_redirect(admin_url('admin.php?page=kcfh_streaming'));
```

**Direct callers found:** `Admin_UI::handle_set_live() [backup]`.

---

##### `render_vod_manager()`

**Purpose:** Renders historical recording manager.

**Source:** `includes/class-admin copy.php:222–380`.

```php
public static function render_vod_manager()
```

**Direct class calls (first appearance in source):** `Asset_Service::fetch_assets()` → `Admin_UI::first_public_playback_id_local()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) wp_die('Permission denied');
if ($notice) {
if (is_wp_error($res)) {
return;
foreach ($clients as $c) {
foreach ($assets as $a) {
foreach ($client_vod_map as $cid => $assigned_asset) {
if ($assigned_asset === $a['id']) { $current_client_id = (int) $cid; break; }
foreach ($clients as $c) {
if (!$is_current && !empty($assigned_asset)) continue;
if (url) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `render_live_settings()`

**Purpose:** Renders historical live settings and channel status.

**Source:** `includes/class-admin copy.php:385–468`.

```php
public static function render_live_settings()
```

**Direct class calls (first appearance in source):** `Live_Service::get_live_stream()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) wp_die('Nope');
if (!$rtmp_url || !$stream_key) {
if ($stream_key) {
if ($live_stream_id && class_exists('\KCFH\Streaming\Live_Service')) {
if (is_wp_error($ls)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_set_reconnect_window()`

**Purpose:** Handles historical direct reconnect PATCH; not the current safe synchronisation workflow.

**Source:** `includes/class-admin copy.php:470–495`.

```php
public static function handle_set_reconnect_window()
```

**Direct class calls (first appearance in source):** `Live_Service::update_live_stream()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) wp_die('Nope');
check_admin_referer('kcfh_set_reconnect_window');
if ($live_stream_id && class_exists('\KCFH\Streaming\Live_Service')) {
if (is_wp_error($resp)) {
wp_safe_redirect(admin_url('admin.php?page=kcfh_live_settings&updated=0&kcfh_msg='.rawurlencode($resp->get_error_message())));
wp_safe_redirect(admin_url('admin.php?page=kcfh_live_settings&updated=1'));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_save_live_settings()`

**Purpose:** Saves historical live playback settings.

**Source:** `includes/class-admin copy.php:500–507`.

```php
public static function handle_save_live_settings()
```

**Read the implementation:**
```php
if (!current_user_can('manage_options')) wp_die('Nope');
    check_admin_referer('kcfh_save_live_settings');
    $playback = isset($_POST['kcfh_live_playback_id']) ? sanitize_text_field($_POST['kcfh_live_playback_id']) : '';
    update_option(self::OPT_LIVE_PLAYBACK, $playback);
    wp_safe_redirect(admin_url('admin.php?page=kcfh_live_settings'));
    exit;
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `first_public_playback_id_local()`

**Purpose:** Chooses public playback ID or falls back to first available entry.

**Source:** `includes/class-admin copy.php:510–517`.

```php
private static function first_public_playback_id_local(array $asset)
```

**Read the implementation:**
```php
if (empty($asset['playback_ids'])) return null;
    foreach ($asset['playback_ids'] as $p) {
      $policy = isset($p['policy']) ? strtolower($p['policy']) : 'public';
      if ($policy === 'public' && !empty($p['id'])) return $p['id'];
    }
    return !empty($asset['playback_ids'][0]['id']) ? $asset['playback_ids'][0]['id'] : null;
```

**Return examples:** `!empty($asset['playback_ids'][0]['id']) ? $asset['playback_ids'][0]['id'] : null`. See signature and full source for other branches.

**Direct callers found:** `Admin_UI::render_vod_manager() [backup]`.

---

##### `handle_enable_mp4()`

**Purpose:** Requests MP4 rendition via older administrative handler.

**Source:** `includes/class-admin copy.php:520–534`.

```php
public static function handle_enable_mp4()
```

**Direct class calls (first appearance in source):** `Asset_Service::create_static_rendition()` → `Admin_UI::redirect_vod_notice()`. These are possible calls, not a guaranteed execution sequence.

**Read the implementation:**
```php
if (!current_user_can('manage_options')) wp_die('Nope');
    check_admin_referer(self::NONCE_VOD_ACTIONS);

    $asset_id   = isset($_GET['asset_id']) ? sanitize_text_field($_GET['asset_id']) : '';
    $resolution = isset($_GET['res']) ? sanitize_text_field($_GET['res']) : 'highest';
    if (!$asset_id) wp_die('Missing asset_id');

    $res = \KCFH\Streaming\Asset_Service::create_static_rendition($asset_id, $resolution);
    if (is_wp_error($res)) {
        self::redirect_vod_notice('mux_err', 'Mux error: ' . esc_html($res->get_error_message()));
    }

    self::redirect_vod_notice('mp4_req', sprintf('Requested %s MP4. It will appear once processing finishes.', esc_html($resolution)));
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `handle_download_mp4()`

**Purpose:** Fetches raw asset and redirects to available MP4 via older handler.

**Source:** `includes/class-admin copy.php:537–570`.

```php
public static function handle_download_mp4()
```

**Direct class calls (first appearance in source):** `Asset_Service::get_asset_raw()` → `Admin_UI::redirect_vod_notice()` → `Asset_Service::first_public_playback_id_from_raw()` → `Asset_Service::pick_ready_static_name_from_raw()` → `Asset_Service::suggest_filename_from_raw()` → `Asset_Service::build_static_download_url()` → `Asset_Service::create_static_rendition()`. These are possible calls, not a guaranteed execution sequence.

**Source checkpoints:** Selected lines illustrate decisions and side effects. They are excerpts, not a standalone executable function.
```php
if (!current_user_can('manage_options')) wp_die('Nope');
check_admin_referer(self::NONCE_VOD_ACTIONS);
if (!$asset_id) wp_die('Missing asset_id');
if (is_wp_error($raw)) {
if (!$playback_id) {
if ($ready_name) {
if (is_wp_error($req)) {
```

**Callers:** No explicit class-method call found by the static scan; this may be a WordPress callback, external entry point, or unused helper.

---

##### `redirect_vod_notice()`

**Purpose:** Redirects to legacy VOD manager with notice.

**Source:** `includes/class-admin copy.php:573–581`.

```php
private static function redirect_vod_notice(string $code, string $message)
```

**Read the implementation:**
```php
$url = add_query_arg([
        'page'        => 'kcfh_vod_manager',
        'kcfh_notice' => $code,
        'kcfh_msg'    => rawurlencode($message),
    ], admin_url('admin.php'));
    wp_safe_redirect($url);
    exit;
```

**Direct callers found:** `Admin_UI::handle_enable_mp4() [backup]`, `Admin_UI::handle_download_mp4() [backup]`.

---

### Entry and exit files (not classes)

- `kcfhMuxStreaming.php`: WordPress plugin header, version constants, file loading, startup hooks, role registration on activation, login redirects and player script registration. Start reading here to see how the system is wired.
- `uninstall.php`: clears plugin transients and saved connection settings. Do not uninstall as a routine upgrade step.
- `assets/`: CSS and JavaScript for the admin and public interfaces. The browser handles interaction and styling; PHP controls authoritative service state. For player sizing, begin with `assets/kcfh_gallery.css`; for image framing see `admin-image-tools.js`; for recording editor interactions see `vod-editor.js`. Check enqueue paths before changing or deleting assets.

## 5. Walkthrough: creating and scheduling a funeral

```mermaid
sequenceDiagram
    participant Staff
    participant CPT as CPT_Client
    participant DB as WordPress database
    participant S as Live_Scheduler
    participant L as Live_Service
    participant Mux
    Staff->>CPT: Enter name, dates, image and schedule
    CPT->>S: Validate booking rules
    CPT->>DB: Save client fields and UTC times
    CPT->>S: Reschedule callbacks
    Note over S: Prepare around 30 minutes before start
    S->>L: Prepare channel for client
    L->>Mux: Read channel and configure session
    Mux-->>L: Configuration response
    L-->>S: Result
    Note over S: Reserve service and start recording tracking
```

Read `CPT_Client::save_stream_window()` first. Follow its call to `Live_Scheduler::reschedule_for_client()`. The scheduler registers callbacks for preparation, start and end; WordPress triggers these later. At preparation, `Live_Service::refresh_for_client()` performs the remote work. The diagram omits branches for invalid bookings, busy channels and API errors.

## 6. Walkthrough: reconnecting the encoder

```mermaid
flowchart TD
    A[Service owns channel] --> B[Encoder sends video to Mux]
    B --> C[Encoder disconnected]
    C --> D{Reconnect within Mux window?}
    D -->|Yes| B
    D -->|No| E[Mux may finalise recording part]
    E --> F[Live Flip Service discovers part]
    F --> G{Scheduler still owns broadcast?}
    G -->|Yes| H[Keep client selected and retain part ID]
    H --> B
    G -->|No| I[Verify recording for replay]
    I --> J{One verified ready recording?}
    J -->|Yes| K[VOD Assignment links replay]
    J -->|Multiple or uncertain| R[Recording review]
```

The key lesson: **Mux ending a recording is not WordPress ending the funeral.** `Live_Flip_Service::check_recording()` checks ownership and returns without automatic assignment if the service is open. `VOD_Assignment::assign_verified()` also checks ownership under the shared lock for automatic session-based assignment. Multiple recording parts are retained for review rather than automatically combined.

The Mux reconnect preference defaults to 1,800 seconds. Mux can preserve a recording across a supported reconnection; it is not a guarantee against all failures. Josh confirmed local OBS reconnection worked on v0.3.24; hosted vMix testing remains pending.

## 7. Walkthrough: changing reconnect settings

```mermaid
sequenceDiagram
    participant Staff
    participant UI as Live
    participant S as Live_Scheduler
    participant Settings as Streaming_Settings
    participant L as Live_Service
    participant Mux
    Staff->>UI: Save desired reconnect seconds
    UI->>S: configure_reconnect_window
    Note over S: Acquire shared operation lock
    S->>Settings: Save preference
    alt Service reserved
        S-->>UI: Deferred
    else No service reserved
        S->>L: synchronise_reconnect_window
        L->>Mux: Read actual configuration
        alt Safe and change needed
            L->>Mux: Update reconnect window
            L->>Mux: Read back configuration
        end
        L-->>S: Verified result or error
        S-->>UI: Outcome
    end
    UI-->>Staff: Display result
```

Start at `Live::handle_set_reconnect_window()`, follow the scheduler and then the settings/API classes. The saved preference and remote setting are separate facts. Remote verification can fail; the plugin must not claim the change succeeded in that case. The local lock does not prevent an external encoder from starting at the same moment.

## 8. Walkthrough: finishing a service and assigning a replay

```mermaid
sequenceDiagram
    participant S as Live_Scheduler
    participant L as Live_Service
    participant Mux
    participant F as Live_Flip_Service
    participant A as Asset_Service
    participant V as VOD_Assignment
    participant DB as WordPress database
    S->>L: Existing scheduled shutdown
    L->>Mux: Disable ingest when required
    Mux-->>L: Result
    Note over S: Verify stop and release ownership
    F->>A: Discover and verify recording
    F->>S: Is service still reserved?
    S-->>F: No
    alt Single verified ready recording
        F->>V: assign_verified
        V->>S: Recheck ownership under lock
        V->>DB: Save replay association and session state
    else Multiple parts or unresolved matching
        F->>DB: Mark review
    end
```

This describes v0.3.24, not the planned overrun policy. The existing scheduled end shutdown is still in place. The three-hour fallback is for services without an end time. Automatic tracking may need cron retries while Mux processes the video. A ready recording alone is not a reason to stop a reserved service.

## 9. Walkthrough: a viewer opens the public gallery

```mermaid
flowchart TD
    A[Viewer visits WordPress page] --> B[Gallery Display shortcode]
    B -->|Gallery| C[Gallery Grid]
    B -->|Client or live-only view| D[Gallery Single player]
    C --> E[Gallery Utils]
    D --> E
    E --> F{Client visible and state eligible?}
    F -->|No| G[Unavailable]
    F -->|Yes| H{Playback state}
    H --> I[Upcoming]
    H --> J[Live playback ID]
    H --> K[Preparing replay]
    H --> L[Recorded playback ID]
    J --> M[Mux Player]
    L --> M
    D --> N[Browser polls public AJAX]
    N --> O[Live Flip Service endpoint]
    O --> E
```

The public page is mostly reading the state, not directing the broadcast. `Gallery_Utils::public_player_state()` interprets visibility, schedule, live selection and recording metadata. `Gallery_Single::render_player()` renders the appropriate output and polls for changes. A direct Mux embed is different: it can bypass WordPress client and schedule restrictions.

## 10. Data ownership reference

| Data | Storage | Main owner / access path |
|---|---|---|
| Client name and publication | WordPress posts (`kcfh_client`) | CPT_Client / WordPress |
| DOB, DOD, gallery visibility, image framing | Post meta | CPT_Client |
| Service start/end | `_kcfh_live_start_at`, `_kcfh_live_end_at` (UTC timestamps) | CPT_Client saves; Live_Scheduler interprets |
| Current and prepared client | `kcfh_live_client_id`, `kcfh_prepared_live_client_id` | Live_Scheduler |
| Timeout / pause / lockout | Scheduler options | Live_Scheduler |
| Recording session, candidates and observed IDs | Client post meta | Live_Flip_Service (with assignment updates) |
| Assigned replay | `_kcfh_asset_id`, `_kcfh_playback_id`, `_kcfh_vod_title`, `_kcfh_external_id` | VOD_Assignment |
| Connection credentials and identifiers | Encrypted connection settings / wp-config.php overrides | Streaming_Settings |
| Desired reconnect preference | WordPress option | Streaming_Settings |
| Actual reconnect setting and live channel status | Mux | Live_Service reads and updates |
| Recorded video and asset processing | Mux | Asset_Service reads and manages |
| Cached API responses | WordPress transients | Asset_Service |

## 11. Where should I make a change?

| Requested change | First file/class to inspect | Other likely participants |
|---|---|---|
| Change gallery player width | `assets/kcfh_gallery.css` | Gallery_Single, theme wrapper |
| Add a new client field | CPT_Client | Gallery_Grid/Single if shown publicly |
| Change scheduling or timeout policy | Live_Scheduler | CPT_Client, Live_Service, Gallery_Utils, Live_Flip_Service |
| Add a Mux API parameter | Live_Service (live) or Asset_Service (recording) | Streaming_Settings if configurable |
| Change reconnection preference UI | Live | Streaming_Settings, Live_Scheduler, Live_Service |
| Fix wrong automatic recording association | Live_Flip_Service | VOD_Assignment, Live_Scheduler |
| Change manual VOD assignment rules | VOD_Assignment | Admin_Util, Vod_Manager |
| Change public playback state | Gallery_Utils | Gallery_Single, scheduler/session owners |
| Add an admin menu page | Menu | New page controller |
| Fix upgrade capability registration | Main loader; proposed upgrade manager | Menu and permission checks |

## 12. Target architecture — a future improvement, not shipped code

```mermaid
flowchart TD
    UI[Admin and public controllers] --> Lifecycle[Service lifecycle owner]
    UI --> Config[Configuration owner]
    UI --> Read[Read-only playback state]
    Lifecycle --> Policy[Schedule and safety policy]
    Lifecycle --> Record[Recording session owner]
    Lifecycle --> LiveAPI[Mux live gateway]
    Record --> AssetAPI[Mux asset gateway]
    Record --> Assign[Recording association owner]
    Lifecycle --> Store[(WordPress state)]
    Assign --> Store
    Config --> Store
    Read --> Store
    LiveAPI --> Mux[Mux]
    AssetAPI --> Mux
```

The desired direction is fewer mutual dependencies and clearer ownership, not more classes for their own sake. Consider extracting the shared lock into a neutral utility and moving core replay logic outside the admin folder. Keep the current working behaviour under regression tests while doing so.

Planned lifecycle changes: leave Mux enabled after ordinary completion, introduce a 30-minute overrun safety window, retain the three-hour no-end fallback, and prepare the next service 30 minutes before start. Distinguish actual encoder transmission from Mux waiting for reconnect; protect back-to-back recording separation and prevent a stale shutdown from affecting the next service. These are not implemented in v0.3.24. Multi-channel support, operation modes, the integrated staff guide, Avada sizing changes and upgrade migrations remain future work.

## 13. Suggested learning order and practical exercises

1. **Bootstrap:** open `kcfhMuxStreaming.php`; find the requires and `plugins_loaded` callback. Trace `Admin_UI::boot()` into `Menu::boot()`.
2. **Data:** open `CPT_Client`; find the post type and start/end constants. In a local test site, save a test client and observe the fields (do not edit production database values).
3. **Configuration:** follow `Live::handle_set_reconnect_window()` into the scheduler, settings and live API classes. Explain why the UI does not directly call Mux.
4. **Lifecycle:** read `broadcast_owner()`, `owns_broadcast()` and `select_live_client()`. Explain the distinction between a prepared client and a publicly selected client.
5. **Recording:** read `Live_Flip_Service::check_recording()` and `VOD_Assignment::assign_verified()`. Locate both guards that prevent automatic assignment during an open service.
6. **Presentation:** read `Gallery_Utils::public_player_state()` and `Gallery_Single::render_player()`. Follow the polling endpoint and explain how a browser can update without a page reload.
7. **Practice:** on Local WordPress, start a test service, interrupt OBS, reconnect and observe the client state. Then finish the service and observe replay processing. Do not change production settings for this exercise.

Questions to check your understanding:

- If Mux finalises an asset while the funeral is still open, which class decides whether the service owns the channel? **Live_Scheduler.**
- Which class should link a verified recording to the client? **VOD_Assignment.**
- Does a selected live client prove the encoder is transmitting? **No.**
- Why read back the Mux reconnect setting after updating it? **To verify remote configuration rather than assuming success from a saved local preference.**
- Should a public gallery page disable a stream? **No; it presents state rather than deciding the service lifecycle.**

## 14. Review notes and limitations

This guide is grounded in the v0.3.24 full source ZIP and the existing architecture document. It covers 29 class declarations (including the backup duplicate) across 31 PHP files; the two other PHP files are the loader and uninstall script. Some loaded helpers may have no normal runtime callers. The diagrams intentionally omit detailed error branches and do not constitute a complete call graph or security audit. Existing apparent stale hooks and duplicate declarations are documented for later investigation, not changed. No plugin code was modified and no new runtime tests were performed for this documentation task.

For future updates, revise this guide alongside `docs/ARCHITECTURE.md`, especially when changing ownership rules or introducing multiple channels. Render Mermaid blocks in GitHub or a Mermaid-compatible preview; plain Markdown viewers may show their source instead.

## Appendix — Coverage and limitations of this edition

- Source: `KCFH_Streaming_v0.3.24_Full.zip`, unchanged.
- All 223 named PHP method declarations were extracted using PHP tokenisation; both legacy class declarations are included. Constants-only classes have no method entries.
- Method descriptions are a reading aid, not a formal proof of correctness. Static direct calls do not capture every hook, closure, dynamically dispatched method or JavaScript event.
- No code was changed, no live API was called and no new regression tests were run for this documentation update.
- Planned grace-period, upgrade manager and multi-channel work are not implemented by this guide.
