# KCFH Streaming — Class-by-class learning guide

**Source baseline:** v0.3.24 full plugin ZIP · 16 December 2026  
**Audience:** Josh and developers learning the plugin  
**Companion:** `KCFH_Streaming_Architecture_v0.3.24.md`

This guide explains the existing PHP classes, what they own, how they communicate, and where to start reading the source. Diagrams use Mermaid; GitHub and Mermaid-compatible Markdown previews can render them. This is a learning guide, not a proposed rewrite.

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

Paths below are relative to `KCFHMuxStreaming/`. The inventory includes every PHP class declaration in the v0.3.24 package, including the unloaded backup and legacy shortcode. Method examples are actual source names; they are selected for learning rather than a full API contract. Some classes currently mix responsibilities; the boundary notes explain the direction to aim for, not guarantees about current implementation.

### Core logic and integration

#### 4.1 `Streaming_Settings`

**File:** `includes/class-streaming-settings.php`

**What it does:** The configuration cupboard. It retrieves Mux credentials, live identifiers and encoder details; encrypts saved connection values and supports wp-config.php overrides. It also owns the desired reconnect preference.

**Methods to read:** `reconnect_window()`, `save_reconnect_window()`, `get_live_stream_id()`, `save_connection_values()`, `mask_value()`

**How it fits:** Live_Service and Asset_Service obtain credentials here; admin settings forms use it. The desired reconnect value is not proof of the actual Mux value.

**Responsibility boundary:** Store configuration, not scheduling decisions or HTML.

#### 4.2 `Live_Scheduler`

**File:** `includes/class-live-scheduler.php`

**What it does:** The service lifecycle coordinator. It schedules preparation/start/end callbacks, checks conflicts, tracks the prepared and selected client, enforces existing timeout and shutdown rules, and coordinates safe reconnect setting changes.

**Methods to read:** `bootstrap()`, `reschedule_for_client()`, `booking_conflict()`, `select_live_client()`, `broadcast_owner()`, `owns_broadcast()`, `check_broadcast_stop()`, `configure_reconnect_window()`

**How it fits:** Calls Live_Service for Mux actions and Live_Flip_Service for recording sessions. Uses a shared lock in VOD_Assignment.

**Responsibility boundary:** Own service timing and reservation decisions; avoid raw API calls and rendering.

#### 4.3 `Live_Service`

**File:** `includes/class-live-service.php`

**What it does:** The Mux live-channel operator. Reads and updates the live channel, enables/disables ingest, applies session markers and reconnect preferences, and verifies configuration.

**Methods to read:** `get_live_stream()`, `update_live_stream()`, `synchronise_reconnect_window()`, `refresh_for_client()`, `enable_live_stream()`, `disable_live_stream()`, `force_stop_configured_stream()`

**How it fits:** Uses Streaming_Settings and is called by the scheduler and administrative/recording paths.

**Responsibility boundary:** Execute remote operations; the scheduler decides when to perform them.

#### 4.4 `Asset_Service`

**File:** `includes/class-asset-service.php`

**What it does:** The recording API gateway. Lists and retrieves Mux assets, caches responses, creates clips and static MP4 renditions, and performs asset title/deletion operations.

**Methods to read:** `fetch_assets()`, `get_asset()`, `get_asset_raw()`, `list_recording_page()`, `create_static_rendition()`, `create_asset_clip()`, `update_asset_title()`, `delete_asset()`

**How it fits:** Provides recording data to VOD_Assignment, Live_Flip_Service, Core and VOD Manager.

**Responsibility boundary:** Handle remote asset operations, not client ownership decisions.

#### 4.5 `Live_Flip_Service`

**File:** `includes/admin/class-live-flip-service.php`

**What it does:** The recording-session investigator. Starts a tracking session, collects and verifies candidate asset IDs, checks Mux for completed recordings and triggers replay assignment when allowed. Also serves public playback AJAX and cache headers.

