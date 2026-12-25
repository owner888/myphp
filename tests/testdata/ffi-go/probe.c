#include "probe.h"

extern int myphp_probe_double(int value);

#ifdef _WIN32
#include <windows.h>
#endif
int myphp_ext_probe(int value, probe_callback callback) {
#ifdef _WIN32
    // A Go runtime cannot be unloaded while its workers are alive. PHP releases
    // its FFI handle during shutdown, so keep this module until process exit.
    HMODULE module;
    if (!GetModuleHandleExW(GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS | GET_MODULE_HANDLE_EX_FLAG_PIN,
                            (LPCWSTR)&myphp_ext_probe, &module)) return -1;
#endif
    // Re-enter PHP on its original native stack only after the Go call returns.
    int result = myphp_probe_double(value);
    return callback(result) + 1;
}
