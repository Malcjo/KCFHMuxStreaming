# KCFH Streaming — Developer architecture and visual flow guide

**Baseline:** v0.3.24 · 16 December 2026 (NZ)  
**Source:** `KCFH_Streaming_v0.3.24_Full.zip`  
**Scope:** standalone WordPress plugin, one reusable Mux channel, one service at a time.

This guide describes the current source structure and the intended boundaries for future development. Diagrams use Mermaid; open this Markdown in a Mermaid-capable viewer (e.g. GitHub or an appropriate VS Code extension). Solid arrows represent calls or data flow, not necessarily ownership. Planned changes are explicitly labelled.

## 1. Product and system overview

Staff create a client, schedule a funeral and operate OBS/vMix manually. WordPress decides which service is presented to viewers; Mux receives, processes and delivers video. WordPress stores client metadata, schedules, settings and asset associations, not the video files themselves.

```mermaid
flowchart LR
    Staff[Funeral home staff] --> Admin[WordPress admin]
    Admin --> Plugin[KCFH Streaming plugin]
    Plugin <--> DB[(WordPress database)]
    Plugin -->|Control and metadata API| Mux[Mux]
    Encoder[OBS / vMix / Larix] -->|RTMP video| Mux
    Mux -->|Live and VOD playback| Player[Mux player in browser]
    Plugin -->|Client and playback selection| Player
    Viewer[Public viewer] --> Player
```

The encoder does not send its video through WordPress. Two encoder outputs to different platforms do not mean that this plugin supports two simultaneous funeral services.

## 2. Responsibility map

```mermaid
flowchart TD
    Boot[Plugin loader and WordPress hooks] --> Admin[Admin controllers]
    Boot --> Public[Public shortcode and AJAX routing]
    Boot --> Scheduler[Live_Scheduler]
    Boot --> Replay[Live_Flip_Service]
    Admin --> Clients[CPT_Client]
    Admin --> Settings[Streaming_Settings]
    Admin --> Scheduler
    Admin --> Assignment[VOD_Assignment]
    Admin --> Assets[Asset_Service]
    Clients --> Scheduler
    Scheduler --> Live[Live_Service]
    Scheduler --> Replay
    Scheduler --> Assets
    Scheduler --> Settings
    Replay --> Assets
    Replay --> Live
    Replay --> Assignment
    Replay -. reads service ownership .-> Scheduler
    Assignment -. shared lock and ownership guard .-> Scheduler
    Scheduler -. uses shared lock .-> Assignment
    Public --> State[Gallery_Utils]
    State --> Scheduler
    State --> Replay
    Live --> Settings
    Assets --> Settings
    Live --> Mux[Mux API]
    Assets --> Mux
    Settings --> DB[(WordPress DB)]
    Clients --> DB
    Scheduler --> DB
    Replay --> DB
    Assignment --> DB
    State --> DB
```

**Important:** this is not yet a perfectly layered architecture. Scheduler, replay tracking and assignment have mutual dependencies. The arrows show major current relationships, not every method call. Public status AJAX is read-only, but currently lives inside `Live_Flip_Service` under the admin directory. The desired architecture later in this document removes these avoidable couplings without changing behaviour.

## 3. File and class reference

All paths below are relative to `KCFHMuxStreaming/`. Method names are representative, not exhaustive.

### Core, domain and integration

