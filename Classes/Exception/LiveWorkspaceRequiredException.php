<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Exception;

/**
 * AutoAlt writes metadata only in the live workspace. Thrown for an editor working
 * in a non-live workspace, so the backend can say why instead of a generic denial.
 */
final class LiveWorkspaceRequiredException extends \RuntimeException
{
    public const MESSAGE = 'AutoAlt only works in the live workspace. Please switch to Live.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE, 1765195200);
    }
}
