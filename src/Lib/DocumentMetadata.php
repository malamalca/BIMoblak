<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Datasource\EntityInterface;

/**
 * Human-readable labels can change independently of the registered UUID and the SMB filename.
 */
final class DocumentMetadata
{
    /**
     * @return array<string, string>
     */
    public static function types(): array
    {
        return [
            'drawing' => __('Drawing'),
            'model' => __('Model'),
            'report' => __('Report'),
            'calculation' => __('Calculation'),
            'specification' => __('Specification'),
            'schedule' => __('Schedule'),
            'permit' => __('Permit or opinion'),
            'other' => __('Other'),
        ];
    }

    /**
     * The current WIP directory remains the single authority for discipline and access.
     */
    public static function discipline(string $path, array $stage): string
    {
        $first = explode('/', $path, 2)[0];

        return str_contains($path, '/') && in_array($first, $stage['disciplines'], true) ? $first : '';
    }

    /**
     * Safe defaults also cover registrations made before the metadata migration.
     */
    public static function defaults(string $path): array
    {
        $stem = trim(pathinfo($path, PATHINFO_FILENAME));
        [$number, $title] = self::splitFilename($stem);
        $type = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'ifc', 'ifczip', 'pln', 'rvt' => 'model',
            'dwg', 'dxf' => 'drawing',
            default => 'other',
        };

        return [
            'document_no' => mb_substr($number, 0, 100), 'title' => mb_substr($title, 0, 255), 'document_type' => $type,
            'classification' => '', 'responsible_id' => null, 'source_document_id' => null,
            'reference_revision_id' => null,
        ];
    }

    /**
     * Prefer an explicit separator. A space or underscore alone needs a number-like first word.
     * Digits after an underscore mean that it separates code fields, so the whole name stays a number.
     * Keep internal hyphens in project codes and any further separators in the title.
     *
     * @return array{string, string}
     */
    private static function splitFilename(string $stem): array
    {
        if (preg_match('/^(.+?)\h+[-–—]\h+(.+)$/u', $stem, $parts)) {
            return [$parts[1], $parts[2]];
        }
        if (
            preg_match('/^([\p{L}\d.-]+)(?:\h+|_+(?=\D*$))([\p{L}\d].*)$/u', $stem, $parts) &&
            preg_match('/\d/', $parts[1])
        ) {
            return [$parts[1], str_replace('_', ' ', $parts[2])];
        }

        return [$stem, ''];
    }

    /**
     * Capture exactly the fields that belong to a submission. Do not copy mutable state pointers.
     */
    public static function current(EntityInterface $doc): array
    {
        $values = self::defaults($doc->path);
        // Earlier registrations used the entire filename stem until the first manual edit.
        $oldDefault = $doc->edit_version === 0 && !$doc->source_link && !$doc->origin_revision_id &&
            ($doc->title ?? '') === '' &&
            $doc->document_no === mb_substr(pathinfo($doc->path, PATHINFO_FILENAME), 0, 100);
        if ($doc->document_no !== null && !$oldDefault) {
            $values['document_no'] = $doc->document_no;
            $values['title'] = $doc->title ?? '';
        }
        foreach ($values as $key => $default) {
            if (!in_array($key, ['document_no', 'title'], true)) {
                $values[$key] = $doc->get($key) ?? $default;
            }
        }

        return self::withoutDuplicateTitle($values);
    }

    /**
     * Never display later draft edits to readers of an earlier release.
     */
    public static function submitted(EntityInterface $revision): array
    {
        $metadata = $revision->document_metadata ?? self::defaults($revision->storage_path);
        unset($metadata['location']);

        return self::withoutDuplicateTitle($metadata);
    }

    /**
     * Keep a repeated document number out of the optional title.
     */
    private static function withoutDuplicateTitle(array $metadata): array
    {
        if (($metadata['title'] ?? null) === null || $metadata['title'] === $metadata['document_no']) {
            $metadata['title'] = '';
        }

        return $metadata;
    }

    /**
     * Format the visible document number and optional title.
     */
    public static function label(array $metadata): string
    {
        return $metadata['document_no'] . ($metadata['title'] === '' ? '' : ' · ' . $metadata['title']);
    }

    /**
     * Validate only editable fields. All selectable IDs come from permission-filtered lists.
     */
    public static function validate(
        array $data,
        array $people,
        array $sources,
        array $references,
        array $current = [],
    ): array {
        $result = [];
        foreach (['document_no' => 100, 'title' => 255] as $field => $limit) {
            $value = $data[$field] ?? '';
            if (!is_string($value) || mb_strlen(trim($value)) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new StorageException(__('Check the document number and title.'));
            }
            $result[$field] = trim($value);
        }
        if ($result['document_no'] === '') {
            throw new StorageException(__('Enter a document number.'));
        }
        $type = $data['document_type'] ?? '';
        if (!is_string($type) || !isset(self::types()[$type])) {
            throw new StorageException(__('Choose a document type.'));
        }
        $result['document_type'] = $type;
        if (array_key_exists('classification', $data)) {
            $value = $data['classification'];
            if (!is_string($value) || mb_strlen(trim($value)) > 64 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new StorageException(__('Check the classification.'));
            }
            $result['classification'] = trim($value);
        }
        $choices = [
            'responsible_id' => $people,
            'source_document_id' => $sources,
            'reference_revision_id' => $references,
        ];
        foreach ($choices as $field => $options) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $id = $data[$field];
            if (!is_string($id) || ($id !== '' && $id !== ($current[$field] ?? null) && !isset($options[$id]))) {
                throw new StorageException(__('Check the responsible designer, source and reference.'));
            }
            $result[$field] = $id === '' ? null : $id;
        }

        return self::withoutDuplicateTitle($result);
    }
}
