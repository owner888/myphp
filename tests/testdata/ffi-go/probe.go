// Test-only C ABI. The callback is borrowed for one synchronous call.
package main

/*
#include "probe.h"
static inline int invoke(probe_callback callback, int value) {
    return callback(value);
}
*/
import "C"
import "runtime"

//export myphp_ext_probe
func myphp_ext_probe(value C.int, callback C.probe_callback) C.int {
	runtime.LockOSThread()
	defer runtime.UnlockOSThread()
	return C.invoke(callback, value*2) + 1
}

func main() {}