| File | Class | Current responsibility / key methods | Boundary to preserve |
|---|---|---|---|
| `kcfhMuxStreaming.php` | — | Version, constants, file loading, hooks, activation permissions and role/menu wiring | Bootstrap only; move policy into dedicated modules gradually |
| `includes/class-admin.php` | `Admin_UI` | `boot()` delegates admin registration to `Menu`; legacy option constants | Do not duplicate page handlers |
| `includes/class-streaming-settings.php` | `Streaming_Settings` | Credentials, encryption, config overrides, `reconnect_window()`, `save_reconnect_window()` | Own settings, not scheduling policy |
| `includes/class-cpt-client.php` | `CPT_Client` | Register `kcfh_client`, metaboxes, image framing, date parsing, schedule saving and warnings | Currently mixes editing UI and persistence; delegate schedule decisions |
| `includes/class-live-scheduler.php` | `Live_Scheduler` | `select_live_client()`, `handle_arm()`, `handle_start()`, `handle_end()`, `handle_tick()`, `owns_broadcast()`, `configure_reconnect_window()`, safety and stop logic | Own service/channel reservation, timing and release decisions |
| `includes/class-live-service.php` | `Live_Service` | `get_live_stream()`, `update_live_stream()`, `synchronise_reconnect_window()`, enable/disable, `refresh_for_client()`, asset passthrough helper | Execute Mux operations; do not decide when a funeral ends |
| `includes/class-asset-service.php` | `Asset_Service` | List/get/normalise/cache recordings, static renditions, clip creation, rename/delete | Mux recording access, not client ownership |
| `includes/admin/class-live-flip-service.php` | `Live_Flip_Service` | `begin()`, `session()`, `check_recording()`, asset matching/discovery, replay completion, public AJAX/cache headers | Own recording-session discovery; eventually separate public endpoints |
| `includes/VOD_Assignment.php` | `VOD_Assignment` | `assign_verified()`, `unassign()`, `set_client_vod()`, protected rename/delete, shared lock | Own recording association and uniqueness; should not decide service end |
| `includes/class-core.php` | `Core` | Thin façade for assets, thumbnails, links and VOD operations | Keep delegation thin; avoid becoming a general business-rule class |
| `includes/class-view.php` | `View` | Detail links and date formatting | Presentation helpers only |
| `includes/class-utility-admin.php` | `Admin_Util` | Assignment handler and VOD/admin display/download helpers | Review overlaps with dedicated controllers |
| `includes/class-utility-mux.php` | `Utility_Mux` | Legacy credential/connection diagnostic helper | Not the main Mux API gateway |
| `includes/class-utility-debug.php` | `Utility_Debug` | Console logging helper | No business decisions |
| `uninstall.php` | — | Removes plugin transients and saved connection settings | Do not use uninstall for normal upgrades |

### Admin controllers (`includes/admin/`)

| File | Class | Responsibility |
|---|---|---|
| `class-menu.php` | `Menu` | Registers admin menus and admin-post routes |
| `class-dashboard.php` | `Dashboard` | Displays service status and operational dashboard |
| `class-live.php` | `Live` | Live Settings, embed tools, live controls and reconnect settings submissions |
| `class-connection-settings.php` | `Connection_Settings_Page` | Connection setup, save/test forms and notices |
| `class-vod-manager.php` | `Vod_Manager` | Recording list/editor, assignment, download, trim and management handlers |
| `class-all-clients.php` | `All_Clients_Page` | Client list and schedule presentation |
| `class-admin-toolbar.php` | `AdminToolbar` | Shared navigation and Mux control presentation |
| `class-constants.php` | `Constants` | Shared option/nonce names |
| `class-notices.php` | `Notices` | Feedback and redirect helpers |
| `class-live-flip-service.php` | `Live_Flip_Service` | Core replay tracking (described above; not actually admin-only) |

### Public frontend (`includes/front/`)

| File | Class | Responsibility |
|---|---|---|
| `class-gallery-display.php` | `Gallery_Display` | Active shortcode registration, asset loading, gallery/single/live routing and search AJAX |
| `class-gallery-grid.php` | `Gallery_Grid` | Client query, cards, pagination, image framing |
| `class-gallery-single.php` | `Gallery_Single` | Single client and player markup, browser polling and player updates |
| `class-gallery-utils.php` | `Gallery_Utils` | Public visibility and authoritative playback selection for the public UI |
| `class-search-bar.php` | `Search_Bar` | Search form |

### Assets and legacy files

- `assets/kcfh_gallery.css`, `kcfh_gallery.js`, `gallery-grid.css`, `gallery-grid.js`, `gallery.css`, `client-search.css`: public layout/search/player-related assets; check actual enqueue paths before editing or removing any.
- `assets/admin-schedule.css`, `admin-image-tools.js`, `vod-editor.js`: admin scheduling, image framing and video editor interactions.
- `includes/class-shortcode-kcfhgallery.php`: older `Shortcode_KCFHGallery` implementation; loader require/bootstrap are commented out. The active route is `Gallery_Display`.
- `includes/class-admin copy.php`: apparent backup; not loaded by the main loader. Archive only after checking dependencies; not removed in this release.

## 4. Four independent states

| State | Owner | Examples |
|---|---|---|
| Funeral service / channel reservation | `Live_Scheduler` | Prepared, selected/live, released, manually suppressed |
| Mux ingest and recording connection | Mux, queried by `Live_Service` | idle, active, disabled; active may include reconnect waiting |
| Recording session | `Live_Flip_Service` | pending, ready, review; observed asset IDs |
| Viewer playback | `Gallery_Utils` | upcoming, live, processing, ready, unavailable |

These labels describe different systems, not a single enum. An asset becoming ready must never itself end an open service. A selected client does not prove an encoder is transmitting. A live-stream ID is not an asset ID or a playback ID.

