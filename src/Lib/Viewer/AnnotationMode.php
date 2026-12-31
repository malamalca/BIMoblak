<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

enum AnnotationMode
{
    case Point;
    case Page;
    case Model;
    case Text;
    case Composite;
    case Quants;
}
