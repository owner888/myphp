<?php

declare(strict_types=1);

namespace MyPHP\UI\Shader;

use MyPHP\UI\Shader\Glsl\Glsl;
use MyPHP\UI\Shader\Hlsl\Hlsl;
use MyPHP\UI\Shader\Ir\{BasicType, Program};
use MyPHP\UI\Shader\Msl\Msl;

/**
 * A compiled shader as the renderer draws it (the reference implementation's scene.Effect with its
 * Metal or GL code and ShaderLayout): the library's source, the shader's
 * code then, for Metal, the renderer's tail, which draws its rectangles and
 * fills glyphs' masks with it; and where its uniforms' words go in the
 * buffer the library reads them from, Metal's layout, GLSL's std140
 * block's or HLSL's cbuffer's (where a bool takes a word). Metal builds
 * its pipelines the first time it draws it, and keeps them here; the
 * OpenGL renderer (Native\Gl) puts its own tail around the GLSL, the
 * Direct3D 11 renderer (Native\D3d) its around the HLSL.
 *
 * @internal
 */
final class Code
{
    /** The library's source. */
    public readonly string $source;
    /** @var list<int> the byte at which each word of the uniforms lies in their buffer */
    public readonly array $lanes;
    /** The buffer's size in bytes. */
    public readonly int $size;
    /** @var list<array{0: int, 1: int, 2: string, 3: bool}> how bytes() lays the words out: runs of words side by side, from their first, how many, the zeros before them, whether they are a bool (a byte) */
    private readonly array $runs;
    /** The zeros after the last run. */
    private readonly string $tail;
    /** @var array<int, mixed> Metal's pipelines of it, by the pixel format they draw to and whether they keep alpha premultiplied (a canvas's) */
    public array $pipelines = [];

    /** Whether the source is GLSL, the OpenGL renderer's (off macOS and Windows), not MSL. */
    public readonly bool $glsl;
    /** Whether the source is HLSL, the Direct3D 11 renderer's (on Windows): its uniforms the cbuffer in b2, its images in t6 to t9, as the reference implementation's. */
    public readonly bool $hlsl;

    public function __construct(
        Program $p,
        public readonly bool $backdrop,
    ) {
        $this->hlsl = PHP_OS_FAMILY === 'Windows';
        $this->glsl = PHP_OS_FAMILY !== 'Darwin' && !$this->hlsl;
        if ($this->hlsl) {
            $this->source = Hlsl::fragment($p, 'shaderFragment', 2, 6);
            [$this->lanes, $this->size] = Hlsl::uniformLanes($p);
        } elseif ($this->glsl) {
            // The renderer's flip (uFlip, 1 drawing to a window, whose rows go up) negates dFdy; the rows of the textures that go up, the backdrop's, flip their texel reads.
            $this->source = Glsl::fragment($p, 'shaderFragment', [
                'flipY' => '(uFlip > 0.0)',
                'block' => 'Uniforms',
                'flipRows' => 'myphpFlipRows',
            ]);
            [$this->lanes, $this->size] = Glsl::uniformLanes($p);
        } else {
            $this->source = Msl::fragment($p, 'shaderFragment') . "\n" . self::TAIL;
            [$this->lanes, $this->size] = Msl::uniformLanes($p);
        }
        $bools = [];
        $word = 0;
        // std140 and a cbuffer give a bool a word; Metal a byte
        foreach ($this->glsl || $this->hlsl ? [] : $p->uniforms as $t) {
            $n = $t->dwordCount();
            $scalar = $t->main === BasicType::ARRAY ? $t->sub[0]->main : $t->main;
            if ($scalar === BasicType::BOOL) {
                for ($i = 0; $i < $n; $i++) {
                    $bools[$word + $i] = true;
                }
            }
            $word += $n;
        }
        // The lanes rise word by word: the words whose lanes follow each other pack together, a gap of zeros between.
        $runs = [];
        $end = 0;
        foreach ($this->lanes as $i => $at) {
            $bool = isset($bools[$i]);
            $last = count($runs) - 1;
            if (!$bool && $last >= 0 && !$runs[$last][3] && $at === $end) {
                $runs[$last][1]++;
            } else {
                $runs[] = [$i, 1, str_repeat("\0", $at - $end), $bool];
            }
            $end = $at + ($bool ? 1 : 4);
        }
        $this->runs = $runs;
        $this->tail = str_repeat("\0", $this->size - $end);
    }

    /** $words, the uniforms' 32-bit words, as the bytes of their buffer: each at its lane, a bool's in a byte. @param list<int> $words */
    public function bytes(array $words): string
    {
        $b = '';
        foreach ($this->runs as [$from, $n, $gap, $bool]) {
            $b .=
                $gap
                . (
                    $bool
                        ? ($words[$from] !== 0 ? "\1" : "\0")
                        : ($n === 1 ? pack('V', $words[$from]) : pack('V*', ...array_slice($words, $from, $n)))
                );
        }
        return $b . $this->tail;
    }

