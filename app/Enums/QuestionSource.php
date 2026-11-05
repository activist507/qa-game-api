<?php

namespace App\Enums;

enum QuestionSource: string
{
    case Own = 'own';
    case Import = 'import';
}
