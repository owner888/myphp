<?php

// The iOS backend's contracts, Device form factors, and mobile UI fixes:
// - iOS bundle layout (Info.plist and resources at the bundle's root)
// - Device::type() (Desktop, Mobile, Pad, Tv) and Device::isMobile / isPad / isDesktop / isTv / isTouch
// - TextState::deleteBack() (used by iOS and Android deleteBackward)
// - Switching between ScrollView and TabView at the same tree position without state collision
// - Button with a custom label and frame(maxWidth: INF) stretching across the row
// - LazyVGrid with GridItem::flexible() and GridItem::fixed(), and clickable custom Buttons inside
// - TabView following ->tint() and hiding the floating tab bar on ->toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::tabBar)
// - LinearGradient view, HStack(alignment: VerticalAlignment::firstTextBaseline), Toggle with ?bool null binding
// - Android Secrets AES-256-GCM encrypted store
// - What a phone does not have throwing Platform\Unsupported
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{
    AboutPanelOptions,
    App,
    AppHandler,
    Device,
    DeviceType,
    Dock,
    Menu,
    MenuItem,
    OpenDialogOptions,
    PathName,
    SaveDialogOptions,
    SecretNotFound
};
use MyPHP\Native\Bundle;
use MyPHP\Platform\Android\Secrets as AndroidSecrets;
use MyPHP\Platform\iOS\Backend;
use MyPHP\Platform\Unsupported;
use MyPHP\UI\{Content, TextState};

