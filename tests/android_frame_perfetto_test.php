<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use FFI;
use MyPHP\Native\Android;
use MyPHP\Platform\Android\FramePerfetto;
use MyPHP\UI\FrameTrace;

if (!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || !shell_exec('command -v cc')) {
    return;
}

(static function (): void {
    $lib = tempnam(sys_get_temp_dir(), 'frame-perfetto-');
    $egl = new \ReflectionProperty(Android::class, 'egl');
    $saved = $egl->getValue();
    try {
        $code = <<<'C'
            #include <stdbool.h>
            #include <stdint.h>
            #include <stdio.h>
            #include <string.h>
            int active, enable_count, disable_count, depth, queries, unavailable;
            char markers[8192];
            bool ATrace_isEnabled(void) { return active != 0; }
            void ATrace_beginSection(const char *name) {
                size_t end = strlen(markers);
                snprintf(markers + end, sizeof(markers) - end, "%s\n", name);
                depth++;
            }
            void ATrace_endSection(void) { depth--; }
            const char *eglQueryString(void *d, int n) {
                return unavailable ? "EGL_ANDROID_get_frame_timestamps_other" : "EGL_KHR_image EGL_ANDROID_get_frame_timestamps";
            }
            unsigned int eglSurfaceAttrib(void *d, void *s, int a, int v) {
                if (a != 0x3430) return 0;
                if (v) enable_count++; else disable_count++;
                return 1;
            }
            int eglGetError(void) { return 0x3000; }
            unsigned int id(void *d, void *s, uint64_t *out) { *out = 31; return 1; }
            unsigned int supported(void *d, void *s, int name) { return name != 0x3436; }
            unsigned int times(void *d, void *s, uint64_t id, int n, const int *names, int64_t *out) {
                if (id != 31 || n != 2 || names[0] != 0x3435 || names[1] != 0x343A) return 0;
                out[0] = 111;
                out[1] = ++queries == 1 ? -2 : 222;
                return 1;
            }
            void *eglGetProcAddress(const char *name) {
                if (strcmp(name, "eglGetNextFrameIdANDROID") == 0) return id;
                if (strcmp(name, "eglGetFrameTimestampSupportedANDROID") == 0) return supported;
                if (strcmp(name, "eglGetFrameTimestampsANDROID") == 0) return times;
                return 0;
            }
            C;
        $flag = PHP_OS_FAMILY === 'Darwin' ? '-dynamiclib' : '-shared';
        exec("printf '%s' " . escapeshellarg($code) . " | cc -fPIC $flag -x c - -o " . escapeshellarg($lib) . ' 2>&1', $lines, $status);
        same(0, $status, 'Android trace stub compiles: ' . implode("\n", $lines));
        if ($status !== 0) {
            return;
        }
        $f = FFI::cdef('
            extern int active, enable_count, disable_count, depth, queries, unavailable;
            extern char markers[8192];
            bool ATrace_isEnabled(void);
            void ATrace_beginSection(const char *);
            void ATrace_endSection(void);
            typedef unsigned int (*MyphpEglNextFrameId)(void *, void *, uint64_t *);
            typedef unsigned int (*MyphpEglFrameTimestamps)(void *, void *, uint64_t, int, const int *, int64_t *);
            typedef unsigned int (*MyphpEglTimestampSupported)(void *, void *, int);
            typedef int EGLint;
            const char *eglQueryString(void *, int);
            unsigned int eglSurfaceAttrib(void *, void *, int, int);
            int eglGetError(void);
            void *eglGetProcAddress(const char *);
        ', $lib);
        $egl->setValue(null, $f);
        $session = new \ReflectionClass(FrameTrace::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty($session, 'limit')->setValue($session, 3);
        $class = new \ReflectionClass(FramePerfetto::class);
        $probe = $class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($probe, $session, $f);
        $pointer = $f->new('void *');
        same(null, FramePerfetto::create(null), 'ordinary builds do not load a trace bridge');
        same(false, $probe->start($pointer, $pointer, 100), 'system trace must opt in');
        same(0, $f->enable_count, 'no EGL changes with tracing off');

        $f->active = 1;
        $probe->scrollQueued(101);
        $probe->scrollQueued(104);
        same(true, $probe->start($pointer, $pointer, 108), 'marked frame');
        $probe->phase('displayList');
        $id = $probe->nextFrame($pointer, $pointer);
        same(31, $id, 'use the EGL-provided token');
        $probe->submitted($id);
        $probe->finish();
        $contains = static fn(string $s): bool => str_contains(FFI::string($f->markers), $s);
        check($contains('MyPHP/frameInfo draw=1 moves=2 vsyncMs=108 moveMs=104'), 'frame contains the queued move summary');
        check($contains('MyPHP/eglSubmit surface=1 id=31 draw=1'), 'successful swap links the EGL ID to the draw');
        same(0, $f->depth, 'all sections closed');

        $probe->start($pointer, $pointer, 116);
        $probe->finish();
        same(1, $f->queries, 'one pending query per draw');
        check(!$contains('MyPHP/eglResult'), 'do not report pending as a present time');
        $probe->start($pointer, $pointer, 124);
        $probe->finish();
        check($contains('MyPHP/eglResult surface=1 id=31 readyNs=111 presentNs=222'), 'a later draw resolves a pending timestamp');
        check(!$contains('latchNs='), 'unsupported values are omitted');
        same(1, $f->enable_count, 'same surface does not re-enable');

        $probe->resetSurface();
        $probe->start($pointer, $pointer, 132);
        $probe->submitted($probe->nextFrame($pointer, $pointer));
        $probe->finish();
        check($contains('MyPHP/eglSubmit surface=2 id=31 draw=4'), 'EGL IDs can repeat on a recreated surface');
        new \ReflectionProperty($session, 'sequence')->setValue($session, 3);
        same(false, $probe->start($pointer, $pointer, 140), 'frame cap stops system probes');
        same(1, $f->disable_count, 'turn off EGL timestamps');
        same(0, $f->depth, 'disabling the probe does not leak a section');

        new \ReflectionProperty($session, 'sequence')->setValue($session, 0);
        $f->unavailable = 1;
        same(true, $probe->start($pointer, $pointer, 148), 'CPU markers remain available without the extension');
        same(null, $probe->nextFrame($pointer, $pointer), 'no ID is invented without EGL support');
        $probe->finish();
        check($contains('MyPHP/eglTimestamps status=unsupported'), 'the reason is visible in the trace');
        same(2, $f->enable_count, 'a similar extension name does not match');
    } finally {
        $egl->setValue(null, $saved);
        @unlink($lib);
    }
})();