```mermaid
flowchart LR
    A[Service selected] --> B[Encoder transmitting]
    B --> C[Encoder disconnected]
    C -->|Reconnect| B
    C -->|Mux window expires| D[Recording part finalised]
    D -->|Service still owns channel| E[Retain client and part ID]
    E -->|Encoder restarts| B
    B -->|Scheduler ends service| F[Release after verified stop]
    E -->|Scheduler ends service| F
    F --> G[Verify recording parts]
    G -->|One ready asset| H[Assign replay]
    G -->|Multiple parts or unresolved issue| I[Review]
```

## 5. Scheduling and service preparation — current

```mermaid
sequenceDiagram
    participant Staff
    participant Client as CPT_Client
    participant Scheduler as Live_Scheduler
    participant Live as Live_Service
    participant Replay as Live_Flip_Service
    participant Mux
    Staff->>Client: Save start/end and client details
    Client->>Scheduler: Validate/reschedule service
    Note over Scheduler: WordPress cron; default preparation 30 min before start
    Scheduler->>Live: refresh_for_client with session tag
    Live->>Mux: Read channel, verify inactive
    Live->>Mux: Apply reconnect preference and tag; verify
    Live->>Mux: Enable if disabled and permitted
    Live-->>Scheduler: Result and previous asset IDs
    Scheduler->>Replay: begin session
    Note over Scheduler: Reserve prepared client
    Staff->>Mux: Start encoder manually
    Scheduler->>Scheduler: Select live client at scheduled start
```

Start/end are stored in UTC, with local-time admin entry. Overlapping scheduled services are rejected; back-to-back bookings are allowed. A reserved or busy channel must not be retagged for a different service. Current timeout-lockout recovery has limitations and is still planned for refinement.

## 6. Encoder interruption and recording assignment — v0.3.23–24

```mermaid
sequenceDiagram
    participant Encoder as OBS/vMix
    participant Mux
    participant Replay as Live_Flip_Service
    participant Scheduler as Live_Scheduler
    participant VOD as VOD_Assignment
    Encoder->>Mux: Start broadcast
    Encoder--xMux: Disconnect
    Note over Mux: Wait configured reconnect window
    Replay->>Mux: Observe assets via Live_Service / Asset_Service
    Replay->>Scheduler: owns_broadcast(client)?
    Scheduler-->>Replay: Yes
    Note over Replay: Store verified parts; no automatic assignment
    Encoder->>Mux: Reconnect (same channel)
    Note over Mux: Same asset if within supported window; otherwise may create new asset
    Scheduler->>Mux: Existing end/timeout shutdown via Live_Service
    Scheduler->>Scheduler: Release ownership after stop criteria
    Replay->>Scheduler: owns_broadcast(client)?
    Scheduler-->>Replay: No
    alt One verified finished recording
        Replay->>VOD: assign_verified under shared lock
        VOD->>Scheduler: Recheck ownership
        VOD->>VOD: Save asset/playback and ready state
    else Multiple verified recordings
        Replay->>Replay: Mark review; retain asset IDs
    end
```

Current replay checks are scheduled via `kcfh_replay_check_session`: initial 30 seconds, then roughly 180-second retries, subject to cron execution. Session tags, stream ID, timestamps, observed asset IDs and pre-existing assets help identify recordings. The assignment guard rechecks ownership under the shared lock. Manual assignments are a distinct path; do not assume every manual action uses the same automatic-session guard. Multiple parts are not merged or published automatically.

## 7. Reconnect configuration — v0.3.24

```mermaid
flowchart TD
    Form[Live Settings form] --> Controller[Live::handle_set_reconnect_window]
    Controller --> Scheduler[Live_Scheduler::configure_reconnect_window]
    Scheduler --> Lock[Acquire shared lock via VOD_Assignment]
    Lock --> Settings[Streaming_Settings::save_reconnect_window]
    Settings --> Busy{Broadcast owner exists?}
    Busy -->|Yes| Deferred[Save preference; defer remote update]
    Busy -->|No| Sync[Live_Service::synchronise_reconnect_window]
    Sync --> Check{Mux inactive and no active asset?}
    Check -->|No| Error[Report busy or error]
    Check -->|Yes| Patch[Apply if needed]
    Patch --> Verify[Read Mux again and verify]
    Verify -->|Confirmed| Success[Report success]
    Verify -->|Not confirmed| Error
```

Desired setting is stored in WordPress; actual setting is reported by Mux. Default 1,800 seconds (30 min), accepted range 0–1,800. Preparation also applies the desired setting and checks the session marker. A failed verification can block preparation. Configuration must not enable a disabled channel by itself. The lock is local to WordPress, not an atomic lock against an external encoder starting between API calls.

