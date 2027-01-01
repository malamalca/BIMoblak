<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Database\Driver\Sqlite;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Optional project rules for document numbers and classification. Checked on every submission.
 */
final class NamingRules
{
    use LocatorAwareTrait;

    /**
     * Read one field per line, for example "Discipline: ARC, STR". In a code # is one digit and * is any value.
     * An empty result removes the rules.
     */
    public static function parse(mixed $separator, mixed $fields, mixed $system, bool $required = true): array
    {
        if (!is_string($separator) || !is_string($fields) || !is_string($system) || mb_strlen(trim($system)) > 64) {
            throw new StorageException(__('Check the document number rules.'));
        }
        $rules = [];
        $lines = array_filter(array_map('trim', explode("\n", $fields)), static fn($line) => $line !== '');
        foreach ($lines as $line) {
            [$name, $list] = explode(':', $line, 2) + [1 => ''];
            $name = trim($name);
            $codes = array_values(array_unique(array_map('trim', explode(',', $list))));
            $valid = in_array($separator, ['-', '_', '.'], true) && $name !== '' && mb_strlen($name) <= 40 &&
                !isset($rules[$name]) && array_all($codes, static fn($code) => $code === '*' ||
                    (preg_match('/^[\p{L}\d#._-]{1,40}$/Du', $code) && !str_contains($code, $separator)));
            if (!$valid) {
                throw new StorageException(__('Check the document number rule: {0}', $line));
            }
            $rules[$name] = $codes;
        }
        $system = trim($system);

        if (!$rules && $system === '') {
            return [];
        }
        $result = ['separator' => $separator, 'fields' => $rules, 'system' => $system];
        // Existing systems required a code. Store only an explicit opt-out to preserve old settings.
        if ($system !== '' && !$required) {
            $result['classification_required'] = false;
        }

        return $result;
    }

    /**
     * A blank system disables classification checks, independently of numbering.
     */
    public static function requiresClassification(?array $rules): bool
    {
        return ($rules['system'] ?? '') !== '' && ($rules['classification_required'] ?? true);
    }

    /**
     * Return the values for the settings form in the format accepted by parse().
     *
     * @return array{number_separator: string, number_fields: string, classification_system: string,
     *     classification_required: bool}
     */
    public static function values(?array $rules): array
    {
        $lines = [];
        foreach ($rules['fields'] ?? [] as $name => $codes) {
            $lines[] = $name . ': ' . implode(', ', $codes);
        }

        return [
            'number_separator' => $rules['separator'] ?? '-', 'number_fields' => implode("\n", $lines),
            'classification_system' => $rules['system'] ?? '',
            'classification_required' => self::requiresClassification($rules),
        ];
    }

    /**
     * Match every part of the number with its field. Collect all problems for one correction.
     *
     * @return array{array<string, string>, list<string>}
     */
    private static function match(array $rules, string $number): array
    {
        $names = array_keys($rules['fields']);
        $parts = explode($rules['separator'], $number);
        if (count($parts) !== count($names)) {
            return [[], [__('Number {0} must have the form {1}.', $number, implode($rules['separator'], $names))]];
        }
        $values = array_combine($names, $parts);
        $problems = [];
        foreach ($values as $name => $value) {
            $allowed = array_any($rules['fields'][$name], static function (string $code) use ($value): bool {
                $pattern = $code === '*' ? '[\p{L}\d]+' : str_replace('\#', '\d', preg_quote($code, '/'));

                return (bool)preg_match('/^' . $pattern . '$/Du', $value);
            });
            if (!$allowed) {
                $problems[] = __('{0} is not an allowed code for {1}.', $value === '' ? '—' : $value, $name);
            }
        }

        return [$values, $problems];
    }

    /**
     * Load the saved rules. A lock keeps two simultaneous submissions from issuing the same number.
     * Take it before any other read in the transaction, so later reads see the other submission.
     */
    public function load(string $projectId, bool $lock = false): array
    {
        $spaces = $this->fetchTable('Spaces');
        $query = $spaces->find()->select(['project_id', 'naming'])->where(['project_id' => $projectId]);
        if ($lock && !$spaces->getConnection()->getDriver() instanceof Sqlite) {
            $query->epilog('FOR UPDATE');
        }

        return $query->first()->naming ?? [];
    }

    /**
     * Return the metadata of a submission with the values of the number fields and the classification system,
     * so later rule changes cannot alter their meaning.
     */
    public function submission(EntityInterface $doc, array $rules): array
    {
        $metadata = DocumentMetadata::current($doc);
        if (!$rules) {
            return $metadata;
        }
        $values = $problems = [];
        if ($rules['fields']) {
            [$values, $problems] = self::match($rules, $metadata['document_no']);
            if (!$problems && $this->issued($doc, $metadata['document_no'])) {
                $problems[] = __('Number {0} already belongs to another document.', $metadata['document_no']);
            }
        }
        if (self::requiresClassification($rules) && $metadata['classification'] === '') {
            $problems[] = __('Enter the classification ({0}).', $rules['system']);
        }
        if ($problems) {
            throw new NamingException(implode(' ', $problems), $doc->id);
        }

        return $metadata + ['naming' => ['fields' => $values, 'system' => $rules['system']]];
    }

    /**
     * PDF, DWG and IFC files of one drawing may share a number. So may copies in another stage.
     */
    private function issued(EntityInterface $doc, string $number): bool
    {
        $format = static function (EntityInterface $item): string {
            return $item->source_type ?: strtolower(pathinfo($item->path, PATHINFO_EXTENSION));
        };
        $latest = $this->fetchTable('Revisions')->find()->contain(['Documents'])->where([
            'Documents.project_id' => $doc->project_id, 'Documents.stage' => $doc->stage, 'Documents.id !=' => $doc->id,
            'Revisions.number = Documents.latest',
        ]);
        foreach ($latest as $revision) {
            $other = DocumentMetadata::submitted($revision)['document_no'];
            if (mb_strtolower($other) === mb_strtolower($number) && $format($revision->document) === $format($doc)) {
                return true;
            }
        }

        return false;
    }
}
