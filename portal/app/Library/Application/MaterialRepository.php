<?php

namespace App\Library\Application;

use App\Library\Domain\LibraryMaterial;
use Closure;

interface MaterialRepository
{
    /** @param Closure(): DeletionResult $operation */
    public function transaction(Closure $operation): DeletionResult;

    public function findForUpdate(int $id, string $kind): ?LibraryMaterial;

    public function delete(LibraryMaterial $material): void;
}
