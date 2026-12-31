<?php
declare(strict_types=1);

namespace App\Lib;

use App\Model\Entity\User;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Http\Client;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Utility\Security;
use Cake\Validation\Validation;
use Throwable;

/**
 * Only identifiers and issue metadata are persisted. The remote URL is an installation setting.
 */
final class LinkedDocuments
{
    use LocatorAwareTrait;

    public const COMPOSITES = 'BIMcomposites';
    public const QUANTS = 'BIMquants';

    /**
     * Limit automatic register checks across tabs and users. Manual refresh is always available.
     */
    public static function needsRefresh(EntityInterface $link): bool
    {
        return $link->active && (!$link->synced || $link->synced <= DateTime::now()->subSeconds(30));
    }

    /**
     * The provider comes from the route or a previously registered document.
     */
    public function __construct(public readonly string $provider)
    {
        if (!in_array($provider, [self::COMPOSITES, self::QUANTS], true)) {
            throw new StorageException(__('Neznan vir dokumenta.'));
        }
    }

    /**
     * A priced estimate and an unpriced schedule have independent keys and histories.
     */
    private function matchesScope(EntityInterface $link, array $data): bool
    {
        if ($this->provider === self::COMPOSITES) {
            return $link->category_id === null && !$link->with_prices;
        }

        return $link->category_id !== null && ($data['category'] ?? null) === $link->category_id &&
            ($data['with_prices'] ?? null) === $link->with_prices;
    }

    /**
     * Only allow an administrator-configured HTTPS endpoint or a loopback development server.
     */
    public function url(): string
    {
        $url = rtrim((string)Configure::read(ucfirst(strtolower($this->provider)) . '.url', ''), '/');

        return preg_match('~^(?:https://[^/@?#]+|http://(?:localhost|127\.0\.0\.1)(?::\d+)?)(?:/[\w./-]*)?$~D', $url)
            ? $url : '';
    }

    /**
     * Bind stored credentials to this installation and the configured destination.
     */
    private function key(): string
    {
        return hash_hmac('sha256', $this->provider . '/' . $this->url(), Security::getSalt());
    }

    /**
     * Decrypt only immediately before contacting the remote service or verifying a notification.
     */
    private function token(EntityInterface $link): string
    {
        $token = Security::decrypt((string)base64_decode($link->credential, true), $this->key());
        if (!$token) {
            throw new StorageException(__('Ponovno vnesite ključ {0}.', $this->provider));
        }

        return $token;
    }

    /**
     * Load the ordered list of issues or a single immutable revision.
     */
    private function request(string $token, ?string $revision = null): array
    {
        if ($this->url() === '' || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new StorageException(__('Preverite naslov in ključ {0}.', $this->provider));
        }
        try {
            $url = $this->url() . '/bimoblak/feed' . ($revision ? '/' . $revision : '');
            $response = (new Client(['timeout' => 8, 'redirect' => false]))->get(
                $url,
                [],
                ['headers' => ['X-Bim-Token' => $token, 'Accept' => 'application/json']],
            );
            if ($response->getStatusCode() === 200 && is_array($response->getJson())) {
                return $response->getJson();
            }
        } catch (Throwable) {
            // Keep credentials and remote error pages out of user-visible errors.
        }

        throw new StorageException(__('{0} ni dosegljiv ali pa je dostop preklican.', $this->provider));
    }

    /**
     * Called only after the normal CDE revision access check.
     */
    public function content(EntityInterface $revision): array
    {
        $link = $this->fetchTable('SourceLinks')->get($revision->document->source_link);
        $field = $this->provider === self::QUANTS ? 'categories' : 'composites';
        $data = $this->request($this->token($link), $revision->source_revision);
        if (
            ($data['link'] ?? null) !== $link->id || ($data['revision'] ?? null) !== $revision->source_revision ||
            !$this->matchesScope($link, $data) || !is_array($data[$field] ?? null) || !array_is_list($data[$field])
        ) {
            throw new StorageException(__('{0} ni vrnil zahtevane izdaje.', $this->provider));
        }

        return $data[$field];
    }

