<?php

namespace App\Services;

use App\Models\User;
use App\Practice\Application\Ports\PracticeCatalog;
use App\Practice\Application\Ports\PracticeCatalogFactory;
use App\Practice\Application\PrepareCall;
use App\Practice\Application\PublicationDenied;
use App\Practice\Application\PublishPractice;
use App\Practice\Domain\GroupDenied;
use App\Practice\Infrastructure\LaravelPracticeCatalog;
use App\Practice\Infrastructure\LaravelPublicationStore;
use Illuminate\Validation\ValidationException;

class Practices
{
    private PracticeCatalog $catalog;

    public function __construct(private User $actor, ?PracticeCatalog $catalog = null)
    {
        abort_unless($actor->mayUseWorkspace('teacher') || $actor->mayUseWorkspace('representative'), 403);
        $this->catalog = $catalog ?? app(PracticeCatalogFactory::class)->forUser($actor);
    }

    public static function applyScope(object $query, User $actor, string $table): object
    {
        return LaravelPracticeCatalog::applyScope($query, $actor, $table);
    }

    public function groupOptions(): array
    {
        return $this->catalog->groupOptions();
    }

    public function resolveGroupId(mixed $groupId = null): ?int
    {
        try {
            return $this->catalog->resolveGroupId($groupId);
        } catch (GroupDenied $e) {
            abort(403, $e->getMessage());
        }
    }

    public function studentGroupOptions(): array
    {
        return $this->catalog->studentGroupOptions();
    }

    public function materials(string $kind): object
    {
        return $this->catalog->materials($kind);
    }

    public function virtualQuestionnaires(): object
    {
        return $this->catalog->virtualQuestionnaires();
    }

    public function exams(): object
    {
        return $this->catalog->exams();
    }

    public function links(): object
    {
        return $this->catalog->links();
    }

    public function callContent(int $id): array
    {
        try {
            return (new PrepareCall($this->catalog))->execute($id) ?? abort(404);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages(['questions' => $e->getMessage()]);
        } catch (\UnexpectedValueException $e) {
            throw ValidationException::withMessages(['mountedActionsData.0.questions_template' => $e->getMessage()]);
        }
    }

    public function publish(int $id, int $hours, ?int $studentGroupId = null): string
    {
        $useCase = new PublishPractice(new LaravelPublicationStore($this->actor));
        $result = $useCase->execute($id, $hours, $studentGroupId);
        abort_if($result === PublicationDenied::Forbidden, 403);
        abort_if($result === PublicationDenied::MissingExam, 404);

        return route('practice.show', $result);
    }
}
