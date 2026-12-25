<?php

declare(strict_types=1);

namespace MyPHP\UI\Markdown;

use MyPHP\UI\{Painter, TextMetrics};

/**
 * A small, non-expanding TeX math grammar. Boxes are measured above and below the
 * baseline; ink is a flat list of text runs and rules, never a retained Context.
 * Unsupported or unfinished input stays visible as source.
 * @internal
 */
final class Formula
{
    private const SYMBOLS = [
        'alpha'=>'α', 'beta'=>'β', 'gamma'=>'γ', 'delta'=>'δ', 'epsilon'=>'ϵ', 'varepsilon'=>'ε',
        'zeta'=>'ζ', 'eta'=>'η', 'theta'=>'θ', 'iota'=>'ι', 'kappa'=>'κ', 'lambda'=>'λ', 'mu'=>'μ',
        'nu'=>'ν', 'xi'=>'ξ', 'pi'=>'π', 'rho'=>'ρ', 'sigma'=>'σ', 'tau'=>'τ', 'upsilon'=>'υ',
        'phi'=>'ϕ', 'varphi'=>'φ', 'chi'=>'χ', 'psi'=>'ψ', 'omega'=>'ω', 'Gamma'=>'Γ', 'Delta'=>'Δ',
        'Theta'=>'Θ', 'Lambda'=>'Λ', 'Xi'=>'Ξ', 'Pi'=>'Π', 'Sigma'=>'Σ', 'Phi'=>'Φ', 'Omega'=>'Ω',
        'pm'=>'±', 'mp'=>'∓', 'times'=>'×', 'div'=>'÷', 'cdot'=>'⋅', 'le'=>'≤', 'leq'=>'≤',
        'ge'=>'≥', 'geq'=>'≥', 'ne'=>'≠', 'neq'=>'≠', 'approx'=>'≈', 'equiv'=>'≡', 'infty'=>'∞',
        'to'=>'→', 'rightarrow'=>'→', 'leftarrow'=>'←', 'Rightarrow'=>'⇒', 'Leftrightarrow'=>'⇔',
        'partial'=>'∂', 'nabla'=>'∇', 'forall'=>'∀', 'exists'=>'∃', 'in'=>'∈', 'notin'=>'∉',
        'subset'=>'⊂', 'subseteq'=>'⊆', 'cap'=>'∩', 'cup'=>'∪', 'emptyset'=>'∅', 'angle'=>'∠',
        'perp'=>'⊥', 'parallel'=>'∥', 'triangle'=>'△', 'circ'=>'∘', 'ldots'=>'…', 'cdots'=>'⋯',
        'sum'=>'∑', 'prod'=>'∏', 'int'=>'∫', 'oint'=>'∮', 'langle'=>'⟨', 'rangle'=>'⟩',
        'vert'=>'|', 'mid'=>'∣', 'dots'=>'…', 'degree'=>'°', 'because'=>'∵', 'therefore'=>'∴',
        'quad'=>' ', 'qquad'=>'  ', ','=>' ', ';'=>' ', ':'=>' ', ' '=>' ', '!'=>'',
        '{'=>'{', '}'=>'}', '%'=>'%', '$'=>'$', '_'=>'_', '#'=>'#', '&'=>'&',
    ];

    private int $at = 0;
    private array $tokens;

    private function __construct(private TextMetrics $metrics, string $tex)
    {
        preg_match_all('/\\\\[a-zA-Z]+|\\\\.|./us', $tex, $tokens);
        $this->tokens = $tokens[0];
    }

    public static function layout(TextMetrics $metrics, string $tex, float $size, array $color): ?InlineObject
    {
        // Bound untrusted documents and streaming fragments, including unbraced nested commands.
        if (strlen($tex) > 4096 || !mb_check_encoding($tex, 'UTF-8')) {
            return null;
        }
        try {
            $parser = new self($metrics, $tex);
            $box = $parser->row($size, 0);
        } catch (\UnexpectedValueException) {
            return null;
        }
        if ($box->width <= 0 || $parser->at !== count($parser->tokens)) {
            return null;
        }
        return new InlineObject($box->width, $box->up, $box->down, static function (Painter $p, array $r) use ($box, $color): void {
            $baseline = $r[1] + $box->up;
            foreach ($box->ink as [$x, $y, $item, $a, $b]) {
                if (is_string($item)) {
                    $p->text($r[0] + $x, $baseline + $y, $item, $a, ...$color);
                } else {
                    $p->displayList()->line($r[0] + $x, $baseline + $y, $r[0] + $a, $baseline + $b, $color[0], $color[1], $item);
                }
            }
        });
    }

    private function peek(): ?string
    {
        while (isset($this->tokens[$this->at]) && trim($this->tokens[$this->at]) === '') {
            $this->at++;
        }
        return $this->tokens[$this->at] ?? null;
    }

