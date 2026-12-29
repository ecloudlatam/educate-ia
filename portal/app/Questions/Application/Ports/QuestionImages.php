<?php

namespace App\Questions\Application\Ports;

interface QuestionImages
{
    public function hydrate(array $imageOptions, bool $embedImagesForPdf): array;
}
