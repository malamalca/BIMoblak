<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\Location;
use App\Lib\RateLimit;
use App\Lib\Storage\DropboxSignIn;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Lib\StorageException;
use App\Model\Table\CompanyStoragesTable;
use Cake\Http\Exception\NotFoundException;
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

    /**
     * Select the storage server of a company. New settings are saved only after a successful connection.
     */
    public function storage(string $id): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $user = $this->administrator();
        $company = $this->company($id);
        /** @var \App\Model\Table\CompanyStoragesTable $table */
        $table = $this->fetchTable('CompanyStorages');
        $saved = $table->settings($id);
        $provider = $this->request->is('post') ? $this->field('provider') : $this->request->getQuery('provider');
        $provider ??= $saved->provider ?? 'synology';
        if (!is_string($provider) || !StorageProvider::exists($provider)) {
            throw new NotFoundException();
        }
        $form = $saved?->provider === $provider ? $saved : new StorageSettings($provider, '', '', '');
        $linked = $this->fetchTable('Spaces')->find()->innerJoinWith('Projects')
            ->where(['Projects.owner_id' => $id])->count();
        if ($this->request->is('post')) {
            $form = new StorageSettings(
                $provider,
                $this->field('url'),
                $this->field('account'),
                '',
                $this->field('tenant'),
                $this->field('root'),
            );
            try {
                if (!(new RateLimit('storage', 30, 600))->hit($user->id)) {
                    throw new StorageException('Preveč poskusov. Poskusite znova čez deset minut.');
                }
                $settings = $provider === 'dropbox' ? $this->dropbox($id, $form, $saved)
                    : $this->withPassword($form, $saved);
                if (!$settings) {
                    return $this->redirect(['action' => 'storage', $id, '?' => ['provider' => $provider]]);
                }
                StorageProvider::check($id, $settings);
                if (
                    $linked && $saved && $this->field('confirm') !== '1' &&
                    $this->location($id, $saved) !== $this->location($id, $settings)
                ) {
                    throw new StorageException('Potrdite spremembo lokacije povezanih projektov.');
                }
                $table->store($id, $settings);
                $this->request->getSession()->delete('Storage.' . $id);
                $this->Flash->success('Povezava deluje. Nastavitve shrambe so shranjene.');

                return $this->redirect(['action' => 'storage', $id]);
            } catch (StorageException $e) {
                $this->Flash->error($e->getMessage());
            }
        }
        $pending = $provider === 'dropbox' ? $this->request->getSession()->read('Storage.' . $id) : null;
        if ($pending && !$this->request->is('post')) {
            $form = new StorageSettings($provider, '', $pending['account'], '', '', $pending['root']);
        }
        $pending = ($pending['account'] ?? null) === $form->account ? $pending : null;
        $connect = isset($pending['verifier'])
            ? (new DropboxSignIn($pending['account']))->url($pending['verifier']) : null;
        $connected = isset($pending['row']);
        $form = $form->with('');
        $this->set(compact('company', 'form', 'saved', 'linked', 'connect', 'connected'));

        return null;
    }

    /**
     * An empty field keeps the saved password, but never sends it to another server or account.
     */
    private function withPassword(StorageSettings $form, ?StorageSettings $saved): StorageSettings
    {
        $password = $this->request->getData('password');
        if (is_string($password) && $password !== '') {
            return $form->with($password);
        }
        if (!$saved || $saved->password === '' || !$saved->sameConnection($form)) {
            throw new StorageException('Vnesite geslo za to povezavo.');
        }

        return $form->with($saved->password);
    }

    /**
     * Connect in two steps. Return null when the administrator must first approve the app on dropbox.com.
     * The code works once, so keep an encrypted connection for the session until the settings are saved.
     */
    private function dropbox(string $id, StorageSettings $form, ?StorageSettings $saved): ?StorageSettings
    {
        $session = $this->request->getSession();
        $pending = $session->read('Storage.' . $id);
        $pending = ($pending['account'] ?? null) === $form->account ? $pending : null;
        $code = $this->field('code');
        if ($code !== '') {
            if (!isset($pending['verifier'])) {
                throw new StorageException('Najprej odprite Dropbox in odobrite dostop.');
            }
            $settings = (new DropboxSignIn($form->account))->finish($code, $pending['verifier'], $form->root);
            $session->write('Storage.' . $id, [
                'account' => $form->account, 'root' => $form->root,
                'row' => CompanyStoragesTable::row($id, $settings),
            ]);

            return $settings;
        }
        if ($this->field('reconnect') !== '1') {
            $known = isset($pending['row']) ? CompanyStoragesTable::open($id, $pending['row']) : $saved;
            if ($known?->provider === 'dropbox' && $known->account === $form->account && $known->password !== '') {
                return $known->with($known->password, $form->root);
            }
        }
        $verifier = bin2hex(random_bytes(32));
        // Checks the app key before the redirect.
        (new DropboxSignIn($form->account))->url($verifier);
        $session->write('Storage.' . $id, compact('verifier') + ['account' => $form->account, 'root' => $form->root]);

        return null;
    }

    /**
     * Projects are tied to this value. Invalid earlier settings count as another location.
     */
    private function location(string $id, StorageSettings $settings): ?string
    {
        try {
            return (new Location($id, $settings))->key('');
        } catch (StorageException) {
            return null;
        }
    }
}