    /**
     * A link cannot be used to replace a different source or move it to another project.
     */
    public function connect(
        string $project,
        string $stage,
        string $discipline,
        string $actor,
        string $number,
        string $token,
        bool $withPrices = false,
    ): void {
        $data = $this->request($token);
        if (
            !Validation::uuid($data['link'] ?? '') || !Validation::uuid($data['project'] ?? '') ||
            !in_array($data['phase'] ?? null, ['', $stage, $stage === 'DPP' ? 'IZP' : $stage], true) ||
            $number === '' || mb_strlen($number) > 100
        ) {
            throw new StorageException(__('Preverite fazo projekta in oznako dokumenta.'));
        }
        $title = 'Seznam konstrukcij';
        $type = 'specification';
        if ($this->provider === self::QUANTS) {
            if (
                !Validation::uuid($data['category'] ?? '') || !is_string($data['title'] ?? null) ||
                ($data['with_prices'] ?? null) !== $withPrices
            ) {
                throw new StorageException(__('Preverite poglavje in izberite vrsto popisa, ki ustreza ključu.'));
            }
            $title = mb_substr(($withPrices ? 'Predračun' : 'Popis del') . ' · ' . $data['title'], 0, 250);
            $type = $withPrices ? 'calculation' : 'schedule';
        }
        $refused = null;
        $links = $this->fetchTable('SourceLinks');
        $links->getConnection()->transactional(function () use (
            $links,
            $data,
            $project,
            $stage,
            $discipline,
            $actor,
            $number,
            $token,
            $title,
            $type,
            $withPrices,
            &$refused,
        ): void {
            $docs = $this->fetchTable('Documents');
            $link = $links->find()->where(['id' => $data['link']])->first();
            // The reserved @ segment is invalid for File Station. Only its first component supplies the CDE discipline.
            $path = $discipline . '/@' . $this->provider . '/' . $data['link'];
            if (!$link) {
                $link = $links->newEmptyEntity();
                $link->patch(['id' => $data['link'], 'source_project' => $data['project'], 'phase' => $data['phase']]);
                $link->category_id = $this->provider === self::QUANTS ? $data['category'] : null;
                $link->with_prices = $this->provider === self::QUANTS && $withPrices;
                $doc = $docs->newEmptyEntity();
                $doc->patch([
                    'project_id' => $project, 'stage' => $stage, 'path' => $path,
                    'path_key' => hash('sha256', $stage . '/' . $path), 'source_link' => $link->id,
                    'document_no' => $number, 'title' => $title, 'document_type' => $type,
                    'source_type' => $this->provider,
                    'latest' => 0, 'shared' => 0, 'published' => 0, 'edit_version' => 0,
                ] + DocumentMetadata::defaults($path));
                $docs->saveOrFail($doc);
                (new Journal())->log($project, $stage, $actor, 'registered', $path, $doc->id);
            } elseif (
                !$docs->exists([
                    'project_id' => $project, 'stage' => $stage, 'path' => $path, 'source_link' => $link->id,
                ])
            ) {
                throw new StorageException(__('Ključ je že povezan z drugim dokumentom.'));
            }
            $link->actor_id = $actor;
            $link->active = true;
            $link->credential = base64_encode(Security::encrypt($token, $this->key()));
            $links->saveOrFail($link);
            try {
                $this->synchronize($link, $data);
            } catch (NamingException $e) {
                // Keep the connection. The issues are imported after the card is corrected.
                $refused = $e;
            }
        });
        if ($refused) {
            throw $refused;
        }
    }

    /**
     * Reject stale or unsigned notifications before decoding the body.
     */
    public function accepts(EntityInterface $link, string $time, string $body, string $signature): bool
    {
        if (!$link->active || !ctype_digit($time) || abs(time() - (int)$time) > 300) {
            return false;
        }
        $key = hash('sha256', $this->token($link));

        return hash_equals(hash_hmac('sha256', $time . '.' . $body, $key), $signature);
    }

    /**
     * Re-check the authorizing member on scheduled and webhook writes.
     */
    private function authorized(EntityInterface $link, EntityInterface $doc): bool
    {
        $project = $this->fetchTable('Projects')->find()->contain(['Companies', 'Spaces'])
            ->where(['Projects.id' => $doc->project_id, 'Projects.active' => true])->first();
        $user = $this->fetchTable('Users')->find('active')->where(['Users.id' => $link->actor_id])->first();
        $layout = StageLayout::read($project->space->stages ?? [])[$doc->stage] ?? null;
        if (
            !($user instanceof User) || empty($project->company->active) || !$layout || !StageLayout::active($layout) ||
            !DocumentMetadata::discipline($doc->path, $layout)
        ) {
            return false;
        }
        if ($user->manages($project->owner_id)) {
            return true;
        }
        $member = $this->fetchTable('ProjectsUsers')->find()->where([
            'project_id' => $project->id, 'user_id' => $user->id,
        ])->first();

        return $member && CdeRole::tryFrom((string)$member->cde_role)?->managesFiles() &&
            in_array($doc->stage, (array)$member->cde_stages, true);
    }

