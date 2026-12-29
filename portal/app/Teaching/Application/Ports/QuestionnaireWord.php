<?php

namespace App\Teaching\Application\Ports;

interface QuestionnaireWord
{
    public function render(array $items, array $meta): string;
}