## 8. Public playback flow

```mermaid
flowchart TD
    Viewer[Viewer opens WordPress page] --> Display[Gallery_Display]
    Display -->|Gallery| Grid[Gallery_Grid]
    Display -->|Client page or live-only| Single[Gallery_Single]
    Grid --> State[Gallery_Utils]
    Single --> State
    State --> Visible{Published and public client?}
    Visible -->|No| Unavailable[Unavailable]
    Visible -->|Yes| Upcoming{Start still in future?}
    Upcoming -->|Yes| Soon[Upcoming]
    Upcoming -->|No| Live{Selected, before end, not timed out, session not ready?}
    Live -->|Yes| Player[Live playback ID]
    Live -->|No| Pending{Replay pending or review?}
    Pending -->|Pending| Processing[Upcoming or processing]
    Pending -->|Review| Unavailable
    Pending -->|Neither| Ready{Valid replay association?}
    Ready -->|Yes| Replay[Recorded playback ID]
    Ready -->|No| Unavailable
    Single -. polls read-only AJAX .-> State
```

`[KCFHGallery]` and `[KCFHLive]` are active shortcodes; live-only never returns a recorded playback ID. The direct Mux iframe bypasses WordPress service scheduling and visibility. Public playback IDs are not a privacy boundary; signed playback is future work. Current `Gallery_Utils` stops returning live playback at scheduled end even if ingest is still active; the planned overrun policy must change this consistently.

## 9. Storage and ownership

| Data | Location | Primary owner / access |
|---|---|---|
| Client name and publication status | `wp_posts`, type `kcfh_client` | `CPT_Client` |
| DOB/DOD, portrait and visibility | post meta / featured image | Client editor |
| Schedule start/end | `_kcfh_live_start_at`, `_kcfh_live_end_at` | Client editor / scheduler |
| Assigned replay | `_kcfh_asset_id`, `_kcfh_playback_id`, `_kcfh_vod_title`, `_kcfh_external_id` | `VOD_Assignment` |
| Session state, observed recording IDs, earliest recording start | `_kcfh_replay_session` | `Live_Flip_Service`, assignment completion |
| Current live client | `kcfh_live_client_id` | `Live_Scheduler` |
| Prepared client | `kcfh_prepared_live_client_id` | `Live_Scheduler` |
| Live playback ID | `kcfh_live_playback_id` | Settings/admin |
| Timeout and pause/lockout | WordPress options | `Live_Scheduler` |
| Reconnect preference | WordPress option | `Streaming_Settings` |
| Connection settings | `kcfh_streaming_connection_settings`, optional wp-config overrides | `Streaming_Settings` |
| Cached API results and replay scans | WordPress transients | Asset/replay services |
| Video files and actual channel configuration | Mux | Mux API / encoder |

Use the source as authority for exact option names and schemas. Never include real tokens, stream keys or client records in developer archives.

## 10. Current vs planned shutdown policy

**Current v0.3.24:** the scheduler checks scheduled end and performs existing verified ingest shutdown/release; fallback timeout applies to services without an end, measured from earliest verified recording. Default timeout 180 minutes (existing saved values remain in effect). There is no scheduled-end overrun grace setting yet.

**Planned next reliability update (not implemented):**

```mermaid
flowchart TD
    End[Scheduled end reached] --> Connected{Actual encoder transmitting?}
    Connected -->|Confirmed no| Final[Finalise service normally; leave channel enabled]
    Connected -->|Yes| Grace[Allow up to 30 min overrun]
    Connected -->|Unknown| Unknown[Retry and warn; do not assume idle]
    Grace --> Stopped{Encoder stopped before limit?}
    Stopped -->|Yes| Final
    Stopped -->|No at safety deadline| Owner{Same service still owns channel?}
    Owner -->|Yes| Disable[Force-disable and verify stop]
    Owner -->|No| Ignore[Ignore stale shutdown action]
    Disable --> Finish[Release and process replay]
    Final --> Finish
```

Proposed standard settings: preparation 30 min, reconnect 30 min, overrun 30 min, no-end fallback 3 hours. Leave channel enabled after ordinary completion. Distinguish real ingest from Mux reconnect waiting; do not treat `active` alone as proof of transmission. Define explicit policy for unknown connection state at the safety deadline. Protect next-service ownership and manual pause. Back-to-back services need a verified recording boundary: a long Mux reconnect window can merge successive broadcasts unless previous recording completion is handled safely. Do not expose old footage on a new client's page. The proposed flow is not yet an executable specification for those unresolved cases.

