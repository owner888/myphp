# 编译带专利编解码器的 CEF：交给 Mac mini 上的 agent 执行

**状态：已完成并切换。** 产物已发布至 GitHub Release `cef-158.0.7-codecs-3`（`https://github.com/owner888/myphp/releases/tag/cef-158.0.7-codecs-3`，含 H.264/AAC、`0001-find-scroll-to-match.patch`、`0001-webauthn-runtime-keychain-group.patch`、`0002-password-manager-embedder-hooks.patch` 与 `0002-password-manager-bridge.patch`），并已更新 `src/Native/Build/CefSdk.php` 的下载源与三个 SHA-256 校验值。本文保留为后续版本升级时的增量编译参考。

## 目标

预编译的 CEF 没打开 `proprietary_codecs`，所以 Chromium 网页播不了 H.264/AAC 的 MP4（`canPlayType('video/mp4; codecs="avc1.42E01E"')` 返回 `''`）。现在要做的是用 `scripts/build-cef-codecs.sh` 自己编译 MyPHP 锁定的 CEF 版本，交出 minimal 发行包和几个校验值。

- 版本：`CefSdk::VERSION` = `158.0.7+g8900448+chromium-158.0.8127.108`，分支 8127，提交 `8900448`
- GN 参数：`is_official_build=true proprietary_codecs=true ffmpeg_branding=Chrome`（Chromium 158 在启用 `media_use_ffmpeg` 时拒绝 `proprietary_codecs=true` 搭配 Chromium 品牌 FFmpeg，经开发者确认采用 `ffmpeg_branding=Chrome`）
- 补丁：
  - `scripts/cef-patches/*.patch`：
    - `0001-find-scroll-to-match.patch`（修复查找时不自动滚到匹配处，CEF 32b9e355，#4372）
    - `0002-password-manager-bridge.patch`（注册 `WebContents -> browser_id` 与 `cache_path -> Profile*` 解析器并导出 `myphp_cef_bridge_password_set_callbacks`，不改 CEF C API 哈希）
  - `scripts/chromium-patches/*.patch`：
    - `0001-webauthn-runtime-keychain-group.patch`（macOS WebAuthn Touch ID 运行时从当前 app 代码签名与 Bundle ID 推导 `<TEAM>.<bundleId>.webauthn` 钥匙串访问组，替代 CEF 编译期空 Team ID + `org.chromium.Chromium`）
    - `0002-password-manager-embedder-hooks.patch`（桥接 Alloy 模式 `ChromePasswordManagerClient::PromptUserToSaveOrUpdatePassword`、`NavigateToManagePasswordsPage` 与 `ProfilePasswordStore` 异步读写，用于 `cef-158.0.7-codecs-3`）

## 前提

1. Apple 芯片的 Mac、完整的 Xcode（光有 Command Line Tools 不够）：`xcode-select -p` 应该指向 `/Applications/Xcode.app/...`
2. 构建目录所在的磁盘至少有 150 GB 空闲（默认是 `~/cef-build`）
3. 有 `python3` 和 `git`，并且能访问 `chromium.googlesource.com` 和 `github.com`
4. myphp 已经更新到最新的 `main`，至少包含提交 `ae7f23b5`（构建脚本和补丁）

## 执行

```
cd <myphp 仓库>
git pull
bash scripts/build-cef-codecs.sh 2>&1 | tee ~/cef-build.log
```

- 要跑一整夜：下载 Chromium 源码要几个小时，编译也要几个小时。
- 这台 Mac mini 一直在线、不睡眠，不用 `caffeinate`。如果发现 `pmset -g | grep sleep` 里系统睡眠不是 0，就在命令前加上 `caffeinate -i`。
- 中途断了（网络中断、进程被打断），**用同一条命令重跑就会接着做**，不要删掉构建目录重来。
- 脚本先下载源码（`--no-build`），再打补丁，最后编译并打包（`--force-build --force-distrib`）。补丁已经打过的会显示 `already in ...` 并跳过，这是正常的。

## 规则

- 不要改脚本里的 GN 参数、分支和提交，不要跳过补丁，不要换成别的 CEF 版本。
- 补丁打不上（`does not apply`）、编译报错、提示 SDK 或 Xcode 版本不对，都**停下来报告**：贴出日志里的错误段落，不要自己改 Chromium/CEF 的构建文件来绕过去。
- 不要执行任何 git 操作（commit、push、建分支），不要上传发行包，也不要改 `src/Native/Build/CefSdk.php`。放到哪里下载、怎么改代码由开发者决定。
- 构建目录跑完后保留着，以后加补丁可以增量编译。

## 跑完后核对

假设构建目录是默认的 `~/cef-build`：

```
D=~/cef-build
# 1. 编译参数里确实打开了专利编解码器
grep -E 'proprietary_codecs|is_official_build|ffmpeg_branding' $D/chromium_git/chromium/src/out/Release_GN_arm64/args.gn
# 2. 补丁确实在编译用的源码里
grep -n 'scroll_to_match=\*/true' $D/chromium_git/chromium/src/cef/libcef/browser/browser_host_base.cc
grep -n 'myphp_cef_bridge_password_set_callbacks' $D/chromium_git/chromium/src/cef/libcef/browser/browser_host_base.cc
grep -n 'ResolveTouchIdKeychainAccessGroup' $D/chromium_git/chromium/src/chrome/browser/webauthn/chrome_web_authentication_delegate.cc
grep -n 'myphp_cef_bridge_password_version' $D/chromium_git/chromium/src/chrome/browser/password_manager/chrome_password_manager_client.cc
# 3. 发行包和版本号
ls -l $D/out/
A=$(ls -t $D/out/cef_binary_*_macosarm64_minimal.tar.bz2 | head -1)
mkdir -p $D/check && tar -xjf "$A" -C $D/check
grep CEF_VERSION $D/check/*/include/cef_version.h | head -3
# 4. 三个校验值
shasum -a 256 "$A"
shasum -a 256 "$D/check/"*"/Release/Chromium Embedded Framework.framework/Chromium Embedded Framework"
shasum -a 256 "$D/check/"*"/Release/Chromium Embedded Framework.framework/Libraries/libcef_sandbox.dylib"
```

预期结果：

- `args.gn` 里有 `proprietary_codecs = true`，没有 `ffmpeg_branding = "Chrome"`
- 补丁那一行能找到
- 包名是 `cef_binary_158.0.7+g8900448+chromium-158.0.8127.108_macosarm64_minimal.tar.bz2`，`CEF_VERSION` 和上面的版本号一致

## 交给开发者的内容

1. `~/cef-build.log` 的最后 50 行
2. 上面四步核对的输出
3. 发行包的完整路径和大小
4. 三个 SHA-256 分别对应：
   - 发行包 → `CefSdk::SHA256`
   - Framework 主库 → `LIBRARY_SHA256`
   - `libcef_sandbox.dylib` → `SANDBOX_SHA256`