    /**
     * The renderer's tail of a shader's library (the reference implementation's shadereffect.metal,
     * for myphp's quads): its own vertex stage, which places the quads as
     * quad_vertex does (Metal::SHADER), and the fragment stage that colors
     * a rectangle (kind 16) or a glyph's mask (17) with the shader:
     * shaderFragment, Msl::fragment's, gets the pixel's center in the
     * target's pixels and the point in points from the corner of the box
     * it fills, and returns a premultiplied color, which the quad's
     * coverage, clip, mask and opacity scale. The uniforms are buffer 3,
     * the images textures 5 to 8; Metal's names are prefixed, so that the
     * shader's own (F1, S0, Uniforms) never meet them.
     */
    private const TAIL = <<<'MSL'
    struct MyphpInst { float4 rect; float4 color; float4 params; float4 clip; };
    struct MyphpView { float2 viewport; float2 atlas; float scale; float atlasScale; float dark; float pad; };
    struct MyphpXform { float4 abcd; float4 xygh; float4 mrect; float4 mslot; };
    struct MyphpV { float4 pos [[position]]; float2 local; float2 extent; float2 uv; float2 box; float alpha; float radius; float kind;
                    float4 clip [[flat]]; float4 mrect [[flat]]; float4 mslot [[flat]]; };
    vertex MyphpV shader_vertex(uint vid [[vertex_id]], uint iid [[instance_id]],
                                const device MyphpInst* in [[buffer(0)]], constant MyphpView& u [[buffer(1)]], const device MyphpXform* xf [[buffer(2)]]) {
        MyphpInst i = in[iid];
        MyphpV o;
        float entry = floor(i.params.y / 32.0);   // DisplayList::KIND_STRIDE
        float kind = i.params.y - entry * 32.0;
        if (i.params.y < 0.0) {   // hidden (DisplayList::cull)
            o.pos = float4(0.0, 0.0, 0.0, 1.0);
            return o;
        }
        MyphpXform m = xf[uint(entry)];
        float2 corner = float2(vid & 1, vid >> 1);
        bool glyph = kind > 16.5;
        float pad = entry > 0.5 && !glyph ? 1.0 : 0.0;   // turned or scaled, a rectangle's edge is smoothed past the quad's
        float2 p = i.rect.xy - pad + corner * (i.rect.zw + 2.0 * pad);
        float w = m.xygh.z * p.x + m.xygh.w * p.y + 1.0;
        float2 q = float2(m.abcd.x * p.x + m.abcd.z * p.y + m.xygh.x, m.abcd.y * p.x + m.abcd.w * p.y + m.xygh.y);
        o.pos = float4(q.x / u.viewport.x * 2.0 - w, w - q.y / u.viewport.y * 2.0, 0.0, w);
        o.local = (corner - 0.5) * (i.rect.zw + 2.0 * pad);
        o.extent = i.rect.zw * 0.5;
        o.uv = glyph ? (i.params.zw + corner * i.rect.zw * u.atlasScale) / u.atlas : float2(0.0);
        o.box = glyph ? p - i.color.yz : p - i.rect.xy;   // from the corner of the box it fills, in points
        o.alpha = i.color.a;
        o.radius = i.params.x;
        o.kind = kind;
        o.clip = float4(i.clip.xy, i.clip.xy + i.clip.zw) * u.scale;
        o.mrect = m.mrect; o.mslot = m.mslot;
        return o;
    }
    fragment float4 shader_fragment(MyphpV v [[stage_in]], constant MyphpView& u [[buffer(1)]], constant Uniforms& uniforms [[buffer(3)]],
                                    texture2d<float> atlas [[texture(0)]], texture2d_array<float> images [[texture(1)]],
                                    texture2d<float> T0 [[texture(5)]], texture2d<float> T1 [[texture(6)]], texture2d<float> T2 [[texture(7)]], texture2d<float> T3 [[texture(8)]]) {
        if (v.pos.x < v.clip.x || v.pos.y < v.clip.y || v.pos.x >= v.clip.z || v.pos.y >= v.clip.w) {
            discard_fragment();
        }
        constexpr sampler s(filter::linear);
        float cov;
        if (v.kind > 16.5) {
            cov = v.uv.x < 1.5 ? atlas.sample(s, v.uv).r : images.sample(s, float2(fract(v.uv.x), v.uv.y), uint(floor(v.uv.x) - 2.0)).a;
        } else {
            float2 q = abs(v.local) - (v.extent - v.radius);
            float d = length(max(q, 0.0)) + min(max(q.x, q.y), 0.0) - v.radius;
            cov = 1.0 - smoothstep(-0.5, 0.5, d);
        }
        if (v.mrect.z != 0.0) {   // the mask it is cut by, as quad_fragment's
            float2 t = (v.pos.xy / u.scale - v.mrect.xy) / float2(abs(v.mrect.z), v.mrect.w);
            float m = 0.0;
            if (v.mslot.z < 0.5) {
                float2 inside = min(t, 1.0 - t) * float2(abs(v.mrect.z), v.mrect.w) * u.scale;
                m = clamp(min(inside.x, inside.y) + 0.5, 0.0, 1.0);
            } else if (t.x >= 0.0 && t.y >= 0.0 && t.x <= 1.0 && t.y <= 1.0) {
                constexpr sampler ms(filter::linear);
                float page = floor(v.mslot.x / 4096.0);
                m = images.sample(ms, (float2(v.mslot.x - page * 4096.0, v.mslot.y) + t * v.mslot.zw) / u.atlas, uint(page + 0.5)).a;
            }
            cov *= v.mrect.z < 0.0 ? 1.0 - m : m;
        }
        float4 c = shaderFragment(uniforms, T0, T1, T2, T3, float4(v.pos.xy, 0.0, 1.0), v.box);   // premultiplied
        float a = clamp(c.a, 0.0, 1.0);
        return float4(a > 0.0 ? c.rgb / a : float3(0.0), a * cov * v.alpha);   // straight: the pipelines blend by the source's alpha
    }
    MSL;
}
