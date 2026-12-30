<?php

namespace App\Study\Infrastructure;

use App\Infrastructure\Messaging\AgentStreams;

class StudyStreams extends AgentStreams
{
    protected const COMMANDS = 'educate:study:v1:commands';

    protected const RESULTS = 'educate:study:v1:results';
}