    /**
     * Pull and push use the same ordered manifest. No missing or rewritten revisions are accepted.
     */
    public function synchronize(EntityInterface $link, ?array $data = null): void
    {
        $data ??= $this->request($this->token($link));
        $rows = $data['revisions'] ?? null;
        if (
            !$link->active || ($data['link'] ?? null) !== $link->id ||
            ($data['project'] ?? null) !== $link->source_project || ($data['phase'] ?? null) !== $link->phase ||
            !$this->matchesScope($link, $data) || !is_array($rows) || !array_is_list($rows)
        ) {
            throw new StorageException(__('Neveljaven vir {0}.', $this->provider));
        }
        $docs = $this->fetchTable('Documents');
        $doc = $docs->find()->where(['source_link' => $link->id])->firstOrFail();
        // Check before the transaction, so a refusal can keep a new connection.
        $metadata = count($rows) > $doc->latest
            ? (new NamingRules())->submission($doc, (new NamingRules())->load($doc->project_id))
            : DocumentMetadata::current($doc);
        $version = $doc->edit_version;
        $docs->getConnection()->transactional(function () use ($docs, $rows, $link, $metadata, $version): void {
            $doc = $docs->find()->where(['source_link' => $link->id])->firstOrFail();
            if ($doc->source_type !== $this->provider || !$this->authorized($link, $doc)) {
                throw new StorageException(__('Preverite pravice povezave, fazo in disciplino.'));
            }
            $revisions = $this->fetchTable('Revisions');
            $known = $revisions->find()->select(['number', 'source_revision'])
                ->where(['document_id' => $doc->id])->all()->combine('number', 'source_revision')->toArray();
            if ($doc->edit_version !== $version) {
                throw new StorageException(__('Document changed. Reload and try again.'));
            }
            if (count($rows) < $doc->latest || count($known) !== $doc->latest) {
                throw new StorageException(__('V viru manjkajo izdaje.'));
            }
            foreach ($rows as $index => $row) {
                $n = $index + 1;
                if (
                    ($row['number'] ?? null) !== $n || !Validation::uuid($row['id'] ?? '') ||
                    !is_string($row['author'] ?? null) || !is_string($row['description'] ?? null) ||
                    !is_string($row['date'] ?? null) || !Validation::date($row['date'], 'ymd') ||
                    ($n <= $doc->latest && ($known[$n] ?? null) !== $row['id'])
                ) {
                    throw new StorageException(__('Neskladna zgodovina izdaj {0}.', $this->provider));
                }
                if ($n <= $doc->latest) {
                    continue;
                }
                if (
                    !$docs->updateAll(['latest' => $n], [
                        'id' => $doc->id, 'latest' => $n - 1, 'edit_version' => $doc->edit_version,
                    ])
                ) {
                    throw new StorageException(__('Document changed. Reload and try again.'));
                }
                $revision = $revisions->newEmptyEntity();
                $revision->patch([
                    'document_id' => $doc->id, 'source_revision' => $row['id'], 'number' => $n,
                    'author_id' => $link->actor_id, 'created' => DateTime::now(),
                    'purpose' => 'review', 'purpose_code' => 'review',
                    'document_metadata' => $metadata + [
                        'source' => [
                            'with_prices' => $link->with_prices,
                            'date' => $row['date'], 'author' => $row['author'], 'description' => $row['description'],
                        ],
                    ],
                    // Legacy non-null file fields. Never use these for a download or a NAS operation.
                    'storage_path' => $this->provider, 'size' => 0, 'mtime' => 0, 'checksum' => '',
                ]);
                $revisions->saveOrFail($revision, ['atomic' => false]);
                (new Journal())->revision($revision->id, $link->actor_id, 'submitted');
            }
            $links = $this->fetchTable('SourceLinks');
            $guard = ['id' => $link->id, 'active' => true, 'credential' => $link->credential];
            if (!$links->exists($guard)) {
                throw new StorageException(__('Povezava je spremenjena.'));
            }
            $links->updateAll(['synced' => DateTime::now()], $guard);
        });
    }
}
