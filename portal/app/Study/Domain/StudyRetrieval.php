<?php

namespace App\Study\Domain;

final class StudyRetrieval
{
    public static function normalize(string $text): string
    {
        return strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    }

    public static function route(string $question): string
    {
        $q = self::normalize($question);
        if (preg_match('/\b(plan|planifica\w*|erca|genera\w*|apruebo|aprob\w*|confirm\w*|acuerdo|word|documento|actividad\w*|evaluacion|refuta\w*)\b/u', $q)) {
            return 'planning';
        }
        if (! preg_match('/\b(libro|capitulos?|unidades|unidad|paginas?|secciones?)\b/u', $q)
            && preg_match('/^(?:por favor[, ]+)?(?:hazlo mas (?:corto|breve|simple|claro)|acorta(?:lo| la respuesta)|resumelo|reformula(?:lo| la respuesta)|simplifica(?:lo| la respuesta)|explicalo de otra forma)[.! ]*$/u', $q)) {
            return 'history';
        }
        if (! preg_match('/[?¿]|\b(resume|resumir|explica\w*|compara\w*|contrasta\w*|busca|describe|diferencias?|que dice|donde aparece)\b/u', $q)) {
            return 'planning';
        }
        if (preg_match('/\b(compara\w*|contrasta\w*|varios|distintos|otros|entre|capitulos|unidades|diferencias?|vuelve a aparecer)\b/u', $q)) {
            return 'multi';
        }
        if (preg_match('/\b(capitulo\w*|unidad\w*|libro|paginas?|texto|seccion\w*)\b/u', $q)) {
            return 'single';
        }

        return 'planning';
    }

    public static function targets(string $question, array $sections, string $route): array
    {
        $q = self::normalize($question);
        $numbers = ['uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10];
        $q = preg_replace_callback('/\b('.implode('|', array_keys($numbers)).')\b/', fn ($m) => (string) $numbers[$m[1]], $q);
        $roots = array_values(array_filter($sections, fn ($s) => $s['level'] === 1));
        $targets = [];
        if (preg_match_all('/\b(capitulo|unidad|pagina)(?:s|es)?\s+(\d+(?:\s*(?:,|y|e|con)\s*\d+)*)/u', $q, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                preg_match_all('/\d+/', $match[2], $ids);
                foreach ($ids[0] as $value) {
                    $n = (int) $value;
                    if ($match[1] === 'pagina') {
                        $targets["p$n"] = ['title' => "Página PDF $n", 'page_start' => $n, 'page_end' => $n];

                        continue;
                    }
                    foreach ($sections as $section) {
                        if (preg_match('/\b'.$match[1].'\s+0*'.$n.'\b/u', self::normalize($section['title']))) {
                            $targets[$match[1].$n] = $section;
                            break;
                        }
                    }
                    if (! isset($targets[$match[1].$n]) && isset($roots[$n - 1]) && ! preg_grep('/(cap[ií]tulo|unidad)\s+\d+/iu', array_column($roots, 'title'))) {
                        $targets[$match[1].$n] = $roots[$n - 1];
                    }
                    $targets[$match[1].$n] ??= null;
                }
            }

            return array_values($targets);
        }

        return $route === 'multi' && count($roots) > 1 ? $roots : [['title' => 'Libro', 'page_start' => 1, 'page_end' => 2147483647]];
    }

    public static function terms(string $question): array
    {
        $words = preg_split('/[^\pL]+/u', self::normalize($question));
        $ignore = explode(' ', 'cero tres cuatro cinco seis siete ocho nueve diez hacer favor podrías puedes podrias quiero necesito dime estan como donde cuando cual cuales sobre dice explica explican libro texto entre varios distintas distintos otros otras capitulo capitulos unidad unidades pagina paginas cambia cambio compara comparar comparacion resume resumen segun aparece vuelve informacion tema diferencia diferencias busca describe este esta estos estas para cada');

        return array_values(array_unique(array_diff(array_filter($words, fn ($w) => mb_strlen($w) >= 4), $ignore)));
    }
}
