# CAI Mahindra UDO UI design guidelines

## Visual direction

Use the supplied CAI Mahindra screenshot as the primary visual reference when available. It was unavailable during the Phase 1 UI review. The fallback reference was the official CAI Mahindra site and Mahindra's published use of red and charcoal in its automotive visual identity. The values below are UDO interface tokens. Use approved CAI Mahindra brand artwork, launcher assets and vehicle photography when provided. Use the project name as text while artwork awaits approval. [CAI Mahindra](https://www.caimahindra.com/) · [Mahindra automotive visual identity](https://www.mahindra.com/news-room/press-release/en/mahindra-unveils-its-all-new-visual-identity-crafted-exclusively-for-the-suv-portfolio) · [Mahindra brand resources](https://www.mahindra.com/newsroom/media-resources)

| Token | Value | Use |
| --- | --- | --- |
| Accent | `#BD1732` | Primary actions, links and selection cues |
| Accent hover | `#A11229` | Interactive emphasis and error text |
| Charcoal | `#222327`, `#202126` | Text and dark navigation or entry panels |
| White and light grey | `#FFFFFF`, `#F5F5F6` | Surfaces and page background |
| Muted and separator | `#5B5E66`, `#DEDFE3` | Secondary text and surface boundaries |
| Positive | `#235D44` on `#EDF7F0` | Confirmed or active status |
| Attention | `#744800` on `#FFF3D9` | Connection or action notices |

Use platform sans serif typography. Start with a clear page title, then section headings, body text and field labels. Use a 4-unit spacing scale, with 12, 16 and 24 units for common gaps. Prefer a single primary action in each form or panel. Use simple icons to reinforce visible labels. Keep motion subtle and respect the reduced-motion preference.

## Reusable components

- **Laravel.** [CSS tokens and component styles](../public/css/app.css), the [Blade layout](../resources/views/layouts/contentNavbarLayout.blade.php), and [Blade UI components](../resources/views/components/ui) provide navigation, buttons, cards, inputs, feedback, badges, empty states and a native dialog. The small [UI script](../public/js/ui.js) provides offline, form-submit and password-visibility feedback. Follow Anhet's Blade layout, card, form, table and alert conventions.
- **Flutter.** [UdoTheme](../mobile/lib/ui/udo_theme.dart) provides component themes for typography, buttons, cards, inputs, tables, dialogs and chips. Use [UdoNotice](../mobile/lib/ui/udo_notice.dart) for actionable notices with screen-reader announcements. Use Flutter's built-in icons and standard controls.
- **Web and mobile coverage.** Apply the same tokens and interaction conventions to admin, salesperson, authentication and all later modules. Public QR and referral forms use the guest layout or its lightweight public variant, a single-column flow and approved purpose and consent copy.

## Interaction and accessibility

- Preserve visible labels, keyboard focus, logical tab order and a skip link on the web. Associate field errors with their controls and give dialogs a heading, safe dismissal and focus restoration. Aim for 44 CSS-pixel web and 48 logical-pixel Android touch targets.
- Design for narrow screens and larger text. Use stacked fields and readable labeled records when tables no longer fit. Maintain table semantics and accessible headings. Keep essential actions reachable by scrolling or keyboard.
- Cover idle, loading, empty, success, error, validation and network-failure states. State what the person can do next. Preserve safe entered values on retry. Pair colour with a label, icon or other cue. Maintain at least 4.5:1 contrast for normal text and 3:1 for active control boundaries or focus cues against adjacent colours.
- Organize required reports and dashboards around real metrics and their filters. Align numeric columns, label units, and provide a readable data view for charts. Keep feature and role authorization independent of presentation.
- Give the QR a dedicated, large dark-on-white scanning surface and preserve its quiet zone. Keep controls and decoration outside the code. Verify actual scans in sunlight and under weak network conditions when the QR workflow is implemented.

## Phase review

Before marking each phase complete, verify phone and desktop layouts as applicable, larger text, keyboard and touch use, and all interaction states. Capture screenshots using synthetic data in a phase-specific folder under `docs/ui-review/`. Check visual consistency, link evidence in the [traceability matrix](REQUIREMENTS_TRACEABILITY_MATRIX.md), and wait for approval before the next phase.

### Phase 1 previews

| Area | Screenshots |
| --- | --- |
| Web sign-in | [Desktop](ui-review/phase-1/web-sign-in-desktop.png) · [Phone](ui-review/phase-1/web-sign-in-mobile.png) · [Validation](ui-review/phase-1/web-sign-in-validation.png) |
| Admin workspace | [Dashboard](ui-review/phase-1/web-admin-dashboard.png) · [Auto stands](ui-review/phase-1/web-auto-stands.png) · [Auto stands on phone](ui-review/phase-1/web-auto-stands-mobile.png) · [Showrooms](ui-review/phase-1/web-showrooms.png) · [Staff users](ui-review/phase-1/web-staff-users.png) |
| Forms and states | [Add/edit auto stand](ui-review/phase-1/web-stand-form.png) · [Edit showroom](ui-review/phase-1/web-showroom-form.png) · [Edit staff user](ui-review/phase-1/web-user-form.png) · [Thresholds](ui-review/phase-1/web-thresholds.png) · [Empty results](ui-review/phase-1/web-stand-empty.png) |
| Android | [Sign-in](ui-review/phase-1/android-sign-in.png) · [Credential error](ui-review/phase-1/android-sign-in-error.png) · [Profile](ui-review/phase-1/android-profile.png) *(stale/black captures from headless emulator; re-capture required)* |

The original Phase 1 UI had cool blue accents, a generic Flutter theme, table layouts that depended on horizontal scrolling, and inconsistent submission and validation feedback. The updated screens use the shared palette, compact staff navigation, stacked mobile records, field-linked errors, explicit status feedback, `Asia/Kolkata` record metadata, optional coordinate/hours fields, and the approval notice for unapproved warm stand classification. Public forms, QR scanning and reporting screens are reviewed when their assigned phases are authorized.

Phase 1 verification covered desktop Chrome (1366px) and 390px phone layouts across all current web screens (`web-user-form.png`, `web-showroom-form.png`, and `web-stand-form.png` captured before the final `.field { align-content: start; }` CSS alignment line), plus sign-in at 320px in the initial review. Flutter analysis, five widget tests (including 10-digit Indian mobile normalization), and debug APK build passed. On the Android emulator (`emulator-5554`), live UI hierarchy verified invalid-credential error notice (`Check the mobile number and password.`) against the testing API, while live profile/sign-out verification and valid non-black Android PNG re-captures remain pending after `BypassSandbox` command cancellations. Physical-device and formal screen-reader review also remain pending.
