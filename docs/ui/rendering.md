# GPU rendering pipeline

MyPHP renders declarative views directly on the GPU across all 5 platforms:
- **macOS & iOS / iPadOS**: Metal (`MTKView`, `CAMetalLayer`) + CoreText
- **Windows**: Direct3D 11 + DirectWrite (`IDWriteTextLayout`)
- **Linux**: OpenGL 3.3 Core (`GtkGLArea`) + Pango / Cairo
- **Android**: OpenGL ES 3.0 (`EGLSurface`) + Android Canvas glyph rasterizer

One Uber-Shader computes rounded rectangles, per-side borders, linear/radial/conic gradients, Oklab perceptual interpolation, and Gaussian box shadows analytically from signed distance fields (SDF), so every control stays razor-sharp at any DPI scale or window zoom. Text is shaped with the platform's native typography engine and packed into shelf-evicting R8/RGBA glyph atlases.

Every frame packs all UI primitives into a single contiguous GPU buffer (**16 floats / 64 bytes per quad**) and submits them in a single instanced draw call in painter's order. Backdrop materials (`glassEffect`, `Blur`, `ScrollEdge`) split the pass to downsample and blur what lies beneath them into a backdrop texture before resuming.

## Frame pacing and diagnostics

MyPHP draws a frame only on demand: when an input event arrives, when a reactive `State` or watched property mutates, or when an active `Animation` or `TimelineView` requests the next display tick. A static window need not draw continuously. A quiet draw log alone does not prove zero CPU or GPU activity.

For a bounded, machine-readable recording, see [myphp profile](../cli.md#myphp-profile).

[Metal timing](../cli.md#metal-gpu-execution) uses `GPUStartTime` and `GPUEndTime` on a completed command buffer, not the return from `commit`. It covers the primary UI draw and any passes encoded into that buffer. It does not include separate layer or 3D buffers, time queued before execution, compositor work or display latency. Copying a previous frame does not create another timing for that frame.

Set `MYPHP_FRAME_STATS=1` to log any frame that takes longer than 8 ms (or `MYPHP_FRAME_STATS=all` for every frame), detailing build time, layout time, quad recording, CPU time through the backend callback, shaped text count, and GC activity. On macOS it also logs a frame that came more than 100 ms after it was asked for, with how it was to come (at a tick of the display link, at the next turn of the run loop), and a window whose frames are held because none of it shows: stops that no frame's own times show. Set `MYPHP_STATS=1` for a once-per-second `Frame summary` JSON log, or `MYPHP_STATS=30` for a lower-overhead 30-second sample. It reports draw rate over actual elapsed time, CPU draw duration, PHP heap/allocator/peak, GC, OPcache and JIT buffer status. Draw FPS is not a GPU presentation counter. Packaged diagnostic apps must explicitly set `Logger::setLevel(Logger::INFO)` (and enable the logger console on desktop if needed); normal release logging remains at warning. Samples are emitted when a draw completes, not while idle.
