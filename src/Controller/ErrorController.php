<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Controller\Controller;

class ErrorController extends Controller
{
    /**
     * @inheritDoc
     */
    public function initialize(): void
    {
        $this->viewBuilder()->setLayout('error');
    }
}
