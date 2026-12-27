<?php

namespace App\Learn;

enum SourceKind: string
{
    case Conversation = 'conversation';
    case File = 'file';
    case Diff = 'diff';
    case Review = 'review';

    public function describe(): string
    {
        return match ($this) {
            self::Conversation => 'a conversation between a developer and a coding agent',
            self::File => 'a file of the project',
            self::Diff => 'a code diff (commits or a branch)',
            self::Review => 'a code review (merge request, pull request, comments)',
        };
    }
}
