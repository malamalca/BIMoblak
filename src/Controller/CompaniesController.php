<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Http\Response;

class CompaniesController extends AppController
{
    /**
     * List companies for the system administrator.
     */
    public function index(): void
    {
        $this->administrator(true);
        $this->set('companies', $this->fetchTable('Companies')->find()->orderByAsc('name')->all());
    }

    /**
     * Create a company or update its name and active status.
     */
    public function edit(?string $id = null): ?Response
    {
        $this->administrator(true);
        $this->request->allowMethod(['get', 'post']);
        $table = $this->fetchTable('Companies');
        $company = $id ? $table->get($id) : $table->newEmptyEntity();
        if ($this->request->is('post')) {
            $table->patchEntity($company, ['name' => $this->field('name'), 'active' => $this->field('active') !== '0']);
            if ($table->save($company)) {
                $this->Flash->success('Podjetje je shranjeno.');

                return $this->redirect(['action' => 'index']);
            }
        }
        $this->set(compact('company'));

        return null;
    }
}
