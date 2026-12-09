<?php

namespace App\Identity;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class StructureInUse extends ConflictHttpException {}
