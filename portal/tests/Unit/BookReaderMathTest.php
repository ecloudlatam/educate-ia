<?php

namespace Tests\Unit;

use App\Services\BookReader;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class BookReaderMathTest extends TestCase
{
    private function render(string $markdown, string $query = ''): string
    {
        $reader = new BookReader;
        $method = new ReflectionMethod(BookReader::class, 'renderHtml');

        return $method->invoke($reader, $markdown, $query, []);
    }

    public function test_renders_mineru_inline_physics_formulas_without_corrupting_latex(): void
    {
        $md = 'La distancia es de $1 0 ^ { 2 6 }$ $( 1 0 ^ { 2 3 }$ km), el Sol está a $1 . 5 0 \times 1 0 ^ { 1 1 }$ m, '
            .'el radio es $1 0 ^ { - 1 0 } \operatorname { m } { ( 1 0 ^ { - 4 } \mu \mathrm { m } ) }$ '
            .'y el núcleo es $1 0 ^ { - 1 4 } \mathrm { m } ( 1 0 ^ { - 5 } \mathrm { n m } )$.';

        $html = $this->render($md);

        $this->assertStringContainsString('class="math-inline"', $html);
        $this->assertStringContainsString('data-tex="1 0 ^ { 2 6 }"', $html);
        $this->assertStringContainsString('data-tex="( 1 0 ^ { 2 3 }"', $html);
        $this->assertStringContainsString('data-tex="1 . 5 0 \times 1 0 ^ { 1 1 }"', $html);
        $this->assertStringContainsString('\operatorname{m}', $html);
        $this->assertStringContainsString('\mathrm{m}', $html);
        $this->assertStringContainsString('\mathrm{nm}', $html);
    }

    public function test_normalizes_mineru_spaced_backslash_punctuation_and_protects_subscripts(): void
    {
        $md = '1 microgramo $= 1 \mu \mathrm { g } \ : = \ : 1 0 ^ { - 6 } \mathrm { g }$ y $v_0 + a_x t$.';

        $html = $this->render($md);

        $this->assertStringContainsString('data-tex="= 1 \mu \mathrm{g} \: = \: 1 0 ^ { - 6 } \mathrm{g}"', $html);
        $this->assertStringContainsString('data-tex="v_0 + a_x t"', $html);
        $this->assertStringNotContainsString('<em>', $html);
    }

    public function test_preserves_display_math_and_does_not_mangle_currency(): void
    {
        $md = "El boleto cuesta \$50 y el otro \$80.\n\n\$\$E = m c^2\$\$";

        $html = $this->render($md, 'boleto');

        $this->assertStringContainsString('<mark>boleto</mark>', $html);
        $this->assertStringContainsString('$50 y el otro $80', $html);
        $this->assertStringContainsString('<div class="math-display" data-tex="E = m c^2">$$E = m c^2$$</div>', $html);
    }

    public function test_search_highlight_does_not_inject_mark_inside_math_expressions(): void
    {
        $html = $this->render('La masa es $1 0 ^ { - 6 } \mathrm { g }$ en 10 pasos.', '10');

        $this->assertStringContainsString('data-tex="1 0 ^ { - 6 } \mathrm{g}"', $html);
        $this->assertStringContainsString('<mark>10</mark>', $html);
    }
}
