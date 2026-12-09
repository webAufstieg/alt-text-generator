<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Dto;

/** Visibility snapshot owned by one backend request and one backend user. */
final class FileReadAccessCache
{
    /** @var array<int, bool> Includes denied and unresolved files. */
    public array $decisions = [];

    /** @var array<string, list<int>> Readable UIDs for an exact SQL candidate query. */
    public array $queryUids = [];

    public function __construct(
        public readonly int $userUid,
        public readonly int $workspaceId,
    ) {}
}
