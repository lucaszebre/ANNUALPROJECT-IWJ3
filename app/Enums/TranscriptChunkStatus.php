<?php

namespace App\Enums;

enum TranscriptChunkStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
}
