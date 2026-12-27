<?php

namespace App\Enum;

enum MemoryStatus: string
{
    case Active = 'active';
    case Superseded = 'superseded';
    case Retracted = 'retracted';
}
