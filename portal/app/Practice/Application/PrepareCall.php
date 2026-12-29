<?php

namespace App\Practice\Application;

use App\Practice\Domain\VirtualQuestions;

final class PrepareCall
{
    public function __construct(private Ports\PracticeCatalog $catalog) {}

    public function execute(int $id): ?array
    {
        $source = $this->catalog->template($id);

        return $source ? VirtualQuestions::prepare($source) : null;
    }
}
