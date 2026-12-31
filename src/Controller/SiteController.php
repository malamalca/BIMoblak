<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;

/**
 * Public pages about the product. They use their own layout and stylesheet.
 */
class SiteController extends AppController
{
    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['home', 'features', 'pricing', 'install', 'privacy']);
        $this->Authorization->skipAuthorization();
        if (!Configure::read('Site.enabled')) {
            throw new NotFoundException();
        }
        $this->request->allowMethod(['get', 'head']);
        $this->viewBuilder()->setLayout('site');
        $this->set('site', (array)Configure::read('Site'));
    }

    /**
     * Introduce the product by project stages.
     */
    public function home(): void
    {
    }

    /**
     * Describe the features and their limits.
     */
    public function features(): void
    {
    }

    /**
     * Compare self-hosting with the hosted service.
     */
    public function pricing(): void
    {
    }

    /**
     * Summarize the installation on an own server.
     */
    public function install(): void
    {
    }

    /**
     * List the cookies and data used by the public pages and sign-in.
     */
    public function privacy(): void
    {
    }
}
