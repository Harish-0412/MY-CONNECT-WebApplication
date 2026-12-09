<?php

namespace App\Identity;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class LastActiveSuperAdmin extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('Keep at least one active Super Admin with confirmed MFA.');
    }
}
