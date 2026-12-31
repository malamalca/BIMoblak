<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\LinkedDocuments;
use App\Lib\NamingException;
use App\Lib\StorageException;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\Validation\Validation;

abstract class SourceController extends PortalController
{
    protected const PROVIDER = '';

    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['exchange']);
        $this->FormProtection->setConfig('unlockedActions', ['exchange']);
        $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * A signed server notification is scoped to an existing link. It cannot register a project.
     */
    public function exchange(string $id): Response
    {
        $this->request->allowMethod('post');
        $this->Authorization->skipAuthorization();
        $service = new LinkedDocuments(static::PROVIDER);
        $link = Validation::uuid($id) ? $this->fetchTable('SourceLinks')->find()
            ->where(['id' => $id])->first() : null;
        $body = (string)$this->request->getBody();
        try {
            if (
                !$link || !$this->fetchTable('Documents')->exists([
                    'source_link' => $id, 'source_type' => static::PROVIDER,
                ]) || !$service->accepts(
                    $link,
                    $this->request->getHeaderLine('X-Bim-Time'),
                    $body,
                    $this->request->getHeaderLine('X-Bim-Signature'),
                )
            ) {
                return $this->response->withStatus(403);
            }
            $data = json_decode($body, true);
            if (!is_array($data)) {
                return $this->response->withStatus(400);
            }
            $service->synchronize($link, $data);

            return $this->response->withStatus(204);
        } catch (StorageException) {
            return $this->response->withStatus(409);
        }
    }

    /**
     * Connect or pause an external document in this stage.
     */
    public function manage(string $id, string $stage): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->openProject($id);
        $this->requireActive($stage);
        if (!$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $disciplines = $this->stages[$stage]['disciplines'];
        $table = $this->fetchTable('SourceLinks');
        $query = $this->fetchTable('Documents')->find()->where([
            'project_id' => $id, 'stage' => $stage, 'source_type' => static::PROVIDER,
        ]);
        if ($this->request->is('post')) {
            $service = new LinkedDocuments(static::PROVIDER);
            $key = $this->field('link');
            $document = $key !== '' ? $query->where(['source_link' => $key])->select(['id'])->first() : null;
            $from = $key !== '' && $this->field('operation') === 'refresh' ? $this->request->getQuery('from') : null;
            $background = $from === 'catalog' && $this->request->is('ajax');
            try {
                if ($key === '') {
                    $discipline = $this->field('discipline');
                    if (!in_array($discipline, $disciplines, true)) {
                        throw new ForbiddenException();
                    }
                    $service->connect(
                        $id,
                        $stage,
                        $discipline,
                        $this->getCurrentUser()->id,
                        $this->field('number'),
                        $this->field('token'),
                        $this->field('with_prices') === '1',
                    );
                    $this->Flash->success(__('Povezava z {0} je vzpostavljena.', static::PROVIDER));
                } elseif ($document) {
                    $link = $table->get($key);
                    if ($this->field('operation') === 'pause') {
                        $table->updateAll(['active' => false], ['id' => $key]);
                        $this->Flash->success(__('Samodejni uvoz je ustavljen. Izdaje ostanejo dostopne.'));
                    } elseif (!$link->active) {
                        throw new StorageException(__('Samodejni uvoz je ustavljen.'));
                    } else {
                        if (!$background || LinkedDocuments::needsRefresh($link)) {
                            $service->synchronize($link);
                        }
                        if ($background) {
                            // A webhook or another tab may already have refreshed this document.
                            $latest = $this->fetchTable('Documents')->get($document->id)->latest;

                            return $this->response->withType('json')->withStringBody(json_encode(compact('latest')));
                        }
                        $this->Flash->success(__('Izdaje so osvežene.'));
                    }
                } else {
                    throw new ForbiddenException();
                }
            } catch (StorageException $e) {
                if ($background) {
                    return $this->response->withStatus(409);
                }
                if ($e instanceof NamingException) {
                    return $this->correctNaming($id, $e);
                }
                $this->Flash->error($e->getMessage());
            }

            if ($from === 'document' && $document) {
                return $this->redirect(['controller' => 'Documents', 'action' => 'document', $id, $document->id]);
            }
            if ($from === 'catalog') {
                return $this->redirect([
                    'controller' => 'Documents', 'action' => 'index', $id,
                    '?' => ['tab' => 'catalog', 'stage' => $stage],
                ]);
            }

            return $this->redirect(['action' => 'manage', $id, $stage]);
        }
        $documents = $query->all()->indexBy('source_link')->toArray();
        $links = $documents ? $table->find()->where(['id IN' => array_keys($documents)])->all() : [];
        $this->viewBuilder()->setTemplatePath('Source');
        $this->set('service', new LinkedDocuments(static::PROVIDER));
        $this->set(compact('id', 'stage', 'links', 'documents', 'disciplines') + ['project' => $this->project]);

        return null;
    }
}