**Methods to read:** `begin()`, `session()`, `matches_asset()`, `observe_active_asset()`, `capture_recent_assets()`, `check_recording()`, `complete_recording()`, `ajax_check_vod()`

**How it fits:** Uses Live_Service and Asset_Service for evidence; asks Live_Scheduler whether the service still owns the broadcast; delegates assignment to VOD_Assignment.

**Responsibility boundary:** Own discovery and matching, not service termination. Its current admin folder and public endpoints are a separation concern.

#### 4.6 `VOD_Assignment`

**File:** `includes/VOD_Assignment.php`

**What it does:** The recording ownership manager. Writes the client’s asset/playback metadata, enforces exclusive assignment, handles protected rename/deletion and guards automatic replay publication while a session owns the broadcast.

**Methods to read:** `set_client_vod()`, `assign_verified()`, `unassign()`, `assigned_clients()`, `rename_recording()`, `delete_unassigned_recording()`, `acquire_lock()`, `release_lock()`

**How it fits:** Calls Asset_Service and checks session/scheduler state; also hosts the shared MySQL advisory lock. Manual and automatic assignment paths differ.

**Responsibility boundary:** Own recording associations. The current callback to close_replayed_selection and shared lock placement are coupling points to review later.

#### 4.7 `CPT_Client`

**File:** `includes/class-cpt-client.php`

**What it does:** The WordPress client record manager. Registers the custom post type, displays and saves meta boxes, handles portraits and schedule input, and converts local times to UTC.

**Methods to read:** `register()`, `meta_boxes()`, `save_meta()`, `save_stream_window()`, `local_input_to_utc_ts()`, `render_stream_timeframe_metabox()`

**How it fits:** Uses WordPress posts/meta and calls scheduler validation/rescheduling.

**Responsibility boundary:** Currently combines persistence, editing UI and scheduling coordination; separate these gradually if needed.

#### 4.8 `Core`

**File:** `includes/class-core.php`

**What it does:** A convenience façade: gives callers short routes to asset queries, thumbnails, URLs and VOD operations.

**Methods to read:** `list_assets()`, `get_asset()`, `thumbnail()`, `assign_vod_to_client()`, `get_client_vod_meta()`

**How it fits:** Delegates to Asset_Service and VOD_Assignment.

**Responsibility boundary:** Remain thin; do not turn into a second scheduler or API gateway.

### Admin interface

#### 4.9 `Admin_UI`

**File:** `includes/class-admin.php`

**What it does:** The active admin bootstrap wrapper. Starts Menu and registers older AJAX hooks; also provides shared constants used by other classes.

**Methods to read:** `boot()`

**How it fits:** Loaded by the main plugin entry point.

**Responsibility boundary:** Only wiring. Some registered MP4 AJAX callbacks are not declared in the current Vod_Manager source; verify actual usage before cleanup.

#### 4.10 `Menu`

**File:** `includes/admin/class-menu.php`

**What it does:** The admin router. Registers WordPress menu pages and admin-post endpoints so a submitted action reaches the correct handler.

**Methods to read:** `boot()`, `register_menus()`

**How it fits:** Routes to Dashboard, Live, Vod_Manager, Connection_Settings_Page, All_Clients_Page and Admin_Util.

**Responsibility boundary:** Route requests; do not implement streaming policy.

#### 4.11 `Dashboard`

**File:** `includes/admin/class-dashboard.php`

**What it does:** The staff-facing operational overview. Renders client and live-stream information and available actions.

**Methods to read:** `render()`

**How it fits:** Reads operational state and renders admin controls.

**Responsibility boundary:** Display facts and submit requests; do not duplicate lifecycle rules.

#### 4.12 `Live`

**File:** `includes/admin/class-live.php`

**What it does:** The live settings controller. Displays connection state, embeds and timing settings; receives requests for live selection, ingest controls and reconnect configuration.