## 11. Target architecture — incremental refactoring, not current folders

```mermaid
flowchart TD
    Entry[Bootstrap / hooks] --> Controllers[Admin controllers / public read controllers / cron adapters]
    Controllers --> Lifecycle[Service lifecycle coordinator]
    Controllers --> Settings[Settings service]
    Controllers --> Playback[Public playback query]
    Controllers --> Recording[Recording assignment service]
    Lifecycle --> Policy[Schedule and safety policy]
    Lifecycle --> Session[Recording session tracker]
    Lifecycle --> LiveAPI[Mux live gateway]
    Lifecycle --> StateStore[Service state repository]
    Lifecycle --> Lock[Shared operation lock]
    Session --> AssetAPI[Mux asset gateway]
    Session --> Recording
    Recording --> ClientStore[Client and replay repository]
    Recording --> Lock
    Playback --> StateStore
    Playback --> ClientStore
    LiveAPI --> Transport[Shared Mux HTTP transport]
    AssetAPI --> Transport
    Transport --> Mux[Mux API]
    Settings --> DB[(WordPress DB)]
    StateStore --> DB
    ClientStore --> DB
```

Suggested boundaries (not an instruction to create all these classes immediately):

- Lifecycle coordinator alone transitions service ownership and decides when to issue stop/prepare commands.
- Scheduler/cron adapter triggers operations; timing policy can be extracted when complexity warrants it.
- Recording tracker observes assets and reports completion; assignment service persists verified replay ownership. Neither should end a service as a side effect.
- Shared lock becomes a neutral infrastructure component rather than living inside VOD assignment.
- Mux gateways execute requests; shared HTTP transport can centralise auth/errors. Move the asset passthrough helper out of the live gateway if still required.
- Public query/controller remains read-only; move public AJAX out of replay tracking when safe.
- Repositories centralise writes only where helpful; WordPress APIs remain the persistence mechanism.
- UI consumes domain outcomes and does not implement duplicate rules.

Do not undertake a big-bang rewrite. Retain existing names and hooks until a tested migration is needed. Avoid introducing abstractions merely to increase class count.

## 12. Development guardrails

1. Every new rule has a named owner and a test. No duplicate decisions in admin, cron and public UI.
2. A recording finishing is not permission to close an active service.
3. All destructive or channel-changing actions verify session ownership and use appropriate locking; stale callbacks must be harmless.
4. API failure or unknown state must not be silently interpreted as success.
5. Never change channel configuration while a service is reserved or broadcasting unless explicitly required by a safe lifecycle action.
6. Keep client identity, Mux stream ID, asset ID and playback ID distinct.
7. Preserve existing settings/data and permission checks; use versioned migrations rather than requiring reactivation.
8. Keep public endpoints read-only and credentials server-side. Review least privilege separately.
9. Test one bounded change at a time, with PHP lint, mocked regressions, local WordPress and hosted rehearsal before deployment.
10. Document deviations from this map and update diagrams as actual code changes.

## 13. Current testing and roadmap

- [x] v0.3.23 encoder-restart protection and recording-part tracking implemented.
- [x] v0.3.24 editable reconnect preference, verified Mux synchronisation implemented.
- [x] Josh reports local OBS reconnection worked (16 Dec 2026); previous update reported 33 mocked tests passed.
- [ ] Hosted Avada/vMix reconnection rehearsal; verify same asset ID and correct final replay.
- [ ] Extended interruption and multiple-part review test.
- [ ] Revised automatic shutdown, overrun and next-service preparation; verify consecutive-service recording isolation.
- [ ] Avada responsive player sizing.
- [ ] Automatic versioned upgrade/permission migrations.
- [ ] Full cron/cache/production reliability checks.
- [ ] Stage 4 UI modernisation, visual staff guide, security and product readiness.
- [ ] Future: standalone operation modes, multiple reusable channels per venue/kit, optional read-only encoder monitoring, hosted platform and usage management.

## 14. Review findings and limitations

This document was produced by inspecting the v0.3.24 ZIP, its class/method inventory, loader, core lifecycle, recording and public playback paths. It is an architecture review, not an exhaustive security audit or a new test run. Existing code was not modified. Some UI/helper paths were inventoried rather than fully traced. Notable debt: shared lock inside assignment; cyclic scheduler/replay dependencies; replay tracking under admin; duplicate legacy constants/loader includes; namespace casing and old files; client editor mixing data, UI and scheduling. The admin bootstrap references MP4 AJAX methods not found in the current `Vod_Manager` method inventory; verify whether those routes are used before removing or repairing them. Do not mistake a proposed boundary for an already implemented one.