    private function row(float $em, int $depth): FormulaBox
    {
        $line = new FormulaBox();
        while (($token = $this->peek()) !== null && $token !== '}') {
            $atom = $this->atom($em, $depth);
            $sup = $sub = null;
            while (in_array($this->peek(), ['^', '_'], true)) {
                $upper = $this->tokens[$this->at++] === '^';
                if (($upper ? $sup : $sub) !== null) {
                    throw new \UnexpectedValueException();
                }
                $script = $this->atom(max(6.0, $em * 0.7), $depth + 1);
                if ($upper) {
                    $sup = $script;
                } else {
                    $sub = $script;
                }
            }
            $op = in_array($token, ['=', '+', '-', '<', '>', '\times', '\cdot', '\pm', '\leq', '\geq', '\neq'], true);
            $x = $line->width + ($op && $line->width > 0 ? 0.14 * $em : 0);
            $line->place($atom, $x, 0);
            $right = $line->width + 0.04 * $em;
            if ($sup !== null) {
                $line->place($sup, $right, -max($atom->up * 0.6, $sup->down + $em * 0.32));
            }
            if ($sub !== null) {
                $line->place($sub, $right, max($atom->down, $sub->up - $em * 0.18));
            }
            if ($op) {
                $line->width += $em * 0.14;
            }
        }
        return $line;
    }

    private function atom(float $em, int $depth): FormulaBox
    {
        $t = $this->peek();
        if ($depth > 32 || $t === null || in_array($t, ['}', '^', '_'], true)) {
            throw new \UnexpectedValueException();
        }
        $this->at++;
        if ($t === '{') {
            $inside = $this->row($em, $depth + 1);
            if ($this->peek() !== '}') {
                throw new \UnexpectedValueException();
            }
            $this->at++;
            return $inside;
        }
        if ($t[0] !== '\\') {
            return $this->text($t === '-' ? '−' : $t, $em);
        }
        $name = substr($t, 1);
        $box = new FormulaBox();
        $rule = max(0.6, $em * 0.055);
        if (in_array($name, ['frac', 'dfrac', 'tfrac'], true)) {
            $size = max(6.0, $em * ($name === 'dfrac' ? 1 : 0.82));
            $a = $this->atom($size, $depth + 1);
            $b = $this->atom($size, $depth + 1);
            $w = max($a->width, $b->width) + $em * 0.24;
            $axis = -$em * 0.25;
            $box->place($a, ($w - $a->width) / 2, $axis - $em * 0.12 - $a->down);
            $box->place($b, ($w - $b->width) / 2, $axis + $em * 0.12 + $b->up);
            $box->ink[] = [0, $axis, $rule, $w, $axis];
            $box->width = $w;
            return $box;
        }
        if ($name === 'sqrt' || $name === 'overline' || $name === 'bar' || $name === 'vec') {
            $body = $this->atom($em, $depth + 1);
            $radical = $name === 'sqrt';
            $x = $radical ? 0.72 * $em : 0;
            $box->place($body, $x, 0);
            $top = -$body->up - 0.08 * $em;
            $end = $box->width;
            $box->ink[] = [$radical ? $x * 0.85 : 0, $top, $rule, $end, $top];
            if ($radical) {
                $box->ink[] = [0, -0.19 * $em, $rule, $x * 0.23, -0.3 * $em];
                $box->ink[] = [$x * 0.23, -0.3 * $em, $rule, $x * 0.5, $body->down];
                $box->ink[] = [$x * 0.5, $body->down, $rule, $x * 0.85, $top];
            } elseif ($name === 'vec') {
                $box->ink[] = [$end - 0.2 * $em, $top - 0.12 * $em, $rule, $end, $top];
            }
            $box->up = -$top + $em * 0.16;
            return $box;
        }
        if ($name === 'text' || $name === 'mathrm' || $name === 'operatorname') {
            if ($this->peek() !== '{') {
                throw new \UnexpectedValueException();
            }
            $this->at++;
            $text = '';
            while (($c = $this->tokens[$this->at++] ?? null) !== '}') {
                if ($c === null || $c === '{' || $c[0] === '\\') {
                    throw new \UnexpectedValueException();
                }
                $text .= $c;
            }
            return $this->text($text, $em);
        }
        if ($name === 'left' || $name === 'right') {
            return $this->atom($em, $depth + 1);
        }
        if (in_array($name, ['sin','cos','tan','cot','sec','csc','arcsin','arccos','arctan','log','ln','lim','exp','max','min','det','gcd'], true)) {
            return $this->text($name, $em);
        }
        $symbol = self::SYMBOLS[$name] ?? throw new \UnexpectedValueException();
        return $this->text($symbol, in_array($name, ['sum','prod','int','oint'], true) ? $em * 1.3 : $em);
    }

    private function text(string $text, float $size): FormulaBox
    {
        [$w, $h] = $this->metrics->measure($text, $size);
        $up = $this->metrics->ascent($size);
        return new FormulaBox($w, $up, $h - $up, [[0, -$up, $text, $size, 0]]);
    }
}

/** @internal Layout fragments use local coordinates relative to the baseline. */
final class FormulaBox
{
    public function __construct(
        public float $width = 0,
        public float $up = 0,
        public float $down = 0,
        public array $ink = [],
    ) {}

    public function place(self $box, float $x, float $y): void
    {
        $this->width = max($this->width, $x + $box->width);
        $this->up = max($this->up, $box->up - $y);
        $this->down = max($this->down, $box->down + $y);
        foreach ($box->ink as [$dx, $dy, $item, $a, $b]) {
            $this->ink[] = is_string($item)
                ? [$x + $dx, $y + $dy, $item, $a, $b]
                : [$x + $dx, $y + $dy, $item, $x + $a, $y + $b];
        }
    }
}
