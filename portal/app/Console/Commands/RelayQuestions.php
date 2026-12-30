<?php

namespace App\Console\Commands;

use App\Questions\Infrastructure\RelayQuestionMessages;
use Illuminate\Console\Command;

final class RelayQuestions extends Command
{
    protected $signature = 'educa:question-bus';

    protected $description = 'Publicar órdenes de preguntas y recibir resultados de Agentes';

    public function handle(RelayQuestionMessages $relay): int
    {
        if (! filled(config('exam.question_bus_url'))) {
            return self::FAILURE;
        }
        $relay->execute();

        return self::SUCCESS;
    }
}
