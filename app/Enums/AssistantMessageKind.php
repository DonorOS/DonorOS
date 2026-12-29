<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What one entry of a conversation is: what the person asked, what the
 * assistant wrote, what a tool answered it, or something it would like to
 * save and the person decides about.
 */
enum AssistantMessageKind: string
{
    case Question = 'question';
    case Reply = 'reply';
    case Lookup = 'lookup';
    case Draft = 'draft';
}