**Methods to read:** `render_settings()`, `handle_set_live()`, `handle_mux_ingest()`, `handle_save_live_settings()`, `handle_set_reconnect_window()`, `render_embed_tools()`

**How it fits:** Uses scheduler/service/settings classes for operational work.

**Responsibility boundary:** Validate permissions and input, delegate work, display results.

#### 4.13 `Connection_Settings_Page`

**File:** `includes/admin/class-connection-settings.php`

**What it does:** The connection setup screen. Displays fields and setup notices, handles saving/testing connections, and presents safe error messages.

**Methods to read:** `render()`, `handle_save()`, `handle_test()`, `render_setup_notice()`

**How it fits:** Uses Streaming_Settings, Live_Service and Asset_Service.

**Responsibility boundary:** Do not own encryption or raw Mux request implementation.

#### 4.14 `Vod_Manager`

**File:** `includes/admin/class-vod-manager.php`

**What it does:** The staff recording browser and editor. Displays recordings and manages rename/delete, clipping and MP4 requests/downloads through handlers.

**Methods to read:** `render()`, `render_editor()`, `handle_manage_recording()`, `handle_create_clip()`, `handle_enable_mp4()`, `handle_download_mp4()`

**How it fits:** Uses Asset_Service, VOD_Assignment and Admin_Util.

**Responsibility boundary:** Keep recording ownership and API details in their respective service classes.

#### 4.15 `All_Clients_Page`

**File:** `includes/admin/class-all-clients.php`

**What it does:** The list of funeral clients. Formats schedule times and renders the client administration table.

**Methods to read:** `render()`, `format_schedule_time()`

**How it fits:** Reads client records and scheduling data.

**Responsibility boundary:** Presentation, not client lifecycle ownership.

#### 4.16 `AdminToolbar`

**File:** `includes/admin/class-admin-toolbar.php`

**What it does:** Shared navigation and operational control presentation across admin pages, including the client editor.

**Methods to read:** `render()`, `render_client_editor()`, `render_mux_controls()`

**How it fits:** Called by admin screens and WordPress hooks.

**Responsibility boundary:** Render controls; submit operations to registered handlers.

#### 4.17 `Constants`

**File:** `includes/admin/class-constants.php`

**What it does:** Shared option and nonce names, to avoid scattering literal strings.

**Methods to read:** `No methods; constants such as OPT_LIVE_CLIENT and NONCE_VOD_ACTIONS.`

**How it fits:** Referenced by admin and helper code.

**Responsibility boundary:** Keep names centralised; some overlap with Admin_UI constants remains.

#### 4.18 `Notices`

**File:** `includes/admin/class-notices.php`

**What it does:** Shared feedback and redirect helpers for admin operations.

**Methods to read:** `show()`, `redirect_vod()`

**How it fits:** Displays outcomes requested by admin controllers and helpers.

**Responsibility boundary:** No business decisions.

### Public interface

#### 4.19 `Gallery_Display`

**File:** `includes/front/class-gallery-display.php`

**What it does:** The public shortcode router. Registers the gallery and live-only shortcodes, enqueues frontend assets, routes page views, and serves search AJAX.

**Methods to read:** `bootstrap()`, `register_assets()`, `render_shortcode()`, `render_live_shortcode()`, `ajax_search()`

**How it fits:** Delegates grid and single-player rendering.

**Responsibility boundary:** Route and initialise public UI; do not control Mux ingest.

#### 4.20 `Gallery_Grid`

**File:** `includes/front/class-gallery-grid.php`

**What it does:** The public gallery list. Queries eligible clients and renders cards, images and pagination.

**Methods to read:** `render_gallery_view()`, `query_clients_for_gallery()`, `render_client_cards_html()`, `render_client_pagination()`

**How it fits:** Uses Search_Bar and Gallery_Utils.

