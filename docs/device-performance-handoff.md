# MyPHP 真机性能诊断：实施交接

**状态：桌面、手机诊断包和离线报告已实现；iOS 模拟器已实测，实体设备待验收。** 优先服务 AI 自动复现、定位、修改和复测；保留现有 Inspector，独立可视化面板暂缓。本文仅供仓库内部交接。首期不重编 PHP Runtime，也不依赖 JIT。

先读 [`myphp profile`](cli.md#myphp-profile) 和[实测记录](architecture.md#native-frame-traces-for-agents)。`MYPHP_FRAME_TRACE` 在开发进程创建首个窗口前显式开启，`MYPHP_FRAME ` 事件通过 INFO 日志输出。`drawOnly` 和 `throughCallback` 不能混算。刷新预算目前由分析端指定；没有可靠信息时保持 null。Android 的回调在 `eglSwapBuffers` 尝试之后，失败也可到达；iOS 在 Metal render 及原生控件放置之后。两端 `displayRate()` 都可能只是固定的 120，不能当实测刷新率。源码检查不等于真机跑通。

## Android：惯性与误触复测（2.3.12）

真人复测：轻划自然，快速甩动不再慢半拍，刹停和反向正常；从静止快速甩动仍会顿一下。抬手首次越界和按停惯性误点修复后，真人复测未再误入详情，普通点击正常。下一轮从静止直接甩动约 160 ms，重点看起拖和松手前后的呈现与位移，不要用长拖末尾的甩动替代。见[短甩记录](architecture.md#catching-a-fling-and-testing-a-short-flick)。另一台设备的慢拖抖动和反向流畅度反馈单独验收，不跨机型套用结果。新启动器用纳秒传递帧时间，必须整包重打。脚本已验证惯性时长和逐帧位移改善；起拖卡顿仍可复现，快速松手的偶发大步仍需定位。见[惯性测量](architecture.md#android-fling-motion-after-2311)。

## Android：持续拖动与松手惯性（2.3.11）

本轮真人反馈：慢拖不再抖动，按住反向跟手；松手滑行仍不如对照流畅。下一轮先用 2.3.11 普通包复测惯性，分开检查首帧交接、匀速段和接近停止时的位移与呈现间隔。以下为阶段记录，脚本结果不能代替真人反馈。

**先测普通包，不要先改代码。** `v2.3.9` 是早期实验基线。第 18 轮只改了 `Window::onTouch()` 越界位移；第 19 轮在此基础上让 MOVE 和绘制共用 Java `Choreographer`。两轮都收到“不跟手”的真机反馈。主机识别器测试和模拟回调测试只能证明局部行为，不能证明产品改善。新旧 launcher、Java Activity 与 PHP FFI 不能混用，必须整包重建；不需重编 PHP Runtime。

1. 同机先核对前台包名、实际显示模式和刷新周期。确认目标是内容 `SurfaceView` 的缓冲图层，而非启动图、Activity 外壳或窗口装饰。参考应用与 MyPHP 交替运行，固定数据、位置、缓存和温度条件。分别测静止起拖、持续匀速拖动、按住反向和松手惯性。每种至少三对；手指输入与脚本注入分组。
2. 先用系统跟踪查主线程何时收到批量输入、何时运行帧回调、提交缓冲，以及目标图层实际何时呈现。检查 Perfetto 数据源和轨道覆盖，部分系统不提供 SurfaceView 的 FrameTimeline。`gfxinfo`、窗口帧率、交换返回时间都不能替代目标图层的呈现。按连续活动区间统计相邻有效呈现时间差，报告样本数、P50/P95/P99、长间隔及缺失，不把停手时间算掉帧。
3. 再用相同源码的开发包采集 `--frame-trace` 并离线 `profile --frames`。`scrollFirst` 从非零输入开始，而非触摸采样开始。对比 `scrollLater` 的 `drawNs`、`threadCpuNs`（如有）与 `submitNs`。要区分 GL 调用与交换，检查 `Platform/Android/Window.php` 的 `drawFrame()` / `lastDraw()`，不能把两者之和当作 GPU 时间。
4. 若缺少可关联的输入或呈现时间，明确写“未测得”。记录时钟、精度、图层、帧标识和匹配范围；只有同一时间基准且能匹配消费该输入的帧时才计算输入到呈现延迟。不要跨轮按序号配对，不要把相邻时间戳直接相减。优先在框架补充可关闭的诊断与机器可读报告，再单变量修改并用普通包复测。

真机补测：诊断包在三个预热后的 120 Hz 课程列表拖动窗口，84 个 EGL 呈现时间全部与目标内容图层的 SurfaceFlinger 时间戳相同。PHP 绘制列表阶段 P50 为 11.37 ms，CPU 调 GLES 为 0.28 ms，交换为 0.38 ms。主要成本定位到交换前的 PHP 路径；入队 MOVE 和呈现时序仍不是触摸到内容位移的因果延迟。见[分段与真机记录](architecture.md#android-frame-stages-and-egl-timestamps)。

下一轮发现持续 MOVE 会把已被滚动接管的手指重新标成悬停，关闭现成的行复用。清除这个状态后，三个普通包配对的实际呈现 P50 从 16.65 ms 降到 8.33 ms，P95 仍约 16.65 ms。交换的额外等待主要落在 `queueBuffer`；真人跟手度和尾部还需继续测。见[滚动接管和行复用](architecture.md#android-scroll-ownership-and-row-reuse)。

进一步优化：Android GLES 首个可见的不透明、像素对齐的纯色背景改为在原边界内清屏；重打 APK，同步 `gl_bridge.c`。120 Hz 普通包持续上拖三对，长间隔（>12.5 ms）40/89 → 33/100，慢拖六对 83/181 → 71/193；慢拖仍有一轮退步，P95 未降。下一步查阴影的重复计算，以及位移与呈现周期不匹配。**不要用 `ListState::extent()` 相减代替内容位移**：估算行高会在跨行时产生几百像素的假跳变。用同一内容的绘制坐标和 EGL 呈现 ID 复核。见[背景绘制与位移复测](architecture.md#android-gles-background-and-motion-check)。

最新进展：保留 GLES 全精度外阴影复用、松手与惯性首帧的懒加载描述复用、持续惯性提前预约下一帧。撤回性能提示和手指按住时的额外预约。固定时间手势三组三方交替，625 次 MOVE / 2.50 秒；惯性 UP +45–310 ms 的长间隔由 41/45 降到 1/92，对照 0/92。起拖 DOWN +120–300 ms 仍为 21/34，对照 9/47；持续上拖和反向仍偶有跨拍。下一轮优先查起拖前几帧、真人跟手和反向尾部。不要用逐事件同步等待的注入方法做横向对照，实测同样步数的手势时长差近一倍。见[阴影与惯性记录](architecture.md#android-outer-shadow-reuse-and-fling-scheduling)。

排查入口：`MyphpActivity.onTouchEvent/postFrame` → `myphp_launcher.c` 的 `enqueue/ui_turn/nativeFrame` → `PhoneHost::turn` → `Android\Backend::step` → `Android\Window::onTouch/onFrame/drawFrame` → `Native\Gl` → `eglSwapBuffers` → 系统合成。检查同一刷新周期内先后次序、连续反向时输入合并与实际内容位移；分别验证延迟和帧间隔，不预设是 CPU 还是 GPU。另见 [Android 帧调度记录](architecture.md#android-batched-input-and-frame-order)。

## M13：真实应用复测

[LogView 查找](architecture.md#logview-find-and-retest)已完成桌面实测、源码优化、状态和截图验收及关闭探针复测。五组配对均改善，不代表预算达标。至此首期桌面诊断流程已验证；下述真机验收仍独立待办。

## M12：多轮复测

[桌面多轮复测](cli.md#repeated-diagnostics)支持同版本重复及两版本交替运行。查看 `series.json` 的 `runs`、`screenshotsCompared`、`signals`、`metrics` 和 `retest`。不要拿子目录相对首次运行的差值当同轮差值，也不能把桌面离屏复测当成真机帧率验收。手机端未接入场景回放。

## M11：诊断清单

[离线排查](cli.md#diagnose-a-profile)可读取单会话帧报告（包括由设备日志生成的报告），也可读取桌面分轮诊断目录。先检查采集完整性、范围和覆盖情况。`newSignal` 仅代表分组内新出现的现象，不能据此断言掉帧、泄漏或确认优化。分析已有报告不需要设备，也不能代替真机采集验收。

## M10：操作区间

[命名区间](automation.md#profile-one-operation)只采集两条标记之间的绘制、CPU 样本和新发起的请求；内存追踪从启动开始，默认在区间两端采集快照。状态断言和指定的截图仍覆盖准备及收尾步骤。`profile --compare` 拒绝跨区间混比。仅实测桌面 macOS，不是手机输入到呈现延迟。

## M9：桌面分轮诊断

[分轮回放](cli.md#isolated-diagnostics)在各自独立的开发进程中依次采集帧、内存、HTTP 和可选 CPU。只在帧轮截图；每轮重放动作和状态断言。`--sources` 授权非帧轮记录项目内相对位置。先读 `diagnostics.json` 核对轮次状态、覆盖范围和差值，再看原始报告。不要把 CPU 采样上限前的热点当作整段执行结果，也不要按序号跨进程归因。手机不支持此命令。

## M8：桌面场景回放

[JSON 场景](automation.md#desktop-scenarios)在桌面启动开发应用，通过现有 Automation 操作原生窗口，校验状态和可选截图，生成详细帧报告。macOS 已实测；不支持直接驱动手机。`throughSeq` 只表示本步骤结束时观察到的进程序号，不能认定该帧一定由该操作触发。不要混合离屏绘制和呈现回调数据。

## M7：离线报告对比

用 `myphp profile --compare before.json after.json` [对比同类报告](cli.md#compare-two-profile-reports)。帧采集两次均使用 `--frames` 生成报告；不同会话默认不配对，确认场景顺序一致后才加 `--by-order`。设备、脚本、源码版本和截图另行记录，不能从组名推断。前后台切换可能导致采集提前结束，先看 `complete`、各组 `flags` 和实际样本数。退出码 0 不等于性能改善。

## M6.2：Metal 命令缓冲区执行时间

macOS 帧采集另设 `MYPHP_FRAME_GPU=1`；iOS 开发包加 `--frame-gpu`。按[指南](cli.md#metal-gpu-execution)检查 `complete` 和 `groups[].gpu.statuses`，同组按 `seq` 关联 CPU 阶段。已实测 Mac 和 iPhone 17 模拟器。真机仍需验证时间戳可用性、前后台切换与采集开销。仅主 UI 命令缓冲区，不是屏幕呈现或整机 GPU 利用率。其他后端尚未接入。

## M6.1：PHP CPU 调用树

[开发机 CLI 探针](cli.md#php-cpu-call-trees)只在显式加载时采集。macOS 已验证，未打入桌面或手机 Runtime。按线程 CPU 时钟、PHP 用户函数边界取样，不是全栈定时中断或逐函数计时。不要在原生 UI 进程用 PCNTL 异步回溯，早期实验曾挂起。GPU 执行与呈现时间仍需另行测量。

## M5：HTTP 请求诊断

[桌面命令与指标](cli.md#http-request-diagnostics)已用本地 HTTP 服务和 macOS 原生事件循环验证。PHP、curl 均按请求启动顺序分配序号，支持并发乱序完成、文件下载和重定向。请求体和解码字节数不代表实际传输流量。只按同一会话内原始 URL 识别重复 GET，不能仅凭重复就删除请求。不包含绕过 `Http::send` 的流量。桌面开关 `MYPHP_HTTP_TRACE` 与 `MYPHP_HTTP_SOURCE` 不会自动传给手机。

## M4：内存快照

[桌面采集与分析](cli.md#memory-snapshots)已通过 macOS 重复导航和故意保留闭包、图片的对照测试。`MYPHP_MEMORY_TRACE` 独立于帧诊断，不能假设手机继承宿主机环境。当前没有为手机打包该开关或验证手机采集。`memory` 检查点同步触发循环回收，不与帧耗时测试混跑。只比较同会话、同状态的样本；存活对象及像素、图集容量不等于完整引用图、进程 RSS 或 GPU 内存。

## M3：手机端实施进度

- [命令和开关](cli.md#capture-a-phone-trace)：`--frame-trace N`（1–600）和可选的 `--frame-views`，运行时采集标准输出，普通开发包不写入配置。模拟器走 `simctl launch --console`，实体 iOS 走 `devicectl --console`，Android 按进程读取 logcat。诊断运行不进行热重载。首次失去活跃状态时提前发出结束标记；`complete=true` 表示收到完整序列，不代表一定达到 `limit`。
- [模拟器证据](architecture.md#phone-frame-capture)：用 `tests/fixtures/frame-trace` 实测 8 次绘制、30 ms 构建延迟，以及切后台后提前结束。Android 仅验证打包、签名、内容与模拟日志解析。无实机证据。
- 实体设备上先复用同一夹具，在构建热点中核对 `main.php` 的 `Computed` 闭包，再测试长路径、多次采集、日志截断及无诊断开关的普通包。布局压力与不同开销对照需要独立场景。

## 已有基础与差距

| 入口 | 已有能力 | 还缺什么 |
|---|---|---|
| `src/UI/Inspector.php`、`src/UI/InspectorPanel.php` | 当前窗口最近帧的构建、布局和绘制统计 | Mac 上接收真机数据、可选中的时间线和阶段详情 |
| `src/UI/FrameStats.php`、`src/Window.php` | `MYPHP_FRAME_STATS` 慢帧文本；以单调时钟累计 build、layout、paint、present 等阶段，记录重建轮数、文字布局和 GC 次数 | 已接入 `FrameTrace`；还要核对各平台回调覆盖和阶段语义 |
| `Window::stat()`、`MYPHP_STATS` | `Frame summary` JSON：绘制速率、CPU 绘制耗时、PHP 堆/分配器、GC、OPcache、JIT | 对齐同一采集会话；汇总数据不能代替逐帧采样 |
| `bin/myphp` 的 `streamLog()`、`logEntry()`、`runCommand()` | Android 日志通道；iOS 真机启动时走 `devicectl --console`。`myphp logs` 目前不能附加到已经运行的实体 iOS 设备 | 已在开发包首个窗口前配置开关；待核对实体设备日志完整性和开销 |

公开参考见 [`inspector.md`](inspector.md#performance-and-issues) 和 [`ui/rendering.md`](ui/rendering.md)。先检查 `Window` 的绘制与 present 回调在 Android、iOS 是否确实触发，再把现有标签用于时间线。现有 `present` 计时不是 GPU 完成时间。

## M1：从真机日志到可复测报告

1. **先接采集，不开新端口。** 复用 `FrameStats` 与现有设备日志，以独立前缀通过 `Logger` 输出单行、有版本号的结构化事件；别解析面向人的慢帧文本。正常构建不采集、不暴露调试连接；诊断包必须显式开启，并在设备端初始化窗口前配置好日志级别。首期不依赖 Wi‑Fi 发现、远程执行或新 SDK。
2. **采集字段保持最小。** 每帧记录会话与窗口标识、帧序号、设备端单调时钟的会话相对时间、总耗时、各阶段耗时、重建轮数、文字布局数和 GC 次数；可用的刷新预算随样本记录。单位写在字段名或协议定义里。没有可靠值时用 `null`，不要填零或硬套 60 Hz。分别标明未归因时间与未采集阶段。Mac 收到日志的时间只用来提示传输滞后，不能用来计算帧耗时。诊断事件不包含应用源码、用户输入、设备标识或绝对路径。
3. **先录制与回放。** 复用 `myphp profile --frames`，按会话、窗口、采集范围分组，检查 `complete` 后再定位耗时阶段。序号缺口、无数据、断连和无法解析的版本都不能补假帧。
4. **保证采集不制造卡顿。** 关闭时不产生额外逐帧事件。开启时使用有界缓冲，在绘制关键路径之外分批写出；不每帧同步写文件，也不因 Mac 端消费慢而阻塞应用。全帧诊断要有明确的短采集窗口；长时间观察可以复用低频摘要。复现用例相同，比较关闭和开启采集的耗时与内存，报告实际数据再定预算。

### 怎么读慢帧

- 能测到的是 **CPU 阶段成本** 和绘制提交路径；不能把绘制次数称为屏幕呈现 FPS，也不能把超过预算的 CPU 样本直接称为实际丢帧。静止时没有绘制是正常的，时间线保留空档。
- GC 次数、文字布局数只是关联线索，不是各自的精确耗时。不要把 GC 或文字布局重复加进阶段总耗时。
- 首期可以定位到阶段，不承诺识别某个 View 或 PHP 函数。GPU 完成/呈现数据、进程 RSS、原生内存和 CPU 调用栈各是独立来源。

## M1 验收清单

- **无头：** 扩展现有 `framestats` / `inspector` 测试；新增事件格式、关闭时无事件、混入普通日志、坏记录、序号缺口、多窗口/重启隔离、有界缓存和阈值/未知预算测试。人工检查录制与回放选中的是同一帧；不把测试统计当作真机数据。
- **Mac 分析：** 用已知输入、故意注入的慢帧和真实应用日志验证阶段定位，再检查动作结果和截图。修改逐帧路径后，跑 `php tests/bench.php`，记录采集关闭时相对于基线的变化。
- **真机：** Android 和 iOS 各找一台正常设备，用开发者测试流程发包。在同一台设备上重复固定交互，分别验证正常帧和结构化重建/布局压力帧；用已知瓶颈确认明细指向对应阶段。记录刷新预算是否可获、设备与 Mac 的端到端延迟、连接中断和恢复、丢样情况，以及采集开关对耗时和内存的影响。至少验证一个普通发行配置不会发送采集事件。远程构建机不做连接设备测试；真机结果由有设备的开发者提供，模拟器不代签。
- **交付：** 在 `docs/development-log.md` 记录实际结果及未验证项。产品指南与中英网站文档在功能落地时同步；本交接文件留在仓库。

## M2：定位到业务代码（桌面首批构建闭包已验证）

`MYPHP_FRAME_VIEWS` 指定源码目录，配合 `MYPHP_FRAME_TRACE` 记录根视图、响应式子视图、列表行、表格单元格和滚动读取器的闭包耗时。[用法](cli.md#locate-expensive-view-builders)与[实测结果](architecture.md#builder-source-attribution)。没有该开关不发送源码位置。真机需要另行验证相对路径和日志长度，不把诊断包的构建目录当作开发机源码目录。

对尚未覆盖的回调，先确认使用场景和测量开销；再评估按平台接入调用采样（例如 iOS Instruments、Android Perfetto 能提供哪些数据）。不把系统采样等同于完整 PHP 调用栈，不把 PHP JIT 当作前提。若将来需要 GPU 呈现/RSS 等原生指标，再为那些指标定义独立来源与时钟关联。

**下一位 Agent 的第一步：** 用现有开发日志通道各取得一份 Android 和实体 iOS 的帧输出，确认设备端开关与回调边界；对比同会话启动日志和分析报告，并检查超限、断连、日志丢失。若设备日志不可靠，先把缺口记录下来，不默默用另一个传输方案替代。
