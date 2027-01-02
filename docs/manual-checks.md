# Manual checks

What CI cannot check, to be gone through on a real machine once the
platform's work is done. CI's runners have no GPU, no sound device, no
one to press a key or look at a window: a test there proves a path runs,
not that a person sees or hears the right thing. Each check says how to
run it and what should happen; tick it once it does, or note what did
instead.

## Android Secrets

Use synthetic values only. Keep the same package, app name, UserData location
and signing identity through the upgrade. Do not log credentials or keys.

- [ ] On a stock Android device, save a binary value, an empty value in a second service and enough small entries to exceed 64 KiB with the previous app. Upgrade without clearing app data. Verify every value on first access and confirm the old key and ciphertext are removed only after a successful migration.
- [ ] Replace and delete entries, close the process and reopen. Confirm the replacement survives, the other service is intact, the deleted entry throws `SecretNotFound` and deleting it again succeeds.
- [ ] Repeat with standard Android Keystore and on StrongBox hardware. Verify the key is non-exportable and check its actual security level. A provider failure must not create a file key or replace an unreadable store.
- [ ] Confirm a clean install on another device asks for a new login. Older backups may still contain the legacy store; do not treat this migration as revoking issued tokens.

## Toolbar overflow (P0-11c.2)

- [x] Check [Apple's toolbar guidance](https://developer.apple.com/design/human-interface-guidelines/toolbars) and `View.toolbar(content:)` in both 27.3 SDKs. Independent SwiftUI: the Mac window showed 11, 4, 0, then 11 of the original items at 1040, 470, 320, then 1040 pt. On iPhone 17 (27.2) the first five remained visible alongside More, including a disabled Edit item. The overflow contained Link, Photos, Profile, Mark, Sort and Save for another day. On iPad Pro 11-inch M5 (27.2) the original actions fit in portrait. Repeat at accessibility XXXL. These are not universal item limits.
- [x] `php tests/run.php toolbar_overflow toggle menu mobile declarative access` covers first layout, resizing, focus traversal, pointer cancellation, activated accessibility targets, disabled and destructive actions, missing-symbol titles, groups, submenus, checked state, long menus and stale replies. GTK uses a separate Xvfb display to exercise dismissal, owner hide and Fiber resumption.
- [x] `bin/myphp screenshot -size 300x420 tests/fixtures/toolbar-overflow`, repeat at 470 and 1040 on Mac and Linux. Check the tree and the screenshot. The MyPHP content bar shows 5, 10, then 11 direct actions, with More only at the first two sizes. AppKit's window chrome allocates space differently. On an isolated GTK display, Tab → End → Down opens the native popup, Escape cancels, clicking More then End → Enter saves. Verify a timer can run during the grab.
- [x] For the same fixture on iPhone and iPad, save, choose Sort → By name, toggle Mark, rotate and return. Extend toolbar, open More, scroll as needed and select Action 20. Check the resulting “Selected 20 marked” label. At accessibility XXXL check button bounds, not just the enlarged page text.
- [ ] Installed Android phone/tablet, physical iPad keyboard and pointer, screen readers, actual window managers and Windows interactive D3D, keyboard and mixed DPI. Windows service-session tests do not qualify an interactive popup.

## Toolbar symbols (P0-11)

- [x] Compare [Apple's right-to-left guidance](https://developer.apple.com/design/human-interface-guidelines/right-to-left), the [freedesktop icon names](https://specifications.freedesktop.org/icon-naming/latest/), [Fluent glyphs](https://learn.microsoft.com/en-us/windows/apps/design/style/segoe-fluent-icons-font) and [Material Symbols](https://fonts.google.com/icons). An independent SwiftUI `ImageRenderer` probe on macOS 27.3, iPhone 17 and iPad Pro 11-inch M5 simulators (27.2) rendered 15 names in both directions. Only the logical navigation chevrons, not physical arrows or physical chevrons, should mirror among those navigation controls. Compare by name: an RTL stack also reverses the order.
- [x] `php tests/run.php android_symbols windows_symbols declarative modifiers hit`. Use a 260 pt sidebar with Earlier (`arrow.left`), Later (`arrow.right`) and Add (`plus`). Verify accessible titles without title text, 34 ± 1 pt pitch, and separate logical chevrons in adjacent LTR and RTL stacks. MyPHP captures: Mac Metal, GTK 3 under Xvfb, iPhone and iPad simulators. Windows 11 DirectWrite, Adwaita and Material pixel probes are not installed device tests.
- [ ] Check RTL at the OS level, Windows at multiple DPI scales, Android phone and tablet touch targets, accessibility announcements, keyboard focus and overflow with a long localized fallback title.

## Document sheets (P0-11)

Use the [Sheets HIG](https://developer.apple.com/design/human-interface-guidelines/sheets) with the macOS 27 desktop and iOS 27 mobile references. Compare the [Boolean sheet](https://developer.apple.com/documentation/swiftui/view/sheet(ispresented:ondismiss:content:)) independently on iPhone and iPad. The 27.3 SDKs both expose `onDismiss` between the binding and content; MyPHP's existing two-argument API does not add that overload.

- [x] macOS 27.3, locked session: independent SwiftUI `NSHostingController` with a 720×480 owner and padded stack. Switching the frame from 320×180 to 420×180 kept the same center; without a frame, the two-button stack was 170×92. `cancelOperation:` dismissed when enabled but not when locked. A button with `.keyboardShortcut(.cancelAction)` still ran while locked. A posted Escape alone did not establish foreground routing. Separate AppKit probe: a titled `NSWindow` gained the document-modal flag on `beginSheet`, and `setContentSize:` kept its center.
- [x] Run `php tests/run.php view_sheet alert_sheet` and `bin/myphp run -d macos tests/fixtures/sheets-macos <existing-output-directory>`; require `[sheets][I] PASS`. Check both Metal PNGs, AppKit attachment before any forced child capture, same-window refresh, independent sheets on two owners, alert inside the sheet, native end, text field focus, Escape and explicit shortcut, Return once, reset, unmount, hide, owner close and pending cancellation. The separate text-field stack measured 280×93; it is not the SwiftUI two-button sample.
- [ ] On an unlocked Mac compare composited frames including system dimming, shadow and animation, dark/light appearances, parent click, actual key transfer, physical Escape and Return, IME, Full Keyboard Access, VoiceOver, multiple displays and restored focus. Metal PNGs show only the child content; native key injection does not verify foreground routing.
- [x] Independent SwiftUI references with the 27.3 SDK on iPhone 17 and iPad Pro 11-inch (M5), both 26.0 and 27.2 simulators. Compare `GeometryReader` and accessibility **container** frames separately. In 27.2 iPhone portrait, the system transforms the medium sheet to a 386×451 pt frame; the untransformed Metal layout size is not a screen measurement. In compact height `medium()` is inactive. Default iPad form content was 580×660 on 27.2 and 580×650 on 26.0. The medium/large pair on iPad changed from a centered 580×364 on 26.0 to near-bottom 580×648 in portrait and 580×413 in landscape on 27.2. Do not hard-code these samples.
- [x] Run `bin/myphp run -d <simulator-id> tests/fixtures/sheets-ios` on each configuration. XCUITest passed on all four simulators. For each, the screen-space container rectangles matched the SwiftUI reference for Default, Steps, landscape Steps, Locked before and after a drag, and Custom (24 comparisons; not pixel equality). **Default** → edit Title → **Check** → **Accept** → **Done**: see the typed value, Confirmed 1 and Closed 1. **Steps** → rotate both ways → drag down (Closed 2). **Locked** → same drag (stays open), then **Done** (3). **Custom** → verify the short stop and native grabber → **Done** (4). **Withdraw** closes after 5 seconds (5). Open and close **Default** once more (6). Verify that the keyboard moves or insets the sheet without double reservation. A MyPHP field is an accessibility element inside the Metal text-input view, not a `UITextField`.
- [ ] Verify hardware, VoiceOver, iPad pointer and keyboard, floating keyboard, split and freely resized windows, multi-scene disconnection, detent changes during scrolling, interrupted transitions and older supported systems. Nested `sheet` modifiers inside a sheet still render in-view; a nested alert uses the sheet's controller.

- [x] Linux: compare [GTK modality](https://docs.gtk.org/gtk3/method.Window.set_modal.html) and [window groups](https://docs.gtk.org/gtk3/class.WindowGroup.html) in an independent GTK 3.24.38 GL-area probe. On X11/Xvfb run `php tests/run.php desktop_sheet linux_alert linux_access` and `bin/myphp run -d linux tests/fixtures/sheets-desktop <existing-output-directory>`. Check the transient owner, grab isolation, two simultaneous document tasks, independent editing, nested alert, same-window resize 320→420→280 by 180, locked close and Escape, explicit submission, withdrawal, unmount, hide, destruction and weak references after collection. Seven children released; light 1× and dark 2× GL captures. Separate XTest run on an isolated display sent a typed character, Save click, locked/unlocked Escape and Return; center remained (300,250) for all three sizes. XTest explicitly set focus; this does not prove automatic activation by a window manager.
- [x] Windows 11: compare [owned windows](https://learn.microsoft.com/en-us/windows/win32/winmsg/window-features#owned-windows) and [EnableWindow](https://learn.microsoft.com/en-us/windows/win32/api/winuser/nf-winuser-enablewindow) with an independent User32 probe. `php tests/run.php desktop_sheet windows_alert view_sheet` exercises actual HWNDs without D3D. Check the three client sizes, a disabled owner, another enabled document, refusal of a second disable, activation, restored EDIT focus, non-activating background withdrawal and release of a handled destroy route. These are thread-local checks in a service session.
- [ ] Run `tests/fixtures/sheets-desktop` with `myphp run` on logged-in Windows 10 and 11 desktops. The service session failed creating the owner's swap chain (`0x887A0022`), before any D3D sheet appeared. Check DPI changes, task switching, system close and restored foreground focus. On real X11 and Wayland desktops check decorated frames, compositor placement and focus restoration. On both platforms exercise keyboard, pointer, IME, high contrast, nested alerts and screen readers (Narrator, Orca). Capturing a GL client is not a screenshot of the compositor's decorations.

## Adaptive modal presentations (P0-11)

Compare Apple's [modality](https://developer.apple.com/design/human-interface-guidelines/modality) and [popovers](https://developer.apple.com/design/human-interface-guidelines/popovers) guidance with the SDKs and the actual target. Do not use desktop full-screen window mode as the reference for a mobile task.

- [x] SwiftUI 27.3 SDK: `fullScreenCover(isPresented:onDismiss:content:)` from iOS 14, unavailable on macOS; `popover(isPresented:attachmentAnchor:arrowEdge:content:)` defaults to the source bounds and an optional edge. MyPHP keeps its existing Boolean APIs, not all overloads.
- [x] Independent SwiftUI and `tests/fixtures/modals-mobile` under XCUITest on iPhone 17 and iPad Pro 11-inch (M5), 26.0 and 27.2. Open Details, resize 280→344, rotate, return to portrait, dismiss (outside on iPad). Open Cover, drag down, remain presented, rotate both ways, Done, check Closed 1, reopen Details, Dismiss. Sheet → Lock → Unlock → Done must still work. Twenty container **sizes** matched, not origins, text placement or pixels. Both iPhone versions adapted to 402×812 in portrait, 874×402 in landscape. iPad popover including arrow: 280×193 then 344×193, also after rotation. Covers: 402×874 and 834×1210 in portrait, dimensions swapped in landscape. Separate iPadOS 27.2 `.top` probe: the arrow was at the top of the panel, below the source.
- [x] Independent macOS SwiftUI popover: a 640×480 document with a 280×180 then 344×180 task produced 306×206 and 370×206 transient windows, no attached sheet. Run `bin/myphp run -d macos tests/fixtures/popovers-desktop` or `-d linux` and require `[popover][I] PASS`. Check initial true, same child resize, unmount, reopening, Escape, hiding, in-window cover and teardown. Locked Mac used `MYPHP_TIMED_CAPTURE=1` to advance offscreen frames, not proof of foreground events. GTK ran under Xvfb; `desktop_sheet` includes it.
- [x] Android: independent framework dialog and actual `PhoneModal` under Android Studio Layoutlib with API 36 resources, explicit synthetic window metrics and zero system insets. Sizes 360×800, 412×915, 844×390, 540×860, 700×1024, 1024×768. Check medium availability, large, fraction, custom and duplicate heights, synthetic vertical gestures, Back forwarding, lock, withdrawal, cancellation, default placement, edge flip, live narrow resize and full-screen layout parameters. Compiled `PhoneModal` against SDK 31/33/34/35/36/37.0. Checked the arm64 APK, launcher's symbols and embedded PHP. These are not installed app tests.
- [x] `php tests/run.php android_sheet mobile_modal refresh scroll`. In the six Layoutlib sizes above, compare system resolver drawer pre-scroll and downward remainder separately from MyPHP. Check direct motion, release projection, intermediate animation samples, interruption, three detents, disabled animator scale, lock, rotation-sized resize and withdrawal. A separate probe connected the PHP `Window::onTouch` path and Layoutlib `PhoneModal.drag` through pipes instead of JNI at 360×800, 700×1024 and 1024×768. The surface, system touch delivery, GPU timing and compositor were not simulated by this bridge.
- [ ] On a phone and tablet, open **Sheet → Rows** in `tests/fixtures/modals-mobile`. Start on row 1, drag upward through the large stop and continue scrolling. Reverse without lifting: scroll to row 1 before the sheet moves. Pull from the bottom of the viewport and check it keeps moving after resizing past the original touch. Flick back up, interrupt a snap, try a second finger, and check that Lock allows resizing but prevents dragging past the lowest stop. Repeat with animator duration scale off. Look for blank buffers, stretching and dropped frames; compare 60 and 120 Hz only on hardware.
- [x] API 35 emulator with a software keyboard (`settings put secure show_ime_with_hard_keyboard 1`), `tests/fixtures/modals-mobile`: **Sheet** opens no keyboard; **Title** opens it, the sheet moves above it and takes the text; a tap beside the field puts it away, and so does Back, the sheet staying; **Done** closes both.
- [x] A phone with Android 17: a sheet whose field does not ask for the focus opens no keyboard, one with `->defaultFocus()` does, in a sheet and in a cover, as does one focused half a second later; typing, a tap beside the field and Back as above.
- [ ] The same on a tablet, and with a floating keyboard.
- [x] API 35 emulator and a phone with Android 17, in the system's light and night modes: an app with a fixed light theme and one that follows the system show alerts, choices and sheets in the app's appearance, the bars' icons readable, sheets with round corners and no line at the right edge.
- [ ] The same on a tablet with a centered page, a popover and a full-screen cover.
- [ ] Stock Android phone and tablet: use `tests/fixtures/modals-mobile`. Verify the first and subsequent EGL buffers, focus, IME overlap, anchor movement, cancellation over a WebView, hardware Escape, nested Check alert, locked and unlocked drag and Back, rotation, narrow split, background/foreground and Activity replacement. Check TalkBack focus and listener release. Confirm that a delayed answer or tap cannot hit a replacement and the original renderer resumes after closure.
- [ ] Check VoiceOver, multitasking, hardware keyboard, iPad pointer, safe areas and multiple scenes on Apple hardware. Run both desktop fixtures on a logged-in Windows desktop and real X11/Wayland desktops, including DPI changes, assistive technology, outside clicks and automatic focus return.

## Alerts and confirmations (P0-11)

The system references below are independent of `desktopConfirmation`. SDK 27.3 SwiftUI interfaces on macOS and iOS: `alert(_:isPresented:actions:message:)` and `confirmationDialog(_:isPresented:titleVisibility:actions:message:)` (macOS 12 / iOS 15; title visibility defaults to automatic). MyPHP's existing subset uses a `bool` reference, button array and message string, not a public title-visibility modifier. See Apple's [alerts](https://developer.apple.com/design/human-interface-guidelines/alerts), [action sheets](https://developer.apple.com/design/human-interface-guidelines/action-sheets) and [UIKit presentation rules](https://developer.apple.com/documentation/uikit/getting-the-user-s-attention-with-alerts-and-action-sheets).

**Mac — system and implementation.** On macOS 27.3, compare a SwiftUI button presenting each modifier in a normal titled window, with Archive or destructive Remove, and a cancel-role Keep. Inspect `attachedSheet`, `sheetParent`, `buttons` and key equivalents. Both use an alert panel. With Remove first, neither Cancel nor Remove gets Return. With Archive alone plus Keep, Return chooses Archive. With two non-cancel confirmation choices neither gets an implicit Return shortcut. Adding a destructive alert action without a cancel produced Cancel. `NSAlert.h` assigns responses by addition order, `NSButton.h` exposes `hasDestructiveAction` from macOS 11, and `NSWindow.h` distinguishes attached and queued sheets.

- [x] Run `php tests/run.php alert_sheet dialog feedback` and `bin/myphp run -d macos tests/fixtures/dialogs-macos <existing-output-directory>`. Wait for `[dialogs]` PASS. This posts AppKit key events, uses `performClick:` for explicit destructive selection, checks native cell AX roles and labels, field focus and the parent's first responder, repeated frames, two independent parents, withdrawal and close. Inspect the sheet PNGs, not a parent Metal capture. The locked session only allowed `cacheDisplayInRect:`; the Archive alert and both destructive sheet samples matched their SwiftUI view rasters byte-for-byte, including the incomplete transparency/backdrop. This is not a composed desktop screenshot.
- [ ] On an unlocked Mac check actual key-window transfer, real mouse and keyboard, full keyboard access, VoiceOver reading order, focus on return, both appearances, queued sheets, secondary displays, older OS releases and panel/flyout contexts.

**SwiftUI system reference — independent of MyPHP.** Run a SwiftUI `Button("Choose")` with destructive Remove, Archive, cancel-role Keep and a message, then a separate alert with Remove and Keep. Count Keep invocations. Use XCUITest to tap Choose, inspect the hierarchy and screenshot, tap outside, then tap the alert's Keep. Counts were 0 → 1 → 2. Automatic title visibility showed only the message above the confirmation choices. `UIAlertControllerStyleActionSheet` needs a real source (`sourceItem` from iOS 16, or `sourceView` and `sourceRect` in view coordinates); popover cancellation is not an additional visible button.

**MyPHP UIKit check.** Use `bin/myphp run -d <simulator-id> tests/fixtures/dialogs-ios` separately on a phone and tablet. Check that Choose presents one action sheet pointing to the button, with Remove and Archive. Tap outside → `Cancelled`, 1. Reopen and tap Remove → `Removed`, 2. Show alert → Keep → `Kept`, 3. Choose → Archive → the next alert → Remove → `Deleted`, 5. Withdraw shows Undo briefly; wait for `Withdrawn`, still 5. Reopen and rotate with the sheet visible: check that the anchor moves, dismiss outside and expect `Cancelled`, 6. `Binding still true` is always a failure. An XCUITest query for Undo must inspect it immediately after the tap, not start a delayed wait close to its 1.5 s withdrawal deadline.

- [x] The MyPHP interaction sequence passed on both simulator families on 26.0 and 27.2. On 26.0 rotation moved the iPhone popover to the right of Choose (x=487 pt) and the iPad popover above Choose (bottom y≈381 pt); outside cancellation incremented once. Use a full-screen capture for rotation; the app-only XCUITest screenshot cropped to the portrait bounds.
- [ ] Repeat on hardware and in resized scenes with hardware keyboard and VoiceOver. Confirm focus restoration in a field, lifecycle interruption, busy presenters and safe defaults explicitly. Simulator results do not qualify these cases.

**Windows.** `php -d ffi.enable=1 tests/run.php windows_alert windows_dialogs alert_sheet` uses real USER32 dialogs and the existing queue. The modifier fixture drives the presenter from `Headless` with native owner HWNDs, not a Direct3D surface.

- [x] Windows 11 Pro build 26300, noninteractive session: safe initial focus and default, posted Enter/Esc/Tab, `BM_CLICK`, `SC_CLOSE`, `WM_CLOSE`, implicit OK and Cancel, explicit safe shortcut, scrolling details, deferred response, duplicate suppression, binding reset before callback, unmount, timer progress, focus restoration, independent owners and closing with an answer queued.
- [ ] On a logged-in Windows desktop run `php -d ffi.enable=1 tests/testdata/windows_alert_app.php --surface` and require `[dialogs][I] PASS`. An SSH service desktop cannot create the swap chain here. Verify physical keys including Alt+F4 and mouse, restoration to the editing field, opening inactive, hiding and reopening, panels and flyouts. Move between monitors with different scaling and check long localized labels, contrast themes and Narrator. `WM_PRINT` samples are not desktop captures.

**Linux GTK 3.** Use `php tests/run.php linux_alert linux_access alert_sheet dialog feedback run_loop` and `bin/myphp run -d linux tests/fixtures/dialogs-linux <existing-capture-directory>`. Look for `[dialogs][I] PASS`. The fixture deliberately tests a blocked owner; one warning about an existing GTK grab is expected. Capture the separate dialog window, not the parent's GL framebuffer.

- [x] Debian 12 arm64, PHP 8.4.28, GTK 3.24.38, X11/Xvfb and software GL: independent top-levels, existing group and blocked owner, default and cancel action, ATK button name and role, explicit shortcut, timer progress, duplicate response, binding reset, unmount, hide/show, widget destruction and queued response on parent close. Default Archive and Remove PNGs matched the independent GTK probe byte for byte. Dark Adwaita and `GDK_SCALE=2` also passed. In an isolated Xvfb, XTest Return with Keep focused canceled, Tab reached Remove, Escape canceled even there, Return activated Archive, and a pointer click activated Remove.
- [ ] Repeat in logged-in X11 and Wayland sessions. Test focus and input-method restoration, dismissing via the window manager, transient stacking across workspaces, moving between displays, long translations, RTL and Orca reading order. Xvfb without a window manager only proves GTK and framework focus state, not foreground activation.

**Android.** Use `bin/myphp build -platform android/arm64 tests/fixtures/dialogs-android` for the DialogAudit fixture. The Java controller ships in the APK, not the PHP Runtime.

- [x] Host: `php tests/run.php android_alert alert_sheet phone_launcher android_webview`. API 36 Android Studio Layoutlib rendered `PhoneAlert` from PHP fixture payloads with normal UI mode at 360×640 and 412×915 (portrait phone) and 1024×768 (landscape tablet), mdpi. At each size the two-button alert PNG matched an independent Builder reference. A separate `setMessage` + `setItems` probe hid the list. With the header, all four choices and Keep remained available. Layoutlib dispatched explicit button, list, Back-method, cancellation and dismissal callbacks, not gestures or an Activity lifecycle.
- [ ] Phone and large window, separately: **Choose** → Back (`Cancelled`, 1); **Show alert** → Keep (`Cancelled`, 2); **More actions** → tap the message (no action), then Share (`Shared`, 3). **Choose** → Archive → Remove (`Removed`, 5). **Withdraw** closes after 1.5 s (`Withdrawn`, still 5). `Binding still true` is always a failure.
- [ ] Repeat with outside taps, predictive Back, keyboard and TalkBack. Rotate, resize in split screen and switch apps with the list up. Verify a surviving binding restores once, no old controller answers and the field underneath does not reopen the keyboard while the dialog owns focus. Test Activity recreation separately from process death. Check API 31 and current stock Android.

| Host and input | Observed / existing path | Still to verify or adapt |
|---|---|---|
| iPhone 17, iOS 26.0 and 27.2 simulators, portrait, taps | SwiftUI sheet inside a 240 pt wide popover ending at the trigger's top (y=441 pt); no Keep row. Alert showed both buttons. | MyPHP UIKit popover ended at Choose y≈405 pt. Check narrow split contexts where applicable, hardware keyboard, focus, VoiceOver and older supported systems. |
| iPad Pro 11-inch M5, iPadOS 26.0 and 27.2 simulators, portrait, taps | Popover width 288 pt, bottom at trigger y=598.5 / 601 pt respectively; same outside cancellation. Alert showed both buttons. | MyPHP UIKit popover ended at Choose y≈569 / 565 pt. Test resized windows, scrolling sources, independent scenes, pointer, keyboard, VoiceOver and hardware. `Platform/iOS/Dialogs` still serves a separate message API. |
| Windows desktop, keyboard/mouse | [Owned Win32 dialogs](architecture.md#owner-modal-win32-dialogs-p0-11) in regular content windows; panels and flyouts stay in-view. [TaskDialogIndirect](https://learn.microsoft.com/windows/win32/api/commctrl/nf-commctrl-taskdialogindirect) remains separate. | Check [safe action and dismissal](https://learn.microsoft.com/windows/apps/design/controls/dialogs-and-flyouts/dialogs), owner activation, Alt+F4, Esc, Narrator and high contrast on Windows 10/11. |
| Linux GTK 3, keyboard/mouse | Regular content windows use [asynchronous GTK dialogs](architecture.md#gtk-3-owner-dialogs-p0-11); panels and flyouts remain in-view. | Verify [response/delete](https://docs.gtk.org/gtk3/class.Dialog.html), [safe defaults](https://developer.gnome.org/hig/patterns/feedback/dialogs.html), focus and Orca on actual window managers. |
| Android phones and large windows, touch/Back | [Activity AlertDialog](architecture.md#android-activity-dialogs-p0-11), native buttons or list. Template min SDK 31, target 36. The separate `showAlertDialog` message path is unchanged. | Check [dialog lifecycle](https://developer.android.com/develop/ui/views/components/dialogs), more than three choices, cancel vs dismiss, Back/outside taps, activity recreation, resizing, keyboard and TalkBack. |

These are examples of contexts, not a device allowlist. Future hosts need their own reference, e.g. remote focus and Back on tvOS, spatial anchoring, gaze and gestures on visionOS. SDK declarations are not runtime support.

## Compile iOS AppIcon catalogs (IOS-ICON-01)

Run `php tests/run.php ios_infoplist` with Xcode. Verify iPhone, iPad and universal metadata and collision refusal. Build a simulator target with a native AppIcon, verify the signature and check the Home Screen icon opens the correct app. Inspect both the device and simulator catalog before distribution.

## Explicit WebKit system location on iOS 26 (IOS-WK-93)

Run `scripts/check-ios-webkit.sh <UDID> --ios26` and the normal 27+ suite. Check absent key, numeric 1, Boolean true and purpose conflict with no grant changes. Use `MYPHP_TEST_WEBKIT_SYSTEM_LOCATION=1` only with a native SDK Embed fixture to model the browser bundle; without it, 26 stays scriptless. Verify real document handlers, no bridge, blocked media on 26 and 27 native location denial. A 26 request may stay pending; check authorized test devices for system behavior without recording coordinates or accepting a prompt.

## Report stalled non-Range progress from verified staged bytes (IOS-WK-92)

With the loopback WKDownload suite, check that an artificially capped 249856-byte report still yields 262144 bytes on the continued-task progress object with zero foreground bytes while away. A separate non-resumable foreground transfer must also reach 262144 and refuse pause. Check cancellation, stale grants, exact Range checkpoints, byte counts and cleanup. Real OS grants and suspension require a device.

## Exercise the real WebKit download inactivity interval (IOS-WK-91)

Run `MYPHP_TEST_DOWNLOAD_DEADLINE=1 bash scripts/check-ios-webkit.sh <iPad-simulator-UDID>` (append `--ios26` on 26.0). Expect `limit 30 s` for the silent headers and stalled body, followed by the 256 MiB and Range cases. Repeat without the variable and expect `limit 1 s` for the same two cases. Use only the loopback test harness; these are not Files or background-suspension tests.

## Enable longer simulator WebKit fixtures explicitly (IOS-WK-90)

Use an explicit simulator UDID with `scripts/check-ios-webkit.sh`. Run a short Embed fixture normally and check the 15-second watchdog, then an idle-tick or capacity fixture with `SIMCTL_CHILD_MYPHP_TEST_LONG_WEBKIT=1` and check the 110-second watchdog. Require final release of native objects on both paths. This setting does not modify download deadlines or production timers.

## Discard unread WebKit messages when a page is destroyed (IOS-WK-89)

Use the signed simulator preview with repeated creation, dismissal and wake. On the Embed host require the mixed queue check, normal teardown and an immediate stop with newly queued page operations. Check late callbacks, survivor order and process recovery separately.

## Release stalled WebKit transfers (IOS-WK-88)

Run the WebKit loopback suite on both iPad versions. Only two blocked fixtures shorten the app deadline to one second; the transport limit stays unchanged. Verify header silence, a stopped partial response, no receipt or leftover reservation, paused and resumed segments, and Files cancellation. Validate on a real intermittent network separately.

## Measure the staged Range prefix (IOS-WK-87)

Run scripts/check-ios-webkit.sh on 26.0 (--ios26) and 27.2. The Range success case caps reported progress below the staged prefix. Check the two offsets, final bytes, stale tokens, cancellation, quota, ENOSPC and restart. Recheck on a device with an intermittent connection.

## Read the current HTTPS certificate chain (IOS-WK-86)

Run check-ios-webkit.sh with --example-https using the matching SDK mode. Inspect subject, length, date order; verify no metadata before commit or on unsupported engines.

## In-process iPad object drops (IOS-WK-85)

In two iPad windows, long-press an object-only source, release on the matching target and verify object identity; drag outside or close the source and expect nothing. Check text/URL drops and short local reorders separately.

## Remember the first scroll before a host URL load (IOS-WK-84)

Scroll the first site, type a second origin, go Back and compare the same marker. Test both scriptless and standard restoration and retain the manual opt-out and navigation veto checks.

## Move an isolated iPad page to a new scene (IOS-WK-83)

Move a settled isolated page to a fresh scene, then traverse Back, follow a link and close the destination; keep the other page. Verify refusal during downloads and capture on hardware.

## Opt-in iPad window connections (IOS-WK-82)

With a floating regular window, request another, load a distinct site, enter private mode only there, close via UIKit and edit the original. Verify native input, URL, stale connection and WebKit ownership separately. Test suspension and external displays on hardware.

## Modal accessibility isolation (IOS-WK-81)

Check that the underlying web document is absent from the active sheet hierarchy, then readable after dismissal. Verify two-finger escape and spoken focus separately.

## Copy drops on iPad (IOS-WK-80)

Drag a single link and selected text to a matching field. Reject a disabled region, backgrounded transfer and oversized text. Test real external providers separately.

## Indirect input over native controls (IOS-WK-79)

Hover and click in the toolbar, scroll the middle of a long sheet and confirm no selection. Reorder a row by touch. Exercise a physical wheel and two-finger momentum separately.

## More UIKit command shortcuts (IOS-WK-78)

Check Command-1/9, Shift-Command-T/N and typing after field focus. Try a physical keyboard in non-US layouts separately.

## Visible page thumbnails (IOS-WK-77)

Test a visible secure example.com page and a stale address. Switch back from another tab and close it. Check both 26 and 27.2. Verify background refusal on device.

## Isolated page reading text (IOS-WK-76)

Open Reading on an article, zoom and close, check an empty or changed document cannot reveal previous text. Verify both 26 scriptless and 27 standard.

## WebKit print panel (IOS-WK-75)

Request print on an active page and cancel; verify stale and hidden pages cannot present. Never send a printer job in a smoke test.

## Current inline PDF export (IOS-WK-74)

On iPad open a small HTTPS PDF and explicitly save it. Cancel Files and confirm the document stays open. Reject a different target and non-PDF responses.

## System share sheet (IOS-WK-73)

Open Share on iPad, inspect the activity sheet and dismiss outside it without choosing a destination. Check a second modal is refused.

## UIKit memory warning (IOS-WK-72)

Register an App memory listener, simulate a warning on the simulator, verify a Warning callback and release of disposable views. Remove it and repeat. Device jetsam and timing remain separate checks.

## Android start-up

- [x] Android phone with Android 17, an app and its real server, the release before and this one installed in turns: cold starts (`am start -S -W`), flicks right after the start and later ones, also after a pause of 75 seconds.
- [x] API 35 emulator. First start after an install and after an update (`adb install -r`): the app shows what the new package has, and the next start is fast.
- [x] API 35 emulator. A start killed before its first frame: the next one says so in the log, compiles again and shows its first frame. Kept files cut short, emptied or changed are made again.
- [x] API 35 emulator, `MYPHP_ANDROID_JIT=0`: starts, and the second start is faster than the first.
- [ ] Older and slower phones.

## Host lookup on phones

- [x] API 35 emulator: HTTP, WebSocket and MySQL to a host by its name and to one that does not exist. With DNS cut off, a request over a connection that is still open succeeds.
- [x] API 35 emulator with the answers of DNS dropped: a request to a new host fails after its timeout, and the UI goes on meanwhile.
- [x] iPhone simulator: HTTP to a host by its name and to one that does not exist.
- [ ] iPhone, on a weak mobile network and while Wi-Fi changes to it.

## Remote images kept between runs

- [x] API 35 emulator with a server 1.2 s late: after the first run, cold starts show the avatar in the app's first frame, without its placeholder (screen recording). A picture that changed at its address shows the kept one, then the new one. In airplane mode the kept one shows.
- [x] Android phone with Android 17, an app and its real server: cold starts as above. A list of 120 remote images scrolls as in the release before when both have the images at once.
- [ ] The same on an iPhone, also after a memory warning.

## Study pages and screenshots

- [ ] Capture long `ScrollView` / `LazyVStack` question pages with vertical plain inputs and `onBack`, with and without `--no-jit`; record PHP build, first blocked stack and page if the JIT stall returns. Compare `--delay 0.5` on continuous animation with a regular idle capture.
- [ ] Interrupt image loading, retry manually, reconnect and remount. Replace a failed URL while another window is loading it. Check bottom-bar clearance, all sheet corners, field padding, gradients and switch alignment on a phone and tablet.
- [ ] On Android confirm pre-ready desktop detection, tablet classification at ready, and a single warning for an unknown system symbol. Verify a conflicting project path stops packaging and live sync without replacing framework PHP.

## Background execution (P0-03)

- [ ] On a stock iPhone or iPad use the [scheduler setup](ios.md#system-scheduled-work) with distinct `fetch` and `processing` identifiers. Submit while active. Confirm acceptance and replacement, cancel one pending request, then submit again. Compare power/network constraints. Record device, OS, settings and actual delivery; no fixed interval or guaranteed wake. Simulator error 1 is not delivery evidence.
- [ ] Verify system delivery after OS reclamation (not a user force-quit), while the process remains alive, and while opening the app during a job. Confirm the handler reads its checkpoint without a window, exactly one completion per delivery, no late write on expiry, and a single UI initialization on scene connection. Separately test denied refresh and user force-quit; recover saved progress on the next manual launch.

- [ ] Begin two named tasks while active. End one before leaving the app, twice. From resign-active, save a checkpoint in a short Fiber and end its own request in `finally`. On iOS leave the other task outstanding until UIKit expires it. Check a single main-thread handler, no late completion of cancelled work, no leaked assertion or termination warning. Do not assume a fixed duration.
- [ ] Android: compare a transient pause, PiP, Home and a return to the app. Expire once on stop, not on pause, refuse new tasks while stopped, then start a fresh identifier on resume. Check that neither a foreground service nor a display wake lock appears.
- [ ] Desktop: compare application focus loss with system sleep and resume on macOS, Windows and Linux with logind. Check cancellation and fresh requests on wake. On each platform force termination and verify cold launch uses a durable checkpoint, never a saved identifier.

## Packaged C ABI probe (P0-02)

- Copy `tests/testdata/ffi-go/{myphp.json,main.php}` to an empty project. Run `bin/myphp ffigen -class Probe -lib probe -out "$project/Probe.php" tests/testdata/ffi-go/probe.h`. With cgo and the target compiler enabled, build the Go package and C callback shim from the repository root using `GO111MODULE=off go build -trimpath -buildmode=c-shared -o <library> ./tests/testdata/ffi-go` (iOS `c-archive`, `GOOS=ios`, target SDK and clang target in both `CGO_CFLAGS` and `CGO_LDFLAGS`). Copy only the binary to [the target input](interop.md#packaging-an-app-library).
- [ ] Run the packaged desktop launcher with `PROBE_RESULT` set to an absolute, fresh output file. Require `PASS calls=32` and the packaged library path. Inspect the signed app or extracted distribution for exactly one intended binary, and build a plain app to check isolation. Check Windows signing with the intended distribution certificate. When a replacement Linux ARM64 micro is published, verify the release digest, baseline marker and all nine `check-micro-opcache.php` modes on a non-SVE host. Repackage with an old cache and run the launcher and extracted DEB independently of the `exec` launcher.
- [ ] On iOS check `Documents/ffiprobe.txt` for `PASS calls=32 library=process` after a fresh launch and confirm the signed executable exports `_myphp_ext_probe` with no `.a` in the bundle. On Android check the dev log for `PASS calls=32 library=libprobe.so` on a stock device. Verify the release APK/AAB's native library, ELF alignment, signature and absence of duplicate assets. A simulator or ZIP inspection alone is not device evidence.

## Shared player (tests/fixtures/avplayer)

- [ ] Use **Decoders** for codec-level availability, **Check HDR** for the display report. Compare with system diagnostics, not just the presence of a frame. Test an unsupported MKV with the same timeline as an alternate MP4, then a mid-stream interruption while playing and while paused. Verify position, audio, captions, mute, rate and that clearing or opening another item cancels recovery.
- [ ] Use **Audio** and **Subtitles** to cycle options on a multi-track sample. Seek and change speed during a cue; verify overlapping captions, expiry and subtitle off. Retest after a fallback. **PiP** must enter and exit on an unlocked, supported device with the player inline. Confirm that removal or replacement during the transition restores the original window.

- [ ] Play across 1 s; seek forward past it, back, then play again. Check exactly two crossings, none from seeks, and one notification per natural end. Replace a source while buffering, cancel a token, unmount and remount, verify no duplicate deliveries. JVM-only clock check: compile the Android template's `BoundaryClock.java` with `tests/testdata/BoundaryClockTest.java` to a temporary class directory and run `java -ea -cp <dir> com.owner888.myphp.BoundaryClockTest`.
- [ ] Repeat with custom controls in landscape. Verify watermark, Play/Pause and Shrink, native Back and rotation, and a single inline output after exit. Also check standard system full screen. On an unlocked Mac confirm entry/exit of the full-screen Space and PiP restoration; check a window already in full screen stays there.
- [ ] Check queue order and repeat/disable on the second pass, multi-audio and subtitle choices, a stale option after replacement and a stream with no tracks of the requested type. Enable PiP explicitly on compatible iOS and Android hardware. Confirm no other app content enters PiP, audio focus and system close/restore work and inactive non-PiP players pause.

- [ ] Open a URL, change it during buffering, pause, seek, mute and reverse those actions. Check the centered overlay remains above the film and the slider stays at the bottom. Toggle custom controls, tap play/pause and clear the item. Check one overlay and one progress subscription after repeated mounts.
- [ ] Android: check ordinary app startup, native WebViews and the translucent EGL surface, clipped and fully visible SurfaceView, inline controls receiving touches, full-screen Back, background and rotation. On iOS check inline controls above the AVPlayerLayer and AVKit's own controls in full screen. On desktop compare the live window with the GPU-only screenshot.

### Android scoped playback (P0-01c.3)

- [ ] On a stock device with system HttpEngine, use two test accounts for the same HTTPS MP4. Check first frame, seeks, simultaneous player isolation and replacement. Check server-side **presence only** for scoped cookies on the original URL, a different host and a different path. No credential values in logs.
- [ ] Interrupt a delayed range request by removing the item. Check UI responsiveness, no stale ready event and no request under the next account. Confirm a direct file server ignoring Range and an older platform without HttpEngine fail without a shared-store retry.
- [ ] Without a loopback exception, confirm ordinary HLS uses no listener and a denied loopback policy fails explicitly for scoped HLS. Repeat with only `127.0.0.1` allowed. Check a master playlist with separate audio, fMP4 initialization, byte ranges, a protected key, live playlist refresh, seek and track switching. Verify every redirected request matches its own scope and the old routes stop responding on replacement. Do not capture the temporary playback URLs.

## Phone media (tests/fixtures/phone-media)

- [ ] Tap Check HDR display before opening a source and after changing displays. On a capable iPhone and Android device, compare known SDR, PQ, HLG and Dolby Vision MP4/HLS variants with the system player. Verify actual HDR output with display diagnostics, not the capability list or a screenshot. Try an unsupported profile and an SDR screen.
- [ ] On Android, scroll the inline video partly out of view and back, rotate, enter full screen while clipped, use the controls, return, background and reopen. Look for video outside the clip, a black surface, an obscured button or a lost playback position.

- [ ] With an unsaved draft, test a hidden chevron and a replacement leading action. Check Android Back after keyboard dismissal, cancel and complete an edge swipe, confirm once and check that explicit pop does not prompt again.
- [ ] On an iPhone with the silent switch on and media volume up, play video, network audio and a mixer sound. Start and stop recording during playback. Verify the speaker and headphones; release all outputs and check other apps can resume.
- [ ] Pick upright and rotated library photos, a small image and a large HEIC. Check the JPEG long edge, no upscaling, cancellation, multi-selection and provider failures. Omit both compression arguments to check original files.

- [ ] Stock iPhone, iPad and Android phone/tablet: verify no launch prompt. Check never asked, deny, settings grant and revoke. Start PCM, speak, check peak, stop, record M4A, stop and open the saved file. Verify mono AAC and 16 kHz with a media inspector. Test a too-short recording, interruption and audio-focus loss.
- [ ] Center camera action and equivalent sidebar action: cancel without a selection change, deny or remove the camera, then capture in both orientations. Check the JPEG orientation, limit, file lifetime and Android temporary grant revocation.
- [ ] Play actual MP4 and HLS lessons, MP3 and AAC with HTTPS. Check buffering on a slow link, starting offset, seek while paused, speed, end, failure, replacing a lesson without a layout change, full screen, Back and previous orientation. Check clipped inline views, activity recreation and background/foreground.
- [ ] Build release with a nested entry and `ios/native` C, Objective-C, Objective-C++ and Swift. Check FFI exports and signing on a stock device. Recheck simulator AVKit glass-control diagnostics during rotation.

## Android touch scrolling

- [ ] On a 120 Hz phone and an older one, with a list of cards and the launcher rebuilt: drag slowly from rest, hold and reverse, flick from rest (at least twenty times, as short and quick as it goes: each should coast), stop the fling with a touch. Edges, labels and shadows should move together, without pale lines across a shadow, and the touch that stops the list should open nothing. Repeat in dark mode and with a large system font.
- [ ] Leave a page at rest and let something open over it later (an alert or a sheet after an answer from a server). It should open at once, and again the second time. Return from the background and rotate: the page should be there, not black or old.

## Android mixed fonts

- [ ] Repackage `tests/fixtures/android-stack-probe` with the current launcher. On stock Android 12 and a current device, compare regular and bold Chinese on the mixed-script row, the Latin exclamation mark and Thai letter, and the colored smiley. Repeat after changing the sample, screen density and theme. Verify emoji retain their colors and that changing the order of other script runs never changes previously shaped glyphs. Cover static and variable CJK fallback fonts where available.

## Android first-frame splash

- [ ] On stock Android 12 and a current release, record a cold start after process death. With a contrasting `android.splashBackground` and a custom foreground, check the system splash hands off directly to the native first frame. Repeat in dark mode and with the built-in icon. Verify no new wait after Back or Home and no stale gate after Activity recreation.
- [ ] Delay native window creation beyond five seconds with an asynchronous timer, not a blocking sleep. Check for the timeout log and matching background, then the late frame. Verify a visible HTML-only main WebView bypasses the wait, while an embedded WebView does not.

## Shared scheduler

- [ ] Use the PHP transport in a running desktop app; test delayed responses, a timed-out request followed by success, DNS through the resolver child and concurrent transfers. Verify the scheduler releases its watchers. On Windows check the `windows_backend` socket round-trip and hostname lookup. On Unix repeat with stream descriptors above 1024.
- [ ] Queue enough zero-delay timers to span multiple refreshes and schedule a deferred callback from the first; reverse the queues as well. Check the other queue gets a turn before the backlog empties, without skipped, duplicated or reordered jobs.

- [ ] Issue concurrent HTTP requests to a delayed local server after animations. Verify readiness, timeout and cancellation with no idle frame requests. Count PHP host entries separately from frames. Repeat with the compatibility loop selected before launch.
- [ ] Change a view task id and remove the view during a sleep and during a request. Verify cleanup, no pending sleep timer and the cancellation flag before applying late results. Try a raw JNI batch, permissions, Bluetooth, audio and a cancelled long press on stock Android.

- [ ] On each desktop check a deferred callback, two reversed deadlines and a new zero-delay timer inside another callback. A task waiting for an asynchronous reply must allow a second task to run without a nested event pump. Try a parented sheet, WebView JS including a promise, cancellation, shutdown with an outstanding wake and a window closed before a caret blink.
- [ ] On Windows run `windows_backend` and `windows_webview` in the desktop session, checking the timer order, wait duration, cookies and capture. On macOS run the optional CEF startup and teardown smoke with an authorized test bundle.

## Phone main-loop handoff

- [ ] On stock Android and iOS test a production build, no hot reload. After transitions, timers and network activity finish, check idle CPU and frame counts. Wake with one tap, IME edit and a late timer. A native modal or picker must resume its action exactly once, not spin the UI. Test concurrent HTTPS, image decode, lifecycle save and resume, cancel quit then allow quit, and cold launch again.
- [ ] Mobile image levels: repackage with both new launchers. Compare the same bitmap at matching display scale and fit, including odd dimensions and a second draw after cache fill. Require identical pixels after `update()` and release/restore. Confirm `work.imageLevels` before interpreting `imageLevelNs`; compare a cold level, a reused one and a display size that does not request one. Record screen presentation separately from frame trace totals.
- [ ] iOS local images: repackage and push a page with a downscaled, single-chunk VP8L still. Compare the first visible frame and full transition with the same screen scale and trajectory. Check `imageStarts`, `imageAdvanceNs` and `imageJoinNs`, and compare the pixels with the synchronous path. Pop immediately or replace the bitmap while it is pending; repeat with pressure and check the next load. Check device presentation separately.
- [ ] Android local images: compare an unseen file, a smaller variant of the same file after a larger successful decode, and a same-size cache hit on separate forward slides. Use a plain lossless WebP with source RGBA and encoded input each at most 16 MiB. In a frame trace check `buildImageDecodeNs`, `imageStarts`, `imageAdvanceNs`, `imageJoins` and `imageJoinNs` through first visible paint. Compare pixels against direct decoding at the requested size. Exercise immediate reads, rapid back, replacement and backgrounding. A damaged payload with an intact header must still throw on first load. Match the release APK and display mode for separate presentation measurements.
- [ ] Android: repeat Activity recreation and surface replacement, check EGL, WebView callbacks, and verify only one Embed startup. Compare text probes on the real failing page. iOS: check clipboard and SF Symbols plus repeated foreground and background transitions.

## Android

1. [ ] On a stock phone, build the affected app with `MYPHP_ANDROID_STACK_PROBE=1`,
   JIT on and off. Cold-launch each, open the same deep view and trigger
   newly displayed CJK text. Capture `Stack probe:` from startup through
   the action and any Java exception. Compare phase and remaining stack,
   or check for `outside_pthread_stack=1`. For a synthetic baseline, build
   `tests/fixtures/android-stack-probe`: start at depth 8, try each depth
   in order, and tap Show fresh text after each change. Stop increasing
   depth at the first failure. After a root fix, verify both debug and
   release with the affected app, not only the fixture.
2. [ ] Change in-memory state on the root screen, gesture Back, then open
   the icon once. The same process and state resume. Repeat with the Back
   button, with a keyboard/overlay/pushed page consuming Back in turn,
   and with a WebView-only window that has its own history. Home still
   resumes the app as before. An explicit `App::quit()` ends the process;
   the icon opens a fresh session on the first tap.

## Windows

0. [ ] **Running and building the app** (`bin\myphp.cmd` is the command
   on Windows): `myphp doctor` shows the Windows section (build, WebView2,
   FFmpeg, a C compiler) right; `myphp devices` lists the Windows desktop;
   `myphp run -d windows <dir>` runs an app with its log in the terminal;
   `myphp build <dir>` makes build\windows-amd64, whose <Name>.exe starts
   the app with no console window, shows the app's icon in Explorer, on
   its windows and on the taskbar (one button, not PHP's), and runs from
   another folder and another machine once the zip is unpacked there.

### The player

1. [ ] **Sound (WASAPI)**: a film plays with its sound on the default
   output, in time with the picture; pause, seek and a rate of 1.5 keep
   it in time. The Audio menu lists the outputs ("wasapi/…", by their
   names), and choosing another moves the sound there. Unplugging the
   headphones that play goes on (on the system's default output) rather
   than stopping.
2. [ ] **Hardware decoding (D3D11VA)**: on a machine with a GPU, an H.264
   or HEVC film with hardware decoding on logs "decodes with D3D11VA" at
   debug, and the Inspector names it ("FFmpeg h264 (D3D11VA)"); the
   picture is right (no green or torn frames), and turning hardware
   decoding off and on while it plays goes on from where it was.
3. [ ] **Media controls (SystemMediaTransportControls)**: while a film
   plays, the volume flyout (and the lock screen) show its name, its
   position moving, and Play/Pause. Their Play/Pause, the keyboard's
   media keys and dragging the flyout's position drive the player, and
   the app does not crash: the controls' events must come on the main
   thread (`Windows\NowPlaying`'s handlers are not agile). Closing the
   film takes it out of the flyout.
4. [ ] **Thumbnails (WIC's JPEGs)**: hovering the timeline shows the
   frames there, and they come back from the cache on the next run.

### Web pages (WebView2)

5. [ ] **A web view in native UI** (examples/embed-webview): it sits where
   the content puts it, follows a resize and a scroll, and is clipped by
   what scrolls it; native UI drawn over it does not show there (a known
   deviation: a child window, not composition).
6. [ ] **DevTools, downloads, new windows**: F12 (with devTools on) opens
   the inspector; a download asks where to save, lands there, and is told
   at its end; a link with target=_blank or window.open() is the app's to
   open.
7. [ ] **Permissions**: a page asking for the camera, the microphone or
   the location gets the app's answer (allowed or denied), and the
   system's indicator shows while the camera is in use.

### Files

8. [ ] **A document renamed elsewhere** (examples/documents): renamed or
   moved in Explorer, the window follows it; edited in another editor, an
   unedited document reloads, an edited one asks at its next save.

### What CI checked by its API, to look at

9. [ ] **Menus**: the menu bar and the context menus follow the system's
   dark mode and look as Windows 11's (rounded, spaced), their icons and
   shortcuts aligned; the tray icon shows, its menu opens by left and
   right click.
10. [ ] **Text input**: Chinese and Japanese through the system's IME:
    the candidate window by the caret, composing shown in the field,
    the committed text right.
11. [ ] **Notifications and global shortcuts**: a notification shows (its
    click told to the app); a global shortcut works while another app
    has the keyboard.
12. [ ] **The clipboard with other apps**: text, HTML and an image copied
    from the app paste into Word or Paint, and theirs into the app.
13. [ ] **A prompt and a login** (a page's prompt(), the player's open
    URL and its login): the dialog sits over its window, sized to its
    texts (a long Chinese prompt wraps, nothing clipped) at 100% and 150%
    scaling; Tab, Enter and Escape work, IME types into the field; a
    login's fields show their placeholders, the password hidden.
14. [ ] **The taskbar**: a window's progress shows on its button (normal,
    paused, error, indeterminate); Dock::setIcon changes the title bar's
    and the button's icon (and Alt+Tab's), '' brings the executable's
    back; a bounce flashes the button till the app comes forward; the
    about panel shows the name, versions and copyright.
15. [ ] **Icons and apps**: Shell::fileIcon of a file, a folder, an .exe
    and a shell:AppsFolder item look as Explorer shows them, edges
    smooth (straight alpha, not dark fringes); the Start menu's apps list
    with their names in the user's language.
16. [ ] **A page's capture, PDF and sound**: the PNG looks as the page
    shows; the PDF opens, laid out for print, at the size asked; muting a
    page playing sound silences it, isAudible true while it plays; picture
    in picture floats the page's video and is told as on.
17. [ ] **Dragging out** (the player's playlist, examples with draggable
    items): a file dragged to Explorer copies it (Shift moves it), text
    and a link dragged into Notepad, Word or Edge land there; the drag
    shows its preview under the pointer, sharp at 150%; Escape cancels it;
    dragging between two windows of the app moves the item as it is.
18. [ ] **Dropping in**: files from Explorer, text from Word and a link
    from Edge dropped on native UI are taken where the content takes
    them (the pointer's badge shows copy, or none where it does not);
    over a web page, the page takes them as Edge would.
19. [ ] **The system's symbols** (the player's toolbar and menus, the log
    viewer): each icon means what macOS's does, centered in its square
    and as heavy as the text beside it; on Windows 10 (Segoe MDL2 Assets)
    too. The ones drawn as Material Symbols do not clash.
20. [ ] **Materials** (a window with `vibrancy: 'mica'`, a popover's
    `'popover'`): on Windows 11 22H2 or later, Mica (or Acrylic) shows
    behind the content and the page, follows the desktop's wallpaper and
    dims when the window is inactive; the content's own backgrounds draw
    over it; resizing does not flash black. On Windows 10 the window is as
    without one. `blur()` hands the keyboard to the window below.
21. [ ] **The installer** (`myphp build`, then the setup .exe): it installs
    for the user without asking for administrator rights, in Chinese on a
    Chinese Windows; the Start menu shortcut and, when ticked, the desktop
    one open the app with its icon; Settings > Apps lists it with its
    version and publisher and uninstalls it cleanly; installing over a
    running app asks to close it first; a file of the app's type opens in
    it from Explorer, a link of its URL scheme from the browser.
22. [ ] **Signing** (windows.certificate with a real .pfx, or
    signCommand): the launcher, the installer and Uninstall.exe show a
    valid signature in their properties; SmartScreen names the publisher.
23. [ ] **Updates** (updates in myphp.json, two versions published):
    the older one finds the newer, downloads it (a delta when published),
    installs it once it quits, relaunches after App::relaunch(), the
    uninstaller still there; `irm <url>/install.ps1 | iex` installs the
    latest on another PC, and again over a running one.

## iOS

Before a packaged run, on Apple silicon use `scripts/check-ios-webkit.sh <booted-simulator-UDID>`.
On a native 26 runtime the separate two-port adapter must see 24 GETs.
Check one commit after identical commands, no retired redirect GET and
no extra request when the inherited reload is vetoed.

In the native 26 lane require both history origins, reload and forced
reload, draft and live DOM restoration, denied script and vetoed host
traversals, manual opt-out and the reading center at 150%.

Use `--ios26 --example-https` only on a native 26 runtime; expect
`scriptless`, a trusted Example Domain commit, and the negative TLS
test. In the static control both frame texts must load in both views
and all four script markers must differ. This is prevention of site
execution, not evidence for a geolocation callback on 26.

Check `blockedLink`: the synthetic cross-origin anchor and new-window
anchor are cancelled, but the download and window.open yield no offers.
The permission fixture must still receive one GET only.

Confirm `securityChanged` only for the current HTTPS document and
ignore events from a lost process. Confirm the title after commit.

Check the registered favicon listener on both systems. The test server
must receive /icon-page, /icon.png, /icon-redirect and /oversize, no
forwarded GET, Cookie or Referer. Require one 32x32 raster only.

For a shared isolated iOS Session verify a synthetic cookie and
localStorage in a sibling at the same origin, separate sessionStorage,
continued access with one tab left and no data after the last closes.
Reject default, named, trusted or mixed-policy use.

For a secure foreground document, use the actual Files picker with
single and multiple selection. Verify cancellation, switching documents
and closing while the picker is open. The simulator loopback test
substitutes picker presentation; do not count it as a physical tap.

In a real iPad window check a same-origin download anchor. No GET
before an explicit confirmation; cancel Files, save a copy, navigate
during download and close the tab. Check cleanup in each case.
The loopback simulator substitutes only scene eligibility and export UI.

For named storage, test a unique disposable session in separate host
processes, not two views of a live store. Check expiring cookie and
localStorage continuity, private isolation, clearing with a page open
(refuse), then verify the same partition is empty after clear. Use the
AGC Browser `ipad_webkit_storage.php` fixture with phases `seed`,
`restart`, `empty`, `recover`. Repeat in a signed app on a device.

For a successful iPad Files export, check the generated name and byte
count on `downloadExported` even when the provider renames its copy.
Verify that cancellation and failure never supply receipt fields.

On iPad, check cancel during a slow transfer and before headers arrive.
After the byte count reaches the total, cancel Files separately. Confirm
no download record or staged file remains. Verify stale controls cannot
cancel a second download on the same page.

Use an isolated test profile with two unrelated sites, inspect
`websiteDataRecords` and confirm one record. Check cookie presence
and localStorage after removal, then the other site and another
profile. Test a stale selection and closing the originating page.
The AGC `ipad_webkit_records.php` probe uses a synthetic control cookie.

On a signed iPadOS 27+ device, verify camera-only, microphone-only
and combined requests on a trusted test origin. Confirm Block by
default, WebKit Ask and system decline separately. With consent check
indicators, stop, switching tabs, background, navigation and late
responses. Confirm other sites and private pages remain blocked.
Never infer successful consent or revocation from the CLI policy test.

Inspect the `response policy` lines in both WebKit lanes. Only the
server CSP stopped the inline marker in 26.0 and 27.2. A changed result
needs review; even a visible Permissions-Policy header is not proof
of denial. No actual location request is part of this diagnostic.

Check `paused at 262144 and 524288` in each simulator log. On device
test Pause, Resume, Cancel, navigation while paused and final Files
selection. A non-range or weakly validated response has no Pause.

Look for `streamed 256 MiB` and `simulated ENOSPC` in both lanes.
Check actual Files copy, provider refusal and low-space cancellation on a
device. Do not fill a development volume for the automated check.

Check `simulated scene grants` on both simulator lanes. In a signed
app, leave during an accepted response, return before and after its
completion and check Files opens at most once. Exercise denial, actual
suspension and expiry; simulated grants are not OS timing evidence.

Check the `deferred suffix across processes` result, including changed
ETag, corrupted prefix, expiration and cleanup. On device also test
protected storage while locked, cache eviction and Files. Confirm
the app does not initiate the download at startup.

Check the `continued request, simulated system grant` line on 26 and
27. On a signed device accept a large file, check the actual system
activity and byte progress, cancel from it, repeat until completion,
then verify Files only appears on returning. Also test scheduler denial
and disable background refresh. The simulator cannot qualify these.

Look for `loopback sign-in` on both lanes. This uses a test server
and host-driven form activation, not keyboard entry. Separately verify
a permitted real test account on a trusted HTTPS endpoint, including
sign-out. Do not record credentials, cookies or screenshots of secrets.

Look for `POST reload refused by default` on both simulators. On a
signed app, use a disposable same-origin HTTPS form returning a 200
(not 303). Verify Cancel, home and switching tabs never repeat it.
Send should repeat exactly once. Do not test with real payments.

Require `native picker setup, ordinary multipart` on both lanes.
Then use a signed app with local Files and a provider: single and
multiple selection, cancel, a non-text file and a successful same-site
form response. The test host does not present a real Files sheet.

Run the zoom fixture for isolated and trusted views with both opacity
settings. On an installed iPad simulator app verify actual dark text
on a light canvas for a default document without background CSS.
An accessible text node alone does not verify visible pixels.

Drag a split divider 100pt, lift and rotate the iPad. Check the final
translation, the fraction across rotation and a tap without a drag.

Open a declarative popover in an installed iPad app with embedded web
content. Verify opening, outside dismissal over a page, reopening and
selecting an action exactly once. No unsupported second window.

In a simulator app tap a suggestion in the part of its row over a
WKWebView, then a normal link where the row used to cover the document.
Verify the material panel, web text and touch targets, not only the AX
tree. Check hidden tabs and a modal blocking the page.

On an installed iPad simulator use a short same-origin text download.
Cancel, repeat and save to On My iPad. Verify the actual exported bytes
and one success, not just disappearance of the sheet or app title.

On disposable iPad simulators open a real file input. Cancel once,
choose a synthetic local file, and check the input itself shows the
name, not merely that the panel closed. Do not submit personal files.

With a sidebar wheel handler, pan from a gap between rows and lift over a different row. Verify scroll movement without a click, then tap that row to verify selection.

Delete the last item in a touch sidebar through its context menu. Without another input, check the lifted preview and the action buttons disappear from both the screen and the accessibility tree.

On an isolated view with `swipeNavigation: true`, visit two HTTPS origins. Test each edge, short and vertical drags, a zoomed page and web text selection. Check the document and toolbar after each release. Hide the view mid-pan and confirm there is no navigation. Confirm no implicit cross-origin traversal with the native WebKit script checks.

Hold a partial drag: only the document moves. Check cancellation, commit, rejection, slow-load dismissal and Reduce Motion. Verify `swipeNavigationHost` defaults off; opt in with a plain HTTPS pair and compare a query URL and a private page without the opt-in. No host label in the latter cases. Switch tabs, resize and deactivate during motion. No card or offset may survive.

After cross-origin Back or Forward to a scrolled page, reload immediately. On both iOS 26 and 27 check the original section, new document state and observer cleanup; a document selecting manual scroll restoration must remain in control.
After cancelling a slow pan over a link, confirm its accessibility frame returns to its pre-drag position as well as checking the rendered page. Verify both ordinary and private workspaces.
On iPad call `setLinkMenu` on an isolated page. Long press a same-site and off-site link. Confirm the hostname and four localized actions, no destination preview, no change before a choice, and that text selection, scrolling and zoom still work. Dismiss or change pages before selecting and check stale actions do nothing.
Check that an isolated iOS 27+ page can open one same-origin scripted window after explicit approval. Verify the host, native and scripted close, second attempt, foreground loss and a foreign destination. No option on iOS 26.

Check long-press Save on the active secure view and cancel Files. Check that a foreign link or a menu without a download label cannot offer Save.

Check three local provider form steps with budgets 1, 2 and 3, no real credentials. Only 3 on iOS 27+ may return to the initiating site.

Check an approved same-origin download with two server hops and compare exported bytes. Reject foreign, over-budget, resumed and default redirects.

Verify default and opted-in frame receipts on distinct origins. Check parent identity, cross-origin DOM denial, blocked POST and scriptless behavior.

Use two controlled origins to exercise a local form POST and a 303 GET back to the starting site on iOS 27+. Require default, 26, third-site and 307 refusal. Never enter real credentials.

Check a direct HTTPS redirect to a different host with `allowsCrossOriginRedirects` off, on and vetoed by `willNavigate`. Check final history and verify that clicking an unrelated cross-origin link still needs review.

Use a controlled HTTPS user-agent echo. Set a mobile preference, reload, compare to desktop, then clear it. Verify independent tabs do not inherit another profile’s host choices. Repeat the script-policy and native navigation veto probes on both iOS baselines.

Show a two-button message with Delete at index 0 and Cancel at 1. Verify native destructive styling and preferred Cancel, tap both on separate runs, check the original indices, then try Return and Escape with a hardware keyboard.

With a short lazy stack in a tall window, check that offscreen rows stop building after layout. Expand and shrink, scroll to both ends, and check for blank rows or lost selection.

In a short list, swipe over a button with `draggable(value:)`: scroll without a tap or reorder. Hold briefly then drag to the edge and drop on the newly visible row. Verify an outside drop changes nothing, a tap still activates and a stationary long press still opens the menu.

With a local value drag on a trailing grip, hold at each edge. Check that the list continues scrolling and the insertion mark updates. Cancel the touch without a release: no scroll, drop or onEnded should follow.

On iPad, repeatedly tap an enabled toolbar button after Home and foreground. Count one action per tap. Verify disabled and removed buttons, dragging on the title, cancelling a press, and multi-touch on a page. Check both compact and expanded layouts.

In a horizontal ScrollViewReader strip, add and select an item past the edge. It should appear in full. Drag the strip back without changing selection; check it stays put, then tap the first item. Repeat at a narrower width and verify the end controls do not move.

Push a detail with a long title, a menu and two trailing actions. Check the 44 pt Back target, title clearance and that a tap near the outside edge of Back pops exactly once.

On a windowed iPad drag the lower corner until detail becomes compact. Check Back is visually below the window controls, tap it and reselect the document, then expand and check the inset resets.

iOS application dialog: from a task ask for text, cancel and accept, reject invalid text and verify OK is disabled. Check deactivation cancels and a new prompt can open. Do not treat this as a web prompt.

On touch devices open a nested Menu by long press, use Back then choose a leaf. Check the parent stays inert and the chosen command runs once. Check an empty and a disabled branch.

On a physical iPad check Command-letter bindings with and without keyboard focus, menu and sheet dismissal, private workspace and changing scenes. Ensure cut/copy/paste, IME and system commands still work.

For a burst fixture call test-host-only `fixture_observe_isolated()`
when the cohort has loaded but before it closes. Require the cumulative
distinct count as well as the host's final weak release line. In AGC's
`ipad_webkit_smoke.php` use `SIMCTL_CHILD_AGC_TEST_IPAD_TAB_CYCLES=1`
to request two cohorts of twelve local documents.

Both modes run an independent nonpersistent WebKit test against one
ephemeral IPv4 loopback listener. Expect exactly three GETs, no synthetic
property in the headers or request line, one commit of the second load
and cancellation of both the document replay and reload. Record whether
the reload inherited metadata. This is not an isolated URL grant.
Both harness modes should print `location preflight clean` and
`location preflight refused purpose` without changing OS authorization.
For apps requiring no location access, also check a signed build after
an upgrade from an installation with an existing grant. No page should
open if the app still has access. Check all localized metadata.
On an actual iOS 26.x simulator use `--ios26` before the optional local
fixture. Check the reported runtime separately from the reduced SDK probe.
On 27.x the flag alone must exit 2. `MYPHP_TEST_WEBKIT_SDK=260000` explicitly
selects the simulation instead. Only native 26 with explicit scriptless
configuration qualifies for the limited HTTPS test; SDK simulation does not.
Check that the 26.0 delegate probe reports `about:blank#second` for
both the address change and reload, never `about:blank%23second`.
Use Xcode 27 and iOS/iPadOS 27 or newer for navigation identity. The HTTP
probe compiles a temporary copy of the delegate with only the scheme check
adapted to the two ephemeral loopback endpoints. Compare the server request
list with the accepted hops: a refused target must get no GET. This is not
positive TLS evidence. Attachment and unsupported MIME responses, in
contrast, must reach the server. Check for cancellation without download
conversion, one failure for the response URL and unchanged DOM and history.
Replace a pending redirect and send the first decision again during the
second. For an in-flight GET the server signals receipt and withholds its
response until the replacement arrives. Verify the new WebKit identity,
including two immediate loads of the same URL, and that a genuine failure
of the replacement still appears. The unmodified launcher requires HTTPS.
Run the history probe with both same-origin and different-host documents.
Only the app command may traverse origins; veto both directions as well.
For a script request to another origin, expect a refusal before the
cursor moves and no intermediate toolbar update. After an app veto of
a host traversal, wait for the cursor to roll back. Verify
`pageshow.persisted`, independent drafts, heap markers and scroll offsets on
Back/Forward. Both reloads should fetch again and clear the markers. The
server should see only the initial pair, both reloads and a new branch per run.
Leave immediately after scrollend. Verify the native and DOM offsets on
return and immediate reload, and that manual restoration is not corrected.
For `/control` expect 12 GETs: top document, one same-origin child,
and image, script, Fetch, XHR and WebSocket upgrade at each port. No
cross-origin child request. Both classic scripts must execute and only
same-origin Fetch/XHR may read the response. The server intentionally
rejects both WebSocket upgrades. For `/restricted` require only its own
GET and 13 CSP reports (two sets of six and one temporary file). Neither
document may read the synthetic file. Keep the server check separate from
the document errors. No private files, services or public hosts are used.

For `/filtered` require one GET and no upgrades, without a document CSP.
The same-origin child passes frame policy but must not reach the server.
Run `scripts/check-ios-webkit.sh <booted-UDID> tests/fixtures/ios-webkit-rules/app.php`
to test the actual Embed FFI. Check first-load filtering, same-ID concurrent
compiles, retained earlier lists, a rejected update, current cache identifier,
combination, replacement, removal and zero live tickets. The CLI uses a
disposable store. Separately verify the default cache across launches on a
packaged device. Do not infer cross-launch persistence from a warm lookup.

Compare `/baseline` (18 GETs including 2 upgrades) to `/selective` (11
GETs, no upgrades, no second-port requests). Both start without CSP.
Expect the same-origin 302 script to run in both, the 302→307 second-port
script only in the baseline. Check the port emitted by the responding
server, not the original `script.src`. Expect one GET for `/warm.js`:
it executes twice, fails under an additional list and executes again
when that list is removed, all in the same selective document.

The offline probe also compiles the navigation header with simulated SDK
limits 180300, 180400 and 260000. Expect HTTPS refusal before `loadRequest`,
unchanged local intent, reload and teardown. For an offline browser Embed
fixture, set `MYPHP_TEST_WEBKIT_SDK` to one of those values to repeat its
pre-commit recovery and check one `-1002`, no TLS connection, unchanged
DOM and a working local reload. Do not combine with `--example-https`.
The SDK limit affects tests only. It is not an old OS or SDK. Repeat with
a real older OS and deployment toolchain before claiming compatibility.

For PHP streams, run `scripts/check-ios-webkit.sh <booted-UDID> tests/fixtures/ios-embed-network/app.php`
with a freshly built or extracted simulator runtime. Require a bidirectional
exchange on both literal addresses and via localhost on the same port;
either family is valid for the hostname. Check both arm64 runtime archives
with `scripts/check-ios-runtime-archive.sh`. Test an old library with fresh
headers: reject it even if the filename matches. Reusing a compatible
archive must not download a full PHP source tree. Test packaged device
networking separately. Loopback is not an external DNS or NAT64 check.

For `hosts`, use only the two test listeners on the same ephemeral port
(`127.0.0.1`, `::1`). Confirm `localhost` resolves only to loopback.
Expect 3 control GETs, one for each of the three single-host exceptions
and zero with no exception. Compare the Host headers, listening addresses,
load/error events and execution markers. Either family may serve localhost.
The browser Embed test requires zero queued connections on both families
after 12 HTTP(S) and WS(S) attempts. This is not a LAN or consent test.
On hardware, distinguish WebKit traffic from native app operations per
[Apple TN3179](https://developer.apple.com/documentation/technotes/tn3179-understanding-local-network-privacy).

For `/permissions` require exactly one GET. No `/popup` or `/new-tab`
request may reach the server. The separate simulator executable has camera
and microphone purpose strings and a temporary UIKit window. Do not grant
OS access. Verify all three media delegate denials and `NotAllowedError`,
location denial and code 1, motion/orientation denial, and a cancelled
picker with zero files. Require no active capture. The injected native
evaluation provides transient activation, not a touch. An unavailable
Notification API is a separate observation. If the API appears, review
the new permission path rather than treating it as a successful denial.

The browser Embed fixture calls the public termination delegate in the
test host, not a process control API. Verify foreground and background
recovery, a promise resolved late, stale navigation callbacks before the
first commit and explicit retry. Separately, in a dedicated simulator
debug session, identify two distinct WebContent processes belonging to the
fixture via its main-frame finish logs. End only the confirmed test
renderer. Check one termination, no automatic load, then the same page
proxy with a new renderer after retry. Test the background view separately.
Never select a process by name alone. This is not an app restart test.

For `/storage`, require nine GETs and the exact server-side cookie sequence
for four isolated views. Check empty new stores, HttpOnly cookie invisibility
to scripts, distinct markers in script cookies, local/session storage and
IndexedDB, sibling survival and weak references after close. Cache Storage
must return the just-written response and never a sibling's response. Report
misses after reload separately. The iPadOS 27.2 simulator missed 5/5.
For the browser Embed scenario also check four isolated views observed
and released, not just the PHP success marker. Verify `NSURLErrorDomain`
on TLS and policy failures. In a fourth tab, stop the initial HTML before
commit, reject a file URL and retry immediately. Expect one local commit
and no URL replay. A continuing loading bit need not emit a second start.
Repeat with reduced SDK capabilities.

The responsive article test checks the center section, native and CSS
dimensions, retained document and two GETs per run. Test a same-origin zoom
change while away and a previously zoomed cross-origin article. A getter
alone does not prove rendered zoom. Separately check irregular content,
device rotation, system split windows, pinch zoom and gestures in a package.
Python 3 and OpenSSL serve a one-use loopback certificate that WebKit **must reject**. No trust
settings change.

For an **explicit online check**, `scripts/check-ios-webkit.sh <booted-UDID> --example-https`
also runs a dedicated PHP Embed fixture against `https://example.com/`.
Check both the rejected loopback leaf and `PASS: example.com HTTPS` plus
successful host exit. Require one commit, finish, `Example Domain` title,
settled loading, empty history in both directions, a nonpersistent store,
no bridge, only secure content and a valid committed chain for that host.
In that same document require a credential-free root Fetch to return 200,
reject with TypeError after removing the exact URL exception, then return
200 again. This measures Fetch results, not remote server receipts.
The check needs network access; service outages or content changes are
not passes. The ordinary built-in suite does not run the online fixture.

For an offscreen PHP integration test, pass a trusted local
PHP fixture as the second argument. Use `tests/fixtures/ios-webkit-zoom/app.php`
to check initial zoom, rapid steps, actual CSS viewport width, reset, script
bridge isolation and destruction with a queued change for both trusted and
isolated views. Pass `tests/fixtures/ios-webkit-find/app.php` instead to
check native text matching, next/previous wrap, markup, Unicode, viewport
scrolling, cancellation and unchanged HTML on an isolated view. Verify
highlight appearance, dismissal and keyboard focus separately in a window.
For side-by-side isolated pages, test fingers, a pointer, scrolling,
pinch and text selection in the actual window. `mouseDown` should select
the touched pane without consuming input. Verify no duplicate navigation,
no selection from DOM events, and no hidden or closed pane activation.
The Embed fixture calls the recognizer delegate directly, not via UIKit
input dispatch.
Each fixture runs in the simulator's CLI host,
not an app sandbox. It must start `PhoneHost`, release its pages, print
`PASS: iOS WebKit Embed fixture` and stop. The host needs the cached simulator
PHP runtime and, for MyPHP Data, the plugin's cached SQLite amalgamation.
Check the process exit as well as the marker: shutdown checks for retained
native views, messages, delegates and evaluation results. A temporary-directory
sandbox-extension warning does not certify file access. This does not replace
packaged or device verification.

0. [ ] **Running, hot reload and building** (`myphp doctor`, `myphp devices`,
   `myphp run -d ios <dir>`, `myphp build -platform ios/arm64 <dir>`):
   `myphp doctor` shows the Apple & iOS Toolchain and both iOS runtimes
   (device and simulator) built; `myphp devices` lists booted/available
   iPhone and iPad simulators and any connected physical iPhone/iPad;
   `myphp run -d ios examples/mobile` boots the simulator if needed,
   installs and launches the app, streams its colored `os_log` lines, and
   hot reloads (`r` or saving `view.php`) with the state kept and hot
   restarts (`R`) in under a second; `myphp build -platform ios/arm64` produces
   `<out>/<name>.app` and `<out>/<name>.ipa`.
1. [ ] **The safe area, orientation and iPad adaptive layout**
   (`examples/mobile`, `examples/airpods`): on an iPhone the navigation bar
   reaches into the status bar / Dynamic Island, the tab bar floats over
   the home indicator, and what scrolls goes under both to the screen's
   edges; rotating the device or simulator updates the window bounds and
   safe-area insets on the next frame; on an iPad simulator held upright
   `TabView(.sidebarAdaptable)` shows the tabs as a top capsule, and on its
   side as a sidebar, while `.sheet` centers as a page sheet over the
   dimmed window.
2. [ ] **Liquid Glass and system materials** (`examples/mobile`,
   `examples/airpods`): on iOS 26+ the tab bar and navigation bar buttons
   use `UIGlassEffect` (and `UIBlurEffect` on iOS 16–18) over the Metal
   view, blurring the scrolling content beneath while their icons and
   labels paint crisp in the overlay Metal view (`g_over_view`) and all
   touches pass through to PHP's hit-testing.
3. [ ] **Touch, gestures and scrolling physics** (`examples/mobile`,
   `examples/airpods`): the 200 000-row list scrolls at 60–120 Hz with
   inertial fling; dragging a row sideways locks horizontally (8 pt
   directional lock) to reveal `swipeActions` (half swipe stays open, full
   swipe slides out and runs the first action, a tap on an open row closes
   it); pulling down at the top of the ”我的“ tab rubber-bands and triggers
   `refreshable`; long-pressing a packet row in `examples/airpods` plays a
   medium haptic, blurs the background, lifts the row, and tracks the held
   finger across the `contextMenu` items to choose on lift; swiping from
   the leading edge pops a pushed `NavigationStack` page interactively.
4. [ ] **Text input and Chinese/Japanese IME** (`examples/mobile`,
   `examples/text-input`): tapping a `TextField` raises the software
   keyboard and `safeArea` keeps the field above it; switching to the
   Chinese or Japanese keyboard inside iOS composes underlined marked text
   in the field, backspace edits the composition, and choosing a candidate
   commits it; with a hardware keyboard attached, the candidate bar sits
   by the field's caret (`placeCaret`); tapping outside dismisses the
   keyboard.
5. [ ] **Pickers, alerts and sheets** (`examples/mobile`): ”选图片“ opens
   `PHPickerViewController` (without asking for library permission),
   ”选文件“ opens `UIDocumentPickerViewController`, and the chosen photo
   or file is copied into `tmp/open/<id>/` under its own name and decoded
   off the main thread (`CoreImage`) to show in the form; `sheet`,
   `confirmationDialog` and `alert` open, animate and dismiss. In an
   open confirmation sheet, title and choices have one-pixel separators;
   the separate cancel row honors a custom cancel-role title and its
   default label follows the view locale when it differs from the app's.
6. [ ] **System settings, appearance and localization** (`examples/airpods`,
   `examples/mobile`): toggling Dark Mode, changing Settings > Display >
   Text Size (Dynamic Type) or toggling Reduce Motion updates the running
   app; choosing Light/Dark, a text size (up to the accessibility sizes,
   where the three battery cards stack vertically) or English / 简体中文 in
   `examples/airpods`'s Settings tab updates the window and UIKit's glass
   at once; `App::locale()` and `App::region()` follow iOS's language and
   regional formats.
7. [ ] **VoiceOver** (`examples/airpods`, Settings > Accessibility >
   VoiceOver): swiping moves VoiceOver's cursor through the elements in
   reading order and scrolls offscreen list rows into view; double-tapping
   activates buttons, tabs and switches (announcing "1" / "0"); swiping up
   or down on a slider adjusts it, and on a row with `swipeActions` or
   `contextMenu` offers the actions and "Show Menu"; a two-finger scrub
   dismisses an open sheet, menu or alert.
8. [ ] **HTTPS, Keychain, Clipboard, Haptics, Notifications and WebView**
   (`examples/mobile`, `examples/webview`): ”HTTPS GET example.com“ in
   `examples/mobile` succeeds over bundled `libcurl` + OpenSSL with
   `cacert.pem`; each button in ”触感 Haptics“ plays its feedback on a
   physical iPhone's Taptic Engine; `Secrets` stores, reads and deletes in
   the iOS Keychain; `Clipboard` copies and pastes text and PNG images
   with other iOS apps; local notifications show a banner and report their
   click to `App::onNotificationClick`; an embedded `WebView`
   (`Context::webView`) loads HTML/URLs, exchanges IPC messages with PHP
   via `window.myphp`, and answers `Page::eval()`.

## Android

0. [x] **Running, hot reload and release building** (`myphp doctor`, `myphp devices`,
   `myphp run -d android <dir>`, `myphp build -platform android/arm64 <dir>`):
   `myphp doctor` shows the Android SDK, NDK, and runtime built without
   `memfd_create` (`ac_cv_func_memfd_create=no` so an `Enforcing` SELinux
   emulator or stock phone allows OPcache's lock in `cacheDir`); `myphp run`
   bundles `.php` assets for live hot reload; `myphp build` compiles the
   application and pruned framework into `lib/arm64-v8a/libapp.so` (16 KB
   page-aligned, ~8.3 MB APK, zero `.php` source files in the APK or extracted
   to `filesDir`) and writes `.myphp-assets-list` so `MyphpActivity` copies
   only app-owned resources.

## Linux (Docker / Xvfb verification on macOS)

0. [x] **Containerized Xvfb verification and screenshot**: on a Mac without a
   Linux desktop, verify a built `linux/arm64` static binary (or source run)
   inside Docker (`myphp-linux-gui:latest`) under `xvfb-run -a` and capture
   a PNG via `myphp screenshot -out <path>.png <dir>` (or an X11 window dump)
   to inspect layout, GTK 3/OpenGL rendering and exit status.
