<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\LinkedDocuments;

class BimcompositesController extends SourceController
{
    protected const PROVIDER = LinkedDocuments::COMPOSITES;
}