(function (): void {
    $throwsUnsupported = function (\Closure $fn): bool {
        try {
            $fn();
            return false;
        } catch (Unsupported) {
            return true;
        }
    };

    // 1. Device form factor classification (Desktop, Mobile, Pad, Tv).
    same(DeviceType::Desktop, Device::type(), 'on desktop host Device::type() is Desktop');
    check(
        Device::isDesktop() && !Device::isMobile() && !Device::isPad() && !Device::isTv() && !Device::isTouch(),
        'Desktop predicates',
    );
    $platform = getenv('MYPHP_PLATFORM');
    putenv('MYPHP_PLATFORM=android');
    try {
        if (!\MyPHP\App::isReady()) {
            check(!Device::isDesktop() && Device::type() === DeviceType::Mobile, 'Android before a display exists');
        }
    } finally {
        putenv($platform === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$platform");
    }
    Device::setType(DeviceType::Mobile);
    check(Device::isMobile() && Device::isTouch() && !Device::isDesktop() && !Device::isPad(), 'Mobile predicates');
    Device::setType(DeviceType::Pad);
    check(Device::isPad() && Device::isTouch() && !Device::isMobile() && !Device::isDesktop(), 'Pad predicates');
    Device::setType(DeviceType::Tv);
    check(Device::isTv() && !Device::isTouch() && !Device::isDesktop(), 'Tv predicates');
    Device::setType(null);

    // 2. TextState::deleteBack() (called by iOS and Android backspace handlers).
    $ts = new TextState('你好a');
    $ts->deleteBack();
    same('你好', $ts->text, 'TextState::deleteBack deletes the character before the caret');
    $ts->deleteBack();
    same('你', $ts->text, 'TextState::deleteBack deletes a multi-byte UTF-8 character');

    // 3. Switching between a login ScrollView and a TabView at the same node position without crashing.
    $loggedIn = false;
    $tab = 'home';
    $h = new Headless(
        Content::view(function () use (&$loggedIn, &$tab) {
            if (!$loggedIn) {
                return ScrollView()(
                    Text('Login Page'),
                    Button('Sign In', action: function () use (&$loggedIn) {
                        $loggedIn = true;
                    }),
                );
            }
            return TabView(selection: $tab)(
                Tab('Home', systemImage: 'house', value: 'home')(Text('Welcome Home')),
                Tab('Me', systemImage: 'person', value: 'me')(Text('Profile')),
            );
        })->view,
        390,
        844,
    );
    $h->rt->touch = true;
    $h->frame();
    check($h->byText('Login Page') !== null, 'login ScrollView shows first');
    $h->clickText('Sign In');
    $h->frame();
    check(
        $loggedIn && $h->byText('Welcome Home') !== null,
        'switching to TabView at the same position succeeds without state collision',
    );

    // 4. Custom-label Button with frame(maxWidth: INF) stretches across the parent and its inner card fills it.
    $cardClicked = 0;
    $h = new Headless(
        Content::view(function () use (&$cardClicked) {
            return VStack()(
                Button(
                    action: function () use (&$cardClicked) {
                        $cardClicked++;
                    },
                    label: VStack(alignment: \HorizontalAlignment::leading)(
                        Text('Full Width Card'),
                    )
                        ->padding(12)
                        ->frame(maxWidth: INF, alignment: \Alignment::leading)
                        ->background(\Color::secondarySystemBackground),
                )->buttonStyle(\ButtonStyle::plain),
            )
                ->padding(16);
        })->view,
        390,
        844,
    );
    $h->frame();
    $btnNode = $h->root->kids[0]->kids[0];
    $cardNode = $btnNode->kids[0];
    $br = $h->rect($btnNode);
    same(
        [358.0, 358.0],
        [$br[2], $h->rect($cardNode)[2]],
        'both the Button and its inner card stretch across the 358 pt width',
    );
    $h->click($br[0] + $br[2] - 10, $br[1] + ($br[3] / 2)); // click near the trailing edge of the card, far from the text
    same(1, $cardClicked, 'clicking the stretched trailing area of the custom Button triggers its action');

    // 5. LazyVGrid with GridItem::flexible() and GridItem::fixed(), and clickable custom Buttons.
    $gridClicks = [];
    $h = new Headless(
        Content::view(function () use (&$gridClicks) {
            return ScrollView()(
                LazyVGrid(columns: [\GridItem::fixed(100), \GridItem::flexible()], spacing: 10)(
                    Each(['A', 'B', 'C', 'D'])(function (string $s) use (&$gridClicks) {
                        return Button(action: function () use (&$gridClicks, $s) {
                            $gridClicks[] = $s;
                        }, label: VStack()(Text("Item $s"))->padding(8)->frame(maxWidth: INF))->buttonStyle(\ButtonStyle::plain);
                    }),
                )
                    ->padding(10),
            );
        })->view,
        390,
        844,
    );
    $h->frame();
    $gridNode = $h->root->kids[0]->kids[0];
    same(
        [100.0, 260.0],
        [$h->rect($gridNode->kids[0])[2], $h->rect($gridNode->kids[1])[2]],
        'GridItem::fixed(100) and GridItem::flexible() size columns to 100 and 260',
    );
    $h->clickText('Item A');
    $h->clickText('Item D');
    same(['A', 'D'], $gridClicks, 'Buttons inside LazyVGrid fire their actions on click');

    // 6. TabView follows ->tint() and hides the floating tab bar when a pushed page sets toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::tabBar).
    $activeTab = 'home';
    $navPath = new \NavigationPath();
    $h = new Headless(
        Content::view(function () use (&$activeTab, $navPath) {
            return TabView(selection: $activeTab)(
                Tab('Home', systemImage: 'house', value: 'home')(
                    NavigationStack(path: $navPath)(
                        VStack()(
                            Text('Root Page'),
                            NavigationLink('Go Detail', value: '/detail'),
                        )->navigationTitle('Home'),
                    )
                        ->navigationDestination(for: '/detail', destination: fn() => VStack()(Text('Detail Page'))
                            ->navigationTitle('Detail')
                            ->toolbarVisibility(\Visibility::hidden, for: \ToolbarPlacement::tabBar)),
                ),
                Tab('Settings', systemImage: 'gearshape', value: 'settings')(Text('Settings Page')),
            )->tint(\Color::orange);
        })->view,
        390,
        844,
    );
    $h->rt->touch = true;
    $h->frame();
    $tabHome = null;
    $findTab = static function (\MyPHP\UI\Node $n) use (&$findTab, &$tabHome): void {
        if (($n->kind === \MyPHP\UI\Node::RICH ? $n->plainText() : $n->text) === 'Home' && $n->fontSize == 10.0) {
            $tabHome = $n;
        }
        foreach ($n->kids as $k) {
            $findTab($k);
        }
    };
    $findTab($h->root);
    $findTab = null;
    same(
        \Color::orange->resolve($h->theme),
        $tabHome?->fg,
        'TabView tab bar uses the ->tint() color for the selected tab',
    );
    $h->clickText('Go Detail');
    $h->frame(2);
    check(
        $h->byText('Detail Page') !== null && $h->byText('Settings') === null,
        'pushed page with toolbarVisibility(hidden, tabBar) hides the floating tab bar',
    );

    // 7. LinearGradient, VerticalAlignment::firstTextBaseline, and Toggle with ?bool null binding.
    $nullableOn = null;
    $h = new Headless(
        Content::view(function () use (&$nullableOn) {
            return VStack()(
                LinearGradient(
                    colors: [\Color::blue, \Color::purple],
                    startPoint: \UnitPoint::topLeading,
                    endPoint: \UnitPoint::bottomTrailing,
                )
                    ->frame(height: 40),
                HStack(alignment: \VerticalAlignment::firstTextBaseline)(
                    Text('Title')->font(\Font::title),
                    Text('subtitle')->font(\Font::caption),
                ),
                Toggle('Allow', isOn: $nullableOn),
            );
        })->view,
        390,
        844,
    );
    $h->frame();
    same(false, $nullableOn, 'Toggle initializes a null binding to false');
    check(
        $h->root->kids[0]->kids[0]->gradient !== null
        || ($h->root->kids[0]->kids[0]->kids[0]->gradient ?? null) !== null,
        'LinearGradient sets a linearGradient on its node',
    );

    check(
        !\MyPHP\Native\iOS::share('') && !\MyPHP\Native\iOS::share("a\0b"),
        'empty and truncated shares refused before FFI',
    );

    // 7b. SwiftUI Grid/GridRow, RadialGradient, AngularGradient, ContentUnavailableView, ShareLink, PhotosPicker, EmptyView, interactiveDismissDisabled, URLSession/URLRequest.
    $sheetOpen = false;
    $photoChosen = null;
    $h = new Headless(
        Content::view(function () use (&$sheetOpen, &$photoChosen) {
            return VStack()(
                Grid(horizontalSpacing: 10, verticalSpacing: 6)(
                    GridRow()(Text('K1'), Text('V1')),
                    GridRow()(Text('Span2')->gridCellColumns(2)),
                ),
                RadialGradient(colors: [\Color::red, \Color::blue])->frame(height: 20),
                AngularGradient(colors: [\Color::green, \Color::yellow])->frame(height: 20),
                ContentUnavailableView('No Items', systemImage: 'tray', description: 'Add an item to begin.')(
                    Button('Create', action: function () use (&$sheetOpen) {
                        $sheetOpen = true;
                    }),
                ),
                ShareLink('https://myphp.ai', title: 'Share Site'),
                PhotosPicker('Pick Photo', selection: $photoChosen),
                EmptyView(),
            )->sheet(isPresented: $sheetOpen, content: fn() => Text('Locked Sheet')->interactiveDismissDisabled(true));
        })->view,
        390,
        844,
    );
    $h->rt->touch = true;
    $h->frame();
    check($h->byText('K1') !== null && $h->byText('Span2') !== null, 'Grid and GridRow render cells');
    check(
        $h->byText('No Items') !== null && $h->byText('Add an item to begin.') !== null,
        'ContentUnavailableView renders title and description',
    );
    $h->clickText('Create');
    $h->frame(2);
    check($sheetOpen && $h->byText('Locked Sheet') !== null, 'sheet opens');
    $h->escape();
    $h->frame();
    check($sheetOpen, 'interactiveDismissDisabled(true) prevents Escape / background tap dismissal');

    $req = new \URLRequest('https://api.example.com/v1/items', 'POST', body: [
        'name' => 'demo',
    ])->setBearerToken('tok123');
    same(
        ['POST', 'Bearer tok123', 'application/json', '{"name":"demo"}'],
        [
            $req->httpMethod,
            $req->value('authorization'),
            $req->value('content-type'),
            $req->httpBody,
        ],
        'URLRequest configures method, Bearer token and JSON body',
    );
    $hydrated = \URLSession::hydrate(new class {
        public int $id = 0;
        public string $title = '';
    }::class, ['id' => 7, 'title' => 'Book']);
    same(
        [7, 'Book'],
        [$hydrated->id, $hydrated->title],
        'URLSession::hydrate maps associative array to object properties',
    );

    // 8. Android AES-256-GCM Secrets store.
    $sec = new AndroidSecrets();
    $sec->setSecret('myphp.test', 'token', 'secret-value-123');
    same('secret-value-123', $sec->secret('myphp.test', 'token'), 'Android Secrets encrypts and reads back the secret');
    $sec->deleteSecret('myphp.test', 'token');
    $notFound = false;
    try {
        $sec->secret('myphp.test', 'token');
    } catch (SecretNotFound) {
        $notFound = true;
    }
    check($notFound, 'deleted Android secret throws SecretNotFound');

    // 7c. TabViewStyle::page, VSplitView, FlowLayout, ViewThatFits, OutlineGroup, ControlGroup, redacted, TextField mobile modifiers.
    $pageIdx = 0;
    $tfVal = '';
    $treeData = [
        [
            'id' => 'root1',
            'name' => 'Folder A',
            'children' => [
                ['id' => 'leaf1', 'name' => 'File 1.txt', 'children' => []],
            ],
        ],
    ];
    $h = new Headless(
        Content::view(function () use (&$pageIdx, &$tfVal, $treeData) {
            return VStack()(
                TabView($pageIdx)(
                    Tab('First', value: 0)(Text('Page One')),
                    Tab('Second', value: 1)(Text('Page Two')),
                )
                    ->tabViewStyle(\TabViewStyle::page(\PageIndexDisplayMode::always))
                    ->frame(height: 120),
                VSplitView()(
                    Text('TopPane')->frame(idealHeight: 60),
                    Text('BottomPane'),
                )->frame(height: 120),
                FlowLayout(spacing: 6)(Text('TagA'), Text('TagB')),
                ViewThatFits()(
                    Text('WideCandidate')->frame(width: 900),
                    Text('CompactFallback')->frame(width: 100),
                ),
                OutlineGroup($treeData, children: 'children', id: 'id')(fn(array $it) => Text($it['name'])),
                ControlGroup('Actions')(Button('Act1', action: fn() => null), Button('Act2', action: fn() => null)),
                Text('SecretPlaceholder')->redacted(\RedactionReasons::placeholder)->fixedSize(),
                TextField('Email', text: $tfVal)
                    ->keyboardType(\KeyboardType::emailAddress)
                    ->textContentType(\TextContentType::emailAddress)
                    ->submitLabel(\SubmitLabel::done)
                    ->textInputAutocapitalization(\TextInputAutocapitalization::never)
                    ->autocorrectionDisabled(),
            );
        })->view,
        390,
        844,
    );
    $h->rt->touch = true;
    $h->frame(2);
    check($h->byText('Page One') !== null, 'TabViewStyle::page renders active page');
    check(
        $h->byText('TopPane') !== null && $h->byText('BottomPane') !== null,
        'VSplitView renders top and bottom panes',
    );
    check($h->byText('TagA') !== null && $h->byText('TagB') !== null, 'FlowLayout renders wrapping tags');
    check($h->byText('CompactFallback') !== null, 'ViewThatFits selects candidate that fits container width');
    check($h->byText('Folder A') !== null, 'OutlineGroup renders branch');
    check($h->byText('Act1') !== null, 'ControlGroup renders grouped buttons');

    $accSel = 'sec1';
    $hAcc = new Headless(
        Content::view(function () use (&$accSel) {
            return VStack()(
                Accordion(selection: $accSel)(
                    DisclosureGroup('Sec 1')(Text('Body 1'))->tag('sec1'),
                    DisclosureGroup('Sec 2')(Text('Body 2'))->tag('sec2'),
                ),
                ZoomableView()(Text('ZoomableContent'))
                    ->gesture(MagnifyGesture()->onChanged(fn($v) => null))
                    ->gesture(RotateGesture()->onChanged(fn($v) => null)),
            );
        })->view,
        390,
        844,
    );
    $hAcc->frame();
    check($hAcc->byText('Sec 1') !== null && $hAcc->byText('Body 1') !== null, 'Accordion renders open section');
    check($hAcc->byText('ZoomableContent') !== null, 'ZoomableView renders content');

    // 8b. Build script, cold-start whenReady (#27), hardware keyboard (#10), log filter (#11) & DatePicker docs (#18).
    $buildIosSh = (string) file_get_contents(__DIR__ . '/../scripts/build-ios-php.sh');
    $wrapper = new \ReflectionClass(\MyPHP\Window::class)->newInstanceWithoutConstructor();
    $host = new Headless(fn() => Button('Action'));
    $host->rt->touch = true;
    $host->frame();
    $pointer = $host->input;
    new \ReflectionProperty($wrapper, 'input')->setValue($wrapper, $pointer);
    new \ReflectionProperty($wrapper, 'runtime')->setValue($wrapper, $host->rt);
    $pad = new \ReflectionClass(\MyPHP\Platform\iOS\Window::class)->newInstanceWithoutConstructor();
    new \ReflectionProperty($pad, 'w')->setValue($pad, $wrapper);
    new \ReflectionProperty($pad, 'asked')->setValue($pad, true);
    $pad->onTouch(8, 30, 40);
    same(
        [30.0, 40.0, true],
        [$pointer->mouseX, $pointer->mouseY, $pointer->mouseInside],
        'pointer enters without a click',
    );
    $pad->onTouch(10, 30, 40);
    $pad->onTouch(11, 0, -18);
    $pad->onTouch(11, 0, -2);
    $pad->onTouch(12, 48, 51);
    $pad->onTouch(11, 0, -5);
    same(
        [['scroll', 30.0, 40.0, 0.0, -20.0, true, false], ['scrollEnd', 30.0, 40.0]],
        $pointer->events,
        'one wheel origin; late movement ignored',
    );
    $pad->onTouch(9, 30, 40);
    check(!$pointer->mouseInside, 'hover ended');
    $pointer->events = [];
    foreach ([4 => 1, 5 => 4, 6 => 8, 7 => 16] as $type => $phase) {
        $pad->onTouch($type, 12, 14, 1.25, 0.5);
        same(
            ['magnify', 12.0, 14.0, 0.25, $phase, 0.5],
            array_pop($pointer->events),
            'pinch cannot be a wheel or hover',
        );
    }
    $pad->onTouch(10, 90, 100);
    $pad->onTouch(4, 1, 2, 1.0, 1.0);
    $pad->onTouch(8, 30, 40);
    $pad->onTouch(7, 1, 2, 1.0, 1.1);
    $pad->onTouch(11, 0, -12);
    $pad->onTouch(12, 50, 60);
    same(
        [
            ['magnify', 1.0, 2.0, 0.0, 1, 1.0],
            ['magnify', 1.0, 2.0, 0.0, 16, 1.1],
            ['scroll', 90.0, 100.0, 0.0, -12.0, true, false],
            ['scrollEnd', 90.0, 100.0],
        ],
        $pointer->events,
        'pinch cancellation and hover do not overwrite the wheel anchor',
    );
    $pad->onTouch(13, 30, 40);
    $pad->onTouch(15, 30, 40);
    check(!$host->rt->touchMode && $host->input->mouseInside, 'indirect click preserves the pointer');
    $pad->onTouch(0, 30, 40);
    $pad->onTouch(2, 30, 40);
    check($host->rt->touchMode && !$host->input->mouseInside, 'a finger takes over and leaves no pointer at lift');
    $pad->onTouch(8, 30, 40);
    check(
        !$host->rt->touchMode && $host->input->mouseInside && $host->rt->touch,
        'hover resumes in the same touch window',
    );
    $mainM = (string) file_get_contents(__DIR__ . '/../src/Platform/iOS/launcher/main.m');
    check(
        str_contains($mainM, 'touch.type == UITouchTypeIndirectPointer) phase += 13')
        && substr_count($mainM, '[self myphpContact:t phase:') === 4,
        'all UIKit contact phases preserve an indirect source',
    );
    check(
        str_contains($mainM, 'touch_queue[last].type == 8)')
        && str_contains($mainM, 'push_touch_event(self.host, inside ? 8 : 9,')
        && str_contains($mainM, 'push_touch_event(self.host, 10, p.x, p.y,')
        && str_contains($mainM, 'push_touch_event(self.host, 11, delta.x, delta.y,')
        && str_contains($mainM, 'push_touch_event(self.host, 12, p.x, p.y,')
        && str_contains(
            $mainM,
            'push_touch_event(self.host, type, p.x, p.y, NSProcessInfo.processInfo.systemUptime, pinch.scale)',
        )
        && str_contains($mainM, 'touch_queue[host->touch_head].factor = factor;'),
        'each scene queues the pinch scale and coalesces hover only, never a pinch start',
    );
    check(
        str_contains($mainM, 'viewDidLayoutSubviews')
        && str_contains($mainM, 'viewSafeAreaInsetsDidChange')
        && str_contains($mainM, 'view.drawableSize')
        && str_contains($mainM, 'layer.drawableSize = pixels')
        && str_contains($mainM, '@[self.host->view, self.host->over_view]'),
        'paused Metal views update both direct-draw layers on UIKit relayout',
    );
    check(
        str_contains($mainM, 'if (self.host->access_top) return self.host->access_list')
        && strpos($mainM, 'if (self.host->access_top) return self.host->access_list') < strpos(
            $mainM,
            '[all addObject:web]',
        ),
        'modal accessibility scope excludes underlying WebKit pages',
    );
    $iosBackendSrc = (string) file_get_contents(__DIR__ . '/../src/Platform/iOS/Backend.php');
    check(
        str_contains($mainM, 'applicationDidReceiveMemoryWarning:')
        && str_contains($iosBackendSrc, 'App::memoryPressureChanged(\MyPHP\MemoryPressure::Warning)')
        && strpos($iosBackendSrc, 'myphp_ios_poll_page_event') < strpos(
            $iosBackendSrc,
            'myphp_ios_poll_memory_warning',
        ),
        'UIKit warnings reach memory observers after pending page events',
    );
    $appSrc = (string) file_get_contents(__DIR__ . '/../src/App.php');
    $curlLoopSrc = (string) file_get_contents(__DIR__ . '/../src/Native/CurlLoop.php');
    $dateInputDoc = (string) file_get_contents(__DIR__ . '/../docs/ui/date-input.md');
    $binMyphpSrc = (string) file_get_contents(__DIR__ . '/../bin/myphp');
    check(
        str_contains($buildIosSh, '*darwin*'),
        'build-ios-php.sh patches PHP configure for Darwin cross-compile MAP_ANON so OPcache builds from fresh tarball (#1)',
    );
    check(
        strpos($appSrc, 'self::$initialized = true;') < strpos($appSrc, '$b->init('),
        'App::run sets $initialized = true before $b->init() (#27)',
    );
    check(
        str_contains($iosBackendSrc, 'if (!$this->readyCalled && iOS::ffi()->myphp_ios_get_view() !== null)')
        && substr_count($iosBackendSrc, '$this->readyWithScene();') === 2
        && !str_contains(explode('public function run()', $iosBackendSrc)[0], '$this->h->ready()'),
        'iOS Backend calls ready once after the loop starts and the scene exists, including late connections (#27)',
    );
    check(
        str_contains($mainM, 'sceneWillResignActive:')
        && str_contains($mainM, 'sceneDidBecomeActive:')
        && str_contains($mainM, '++g_activity_seen'),
        'iOS delivers every scene activity transition to PHP in order',
    );
    check(
        str_contains($mainM, 'beginBackgroundTaskWithName:')
        && str_contains($mainM, 'endBackgroundTask:task')
        && str_contains($mainM, 'g_resign_generation == generation'),
        'iOS holds a generation-specific background task for resign-active saves',
    );
    check(
        substr_count($mainM, 'nav.download.owner.window.windowScene == scene') === 2
        && str_contains($mainM, '[nav.download leaveScene]')
        && str_contains($mainM, '[nav.download returnToScene]'),
        'WebKit export transitions are scoped to the receiving scene',
    );
    check(
        str_contains($iosBackendSrc, '$this->h->didBecomeActive();')
        && str_contains($iosBackendSrc, '$this->h->didResignActive();')
        && str_contains(
            $iosBackendSrc,
            "finally {\n                    \$f->myphp_ios_finish_resign_active(\$generation);",
        ),
        'iOS dispatches activity callbacks and acknowledges the save even on an exception',
    );
    check(
        str_contains($curlLoopSrc, '!App::isIOS()'),
        'CurlLoop::driven and pump do not recursively spin NSRunLoop on iOS (#27)',
    );
    check(
        str_contains($mainM, 'k.characters') && str_contains($mainM, 'pressesEnded:'),
        'main.m pressesBegan handles plain hardware keyboard characters directly without Simulator screenshot shortcut (#10)',
    );
    // On a device: uname's machine is the model ("iPhone17,1"), not arm64, so ObjC::boot takes the launcher's word; and
    // `myphp run` shows devicectl's --console, stdout and stderr only: what the launcher and PHP say goes there too.
    $objcSrc = (string) file_get_contents(__DIR__ . '/../src/Native/ObjC.php');
    check(
        str_contains($objcSrc, "php_uname('m') !== 'arm64' && !App::isIOS()"),
        'ObjC::boot runs on an iPhone, whose machine is its model, not arm64',
    );
    check(
        str_contains($mainM, 'fprintf(stderr, "%s %s\\n", tag, line);')
        && str_contains($mainM, 'fwrite(str, 1, len, stderr);'),
        'main.m writes its lines and PHP\'s output to stderr too, which devicectl --console shows',
    );
    check(
        !preg_match('/\bos_log(_error)?\(OS_LOG_DEFAULT, "\[myphp-ios\] [A-Z]/', $mainM),
        'main.m: the launcher\'s steps go through myphp_log_line, not os_log alone',
    );
    // The edit menu, as a UITextField's (UIEditMenuInteraction): its commands PHP's field would take, its Paste with the
    // pasteboard read as the user pastes; and the keyboard's text whole (a paste, Writing Tools' rewrite run long).
    $iosFfiSrc = (string) file_get_contents(__DIR__ . '/../src/Native/iOS.php');
    $iosWindowSrc = (string) file_get_contents(__DIR__ . '/../src/Platform/iOS/Window.php');
    check(
        str_contains($mainM, 'char *text; //')
        && str_contains($mainM, '.text = strdup(text ? text : "");')
        && preg_match('/\} MyphpInputEvent;/', $iosFfiSrc) === 1
        && str_contains($iosFfiSrc, "char *text;\n            } MyphpInputEvent;"),
        'the input event\'s text is the launcher\'s strdup, not 255 bytes of it',
    );
    check(str_contains($iosWindowSrc, '$f->myphp_ios_free_string($iev->text);'), 'PHP frees each input event\'s text');
    check(
        str_contains($mainM, '[[UIEditMenuInteraction alloc] initWithDelegate:self]')
        && str_contains($mainM, '- (void)paste:(id)sender {')
        && str_contains($mainM, 'push_input_event(self.host, 6, '),
        'main.m: the edit menu, whose Paste reads the pasteboard as the user pastes',
    );
    check(
        str_contains($iosWindowSrc, "6 => \$this->onEditMenu('paste', \$text)")
        && str_contains($iosWindowSrc, "['edit', \$name, \$pasted]"),
        'iOS Window pastes the text the menu read',
    );
    // Secure entry and the content type changing (a password's field to another): the view becomes first responder again,
    // as the keyboard reads them only then; reloadInputViews alone left the Passwords bar on every field after it.
    check(
        str_contains($mainM, 'BOOL anew = (secure != 0) != host->secure_entry')
        && str_contains($mainM, '[host->view resignFirstResponder];')
        && str_contains($mainM, 'if (host->view && host->wants_keyboard && ![host->view isFirstResponder])'),
        'main.m: a field after a password\'s recycles first responder across a run-loop turn, not the password\'s',
    );
    check(
        str_contains($mainM, 'host->wants_keyboard = 1;')
        && str_contains($mainM, 'myphp_ensure_keyboard_on_main(self.host, YES);')
        && str_contains($mainM, '- (BOOL)isEditable')
        && str_contains($mainM, '- (UIView *)textInputView')
        && str_contains(
            $iosWindowSrc,
            '$this->keyboardVisible = null; // resync keyboard on next frame (re-show on field tap',
        ),
        'iOS keyboard implements iOS 18+ isEditable/textInputView and recycles first responder on tap and sceneDidBecomeActive',
    );
    // Tri-state keyboard sync: after touchesEnded marks state null, losing focus on up (e.g. tapping a back button calling router->back()) still hides the keyboard, while keeping focus re-shows it.
    same(
        [1, 1, 0, -1, -1, 0],
        [
            \MyPHP\Platform\iOS\Window::keyboardAction(false, true),
            \MyPHP\Platform\iOS\Window::keyboardAction(null, true),
            \MyPHP\Platform\iOS\Window::keyboardAction(true, true),
            \MyPHP\Platform\iOS\Window::keyboardAction(true, false),
            \MyPHP\Platform\iOS\Window::keyboardAction(null, false),
            \MyPHP\Platform\iOS\Window::keyboardAction(false, false),
        ],
        'iOS tri-state keyboardAction shows on focus/unknown and hides when focus drops on tap-up',
    );
    // r and R on a device: its bundle cannot be written, so an app myphp run made (MyPHPRun) runs a copy of its PHP in its
    // data, which myphp run changes by devicectl; its log is devicectl's --console, through phoneHot, launched again on R.
    $packageIosSh = (string) file_get_contents(__DIR__ . '/../scripts/package-ios-app.sh');
    check(
        str_contains($mainM, 'objectForInfoDictionaryKey:@"MyPHPRun"')
        && str_contains($mainM, 'stringByAppendingPathComponent:@"myphp-run"]')
        && str_contains($mainM, 'NSApplicationSupportDirectory'),
        'main.m: an app myphp run made for a device runs its PHP from Application Support/myphp-run',
    );
    check(
        str_contains($mainM, 'NSString *appPhp = [root stringByAppendingPathComponent:@"app.php"];')
        && str_contains($mainM, '[[root stringByAppendingPathComponent:@".myphp-reload"] UTF8String]'),
        'main.m: app.php and the hot reload\'s file from the run root',
    );
    check(
        str_contains($packageIosSh, 'if [ "${MYPHP_IOS_RUN:-}" = 1 ]; then')
        && str_contains($packageIosSh, '<key>MyPHPRun</key>'),
        'package-ios-app.sh marks the app myphp run makes for a device',
    );
    check(
        str_contains($binMyphpSrc, "putenv('MYPHP_IOS_RUN=' . (\$targetDev->type === 'device' ? '1' : ''))"),
        'myphp run asks for it on a device only',
    );
    $binMyphpFlat = (string) preg_replace(['/\s+/', '/,\s*\)/'], [' ', ')'], $binMyphpSrc);
    check(
        str_contains($binMyphpFlat, "'--domain-type', 'appDataContainer'")
        && str_contains($binMyphpFlat, '"Library/Application Support/myphp-run/$to"'),
        'phoneSync copies into the run root on a device, where main.m runs it',
    );
    check(
        preg_match(
            "/do \\{\\s*\\\$relaunch = false;\\s*streamLog\\(.*'--console'.*'ios-device', \\\$all, \\\$hot, capture: \\\$trace !== ''\\);\\s*\\} while \\(\\\$relaunch\\);/s",
            $binMyphpFlat,
        ) === 1,
        'myphp run follows a device\'s console through phoneHot (r, R), launching it again on R',
    );
    check(
        str_contains($binMyphpSrc, 'UIEmojiSearchOperations'),
        'bin/myphp filters UIEmojiSearchOperations log noise (#11)',
    );
    check(
        str_contains($dateInputDoc, 'App::region()') && !str_contains($dateInputDoc, 'as en-US writes it'),
        'docs/ui/date-input.md documents regional date formatting (#18)',
    );

    // #28: SVG rasterizer & layer use compact C buffers (FFI) instead of PHP int arrays: a 1206x810 3x Retina SVG uses < 8 MB peak PHP memory.
    $peak0 = memory_get_peak_usage(false);
    $mem0 = memory_get_usage(false);
    $largeDoc = new \MyPHP\UI\Svg\Doc(
        '<svg viewBox="0 0 402 270" xmlns="http://www.w3.org/2000/svg"><rect width="402" height="270" fill="#DDF7F5"/><circle cx="200" cy="135" r="90" fill="#00CAA4"/></svg>',
    );
    $rgbaBytes = $largeDoc->pixelBytes(1206, 810, [0, 0, 0, 1], true);
    $memDelta = memory_get_usage(false) - $mem0;
    unset($rgbaBytes, $largeDoc);
    check(
        $memDelta < (8 * 1024 * 1024),
        '1206x810 SVG pixelBytes allocates < 8 MB on PHP heap (#28): ' . round($memDelta / 1048576, 2) . ' MB',
    );
    $sym1 = \MyPHP\UI\Image::symbol('star.fill', 20.0, 0x00CAA4);
    $sym2 = \MyPHP\UI\Image::symbol('star.fill', 20.0, 0x00CAA4);
    same($sym1->key, $sym2->key, 'Image::symbol caches and reuses the same Image instance across frames');

    // #30: Text foregroundStyle with Color::rgb(x, alpha) / ->opacity(alpha) preserves alpha on the Node.
    $hAlpha = new Headless(
        Content::view(fn() => Text('FadedText')->foregroundStyle(\Color::rgb(0x112233, 0.4)))->view,
        200,
        100,
    );
    $hAlpha->frame();
    $fadedNode = $hAlpha->byText('FadedText');
    check(
        $fadedNode !== null && abs(($fadedNode->ts?->alpha ?? 1.0) - 0.4) < 0.01,
        'Text foregroundStyle preserves ColorValue alpha (#30)',
    );

    // #31: Image::fromBytes dispatches to GdkPixbuf on Linux and WIC on Windows instead of Apple-only CoreImage.
    $imageSrc = (string) file_get_contents(__DIR__ . '/../src/UI/Image.php');
    check(
        str_contains($imageSrc, 'decodeGdkPixbuf') && str_contains($imageSrc, 'decodeWic'),
        'Image::fromBytes supports Linux GdkPixbuf and Windows WIC (#31)',
    );

    check(
        str_contains($mainM, 'web.window == self.window') && str_contains($mainM, 'host->access_queue['),
        'a page and its accessibility actions belong to their window',
    );
    check(
        str_contains($mainM, 'sceneDidDisconnect:')
        && str_contains($mainM, 'removeObjectForKey:@(host->token)')
        && str_contains($mainM, 'host->drop_sequence++'),
        'detach disconnected connections and cancel stale drops',
    );
    check(
        str_contains($mainM, 'push_open_url_event(self.host,') && str_contains($mainM, 'push_touch_event(self.host,'),
        'URL and pointer events originate from their own UIKit delegate',
    );
    check(
        str_contains($mainM, 'UIView *surface = g_navigation[@(page_id)].historyViewport ?: wv;'),
        'attach an isolated page with its history wrapper, not just the inner WKWebView',
    );

    // 9. iOS bundle layout and Unsupported guardrails.
    $tmp = sys_get_temp_dir() . '/myphp-ios-bundle-' . bin2hex(random_bytes(4)) . '.app';
    mkdir($tmp, 0755, true);
    file_put_contents("$tmp/Info.plist", \MyPHP\Native\Build\Bundle::xml([
        'CFBundleName' => 'PhoneDemo',
        'CFBundleIdentifier' => 'com.example.phonedemo',
        'CFBundleShortVersionString' => '2.4.0',
        'CFBundleVersion' => '2.4.0',
        'CFBundleExecutable' => 'PhoneDemo',
        'MyPHPProduction' => true,
    ]));

    $refLaunched = new \ReflectionProperty(Bundle::class, 'launched');
    $refInfo = new \ReflectionProperty(Bundle::class, 'info');
    $prevLaunched = $refLaunched->getValue();
    $prevInfo = $refInfo->getValue();
    $prevPlatform = getenv('MYPHP_PLATFORM');

    try {
        putenv('MYPHP_PLATFORM=ios');
        $refLaunched->setValue(null, $tmp);
        $refInfo->setValue(null, null);

        same(true, App::isIOS(), 'MYPHP_PLATFORM=ios marks the iOS runtime');
        same($tmp, Bundle::path(), 'the bundle path');
        same($tmp, Bundle::resources(), 'on iOS the resources sit in the bundle root');
        same($tmp, App::path(PathName::Resources), 'App::path(Resources) is the iOS bundle root');
        same('2.4.0', App::version(), 'App::version() reads <bundle>/Info.plist on iOS');
        same(["$tmp/PhoneDemo"], Bundle::command(), 'Bundle::command() points to <bundle>/<Executable> on iOS');
        same(false, App::isDev(), 'MyPHPProduction in <bundle>/Info.plist turns App::isDev() off');

        $menuWas = App::menu();
        $phoneMenu = new Menu([new MenuItem('File')]);
        check(
            !$throwsUnsupported(fn() => App::setMenu($phoneMenu)),
            'App::setMenu is no error on iOS: an app sets its menus on every platform, as SwiftUI\'s commands, which an iPhone does not show',
        );
        same($phoneMenu, App::menu(), 'and keeps the menu set');
        if ($menuWas !== null) {
            App::setMenu($menuWas);
        } else {
            new \ReflectionProperty(App::class, 'menu')->setValue(null, null);
        }
        same(null, Menu::default(), 'Menu::default() is null on iOS');
        check($throwsUnsupported(fn() => Dock::setMenu(new Menu())), 'Dock::setMenu throws Unsupported on iOS');
        check($throwsUnsupported(fn() => Dock::hide()), 'Dock::hide throws Unsupported on iOS');
        check($throwsUnsupported(fn() => Dock::show()), 'Dock::show throws Unsupported on iOS');

        $b = new Backend(new AppHandler());
        same('ios/metal', $b->name(), 'Backend::name()');
        check($throwsUnsupported(fn() => $b->popupMenu(
            new Menu()->snapshot(),
            null,
            null,
        )), 'Backend::popupMenu throws Unsupported on iOS');
        check($throwsUnsupported(fn() => $b->newTray(new class implements \MyPHP\Platform\TrayHandler {
            public function clicked(): void {}

            public function rightClicked(): void {}

            public function appearanceChanged(): void {}
        })), 'Backend::newTray throws Unsupported on iOS');
        check($throwsUnsupported(
            fn() => $b->registerHotkey(1, 'CmdOrCtrl+K'),
        ), 'Backend::registerHotkey throws Unsupported on iOS');

        $app = $b->app();
        check($throwsUnsupported(fn() => $app->setBadge('1')), 'AppController::setBadge throws Unsupported on iOS');
        check($throwsUnsupported(fn() => $app->badge()), 'AppController::badge throws Unsupported on iOS');
        check($throwsUnsupported(fn() => $app->bounce(false)), 'AppController::bounce throws Unsupported on iOS');
        check($throwsUnsupported(
            fn() => $app->cancelBounce(0),
        ), 'AppController::cancelBounce throws Unsupported on iOS');
        check($throwsUnsupported(
            fn() => $app->setDockIcon(''),
        ), 'AppController::setDockIcon throws Unsupported on iOS');
        check($throwsUnsupported(
            fn() => $app->setDockMenu(null),
        ), 'AppController::setDockMenu throws Unsupported on iOS');
        check($throwsUnsupported(fn() => $app->showAboutPanel(
            new AboutPanelOptions(),
        )), 'AppController::showAboutPanel throws Unsupported on iOS');

        $dialogs = $b->dialogs();
        try {
            $dialogs->prompt(null, 'Name', '');
            check(false, 'a prompt must have a task');
        } catch (\LogicException $e) {
            check(str_contains($e->getMessage(), 'App::go'), 'iOS prompts cannot block a UI callback');
        }
        check($throwsUnsupported(
            fn() => $dialogs->login(null, 'Sign in', '', '', ''),
        ), 'Dialog::login throws Unsupported on iOS');
        check($throwsUnsupported(fn() => $dialogs->save(
            new SaveDialogOptions(),
        )), 'Dialog::save throws Unsupported on iOS');
        check($throwsUnsupported(fn() => $dialogs->open(
            new OpenDialogOptions(directory: true),
        )), 'Dialog::open(directory: true) throws Unsupported on iOS');
        if (PHP_OS_FAMILY === 'Darwin') {
            \MyPHP\Native\ObjC::boot(['Foundation']);
            $langs = $app->preferredLanguages();
            check(
                $langs !== [] && is_string($langs[0]) && $langs[0] !== '',
                'AppController::preferredLanguages reads NSLocale/AppleLanguages',
            );
            $region = $app->region();
            check(
                $region->locale !== '' && in_array($region->hourCycle, [12, 24], true),
                'AppController::region reads NSLocale/NSCalendar',
            );
        }
    } finally {
        $refLaunched->setValue(null, $prevLaunched);
        $refInfo->setValue(null, $prevInfo);
        putenv($prevPlatform === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$prevPlatform");
        @unlink("$tmp/Info.plist");
        @rmdir($tmp);
    }
})();
