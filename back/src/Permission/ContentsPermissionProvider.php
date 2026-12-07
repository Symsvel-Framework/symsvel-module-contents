<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Permission;

use SymSvel\Module\Acls\Permission\PermissionDefinition;
use SymSvel\Module\Acls\Permission\PermissionProviderInterface;

final class ContentsPermissionProvider implements PermissionProviderInterface
{
    public function permissions(): iterable
    {
        foreach (['list', 'edit', 'publish'] as $action) {
            yield new PermissionDefinition('contents', $action, 'bo.contents.permissions.'.$action);
        }
    }
}
