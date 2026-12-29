<?php

namespace App\Library\Application;

final readonly class DeleteMaterial
{
    public function __construct(private MaterialRepository $materials) {}

    public function execute(int $id, string $kind): DeletionResult
    {
        return $this->materials->transaction(function () use ($id, $kind): DeletionResult {
            $material = $this->materials->findForUpdate($id, $kind);
            if ($material === null) {
                return DeletionResult::Unavailable;
            }
            if (! $material->canBeDeleted()) {
                return DeletionResult::LinkedPlans;
            }

            $this->materials->delete($material);

            return DeletionResult::Deleted;
        });
    }
}
