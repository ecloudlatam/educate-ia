<?php

namespace App\Questions\Application;

use App\Questions\Domain\QuestionParser;

class FormatQuestions
{
    public const TYPE_LABELS = QuestionParser::TYPE_LABELS;

    public function __construct(private QuestionParser $parser, private Ports\QuestionImages $images) {}

    public function items(object $material, bool $embedImagesForPdf = false): array
    {
        $items = $this->parser->items($material);
        foreach ($items as &$item) {
            if (! empty($item['image_options'])) {
                $item['image_options'] = $this->images->hydrate($item['image_options'], $embedImagesForPdf);
            }
        }

        return $items;
    }
}