**Responsibility boundary:** Present client results; do not assign recordings or choose service ownership.

#### 4.21 `Gallery_Single`

**File:** `includes/front/class-gallery-single.php`

**What it does:** The individual viewing screen. Renders the client details and player wrapper; inline browser JavaScript polls for playback state changes.

**Methods to read:** `render_single_view()`, `render_player()`

**How it fits:** Uses Gallery_Utils and public AJAX actions supplied by Live_Flip_Service.

**Responsibility boundary:** Render and update the player, not change the schedule.

#### 4.22 `Gallery_Utils`

**File:** `includes/front/class-gallery-utils.php`

**What it does:** The public visibility and playback-state interpreter. Determines whether a client is public and which playback state is suitable for the viewer.

**Methods to read:** `is_public_client()`, `public_player_state()`, `public_live_only_state()`, `determine_playback_for_client()`

**How it fits:** Reads client data, scheduler information and recording-session state.

**Responsibility boundary:** Translate authoritative state to presentation; do not mutate it.

#### 4.23 `Search_Bar`

**File:** `includes/front/class-search-bar.php`

**What it does:** The public search form renderer.

**Methods to read:** `render()`

**How it fits:** Used by Gallery_Grid; search results are handled elsewhere.

**Responsibility boundary:** Markup only.

### Helpers and legacy code

#### 4.24 `View`

**File:** `includes/class-view.php`

**What it does:** Small presentation helpers for playback links and formatted life dates.

**Methods to read:** `detail_link()`, `life_dates()`

**How it fits:** Uses Core for the current page URL.

**Responsibility boundary:** Formatting and links only; check actual callers before editing.

#### 4.25 `Admin_Util`

**File:** `includes/class-utility-admin.php`

**What it does:** An existing admin helper that handles assignment form submissions and renders live controls and download helpers.

**Methods to read:** `handle_assign_vod()`, `DisplayIsLive()`, `DownloadVOD()`, `DownloadVODForClient()`

**How it fits:** Delegates assignment to VOD_Assignment; registered by Menu.

**Responsibility boundary:** Currently mixes controller and rendering duties. Do not assume it is unused.

#### 4.26 `Utility_Debug`

**File:** `includes/class-utility-debug.php`

**What it does:** A small browser console debugging helper.

**Methods to read:** `ConsoleLog()`

**How it fits:** Loaded by the entry point.

**Responsibility boundary:** Diagnostics only; avoid exposing credentials or private data.

#### 4.27 `Utility_Mux`

**File:** `includes/class-utility-mux.php`

**What it does:** An older credential diagnostic helper, not the real Mux API client.

**Methods to read:** `init()`, `ConnectMux()`

**How it fits:** Loaded by the entry point; attached to a custom utilities_loaded hook via a callback.

**Responsibility boundary:** Review before use: init calls ConnectMux without self::; the hook also references an Admin_Util::init method not declared in that class. No runtime failure is established.

#### 4.28 `Shortcode_KCFHGallery`

**File:** `includes/class-shortcode-kcfhgallery.php`

**What it does:** The older gallery implementation with search, polling and playback selection.

**Methods to read:** `bootstrap()`, `render_shortcode()`, `ajax_search()`, `determine_playback_for_client()`

**How it fits:** Its require and bootstrap calls are commented out in the main loader. Gallery_Display is the active replacement.

**Responsibility boundary:** Legacy reference, not the place for new gallery fixes.

#### 4.29 `Admin_UI (backup declaration)`

**File:** `includes/class-admin copy.php`

**What it does:** An older monolithic admin implementation with the same class name as the active Admin_UI.

**Methods to read:** `register_menus()`, `render_dashboard()`, `render_vod_manager()`, `handle_set_live()`

**How it fits:** Not loaded by the entry point. Loading both declarations could cause a duplicate-class error.

**Responsibility boundary:** Archive after checking dependencies; do not include it in normal runtime.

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
