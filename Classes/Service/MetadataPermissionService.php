<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Service;

use AutoAltAi\AltTextGenerator\Exception\LiveWorkspaceRequiredException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/** Matches the module's live-only policy; never write directly into a workspace. */
final readonly class MetadataPermissionService
{
    public function __construct(private FileAccessService $fileAccessService) {}

    /** @param list<string> $fields */
    public function assertCanWrite(int $fileUid, int $languageId, array $fields): void
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication || (int)($user->user['uid'] ?? 0) <= 0) {
            $this->deny();
        }
        if ((int)$user->workspace !== 0) {
            // Still a denial; only the explanation differs. Reveals nothing about the file.
            throw new LiveWorkspaceRequiredException();
        }
        if (!$this->fileAccessService->canGenerateForFileUid($user, $fileUid)
            || (!$user->isAdmin() && (!$user->check('tables_modify', 'sys_file_metadata') || !$user->checkLanguageAccess($languageId)))
        ) {
            $this->deny();
        }
        foreach ($fields as $field) {
            $definition = $GLOBALS['TCA']['sys_file_metadata']['columns'][$field] ?? null;
            if (!in_array($field, ['alternative', 'title', 'description'], true)
                || !is_array($definition)
                || !empty($definition['config']['readOnly'])
                || (!$user->isAdmin() && !empty($definition['exclude']) && !$user->check('non_exclude_fields', 'sys_file_metadata:' . $field))
            ) {
                $this->deny();
            }
        }
    }

    private function deny(): never
    {
        throw new \RuntimeException('You do not have permission to generate alt text for this image.');
    }
}
