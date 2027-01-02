<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\Connector\DeviceKey;
use App\Lib\Location;
use App\Lib\RateLimit;
use App\Lib\Storage\DropboxSignIn;
use App\Lib\Storage\GoogleDriveSignIn;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Lib\StorageException;
use App\Model\Table\CompanyStoragesTable;
use Cake\Core\Configure;
use Cake\Http\Exception\ForbiddenException;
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
        $session = $this->request->getSession();
        $device = $this->request->is('post') ? $this->field('device') : $form->account;
        $newDevice = $saved?->provider !== 'connector' || $saved->account !== $device;
        if ($provider === 'connector') {
            $installer = ROOT . '/connector/target/installer/BIMoblak-Connector-Setup-x64.exe';
            $this->set('installerAvailable', is_file($installer));
            if ($this->request->is('get') && $this->request->getQuery('download') === 'windows') {
                if (!is_file($installer)) {
                    throw new NotFoundException();
                }

                return $this->response->withFile($installer, ['download' => true]);
            }
            if ($device !== '' && !preg_match('/^[0-9a-f]{32}$/D', $device)) {
                throw new NotFoundException();
            }
            $this->set(compact('device', 'newDevice'));
        }
        $google = $provider === 'googledrive' ? $session->read('GooglePending.' . $id) : null;
        if ($google && ($google['user'] !== $user->id || $google['expires'] < time())) {
            $session->delete('GooglePending.' . $id);
            $google = null;
        }
        if ($google) {
            $form = CompanyStoragesTable::open($id, $google['row']);
        }
        $drive = str_starts_with($form->tenant, 'shared/') ? substr($form->tenant, 7) : '';
        $googlePending = $google['nonce'] ?? '';
        $googleConnected = $provider === 'googledrive' && $form->password !== '';
        $linked = $this->fetchTable('Spaces')->find()->innerJoinWith('Projects')
            ->where(['Projects.owner_id' => $id])->count();
        if ($this->request->is('post')) {
            $known = $form;
            $form = new StorageSettings(
                $provider,
                $this->field('url'),
                $this->field('account'),
                '',
                $provider === 's3' ? $this->s3Namespace() : $this->field('tenant'),
                $this->field('root'),
            );
            try {
                if (!(new RateLimit('storage', 30, 600))->hit($user->id)) {
                    throw new StorageException('Preveč poskusov. Poskusite znova čez deset minut.');
                }
                if ($provider === 'connector') {
                    $pairing = 'Connector.' . $id;
                    if ($this->field('generate') === '1') {
                        // Never issue a second copy of an existing device key.
                        $device = bin2hex(random_bytes(16));
                        $session->write($pairing, [
                            'device' => $device, 'user' => $user->id, 'expires' => time() + 1800,
                        ]);
                        $this->set(['device' => $device, 'newDevice' => true]);
                        $this->set('connectorConfig', [
                            'server' => rtrim((string)Configure::read('App.fullBaseUrl'), '/'),
                            'key' => DeviceKey::issue($id, $device),
                            'root' => 'D:\\Projekti',
                        ]);
                        $this->setResponse($this->response->withHeader('Cache-Control', 'no-store'));
                        $this->set(compact('company', 'form', 'saved', 'linked') + [
                            'connect' => null, 'connected' => false,
                        ]);

                        return null;
                    }
                    $pending = $session->read($pairing);
                    if (
                        $newDevice && (!$pending || $pending['user'] !== $user->id ||
                            $pending['device'] !== $device || $pending['expires'] < time())
                    ) {
                        throw new StorageException('Najprej ustvarite novo konfiguracijo Connectorja.');
                    }
                    $key = $newDevice ? DeviceKey::issue($id, $device) : $saved->password;
                    $settings = new StorageSettings('connector', '', $device, $key, $id, $form->root);
                } elseif ($provider === 'googledrive') {
                    $changed = $drive !== $this->field('drive');
                    $drive = $this->field('drive');
                    if ($this->field('pending') !== $googlePending) {
                        throw new StorageException('Povezava se je spremenila ali potekla. Znova odprite nastavitve.');
                    }
                    if (!$googleConnected || $changed || $this->field('reconnect') === '1') {
                        $state = bin2hex(random_bytes(32));
                        $verifier = bin2hex(random_bytes(32));
                        $url = (new GoogleDriveSignIn())->url($state, $verifier, $drive);
                        $session->write('GoogleAuthorization', compact('id', 'state', 'verifier', 'drive') + [
                            'root' => $form->root, 'user' => $user->id, 'expires' => time() + 600,
                        ]);

                        // Keep form-action restricted to this site. Leave for Google via an explicit link.
                        $this->set(compact('company', 'url', 'drive', 'form'));

                        return $this->render('google_approval');
                    }
                    $settings = $known->with($known->password, $form->root);
                } else {
                    $settings = $provider === 'dropbox' ? $this->dropbox($id, $form, $saved)
                        : $this->withPassword($form, $saved);
                }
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
                $session->delete('Connector.' . $id);
                $session->delete('Storage.' . $id);
                $session->delete('GooglePending.' . $id);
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
        if ($provider === 'googledrive') {
            $googleSetup = GoogleDriveSignIn::configured() ? null : GoogleDriveSignIn::callback();
            $this->set(compact('drive', 'googleConnected', 'googlePending', 'googleSetup'));
        }

        return null;
    }

    /**
     * The browser returns from Google. Only a subsequent protected form submission can change the company storage.
     */
    public function googleCallback(): ?Response
    {
        $this->request->allowMethod(['get']);
        $user = $this->administrator();
        $session = $this->request->getSession();
        $pending = $session->read('GoogleAuthorization');
        $state = $this->request->getQuery('state');
        if (
            !$pending || $pending['user'] !== $user->id || $pending['expires'] < time() ||
            !is_string($state) || !hash_equals($pending['state'], $state)
        ) {
            throw new ForbiddenException();
        }
        $session->delete('GoogleAuthorization');
        $id = $pending['id'];
        $this->company($id);
        $code = $this->request->getQuery('code');
        try {
            if (!is_string($code) || $code === '') {
                throw new StorageException('Dostop do Google Drive ni bil odobren.');
            }
            $settings = (new GoogleDriveSignIn())->finish(
                $code,
                $pending['verifier'],
                $pending['drive'],
                $pending['root'],
            );
            $session->write('GooglePending.' . $id, [
                'row' => CompanyStoragesTable::row($id, $settings), 'user' => $user->id, 'expires' => time() + 900,
                'nonce' => bin2hex(random_bytes(16)),
            ]);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'storage', $id, '?' => ['provider' => 'googledrive']]);
    }

    /**
     * Keep all S3 routing parameters in the encrypted credential's connection binding.
     */
    private function s3Namespace(): string
    {
        $region = $this->field('region');
        $bucket = $this->field('bucket');
        if (str_contains($region . $bucket, '/')) {
            return '';
        }

        return $region . '/' . $bucket . ($this->field('virtual') === '1' ? '/virtual' : '');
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
