<?php

namespace App\Teaching\Application;

use App\Practice\Application\Ports\PracticeCatalogFactory;
use App\Practice\Application\PrepareCall;
use App\Teaching\Domain\Assessment;

final class ManageTeaching
{
    public function __construct(private Ports\TeachingStore $store, private PracticeCatalogFactory $catalogs) {}

    public function register(int $tenant, array $data): bool
    {
        if ($this->store->exists($tenant, $data['email'])) {
            return false;
        }
        $this->store->register($tenant, $data);

        return true;
    }

    public function review(object $user, int $id): ?array
    {
        $attempt = $this->store->attempt($user, $id);

        return $attempt ? ['attempt' => $attempt, ...$this->store->details($id)] : null;
    }

    public function createExam(object $user, array $data, mixed $groupId): bool
    {
        $catalog = $this->catalogs->forUser($user);
        $content = (new PrepareCall($catalog))->execute((int) $data['questions_template']);
        if ($content === null) {
            return false;
        }
        $group = $catalog->resolveGroupId($groupId);
        unset($data['questions_template']);
        $this->store->createExam([...$data, ...$content, 'institution_id' => $user->institution_id, 'user_id' => $user->id, 'group_id' => $group]);

        return true;
    }

    public function grade(object $attempt, array $data): bool
    {
        if (! Assessment::completed($attempt)) {
            return false;
        }
        $this->store->grade($attempt->id, $data);

        return true;
    }
}
