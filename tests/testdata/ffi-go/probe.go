// Test-only cgo computation. No PHP callback or address crosses into Go.
package main

import "C"

//export myphp_probe_double
func myphp_probe_double(value C.int) C.int {
	return value * 2
}

func main() {}
