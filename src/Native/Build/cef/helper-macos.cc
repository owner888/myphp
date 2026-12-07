// The CEF subprocess entry point for a macOS bundle. No PHP or application
// callbacks run in a renderer, GPU or other CEF helper process.
#include <cstdio>
#include <cstring>
#include <unistd.h>
#include "include/capi/cef_app_capi.h"
#include "include/cef_api_hash.h"
#include "include/cef_sandbox_mac.h"
#include "include/wrapper/cef_library_loader.h"

int main(int argc, char** argv) {
    // Test-only evidence, without printing any profile paths or arguments.
    const char* type = "other";
    for (int i = 1; i < argc; ++i) {
        if (std::strcmp(argv[i], "--type=renderer") == 0) type = "renderer";
        else if (std::strcmp(argv[i], "--type=gpu-process") == 0) type = "gpu-process";
        else if (std::strcmp(argv[i], "--type=utility") == 0) type = "utility";
    }
    CefScopedSandboxContext sandbox;
    if (!sandbox.Initialize(argc, argv)) {
        return 1;
    }
    std::fprintf(stderr, "CEF helper sandbox initializer succeeded: %s pid=%d\n", type, getpid());
    CefScopedLibraryLoader library;
    if (!library.LoadInHelper()) {
        return 1;
    }
    const char* hash = cef_api_hash(CEF_API_VERSION, 0);
    if (!hash || std::strcmp(hash, CEF_API_HASH_PLATFORM) != 0) {
        return 1;
    }
    const cef_main_args_t args = {argc, argv};
    const int result = cef_execute_process(&args, nullptr, nullptr);
    return result < 0 ? 1 : result;
}
